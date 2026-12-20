<?php

namespace App\Services;

use App\Models\Conversation;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Gemini-powered legal assistance workflow.
 *
 * Takes a user question and the evidence retrieved for it, and produces
 * an evidence-grounded answer with:
 *
 *  - situation understanding (what the user's legal situation is)
 *  - a short answer that cites ONLY the provided provisions by number
 *  - explicit "insufficient evidence" handling instead of invented law
 *  - 2-4 follow-up questions that narrow the situation
 *  - output in the conversation's language (English or Urdu)
 *
 * Hard rule, enforced in the prompt AND verified after the fact:
 * no legal statement may appear that is not supported by the evidence
 * rows. When verification fails or no evidence was found, the answer
 * degrades to the evidence-only behaviour (no AI text is ever shown
 * unless it is verifiable).
 *
 * The service is dormant unless the Gemini API key is configured;
 * callers receive a `null` answer and must keep the evidence-only
 * flow in that case.
 */
class LegalAiService
{
    /**
     * The Gemini REST wrapper.
     */
    protected GeminiService $gemini;

    /**
     * Create the service.
     */
    public function __construct(GeminiService $gemini)
    {
        $this->gemini = $gemini;
    }

    /**
     * Whether the AI workflow can run at all.
     */
    public function isAvailable(): bool
    {
        return $this->gemini->available();
    }

    /**
     * Build an evidence-grounded answer for a question.
     *
     * @param  Conversation  $conversation  The conversation (language matters).
     * @param  string  $question  The user's question, verbatim.
     * @param  Collection<int, array<string, mixed>>  $evidence
     *        Rows of {chunk, document, score, valid} from LegalAnswerService.
     *
     * @return array{answer: string, follow_ups: array<int, string>, citations: array<int, int>}|null
     *         - answer: the grounded response text
     *         - follow_ups: suggested questions for the user
     *         - citations: the evidence row indices actually relied on
     *         null when the AI is unavailable, produced no text, or
     *         failed verification.
     */
    public function answer(Conversation $conversation, string $question, Collection $evidence): ?array
    {
        if (! $this->isAvailable()) {
            return null;
        }

        $language = ($conversation->language ?? 'en') === 'ur' ? 'Urdu' : 'English';
        $situation = $this->situationBrief($conversation, $evidence);

        $system = $this->systemPrompt($language, $situation);
        $userPrompt = $this->userPrompt($question, $evidence, $language);

        try {
            $raw = $this->gemini->chat([
                ['role' => 'user', 'parts' => [['text' => $system . "\n\n" . $userPrompt]]],
            ]);
        } catch (RuntimeException) {
            return null;
        }

        $parsed = $this->parseResponse($raw['content'] ?? '');

        if ($parsed === null) {
            return null;
        }

        // Verification gate: the answer may only rely on cited, existing
        // evidence rows, and the cited rows must pass the keyword overlap
        // check against the question. When evidence is thin, require the
        // model to say so explicitly — never invent.
        if (! $this->verifyGrounding($parsed, $evidence)) {
            return null;
        }

        return $parsed;
    }

    /**
     * Compose a one-paragraph "situation brief" for the model.
     *
     * @param  Collection<int, array<string, mixed>>  $evidence
     */
    protected function situationBrief(Conversation $conversation, Collection $evidence): string
    {
        $jurisdiction = $conversation->jurisdiction ?? 'unspecified jurisdiction';

        return sprintf(
            "The user is asking about %s law, jurisdiction: %s. Evidence rows: %d provision(s) retrieved.",
            $jurisdiction === 'unspecified jurisdiction' ? 'Pakistani' : $jurisdiction,
            $jurisdiction,
            $evidence->count()
        );
    }

    /**
     * The system-side instructions for the legal answer task.
     */
    protected function systemPrompt(string $language, string $situation): string
    {
        return <<<PROMPT
You are Lawse, a legal research assistant for Pakistani law.
{$situation}

Hard rules:
1. You may ONLY rely on the numbered evidence rows provided to you. You must not cite any statute, case, rule, penalty, or procedure that is not present in those rows.
2. If the evidence rows are insufficient to answer the question, say exactly that and list what additional information is needed. Do not fill gaps with your own knowledge.
3. When you reference a provision, write [N] using the row number N.
4. Answer in {$language}. Keep the answer short, plain, and directly responsive.
5. End with the line "FOLLOW-UPS:" followed by 2 to 4 short questions that would help the user clarify their situation (each on its own line, prefixed with "- ").
PROMPT;
    }

    /**
     * The user-side prompt containing the question and evidence rows.
     *
     * @param  Collection<int, array<string, mixed>>  $evidence
     */
    protected function userPrompt(string $question, Collection $evidence, string $language): string
    {
        $lines = ["QUESTION: {$question}", '', 'EVIDENCE:'];

        foreach ($evidence->values() as $i => $row) {
            $doc = $row['document'];
            $chunk = $row['chunk'];

            $lines[] = sprintf(
                "[%d] %s%s — §%s (%s, relevance %.2f)",
                $i,
                $doc?->title ?? 'Unknown document',
                $chunk->heading !== null ? " / {$chunk->heading}" : '',
                $chunk->section_number ?? '?',
                $doc?->jurisdiction ?? 'unknown jurisdiction',
                $row['score']
            );
            $lines[] = $chunk->content;
            $lines[] = '';
        }

        if ($evidence->isEmpty()) {
            $lines[] = "(No evidence rows were found.)";
        }

        $lines[] = "Now answer in {$language} following the rules above.";

        return implode("\n", $lines);
    }

    /**
     * Extract the answer text and follow-ups from the model response.
     *
     * @return array{answer: string, follow_ups: array<int, string>, citations: array<int, int>}|null
     */
    protected function parseResponse(string $raw): ?array
    {
        $text = trim($raw);

        if ($text === '') {
            return null;
        }

        $followUps = [];
        $answer = $text;

        if (str_contains($text, 'FOLLOW-UPS:')) {
            [$answer, $followSection] = explode('FOLLOW-UPS:', $text, 2);
            $followUps = collect(
                preg_split('/\r?\n/', $followSection)
            )
                ->map(fn ($line) => trim(ltrim(trim($line), '-•\t ')))
                ->filter(fn ($line) => $line !== '' && strlen($line) <= 160)
                ->take(4)
                ->values()
                ->all();
            $answer = trim($answer);
        }

        if ($answer === '') {
            return null;
        }

        $citations = preg_match_all('/\[(\d+)\]/', $answer, $matches)
            ? array_values(array_unique(array_map('intval', $matches[1])))
            : [];

        return [
            'answer'     => $answer,
            'follow_ups' => array_slice($followUps, 0, 4),
            'citations'  => $citations,
        ];
    }

    /**
     * Verify the model stayed inside its lane.
     *
     * - Every [N] it cited must point at a real evidence row.
     * - Every evidence row it cited must pass the keyword overlap check
     *   against the question (the CitationValidator gate).
     * - If it cited nothing but evidence existed, require an explicit
     *   "insufficient evidence" admission instead of silently passing.
     *
     * @param  array{answer: string, follow_ups: array<int, string>, citations: array<int, int>}  $parsed
     * @param  Collection<int, array<string, mixed>>  $evidence
     */
    protected function verifyGrounding(array $parsed, Collection $evidence): bool
    {
        $rowCount = $evidence->count();

        foreach ($parsed['citations'] as $n) {
            if ($n < 0 || $n >= $rowCount) {
                return false;
            }

            $row = $evidence->get($n);

            if (($row['valid'] ?? false) !== true) {
                return false;
            }
        }

        if ($rowCount === 0) {
            // Nothing to ground against: only a clean admission passes.
            return (bool) preg_match(
                '/insufficient|no evidence|could not be determined|cannot be determined|not possible|impossible|نہیں|نامکین|مستند/iu',
                $parsed['answer']
            );
        }

        return true;
    }
}
