<?php

namespace App\Services;

use Illuminate\Support\Str;
use Smalot\PdfParser\Parser as PdfParser;

/**
 * Extracts raw text from uploaded legal documents.
 *
 * Currently supports PDF via smalot/pdfparser. Additional formats
 * (DOCX, plain text) can be added without changing callers.
 */
class DocumentExtractor
{
    /**
     * The underlying PDF parser.
     */
    protected PdfParser $parser;

    /**
     * Create the extractor.
     */
    public function __construct()
    {
        $this->parser = new PdfParser();
    }

    /**
     * Extract all text from a PDF file.
     *
     * @return string The full text content, or empty string if extraction fails.
     */
    public function extractFromPdf(string $filePath): string
    {
        if (! file_exists($filePath) || ! is_readable($filePath)) {
            throw new \InvalidArgumentException("File not found or not readable: {$filePath}");
        }

        try {
            $pdf = $this->parser->parseFile($filePath);

            $text = $pdf->getText();

            // Normalize whitespace but keep paragraph breaks
            $text = Str::normalize($text);
            $text = preg_replace('/\n{3,}/', "\n\n", $text);

            return trim($text);
        } catch (\Throwable $e) {
            // Log and return empty rather than throwing — caller can inspect
            \Log::warning('PDF extraction failed', [
                'file' => $filePath,
                'error' => $e->getMessage(),
            ]);

            return '';
        }
    }

    /**
     * Extract text from a plain text file.
     */
    public function extractFromText(string $filePath): string
    {
        if (! file_exists($filePath) || ! is_readable($filePath)) {
            throw new \InvalidArgumentException("File not found or not readable: {$filePath}");
        }

        return trim(file_get_contents($filePath) ?: '');
    }

    /**
     * Detect the file type and extract text accordingly.
     *
     * Supported MIME types: application/pdf, text/plain.
     *
     * @return string Extracted text, or empty string on failure.
     */
    public function extract(string $filePath, ?string $mimeType = null): string
    {
        $mimeType ??= mime_content_type($filePath) ?: '';

        return match (true) {
            Str::contains($mimeType, 'pdf')     => $this->extractFromPdf($filePath),
            Str::contains($mimeType, 'plain')   => $this->extractFromText($filePath),
            Str::contains($mimeType, 'text')    => $this->extractFromText($filePath),
            default => throw new \InvalidArgumentException("Unsupported file type: {$mimeType}"),
        };
    }
}
