<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Ai;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Raised when the text of a PDF cannot be extracted. The reason is a stable code that callers map to a
 * user-facing message; the exception message itself is for logs only.
 */
#[Exclude]
final class PdfTextExtractionException extends RuntimeException
{
    public const string REASON_UNAVAILABLE = 'unavailable';
    public const string REASON_INVALID = 'invalid';
    public const string REASON_ENCRYPTED = 'encrypted';
    public const string REASON_NO_TEXT = 'no_text';
    public const string REASON_FAILED = 'failed';

    public function __construct(
        public readonly string $reason,
        string $message = '',
    ) {
        parent::__construct('' !== $message ? $message : $reason);
    }
}
