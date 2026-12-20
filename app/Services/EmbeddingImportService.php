<?php

namespace App\Services;

use App\Models\LegalChunk;
use App\Models\LegalDocument;
use App\Models\LegalImportBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Imports Colab-generated e5-small embeddings into legal_chunks.
 *
 * The Colab job exports one batch file (JSONL: one JSON object per line)
 * with the columns:
 *
 *   chunk_id, document_title, content, source, jurisdiction,
 *   verification_status, chunk_index, embedding (384 floats)
 *
 * Import rules:
 *   - Batches of config('lawse.vector.import_batch_size') rows run in
 *     separate transactions — the database never sees one giant write.
 *   - Each chunk is matched by external_chunk_id; a chunk is created
 *     under its source document when the pipeline exported a chunk the
 *     database does not know yet.
 *   - Re-runs are idempotent: existing vectors are only refreshed when
 *     the file actually carries a vector, and the batch registry
 *     records every import.
 *   - Verification status is mapped onto the document; a chunk can
 *     never claim "verified" against its document.
 */
class EmbeddingImportService
{
    /**
     * The batch size used for chunked transactions.
     */
    protected int $batchSize;

    /**
     * The embedding model name recorded on every imported vector.
     */
    protected string $model;

    /**
     * The required vector dimension.
     */
    protected int $dimensions;

    /**
     * Create the service from configuration.
     */
    public function __construct()
    {
        $this->batchSize  = (int) config('lawse.vector.import_batch_size', 500);
        $this->model      = (string) config('lawse.vector.model');
        $this->dimensions = (int) config('lawse.vector.dimensions');
    }

    /**
     * Import one JSONL export file.
     *
     * @return array{batch: LegalImportBatch, imported: int, skipped: int, created: int}
     */
    public function importFile(string $filePath, string $source, array $meta = []): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new \RuntimeException("Import file not readable: {$filePath}");
        }

        $batch = LegalImportBatch::create([
            'source'   => $source,
            'file_path' => realpath($filePath),
            'meta'     => $meta,
        ]);

        $imported = 0;
        $skipped  = 0;
        $created  = 0;

        $handle = fopen($filePath, 'rb');

        if ($handle === false) {
            $batch->update(['status' => LegalImportBatch::STATUSES[2]]);
            throw new \RuntimeException("Could not open import file: {$filePath}");
        }

        $pending  = [];
        $rowNumber = 0;

        while (true) {
            $line = fgets($handle);

            if ($line === false) {
                break;
            }

            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $rowNumber++;
            $row = json_decode($line, true);

            if (! is_array($row) || empty($row['embedding'])) {
                $skipped++;
                continue;
            }

            $pending[] = $row;

            if (count($pending) === $this->batchSize) {
                [$count, $new, $dropped] = $this->commitBatch($pending);
                $imported += $count;
                $created += $new;
                $skipped += $dropped;
                $pending = [];
            }
        }

        fclose($handle);

        if (! empty($pending)) {
            [$count, $new, $dropped] = $this->commitBatch($pending);
            $imported += $count;
            $created += $new;
            $skipped += $dropped;
        }

        $batch->update([
            'total_rows'    => $rowNumber,
            'imported_rows' => $imported,
            'status'        => $rowNumber > 0 ? LegalImportBatch::STATUSES[1] : LegalImportBatch::STATUSES[0],
            'meta'          => array_merge($meta, ['skipped_rows' => $skipped, 'chunks_created' => $created]),
        ]);

        Log::info("Lawse: embedding import finished.", [
            'file'     => $filePath,
            'imported' => $imported,
            'skipped'  => $skipped,
            'created'  => $created,
        ]);

        return [
            'batch'    => $batch,
            'imported' => $imported,
            'skipped'  => $skipped,
            'created'  => $created,
        ];
    }

    /**
     * Commit one batch of rows inside a single transaction.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{0: int, 1: int, 2: int} [imported count, newly created chunks, dropped rows]
     */
    protected function commitBatch(array $rows): array
    {
        return DB::transaction(function () use ($rows) {
            $imported = 0;
            $created = 0;
            $dropped = 0;

            foreach ($rows as $row) {
                $vector = array_map(fn ($v) => (float) $v, $row['embedding']);

                if (count($vector) !== $this->dimensions) {
                    Log::warning('Lawse: import row dropped, unexpected vector size.', [
                        'chunk_id' => $row['chunk_id'] ?? null,
                        'actual'   => count($vector),
                    ]);
                    $dropped++;
                    continue;
                }

                $document = $this->resolveDocument($row);

                if ($document === null) {
                    Log::warning('Lawse: import row dropped, unknown document.', [
                        'chunk_id' => $row['chunk_id'] ?? null,
                    ]);
                    $dropped++;
                    continue;
                }

                $payload = [
                    'vector'       => $vector,
                    'vector_model' => $this->model,
                ];

                if (array_key_exists('content', $row) && $row['content'] !== '') {
                    $payload['content'] = $row['content'];
                }

                $chunk = null;

                $externalId = isset($row['chunk_id']) && $row['chunk_id'] !== ''
                    ? (string) $row['chunk_id']
                    : null;

                if ($externalId !== null) {
                    $chunk = LegalChunk::query()
                        ->where('external_chunk_id', $externalId)
                        ->first();
                }

                if ($chunk === null) {
                    $chunk = LegalChunk::create(array_merge([
                        'legal_document_id' => $document->id,
                        'external_chunk_id' => $externalId,
                        'section_number'    => isset($row['section_number']) && $row['section_number'] !== ''
                            ? (string) $row['section_number']
                            : null,
                        'heading'           => isset($row['heading']) && $row['heading'] !== ''
                            ? (string) $row['heading']
                            : null,
                        'chunk_index'       => (int) ($row['chunk_index'] ?? 0),
                    ], $payload));
                    $created++;
                } else {
                    $chunk->update($payload);
                }

                $imported++;
            }

            return [$imported, $created, $dropped];
        });
    }

    /**
     * Find or create the source document for a row, then apply the row's
     * verification status when it names a known state.
     *
     * @param  array<string, mixed>  $row
     */
    protected function resolveDocument(array $row): ?LegalDocument
    {
        $title = (string) ($row['document_title'] ?? $row['title'] ?? '');
        $jurisdiction = (string) ($row['jurisdiction'] ?? 'federal');
        $source = (string) ($row['source'] ?? $row['source_url'] ?? '');

        if ($title === '') {
            return null;
        }

        $document = LegalDocument::query()
            ->where('title', $title)
            ->where('jurisdiction', $jurisdiction)
            ->first();

        if ($document === null) {
            $document = LegalDocument::create([
                'title'        => $title,
                'document_type' => 'other',
                'jurisdiction' => $jurisdiction,
                'source_url'   => $source !== '' ? $source : null,
            ]);
        }

        if (isset($row['verification_status'])
            && in_array($row['verification_status'], LegalDocument::VERIFICATION_STATUSES, true)
            && $document->verification_status !== $row['verification_status']) {

            $document->update([
                'verification_status' => $row['verification_status'],
                'verified_at'         => $row['verification_status'] === LegalDocument::VERIFICATION_STATUSES[1]
                    ? now()
                    : $document->verified_at,
            ]);
        }

        return $document;
    }
}
