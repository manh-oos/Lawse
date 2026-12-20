<?php

/**
 * Live smoke test: E5 embedding -> Pinecone retrieval -> Gemini grounding.
 * Prints only match metadata and the generated answer — never key values.
 */

require __DIR__.'/vendor/autoload.php';

$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Conversation;
use App\Services\E5EmbeddingService;
use App\Services\LegalAnswerService;
use App\Services\VectorRetrievalService;
use Illuminate\Support\Str;

$question = 'What are the rights of a tenant under the Punjab Rent Control Ordinance?';

echo "=== 1. Vector engine availability ===\n";
$embeddings = new E5EmbeddingService();
$vector = new VectorRetrievalService($embeddings);
echo 'embeddings available: '.($embeddings->available() ? 'yes' : 'NO')." ($ (config endpoint host only) \n";
echo 'vector engine available: '.($vector->isAvailable() ? 'yes' : 'NO')."\n";
echo 'pinecone host set: '.(filled(config('lawse.pinecone.host')) ? 'yes' : 'NO')."\n";

echo "\n=== 2. Pinecone top matches ===\n";
$rows = $vector->retrieve($question, 'punjab', 5);
echo 'matches returned: '.count($rows)."\n";
foreach ($rows as $i => $row) {
    $chunk = $row['chunk'];
    $doc = $row['document'];
    printf(
        "%d) score %.3f | %s | section %s | %s\n",
        $i + 1,
        $row['score'],
        $doc->title,
        $chunk->section_number ?? '-',
        $chunk->heading ?? '(no heading)'
    );
}

echo "\n=== 3. Gemini grounded answer ===\n";
$conversation = Conversation::create([
    'session_id' => 'smoke-'.Str::uuid()->toString(),
    'language'   => 'en',
    'jurisdiction' => 'punjab',
]);

$answers = app(LegalAnswerService::class);
$started = microtime(true);
$result = $answers->ask($conversation, $question);
$elapsed = round(microtime(true) - $started, 1);

echo "status: {$result['status']} ({$elapsed}s)\n";
echo "citations: ".count($result['citations'])."\n";
echo "follow-ups: ".implode(' | ', $result['follow_ups'] ?: ['(none)'])."\n";
echo "answer:\n{$result['message']->content}\n";

$conversation->delete();
echo "\nsmoke conversation cleaned up.\n";
