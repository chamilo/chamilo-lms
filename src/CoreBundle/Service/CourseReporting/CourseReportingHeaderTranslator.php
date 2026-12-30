<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\CourseReporting;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Translates the column headers of the exports into the language of the export.
 */
final class CourseReportingHeaderTranslator
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {}

    public function translate(string $label, string $locale): string
    {
        $locale = str_replace('-', '_', trim($locale));
        if (1 !== preg_match('/^[a-z]{2,3}(?:_[A-Za-z0-9]{2,8})*$/i', $locale)) {
            return $this->translator->trans($label);
        }

        return $this->translator->trans($label, [], null, $locale);
    }
}
