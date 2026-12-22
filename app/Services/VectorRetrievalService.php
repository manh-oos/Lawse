<?php

namespace App\Services;

use App\Models\LegalChunk;
use App\Models\LegalDocument;
use App\Support\LawseText;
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

        $candidates = collect($results)
            ->map(function (array $match) use ($minScore) {
                $score = (float) ($match['score'] ?? 0.0);

                if ($score < $minScore) {
                    return null;
                }

                $meta = (array) ($match['metadata'] ?? []);
                $rawText = (string) ($meta['text'] ?? '');

                if (trim($rawText) === '') {
                    return null;
                }

                $chunk = $this->upsertEvidenceRow(
                    (string) ($match['id'] ?? ''),
                    $meta
                );

                if ($chunk === null) {
                    return null;
                }

                return [
                    'chunk' => $chunk,
                    'score' => $score,
                    'source' => (string) ($meta['source'] ?? ''),
                    'artifact' => LawseText::hasSpacingArtifact($rawText),
                ];
            })
            ->filter()
            ->values();

        // e5-small's mean-pooled embeddings are anisotropic: every
        // match lands in a narrow 0.84-0.89 band, so raw cosine alone
        // cannot separate relevant provisions from corpus junk. Drop
        // mirrored copies of the same text, then rerank on topical
        // term overlap between the query and each chunk.
        $candidates = $this->dedupeByText($candidates);

        // A chunk truncated mid-word (lowercase opener) cannot be
        // cited, so mid-word fragments are dropped from the result set
        // unless they are the only candidates Pinecone returns.
        $scored = $this->rerank($query, $candidates);

        $intact = $scored->reject(
            fn (array $row) => LawseText::isFragment((string) $row['chunk']->content)
        );

        if ($intact->isNotEmpty()) {
            $scored = $intact;
        }

        $scored = $scored
            ->take($limit)
            ->map(fn (array $row): array => [
                'chunk' => $row['chunk'],
                'score' => round($row['score'], 4),
            ]);

        return $scored->values();
    }

    /**
     * Keep one representative per provision text. The Pinecone corpus
     * holds the same ipfs provisions under two sources
     * ("endomorphosis/..." and "justicedao/..."), and duplicates
     * crowd out genuinely distinct sections.
     *
     * @param  Collection<int, array{chunk: LegalChunk, score: float, source: string, artifact: bool}>  $rows
     * @return Collection<int, array{chunk: LegalChunk, score: float, source: string, artifact: bool}>
     */
    protected function dedupeByText(Collection $rows): Collection
    {
        $seen = [];

        return $rows->filter(function (array $row) use (&$seen) {
            // A provision's text starts with its section number, e.g.
            // "410. Stolen property...". The normalized leading part of
            // the text identifies the section across mirrored sources.
            $key = mb_strtolower(mb_substr(
                (string) preg_replace('/\s+/u', ' ', LawseText::clean((string) $row['chunk']->content)),
                0,
                200
            ));

            if (isset($seen[$key])) {
                return false;
            }

            $seen[$key] = true;

            return true;
        });
    }

    /**
     * Rerank candidates by a keyword signal blended with the raw
     * vector score. Falls back to plain vector order when the query
     * shares no topical terms with the pool.
     *
     * @param  Collection<int, array{chunk: LegalChunk, score: float, source: string, artifact: bool}>  $rows
     * @return Collection<int, array{chunk: LegalChunk, score: float, source: string, artifact: bool}>
     */
    protected function rerank(string $query, Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $queryTerms = LawseText::expand(LawseText::terms($query));

        // Term frequencies across the candidate pool, for inverse
        // document frequency so terms present everywhere ("stolen",
        // "property" in a theft query) rank below the rare, topical
        // ones ("mobile", "phone").
        $poolCount = $rows->count();
        $termCounts = [];

        foreach ($rows as $row) {
            foreach (array_keys(LawseText::terms($row['chunk']->content)) as $term) {
                $termCounts[$term] = ($termCounts[$term] ?? 0) + 1;
            }
        }

        $idf = static function (string $term) use ($termCounts, $poolCount): float {
            $df = $termCounts[$term] ?? 0;

            return $df === 0 || $poolCount === 0 ? 0.0 : log(($poolCount + 1) / ($df + 1));
        };

        $queryWeights = [];
        $totalQueryWeight = 0.0;

        foreach ($queryTerms as $term => $frequency) {
            $weight = $frequency * $idf($term);
            $queryWeights[$term] = $weight;
            $totalQueryWeight += $weight;
        }

        $scored = $rows->map(function (array $row) use ($queryWeights, $totalQueryWeight) {
            $contentTerms = LawseText::terms($row['chunk']->content);

            $overlap = 0.0;

            foreach ($queryWeights as $term => $weight) {
                if (isset($contentTerms[$term])) {
                    $overlap += $weight * min(1.0, $contentTerms[$term]);
                }
            }

            // 0 when the query has no weightable terms that match;
            // otherwise a 0..1 keyword relevance. Normalizing by the
            // total query weight (not the single largest term) keeps a
            // chunk that matches several rare terms from outranking
            // the provision that matches the query's core term.
            $keyword = $totalQueryWeight > 0 ? min(1.0, $overlap / $totalQueryWeight) : 0.0;

            return [
                'chunk' => $row['chunk'],
                'vector' => $row['score'],
                'keyword' => $keyword,
                'source' => $row['source'],
                'artifact' => $row['artifact'],
            ];
        });

        // With no topical overlap anywhere in the pool the keyword
        // signal is absent; keep the proven pure-vector ordering and
        // scores rather than ranking on noise.
        if ((float) $scored->max('keyword') < 0.1) {
            return $scored
                ->map(function (array $row) {
                    $row['score'] = $row['vector'];

                    unset($row['vector'], $row['keyword']);

                    return $row;
                })
                ->sortByDesc('score')
                ->values();
        }

        return $scored
            ->map(function (array $row) {
                $score = $row['keyword'] * 0.6 + ($row['vector'] - 0.80) * 0.4;

                // Spacing-artifact chunks (corrupted corpus exports)
                // rank last: their cleaned text is citable, but a
                // clean copy of the same provision must beat them.
                if ($row['artifact']) {
                    $score -= 0.15;
                }

                // Table-of-contents chunks list many sections and
                // match by number noise; push them below real text.
                if (LawseText::looksLikeTableOfContents((string) $row['chunk']->content)) {
                    $score -= 0.20;
                }

                // Chunks truncated mid-word (lowercase opener) read as
                // junk fragments and must not top the citation list.
                if (LawseText::isFragment((string) $row['chunk']->content)) {
                    $score -= 0.25;
                }

                // Amendment notes and footnotes cite no operative law;
                // a strong penalty drops them below the positive band
                // so the downstream filter removes them outright.
                if (LawseText::isAmendmentNote((string) $row['chunk']->content)) {
                    $score -= 0.35;
                }

                $row['score'] = $score;

                unset($row['keyword'], $row['vector'], $row['artifact']);

                return $row;
            })
            // Drop candidates whose blend is not meaningfully positive:
            // residual junk carries only vector-band noise.
            ->filter(fn (array $row) => $row['score'] > 0.05)
            ->sortByDesc('score')
            ->values();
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

        $text = LawseText::clean((string) ($meta['text'] ?? ''));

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

        if ((int) $chunk->legal_document_id !== (int) $document->id) {
            // The row pre-dates the current title derivation and still
            // points at a junk document; re-attach it.
            $chunk->legal_document_id = $document->id;
            $dirty = true;
        }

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
        $title = $this->documentTitle($meta);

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
     * Derive a human document title for a match. Corpus metadata often
     * carries no title and falls back to raw upload filenames
     * ("administratorac6862547...pdf"); those are unsuitable as
     * display names, so a filename-style source is dropped in favor of
     * a section-aware fallback built from the chunk's own heading and
     * section number.
     *
     * @param  array<string, mixed>  $meta
     */
    protected function documentTitle(array $meta): string
    {
        foreach (['title'] as $field) {
            $value = $this->stringOrNull($meta[$field] ?? null);

            if ($value !== null && ! $this->looksLikeFilename($value)) {
                return $value;
            }
        }

        $heading = $this->stringOrNull($meta['heading'] ?? null);
        $section = $this->stringOrNull($meta['section'] ?? $meta['section_number'] ?? null);

        if ($heading !== null || $section !== null) {
            $label = trim((string) $heading . ' ' . (string) $section);

            if ($label !== '') {
                return $label . ' — provision';
            }
        }

        $source = $this->stringOrNull($meta['source'] ?? null);

        // Dataset paths ("AyeshaJadoon/Pakistan_Laws_Dataset") are
        // collection labels, not document names.
        if ($source !== null && ! $this->looksLikeFilename($source) && ! str_contains($source, '/')) {
            return $source;
        }

        return 'Legal provision';
    }

    /**
     * Whether a string is a raw file upload name rather than a real
     * document title: lowercase stem + hex chunk + file extension.
     */
    protected function looksLikeFilename(string $value): bool
    {
        return (bool) preg_match(
            '/^[A-Za-z0-9_\-]+[0-9a-f]{8,}(?:\.[A-Za-z0-9]{2,5})?$/u',
            $value
        );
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
