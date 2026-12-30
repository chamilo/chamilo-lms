<?php

declare(strict_types=1);
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\TrackEAccess;
use Chamilo\CoreBundle\Entity\TrackELastaccess;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ChamiloHelper;
use Chamilo\CoreBundle\Helpers\SessionConditionHelper;
use Chamilo\CoreBundle\Service\Reporting\AccessUrlReportScope;
use Chamilo\CoreBundle\Service\Reporting\ReportSqlDialect;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\QueryBuilder as OrmQueryBuilder;

/**
 * This class provides some functions for statistics.
 */
class Statistics
{
    /**
     * Converts a number of bytes in a formatted string.
     *
     * @return string Formatted file size or empty string if no match
     */
    public static function makeSizeString(int $size): string
    {
        if ($size < 2 ** 10) {
            return $size.' bytes';
        }
        if ($size >= 2 ** 10 && $size < 2 ** 20) {
            return round($size / 2 ** 10, 0).' KB';
        }
        if ($size >= 2 ** 20 && $size < 2 ** 30) {
            return round($size / 2 ** 20, 1).' MB';
        }
        if ($size >= 2 ** 30) {
            return round($size / 2 ** 30, 2).' GB';
        }

        return '';
    }

    /**
     * Count courses.
     *
     * @param string|null $categoryCode Code of a course category.
     *                                  Default: count all courses.
     * @param string|null $dateFrom     dateFrom
     * @param string|null $dateUntil    dateUntil
     *
     * @return int Number of courses counted
     *
     * @throws Doctrine\DBAL\Exception
     * @throws Exception
     */
    public static function countCourses(?string $categoryCode = null, ?string $dateFrom = null, ?string $dateUntil = null): int
    {
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $accessUrlRelCourseTable = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
        $courseRelCategoryTable = Database::get_main_table(TABLE_MAIN_COURSE_REL_CATEGORY);
        $courseCategoryTable = Database::get_main_table(TABLE_MAIN_CATEGORY);
        $accessUrlUtil = Container::getAccessUrlUtil();
        $params = [];

        if ($accessUrlUtil->isMultiple()) {
            $accessUrl = $accessUrlUtil->getCurrent();
            $urlId = (int) $accessUrl->getId();
            $sql = "SELECT COUNT(*) AS number
                    FROM $courseTable AS c, $accessUrlRelCourseTable AS u
                    WHERE u.c_id = c.id AND u.access_url_id = $urlId";
        } else {
            $sql = "SELECT COUNT(*) AS number
                    FROM $courseTable AS c
                    WHERE c.deleted_at IS NULL";
        }
        if (isset($categoryCode)) {
            // A course can sit in several categories: filter with a sub-select so it is counted once.
            $sql .= " AND c.id IN (
                        SELECT crc.course_id
                        FROM $courseRelCategoryTable crc
                        INNER JOIN $courseCategoryTable cc ON cc.id = crc.course_category_id
                        WHERE cc.code = ?
                    )";
            $params[] = $categoryCode;
        }

        if (!empty($dateFrom)) {
            $dateFrom = api_get_utc_datetime("$dateFrom 00:00:00");
            $sql .= " AND c.creation_date >= '$dateFrom' ";
        }
        if (!empty($dateUntil)) {
            $dateUntil = api_get_utc_datetime("$dateUntil 23:59:59");
            $sql .= " AND c.creation_date <= '$dateUntil' ";
        }

