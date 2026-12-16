<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

/*
 * Child process of PdfTextExtractor: reads a PDF on stdin and prints {"text","truncated"} or {"error","message"}
 * as JSON. It exists only so that parsing runs under a time and memory limit set by the parent.
 *
 * Usage: php bin/pdf-text-worker.php <maxChars> <maxPages>
 */

use Chamilo\CoreBundle\Service\Ai\PdfTextExtractionException;
use Chamilo\CoreBundle\Service\Ai\PdfTextExtractor;

if ('cli' !== \PHP_SAPI) {
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';

$pdf = (string) stream_get_contents(\STDIN);

try {
    $result = (new PdfTextExtractor())->extractInProcess($pdf, max(1, (int) ($argv[1] ?? 20000)), max(0, (int) ($argv[2] ?? PdfTextExtractor::MAX_PAGES)));
    echo json_encode($result, \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
} catch (PdfTextExtractionException $e) {
    echo json_encode(['error' => $e->reason, 'message' => $e->getMessage()], \JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    echo json_encode(['error' => PdfTextExtractionException::REASON_FAILED, 'message' => $e->getMessage()], \JSON_INVALID_UTF8_SUBSTITUTE);
}
