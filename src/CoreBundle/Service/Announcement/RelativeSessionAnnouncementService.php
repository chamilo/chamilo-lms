<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Announcement;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Helpers\MailHelper;
use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Helpers\TrackingStatsHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use ExtraFieldValue;
use Psr\Log\LoggerInterface;
use Security;
use Throwable;

use const COURSEMANAGER;
use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const FILTER_VALIDATE_EMAIL;
use const PHP_URL_PATH;
use const PHP_URL_QUERY;

/** Shared dispatcher for the Symfony command and the legacy CLI cron. */
final readonly class RelativeSessionAnnouncementService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
        private MailHelper $mailHelper,
        private LoggerInterface $logger,
        private TrackingStatsHelper $trackingStatsHelper,
    ) {}

    public static function isDurationSession(Session $session): bool
    {
        return $session->getDuration() > 0;
    }

    public static function isDue(DateTimeInterface $registered, int $delay, DateTimeInterface $created, DateTimeInterface $now): bool
    {
        if ($delay < 0) {
            return false;
        }
        $due = DateTimeImmutable::createFromInterface($registered)->setTimezone(new DateTimeZone('UTC'))->modify('+'.$delay.' days');

        return $due >= $created && $due <= $now;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listForSession(int $sessionId, int $portalId): array
    {
        return $this->connection()->fetchAllAssociative(
            <<<'SQL'
                SELECT a.id, a.subject, a.message, r.delay_days, r.created_at,
                       (SELECT COUNT(*) FROM relative_scheduled_announcement_delivery d WHERE d.announcement_id = r.id AND d.status = 'sent') AS delivered,
                       (SELECT COUNT(*) FROM relative_scheduled_announcement_delivery d WHERE d.announcement_id = r.id AND d.status <> 'sent') AS unresolved
                FROM relative_scheduled_announcement r
                JOIN scheduled_announcements a ON a.id = r.announcement_id
                JOIN access_url_rel_session p ON p.session_id = a.session_id AND p.access_url_id = r.access_url_id
                WHERE a.session_id = :session AND r.access_url_id = :portal
                ORDER BY r.delay_days, a.id
                SQL,
            ['session' => $sessionId, 'portal' => $portalId],
        );
    }

    /**
     * @return array{due: int, sent: int, failed: int}
     */
    public function dispatch(int $portalId, ?int $sessionId = null, bool $dryRun = false): array
    {
        $result = ['due' => 0, 'sent' => 0, 'failed' => 0];
        $portal = $this->entityManager->find(AccessUrl::class, $portalId);
        if (!$portal instanceof AccessUrl || 1 !== $portal->getActive()) {
            return $result;
        }
        // Resolve and restore the preceding portal: CLI otherwise defaults to the main portal.
        $this->settingsManager->getSetting('announcement.allow_scheduled_announcements', true);
        $previous = $this->settingsManager->getUrl() ?? $this->entityManager->find(AccessUrl::class, 1);
        $this->settingsManager->setUrl($portal);

        try {
            if (!\in_array($this->settingsManager->getSetting('announcement.allow_scheduled_announcements', true), ['true', true, '1', 1], true)) {
                return $result;
            }
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $connection = $this->connection();
            // Only current learners of the schedule's own portal, not users of other portals or coaches.
            $sql = <<<'SQL'
                SELECT r.id AS rule_id, sr.id AS subscription_id, sr.registered_at, r.delay_days, r.created_at
                FROM relative_scheduled_announcement r
                JOIN scheduled_announcements a ON a.id = r.announcement_id AND a.date IS NULL
                JOIN session s ON s.id = a.session_id AND s.duration > 0
                JOIN access_url_rel_session ps ON ps.session_id = s.id AND ps.access_url_id = r.access_url_id
                JOIN session_rel_user sr ON sr.session_id = s.id AND sr.relation_type = :student
                JOIN user u ON u.id = sr.user_id AND u.active = 1
                JOIN access_url_rel_user pu ON pu.user_id = u.id AND pu.access_url_id = r.access_url_id
                LEFT JOIN relative_scheduled_announcement_delivery d ON d.announcement_id = r.id AND d.subscription_id = sr.id
                WHERE r.access_url_id = :portal AND d.id IS NULL
                  AND r.delay_days >= 0 AND sr.registered_at IS NOT NULL AND sr.registered_at <= :now
                SQL;
            $params = ['student' => Session::STUDENT, 'portal' => $portalId, 'now' => $now->format('Y-m-d H:i:s')];
            if (null !== $sessionId) {
                $sql .= ' AND s.id = :session';
                $params['session'] = $sessionId;
            }
            $sql .= ' ORDER BY r.id, sr.id';
            foreach ($connection->fetchAllAssociative($sql, $params) as $candidate) {
                $ruleId = (int) $candidate['rule_id'];
                $subscriptionId = (int) $candidate['subscription_id'];
                // The due date (registration + delay) is compared in PHP: date arithmetic on columns is not portable SQL.
                $utc = new DateTimeZone('UTC');
                if (!self::isDue(new DateTimeImmutable($candidate['registered_at'], $utc), (int) $candidate['delay_days'], new DateTimeImmutable($candidate['created_at'], $utc), $now)) {
                    continue;
                }
                $subscription = $this->entityManager->find(SessionRelUser::class, $subscriptionId);
                if (!$subscription instanceof SessionRelUser || !$this->canReceive($subscription, $now)) {
                    continue;
                }
                ++$result['due'];
                if ($dryRun) {
                    continue;
                }
                // Claim before contacting the mail transport. A crashed or uncertain send is never retried automatically.
                $row = $this->claim($ruleId, $subscriptionId, $portalId, $now);
                if (null === $row) {
                    continue;
                }
                $status = 'failed';

                try {
                    if ($this->send($row, $subscription, $portal)) {
                        $status = 'sent';
                    }
                } catch (Throwable $exception) {
                    $this->logger->error('Relative session announcement delivery failed.', ['rule' => $ruleId, 'subscription' => $subscriptionId, 'exception' => $exception::class]);
                }
                $connection->update('relative_scheduled_announcement_delivery', ['status' => $status], ['announcement_id' => $ruleId, 'subscription_id' => $subscriptionId]);
                ++$result[$status];
            }
        } finally {
            if (null !== $previous) {
                $this->settingsManager->setUrl($previous);
            }
        }

        return $result;
    }

    private function canReceive(SessionRelUser $subscription, DateTimeImmutable $now): bool
    {
        $session = $subscription->getSession();
        $user = $subscription->getUser();
        if (!$session instanceof Session || !self::isDurationSession($session) || !$user->isActive() || Session::STUDENT !== $subscription->getRelationType()) {
            return false;
        }
        // Access expiry remains based on first course access, not registration.
        $firstAccess = $user->getFirstAccessToSession($session);
        $duration = (int) $session->getDuration() + $subscription->getDuration();

        return $duration > 0 && (null === $firstAccess || $firstAccess->getLoginCourseDate()->getTimestamp() + $duration * 86400 > $now->getTimestamp());
    }

    private function claim(int $ruleId, int $subscriptionId, int $portalId, DateTimeImmutable $now): ?array
    {
        $connection = $this->connection();
        $connection->beginTransaction();

        try {
            $row = $connection->fetchAssociative(
                <<<'SQL'
                    SELECT a.id, a.subject, a.message, r.delay_days, r.created_at, sr.registered_at
                    FROM relative_scheduled_announcement r
                    JOIN scheduled_announcements a ON a.id = r.announcement_id AND a.date IS NULL
                    JOIN session s ON s.id = a.session_id AND s.duration > 0
                    JOIN access_url_rel_session ps ON ps.session_id = s.id AND ps.access_url_id = r.access_url_id
                    JOIN session_rel_user sr ON sr.session_id = s.id AND sr.relation_type = :student
                    JOIN user u ON u.id = sr.user_id AND u.active = 1
                    JOIN access_url_rel_user pu ON pu.user_id = u.id AND pu.access_url_id = r.access_url_id
                    WHERE r.id = :rule AND sr.id = :subscription AND r.access_url_id = :portal
                    SQL.RowLock::forUpdate($connection),
                ['student' => Session::STUDENT, 'rule' => $ruleId, 'subscription' => $subscriptionId, 'portal' => $portalId],
            );
            $utc = new DateTimeZone('UTC');
            if (false === $row || !self::isDue(new DateTimeImmutable($row['registered_at'], $utc), (int) $row['delay_days'], new DateTimeImmutable($row['created_at'], $utc), $now)) {
                $connection->commit();

                return null;
            }
            $connection->insert('relative_scheduled_announcement_delivery', [
                'announcement_id' => $ruleId,
                'subscription_id' => $subscriptionId,
                'status' => 'claimed',
                'attempted_at' => $now->format('Y-m-d H:i:s'),
            ]);
            $connection->commit();

            return $row;
        } catch (UniqueConstraintViolationException) {
            $connection->rollBack();

            return null;
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    private function send(array $row, SessionRelUser $subscription, AccessUrl $portal): bool
    {
        $session = $subscription->getSession();
        $user = $subscription->getUser();
        $coaches = $session->getGeneralCoaches();
        $names = [];
        $emails = [];
        foreach ($coaches as $coach) {
            if (!$coach->isActive() || false === $this->connection()->fetchOne('SELECT 1 FROM access_url_rel_user WHERE access_url_id = ? AND user_id = ?', [$portal->getId(), $coach->getId()])) {
                continue;
            }
            $names[] = $coach->getFullName();
            $emails[] = $coach->getEmail();
        }
        $firstAccess = $user->getFirstAccessToSession($session);
        $start = $firstAccess?->getLoginCourseDate();
        $end = null === $start ? null : DateTimeImmutable::createFromInterface($start)->modify('+'.((int) $session->getDuration() + $subscription->getDuration()).' days');
        $progress = '0%';
        $firstCourse = $session->getCourses()->first();
        if (false !== $firstCourse && str_contains($row['message'], '((lp_progress))')) {
            $course = $firstCourse->getCourse();
            $value = $this->trackingStatsHelper->getUserVisibleLpProgress((int) $user->getId(), $course, $session);
            $progress = ($value ?? 0).'%';
        }
        $tags = [
            '((session_name))' => $session->getTitle(),
            '((session_start_date))' => $start?->format('Y-m-d H:i:s') ?? '',
            '((session_end_date))' => $end?->format('Y-m-d H:i:s') ?? '',
            '((general_tutor))' => implode(' - ', $names),
            '((general_tutor_email))' => implode(' - ', $emails),
            '((general_coach))' => implode(' - ', $names),
            '((general_coach_email))' => implode(' - ', $emails),
            '((user_complete_name))' => $user->getFullName(),
            '((user_first_name))' => $user->getFirstname() ?? '',
            '((user_last_name))' => $user->getLastname() ?? '',
            '((user_firstname))' => $user->getFirstname() ?? '',
            '((user_lastname))' => $user->getLastname() ?? '',
            '((lp_progress))' => $progress,
        ];
        $message = strtr($row['message'], array_map(static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $tags));
        // Validate again after substituting values, including placeholders used in attributes.
        $message = (string) Security::remove_XSS($message, COURSEMANAGER);
        // The existing scheduled-announcement attachment is a downloadable asset link.
        $attachment = (new ExtraFieldValue('scheduled_announcement'))->get_values_by_handler_and_field_variable((int) $row['id'], 'attachment', true);
        if (!empty($attachment['url'])) {
            $path = parse_url($attachment['url'], PHP_URL_PATH);
            if (\is_string($path) && str_starts_with($path, '/') && !str_starts_with($path, '//')) {
                $url = rtrim($portal->getUrl(), '/').$path;
                $query = parse_url($attachment['url'], PHP_URL_QUERY);
                if (\is_string($query) && '' !== $query) {
                    $url .= '?'.$query;
                }
                $message .= '<p><a href="'.htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">'.htmlspecialchars(basename($path), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</a></p>';
            }
        }
        $reply = [];
        if (isset($emails[0]) && filter_var($emails[0], FILTER_VALIDATE_EMAIL)) {
            $reply['reply_to'] = ['mail' => $emails[0], 'name' => $names[0]];
        }

        return $this->mailHelper->send($user->getFullName(), $user->getEmail(), $row['subject'], $message, extra_headers: $reply);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
