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
 * Pipeline:
 *  1. Classify intent (legal_query vs meta_or_greeting) — bypass RAG for meta
 *  2. Expand legal queries into formal Pakistani legal search terms
 *  3. Retrieve with expanded query (vector + keyword fallback)
 *  4. Validate relevance (grounding check: does the evidence actually answer the question?)
 *  5. Generate grounded AI answer with inline citations + References section
 *  6. Clean one-sentence fallback when evidence is insufficient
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
     * The query intent router (classifies and expands queries).
     */
    protected QueryIntentRouter $queryRouter;

    /**
     * Create the service.
     */
    public function __construct(
        RetrievalService $retrieval,
        CitationValidator $validator,
        VectorRetrievalService $vectorRetrieval,
        LegalAiService $ai,
        QueryIntentRouter $queryRouter
    ) {
        $this->retrieval        = $retrieval;
        $this->validator        = $validator;
        $this->vectorRetrieval  = $vectorRetrieval;
        $this->ai               = $ai;
        $this->queryRouter      = $queryRouter;
    }

    /**
     * Answer a legal question within a conversation.
     *
     * Persists:
     *  - the user's question as a Message
     *  - an assistant Message carrying the AI answer or fallback
     *  - MessageCitation rows for validated supporting chunks
     *
     * @return array{message: Message, citations: Collection<int, MessageCitation>, evidence: Collection<int, array<string, mixed>>, status: string}
     */
    public function ask(Conversation $conversation, string $question): array
    {
        $questionMessage = $conversation->messages()->create([
            'role'    => 'user',
            'content' => $question,
        ]);

        // Step 1: Classify intent — bypass RAG for meta/greeting
        $intent = $this->queryRouter->classify($question);

        if ($intent === QueryIntentRouter::INTENT_META_OR_GREETING) {
            return $this->answerMeta($conversation, $question);
        }

        // Step 2: Expand legal query before retrieval
        $expandedQuery = $this->queryRouter->expandLegalQuery($question);

        // Step 3: Retrieve with expanded query
        $scored = $this->retrieve($conversation, $expandedQuery);

        if ($scored->isEmpty()) {
            return $this->answerNoEvidence($conversation, $question);
        }

        // Step 4: Build evidence with relevance validation
        $evidence = $this->buildEvidence($question, $scored);

        // Filter to only evidence that passes the grounding check (actually answers the question)
        $validEvidence = $evidence->filter(fn (array $row) => $row['valid'] ?? false)->values();

        if ($validEvidence->isEmpty()) {
            return $this->answerInsufficientEvidence($conversation, $question);
        }

        // Step 5: Generate AI answer with grounded citations
        $aiResult = $this->ai->answer($conversation, $question, $validEvidence);

        $answerMessage = $conversation->messages()->create([
            'role'          => 'assistant',
            'content'       => $aiResult !== null ? $aiResult['answer'] : $this->renderFallback($validEvidence),
            'follow_ups'    => [], // Per user request: no follow-up questions
            'answer_status' => Message::ANSWER_STATUSES[1],
        ]);

        $citations = collect();

        if ($aiResult !== null && $aiResult['citations'] !== []) {
            $cited = collect($aiResult['citations'])
                ->filter(fn (int $n) => $validEvidence->has($n))
                ->values();

            foreach ($cited as $key) {
                $row = $validEvidence[$key];
                $citation = $answerMessage->citations()->create([
                    'legal_chunk_id'  => $row['chunk']->id,
                    'relevance_score' => $row['score'],
                ]);
                $citations->push($citation);
            }
        }

        return [
            'message'   => $answerMessage,
            'citations' => $citations,
            'evidence'  => $validEvidence,
            'status'    => Message::ANSWER_STATUSES[1],
        ];
    }

    /**
     * Handle meta/greeting queries without retrieval.
     */
    protected function answerMeta(Conversation $conversation, string $question): array
    {
        $answerMessage = $conversation->messages()->create([
            'role'          => 'assistant',
            'content'       => $this->metaResponse($question),
            'follow_ups'    => [],
            'answer_status' => Message::ANSWER_STATUSES[1],
        ]);

        return [
            'message'   => $answerMessage,
            'citations' => collect(),
            'evidence'  => collect(),
            'status'    => Message::ANSWER_STATUSES[1],
        ];
    }

    /**
     * Generate a brief in-character response for meta/greeting queries.
     */
    protected function metaResponse(string $question): string
    {
        $lower = strtolower(trim($question));

        if (preg_match('/^(hi|hello|hey|salam|assalam|aoa)\b/', $lower)) {
            return "Wa alaikum assalam. I'm Lawse — your Pakistani legal research assistant. Ask me about any provision, penalty, procedure, or right under Pakistani law.";
        }

        if (preg_match('/^(who|what)\s+(are|is)\s+you/i', $lower)) {
            return "I'm Lawse, a legal research assistant for Pakistani law. I retrieve and cite statutes (PPC, CrPC, CPC, Constitution, Ordinances, Acts) so you can verify the law yourself.";
        }

        if (preg_match('/^what\s+(can|do)\s+you/i', $lower)) {
            return "I can look up Pakistani legal provisions — crimes, penalties, procedures, contracts, family law, constitutional rights — and give you the exact sections with citations. Try asking: \"What's the penalty for theft under PPC?\" or \"How do I file an FIR?\"";
        }

        if (preg_match('/^help/i', $lower)) {
            return "Just ask a legal question in plain language — e.g., \"My phone was stolen, what law applies?\" — and I'll find the relevant Pakistani statutes with section numbers and citations.";
        }

        if (preg_match('/^(thanks?|thank\s+you)\b/', $lower)) {
            return "You're welcome. Ask away whenever you need a provision.";
        }

        if (preg_match('/^bye\b/', $lower)) {
            return "Allah hafiz. Stay within the law.";
        }

        return "I'm Lawse — ask me about Pakistani law and I'll cite the exact provisions.";
    }

    /**
     * Handle case where no evidence was found at all.
     */
    protected function answerNoEvidence(Conversation $conversation, string $question): array
    {
        $answerMessage = $conversation->messages()->create([
            'role'          => 'assistant',
            'content'       => 'I couldn\'t find any relevant provisions in the indexed Pakistani statutes for this question. Try rephrasing with specific legal terms (e.g., "PPC 379 theft", "CrPC 154 FIR") or ask about a related topic.',
            'follow_ups'    => [],
            'answer_status' => Message::ANSWER_STATUSES[0],
        ]);

        return [
            'message'   => $answerMessage,
            'citations' => collect(),
            'evidence'  => collect(),
            'status'    => Message::ANSWER_STATUSES[0],
        ];
    }

    /**
     * Handle case where evidence exists but fails relevance/grounding check.
     */
    protected function answerInsufficientEvidence(Conversation $conversation, string $question): array
    {
        $answerMessage = $conversation->messages()->create([
            'role'          => 'assistant',
            'content'       => 'The retrieved provisions don\'t directly answer your question — they mention related terms but not the specific rule you need. Try rephrasing with the exact legal concept or statute section.',
            'follow_ups'    => [],
            'answer_status' => Message::ANSWER_STATUSES[0],
        ]);

        return [
            'message'   => $answerMessage,
            'citations' => collect(),
            'evidence'  => collect(),
            'status'    => Message::ANSWER_STATUSES[0],
        ];
    }

    /**
     * Retrieve chunks, using the vector engine when it is enabled and
     * usable; keyword retrieval remains the default and the fallback
     * until the imported e5-small corpus has been validated.
     *
     * @return Collection<int, array{chunk: LegalChunk, score: float}>
     */
    protected function retrieve(Conversation $conversation, string $query): Collection
    {
        if ($this->vectorRetrieval->isAvailable()) {
            $scored = $this->vectorRetrieval->retrieve(
                $query,
                $conversation->jurisdiction
            );

            if (! $scored->isEmpty()) {
                return $scored;
            }

            // Vector engine produced nothing usable (no candidates above
            // threshold, or the endpoint missed): fall back so the
            // conversation still answers.
        }

        $chunks = $this->retrieval->retrieve($query, $conversation->jurisdiction);

        return $chunks->map(fn (LegalChunk $chunk) => [
            'chunk' => $chunk,
            'score' => $this->retrieval->score($chunk, $query),
        ])->values();
    }

    /**
     * Attach document context to each engine-scored chunk.
     * Validates that the chunk actually answers the question (not just keyword overlap).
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
     * Render a clean fallback when AI is unavailable but evidence exists.
     * One sentence + conditional References (only if we have validated citations).
     */
    protected function renderFallback(Collection $evidence): string
    {
        $first = $evidence->first();
        if (! $first) {
            return 'No relevant provisions found.';
        }

        $doc = $first['document'];
        $chunk = $first['chunk'];

        $ref = sprintf(
            "%s — %s%s",
            $doc?->title ?? 'Unknown document',
            $chunk->heading ? "{$chunk->heading}" : 'relevant section',
            $chunk->section_number ? " ({$chunk->section_number})" : ''
        );

        return "Based on the indexed statutes, the most relevant provision is: {$ref}. Treat this as research support, not legal advice.";
    }

    /**
     * Render evidence as plain text suitable for storage (legacy fallback).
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
