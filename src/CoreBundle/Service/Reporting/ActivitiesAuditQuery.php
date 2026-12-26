<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Exception;
use ReflectionClass;

use const FILTER_VALIDATE_IP;
use const SORT_STRING;

/** Administrative activity log. The internal course report has its own unchanged query. */
final readonly class ActivitiesAuditQuery
{
    private const GROUPS = [
        'Course' => ['course'], 'Session' => ['session'], 'User' => ['user'], 'Social' => ['soc'],
        'Message' => ['msg', 'message'], 'Wiki' => ['wiki'], 'Resource' => ['resource'], 'Webservice' => ['ws'],
    ];

    public function __construct(
        private Connection $connection
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function page(?int $portalId, bool $restricted, bool $hideIp, string $timezone, string $keyword, string $event, int $page, int $size, string $sort, string $direction, string $group = 'all', ?int $overviewPortalId = null): array
    {
        $query = $this->scopedQuery($portalId, $restricted);
        $valueAllowed = $restricted ? '(COALESCE(t.c_id, 0) > 0 OR COALESCE(t.session_id, 0) > 0)' : '1 = 1';
        // Raw structured payloads can contain hidden data. Search only scalar metadata; when IPs
        // are hidden, do not use raw payloads as a search or ordering side channel.
        $platform = $this->connection->getDatabasePlatform();
        $scalarPattern = "'^[a-zA-Z0-9_. ,;-]+$'";
        $safeScalar = match (true) {
            $platform instanceof AbstractMySQLPlatform => 't.default_value REGEXP '.$scalarPattern,
            $platform instanceof PostgreSQLPlatform => 't.default_value ~ '.$scalarPattern,
            $platform instanceof OraclePlatform => 'REGEXP_LIKE(t.default_value, '.$scalarPattern.')',
            // No regular expressions on SQL Server: no character outside the set, and not empty.
            $platform instanceof SQLServerPlatform => "t.default_value NOT LIKE '%[^a-zA-Z0-9_. ,;-]%' AND t.default_value <> ''",
            default => null,
        };
        $searchValues = !$hideIp && null !== $safeScalar;
        $valueSearch = $searchValues ? $valueAllowed.' AND t.default_value_type IN (:value_types) AND LENGTH(t.default_value) <= 2000 AND '.$safeScalar : '1 = 0';
        if ('' !== $keyword) {
            if ($searchValues) {
                $query->setParameter('value_types', ActivitiesAuditValue::SEARCHABLE_TYPES, ArrayParameterType::STRING);
            }
            $query->andWhere('(u.username LIKE :keyword OR t.default_event_type LIKE :keyword OR t.default_value_type LIKE :keyword OR ('.$valueSearch.' AND t.default_value LIKE :keyword))')
                ->setParameter('keyword', '%'.$keyword.'%')
            ;
        }
        if ('' !== $event) {
            $query->andWhere('t.default_event_type = :event')->setParameter('event', $event);
        }
        $this->applyGroup($query, $group);
        $total = (int) (clone $query)->select('COUNT(t.default_id)')->executeQuery()->fetchOne();
        if ($searchValues && 'value' === $sort) {
            $query->setParameter('value_types', ActivitiesAuditValue::SEARCHABLE_TYPES, ArrayParameterType::STRING);
        }
        if (!$searchValues && 'value' === $sort) {
            $sort = 'date';
        }
        $ip = 'NULL';
        if (!$hideIp) {
            // Compare the original UTC timestamps, not the formatted date shown to the administrator.
            $loginScope = null === $portalId ? '' : ($restricted ? ' AND l.access_url_id = :portal' : ' AND (l.access_url_id = :portal OR l.access_url_id IS NULL)');
            $ip = '(SELECT l.user_ip FROM track_e_login l WHERE l.login_user_id = t.default_user_id AND l.login_date < t.default_date'.$loginScope.' ORDER BY l.login_date DESC, l.login_id DESC LIMIT 1)';
        }
        $sortMap = [
            'eventType' => 't.default_event_type',
            'dataType' => 't.default_value_type',
            'value' => 'CASE WHEN '.$valueSearch.' THEN t.default_value ELSE NULL END',
            'courseId' => 't.c_id',
            'sessionId' => 't.session_id',
            'username' => 'u.username',
            'date' => 't.default_date',
        ];
        // The modern session overview requires a real session linked to the active portal,
        // even on single-portal installations. Keep this independent of the audit scope.
        $modernOverview = '0';
        if (null !== $overviewPortalId && $overviewPortalId > 0) {
            $modernOverview = 'CASE WHEN EXISTS (SELECT 1 FROM '.$this->connection->quoteIdentifier('session').' so INNER JOIN access_url_rel_session sp ON sp.session_id = so.id WHERE so.id = t.session_id AND sp.access_url_id = :overview_portal) THEN 1 ELSE 0 END';
            $query->setParameter('overview_portal', $overviewPortalId);
        }
        $rows = $query->select(
            't.default_id AS id',
            't.default_event_type AS event_type',
            't.default_value_type AS data_type',
            'CASE WHEN '.$valueAllowed." AND t.default_value_type NOT IN ('validation_token', 'message_data') AND LENGTH(t.default_value) <= ".ActivitiesAuditValue::MAX_BYTES.' THEN t.default_value ELSE NULL END AS event_value',
            // Ticket events currently overload c_id with a ticket ID; it is not a course link.
            "CASE WHEN t.default_value_type = 'ticket_event' THEN NULL ELSE t.c_id END AS course_id",
            't.session_id AS session_id',
            'u.username',
            'u.id AS user_id',
            't.default_date AS event_date',
            $ip.' AS user_ip',
            $modernOverview.' AS modern_overview'
        )->orderBy($sortMap[$sort] ?? $sortMap['date'], 'asc' === strtolower($direction) ? 'ASC' : 'DESC')
            ->addOrderBy('t.default_id', 'DESC')
            ->setFirstResult(($page - 1) * $size)->setMaxResults($size)
            ->executeQuery()->fetchAllAssociative()
        ;

        try {
            $zone = new DateTimeZone($timezone);
        } catch (Exception) {
            $timezone = 'UTC';
            $zone = new DateTimeZone($timezone);
        }
        $utc = new DateTimeZone('UTC');
        $items = [];
        foreach ($rows as $row) {
            $item = [
                'id' => (int) $row['id'],
                'eventType' => (string) $row['event_type'],
                'dataType' => (string) $row['data_type'],
                'value' => null === $row['event_value'] ? null : ActivitiesAuditValue::format((string) $row['data_type'], (string) $row['event_value'], $hideIp),
                'courseId' => (int) $row['course_id'],
                'sessionId' => (int) $row['session_id'],
                'modernOverview' => (bool) $row['modern_overview'],
                'username' => (string) $row['username'],
                'userId' => (int) $row['user_id'],
                'date' => self::formatDate((string) $row['event_date'], $utc, $zone),
            ];
            if (!$hideIp) {
                $item['userIp'] = false !== filter_var($row['user_ip'], FILTER_VALIDATE_IP) ? $row['user_ip'] : null;
            }
            $items[] = $item;
        }

        return ['items' => $items, 'total' => $total, 'hideIp' => $hideIp, 'searchValues' => $searchValues, 'restricted' => $restricted, 'timezone' => $timezone];
    }

    private static function formatDate(string $date, DateTimeZone $utc, DateTimeZone $zone): string
    {
        if ('' === $date || str_starts_with($date, '0000-00-00')) {
            return '';
        }

        try {
            return (new DateTimeImmutable($date, $utc))->setTimezone($zone)->format('Y-m-d H:i:s');
        } catch (Exception) {
            return '';
        }
    }

    /**
     * @return list<string>
     */
    public function eventTypes(?int $portalId, bool $restricted): array
    {
        $types = [];
        // Keep the original catalogue, including defined event types not yet recorded.
        foreach (get_defined_constants(true)['user'] ?? [] as $name => $value) {
            if (!str_starts_with($name, 'LOG_') || str_ends_with($name, '_ID') || !\is_string($value)) {
                continue;
            }
            if ('LOG_WS' === $name) {
                if (class_exists('Rest')) {
                    foreach ((new ReflectionClass('Rest'))->getConstants() as $constant) {
                        if (\is_scalar($constant)) {
                            $types[] = $value.(string) $constant;
                        }
                    }
                }

                continue;
            }
            $types[] = $value;
        }
        // New Symfony event types need not have a legacy LOG_* constant.
        foreach ($this->scopedQuery($portalId, $restricted)->select('DISTINCT t.default_event_type')->executeQuery()->fetchFirstColumn() as $type) {
            $types[] = (string) $type;
        }
        $types = array_values(array_unique(array_filter($types, static fn (string $type): bool => '' !== trim($type))));
        sort($types, SORT_STRING);

        return $types;
    }

    private function applyGroup(QueryBuilder $query, string $group): void
    {
        if ('all' === $group || (!isset(self::GROUPS[$group]) && 'Other' !== $group)) {
            return;
        }
        $prefixes = 'Other' === $group ? array_merge(...array_values(self::GROUPS)) : self::GROUPS[$group];
        $conditions = [];
        foreach ($prefixes as $index => $prefix) {
            $conditions[] = "(LOWER(t.default_event_type) = :groupExact$index OR LOWER(t.default_event_type) LIKE :groupPrefix$index ESCAPE '!')";
            $query->setParameter('groupExact'.$index, $prefix);
            $query->setParameter('groupPrefix'.$index, $prefix.'!_%');
        }
        $query->andWhere(('Other' === $group ? 'NOT ' : '').'('.implode(' OR ', $conditions).')');
    }

    private function scopedQuery(?int $portalId, bool $restricted): QueryBuilder
    {
        // These historical IDs are scalar fields, not Doctrine associations. Use the same DBAL
        // join as the existing reports, with EXISTS to avoid duplicate rows from portal memberships.
        $query = $this->connection->createQueryBuilder()->from('track_e_default', 't')
            ->innerJoin('t', $this->connection->quoteIdentifier('user'), 'u', 'u.id = t.default_user_id')
            ->where('u.active <> :deleted')->setParameter('deleted', -2)
        ;
        if (null === $portalId) {
            return $query;
        }
        $query->andWhere('EXISTS (SELECT 1 FROM access_url_rel_user pu WHERE pu.user_id = u.id AND pu.access_url_id = :portal)')
            ->andWhere("(t.default_value_type = 'ticket_event' OR COALESCE(t.c_id, 0) = 0 OR EXISTS (SELECT 1 FROM access_url_rel_course pc WHERE pc.c_id = t.c_id AND pc.access_url_id = :portal))")
            ->andWhere('(COALESCE(t.session_id, 0) = 0 OR EXISTS (SELECT 1 FROM access_url_rel_session ps WHERE ps.session_id = t.session_id AND ps.access_url_id = :portal))')
            ->setParameter('portal', $portalId)
        ;
        if ($restricted) {
            // track_e_default has no access_url_id. Exclude ambiguous shared contexts; platform
            // events from exclusive users retain metadata but not the possibly cross-portal payload.
            $query->andWhere("t.default_value_type <> 'ticket_event'")
                ->andWhere('((COALESCE(t.c_id, 0) > 0 AND NOT EXISTS (SELECT 1 FROM access_url_rel_course oc WHERE oc.c_id = t.c_id AND oc.access_url_id <> :portal))
                    OR (COALESCE(t.session_id, 0) > 0 AND NOT EXISTS (SELECT 1 FROM access_url_rel_session os WHERE os.session_id = t.session_id AND os.access_url_id <> :portal))
                    OR (COALESCE(t.c_id, 0) = 0 AND COALESCE(t.session_id, 0) = 0 AND NOT EXISTS (SELECT 1 FROM access_url_rel_user ou WHERE ou.user_id = u.id AND ou.access_url_id <> :portal)))')
            ;
        }

        return $query;
    }
}
