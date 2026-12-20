<?php

namespace App\Http\Controllers;

use App\Models\LegalDocument;
use Illuminate\View\View;

class LegalDocumentController extends Controller
{
    /**
     * Show a single legal document and its provisions (source viewer).
     *
     * The viewer is a read-only public surface: it shows the document's
     * metadata and its chunks, but does not expose the raw uploaded file.
     */
    public function show(LegalDocument $document): View
    {
        $chunks = $document->chunks()
            ->orderBy('chunk_index')
            ->get();

        return view('pages.sources', [
            'document' => $document,
            'chunks'   => $chunks,
        ]);
    }

    /**
     * Show a single provision (chunk) within its document.
     */
    public function showChunk(LegalDocument $document, int $chunkId): View
    {
        $chunk = $document->chunks()->findOrFail($chunkId);

        return view('pages.sourceChunk', [
            'document' => $document,
            'chunk'    => $chunk,
            'siblingChunks' => $document->chunks()
                ->orderBy('chunk_index')
                ->where('id', '!=', $chunk->id)
                ->get(),
        ]);
    }
}
