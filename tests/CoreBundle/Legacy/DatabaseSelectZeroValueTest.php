<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;

/**
 * A 0 (or '0') in the conditions of Database::select() is a value to look for, not an empty one: it used to be
 * bound as '', so a lookup of '0' in a text column found nothing (an integer column hid it on MySQL, which turns
 * the '' into a 0).
 */
class DatabaseSelectZeroValueTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAZeroInTheConditionsIsLookedUpAsAZero(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        Database::setManager($this->getEntityManager());
        Database::setConnection($connection);
        $userId = (int) $this->createUser('select-zero-value')->getId();
        $connection->executeStatement(
            "INSERT INTO track_e_course_access (user_id, c_id, login_course_date, logout_course_date, counter, session_id, user_ip)
             VALUES (?, 1, '2031-01-01 10:00:00', '2031-01-01 10:10:00', 1, 0, '0')",
            [$userId]
        );

        $row = Database::select(
            'user_ip',
            'track_e_course_access',
            ['where' => ['user_id = ? ' => $userId, 'AND user_ip = ? ' => '0', 'AND session_id = ? ' => 0]],
            'first'
        );

        $this->assertIsArray($row);
        $this->assertSame('0', $row['user_ip']);
    }
}
