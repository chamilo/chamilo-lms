<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Announcement;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\MailHelper;
use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Throwable;

use const FILTER_VALIDATE_EMAIL;

/** Portal-scoped recurring mail; preview never reserves a delivery or contacts the mailer. */
final readonly class TrainingFollowUpService
{
    private const int PAGE_SIZE = 200;
    private const string DELIVERY_TABLE = 'training_follow_up_delivery';

    // All three portal memberships are required, even for courses shared between sessions.
    private const string CANDIDATES = <<<'SQL'
        SELECT scu.id AS subscription_id, scu.c_id, scu.session_id, scu.user_id,
               scu.subscription_date, sr.registered_at, sr.duration AS extra_duration,
               sr.access_start_date AS learner_start, sr.access_end_date AS learner_end,
               s.access_start_date AS session_start, s.access_end_date AS session_end,
               s.duration, s.title AS session_name, c.title AS course_name,
               u.firstname, u.lastname, u.email, d.attempted_at, d.status AS delivery_status, d.attempts
        FROM session_rel_course_rel_user scu
        JOIN session_rel_course sc ON sc.session_id = scu.session_id AND sc.c_id = scu.c_id
        JOIN session_rel_user sr ON sr.session_id = scu.session_id AND sr.user_id = scu.user_id AND sr.relation_type = :student
        JOIN session s ON s.id = scu.session_id
        JOIN course c ON c.id = scu.c_id AND c.deleted_at IS NULL
        JOIN user u ON u.id = scu.user_id
        JOIN access_url p ON p.id = :portal AND p.active = 1
        LEFT JOIN training_follow_up_delivery d ON d.subscription_id = scu.id AND d.access_url_id = p.id
        WHERE scu.status = :student AND scu.visibility = 1 AND u.active = :active
          AND (u.expiration_date IS NULL OR u.expiration_date > :now)
          AND s.status NOT IN (:finished, :cancelled) AND c.visibility NOT IN (:closed, :hidden)
          AND COALESCE(sr.moved_to, 0) = 0
          AND NOT EXISTS (SELECT 1 FROM session_rel_user coaches WHERE coaches.session_id = s.id AND coaches.user_id = u.id AND coaches.relation_type IN (:general_coach, :session_admin))
          AND NOT EXISTS (SELECT 1 FROM session_rel_course_rel_user coaches WHERE coaches.session_id = s.id AND coaches.c_id = c.id AND coaches.user_id = u.id AND coaches.status = :course_coach)
          AND EXISTS (SELECT 1 FROM access_url_rel_session ps WHERE ps.session_id = s.id AND ps.access_url_id = p.id)
          AND EXISTS (SELECT 1 FROM access_url_rel_course pc WHERE pc.c_id = c.id AND pc.access_url_id = p.id)
          AND EXISTS (SELECT 1 FROM access_url_rel_user pu WHERE pu.user_id = u.id AND pu.access_url_id = p.id)
          AND (d.status IS NULL OR (d.status IN ('sent', 'failed') AND d.attempted_at <= :cutoff))
        SQL;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
        private MailerInterface $mailer,
        private MailHelper $mailHelper,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return array{enabled: bool, checked: int, due: int, sent: int, failed: int, skipped: int}
     */
    public function dispatch(int $portalId, ?int $sessionId, int $limit, bool $send = false, ?DateTimeImmutable $now = null): array
    {
        if ($portalId < 1 || (null !== $sessionId && $sessionId < 1) || $limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Invalid training follow-up scope or limit.');
        }
        $portal = $this->entityManager->find(AccessUrl::class, $portalId);
        if (!$portal instanceof AccessUrl || 1 !== $portal->getActive()) {
            throw new InvalidArgumentException('The access URL does not exist or is inactive.');
        }
        $db = $this->connection();
        if ($send && $db->isTransactionActive()) {
            throw new InvalidArgumentException('Sending requires an independent database transaction.');
        }
        if (null !== $sessionId && false === $db->fetchOne('SELECT 1 FROM access_url_rel_session WHERE session_id = ? AND access_url_id = ?', [$sessionId, $portalId])) {
            throw new InvalidArgumentException('The session does not belong to the selected access URL.');
        }
        // A sub-portal must opt in itself; inheriting the main portal setting is not sufficient.
        $this->settingsManager->getSetting('crons.'.TrainingFollowUpPolicy::ENABLED, true);
        $previous = $this->settingsManager->getUrl() ?? $this->entityManager->find(AccessUrl::class, 1);
        $this->settingsManager->setUrl($portal);

        try {
            $values = [];
            foreach (TrainingFollowUpPolicy::DEFAULTS as $variable => $default) {
                $values[$variable] = $this->settingsManager->getSetting('crons.'.$variable, true);
            }
            $local = $db->fetchFirstColumn('SELECT selected_value FROM settings WHERE category = ? AND variable = ? AND access_url = ? AND subkey IS NULL', ['crons', TrainingFollowUpPolicy::ENABLED, $portalId]);
            $enabled = ['true'] === $local && \in_array($values[TrainingFollowUpPolicy::ENABLED], ['true', true, '1', 1], true);
            $result = ['enabled' => $enabled, 'checked' => 0, 'due' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];
            if ($send && !$enabled) {
                return $result;
            }
            $days = TrainingFollowUpPolicy::validate($values);
            $now = ($now ?? TrainingFollowUpPolicy::utc('now'))->setTimezone(new DateTimeZone('UTC'));
            // Capture the configured sender before claiming anything. A bad sender must not consume claims.
            $sender = $send ? $this->mailHelper->getPlatformFromAddress() : null;
            $params = [
                'portal' => $portalId,
                'student' => Session::STUDENT,
                'general_coach' => Session::GENERAL_COACH,
                'session_admin' => Session::SESSION_ADMIN,
                'course_coach' => Session::COURSE_COACH,
                'active' => User::ACTIVE,
                'finished' => Session::STATUS_FINISHED,
                'cancelled' => Session::STATUS_CANCELLED,
                'closed' => Course::CLOSED,
                'hidden' => Course::HIDDEN,
                'now' => $now->format('Y-m-d H:i:s'),
                'cutoff' => $now->modify('-'.$days.' days')->format('Y-m-d H:i:s'),
            ];
            $sql = self::CANDIDATES;
            if (null !== $sessionId) {
                $sql .= ' AND scu.session_id = :session';
                $params['session'] = $sessionId;
            }
            $cursor = 0;
            do {
                $rows = $db->fetchAllAssociative($sql.' AND scu.id > :cursor ORDER BY scu.id ASC LIMIT '.self::PAGE_SIZE, $params + ['cursor' => $cursor]);
                foreach ($rows as $row) {
                    $cursor = (int) $row['subscription_id'];
                    ++$result['checked'];
                    $message = $this->message($row, $portal, $values, $days, $now);
                    if (null === $message) {
                        ++$result['skipped'];

                        continue;
                    }
                    ++$result['due'];
                    if ($send && null !== $sender) {
                        // Re-read eligibility under a lock on the enrollment, then commit the claim before sending.
                        $message = $this->claim($sql, $params, $cursor, $portal, $values, $days, $now);
                        if (null === $message) {
                            ++$result['skipped'];
                        } else {
                            $status = 'failed';

                            try {
                                $this->mailer->send((new Email())->from($sender)->to($message['email'])->subject($message['subject'])->text($message['body']));
                                $status = 'sent';
                            } catch (Throwable $exception) {
                                // Do not log message contents or learner addresses.
                                $this->logger->error('Training follow-up delivery failed.', ['portal' => $portalId, 'subscription' => $cursor, 'exception' => $exception::class]);
                            }
                            $db->update(self::DELIVERY_TABLE, ['status' => $status], ['access_url_id' => $portalId, 'subscription_id' => $cursor, 'status' => 'claimed']);
                            ++$result[$status];
                        }
                    }
                    if ($result['due'] >= $limit) {
                        break 2;
                    }
                }
            } while (self::PAGE_SIZE === \count($rows));

            return $result;
        } finally {
            if (null !== $previous) {
                $this->settingsManager->setUrl($previous);
            }
        }
    }

    /**
     * @return array{email: string, subject: string, body: string}|null
     */
    private function claim(string $sql, array $params, int $subscription, AccessUrl $portal, array $values, int $days, DateTimeImmutable $now): ?array
    {
        $db = $this->connection();

        return $db->transactional(function () use ($db, $sql, $params, $subscription, $portal, $values, $days, $now): ?array {
            if (false === $db->fetchOne('SELECT id FROM session_rel_course_rel_user WHERE id = ?'.RowLock::forUpdate($db), [$subscription])) {
                return null;
            }
            $row = $db->fetchAssociative($sql.' AND scu.id = :subscription'.RowLock::forUpdate($db, 'scu'), $params + ['subscription' => $subscription]);
            if (false === $row) {
                return null;
            }
            $message = $this->message($row, $portal, $values, $days, $now);
            if (null === $message) {
                return null;
            }
            $claim = ['status' => 'claimed', 'attempted_at' => $now->format('Y-m-d H:i:s'), 'attempts' => (int) $row['attempts'] + 1];
            $key = ['access_url_id' => $portal->getId(), 'subscription_id' => $subscription];
            if (null === $row['attempted_at']) {
                $db->insert(self::DELIVERY_TABLE, $claim + $key);
            } else {
                $db->update(self::DELIVERY_TABLE, $claim, $key);
            }

            return $message;
        });
    }

    /**
     * @return array{email: string, subject: string, body: string}|null
     */
    private function message(array $row, AccessUrl $portal, array $values, int $days, DateTimeImmutable $now): ?array
    {
        if (!filter_var($row['email'], FILTER_VALIDATE_EMAIL)
            || !TrainingFollowUpPolicy::withinDates($row['session_start'], $row['session_end'], $now)
            || !TrainingFollowUpPolicy::withinDates($row['learner_start'], $row['learner_end'], $now)) {
            return null;
        }
        $start = TrainingFollowUpPolicy::utc($row['registered_at']);
        foreach ([$row['subscription_date'], $row['session_start'], $row['learner_start']] as $date) {
            if (null !== $date && TrainingFollowUpPolicy::utc($date) > $start) {
                $start = TrainingFollowUpPolicy::utc($date);
            }
        }
        $last = null !== $row['attempted_at'] ? TrainingFollowUpPolicy::utc($row['attempted_at']) : null;
        if (!TrainingFollowUpPolicy::isDue($start, $last, $row['delivery_status'], $days, $now)) {
            return null;
        }
        $end = null;
        foreach ([$row['session_end'], $row['learner_end']] as $date) {
            if (null !== $date && (null === $end || TrainingFollowUpPolicy::utc($date) < $end)) {
                $end = TrainingFollowUpPolicy::utc($date);
            }
        }
        // Duration-based sessions start at the first course access, not at registration.
        if ((int) $row['duration'] > 0 && null === $row['session_start'] && null === $row['session_end']) {
            $duration = (int) $row['duration'] + (int) $row['extra_duration'];
            if ($duration <= 0) {
                return null;
            }
            $first = $this->connection()->fetchOne('SELECT MIN(login_course_date) FROM track_e_course_access WHERE user_id = ? AND session_id = ?', [(int) $row['user_id'], (int) $row['session_id']]);
            if (\is_string($first) && '' !== $first) {
                $durationEnd = TrainingFollowUpPolicy::utc($first)->modify('+'.$duration.' days');
                if (null === $end || $durationEnd < $end) {
                    $end = $durationEnd;
                }
            }
        }
        if (null !== $end && $end <= $now) {
            return null;
        }
        $criterion = $values[TrainingFollowUpPolicy::CRITERION];
        $progress = 'certificate' === $criterion && !str_contains($values[TrainingFollowUpPolicy::SUBJECT].$values[TrainingFollowUpPolicy::BODY], '((lp_progress))') ? null : $this->progress($row, $now);
        $certificate = 'progress' === $criterion ? null : $this->certificateIssued($row);
        if (!TrainingFollowUpPolicy::matches($criterion, $progress, $certificate)) {
            return null;
        }
        $remaining = TrainingFollowUpPolicy::remainingDays($end, $now);
        $tags = [
            '((user_first_name))' => (string) $row['firstname'],
            '((user_last_name))' => (string) $row['lastname'],
            '((user_complete_name))' => trim($row['firstname'].' '.$row['lastname']),
            '((course_name))' => (string) $row['course_name'],
            '((session_name))' => (string) $row['session_name'],
            '((session_end_date))' => null === $end ? 'Not available' : $end->format('Y-m-d').' UTC',
            '((remaining_days))' => null === $remaining ? 'Not available' : (string) $remaining,
            '((lp_progress))' => null === $progress ? 'Not available' : number_format($progress, 1, '.', '').'%',
            '((portal_url))' => $portal->getUrl(),
        ];
        [$subject, $body] = TrainingFollowUpPolicy::render($values[TrainingFollowUpPolicy::SUBJECT], $values[TrainingFollowUpPolicy::BODY], $tags);

        if ('' === trim($subject) || \strlen($subject) > 998 || \strlen($body) > 200000) {
            return null;
        }

        return ['email' => $row['email'], 'subject' => $subject, 'body' => $body];
    }

    private function progress(array $row, DateTimeImmutable $now): ?float
    {
        // Same resource-link and latest-view model as the course reporting service. Restrict
        // to published, general learning paths rather than misclassifying restricted content.
        $links = $this->connection()->fetchAllAssociative(
            <<<'SQL'
                SELECT lp.iid, lp.subscribe_users, lp.published_on, lp.expired_on,
                       rl.session_id, rl.visibility, rl.start_visibility_at, rl.end_visibility_at,
                       rl.group_id, rl.usergroup_id, rl.user_id
                FROM c_lp lp JOIN resource_link rl ON rl.resource_node_id = lp.resource_node_id
                WHERE rl.c_id = :course AND rl.deleted_at IS NULL
                  AND (rl.session_id IS NULL OR rl.session_id = 0 OR rl.session_id = :session)
                SQL,
            ['course' => (int) $row['c_id'], 'session' => (int) $row['session_id']],
        );
        $paths = TrainingFollowUpPolicy::commonPaths($links, (int) $row['session_id'], $now);
        if (null === $paths || [] === $paths) {
            return null;
        }
        $views = $this->connection()->fetchAllAssociative(
            'SELECT lp_id, progress FROM c_lp_view WHERE c_id = :course AND session_id = :session AND user_id = :user AND lp_id IN (:paths) ORDER BY view_count DESC, iid ASC',
            ['course' => (int) $row['c_id'], 'session' => (int) $row['session_id'], 'user' => (int) $row['user_id'], 'paths' => $paths],
            ['paths' => ArrayParameterType::INTEGER],
        );

        return TrainingFollowUpPolicy::progress($paths, $views);
    }

    private function certificateIssued(array $row): ?bool
    {
        $db = $this->connection();
        // A missing certificate is actionable only if a certificate-enabled gradebook
        // exists in this exact session/course. Do not confuse issuance with downloading.
        $category = $db->fetchAssociative('SELECT id, generate_certificates FROM gradebook_category WHERE c_id = ? AND session_id = ? AND (parent_id IS NULL OR parent_id = 0) ORDER BY id DESC LIMIT 1', [(int) $row['c_id'], (int) $row['session_id']]);
        if (false === $category || 1 !== (int) $category['generate_certificates']) {
            return null;
        }

        return false !== $db->fetchOne('SELECT 1 FROM gradebook_certificate WHERE cat_id = ? AND user_id = ? LIMIT 1', [(int) $category['id'], (int) $row['user_id']]);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
