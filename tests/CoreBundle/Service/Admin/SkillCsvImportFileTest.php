<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\Admin\SkillCsvImportFile;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SkillCsvImportFileTest extends TestCase
{
    public function testBundledExample(): void
    {
        $rows = SkillCsvImportFile::read(__DIR__.'/../../../../public/main/skills/skill_example.csv')['rows'];
        self::assertCount(36, $rows);
        $seen = [];
        foreach ($rows as $row) {
            if (null !== $row['parentId']) {
                self::assertArrayHasKey($row['parentId'], $seen);
            }
            $seen[$row['id']] = true;
        }
    }

    public function testOrderingAndImplicitRoot(): void
    {
        $rows = SkillCsvImportFile::parse("\xEF\xBB\xBFid,parent_id,title,description\r\n5,3,Symfony,\r\n3,2,PHP,\r\n2,1,Programming,\r\n4,2,PHP,\r\n");
        self::assertSame([2, 3, 4, 5], array_column($rows, 'id'));
        self::assertSame([null, 2, 2, 3], array_column($rows, 'parentId'));
    }

    public function testExplicitSourceIdOneAndAlias(): void
    {
        $rows = SkillCsvImportFile::parse("id,parent_id,name,description\n2,1,Child,\"One, two\nthree\"\n1,0,Parent,\"A \"\"quote\"\"\"\n");
        self::assertSame([1, 2], array_column($rows, 'id'));
        self::assertSame([null, 1], array_column($rows, 'parentId'));
        self::assertSame('A "quote"', $rows[0]['description']);
        self::assertSame("One, two\nthree", $rows[1]['description']);
    }

    public function testPlainTextAndTrailingEmptyField(): void
    {
        $rows = SkillCsvImportFile::parse('id,parent_id,title,description'."\n".'2,,<b>Title</b>,');
        self::assertSame('Title', $rows[0]['title']);
        self::assertNull($rows[0]['parentId']);
        self::assertSame('', $rows[0]['description']);
    }

    #[DataProvider('invalidFiles')]
    public function testInvalidFiles(string $csv, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        SkillCsvImportFile::parse($csv);
    }

    public static function invalidFiles(): iterable
    {
        yield 'duplicate' => ["id,parent_id,title\n2,1,A\n2,1,B\n", 'Duplicate skill ID'];

        yield 'unknown' => ["id,parent_id,title\n2,99,A\n", 'Unknown parent ID'];

        yield 'cycle' => ["id,parent_id,title\n2,3,A\n3,2,B\n", 'cycle'];

        yield 'self' => ["id,parent_id,title\n2,2,A\n", 'cycle'];

        yield 'forged portal' => ["id,parent_id,title,access_url_id\n2,1,A,3\n", 'Invalid skill CSV header'];

        yield 'missing title' => ["id,parent_id\n2,1\n", 'Invalid skill CSV header'];

        yield 'empty title' => ["id,parent_id,title\n2,1,\n", 'Invalid skill title'];

        yield 'invalid id' => ["id,parent_id,title\n2e2,1,A\n", 'Invalid skill or parent ID'];

        yield 'negative parent' => ["id,parent_id,title\n2,-1,A\n", 'Invalid skill or parent ID'];

        yield 'semicolon' => ["id;parent_id;title\n2;1;A\n", 'comma-separated'];

        yield 'too few values' => ["id,parent_id,title\n2,1\n", 'does not match its header'];

        yield 'too many values' => ["id,parent_id,title\n2,1,A,B\n", 'does not match its header'];

        yield 'unterminated quote' => ["id,parent_id,title\n2,1,\"A\n", 'Invalid CSV quoting'];

        yield 'extra text after quote' => ["id,parent_id,title\n2,1,\"A\"B\n", 'Invalid CSV quoting'];

        yield 'quote in unquoted field' => ["id,parent_id,title\n2,1,A\"B\n", 'Invalid CSV quoting'];

        yield 'binary' => ["id,parent_id,title\n2,1,A\0\n", 'invalid UTF-8 or binary'];

        yield 'invalid UTF-8' => ["id,parent_id,title\n2,1,\xFF\n", 'invalid UTF-8 or binary'];

        yield 'empty' => ["id,parent_id,title\n", 'contains no skills'];

        yield 'too many columns' => ["id,parent_id,title,description,name,extra\n2,1,A,B,C,D\n", 'does not match its header'];
    }

    public function testRowLimit(): void
    {
        $csv = "id,parent_id,title\n";
        for ($id = 2; $id <= SkillCsvImportFile::MAX_ROWS + 2; ++$id) {
            $csv .= "$id,1,Skill $id\n";
        }
        $this->expectExceptionMessage('more than 5000 skill records');
        SkillCsvImportFile::parse($csv);
    }
}
