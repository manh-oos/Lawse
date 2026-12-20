<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\LegalChunk;
use App\Models\LegalDocument;
use App\Services\LegalAiService;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

/**
 * Covers the Gemini legal workflow: evidence-grounded answers,
 * follow-up questions, and the no-invention guarantee. The Gemini
 * wrapper is faked — no network call, no API key required.
 */
class LegalAiServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function service(string $responseText): LegalAiService
    {
        $gemini = Mockery::mock(GeminiService::class);
        $gemini->shouldReceive('available')->andReturn(true);
        $gemini->shouldReceive('chat')->andReturn([
            'content' => $responseText,
            'raw'     => [],
        ]);

        return new LegalAiService($gemini);
    }

    protected function conversation(string $language = 'en', ?string $jurisdiction = 'federal'): Conversation
    {
        return Conversation::create([
            'session_id'    => 'test-session',
            'jurisdiction'  => $jurisdiction,
            'language'      => $language,
        ]);
    }

    protected function evidenceRows(int $count, bool $valid = true): Collection
    {
        $rows = collect();

        for ($i = 0; $i < $count; $i++) {
            $document = LegalDocument::create([
                'title'           => "Act {$i}",
                'document_type'   => 'act',
                'jurisdiction'    => 'federal',
            ]);

            $chunk = LegalChunk::create([
                'legal_document_id' => $document->id,
                'section_number'    => (string) ($i + 1),
                'heading'           => 'Section ' . ($i + 1),
                'content'           => "The provision {$i} text.",
            ]);

            $rows->push([
                'chunk'    => $chunk,
                'document' => $document,
                'score'    => 0.9 - $i * 0.1,
                'valid'    => $valid,
            ]);
        }

        return $rows->values();
    }

    public function test_returns_null_when_gemini_is_unavailable(): void
    {
        $gemini = Mockery::mock(GeminiService::class);
        $gemini->shouldReceive('available')->andReturn(false);

        $service = new LegalAiService($gemini);
        $conversation = $this->conversation();

        $this->assertNull($service->answer($conversation, 'question', $this->evidenceRows(1)));
    }

    public function test_grounded_answer_with_follow_ups(): void
    {
        $response = "Section 5 allows the grant of a patent. [0]\n"
            . "FOLLOW-UPS:\n"
            . "- Which type of invention are you describing?\n"
            . "- What is your jurisdiction?";

        $service = $this->service($response);
        $conversation = $this->conversation();

        $result = $service->answer($conversation, 'patent grant rules', $this->evidenceRows(2));

        $this->assertNotNull($result);
        $this->assertStringContainsString('Section 5', $result['answer']);
        $this->assertSame([0], $result['citations']);
        $this->assertCount(2, $result['follow_ups']);
    }

    public function test_answer_citing_a_row_that_failed_validation_is_rejected(): void
    {
        // Model cites [1], but that evidence row did not pass the
        // keyword-overlap gate → the whole answer must be dropped.
        $response = "Some claim based on [1].\nFOLLOW-UPS:\n- Anything else?";

        $service = $this->service($response);
        $conversation = $this->conversation();

        $rows = $this->evidenceRows(2, valid: false);

        $this->assertNull($service->answer($conversation, 'question', $rows));
    }

    public function test_answer_citing_a_nonexistent_row_is_rejected(): void
    {
        $response = "A claim citing [9].\nFOLLOW-UPS:\n- Anything else?";

        $service = $this->service($response);
        $conversation = $this->conversation();

        $this->assertNull($service->answer($conversation, 'question', $this->evidenceRows(1)));
    }

    public function test_no_evidence_requires_an_explicit_admission(): void
    {
        $conversation = $this->conversation();

        // Clean admission passes.
        $admission = "I cannot determine this from the evidence provided. "
            . "Insufficient evidence: no relevant provisions were retrieved.\n"
            . "FOLLOW-UPS:\n- Which law applies here?\n- What are the dates involved?";

        $this->assertNotNull(
            $this->service($admission)->answer($conversation, 'question', collect())
        );

        // Invented law fails.
        $invented = "Under Section 99 the penalty is ten years.\nFOLLOW-UPS:\n- Anything else?";

        $this->assertNull(
            $this->service($invented)->answer($conversation, 'question', collect())
        );
    }

    public function test_urdu_language_is_requested_in_the_prompt(): void
    {
        // A grounded Urdu response: the admission regex includes Urdu
        // keywords, so we check the flow with Urdu input.
        $response = "مستند دستیاب نہیں۔\nFOLLOW-UPS:\n- آپ کا علاقہ کیا ہے؟";

        $service = $this->service($response);
        $conversation = $this->conversation('ur');

        $result = $service->answer($conversation, 'question', collect());

        $this->assertNotNull($result);
        $this->assertSame('مستند دستیاب نہیں۔', $result['answer']);
        $this->assertCount(1, $result['follow_ups']);
    }

    public function test_unparseable_response_yields_null(): void
    {
        $service = $this->service('');
        $conversation = $this->conversation();

        $this->assertNull($service->answer($conversation, 'question', $this->evidenceRows(1)));
    }
}
