<?php

namespace App\Services;

use App\Models\LegalChunk;
use Illuminate\Support\Collection;

/**
 * Orchestrates generating and storing vector embeddings for legal chunks.
 *
 * This service is deliberately simple at the foundation stage — it
 * delegates to GeminiService for the actual embedding call and keeps
 * the persistence logic in one place. A future step can swap the
 * storage layer for a vector index without changing callers.
 */
class EmbeddingService
{
    /**
     * The underlying embedding provider.
     */
    protected GeminiService $gemini;

    /**
     * Number of texts to send in a single batch request.
     */
    protected int $batchSize = 50;

    /**
     * Create the service instance.
     */
    public function __construct(GeminiService $gemini)
    {
        $this->gemini = $gemini;
    }

    /**
     * Compute and store the embedding for a single chunk.
     */
    public function embedChunk(LegalChunk $chunk): void
    {
        $embedding = $this->gemini->embedOne($chunk->content);

        if (empty($embedding)) {
            throw new \RuntimeException('Empty embedding returned for chunk ' . $chunk->id);
        }

        $chunk->update(['embedding' => $embedding]);
    }

    /**
     * Compute and store embeddings for a collection of chunks.
     *
     * @param  Collection<int, LegalChunk>  $chunks
     */
    public function embedChunks(Collection $chunks): void
    {
        if ($chunks->isEmpty()) {
            return;
        }

        $texts = $chunks->pluck('content')->all();

        $embeddings = $this->gemini->embed($texts);

        if (count($embeddings) !== $texts) {
            throw new \RuntimeException('Embedding count mismatch: ' . count($embeddings) . ' vs ' . count($texts));
        }

        foreach ($chunks as $index => $chunk) {
            $chunk->update(['embedding' => $embeddings[$index] ?? []]);
        }
    }

    /**
     * Re-embed all chunks for a given document (useful when model changes).
     */
    public function reembedDocument(int $documentId): void
    {
        $chunks = LegalChunk::where('legal_document_id', $documentId)
            ->orderBy('chunk_index')
            ->get();

        $this->embedChunks($chunks);
    }
}
