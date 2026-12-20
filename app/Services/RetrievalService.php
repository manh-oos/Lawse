<?php

namespace App\Services;

use App\Models\LegalChunk;
use Illuminate\Support\Collection;

/**
 * Retrieves relevant legal chunks for a given query.
 *
 * At the foundation stage this uses a simple keyword overlap score.
 * The service interface is stable so the implementation can be
 * upgraded to vector similarity (pgvector, external index) without
 * changing callers.
 */
class RetrievalService
{
    /**
     * Maximum number of chunks to return.
     */
    protected int $limit = 10;

    /**
     * Minimum keyword overlap score (0-1) for a chunk to be considered.
     */
    protected float $minScore = 0.05;

    /**
     * Find chunks relevant to the query, optionally filtered by jurisdiction.
     *
     * @param  string  $query  The user's question or search terms.
     * @param  string|null  $jurisdiction  Limit to a specific jurisdiction.
     * @param  int|null  $limit  Override the default result limit.
     *
     * @return Collection<int, LegalChunk> Ordered by relevance (highest first).
     */
    public function retrieve(string $query, ?string $jurisdiction = null, ?int $limit = null): Collection
    {
        $queryTerms = $this->tokenize($query);

        if (empty($queryTerms)) {
            return collect();
        }

        $chunksQuery = LegalChunk::query()
            ->select('legal_chunks.*')
            ->join('legal_documents', 'legal_chunks.legal_document_id', '=', 'legal_documents.id');

        if ($jurisdiction) {
            $chunksQuery->where('legal_documents.jurisdiction', $jurisdiction);
        }

        // At foundation stage: score in PHP after fetching a candidate set.
        // Limit the DB pull with a loose LIKE to keep it reasonable.
        $likeTerms = array_slice($queryTerms, 0, 5);
        $chunksQuery->where(function ($q) use ($likeTerms) {
            foreach ($likeTerms as $i => $term) {
                $q->when($i === 0, fn ($qq) => $qq->where('legal_chunks.content', 'LIKE', "%{$term}%"))
                    ->orWhere('legal_chunks.content', 'LIKE', "%{$term}%");
            }
        });

        $candidates = $chunksQuery
            ->limit(($limit ?? $this->limit) * 3) // pull a bit more for scoring
            ->get();

        $scored = $candidates->map(function (LegalChunk $chunk) use ($queryTerms) {
            $score = $this->scoreChunk($chunk, $queryTerms);
            return ['chunk' => $chunk, 'score' => $score];
        })->filter(fn ($s) => $s['score'] >= $this->minScore)
          ->sortByDesc('score')
          ->take($limit ?? $this->limit)
          ->pluck('chunk');

        return $scored;
    }

    /**
     * Publicly score a single chunk against a query (term overlap in [0, 1]).
     */
    public function score(LegalChunk $chunk, string $query): float
    {
        return $this->scoreChunk($chunk, $this->tokenize($query));
    }

    /**
     * Score a chunk against the query terms using simple term frequency overlap.
     *
     * Returns a value in [0, 1].
     */
    protected function scoreChunk(LegalChunk $chunk, array $queryTerms): float
    {
        $content = strtolower($chunk->content);
        $contentLen = strlen($content);

        if ($contentLen === 0) {
            return 0.0;
        }

        $hits = 0;
        foreach ($queryTerms as $term) {
            if (str_contains($content, $term)) {
                $hits++;
            }
        }

        return $hits / max(1, count($queryTerms));
    }

    /**
     * Simple tokenizer: lowercase, split on non-word chars, drop short tokens.
     *
     * @return array<int, string>
     */
    protected function tokenize(string $text): array
    {
        return self::tokenizeForCandidates($text);
    }

    /**
     * Candidate tokenizer shared with the vector pipeline.
     *
     * The vector engine's hybrid mode narrows its cosine candidate pool
     * with the same terms the keyword engine uses, so both engines
     * agree on what counts as a searchable word.
     *
     * @return array<int, string>
     */
    public static function tokenizeForCandidates(string $text): array
    {
        return array_filter(
            array_unique(
                preg_split('/\W+/u', strtolower($text)) ?: []
            ),
            fn ($t) => $t !== '' && strlen($t) >= 3
        );
    }
}
