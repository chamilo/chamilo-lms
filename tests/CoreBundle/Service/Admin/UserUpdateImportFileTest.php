<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\UserImportFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserUpdateImportFileTest extends TestCase
{
    public function testHistoricalSeparatorAndPartialUpdates(): void
    {
        $rows = $this->read("\xEF\xBB\xBFUserName;FirstName;PhoneNumber\nexisting;\"A;B\";\nother;Alex\n", 'csv');
        self::assertSame(['UserName' => 'existing', 'FirstName' => 'A;B', 'PhoneNumber' => ''], $rows[0]);
        self::assertSame(['UserName' => 'other', 'FirstName' => 'Alex'], $rows[1]);
    }

    public function testCsvAndXmlRequireOnlyTheOriginalUsername(): void
    {
        self::assertSame([['UserName' => 'existing', 'PhoneNumber' => '123']], $this->read("UserName,PhoneNumber\nexisting,123\n", 'csv'));
        self::assertSame([['UserName' => 'existing', 'PhoneNumber' => '123']], $this->read('<Contacts><Contact><UserName>existing</UserName><PhoneNumber>123</PhoneNumber></Contact></Contacts>', 'xml'));
    }

    #[DataProvider('invalidFiles')]
    public function testInvalidFilesAreRejected(string $contents, string $format): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->read($contents, $format);
    }

    public static function invalidFiles(): iterable
    {
        yield ["LastName,PhoneNumber\nDoe,123\n", 'csv'];

        yield ["UserName,PhoneNumber\n,123\n", 'csv'];

        yield ["UserName,username\na,b\n", 'csv'];

        yield ["UserName;PhoneNumber\na;b;c\n", 'csv'];

        yield ["UserName\n".str_repeat("a\n", 5001), 'csv'];

        yield ['<Contacts><Contact><FirstName>Alex</FirstName></Contact></Contacts>', 'xml'];

        yield ['<!DOCTYPE Contacts [<!ENTITY user "example">]><Contacts><Contact><UserName>&user;</UserName></Contact></Contacts>', 'xml'];
    }

    /**
     * @return list<array<string, string>>
     */
    private function read(string $contents, string $format): array
    {
        $file = tempnam(sys_get_temp_dir(), 'user-update-import-');
        self::assertNotFalse($file);

        try {
            file_put_contents($file, $contents);

            return UserImportFile::read($file, $format, true);
        } finally {
            unlink($file);
        }
    }
}
