<?php

namespace App\Services;

use App\Models\LegalChunk;
use App\Models\MessageCitation;

/**
 * Validates that a proposed citation actually supports the answer.
 *
 * At the foundation stage this is a simple textual containment check:
 * does the cited chunk contain key terms from the answer? The method
 * signature is stable so a future LLM-based verifier can replace it.
 */
class CitationValidator
{
    /**
     * Minimum overlap ratio required for a citation to be considered valid.
     */
    protected float $threshold = 0.2;

    /**
     * Check whether the cited chunk substantively supports the answer.
     *
     * @return bool True if the citation passes validation.
     */
    public function validate(string $answer, LegalChunk $chunk): bool
    {
        if (trim($answer) === '' || trim($chunk->content) === '') {
            return false;
        }

        $answerTerms = $this->extractKeyTerms($answer);
        $chunkTerms  = $this->extractKeyTerms($chunk->content);

        if (empty($answerTerms) || empty($chunkTerms)) {
            return false;
        }

        $overlap = count(array_intersect($answerTerms, $chunkTerms));
        $ratio   = $overlap / count($answerTerms);

        return $ratio >= $this->threshold;
    }

    /**
     * Score the citation (0-1) rather than just pass/fail.
     */
    public function score(string $answer, LegalChunk $chunk): float
    {
        if (trim($answer) === '' || trim($chunk->content) === '') {
            return 0.0;
        }

        $answerTerms = $this->extractKeyTerms($answer);
        $chunkTerms  = $this->extractKeyTerms($chunk->content);

        if (empty($answerTerms) || empty($chunkTerms)) {
            return 0.0;
        }

        $overlap = count(array_intersect($answerTerms, $chunkTerms));
        return $overlap / count($answerTerms);
    }

    /**
     * Extract meaningful terms from text (lowercase, unique, length >= 4).
     *
     * @return array<int, string>
     */
    protected function extractKeyTerms(string $text): array
    {
        return array_filter(
            array_unique(
                preg_split('/\W+/u', strtolower($text))
            ),
            fn ($t) => strlen($t) >= 4
        );
    }
}
