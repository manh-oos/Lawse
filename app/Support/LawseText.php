<?php

namespace App\Support;

/**
 * Text helpers for corpus strings coming from external embeddings.
 *
 * Some corpus entries (scanned PDF exports) carry letter-spaced text
 * ("i g n a l   t o   a n y   p e r s o n") with no-break spaces between
 * words. This class normalizes that text and derives key terms for
 * keyword-based reranking. It only repairs spacing artifacts; it never
 * alters the legal content itself.
 */
class LawseText
{
    /**
     * Common filler terms (legal and everyday) that carry no topical
     * signal in a legal corpus: "whoever", "shall", "the", ...
     */
    protected const STOPWORDS = [
        'the', 'and', 'for', 'with', 'that', 'this', 'these', 'those',
        'from', 'have', 'has', 'had', 'was', 'were', 'who', 'whom',
        'what', 'when', 'where', 'why', 'how', 'which', 'shall', 'will',
        'any', 'not', 'but', 'may', 'can', 'must', 'are', 'our', 'their',
        'such', 'other', 'both', 'each', 'under', 'into', 'upon',
        'against', 'between', 'within', 'without', 'over', 'than', 'then',
        'thus', 'here', 'there', 'same', 'also', 'only', 'more', 'less',
        'like', 'whoever', 'whosoever', 'herein', 'hereof', 'hereinabove',
        'thereof', 'therein', 'therefrom', 'whereof', 'wherein', 'whereby',
        'wherewith', 'aforementioned', 'provided', 'however', 'including',
        'includes', 'inclusion', 'provision', 'provisions', 'section',
        'sections', 'subsection', 'subsections', 'act', 'acts', 'penal',
        'code', 'codes', 'shall', 'enacted', 'enactment', 'government',
        'federal', 'province', 'provinces', 'court', 'courts', 'president',
        'law', 'laws', 'legal',
    ];

    /**
     * Repair known spacing artifacts without touching the wording.
     *
     *  - soft hyphens left by PDF exports are removed
     *  - no-break spaces become regular spaces
     *  - runs of single-character tokens ("i g n a l") are rejoined
     *
     * @return string The cleaned text
     */
    public static function clean(string $text): string
    {
        // Remove soft hyphens (UTF-8 pair or legacy byte).
        $text = str_replace(["\xC2\xAD", "\xAD"], '', $text);
        // No-break spaces: UTF-8 two-byte pair first, then any legacy
        // lone byte, so no dangling \xC2 is left behind.
        $text = str_replace("\xC2\xA0", ' ', $text);
        $text = str_replace("\xA0", ' ', $text);

        // A run like "i g n a l" is a single-spaced sequence of one-letter
        // tokens. Legal text virtually never contains two legitimate
        // one-letter words separated by a single space, so collapsing
        // such runs only repairs the artifact.
        $cleaned = preg_replace_callback(
            '/\b\w(?: \w)+\b/u',
            static fn (array $m): string => str_replace(' ', '', $m[0]),
            $text
        ) ?? $text;

        // Collapse the spaces left between repaired words that were
        // separated by no-break runs, and tidy multiple spaces.
        $cleaned = preg_replace('/\s{2,}/', ' ', $cleaned) ?? $text;
        $cleaned = trim($cleaned);

        return $cleaned !== '' ? $cleaned : trim($text);
    }

    /**
     * Whether the raw (pre-clean) text carries spacing artifacts -
     * no-break spaces or runs of spaced single characters. Such chunks
     * come from a corrupted corpus export; their vectors sit near the
     * corpus centroid and match everything, so callers should penalize
     * them in ranking.
     */
    public static function hasSpacingArtifact(string $text): bool
    {
        if (str_contains($text, "\xC2\xA0") || str_contains($text, "\xA0")) {
            return true;
        }

        // Three or more space-separated single characters, e.g.
        // "i g n a l" - the tell-tale of the bad export.
        return (bool) preg_match('/\b\w \w \w\b/u', $text);
    }

    /**
     * Everyday-to-statutory synonym bridges for query expansion. The
     * corpus is written in legal register ("theft", "communication
     * equipment", "imprisonment"), so an everyday question ("my phone
     * is stolen") shares few literal terms with the right provisions.
     * These pairs only normalize vocabulary - they add matching terms,
     * never content.
     */
    protected const SYNONYMS = [
        'phone' => ['mobile', 'telephone', 'cell', 'communication'],
        'mobile' => ['phone', 'telephone', 'cell', 'communication'],
        'cell' => ['phone', 'mobile', 'telephone', 'communication'],
        'stolen' => ['theft', 'stole'],
        'theft' => ['stolen', 'stole'],
        'thief' => ['theft'],
        'robbery' => ['rob'],
        'rob' => ['robbery'],
        'kidnapped' => ['kidnapping', 'abducted'],
        'kidnapping' => ['kidnapped', 'abducted'],
        'abducted' => ['abduction', 'kidnapping'],
        'car' => ['vehicle', 'motor'],
        'bike' => ['vehicle', 'cycle'],
        'jail' => ['imprisonment', 'prison'],
        'prison' => ['imprisonment'],
        'fraud' => ['cheating', 'forgery'],
        'assault' => ['hurt'],
    ];

    /**
     * Expand topical query terms with their statutory-language
     * equivalents (pure vocabulary normalization).
     *
     * @param  array<string, int>  $terms
     * @return array<string, int>
     */
    public static function expand(array $terms): array
    {
        $expanded = $terms;

        foreach ($terms as $term => $frequency) {
            foreach (self::SYNONYMS[$term] ?? [] as $alias) {
                if (! isset($expanded[$alias])) {
                    $expanded[$alias] = $frequency;
                }
            }
        }

        return $expanded;
    }

    /**
     * Whether the text reads like a table of contents - a dense list of
     * "NNN. Title" entries, which a few corpus exports carry verbatim
     * and which match queries by number noise rather than substance.
     */
    public static function looksLikeTableOfContents(string $text): bool
    {
        $count = preg_match_all('/\b\d{2,3}\.\s+\p{Lu}/u', $text);

        return $count !== false && $count >= 4;
    }

    /**
     * Whether the text starts mid-word (lowercase opener), which
     * marks a chunk truncated mid-sentence - a corpus artifact that
     * often reads as junk even when the text itself is clean.
     */
    public static function isFragment(string $text): bool
    {
        return (bool) preg_match('/^\p{Ll}+/u', $text);
    }

    /**
     * Whether the text is an amendment note / footnote rather than
     * operative provision text - a common corpus export ("Ins. by the
     * Act, 1974... w.e.f. 13-4-72") that cites nothing.
     */
    public static function isAmendmentNote(string $text): bool
    {
        return (bool) preg_match('/\bIns\. by\b|\bw\.e\.f\.\s|substituted by\b/iu', $text);
    }

    /**
     * Topical key terms with term frequencies.
     *
     * @return array<string, int> term => occurrences
     */
    public static function terms(string $text): array
    {
        $tokens = preg_split('/[\W_]+/u', mb_strtolower($text)) ?: [];

        $frequencies = [];

        foreach ($tokens as $term) {
            $term = trim($term);

            if (strlen($term) < 3) {
                continue;
            }

            if (in_array($term, self::STOPWORDS, true)) {
                continue;
            }

            $frequencies[$term] = ($frequencies[$term] ?? 0) + 1;
        }

        return $frequencies;
    }
}
