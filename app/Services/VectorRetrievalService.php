<?php

namespace App\Services;

use App\Models\LegalChunk;
use App\Models\LegalDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Vector retrieval against the Pinecone Cloud index that holds the
 * 131k multilingual-e5-small (384-dim) corpus embeddings.
 *
 * Design notes:
 *
 *  - Vectors live in Pinecone, NOT in MySQL. MySQL keeps only
 *    conversations, messages and message_citations.
 *  - The user question is embedded at request time via the Hugging
 *    Face Inference API (E5EmbeddingService) and sent to
 *    rtrim(pinecone.host, '/') . '/query' with the Api-Key header.
 *  - Pinecone matches carry metadata (title, source, source_type,
 *    jurisdiction, verification_status, chunk_index, text). Lightweight
 *    legal_documents / legal_chunks rows are upserted on demand so the
 *    citation pipeline (CitationValidator, MessageCitation) works
 *    without a pre-seeded corpus. Chunk upserts are idempotent via
 *    the UNIQUE legal_chunks.external_chunk_id column; documents are
 *    matched by title.
 *  - If the embedding endpoint or Pinecone fails or returns nothing,
 *    an empty collection is returned and the keyword engine in
 *    LegalAnswerService takes over, so functionality is never lost.
 */
class VectorRetrievalService
{
    /**
     * The embedding model the Pinecone index was built with.
     */
    protected string $model;

    /**
     * Whether vector retrieval is the active engine.
     */
    protected bool $enabled;

    /**
     * The query-embedding provider for e5-small.
     */
    protected E5EmbeddingService $embeddings;

    /**
     * The Pinecone index host, e.g. https://my-index-xxx.pinecone.io.
     */
    protected string $host;

    /**
     * The Pinecone API key.
     */
    protected string $apiKey;

    /**
     * How many matches to request from Pinecone per query.
     */
    protected int $topK;

    /**
     * The Pinecone request timeout in seconds.
     */
    protected int $timeout;

    /**
     * Create the service from configuration.
     */
    public function __construct(E5EmbeddingService $embeddings)
    {
        $this->embeddings = $embeddings;
        $this->model    = (string) config('lawse.vector.model');
        $this->enabled  = (bool) config('lawse.vector.enabled');
        $this->host     = (string) config('lawse.pinecone.host');
        $this->apiKey   = (string) config('lawse.pinecone.api_key');
        $this->topK     = (int) config('lawse.pinecone.top_k', 15);
        $this->timeout  = (int) config('lawse.pinecone.timeout', 20);
    }

    /**
     * Whether vector retrieval is configured to answer queries:
     * enabled in config, the e5 endpoint is set, and the Pinecone
     * index + key are present.
     */
    public function isAvailable(): bool
    {
        return $this->enabled
            && $this->embeddings->available()
            && filled($this->host)
            && filled($this->apiKey);
    }

    /**
     * Find chunks relevant to the query via Pinecone similarity search.
     *
     * @return Collection<int, array{chunk: LegalChunk, score: float}>
     */
    public function retrieve(string $query, ?string $jurisdiction = null, ?int $limit = null): Collection
    {
        if (! $this->isAvailable()) {
            return collect();
        }

        $limit = $limit ?? (int) config('lawse.vector.results_limit', 10);
        $queryVector = $this->embeddings->embedQuery($query);

        if (empty($queryVector)) {
            return collect();
        }

        $response = Http::asJson()
            ->withHeaders(['Api-Key' => $this->apiKey])
            ->timeout($this->timeout)
            ->post(rtrim($this->host, '/') . '/query', [
                'vector'          => $queryVector,
                'topK'          => $this->topK,
                'includeMetadata' => true,
            ]);

        if ($response->failed()) {
            Log::warning('Lawse: Pinecone query request failed.', [
                'status' => $response->status(),
            ]);

            return collect();
        }

        // Pinecone's newer API returns matches under "matches"; the older
        // form used "results". Accept either so retrieval keeps working
        // as the remote shape evolves.
        $results = $response->json('matches') ?? $response->json('results') ?? [];

        $minScore = (float) config('lawse.vector.min_score', 0.10);

        $scored = collect($results)
            ->map(function (array $match) use ($minScore) {
                $score = (float) ($match['score'] ?? 0.0);

                if ($score < $minScore) {
                    return null;
                }

                $chunk = $this->upsertEvidenceRow(
                    (string) ($match['id'] ?? ''),
                    (array) ($match['metadata'] ?? [])
                );

                return $chunk === null ? null : [
                    'chunk' => $chunk,
                    'score' => round($score, 4),
                ];
            })
            ->filter()
            ->take($limit);

        return $scored->values();
    }

