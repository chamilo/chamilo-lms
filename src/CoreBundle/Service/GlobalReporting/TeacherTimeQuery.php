<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\ApiResource\GlobalReporting\TeacherTimeReport;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Repository\CStudentPublicationRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

use const PHP_SESSION_ACTIVE;

final readonly class TeacherTimeQuery
{
    public function __construct(
        private GlobalReportingContextResolver $resolver,
        private Connection $db,
        private EntityManagerInterface $em,
        private AccessUrlHelper $urls,
        private SessionTimeLimit $limit,
        private SettingsManager $settings,
        private TranslatorInterface $translator,
        private CStudentPublicationRepository $works,
    ) {}

    public function report(bool $bySession, array $query): TeacherTimeReport
    {
        $ctx = $this->resolver->resolve();
        if (!$ctx->currentUser->isActive() || $ctx->accessUrlId <= 0) {
            throw new AccessDeniedHttpException();
        }
        if (!self::allowed($bySession, $ctx->isAdministrator, $ctx->isSessionAdministrator, $ctx->currentUser->isTeacher())) {
            throw new AccessDeniedHttpException();
        }

        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        $result = new TeacherTimeReport();
        $result->options['session'] = $this->sessions($ctx);
        $sid = self::selection($query, 'session', $result->options['session']);
        $result->filters = ['session' => $sid];
        if ($bySession) {
            $result->id = 'session_teacher_time';
            $result->title = $this->translator->trans('Teachers time report by session');
            if ($sid) {
                $result->subtitle = $result->options['session'][$sid];
                $this->sessionRows($ctx, $result, (int) $sid);
            }
        } else {
            $this->general($ctx, $result, $query);
        }

        foreach ($result->options as $key => $list) {
            $result->options[$key] = [];
            foreach ($list as $value => $label) {
                $result->options[$key][] = ['value' => (string) $value, 'label' => (string) $label];
            }
        }

        return $result;
    }

    public static function allowed(bool $bySession, bool $admin, bool $sessionAdmin, bool $teacher): bool
    {
        return $admin || ($bySession && ($sessionAdmin || $teacher));
    }

    private static function selection(array $query, string $name, array $allowed): string
    {
        $value = $query[$name] ?? '';
        if (!\is_string($value)) {
            throw new BadRequestHttpException();
        }
        if ('' === $value || '0' === $value) {
            return '';
        }
        if (!isset($allowed[$value])) {
            throw new AccessDeniedHttpException();
        }

        return $value;
    }

    public static function bounds(string $from, string $until, string $today): array
    {
        foreach ([$from, $until] as $day) {
            if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $day, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw new BadRequestHttpException('Invalid date.');
            }
        }
        if ($until < $from || $until > $today) {
            throw new BadRequestHttpException('Invalid date range.');
        }

        return ['start' => $from, 'end' => (new DateTimeImmutable($until, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d')];
    }

    private function sessions(GlobalReportingContext $ctx): array
    {
        $sql = 'SELECT s.id, s.title FROM session s
                INNER JOIN access_url_rel_session a ON a.session_id = s.id WHERE a.access_url_id = :portal';
        $params = ['portal' => $ctx->accessUrlId];
        if (!$ctx->isAdministrator) {
            $sql .= ' AND (EXISTS (SELECT 1 FROM session_rel_user r WHERE r.session_id = s.id
                        AND r.user_id = :viewer AND r.relation_type = :general)
                      OR EXISTS (SELECT 1 FROM session_rel_course_rel_user cr
                        INNER JOIN access_url_rel_course ac ON ac.c_id = cr.c_id AND ac.access_url_id = :portal
                        WHERE cr.session_id = s.id AND cr.user_id = :viewer AND cr.status = :coach))';
            $params += ['viewer' => $ctx->currentUserId(), 'general' => Session::GENERAL_COACH, 'coach' => Session::COURSE_COACH];
        }

        return $this->db->fetchAllKeyValue($sql.' ORDER BY s.title, s.id', $params);
    }

    private function general(GlobalReportingContext $ctx, TeacherTimeReport $out, array $query): void
    {
        $tr = $this->translator->trans(...);
        $today = DateTimeHelper::nowLocalDateTime();
        $from = $query['from'] ?? '';
        $until = $query['until'] ?? '';
        if (!\is_string($from) || !\is_string($until)) {
            throw new BadRequestHttpException();
        }
        $from = '' === $from ? $today->format('Y-m-01') : $from;
        $until = '' === $until ? $today->format('Y-m-d') : $until;
        $dates = self::bounds($from, $until, $today->format('Y-m-d'));
        $portal = ['portal' => $ctx->accessUrlId];
        $out->options['course'] = $this->db->fetchAllKeyValue(
            'SELECT c.code, COALESCE(c.title, c.code) FROM course c JOIN access_url_rel_course a ON a.c_id = c.id
             WHERE a.access_url_id = :portal AND c.deleted_at IS NULL ORDER BY c.title, c.code',
            $portal
        );
        $people = $this->db->fetchAllAssociative(
            'SELECT u.id, u.firstname, u.lastname, u.username FROM '.$this->db->quoteIdentifier('user').' u
             JOIN access_url_rel_user a ON a.user_id = u.id
             WHERE a.access_url_id = :portal AND u.status = 1 ORDER BY u.firstname, u.lastname, u.id',
            $portal
        );
        $out->options['teacher'] = [];
        foreach ($people as $person) {
            $out->options['teacher'][$person['id']] = self::name($person);
        }
        $course = self::selection($query, 'course', $out->options['course']);
        $teacher = self::selection($query, 'teacher', $out->options['teacher']);
        $session = $out->filters['session'];
        $out->filters += compact('course', 'teacher', 'from', 'until');
        $out->subtitle = \sprintf($tr('Time spent between %s and %s'), $from, $until);
        $out->headers = [$tr('Tutor'), $tr('Total time')];
        $filters = array_filter(compact('course', 'session', 'teacher'));
        if (!$filters) {
            $out->title = $tr('Time report including all courses and sessions, by teacher');
            $logins = $this->logins($ctx, array_column($people, 'id'), $dates);
            foreach ($people as $person) {
                $out->rows[] = [self::name($person), self::duration((int) ($logins[$person['id']]['seconds'] ?? 0))];
            }

            return;
        }

        array_unshift($out->headers, $tr('Session'), $tr('Course'));
        $titles = ['course' => 'Time report for course %s', 'session' => 'Time report for session %s', 'teacher' => 'Time report for teacher %s'];
        $headings = [];
        $assignments = [];
        foreach ($filters as $key => $value) {
            $headings[] = \sprintf($tr($titles[$key]), $out->options[$key][$value]);
            foreach ($this->assignments($ctx, $key, $value) as $row) {
                $assignments[$row['uid'].':'.$row['cid'].':'.$row['sid']] = $row;
            }
        }
        $out->title = implode(' / ', $headings);
        $times = $this->courseTimes($assignments, $dates);
        foreach ($assignments as $key => $row) {
            $out->rows[] = [$row['session_title'], $row['course_title'], self::name($row), self::duration($times[$key] ?? 0, $tr('h'))];
        }
        usort($out->rows, static fn (array $a, array $b): int => strnatcmp($a[2], $b[2]) ?: strnatcmp($a[1], $b[1]) ?: strnatcmp($a[0], $b[0]));
    }

    private static function name(array $row): string
    {
        return trim($row['firstname'].' '.$row['lastname']).' ('.$row['username'].')';
    }

    public static function duration(int $seconds, ?string $hour = null): string
    {
        $seconds = max(0, $seconds);

        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return null === $hour
            ? \sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds % 60)
            : \sprintf('%02d%s%02d\'%02d"', $hours, $hour, $minutes, $seconds % 60);
    }

    private function assignments(GlobalReportingContext $ctx, string $key, string $value): array
    {
        $users = $this->db->quoteIdentifier('user');
        $select = 'SELECT DISTINCT u.id AS uid, u.firstname, u.lastname, u.username, c.id AS cid, c.title AS course_title, ';
        $scope = ' JOIN access_url_rel_course ac ON ac.c_id = c.id AND ac.access_url_id = :portal
                   JOIN access_url_rel_user au ON au.user_id = u.id AND au.access_url_id = :portal
                   WHERE c.deleted_at IS NULL';
        $params = ['portal' => $ctx->accessUrlId, 'value' => 'course' === $key ? $value : (int) $value];
        $rows = [];
        if ('session' !== $key) {
            $base = $select."0 AS sid, '' AS session_title FROM course c JOIN ".$users.' u ON ';
            $baseParams = $params;
            if ('teacher' === $key) {
                $base .= 'u.id = :value'.$scope.' AND (EXISTS (SELECT 1 FROM course_rel_user r WHERE r.c_id = c.id AND r.user_id = u.id)
                    OR (c.sticky = 1 AND EXISTS (SELECT 1 FROM course_rel_user r WHERE r.c_id = c.id)))';
                if ($this->enabled('course.my_courses_show_courses_in_user_language_only')) {
                    $locale = $ctx->currentUser->getLocale();
                    if ('' !== $locale) {
                        $repo = $this->em->getRepository(Language::class);
                        $language = $repo->findOneBy(['isocode' => $locale]) ?? $repo->findOneBy(['englishName' => $locale]);
                        $base .= ' AND c.language_id = :language';
                        $baseParams['language'] = $language?->getId() ?? 0;
                    }
                }
            } else {
                $base .= 'EXISTS (SELECT 1 FROM course_rel_user r WHERE r.c_id = c.id AND r.user_id = u.id AND r.status = :teacher)'
                    .$scope.' AND c.code = :value';
                $baseParams['teacher'] = CourseRelUser::TEACHER;
            }
            $rows = $this->db->fetchAllAssociative($base, $baseParams);
        }

        $column = match ($key) {
            'course' => 'c.code',
            'teacher' => 'u.id',
            'session' => 's.id',
        };
        $coaches = $this->db->fetchAllAssociative(
            $select.'s.id AS sid, s.title AS session_title FROM session_rel_course_rel_user r
             JOIN session s ON s.id = r.session_id JOIN course c ON c.id = r.c_id
             JOIN session_rel_course sc ON sc.c_id = c.id AND sc.session_id = s.id
             JOIN access_url_rel_session a ON a.session_id = s.id AND a.access_url_id = :portal
             JOIN '.$users.' u ON u.id = r.user_id'.$scope.' AND r.status = :coach AND '.$column.' = :value',
            $params + ['coach' => Session::COURSE_COACH]
        );

        return array_merge($rows, $coaches);
    }

    private function enabled(string $key): bool
    {
        return \in_array($this->settings->getSetting($key, true), [true, 'true', 1, '1'], true);
    }

    private function logins(GlobalReportingContext $ctx, array $ids, array $dates = []): array
    {
        if (!$ids) {
            return [];
        }
        $sql = 'SELECT l.login_user_id, MIN(l.login_date) AS first_login, MAX(l.login_date) AS last_login,
                SUM('.$this->limit->sql('l.login_date', 'l.logout_date').') AS seconds
                FROM track_e_login l WHERE l.login_user_id IN (:ids)';
        $params = ['ids' => $ids] + $dates;
        if ($this->urls->isMultiple()) {
            $sql .= ' AND (l.access_url_id = :portal OR l.access_url_id IS NULL)';
            $params['portal'] = $ctx->accessUrlId;
        }
        if ($dates) {
            $sql .= ' AND l.login_date >= :start AND l.logout_date <= :end';
        }

        return $this->db->fetchAllAssociativeIndexed($sql.' GROUP BY l.login_user_id', $params, ['ids' => ArrayParameterType::INTEGER]);
    }

    private function courseTimes(array $rows, array $dates = [], bool $events = false): array
    {
        if (!$rows) {
            return [];
        }
        $params = $dates;
        $types = [];
        foreach (['uid', 'cid', 'sid'] as $key) {
            $params[$key] = array_values(array_unique(array_column($rows, $key)));
            $types[$key] = ArrayParameterType::INTEGER;
        }
        $select = 'SELECT user_id, c_id, session_id, ';
        $where = ' WHERE user_id IN (:uid) AND c_id IN (:cid) AND session_id IN (:sid)';
        $group = ' GROUP BY user_id, c_id, session_id';
        if ($events) {
            $sql = $select.'MIN(date_reg) AS first_event, MAX(date_reg) AS last_event FROM track_e_access_complete'
                .$where.' AND login_as = 0 AND current_id <> 0'.$group.', current_id';
        } else {
            $sql = $select.'SUM('.$this->limit->sql('login_course_date', 'logout_course_date').') AS seconds FROM track_e_course_access'
                .$where.($dates ? ' AND login_course_date >= :start AND logout_course_date <= :end' : ' AND logout_course_date > login_course_date').$group;
        }

        $times = [];
        foreach ($this->db->iterateAssociative($sql, $params, $types) as $row) {
            $key = $row['user_id'].':'.$row['c_id'].':'.$row['session_id'];
            $seconds = $events
                ? max(0, strtotime($row['last_event'].' UTC') - strtotime($row['first_event'].' UTC'))
                : (int) $row['seconds'];
            $times[$key] = ($times[$key] ?? 0) + $seconds;
        }

        return $times;
    }

    private function sessionRows(GlobalReportingContext $ctx, TeacherTimeReport $out, int $sid): void
    {
        $tr = $this->translator->trans(...);
        $session = $this->em->find(Session::class, $sid);
        if (!$session instanceof Session) {
            throw new AccessDeniedHttpException();
        }
        $courses = $this->db->fetchAllAssociativeIndexed(
            'SELECT c.id, c.code, sc.nbr_users FROM session_rel_course sc
             JOIN course c ON c.id = sc.c_id JOIN access_url_rel_course a ON a.c_id = c.id
             WHERE sc.session_id = :sid AND a.access_url_id = :portal AND c.deleted_at IS NULL ORDER BY sc.position, c.id',
            ['sid' => $sid, 'portal' => $ctx->accessUrlId]
        );
        $out->headers = array_map($tr, ['Code', 'Tutor name', 'Time spent in portal', 'First login in platform', 'Latest login in platform']);
        foreach ($courses as $course) {
            foreach (['Number of students', 'Number of works', 'Last work', 'Total time'] as $label) {
                $out->headers[] = $course['code'].' · '.$tr($label);
            }
        }
        $rows = $this->assignments($ctx, 'session', (string) $sid);
        if (!$rows) {
            return;
        }
        $coaches = [];
        foreach ($rows as $row) {
            $coaches[$row['uid']][$row['cid']] = true;
        }
        $logins = $this->logins($ctx, array_keys($coaches));
        $events = $this->enabled('lp.lp_minimum_time') && 1 === (int) $this->db->fetchOne(
            'SELECT v.field_value FROM extra_field_values v JOIN extra_field f ON f.id = v.field_id
             WHERE f.item_type = :type AND f.variable = :variable AND v.item_id = :sid ORDER BY v.id LIMIT 1',
            ['type' => ExtraField::SESSION_FIELD_TYPE, 'variable' => 'new_tracking_system', 'sid' => $sid]
        );
        $times = $this->courseTimes($rows, [], $events);
        foreach ($coaches as $uid => $assigned) {
            $user = $this->em->find(User::class, $uid);
            if (!$user instanceof User) {
                continue;
            }
            $login = $logins[$uid] ?? [];
            $line = [$user->getOfficialCode() ?? '', $user->getFullName(), self::duration((int) ($login['seconds'] ?? 0))];
            foreach (['first_login', 'last_login'] as $key) {
                $line[] = empty($login[$key]) ? '' : DateTimeHelper::localTime($login[$key]);
            }
            foreach ($courses as $cid => $course) {
                if (!isset($assigned[$cid])) {
                    array_push($line, '', '', '', '');

                    continue;
                }
                $works = $this->works->findWorksByTeacher($user, $this->em->getReference(Course::class, $cid), $session);
                $line[] = (int) $course['nbr_users'];
                $line[] = \count($works);
                $last = $works ? end($works)->getSentDate() : null;
                $line[] = $last ? DateTimeHelper::localTime($last->getTimestamp()) : '';
                $line[] = self::duration($times[$uid.':'.$cid.':'.$sid] ?? 0);
            }
            $out->rows[] = $line;
        }
        usort($out->rows, static fn (array $a, array $b): int => strnatcmp($a[1], $b[1]));
    }
}
