<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\UserAnonymizeImportFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserAnonymizeImportFileTest extends TestCase
{
    public function testPreservesPhysicalLinesAndDuplicateUsernames(): void
    {
        self::assertSame([
            ['line' => 1, 'username' => 'élève', 'duplicate' => false],
            ['line' => 3, 'username' => 'alice', 'duplicate' => false],
            ['line' => 4, 'username' => 'alice', 'duplicate' => true],
            ['line' => 5, 'username' => 'Alice', 'duplicate' => false],
        ], UserAnonymizeImportFile::parse("\xEF\xBB\xBFélève\r\n\r\n alice \ralice\nAlice\n"));
    }

    #[DataProvider('invalidLists')]
    public function testRejectsInvalidOrUnboundedLists(string $contents): void
    {
        $this->expectException(InvalidArgumentException::class);
        UserAnonymizeImportFile::parse($contents);
    }

    public static function invalidLists(): iterable
    {
        yield 'empty' => [''];

        yield 'blank' => ["\r\n \t\n"];

        yield 'invalid UTF-8' => ["alice\xFF"];

        yield 'binary' => ["alice\x00bob"];

        yield 'control character' => ["alice\x01bob"];

        yield 'oversized username' => [str_repeat('a', 256)];

        yield 'too many usernames' => [str_repeat("alice\n", 5001)];

        yield 'too many physical lines' => [str_repeat("\n", 20001).'alice'];

        yield 'oversized upload' => [str_repeat('a', 5 * 1024 * 1024 + 1)];
    }
}