    /**
     * Create or refresh the lightweight MySQL evidence row behind a
     * Pinecone match so citation validation and persistence work.
     *
     * @param  array<string, mixed>  $meta
     * @return LegalChunk|null
     */
    protected function upsertEvidenceRow(string $pineconeId, array $meta): ?LegalChunk
    {
        if ($pineconeId === '') {
            return null;
        }

        $text = trim((string) ($meta['text'] ?? ''));

        if ($text === '') {
            // Nothing citable or verifiable in this match.
            return null;
        }

        $document = $this->upsertDocument($meta);

        $chunk = LegalChunk::firstOrCreate(
            ['external_chunk_id' => $pineconeId],
            [
                'legal_document_id' => $document->id,
                'content'           => $text,
                'chunk_index'       => (int) ($meta['chunk_index'] ?? 0),
                'section_number'    => $this->stringOrNull($meta['section'] ?? $meta['section_number'] ?? null),
                'heading'           => $this->stringOrNull($meta['heading'] ?? null),
                'vector_model'      => $this->model,
            ]
        );

        // Refresh mutable fields when the metadata carries newer values.
        $dirty = false;

        if ((string) $chunk->content !== $text) {
            $chunk->content = $text;
            $dirty = true;
        }

        if ($this->stringOrNull($meta['section'] ?? $meta['section_number'] ?? null) !== $chunk->section_number) {
            $chunk->section_number = $this->stringOrNull($meta['section'] ?? $meta['section_number'] ?? null);
            $dirty = true;
        }

        if ($this->stringOrNull($meta['heading'] ?? null) !== $chunk->heading) {
            $chunk->heading = $this->stringOrNull($meta['heading'] ?? null);
            $dirty = true;
        }

        if ($dirty) {
            $chunk->save();
        }

        return $chunk;
    }

    /**
     * Upsert the document behind a Pinecone match, matched by title.
     *
     * @param  array<string, mixed>  $meta
     */
    protected function upsertDocument(array $meta): LegalDocument
    {
        $title = trim((string) ($meta['title'] ?? $meta['source'] ?? 'Untitled provision'));

        $documentType = (string) ($meta['source_type'] ?? '');

        if (! in_array($documentType, config('lawse.document_types'), true)) {
            $documentType = 'other';
        }

        $jurisdiction = $this->stringOrNull($meta['jurisdiction']);

        if ($jurisdiction === null || ! in_array($jurisdiction, config('lawse.jurisdictions'), true)) {
            // The schema column is NOT NULL; federal is the bulk of the
            // corpus and the safest default for unmarked provisions.
            $jurisdiction = 'federal';
        }

        $status = $this->stringOrNull($meta['verification_status']);

        if (! in_array($status, config('lawse.verification_statuses'), true)) {
            $status = 'unverified';
        }

        $sourceUrl = $this->stringOrNull($meta['source'] ?? null);

        $document = LegalDocument::firstOrCreate(
            ['title' => $title],
            [
                'document_type'      => $documentType,
                'jurisdiction'       => $jurisdiction,
                'verification_status' => $status,
                'source_url'         => $sourceUrl,
            ]
        );

        return $document;
    }

    /**
     * @param  mixed  $value
     */
    protected function stringOrNull($value): ?string
    {
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        return null;
    }
}
