<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\State\Announcement;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Service\Announcement\RelativeSessionAnnouncementService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use ReflectionMethod;

/** Database integration: recipient eligibility and durable claims, without calling the mail transport. */
final class RelativeSessionAnnouncementDispatchTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private int $sequence = 0;

    public function testDueRecipientsAndClaimsAreIsolatedByEnrollmentAndPortal(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $portal = $this->getAccessUrl();
        $portalId = $portal->getId();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->setUrl($portal);
        $service = self::getContainer()->get(RelativeSessionAnnouncementService::class);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $connection->beginTransaction();

        try {
            $connection->update('settings', ['selected_value' => 'true'], ['access_url' => $portalId, 'category' => 'announcement', 'variable' => 'allow_scheduled_announcements']);
            $this->getEntityManager()->clear();
            $sessionId = $this->session($connection, $portalId, 30);
            $ruleId = $this->rule($connection, $sessionId, $portalId, 0, $now->modify('-3 days'));
            $first = $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::STUDENT, $now->modify('-2 days'));
            $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::STUDENT, $now->modify('-4 days'));
            $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::STUDENT, $now->modify('+1 day'));
            $this->enroll($connection, $sessionId, $this->user($connection, null), Session::STUDENT, $now->modify('-2 days'));
            $this->enroll($connection, $sessionId, $this->user($connection, $portalId, 0), Session::STUDENT, $now->modify('-2 days'));
            $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::GENERAL_COACH, $now->modify('-2 days'));
            self::assertSame(['due' => 1, 'sent' => 0, 'failed' => 0], $service->dispatch($portalId, $sessionId, true));
            self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM relative_scheduled_announcement_delivery WHERE announcement_id = ?', [$ruleId]));

            // Claiming a recipient is durable, including a claimed/failed delivery that cannot be retried blindly.
            $claim = new ReflectionMethod(RelativeSessionAnnouncementService::class, 'claim');
            self::assertIsArray($claim->invoke($service, $ruleId, $first, $portalId, $now));
            self::assertSame('claimed', $connection->fetchOne('SELECT status FROM relative_scheduled_announcement_delivery WHERE announcement_id = ? AND subscription_id = ?', [$ruleId, $first]));
            self::assertSame(0, $service->dispatch($portalId, $sessionId, true)['due']);
            $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::STUDENT, $now->modify('-1 day'));
            self::assertSame(1, $service->dispatch($portalId, $sessionId, true)['due']);
            self::assertSame(0, $service->dispatch($portalId + 999999, $sessionId, true)['due']);
            self::assertSame(1, \count($service->listForSession($sessionId, $portalId)));
            self::assertSame([], $service->listForSession($sessionId, $portalId + 999999));
            $connection->update('settings', ['selected_value' => 'false'], ['access_url' => $portalId, 'category' => 'announcement', 'variable' => 'allow_scheduled_announcements']);
            $this->getEntityManager()->clear();
            self::assertSame(0, $service->dispatch($portalId, $sessionId, true)['due']);
            // Concurrent or repeated claims are constrained by the database unique key.
            self::assertNull($claim->invoke($service, $ruleId, $first, $portalId, $now));
        } finally {
            $connection->rollBack();
            $this->getEntityManager()->clear();
        }
    }

    public function testDelayIsAddedToEachRegistrationAndMustFallBetweenTheRuleCreationAndNow(): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $portal = $this->getAccessUrl();
        $portalId = $portal->getId();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->setUrl($portal);
        $service = self::getContainer()->get(RelativeSessionAnnouncementService::class);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $connection->beginTransaction();

        try {
            $connection->update('settings', ['selected_value' => 'true'], ['access_url' => $portalId, 'category' => 'announcement', 'variable' => 'allow_scheduled_announcements']);
            $this->getEntityManager()->clear();
            $sessionId = $this->session($connection, $portalId, 30);
            $this->rule($connection, $sessionId, $portalId, 2, $now->modify('-10 days'));
            $due = [
                'two days ago: due right now' => $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::STUDENT, $now->modify('-2 days')),
                'three days ago: due yesterday' => $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::STUDENT, $now->modify('-3 days')),
                'registered before the rule but due after it' => $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::STUDENT, $now->modify('-11 days')),
            ];
            $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::STUDENT, $now->modify('-1 day')); // due tomorrow
            $this->enroll($connection, $sessionId, $this->user($connection, $portalId), Session::STUDENT, $now->modify('-13 days')); // due before the rule existed

            self::assertSame(\count($due), $service->dispatch($portalId, $sessionId, true)['due']);
        } finally {
            $connection->rollBack();
            $this->getEntityManager()->clear();
        }
    }

    private function session(Connection $connection, int $portalId, int $duration): int
    {
        $connection->executeStatement(
            'INSERT INTO session (title, duration, nbr_courses, nbr_users, nbr_classes, visibility, status, access_start_date, access_end_date, position, description) VALUES (?, ?, 0, 0, 0, 1, 0, NULL, NULL, 0, ?)',
            ['qa_b33_'.getmypid(), $duration, ''],
        );
        $id = (int) $connection->lastInsertId();
        $connection->insert('access_url_rel_session', ['session_id' => $id, 'access_url_id' => $portalId]);

        return $id;
    }

    private function rule(Connection $connection, int $sessionId, int $portalId, int $delay, DateTimeImmutable $created): int
    {
        $connection->insert('scheduled_announcements', ['subject' => 'QA relative', 'message' => '<p>Welcome</p>', 'date' => null, 'sent' => 0, 'session_id' => $sessionId]);
        $id = (int) $connection->lastInsertId();
        $connection->insert('relative_scheduled_announcement', ['announcement_id' => $id, 'access_url_id' => $portalId, 'delay_days' => $delay, 'created_at' => $created->format('Y-m-d H:i:s')]);

        return (int) $connection->lastInsertId();
    }

    private function user(Connection $connection, ?int $portalId, int $active = 1): int
    {
        $name = 'b33_'.getmypid().'_'.(++$this->sequence);
        $connection->executeStatement(
            "INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale, password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid, mfa_enabled, created_at, updated_at, official_code) VALUES (?, ?, ?, ?, 'QA', 'B33', 'en_US', 'x', 'UTC', 0, 0, 0, 'x', ?, 5, ?, UNHEX(REPLACE(UUID(), '-', '')), 0, NOW(), NOW(), '')",
            [$name, $name, $name.'@example.com', $name.'@example.com', '["ROLE_STUDENT"]', $active],
        );
        $id = (int) $connection->lastInsertId();
        if (null !== $portalId) {
            $connection->insert('access_url_rel_user', ['user_id' => $id, 'access_url_id' => $portalId]);
        }

        return $id;
    }

    private function enroll(Connection $connection, int $sessionId, int $userId, int $role, DateTimeImmutable $registered): int
    {
        $connection->insert('session_rel_user', ['session_id' => $sessionId, 'user_id' => $userId, 'relation_type' => $role, 'duration' => 0, 'registered_at' => $registered->format('Y-m-d H:i:s')]);

        return (int) $connection->lastInsertId();
    }
}
