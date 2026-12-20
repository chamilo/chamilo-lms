<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\UserImportFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserImportFileTest extends TestCase
{
    public function testCsvPreservesDataAndExpiryAlias(): void
    {
        $rows = $this->read("\xEF\xBB\xBFLastName,FirstName,Password,ExpirationDate\n\"Doe, Jr.\",Émilie,\"a,b\",2027-01-01\n", 'csv');
        self::assertSame('Doe, Jr.', $rows[0]['LastName']);
        self::assertSame('Émilie', $rows[0]['FirstName']);
        self::assertSame('a,b', $rows[0]['Password']);
        self::assertSame('2027-01-01', $rows[0]['ExpiryDate']);
    }

    public function testXmlSupportsLegacyEncoding(): void
    {
        $rows = $this->read('<?xml version="1.0" encoding="ISO-8859-1"?><Contacts><Contact><LastName>'."\xE9".'</LastName><Courses>A|B</Courses><Active>0</Active></Contact></Contacts>', 'xml');
        self::assertSame('é', $rows[0]['LastName']);
        self::assertSame('A|B', $rows[0]['Courses']);
        self::assertSame('0', $rows[0]['Active']);
    }

    #[DataProvider('invalidFiles')]
    public function testInvalidFilesAreRejected(string $contents, string $format): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->read($contents, $format);
    }

    public static function invalidFiles(): iterable
    {
        yield ['LastName;FirstName'."\nDoe;Alex", 'csv'];

        yield ["LastName,lastname\nDoe,Doe", 'csv'];

        yield ["LastName,123\nDoe,a", 'csv'];

        yield ["LastName\nDoe,Alex", 'csv'];

        yield ["LastName\n\xff", 'csv'];

        yield ["LastName,ExpiryDate,ExpirationDate\nDoe,2027-01-01,2028-01-01", 'csv'];

        yield ["LastName\n", 'csv'];

        yield ["LastName\n".str_repeat("Doe\n", 5001), 'csv'];

        yield ['<!DOCTYPE Contacts [<!ENTITY example "text">]><Contacts><Contact><LastName>&example;</LastName></Contact></Contacts>', 'xml'];

        yield ['<Contacts><Contact><LastName><value>Doe</value></LastName></Contact></Contacts>', 'xml'];

        yield ['<Contacts><Contact><LastName>A</LastName><LastName>B</LastName></Contact></Contacts>', 'xml'];
    }

    private function read(string $contents, string $format): array
    {
        $file = tempnam(sys_get_temp_dir(), 'user-import-');
        self::assertNotFalse($file);

        try {
            file_put_contents($file, $contents);

            return UserImportFile::read($file, $format);
        } finally {
            unlink($file);
        }
    }
}
