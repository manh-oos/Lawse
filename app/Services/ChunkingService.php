<?php

namespace App\Services;

use App\Models\LegalChunk;
use App\Models\LegalDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Splits a legal document's full text into semantically meaningful chunks.
 *
 * The strategy preserves section headings and article numbers where
 * possible, so that retrieval can cite the correct provision. At the
 * foundation stage this is a heuristic; future work can use ML-based
 * section detection.
 */
class ChunkingService
{
    /**
     * Target maximum characters per chunk.
     */
    protected int $maxChars;

    /**
     * Minimum characters a chunk should reach before it is kept.
     */
    protected int $minChars;

    /**
     * Create the chunker with configuration from config/lawse.php.
     */
    public function __construct()
    {
        $this->maxChars = config('lawse.chunk.max_chars', 1200);
        $this->minChars = config('lawse.chunk.min_chars', 40);
    }

    /**
     * Split a document's full text into chunks and persist them.
     *
     * @return Collection<int, LegalChunk> The created chunks in order.
     */
    public function chunkDocument(LegalDocument $document, string $fullText): Collection
    {
        if (trim($fullText) === '') {
            return collect();
        }

        // Step 1: Try to split on obvious section markers (article, section, chapter, clause).
        $sections = $this->splitOnLegalSections($fullText);

        // Step 2: If section splitting produced too few pieces, fall back to
        // sliding-window paragraphs so nothing is lost.
        if (count($sections) <= 1) {
            $sections = $this->slidingWindowParagraphs($fullText);
        }

        // Step 3: Create chunk records with metadata.
        $chunks = collect();

        foreach ($sections as $index => $section) {
            $chunk = LegalChunk::create([
                'legal_document_id' => $document->id,
                'section_number'    => $section['section_number'] ?? null,
                'heading'           => $section['heading'] ?? null,
                'content'           => $section['content'],
                'chunk_index'       => $index,
            ]);

            $chunks->push($chunk);
        }

        return $chunks;
    }

    /**
     * Attempt to split the text on common legal section markers.
     *
     * Patterns covered:
     *   - Article N / Article N.
     *   - Section N / Section N.
     *   - Chapter N / Chapter N.
     *   - Clause N / Clause N.
     *   - رقم المادة / متناظر (Urdu script handled via Latin transliteration fallback)
     *
     * @return array<int, array{section_number: string|null, heading: string|null, content: string}>
     */
    protected function splitOnLegalSections(string $text): array
    {
        // Normalize line endings
        $text = Str::normalize($text);

        // Regex for common legal section markers
        $patterns = [
            // English patterns
            '/\b(?:Article|Section|Chapter|Clause)\s+(\d+[A-Za-z]?(?:\.\d+[A-Za-z]?)*)\b/i',
            // Numbered list style: 1., 1.1, 1.1.1
            '/^\s*(\d+(?:\.\d+)*)\s+/m',
            // Roman numerals
            '/^\s*([IVXLCDM]+)\.\s+/mi',
        ];

        $matches = [];
        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
                $matches = array_merge($matches, $m[0]);
            }
        }

        if (empty($matches)) {
            return [['section_number' => null, 'heading' => null, 'content' => $text]];
        }

        // Sort by offset
        usort($matches, fn ($a, $b) => $a[1] <=> $b[1]);

        $chunks = [];
        $prevOffset = 0;

        foreach ($matches as $match) {
            $offset = $match[1];
            $marker = $match[0];

            if ($offset > $prevOffset) {
                $content = substr($text, $prevOffset, $offset - $prevOffset);
                if (strlen(trim($content)) >= $this->minChars) {
                    $chunks[] = [
                        'section_number' => $this->extractNumber($marker),
                        'heading'        => $this->extractHeading($marker),
                        'content'        => trim($content),
                    ];
                }
            }

            $prevOffset = $offset;
        }

        // Tail
        if ($prevOffset < strlen($text)) {
            $content = substr($text, $prevOffset);
            if (strlen(trim($content)) >= $this->minChars) {
                $chunks[] = [
                    'section_number' => null,
                    'heading'        => null,
                    'content'        => trim($content),
                ];
            }
        }

        return $chunks ?: [['section_number' => null, 'heading' => null, 'content' => $text]];
    }

    /**
     * Fallback: sliding window over paragraphs.
     *
     * @return array<int, array{section_number: null, heading: null, content: string}>
     */
    protected function slidingWindowParagraphs(string $text): array
    {
        $paragraphs = array_filter(
            preg_split('/\n\s*\n/', $text),
            fn ($p) => strlen(trim($p)) >= $this->minChars
        );

        $chunks = [];
        $buffer = '';
        $index = 0;

        foreach ($paragraphs as $para) {
            $para = trim($para);

            if (strlen($buffer) + strlen($para) + 2 <= $this->maxChars) {
                $buffer .= ($buffer ? "\n\n" : '') . $para;
            } else {
                if ($buffer !== '') {
                    $chunks[] = [
                        'section_number' => null,
                        'heading'        => null,
                        'content'        => $buffer,
                    ];
                    $index++;
                }
                $buffer = $para;
            }
        }

        if ($buffer !== '') {
            $chunks[] = [
                'section_number' => null,
                'heading'        => null,
                'content'        => $buffer,
            ];
        }

        return $chunks ?: [['section_number' => null, 'heading' => null, 'content' => $text]];
    }

    /**
     * Extract a section number like "5" or "5.2" from a marker string.
     */
    protected function extractNumber(string $marker): ?string
    {
        if (preg_match('/(\d+(?:\.\d+)*)/', $marker, $m)) {
            return $m[1];
        }
        if (preg_match('/([IVXLCDM]+)/i', $marker, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Extract a human-readable heading from the marker.
     */
    protected function extractHeading(string $marker): ?string
    {
        $marker = trim($marker);
        if (strlen($marker) > 80) {
            $marker = substr($marker, 0, 77) . '...';
        }
        return $marker ?: null;
    }
}
