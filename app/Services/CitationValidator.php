<?php

namespace App\Services;

use App\Models\LegalChunk;
use App\Support\LawseText;
use App\Models\MessageCitation;

/**
 * Validates that a proposed citation actually supports the answer.
 *
 * Stricter relevance check: the chunk must contain the ANSWER to the question,
 * not just share keywords. For example, "my phone is stolen" needs provisions
 * about theft reporting/FIR procedures (CrPC 154, PPC 379), not just the
 * definition of stolen property (PPC 410).
 */
class CitationValidator
{
    /**
     * Minimum overlap ratio required for a citation to be considered valid.
     * Raised from 0.1 to require more substantive overlap.
     */
    protected float $threshold = 0.2;

    /**
     * Legal answer-indicating terms that suggest a provision contains
     * the actual rule/remedy/procedure (not just a definition).
     */
    protected array $answerIndicators = [
        'punish', 'penalty', 'penalties', 'punishment', 'sentence',
        'imprison', 'fine', 'liable', 'offence', 'crime',
        'procedure', 'proceed', 'file', 'register', 'report',
        'fir', 'complaint', 'application', 'petition', 'suit',
        'recover', 'recovery', 'claim', 'remedy', 'relief',
        'right', 'entitle', 'entitlement', 'power', 'authority',
        'shall', 'must', 'may', 'duty', 'obligation',
        'section', 'article', 'clause', 'rule', 'regulation',
        'cognizable', 'non-bailable', 'bailable', 'warrant',
        'arrest', 'investigation', 'inquiry', 'trial',
        'appeal', 'revision', 'review', 'bail',
        'compensation', 'damages', 'restitution',
        'divorce', 'khula', 'talaq', 'maintenance', 'dower',
        'inheritance', 'succession', 'will', 'waqf',
        'contract', 'agreement', 'breach', 'specific performance',
        'injunction', 'declaration', 'possession', 'title',
    ];

    /**
     * Check whether the cited chunk substantively answers the question.
     *
     * @return bool True if the citation passes validation.
     */
    public function validate(string $question, LegalChunk $chunk): bool
    {
        if (trim($question) === '' || trim($chunk->content) === '') {
            return false;
        }

        $questionTerms = $this->extractKeyTerms($question);
        $chunkTerms    = $this->extractKeyTerms($chunk->content);

        if (empty($questionTerms) || empty($chunkTerms)) {
            return false;
        }

        // 1. Keyword overlap (must meet threshold)
        $overlap = count(array_intersect($questionTerms, $chunkTerms));
        $ratio   = $overlap / count($questionTerms);

        if ($ratio < $this->threshold) {
            return false;
        }

        // 2. Stricter check: chunk must contain answer-indicating legal terms
        // This filters out definitions that merely share keywords
        $hasAnswerIndicator = false;
        foreach ($this->answerIndicators as $indicator) {
            if (stripos($chunk->content, $indicator) !== false) {
                $hasAnswerIndicator = true;
                break;
            }
        }

        // For definition-only queries (e.g., "what is theft"), allow without answer indicators
        $isDefinitionQuery = $this->isDefinitionQuery($question);

        return $hasAnswerIndicator || $isDefinitionQuery;
    }

    /**
     * Check if the question is asking for a definition (allows definition-only provisions).
     */
    protected function isDefinitionQuery(string $question): bool
    {
        $lower = strtolower($question);
        $definitionPatterns = [
            '/^what\s+is\b/',
            '/^define\b/',
            '/^meaning\s+of\b/',
            '/^definition\s+of\b/',
            '/^explain\b/',
        ];

        foreach ($definitionPatterns as $pattern) {
            if (preg_match($pattern, $lower)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Score the citation (0-1) rather than just pass/fail.
     */
    public function score(string $question, LegalChunk $chunk): float
    {
        if (trim($question) === '' || trim($chunk->content) === '') {
            return 0.0;
        }

        $questionTerms = $this->extractKeyTerms($question);
        $chunkTerms    = $this->extractKeyTerms($chunk->content);

        if (empty($questionTerms) || empty($chunkTerms)) {
            return 0.0;
        }

        $overlap = count(array_intersect($questionTerms, $chunkTerms));
        $baseScore = $overlap / count($questionTerms);

        // Boost score if chunk contains answer-indicating terms
        $hasAnswerIndicator = false;
        foreach ($this->answerIndicators as $indicator) {
            if (stripos($chunk->content, $indicator) !== false) {
                $hasAnswerIndicator = true;
                break;
            }
        }

        if ($hasAnswerIndicator) {
            $baseScore = min(1.0, $baseScore + 0.2);
        }

        return $baseScore;
    }

    /**
     * Meaningful content tokens for both sides of the check: shared
     * stopword-free vocabulary, normalized so singular/plural forms
     * match ("rights" -> "right", "employees" -> "employee").
     *
     * @return array<int, string>
     */
    protected function extractKeyTerms(string $text): array
    {
        $tokens = [];

        foreach (LawseText::terms($text) as $term => $frequency) {
            $tokens[$term] = true;

            // Singular form so "rights" matches provisions that say
            // "the right".
            if (str_ends_with($term, 's') && strlen($term) > 4) {
                $tokens[substr($term, 0, -1)] = true;
            }
        }

        return array_keys($tokens);
    }
}
