<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Ai;

use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Extracts the plain text of a PDF with the pure-PHP smalot/pdfparser library, so that neither the AI helpers
 * nor the Xapian indexer depend on a system binary such as pdftotext.
 *
 * The PDF is parsed in the current process (no temporary file, no external program). pdfparser has no limits of
 * its own, so while it runs the memory and the execution time are capped with memory_limit and
 * set_time_limit(), then restored. Pages and returned characters are bounded too; callers are expected to cap
 * the size of the PDF they hand over.
 *
 * Going over either cap is a fatal PHP error that ends the request or command; it cannot be caught.
 */
final class PdfTextExtractor
{
    public const int MAX_PAGES = 50;
    public const int TIMEOUT_SECONDS = 20;

    // Fewer letters and digits than this means a scanned (image-only) PDF, not a short document.
    private const int MIN_TEXT_CHARS = 20;

    // Memory the parse may add on top of what the process already uses (bytes).
    private const int MEMORY_BUDGET = 128 * 1024 * 1024;

    // Memory the parser may spend decoding one stream (bytes); protects against crafted compressed streams.
    private const int DECODE_MEMORY_LIMIT = 64_000_000;

    /**
     * @param int $maxPages 0 means every page
     *
     * @return array{text: string, truncated: bool} text is at most $maxChars characters long; truncated is true
     *                                              when pages or characters were left out
     *
     * @throws PdfTextExtractionException
     */
    public function extract(string $pdfBinary, int $maxChars, int $maxPages = self::MAX_PAGES): array
    {
        if (!str_contains(substr($pdfBinary, 0, 1024), '%PDF-')) {
            throw new PdfTextExtractionException(PdfTextExtractionException::REASON_INVALID);
        }

        $previousMemoryLimit = (string) \ini_get('memory_limit');
        $previousTimeLimit = (int) \ini_get('max_execution_time');

        $this->capMemory($previousMemoryLimit);
        set_time_limit(self::TIMEOUT_SECONDS);

        try {
            return $this->parse($pdfBinary, $maxChars, $maxPages);
        } finally {
            ini_set('memory_limit', $previousMemoryLimit);
            set_time_limit($previousTimeLimit);
        }
    }

    /**
     * Never raises the limit: only lowers it to "memory used now + budget" when that is smaller (or when it is
     * unlimited).
     */
    private function capMemory(string $currentLimit): void
    {
        $cap = memory_get_usage(true) + self::MEMORY_BUDGET;
        $current = $this->toBytes($currentLimit);

        if ($current < 0 || $cap < $current) {
            ini_set('memory_limit', (string) $cap);
        }
    }

    private function toBytes(string $value): int
    {
        $value = trim($value);
        if ('' === $value || '-1' === $value) {
            return -1;
        }

        $number = (int) $value;

        switch (strtolower($value[-1])) {
            case 'g':
                $number *= 1024;

                // no break
            case 'm':
                $number *= 1024;

                // no break
            case 'k':
                $number *= 1024;
        }

        return $number;
    }

    /**
     * @return array{text: string, truncated: bool}
     */
    private function parse(string $pdfBinary, int $maxChars, int $maxPages): array
    {
        $config = new Config();
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(self::DECODE_MEMORY_LIMIT);

        try {
            $pages = (new Parser([], $config))->parseContent($pdfBinary)->getPages();
        } catch (Throwable $e) {
            $message = strtolower($e->getMessage());
            if (str_contains($message, 'secured') || str_contains($message, 'encrypt') || str_contains($message, 'password')) {
                throw new PdfTextExtractionException(PdfTextExtractionException::REASON_ENCRYPTED, $e->getMessage());
            }
            if (str_contains($message, 'invalid') || str_contains($message, 'missing')) {
                throw new PdfTextExtractionException(PdfTextExtractionException::REASON_INVALID, $e->getMessage());
            }

            throw new PdfTextExtractionException(PdfTextExtractionException::REASON_FAILED, $e->getMessage());
        }

        $truncated = false;
        $chunks = [];
        $length = 0;

        foreach ($pages as $index => $page) {
            if ($maxPages > 0 && $index >= $maxPages) {
                $truncated = true;

                break;
            }

            try {
                $chunk = $page->getText();
            } catch (Throwable) {
                // One unreadable page must not lose the text of the others.
                continue;
            }

            $chunks[] = $chunk;
            $length += mb_strlen($chunk);
            if ($length > $maxChars) {
                break;
            }
        }

        $text = mb_scrub(implode("\n", $chunks));
        $text = trim((string) preg_replace(["/\f/", "/[ \t]+\n/", "/\n{3,}/"], ["\n", "\n", "\n\n"], $text));

        $letters = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text);
        if (mb_strlen($letters) < self::MIN_TEXT_CHARS) {
            throw new PdfTextExtractionException(PdfTextExtractionException::REASON_NO_TEXT);
        }

        if (mb_strlen($text) > $maxChars) {
            $text = mb_substr($text, 0, $maxChars);
            $truncated = true;
        }

        return [
            'text' => $text,
            'truncated' => $truncated,
        ];
    }
}
