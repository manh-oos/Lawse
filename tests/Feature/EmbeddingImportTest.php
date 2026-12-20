<?php

namespace Tests\Feature;

use App\Models\LegalChunk;
use App\Models\LegalDocument;
use App\Models\LegalImportBatch;
use App\Services\EmbeddingImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers the batched, idempotent import of Colab-generated
 * e5-small embedding exports.
 */
class EmbeddingImportTest extends TestCase
{
    use RefreshDatabase;

    protected function model(): string
    {
        return config('lawse.vector.model');
    }

    protected function vector(float $first = 1.0, ?int $dim = null): array
    {
        $dim = $dim ?? (int) config('lawse.vector.dimensions');
        $v = array_fill(0, $dim, 0.1);

        $v[0] = $first;

        return $v;
    }

    protected function writeJsonl(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'lawse-import-');

        $handle = fopen($path, 'wb');
        foreach ($rows as $row) {
            fwrite($handle, json_encode($row) . "\n");
        }
        fclose($handle);

        return $path;
    }

    public function test_import_creates_documents_and_vector_chunks(): void
    {
        $file = $this->writeJsonl([
            [
                'chunk_id'          => 'c1',
                'document_title'    => 'Patents Act, 1972',
                'jurisdiction'      => 'federal',
                'source'            => 'colab',
                'chunk_index'       => 0,
                'section_number'    => '5',
                'heading'           => 'Grant of patents',
                'content'           => 'A patent may be granted for an invention.',
                'verification_status' => 'verified',
                'embedding'         => $this->vector(0.9),
            ],
            [
                'chunk_id'          => 'c2',
                'document_title'    => 'Patents Act, 1972',
                'jurisdiction'      => 'federal',
                'source'            => 'colab',
                'chunk_index'       => 1,
                'content'           => 'The patentee has the exclusive right.',
                'embedding'         => $this->vector(0.7),
            ],
        ]);

        $result = (new EmbeddingImportService)->importFile($file, 'colab');

        $this->assertSame(2, $result['imported']);
        $this->assertSame(2, $result['created']);
        $this->assertSame(0, $result['skipped']);

        $this->assertSame(1, LegalDocument::where('title', 'Patents Act, 1972')->count());
        $document = LegalDocument::where('title', 'Patents Act, 1972')->first();
        $this->assertSame('verified', $document->verification_status);
        $this->assertNotNull($document->verified_at);

        $chunk = LegalChunk::where('external_chunk_id', 'c1')->first();
        $this->assertNotNull($chunk);
        $this->assertSame($document->id, $chunk->legal_document_id);
        $this->assertSame($this->model(), $chunk->vector_model);
        $this->assertCount((int) config('lawse.vector.dimensions'), $chunk->vector);
        $this->assertSame(0.9, $chunk->vector[0]);

        $batch = LegalImportBatch::first();
        $this->assertSame(LegalImportBatch::STATUSES[1], $batch->status);
        $this->assertSame(2, $batch->imported_rows);

        @unlink($file);
    }

    public function test_reimport_is_idempotent_and_refreshes_vectors(): void
    {
        $row = [
            'chunk_id'       => 'c1',
            'document_title' => 'Copyright Ordinance, 1962',
            'jurisdiction'   => 'federal',
            'chunk_index'    => 0,
            'content'        => 'Copyright subsists in original works.',
            'embedding'      => $this->vector(0.5),
        ];

        $file = $this->writeJsonl([$row]);

        $first = (new EmbeddingImportService)->importFile($file, 'colab');
        $this->assertSame(1, $first['created']);

        // Same chunk_id again: must update, not create a second chunk.
        $row['embedding'] = $this->vector(0.6);
        $file2 = $this->writeJsonl([$row]);
        $second = (new EmbeddingImportService)->importFile($file2, 'colab');

        $this->assertSame(1, $second['imported']);
        $this->assertSame(0, $second['created']);
        $this->assertSame(1, LegalChunk::where('external_chunk_id', 'c1')->count());

        $chunk = LegalChunk::where('external_chunk_id', 'c1')->first();
        $this->assertSame(0.6, $chunk->vector[0]);

        $this->assertSame(2, LegalImportBatch::count());

        @unlink($file);
        @unlink($file2);
    }

    public function test_rows_with_wrong_dimension_are_skipped(): void
    {
        $file = $this->writeJsonl([
            [
                'chunk_id'       => 'bad',
                'document_title' => 'Some Act',
                'jurisdiction'   => 'federal',
                'embedding'      => [0.1, 0.2, 0.3], // 3 floats, not 384
            ],
            [
                'chunk_id'       => 'good',
                'document_title' => 'Some Act',
                'jurisdiction'   => 'federal',
                'content'        => 'A provision.',
                'embedding'      => $this->vector(0.4),
            ],
            ['chunk_id' => 'no-embedding'], // skipped: no embedding key
        ]);

        $result = (new EmbeddingImportService)->importFile($file, 'colab');

        $this->assertSame(1, $result['imported']);
        $this->assertSame(2, $result['skipped']);
        $this->assertSame(1, $result['created']);
        $this->assertTrue(LegalChunk::where('external_chunk_id', 'good')->exists());
        $this->assertFalse(LegalChunk::where('external_chunk_id', 'bad')->exists());

        @unlink($file);
    }

    public function test_missing_file_throws(): void
    {
        $this->expectException(\RuntimeException::class);

        (new EmbeddingImportService)->importFile(__DIR__ . '/does-not-exist.jsonl', 'colab');
    }
}
