<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use Security;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use const ANONYMOUS;
use const COURSEMANAGER;
use const STUDENT;

/**
 * Security::remove_XSS() filters with the per-role tag profiles of allowed_tags.inc.php.
 * Without them HTMLPurifier falls back to its own, broader allowlist. The iframe is the
 * one element that allowlist accepts and the profiles leave out, so it shows which of
 * the two is applied.
 */
final class SecurityRemoveXssProfileTest extends KernelTestCase
{
    #[DataProvider('profiles')]
    public function testElementOutsideTheProfileIsRemoved(int $status): void
    {
        $html = $this->purify('<p>Video</p><iframe width="560" height="315"></iframe>', $status);

        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringContainsString('<p>Video</p>', $html);
    }

    #[DataProvider('profiles')]
    public function testMarkupInsideTheProfileIsKept(int $status): void
    {
        $html = $this->purify(
            '<p class="lead" style="color:#FF0000;"><strong>Bold</strong> <span class="math-latex" data-latex="x^2">x</span></p>'
            .'<table><tr><th>Head</th></tr><tr><td colspan="2">Cell</td></tr></table>'
            .'<video controls="" src="https://example.com/v.mp4"><source src="https://example.com/v.mp4" type="video/mp4"></source></video>',
            $status
        );

        self::assertStringContainsString('<p class="lead" style="color:#FF0000;">', $html);
        self::assertStringContainsString('<strong>Bold</strong>', $html);
        self::assertStringContainsString('data-latex="x^2"', $html);
        self::assertStringContainsString('<th>Head</th>', $html);
        self::assertStringContainsString('<td colspan="2">Cell</td>', $html);
        self::assertStringContainsString('<source src="https://example.com/v.mp4" type="video/mp4">', $html);
    }

    public static function profiles(): array
    {
        return [
            'student' => [STUDENT],
            'teacher' => [COURSEMANAGER],
            'anonymous' => [ANONYMOUS],
        ];
    }

    private function purify(string $html, int $status): string
    {
        self::bootKernel();
        // Security::remove_XSS() reads settings through the static container.
        Container::setContainer(self::getContainer());

        return trim((string) Security::remove_XSS($html, $status));
    }
}
