<?php

namespace App\Http\Controllers;

use App\Models\LegalDocument;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SourceController extends Controller
{
    /**
     * List all uploaded legal sources (public, read-only).
     */
    public function index(Request $request): View
    {
        $documents = LegalDocument::query()
            ->when($request->query('jurisdiction'), function ($query, $jurisdiction) {
                $query->inJurisdiction($jurisdiction);
            })
            ->withCount('chunks')
            ->orderByDesc('created_at')
            ->paginate(20)
            ->withQueryString();

        return view('pages.sourcesIndex', [
            'documents'    => $documents,
            'jurisdiction' => $request->query('jurisdiction'),
            'jurisdictions' => config('lawse.jurisdictions'),
        ]);
    }

    /**
     * Show a legal source and its relevant provisions.
     */
    public function show(LegalDocument $document): View
    {
        $chunks = $document->chunks()->orderBy('chunk_index')->get();

        return view('pages.sources', [
            'document' => $document,
            'chunks'   => $chunks,
        ]);
    }
}
