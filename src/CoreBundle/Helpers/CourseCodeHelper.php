<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use URLify;

/**
 * Codes of the courses and of their categories.
 */
final class CourseCodeHelper
{
    /**
     * Keeps the letters, without their accents and in upper case, and the numbers.
     */
    public static function normalize(string $text): string
    {
        $text = URLify::filter($text, 250, '', true, false, false);

        return substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($text)), 0, CourseHelper::MAX_COURSE_LENGTH_CODE);
    }
}
