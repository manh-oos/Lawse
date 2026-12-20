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
        Schema::create('legal_documents', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('document_type')->index();
            $table->string('jurisdiction')->index();
            $table->string('issuing_authority')->nullable();
            $table->string('source_url')->nullable();
            $table->string('file_path')->nullable();
            $table->date('version_date')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('verification_status')->default('unverified');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('legal_documents');
    }
};
