<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Service\Reporting\ActivitiesAuditQuery;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;

final class ActivitiesAuditQueryTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $sequence = 0;

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function user(int $portal, int $active = 1): int
    {
        $name = 'qa10a_'.getmypid().'_'.(++$this->sequence);
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, \'F\', \'L\', \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', \'[]\', 5, ?,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, \'2020-01-01 00:00:00\', \'2020-01-01 00:00:00\', \'\')',
            [$name, $name, $name.'@example.test', $name.'@example.test', $active]
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (?, ?)', [$portal, $id]);

        return $id;
    }

    private function course(int $portal): int
    {
        $code = 'QA10A_'.getmypid().'_'.(++$this->sequence);
        $this->conn()->executeStatement(
            'INSERT INTO course (language_id, title, code, visual_code, directory, visibility, video_url, sticky,
                creation_date, subscribe, unsubscribe)
             VALUES (14, ?, ?, ?, ?, 2, \'\', 0, \'2020-01-01 00:00:00\', 1, 0)',
            [$code, $code, $code, $code]
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_course (c_id, access_url_id) VALUES (?, ?)', [$id, $portal]);

        return $id;
    }

    private function event(int $user, string $type, string $value, ?int $course = null, string $dataType = 'user_id', ?int $session = null): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO track_e_default (default_user_id, c_id, default_date, default_event_type, default_value_type, default_value, session_id)
             VALUES (?, ?, \'2020-05-01 10:00:00\', ?, ?, ?, ?)',
            [$user, $course, $type, $dataType, $value, $session]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function login(int $user, int $portal, string $date, string $ip): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO track_e_login (login_user_id, login_date, user_ip, logout_date, access_url_id) VALUES (?, ?, ?, NULL, ?)',
            [$user, $date, $ip, $portal]
        );
    }

    private function session(?int $portal): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO session (title, nbr_courses, nbr_users, nbr_classes, visibility, status, position) VALUES (?, 0, 0, 0, 1, 0, 0)',
            ['qa10a_session_'.getmypid().'_'.(++$this->sequence)]
        );
        $id = (int) $this->conn()->lastInsertId();
        if (null !== $portal) {
            $this->conn()->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, ?)', [$id, $portal]);
        }

        return $id;
    }

    public function testSessionOverviewAvailability(): void
    {
        $db = $this->conn();
        $db->executeStatement('INSERT INTO access_url (url, active, description, created_by, lft, rgt, lvl) VALUES (?, 1, ?, 1, 1, 2, 0)', ['https://qa10a-navigation.invalid/', '']);
        $other = (int) $db->lastInsertId();
        $user = $this->user(1);
        $local = $this->session(1);
        $foreign = $this->session($other);
        $unlinked = $this->session(null);
        $shared = $this->session(1);
        $db->executeStatement('INSERT INTO access_url_rel_session (session_id, access_url_id) VALUES (?, ?)', [$shared, $other]);
        $expected = [$local => true, $foreign => false, $unlinked => false, $shared => true, 0 => false];
        foreach (array_keys($expected) as $id) {
            $this->event($user, 'session_qa10a_navigation', '123', null, 'user_id', $id ?: null);
        }
        $query = new ActivitiesAuditQuery($db);
        // Unscoped audit (single portal): the navigation still checks active membership.
        $result = $query->page(null, false, true, 'UTC', '', 'session_qa10a_navigation', 1, 50, 'date', 'desc', 'all', 1);
        self::assertCount(5, $result['items']);
        foreach ($result['items'] as $item) {
            self::assertSame($expected[$item['sessionId']], $item['modernOverview']);
        }
        $scoped = $query->page(1, false, true, 'UTC', '', 'session_qa10a_navigation', 1, 50, 'date', 'desc', 'all', 1);
        self::assertCount(3, $scoped['items']);
        foreach ($scoped['items'] as $item) {
            self::assertSame($expected[$item['sessionId']], $item['modernOverview']);
        }
        // No active administrator membership: keep the existing legacy destination.
        $withoutOverview = $query->page(1, false, true, 'UTC', '', 'session_qa10a_navigation', 1, 50, 'date', 'desc');
        self::assertSame([false, false, false], array_column($withoutOverview['items'], 'modernOverview'));
    }

    public function testPortalScopePagingOrderingAndIpPrivacy(): void
    {
        $db = $this->conn();
        $db->executeStatement('INSERT INTO access_url (url, active, description, created_by, lft, rgt, lvl) VALUES (?, 1, \'\', 1, 1, 2, 0)', ['https://qa10a-other.invalid/']);
        $other = (int) $db->lastInsertId();
        $exclusive = $this->user(1);
        $shared = $this->user(1);
        $foreign = $this->user($other);
        $deleted = $this->user(1, -2);
        $db->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (?, ?)', [$other, $shared]);
        $mine = $this->course(1);
        $theirs = $this->course($other);
        $sharedCourse = $this->course(1);
        $db->executeStatement('INSERT INTO access_url_rel_course (c_id, access_url_id) VALUES (?, ?)', [$sharedCourse, $other]);
        $first = $this->event($shared, 'course_qa10a_a', '123', $mine);
        $second = $this->event($exclusive, 'user_qa10a_b', '456');
        $this->event($shared, 'course_qa10a_foreign', '987', $theirs);
        $this->event($shared, 'course_qa10a_ambiguous', '789', $sharedCourse);
        $this->event($shared, 'user_qa10a_shared', '111');
        $this->event($foreign, 'user_qa10a_foreign', '222');
        $this->event($deleted, 'user_qa10a_deleted', '333');
        $this->login($shared, 1, '2020-05-01 09:00:00', '192.0.2.1');
        $this->login($shared, $other, '2020-05-01 09:30:00', '192.0.2.2');
        $this->login($shared, 1, '2020-05-01 11:00:00', '192.0.2.3');
        $query = new ActivitiesAuditQuery($db);
        $result = $query->page(1, true, false, 'America/Lima', 'qa10a_', '', 1, 1, 'eventType', 'asc');
        self::assertSame(2, $result['total']);
        self::assertSame([$first], array_column($result['items'], 'id'));
        self::assertSame('192.0.2.1', $result['items'][0]['userIp']);
        self::assertSame('2020-05-01 05:00:00', $result['items'][0]['date']);
        $secondPage = $query->page(1, true, false, 'UTC', 'qa10a_', '', 2, 1, 'eventType', 'asc');
        self::assertSame([$second], array_column($secondPage['items'], 'id'));
        self::assertNull($secondPage['items'][0]['value']);
        $hidden = $query->page(1, true, true, 'UTC', '', 'course_qa10a_a', 1, 50, 'date', 'desc');
        self::assertSame([$first], array_column($hidden['items'], 'id'));
        self::assertArrayNotHasKey('userIp', $hidden['items'][0]);
        self::assertSame('123', $hidden['items'][0]['value']);
        self::assertSame(0, $query->page(1, true, false, 'UTC', '987', 'course_qa10a_foreign', 1, 50, 'date', 'desc')['total']);
        self::assertContains('course_qa10a_a', $query->eventTypes(1, true));
        self::assertNotContains('course_qa10a_foreign', $query->eventTypes(1, true));
        self::assertSame(1, $query->page(1, true, false, 'UTC', 'qa10a_', '', 1, 50, 'date', 'desc', 'Course')['total']);
        $global = $query->page(1, false, false, 'UTC', 'qa10a_', '', 1, 50, 'eventType', 'asc');
        self::assertSame(4, $global['total']);
        self::assertSame(1, $query->page(1, true, false, 'UTC', '123', 'course_qa10a_a', 1, 50, 'value', 'asc')['total']);
        self::assertSame(0, $query->page(1, true, true, 'UTC', '123', 'course_qa10a_a', 1, 50, 'value', 'asc')['total']);
    }
}
