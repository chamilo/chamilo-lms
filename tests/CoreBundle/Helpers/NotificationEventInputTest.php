<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\NotificationEventInput;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NotificationEventInputTest extends TestCase
{
    public function testOptionalFieldsAndStoredType(): void
    {
        self::assertSame([
            'title' => 'Account reminder', 'content' => '', 'link' => '', 'persistent' => false,
            'dayDiff' => 0, 'eventType' => '1', 'eventId' => null,
        ], NotificationEventInput::normalize(['title' => ' Account reminder ', 'eventType' => '1']));
    }

    #[DataProvider('invalidFields')]
    public function testInvalidInput(array $overrides): void
    {
        $this->expectException(InvalidArgumentException::class);
        NotificationEventInput::normalize(array_replace(['title' => 'Reminder', 'eventType' => '1'], $overrides));
    }

    public static function invalidFields(): iterable
    {
        yield 'missing title' => [['title' => ' ']];

        yield 'title length' => [['title' => str_repeat('é', 256)]];

        yield 'title markup' => [['title' => '<img src=x onerror=alert(1)>']];

        yield 'unknown type' => [['eventType' => '3']];

        yield 'negative days' => [['dayDiff' => -1]];

        yield 'fractional days' => [['dayDiff' => 1.5]];

        yield 'integer overflow' => [['dayDiff' => 2147483648]];

        yield 'invalid persistence' => [['persistent' => 'false']];

        yield 'invalid justification' => [['eventId' => -1]];

        yield 'unsafe URL' => [['link' => 'javascript:alert(1)']];

        yield 'encoded URL scheme' => [['link' => 'javascript&colon;alert(1)']];

        yield 'protocol relative URL' => [['link' => '//example.org/']];

        yield 'backslash URL' => [['link' => '/\example.org/']];

        yield 'embedded control' => [['link' => "java\tscript:alert(1)"]];
    }

    public function testSafeLinks(): void
    {
        foreach (['', '/main/auth/profile.php', 'profile.php?x=1&y=2', '#profile', 'https://example.org/path'] as $link) {
            self::assertTrue(NotificationEventInput::isSafeLink($link), $link);
        }
    }
}
