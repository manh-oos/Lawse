<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Assistant messages can now carry AI-suggested follow-up
     * questions (a JSON list of strings), shown as tappable
     * suggestions in the chat interface.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->json('follow_ups')->nullable()->after('answer_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('follow_ups');
        });
    }
};
