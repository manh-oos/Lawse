<?php

namespace App\Services;

/**
 * Classifies an incoming user query into an intent category so the
 * pipeline can short-circuit RAG for meta/greeting queries and
 * expand legal queries before retrieval.
 *
 * Uses a single fast Gemini call with a strict few-shot prompt.
 * Falls back to a simple keyword heuristic if the AI is unavailable.
 */
class QueryIntentRouter
{
    /**
     * Possible intent classifications.
     */
    public const INTENT_LEGAL_QUERY      = 'legal_query';
    public const INTENT_META_OR_GREETING = 'meta_or_greeting';

    /**
     * The Gemini service for classification.
     */
    protected GeminiService $gemini;

    /**
     * Whether the router is enabled (key configured).
     */
    protected bool $enabled;

    /**
     * Create the router.
     */
    public function __construct(GeminiService $gemini)
    {
        $this->gemini = $gemini;
        $this->enabled = $gemini->available();
    }

    /**
     * Classify the query.
     *
     * @return string One of INTENT_LEGAL_QUERY or INTENT_META_OR_GREETING
     */
    public function classify(string $query): string
    {
        if (! $this->enabled) {
            return $this->fallbackClassify($query);
        }

        try {
            $raw = $this->gemini->chat([
                ['role' => 'user', 'parts' => [['text' => $this->classificationPrompt($query)]]],
            ], 0.0);

            $classification = trim(strtolower($raw['content'] ?? ''));

            // Strict validation: only accept the two exact labels
            if ($classification === self::INTENT_LEGAL_QUERY || $classification === self::INTENT_META_OR_GREETING) {
                return $classification;
            }

            // Model returned something unexpected → fallback
            return $this->fallbackClassify($query);
        } catch (\Throwable) {
            return $this->fallbackClassify($query);
        }
    }

    /**
     * If the query is a legal query, expand it into formal Pakistani
     * legal terminology + statutory keywords for better retrieval.
     *
     * @return string The expanded query (or original if expansion fails/unavailable)
     */
    public function expandLegalQuery(string $query): string
    {
        if (! $this->enabled) {
            return $query;
        }

        try {
            $raw = $this->gemini->chat([
                ['role' => 'user', 'parts' => [['text' => $this->expansionPrompt($query)]]],
            ], 0.0);

            $expanded = trim($raw['content'] ?? '');

            // Basic sanity: expansion should be longer and not just echo
            if ($expanded !== '' && strlen($expanded) > strlen($query) && ! str_contains(strtolower($expanded), 'error')) {
                return $expanded;
            }

            return $query;
        } catch (\Throwable) {
            return $query;
        }
    }

    /**
     * Build the strict classification prompt.
     */
    protected function classificationPrompt(string $query): string
    {
        return <<<PROMPT
You are a query classifier for Lawse, a Pakistani legal research assistant.

Classify the user's input as EXACTLY ONE of these two labels (no extra text):

- legal_query          → user is asking about Pakistani law, rights, penalties, procedures, contracts, criminal/civil/family law, constitutional provisions, etc.
- meta_or_greeting     → user says hello, asks who/what you are, asks for help using the tool, or makes chit-chat

User input: "{$query}"

Respond with only: legal_query OR meta_or_greeting
PROMPT;
    }

    /**
     * Build the legal query expansion prompt.
     */
    protected function expansionPrompt(string $query): string
    {
        return <<<PROMPT
You are a legal query rewriter for Lawse, a Pakistani legal research assistant.

The user asked a question in casual/everyday language. Rewrite it into a search query that will retrieve the MOST RELEVANT Pakistani legal provisions (statutes, sections, ordinances, rules).

Rules:
- Output ONLY the expanded search query. No explanations, no formatting.
- Include: relevant statute names (PPC, CrPC, CPC, Constitution, specific Ordinances/Acts), section numbers where known, legal keywords (cognizable, non-bailable, FIR, tazir, hadd, hudood, etc.), and formal legal terminology.
- Map casual phrasing to legal concepts: "phone stolen" → "theft PPC Section 379 robbery snatching PPC Section 392 mobile phone cognizable offence FIR CrPC Section 154"; "fired from job" → "termination dismissal Labour Laws Industrial Relations Act unfair labour practice"; "landlord won't return deposit" → "security deposit tenancy Rent Restriction Ordinance recovery suit".
- Keep it as a single search query string (not a list).

User question: "{$query}"

Expanded search query:
PROMPT;
    }

    /**
     * Fallback heuristic when AI is unavailable.
     */
    protected function fallbackClassify(string $query): string
    {
        $lower = strtolower(trim($query));

        // Greeting / meta patterns
        $metaPatterns = [
            '/^(hi|hello|hey|salam|assalam|aoa)\b/',
            '/^(who|what)\s+(are|is)\s+you/i',
            '/^what\s+(can|do)\s+you/i',
            '/^help/i',
            '/^thanks?\b/',
            '/^thank\s+you/i',
            '/^bye\b/',
            '/^good\s+(morning|evening|night)/i',
        ];

        foreach ($metaPatterns as $pattern) {
            if (preg_match($pattern, $lower)) {
                return self::INTENT_META_OR_GREETING;
            }
        }

        return self::INTENT_LEGAL_QUERY;
    }
}