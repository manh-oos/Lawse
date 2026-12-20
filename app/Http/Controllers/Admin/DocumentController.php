<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LegalDocument;
use App\Services\ChunkingService;
use App\Services\DocumentExtractor;
use App\Services\EmbeddingService;
use App\Services\GeminiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class DocumentController extends Controller
{
    /**
     * List all uploaded documents (admin).
     */
    public function index(): View
    {
        $documents = LegalDocument::query()
            ->withCount('chunks')
            ->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString();

        return view('admin.documents.index', [
            'documents' => $documents,
        ]);
    }

    /**
     * Show the upload form (admin).
     */
    public function create(): View
    {
        return view('admin.documents.create', [
            'documentTypes'        => config('lawse.document_types'),
            'jurisdictions'       => config('lawse.jurisdictions'),
            'verificationStatuses' => config('lawse.verification_statuses'),
            'maxUploadKb'         => config('lawse.max_upload_kb'),
        ]);
    }

    /**
     * Store a new legal document (admin).
     *
     * Flow:
     *  1. Validate metadata.
     *  2. Persist the uploaded file to the private legal_documents disk
     *     (never publicly served).
     *  3. Extract text from the uploaded file (PDF via smalot, plain
     *     text read directly).
     *  4. Split the text into chunks and persist them.
     *  5. If a Gemini key is configured, embed the new chunks so
     *     retrieval can use them. Embedding failures are logged but
     *     never block document storage.
     */
    public function store(
        Request $request,
        DocumentExtractor $extractor,
        ChunkingService $chunker,
        EmbeddingService $embedder,
        GeminiService $gemini
    ): RedirectResponse {
        $validated = $request->validate([
            'title'               => ['required', 'string', 'max:255'],
            'document_type'       => ['required', 'string', 'in:'.implode(',', config('lawse.document_types'))],
            'jurisdiction'        => ['required', 'string', 'in:'.implode(',', config('lawse.jurisdictions'))],
            'issuing_authority'   => ['nullable', 'string', 'max:255'],
            'source_url'          => ['nullable', 'url', 'max:2048'],
            'version_date'        => ['nullable', 'date'],
            'verification_status' => ['required', 'in:'.implode(',', config('lawse.verification_statuses'))],
            'file'                => ['nullable', 'file', 'mimes:pdf,txt,md', 'max:'.config('lawse.max_upload_kb')],
        ]);

        $document = LegalDocument::create($validated + [
            'file_path' => $request->hasFile('file') ? $this->storeFile($request) : null,
        ]);

        if ($request->hasFile('file')) {
            $this->processFile($document, $request, $extractor, $chunker, $embedder, $gemini);
        }

        return redirect()
            ->route('admin.documents.index')
            ->with('success', 'Document "' . $document->title . '" stored successfully.');
    }

    /**
     * Persist the uploaded file on the private disk and return its path.
     */
    protected function storeFile(Request $request): string
    {
        /** @var \Illuminate\Http\UploadedFile $file */
        $file = $request->file('file');

        return $file->store('uploads', ['disk' => config('lawse.storage_disk')]);
    }

    /**
     * Extract text from the stored file, chunk it, and optionally embed it.
     */
    protected function processFile(
        LegalDocument $document,
        Request $request,
        DocumentExtractor $extractor,
        ChunkingService $chunker,
        EmbeddingService $embedder,
        GeminiService $gemini
    ): void {
        $file = $request->file('file');

        $filePath = \Illuminate\Support\Facades\Storage::disk(config('lawse.storage_disk'))
            ->path($document->file_path);

        $fullText = $extractor->extract(
            $filePath,
            $file->getClientMimeType()
        );

        if (trim($fullText) === '') {
            Log::warning('Uploaded file produced no extractable text', [
                'document_id' => $document->id,
                'file_path'   => $document->file_path,
            ]);

            return;
        }

        $chunks = $chunker->chunkDocument($document, $fullText);

        if ($gemini->available()) {
            try {
                $embedder->embedChunks($chunks);
            } catch (\Throwable $e) {
                Log::warning('Embedding failed during upload', [
                    'document_id' => $document->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Delete a document, its chunks, and its stored file (admin).
     */
    public function destroy(LegalDocument $document): RedirectResponse
    {
        if ($document->file_path) {
            \Illuminate\Support\Facades\Storage::disk(config('lawse.storage_disk'))
                ->delete($document->file_path);
        }

        $document->delete();

        return redirect()
            ->route('admin.documents.index')
            ->with('success', 'Document deleted.');
    }
}