        return (int) Database::getManager()->getConnection()->fetchOne($sql, $params);
    }

    /**
     * Count courses by visibility.
     *
     * @param array|null  $visibility visibility (0 = closed, 1 = private, 2 = open, 3 = public) all courses
     * @param string|null $dateFrom   dateFrom
     * @param string|null $dateUntil  dateUntil
     *
     * @return int Number of courses counted
     *
     * @throws Doctrine\DBAL\Exception
     * @throws Exception
     */
    public static function countCoursesByVisibility(
        ?array $visibility = null,
        ?string $dateFrom = null,
        ?string $dateUntil = null
    ): int {
        if (empty($visibility)) {
            return 0;
        }
        if (!is_array($visibility)) {
            $visibility = [$visibility];
        }
        $visibilityList = [];
        foreach ($visibility as $item) {
            $visibilityList[] = (int) $item;
        }
        $accessUrlUtil = Container::getAccessUrlUtil();

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(Course::class, 'c')
            ->where('c.visibility IN (:visibility)')
            ->setParameter('visibility', $visibilityList)
        ;
        if ($accessUrlUtil->isMultiple()) {
            $accessUrl = $accessUrlUtil->getCurrent();
            $qb
                ->innerJoin(AccessUrlRelCourse::class, 'u', 'WITH', 'u.course = c')
                ->andWhere('IDENTITY(u.url) = :urlId')
                ->setParameter('urlId', (int) $accessUrl->getId())
            ;
        }
        if (!empty($dateFrom)) {
            $qb->andWhere('c.creationDate >= :dateFrom')
                ->setParameter('dateFrom', api_get_utc_datetime("$dateFrom 00:00:00"))
            ;
        }
        if (!empty($dateUntil)) {
            $qb->andWhere('c.creationDate <= :dateUntil')
                ->setParameter('dateUntil', api_get_utc_datetime("$dateUntil 23:59:59"))
            ;
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Count users.
     *
     * @param int    $status                user status (COURSEMANAGER or STUDENT) if not setted it'll count all users
     * @param string $categoryCode          course category code. Default: count only users without filtering category
     * @param bool   $countInvisibleCourses Count invisible courses (todo)
     * @param bool   $onlyActive            Count only active users (false to only return currently active users)
     *
     * @return int Number of users counted
     *
     * @throws Exception
     */
    public static function countUsers(
        ?int $status = null,
        ?string $categoryCode = null,
        ?bool $countInvisibleCourses = true,
        ?bool $onlyActive = false
    ): int {
        $em = Container::getEntityManager();
        $accessUrlUtil = Container::getAccessUrlUtil();
        $urlId = $accessUrlUtil->isMultiple() ? (int) $accessUrlUtil->getCurrent()->getId() : null;

        if (isset($categoryCode)) {
            // Users subscribed to a course of the category.
            $qb = $em->createQueryBuilder()
                ->select('COUNT(DISTINCT u.id)')
                ->from(CourseRelUser::class, 'cu')
                ->innerJoin('cu.course', 'c')
                ->innerJoin('c.categories', 'cc')
                ->innerJoin('cu.user', 'u')
                ->andWhere('cc.code = :categoryCode')
                ->setParameter('categoryCode', (string) $categoryCode)
            ;
            if (null !== $urlId) {
                $qb
                    ->innerJoin(AccessUrlRelUser::class, 'url', 'WITH', 'url.user = cu.user')
                    ->andWhere('IDENTITY(url.url) = :urlId')
                    ->setParameter('urlId', $urlId)
                ;
            }
        } else {
            $qb = $em->createQueryBuilder()
                ->select('COUNT(DISTINCT u.id)')
                ->from(User::class, 'u')
            ;
            if (null !== $urlId) {
                $qb
                    ->innerJoin(AccessUrlRelUser::class, 'url', 'WITH', 'url.user = u')
                    ->andWhere('IDENTITY(url.url) = :urlId')
                    ->setParameter('urlId', $urlId)
                ;
            }
        }

        $qb->andWhere('u.active <> :softDeleted')->setParameter('softDeleted', USER_SOFT_DELETED);
        if ($onlyActive) {
            $qb->andWhere('u.active = 1');
        }
        if (isset($status)) {
            $qb->andWhere('u.status = :status')->setParameter('status', $status);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Get courses IDs from courses with some access_date between the two given dates.
     *
     * @throws Exception
     */
    public static function getCoursesWithActivity(string $startDate, string $endDate): array
    {
        $accessUrlUtil = Container::getAccessUrlUtil();

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT t.cId AS c_id')
            ->from(TrackELastaccess::class, 't')
            ->where('t.accessDate BETWEEN :startDate AND :endDate')
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
        ;
        if ($accessUrlUtil->isMultiple()) {
            $accessUrl = $accessUrlUtil->getCurrent();
            $qb
                ->innerJoin(AccessUrlRelCourse::class, 'a', 'WITH', 't.cId = IDENTITY(a.course)')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', (int) $accessUrl->getId())
            ;
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Count activities from track_e_default_table.
     *
     * @return int Number of activities counted
     *
     * @throws Exception
     */
    public static function getNumberOfActivities(mixed $courseId = 0, ?int $sessionId = 0): int
    {
        if (is_array($courseId)) {
            // Usually when no param is given, we get an empty array from SortableTable
            $courseId = 0;
        }

        $keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : null;
        $qb = self::getActivitiesQueryBuilder((int) $courseId, (int) $sessionId, $keyword)
            ->select('COUNT(t.default_id) AS total_number_of_items')
        ;

        return (int) $qb->executeQuery()->fetchOne();
    }

    /**
     * Base query of the activity log: the track_e_default rows of the non-deleted users (of the current access URL
     * on a multi-URL platform), optionally restricted to a course (and its session) and to a keyword.
     *
     * @param string|null $keyword null or '' = no keyword filter
     */
    private static function getActivitiesQueryBuilder(int $courseId, int $sessionId, ?string $keyword): QueryBuilder
    {
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->from(TABLE_STATISTIC_TRACK_E_DEFAULT, 't')
            ->innerJoin('t', TABLE_MAIN_USER, 'u', 'u.id = t.default_user_id')
            ->where('u.active <> :soft_deleted')
            ->setParameter('soft_deleted', (int) USER_SOFT_DELETED)
        ;
        self::getAccessUrlReportScope()->applyToUserQuery($qb, 'u');

        if (null !== $keyword && '' !== $keyword) {
            $qb
                ->andWhere('(u.username LIKE :keyword OR t.default_event_type LIKE :keyword
                    OR t.default_value_type LIKE :keyword OR t.default_value LIKE :keyword)')
                ->setParameter('keyword', '%'.$keyword.'%')
            ;
        }

        if (!empty($courseId)) {
            $qb->andWhere('t.c_id = :course_id')->setParameter('course_id', $courseId);
            SessionConditionHelper::applyToDbal($qb, $sessionId, false, 't.session_id');
        }

        return $qb;
    }

    /**
     * Get activities data to display.
     *
     * @param ?int $courseId
     *
     * @throws Exception
     */
    public static function getActivitiesData(
        int $from,
        int $numberOfItems,
        int $column,
        string $direction,
        mixed $courseId = 0,
        ?int $sessionId = 0
    ): array {
        $direction = strtoupper($direction);
        if (is_array($courseId)) {
            // Usually when no param is given, we get an empty array from SortableTable
            $courseId = 0;
        }

        if (!in_array($direction, ['ASC', 'DESC'])) {
            $direction = 'DESC';
        }

        // Sort columns of the SortableTable (col0..col7); anything else keeps the default order.
        $sortColumns = [
            0 => 't.default_event_type',
            1 => 't.default_value_type',
            2 => 't.default_value',
            3 => 't.c_id',
            4 => 't.session_id',
            5 => 'u.username',
            6 => 'u.id',
            7 => 't.default_date',
        ];

        $keyword = !empty($_GET['keyword']) ? trim($_GET['keyword']) : null;
        $qb = self::getActivitiesQueryBuilder((int) $courseId, (int) $sessionId, $keyword)
            ->select(
                't.default_event_type AS col0',
                't.default_value_type AS col1',
                't.default_value AS col2',
                't.c_id AS col3',
                't.session_id AS col4',
                'u.username AS col5',
                'u.id AS col6',
                't.default_date AS col7'
            )
        ;

        if (!empty($column) && isset($sortColumns[$column])) {
            $qb->orderBy($sortColumns[$column], $direction);
        } else {
            $qb->orderBy('t.default_date', 'DESC');
        }
        $qb->setFirstResult(max(0, $from))->setMaxResults(max(0, $numberOfItems));

        $res = $qb->executeQuery();
        $activities = [];
        while ($row = $res->fetchNumeric()) {
            if (!str_contains($row[1], '_object')
                  && !str_contains($row[1], '_array')
            ) {
                $row[2] = $row[2];
            } else {
                if (!empty($row[2])) {
                    $originalData = str_replace('\\', '', $row[2]);
                    $row[2] = UnserializeApi::unserialize('not_allowed_classes', $originalData);
                    if (is_array($row[2]) && !empty($row[2])) {
                        $row[2] = implode_with_key(', ', $row[2]);
                    } else {
                        $row[2] = $originalData;
                    }
                }
            }

            if (!empty($row['default_date'])) {
                $row['default_date'] = api_get_local_time($row['default_date']);
            } else {
                $row['default_date'] = '-';
            }

            if (!empty($row[7])) {
                $row[7] = api_get_local_time($row[7]);
            } else {
                $row[7] = '-';
            }

            if (!empty($row[5])) {
                // Course
                if (!empty($row[3])) {
                    $row[3] = Display::url(
                        (string) $row[3],
                        api_get_path(WEB_PATH).'admin/course-edit/'.(int) $row[3]
                    );
                } else {
                    $row[3] = '-';
                }

                // session
                if (!empty($row[4])) {
                    $row[4] = Display::url(
                        (string) $row[4],
                        api_get_path(WEB_CODE_PATH).'session/resume_session.php?id_session='.$row[4]
                    );
                } else {
                    $row[4] = '-';
                }

                // User details (plain link - avoid legacy "send message" popups)
                $userId = (int) ($row[6] ?? 0);
                $userLabel = htmlspecialchars((string) ($row[5] ?? ''), \ENT_QUOTES, 'UTF-8');

                $row[5] = Display::url(
                    $userLabel,
                    api_get_path(WEB_CODE_PATH).'admin/user_information.php?user_id='.$userId,
                    [
                        'class' => 'js-user-details-link text-primary underline hover:text-primary',
                        'target' => '_self',
                        'rel' => 'noopener',
                    ]
                );

                $row[6] = 'true' === api_get_setting('tracking.hide_ip_address')
                    ? ''
                    : Tracking::get_ip_from_user_event(
                        $row[6],
                        $row[7],
                        true
                    );
                if (empty($row[6]) && 'true' !== api_get_setting('tracking.hide_ip_address')) {
                    $row[6] = get_lang('Unknown');
                }
            }
            $activities[] = $row;
        }

        return $activities;
    }

    /**
     * Show statistics.
     *
     * @param string $title The title
     *
     * @return string HTML table
     */
    public static function printStats(
        string $title,
        array $stats,
        ?bool $showTotal = true,
        ?bool $isFileSize = false,
        ?bool $barRelativeToMax = false
    ): string {
        static $cssAdded = false;

        $total = 0.0;
        $max = 0.0;

        foreach ($stats as $subtitle => $number) {
            $number = (float) $number;
            $total += $number;
            if ($number > $max) {
                $max = $number;
            }
        }

        if (false === $showTotal) {
            $barRelativeToMax = true;
        }

        $colspan = $showTotal ? 4 : 3;

        $css = '';
        if (!$cssAdded) {
            $cssAdded = true;
            $css = '<style>
            .ch-stats-table{ width:100%; }
            .ch-statbar-wrap{ display:flex; align-items:center; gap:10px; }
            .ch-statbar{
                flex: 1 1 auto;
                height: 10px;
                background: #e9eef5;
                border-radius: 999px;
                overflow: hidden;
                min-width: 140px;
            }
            .ch-statbar__fill{
                height: 100%;
                width: 0%;
                background: #3b82f6;
                border-radius: 999px;
            }
            .ch-statbar__label{
                font-size: 12px;
                color: #5f6b7a;
                white-space: nowrap;
                min-width: 52px;
                text-align: end;
            }
            .ch-stats-cols th{ vertical-align: middle; }
        </style>';
        }

        $content = $css;
        $content .= '<table class="table table-hover table-striped data_table stats_table ch-stats-table" cellspacing="0" cellpadding="3">
        <thead>
            <tr><th colspan="'.$colspan.'">'.$title.'</th></tr>
            <tr class="ch-stats-cols">
                <th>'.get_lang('Name').'</th>
                <th>'.get_lang('Distribution').'</th>
                <th class="text-end">'.get_lang('Count').'</th>';

        if ($showTotal) {
            $content .= '<th class="text-end">'.get_lang('Percentage').'</th>';
        }

        $content .= '</tr>
        </thead>
        <tbody>';

        $i = 0;
        foreach ($stats as $subtitle => $number) {
            $number = (float) $number;

            $numberLabel = !$isFileSize
                ? number_format($number, 0, ',', '.')
                : self::makeSizeString((int) $number);

            $percentageRaw = ($total > 0) ? (100 * $number / $total) : 0.0;
            $percentageDisplay = ($total > 0) ? number_format($percentageRaw, 1, ',', '.') : '0,0';

            $barPercent = $barRelativeToMax
                ? (($max > 0) ? (100 * $number / $max) : 0.0)
                : $percentageRaw;

            $barPercent = max(0.0, min(100.0, (float) $barPercent));
            $barHtml = '
            <div class="ch-statbar-wrap" title="'.$percentageDisplay.'%">
                <div class="ch-statbar">
                    <div class="ch-statbar__fill" style="width: '.$barPercent.'%"></div>
                </div>
                <div class="ch-statbar__label">'.$percentageDisplay.'%</div>
            </div>
        ';

            $content .= '<tr class="row_'.(0 == $i % 2 ? 'odd' : 'even').'">
            <td style="vertical-align:top;">'.$subtitle.'</td>
            <td style="vertical-align:middle;">'.$barHtml.'</td>
            <td class="text-end" style="vertical-align:top;">'.$numberLabel.'</td>';

            if ($showTotal) {
                $content .= '<td class="text-end" style="vertical-align:top;">'.$percentageDisplay.'%</td>';
            }

            $content .= '</tr>';
            $i++;
        }

        $content .= '</tbody></table>';

        return $content;
    }

    /**
     * Show some stats about the number of logins.
     *
     * @param string $type month, hour or day
     *
     * @return string HTML block
     *
     * @throws Exception
     */
    public static function printLoginStats(string $type): string
    {
        $connection = Database::getManager()->getConnection();
        $dialect = ReportSqlDialect::fromConnection($connection);
        $now = new DateTime(api_get_utc_datetime(), new DateTimeZone('UTC'));

        $period = get_lang('Month');
        $periodCollection = api_get_months_long();
        $format = '%Y-%m';
        $direction = 'DESC';
        $lastSpan = null;

        switch ($type) {
            case 'hour':
                $period = get_lang('Hour');
                $format = '%H';
                $direction = 'ASC';
                $lastSpan = '-1 day';

                break;

            case 'day':
                $periodCollection = api_get_week_days_long();
                $period = get_lang('Day');
                $format = '%w';
                $direction = 'ASC';
                $lastSpan = '-1 week';

                break;
        }

        // Logins grouped by the formatted date (the GROUP BY uses the expression, not its alias), optionally only
        // those strictly after "now minus the span".
        $statDate = $dialect->dateFormat('l.login_date', $format);
        $loginsPerPeriod = function (?string $span) use ($connection, $statDate, $direction, $now): array {
            $qb = $connection->createQueryBuilder()
                ->select($statDate.' AS stat_date', 'COUNT(l.login_id) AS number_of_logins')
                ->from('track_e_login', 'l')
                ->groupBy($statDate)
                ->orderBy($statDate, $direction)
            ;
            self::getAccessUrlReportScope()->applyToLoginQuery($qb, 'l');
            if (null !== $span) {
                $qb
                    ->andWhere('l.login_date > :cutoff')
                    ->setParameter('cutoff', (clone $now)->modify($span)->format('Y-m-d H:i:s'))
                ;
            }

            return $qb->executeQuery()->fetchAllAssociative();
        };

        $content = '';
        if (null !== $lastSpan) {
            $result_last_x = [];
            foreach ($loginsPerPeriod($lastSpan) as $obj) {
                $stat_date = ('day' === $type) ? $periodCollection[$obj['stat_date']] : $obj['stat_date'];
                $result_last_x[$stat_date] = $obj['number_of_logins'];
            }
            $content .= self::printStats(get_lang('Last logins').' ('.$period.')', $result_last_x, false);
            flush(); // flush web request at this point to see something already while the full data set is loading
            $content .= '<br />';
        }
        $result = [];
        foreach ($loginsPerPeriod(null) as $obj) {
            $stat_date = $obj['stat_date'];

            switch ($type) {
                case 'month':
                    $stat_date = explode('-', $stat_date);
                    $stat_date[1] = $periodCollection[(int) $stat_date[1] - 1];
                    $stat_date = implode(' ', $stat_date);

                    break;

                case 'day':
                    $stat_date = $periodCollection[$stat_date];

                    break;
            }
            $result[$stat_date] = $obj['number_of_logins'];
        }
        $content .= self::printStats(get_lang('All logins').' ('.$period.')', $result, false);

        return $content;
    }

    /**
     * Print the number of recent logins.
     *
     * @param ?bool  $distinct        whether to only give distinct users stats, or *all* logins
     * @param ?int   $sessionDuration Number of minutes a session must have lasted at a minimum to be taken into account
     * @param ?array $periods         List of number of days we want to query (default: [1, 7, 31] for last 1 day, last 7 days, last 31 days)
     *
     * @return string HTML table
     *
     * @throws Exception
     */
    public static function printRecentLoginStats(?bool $distinct = false, ?int $sessionDuration = 0, ?array $periods = []): string
    {
        $now = api_get_utc_datetime();
        $field = $distinct ? 'COUNT(DISTINCT l.login_user_id)' : 'COUNT(l.login_id)';

        if (empty($periods)) {
            $periods = [1, 7, 31];
        }
        // label => [first login date, last login date], null for the total
        $ranges = [];

        $sessionDuration = (int) $sessionDuration * 60; // convert from minutes to seconds
        foreach ($periods as $day) {
            $date = new DateTime($now);
            $startDate = $date->format('Y-m-d').' 00:00:00';
            $endDate = $date->format('Y-m-d').' 23:59:59';

            if ($day > 1) {
                $startDate = $date->sub(new DateInterval('P'.$day.'D'));
                $startDate = $startDate->format('Y-m-d').' 00:00:00';
            }

            $localDate = api_get_local_time($startDate, null, null, false, false);
            $localEndDate = api_get_local_time($endDate, null, null, false, false);

            $label = sprintf(get_lang('Last %s days'), $day);
            if (1 == $day) {
                $label = get_lang('Today');
            }
            $label .= " <span class=\"muted right\" style=\"float: inline-end; margin-inline-end: 5px;\">[$localDate - $localEndDate]</span>";
            $ranges[$label] = [$startDate, $endDate];
        }
        $ranges[get_lang('Total')] = null;

        $totalLogin = [];
        foreach ($ranges as $label => $range) {
            $qb = Database::getManager()->getConnection()->createQueryBuilder()
                ->select($field.' AS number')
                ->from('track_e_login', 'l')
            ;
            self::applyFinishedSessionCondition($qb, $sessionDuration);
            if (null !== $range) {
                $qb
                    ->andWhere('l.login_date BETWEEN :startDate AND :endDate')
                    ->setParameter('startDate', $range[0])
                    ->setParameter('endDate', $range[1])
                ;
            }
            self::getAccessUrlReportScope()->applyToLoginQuery($qb, 'l');
            $totalLogin[$label] = $qb->executeQuery()->fetchOne();
        }

        if ($distinct) {
            $content = self::printStats(get_lang('Distinct users logins'), $totalLogin, false, false, false);
        } else {
            $content = self::printStats(get_lang('Logins'), $totalLogin, false, false, false);
        }

        return $content;
    }

    /**
     * Start of the 31-day window used by getRecentLoginStats(), as a 24-hour clock 'Y-m-d H:i:s' string.
     */
    public static function getRecentLoginWindowStart(DateTimeInterface $now): string
    {
        $date = DateTime::createFromInterface($now);
        $date->sub(new DateInterval('P31D'));

        return $date->format('Y-m-d H:i:s');
    }

    /**
     * Get the number of recent logins.
     *
     * @param ?bool $distinct            Whether to only give distinct users stats, or *all* logins
     * @param ?int  $sessionDuration     Number of minutes a session must have lasted at a minimum to be taken into account
     * @param ?bool $completeMissingDays Whether to fill the daily gaps (if any) when getting a list of logins
     *
     * @throws Exception
     */
    public static function getRecentLoginStats(?bool $distinct = false, ?int $sessionDuration = 0, ?bool $completeMissingDays = true): array
    {
        $now = api_get_utc_datetime();
        $newDate = self::getRecentLoginWindowStart(new DateTime($now));
        $totalLogin = self::buildDatesArray($newDate, $now, true);

        $connection = Database::getManager()->getConnection();
        $loginDay = ReportSqlDialect::fromConnection($connection)->dateFormat('l.login_date', '%Y-%m-%d');
        $sessionDuration = (int) $sessionDuration * 60; // Convert from minutes to seconds

        $qb = $connection->createQueryBuilder()
            ->select(($distinct ? 'COUNT(DISTINCT l.login_user_id)' : 'COUNT(l.login_id)').' AS number', $loginDay.' AS login_day')
            ->from('track_e_login', 'l')
            ->andWhere('l.login_date >= :newDate')
            ->setParameter('newDate', $newDate)
            ->groupBy($loginDay)
        ;
        self::applyFinishedSessionCondition($qb, $sessionDuration);
        self::getAccessUrlReportScope()->applyToLoginQuery($qb, 'l');

        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $monthAndDay = substr($row['login_day'], 5, 5);
            $totalLogin[$monthAndDay] = $row['number'];
        }

        return $totalLogin;
    }

    /**
     * Get course tools usage statistics for the whole platform (by URL if multi-url).
     *
     * @throws Exception
     */
    public static function getToolsStats(): array
    {
        $tools = [
            'announcement',
            'assignment',
            'calendar_event',
            'chat',
            'course_description',
            'document',
            'dropbox',
            'group',
            'learnpath',
            'link',
            'quiz',
            'user',
            'forum',
            'glossary',
        ];
        $tool_names = [];
        foreach ($tools as $tool) {
            $tool_names[$tool] = get_lang(ucfirst($tool), '');
        }
        $accessUrlUtil = Container::getAccessUrlUtil();

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('t.accessTool AS access_tool', 'COUNT(t.accessId) AS number_of_logins')
            ->from(TrackEAccess::class, 't')
            ->where('t.accessTool IN (:tools)')
            ->setParameter('tools', $tools)
            ->groupBy('t.accessTool')
            ->orderBy('COUNT(t.accessId)', 'DESC')
        ;
        if ($accessUrlUtil->isMultiple()) {
            $accessUrl = $accessUrlUtil->getCurrent();
            $qb
                ->innerJoin(AccessUrlRelCourse::class, 'a', 'WITH', 't.cId = IDENTITY(a.course)')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', (int) $accessUrl->getId())
            ;
        }

        $result = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            // The database groups 'quiz' and 'Quiz' together and may hand over either spelling.
            $result[$tool_names[strtolower((string) $row['access_tool'])]] = (int) $row['number_of_logins'];
        }

        return $result;
    }

    /**
     * Show some stats about the accesses to the different course tools.
     *
     * @param array $result If defined, this serves as data. Otherwise, will get the data from getToolsStats()
     *
     * @return string HTML table
     *
     * @throws Exception
     */
    public static function printToolStats($result = null): string
    {
        if (empty($result)) {
            $result = self::getToolsStats();
        }

        return self::printStats(get_lang('Tools access'), $result, false);
    }

    /**
     * Returns some stats about the number of courses per language.
     *
     * @throws Exception
     */
    public static function printCourseByLanguageStats(): array
    {
        $accessUrlUtil = Container::getAccessUrlUtil();

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('l.isocode AS course_language', 'COUNT(c.code) AS number_of_courses')
            ->from(Course::class, 'c')
            ->innerJoin('c.courseLanguageEntity', 'l')
            ->groupBy('l.id', 'l.isocode')
            ->orderBy('COUNT(c.code)', 'DESC')
        ;
        if ($accessUrlUtil->isMultiple()) {
            $accessUrl = $accessUrlUtil->getCurrent();
            $qb
                ->innerJoin(AccessUrlRelCourse::class, 'u', 'WITH', 'u.course = c')
                ->andWhere('IDENTITY(u.url) = :urlId')
                ->setParameter('urlId', (int) $accessUrl->getId())
            ;
        }
        $result = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $result[$row['course_language']] = (int) $row['number_of_courses'];
        }

        return $result;
    }

    /**
     * Shows the number of users having their picture uploaded.
     * A picture is the picture_uri column of the user table (the only picture column the schema has).
     *
     * @throws Exception
     */
    public static function printUserPicturesStats(): string
    {
        $em = Container::getEntityManager();
        $scope = self::getAccessUrlReportScope();

        // Users of the current URL (every URL if the platform is not multi-URL) that are not soft-deleted.
        $countUsers = static function (bool $withPicture) use ($em, $scope): int {
            $qb = $em->createQueryBuilder()
                ->select('COUNT(u.id)')
                ->from(User::class, 'u')
                ->where('u.active <> :softDeleted')
                ->setParameter('softDeleted', User::SOFT_DELETED)
            ;
            $scope->applyToUserDql($qb, 'u');
            if ($withPicture) {
                $qb->andWhere("u.pictureUri IS NOT NULL AND u.pictureUri <> ''");
            }

            return (int) $qb->getQuery()->getSingleScalarResult();
        };

        $totalUsers = $countUsers(false);
        $withPicture = $countUsers(true);

        $result = [];
        $result[get_lang('No')] = max(0, $totalUsers - $withPicture);
        $result[get_lang('Yes')] = max(0, $withPicture);

        return self::printStats(get_lang('Number of users').' ('.get_lang('Picture').')', $result, false);
    }

    /**
     * Print important activities report page.
     */
    public static function printActivitiesStats(): string
    {
        $keyword = isset($_GET['keyword']) ? (string) $_GET['keyword'] : '';
        $keyword = Security::remove_XSS($keyword);

        $content = '';
        $content .= '
    <style>
        .ch-activities-wrap { margin-top: 10px; }
        .ch-activities-header { display:flex; align-items:flex-end; justify-content:space-between; gap:12px; flex-wrap:wrap; }
        .ch-activities-title { margin:0; }
        .ch-activities-help { margin:6px 0 0; color:#5f6b7a; font-size:13px; }
        .ch-activities-actions { margin:10px 0 16px; }
        .ch-chip-filter { width: 280px; max-width: 100%; padding: 8px 10px; border: 1px solid #d6dde6; border-radius: 8px; }
        .ch-groups { margin-top: 14px; }
        .ch-group { margin: 14px 0; }
        .ch-group-title { margin: 0 0 8px; font-size: 14px; font-weight: 600; color:#2b3645; }
        .ch-chip-row { display:flex; flex-wrap:wrap; gap:8px; }
        .ch-chip {
            display:inline-flex; align-items:center; gap:8px;
            padding: 6px 10px;
            border-radius: 999px;
            border: 1px solid #d6dde6;
            background: #f7f9fc;
            color: #1f2d3d;
            text-decoration: none;
            font-size: 13px;
            line-height: 1;
        }
        .ch-chip:hover { background:#eef3fb; border-color:#c8d3e1; text-decoration:none; }
        .ch-chip-code { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace; font-size: 12px; color:#51606f; }
        .ch-empty { color:#5f6b7a; font-size:13px; }
        .ch-divider { border-top: 1px solid #e6edf5; margin: 14px 0; }
    </style>
    ';

        $content .= '<div class="ch-activities-wrap">';

        $content .= '
        <div class="ch-activities-header">
            <div>
                <h4 class="ch-activities-title">'.get_lang('Important activities').'</h4>
                <div class="ch-activities-help">
                    <!-- This report lists tracked event records. Select an event type below or search by keyword. -->
                    '.get_lang('Search').' / '.get_lang('Event type').'
                </div>
            </div>
        </div>
    ';
        $form = new FormValidator(
            'search_simple',
            'get',
            api_get_self(),
            '',
            ['style' => 'display:inline-block']
        );

        $renderer = &$form->defaultRenderer();
        $renderer->setCustomElementTemplate('<span>{element}</span> ');

        $form->addHidden('report', 'activities');
        $form->addHidden('activities_direction', 'DESC');
        $form->addHidden('activities_column', '4');

        $form->addElement('text', 'keyword', get_lang('Keyword'));
        $form->addButtonSearch(get_lang('Search'), 'submit');

        $content .= '<div class="ch-activities-actions">'.$form->returnForm().'</div>';
        if (!empty($keyword)) {
            $table = new SortableTable(
                'activities',
                ['Statistics', 'getNumberOfActivities'],
                ['Statistics', 'getActivitiesData'],
                7,
                50,
                'DESC'
            );

            $parameters = [];
            $parameters['report'] = 'activities';
            $parameters['keyword'] = $keyword;

            $table->set_additional_parameters($parameters);
            $table->set_header(0, get_lang('Event type'));
            $table->set_header(1, get_lang('Data type'));
            $table->set_header(2, get_lang('Value'));
            $table->set_header(3, get_lang('Course'));
            $table->set_header(4, get_lang('Session'));
            $table->set_header(5, get_lang('Username'));
            $table->set_header(6, get_lang('IP address'));
            $table->set_header(7, get_lang('Date'));

            $content .= $table->return_table();
            $content .= '<div class="ch-divider"></div>';
        }

        $prefix = 'LOG_';
        $userDefinedConstants = get_defined_constants(true)['user'] ?? [];
        $filteredConstants = array_filter(
            $userDefinedConstants,
            static function ($constantName) use ($prefix) {
                return str_starts_with((string) $constantName, $prefix);
            },
            \ARRAY_FILTER_USE_KEY
        );

        $eventTypes = [];
        foreach (array_keys($filteredConstants) as $constantName) {
            if ('LOG_WS' === $constantName) {
                // Expand WS events based on Rest constants.
                $constantValue = (string) constant($constantName);
                if (class_exists('Rest')) {
                    try {
                        $reflection = new ReflectionClass('Rest');
                        foreach ($reflection->getConstants() as $name => $value) {
                            $eventTypes[] = $constantValue.(string) $value;
                        }
                    } catch (Throwable $e) {
                        // Ignore reflection issues.
                    }
                }

                continue;
            }
            if ('_ID' === substr($constantName, -3)) {
                continue;
            }

            $eventTypes[] = (string) constant($constantName);
        }

        $eventTypes = array_values(array_unique(array_filter($eventTypes)));
        sort($eventTypes);

        // Group event types by prefix to make it easier to scan.
        $groupLabels = [
            'course' => 'Course',
            'session' => 'Session',
            'user' => 'User',
            'soc' => 'Social',
            'msg' => 'Message',
            'message' => 'Message',
            'wiki' => 'Wiki',
            'resource' => 'Resource',
            'ws' => 'Webservice',
            'default' => 'Other',
        ];

        $groups = [];
        foreach ($eventTypes as $evt) {
            $evt = trim($evt);
            if ('' === $evt) {
                continue;
            }

            $first = explode('_', $evt, 2)[0] ?? 'default';
            $key = $groupLabels[$first] ?? $groupLabels['default'];

            if (!isset($groups[$key])) {
                $groups[$key] = [];
            }
            $groups[$key][] = $evt;
        }

        // Chips section: click = open the report with keyword.
        $linkBase = api_get_self().'?report=activities&activities_direction=DESC&activities_column=7&keyword=';

        $content .= '
        <div class="ch-activities-header" style="margin-top:8px;">
            <div>
                <h4 class="ch-activities-title">'.get_lang('Event type').'</h4>
                <div class="ch-activities-help">
                    '.get_lang('Click an event type to filter results.').'
                </div>
            </div>
            <input id="chChipFilter" class="ch-chip-filter" type="text" placeholder="Filter event types...">
        </div>
    ';

        if (empty($groups)) {
            $content .= '<div class="ch-empty">No event types found.</div>';
        } else {
            $content .= '<div class="ch-groups" id="chChipGroups">';
            $preferredOrder = ['Course', 'Session', 'User', 'Social', 'Message', 'Resource', 'Wiki', 'Webservice', 'Other'];
            foreach ($preferredOrder as $label) {
                if (empty($groups[$label])) {
                    continue;
                }

                $content .= '<div class="ch-group">';
                $content .= '<div class="ch-group-title">'.htmlspecialchars($label, \ENT_QUOTES, 'UTF-8').' ('.count($groups[$label]).')</div>';
                $content .= '<div class="ch-chip-row">';

                foreach ($groups[$label] as $evt) {
                    $evtEsc = htmlspecialchars($evt, \ENT_QUOTES, 'UTF-8');
                    $human = ucwords(str_replace('_', ' ', $evt));
                    $humanEsc = htmlspecialchars($human, \ENT_QUOTES, 'UTF-8');

                    $content .= '<a class="ch-chip" data-chip-text="'.$evtEsc.' '.$humanEsc.'" href="'.$linkBase.$evtEsc.'" title="'.$evtEsc.'">'
                        .$humanEsc.' <span class="ch-chip-code">'.$evtEsc.'</span></a>';
                }

                $content .= '</div></div>';
            }

            $content .= '</div>';
            $content .= '
        <script>
            (function () {
                var input = document.getElementById("chChipFilter");
                var container = document.getElementById("chChipGroups");
                if (!input || !container) { return; }

                input.addEventListener("input", function () {
                    var q = (input.value || "").toLowerCase().trim();
                    var chips = container.querySelectorAll(".ch-chip");

                    chips.forEach(function (chip) {
                        var t = (chip.getAttribute("data-chip-text") || "").toLowerCase();
                        chip.style.display = (!q || t.indexOf(q) !== -1) ? "" : "none";
                    });
                    var groups = container.querySelectorAll(".ch-group");
                    groups.forEach(function (g) {
                        var visible = g.querySelectorAll(".ch-chip:not([style*=none])").length > 0;
                        g.style.display = visible ? "" : "none";
                    });
                });
            })();
        </script>
        ';
        }

        $content .= '</div>';

        return $content;
    }

    /**
     * Shows statistics about the time of last visit to each course.
     *
     * @throws Exception
     */
    public static function printCourseLastVisit(): string
    {
        $per_page = isset($_GET['per_page']) ? (int) ($_GET['per_page']) : 50;
        $page_nr = isset($_GET['page_nr']) ? (int) ($_GET['page_nr']) : 1;
        $column = isset($_GET['column']) ? (int) ($_GET['column']) : 0;
        $direction = isset($_GET['direction']) ? $_GET['direction'] : \SORT_ASC;

        if (!in_array($direction, [\SORT_ASC, \SORT_DESC])) {
            $direction = \SORT_ASC;
        }
        $form = new FormValidator('courselastvisit', 'get');
        $form->addElement('hidden', 'report', 'courselastvisit');
        $form->addText('date_diff', get_lang('days'), true);
        $form->addRule('date_diff', 'InvalidNumber', 'numeric');
        $form->addButtonSearch(get_lang('Search'), 'submit');
        if (!isset($_GET['date_diff'])) {
            $defaults['date_diff'] = 60;
        } else {
            $defaults['date_diff'] = Security::remove_XSS($_GET['date_diff']);
        }
        $form->setDefaults($defaults);
        $content = $form->returnForm();

        $values = $form->exportValues();
        $date_diff = (int) $values['date_diff'];
        // The legacy DATEDIFF() compared whole calendar days: a course is listed when the day of its latest access
        // is at least $date_diff days before today, i.e. when that access is before the start of the day after.
        $days = max(-36500, min(36500, $date_diff));
        $cutoff = (new DateTime(api_get_utc_datetime(), new DateTimeZone('UTC')))
            ->setTime(0, 0)
            ->modify(sprintf('%+d days', 1 - $days))
            ->format('Y-m-d H:i:s')
        ;

        // Sortable columns only: the ORDER BY never takes the request value.
        $orderBy = [0 => 't.c_id', 1 => 't.c_id', 2 => 'MAX(t.access_date)'];
        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('t.c_id', 'MAX(t.access_date) AS access_date')
            ->from('track_e_lastaccess', 't')
            ->where('t.c_id IS NOT NULL')
            ->andWhere('t.c_id <> 0')
            ->groupBy('t.c_id')
            ->having('MAX(t.access_date) < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->orderBy($orderBy[$column] ?? $orderBy[0], \SORT_DESC == $direction ? 'DESC' : 'ASC')
            ->setFirstResult(max(0, ($page_nr - 1) * $per_page))
            ->setMaxResults(max(0, $per_page))
        ;
        $urlId = self::getAccessUrlReportScope()->getScopeUrlId();
        if (null !== $urlId) {
            $qb
                ->innerJoin('t', 'access_url_rel_course', 'a', 'a.c_id = t.c_id')
                ->andWhere('a.access_url_id = :urlId')
                ->setParameter('urlId', $urlId)
            ;
        }

        $content .= '<p>'.get_lang('Latest access').' &gt;= '.$date_diff.' '.get_lang('days').'</p>';
        $rows = $qb->executeQuery()->fetchAllAssociative();
        if (count($rows) > 0) {
            $courses = [];
            foreach ($rows as $obj) {
                $courseInfo = api_get_course_info_by_id((int) $obj['c_id']);
                $course = [];
                $course[] = $obj['c_id'];
                $courseTitle = htmlspecialchars($courseInfo['title'] ?? $courseInfo['code'] ?? '', \ENT_QUOTES, 'UTF-8');
                $course[] = '<a href="/course/'.(int) $obj['c_id'].'/home">'.$courseTitle.'</a>';
                // Allow sort by date hiding the numerical date
                $course[] = '<span style="display:none;">'.$obj['access_date'].'</span>'.api_convert_and_format_date($obj['access_date']);
                $courses[] = $course;
            }
            $parameters['date_diff'] = $date_diff;
            $parameters['report'] = 'courselastvisit';
            $table_header[] = [get_lang('Id'), true];
            $table_header[] = [get_lang('Course title'), true];
            $table_header[] = [get_lang('Latest access'), true];

            ob_start();
            Display::display_sortable_table(
                $table_header,
                $courses,
                ['column' => $column, 'direction' => $direction],
                [],
                $parameters
            );
            $content .= ob_get_contents();
            ob_end_clean();
        } else {
            $content .= get_lang('No search results');
        }

        return $content;
    }

    /**
     * Displays the statistics of the messages sent and received by each user in the social network.
     *
     * @param string $messageType Type of message: 'sent' or 'received'
     *
     * @return array Message list
     */
    public static function getMessages(string $messageType): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'u.lastname AS lastname',
                'u.firstname AS firstname',
                'u.username AS username',
                'COUNT(DISTINCT m.id) AS count_message'
            )
            ->from(Message::class, 'm')
            ->where('u.active <> :softDeleted')
            ->setParameter('softDeleted', USER_SOFT_DELETED)
            ->orderBy('COUNT(DISTINCT m.id)', 'DESC')
        ;

        switch ($messageType) {
            case 'sent':
                $qb
                    ->innerJoin(MessageRelUser::class, 'mru', 'WITH', 'm.id = IDENTITY(mru.message) AND mru.receiverType = :receiverType')
                    ->innerJoin(User::class, 'u', 'WITH', 'm.sender = u')
                    ->groupBy('m.sender')
                    ->addGroupBy('u.id')
                    ->setParameter('receiverType', MessageRelUser::TYPE_SENDER)
                ;

                break;

            case 'received':
                $qb
                    ->innerJoin(MessageRelUser::class, 'mru', 'WITH', 'm.id = IDENTITY(mru.message) AND mru.receiverType = :receiverType')
                    ->innerJoin(User::class, 'u', 'WITH', 'mru.receiver = u')
                    ->groupBy('mru.receiver')
                    ->addGroupBy('u.id')
                    ->setParameter('receiverType', MessageRelUser::TYPE_TO)
                ;

                break;

            default:
                throw new InvalidArgumentException('Unknown message type: '.$messageType);
        }

        $accessUrlUtil = Container::getAccessUrlUtil();

        if ($accessUrlUtil->isMultiple()) {
            $accessUrl = $accessUrlUtil->getCurrent();
            $qb
                ->innerJoin(AccessUrlRelUser::class, 'url', 'WITH', 'url.user = u')
                ->andWhere('IDENTITY(url.url) = :urlId')
                ->setParameter('urlId', (int) $accessUrl->getId())
            ;
        }
        $messages_sent = [];
        foreach ($qb->getQuery()->getArrayResult() as $messages) {
            if (empty($messages['username'])) {
                $messages['username'] = get_lang('Unknown');
            }
            $users = api_get_person_name(
                $messages['firstname'],
                $messages['lastname']
            ).'<br />('.$messages['username'].')';
            $messages_sent[$users] = $messages['count_message'];
        }

        return $messages_sent;
    }

    /**
     * Count the number of friends for each social network users.
     *
     * @throws Exception
     */
    public static function getFriends(): array
    {
        $accessUrlUtil = Container::getAccessUrlUtil();

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'u.lastname AS lastname',
                'u.firstname AS firstname',
                'u.username AS username',
                'COUNT(uf.friend) AS count_friend'
            )
            ->from(UserRelUser::class, 'uf')
            ->innerJoin('uf.user', 'u')
            ->where('u.active <> :softDeleted')
            ->andWhere('uf.relationType <> :rrhh')
            ->setParameter('softDeleted', USER_SOFT_DELETED)
            ->setParameter('rrhh', UserRelUser::USER_RELATION_TYPE_RRHH)
            ->groupBy('uf.user')
            ->addGroupBy('u.id')
            ->orderBy('COUNT(uf.friend)', 'DESC')
        ;
        if ($accessUrlUtil->isMultiple()) {
            $accessUrl = $accessUrlUtil->getCurrent();
            $qb
                ->innerJoin(AccessUrlRelUser::class, 'url', 'WITH', 'url.user = uf.user')
                ->andWhere('IDENTITY(url.url) = :urlId')
                ->setParameter('urlId', (int) $accessUrl->getId())
            ;
        }
        $list_friends = [];
        foreach ($qb->getQuery()->getArrayResult() as $friends) {
            $users = api_get_person_name($friends['firstname'], $friends['lastname']).'<br />('.$friends['username'].')';
            $list_friends[$users] = $friends['count_friend'];
        }

        return $list_friends;
    }

    /**
     * Returns the number of users that didn't log in for a certain period of time.
     *
     * @throws Exception
     */
    public static function printUsersNotLoggedInStats(): string
    {
        $totalLogin = [];
        $total = self::countUsers();
        $scope = self::getAccessUrlReportScope();
        $now = new DateTime(api_get_utc_datetime(), new DateTimeZone('UTC'));

        // Each period is the span (counted back from now) in which a login still counts; null means any login.
        $periods = [
            get_lang('This day') => '-1 day',
            get_lang('In the last 7 days') => '-7 days',
            get_lang('In the last 31 days') => '-31 days',
            sprintf(get_lang('Last %d months'), 6) => '-6 months',
            get_lang('Never connected') => null,
        ];
        foreach ($periods as $index => $span) {
            $qb = Database::getManager()->getConnection()->createQueryBuilder()
                ->select('COUNT(DISTINCT l.login_user_id)')
                ->from('track_e_login', 'l')
            ;
            $scope->applyToLoginQuery($qb, 'l');
            if (null !== $span) {
                $qb
                    ->andWhere('l.login_date >= :cutoff')
                    ->setParameter('cutoff', (clone $now)->modify($span)->format('Y-m-d H:i:s'))
                ;
            }
            $r = $total - (int) $qb->executeQuery()->fetchOne();
            $totalLogin[$index] = $r < 0 ? 0 : $r;
        }

        return self::printStats(
            get_lang('Not logged in for some time'),
            $totalLogin,
            false
        );
    }

    /**
     * Returns an array with indexes as the 'yyyy-mm-dd' format of each date
     * within the provided range (including limits). Dates are assumed to be
     * given in UTC.
     *
     * @param string $startDate  Start date, in Y-m-d or Y-m-d h:i:s format
     * @param string $endDate    End date, in Y-m-d or Y-m-d h:i:s format
     * @param ?bool  $removeYear Whether to remove the year in the results (for easier reading)
     *
     * @return array|bool False on error in the params, array of [date1 => 0, date2 => 0, ...] otherwise
     */
    public static function buildDatesArray(string $startDate, string $endDate, ?bool $removeYear = false): mixed
    {
        if (strlen($startDate) > 10) {
            $startDate = substr($startDate, 0, 10);
        }
        if (strlen($endDate) > 10) {
            $endDate = substr($endDate, 0, 10);
        }

        if (!preg_match('/\d{4}-\d{2}-\d{2}/', $startDate)) {
            return false;
        }
        if (!preg_match('/\d{4}-\d{2}-\d{2}/', $endDate)) {
            return false;
        }

        // UTC midnight, the clock api_get_utc_datetime() formats the keys with.
        $startTimestamp = strtotime($startDate.' UTC');
        $endTimestamp = strtotime($endDate.' UTC');

        $list = [];
        for ($time = $startTimestamp; $time <= $endTimestamp; $time += 86400) {
            $datetime = api_get_utc_datetime($time);
            $key = $removeYear ? substr($datetime, 5, 5) : substr($datetime, 0, 10);
            $list[$key] = 0;
        }

        return $list;
    }

    /**
     * Builds a Chart.js chart from an Ajax endpoint that returns JSON chart data.
     *
     * Expected JSON format:
     * {
     *   "labels": [...],
     *   "datasets": [...]
     * }
     */
    public static function getJSChartTemplate(
        string $url,
        string $type,
        string $options = '',
        string $canvasId = 'canvas',
        bool $fullSize = false,
        string $onClickHandler = '',
        string $afterInitJs = '',
        array $dimensions = []
    ): string {
        $urlJs = json_encode($url, \JSON_UNESCAPED_SLASHES);
        $typeJs = json_encode($type, \JSON_UNESCAPED_SLASHES);
        $canvasIdJs = json_encode($canvasId, \JSON_UNESCAPED_SLASHES);

        $typeLower = strtolower(trim($type));
        $isCircular = in_array($typeLower, ['pie', 'doughnut', 'polararea'], true);

        // For circular charts, default to a centered medium size (60%) unless overridden.
        $circularScale = isset($dimensions['circular_scale']) ? (float) $dimensions['circular_scale'] : 0.5;
        if ($circularScale <= 0) {
            $circularScale = 0.5;
        }
        if ($circularScale > 1) {
            $circularScale = 1.0;
        }

        // Build options:
        // - For non-circular charts, when fullSize=true, disable aspect ratio so it fills the wrapper.
        // - For circular charts, keep aspect ratio to avoid massive charts on tall wrappers.
        $options = trim($options);
        if ($isCircular) {
            $baseOptions = 'responsive: true, maintainAspectRatio: true, devicePixelRatio: Math.min(2, window.devicePixelRatio || 1),';
        } else {
            $baseOptions = $fullSize
                ? 'responsive: true, maintainAspectRatio: false, devicePixelRatio: Math.min(2, window.devicePixelRatio || 1),'
                : 'responsive: true, devicePixelRatio: Math.min(2, window.devicePixelRatio || 1),';
        }

        $finalOptions = trim($baseOptions.' '.$options);
        $finalOptions = rtrim($finalOptions, ", \n\r\t");
        $optionsJs = '{'.$finalOptions.'}';

        $w = isset($dimensions['width']) ? (int) $dimensions['width'] : 0;
        $h = isset($dimensions['height']) ? (int) $dimensions['height'] : 0;

        $applyDimensionsJs = '';
        if ($w > 0 || $h > 0) {
            $applyDimensionsJs .= '
            var el = document.getElementById(canvasId);
            if (el) {'.($w > 0 ? ' el.width = '.$w.';' : '').($h > 0 ? ' el.height = '.$h.';' : '').'}
        ';
        }

        // Apply a default centered medium size for circular charts (unless explicit width/height provided).
        $applyCircularSizingJs = '';
        if ($isCircular && $w <= 0 && $h <= 0 && $circularScale < 1.0) {
            $percent = (int) round($circularScale * 100);
            $applyCircularSizingJs = '
            // Center and scale down circular charts by default.
            ctxEl.style.display = "block";
            ctxEl.style.marginLeft = "auto";
            ctxEl.style.marginRight = "auto";
            ctxEl.style.width = "'.$percent.'%";
            ctxEl.style.maxWidth = "'.$percent.'%";
            ctxEl.style.height = "auto";
        ';
        } elseif ($isCircular) {
            // Always center circular charts even if scale is 100% or dimensions were provided.
            $applyCircularSizingJs = '
            ctxEl.style.display = "block";
            ctxEl.style.marginLeft = "auto";
            ctxEl.style.marginRight = "auto";
        ';
        }

        $bindOnClickJs = '';
        if (!empty(trim($onClickHandler))) {
            // "chart" variable is available in the handler
            $bindOnClickJs = '
            options.onClick = function(evt) {
                '.$onClickHandler.'
            };
        ';
        }

        $afterInitJs = trim($afterInitJs);
        $afterInitBlock = '' !== $afterInitJs ? $afterInitJs : '';

        return <<<JS
        <script>
            $(function () {
                var url = $urlJs;
                var canvasId = $canvasIdJs;
                var ctxEl = document.getElementById(canvasId);

                if (!ctxEl) {
                    // Canvas not found: nothing to render.
                    return;
                }

                $applyCircularSizingJs
                $applyDimensionsJs

                var ctx = ctxEl.getContext('2d');
                var chart = null;

                $.ajax({
                    url: url,
                    dataType: "json"
                }).done(function (payload) {
                    var data = payload;

                    // If backend returns a JSON string, parse it.
                    if (typeof data === "string") {
                        try { data = JSON.parse(data); } catch (e) { data = null; }
                    }

                    if (!data || !data.labels || !data.datasets) {
                        // Invalid dataset: do not crash the page.
                        return;
                    }

                    var options = $optionsJs;

                    $bindOnClickJs

                    chart = new Chart(ctx, {
                        type: $typeJs,
                        data: data,
                        options: options
                    });

                    setTimeout(function(){ if (chart) chart.resize(); }, 80);
                    setTimeout(function(){ if (chart) chart.resize(); }, 280);

                    $afterInitBlock
                });
            });
        </script>
        JS;
    }

    /**
     * Builds a Chart.js chart from a PHP array (no Ajax call).
     */
    public static function getJSChartTemplateWithData(
        array $chartData,
        string $type,
        string $options = '',
        string $canvasId = 'canvas',
        bool $fullSize = false,
        string $onClickHandler = '',
        string $afterInitJs = '',
        array $dimensions = []
    ): string {
        $dataJs = json_encode($chartData, \JSON_UNESCAPED_SLASHES);
        $typeJs = json_encode($type, \JSON_UNESCAPED_SLASHES);
        $canvasIdJs = json_encode($canvasId, \JSON_UNESCAPED_SLASHES);

        $typeLower = strtolower(trim($type));
        $isCircular = in_array($typeLower, ['pie', 'doughnut', 'polararea'], true);

        // For circular charts, default to a centered medium size (60%) unless overridden.
        $circularScale = isset($dimensions['circular_scale']) ? (float) $dimensions['circular_scale'] : 0.5;
        if ($circularScale <= 0) {
            $circularScale = 0.5;
        }
        if ($circularScale > 1) {
            $circularScale = 1.0;
        }

        $options = trim($options);
        if ($isCircular) {
            $baseOptions = 'responsive: true, maintainAspectRatio: false, devicePixelRatio: Math.min(2, window.devicePixelRatio || 1),';
        } else {
            $baseOptions = $fullSize
                ? 'responsive: true, maintainAspectRatio: false,'
                : 'responsive: true,';
        }

        $finalOptions = trim($baseOptions.' '.$options);
        $finalOptions = rtrim($finalOptions, ", \n\r\t");
        $optionsJs = '{'.$finalOptions.'}';

        $w = isset($dimensions['width']) ? (int) $dimensions['width'] : 0;
        $h = isset($dimensions['height']) ? (int) $dimensions['height'] : 0;

        $applyDimensionsJs = '';
        if ($w > 0 || $h > 0) {
            $applyDimensionsJs .= '
            var el = document.getElementById(canvasId);
            if (el) {'.($w > 0 ? ' el.width = '.$w.';' : '').($h > 0 ? ' el.height = '.$h.';' : '').'}
        ';
        }

        $applyCircularSizingJs = '';
        if ($isCircular && $w <= 0 && $h <= 0 && $circularScale < 1.0) {
            $percent = (int) round($circularScale * 100);
            $applyCircularSizingJs = '
            // Center and scale down circular charts by default.
            ctxEl.style.display = "block";
            ctxEl.style.marginLeft = "auto";
            ctxEl.style.marginRight = "auto";
            ctxEl.style.width = "'.$percent.'%";
            ctxEl.style.maxWidth = "'.$percent.'%";
            ctxEl.style.height = "auto";
        ';
        } elseif ($isCircular) {
            $applyCircularSizingJs = '
            ctxEl.style.display = "block";
            ctxEl.style.marginLeft = "auto";
            ctxEl.style.marginRight = "auto";
        ';
        }

        $bindOnClickJs = '';
        if (!empty(trim($onClickHandler))) {
            $bindOnClickJs = '
            options.onClick = function(evt) {
                '.$onClickHandler.'
            };
        ';
        }

        $afterInitJs = trim($afterInitJs);
        $afterInitBlock = '' !== $afterInitJs ? $afterInitJs : '';

        return <<<JS
            <script>
                $(function () {
                    var canvasId = $canvasIdJs;
                    var ctxEl = document.getElementById(canvasId);

                    if (!ctxEl) {
                        return;
                    }

                    $applyCircularSizingJs
                    $applyDimensionsJs

                    var ctx = ctxEl.getContext('2d');
                    var chart = null;

                    var data = $dataJs;
                    var options = $optionsJs;

                    $bindOnClickJs

                    chart = new Chart(ctx, {
                        type: $typeJs,
                        data: data,
                        options: options
                    });

                    setTimeout(function(){ if (chart) chart.resize(); }, 80);
                    setTimeout(function(){ if (chart) chart.resize(); }, 280);

                    $afterInitBlock
                });
            </script>
            JS;
    }

    public static function buildJsChartData(array $all, string $chartName): array
    {
        $list = [];
        $palette = ChamiloHelper::getColorPalette(true, true);
        foreach ($all as $tick => $tock) {
            $list['labels'][] = $tick;
        }

        $list['datasets'][0]['label'] = $chartName;
        $list['datasets'][0]['borderColor'] = 'rgba(255,255,255,1)';

        $i = 0;
        foreach ($all as $tick => $tock) {
            $j = $i % count($palette);
            $list['datasets'][0]['data'][] = $tock;
            $list['datasets'][0]['backgroundColor'][] = $palette[$j];
            $i++;
        }

        $scoreDisplay = ScoreDisplay::instance();
        $table = new HTML_Table(['class' => 'data_table stats_table']);
        $headers = [
            get_lang('Name'),
            get_lang('Count'),
            get_lang('Percentage'),
        ];
        $row = 0;
        $column = 0;
        foreach ($headers as $header) {
            $table->setHeaderContents($row, $column, $header);
            $column++;
        }

        $total = 0;
        foreach ($all as $name => $value) {
            $total += $value;
        }
        $row++;
        foreach ($all as $name => $value) {
            $table->setCellContents($row, 0, $name);
            $table->setCellContents($row, 1, $value);
            $table->setCellContents($row, 2, $scoreDisplay->display_score([$value, $total], SCORE_PERCENT));
            $row++;
        }
        $table = Display::page_subheader2($chartName).$table->toHtml();

        return ['chart' => $list, 'table' => $table];
    }

    /**
     * Display the Logins By Date report and allow export its result to XLS.
     */
    public static function printLoginsByDate(): mixed
    {
        if (isset($_GET['export']) && 'xls' === $_GET['export']) {
            $result = self::getLoginsByDate($_GET['start'], $_GET['end']);
            $data = [[get_lang('Username'), get_lang('First name'), get_lang('Last name'), get_lang('Total time')]];

            foreach ($result as $i => $item) {
                $data[] = [
                    $item['username'],
                    $item['firstname'],
                    $item['lastname'],
                    api_time_to_hms($item['time_count']),
                ];
            }

            Export::arrayToXls($data);

            exit;
        }

        $content = Display::page_header(get_lang('Logins by date'));

        $actions = '';
        $form = new FormValidator('frm_logins_by_date', 'get');
        $form->addDateRangePicker(
            'daterange',
            get_lang('Date range'),
            true,
            ['format' => 'YYYY-MM-DD', 'timePicker' => 'false', 'validate_format' => 'Y-m-d']
        );
        $form->addHidden('report', 'logins_by_date');
        $form->addButtonFilter(get_lang('Search'));

        if ($form->validate()) {
            $values = $form->exportValues();

            $result = self::getLoginsByDate($values['daterange_start'], $values['daterange_end']);

            if (!empty($result)) {
                $actions = Display::url(
                    Display::getMdiIcon(ActionIcon::EXPORT_SPREADSHEET, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Export to XLS')),
                    api_get_self().'?'.http_build_query(
                        [
                            'report' => 'logins_by_date',
                            'export' => 'xls',
                            'start' => Security::remove_XSS($values['daterange_start']),
                            'end' => Security::remove_XSS($values['daterange_end']),
                        ]
                    )
                );
            }

            $table = new HTML_Table(['class' => 'data_table stats_table']);
            $table->setHeaderContents(0, 0, get_lang('Username'));
            $table->setHeaderContents(0, 1, get_lang('First name'));
            $table->setHeaderContents(0, 2, get_lang('Last name'));
            $table->setHeaderContents(0, 3, get_lang('Total time'));

            foreach ($result as $i => $item) {
                $table->setCellContents($i + 1, 0, $item['username']);
                $table->setCellContents($i + 1, 1, $item['firstname']);
                $table->setCellContents($i + 1, 2, $item['lastname']);
                $table->setCellContents($i + 1, 3, api_time_to_hms($item['time_count']));
            }

            $table->setColAttributes(0, ['class' => 'text-center']);
            $table->setColAttributes(3, ['class' => 'text-center']);
            $content = $table->toHtml();
        }

        $content .= $form->returnForm();

        if (!empty($actions)) {
            $content .= Display::toolbarAction('logins_by_date_toolbar', [$actions]);
        }

        return $content;
    }

    /**
     * Return HTML table for the student boss role, for the given user ID.
     */
    public static function getBossTable(int $bossId): string
    {
        $students = UserManager::getUsersFollowedByStudentBoss(
            $bossId,
            0,
            false,
            false,
            false,
            null,
            null,
            null,
            null,
            1
        );

        if (!empty($students)) {
            $table = new HTML_Table(['class' => 'table table-responsive', 'id' => 'table_'.$bossId]);
            $headers = [
                get_lang('Name'),
            ];
            $row = 0;
            $column = 0;
            foreach ($headers as $header) {
                $table->setHeaderContents($row, $column, $header);
                $column++;
            }
            $row++;
            foreach ($students as $student) {
                $column = 0;
                $content = api_get_person_name($student['firstname'], $student['lastname']);
                $content = '<div style="width: 200px; overflow-wrap: break-word;">'.$content.'</div>';
                $table->setCellContents(
                    $row,
                    $column++,
                    $content
                );
                $row++;
            }

            return $table->toHtml();
        }

        return '<table id="table_'.$bossId.'"></table>';
    }

    /**
     * @throws Exception
     */
    public static function getLoginsByDate(string $startDate, string $endDate): array
    {
        $startDate = api_get_utc_datetime("$startDate 00:00:00");
        $endDate = api_get_utc_datetime("$endDate 23:59:59");

        if (empty($startDate) || empty($endDate)) {
            return [];
        }

        $connection = Database::getManager()->getConnection();
        $maxSeconds = SessionTimeLimit::secondsForMinutes((int) api_get_setting('tracking.max_time_spent_per_session_threshold'));
        $durationSql = SessionTimeLimit::sqlForSecondsWithDialect(
            ReportSqlDialect::fromConnection($connection),
            'l.login_date',
            'l.logout_date',
            $maxSeconds
        );

        $qb = $connection->createQueryBuilder()
            ->select('u.id', 'u.firstname', 'u.lastname', 'u.username', 'SUM('.$durationSql.') AS time_count')
            ->from('user', 'u')
            ->innerJoin('u', 'track_e_login', 'l', 'u.id = l.login_user_id')
            ->where('u.active <> :softDeleted')
            ->andWhere('l.login_date BETWEEN :startDate AND :endDate')
            ->groupBy('u.id')
            ->orderBy('u.id')
            ->setParameter('softDeleted', USER_SOFT_DELETED)
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
        ;
        $scope = self::getAccessUrlReportScope();
        $scope->applyToUserQuery($qb, 'u', 'au');
        $scope->applyLoginAccessUrlCondition($qb, 'l');

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Gets the number of new users registered between two dates.
     *
     * @throws Exception
     */
    public static function getNewUserRegistrations(string $startDate, string $endDate): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('u.createdAt AS createdAt')
            ->from(User::class, 'u')
            ->where('u.createdAt BETWEEN :startDate AND :endDate')
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
            ->getQuery()
            ->getScalarResult()
        ;

        $perDay = [];
        foreach ($rows as $row) {
            $day = $row['createdAt'] instanceof DateTimeInterface
                ? $row['createdAt']->format('Y-m-d')
                : substr((string) $row['createdAt'], 0, 10);
            $perDay[$day] = ($perDay[$day] ?? 0) + 1;
        }
        ksort($perDay);

        $data = [];
        foreach ($perDay as $day => $userCount) {
            $data[] = ['date' => (string) $day, 'count' => $userCount];
        }

        return $data;
    }

    /**
     * Gets the number of users registered by creator (creator_id) between two dates.
     *
     * @throws Exception
     */
    public static function getUserRegistrationsByCreator(string $startDate, string $endDate): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('u.creatorId AS creator_id', 'COUNT(u.id) AS user_count', 'c.firstname AS firstname', 'c.lastname AS lastname')
            ->from(User::class, 'u')
            ->leftJoin(User::class, 'c', 'WITH', 'u.creatorId = c.id')
            ->where('u.createdAt BETWEEN :startDate AND :endDate')
            ->andWhere('u.creatorId IS NOT NULL')
            ->setParameter('startDate', $startDate)
            ->setParameter('endDate', $endDate)
            ->groupBy('u.creatorId')
            ->addGroupBy('c.id')
            ->getQuery()
            ->getArrayResult()
        ;
        $data = [];
        foreach ($rows as $row) {
            $userCount = is_numeric($row['user_count']) ? (int) $row['user_count'] : 0;
            $name = trim($row['firstname'].' '.$row['lastname']);
            if (!empty($name)) {
                $data[] = [
                    'name' => $name,
                    'count' => $userCount,
                ];
            }
        }

        return $data;
    }

    /**
     * Initializes an array with dates between two given dates, setting each date's value to 0.
     *
     * @throws Exception
     */
    public static function initializeDateRangeArray(string $startDate, string $endDate): array
    {
        $dateRangeArray = [];
        $currentDate = new DateTime($startDate);
        $endDate = new DateTime($endDate);

        // Loop through the date range and initialize each date with 0
        while ($currentDate <= $endDate) {
            $formattedDate = $currentDate->format('Y-m-d');
            $dateRangeArray[$formattedDate] = 0;
            $currentDate->modify('+1 day');
        }

        return $dateRangeArray;
    }

    /**
     * Checks if the difference between two dates is more than one month.
     *
     * @throws Exception
     */
    public static function isMoreThanAMonth(string $dateStart, string $dateEnd): bool
    {
        $startDate = new DateTime($dateStart);
        $endDate = new DateTime($dateEnd);

        $diff = $startDate->diff($endDate);

        if ($diff->y >= 1) {
            return true;
        }

        if ($diff->m > 1) {
            return true;
        }

        if (1 == $diff->m) {
            return $diff->d > 0;
        }

        return false;
    }

    /**
     * Groups registration data by month.
     *
     * @throws Exception
     */
    public static function groupByMonth(array $registrations): array
    {
        $groupedData = [];

        foreach ($registrations as $registration) {
            $monthYear = (new DateTime($registration['date']))->format('Y-m');
            if (isset($groupedData[$monthYear])) {
                $groupedData[$monthYear] += $registration['count'];
            } else {
                $groupedData[$monthYear] = $registration['count'];
            }
        }

        return $groupedData;
    }

    /**
     * Retrieves the available tools using the repository.
     */
    public static function getAvailableTools(): array
    {
        $em = Database::getManager();
        $repo = $em->getRepository(ResourceLink::class);

        return $repo->getAvailableTools();
    }

    /**
     * Generates a report of tool usage based on the provided tool IDs.
     */
    public static function getToolUsageReportByTools(array $toolIds): array
    {
        $em = Database::getManager();
        $repo = $em->getRepository(ResourceLink::class);

        return $repo->getToolUsageReportByTools($toolIds);
    }

    /**
     * Return de number of certificates generated.
     * This function is resource intensive.
     *
     * @throws Doctrine\DBAL\Exception
     * @throws Exception
     */
    public static function countCertificatesByQuarter(?string $dateFrom = null, ?string $dateUntil = null): int
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(GradebookCertificate::class, 'c')
        ;
        if (!empty($dateFrom) && !empty($dateUntil)) {
            $qb->where('c.createdAt BETWEEN :dateFrom AND :dateUntil')
                ->setParameter('dateFrom', api_get_utc_datetime("$dateFrom 00:00:00"))
                ->setParameter('dateUntil', api_get_utc_datetime("$dateUntil 23:59:59"))
            ;
        } elseif (!empty($dateFrom)) {
            $qb->where('c.createdAt >= :dateFrom')
                ->setParameter('dateFrom', api_get_utc_datetime("$dateFrom 00:00:00"))
            ;
        } elseif (!empty($dateUntil)) {
            $qb->where('c.createdAt <= :dateUntil')
                ->setParameter('dateUntil', api_get_utc_datetime("$dateUntil 23:59:59"))
            ;
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Get the number of logins by dates.
     * This function is resource intensive.
     *
     * @throws Exception
     */
    public static function getSessionsByDuration(string $dateFrom, string $dateUntil): array
    {
        $results = [
            '0' => 0,
            '5' => 0,
            '10' => 0,
            '15' => 0,
            '30' => 0,
            '60' => 0,
        ];
        if (!empty($dateFrom) && !empty($dateUntil)) {
            $dateFrom = api_get_utc_datetime("$dateFrom 00:00:00");
            $dateUntil = api_get_utc_datetime("$dateUntil 23:59:59");

            $qb = Database::getManager()->getConnection()->createQueryBuilder()
                ->select('l.login_id', 'l.login_date', 'l.logout_date')
                ->from('track_e_login', 'l')
                ->where('l.login_date >= :dateFrom')
                ->andWhere('l.logout_date <= :dateUntil')
                ->setParameter('dateFrom', $dateFrom)
                ->setParameter('dateUntil', $dateUntil)
            ;
            self::getAccessUrlReportScope()->applyToLoginQuery($qb, 'l');

            $utc = new DateTimeZone('UTC');
            foreach ($qb->executeQuery()->fetchAllAssociative() as $session) {
                $duration = (new DateTimeImmutable($session['logout_date'], $utc))->getTimestamp()
                    - (new DateTimeImmutable($session['login_date'], $utc))->getTimestamp();
                if ($duration > 3600) {
                    $results['60']++;
                } elseif ($duration > 1800) {
                    $results['30']++;
                } elseif ($duration > 900) {
                    $results['15']++;
                } elseif ($duration > 600) {
                    $results['10']++;
                } elseif ($duration > 300) {
                    $results['5']++;
                } else {
                    $results['0']++;
                }
            }
        }

        return $results;
    }

    /**
     * Returns the number of user subscriptions grouped by day.
     */
    public static function getSubscriptionsByDay(string $startDate, string $endDate): array
    {
        $conn = Database::getManager()->getConnection();
        $day = ReportSqlDialect::fromConnection($conn)->dateFormat('default_date', '%Y-%m-%d');
        $sql = "
        SELECT $day AS date, COUNT(default_id) AS count
        FROM track_e_default
        WHERE default_event_type = :eventType
        AND default_date BETWEEN :start AND :end
        GROUP BY $day
        ORDER BY $day
    ";

        return $conn->executeQuery($sql, [
            'eventType' => 'user_subscribed',
            'start' => $startDate.' 00:00:00',
            'end' => $endDate.' 23:59:59',
        ])->fetchAllAssociative();
    }

    /**
     * Returns the number of user unsubscriptions grouped by day.
     */
    public static function getUnsubscriptionsByDay(string $startDate, string $endDate): array
    {
        $conn = Database::getManager()->getConnection();
        $day = ReportSqlDialect::fromConnection($conn)->dateFormat('default_date', '%Y-%m-%d');
        $sql = "
        SELECT $day AS date, COUNT(default_id) AS count
        FROM track_e_default
        WHERE default_event_type IN (:eventType1, :eventType2)
        AND default_date BETWEEN :start AND :end
        GROUP BY $day
        ORDER BY $day
    ";

        return $conn->executeQuery($sql, [
            'eventType1' => 'user_unsubscribed',
            'eventType2' => 'session_user_deleted',
            'start' => $startDate.' 00:00:00',
            'end' => $endDate.' 23:59:59',
        ], [
            'eventType1' => ParameterType::STRING,
            'eventType2' => ParameterType::STRING,
        ])->fetchAllAssociative();
    }

    /**
     * Users with activity in this course but not officially enrolled (optionally in a session).
     */
    public static function getNonRegisteredActiveUsersInCourse(int $courseId, int $sessionId = 0): array
    {
        $em = Database::getManager();
        $conn = $em->getConnection();

        if ($sessionId > 0) {
            // When working inside a session
            $sql = '
            SELECT
                u.id AS id,
                u.firstname AS firstname,
                u.lastname AS lastname,
                u.email AS email,
                MAX(t.access_date) AS lastAccess
            FROM track_e_access t
            INNER JOIN user u ON u.id = t.access_user_id
            LEFT JOIN session_rel_course_rel_user scru
                ON scru.user_id = u.id
                AND scru.c_id = :courseId
                AND scru.session_id = :sessionId
            WHERE
                t.c_id = :courseId
                AND t.session_id = :sessionId
                AND u.active <> -2
                AND scru.id IS NULL
            GROUP BY
                u.id, u.firstname, u.lastname, u.email
            ORDER BY
                lastAccess DESC
        ';
        } else {
            // When not in session (regular course access)
            $sql = '
            SELECT
                u.id AS id,
                u.firstname AS firstname,
                u.lastname AS lastname,
                u.email AS email,
                MAX(t.access_date) AS lastAccess
            FROM track_e_access t
            INNER JOIN user u ON u.id = t.access_user_id
            LEFT JOIN course_rel_user cu
                ON cu.user_id = u.id
                AND cu.c_id = :courseId
            WHERE
                t.c_id = :courseId
                AND u.active <> -2
                AND cu.id IS NULL
            GROUP BY
                u.id, u.firstname, u.lastname, u.email
            ORDER BY
                lastAccess DESC
        ';
        }

        // Execute SQL safely
        $stmt = $conn->prepare($sql);
        $stmt->bindValue('courseId', $courseId);
        if ($sessionId > 0) {
            $stmt->bindValue('sessionId', $sessionId);
        }

        $rows = $stmt->executeQuery()->fetchAllAssociative();

        // Format date results nicely
        foreach ($rows as &$r) {
            $r['lastAccess'] = !empty($r['lastAccess'])
                ? (new DateTime($r['lastAccess']))->format('Y-m-d H:i:s')
                : '';
        }

        return $rows;
    }

    public static function statistics_render_menu(array $tools): string
    {
        if (empty($tools)) {
            return '';
        }

        $baseUrl = api_get_self();
        $current = $_GET;
        $cols = min(count($tools), 5);

        $parseQuery = static function (string $query): array {
            $decoded = html_entity_decode($query, \ENT_QUOTES);
            $params = [];
            parse_str($decoded, $params);

            return is_array($params) ? $params : [];
        };

        $isActiveItem = static function (array $params) use ($current): bool {
            if (empty($params)) {
                return false;
            }

            foreach ($params as $k => $v) {
                if (!array_key_exists($k, $current)) {
                    return false;
                }
                if ((string) $current[$k] !== (string) $v) {
                    return false;
                }
            }

            return true;
        };

        $buildUrl = static function (array $params) use ($baseUrl): string {
            if (empty($params)) {
                return $baseUrl;
            }

            $query = http_build_query($params, '', '&', \PHP_QUERY_RFC3986);

            return str_contains($baseUrl, '?')
                ? ($baseUrl.'&'.$query)
                : ($baseUrl.'?'.$query);
        };

        $activeInfo = null;
        $out = '<nav class="w-full">';
        static $cssPrinted = false;
        if (!$cssPrinted) {
            $cssPrinted = true;

            $out .= '<style>
        .stats-menu-wrap{ overflow-x:auto; padding-bottom:2px; }
        .stats-menu-grid{
          --stats-cols: 5;
          display:grid;
          gap:1rem;
          align-items:start;
          grid-template-columns: repeat(1, minmax(0, 1fr));
        }
        .p-inputtext, .p-select { width: auto !important; }
        @media (min-width:640px){
          .stats-menu-grid{ grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (min-width:768px){
          .stats-menu-grid{ grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (min-width:1024px){
          .stats-menu-grid{ grid-template-columns: repeat(var(--stats-cols), minmax(240px, 1fr)); }
        }
        </style>';
        }

        $out .= '<div class="stats-menu-wrap">';
        $out .= '<div class="stats-menu-grid" style="--stats-cols:'.(int) $cols.'">';

        foreach ($tools as $section => $items) {
            $section = (string) $section;

            $sectionHasActive = false;
            foreach ($items as $key => $_label) {
                $params = $parseQuery((string) $key);
                if ($isActiveItem($params)) {
                    $sectionHasActive = true;

                    break;
                }
            }

            $sectionCardClass = $sectionHasActive
                ? 'border-primary-border ring-1 ring-primary-border'
                : 'border-gray-25';

            $dotClass = $sectionHasActive ? 'bg-primary' : 'bg-gray-50';

            $out .= '<section class="self-start h-fit min-w-0 rounded-2xl border '.$sectionCardClass.' bg-white p-4 shadow-sm">';
            $out .= '  <h3 class="flex items-center gap-2 text-sm font-semibold text-gray-90">
            <span class="h-2 w-2 rounded-full '.$dotClass.'"></span>
            '.htmlspecialchars($section, \ENT_QUOTES).'
        </h3>';

            $out .= '  <ul class="mt-3 space-y-1">';

            foreach ($items as $key => $label) {
                $params = $parseQuery((string) $key);
                $url = $buildUrl($params);
                $active = $isActiveItem($params);

                if ($active) {
                    $activeInfo = ['section' => $section, 'label' => (string) $label];
                }
                $aClass = $active
                    ? 'bg-support-1 text-gray-90 ring-1 ring-primary-border'
                    : 'text-gray-90 hover:bg-gray-15 hover:text-gray-90';

                $itemDotClass = $active ? 'bg-primary' : 'bg-gray-50 group-hover:bg-primary';

                $out .= '<li>
            <a href="'.htmlspecialchars($url, \ENT_QUOTES).'"
               '.($active ? 'aria-current="page"' : '').'
               class="group flex items-start justify-between gap-3 rounded-xl px-3 py-2 text-sm font-medium transition
                      focus:outline-none focus:ring-2 focus:ring-primary-border '.$aClass.'">
              <span class="flex items-start gap-2 min-w-0">
                <span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full '.$itemDotClass.'"></span>
                <span class="leading-5 break-words">'.htmlspecialchars((string) $label, \ENT_QUOTES).'</span>
              </span>';

                if ($active) {
                    $out .= '<span class="inline-flex items-center rounded-full bg-support-1 px-2 py-0.5 text-xs font-semibold text-gray-90">'
                        .htmlspecialchars(get_lang('Active'), \ENT_QUOTES).
                        '</span>';
                }

                $out .= '</a></li>';
            }

            $out .= '  </ul>';
            $out .= '</section>';
        }

        $out .= '</div></div>';

        if (!empty($activeInfo)) {
            $out .= '<div class="mt-4 flex flex-wrap items-center gap-2 text-sm text-gray-90">
        <span class="font-semibold">'.htmlspecialchars(get_lang('You are here'), \ENT_QUOTES).':</span>
        <span class="inline-flex items-center rounded-full bg-support-1 px-3 py-1 text-xs font-semibold text-gray-90">'
                .htmlspecialchars($activeInfo['section'], \ENT_QUOTES).' · '.htmlspecialchars($activeInfo['label'], \ENT_QUOTES).
                '</span>
    </div>';
        }

        $out .= '</nav>';
        $out .= '<div class="my-6 h-px w-full bg-gray-25"></div>';

        return $out;
    }

    /**
     * Local replacement for api_get_status_lang() (not available in this context).
     */
    private static function getDuplicateUserRoleLabel(int $status): string
    {
        // Common Chamilo status mapping. Keep it simple and safe.
        $labels = [
            1 => get_lang('Teacher'),
            3 => get_lang('SessionAdmin'),
            4 => get_lang('Drh'),
            5 => get_lang('Student'),
            6 => get_lang('Anonymous'),
            7 => get_lang('Invited'),
        ];

        return $labels[$status] ?? (string) $status;
    }

    /**
     * Update the active status of a user (enable/disable).
     *
     * Allowed values:
     * - 1: enabled
     * - 0: disabled
     *
     * This method intentionally does not allow setting soft-deleted status (-1).
     *
     * @throws InvalidArgumentException
     * @throws RuntimeException
     */
    public static function updateUserActiveStatus(int $userId, int $active): bool
    {
        if ($userId <= 0) {
            throw new InvalidArgumentException('Invalid user ID.');
        }

        if (!in_array($active, [0, 1], true)) {
            throw new InvalidArgumentException('Invalid active value.');
        }

        $userId = (int) $userId;
        $active = (int) $active;

        $em = Container::getEntityManager();
        $rows = $em->createQueryBuilder()
            ->select('u.id AS id', 'u.active AS active')
            ->from(User::class, 'u')
            ->where('u.id = :userId')
            ->setParameter('userId', $userId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;

        if (0 === count($rows)) {
            throw new RuntimeException("User #{$userId} not found.");
        }

        $row = $rows[0];
        $currentActive = (int) ($row['active'] ?? 0);

        if ($currentActive === (int) USER_SOFT_DELETED) {
            throw new RuntimeException("User #{$userId} is soft-deleted and cannot be updated.");
        }

        if ($currentActive === $active) {
            return true;
        }

        $em->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.confirmationToken', 'NULL')
            ->where('u.id = :userId')
            ->setParameter('userId', $userId)
            ->andWhere("u.confirmationToken LIKE 'emailconfirm%'")
            ->getQuery()
            ->execute()
        ;
        $em->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.active', ':active')
            ->where('u.id = :userId')
            ->setParameter('active', $active)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute()
        ;

        return true;
    }

    /**
     * Returns the user IDs that belong to the same duplicate group as $targetUserId.
     * The matching logic follows the report mode: name|email|extra.
     *
     * @return int[] User IDs (includes $targetUserId). Empty array if no group found.
     */
    public static function getDuplicateUserGroupUserIds(string $dupMode, int $targetUserId, int $extraFieldId = 0): array
    {
        $dupMode = in_array($dupMode, ['name', 'email', 'extra'], true) ? $dupMode : 'name';
        $targetUserId = (int) $targetUserId;
        $extraFieldId = (int) $extraFieldId;

        if ($targetUserId <= 0) {
            return [];
        }

        // Load target row (and make sure it belongs to current URL when multi-url).
        $target = self::getDuplicateUsersQueryBuilder()
            ->select('u.id', 'u.firstname', 'u.lastname', 'u.email')
            ->andWhere('u.id = :target_id')
            ->setParameter('target_id', $targetUserId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()[0] ?? null
        ;
        if (empty($target)) {
            return [];
        }

        $ids = [];
        $qb = self::getDuplicateUsersQueryBuilder()->select('u.id')->orderBy('u.id', 'ASC');

        if ('name' === $dupMode) {
            $fn = mb_strtolower(trim((string) ($target['firstname'] ?? '')), 'UTF-8');
            $ln = mb_strtolower(trim((string) ($target['lastname'] ?? '')), 'UTF-8');

            if ('' === $fn && '' === $ln) {
                return [];
            }

            // An empty name is compared with the literal '' (a bound '' is NULL on Oracle, and NULL equals nothing).
            foreach (['firstname' => $fn, 'lastname' => $ln] as $field => $value) {
                $expression = "LOWER(TRIM(COALESCE(u.$field, '')))";
                if ('' === $value) {
                    $qb->andWhere($expression." = ''");

                    continue;
                }
                $qb->andWhere($expression.' = :'.$field)->setParameter($field, $value);
            }
        } elseif ('email' === $dupMode) {
            $em = mb_strtolower(trim((string) ($target['email'] ?? '')), 'UTF-8');
            if ('' === $em) {
                return [];
            }

            $qb
                ->andWhere("TRIM(COALESCE(u.email, '')) <> ''")
                ->andWhere("LOWER(TRIM(COALESCE(u.email, ''))) = :email")
                ->setParameter('email', $em)
            ;
        } else {
            // extra
            if ($extraFieldId <= 0) {
                return [];
            }

            $rowVal = self::getDuplicateUsersQueryBuilder()
                ->select("TRIM(COALESCE(v.fieldValue, '')) AS field_value")
                ->innerJoin(ExtraFieldValues::class, 'v', 'WITH', 'v.itemId = u.id')
                ->andWhere('u.id = :target_id')
                ->andWhere('IDENTITY(v.field) = :field_id')
                ->setParameter('target_id', $targetUserId)
                ->setParameter('field_id', $extraFieldId)
                ->setMaxResults(1)
                ->getQuery()
                ->getArrayResult()[0] ?? null
            ;

            $val = mb_strtolower(trim((string) ($rowVal['field_value'] ?? '')), 'UTF-8');
            if ('' === $val) {
                return [];
            }

            $qb
                ->innerJoin(ExtraFieldValues::class, 'v', 'WITH', 'v.itemId = u.id AND IDENTITY(v.field) = :field_id')
                ->andWhere("TRIM(COALESCE(v.fieldValue, '')) <> ''")
                ->andWhere("LOWER(TRIM(COALESCE(v.fieldValue, ''))) = :field_value")
                ->setParameter('field_id', $extraFieldId)
                ->setParameter('field_value', $val)
            ;
        }

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $ids[] = (int) ($row['id'] ?? 0);
        }

        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        // Only consider it a "group" if there are at least 2 users.
        if (count($ids) < 2) {
            return [];
        }

        return $ids;
    }

    /**
     * Query on the non-deleted users (of the current access URL on a multi-URL platform), root alias "u".
     */
    private static function getDuplicateUsersQueryBuilder(): OrmQueryBuilder
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->from(User::class, 'u')
            ->where('u.active <> :soft_deleted')
            ->setParameter('soft_deleted', (int) USER_SOFT_DELETED)
        ;
        self::getAccessUrlReportScope()->applyToUserDql($qb, 'u');

        return $qb;
    }

    /**
     * Duplicate users by firstname+lastname.
     */
    private static function getDuplicatedUsersByName(array $additionalExtraFieldsInfo, string $csrfToken): array
    {
        $groups = self::getDuplicateUsersQueryBuilder()
            ->select('u.firstname AS firstname', 'u.lastname AS lastname')
            ->groupBy('u.firstname', 'u.lastname')
            ->having('COUNT(u.id) > 1')
            ->orderBy('u.lastname')
            ->addOrderBy('u.firstname')
            ->getQuery()
            ->getArrayResult()
        ;
        if (empty($groups)) {
            return [];
        }

        $out = [];
        $extraValueObj = new ExtraFieldValue('user');

        foreach ($groups as $dup) {
            $subQb = self::getDuplicateUsersQueryBuilder()
                ->select(
                    'u.id AS id',
                    'u.firstname AS firstname',
                    'u.lastname AS lastname',
                    'u.email AS email',
                    'u.createdAt AS created_at',
                    'u.status AS status',
                    'u.active AS active'
                )
                ->orderBy('u.createdAt', 'ASC')
                ->addOrderBy('u.id', 'ASC')
            ;
            foreach (['firstname', 'lastname'] as $field) {
                if (null === $dup[$field]) {
                    $subQb->andWhere('u.'.$field.' IS NULL');
                } else {
                    $subQb->andWhere('u.'.$field.' = :'.$field)->setParameter($field, (string) $dup[$field]);
                }
            }
            $users = $subQb->getQuery()->getArrayResult();
            if (count($users) < 2) {
                continue;
            }
            foreach ($users as &$user) {
                $user['created_at'] = $user['created_at'] instanceof DateTimeInterface
                    ? $user['created_at']->format('Y-m-d H:i:s')
                    : $user['created_at'];
            }
            unset($user);
            $keepId = (int) ($users[0]['id'] ?? 0);

            foreach ($users as $u) {
                $out[] = self::formatDuplicateUserRow($u, 'name', $keepId, $additionalExtraFieldsInfo, $extraValueObj, $csrfToken);
            }
        }

        return $out;
    }

    /**
     * Format a row for the duplicate users table.
     */
    private static function formatDuplicateUserRow(
        array $u,
        string $mode,
        int $keepId,
        array $additionalExtraFieldsInfo,
        ExtraFieldValue $extraValueObj,
        string $csrfToken
    ): array {
        $userId = (int) ($u['id'] ?? 0);
        $active = (int) ($u['active'] ?? 0);
        $status = (int) ($u['status'] ?? 0);

        $first = (string) ($u['firstname'] ?? '');
        $last = (string) ($u['lastname'] ?? '');
        $email = (string) ($u['email'] ?? '');
        $createdAt = (string) ($u['created_at'] ?? '');

        $createdAtLocal = $createdAt ? (string) api_get_local_time($createdAt) : '';
        $firstLogin = Tracking::get_first_connection_date($userId, DATE_TIME_FORMAT_LONG) ?: '';
        $lastLogin = Tracking::get_last_connection_date($userId, true, false, DATE_TIME_FORMAT_LONG) ?: '';

        $roleLabel = '';
        $map = api_get_status_langvars();
        if (is_array($map) && isset($map[$status])) {
            $roleLabel = (string) $map[$status];
        }

        $coursesCount = (int) Tracking::count_course_per_student($userId);
        $sessionsCount = (int) Tracking::countSessionsPerStudent($userId);

        $isKeep = ($userId === $keepId && $keepId > 0);
        $keepBadge = $isKeep
            ? '<span class="ch-dups-keep-badge" title="This is the keep account. Unify the other accounts into this one.">KEEP</span> '
            : '';

        $idHtml = $keepBadge.Display::url(
            (string) $userId,
            api_get_path(WEB_CODE_PATH).'admin/user_information.php?user_id='.$userId,
            [
                'class' => 'text-primary underline hover:text-primary',
                'target' => '_self',
                'rel' => 'noopener',
                'title' => 'Open user details',
            ]
        );

        $row = [];
        $row[] = $idHtml;

        if ('email' === $mode) {
            $row[] = $email;
        }

        if (api_is_western_name_order()) {
            $row[] = $first;
            $row[] = $last;
        } else {
            $row[] = $last;
            $row[] = $first;
        }

        if ('name' === $mode || 'extra' === $mode) {
            $row[] = $email;
        }

        $row[] = $createdAtLocal;
        $row[] = $firstLogin;
        $row[] = $lastLogin;
        $row[] = $roleLabel;
        $row[] = $coursesCount;
        $row[] = $sessionsCount;

        foreach ($additionalExtraFieldsInfo as $fieldInfo) {
            $fid = (int) ($fieldInfo['id'] ?? 0);
            if ($fid <= 0) {
                $row[] = '';

                continue;
            }
            $v = $extraValueObj->get_values_by_handler_and_field_id($userId, $fid, true);
            $row[] = (string) ($v['field_value'] ?? ($v['value'] ?? ''));
        }

        $row[] = (1 === $active) ? get_lang('Active') : get_lang('Inactive');
        $row[] = self::renderDuplicateUserActions($userId, $active, $keepId, $csrfToken);

        return $row;
    }

    /**
     * Render actions HTML for each row (Disable/Enable + Unify).
     */
    private static function renderDuplicateUserActions(int $userId, int $active, int $keepId, string $csrfToken): string
    {
        $base = api_get_self();
        $paramsBase = $_GET;
        $paramsBase['report'] = 'duplicated_users';

        $sec = $csrfToken ?: Security::get_token();

        $currentUserId = (int) api_get_user_id();
        $isSelf = ($userId === $currentUserId);
        $isKeep = ($userId === $keepId && $keepId > 0);

        $btn = static function (
            string $href,
            string $label,
            string $class,
            string $confirm = '',
            bool $disabled = false,
            string $title = ''
        ): string {
            $h = htmlspecialchars($href, \ENT_QUOTES, 'UTF-8');
            $l = htmlspecialchars($label, \ENT_QUOTES, 'UTF-8');

            $confirmAttr = '';
            if ('' !== $confirm) {
                $c = htmlspecialchars($confirm, \ENT_QUOTES, 'UTF-8');
                $confirmAttr = ' onclick="return confirm(\''.$c.'\');"';
            }

            $titleAttr = '' !== $title
                ? ' title="'.htmlspecialchars($title, \ENT_QUOTES, 'UTF-8').'"'
                : '';

            if ($disabled) {
                return '<a class="btn '.$class.' btn-disabled" href="#" aria-disabled="true"'.$titleAttr.'>'.$l.'</a>';
            }

            return '<a class="btn '.$class.'" href="'.$h.'"'.$confirmAttr.$titleAttr.'>'.$l.'</a>';
        };

        // Toggle active
        $toggleParams = $paramsBase;
        $toggleParams['dup_action'] = 'toggle_active';
        $toggleParams['user_id'] = $userId;
        $toggleParams['active'] = (1 === $active) ? 0 : 1;
        $toggleParams['sec_token'] = $sec;

        $toggleHref = $base.'?'.http_build_query($toggleParams);
        $toggleLabel = (1 === $active) ? get_lang('Disable') : get_lang('Enable');
        $toggleClass = (1 === $active) ? 'btn--danger' : 'btn--success';

        $toggleConfirm = (1 === $active)
            ? "Disable user #{$userId}?\\n\\nThis will prevent login but will not delete the account."
            : "Enable user #{$userId}?\\n\\nThis will allow login again.";

        $toggleTitle = $isSelf
            ? 'You cannot change your own status from this screen.'
            : 'Toggle login availability (does not delete the user).';

        $toggleHtml = $btn($toggleHref, $toggleLabel, $toggleClass, $toggleConfirm, $isSelf, $toggleTitle);

        // Unify
        $unifyHtml = '';
        if ($keepId > 0 && !$isKeep) {
            $unifyParams = $paramsBase;
            $unifyParams['dup_action'] = 'unify';
            $unifyParams['keep_id'] = $keepId;
            $unifyParams['merge_id'] = $userId;
            $unifyParams['sec_token'] = $sec;

            $unifyHref = $base.'?'.http_build_query($unifyParams);

            $confirm = "Unify accounts?\\n\\nKeep: #{$keepId}\\nMerge: #{$userId}\\n\\nThis will move subscriptions and related data into the keep account.\\nThe merged account will be set to soft-deleted (active=-1) and will disappear from this report.\\n\\nYou can permanently delete the merged account later from the Users list.";

            $unifyHtml = $btn($unifyHref, get_lang('Unify'), 'btn--plain', $confirm, false, 'Merge this account into the keep account.');
        } else {
            $title = ($keepId > 0 && $isKeep)
                ? 'This is the keep account. Use Unify on the other rows in the same group.'
                : 'Unify is not available for this row.';
            // Make it explicit: show "Keep" instead of a confusing disabled Unify.
            $unifyHtml = $btn('#', 'Keep', 'btn--plain', '', true, $title);
        }

        return '<div class="ch-dups-actions">'.$toggleHtml.$unifyHtml.'</div>';
    }

    /**
     * Keeps the finished sessions of a track_e_login query (alias l): with no minimum length, those that have a
     * logout different from the login; otherwise those strictly longer than $seconds.
     */
    private static function applyFinishedSessionCondition(QueryBuilder $qb, int $seconds): void
    {
        if (0 === $seconds) {
            $qb->andWhere('l.logout_date <> l.login_date');

            return;
        }

        $duration = ReportSqlDialect::fromConnection($qb->getConnection())->secondsBetween('l.login_date', 'l.logout_date');
        $qb
            ->andWhere($duration.' > :minimumSeconds')
            ->setParameter('minimumSeconds', $seconds)
        ;
    }

    /**
     * Multi-URL restriction applied to the report queries (does nothing on a single-URL platform).
     */
    private static function getAccessUrlReportScope(): AccessUrlReportScope
    {
        return new AccessUrlReportScope(Container::getAccessUrlUtil());
    }

    /**
     * Read a row value by trying multiple aliases.
     *
     * @param array<string, mixed> $row
     * @param string[]             $aliases
     */
    public function duplicateReportRowValue(array $row, array $aliases, mixed $default = ''): mixed
    {
        foreach ($aliases as $alias) {
            if (array_key_exists($alias, $row)) {
                return $row[$alias];
            }
        }

        return $default;
    }

    /**
     * How many of the given items have the value in the extra field (one count per stored value row, as the
     * statistics pie charts have always counted).
     *
     * @param int[]      $itemIds
     * @param string|int $value   a string is compared as such, an int as a number (the "value = 1" of a flag)
     */
    public static function countExtraFieldValues(int $fieldId, array $itemIds, int|string $value): int
    {
        if ([] === $itemIds) {
            return 0;
        }

        return (int) Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(v.id)')
            ->from(ExtraFieldValues::class, 'v')
            ->where('v.fieldValue = :value')
            ->andWhere('v.itemId IN (:itemIds)')
            ->andWhere('IDENTITY(v.field) = :fieldId')
            ->setParameter('value', $value)
            ->setParameter('itemIds', array_map('intval', $itemIds))
            ->setParameter('fieldId', $fieldId)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * The values stored in the extra field for the given items.
     *
     * @param int[] $itemIds
     *
     * @return array<int, string|null>
     */
    public static function getExtraFieldValues(int $fieldId, array $itemIds): array
    {
        if ([] === $itemIds) {
            return [];
        }

        return Container::getEntityManager()->createQueryBuilder()
            ->select('v.fieldValue')
            ->from(ExtraFieldValues::class, 'v')
            ->where('v.itemId IN (:itemIds)')
            ->andWhere('IDENTITY(v.field) = :fieldId')
            ->orderBy('v.id')
            ->setParameter('itemIds', array_map('intval', $itemIds))
            ->setParameter('fieldId', $fieldId)
            ->getQuery()
            ->getSingleColumnResult()
        ;
    }

    /**
     * The sessions whose display start or end date falls between two days (both included, as dates at midnight),
     * optionally of one status and of one access URL, ordered by id.
     *
     * @param int|null $accessUrlId null: no access URL restriction
     *
     * @return array<int, array{id: int, category_id: int|null, status: int}>
     */
    public static function getSessionsByDisplayDates(
        string $startDate,
        string $endDate,
        int $statusId = 0,
        ?int $accessUrlId = null
    ): array {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('s.id AS id', 'IDENTITY(s.category) AS category_id', 's.status AS status')
            ->from(SessionEntity::class, 's')
            ->where('(s.displayStartDate BETWEEN :start AND :end OR s.displayEndDate BETWEEN :start AND :end)')
            ->setParameter('start', $startDate)
            ->setParameter('end', $endDate)
            ->orderBy('s.id')
        ;
        if ($statusId > 0) {
            $qb->andWhere('s.status = :status')->setParameter('status', $statusId);
        }
        if (null !== $accessUrlId) {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM '.AccessUrlRelSession::class.' rel WHERE rel.session = s AND IDENTITY(rel.url) = :urlId)'
            )->setParameter('urlId', $accessUrlId);
        }

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'category_id' => null === $row['category_id'] ? null : (int) $row['category_id'],
                'status' => (int) $row['status'],
            ],
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * How many distinct students were registered in the session between the two UTC dates (inclusive), counting
     * only the users that belong to the access URL.
     */
    public static function countSessionStudentsRegisteredBetween(
        int $sessionId,
        int $accessUrlId,
        string $start,
        string $end
    ): int {
        return (int) Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(DISTINCT IDENTITY(su.user))')
            ->from(SessionRelUser::class, 'su')
            ->innerJoin(AccessUrlRelUser::class, 'au', 'WITH', 'au.user = su.user')
            ->where('IDENTITY(au.url) = :urlId')
            ->andWhere('su.relationType = :relationType')
            ->andWhere('su.registeredAt >= :start')
            ->andWhere('su.registeredAt <= :end')
            ->andWhere('IDENTITY(su.session) = :sessionId')
            ->setParameter('urlId', $accessUrlId)
            ->setParameter('relationType', SessionEntity::STUDENT)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->setParameter('sessionId', $sessionId)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }
}
