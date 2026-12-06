<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Ai;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Extracts the plain text of a PDF with the poppler "pdftotext" binary (already used by the Xapian indexer and
 * the task grader), so that providers without a PDF upload service can still work from the content of a PDF.
 *
 * The PDF is written to a private temporary file whose name never comes from user input, the binary is run
 * without a shell, and page count, output size, run time and returned characters are all bounded.
 */
final class PdfTextExtractor
{
    public const int MAX_PAGES = 50;
    public const int MAX_OUTPUT_BYTES = 2_000_000;
    public const int TIMEOUT_SECONDS = 20;

    // Fewer letters and digits than this means a scanned (image-only) PDF, not a short document.
    private const int MIN_TEXT_CHARS = 20;

    private ?bool $available = null;

    public function isAvailable(): bool
    {
        return $this->available ??= null !== (new ExecutableFinder())->find('pdftotext');
    }

    /**
     * @return array{text: string, truncated: bool} text is at most $maxChars characters long
     *
     * @throws PdfTextExtractionException
     */
    public function extract(string $pdfBinary, int $maxChars): array
    {
        if (!$this->isAvailable()) {
            throw new PdfTextExtractionException(PdfTextExtractionException::REASON_UNAVAILABLE);
        }

        if (!str_contains(substr($pdfBinary, 0, 1024), '%PDF-')) {
            throw new PdfTextExtractionException(PdfTextExtractionException::REASON_INVALID);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'chamilo_pdf_');
        if (false === $tmp) {
            throw new PdfTextExtractionException(PdfTextExtractionException::REASON_FAILED, 'No temporary file.');
        }

        try {
            if (false === file_put_contents($tmp, $pdfBinary)) {
                throw new PdfTextExtractionException(PdfTextExtractionException::REASON_FAILED, 'Temporary file not writable.');
            }

            $text = $this->runPdfToText($tmp);
        } finally {
            @unlink($tmp);
        }

        $text = mb_scrub($text);
        $text = trim((string) preg_replace(["/\f/", "/[ \t]+\n/", "/\n{3,}/"], ["\n", "\n", "\n\n"], $text));

        $letters = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text);
        if (mb_strlen($letters) < self::MIN_TEXT_CHARS) {
            throw new PdfTextExtractionException(PdfTextExtractionException::REASON_NO_TEXT);
        }

        $truncated = mb_strlen($text) > $maxChars;

        return [
            'text' => $truncated ? mb_substr($text, 0, $maxChars) : $text,
            'truncated' => $truncated,
        ];
    }

    private function runPdfToText(string $file): string
    {
        $process = new Process(
            ['pdftotext', '-enc', 'UTF-8', '-nopgbrk', '-f', '1', '-l', (string) self::MAX_PAGES, $file, '-'],
            null,
            null,
            null,
            self::TIMEOUT_SECONDS
        );

        $size = 0;
        $overflow = false;

        try {
            $process->run(static function (string $type, string $buffer) use (&$size, &$overflow, $process): void {
                if (Process::OUT !== $type) {
                    return;
                }

                $size += \strlen($buffer);
                if ($size > self::MAX_OUTPUT_BYTES) {
                    $overflow = true;
                    $process->stop(0);
                }
            });
        } catch (Throwable $e) {
            throw new PdfTextExtractionException(PdfTextExtractionException::REASON_FAILED, $e->getMessage());
        }

        if (!$overflow && !$process->isSuccessful()) {
            $error = strtolower($process->getErrorOutput());
            if (str_contains($error, 'password') || str_contains($error, 'not allowed') || str_contains($error, 'encrypt')) {
                throw new PdfTextExtractionException(PdfTextExtractionException::REASON_ENCRYPTED);
            }

            throw new PdfTextExtractionException(PdfTextExtractionException::REASON_FAILED, 'pdftotext exit code '.$process->getExitCode());
        }

        return $process->getOutput();
    }
}
