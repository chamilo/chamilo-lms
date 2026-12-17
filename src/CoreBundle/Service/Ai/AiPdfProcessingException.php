<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Ai;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Raised when none of the PDF processing methods produced a result.
 *
 * $providerError is the "Error: ..." text returned by the provider when a provider method ran and failed (empty
 * otherwise). $extraction is set when the local parser ran and failed. A provider error is the more useful one
 * to show, so callers check it first.
 */
#[Exclude]
final class AiPdfProcessingException extends RuntimeException
{
    public function __construct(
        public readonly string $providerError = '',
        public readonly ?PdfTextExtractionException $extraction = null,
        string $message = 'No method could process the PDF.',
    ) {
        parent::__construct($message, 0, $extraction);
    }
}
