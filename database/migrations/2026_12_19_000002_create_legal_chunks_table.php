<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('legal_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legal_document_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->string('section_number')->nullable();
            $table->string('heading')->nullable();
            $table->longText('content');
            $table->json('embedding')->nullable();
            $table->unsignedInteger('chunk_index')->default(0);
            $table->timestamps();

            $table->index(['legal_document_id', 'chunk_index']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('legal_chunks');
    }
};
