<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\TrackELoginRecord;
use Chamilo\CoreBundle\Service\Reporting\ReportSqlDialect;
use DateTime;
use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use PDO;

/**
 * @extends ServiceEntityRepository<TrackELoginRecord>
 */
final class TrackELoginRecordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrackELoginRecord::class);
    }

    public function addTrackLogin(string $username, string $userIp, bool $success): void
    {
        $trackELoginRecord = new TrackELoginRecord();
        $trackELoginRecord
            ->setUsername($username)
            ->setLoginDate(new DateTime())
            ->setUserIp($userIp)
            ->setSuccess($success)
        ;

        $this->getEntityManager()->persist($trackELoginRecord);
        $this->getEntityManager()->flush();
    }

    public function failedByMonth(int $months = 12, ?DateTimeImmutable $today = null): array
    {
        $month = $this->dialect()->dateFormat('login_date', '%Y-%m');
        $sql = "
      SELECT $month AS month, COUNT(*) AS failed
      FROM track_e_login_record
      WHERE success = 0 AND login_date >= :since
      GROUP BY $month ORDER BY month ASC
    ";
        $rows = $this->getEntityManager()->getConnection()
            ->executeQuery($sql, ['since' => $this->monthsAgo($months, $today)->format('Y-m-d H:i:s')])
            ->fetchAllAssociative()
        ;

        return array_map(static fn (array $row): array => ['month' => $row['month'].'-01', 'failed' => $row['failed']], $rows);
    }

    public function topUsernames(int $days = 30, int $limit = 5): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $stmt = $conn->prepare('
        SELECT username, COUNT(*) AS failed
        FROM track_e_login_record
        WHERE success = 0 AND login_date >= :since
        GROUP BY username ORDER BY failed DESC LIMIT :l
    ');
        $stmt->bindValue('since', $this->daysAgo($days), PDO::PARAM_STR);
        $stmt->bindValue('l', $limit, PDO::PARAM_INT);

        return $stmt->executeQuery()->fetchAllAssociative();
    }

    public function topIps(int $days = 30, int $limit = 5): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $stmt = $conn->prepare('
        SELECT user_ip AS ip, COUNT(*) AS failed
        FROM track_e_login_record
        WHERE success = 0 AND login_date >= :since
        GROUP BY user_ip ORDER BY failed DESC LIMIT :l
    ');
        $stmt->bindValue('since', $this->daysAgo($days), PDO::PARAM_STR);
        $stmt->bindValue('l', $limit, PDO::PARAM_INT);

        return $stmt->executeQuery()->fetchAllAssociative();
    }

    public function findFailedPaginated(int $page, int $pageSize, array $filters = [], bool $hideIp = false): array
    {
        $where = ['success = 0'];
        $params = [];

        if (!empty($filters['username'])) {
            $where[] = 'username = :u';
            $params['u'] = $filters['username'];
        }
        if (!$hideIp && !empty($filters['ip'])) {
            $where[] = 'user_ip = :ip';
            $params['ip'] = $filters['ip'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'login_date >= :fr';
            $params['fr'] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[] = 'login_date <= :to';
            // The admin form sends a plain date: include the whole last day, not only its midnight.
            $params['to'] = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['to'])
                ? $filters['to'].' 23:59:59'
                : $filters['to'];
        }

        $whereSql = $where ? ('WHERE '.implode(' AND ', $where)) : '';
        $offset = ($page - 1) * $pageSize;
        $conn = $this->getEntityManager()->getConnection();

        $ipColumn = $hideIp ? 'NULL AS user_ip' : 'user_ip';
        $rows = $conn->executeQuery(
            "SELECT login_date, $ipColumn, username
           FROM track_e_login_record
           $whereSql
          ORDER BY login_date DESC, id DESC
          LIMIT :lim OFFSET :off",
            $params + ['lim' => $pageSize, 'off' => $offset],
            ['lim' => PDO::PARAM_INT, 'off' => PDO::PARAM_INT]
        )->fetchAllAssociative();

        $total = (int) $conn->executeQuery(
            "SELECT COUNT(*) FROM track_e_login_record $whereSql",
            $params
        )->fetchOne();

        return ['items' => $rows, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize];
    }

    public function failedByDay(int $days = 7): array
    {
        $day = $this->dialect()->dateFormat('login_date', '%Y-%m-%d');
        $stmt = $this->getEntityManager()->getConnection()->prepare("
        SELECT $day AS day, COUNT(*) AS failed
        FROM track_e_login_record
        WHERE success = 0
          AND login_date >= :since
        GROUP BY $day
        ORDER BY day ASC
    ");
        $stmt->bindValue('since', $this->daysAgo($days), PDO::PARAM_STR);

        return $stmt->executeQuery()->fetchAllAssociative();
    }

    public function successVsFailedByDay(int $days = 30): array
    {
        $day = $this->dialect()->dateFormat('login_date', '%Y-%m-%d');
        $sql = "
      SELECT $day AS day,
             SUM(CASE WHEN success = 1 THEN 1 ELSE 0 END) AS success_cnt,
             SUM(CASE WHEN success = 0 THEN 1 ELSE 0 END) AS failed_cnt
      FROM track_e_login_record
      WHERE login_date >= :since
      GROUP BY $day
      ORDER BY day ASC";
        $stmt = $this->getEntityManager()->getConnection()->prepare($sql);
        $stmt->bindValue('since', $this->daysAgo($days), PDO::PARAM_STR);

        return $stmt->executeQuery()->fetchAllAssociative();
    }

    public function failedByHourOfDay(int $days = 7): array
    {
        $hour = $this->dialect()->dateFormat('login_date', '%H');
        $sql = "
      SELECT $hour AS hour, COUNT(*) AS failed
      FROM track_e_login_record
      WHERE success = 0
        AND login_date >= :since
      GROUP BY $hour ORDER BY hour";
        $stmt = $this->getEntityManager()->getConnection()->prepare($sql);
        $stmt->bindValue('since', $this->daysAgo($days), PDO::PARAM_STR);

        return array_map(
            static fn (array $row): array => ['hour' => (int) $row['hour'], 'failed' => $row['failed']],
            $stmt->executeQuery()->fetchAllAssociative()
        );
    }

    public function uniqueIpsByDay(int $days = 30): array
    {
        $day = $this->dialect()->dateFormat('login_date', '%Y-%m-%d');
        $sql = "
      SELECT $day AS day, COUNT(DISTINCT user_ip) AS unique_ips
      FROM track_e_login_record
      WHERE success = 0
        AND login_date >= :since
      GROUP BY $day ORDER BY day";
        $stmt = $this->getEntityManager()->getConnection()->prepare($sql);
        $stmt->bindValue('since', $this->daysAgo($days), PDO::PARAM_STR);

        return $stmt->executeQuery()->fetchAllAssociative();
    }

    /**
     * Count recent failed login attempts for a given username (last 24 hours).
     */
    public function countRecentFailedByUsername(string $username): int
    {
        $conn = $this->getEntityManager()->getConnection();

        return (int) $conn->executeQuery(
            'SELECT COUNT(*)
             FROM track_e_login_record
             WHERE username = :username
               AND success = 0
               AND login_date >= :since',
            ['username' => $username, 'since' => (new DateTimeImmutable())->modify('-1 day')->format('Y-m-d H:i:s')]
        )->fetchOne();
    }

    private function dialect(): ReportSqlDialect
    {
        return ReportSqlDialect::fromConnection($this->getEntityManager()->getConnection());
    }

    /**
     * Midnight of the day $days before today, like CURRENT_DATE - INTERVAL $days DAY.
     */
    private function daysAgo(int $days): string
    {
        return (new DateTimeImmutable('today'))->modify('-'.$days.' days')->format('Y-m-d H:i:s');
    }

    /**
     * Midnight of the same day of the month, $months earlier; when that month is shorter, its last day (the way
     * MySQL computes CURRENT_DATE - INTERVAL n MONTH: 31 March minus one month is 28 February).
     */
    private function monthsAgo(int $months, ?DateTimeImmutable $today): DateTimeImmutable
    {
        $today = ($today ?? new DateTimeImmutable('today'))->setTime(0, 0);
        $first = $today->modify('first day of this month')->modify('-'.$months.' months');

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min((int) $today->format('j'), (int) $first->format('t')));
    }
}
