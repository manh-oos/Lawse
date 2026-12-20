<?php

namespace App\Console\Commands;

use App\Services\EmbeddingImportService;
use Illuminate\Console\Command;

/**
 * Import a Colab-generated e5-small embedding export.
 *
 * Usage:
 *   php artisan lawse:import-embeddings path/to/export.jsonl \
 *       --source="colab" [--verification-status=verified]
 *
 * The file is JSONL: one JSON object per line with the keys
 *   chunk_id, document_title, content, source, jurisdiction,
 *   verification_status, chunk_index, embedding (384 floats).
 *
 * The import is idempotent and transactional in small batches;
 * re-running it only refreshes vectors the file actually carries.
 */
class ImportEmbeddingsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'lawse:import-embeddings
                            {file : Path to the JSONL export file}
                            {--source=colab : Provenance label recorded on the import batch}
                            {--verification-status= : Apply this document verification status to every imported document}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import Colab-generated e5-small embeddings (384-dim) into legal_chunks, in bounded transactional batches';

    /**
     * Execute the command.
     */
    public function handle(EmbeddingImportService $import): int
    {
        $file = (string) $this->argument('file');

        if (! is_file($file)) {
            $this->error("File not found: {$file}");
            return self::FAILURE;
        }

        $meta = [];

        if ($status = $this->option('verification-status')) {
            $meta['forced_verification_status'] = $status;
        }

        $this->info("Importing {$file} ...");

        try {
            $result = $import->importFile($file, (string) $this->option('source'), $meta);
        } catch (\RuntimeException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        }

        $this->info(sprintf(
            'Done. batch #%d: %d imported, %d created, %d skipped.',
            $result['batch']->id,
            $result['imported'],
            $result['created'],
            $result['skipped']
        ));

        return self::SUCCESS;
    }
}
