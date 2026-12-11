<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Multi URLs dashboard chart of logins per day (GET /admin/urls-data/logins): one point per day of the range,
 * with the number of logins and of distinct users, cut from the stored UTC login date.
 */
final class AccessUrlLoginsChartTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCountsLoginsAndDistinctUsersPerDayOfTheRange(): void
    {
        $client = self::createClient();
        $admin = $this->getAdmin();
        $connection = self::getContainer()->get('doctrine')->getConnection();
        $adminId = (int) $admin->getId();
        $other = (int) $connection->fetchOne('SELECT MIN(id) FROM '.$connection->quoteIdentifier('user').' WHERE id <> ?', [$adminId]);

        $insert = static function (int $userId, string $date) use ($connection): void {
            $connection->executeStatement(
                'INSERT INTO track_e_login (login_user_id, login_date, user_ip, access_url_id) VALUES (?, ?, ?, NULL)',
                [$userId, $date, '127.0.0.1']
            );
        };
        // 2001-02-03 (UTC): two logins of the admin and one of another user; 2001-02-04: one; 2001-02-10: outside the range.
        $insert($adminId, '2001-02-03 10:00:00');
        $insert($adminId, '2001-02-03 11:30:00');
        $insert($other, '2001-02-03 12:00:00');
        $insert($adminId, '2001-02-04 09:00:00');
        $insert($adminId, '2001-02-10 09:00:00');

        $client->loginUser($admin);
        $client->request('GET', '/admin/urls-data/logins?from=2001-02-03&to=2001-02-04');

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertSame(['2001-02-03', '2001-02-04'], $data['labels']);
        $this->assertSame([3, 1], $data['counts']);
        $this->assertSame([2, 1], $data['uniqueCounts']);
    }
}
