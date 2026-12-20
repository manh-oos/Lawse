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
        Schema::create('message_citations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('legal_chunk_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->float('relevance_score')->default(0);
            $table->timestamps();

            $table->unique(['message_id', 'legal_chunk_id'], 'message_citations_message_chunk_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('message_citations');
    }
};
