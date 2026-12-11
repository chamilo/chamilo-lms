<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Doctrine;

use Chamilo\CoreBundle\Doctrine\Schema\PortableSchemaListener;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/**
 * MySQL/MariaDB compare with utf8mb4_unicode_ci: "Admin" is "admin" in "=", in LIKE and in a UNIQUE index.
 * On PostgreSQL (beta) the identity columns are CITEXT and LIKE is written ILIKE, to behave the same way. This
 * runs against a PostgreSQL test database (DATABASE_URL=postgresql://...) and is skipped on MySQL/MariaDB.
 */
class CaseInsensitiveIdentityPostgreSqlTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private function postgreSqlConnection(): Connection
    {
        $connection = $this->getEntityManager()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->markTestSkipped('PostgreSQL only: MySQL/MariaDB are case-insensitive by their collation.');
        }

        return $connection;
    }

    public function testIdentityColumnsAreCitext(): void
    {
        $connection = $this->postgreSqlConnection();

        foreach (PortableSchemaListener::CASE_INSENSITIVE_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $type = $connection->fetchOne(
                    'SELECT udt_name FROM information_schema.columns WHERE table_name = ? AND column_name = ?',
                    [$table, $column]
                );
                $this->assertSame('citext', $type, $table.'.'.$column);
            }
        }
    }

    public function testEqualityAndLikeIgnoreTheCase(): void
    {
        $connection = $this->postgreSqlConnection();
        $user = $this->createUser('CiLookup', '', 'CiLookup@Example.com');
        $id = (int) $user->getId();

        $this->assertSame($id, (int) $connection->fetchOne('SELECT id FROM "user" WHERE username = ?', ['CILOOKUP']));
        $this->assertSame($id, (int) $connection->fetchOne('SELECT id FROM "user" WHERE email = ?', ['cilookup@example.COM']));
        $this->assertSame($id, (int) $connection->fetchOne('SELECT id FROM "user" WHERE username LIKE ?', ['%ilook%']));
        $this->assertSame($id, (int) $connection->fetchOne('SELECT id FROM "user" WHERE username LIKE ?', ['%ILOOK%']));
        // A plain (not CITEXT) column: only the ILIKE rewrite makes it case-insensitive.
        $this->assertSame($id, (int) $connection->fetchOne('SELECT id FROM "user" WHERE firstname LIKE ?', ['%ILOOK%']));
        $this->assertFalse($connection->fetchOne('SELECT id FROM "user" WHERE firstname NOT LIKE ? AND id = ?', ['%ILOOK%', $id]));
        $this->assertFalse($connection->fetchOne('SELECT id FROM "user" WHERE username NOT LIKE ? AND id = ?', ['%ILOOK%', $id]));

        $dql = $this->getEntityManager()->createQuery('SELECT u.id FROM Chamilo\CoreBundle\Entity\User u WHERE u.username = :name OR u.username LIKE :part');
        $dql->setParameter('name', 'CILOOKUP')->setParameter('part', '%NOPE%');
        $this->assertSame($id, (int) $dql->getSingleScalarResult());
    }

    public function testTwoUsernamesDifferingByCaseAreRefused(): void
    {
        $this->postgreSqlConnection();
        $this->createUser('CiTwin', '', 'ci_twin_1@example.com');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->createUser('CITWIN', '', 'ci_twin_2@example.com');
    }

    public function testTwoEmailsDifferingByCaseAreSeenAsTheSame(): void
    {
        $connection = $this->postgreSqlConnection();
        $user = $this->createUser('CiMailOne', '', 'ci_mail@example.com');

        $this->assertSame(
            (int) $user->getId(),
            (int) $connection->fetchOne('SELECT id FROM "user" WHERE email_canonical = ?', ['CI_MAIL@EXAMPLE.COM'])
        );
    }

    public function testCourseCodeIsFoundWithAnotherCase(): void
    {
        $connection = $this->postgreSqlConnection();
        $course = $this->createCourse('Ci Course');
        $code = (string) $course->getCode();
        $this->assertNotSame('', $code);

        $this->assertSame((int) $course->getId(), (int) $connection->fetchOne('SELECT id FROM course WHERE code = ?', [strtolower($code)]));
        $this->assertSame((int) $course->getId(), (int) $connection->fetchOne('SELECT id FROM course WHERE code LIKE ?', ['%'.strtolower(substr($code, 1, 3)).'%']));
    }
}
