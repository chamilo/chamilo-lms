<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Helpers\InsertIfAbsentHelper;
use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Service\StudentSuccess\LearnerCoachPromptFactory;
use Chamilo\CoreBundle\Service\StudentSuccess\LearnerQuotaWindow;
use Chamilo\CoreBundle\Service\StudentSuccess\LearnerSelfServiceSettings;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use RuntimeException;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;

/** DBAL is used for scoped queries and atomic quota reservations; no raw result is serialized. */
final readonly class StudentSuccessLearnerAnalysisRepository
{
    public const string TABLE = 'student_success_learner_analysis';
    public const int RESERVATION_TOKENS = 16000;
    private const string CONTEXT = 'user_id = :user AND course_id = :course AND COALESCE(session_id, 0) = :session AND access_url_id = :url';

    public function __construct(
        private Connection $db
    ) {}

    public static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public function quota(array $context, array $settings, DateTimeImmutable $now): array
    {
        $bounds = LearnerQuotaWindow::bounds($now, $settings['zone'], $settings['period']);
        $start = self::date($bounds['start']);
        $end = self::date($bounds['end']);
        $used = (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.self::TABLE.' WHERE '.self::CONTEXT." AND status IN ('completed','deleted_by_user') AND completed_at >= :start AND completed_at < :end", $context + ['start' => $start, 'end' => $end]);
        $last = $this->db->fetchOne('SELECT MAX(completed_at) FROM '.self::TABLE.' WHERE '.self::CONTEXT." AND status IN ('completed','deleted_by_user')", $context);
        $pending = (bool) $this->db->fetchOne('SELECT 1 FROM '.self::TABLE.' WHERE '.self::CONTEXT." AND status = 'pending' LIMIT 1", $context);
        $month = LearnerQuotaWindow::bounds($now, $settings['zone'], 'month');
        $tokens = (int) $this->db->fetchOne('SELECT COALESCE(SUM(total_tokens), 0) FROM '.self::TABLE.' WHERE access_url_id = :url AND created_at >= :start AND created_at < :end', ['url' => $context['url'], 'start' => self::date($month['start']), 'end' => self::date($month['end'])]);
        $quota = LearnerQuotaWindow::evaluate($now, $settings['zone'], $settings['period'], $settings['max'], $used, $settings['cooldown'], $last ? new DateTimeImmutable((string) $last, new DateTimeZone('UTC')) : null, $pending, $settings['budget'], $tokens);
        // Reserve conservatively before the provider call, including parallel users on the same portal.
        if (null === $quota['blockedReason'] && $settings['budget'] > 0 && $tokens + self::RESERVATION_TOKENS > $settings['budget']) {
            $quota['blockedReason'] = 'budget_exhausted';
            $quota['nextAllowedAt'] = $month['end'];
        }
        foreach (['periodStart', 'periodEnd', 'nextAllowedAt'] as $key) {
            $quota[$key] = $quota[$key]?->format(DATE_ATOM);
        }
        $quota['period'] = $settings['period'];

        return $quota;
    }

    public function noticeAccepted(array $context, string $version): bool
    {
        return (bool) $this->db->fetchOne('SELECT 1 FROM student_success_learner_notice WHERE user_id = ? AND course_id = ? AND access_url_id = ? AND notice_version = ?', [$context['user'], $context['course'], $context['url'], $version]);
    }

    public function acceptNotice(array $context, string $version, DateTimeImmutable $now): void
    {
        $key = ['user_id' => $context['user'], 'course_id' => $context['course'], 'access_url_id' => $context['url']];
        if (!InsertIfAbsentHelper::insert($this->db, 'student_success_learner_notice', $key + ['notice_version' => $version, 'accepted_at' => self::date($now)], array_keys($key))) {
            $this->db->update('student_success_learner_notice', ['notice_version' => $version, 'accepted_at' => self::date($now)], $key);
        }
    }

    public function insert(array $context, array $prompt, DateTimeImmutable $now, string $status, ?string $error = null, bool $share = false): int
    {
        $this->db->insert(self::TABLE, [
            'user_id' => $context['user'], 'course_id' => $context['course'], 'session_id' => $context['session'] ?: null, 'access_url_id' => $context['url'],
            'status' => $status, 'error_code' => $error, 'share_allowed' => $share ? 1 : 0, 'audience' => $prompt['audience'], 'language' => $prompt['language'],
            'prompt_version' => LearnerCoachPromptFactory::PROMPT_VERSION,
            'created_at' => self::date($now), 'total_tokens' => 'pending' === $status ? self::RESERVATION_TOKENS : 0, 'usage_estimated' => 'pending' === $status ? 1 : 0,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function reserve(array $context, array $settings, array $prompt, DateTimeImmutable $now): array
    {
        return $this->db->transactional(function () use ($context, $settings, $prompt, $now): array {
            // Serialize the short check-and-insert transaction across every worker for this URL.
            if (!$this->db->fetchOne('SELECT id FROM access_url WHERE id = ?'.RowLock::forUpdate($this->db), [$context['url']])) {
                throw new RuntimeException('Invalid portal context.');
            }
            $quota = $this->quota($context, $settings, $now);
            $reason = $quota['blockedReason'];
            if (null === $reason && !$this->noticeAccepted($context, LearnerSelfServiceSettings::noticeVersion($settings))) {
                $reason = 'notice_required';
                $quota['blockedReason'] = $reason;
            }
            $id = $this->insert($context, $prompt, $now, null === $reason ? 'pending' : 'rejected', $reason, $settings['share']);

            return ['id' => $id, 'quota' => $quota];
        });
    }

    public function finish(int $id, array $fields): void
    {
        $this->db->update(self::TABLE, $fields, ['id' => $id, 'status' => 'pending']);
    }

    public function linkUsage(int $id, int $userId, string $provider, string $marker, string $digest, int $bytes): array
    {
        // Match only the unique marker in this request's provider preview, never another user's or call's log.
        $rows = $this->db->fetchAllAssociative("SELECT id, prompt_tokens, completion_tokens, total_tokens, ai_model FROM ai_requests WHERE user_id = ? AND ai_provider = ? AND tool_item_id IS NULL AND tool_name IN ('chat','generateText','student_success_self_service') AND request_text LIKE ? ORDER BY id", [$userId, $provider, '%'.$marker.'%']);
        if ([] === $rows) {
            return ['usage_estimated' => 1, 'total_tokens' => self::RESERVATION_TOKENS];
        }
        $usage = ['ai_request_id' => (int) $rows[0]['id'], 'ai_model' => $rows[0]['ai_model'], 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0, 'usage_estimated' => 0];
        foreach ($rows as $row) {
            foreach (['prompt_tokens', 'completion_tokens', 'total_tokens'] as $key) {
                $usage[$key] += max(0, (int) $row[$key]);
            }
            $this->db->update('ai_requests', ['tool_name' => 'student_success_self_service', 'tool_item_id' => $id, 'request_text' => 'Student Success learner analysis; profile=learner; payload_sha256='.$digest.'; payload_bytes='.$bytes], ['id' => $row['id'], 'user_id' => $userId]);
        }
        if (0 === $usage['total_tokens']) {
            $usage['total_tokens'] = self::RESERVATION_TOKENS;
            $usage['usage_estimated'] = 1;
        }

        return $usage;
    }

    public function history(array $context, int $page, bool $shareOnly = false): array
    {
        $offset = (max(1, min(10000, $page)) - 1) * 10;
        $sharing = $shareOnly ? ' AND share_allowed = 1' : '';
        $rows = $this->db->fetchAllAssociative('SELECT id, completed_at, audience, language, result FROM '.self::TABLE.' WHERE '.self::CONTEXT." AND status = 'completed' AND result IS NOT NULL".$sharing.' ORDER BY completed_at DESC, id DESC LIMIT 11 OFFSET '.$offset, $context);

        return ['items' => array_map(self::dto(...), \array_slice($rows, 0, 10)), 'hasNext' => \count($rows) > 10];
    }

    public function get(array $context, int $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT id, completed_at, audience, language, result FROM '.self::TABLE.' WHERE '.self::CONTEXT." AND id = :id AND status = 'completed' AND result IS NOT NULL", $context + ['id' => $id]);

        return false === $row ? null : self::dto($row);
    }

    public function delete(array $context, ?int $id, DateTimeImmutable $now): int
    {
        $parameters = $context + ['date' => self::date($now)];
        $filter = '';
        if (null !== $id) {
            $parameters['id'] = $id;
            $filter = ' AND id = :id';
        }

        return $this->db->executeStatement('UPDATE '.self::TABLE." SET status = 'deleted_by_user', result = NULL, payload_stats = NULL, payload_sha256 = NULL, deleted_at = :date WHERE ".self::CONTEXT." AND status = 'completed'".$filter, $parameters);
    }

    private static function dto(array $row): array
    {
        return ['id' => (int) $row['id'], 'completedAt' => (new DateTimeImmutable($row['completed_at'], new DateTimeZone('UTC')))->format(DATE_ATOM), 'audience' => $row['audience'], 'language' => $row['language'], 'analysis' => json_decode($row['result'], true, 32, JSON_THROW_ON_ERROR)];
    }
}
