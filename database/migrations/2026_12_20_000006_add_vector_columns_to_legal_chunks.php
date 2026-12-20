<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds the vector-search storage used by the Colab-generated
     * multilingual-e5-small embeddings:
     *
     *  - legal_chunks.external_chunk_id: the stable ID assigned to each
     *    chunk by the external embedding pipeline, used to make vector
     *    imports idempotent.
     *  - legal_chunks.vector: a JSON array of 384 floats (one row per
     *    chunk). Kept in the database on purpose: no external vector
     *    service is introduced, and cosine similarity is computed in
     *    PHP over a bounded candidate set.
     *  - legal_chunks.vector_model: the embedding model that produced the
     *    vector, so mixed-model data is detectable and never blended.
     *  - legal_import_batches: one row per batch of the Colab export,
     *    recording provenance, row counts and completion status.
     */
    public function up(): void
    {
        Schema::table('legal_chunks', function (Blueprint $table) {
            $table->string('external_chunk_id')->nullable()->after('legal_document_id');
            $table->unique('external_chunk_id');
            $table->json('vector')->nullable()->after('embedding');
            $table->string('vector_model')->nullable()->after('vector');
        });

        Schema::create('legal_import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('source');
            $table->string('file_path')->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('imported_rows')->default(0);
            $table->string('status')->default('pending');
            $table->json('meta')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('legal_chunks', function (Blueprint $table) {
            $table->dropUnique(['external_chunk_id']);
            $table->dropColumn(['external_chunk_id', 'vector', 'vector_model']);
        });

        Schema::dropIfExists('legal_import_batches');
    }
};
