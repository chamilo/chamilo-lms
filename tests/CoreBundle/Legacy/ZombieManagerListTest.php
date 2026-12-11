<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use ZombieManager;

/**
 * ZombieManager::listZombies(): the users whose last login is before a ceiling, paged and sorted with an
 * allowlisted column. Written to pass on the "LIMIT offset, count" + backquoted ORDER BY implementation.
 */
final class ZombieManagerListTest extends KernelTestCase
{
    private Connection $conn;
    private int $seq = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        $this->conn = self::getContainer()->get('doctrine')->getConnection();

        require_once api_get_path(SYS_CODE_PATH).'inc/lib/zombie/zombie_manager.class.php';
    }

    private function zombie(string $name, string $lastLogin, int $active = 1): int
    {
        $username = 'zb_'.$name.'_'.getmypid().'_'.(++$this->seq);
        $this->conn->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, ?, ?, \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', \'[]\', 5, ?,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, NOW(), NOW(), \'\')',
            [$username, $username, $username.'@example.com', $username.'@example.com', 'zb'.$name, 'Last', $active]
        );
        $id = (int) $this->conn->lastInsertId();
        $this->conn->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (1, ?)', [$id]);
        $this->conn->insert('track_e_login', ['login_user_id' => $id, 'login_date' => $lastLogin, 'user_ip' => '10.0.0.1', 'access_url_id' => 1]);

        return $id;
    }

    private function mine(array $rows): array
    {
        return array_values(array_filter(array_column($rows, 'firstname'), static fn ($n) => str_starts_with((string) $n, 'zb')));
    }

    public function testOnlyUsersWhoseLastLoginIsBeforeTheCeilingAreListed(): void
    {
        $this->zombie('old', '2015-01-01 00:00:00');
        $id = $this->zombie('edge', '2020-01-01 00:00:00');
        $this->zombie('new', '2025-01-01 00:00:00');
        // An old login hidden by a newer one is not a zombie: only the LAST login counts.
        $twice = $this->zombie('twice', '2014-01-01 00:00:00');
        $this->conn->insert('track_e_login', ['login_user_id' => $twice, 'login_date' => '2026-01-01 00:00:00', 'user_ip' => '10.0.0.1', 'access_url_id' => 1]);

        $names = $this->mine(ZombieManager::listZombies('2020-01-01 00:00:00', true, null, null, 'firstname', 'asc'));

        $this->assertSame(['zbedge', 'zbold'], $names, 'the ceiling is inclusive');
        $this->assertGreaterThan(0, $id);
    }

    public function testInactiveUsersAreListedOnlyWhenAllUsersAreAsked(): void
    {
        $this->zombie('on', '2015-01-01 00:00:00');
        $this->zombie('off', '2015-01-01 00:00:00', 0);
        $this->zombie('gone', '2015-01-01 00:00:00', -2);

        $this->assertSame(['zbon'], $this->mine(ZombieManager::listZombies('2020-01-01', true, null, null, 'firstname', 'asc')));
        $this->assertSame(['zboff', 'zbon'], $this->mine(ZombieManager::listZombies('2020-01-01', false, null, null, 'firstname', 'asc')), 'soft deleted users never');
    }

    public function testSortColumnIsAllowlistedAndDirectionIsAscOrDesc(): void
    {
        $this->zombie('b', '2015-02-01 00:00:00');
        $this->zombie('a', '2015-03-01 00:00:00');
        $this->zombie('c', '2015-01-01 00:00:00');

        $this->assertSame(['zba', 'zbb', 'zbc'], $this->mine(ZombieManager::listZombies('2020-01-01', true, null, null, 'user.firstname', 'ASC')));
        $this->assertSame(['zbc', 'zbb', 'zba'], $this->mine(ZombieManager::listZombies('2020-01-01', true, null, null, 'firstname', 'desc')));
        $this->assertSame(['zbc', 'zbb', 'zba'], $this->mine(ZombieManager::listZombies('2020-01-01', true, null, null, 'login_date', 'asc')));
        // Not in the allowlist: falls back to the first name, and cannot inject.
        $this->assertSame(['zba', 'zbb', 'zbc'], $this->mine(ZombieManager::listZombies('2020-01-01', true, null, null, 'id; DROP TABLE user', 'asc')));
        // Anything that is not "asc" sorts descending.
        $this->assertSame(['zbc', 'zbb', 'zba'], $this->mine(ZombieManager::listZombies('2020-01-01', true, null, null, 'firstname', 'sideways')));
    }

    public function testPagingTakesCountRowsAfterTheOffsetOfTheFullSortedList(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $n) {
            $this->zombie($n, '2015-01-0'.($i + 1).' 00:00:00');
        }
        $ids = static fn (array $rows): array => array_map('intval', array_column($rows, 'id'));
        $full = $ids(ZombieManager::listZombies('2020-01-01', true, null, null, 'firstname', 'asc'));

        $this->assertSame(\array_slice($full, 2, 2), $ids(ZombieManager::listZombies('2020-01-01', true, 2, 2, 'firstname', 'asc')));
        $this->assertSame(\array_slice($full, 0, 3), $ids(ZombieManager::listZombies('2020-01-01', true, 0, 3, 'firstname', 'asc')));
        $this->assertSame(\array_slice($full, \count($full) - 1, 5), $ids(ZombieManager::listZombies('2020-01-01', true, \count($full) - 1, 5, 'firstname', 'asc')));
        $this->assertSame([], $ids(ZombieManager::listZombies('2020-01-01', true, \count($full), 5, 'firstname', 'asc')));
        $this->assertSame([], $ids(ZombieManager::listZombies('2020-01-01', true, 0, 0, 'firstname', 'asc')));
        $this->assertSame($full, $ids(ZombieManager::listZombies('2020-01-01', true, 0, null, 'firstname', 'asc')), 'both values are needed to page');
    }
}
