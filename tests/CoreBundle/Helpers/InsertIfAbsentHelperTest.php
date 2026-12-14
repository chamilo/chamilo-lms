<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Helpers\InsertIfAbsentHelper;
use Chamilo\Tests\ChamiloTestTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * InsertIfAbsentHelper replaces INSERT IGNORE: first writer wins, the second one reports false and changes nothing,
 * also inside the caller's transaction (here the DAMA one) where the savepoint keeps the transaction usable.
 * Table user_two_factor_requirement: primary key (user_id, access_url_id).
 */
final class InsertIfAbsentHelperTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    public function testFirstInsertWinsAndTheDuplicateChangesNothing(): void
    {
        $key = ['user_id' => 1, 'access_url_id' => 987];
        self::assertTrue(InsertIfAbsentHelper::insert($this->conn(), 'user_two_factor_requirement', $key + ['required_since' => 111], array_keys($key)));
        self::assertFalse(InsertIfAbsentHelper::insert($this->conn(), 'user_two_factor_requirement', $key + ['required_since' => 222], array_keys($key)));
        self::assertSame(111, (int) $this->conn()->fetchOne('SELECT required_since FROM user_two_factor_requirement WHERE user_id = 1 AND access_url_id = 987'));
        self::assertTrue(InsertIfAbsentHelper::insert($this->conn(), 'user_two_factor_requirement', ['user_id' => 1, 'access_url_id' => 988, 'required_since' => 333], ['user_id', 'access_url_id']), 'Another key is another row.');
    }

    public function testOtherDatabaseErrorsAreNotSwallowedAndTheTransactionStaysUsable(): void
    {
        // INSERT IGNORE would hide this foreign key violation; here only a duplicate means "already present".
        try {
            InsertIfAbsentHelper::insert($this->conn(), 'user_two_factor_requirement', ['user_id' => 2147483000, 'access_url_id' => 1, 'required_since' => 1], ['user_id', 'access_url_id']);
            self::fail('The foreign key violation must surface.');
        } catch (ForeignKeyConstraintViolationException) {
        }
        self::assertSame(0, (int) $this->conn()->fetchOne('SELECT COUNT(*) FROM user_two_factor_requirement WHERE user_id = 2147483000'));
    }

    public function testDateTimeValuesAreStoredAsDatetimeStrings(): void
    {
        $at = new DateTimeImmutable('2026-01-02 03:04:05');
        self::assertTrue(InsertIfAbsentHelper::insert($this->conn(), 'tag', ['field_id' => null, 'tag' => 'iia-date', 'count' => 0], ['tag']));
        self::assertTrue(InsertIfAbsentHelper::insert($this->conn(), 'settings_value_template', ['variable' => 'iia_date', 'description' => $at, 'json_example' => 'x'], ['variable']));
        self::assertSame('2026-01-02 03:04:05', $this->conn()->fetchOne("SELECT description FROM settings_value_template WHERE variable = 'iia_date'"));
    }

    public function testRejectsUnsafeIdentifiersAndMissingUniqueColumns(): void
    {
        $this->expectException(InvalidArgumentException::class);
        InsertIfAbsentHelper::insert($this->conn(), 'tag; DROP TABLE user', ['tag' => 'x'], ['tag']);
    }

    public function testRejectsAUniqueColumnThatIsNotAValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        InsertIfAbsentHelper::insert($this->conn(), 'tag', ['tag' => 'x'], ['id']);
    }
}
