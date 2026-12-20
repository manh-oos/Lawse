<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\LegalChunk;
use App\Models\Message;
use App\Models\MessageCitation;
use Illuminate\Support\Collection;

/**
 * Orchestrates a legal question within a conversation.
 *
 * Foundation stage: the service records the question, retrieves the
 * most relevant provisions, stores the evidence with real citations,
 * and surfaces the evidence itself ("evidence before answers").
 * AI-generated reasoning is intentionally NOT produced here yet; the
 * retrieval + citation pipeline is ready for that step.
 */
class LegalAnswerService
{
    /**
     * The chunk retrieval engine.
     */
    protected RetrievalService $retrieval;

    /**
     * The citation checker.
     */
    protected CitationValidator $validator;

    /**
     * The vector retrieval engine (may be disabled).
     */
    protected VectorRetrievalService $vectorRetrieval;

    /**
     * The Gemini-powered legal workflow (dormant until a key is set).
     */
    protected LegalAiService $ai;

    /**
     * Create the service.
     */
    public function __construct(
        RetrievalService $retrieval,
        CitationValidator $validator,
        VectorRetrievalService $vectorRetrieval,
        LegalAiService $ai
    ) {
        $this->retrieval        = $retrieval;
        $this->validator        = $validator;
        $this->vectorRetrieval  = $vectorRetrieval;
        $this->ai               = $ai;
    }

    /**
     * Answer a legal question within a conversation.
     *
     * Persists:
     *  - the user's question as a Message
     *  - an assistant Message carrying the retrieved evidence
     *  - MessageCitation rows for each supporting chunk
     *
     * @return array{message: Message, citations: Collection<int, MessageCitation>, evidence: Collection<int, array<string, mixed>>, status: string}
     */
    public function ask(Conversation $conversation, string $question): array
    {
        $questionMessage = $conversation->messages()->create([
            'role'    => 'user',
            'content' => $question,
        ]);

        $scored = $this->retrieve($conversation, $question);

        if ($scored->isEmpty()) {
            $answerMessage = $conversation->messages()->create([
                'role'          => 'assistant',
                'content'       => 'No relevant provisions were found in the lawse corpus for this question yet. The applicable statutes may not be indexed — please rephrase or try a related provision, and treat any answer as research support, not legal advice.',
                'answer_status' => Message::ANSWER_STATUSES[0],
            ]);

            return [
                'message'   => $answerMessage,
                'citations' => collect(),
                'evidence'  => collect(),
                'status'    => Message::ANSWER_STATUSES[0],
            ];
        }

        $evidence = $this->buildEvidence($question, $scored);

        // Gemini workflow (dormant until a key is configured). When it
        // returns a grounded answer, that text becomes the message body
        // and its follow-up questions are persisted on the message;
        // otherwise the evidence rendering below is shown.
        $aiResult = $this->ai->answer($conversation, $question, $evidence);

        $answerMessage = $conversation->messages()->create([
            'role'          => 'assistant',
            'content'       => $aiResult !== null ? $aiResult['answer'] : $this->renderEvidence($evidence),
            'follow_ups'    => $aiResult !== null ? $aiResult['follow_ups'] : [],
            'answer_status' => Message::ANSWER_STATUSES[1],
        ]);

        $citations = collect();

        // The AI answer may rely on a subset of the evidence rows (the
        // [N] markers it wrote). Cite exactly those; the no-AI fallback
        // keeps the full evidence pool.
        $cited = $aiResult !== null && $aiResult['citations'] !== []
            ? collect($aiResult['citations'])
                ->filter(fn (int $n) => $evidence->has($n) && ($evidence[$n]['valid'] ?? false))
            : $evidence->keys();

        foreach ($cited as $key) {
            $row = $evidence[$key];

            $citation = $answerMessage->citations()->create([
                'legal_chunk_id'  => $row['chunk']->id,
                'relevance_score' => $row['score'],
            ]);
            $citations->push($citation);
        }

        return [
            'message'   => $answerMessage,
            'citations' => $citations,
            'evidence'  => $evidence,
            'status'    => Message::ANSWER_STATUSES[1],
        ];
    }

    /**
     * Retrieve chunks, using the vector engine when it is enabled and
     * usable; keyword retrieval remains the default and the fallback
     * until the imported e5-small corpus has been validated.
     *
     * @return Collection<int, array{chunk: LegalChunk, score: float}>
     */
    protected function retrieve(Conversation $conversation, string $question): Collection
    {
        if ($this->vectorRetrieval->isAvailable()) {
            $scored = $this->vectorRetrieval->retrieve(
                $question,
                $conversation->jurisdiction
            );

            if (! $scored->isEmpty()) {
                return $scored;
            }

            // Vector engine produced nothing usable (no candidates above
            // threshold, or the endpoint missed): fall back so the
            // conversation still answers.
        }

        $chunks = $this->retrieval->retrieve($question, $conversation->jurisdiction);

        return $chunks->map(fn (LegalChunk $chunk) => [
            'chunk' => $chunk,
            'score' => $this->retrieval->score($chunk, $question),
        ])->values();
    }

    /**
     * Attach document context to each engine-scored chunk.
     *
     * @param  Collection<int, array{chunk: LegalChunk, score: float}>  $scored
     * @return Collection<int, array{chunk: LegalChunk, document: mixed, score: float, valid: bool}>
     */
    protected function buildEvidence(string $question, Collection $scored): Collection
    {
        return $scored->map(function (array $row) use ($question) {
            $chunk = $row['chunk'];

            return [
                'chunk'    => $chunk,
                'document' => $chunk->document,
                'score'    => round((float) $row['score'], 4),
                'valid'    => $this->validator->validate($question, $chunk),
            ];
        });
    }

    /**
     * Render evidence as plain text suitable for storage.
     */
    protected function renderEvidence(Collection $evidence): string
    {
        $lines = ["Relevant provisions:"];

        foreach ($evidence as $row) {
            $doc = $row['document'];
            $chunk = $row['chunk'];

            $label = sprintf(
                "[%d] %s — %s%s",
                $row['score'] * 100,
                $doc?->title ?? 'Unknown document',
                $chunk->heading ? "{$chunk->heading}" : '(untitled section)',
                $chunk->section_number ? " ({$chunk->section_number})" : ''
            );

            $lines[] = "{$label}\n{$chunk->content}";
        }

        return implode("\n\n", $lines);
    }
}
