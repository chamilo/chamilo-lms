<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Attendance;
use Category;
use Chamilo\CoreBundle\Controller\LegalAgreementController;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\PluginHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\TrackingStatsHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Repository\SkillRepository;
use Chamilo\CoreBundle\Security\Authorization\LoginAsAuthorizationChecker;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSubmissionUrl;
use Chamilo\CoreBundle\Service\Reporting\LearningPathExerciseResults;
use Chamilo\CoreBundle\Service\Reporting\ReportIpVisibility;
use Chamilo\CoreBundle\Service\Reporting\ReportSqlDialect;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use ChamiloSession;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Types\Types;
use ExerciseLib;
use ExtraField as LegacyExtraField;
use LearningCalendarPlugin;
use SessionManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use TestCategory;
use Throwable;
use UserGroupModel;
use UserManager;

use const ENT_HTML5;
use const ENT_QUOTES;
use const PATHINFO_FILENAME;
use const PHP_QUERY_RFC3986;
use const SORT_NUMERIC;

final readonly class GlobalReportingSectionQueryService
{
    private const int ACCESS_DETAILS_MAXIMUM_CHART_DAYS = 93;
    private const int ACCESS_DETAILS_MAXIMUM_DAYS = 7320;
    private const int USER_STATUS_TEACHER = 1;
    private const int USER_STATUS_HUMAN_RESOURCES = 4;
    private const int USER_STATUS_STUDENT = 5;
    private const int USER_STATUS_STUDENT_BOSS = 17;
    private const int SKILL_ROOT_ID = 1;
    private const string SKILL_DEFAULT_BADGE = '/img/icons/32/badges-default.png';

    private const int SESSION_RELATION_TYPE_HUMAN_RESOURCES = 1;
    private const int COURSE_RELATION_TYPE_HUMAN_RESOURCES = 1;
    private const int SESSION_STATUS_COURSE_COACH = 2;
    private const int SESSION_RELATION_TYPE_GENERAL_COACH = 3;
    private const int SESSION_RELATION_TYPE_ADMINISTRATOR = 4;

    /**
     * @var string[]
     */
    private const array ADMIN_SECTIONS = [
        'admin-index',
        'admin-coaches',
        'admin-users',
        'administrators',
        'admin-sessions',
        'admin-courses',
        'expired-certificates',
        'learning-results',
        'session-results',
        'access-overview',
        'exercise-categories',
        'surveys',
        'student-bosses',
        'tutor-planning',
        'question-stats',
        'question-stats-detail',
        'organization',
        'learning-path-authors',
        'learning-path-item-authors',
    ];

    /**
     * @var string[]
     */
    private const array ALLOWED_SECTIONS = [
        'my-progress',
        'learners',
        'learner-detail',
        'learner-access-details',
        'teachers',
        'users',
        'courses',
        'sessions',
        'admin-index',
        'admin-users',
        'administrators',
        'admin-courses',
        'admin-sessions',
        'admin-coaches',
        'access-overview',
        'exams',
        'current-courses',
        'certificates',
        'expired-certificates',
        'company',
        'company-summary',
        'learning-results',
        'session-results',
        'exercise-categories',
        'surveys',
        'student-bosses',
        'tutor-planning',
        'question-stats',
        'question-stats-detail',
        'organization',
        'learning-path-authors',
        'learning-path-item-authors',
        'works-in-session',
    ];

    public function __construct(
        private Connection $connection,
        private GlobalReportingQueryService $dashboardQueryService,
        private CourseRepository $courseRepository,
        private IllustrationRepository $illustrationRepository,
        private UserRepository $userRepository,
        private LoginAsAuthorizationChecker $loginAsAuthorizationChecker,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private SkillRepository $skillRepository,
        private AssetRepository $assetRepository,
        private ReportIpVisibility $reportIpVisibility,
        private SessionRepository $sessionRepository,
        private SessionTimeLimit $sessionTimeLimit,
        private NameConventionHelper $nameConventionHelper,
        private SessionAccessHelper $sessionAccessHelper,
        private TrackingStatsHelper $trackingStatsHelper,
        private LearningPathExerciseResults $learningPathExerciseResults,
        private LearnerActivityReport $learnerActivityReport,
        private SessionLearnerReport $sessionLearnerReport,
        private LearnerMessageTracking $learnerMessageTracking,
        private LearnerLearningPathReport $learnerLearningPathReport,
        private LearnerWorkTime $learnerWorkTime,
        private PluginHelper $pluginHelper,
    ) {}

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    public function getSection(
        GlobalReportingContext $context,
        string $section,
        array $filters,
        bool $forExport = false,
    ): array {
        if (!\in_array($section, self::ALLOWED_SECTIONS, true)) {
            throw new BadRequestHttpException('Unsupported global reporting section.');
        }

        if ('learners' === $section && empty($filters['itemsPerPage'])) {
            $filters['itemsPerPage'] = $this->getSettingValue($context, 'my_space_users_items_per_page');
        }

        $filters = $this->normalizeFilters($filters, $forExport);
        $this->assertSectionAccess($context, $section);

        $result = match ($section) {
            'my-progress' => $this->getMyProgress($context, $context->currentUserId(), $filters),
            'learner-detail' => $this->getLearnerDetail(
                $context,
                max(0, (int) ($filters['userId'] ?? 0)),
                $filters,
                false,
            ),
            'learner-access-details' => $this->getLearnerAccessDetails($context, $filters, $forExport),
            'learners' => $this->getUsers($context, $filters, self::USER_STATUS_STUDENT, 'Learners', true, forExport: $forExport),
            'teachers' => $this->getUsers($context, $filters, self::USER_STATUS_TEACHER, 'Teachers', true),
            'student-bosses' => $this->getStudentBossesReport($context, $filters),
            'users' => $this->getUsers(
                $context,
                $filters,
                $filters['status'] > 0 ? (int) $filters['status'] : null,
                $this->followedUsersTitle($filters['status'] > 0 ? (int) $filters['status'] : null),
                true,
                true,
            ),
            'courses' => $this->getTrackedCourses($context, $filters),
            'sessions' => $this->getSessions($context, $filters, false),
            'admin-index' => $this->getAdminIndex($context, $filters),
            'admin-users' => $this->getAdminUsers($context, $filters),
            'administrators' => $this->getAdministrators($filters, $forExport),
            'admin-courses' => $this->getAdminCourseOverview($context, $filters),
            'admin-sessions' => $this->getSessions($context, $filters, true),
            'admin-coaches' => $this->getCoaches($context, $filters),
            'access-overview' => $this->getAccessOverview($context, $filters),
            'exams' => $this->getExams($context, $filters),
            'current-courses' => $this->getCurrentCourses($context, $filters),
            'certificates' => $this->getCertificates($context, $filters),
            'expired-certificates' => $this->getCertificates($context, $filters, true),
            'company' => $this->getCompanyReport($context, $filters),
            'company-summary' => $this->getCompanySummary($context, $filters),
            'learning-results' => $this->getLearningResults($context, $filters, false),
            'session-results' => $this->getLearningResults($context, $filters, true),
            'exercise-categories' => $this->getExerciseCategories($context, $filters, $forExport),
            'surveys' => $this->getSurveyReport($context, $filters),
            'tutor-planning' => $this->getTutorPlanning($context, $filters),
            'question-stats' => $this->getQuestionStats($context, $filters, false),
            'question-stats-detail' => $this->getQuestionStats($context, $filters, true),
            'organization' => $this->getOrganizationReport($context, $filters),
            'learning-path-authors' => $this->getLearningPathAuthors($context, $filters, false),
            'learning-path-item-authors' => $this->getLearningPathAuthors($context, $filters, true),
            'works-in-session' => $this->getWorksInSession($context, $filters),
        };

        if (\in_array($section, self::ADMIN_SECTIONS, true)) {
            $meta = \is_array($result['meta'] ?? null) ? $result['meta'] : [];
            $meta['adminReports'] = $this->getAvailableAdminReports();
            $meta['activeAdminSection'] = $section;
            $result['meta'] = $meta;
        }

        return $result;
    }

    /**
     * The tests, learning paths and skills of the current user in a course, without what is hidden for him.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getOwnCourseDetail(GlobalReportingContext $context, int $courseId, int $sessionId): array
    {
        return $this->courseDetailSections($context->currentUserId(), $courseId, $sessionId, true);
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getAdminIndex(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);

        return $this->result(
            $filters,
            'Admin view',
            0,
            [],
            [],
            [],
            [],
            [
                'supportsKeyword' => false,
                'supportsReset' => false,
                'canExportCsv' => false,
                'canExportXlsx' => false,
            ],
        );
    }

    /**
     * @return array<int, array{section: string, label: string, icon: string, badge?: string}>
     */
    private function getAvailableAdminReports(): array
    {
        $reports = [
            ['section' => 'admin-coaches', 'label' => 'Trainers Overview', 'icon' => 'human-male-board'],
            ['section' => 'admin-users', 'label' => 'User overview', 'icon' => 'account'],
            ['section' => 'admin-sessions', 'label' => 'Sessions overview', 'icon' => 'sessions'],
            ['section' => 'admin-courses', 'label' => 'Courses overview', 'icon' => 'courses'],
            ['section' => 'expired-certificates', 'label' => 'Expired certificates', 'icon' => 'gradebook'],
            [
                'section' => 'learning-results',
                'label' => 'Learning paths exercises results list',
                'icon' => 'learning-paths',
            ],
            [
                'section' => 'session-results',
                'label' => 'Results of learning paths exercises by session',
                'icon' => 'graph',
            ],
            [
                'section' => 'access-overview',
                'label' => 'Accesses by user overview',
                'icon' => 'tracking',
                'badge' => 'Beta',
            ],
            [
                'section' => 'exercise-categories',
                'label' => 'Exercise report by category for all sessions',
                'icon' => 'order-bool-ascending-variant',
            ],
            ['section' => 'surveys', 'label' => 'Surveys report', 'icon' => 'list'],
            ['section' => 'student-bosses', 'label' => "Student's superior follow up", 'icon' => 'account'],
            ['section' => 'tutor-planning', 'label' => 'General tutor planning', 'icon' => 'agenda-plan'],
            ['section' => 'question-stats', 'label' => 'Question stats', 'icon' => 'help'],
            [
                'section' => 'question-stats-detail',
                'label' => 'Detailed questions stats',
                'icon' => 'format-list-bulleted',
            ],
        ];

        if ($this->extraFieldExists('company')) {
            $reports[] = ['section' => 'organization', 'label' => 'User by organization', 'icon' => 'courses'];
        }
        if ($this->extraFieldExists('authors')) {
            $reports[] = [
                'section' => 'learning-path-authors',
                'label' => 'Learning path by author',
                'icon' => 'learning-paths',
            ];
        }
        if ($this->extraFieldExists('authorlpitem')) {
            $reports[] = [
                'section' => 'learning-path-item-authors',
                'label' => 'LP item by author',
                'icon' => 'file-text',
            ];
        }

        return $reports;
    }

    private function extraFieldExists(string $variable): bool
    {
        if (!$this->hasTables(['extra_field']) || !$this->hasColumns('extra_field', ['variable'])) {
            return false;
        }

        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM extra_field WHERE variable = :variable',
            ['variable' => $variable],
            ['variable' => Types::STRING],
        ) > 0;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getAdminCourseOverview(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $courseIds = $this->allAccessUrlCourseIds($context);
        $meta = [
            'renderMode' => 'course-cards',
            'supportsKeyword' => false,
            'supportsReset' => false,
            'canExportCsv' => true,
            'canExportXlsx' => false,
        ];

        if ([] === $courseIds) {
            return $this->result($filters, 'Courses overview', 0, [], [], [], [], $meta);
        }

        $where = ['course.id IN (:courseIds)'];
        $parameters = ['courseIds' => $courseIds];
        $types = ['courseIds' => ArrayParameterType::INTEGER];
        $keyword = trim((string) $filters['keyword']);
        if ('' !== $keyword) {
            $where[] = '(course.title LIKE :keyword OR course.code LIKE :keyword OR course.visual_code LIKE :keyword)';
            $parameters['keyword'] = '%'.$keyword.'%';
            $types['keyword'] = Types::STRING;
        }

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM course WHERE '.implode(' AND ', $where),
            $parameters,
            $types,
        );
        $rows = $this->connection->fetchAllAssociative(
            'SELECT course.id, course.code, course.visual_code AS visualCode, course.title
               FROM course
              WHERE '.implode(' AND ', $where).'
           ORDER BY course.title ASC, course.id ASC
              LIMIT :limit OFFSET :offset',
            [
                ...$parameters,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                ...$types,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );
        $pageCourseIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $learnerMetrics = $this->getTrackedCourseLearnerMetrics($pageCourseIds, 0);
        $timeMetrics = $this->getAdminCourseTimeMetrics($pageCourseIds);
        $progressMetrics = $this->getAdminCourseProgressMetrics($pageCourseIds);
        $scoreMetrics = $this->getTrackedCourseLearningPathScore($pageCourseIds, 0, $learnerMetrics);
        $testMetrics = $this->getAdminCourseTestMetrics($pageCourseIds);
        $messageMetrics = $this->getTrackedCourseResourceCounts('c_forum_post', $pageCourseIds, 0);
        $assignmentMetrics = $this->getTrackedCourseResourceCounts(
            'c_assignment',
            $pageCourseIds,
            0,
        );

        foreach ($rows as &$row) {
            $courseId = (int) $row['id'];
            $course = $this->courseRepository->find($courseId);
            $tests = $testMetrics[$courseId] ?? [
                'scoreObtained' => 0.0,
                'scorePossible' => 0.0,
                'questionsAnswered' => 0,
            ];
            $scorePossible = (float) $tests['scorePossible'];
            $scoreObtained = (float) $tests['scoreObtained'];

            $row['id'] = $courseId;
            $row['illustrationUrl'] = null === $course
                ? ''
                : (string) $this->illustrationRepository->getIllustrationUrl(
                    $course,
                    'course_picture_medium',
                );
            $row['learners'] = (int) ($learnerMetrics[$courseId]['learners'] ?? 0);
            $row['timeSeconds'] = (int) ($timeMetrics[$courseId]['timeSeconds'] ?? 0);
            $row['lastAccess'] = $timeMetrics[$courseId]['lastAccess'] ?? null;
            $row['progress'] = round((float) ($progressMetrics[$courseId] ?? 0), 2);
            $row['averageLearningPathScore'] = isset($scoreMetrics[$courseId])
                ? round((float) $scoreMetrics[$courseId], 2)
                : null;
            $row['messages'] = (int) ($messageMetrics[$courseId] ?? 0);
            $row['assignments'] = (int) ($assignmentMetrics[$courseId] ?? 0);
            $row['scoreObtained'] = round($scoreObtained, 2);
            $row['scorePossible'] = round($scorePossible, 2);
            $row['scorePercentage'] = $scorePossible > 0.0
                ? round(100 * $scoreObtained / $scorePossible, 2)
                : null;
            $row['questionsAnswered'] = (int) $tests['questionsAnswered'];
        }
        unset($row);

        return $this->result(
            $filters,
            'Courses overview',
            $total,
            [],
            [],
            $rows,
            [],
            $meta,
        );
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, array{timeSeconds: int, lastAccess: mixed}>
     */
    private function getAdminCourseTimeMetrics(array $courseIds): array
    {
        if ([] === $courseIds || !$this->hasTables(['track_e_course_access'])) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT access_log.c_id,
                    SUM(CASE
                        WHEN access_log.logout_course_date IS NOT NULL
                         AND access_log.logout_course_date >= access_log.login_course_date
                        THEN '.$this->sessionTimeLimit->sql('access_log.login_course_date', 'access_log.logout_course_date').'
                        ELSE 0
                    END) AS timeSeconds,
                    MAX(access_log.login_course_date) AS lastAccess
               FROM track_e_course_access access_log
               INNER JOIN course_rel_user relation
                   ON relation.c_id = access_log.c_id
                  AND relation.user_id = access_log.user_id
                  AND relation.status = :studentStatus
              WHERE access_log.c_id IN (:courseIds)
                AND COALESCE(access_log.session_id, 0) = 0
           GROUP BY access_log.c_id',
            ['courseIds' => $courseIds, 'studentStatus' => self::USER_STATUS_STUDENT],
            ['courseIds' => ArrayParameterType::INTEGER, 'studentStatus' => Types::INTEGER],
        );

        $metrics = [];
        foreach ($rows as $row) {
            $metrics[(int) $row['c_id']] = [
                'timeSeconds' => (int) $row['timeSeconds'],
                'lastAccess' => $row['lastAccess'],
            ];
        }

        return $metrics;
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, float>
     */
    private function getAdminCourseProgressMetrics(array $courseIds): array
    {
        if ([] === $courseIds || !$this->hasTables(['c_lp_view', 'course_rel_user'])) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT ranked.c_id, AVG(ranked.progress) AS progress
               FROM (
                    SELECT lp_view.c_id,
                           lp_view.user_id,
                           lp_view.lp_id,
                           COALESCE(lp_view.progress, 0) AS progress,
                           ROW_NUMBER() OVER (
                               PARTITION BY lp_view.c_id, lp_view.user_id, lp_view.lp_id
                               ORDER BY lp_view.view_count DESC, lp_view.iid DESC
                           ) AS rowNumber
                      FROM c_lp_view lp_view
                      INNER JOIN course_rel_user relation
                          ON relation.c_id = lp_view.c_id
                         AND relation.user_id = lp_view.user_id
                         AND relation.status = :studentStatus
                     WHERE lp_view.c_id IN (:courseIds)
                       AND COALESCE(lp_view.session_id, 0) = 0
               ) ranked
              WHERE ranked.rowNumber = 1
           GROUP BY ranked.c_id',
            ['courseIds' => $courseIds, 'studentStatus' => self::USER_STATUS_STUDENT],
            ['courseIds' => ArrayParameterType::INTEGER, 'studentStatus' => Types::INTEGER],
        );

        $metrics = [];
        foreach ($rows as $row) {
            $metrics[(int) $row['c_id']] = round((float) $row['progress'], 2);
        }

        return $metrics;
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, array{scoreObtained: float, scorePossible: float, questionsAnswered: int}>
     */
    private function getAdminCourseTestMetrics(array $courseIds): array
    {
        if ([] === $courseIds || !$this->hasTables(['track_e_exercises', 'course_rel_user'])) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT exercise.c_id,
                    SUM(COALESCE(exercise.score, 0)) AS scoreObtained,
                    SUM(COALESCE(exercise.max_score, 0)) AS scorePossible,
                    COUNT(exercise.exe_id) AS questionsAnswered
               FROM track_e_exercises exercise
               INNER JOIN course_rel_user relation
                   ON relation.c_id = exercise.c_id
                  AND relation.user_id = exercise.exe_user_id
                  AND relation.status = :studentStatus
              WHERE exercise.c_id IN (:courseIds)
                AND COALESCE(exercise.session_id, 0) = 0
           GROUP BY exercise.c_id',
            ['courseIds' => $courseIds, 'studentStatus' => self::USER_STATUS_STUDENT],
            ['courseIds' => ArrayParameterType::INTEGER, 'studentStatus' => Types::INTEGER],
        );

        $metrics = [];
        foreach ($rows as $row) {
            $metrics[(int) $row['c_id']] = [
                'scoreObtained' => (float) $row['scoreObtained'],
                'scorePossible' => (float) $row['scorePossible'],
                'questionsAnswered' => (int) $row['questionsAnswered'],
            ];
        }

        return $metrics;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getStudentBossesReport(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $where = [
            'boss.status = :bossStatus',
            'boss.active = 1',
            'access_user.access_url_id = :accessUrlId',
        ];
        $parameters = [
            'bossStatus' => self::USER_STATUS_STUDENT_BOSS,
            'accessUrlId' => $context->accessUrlId,
        ];
        $types = [
            'bossStatus' => Types::INTEGER,
            'accessUrlId' => Types::INTEGER,
        ];
        if ('' !== $filters['language']) {
            $where[] = 'boss.locale = :language';
            $parameters['language'] = $filters['language'];
            $types['language'] = Types::STRING;
        }

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(DISTINCT boss.id)
               FROM user boss
               INNER JOIN access_url_rel_user access_user ON access_user.user_id = boss.id
              WHERE '.implode(' AND ', $where),
            $parameters,
            $types,
        );
        $bosses = $this->connection->fetchAllAssociative(
            'SELECT boss.id, boss.firstname, boss.lastname, boss.username, boss.locale
               FROM user boss
               INNER JOIN access_url_rel_user access_user ON access_user.user_id = boss.id
              WHERE '.implode(' AND ', $where).'
           ORDER BY boss.lastname ASC, boss.firstname ASC, boss.id ASC
              LIMIT :limit OFFSET :offset',
            [
                ...$parameters,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                ...$types,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );
        $bossIds = array_map(static fn (array $boss): int => (int) $boss['id'], $bosses);
        $learnersByBoss = [];
        if ([] !== $bossIds) {
            $learnerRows = $this->connection->fetchAllAssociative(
                'SELECT relation.friend_user_id AS bossId,
                        learner.id,
                        learner.firstname,
                        learner.lastname,
                        learner.username,
                        learner.active
                   FROM user_rel_user relation
                   INNER JOIN user learner ON learner.id = relation.user_id
                  WHERE relation.friend_user_id IN (:bossIds)
                    AND relation.relation_type = :relationType
               ORDER BY learner.lastname ASC, learner.firstname ASC, learner.id ASC',
                [
                    'bossIds' => $bossIds,
                    'relationType' => UserRelUser::USER_RELATION_TYPE_BOSS,
                ],
                [
                    'bossIds' => ArrayParameterType::INTEGER,
                    'relationType' => Types::INTEGER,
                ],
            );
            foreach ($learnerRows as $learner) {
                $bossId = (int) $learner['bossId'];
                $learnersByBoss[$bossId][] = [
                    'id' => (int) $learner['id'],
                    'fullName' => trim((string) $learner['firstname'].' '.(string) $learner['lastname']),
                    'username' => (string) $learner['username'],
                    'active' => 1 === (int) $learner['active'],
                ];
            }
        }

        foreach ($bosses as &$boss) {
            $bossId = (int) $boss['id'];
            $boss['id'] = $bossId;
            $boss['fullName'] = trim((string) $boss['firstname'].' '.(string) $boss['lastname']);
            $boss['learners'] = $learnersByBoss[$bossId] ?? [];
        }
        unset($boss);

        $languageRows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT boss.locale
               FROM user boss
               INNER JOIN access_url_rel_user access_user ON access_user.user_id = boss.id
              WHERE boss.status = :bossStatus
                AND boss.active = 1
                AND access_user.access_url_id = :accessUrlId
                AND boss.locale IS NOT NULL
                AND boss.locale <> \'\'
           ORDER BY boss.locale ASC',
            [
                'bossStatus' => self::USER_STATUS_STUDENT_BOSS,
                'accessUrlId' => $context->accessUrlId,
            ],
            [
                'bossStatus' => Types::INTEGER,
                'accessUrlId' => Types::INTEGER,
            ],
        );

        return $this->result(
            $filters,
            "Student's superior follow up",
            $total,
            [],
            [],
            $bosses,
            [],
            [
                'renderMode' => 'student-boss-cards',
                // As in the legacy page, only administrators can assign learners to a boss
                'canAddLearners' => $context->isAdministrator,
                'supportsKeyword' => false,
                'supportsLanguage' => true,
                'languageOptions' => array_values(array_map('strval', $languageRows)),
                'canExportCsv' => false,
                'canExportXlsx' => false,
            ],
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getUsers(
        GlobalReportingContext $context,
        array $filters,
        ?int $status,
        string $title,
        bool $showDetails = false,
        bool $supportsUserStatus = false,
        bool $forExport = false,
    ): array {
        $userIds = $this->dashboardQueryService->getScopedUserIds($context, $status);
        $meta = [
            'supportsKeyword' => true,
            'supportsUserStatus' => $supportsUserStatus && self::USER_STATUS_STUDENT_BOSS !== $status,
            'supportsActive' => true,
            'supportsInactiveDays' => true,
            'canExportCsv' => true,
            'canExportXlsx' => true,
            'userStatus' => $status,
        ];

        if ([] === $userIds) {
            return $this->emptyResult(
                $filters,
                $title,
                $this->userColumns($showDetails, $context->showEmailAddresses),
                $meta,
            );
        }

        $where = ['usr.id IN (:userIds)'];
        $parameters = ['userIds' => $userIds];
        $types = ['userIds' => ArrayParameterType::INTEGER];
        $keyword = trim((string) $filters['keyword']);
        if ('' !== $keyword) {
            $where[] = '(usr.firstname LIKE :keyword OR usr.lastname LIKE :keyword OR usr.username LIKE :keyword OR usr.official_code LIKE :keyword)';
            $parameters['keyword'] = '%'.$keyword.'%';
        }
        if (null !== $filters['active']) {
            $where[] = 'usr.active = :active';
            $parameters['active'] = (int) $filters['active'];
            $types['active'] = Types::INTEGER;
        }
        if ($filters['sleepingDays'] > 0) {
            $where[] = '(usr.last_login IS NULL OR usr.last_login <= :inactiveLimit)';
            $parameters['inactiveLimit'] = new DateTimeImmutable('-'.$filters['sleepingDays'].' days', new DateTimeZone('UTC'));
            $types['inactiveLimit'] = Types::DATETIME_IMMUTABLE;
        }

        $sortMap = [
            'officialCode' => 'usr.official_code',
            'lastname' => 'usr.lastname',
            'firstname' => 'usr.firstname',
            'username' => 'usr.username',
            'lastLogin' => 'usr.last_login',
            'courseCount' => 'courseCount',
            'sessionCount' => 'sessionCount',
        ];
        $sort = $sortMap[(string) $filters['sort']] ?? 'usr.lastname';
        $direction = $this->direction((string) $filters['direction']);

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(DISTINCT usr.id) FROM user usr WHERE '.implode(' AND ', $where),
            $parameters,
            $types,
        );

        $rows = $this->connection->fetchAllAssociative(
            'SELECT usr.id,
                    usr.official_code AS officialCode,
                    usr.firstname,
                    usr.lastname,
                    usr.username,
                    usr.email,
                    usr.status,
                    usr.active,
                    usr.last_login AS lastLogin,
                    (
                        SELECT COUNT(DISTINCT subscription.c_id)
                          FROM course_rel_user subscription
                         WHERE subscription.user_id = usr.id
                    ) AS courseCount,
                    (
                        SELECT COUNT(DISTINCT subscription.session_id)
                          FROM session_rel_course_rel_user subscription
                         WHERE subscription.user_id = usr.id
                    ) AS sessionCount,
                    COALESCE((
                        SELECT SUM('.$this->sessionTimeLimit->sql('login.login_date', 'COALESCE(login.logout_date, login.login_date)').')
                          FROM track_e_login login
                         WHERE login.login_user_id = usr.id
                           AND (login.access_url_id = :loginUrlId OR login.access_url_id IS NULL)
                    ), 0) AS timeSeconds,
                    (
                        SELECT MIN(login.login_date)
                          FROM track_e_login login
                         WHERE login.login_user_id = usr.id
                           AND (login.access_url_id = :loginUrlId OR login.access_url_id IS NULL)
                    ) AS firstLogin
               FROM user usr
              WHERE '.implode(' AND ', $where).'
           ORDER BY '.$sort.' '.$direction.', usr.id ASC
              LIMIT :limit OFFSET :offset',
            [
                ...$parameters,
                'loginUrlId' => $context->accessUrlId,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                ...$types,
                'loginUrlId' => Types::INTEGER,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );

        // Only the list of learners offers to edit them: an administrator edits the user, and a human resources manager
        // only resets the password.
        $editUrl = $context->currentUser->isAdmin() || $context->currentUser->isSuperAdmin()
            ? '/admin/user-edit/'
            : '/main/my_space/user_edit.php?user_id=';
        $editableUserIds = self::USER_STATUS_STUDENT === $status && $showDetails && !$forExport
            ? UserManager::getUserIdsEditableFromReporting($context->currentUser, array_map('intval', array_column($rows, 'id')))
            : [];
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['status'] = $this->statusLabel((int) $row['status']);
            $row['active'] = 1 === (int) $row['active'] ? 'Active' : 'Inactive';
            $row['courseCount'] = (int) $row['courseCount'];
            $row['sessionCount'] = (int) $row['sessionCount'];
            $row['timeSeconds'] = (int) $row['timeSeconds'];
            $row['editUrl'] = \in_array($row['id'], $editableUserIds, true)
                ? $editUrl.$row['id']
                : null;
        }
        unset($row);
        if (!$context->showEmailAddresses) {
            $this->removeEmailFromRows($rows);
        }

        return $this->result(
            $filters,
            $title,
            $total,
            [
                ['key' => 'users', 'label' => $title, 'value' => $total],
                ['key' => 'active', 'label' => 'Active', 'value' => $this->countActiveRows($rows)],
            ],
            $this->userColumns($showDetails, $context->showEmailAddresses),
            $rows,
            [],
            $meta,
        );
    }

    /**
     * @return array<int, array<string, string|bool>>
     */
    private function userColumns(bool $showDetails, bool $showEmailAddresses = false): array
    {
        $columns = [
            ['key' => 'officialCode', 'label' => 'Official code', 'type' => 'text', 'sortable' => true],
            ['key' => 'lastname', 'label' => 'Last name', 'type' => 'text', 'sortable' => true],
            ['key' => 'firstname', 'label' => 'First name', 'type' => 'text', 'sortable' => true],
            ['key' => 'username', 'label' => 'Username', 'type' => 'text', 'sortable' => true],
            ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
            ['key' => 'active', 'label' => 'Active', 'type' => 'status'],
            ['key' => 'courseCount', 'label' => 'Courses', 'type' => 'number', 'sortable' => true],
            ['key' => 'sessionCount', 'label' => 'Sessions', 'type' => 'number', 'sortable' => true],
            ['key' => 'timeSeconds', 'label' => 'Time spent', 'type' => 'duration'],
            ['key' => 'firstLogin', 'label' => 'First login in platform', 'type' => 'datetime'],
            ['key' => 'lastLogin', 'label' => 'Latest access', 'type' => 'datetime', 'sortable' => true],
        ];

        if ($showEmailAddresses) {
            array_splice(
                $columns,
                4,
                0,
                [['key' => 'email', 'label' => 'E-mail', 'type' => 'text']],
            );
        }

        if ($showDetails) {
            $columns[] = ['key' => 'actions', 'label' => 'Details', 'type' => 'learner-detail'];
        }

        return $columns;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getMyProgress(
        GlobalReportingContext $context,
        int $userId,
        array $filters,
    ): array {
        if ($userId <= 0) {
            throw new AccessDeniedHttpException('The requested learner is outside your reporting scope.');
        }

        $user = $this->connection->fetchAssociative(
            'SELECT id, official_code AS officialCode, firstname, lastname, username, email, status, active, last_login AS lastLogin
               FROM user
              WHERE id = :userId',
            ['userId' => $userId],
            ['userId' => Types::INTEGER],
        );
        if (false === $user) {
            throw new BadRequestHttpException('The requested learner does not exist.');
        }

        $sessionId = max(0, (int) $filters['sessionId']);
        $where = [$sessionId > 0 ? 'session_subscription.id IS NOT NULL' : 'base_subscription.id IS NOT NULL'];
        $parameters = [
            'userId' => $userId,
            'sessionId' => $sessionId,
            'accessUrlId' => $context->accessUrlId,
        ];
        $types = [
            'userId' => Types::INTEGER,
            'sessionId' => Types::INTEGER,
            'accessUrlId' => Types::INTEGER,
        ];
        $keyword = trim((string) $filters['keyword']);
        if ('' !== $keyword) {
            $where[] = '(course.title LIKE :keyword OR course.code LIKE :keyword)';
            $parameters['keyword'] = '%'.$keyword.'%';
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT course.id,
                    course.resource_node_id AS resourceNodeId,
                    course.code,
                    course.title,
                    COALESCE(access_metrics.timeSeconds, 0) AS timeSeconds,
                    access_metrics.firstAccess,
                    access_metrics.lastAccess
               FROM course
               INNER JOIN access_url_rel_course access_course
                   ON access_course.c_id = course.id
                  AND access_course.access_url_id = :accessUrlId
               LEFT JOIN course_rel_user base_subscription
                   ON base_subscription.c_id = course.id
                  AND base_subscription.user_id = :userId
                  AND base_subscription.relation_type <> 1
               LEFT JOIN session_rel_course_rel_user session_subscription
                   ON session_subscription.c_id = course.id
                  AND session_subscription.user_id = :userId
                  AND session_subscription.session_id = :sessionId
               LEFT JOIN (
                    SELECT c_id,
                           SUM(
                               CASE
                                   WHEN logout_course_date IS NOT NULL
                                    AND logout_course_date >= login_course_date
                                   THEN '.$this->sessionTimeLimit->sql('login_course_date', 'logout_course_date').'
                                   ELSE 0
                               END
                           ) AS timeSeconds,
                           MIN(login_course_date) AS firstAccess,
                           MAX(logout_course_date) AS lastAccess
                      FROM track_e_course_access
                     WHERE user_id = :userId
                       AND COALESCE(session_id, 0) = :sessionId
                  GROUP BY c_id
               ) access_metrics ON access_metrics.c_id = course.id
              WHERE '.implode(' AND ', $where).'
           GROUP BY course.id, course.resource_node_id, course.code, course.title,
                    access_metrics.timeSeconds, access_metrics.firstAccess, access_metrics.lastAccess
           ORDER BY course.title ASC',
            $parameters,
            $types,
        );

        $courseIds = array_values(array_map(
            static fn (array $row): int => (int) $row['id'],
            $rows,
        ));
        $progressByCourse = $this->learningPathProgressByCourse($userId, $courseIds, $sessionId);
        $learningPathScoreByCourse = $this->learningPathScoreByCourse($userId, $courseIds, $sessionId);
        $outsideLearningPathScoreByCourse = $this->outsideLearningPathScoreByCourse($userId, $courseIds, $sessionId);
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        foreach ($rows as &$row) {
            $courseId = (int) $row['id'];
            $resourceNodeId = (int) ($row['resourceNodeId'] ?? 0);
            $lastAccess = null === $row['lastAccess'] ? null : (string) $row['lastAccess'];
            $lastAccessIsStale = false;
            if (null !== $lastAccess && '' !== $lastAccess) {
                $lastAccessDate = DateTimeImmutable::createFromFormat(
                    'Y-m-d H:i:s',
                    $lastAccess,
                    new DateTimeZone('UTC'),
                );
                $lastAccessIsStale = false !== $lastAccessDate && $lastAccessDate < $now->modify('-7 days');
            }

            $row['id'] = $courseId;
            $row['resourceNodeId'] = $resourceNodeId;
            $row['sessionId'] = $sessionId;
            $row['timeSeconds'] = (int) $row['timeSeconds'];
            $row['learningPathProgress'] = round((float) ($progressByCourse[$courseId] ?? 0), 1);
            $row['bestScoreInLearningPaths'] = $learningPathScoreByCourse[$courseId] ?? null;
            $row['bestScoreOutsideLearningPaths'] = $outsideLearningPathScoreByCourse[$courseId] ?? null;
            $row['lastAccessIsStale'] = $lastAccessIsStale;
            $row['inactiveReminderUrl'] = null;

            if ($lastAccessIsStale && $context->canViewGlobalReports && $resourceNodeId > 0) {
                $row['inactiveReminderUrl'] = '/resources/announcement/'.$resourceNodeId.'/add?'.http_build_query([
                    'cid' => $courseId,
                    'sid' => $sessionId,
                    'remind_inactive' => $userId,
                ]);
            }
        }
        unset($row);

        $total = \count($rows);
        $selectedCourseId = max(0, (int) $filters['courseId']);
        $selectedCourse = null;
        foreach ($rows as $row) {
            if ($selectedCourseId === (int) $row['id']) {
                $selectedCourse = [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'code' => (string) $row['code'],
                    'sessionId' => $sessionId,
                ];

                break;
            }
        }
        if (null === $selectedCourse) {
            $selectedCourseId = 0;
        }

        $summary = [];
        $columns = [
            ['key' => 'title', 'label' => 'Course', 'type' => 'text'],
            ['key' => 'timeSeconds', 'label' => 'Time spent in the course', 'type' => 'duration'],
            ['key' => 'learningPathProgress', 'label' => 'Progress', 'type' => 'percent'],
            [
                'key' => 'bestScoreInLearningPaths',
                'label' => 'Best score in learning path',
                'type' => 'nullable-percent',
                'help' => 'Average of all learners in all courses',
            ],
            [
                'key' => 'bestScoreOutsideLearningPaths',
                'label' => 'Best score not in learning path',
                'type' => 'nullable-percent',
            ],
            ['key' => 'lastAccess', 'label' => 'Latest login', 'type' => 'last-access-status'],
            ['key' => 'details', 'label' => 'Details', 'type' => 'course-detail'],
        ];

        return $this->result(
            $filters,
            'My courses',
            $total,
            $summary,
            $columns,
            \array_slice($rows, $filters['offset'], $filters['itemsPerPage']),
            $selectedCourseId > 0
                ? $this->courseDetailSections($userId, $selectedCourseId, $sessionId, true)
                : [],
            [
                'user' => [
                    'id' => (int) $user['id'],
                    'officialCode' => (string) $user['officialCode'],
                    'firstname' => (string) $user['firstname'],
                    'lastname' => (string) $user['lastname'],
                    'username' => (string) $user['username'],
                    ...($context->showEmailAddresses ? ['email' => (string) $user['email']] : []),
                    'lastLogin' => $user['lastLogin'],
                ],
                'isSelfProgress' => true,
                'careers' => $this->myProgressCareers($context, $userId),
                'selectedCourse' => $selectedCourse,
                'supportsKeyword' => true,
                'canExportCsv' => true,
                'canExportXlsx' => true,
            ],
        );
    }

    /**
     * Careers of the user, as the legacy my_progress.php listed them. The diagram is identified by the
     * external career id when the platform says so, and a career without one has no diagram.
     *
     * @return array<int, array{id: int, title: string, diagramUrl: ?string}>
     */
    private function myProgressCareers(GlobalReportingContext $context, int $userId): array
    {
        if (!$this->getBooleanSetting($context, 'allow_career_users')
            || !$this->hasTables(['user_career', 'career'])
        ) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT career.id, career.title
               FROM user_career
               INNER JOIN career ON career.id = user_career.career_id
              WHERE user_career.user_id = :userId
           ORDER BY user_career.created_at ASC, user_career.id ASC',
            ['userId' => $userId],
        );

        $diagramEnabled = $this->getBooleanSetting($context, 'allow_career_diagram');
        $useExternalId = $this->getBooleanSetting($context, 'use_career_external_id_as_identifier_in_diagrams');
        $externalIds = [];
        // DESC so that the oldest value wins, like ExtraFieldValue::get_values_by_handler_and_field_variable().
        if ([] !== $rows && $useExternalId) {
            $externalIds = $this->connection->fetchAllKeyValue(
                'SELECT field_value.item_id, field_value.field_value
                   FROM extra_field_values field_value
                   INNER JOIN extra_field field ON field.id = field_value.field_id
                  WHERE field.variable = :variable
                    AND field.item_type = :itemType
                    AND field_value.item_id IN (:careerIds)
               ORDER BY field_value.id DESC',
                [
                    'variable' => 'external_career_id',
                    'itemType' => ExtraField::CAREER_FIELD_TYPE,
                    'careerIds' => array_map(static fn (array $row): int => (int) $row['id'], $rows),
                ],
                ['careerIds' => ArrayParameterType::INTEGER],
            );
        }

        $careers = [];
        foreach ($rows as $row) {
            $careerId = (int) $row['id'];
            $identifier = $useExternalId ? (string) ($externalIds[$careerId] ?? '') : (string) $careerId;

            $careers[] = [
                'id' => $careerId,
                'title' => (string) $row['title'],
                'diagramUrl' => !$diagramEnabled || '' === $identifier
                    ? null
                    : '/reporting/career-diagram?'.http_build_query(['career_id' => $identifier]),
            ];
        }

        return $careers;
    }

    private function getLearnerDetail(
        GlobalReportingContext $context,
        int $userId,
        array $filters,
        bool $selfProgress,
    ): array {
        if ($userId <= 0 || (!$selfProgress && !$this->dashboardQueryService->isUserInScope($context, $userId))) {
            throw new AccessDeniedHttpException('The requested learner is outside your reporting scope.');
        }

        $user = $this->connection->fetchAssociative(
            'SELECT id,
                    official_code AS officialCode,
                    firstname,
                    lastname,
                    username,
                    email,
                    timezone,
                    status,
                    active,
                    last_login AS lastLogin
               FROM user
              WHERE id = :userId',
            ['userId' => $userId],
            ['userId' => Types::INTEGER],
        );
        if (false === $user) {
            throw new BadRequestHttpException('The requested learner does not exist.');
        }

        // One row per subscription, as the legacy page listed the direct courses, then each session's.
        $detailWhere = ['1 = 1'];
        $detailParameters = [
            'userId' => $userId,
            'humanResourcesRelation' => self::COURSE_RELATION_TYPE_HUMAN_RESOURCES,
        ];
        $detailTypes = [
            'userId' => Types::INTEGER,
            'humanResourcesRelation' => Types::INTEGER,
        ];

        if ($filters['courseId'] > 0) {
            $detailWhere[] = 'course.id = :courseId';
            $detailParameters['courseId'] = $filters['courseId'];
            $detailTypes['courseId'] = Types::INTEGER;
        }
        // A course detail is one subscription, where session 0 is the direct one; a session block
        // export asks for one subscription list, including the direct courses (0).
        $sessionFilter = $filters['subscriptionSessionId'];
        if ($filters['courseId'] > 0 || $filters['sessionId'] > 0) {
            $sessionFilter = $filters['sessionId'];
        }
        // As in the legacy page, only administrators, human resources managers, student bosses and
        // session administrators see every subscription; a teacher, tutor or coach sees the courses
        // and sessions they follow. A course teacher also follows that course inside sessions.
        $hasWideScope = $context->isAdministrator
            || $context->isHumanResourcesManager
            || $context->isStudentBoss
            || $context->isSessionAdministrator
            || $context->currentUserId() === $userId;
        if (!$hasWideScope) {
            $detailWhere[] = '(
                EXISTS (
                    SELECT 1
                      FROM course_rel_user viewer_course
                     WHERE viewer_course.c_id = course.id
                       AND viewer_course.user_id = :viewerId
                       AND (viewer_course.status = :teacherStatus OR viewer_course.is_tutor = 1)
                )
                OR (
                    subscription.session_id > 0
                    AND (
                        EXISTS (
                            SELECT 1
                              FROM session_rel_user viewer_session
                             WHERE viewer_session.session_id = subscription.session_id
                               AND viewer_session.user_id = :viewerId
                               AND viewer_session.relation_type = :generalCoach
                        )
                        OR EXISTS (
                            SELECT 1
                              FROM session_rel_course_rel_user viewer_session_course
                             WHERE viewer_session_course.session_id = subscription.session_id
                               AND viewer_session_course.c_id = course.id
                               AND viewer_session_course.user_id = :viewerId
                               AND viewer_session_course.status = :courseCoach
                        )
                    )
                )
            )';
            $detailParameters += [
                'viewerId' => $context->currentUserId(),
                'teacherStatus' => CourseRelUser::TEACHER,
                'generalCoach' => Session::GENERAL_COACH,
                'courseCoach' => Session::COURSE_COACH,
            ];
            $detailTypes += [
                'viewerId' => Types::INTEGER,
                'teacherStatus' => Types::INTEGER,
                'generalCoach' => Types::INTEGER,
                'courseCoach' => Types::INTEGER,
            ];
        }
        if (null !== $sessionFilter) {
            $detailWhere[] = 'subscription.session_id = :sessionId';
            $detailParameters['sessionId'] = $sessionFilter;
            $detailTypes['sessionId'] = Types::INTEGER;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT course.id,
                    course.resource_node_id AS resourceNodeId,
                    course.code,
                    course.title,
                    subscription.session_id AS sessionId,
                    session.title AS sessionTitle,
                    session.access_start_date AS sessionAccessStartDate,
                    session.access_end_date AS sessionAccessEndDate,
                    COALESCE(subscription.progress, 0) AS subscriptionProgress,
                    COALESCE(access_metrics.timeSeconds, 0) AS timeSeconds,
                    access_metrics.firstAccess,
                    access_metrics.lastAccess,
                    COALESCE(lp_metrics.learningPathProgress, 0) AS learningPathProgress,
                    COALESCE(exercise_metrics.exerciseAverage, 0) AS score,
                    COALESCE(exercise_metrics.attempts, 0) AS attempts,
                    COALESCE(work_metrics.assignments, 0) AS assignments,
                    COALESCE(forum_metrics.forumPosts, 0) AS forumPosts
               FROM (
                    SELECT c_id, 0 AS session_id, MAX(progress) AS progress
                      FROM course_rel_user
                     WHERE user_id = :userId
                       AND relation_type <> :humanResourcesRelation
                  GROUP BY c_id
                    UNION ALL
                    SELECT c_id, session_id, MAX(progress) AS progress
                      FROM session_rel_course_rel_user
                     WHERE user_id = :userId
                  GROUP BY c_id, session_id
               ) subscription
               INNER JOIN course ON course.id = subscription.c_id
               LEFT JOIN session ON session.id = subscription.session_id
               LEFT JOIN (
                    SELECT c_id,
                           COALESCE(session_id, 0) AS session_id,
                           SUM(
                               CASE
                                   WHEN logout_course_date IS NOT NULL
                                    AND logout_course_date >= login_course_date
                                   THEN '.$this->sessionTimeLimit->sql('login_course_date', 'logout_course_date').'
                                   ELSE 0
                               END
                           ) AS timeSeconds,
                           MIN(login_course_date) AS firstAccess,
                           MAX(COALESCE(logout_course_date, login_course_date)) AS lastAccess
                      FROM track_e_course_access
                     WHERE user_id = :userId
                  GROUP BY c_id, COALESCE(session_id, 0)
               ) access_metrics ON access_metrics.c_id = course.id
                               AND access_metrics.session_id = subscription.session_id
               LEFT JOIN (
                    SELECT c_id, COALESCE(session_id, 0) AS session_id, AVG(progress) AS learningPathProgress
                      FROM c_lp_view
                     WHERE user_id = :userId
                  GROUP BY c_id, COALESCE(session_id, 0)
               ) lp_metrics ON lp_metrics.c_id = course.id
                           AND lp_metrics.session_id = subscription.session_id
               LEFT JOIN (
                    SELECT c_id,
                           COALESCE(session_id, 0) AS session_id,
                           COUNT(*) AS attempts,
                           AVG(CASE WHEN max_score > 0 THEN score * 100 / max_score ELSE 0 END) AS exerciseAverage
                      FROM track_e_exercises
                     WHERE exe_user_id = :userId
                  GROUP BY c_id, COALESCE(session_id, 0)
               ) exercise_metrics ON exercise_metrics.c_id = course.id
                                 AND exercise_metrics.session_id = subscription.session_id
               LEFT JOIN (
                    SELECT resource_link.c_id,
                           COALESCE(resource_link.session_id, 0) AS session_id,
                           COUNT(publication.iid) AS assignments
                      FROM c_assignment publication
                      INNER JOIN resource_link ON resource_link.resource_node_id = publication.resource_node_id
                     WHERE publication.user_id = :userId
                       AND publication.parent_id IS NOT NULL
                       AND resource_link.deleted_at IS NULL
                  GROUP BY resource_link.c_id, COALESCE(resource_link.session_id, 0)
               ) work_metrics ON work_metrics.c_id = course.id
                             AND work_metrics.session_id = subscription.session_id
               LEFT JOIN (
                    SELECT resource_link.c_id,
                           COALESCE(resource_link.session_id, 0) AS session_id,
                           COUNT(post.iid) AS forumPosts
                      FROM c_forum_post post
                      INNER JOIN resource_link ON resource_link.resource_node_id = post.resource_node_id
                     WHERE post.poster_id = :userId
                       AND post.visible = 1
                       AND resource_link.deleted_at IS NULL
                  GROUP BY resource_link.c_id, COALESCE(resource_link.session_id, 0)
               ) forum_metrics ON forum_metrics.c_id = course.id
                              AND forum_metrics.session_id = subscription.session_id
              WHERE '.implode(' AND ', $detailWhere).'
           ORDER BY subscription.session_id ASC, course.title ASC',
            $detailParameters,
            $detailTypes,
        );

        $subscriptionColumnEnabled = $this->getBooleanSetting($context, 'display_session_subscription_column');
        $theoreticalTimeEnabled = $this->getBooleanSetting($context, 'display_theoretical_time');
        $managedSessionIds = [];
        if ($subscriptionColumnEnabled && 0 === (int) $filters['courseId']) {
            $managedSessionIds = $this->getLearnerManagedSessionIds($userId, $sessionFilter);
            $rows = $this->addUnsubscribedSessionCourses($userId, $rows, $managedSessionIds);
        }
        $theoreticalMinutes = $theoreticalTimeEnabled
            ? $this->getTheoreticalMinutes(array_map(static fn (array $row): int => (int) $row['id'], $rows))
            : [];

        $totalTime = 0;
        $progressSum = 0.0;
        $subscribedCount = 0;
        foreach ($rows as &$row) {
            $row['subscribed'] = (bool) ($row['subscribed'] ?? true);
            $row['id'] = (int) $row['id'];
            $row['resourceNodeId'] = (int) ($row['resourceNodeId'] ?? 0);
            $row['sessionId'] = (int) $row['sessionId'];
            $row['subscriptionProgress'] = round((float) $row['subscriptionProgress'], 2);
            $row['timeSeconds'] = (int) $row['timeSeconds'];
            $row['learningPathProgress'] = round((float) $row['learningPathProgress'], 2);
            $row['score'] = round((float) $row['score'], 2);
            $row['attempts'] = (int) $row['attempts'];
            $row['assignments'] = (int) $row['assignments'];
            $row['forumPosts'] = (int) $row['forumPosts'];
            $row['sessionTitle'] = null === $row['sessionTitle'] ? null : (string) $row['sessionTitle'];
            $row += $row['subscribed']
                ? $this->getLearnerAttendanceAndGradebook($userId, $row['id'], $row['sessionId'])
                : ['attendanceFaults' => 0.0, 'attendanceTotal' => 0.0, 'gradebookScore' => 0.0, 'gradebookMax' => 0.0];
            $row['absences'] = $this->formatFraction($row['attendanceFaults'], $row['attendanceTotal']);
            $row['gradebook'] = $this->formatFraction($row['gradebookScore'], $row['gradebookMax']);
            if ($theoreticalTimeEnabled) {
                $row['theoreticalMinutes'] = $theoreticalMinutes[$row['id']] ?? 0.0;
                $row['theoreticalTime'] = $this->formatMinutes($row['theoreticalMinutes']);
            }
            if ($row['subscribed']) {
                $totalTime += $row['timeSeconds'];
                $progressSum += $row['learningPathProgress'];
                $subscribedCount++;
            }
        }
        unset($row);

        if ($filters['timeReport']) {
            return $this->getLearnerTimeReport($context, $user, $rows, $hasWideScope, $filters);
        }

        $platformConnections = $this->getLearnerPlatformConnections($userId, $context->accessUrlId);
        $fullName = trim((string) $user['firstname'].' '.(string) $user['lastname']);
        $pictureUrl = (string) $this->userRepository->getUserPicture(
            $userId,
            UserRepository::USER_IMAGE_SIZE_BIG,
            false,
        );
        $showTimezone = $this->getBooleanSetting($context, 'use_users_timezone');
        $isCurrentUserBoss = $this->isCurrentUserBossOf($context->currentUserId(), $userId);
        $canManageLearner = $context->isAdministrator
            || $context->isHumanResourcesManager
            || $isCurrentUserBoss;
        $legal = $this->getLearnerLegalData(
            $context,
            $userId,
            $context->isAdministrator || $isCurrentUserBoss,
        );
        $targetUser = $this->userRepository->find($userId);
        $loginAsUrl = null;
        if (
            $targetUser instanceof User
            && $this->loginAsAuthorizationChecker->canLoginAs($context->currentUser, $targetUser)
        ) {
            $loginAsUrl = '/admin/user-list-login-as?user_id='.$userId.'&sec_token='.
                rawurlencode($this->csrfTokenManager->getToken('login_as')->getValue());
        }
        $courseCount = \count($rows);
        $courseDetail = null;
        $courseDetailSections = [];
        if ((int) $filters['courseId'] > 0) {
            if ([] === $rows) {
                throw new AccessDeniedHttpException('The requested course is outside the learner reporting scope.');
            }

            $courseRow = $rows[0];
            $courseDetail = $this->getLearnerCourseDetailMeta(
                $context,
                $userId,
                $courseRow,
            );
            $courseDetailSections = $this->getLearnerCourseDetailSections(
                $context,
                $userId,
                (int) $courseRow['id'],
                (int) $courseRow['sessionId'],
            );
        }

        $skills = $this->getLearnerSkills($context, $userId);
        $subscriptionBlocks = $this->getLearnerSubscriptionBlocks($rows, $managedSessionIds);
        foreach ($subscriptionBlocks as &$block) {
            $session = $block['sessionId'] > 0 ? $this->sessionRepository->find($block['sessionId']) : null;
            $block['canExportPdf'] = null !== $session
                && $this->sessionLearnerReport->canExportLearner($context, $session, $userId);
        }
        unset($block);
        $columns = [
            ['key' => 'sessionTitle', 'label' => 'Session', 'type' => 'text'],
            ['key' => 'title', 'label' => 'Course', 'type' => 'text'],
            ['key' => 'timeSeconds', 'label' => 'Time spent', 'type' => 'duration'],
            ['key' => 'learningPathProgress', 'label' => 'Progress', 'type' => 'percent'],
            ['key' => 'score', 'label' => 'Score', 'type' => 'percent'],
        ];
        if ($theoreticalTimeEnabled) {
            $columns[] = ['key' => 'theoreticalTime', 'label' => 'Theoretical time', 'type' => 'text'];
        }
        if ($subscriptionColumnEnabled) {
            $columns[] = ['key' => 'subscribed', 'label' => 'Subscription', 'type' => 'boolean'];
        }
        $columns[] = ['key' => 'absences', 'label' => 'Absences', 'type' => 'text'];
        $columns[] = ['key' => 'gradebook', 'label' => 'Gradebooks', 'type' => 'text'];
        $columns[] = ['key' => 'details', 'label' => 'Details', 'type' => 'course-reporting-detail'];

        return $this->result(
            $filters,
            $selfProgress ? 'View my progress' : 'Learner details',
            $courseCount,
            [],
            $columns,
            $rows,
            $courseDetailSections,
            [
                'user' => [
                    'id' => (int) $user['id'],
                    'officialCode' => (string) $user['officialCode'],
                    'firstname' => (string) $user['firstname'],
                    'lastname' => (string) $user['lastname'],
                    'fullName' => $fullName,
                    'username' => (string) $user['username'],
                    'phone' => $targetUser instanceof User ? (string) ($targetUser->getPhone() ?? '') : '',
                    'timezone' => $showTimezone ? (string) ($user['timezone'] ?? '') : '',
                    'status' => $this->statusLabel((int) $user['status']),
                    'active' => 1 === (int) $user['active'],
                    'online' => $platformConnections['online'],
                    'pictureUrl' => $pictureUrl,
                    'firstLogin' => $platformConnections['firstLogin'],
                    'lastLogin' => $platformConnections['lastLogin'] ?? $user['lastLogin'],
                    ...($context->showEmailAddresses ? ['email' => (string) $user['email']] : []),
                ],
                'course' => $courseDetail,
                'subscriptions' => $subscriptionBlocks,
                'synthesis' => $this->getBooleanSetting($context, 'improve_tracking_in_mystudent_php')
                    && 0 === (int) $filters['courseId']
                    && null === $filters['subscriptionSessionId']
                    ? $this->getLearnerSynthesis($context, $userId, $rows, $subscriptionBlocks, $hasWideScope)
                    : null,
                'displayTheoreticalTime' => $theoreticalTimeEnabled,
                'classes' => $this->getLearnerClasses($userId, $context->accessUrlId),
                'messages' => $this->getBooleanSetting($context, 'private_messages_about_user')
                    && $context->currentUserId() !== $userId
                    ? $this->getMessagesAboutLearner($context, $userId)
                    : null,
                'bosses' => $this->getLearnerBosses($userId),
                'skills' => $skills,
                'skillTree' => $this->getLearnerSkillTree($context, $skills),
                'legal' => $legal,
                'learningCalendar' => $context->learningCalendarEnabled && null === $courseDetail
                    ? $this->getLearningCalendarStats($userId, $rows)
                    : null,
                'messageContacts' => $this->learnerMessageTracking->canTrack($context, $userId)
                    ? $this->learnerMessageTracking->getContacts($userId, (int) $filters['sessionId'])
                    : null,
                // As in the legacy page, everyone who follows the learner generates their general certificate.
                'canGenerateCertificate' => $context->isAdministrator || $context->currentUserId() !== $userId,
                'actions' => [
                    'canViewActivityReport' => $this->learnerActivityReport->canView($context, $userId),
                    'emailUrl' => $context->showEmailAddresses && '' !== (string) $user['email']
                        ? 'mailto:'.(string) $user['email']
                        : null,
                    'loginAsUrl' => $loginAsUrl,
                    'assignSkillUrl' => $canManageLearner ? '/skill/assign/'.$userId : null,
                    'canViewAttendances' => $canManageLearner,
                    'blogUrl' => $context->studentFollowUpEnabled && $canManageLearner
                        ? '/plugin/StudentFollowUp/posts.php?student_id='.$userId
                        : null,
                ],
                'totals' => [
                    'courses' => $subscribedCount,
                    'timeSeconds' => $totalTime,
                    'progress' => $subscribedCount > 0 ? round($progressSum / $subscribedCount, 2) : 0,
                ],
                'supportsKeyword' => false,
                'canExportCsv' => true,
                'canExportXlsx' => true,
            ],
        );
    }

    /**
     * Same figures as the legacy learner page: the faults in the attendance sheets and the score of the
     * gradebook root category, which only the legacy classes know how to compute.
     *
     * @return array{attendanceFaults: float, attendanceTotal: float, gradebookScore: float, gradebookMax: float}
     */
    private function getLearnerAttendanceAndGradebook(int $userId, int $courseId, int $sessionId): array
    {
        $result = ['attendanceFaults' => 0.0, 'attendanceTotal' => 0.0, 'gradebookScore' => 0.0, 'gradebookMax' => 0.0];
        $course = $this->courseRepository->find($courseId);
        if (!$course instanceof Course) {
            return $result;
        }
        $session = $sessionId > 0 ? $this->sessionRepository->find($sessionId) : null;

        $faults = (new Attendance())->get_faults_average_by_course($userId, $course, $session);
        if (!empty($faults['total'])) {
            $result['attendanceFaults'] = (float) $faults['faults'];
            $result['attendanceTotal'] = (float) $faults['total'];
        }

        $category = Category::load(null, null, $courseId, null, null, $sessionId)[0] ?? null;
        $score = $category instanceof Category ? $category->calc_score($userId, null, $courseId, $sessionId) : null;
        if (!empty($score[1])) {
            $result['gradebookScore'] = round((float) $score[0], 1);
            $result['gradebookMax'] = round((float) $score[1], 1);
        }

        return $result;
    }

    private function formatFraction(float $value, float $total): string
    {
        $percent = $total > 0 ? round($value * 100 / $total, 2) : 0;

        return \sprintf('%s/%s (%s%%)', $value, $total, $percent);
    }

    /**
     * The direct courses (session 0) then each session, with the totals the legacy page showed under each table.
     * The totals only count the courses the learner is subscribed to.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param int[]                            $managedSessionIds sessions whose subscriptions the user manages
     *
     * @return array<int, array<string, mixed>>
     */
    private function getLearnerSubscriptionBlocks(array $rows, array $managedSessionIds = []): array
    {
        $sumKeys = ['timeSeconds', 'learningPathProgress', 'score', 'attendanceFaults', 'attendanceTotal', 'gradebookScore', 'gradebookMax'];
        $blocks = [];
        foreach ($rows as $row) {
            $sessionId = (int) $row['sessionId'];
            if (!isset($blocks[$sessionId])) {
                $blocks[$sessionId] = [
                    'sessionId' => $sessionId,
                    'title' => $row['sessionTitle'],
                    'accessStartDate' => $row['sessionAccessStartDate'],
                    'accessEndDate' => $row['sessionAccessEndDate'],
                    'canManageSubscriptions' => \in_array($sessionId, $managedSessionIds, true),
                    'totals' => array_fill_keys($sumKeys, 0) + ['courses' => 0, 'theoreticalMinutes' => 0.0],
                ];
            }
            if (!($row['subscribed'] ?? true)) {
                continue;
            }

            $totals = $blocks[$sessionId]['totals'];
            $totals['courses']++;
            foreach ($sumKeys as $key) {
                $totals[$key] += $row[$key];
            }
            $totals['theoreticalMinutes'] += (float) ($row['theoreticalMinutes'] ?? 0);
            $blocks[$sessionId]['totals'] = $totals;
        }

        foreach ($blocks as $sessionId => $block) {
            $totals = $block['totals'];
            $courses = max(1, $totals['courses']);
            $totals['learningPathProgress'] = round($totals['learningPathProgress'] / $courses, 2);
            $totals['score'] = round($totals['score'] / $courses, 2);
            $totals['absences'] = $this->formatFraction((float) $totals['attendanceFaults'], (float) $totals['attendanceTotal']);
            $totals['gradebook'] = $this->formatFraction((float) $totals['gradebookScore'], (float) $totals['gradebookMax']);
            $totals['theoreticalTime'] = $this->formatMinutes($totals['theoreticalMinutes']);
            $blocks[$sessionId]['totals'] = $totals;
        }

        return array_values($blocks);
    }

    /**
     * The sessions where the learner is a student and whose subscriptions the current user may manage.
     *
     * @return int[]
     */
    private function getLearnerManagedSessionIds(int $userId, ?int $sessionFilter): array
    {
        if (0 === $sessionFilter) {
            return [];
        }

        $sql = 'SELECT DISTINCT session_id
                  FROM session_rel_user
                 WHERE user_id = :userId
                   AND relation_type = :student';
        $parameters = ['userId' => $userId, 'student' => Session::STUDENT];
        if (null !== $sessionFilter) {
            $sql .= ' AND session_id = :sessionId';
            $parameters['sessionId'] = $sessionFilter;
        }
        $sessionIds = $this->fetchIntegerColumn($sql, $parameters);

        return array_values(array_filter(
            $sessionIds,
            fn (int $sessionId): bool => $this->sessionAccessHelper->canManageId($sessionId),
        ));
    }

    /**
     * Adds the courses of the managed sessions that the learner is not subscribed to, with empty figures, and lists
     * the courses of those sessions in the order of the session.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param int[]                            $managedSessionIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function addUnsubscribedSessionCourses(int $userId, array $rows, array $managedSessionIds): array
    {
        if ([] === $managedSessionIds) {
            return $rows;
        }

        // A subscribed course that the user cannot see is in no row: it must not come back as not subscribed.
        $sessionCourses = $this->connection->fetchAllAssociative(
            'SELECT session_course.session_id AS sessionId,
                    course.id,
                    course.resource_node_id AS resourceNodeId,
                    course.code,
                    course.title,
                    session.title AS sessionTitle,
                    session.access_start_date AS sessionAccessStartDate,
                    session.access_end_date AS sessionAccessEndDate,
                    EXISTS (
                        SELECT 1
                          FROM session_rel_course_rel_user subscription
                         WHERE subscription.session_id = session_course.session_id
                           AND subscription.c_id = course.id
                           AND subscription.user_id = :userId
                    ) AS subscribed
               FROM session_rel_course session_course
               INNER JOIN course ON course.id = session_course.c_id
               INNER JOIN session ON session.id = session_course.session_id
              WHERE session_course.session_id IN (:sessionIds)
           ORDER BY session_course.session_id ASC, session_course.position ASC, course.title ASC',
            ['userId' => $userId, 'sessionIds' => $managedSessionIds],
            ['userId' => Types::INTEGER, 'sessionIds' => ArrayParameterType::INTEGER],
        );

        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row['sessionId']][(int) $row['id']] = $row;
        }
        $ordered = [];
        foreach ($sessionCourses as $course) {
            $sessionId = (int) $course['sessionId'];
            $courseId = (int) $course['id'];
            if (isset($groups[$sessionId][$courseId])) {
                $ordered[$sessionId][] = $groups[$sessionId][$courseId];

                continue;
            }
            if (1 === (int) $course['subscribed']) {
                continue;
            }
            $ordered[$sessionId][] = [
                'id' => $courseId,
                'resourceNodeId' => $course['resourceNodeId'],
                'code' => $course['code'],
                'title' => $course['title'],
                'sessionId' => $sessionId,
                'sessionTitle' => $course['sessionTitle'],
                'sessionAccessStartDate' => $course['sessionAccessStartDate'],
                'sessionAccessEndDate' => $course['sessionAccessEndDate'],
                'subscriptionProgress' => 0,
                'timeSeconds' => 0,
                'firstAccess' => null,
                'lastAccess' => null,
                'learningPathProgress' => 0,
                'score' => 0,
                'attempts' => 0,
                'assignments' => 0,
                'forumPosts' => 0,
                'subscribed' => false,
            ];
        }
        foreach ($ordered as $sessionId => $sessionRows) {
            $groups[$sessionId] = $sessionRows;
        }
        ksort($groups);

        return array_merge(...array_map('array_values', array_values($groups)));
    }

    /**
     * The "theoretical_time" course extra field, in minutes.
     *
     * @param int[] $courseIds
     *
     * @return array<int, float>
     */
    private function getTheoreticalMinutes(array $courseIds): array
    {
        if ([] === $courseIds) {
            return [];
        }

        $values = $this->connection->fetchAllKeyValue(
            'SELECT field_value.item_id, field_value.field_value
               FROM extra_field_values field_value
               INNER JOIN extra_field field ON field.id = field_value.field_id
              WHERE field.variable = :variable
                AND field.item_type = :itemType
                AND field_value.item_id IN (:courseIds)',
            ['variable' => 'theoretical_time', 'itemType' => ExtraField::COURSE_FIELD_TYPE, 'courseIds' => array_values(array_unique($courseIds))],
            ['itemType' => Types::INTEGER, 'courseIds' => ArrayParameterType::INTEGER],
        );

        $minutes = [];
        foreach ($values as $courseId => $value) {
            if (is_numeric($value)) {
                $minutes[(int) $courseId] = max(0.0, (float) $value);
            }
        }

        return $minutes;
    }

    private function formatMinutes(float $minutes): string
    {
        $minutes = (int) $minutes;

        return \sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * The "Synthesis" block of the legacy page (tracking.improve_tracking_in_mystudent_php): the progress in each
     * session, the time spent in courses last week with its connections, and the time spent in each of the 52 weeks
     * before the current one, the most recent first. A connection counts in a week when it starts and ends in it.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $subscriptionBlocks
     *
     * @return array<string, mixed>
     */
    private function getLearnerSynthesis(
        GlobalReportingContext $context,
        int $userId,
        array $rows,
        array $subscriptionBlocks,
        bool $hasWideScope,
    ): array {
        $sessions = [];
        foreach ($subscriptionBlocks as $block) {
            if ((int) $block['sessionId'] > 0) {
                $sessions[] = [
                    'sessionId' => (int) $block['sessionId'],
                    'title' => (string) $block['title'],
                    'progress' => (float) $block['totals']['learningPathProgress'],
                ];
            }
        }
        $averageProgress = [] === $sessions
            ? 0
            : round(array_sum(array_column($sessions, 'progress')) / \count($sessions), 2);

        $weeks = $this->getPreviousWeeks($context, 52);
        $connections = $this->getLearnerCourseConnections(
            $context,
            $userId,
            $weeks[\count($weeks) - 1]['startUtc'],
            $weeks[0]['endUtc'],
            $hasWideScope ? null : $rows,
        );
        $lastWeekConnections = [];
        foreach ($connections as $connection) {
            foreach ($weeks as $index => $week) {
                if ($connection['loginUtc'] < $week['startUtc'] || $connection['loginUtc'] > $week['endUtc']) {
                    continue;
                }
                if ($connection['logoutUtc'] <= $week['endUtc']) {
                    $weeks[$index]['timeSeconds'] += $connection['timeSeconds'];
                    if (0 === $index) {
                        $lastWeekConnections[] = $connection;
                    }
                }

                break;
            }
        }

        return [
            'averageProgress' => $averageProgress,
            'sessions' => $sessions,
            'lastWeek' => [
                'start' => $weeks[0]['start'],
                'end' => $weeks[0]['end'],
                'timeSeconds' => $weeks[0]['timeSeconds'],
                'connections' => array_map(
                    static fn (array $connection): array => array_diff_key($connection, ['loginUtc' => 0, 'logoutUtc' => 0]),
                    $lastWeekConnections,
                ),
            ],
            'weeks' => array_map(
                static fn (array $week): array => ['label' => $week['label'], 'timeSeconds' => $week['timeSeconds']],
                $weeks,
            ),
        ];
    }

    /**
     * The connections of last week, for the export of the "Time spent in courses last week" detail.
     *
     * @param array<string, mixed>             $user
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed>             $filters
     *
     * @return array<string, mixed>
     */
    private function getLearnerTimeReport(
        GlobalReportingContext $context,
        array $user,
        array $rows,
        bool $hasWideScope,
        array $filters,
    ): array {
        if (!$this->getBooleanSetting($context, 'improve_tracking_in_mystudent_php')) {
            throw new AccessDeniedHttpException('The time report is disabled.');
        }

        $week = $this->getPreviousWeeks($context, 1)[0];
        $items = [];
        foreach ($this->getLearnerCourseConnections(
            $context,
            (int) $user['id'],
            $week['startUtc'],
            $week['endUtc'],
            $hasWideScope ? null : $rows,
        ) as $connection) {
            $items[] = [
                'lastname' => (string) $user['lastname'],
                'firstname' => (string) $user['firstname'],
            ] + $connection;
        }

        return $this->result(
            $filters,
            'Time report',
            \count($items),
            [],
            [
                ['key' => 'lastname', 'label' => 'Last name', 'type' => 'text'],
                ['key' => 'firstname', 'label' => 'First name', 'type' => 'text'],
                ['key' => 'sessionTitle', 'label' => 'Session name', 'type' => 'text'],
                ['key' => 'courseTitle', 'label' => 'Course name', 'type' => 'text'],
                ['key' => 'loginDate', 'label' => 'Starting access date', 'type' => 'text'],
                ['key' => 'logoutDate', 'label' => 'Ending access date', 'type' => 'text'],
                ['key' => 'timeSeconds', 'label' => 'Time spent', 'type' => 'duration'],
            ],
            $items,
            [],
            ['canExportCsv' => true, 'canExportXlsx' => true],
        );
    }

    /**
     * The weeks (Monday to Sunday, in the time zone of the current user) before the current one, the most recent
     * first, with their limits in UTC.
     *
     * @return array<int, array{label: string, start: string, end: string, startUtc: string, endUtc: string, timeSeconds: int}>
     */
    private function getPreviousWeeks(GlobalReportingContext $context, int $count): array
    {
        $utc = new DateTimeZone('UTC');
        $currentMonday = new DateTimeImmutable('monday this week', $this->getViewerTimezone($context));
        $weeks = [];
        for ($i = 1; $i <= $count; $i++) {
            $start = $currentMonday->modify('-'.$i.' week');
            $end = $start->modify('+6 days')->setTime(23, 59, 59);
            $weeks[] = [
                // The ISO year, which differs from the calendar year in the first and last days of a year.
                'label' => $start->format('o - W'),
                'start' => $start->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
                'startUtc' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
                'endUtc' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
                'timeSeconds' => 0,
            ];
        }

        return $weeks;
    }

    /**
     * The course connections of a learner that start and end between two UTC dates, oldest first. Without wide scope,
     * only the connections in the courses and sessions of $scopeRows count.
     *
     * @param array<int, array<string, mixed>>|null $scopeRows
     *
     * @return array<int, array{sessionId: int, courseId: int, sessionTitle: string, courseTitle: string, loginUtc: string, logoutUtc: string, loginDate: string, logoutDate: string, timeSeconds: int}>
     */
    private function getLearnerCourseConnections(
        GlobalReportingContext $context,
        int $userId,
        string $startUtc,
        string $endUtc,
        ?array $scopeRows,
    ): array {
        $scope = null;
        if (null !== $scopeRows) {
            $scope = [];
            foreach ($scopeRows as $row) {
                if ($row['subscribed'] ?? true) {
                    $scope[(int) $row['sessionId']][(int) $row['id']] = true;
                }
            }
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT COALESCE(access.session_id, 0) AS sessionId,
                    access.c_id AS courseId,
                    COALESCE(session.title, \'\') AS sessionTitle,
                    course.title AS courseTitle,
                    access.login_course_date AS loginUtc,
                    access.logout_course_date AS logoutUtc,
                    '.$this->sessionTimeLimit->sql('access.login_course_date', 'access.logout_course_date').' AS timeSeconds
               FROM track_e_course_access access
               INNER JOIN course ON course.id = access.c_id
               LEFT JOIN session ON session.id = access.session_id
              WHERE access.user_id = :userId
                AND access.login_course_date >= :startUtc
                AND access.login_course_date <= :endUtc
                AND access.logout_course_date IS NOT NULL
                AND access.logout_course_date >= access.login_course_date
                AND access.logout_course_date <= :endUtc
           ORDER BY access.login_course_date ASC',
            ['userId' => $userId, 'startUtc' => $startUtc, 'endUtc' => $endUtc],
            ['userId' => Types::INTEGER],
        );

        $timezone = $this->getViewerTimezone($context);
        $connections = [];
        foreach ($rows as $row) {
            $sessionId = (int) $row['sessionId'];
            $courseId = (int) $row['courseId'];
            if (null !== $scope && !isset($scope[$sessionId][$courseId])) {
                continue;
            }
            $connections[] = [
                'sessionId' => $sessionId,
                'courseId' => $courseId,
                'sessionTitle' => (string) $row['sessionTitle'],
                'courseTitle' => (string) $row['courseTitle'],
                'loginUtc' => (string) $row['loginUtc'],
                'logoutUtc' => (string) $row['logoutUtc'],
                'loginDate' => $this->toLocalDate((string) $row['loginUtc'], $timezone),
                'logoutDate' => $this->toLocalDate((string) $row['logoutUtc'], $timezone),
                'timeSeconds' => max(0, (int) $row['timeSeconds']),
            ];
        }

        return $connections;
    }

    /**
     * The time zone of the current user, or the platform one, as the legacy api_get_timezone().
     */
    private function getViewerTimezone(GlobalReportingContext $context): DateTimeZone
    {
        $timezone = trim($this->getSettingValue($context, 'timezone') ?? '');
        $userTimezone = trim((string) $context->currentUser->getTimezone());
        if ('' !== $userTimezone && $this->getBooleanSetting($context, 'use_users_timezone')) {
            $timezone = $userTimezone;
        }

        try {
            return new DateTimeZone('' !== $timezone ? $timezone : date_default_timezone_get());
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    private function toLocalDate(string $utcDate, DateTimeZone $timezone): string
    {
        return (new DateTimeImmutable($utcDate, new DateTimeZone('UTC')))->setTimezone($timezone)->format('Y-m-d H:i:s');
    }

    /**
     * The days of the learner in the calendar of the LearningCalendar plugin.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array{figures: list<array{label: string, value: int}>, points: list<array{string, int}>}|null
     */
    private function getLearningCalendarStats(int $userId, array $rows): ?array
    {
        $plugin = $this->pluginHelper->loadLegacyPlugin('LearningCalendar');
        if (!$plugin instanceof LearningCalendarPlugin) {
            return null;
        }

        $courseIds = [];
        foreach ($rows as $row) {
            if ($row['subscribed']) {
                $courseIds[(int) $row['sessionId']][] = (int) $row['id'];
            }
        }
        $stats = $plugin->getUserStats($userId, $courseIds);
        $figures = [['label' => $plugin->get_lang('NumberDaysAccumulatedInCalendar'), 'value' => (int) $stats['user_event_count']]];
        if ([] !== $courseIds) {
            $figures[] = ['label' => $plugin->get_lang('NumberDaysAccumulatedInLp'), 'value' => (int) $stats['completed']];
            $figures[] = ['label' => $plugin->get_lang('NumberDaysInRetard'), 'value' => (int) $stats['completed'] - (int) $stats['user_event_count']];
        }

        return [
            'figures' => array_map(
                static fn (array $figure): array => ['label' => rtrim($figure['label'], ': '), 'value' => $figure['value']],
                $figures,
            ),
            'points' => array_map(
                static fn (array $point): array => [substr((string) $point[0], 0, 10), (int) $point[1]],
                $plugin->getControlPointsToPlot($userId),
            ),
        ];
    }

    /**
     * The follow-up messages written about the learner (MESSAGE_TYPE_CONVERSATION, addressed to them).
     *
     * @return array<int, array<string, mixed>>
     */
    private function getMessagesAboutLearner(GlobalReportingContext $context, int $userId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT message.id,
                    message.title,
                    message.content,
                    message.send_date AS sendDate,
                    sender.id AS senderId,
                    sender.firstname AS senderFirstname,
                    sender.lastname AS senderLastname,
                    sender.username AS senderUsername
               FROM message
               INNER JOIN message_rel_user receiver
                   ON receiver.message_id = message.id
                  AND receiver.user_id = :userId
                  AND receiver.receiver_type = :receiverType
               LEFT JOIN user sender ON sender.id = message.user_sender_id
              WHERE message.msg_type = :messageType
                AND message.status <> :deletedStatus
           ORDER BY message.send_date ASC, message.id ASC',
            [
                'userId' => $userId,
                'receiverType' => MessageRelUser::TYPE_TO,
                'messageType' => Message::MESSAGE_TYPE_CONVERSATION,
                'deletedStatus' => Message::MESSAGE_STATUS_DELETED,
            ],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'content' => (string) $row['content'],
                'sendDate' => (string) $row['sendDate'],
                'sender' => [
                    'fullName' => trim((string) $row['senderFirstname'].' '.(string) $row['senderLastname']),
                    'username' => (string) $row['senderUsername'],
                ],
                'canDelete' => (int) $row['senderId'] === $context->currentUserId(),
            ],
            $rows,
        );
    }

    /**
     * @return string[]
     */
    private function getLearnerClasses(int $userId, int $accessUrlId): array
    {
        if (!$this->hasTables(['usergroup', 'usergroup_rel_user', 'access_url_rel_usergroup'])) {
            return [];
        }

        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT usergroup.title
               FROM usergroup_rel_user relation
               INNER JOIN usergroup ON usergroup.id = relation.usergroup_id
               INNER JOIN access_url_rel_usergroup url_relation ON url_relation.usergroup_id = usergroup.id
              WHERE relation.user_id = :userId
                AND url_relation.access_url_id = :accessUrlId
                AND usergroup.group_type = :classType
           ORDER BY usergroup.title',
            [
                'userId' => $userId,
                'accessUrlId' => $accessUrlId,
                'classType' => Usergroup::NORMAL_CLASS,
            ],
        ));
    }

    /**
     * @return array{firstLogin: ?string, lastLogin: ?string, online: bool}
     */
    private function getLearnerPlatformConnections(int $userId, int $accessUrlId): array
    {
        $connections = $this->connection->fetchAssociative(
            'SELECT MIN(login_date) AS firstLogin,
                    MAX(COALESCE(logout_date, login_date)) AS lastLogin
               FROM track_e_login
              WHERE login_user_id = :userId
                AND (access_url_id = :accessUrlId OR access_url_id IS NULL)',
            ['userId' => $userId, 'accessUrlId' => $accessUrlId],
            ['userId' => Types::INTEGER, 'accessUrlId' => Types::INTEGER],
        );
        $online = false;
        if ($this->hasTables(['track_e_online'])) {
            $online = (int) $this->connection->fetchOne(
                'SELECT COUNT(*)
                   FROM track_e_online
                  WHERE login_user_id = :userId
                    AND access_url_id = :accessUrlId
                    AND login_date >= :since',
                ['userId' => $userId, 'accessUrlId' => $accessUrlId, 'since' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-5 minutes')->format('Y-m-d H:i:s')],
                ['userId' => Types::INTEGER, 'accessUrlId' => Types::INTEGER, 'since' => Types::STRING],
            ) > 0;
        }

        $firstLogin = false === $connections || null === ($connections['firstLogin'] ?? null)
            ? null
            : (string) $connections['firstLogin'];
        $lastLogin = false === $connections || null === ($connections['lastLogin'] ?? null)
            ? null
            : (string) $connections['lastLogin'];

        return [
            'firstLogin' => $firstLogin,
            'lastLogin' => $lastLogin,
            'online' => $online,
        ];
    }

    /**
     * @return array<int, array{id: int, fullName: string, username: string}>
     */
    private function getLearnerBosses(int $userId): array
    {
        if (!$this->hasTables(['user_rel_user'])) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT boss.id, boss.firstname, boss.lastname, boss.username
               FROM user_rel_user relation_table
               INNER JOIN user boss ON boss.id = relation_table.friend_user_id
              WHERE relation_table.user_id = :userId
                AND relation_table.relation_type = :relationType
           ORDER BY boss.lastname, boss.firstname, boss.id',
            [
                'userId' => $userId,
                'relationType' => UserRelUser::USER_RELATION_TYPE_BOSS,
            ],
            [
                'userId' => Types::INTEGER,
                'relationType' => Types::INTEGER,
            ],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'fullName' => trim((string) $row['firstname'].' '.(string) $row['lastname']),
                'username' => (string) $row['username'],
            ],
            $rows,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getLearnerSkills(GlobalReportingContext $context, int $userId): array
    {
        $isOwnProfile = $context->currentUserId() === $userId;
        $canViewSkills = $isOwnProfile
            || $context->isAdministrator
            || $context->isHumanResourcesManager
            || $context->isStudentBoss
            || $context->allowTeacherAccessStudentSkills;
        if (!$canViewSkills) {
            return [];
        }

        if (
            !$this->hasTables(['skill', 'skill_rel_user'])
            || !$this->hasColumns('skill_rel_user', ['user_id', 'skill_id'])
        ) {
            return [];
        }

        $relationStatusCondition = $this->hasColumns('skill_rel_user', ['status'])
            ? ' AND relation_table.status = 1'
            : '';

        // A skill without a portal (access_url_id 0, e.g. migrated from 1.11) belongs to every portal,
        // as in main/my_space/myStudents.php, which does not filter skills by portal at all.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT skill.id,
                    skill.title,
                    skill.short_code AS shortCode,
                    skill.icon
               FROM skill_rel_user relation_table
               INNER JOIN skill ON skill.id = relation_table.skill_id
              WHERE relation_table.user_id = :userId
                AND skill.access_url_id IN (0, :accessUrlId)
                AND skill.status = 1'.$relationStatusCondition.'
           ORDER BY skill.title, skill.id',
            ['userId' => $userId, 'accessUrlId' => $context->accessUrlId],
            ['userId' => Types::INTEGER, 'accessUrlId' => Types::INTEGER],
        );

        if ([] === $rows) {
            return [];
        }

        $badgeUrls = $this->getSkillBadgeUrls(array_map(static fn (array $row): int => (int) $row['id'], $rows));
        foreach ($rows as &$row) {
            $row['image'] = $badgeUrls[(int) $row['id']] ?? self::SKILL_DEFAULT_BADGE;
        }
        unset($row);

        return $rows;
    }

    /**
     * The acquired skills inside the skill tree, as SkillModel::getUserSkillsTable() draws them on
     * main/my_space/myStudents.php: every ancestor up to the root is shown, faded when not acquired.
     * Null when skill.skill_levels_names is empty, where the legacy page lists the acquired skills only.
     *
     * @param array<int, array<string, mixed>> $acquiredSkills
     *
     * @return array{mode: string, nodes: list<array<string, mixed>>}|null
     */
    public function getLearnerSkillTree(GlobalReportingContext $context, array $acquiredSkills): ?array
    {
        if ([] === $acquiredSkills || !$this->hasSkillLevelsNames($context) || !$this->hasTables(['skill_rel_skill'])) {
            return null;
        }

        // As SkillRelSkillModel::getSkillParents(), the first relation of a skill names its parent.
        $parentBySkill = [];
        $relations = $this->connection->fetchAllAssociative(
            'SELECT skill_id, parent_id FROM skill_rel_skill ORDER BY id'
        );
        foreach ($relations as $relation) {
            $parentBySkill[(int) $relation['skill_id']] ??= (int) $relation['parent_id'];
        }

        $acquiredIds = array_flip(array_map(static fn (array $skill): int => (int) $skill['id'], $acquiredSkills));
        $childrenByParent = [];
        $nodeIds = [];
        foreach (array_keys($acquiredIds) as $skillId) {
            $currentId = $skillId;
            while (self::SKILL_ROOT_ID !== $currentId && !isset($nodeIds[$currentId])) {
                $nodeIds[$currentId] = true;
                $parentId = $parentBySkill[$currentId] ?? 0;
                // A skill outside the tree hangs from the root, so that an acquired skill is never hidden.
                $parentId = $parentId > 0 ? $parentId : self::SKILL_ROOT_ID;
                $childrenByParent[$parentId][$currentId] = true;
                $currentId = $parentId;
            }
        }

        $skillRows = $this->connection->fetchAllAssociative(
            'SELECT id, title, short_code AS shortCode FROM skill WHERE id IN (:ids)',
            ['ids' => array_keys($nodeIds)],
            ['ids' => ArrayParameterType::INTEGER],
        );
        $skillsById = array_column($skillRows, null, 'id');
        $badgeUrls = $this->getSkillBadgeUrls(array_keys($nodeIds));

        $buildNodes = function (int $parentId) use (&$buildNodes, $childrenByParent, $skillsById, $acquiredIds, $badgeUrls): array {
            $nodes = [];
            foreach (array_keys($childrenByParent[$parentId] ?? []) as $skillId) {
                $nodes[] = [
                    'id' => $skillId,
                    'title' => (string) ($skillsById[$skillId]['title'] ?? ''),
                    'shortCode' => (string) ($skillsById[$skillId]['shortCode'] ?? ''),
                    'image' => $badgeUrls[$skillId] ?? self::SKILL_DEFAULT_BADGE,
                    'acquired' => isset($acquiredIds[$skillId]),
                    'children' => $buildNodes($skillId),
                ];
            }
            usort($nodes, static fn (array $a, array $b): int => [$a['title'], $a['id']] <=> [$b['title'], $b['id']]);

            return $nodes;
        };

        return [
            'mode' => $this->getBooleanSetting($context, 'skills_hierarchical_view_in_user_tracking')
                ? 'hierarchical'
                : 'categories',
            'nodes' => $buildNodes(self::SKILL_ROOT_ID),
        ];
    }

    /**
     * Mirrors api_get_setting('skill.skill_levels_names', true) being empty in SkillModel::getUserSkillsTable().
     */
    private function hasSkillLevelsNames(GlobalReportingContext $context): bool
    {
        $value = trim((string) $this->getSettingValue($context, 'skill_levels_names'));
        if ('' === $value) {
            return false;
        }

        $decoded = json_decode($value, true);

        return !\is_array($decoded) || [] !== $decoded;
    }

    /**
     * @param int[] $skillIds
     *
     * @return array<int, string> badge URL by skill id, for the skills that have one
     */
    private function getSkillBadgeUrls(array $skillIds): array
    {
        if ([] === $skillIds) {
            return [];
        }

        $skills = $this->skillRepository->createQueryBuilder('skill')
            ->leftJoin('skill.asset', 'asset')
            ->addSelect('asset')
            ->where('skill.id IN (:ids)')
            ->setParameter('ids', array_values(array_unique($skillIds)))
            ->getQuery()
            ->getResult()
        ;

        $badgeUrls = [];
        foreach ($skills as $skill) {
            if (!$skill instanceof Skill) {
                continue;
            }

            $asset = $skill->getAsset();
            if (null !== $asset && $this->assetRepository->assetFileExists($asset)) {
                $badgeUrls[(int) $skill->getId()] = $this->assetRepository->getAssetUrl($asset);
            }
        }

        return $badgeUrls;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getLearnerLegalData(
        GlobalReportingContext $context,
        int $userId,
        bool $canManageLearner,
    ): ?array {
        if (!$this->getBooleanSetting($context, 'allow_terms_conditions')) {
            return null;
        }

        $value = '';
        if (
            $this->hasTables(['extra_field', 'extra_field_values'])
            && $this->hasColumns('extra_field_values', ['field_id', 'item_id'])
        ) {
            $valueColumn = '';
            if ($this->hasColumns('extra_field_values', ['field_value'])) {
                $valueColumn = 'field_value';
            } elseif ($this->hasColumns('extra_field_values', ['value'])) {
                $valueColumn = 'value';
            }

            if ('' !== $valueColumn) {
                $value = (string) ($this->connection->fetchOne(
                    'SELECT values_table.'.$valueColumn.'
                       FROM extra_field_values values_table
                       INNER JOIN extra_field field ON field.id = values_table.field_id
                      WHERE values_table.item_id = :userId
                        AND field.item_type = 1
                        AND field.variable = :variable
                   ORDER BY values_table.id DESC
                      LIMIT 1',
                    ['userId' => $userId, 'variable' => 'legal_accept'],
                    ['userId' => Types::INTEGER],
                ) ?: '');
            }
        }

        $acceptedAt = null;
        if ('' !== $value) {
            $parts = explode(':', $value, 3);
            $acceptedAt = $parts[2] ?? null;
            // Stored as a Unix timestamp; sent in UTC like the other dates of the report.
            if (null !== $acceptedAt && ctype_digit($acceptedAt)) {
                $acceptedAt = gmdate('Y-m-d H:i:s', (int) $acceptedAt);
            }
        }
        $accepted = '' !== $value;

        return [
            'accepted' => $accepted,
            'acceptedAt' => $acceptedAt,
            'canManage' => $canManageLearner,
            'actionLabel' => $accepted ? 'Delete legal agreement' : 'Send legal agreement',
            // POST target of LegalAgreementController, with its CSRF token.
            'actionUrl' => $canManageLearner
                ? '/legal-agreement/'.$userId.'/'.($accepted ? 'delete' : 'send')
                : null,
            'csrfToken' => $canManageLearner
                ? $this->csrfTokenManager->getToken(LegalAgreementController::CSRF_INTENT)->getValue()
                : null,
        ];
    }

    private function isCurrentUserBossOf(int $bossId, int $studentId): bool
    {
        if (!$this->hasTables(['user_rel_user'])) {
            return false;
        }

        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*)
               FROM user_rel_user
              WHERE user_id = :studentId
                AND friend_user_id = :bossId
                AND relation_type = :relationType',
            [
                'studentId' => $studentId,
                'bossId' => $bossId,
                'relationType' => UserRelUser::USER_RELATION_TYPE_BOSS,
            ],
            [
                'studentId' => Types::INTEGER,
                'bossId' => Types::INTEGER,
                'relationType' => Types::INTEGER,
            ],
        ) > 0;
    }

    private function getBooleanSetting(GlobalReportingContext $context, string $variable): bool
    {
        $value = $this->getSettingValue($context, $variable);
        if (null === $value) {
            return false;
        }

        return \in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function getSettingValue(GlobalReportingContext $context, string $variable): ?string
    {
        if (!$this->hasTables(['settings'])) {
            return null;
        }

        $value = $this->connection->fetchOne(
            'SELECT selected_value
               FROM settings
              WHERE variable = :variable
                AND (access_url = :accessUrlId OR access_url IS NULL)
           ORDER BY CASE WHEN access_url = :accessUrlId THEN 0 ELSE 1 END, id DESC
              LIMIT 1',
            ['variable' => $variable, 'accessUrlId' => $context->accessUrlId],
            ['accessUrlId' => Types::INTEGER],
        );

        return false === $value || null === $value ? null : (string) $value;
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, float>
     */
    private function learningPathProgressByCourse(int $userId, array $courseIds, int $sessionId): array
    {
        if ([] === $courseIds || !$this->hasTables(['c_lp', 'resource_link', 'c_lp_view'])) {
            return [];
        }

        $sessionFilter = $sessionId > 0
            ? '(resource_link.session_id IS NULL OR resource_link.session_id = 0 OR resource_link.session_id = :sessionId)'
            : '(resource_link.session_id IS NULL OR resource_link.session_id = 0)';
        $rows = $this->connection->fetchAllAssociative(
            'SELECT course_lps.courseId,
                    ROUND(
                        SUM(COALESCE(user_view.progress, 0)) / NULLIF(COUNT(course_lps.learningPathId), 0),
                        1
                    ) AS progress
               FROM (
                    SELECT DISTINCT resource_link.c_id AS courseId, learning_path.iid AS learningPathId
                      FROM c_lp learning_path
                      INNER JOIN resource_link ON resource_link.resource_node_id = learning_path.resource_node_id
                     WHERE resource_link.c_id IN (:courseIds)
                       AND resource_link.deleted_at IS NULL
                       AND '.$sessionFilter.'
               ) course_lps
               LEFT JOIN (
                    SELECT view.c_id AS courseId, view.lp_id AS learningPathId, MAX(view.progress) AS progress
                      FROM c_lp_view view
                     WHERE view.user_id = :userId
                       AND COALESCE(view.session_id, 0) = :sessionId
                       AND view.c_id IN (:courseIds)
                  GROUP BY view.c_id, view.lp_id
               ) user_view
                 ON user_view.courseId = course_lps.courseId
                AND user_view.learningPathId = course_lps.learningPathId
           GROUP BY course_lps.courseId',
            [
                'courseIds' => $courseIds,
                'userId' => $userId,
                'sessionId' => $sessionId,
            ],
            [
                'courseIds' => ArrayParameterType::INTEGER,
                'userId' => Types::INTEGER,
                'sessionId' => Types::INTEGER,
            ],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['courseId']] = round((float) ($row['progress'] ?? 0), 1);
        }

        return $result;
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, float|null>
     */
    private function learningPathScoreByCourse(int $userId, array $courseIds, int $sessionId): array
    {
        if ([] === $courseIds || !$this->hasTables(['c_lp_view', 'c_lp_item_view', 'c_lp_item'])) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT selected_view.c_id AS courseId,
                    CASE
                        WHEN SUM(CAST(item_view.max_score AS DECIMAL(18, 4))) > 0
                        THEN 100 * SUM(item_view.score) / SUM(CAST(item_view.max_score AS DECIMAL(18, 4)))
                        ELSE NULL
                    END AS score
               FROM c_lp_view selected_view
               INNER JOIN (
                    SELECT c_id, lp_id, MAX(view_count) AS latestViewCount
                      FROM c_lp_view
                     WHERE user_id = :userId
                       AND COALESCE(session_id, 0) = :sessionId
                       AND c_id IN (:courseIds)
                  GROUP BY c_id, lp_id
               ) latest_view
                 ON latest_view.c_id = selected_view.c_id
                AND latest_view.lp_id = selected_view.lp_id
                AND latest_view.latestViewCount = selected_view.view_count
               INNER JOIN c_lp_item_view item_view ON item_view.lp_view_id = selected_view.iid
               INNER JOIN c_lp_item item ON item.iid = item_view.lp_item_id AND item.lp_id = selected_view.lp_id
              WHERE item.item_type IN (\'quiz\', \'sco\', \'toolbox\')
                AND selected_view.user_id = :userId
                AND COALESCE(selected_view.session_id, 0) = :sessionId
                AND selected_view.c_id IN (:courseIds)
           GROUP BY selected_view.c_id',
            [
                'courseIds' => $courseIds,
                'userId' => $userId,
                'sessionId' => $sessionId,
            ],
            [
                'courseIds' => ArrayParameterType::INTEGER,
                'userId' => Types::INTEGER,
                'sessionId' => Types::INTEGER,
            ],
        );

        $result = [];
        foreach ($rows as $row) {
            $courseId = (int) $row['courseId'];
            $result[$courseId] = null === $row['score'] ? null : round((float) $row['score'], 2);
        }

        return $result;
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, float|null>
     */
    private function outsideLearningPathScoreByCourse(int $userId, array $courseIds, int $sessionId): array
    {
        if (
            [] === $courseIds
            || !$this->hasTables(['c_quiz', 'resource_link', 'track_e_exercises'])
            || !$this->hasColumns('track_e_exercises', ['orig_lp_id'])
        ) {
            return [];
        }

        $sessionFilter = $sessionId > 0
            ? '(resource_link.session_id IS NULL OR resource_link.session_id = 0 OR resource_link.session_id = :sessionId)'
            : '(resource_link.session_id IS NULL OR resource_link.session_id = 0)';
        $rows = $this->connection->fetchAllAssociative(
            'SELECT course_quizzes.courseId,
                    ROUND(CAST(AVG(COALESCE(best_attempt.bestScore, 0)) AS DECIMAL(20, 4)), 2) AS score
               FROM (
                    SELECT DISTINCT resource_link.c_id AS courseId, quiz.iid AS quizId
                      FROM c_quiz quiz
                      INNER JOIN resource_link ON resource_link.resource_node_id = quiz.resource_node_id
                     WHERE resource_link.c_id IN (:courseIds)
                       AND resource_link.deleted_at IS NULL
                       AND '.$sessionFilter.'
               ) course_quizzes
               LEFT JOIN (
                    SELECT attempt.c_id AS courseId,
                           attempt.exe_exo_id AS quizId,
                           MAX(
                               CASE
                                   WHEN attempt.max_score > 0
                                   THEN attempt.score * 100 / attempt.max_score
                                   ELSE 0
                               END
                           ) AS bestScore
                      FROM track_e_exercises attempt
                     WHERE attempt.exe_user_id = :userId
                       AND COALESCE(attempt.session_id, 0) = :sessionId
                       AND COALESCE(attempt.orig_lp_id, 0) = 0
                       AND attempt.c_id IN (:courseIds)
                  GROUP BY attempt.c_id, attempt.exe_exo_id
               ) best_attempt
                 ON best_attempt.courseId = course_quizzes.courseId
                AND best_attempt.quizId = course_quizzes.quizId
           GROUP BY course_quizzes.courseId',
            [
                'courseIds' => $courseIds,
                'userId' => $userId,
                'sessionId' => $sessionId,
            ],
            [
                'courseIds' => ArrayParameterType::INTEGER,
                'userId' => Types::INTEGER,
                'sessionId' => Types::INTEGER,
            ],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['courseId']] = null === $row['score'] ? null : round((float) $row['score'], 2);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $courseRow
     *
     * @return array<string, mixed>
     */
    private function getLearnerCourseDetailMeta(
        GlobalReportingContext $context,
        int $userId,
        array $courseRow,
    ): array {
        $courseId = (int) $courseRow['id'];
        $sessionId = (int) $courseRow['sessionId'];
        $links = 0;
        if ($this->hasTables(['track_e_links'])) {
            $links = (int) $this->connection->fetchOne(
                'SELECT COUNT(*)
                   FROM track_e_links
                  WHERE links_user_id = :userId
                    AND c_id = :courseId
                    AND COALESCE(session_id, 0) = :sessionId',
                [
                    'userId' => $userId,
                    'courseId' => $courseId,
                    'sessionId' => $sessionId,
                ],
                [
                    'userId' => Types::INTEGER,
                    'courseId' => Types::INTEGER,
                    'sessionId' => Types::INTEGER,
                ],
            );
        }

        $documents = 0;
        if (
            $this->hasTables(['track_e_downloads', 'resource_link'])
            && $this->hasColumns('track_e_downloads', ['down_user_id', 'resource_link_id'])
        ) {
            $sessionCondition = $sessionId > 0 ? ' AND resource_link.session_id = :sessionId' : '';
            $parameters = [
                'userId' => $userId,
                'courseId' => $courseId,
            ];
            $types = [
                'userId' => Types::INTEGER,
                'courseId' => Types::INTEGER,
            ];
            if ($sessionId > 0) {
                $parameters['sessionId'] = $sessionId;
                $types['sessionId'] = Types::INTEGER;
            }
            $documents = (int) $this->connection->fetchOne(
                'SELECT COUNT(*)
                   FROM track_e_downloads download
                   INNER JOIN resource_link ON resource_link.id = download.resource_link_id
                  WHERE download.down_user_id = :userId
                    AND resource_link.c_id = :courseId
                    AND resource_link.deleted_at IS NULL'.$sessionCondition,
                $parameters,
                $types,
            );
        }

        $uploadedDocuments = 0;
        if (
            $this->hasTables(['c_document', 'resource_link'])
            && $this->hasColumns('resource_link', ['user_id'])
            && $this->hasColumns('c_document', ['filetype'])
        ) {
            $sessionCondition = $sessionId > 0
                ? ' AND resource_link.session_id = :sessionId'
                : ' AND (resource_link.session_id IS NULL OR resource_link.session_id = 0)';
            $parameters = [
                'userId' => $userId,
                'courseId' => $courseId,
                'fileType' => 'file',
            ];
            $types = [
                'userId' => Types::INTEGER,
                'courseId' => Types::INTEGER,
            ];
            if ($sessionId > 0) {
                $parameters['sessionId'] = $sessionId;
                $types['sessionId'] = Types::INTEGER;
            }
            $uploadedDocuments = (int) $this->connection->fetchOne(
                'SELECT COUNT(DISTINCT document.iid)
                   FROM c_document document
                   INNER JOIN resource_link ON resource_link.resource_node_id = document.resource_node_id
                  WHERE resource_link.user_id = :userId
                    AND resource_link.c_id = :courseId
                    AND resource_link.deleted_at IS NULL
                    AND document.filetype = :fileType'.$sessionCondition,
                $parameters,
                $types,
            );
        }

        $chatLastConnection = null;
        if (
            $this->hasTables(['track_e_lastaccess'])
            && $this->hasColumns(
                'track_e_lastaccess',
                ['access_tool', 'access_user_id', 'c_id', 'session_id', 'access_date'],
            )
        ) {
            $chatLastConnection = $this->connection->fetchOne(
                'SELECT access_date
                   FROM track_e_lastaccess
                  WHERE access_tool = :tool
                    AND access_user_id = :userId
                    AND c_id = :courseId
                    AND COALESCE(session_id, 0) = :sessionId
               ORDER BY access_date DESC
                  LIMIT 1',
                [
                    'tool' => 'chat',
                    'userId' => $userId,
                    'courseId' => $courseId,
                    'sessionId' => $sessionId,
                ],
                [
                    'userId' => Types::INTEGER,
                    'courseId' => Types::INTEGER,
                    'sessionId' => Types::INTEGER,
                ],
            );
            $chatLastConnection = false === $chatLastConnection ? null : (string) $chatLastConnection;
        }

        $accessDates = 0;
        if ($this->hasTables(['track_e_course_access'])) {
            $accessDates = (int) $this->connection->fetchOne(
                'SELECT COUNT(*)
                   FROM track_e_course_access
                  WHERE user_id = :userId
                    AND c_id = :courseId
                    AND COALESCE(session_id, 0) = :sessionId',
                [
                    'userId' => $userId,
                    'courseId' => $courseId,
                    'sessionId' => $sessionId,
                ],
                [
                    'userId' => Types::INTEGER,
                    'courseId' => Types::INTEGER,
                    'sessionId' => Types::INTEGER,
                ],
            );
        }

        return [
            'id' => $courseId,
            'resourceNodeId' => (int) ($courseRow['resourceNodeId'] ?? 0),
            'code' => (string) $courseRow['code'],
            'title' => (string) $courseRow['title'],
            'sessionId' => $sessionId,
            'timeSeconds' => (int) $courseRow['timeSeconds'],
            'progress' => round((float) $courseRow['learningPathProgress'], 2),
            'score' => round((float) $courseRow['score'], 2),
            'firstAccess' => $courseRow['firstAccess'],
            'lastAccess' => $courseRow['lastAccess'],
            'tools' => [
                'links' => $links,
                'documents' => $documents,
                'assignments' => (int) $courseRow['assignments'],
                'forumPosts' => (int) $courseRow['forumPosts'],
                'uploadedDocuments' => $uploadedDocuments,
                'chatLastConnection' => $chatLastConnection,
                'accessDates' => $accessDates,
            ],
            'actions' => [
                'courseReportingUrl' => '/resources/course-reporting/?'.http_build_query([
                    'cid' => $courseId,
                    'sid' => $sessionId,
                    'gid' => 0,
                ]),
                'courseLearningPathsUrl' => '/resources/course-reporting/learning-paths?'.http_build_query([
                    'cid' => $courseId,
                    'sid' => $sessionId,
                    'gid' => 0,
                ]),
                'courseExamsUrl' => '/resources/course-reporting/exams?'.http_build_query([
                    'cid' => $courseId,
                    'sid' => $sessionId,
                    'gid' => 0,
                ]),
                'canViewAccessDetails' => $this->canViewAccessDetails($context, $courseId, $sessionId),
                'notebookUrl' => $this->pluginHelper->isPluginEnabled('NotebookTeacher')
                    && (
                        $this->learnerLearningPathReport->canOpenResults($context, $userId, $courseId, $sessionId)
                        || api_is_hrm_of_course($courseId, $sessionId)
                    )
                    ? '/plugin/NotebookTeacher/src/index.php?'.http_build_query([
                        'student_id' => $userId,
                        'cid' => $courseId,
                        'sid' => $sessionId,
                    ])
                    : null,
            ],
            'showEmail' => $context->showEmailAddresses,
        ];
    }

    /**
     * The connections of a learner to a course between two dates of the current user's time zone.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getLearnerAccessDetails(GlobalReportingContext $context, array $filters, bool $forExport): array
    {
        $userId = (int) $filters['userId'];
        $courseId = (int) $filters['courseId'];
        $sessionId = (int) $filters['sessionId'];
        $learner = $userId > 0 ? $this->userRepository->find($userId) : null;
        $course = $courseId > 0 ? $this->courseRepository->find($courseId) : null;
        if (
            !$learner instanceof User
            || !$course instanceof Course
            || !$this->dashboardQueryService->isUserInScope($context, $userId)
            || !$this->canViewAccessDetails($context, $courseId, $sessionId)
        ) {
            throw new AccessDeniedHttpException('You are not allowed to see the connections of this learner to this course.');
        }

        $timezone = $this->getViewerTimezone($context);
        $utc = new DateTimeZone('UTC');
        $today = new DateTimeImmutable('today', $timezone);
        $start = new DateTimeImmutable(($filters['startDate'] ?? $today->modify('first day of this month'))->format('Y-m-d'), $timezone);
        $end = new DateTimeImmutable(($filters['endDate'] ?? $today)->format('Y-m-d'), $timezone);
        $days = (int) $start->diff($end)->format('%r%a') + 1;
        if ($days < 1 || $days > self::ACCESS_DETAILS_MAXIMUM_DAYS) {
            throw new BadRequestHttpException('Invalid date range.');
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT access_log.course_access_id AS id,
                    access_log.login_course_date AS loginDate,
                    '.$this->sessionTimeLimit->sql('access_log.login_course_date', 'access_log.logout_course_date').' AS durationSeconds,
                    access_log.user_ip AS ip
               FROM track_e_course_access access_log
              WHERE access_log.user_id = :userId
                AND access_log.c_id = :courseId
                AND access_log.session_id = :sessionId
                AND access_log.login_course_date >= :start
                AND access_log.login_course_date < :end
                AND access_log.logout_course_date < :end
           ORDER BY access_log.login_course_date ASC, access_log.course_access_id ASC',
            [
                'userId' => $userId,
                'courseId' => $courseId,
                'sessionId' => $sessionId,
                'start' => $start->setTimezone($utc),
                'end' => $end->modify('+1 day')->setTimezone($utc),
            ],
            [
                'userId' => Types::INTEGER,
                'courseId' => Types::INTEGER,
                'sessionId' => Types::INTEGER,
                'start' => Types::DATETIME_IMMUTABLE,
                'end' => Types::DATETIME_IMMUTABLE,
            ],
        );

        // A bar for each day of a long range could not be read.
        $byMonth = 'month' === $filters['mode'] || $days > self::ACCESS_DETAILS_MAXIMUM_CHART_DAYS;
        $period = $byMonth ? 'Y-m' : 'Y-m-d';
        $chart = [];
        for ($date = $byMonth ? $start->modify('first day of this month') : $start; $date <= $end; $date = $date->modify($byMonth ? '+1 month' : '+1 day')) {
            $chart[$date->format($period)] = 0;
        }

        $totalSeconds = 0;
        $hideIp = $this->reportIpVisibility->isHidden();
        foreach ($rows as &$row) {
            $login = (new DateTimeImmutable((string) $row['loginDate'], $utc))->setTimezone($timezone);
            $row['id'] = (int) $row['id'];
            $row['durationSeconds'] = (int) $row['durationSeconds'];
            $totalSeconds += $row['durationSeconds'];
            $chart[$login->format($period)] += $row['durationSeconds'];
            if ($forExport) {
                $row['loginDate'] = $login->format('Y-m-d H:i:s');
            }
            if ($hideIp) {
                unset($row['ip']);
            }
        }
        unset($row);

        $columns = [
            ['key' => 'loginDate', 'label' => 'Login date', 'type' => 'datetime'],
            ['key' => 'durationSeconds', 'label' => 'Duration', 'type' => 'duration'],
        ];
        if (!$hideIp) {
            $columns[] = ['key' => 'ip', 'label' => 'IP', 'type' => 'text'];
        }

        $total = \count($rows);

        return $this->result(
            $filters,
            'Access details',
            $total,
            [],
            $columns,
            \array_slice($rows, (int) $filters['offset'], (int) $filters['itemsPerPage']),
            [],
            [
                'user' => $this->nameConventionHelper->getPersonName($learner),
                'course' => $course->getTitle().' ('.$course->getCode().')',
                'startDate' => $start->format('Y-m-d'),
                'endDate' => $end->format('Y-m-d'),
                'mode' => $byMonth ? 'month' : 'day',
                'totals' => [
                    'totalSeconds' => $totalSeconds,
                    'averageSeconds' => $total > 0 ? intdiv($totalSeconds, $total) : 0,
                    'connections' => $total,
                ],
                'chart' => $chart,
                'canExportCsv' => true,
                'canExportXlsx' => true,
            ],
        );
    }

    /**
     * The administrators and the human resources managers, or who teaches the course or coaches it in the session.
     */
    private function canViewAccessDetails(GlobalReportingContext $context, int $courseId, int $sessionId): bool
    {
        if ($context->isAdministrator || $context->isSessionAdministrator || $context->isHumanResourcesManager) {
            return true;
        }

        return false !== $this->connection->fetchOne(
            'SELECT 1
               FROM course
              WHERE course.id = :courseId
                AND (
                    EXISTS (
                        SELECT 1
                          FROM course_rel_user teacher
                         WHERE teacher.c_id = course.id
                           AND teacher.user_id = :viewerId
                           AND teacher.status = :teacherStatus
                    )
                    OR EXISTS (
                        SELECT 1
                          FROM session_rel_course_rel_user course_coach
                         WHERE course_coach.c_id = course.id
                           AND course_coach.session_id = :sessionId
                           AND course_coach.user_id = :viewerId
                           AND course_coach.status = :courseCoach
                    )
                    OR EXISTS (
                        SELECT 1
                          FROM session_rel_user general_coach
                         WHERE general_coach.session_id = :sessionId
                           AND general_coach.user_id = :viewerId
                           AND general_coach.relation_type = :generalCoach
                    )
                )',
            [
                'courseId' => $courseId,
                'sessionId' => $sessionId,
                'viewerId' => $context->currentUserId(),
                'teacherStatus' => CourseRelUser::TEACHER,
                'courseCoach' => Session::COURSE_COACH,
                'generalCoach' => Session::GENERAL_COACH,
            ],
            [
                'courseId' => Types::INTEGER,
                'sessionId' => Types::INTEGER,
                'viewerId' => Types::INTEGER,
                'teacherStatus' => Types::INTEGER,
                'courseCoach' => Types::INTEGER,
                'generalCoach' => Types::INTEGER,
            ],
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getLearnerCourseDetailSections(
        GlobalReportingContext $context,
        int $userId,
        int $courseId,
        int $sessionId,
    ): array {
        $learningPaths = $this->learningPathDetailRows($userId, $courseId, $sessionId);
        $canViewLearningPaths = $this->learnerLearningPathReport->canView($context, $userId, $courseId, $sessionId);
        $canResetLearningPaths = $this->learnerLearningPathReport->canReset($context, $courseId);
        foreach ($learningPaths as &$learningPath) {
            // As in the legacy page, only a learning path with results has details to show or to reset.
            $hasResults = $learningPath['hasResults'];
            $learningPath['canViewDetails'] = $hasResults && $canViewLearningPaths;
            $learningPath['canReset'] = $hasResults && $canResetLearningPaths;
            $learningPath['latestAttemptAverageScore'] = $learningPath['score'];
        }
        unset($learningPath);

        $skills = $this->skillDetailRows($userId, $courseId, $sessionId);
        $tests = $this->exerciseDetailRows($userId, $courseId, $sessionId);
        $assignments = $this->assignmentDetailRows($context, $userId, $courseId, $sessionId);
        $canEditWorkTime = $this->learnerWorkTime->canEdit($context, $userId, $courseId, $sessionId);
        $editable = [];
        foreach ($assignments as &$assignment) {
            $workTime = $this->learnerWorkTime->getWorkTime($assignment['assignmentId']);
            $assignment['workTime'] = $workTime;
            // As in the legacy page, once per assignment.
            $assignment['canEditWorkTime'] = $canEditWorkTime && '' !== $workTime && !isset($editable[$assignment['assignmentId']]);
            $editable[$assignment['assignmentId']] = true;
        }
        unset($assignment);

        return [
            [
                'key' => 'course-skills',
                'title' => 'Acquired skills',
                'columns' => [
                    ['key' => 'title', 'label' => 'Skill', 'type' => 'text'],
                    ['key' => 'acquiredAt', 'label' => 'Acquired at', 'type' => 'datetime'],
                ],
                'items' => $skills,
                // As the legacy course report, the course's skills are also placed in the skill tree
                'tree' => $this->getLearnerSkillTree($context, $skills),
                'emptyText' => 'No acquired skill',
            ],
            [
                'key' => 'course-learning-paths',
                'title' => 'Learning paths',
                'columns' => $this->getLearningPathColumns($context),
                'items' => $learningPaths,
                'emptyText' => 'No learning path',
            ],
            [
                'key' => 'course-tests',
                'title' => 'Tests',
                'columns' => [
                    ['key' => 'title', 'label' => 'Tests', 'type' => 'text'],
                    ['key' => 'learningPath', 'label' => 'Learning paths', 'type' => 'text'],
                    [
                        'key' => 'bestAttempt',
                        'label' => 'Average score in learning paths',
                        'type' => 'nullable-percent',
                    ],
                    ['key' => 'attempts', 'label' => 'Attempts', 'type' => 'number'],
                    ['key' => 'latestAttempt', 'label' => 'Latest attempt', 'type' => 'action'],
                    ['key' => 'allAttempts', 'label' => 'All attempts', 'type' => 'action'],
                ],
                'items' => $tests,
                'emptyText' => 'There is no test for the moment',
            ],
            [
                'key' => 'course-assignments',
                'title' => 'Tasks',
                'columns' => [
                    ['key' => 'title', 'label' => 'Tasks', 'type' => 'text'],
                    ['key' => 'documentId', 'label' => 'Document ID', 'type' => 'number'],
                    ['key' => 'qualification', 'label' => 'Score', 'type' => 'text'],
                    ['key' => 'sentDate', 'label' => 'Handed out', 'type' => 'datetime'],
                    ['key' => 'deadline', 'label' => 'Deadline', 'type' => 'datetime'],
                    ['key' => 'workTime', 'label' => 'Assignment work time', 'type' => 'text'],
                    ['key' => 'details', 'label' => 'Details', 'type' => 'action'],
                ],
                'items' => $assignments,
                'emptyText' => 'No assignments',
            ],
        ];
    }

    /**
     * The columns of the learning paths of a learner, without the ones that the "my_students_lp" list of
     * session.tracking_columns turns off.
     *
     * @return list<array{key: string, label: string, type: string}>
     */
    private function getLearningPathColumns(GlobalReportingContext $context): array
    {
        $columns = [
            ['key' => 'title', 'label' => 'Learning paths', 'type' => 'text'],
            ['key' => 'timeSeconds', 'label' => 'Time spent', 'type' => 'duration'],
            ['key' => 'bestScore', 'label' => 'Best score', 'type' => 'nullable-percent'],
            [
                'key' => 'latestAttemptAverageScore',
                'label' => 'Latest attempt average score',
                'type' => 'nullable-percent',
            ],
            ['key' => 'progress', 'label' => 'Progress', 'type' => 'percent'],
            ['key' => 'lastAccess', 'label' => 'Latest login', 'type' => 'datetime'],
            ['key' => 'details', 'label' => 'Details', 'type' => 'action'],
            ['key' => 'reset', 'label' => 'Reset Learning path', 'type' => 'action'],
        ];
        $settings = json_decode((string) $this->getSettingValue($context, 'tracking_columns'), true);
        $enabled = \is_array($settings) ? ($settings['my_students_lp'] ?? null) : null;
        if (!\is_array($enabled)) {
            return $columns;
        }

        $names = [
            'title' => 'lp',
            'timeSeconds' => 'time',
            'bestScore' => 'best_score',
            'latestAttemptAverageScore' => 'latest_attempt_avg_score',
            'progress' => 'progress',
            'lastAccess' => 'last_connection',
        ];

        return array_values(array_filter(
            $columns,
            static fn (array $column): bool => !isset($names[$column['key']]) || !empty($enabled[$names[$column['key']]]),
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function assignmentDetailRows(GlobalReportingContext $context, int $userId, int $courseId, int $sessionId): array
    {
        if (!$this->hasTables(['c_assignment', 'resource_link'])) {
            return [];
        }

        $hasAssignmentTable = $this->hasTables(['c_assignment_settings']);
        $assignmentJoin = $hasAssignmentTable
            ? ' LEFT JOIN c_assignment_settings assignment ON assignment.publication_id = parent.iid'
            : '';
        $deadlineSelect = $hasAssignmentTable ? 'assignment.expires_on AS deadline' : 'NULL AS deadline';
        $sessionCondition = $sessionId > 0
            ? ' AND resource_link.session_id = :sessionId'
            : ' AND (resource_link.session_id IS NULL OR resource_link.session_id = 0)';
        $parameters = [
            'userId' => $userId,
            'courseId' => $courseId,
        ];
        $types = [
            'userId' => Types::INTEGER,
            'courseId' => Types::INTEGER,
        ];
        if ($sessionId > 0) {
            $parameters['sessionId'] = $sessionId;
            $types['sessionId'] = Types::INTEGER;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT result.iid AS id,
                    parent.title,
                    result.document_id AS documentId,
                    result.qualification,
                    result.sent_date AS sentDate,
                    '.$deadlineSelect.',
                    parent.iid AS assignmentId,
                    resource_link.group_id AS groupId
               FROM c_assignment result
               INNER JOIN c_assignment parent ON parent.iid = result.parent_id
               INNER JOIN resource_link ON resource_link.resource_node_id = result.resource_node_id'.$assignmentJoin.'
              WHERE result.user_id = :userId
                AND resource_link.c_id = :courseId
                AND resource_link.deleted_at IS NULL'.$sessionCondition.'
           ORDER BY result.sent_date DESC, result.iid DESC',
            $parameters,
            $types,
        );
        $canOpenResults = $this->learnerLearningPathReport->canOpenResults($context, $userId, $courseId, $sessionId);
        // The assignments in Vue do not show the submissions to the human resources managers of the course, who only open
        // them outside the sessions.
        $usesLegacyPage = !$canOpenResults && 0 === $sessionId && api_is_hrm_of_course($courseId, 0);
        $courseNodeId = (int) $this->connection->fetchOne('SELECT resource_node_id FROM course WHERE id = ?', [$courseId]);
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['documentId'] = (int) $row['documentId'];
            $row['assignmentId'] = (int) $row['assignmentId'];
            $row['detailsUrl'] = match (true) {
                $canOpenResults => AssignmentSubmissionUrl::create($courseNodeId, $row['assignmentId'], $row['id'], $courseId, $sessionId, (int) $row['groupId']),
                $usesLegacyPage => '/main/work/view.php?'.http_build_query(['cid' => $courseId, 'sid' => $sessionId, 'id' => $row['id']]),
                default => null,
            };
            unset($row['groupId']);
        }
        unset($row);

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function courseDetailSections(int $userId, int $courseId, int $sessionId, bool $onlyPublished = false): array
    {
        return [
            [
                'key' => 'course-exercises',
                'title' => 'Tests',
                'columns' => [
                    ['key' => 'title', 'label' => 'Tests', 'type' => 'link', 'urlKey' => 'testUrl'],
                    ['key' => 'attempts', 'label' => 'Attempts', 'type' => 'number'],
                    ['key' => 'bestAttempt', 'label' => 'Best attempt', 'type' => 'nullable-percent'],
                    ['key' => 'ranking', 'label' => 'Ranking', 'type' => 'text'],
                    ['key' => 'bestResultInCourse', 'label' => 'Best result in course', 'type' => 'nullable-percent'],
                    ['key' => 'statistics', 'label' => 'Statistics', 'type' => 'nullable-percent'],
                ],
                'items' => $this->exerciseDetailRows($userId, $courseId, $sessionId, $onlyPublished),
                'emptyText' => 'There is no test for the moment',
            ],
            [
                'key' => 'course-learning-paths',
                'title' => 'Learning paths',
                'columns' => [
                    ['key' => 'title', 'label' => 'Learning paths', 'type' => 'text'],
                    ['key' => 'timeSeconds', 'label' => 'Time spent', 'type' => 'duration'],
                    ['key' => 'progress', 'label' => 'Progress', 'type' => 'percent'],
                    ['key' => 'score', 'label' => 'Score', 'type' => 'nullable-percent'],
                    ['key' => 'bestScore', 'label' => 'Best score', 'type' => 'nullable-percent'],
                    ['key' => 'lastAccess', 'label' => 'Latest login', 'type' => 'datetime'],
                ],
                'items' => $this->learningPathDetailRows($userId, $courseId, $sessionId, $onlyPublished),
                'emptyText' => 'No learning path',
            ],
            [
                'key' => 'course-skills',
                'title' => 'Skills acquired',
                'columns' => [
                    ['key' => 'title', 'label' => 'Skill', 'type' => 'text'],
                    ['key' => 'acquiredAt', 'label' => 'Acquired at', 'type' => 'datetime'],
                ],
                'items' => $this->skillDetailRows($userId, $courseId, $sessionId),
                'emptyText' => 'No skills acquired',
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function exerciseDetailRows(int $userId, int $courseId, int $sessionId, bool $onlyPublished = false): array
    {
        if (!$this->hasTables(['c_quiz', 'resource_link', 'track_e_exercises'])) {
            return [];
        }

        $sessionFilter = $sessionId > 0
            ? '(resource_link.session_id IS NULL OR resource_link.session_id = 0 OR resource_link.session_id = :sessionId)'
            : '(resource_link.session_id IS NULL OR resource_link.session_id = 0)';
        if ($onlyPublished) {
            $sessionFilter .= ' AND resource_link.visibility = '.ResourceLink::VISIBILITY_PUBLISHED;
        }
        $quizParameters = ['courseId' => $courseId];
        $quizTypes = ['courseId' => Types::INTEGER];
        if ($sessionId > 0) {
            $quizParameters['sessionId'] = $sessionId;
            $quizTypes['sessionId'] = Types::INTEGER;
        }
        $quizzes = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT quiz.iid AS id, quiz.resource_node_id AS resourceNodeId, quiz.title
               FROM c_quiz quiz
               INNER JOIN resource_link ON resource_link.resource_node_id = quiz.resource_node_id
              WHERE resource_link.c_id = :courseId
                AND resource_link.deleted_at IS NULL
                AND '.$sessionFilter.'
           ORDER BY quiz.title ASC',
            $quizParameters,
            $quizTypes,
        );
        if ([] === $quizzes) {
            return [];
        }

        $quizIds = array_values(array_map(
            static fn (array $quiz): int => (int) $quiz['id'],
            $quizzes,
        ));
        $learningPathTitles = $this->exerciseLearningPathTitles($quizIds);
        $statusFilter = $this->hasColumns('track_e_exercises', ['status'])
            ? " AND (attempt.status IS NULL OR attempt.status <> 'incomplete')"
            : '';
        $attemptRows = $this->connection->fetchAllAssociative(
            'SELECT attempt.exe_id AS attemptId,
                    attempt.exe_exo_id AS quizId,
                    attempt.exe_user_id AS userId,
                    attempt.score,
                    attempt.max_score AS maxScore
               FROM track_e_exercises attempt
              WHERE attempt.c_id = :courseId
                AND COALESCE(attempt.session_id, 0) = :sessionId
                AND attempt.exe_exo_id IN (:quizIds)'.$statusFilter,
            [
                'courseId' => $courseId,
                'sessionId' => $sessionId,
                'quizIds' => $quizIds,
            ],
            [
                'courseId' => Types::INTEGER,
                'sessionId' => Types::INTEGER,
                'quizIds' => ArrayParameterType::INTEGER,
            ],
        );

        $stats = [];
        foreach ($attemptRows as $attemptRow) {
            $quizId = (int) $attemptRow['quizId'];
            $attemptUserId = (int) $attemptRow['userId'];
            $maxScore = (float) ($attemptRow['maxScore'] ?? 0);
            $percentage = $maxScore > 0 ? 100 * (float) $attemptRow['score'] / $maxScore : 0.0;
            $stats[$quizId][$attemptUserId] ??= [
                'attempts' => 0,
                'bestScore' => null,
                'bestAttemptId' => 0,
            ];
            $stats[$quizId][$attemptUserId]['attempts']++;
            if (
                null === $stats[$quizId][$attemptUserId]['bestScore']
                || $percentage > $stats[$quizId][$attemptUserId]['bestScore']
            ) {
                $stats[$quizId][$attemptUserId]['bestScore'] = $percentage;
                $stats[$quizId][$attemptUserId]['bestAttemptId'] = (int) $attemptRow['attemptId'];
            }
        }

        $rows = [];
        foreach ($quizzes as $quiz) {
            $quizId = (int) $quiz['id'];
            $quizStats = $stats[$quizId] ?? [];
            $scores = array_values(array_filter(
                array_map(
                    static fn (array $item): ?float => null === $item['bestScore']
                        ? null
                        : (float) $item['bestScore'],
                    $quizStats,
                ),
                static fn (?float $score): bool => null !== $score,
            ));
            rsort($scores, SORT_NUMERIC);
            $uniqueScores = array_values(array_unique(array_map(
                static fn (float $score): string => number_format($score, 6, '.', ''),
                $scores,
            )));
            $userStats = $quizStats[$userId] ?? [
                'attempts' => 0,
                'bestScore' => null,
                'bestAttemptId' => 0,
            ];
            $ranking = null;
            if (null !== $userStats['bestScore']) {
                $scoreKey = number_format((float) $userStats['bestScore'], 6, '.', '');
                $rankIndex = array_search($scoreKey, $uniqueScores, true);
                if (false !== $rankIndex) {
                    $ranking = ($rankIndex + 1).' / '.\count($scores);
                }
            }

            $resourceNodeId = (int) ($quiz['resourceNodeId'] ?? 0);
            $latestAttemptUrl = null;
            $allAttemptsUrl = null;
            if ($resourceNodeId > 0 && (int) $userStats['bestAttemptId'] > 0) {
                $latestAttemptUrl = '/resources/exercise/'.$resourceNodeId.'/'.$quizId.'/result/'.
                    (int) $userStats['bestAttemptId'].'?'.http_build_query([
                        'cid' => $courseId,
                        'sid' => $sessionId,
                        'gid' => 0,
                        'student' => $userId,
                        'origin' => 'tracking',
                    ]);
            }
            if ($resourceNodeId > 0 && (int) $userStats['attempts'] > 0) {
                $allAttemptsUrl = '/resources/exercise/'.$resourceNodeId.'/'.$quizId.'/report?'.http_build_query([
                    'cid' => $courseId,
                    'sid' => $sessionId,
                    'gid' => 0,
                    'filter_by_user' => $userId,
                ]);
            }

            $rows[] = [
                'id' => $quizId,
                'resourceNodeId' => $resourceNodeId,
                'title' => (string) $quiz['title'],
                'learningPath' => $learningPathTitles[$quizId] ?? '-',
                'testUrl' => '/main/exercise/overview.php?'.http_build_query([
                    'cid' => $courseId,
                    'sid' => $sessionId,
                    'exerciseId' => $quizId,
                ]),
                'attempts' => (int) $userStats['attempts'],
                'bestAttempt' => null === $userStats['bestScore']
                    ? null
                    : round((float) $userStats['bestScore'], 2),
                'bestAttemptUrl' => $latestAttemptUrl,
                'latestAttemptUrl' => $latestAttemptUrl,
                'allAttemptsUrl' => $allAttemptsUrl,
                'ranking' => $ranking,
                'bestResultInCourse' => [] === $scores ? null : round(max($scores), 2),
                'statistics' => [] === $scores ? null : round(array_sum($scores) / \count($scores), 2),
            ];
        }

        return $rows;
    }

    /**
     * @param int[] $quizIds
     *
     * @return array<int, string>
     */
    private function exerciseLearningPathTitles(array $quizIds): array
    {
        if ([] === $quizIds || !$this->hasTables(['c_lp_item', 'c_lp'])) {
            return [];
        }

        // The ref is a text column: it is read as a number here (a cast to an unsigned integer is MySQL syntax).
        $rows = $this->connection->fetchAllAssociative(
            'SELECT item.ref, learning_path.title
               FROM c_lp_item item
               INNER JOIN c_lp learning_path ON learning_path.iid = item.lp_id
              WHERE item.item_type IN (:itemTypes)',
            ['itemTypes' => ['quiz', 'exercise']],
            ['itemTypes' => ArrayParameterType::STRING],
        );

        $wanted = array_flip($quizIds);
        $titles = [];
        foreach ($rows as $row) {
            $quizId = (int) $row['ref'];
            if (isset($wanted[$quizId]) && null !== $row['title']) {
                $titles[$quizId][(string) $row['title']] = true;
            }
        }

        $result = [];
        foreach ($titles as $quizId => $learningPathTitles) {
            $learningPathTitles = array_keys($learningPathTitles);
            usort($learningPathTitles, static fn (string $a, string $b): int => strcmp(mb_strtolower($a), mb_strtolower($b)));
            $result[$quizId] = implode(', ', $learningPathTitles);
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function learningPathDetailRows(int $userId, int $courseId, int $sessionId, bool $onlyPublished = false): array
    {
        if (!$this->hasTables(['c_lp', 'resource_link', 'c_lp_view', 'c_lp_item_view', 'c_lp_item'])) {
            return [];
        }

        $sessionFilter = $sessionId > 0
            ? '(resource_link.session_id IS NULL OR resource_link.session_id = 0 OR resource_link.session_id = :sessionId)'
            : '(resource_link.session_id IS NULL OR resource_link.session_id = 0)';
        if ($onlyPublished) {
            $sessionFilter .= ' AND resource_link.visibility = '.ResourceLink::VISIBILITY_PUBLISHED;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT learning_path.iid AS id,
                    learning_path.resource_node_id AS resourceNodeId,
                    learning_path.title,
                    CASE WHEN selected_view.iid IS NULL THEN 0 ELSE 1 END AS hasResults,
                    COALESCE(selected_view.progress, 0) AS progress,
                    COALESCE(SUM(item_view.total_time), 0) AS timeSeconds,
                    CASE
                        WHEN SUM(CASE WHEN item.item_type IN (\'quiz\', \'sco\', \'toolbox\') THEN CAST(item_view.max_score AS DECIMAL(18, 4)) END) > 0
                        THEN 100 * SUM(CASE WHEN item.item_type IN (\'quiz\', \'sco\', \'toolbox\') THEN item_view.score END)
                            / SUM(CASE WHEN item.item_type IN (\'quiz\', \'sco\', \'toolbox\') THEN CAST(item_view.max_score AS DECIMAL(18, 4)) END)
                        ELSE NULL
                    END AS score,
                    MAX(
                        CASE
                            WHEN item_view.start_time > 0
                            THEN item_view.start_time
                            ELSE NULL
                        END
                    ) AS lastAccess
               FROM c_lp learning_path
               INNER JOIN resource_link ON resource_link.resource_node_id = learning_path.resource_node_id
               LEFT JOIN c_lp_view selected_view
                 ON selected_view.iid = (
                    SELECT latest_view.iid
                      FROM c_lp_view latest_view
                     WHERE latest_view.user_id = :userId
                       AND latest_view.c_id = :courseId
                       AND latest_view.lp_id = learning_path.iid
                       AND COALESCE(latest_view.session_id, 0) = :sessionId
                  ORDER BY latest_view.view_count DESC, latest_view.iid DESC
                     LIMIT 1
                 )
               LEFT JOIN c_lp_item_view item_view ON item_view.lp_view_id = selected_view.iid
               LEFT JOIN c_lp_item item ON item.iid = item_view.lp_item_id AND item.lp_id = learning_path.iid
              WHERE resource_link.c_id = :courseId
                AND resource_link.deleted_at IS NULL
                AND '.$sessionFilter.'
           GROUP BY learning_path.iid, learning_path.resource_node_id, learning_path.title, selected_view.iid, selected_view.progress
           ORDER BY learning_path.title ASC',
            [
                'userId' => $userId,
                'courseId' => $courseId,
                'sessionId' => $sessionId,
            ],
            [
                'userId' => Types::INTEGER,
                'courseId' => Types::INTEGER,
                'sessionId' => Types::INTEGER,
            ],
        );

        foreach ($rows as &$row) {
            $score = null === $row['score'] ? null : round((float) $row['score'], 2);
            $row['id'] = (int) $row['id'];
            $row['resourceNodeId'] = (int) ($row['resourceNodeId'] ?? 0);
            $row['hasResults'] = 1 === (int) $row['hasResults'];
            $row['progress'] = round((float) $row['progress'], 1);
            $row['timeSeconds'] = (int) $row['timeSeconds'];
            $row['score'] = $score;
            $row['bestScore'] = $score;
            // A Unix timestamp, sent in UTC like the other dates (FROM_UNIXTIME would use the
            // database server's time zone).
            $row['lastAccess'] = null === $row['lastAccess'] ? null : gmdate('Y-m-d H:i:s', (int) $row['lastAccess']);
        }
        unset($row);

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function skillDetailRows(int $userId, int $courseId, int $sessionId): array
    {
        if (
            !$this->hasTables(['skill', 'skill_rel_user'])
            || !$this->hasColumns('skill_rel_user', ['skill_id', 'user_id', 'course_id', 'session_id'])
        ) {
            return [];
        }

        $acquiredColumn = null;
        foreach (['acquired_skill_at', 'acquired_at'] as $candidate) {
            if ($this->hasColumns('skill_rel_user', [$candidate])) {
                $acquiredColumn = $candidate;

                break;
            }
        }
        $acquiredSelect = null === $acquiredColumn
            ? 'NULL AS acquiredAt'
            : 'relation.'.$acquiredColumn.' AS acquiredAt';
        $relationStatusCondition = $this->hasColumns('skill_rel_user', ['status'])
            ? ' AND relation.status = 1'
            : '';

        $rows = $this->connection->fetchAllAssociative(
            'SELECT skill.id, skill.title, '.$acquiredSelect.'
               FROM skill_rel_user relation
               INNER JOIN skill ON skill.id = relation.skill_id
              WHERE relation.user_id = :userId
                AND relation.course_id = :courseId
                AND COALESCE(relation.session_id, 0) = :sessionId'.$relationStatusCondition.'
           ORDER BY skill.title ASC',
            [
                'userId' => $userId,
                'courseId' => $courseId,
                'sessionId' => $sessionId,
            ],
            [
                'userId' => Types::INTEGER,
                'courseId' => Types::INTEGER,
                'sessionId' => Types::INTEGER,
            ],
        );
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getTrackedCourses(GlobalReportingContext $context, array $filters): array
    {
        $sessionId = max(0, (int) $filters['sessionId']);
        $courseIds = $this->getTrackedCourseIds($context, $filters, $sessionId);
        $title = $sessionId > 0 ? 'Courses in this session' : 'Your courses';
        $columns = $this->trackedCourseColumns();
        $importUsersUrl = $this->getSessionUsersImportUrl($context, $sessionId);

        if ([] === $courseIds) {
            return $this->result(
                $filters,
                $title,
                0,
                [],
                $columns,
                [],
                [],
                [
                    'supportsKeyword' => true,
                    'supportsReset' => false,
                    'canExportCsv' => false,
                    'canExportXlsx' => false,
                    'sessionId' => $sessionId,
                    'importUsersUrl' => $importUsersUrl,
                ],
            );
        }

        $where = ['course.id IN (:courseIds)'];
        $parameters = ['courseIds' => $courseIds];
        $types = ['courseIds' => ArrayParameterType::INTEGER];
        $keyword = trim((string) $filters['keyword']);
        if ('' !== $keyword) {
            $where[] = '(course.title LIKE :keyword OR course.code LIKE :keyword OR course.visual_code LIKE :keyword)';
            $parameters['keyword'] = '%'.$keyword.'%';
        }

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM course WHERE '.implode(' AND ', $where),
            $parameters,
            $types,
        );
        $rows = $this->connection->fetchAllAssociative(
            'SELECT course.id,
                    course.resource_node_id AS resourceNodeId,
                    course.code,
                    course.visual_code AS visualCode,
                    course.title
               FROM course
              WHERE '.implode(' AND ', $where).'
           ORDER BY course.title ASC
              LIMIT :limit OFFSET :offset',
            [
                ...$parameters,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                ...$types,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );

        $pageCourseIds = array_values(array_map(
            static fn (array $row): int => (int) $row['id'],
            $rows,
        ));
        $learnerMetrics = $this->getTrackedCourseLearnerMetrics($pageCourseIds, $sessionId);
        $progressByCourse = $this->getTrackedCourseLearningPathProgress(
            $pageCourseIds,
            $sessionId,
            $learnerMetrics,
        );
        $scoreByCourse = $this->getTrackedCourseLearningPathScore(
            $pageCourseIds,
            $sessionId,
            $learnerMetrics,
        );
        $thematicProgressByCourse = $this->getTrackedCourseThematicProgress($pageCourseIds, $sessionId);
        $forumPostsByCourse = $this->getTrackedCourseResourceCounts('c_forum_post', $pageCourseIds, $sessionId);
        $assignmentsByCourse = $this->getTrackedCourseResourceCounts(
            'c_assignment',
            $pageCourseIds,
            $sessionId,
        );
        $attendanceCourseIds = $this->getTrackedCourseAttendanceIds($pageCourseIds, $sessionId);

        foreach ($rows as &$row) {
            $courseId = (int) $row['id'];
            $resourceNodeId = (int) ($row['resourceNodeId'] ?? 0);
            $metrics = $learnerMetrics[$courseId] ?? ['learners' => 0, 'averageTimeSeconds' => 0];
            $thematicProgress = $thematicProgressByCourse[$courseId] ?? null;

            $row['id'] = $courseId;
            $row['resourceNodeId'] = $resourceNodeId;
            $row['sessionId'] = $sessionId;
            $row['learners'] = (int) $metrics['learners'];
            $row['averageTimeSeconds'] = (int) $metrics['averageTimeSeconds'];
            $row['thematicProgress'] = $thematicProgress;
            $row['learningPathProgress'] = $progressByCourse[$courseId] ?? null;
            $row['averageLearningPathScore'] = $scoreByCourse[$courseId] ?? null;
            $row['forumPosts'] = $forumPostsByCourse[$courseId] ?? null;
            $row['assignments'] = $assignmentsByCourse[$courseId] ?? null;
            $row['thematicUrl'] = null;
            $row['attendanceUrl'] = null;

            if (null !== $thematicProgress && $thematicProgress > 0 && $resourceNodeId > 0) {
                $row['thematicUrl'] = '/resources/course-progress/'.$resourceNodeId.'/?'.http_build_query([
                    'cid' => $courseId,
                    'sid' => $sessionId,
                    'gid' => 0,
                ]);
            }

            if ($sessionId > 0 && isset($attendanceCourseIds[$courseId])) {
                $row['attendanceUrl'] = '/main/attendance/index.php?'.http_build_query([
                    'cid' => $courseId,
                    'sid' => $sessionId,
                    'action' => 'calendar_logins',
                ]);
            }
        }
        unset($row);

        return $this->result(
            $filters,
            $title,
            $total,
            [],
            $columns,
            $rows,
            [],
            [
                'supportsKeyword' => true,
                'supportsReset' => false,
                'canExportCsv' => false,
                'canExportXlsx' => false,
                'sessionId' => $sessionId,
                'importUsersUrl' => $importUsersUrl,
            ],
        );
    }

    /**
     * The general coach of a session may import users into it when session.add_users_by_coach is on.
     */
    private function getSessionUsersImportUrl(GlobalReportingContext $context, int $sessionId): ?string
    {
        if ($sessionId <= 0 || !$context->addUsersByCoach || $context->isAdministrator) {
            return null;
        }

        $session = $this->sessionRepository->find($sessionId);

        return $session instanceof Session && $session->hasUserAsGeneralCoach($context->currentUser)
            ? '/main/my_space/user_import.php?'.http_build_query(['id_session' => $sessionId, 'action' => 'export', 'type' => 'xml'])
            : null;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return int[]
     */
    private function getTrackedCourseIds(
        GlobalReportingContext $context,
        array $filters,
        int $sessionId,
    ): array {
        $requestedUserId = max(0, (int) ($filters['userId'] ?? 0));
        if ($requestedUserId > 0 && $context->isAdministrator) {
            $courseIds = array_map(
                static fn (mixed $courseId): int => (int) $courseId,
                $this->connection->fetchFirstColumn(
                    'SELECT DISTINCT subscription.c_id
                       FROM course_rel_user subscription
                       INNER JOIN access_url_rel_course access_course
                           ON access_course.c_id = subscription.c_id
                      WHERE subscription.user_id = :userId
                        AND subscription.status = :teacherStatus
                        AND access_course.access_url_id = :accessUrlId
                   ORDER BY subscription.c_id',
                    [
                        'userId' => $requestedUserId,
                        'teacherStatus' => self::USER_STATUS_TEACHER,
                        'accessUrlId' => $context->accessUrlId,
                    ],
                    [
                        'userId' => Types::INTEGER,
                        'teacherStatus' => Types::INTEGER,
                        'accessUrlId' => Types::INTEGER,
                    ],
                ),
            );
        } else {
            $courseIds = match ($filters['mode']) {
                'followed' => $this->dashboardQueryService->getFollowedCourseIds($context),
                'assigned' => $this->dashboardQueryService->getAssignedCourseIds($context),
                default => $context->isHumanResourcesManager && !$context->isAdministrator
                    ? $this->dashboardQueryService->getScopedCourseIds($context)
                    : $this->dashboardQueryService->getAssignedCourseIds($context),
            };
        }

        if ($sessionId <= 0) {
            return array_values(array_unique(array_map(
                static fn (mixed $courseId): int => (int) $courseId,
                $courseIds,
            )));
        }

        $sessionCourseIds = array_map(
            static fn (mixed $courseId): int => (int) $courseId,
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT session_course.c_id
                   FROM session_rel_course session_course
                   INNER JOIN access_url_rel_session access_session
                       ON access_session.session_id = session_course.session_id
                  WHERE session_course.session_id = :sessionId
                    AND access_session.access_url_id = :accessUrlId
               ORDER BY session_course.c_id',
                [
                    'sessionId' => $sessionId,
                    'accessUrlId' => $context->accessUrlId,
                ],
                [
                    'sessionId' => Types::INTEGER,
                    'accessUrlId' => Types::INTEGER,
                ],
            ),
        );

        if ($context->isAdministrator) {
            return $sessionCourseIds;
        }

        return array_values(array_intersect($sessionCourseIds, $courseIds));
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, array{learners: int, averageTimeSeconds: int}>
     */
    private function getTrackedCourseLearnerMetrics(array $courseIds, int $sessionId): array
    {
        if ([] === $courseIds) {
            return [];
        }

        if ($sessionId > 0) {
            $relationTable = 'session_rel_course_rel_user';
            $relationConditions = 'relation.session_id = :sessionId AND relation.status = :studentStatus';
            $parameters = [
                'courseIds' => $courseIds,
                'sessionId' => $sessionId,
                'studentStatus' => 0,
            ];
            $types = [
                'courseIds' => ArrayParameterType::INTEGER,
                'sessionId' => Types::INTEGER,
                'studentStatus' => Types::INTEGER,
            ];
        } else {
            $relationTable = 'course_rel_user';
            $relationConditions = 'relation.status = :studentStatus AND relation.relation_type <> :managerRelation';
            $parameters = [
                'courseIds' => $courseIds,
                'sessionId' => 0,
                'studentStatus' => self::USER_STATUS_STUDENT,
                'managerRelation' => 1,
            ];
            $types = [
                'courseIds' => ArrayParameterType::INTEGER,
                'sessionId' => Types::INTEGER,
                'studentStatus' => Types::INTEGER,
                'managerRelation' => Types::INTEGER,
            ];
        }

        $timeExpression = $this->hasTables(['track_e_course_access'])
            ? 'COALESCE(SUM(CASE
                    WHEN access_log.logout_course_date IS NOT NULL
                     AND access_log.logout_course_date >= access_log.login_course_date
                    THEN '.$this->sessionTimeLimit->sql('access_log.login_course_date', 'access_log.logout_course_date').'
                    ELSE 0
                END) / NULLIF(COUNT(DISTINCT relation.user_id), 0), 0)'
            : '0';
        $accessJoin = $this->hasTables(['track_e_course_access'])
            ? 'LEFT JOIN track_e_course_access access_log
                    ON access_log.c_id = relation.c_id
                   AND access_log.user_id = relation.user_id
                   AND COALESCE(access_log.session_id, 0) = :sessionId'
            : '';

        $rows = $this->connection->fetchAllAssociative(
            "SELECT relation.c_id,
                    COUNT(DISTINCT relation.user_id) AS learners,
                    $timeExpression AS averageTimeSeconds
               FROM $relationTable relation
               $accessJoin
              WHERE relation.c_id IN (:courseIds)
                AND $relationConditions
           GROUP BY relation.c_id",
            $parameters,
            $types,
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['c_id']] = [
                'learners' => (int) $row['learners'],
                'averageTimeSeconds' => (int) floor((float) $row['averageTimeSeconds']),
            ];
        }

        return $result;
    }

    /**
     * @param int[]                                                     $courseIds
     * @param array<int, array{learners: int, averageTimeSeconds: int}> $learnerMetrics
     *
     * @return array<int, float>
     */
    private function getTrackedCourseLearningPathProgress(
        array $courseIds,
        int $sessionId,
        array $learnerMetrics,
    ): array {
        if ([] === $courseIds || !$this->hasTables(['c_lp_view'])) {
            return [];
        }

        if ($sessionId > 0) {
            $relationJoin = 'INNER JOIN session_rel_course_rel_user relation
                    ON relation.c_id = lp_view.c_id
                   AND relation.user_id = lp_view.user_id
                   AND relation.session_id = :sessionId
                   AND relation.status = :studentStatus';
            $studentStatus = 0;
        } else {
            $relationJoin = 'INNER JOIN course_rel_user relation
                    ON relation.c_id = lp_view.c_id
                   AND relation.user_id = lp_view.user_id
                   AND relation.status = :studentStatus
                   AND relation.relation_type <> :managerRelation';
            $studentStatus = self::USER_STATUS_STUDENT;
        }

        $parameters = [
            'courseIds' => $courseIds,
            'sessionId' => $sessionId,
            'studentStatus' => $studentStatus,
        ];
        $types = [
            'courseIds' => ArrayParameterType::INTEGER,
            'sessionId' => Types::INTEGER,
            'studentStatus' => Types::INTEGER,
        ];
        if ($sessionId <= 0) {
            $parameters['managerRelation'] = 1;
            $types['managerRelation'] = Types::INTEGER;
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT ranked.c_id, AVG(ranked.progress) AS progress
               FROM (
                    SELECT lp_view.c_id,
                           lp_view.lp_id,
                           COALESCE(lp_view.progress, 0) AS progress,
                           ROW_NUMBER() OVER (
                               PARTITION BY lp_view.c_id, lp_view.lp_id, lp_view.user_id
                               ORDER BY lp_view.view_count DESC, lp_view.iid DESC
                           ) AS rowNumber
                      FROM c_lp_view lp_view
                      $relationJoin
                     WHERE lp_view.c_id IN (:courseIds)
                       AND COALESCE(lp_view.session_id, 0) = :sessionId
               ) ranked
              WHERE ranked.rowNumber = 1
           GROUP BY ranked.c_id",
            $parameters,
            $types,
        );

        $result = [];
        foreach ($rows as $row) {
            $courseId = (int) $row['c_id'];
            $learners = (int) ($learnerMetrics[$courseId]['learners'] ?? 0);
            if ($learners <= 0) {
                continue;
            }

            $result[$courseId] = round((float) $row['progress'], 2);
        }

        return $result;
    }

    /**
     * @param int[]                                                     $courseIds
     * @param array<int, array{learners: int, averageTimeSeconds: int}> $learnerMetrics
     *
     * @return array<int, float>
     */
    private function getTrackedCourseLearningPathScore(
        array $courseIds,
        int $sessionId,
        array $learnerMetrics,
    ): array {
        if ([] === $courseIds || !$this->hasTables(['track_e_exercises'])) {
            return [];
        }

        if ($sessionId > 0) {
            $relationJoin = 'INNER JOIN session_rel_course_rel_user relation
                    ON relation.c_id = exercise.c_id
                   AND relation.user_id = exercise.exe_user_id
                   AND relation.session_id = :sessionId
                   AND relation.status = :studentStatus';
            $studentStatus = 0;
        } else {
            $relationJoin = 'INNER JOIN course_rel_user relation
                    ON relation.c_id = exercise.c_id
                   AND relation.user_id = exercise.exe_user_id
                   AND relation.status = :studentStatus
                   AND relation.relation_type <> :managerRelation';
            $studentStatus = self::USER_STATUS_STUDENT;
        }

        $parameters = [
            'courseIds' => $courseIds,
            'sessionId' => $sessionId,
            'studentStatus' => $studentStatus,
        ];
        $types = [
            'courseIds' => ArrayParameterType::INTEGER,
            'sessionId' => Types::INTEGER,
            'studentStatus' => Types::INTEGER,
        ];
        if ($sessionId <= 0) {
            $parameters['managerRelation'] = 1;
            $types['managerRelation'] = Types::INTEGER;
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT lp_scores.c_id, AVG(lp_scores.lpScore) AS score
               FROM (
                    SELECT ranked.c_id,
                           ranked.orig_lp_id,
                           AVG(ranked.attemptScore) AS lpScore
                      FROM (
                           SELECT exercise.c_id,
                                  exercise.orig_lp_id,
                                  exercise.orig_lp_item_id,
                                  exercise.exe_user_id,
                                  CASE
                                      WHEN exercise.max_score > 0
                                      THEN exercise.score * 100 / exercise.max_score
                                      ELSE NULL
                                  END AS attemptScore,
                                  ROW_NUMBER() OVER (
                                      PARTITION BY exercise.c_id, exercise.orig_lp_id,
                                                   exercise.orig_lp_item_id, exercise.exe_user_id
                                      ORDER BY exercise.exe_date DESC, exercise.exe_id DESC
                                  ) AS rowNumber
                             FROM track_e_exercises exercise
                             $relationJoin
                            WHERE exercise.c_id IN (:courseIds)
                              AND exercise.orig_lp_id > 0
                              AND exercise.max_score > 0
                              AND exercise.status IN ('', 'completed')
                              AND COALESCE(exercise.session_id, 0) = :sessionId
                      ) ranked
                     WHERE ranked.rowNumber = 1
                  GROUP BY ranked.c_id, ranked.orig_lp_id
               ) lp_scores
           GROUP BY lp_scores.c_id",
            $parameters,
            $types,
        );

        $result = [];
        foreach ($rows as $row) {
            $courseId = (int) $row['c_id'];
            $learners = (int) ($learnerMetrics[$courseId]['learners'] ?? 0);
            if ($learners <= 0 || null === $row['score']) {
                continue;
            }

            $result[$courseId] = round((float) $row['score'], 2);
        }

        return $result;
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, float>
     */
    private function getTrackedCourseThematicProgress(array $courseIds, int $sessionId): array
    {
        if ([] === $courseIds || !$this->hasTables(['c_thematic', 'c_thematic_advance', 'resource_link'])) {
            return [];
        }

        $sessionCondition = $sessionId > 0
            ? 'resource_link.session_id = :sessionId'
            : '(resource_link.session_id IS NULL OR resource_link.session_id = 0)';
        $parameters = ['courseIds' => $courseIds];
        $types = ['courseIds' => ArrayParameterType::INTEGER];
        if ($sessionId > 0) {
            $parameters['sessionId'] = $sessionId;
            $types['sessionId'] = Types::INTEGER;
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT thematic_metrics.c_id,
                    ROUND(SUM(thematic_metrics.thematicAverage) / COUNT(*), 0) AS progress
               FROM (
                    SELECT resource_link.c_id,
                           thematic.iid,
                           CASE
                               WHEN COUNT(advance.iid) = 0 THEN 0
                               ELSE ROUND(
                                   SUM(CASE WHEN advance.done_advance = 1 THEN 1 ELSE 0 END) * 100.0
                                   / COUNT(advance.iid),
                                   0
                               )
                           END AS thematicAverage
                      FROM c_thematic thematic
                      INNER JOIN resource_link
                          ON resource_link.resource_node_id = thematic.resource_node_id
                      LEFT JOIN c_thematic_advance advance
                          ON advance.thematic_id = thematic.iid
                     WHERE resource_link.c_id IN (:courseIds)
                       AND resource_link.deleted_at IS NULL
                       AND $sessionCondition
                       AND thematic.active = 1
                  GROUP BY resource_link.c_id, thematic.iid
               ) thematic_metrics
           GROUP BY thematic_metrics.c_id",
            $parameters,
            $types,
        );

        $result = [];
        foreach ($rows as $row) {
            $progress = (float) $row['progress'];
            if ($progress > 0) {
                $result[(int) $row['c_id']] = $progress;
            }
        }

        return $result;
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, int>
     */
    private function getTrackedCourseResourceCounts(string $resourceTable, array $courseIds, int $sessionId): array
    {
        if (
            [] === $courseIds
            || !\in_array($resourceTable, ['c_forum_post', 'c_assignment'], true)
            || !$this->hasTables([$resourceTable, 'resource_link'])
        ) {
            return [];
        }

        $sessionCondition = $sessionId > 0
            ? 'resource_link.session_id = :sessionId'
            : '(resource_link.session_id IS NULL OR resource_link.session_id = 0)';
        $parameters = ['courseIds' => $courseIds];
        $types = ['courseIds' => ArrayParameterType::INTEGER];
        if ($sessionId > 0) {
            $parameters['sessionId'] = $sessionId;
            $types['sessionId'] = Types::INTEGER;
        }

        $rows = $this->connection->fetchAllAssociative(
            "SELECT resource_link.c_id, COUNT(DISTINCT resource.iid) AS resourceCount
               FROM $resourceTable resource
               INNER JOIN resource_link
                   ON resource_link.resource_node_id = resource.resource_node_id
              WHERE resource_link.c_id IN (:courseIds)
                AND resource_link.deleted_at IS NULL
                AND $sessionCondition
           GROUP BY resource_link.c_id",
            $parameters,
            $types,
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['c_id']] = (int) $row['resourceCount'];
        }

        return $result;
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, true>
     */
    private function getTrackedCourseAttendanceIds(array $courseIds, int $sessionId): array
    {
        if (
            $sessionId <= 0
            || [] === $courseIds
            || !$this->hasTables(['c_attendance', 'resource_link'])
        ) {
            return [];
        }

        $rows = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT resource_link.c_id
               FROM c_attendance attendance
               INNER JOIN resource_link
                   ON resource_link.resource_node_id = attendance.resource_node_id
              WHERE resource_link.c_id IN (:courseIds)
                AND resource_link.session_id = :sessionId
                AND resource_link.deleted_at IS NULL',
            [
                'courseIds' => $courseIds,
                'sessionId' => $sessionId,
            ],
            [
                'courseIds' => ArrayParameterType::INTEGER,
                'sessionId' => Types::INTEGER,
            ],
        );

        $result = [];
        foreach ($rows as $courseId) {
            $result[(int) $courseId] = true;
        }

        return $result;
    }

    /**
     * @return array<int, array<string, string|bool>>
     */
    private function trackedCourseColumns(): array
    {
        return [
            ['key' => 'title', 'label' => 'Course title', 'type' => 'course-home'],
            ['key' => 'learners', 'label' => 'Learners', 'type' => 'number'],
            [
                'key' => 'averageTimeSeconds',
                'label' => 'Time spent in the course',
                'type' => 'duration',
                'help' => 'Time in course',
            ],
            ['key' => 'thematicProgress', 'label' => 'Thematic advance', 'type' => 'thematic-progress'],
            [
                'key' => 'learningPathProgress',
                'label' => 'Progress',
                'type' => 'nullable-percent',
                'help' => 'Average of all learners in all courses',
            ],
            [
                'key' => 'averageLearningPathScore',
                'label' => 'Average score in learning paths',
                'type' => 'nullable-percent',
                'help' => 'Average of all learners in all courses',
            ],
            ['key' => 'forumPosts', 'label' => 'Messages per learner', 'type' => 'nullable-number'],
            ['key' => 'assignments', 'label' => 'Assignments', 'type' => 'nullable-number'],
            ['key' => 'attendanceUrl', 'label' => 'Attendances', 'type' => 'attendance-link'],
            ['key' => 'actions', 'label' => 'Details', 'type' => 'course-reporting'],
        ];
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getCourses(GlobalReportingContext $context, array $filters, bool $adminMode): array
    {
        $this->assertAdminWhenRequired($context, $adminMode);
        $courseIds = $adminMode
            ? $this->allAccessUrlCourseIds($context)
            : match ($filters['mode']) {
                'assigned' => $this->dashboardQueryService->getAssignedCourseIds($context),
                'followed' => $this->dashboardQueryService->getFollowedCourseIds($context),
                default => $this->dashboardQueryService->getScopedCourseIds($context),
            };
        if ([] === $courseIds) {
            return $this->emptyResult($filters, $adminMode ? 'Courses overview' : 'Courses', $this->courseColumns());
        }

        $where = ['course.id IN (:courseIds)'];
        $parameters = ['courseIds' => $courseIds];
        $types = ['courseIds' => ArrayParameterType::INTEGER];
        $keyword = trim((string) $filters['keyword']);
        if ('' !== $keyword) {
            $where[] = '(course.title LIKE :keyword OR course.code LIKE :keyword OR course.visual_code LIKE :keyword)';
            $parameters['keyword'] = '%'.$keyword.'%';
        }

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM course WHERE '.implode(' AND ', $where),
            $parameters,
            $types,
        );
        $rows = $this->connection->fetchAllAssociative(
            'SELECT course.id,
                    course.code,
                    course.visual_code AS visualCode,
                    course.title,
                    course.visibility,
                    course.creation_date AS createdAt,
                    course.expiration_date AS expiresAt,
                    (SELECT COUNT(DISTINCT subscription.user_id)
                       FROM course_rel_user subscription
                       INNER JOIN user learner ON learner.id = subscription.user_id
                      WHERE subscription.c_id = course.id AND learner.status = 5) AS learners,
                    (SELECT COUNT(DISTINCT relation.session_id)
                       FROM session_rel_course relation
                      WHERE relation.c_id = course.id) AS sessions,
                    (SELECT COUNT(DISTINCT access_log.user_id)
                       FROM track_e_course_access access_log
                      WHERE access_log.c_id = course.id) AS activeLearners,
                    (SELECT MAX(access_log.login_course_date)
                       FROM track_e_course_access access_log
                      WHERE access_log.c_id = course.id) AS lastAccess,
                    (SELECT AVG(lp_view.progress)
                       FROM c_lp_view lp_view
                      WHERE lp_view.c_id = course.id) AS progress
               FROM course
              WHERE '.implode(' AND ', $where).'
           ORDER BY course.title ASC
              LIMIT :limit OFFSET :offset',
            [
                ...$parameters,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                ...$types,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['learners'] = (int) $row['learners'];
            $row['sessions'] = (int) $row['sessions'];
            $row['activeLearners'] = (int) $row['activeLearners'];
            $row['progress'] = round((float) ($row['progress'] ?? 0), 2);
            $row['visibility'] = (int) $row['visibility'];
        }
        unset($row);

        return $this->result(
            $filters,
            $adminMode ? 'Courses overview' : 'Courses',
            $total,
            [
                ['key' => 'courses', 'label' => 'Courses', 'value' => $total],
                ['key' => 'learners', 'label' => 'Learners', 'value' => array_sum(array_column($rows, 'learners'))],
            ],
            $this->courseColumns(),
            $rows,
            [],
            [
                'supportsKeyword' => true,
                'canExportCsv' => true,
                'canExportXlsx' => true,
            ],
        );
    }

    /**
     * @return array<int, array<string, string|bool>>
     */
    private function courseColumns(): array
    {
        return [
            ['key' => 'code', 'label' => 'Code', 'type' => 'text'],
            ['key' => 'visualCode', 'label' => 'Course code', 'type' => 'text'],
            ['key' => 'title', 'label' => 'Course', 'type' => 'text'],
            ['key' => 'learners', 'label' => 'Number of learners', 'type' => 'number'],
            ['key' => 'activeLearners', 'label' => 'Number of learners accessing the course', 'type' => 'number'],
            ['key' => 'sessions', 'label' => 'Sessions', 'type' => 'number'],
            ['key' => 'progress', 'label' => 'Progress', 'type' => 'percent'],
            ['key' => 'lastAccess', 'label' => 'Latest access', 'type' => 'datetime'],
            ['key' => 'createdAt', 'label' => 'Creation date', 'type' => 'datetime'],
            ['key' => 'expiresAt', 'label' => 'End date', 'type' => 'datetime'],
        ];
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getSessions(GlobalReportingContext $context, array $filters, bool $adminMode): array
    {
        $this->assertAdminWhenRequired($context, $adminMode);
        $sessionIds = $adminMode
            ? $this->allAccessUrlSessionIds($context)
            : $this->getTrackedSessionIds($context);
        // The Vue route and GlobalReportingSectionView's INITIAL_META repeat the title and
        // supportsReset of the non-admin list, to paint them before this response arrives.
        $title = $adminMode ? 'Sessions overview' : 'Your sessions';
        $columns = $this->sessionColumns(!$adminMode);
        $meta = $adminMode
            ? [
                'supportsKeyword' => true,
                'supportsDateRange' => true,
                'canExportCsv' => true,
                'canExportXlsx' => true,
            ]
            : [
                'supportsKeyword' => true,
                'supportsReset' => false,
                'supportsDateRange' => false,
                'canExportCsv' => true,
                'canExportXlsx' => false,
                'sessionTracking' => true,
            ];

        if ([] === $sessionIds) {
            return $this->result($filters, $title, 0, [], $columns, [], [], $meta);
        }

        $where = ['session.id IN (:sessionIds)'];
        $parameters = ['sessionIds' => $sessionIds];
        $types = ['sessionIds' => ArrayParameterType::INTEGER];
        $keyword = trim((string) $filters['keyword']);
        if ('' !== $keyword) {
            $where[] = 'session.title LIKE :keyword';
            $parameters['keyword'] = '%'.$keyword.'%';
        }

        if ($adminMode && null !== $filters['startDate']) {
            $where[] = '(session.access_end_date IS NULL OR session.access_end_date >= :startDate)';
            $parameters['startDate'] = $filters['startDate'];
            $types['startDate'] = Types::DATE_IMMUTABLE;
        }
        if ($adminMode && null !== $filters['endDate']) {
            $where[] = '(session.access_start_date IS NULL OR session.access_start_date <= :endDate)';
            $parameters['endDate'] = $filters['endDate'];
            $types['endDate'] = Types::DATE_IMMUTABLE;
        }

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM session WHERE '.implode(' AND ', $where),
            $parameters,
            $types,
        );

        $rowParameters = $parameters;
        $rowTypes = $types;
        $canAccessAllSessionCourses = $context->isAdministrator
            || $context->isSessionAdministratorOnly
            || ($context->isHumanResourcesManager && $context->humanResourcesCanAccessAllSessionContent);

        $courseCountExpression = '(SELECT COUNT(DISTINCT relation.c_id)
                                      FROM session_rel_course relation
                                     WHERE relation.session_id = session.id)';

        if (!$canAccessAllSessionCourses) {
            $courseCountExpression = '(SELECT COUNT(DISTINCT session_course.c_id)
                                          FROM session_rel_course session_course
                                         WHERE session_course.session_id = session.id
                                           AND (
                                               EXISTS (
                                                   SELECT 1
                                                     FROM session_rel_user general_coach
                                                    WHERE general_coach.session_id = session.id
                                                      AND general_coach.user_id = :currentUserId
                                                      AND general_coach.relation_type = :generalCoachRelationType
                                               )
                                               OR EXISTS (
                                                   SELECT 1
                                                     FROM session_rel_course_rel_user course_coach
                                                    WHERE course_coach.session_id = session.id
                                                      AND course_coach.c_id = session_course.c_id
                                                      AND course_coach.user_id = :currentUserId
                                                      AND course_coach.status = :courseCoachStatus
                                               )
                                           ))';
            $rowParameters['currentUserId'] = $context->currentUserId();
            $rowParameters['generalCoachRelationType'] = self::SESSION_RELATION_TYPE_GENERAL_COACH;
            $rowParameters['courseCoachStatus'] = self::SESSION_STATUS_COURSE_COACH;
            $rowTypes['currentUserId'] = Types::INTEGER;
            $rowTypes['generalCoachRelationType'] = Types::INTEGER;
            $rowTypes['courseCoachStatus'] = Types::INTEGER;
        }

        // Course learners who are live accounts of this URL (or of no URL, like the tracking list below).
        $learnerCountExpression = '(SELECT COUNT(DISTINCT relation.user_id)
                                      FROM session_rel_course_rel_user relation
                                      INNER JOIN user relation_user ON relation_user.id = relation.user_id
                                     WHERE relation.session_id = session.id AND relation.status = 0
                                       AND relation_user.active <> :softDeleted
                                       AND (
                                           EXISTS (
                                               SELECT 1
                                                 FROM access_url_rel_user relation_url
                                                WHERE relation_url.user_id = relation.user_id
                                                  AND relation_url.access_url_id = :accessUrlId
                                           )
                                           OR NOT EXISTS (
                                               SELECT 1
                                                 FROM access_url_rel_user relation_url
                                                WHERE relation_url.user_id = relation.user_id
                                           )
                                       ))';
        $rowParameters['softDeleted'] = User::SOFT_DELETED;
        $rowParameters['accessUrlId'] = $context->accessUrlId;
        $rowTypes['softDeleted'] = Types::INTEGER;
        $rowTypes['accessUrlId'] = Types::INTEGER;

        if (!$adminMode) {
            // Same rule as legacy SessionManager::get_users_by_session(): session-level learners of this URL.
            $learnerCountExpression = '(SELECT COUNT(DISTINCT learner.user_id)
                                          FROM session_rel_user learner
                                          INNER JOIN user learner_user ON learner_user.id = learner.user_id
                                         WHERE learner.session_id = session.id
                                           AND learner.relation_type = :learnerRelationType
                                           AND learner_user.active <> :softDeleted
                                           AND (
                                               EXISTS (
                                                   SELECT 1
                                                     FROM access_url_rel_user learner_url
                                                    WHERE learner_url.user_id = learner.user_id
                                                      AND learner_url.access_url_id = :accessUrlId
                                               )
                                               OR NOT EXISTS (
                                                   SELECT 1
                                                     FROM access_url_rel_user learner_url
                                                    WHERE learner_url.user_id = learner.user_id
                                               )
                                           ))';
            $rowParameters['learnerRelationType'] = Session::STUDENT;
            $rowTypes['learnerRelationType'] = Types::INTEGER;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT session.id,
                    session.title,
                    session.status,
                    session.access_start_date AS startDate,
                    session.access_end_date AS endDate,
                    session.display_start_date AS displayStartDate,
                    session.display_end_date AS displayEndDate,
                    '.$courseCountExpression.' AS courses,
                    '.$learnerCountExpression.' AS learners,
                    (SELECT COUNT(DISTINCT relation.user_id)
                       FROM session_rel_user relation
                      WHERE relation.session_id = session.id AND relation.relation_type = 3) AS coaches,
                    (SELECT MAX(access_log.login_course_date)
                       FROM track_e_course_access access_log
                      WHERE access_log.session_id = session.id) AS lastAccess,
                    (SELECT AVG(lp_view.progress)
                       FROM c_lp_view lp_view
                      WHERE lp_view.session_id = session.id) AS progress
               FROM session
              WHERE '.implode(' AND ', $where).'
           ORDER BY session.title ASC
              LIMIT :limit OFFSET :offset',
            [
                ...$rowParameters,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                ...$rowTypes,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['courses'] = (int) $row['courses'];
            $row['learners'] = (int) $row['learners'];
            $row['coaches'] = (int) $row['coaches'];
            $row['progress'] = round((float) ($row['progress'] ?? 0), 2);
            $row['status'] = (int) $row['status'];
            $row['date'] = trim(implode(' - ', array_filter([
                (string) ($row['startDate'] ?? ''),
                (string) ($row['endDate'] ?? ''),
            ])));
            $row['achievementPdfUrl'] = '/api/global-reporting/sessions/'.$row['id'].'/learner-reports.zip?type=achievement';
        }
        unset($row);

        return $this->result(
            $filters,
            $title,
            $total,
            $adminMode
                ? [
                    ['key' => 'sessions', 'label' => 'Sessions', 'value' => $total],
                    ['key' => 'learners', 'label' => 'Learners', 'value' => array_sum(array_column($rows, 'learners'))],
                    ['key' => 'courses', 'label' => 'Courses', 'value' => array_sum(array_column($rows, 'courses'))],
                ]
                : [],
            $columns,
            $rows,
            [],
            $meta,
        );
    }

    /**
     * @return array<int, array<string, string|bool>>
     */
    private function sessionColumns(bool $trackingList = false): array
    {
        if ($trackingList) {
            return [
                ['key' => 'title', 'label' => 'Title', 'type' => 'session-title'],
                ['key' => 'date', 'label' => 'Date', 'type' => 'session-date-range'],
                ['key' => 'courses', 'label' => 'Number of courses per session', 'type' => 'number'],
                ['key' => 'learners', 'label' => 'Number of learners by session', 'type' => 'number'],
                ['key' => 'actions', 'label' => 'Details', 'type' => 'session-actions'],
            ];
        }

        return [
            ['key' => 'title', 'label' => 'Session', 'type' => 'text'],
            ['key' => 'startDate', 'label' => 'Start date', 'type' => 'datetime'],
            ['key' => 'endDate', 'label' => 'End date', 'type' => 'datetime'],
            ['key' => 'courses', 'label' => 'Courses', 'type' => 'number'],
            ['key' => 'learners', 'label' => 'Learners', 'type' => 'number'],
            ['key' => 'coaches', 'label' => 'Tutors', 'type' => 'number'],
            ['key' => 'progress', 'label' => 'Progress', 'type' => 'percent'],
            ['key' => 'lastAccess', 'label' => 'Latest access', 'type' => 'datetime'],
        ];
    }

    /**
     * @return int[]
     */
    private function getTrackedSessionIds(GlobalReportingContext $context): array
    {
        if ($context->isHumanResourcesManager) {
            return $this->fetchIntegerColumn(
                'SELECT DISTINCT relation.session_id
                   FROM session_rel_user relation
                   INNER JOIN access_url_rel_session access_session
                       ON access_session.session_id = relation.session_id
                  WHERE relation.user_id = :currentUserId
                    AND relation.relation_type = :relationType
                    AND access_session.access_url_id = :accessUrlId
               ORDER BY relation.session_id',
                [
                    'currentUserId' => $context->currentUserId(),
                    'relationType' => self::SESSION_RELATION_TYPE_HUMAN_RESOURCES,
                    'accessUrlId' => $context->accessUrlId,
                ],
                [
                    'currentUserId' => Types::INTEGER,
                    'relationType' => Types::INTEGER,
                    'accessUrlId' => Types::INTEGER,
                ],
            );
        }

        if ($context->isSessionAdministratorOnly) {
            return $this->fetchIntegerColumn(
                'SELECT DISTINCT relation.session_id
                   FROM session_rel_user relation
                   INNER JOIN access_url_rel_session access_session
                       ON access_session.session_id = relation.session_id
                  WHERE relation.user_id = :currentUserId
                    AND relation.relation_type = :relationType
                    AND access_session.access_url_id = :accessUrlId
               ORDER BY relation.session_id',
                [
                    'currentUserId' => $context->currentUserId(),
                    'relationType' => self::SESSION_RELATION_TYPE_ADMINISTRATOR,
                    'accessUrlId' => $context->accessUrlId,
                ],
                [
                    'currentUserId' => Types::INTEGER,
                    'relationType' => Types::INTEGER,
                    'accessUrlId' => Types::INTEGER,
                ],
            );
        }

        return $this->fetchIntegerColumn(
            'SELECT DISTINCT scoped_session.session_id
               FROM (
                    SELECT general_coach.session_id
                      FROM session_rel_user general_coach
                     WHERE general_coach.user_id = :currentUserId
                       AND general_coach.relation_type = :generalCoachRelationType
                    UNION
                    SELECT course_coach.session_id
                      FROM session_rel_course_rel_user course_coach
                     WHERE course_coach.user_id = :currentUserId
                       AND course_coach.status = :courseCoachStatus
               ) scoped_session
               INNER JOIN access_url_rel_session access_session
                   ON access_session.session_id = scoped_session.session_id
              WHERE access_session.access_url_id = :accessUrlId
           ORDER BY scoped_session.session_id',
            [
                'currentUserId' => $context->currentUserId(),
                'generalCoachRelationType' => self::SESSION_RELATION_TYPE_GENERAL_COACH,
                'courseCoachStatus' => self::SESSION_STATUS_COURSE_COACH,
                'accessUrlId' => $context->accessUrlId,
            ],
            [
                'currentUserId' => Types::INTEGER,
                'generalCoachRelationType' => Types::INTEGER,
                'courseCoachStatus' => Types::INTEGER,
                'accessUrlId' => Types::INTEGER,
            ],
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getAdminUsers(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $userIds = $this->allAccessUrlUserIds($context);
        $meta = [
            'renderMode' => 'user-cards',
            'supportsKeyword' => true,
            'supportsReset' => true,
            'canExportCsv' => true,
            'canExportXlsx' => false,
        ];

        if ([] === $userIds) {
            return $this->result($filters, 'User overview', 0, [], [], [], [], $meta);
        }

        $where = ['usr.id IN (:userIds)'];
        $parameters = ['userIds' => $userIds];
        $types = ['userIds' => ArrayParameterType::INTEGER];
        $keyword = trim((string) $filters['keyword']);
        if ('' !== $keyword) {
            $where[] = '(usr.firstname LIKE :keyword OR usr.lastname LIKE :keyword OR usr.username LIKE :keyword OR usr.official_code LIKE :keyword)';
            $parameters['keyword'] = '%'.$keyword.'%';
            $types['keyword'] = Types::STRING;
        }

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user usr WHERE '.implode(' AND ', $where),
            $parameters,
            $types,
        );
        $rows = $this->connection->fetchAllAssociative(
            'SELECT usr.id, usr.official_code AS officialCode, usr.firstname, usr.lastname,
                    usr.username, usr.email, usr.status, usr.active, usr.last_login AS lastLogin
               FROM user usr
              WHERE '.implode(' AND ', $where).'
           ORDER BY usr.lastname ASC, usr.firstname ASC, usr.id ASC
              LIMIT :limit OFFSET :offset',
            [
                ...$parameters,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                ...$types,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );

        $pageUserIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $coursesByUser = $this->getAdminUserCourseOverview($pageUserIds);
        foreach ($rows as &$row) {
            $userId = (int) $row['id'];
            $user = $this->userRepository->find($userId);
            $row['id'] = $userId;
            $row['fullName'] = trim((string) $row['firstname'].' '.(string) $row['lastname']);
            $row['status'] = $this->statusLabel((int) $row['status']);
            $row['active'] = 1 === (int) $row['active'];
            $row['avatarUrl'] = null === $user
                ? ''
                : (string) $this->illustrationRepository->getIllustrationUrl($user);
            $row['courses'] = $coursesByUser[$userId] ?? [];
        }
        unset($row);

        if (!$context->showEmailAddresses) {
            $this->removeEmailFromRows($rows);
        }

        return $this->result(
            $filters,
            'User overview',
            $total,
            [],
            [],
            $rows,
            [],
            $meta,
        );
    }

    /**
     * @param array<string, mixed> $filters
     * @param int[]                $userIds
     *
     * @return array<string, mixed>
     */
    private function getUsersFromExplicitIds(
        array $filters,
        array $userIds,
        string $title,
        bool $showEmailAddresses,
    ): array {
        $where = ['usr.id IN (:userIds)'];
        $parameters = ['userIds' => $userIds];
        $types = ['userIds' => ArrayParameterType::INTEGER];
        $keyword = trim((string) $filters['keyword']);
        if ('' !== $keyword) {
            $where[] = '(usr.firstname LIKE :keyword OR usr.lastname LIKE :keyword OR usr.username LIKE :keyword OR usr.official_code LIKE :keyword)';
            $parameters['keyword'] = '%'.$keyword.'%';
        }

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM user usr WHERE '.implode(' AND ', $where),
            $parameters,
            $types,
        );
        $rows = $this->connection->fetchAllAssociative(
            'SELECT usr.id, usr.official_code AS officialCode, usr.firstname, usr.lastname, usr.username,
                    usr.email, usr.status, usr.active, usr.last_login AS lastLogin,
                    (SELECT COUNT(*) FROM course_rel_user relation WHERE relation.user_id = usr.id) AS courseCount,
                    (SELECT COUNT(DISTINCT session_id) FROM session_rel_course_rel_user relation WHERE relation.user_id = usr.id) AS sessionCount,
                    COALESCE((SELECT SUM('.$this->sessionTimeLimit->sql('login_date', 'COALESCE(logout_date, login_date)').') FROM track_e_login login WHERE login.login_user_id = usr.id), 0) AS timeSeconds
               FROM user usr
              WHERE '.implode(' AND ', $where).'
           ORDER BY usr.lastname ASC, usr.firstname ASC
              LIMIT :limit OFFSET :offset',
            [...$parameters, 'limit' => $filters['itemsPerPage'], 'offset' => $filters['offset']],
            [...$types, 'limit' => Types::INTEGER, 'offset' => Types::INTEGER],
        );
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['status'] = $this->statusLabel((int) $row['status']);
            $row['active'] = 1 === (int) $row['active'] ? 'Active' : 'Inactive';
            $row['courseCount'] = (int) $row['courseCount'];
            $row['sessionCount'] = (int) $row['sessionCount'];
            $row['timeSeconds'] = (int) $row['timeSeconds'];
        }
        unset($row);
        if (!$showEmailAddresses) {
            $this->removeEmailFromRows($rows);
        }

        return $this->result(
            $filters,
            $title,
            $total,
            [['key' => 'users', 'label' => 'Users', 'value' => $total]],
            $this->userColumns(true, $showEmailAddresses),
            $rows,
            [],
            ['supportsKeyword' => true, 'canExportCsv' => true, 'canExportXlsx' => true],
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getCoaches(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT usr.id,
                    usr.official_code AS officialCode,
                    usr.firstname,
                    usr.lastname,
                    usr.username,
                    usr.email,
                    COUNT(DISTINCT session_relation.session_id) AS sessions,
                    COUNT(DISTINCT course_relation.c_id) AS courses,
                    MAX(login.login_date) AS lastLogin
               FROM user usr
               INNER JOIN access_url_rel_user access_user
                   ON access_user.user_id = usr.id AND access_user.access_url_id = :accessUrlId
               LEFT JOIN session_rel_user session_relation
                   ON session_relation.user_id = usr.id AND session_relation.relation_type = 3
                  AND EXISTS (SELECT 1 FROM access_url_rel_session session_url
                               WHERE session_url.session_id = session_relation.session_id
                                 AND session_url.access_url_id = :accessUrlId)
               LEFT JOIN session_rel_course_rel_user course_relation
                   ON course_relation.user_id = usr.id AND course_relation.status = 2
                  AND EXISTS (SELECT 1 FROM access_url_rel_session course_session_url
                               WHERE course_session_url.session_id = course_relation.session_id
                                 AND course_session_url.access_url_id = :accessUrlId)
               LEFT JOIN track_e_login login ON login.login_user_id = usr.id
                   AND (login.access_url_id = :accessUrlId OR login.access_url_id IS NULL)
              WHERE usr.status = :teacherStatus
           GROUP BY usr.id, usr.official_code, usr.firstname, usr.lastname, usr.username, usr.email
           ORDER BY usr.lastname ASC, usr.firstname ASC
              LIMIT :limit OFFSET :offset',
            [
                'accessUrlId' => $context->accessUrlId,
                'teacherStatus' => self::USER_STATUS_TEACHER,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                'accessUrlId' => Types::INTEGER,
                'teacherStatus' => Types::INTEGER,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['sessions'] = (int) $row['sessions'];
            $row['courses'] = (int) $row['courses'];
        }
        unset($row);
        if (!$context->showEmailAddresses) {
            $this->removeEmailFromRows($rows);
        }

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(DISTINCT usr.id)
               FROM user usr
               INNER JOIN access_url_rel_user access_user
                   ON access_user.user_id = usr.id AND access_user.access_url_id = :accessUrlId
              WHERE usr.status = :teacherStatus',
            ['accessUrlId' => $context->accessUrlId, 'teacherStatus' => self::USER_STATUS_TEACHER],
            ['accessUrlId' => Types::INTEGER, 'teacherStatus' => Types::INTEGER],
        );

        return $this->result(
            $filters,
            'Trainers Overview',
            $total,
            [['key' => 'trainers', 'label' => 'Trainers', 'value' => $total]],
            [
                ['key' => 'officialCode', 'label' => 'Code', 'type' => 'text'],
                ['key' => 'lastname', 'label' => 'Last name', 'type' => 'text'],
                ['key' => 'firstname', 'label' => 'First name', 'type' => 'text'],
                ['key' => 'username', 'label' => 'Username', 'type' => 'text'],
                ['key' => 'courses', 'label' => 'Courses', 'type' => 'number'],
                ['key' => 'sessions', 'label' => 'Sessions', 'type' => 'number'],
                ['key' => 'lastLogin', 'label' => 'Latest access', 'type' => 'datetime'],
            ],
            $rows,
            [],
            ['canExportCsv' => true, 'canExportXlsx' => true],
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getAccessOverview(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);

        $meta = [
            'renderMode' => 'access-log',
            'supportsCourse' => true,
            'supportsSession' => true,
            'supportsProfile' => true,
            'supportsUser' => true,
            'supportsDateRange' => true,
            'requiresCourse' => true,
            'requiresProfile' => true,
            'submitLabel' => 'Generate',
            'courseOptions' => $this->getAdminCourseOptions($context),
            'sessionOptions' => $this->getAdminSessionOptions($context, (int) $filters['courseId']),
            'profileOptions' => $this->getAdminProfileOptions(),
            'userOptions' => $this->getAdminUserOptions(
                $context,
                (int) $filters['status'] > 0 ? (int) $filters['status'] : null,
                (int) $filters['courseId'],
                (int) $filters['sessionId'],
            ),
            'canExportCsv' => true,
            'canExportXlsx' => true,
        ];

        $columns = [
            ['key' => 'loginDate', 'label' => 'Login date', 'type' => 'datetime'],
            ['key' => 'username', 'label' => 'Username', 'type' => 'text'],
            ['key' => 'firstname', 'label' => 'First name', 'type' => 'text'],
            ['key' => 'lastname', 'label' => 'Last name', 'type' => 'text'],
            ...($this->reportIpVisibility->isHidden() ? [] : [['key' => 'ip', 'label' => 'IP', 'type' => 'text']]),
            ['key' => 'durationSeconds', 'label' => 'Time connected (hh:mm)', 'type' => 'duration'],
        ];

        if ((int) $filters['courseId'] <= 0 || (int) $filters['status'] <= 0) {
            return $this->result($filters, 'Accesses by user overview', 0, [], $columns, [], [], $meta);
        }

        $allowedCourseIds = $this->allAccessUrlCourseIds($context);
        if (!\in_array((int) $filters['courseId'], $allowedCourseIds, true)) {
            throw new AccessDeniedHttpException('The requested course is outside the current access URL.');
        }

        $where = [
            'access_log.c_id = :courseId',
            'usr.status = :profile',
            'usr.active <> :softDeleted',
        ];
        $parameters = [
            'courseId' => (int) $filters['courseId'],
            'profile' => (int) $filters['status'],
            'softDeleted' => User::SOFT_DELETED,
        ];
        $types = [
            'courseId' => Types::INTEGER,
            'profile' => Types::INTEGER,
            'softDeleted' => Types::INTEGER,
        ];

        if ((int) $filters['sessionId'] > 0) {
            $where[] = 'COALESCE(access_log.session_id, 0) = :sessionId';
            $parameters['sessionId'] = (int) $filters['sessionId'];
            $types['sessionId'] = Types::INTEGER;
        }
        if ((int) $filters['userId'] > 0) {
            $where[] = 'usr.id = :userId';
            $parameters['userId'] = (int) $filters['userId'];
            $types['userId'] = Types::INTEGER;
        }
        if (null !== $filters['startDate']) {
            $where[] = 'access_log.login_course_date >= :startDate';
            $parameters['startDate'] = $filters['startDate'];
            $types['startDate'] = Types::DATE_IMMUTABLE;
        }
        if (null !== $filters['endDate']) {
            $where[] = 'COALESCE(access_log.logout_course_date, access_log.login_course_date) < :endDate';
            $parameters['endDate'] = $filters['endDate']->modify('+1 day');
            $types['endDate'] = Types::DATE_IMMUTABLE;
        }

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(access_log.course_access_id)
               FROM track_e_course_access access_log
               INNER JOIN user usr ON usr.id = access_log.user_id
              WHERE '.implode(' AND ', $where),
            $parameters,
            $types,
        );
        $rows = $this->connection->fetchAllAssociative(
            'SELECT access_log.course_access_id AS id,
                    access_log.login_course_date AS loginDate,
                    usr.username,
                    usr.firstname,
                    usr.lastname,
                    access_log.user_ip AS ip,
                    CASE
                        WHEN access_log.logout_course_date IS NOT NULL
                         AND access_log.logout_course_date >= access_log.login_course_date
                        THEN '.$this->sessionTimeLimit->sql('access_log.login_course_date', 'access_log.logout_course_date').'
                        ELSE 0
                    END AS durationSeconds
               FROM track_e_course_access access_log
               INNER JOIN user usr ON usr.id = access_log.user_id
              WHERE '.implode(' AND ', $where).'
           ORDER BY access_log.login_course_date DESC, access_log.course_access_id DESC
              LIMIT :limit OFFSET :offset',
            [
                ...$parameters,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                ...$types,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            if ($this->reportIpVisibility->isHidden()) {
                unset($row['ip']);
            }
            $row['durationSeconds'] = (int) $row['durationSeconds'];
        }
        unset($row);

        return $this->result(
            $filters,
            'Accesses by user overview',
            $total,
            [],
            $columns,
            $rows,
            [],
            $meta,
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getExams(GlobalReportingContext $context, array $filters): array
    {
        $courseIds = $this->dashboardQueryService->getScopedCourseIds($context);
        // Courses absent from this list are reported in full (the only case for administrators).
        $scopedSessions = $context->isAdministrator
            ? []
            : array_filter($this->dashboardQueryService->getScopedCourseContexts($context), \is_array(...));
        $scoreThreshold = (int) $filters['score'];
        $meta = [
            'supportsKeyword' => false,
            'supportsReset' => false,
            'canExportCsv' => false,
            'canExportXlsx' => true,
            'scoreThreshold' => $scoreThreshold,
            'courseOptions' => [],
            'sessionOptions' => [],
        ];

        if ([] === $courseIds || !$this->hasTables([
            'course',
            'c_quiz',
            'c_tool',
            'resource_link',
            'course_rel_user',
            'session_rel_course',
            'session_rel_course_rel_user',
            'track_e_exercises',
        ])) {
            return $this->emptyResult($filters, 'Exam tracking', [], $meta);
        }

        $courses = $this->connection->fetchAllAssociative(
            'SELECT course.id, course.title
               FROM course
              WHERE course.id IN (:courseIds)
           ORDER BY course.title ASC, course.id ASC',
            ['courseIds' => $courseIds],
            ['courseIds' => ArrayParameterType::INTEGER],
        );
        $courseTitles = [];
        foreach ($courses as $course) {
            $courseTitles[(int) $course['id']] = (string) $course['title'];
        }
        $meta['courseOptions'] = array_map(
            static fn (array $course): array => [
                'id' => (int) $course['id'],
                'label' => (string) $course['title'],
            ],
            $courses,
        );

        $sessions = $this->connection->fetchAllAssociative(
            'SELECT session_course.c_id AS courseId,
                    session.id,
                    session.title
               FROM session_rel_course session_course
               INNER JOIN session ON session.id = session_course.session_id
              WHERE session_course.c_id IN (:courseIds)
           ORDER BY session.title ASC, session.id ASC',
            ['courseIds' => $courseIds],
            ['courseIds' => ArrayParameterType::INTEGER],
        );
        $sessionsByCourse = [];
        $sessionOptions = [];
        foreach ($sessions as $session) {
            $courseId = (int) $session['courseId'];
            $sessionId = (int) $session['id'];
            if (isset($scopedSessions[$courseId]) && !isset($scopedSessions[$courseId][$sessionId])) {
                continue;
            }
            $sessionsByCourse[$courseId][$sessionId] = (string) $session['title'];
            if (!isset($sessionOptions[$sessionId])) {
                $sessionOptions[$sessionId] = [
                    'id' => $sessionId,
                    'label' => (string) $session['title'],
                    'courseIds' => [],
                ];
            }
            $sessionOptions[$sessionId]['courseIds'][$courseId] = $courseId;
        }
        $meta['sessionOptions'] = array_values(array_map(
            static fn (array $session): array => [
                'id' => (int) $session['id'],
                'label' => (string) $session['label'],
                'courseIds' => array_values($session['courseIds']),
            ],
            $sessionOptions,
        ));

        $courseLearners = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT subscription.c_id AS courseId,
                    COUNT(DISTINCT subscription.user_id) AS totalLearners
               FROM course_rel_user subscription
              WHERE subscription.c_id IN (:courseIds)
                AND subscription.status = :studentStatus
           GROUP BY subscription.c_id',
            [
                'courseIds' => $courseIds,
                'studentStatus' => self::USER_STATUS_STUDENT,
            ],
            [
                'courseIds' => ArrayParameterType::INTEGER,
                'studentStatus' => Types::INTEGER,
            ],
        ) as $row) {
            $courseLearners[(int) $row['courseId']] = (int) $row['totalLearners'];
        }

        $sessionLearners = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT subscription.c_id AS courseId,
                    subscription.session_id AS sessionId,
                    COUNT(DISTINCT subscription.user_id) AS totalLearners
               FROM session_rel_course_rel_user subscription
              WHERE subscription.c_id IN (:courseIds)
                AND subscription.status = 0
           GROUP BY subscription.c_id, subscription.session_id',
            ['courseIds' => $courseIds],
            ['courseIds' => ArrayParameterType::INTEGER],
        ) as $row) {
            $sessionLearners[(int) $row['courseId']][(int) $row['sessionId']] = (int) $row['totalLearners'];
        }

        $attemptStats = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT attempts.c_id AS courseId,
                    attempts.exe_exo_id AS quizId,
                    attempts.session_id AS sessionId,
                    COUNT(*) AS taken,
                    SUM(CASE WHEN ROUND(attempts.bestScore) >= :scoreThreshold THEN 1 ELSE 0 END) AS passed
               FROM (
                    SELECT exercise.c_id,
                           exercise.exe_exo_id,
                           COALESCE(exercise.session_id, 0) AS session_id,
                           exercise.exe_user_id,
                           MAX(
                               CASE
                                   WHEN exercise.max_score > 0
                                   THEN exercise.score * 100 / exercise.max_score
                                   ELSE 0
                               END
                           ) AS bestScore
                      FROM track_e_exercises exercise
                     WHERE exercise.c_id IN (:courseIds)
                       AND (
                            (COALESCE(exercise.session_id, 0) = 0 AND EXISTS (
                                SELECT 1 FROM course_rel_user learner
                                 WHERE learner.c_id = exercise.c_id
                                   AND learner.user_id = exercise.exe_user_id
                                   AND learner.status = :studentStatus
                            ))
                            OR EXISTS (
                                SELECT 1 FROM session_rel_course_rel_user session_learner
                                 WHERE session_learner.c_id = exercise.c_id
                                   AND session_learner.session_id = exercise.session_id
                                   AND session_learner.user_id = exercise.exe_user_id
                                   AND session_learner.status = 0
                            )
                       )
                  GROUP BY exercise.c_id,
                           exercise.exe_exo_id,
                           COALESCE(exercise.session_id, 0),
                           exercise.exe_user_id
               ) attempts
           GROUP BY attempts.c_id, attempts.exe_exo_id, attempts.session_id',
            [
                'courseIds' => $courseIds,
                'scoreThreshold' => $scoreThreshold,
                'studentStatus' => self::USER_STATUS_STUDENT,
            ],
            [
                'courseIds' => ArrayParameterType::INTEGER,
                'studentStatus' => Types::INTEGER,
                'scoreThreshold' => Types::INTEGER,
            ],
        ) as $row) {
            $key = (int) $row['courseId'].'-'.(int) $row['quizId'].'-'.(int) $row['sessionId'];
            $attemptStats[$key] = [
                'taken' => (int) $row['taken'],
                'passed' => (int) $row['passed'],
            ];
        }

        $quizRows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT quiz.iid AS quizId,
                    quiz.title,
                    resource_link.c_id AS courseId,
                    COALESCE(resource_link.session_id, 0) AS sessionId
               FROM c_quiz quiz
               INNER JOIN resource_link
                   ON resource_link.resource_node_id = quiz.resource_node_id
              WHERE resource_link.c_id IN (:courseIds)
                AND resource_link.deleted_at IS NULL
                AND resource_link.user_id IS NULL
                AND resource_link.group_id IS NULL
                AND resource_link.usergroup_id IS NULL
           ORDER BY resource_link.c_id ASC, quiz.title ASC, quiz.iid ASC',
            ['courseIds' => $courseIds],
            ['courseIds' => ArrayParameterType::INTEGER],
        );

        // The tests of a course that hides its tool are not reported.
        $hiddenTools = array_flip(array_map('intval', $this->connection->fetchFirstColumn(
            "SELECT tool.c_id
               FROM c_tool tool
               INNER JOIN resource_link
                   ON resource_link.resource_node_id = tool.resource_node_id
                  AND resource_link.c_id = tool.c_id
                  AND COALESCE(resource_link.session_id, 0) = 0
                  AND resource_link.user_id IS NULL
                  AND resource_link.group_id IS NULL
                  AND resource_link.usergroup_id IS NULL
                  AND resource_link.deleted_at IS NULL
              WHERE tool.c_id IN (:courseIds)
                AND tool.title = 'quiz'
                AND COALESCE(tool.session_id, 0) = 0
                AND resource_link.visibility <> :published",
            ['courseIds' => $courseIds, 'published' => ResourceLink::VISIBILITY_PUBLISHED],
            ['courseIds' => ArrayParameterType::INTEGER, 'published' => Types::INTEGER],
        )));

        $contexts = [];
        $coursesWithTests = [];
        foreach ($quizRows as $quizRow) {
            $courseId = (int) $quizRow['courseId'];
            if (isset($hiddenTools[$courseId])) {
                continue;
            }
            $quizId = (int) $quizRow['quizId'];
            $resourceSessionId = (int) $quizRow['sessionId'];
            if ($resourceSessionId > 0) {
                if (isset($scopedSessions[$courseId]) && !isset($scopedSessions[$courseId][$resourceSessionId])) {
                    continue;
                }
                $sessionContexts = [
                    $resourceSessionId => $sessionsByCourse[$courseId][$resourceSessionId] ?? '',
                ];
            } else {
                $sessionContexts = isset($scopedSessions[$courseId]) ? [] : [0 => ''];
                foreach ($sessionsByCourse[$courseId] ?? [] as $courseSessionId => $courseSessionTitle) {
                    $sessionContexts[$courseSessionId] = $courseSessionTitle;
                }
            }

            foreach ($sessionContexts as $sessionId => $sessionTitle) {
                $coursesWithTests[$courseId] = true;
                $contextKey = $courseId.'-'.$quizId.'-'.$sessionId;
                $contexts[$contextKey] = [
                    'id' => $contextKey,
                    'courseId' => $courseId,
                    'course' => $courseTitles[$courseId] ?? '',
                    'quizId' => $quizId,
                    'testTitle' => (string) $quizRow['title'],
                    'test' => (string) $quizRow['title']
                        .($sessionId > 0 && '' !== $sessionTitle ? ' ('.$sessionTitle.')' : ''),
                    'sessionId' => (int) $sessionId,
                    'sessionTitle' => (string) $sessionTitle,
                ];
            }
        }

        $rows = [];
        foreach ($contexts as $examContext) {
            $courseId = (int) $examContext['courseId'];
            $quizId = (int) $examContext['quizId'];
            $sessionId = (int) $examContext['sessionId'];
            $key = $courseId.'-'.$quizId.'-'.$sessionId;
            $statistics = $attemptStats[$key] ?? ['taken' => 0, 'passed' => 0];
            $totalLearners = $sessionId > 0
                ? (int) ($sessionLearners[$courseId][$sessionId] ?? 0)
                : (int) ($courseLearners[$courseId] ?? 0);
            $taken = min($totalLearners, (int) $statistics['taken']);
            $passed = min($taken, (int) $statistics['passed']);

            $rows[] = [
                ...$examContext,
                'taken' => $taken,
                'notTaken' => max(0, $totalLearners - $taken),
                'passed' => $passed,
                'failed' => max(0, $taken - $passed),
                'totalLearners' => $totalLearners,
                'empty' => false,
            ];
        }

        foreach ($courseTitles as $courseId => $courseTitle) {
            if (isset($coursesWithTests[$courseId])) {
                continue;
            }

            $rows[] = [
                'id' => $courseId.'-empty',
                'courseId' => $courseId,
                'course' => $courseTitle,
                'quizId' => 0,
                'testTitle' => 'There is no test for the moment',
                'test' => get_lang('There is no test for the moment'),
                'sessionId' => 0,
                'sessionTitle' => '',
                'taken' => null,
                'notTaken' => null,
                'passed' => null,
                'failed' => null,
                'totalLearners' => null,
                'empty' => true,
            ];
        }

        usort(
            $rows,
            static fn (array $left, array $right): int => strcasecmp((string) $left['course'], (string) $right['course'])
                ?: strcasecmp((string) $left['test'], (string) $right['test'])
                ?: ((int) $left['sessionId'] <=> (int) $right['sessionId']),
        );
        $total = \count($rows);
        $pageRows = \array_slice($rows, $filters['offset'], $filters['itemsPerPage']);

        return $this->result(
            $filters,
            'Exam tracking',
            $total,
            [],
            [
                ['key' => 'course', 'label' => 'Courses', 'type' => 'text'],
                ['key' => 'test', 'label' => 'Tests', 'type' => 'exam-title'],
                ['key' => 'taken', 'label' => 'Taken', 'type' => 'nullable-number'],
                ['key' => 'notTaken', 'label' => 'Not taken', 'type' => 'nullable-number'],
                ['key' => 'passed', 'label' => 'Pass minimum %s', 'labelParameters' => [$scoreThreshold], 'type' => 'pass-threshold'],
                ['key' => 'failed', 'label' => 'Fail', 'type' => 'nullable-number'],
                ['key' => 'totalLearners', 'label' => 'Total learners', 'type' => 'nullable-number'],
            ],
            $pageRows,
            [],
            $meta,
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getCurrentCourses(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $courseIds = $this->allAccessUrlCourseIds($context);
        if ([] === $courseIds) {
            return $this->emptyResult($filters, 'Current courses report', $this->courseColumns());
        }

        return $this->getCourses($context, $filters, true);
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getCertificates(GlobalReportingContext $context, array $filters, bool $expiredOnly = false): array
    {
        $this->assertCertificateReportAccess($context);

        $title = $expiredOnly ? 'Expired certificates' : 'See list of learner certificates';
        $columns = $this->certificateColumns();
        $studentIds = $context->isAdministrator
            ? $this->allAccessUrlUserIds($context)
            : $this->dashboardQueryService->getScopedUserIds($context, self::USER_STATUS_STUDENT);
        $courseIds = $context->isAdministrator
            ? $this->allAccessUrlCourseIds($context)
            : $this->getCertificateStudentCourseIds($context, $studentIds);
        $sessionIds = $context->isAdministrator
            ? $this->allAccessUrlSessionIds($context)
            : $this->getCertificateStudentSessionIds($context, $studentIds);

        $sessionOptions = $this->getCertificateSessionOptions($sessionIds);
        $courseOptions = $this->getCertificateCourseOptions($courseIds);
        $learnerOptions = $context->isStudentBoss
            ? $this->getCertificateLearnerOptions($studentIds)
            : [];

        $monthOptions = [];
        for ($month = 1; $month <= 12; ++$month) {
            $monthOptions[] = [
                'label' => \sprintf('%02d', $month),
                'value' => $month,
            ];
        }

        $sessionId = (int) $filters['sessionId'];
        $courseId = (int) $filters['courseId'];
        $userId = (int) $filters['userId'];
        $month = (int) $filters['month'];
        $year = (string) $filters['year'];

        if ('' !== $year && 1 !== preg_match('/^\d{4}$/', $year)) {
            throw new BadRequestHttpException('The certificate year must contain four digits.');
        }

        if ($sessionId > 0 && !\in_array($sessionId, $sessionIds, true)) {
            throw new AccessDeniedHttpException('The selected session is outside your reporting scope.');
        }

        if ($courseId > 0 && !\in_array($courseId, $courseIds, true)) {
            throw new AccessDeniedHttpException('The selected course is outside your reporting scope.');
        }

        if ($sessionId > 0 && $courseId > 0) {
            $courseBelongsToSession = (bool) $this->connection->fetchOne(
                'SELECT 1
                   FROM session_rel_course session_course
                  WHERE session_course.session_id = :sessionId
                    AND session_course.c_id = :courseId
                  LIMIT 1',
                [
                    'sessionId' => $sessionId,
                    'courseId' => $courseId,
                ],
                [
                    'sessionId' => Types::INTEGER,
                    'courseId' => Types::INTEGER,
                ],
            );
            if (!$courseBelongsToSession) {
                throw new BadRequestHttpException('The selected course does not belong to the selected session.');
            }
        }

        if ($userId > 0 && (!$context->isStudentBoss || !\in_array($userId, $studentIds, true))) {
            throw new AccessDeniedHttpException('The selected learner is outside your reporting scope.');
        }

        $hasCertificateTables = $this->hasTables(['gradebook_certificate', 'gradebook_category']);
        $yearOptions = [];

        if ($hasCertificateTables && [] !== $studentIds && [] !== $courseIds) {
            $yearWhere = [
                'certificate.user_id IN (:yearUserIds)',
                'category.c_id IN (:yearCourseIds)',
            ];
            $yearParameters = [
                'yearUserIds' => $studentIds,
                'yearCourseIds' => $courseIds,
            ];
            $yearTypes = [
                'yearUserIds' => ArrayParameterType::INTEGER,
                'yearCourseIds' => ArrayParameterType::INTEGER,
            ];

            if ([] === $sessionIds) {
                $yearWhere[] = 'COALESCE(category.session_id, 0) = 0';
            } else {
                $yearWhere[] = '(COALESCE(category.session_id, 0) = 0 OR category.session_id IN (:yearSessionIds))';
                $yearParameters['yearSessionIds'] = $sessionIds;
                $yearTypes['yearSessionIds'] = ArrayParameterType::INTEGER;
            }

            $certificateYear = $this->dialect()->dateFormat('certificate.created_at', '%Y');
            $availableYears = $this->connection->fetchFirstColumn(
                'SELECT DISTINCT '.$certificateYear.' AS certificateYear
                   FROM gradebook_certificate certificate
                   INNER JOIN gradebook_category category ON category.id = certificate.cat_id
                  WHERE '.implode(' AND ', $yearWhere).
                ' ORDER BY certificateYear DESC',
                $yearParameters,
                $yearTypes,
            );

            foreach ($availableYears as $availableYear) {
                $yearValue = (int) $availableYear;
                if ($yearValue <= 0) {
                    continue;
                }

                $yearOptions[] = [
                    'label' => (string) $yearValue,
                    'value' => (string) $yearValue,
                ];
            }
        }

        $meta = [
            'supportsKeyword' => false,
            'supportsReset' => true,
            'canExportCsv' => false,
            'canExportXlsx' => false,
            'supportsLearnerFilter' => $context->isStudentBoss,
            'sessionOptions' => $sessionOptions,
            'courseOptions' => $courseOptions,
            'monthOptions' => $monthOptions,
            'yearOptions' => $yearOptions,
            'learnerOptions' => $learnerOptions,
            'selectedSessionId' => $sessionId,
            'selectedCourseId' => $courseId,
            'selectedMonth' => $month,
            'selectedYear' => $year,
            'selectedUserId' => $userId,
            'searchPerformed' => true,
            'exportAllUrl' => null,
        ];

        if (!$hasCertificateTables || [] === $studentIds || [] === $courseIds) {
            return $this->result($filters, $title, 0, [], $columns, [], [], $meta);
        }

        $where = [
            'certificate.user_id IN (:scopedUserIds)',
            'category.c_id IN (:scopedCourseIds)',
        ];
        $parameters = [
            'scopedUserIds' => $studentIds,
            'scopedCourseIds' => $courseIds,
        ];
        $types = [
            'scopedUserIds' => ArrayParameterType::INTEGER,
            'scopedCourseIds' => ArrayParameterType::INTEGER,
        ];

        if ($expiredOnly) {
            // Only certificates whose UTC calendar expiry date is before today are expired.
            // A NULL expiry date means the certificate does not expire.
            $where[] = 'certificate.expiry_date < :expiryCutoff';
            $parameters['expiryCutoff'] = new DateTimeImmutable('today', new DateTimeZone('UTC'));
            $types['expiryCutoff'] = Types::DATE_IMMUTABLE;

            $keyword = trim((string) $filters['keyword']);
            if ('' !== $keyword) {
                $where[] = "(CONCAT(usr.firstname, ' ', usr.lastname) LIKE :fullNameKeyword"
                    .' OR usr.username LIKE :usernameKeyword'
                    .' OR course.title LIKE :courseKeyword)';
                $parameters['fullNameKeyword'] = '%'.$keyword.'%';
                $parameters['usernameKeyword'] = '%'.$keyword.'%';
                $parameters['courseKeyword'] = '%'.$keyword.'%';
                $types['fullNameKeyword'] = Types::STRING;
                $types['usernameKeyword'] = Types::STRING;
                $types['courseKeyword'] = Types::STRING;
            }
        }

        if ([] === $sessionIds) {
            $where[] = 'COALESCE(category.session_id, 0) = 0';
        } else {
            $where[] = '(COALESCE(category.session_id, 0) = 0 OR category.session_id IN (:scopedSessionIds))';
            $parameters['scopedSessionIds'] = $sessionIds;
            $types['scopedSessionIds'] = ArrayParameterType::INTEGER;
        }

        if ($sessionId > 0) {
            $where[] = 'category.session_id = :selectedSessionId';
            $parameters['selectedSessionId'] = $sessionId;
            $types['selectedSessionId'] = Types::INTEGER;
        }

        if ($courseId > 0) {
            $where[] = 'category.c_id = :selectedCourseId';
            $parameters['selectedCourseId'] = $courseId;
            $types['selectedCourseId'] = Types::INTEGER;

            if ($sessionId <= 0) {
                $where[] = 'COALESCE(category.session_id, 0) = 0';
            }
        }

        if ($userId > 0) {
            $where[] = 'certificate.user_id = :selectedUserId';
            $parameters['selectedUserId'] = $userId;
            $types['selectedUserId'] = Types::INTEGER;
        }

        if ($month > 0) {
            $where[] = $this->dialect()->dateFormat('certificate.created_at', '%m').' = :selectedMonth';
            $parameters['selectedMonth'] = \sprintf('%02d', $month);
            $types['selectedMonth'] = Types::STRING;
        }

        if ('' !== $year) {
            $where[] = $this->dialect()->dateFormat('certificate.created_at', '%Y').' = :selectedYear';
            $parameters['selectedYear'] = \sprintf('%04d', (int) $year);
            $types['selectedYear'] = Types::STRING;
        }

        if ($courseId > 0 && !$expiredOnly) {
            $category = $this->connection->fetchAssociative(
                'SELECT category.id, course.code
                   FROM gradebook_category category
                   INNER JOIN course ON course.id = category.c_id
                   INNER JOIN access_url_rel_course access_course
                       ON access_course.c_id = course.id
                  WHERE category.c_id = :courseId
                    AND COALESCE(category.session_id, 0) = :sessionId
                    AND category.parent_id IS NULL
                    AND access_course.access_url_id = :accessUrlId
               ORDER BY category.id ASC
                  LIMIT 1',
                [
                    'courseId' => $courseId,
                    'sessionId' => $sessionId,
                    'accessUrlId' => $context->accessUrlId,
                ],
                [
                    'courseId' => Types::INTEGER,
                    'sessionId' => Types::INTEGER,
                    'accessUrlId' => Types::INTEGER,
                ],
            );

            if (false !== $category) {
                // Controlled compatibility fallback: this global HR/DRH export has a broader authorization
                // scope than the course-context Gradebook export endpoint and must remain legacy until a
                // dedicated authorization-safe global certificate export is available.
                $meta['exportAllUrl'] = '/main/gradebook/gradebook_display_certificate.php?'.http_build_query(
                    [
                        'action' => 'export_all_certificates',
                        'cidReq' => (string) $category['code'],
                        'id_session' => 0,
                        'gidReq' => 0,
                        'cat_id' => (int) $category['id'],
                    ],
                    '',
                    '&',
                    PHP_QUERY_RFC3986,
                );
            }
        }

        $from = ' FROM gradebook_certificate certificate
                  INNER JOIN user usr ON usr.id = certificate.user_id
                  INNER JOIN gradebook_category category ON category.id = certificate.cat_id
                  INNER JOIN course ON course.id = category.c_id
                  LEFT JOIN session ON session.id = category.session_id
                  INNER JOIN access_url_rel_user access_user
                      ON access_user.user_id = usr.id
                  INNER JOIN access_url_rel_course access_course
                      ON access_course.c_id = course.id
                 WHERE access_user.access_url_id = :accessUrlId
                   AND access_course.access_url_id = :accessUrlId
                   AND '.implode(' AND ', $where);

        $parameters['accessUrlId'] = $context->accessUrlId;
        $types['accessUrlId'] = Types::INTEGER;

        $total = (int) $this->connection->fetchOne(
            'SELECT COUNT(certificate.id)'.$from,
            $parameters,
            $types,
        );

        $rows = $this->connection->fetchAllAssociative(
            'SELECT certificate.id,
                    usr.id AS userId,
                    usr.firstname,
                    usr.lastname,
                    usr.username,
                    COALESCE(session.title, \'\') AS session,
                    course.title AS course,
                    certificate.created_at AS createdAt,
                    certificate.expiry_date AS expiryDate,
                    certificate.path_certificate AS certificatePath'
            .$from.
            ($expiredOnly
                ? ' ORDER BY certificate.expiry_date DESC, certificate.id DESC'
                : ' ORDER BY certificate.created_at DESC, certificate.id DESC').
            ' LIMIT :limit OFFSET :offset',
            [
                ...$parameters,
                'limit' => $filters['itemsPerPage'],
                'offset' => $filters['offset'],
            ],
            [
                ...$types,
                'limit' => Types::INTEGER,
                'offset' => Types::INTEGER,
            ],
        );

        foreach ($rows as &$row) {
            $path = trim((string) ($row['certificatePath'] ?? ''));
            $hash = '' === $path ? '' : pathinfo(basename($path), PATHINFO_FILENAME);
            $row['id'] = (int) $row['id'];
            $row['userId'] = (int) $row['userId'];
            $row['fullName'] = trim((string) $row['firstname'].' '.(string) $row['lastname']);
            // Oracle (beta) gives an empty text as NULL, and a date with its time.
            $row['session'] = (string) $row['session'];
            $row['expiryDate'] = null === $row['expiryDate'] ? null : substr((string) $row['expiryDate'], 0, 10);
            $row['certificateUrl'] = '' === $hash
                ? ''
                : '/certificates/'.rawurlencode($hash).'.html';
        }
        unset($row);

        return $this->result(
            $filters,
            $title,
            $total,
            [],
            $columns,
            $rows,
            [],
            $meta,
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function certificateColumns(): array
    {
        return [
            ['key' => 'fullName', 'label' => 'Learner', 'type' => 'text'],
            ['key' => 'session', 'label' => 'Session', 'type' => 'text'],
            ['key' => 'course', 'label' => 'Course', 'type' => 'text'],
            ['key' => 'createdAt', 'label' => 'Date', 'type' => 'datetime'],
            ['key' => 'certificateUrl', 'label' => 'Certificate', 'type' => 'certificate-link'],
        ];
    }

    /**
     * @param int[] $sessionIds
     *
     * @return array<int, array{id: int, label: string, courseIds: int[]}>
     */
    private function getCertificateSessionOptions(array $sessionIds): array
    {
        if ([] === $sessionIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT session.id,
                    session.title,
                    session_course.c_id AS courseId
               FROM session
               LEFT JOIN session_rel_course session_course
                   ON session_course.session_id = session.id
              WHERE session.id IN (:sessionIds)
           ORDER BY session.title ASC, session.id ASC, session_course.c_id ASC',
            ['sessionIds' => $sessionIds],
            ['sessionIds' => ArrayParameterType::INTEGER],
        );

        return $this->groupSessionCourseIds($rows);
    }

    /**
     * One entry per session (in the order of the rows) with its distinct course ids: the rows hold one course each.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array{id: int, label: string, courseIds: int[]}>
     */
    private function groupSessionCourseIds(array $rows): array
    {
        $sessions = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $sessions[$id] ??= ['id' => $id, 'label' => (string) $row['title'], 'courseIds' => []];
            $courseId = (int) ($row['courseId'] ?? 0);
            if (null !== ($row['courseId'] ?? null) && !\in_array($courseId, $sessions[$id]['courseIds'], true)) {
                $sessions[$id]['courseIds'][] = $courseId;
            }
        }

        return array_values($sessions);
    }

    /**
     * @param int[] $courseIds
     *
     * @return array<int, array{id: int, label: string}>
     */
    private function getCertificateCourseOptions(array $courseIds): array
    {
        if ([] === $courseIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT course.id, course.title
               FROM course
              WHERE course.id IN (:courseIds)
           ORDER BY course.title ASC, course.id ASC',
            ['courseIds' => $courseIds],
            ['courseIds' => ArrayParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => (string) $row['title'],
            ],
            $rows,
        );
    }

    /**
     * @param int[] $userIds
     *
     * @return array<int, array{id: int, label: string}>
     */
    private function getCertificateLearnerOptions(array $userIds): array
    {
        if ([] === $userIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT usr.id, usr.firstname, usr.lastname, usr.username
               FROM user usr
              WHERE usr.id IN (:userIds)
           ORDER BY usr.lastname ASC, usr.firstname ASC, usr.username ASC',
            ['userIds' => $userIds],
            ['userIds' => ArrayParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => trim(
                    (string) $row['firstname'].' '.(string) $row['lastname'].' ('.(string) $row['username'].')',
                ),
            ],
            $rows,
        );
    }

    /**
     * @param int[] $studentIds
     *
     * @return int[]
     */
    private function getCertificateStudentCourseIds(
        GlobalReportingContext $context,
        array $studentIds,
    ): array {
        if ([] === $studentIds) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (mixed $courseId): int => (int) $courseId,
            $this->connection->fetchFirstColumn(
                'SELECT direct_course.c_id
                   FROM course_rel_user direct_course
                   INNER JOIN access_url_rel_course access_course
                       ON access_course.c_id = direct_course.c_id
                  WHERE direct_course.user_id IN (:studentIds)
                    AND access_course.access_url_id = :accessUrlId
                  UNION
                 SELECT session_course.c_id
                   FROM session_rel_course_rel_user session_course
                   INNER JOIN access_url_rel_course access_course
                       ON access_course.c_id = session_course.c_id
                   INNER JOIN access_url_rel_session access_session
                       ON access_session.session_id = session_course.session_id
                  WHERE session_course.user_id IN (:studentIds)
                    AND access_course.access_url_id = :accessUrlId
                    AND access_session.access_url_id = :accessUrlId
               ORDER BY c_id',
                [
                    'studentIds' => $studentIds,
                    'accessUrlId' => $context->accessUrlId,
                ],
                [
                    'studentIds' => ArrayParameterType::INTEGER,
                    'accessUrlId' => Types::INTEGER,
                ],
            ),
        )));
    }

    /**
     * @param int[] $studentIds
     *
     * @return int[]
     */
    private function getCertificateStudentSessionIds(
        GlobalReportingContext $context,
        array $studentIds,
    ): array {
        if ([] === $studentIds) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (mixed $sessionId): int => (int) $sessionId,
            $this->connection->fetchFirstColumn(
                'SELECT session_learner.session_id
                   FROM session_rel_user session_learner
                   INNER JOIN access_url_rel_session access_session
                       ON access_session.session_id = session_learner.session_id
                  WHERE session_learner.user_id IN (:studentIds)
                    AND access_session.access_url_id = :accessUrlId
                  UNION
                 SELECT session_course.session_id
                   FROM session_rel_course_rel_user session_course
                   INNER JOIN access_url_rel_session access_session
                       ON access_session.session_id = session_course.session_id
                  WHERE session_course.user_id IN (:studentIds)
                    AND access_session.access_url_id = :accessUrlId
               ORDER BY session_id',
                [
                    'studentIds' => $studentIds,
                    'accessUrlId' => $context->accessUrlId,
                ],
                [
                    'studentIds' => ArrayParameterType::INTEGER,
                    'accessUrlId' => Types::INTEGER,
                ],
            ),
        )));
    }

    /**
     * A row for each course that the learners follow, directly or, as the former my_space/company_reports.php did for
     * the administrators and the student bosses, in a session.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getCompanyReport(GlobalReportingContext $context, array $filters): array
    {
        $this->assertCompanyReportAccess($context);
        $userFields = $this->getFilterableUserFields();
        $rows = $this->getCompanySubscriptions($context, $filters, $userFields);
        $pageRows = \array_slice($rows, (int) $filters['offset'], (int) $filters['itemsPerPage']);
        $values = $this->getUserFieldValues(array_column($pageRows, 'userId'), $userFields);
        $showGroups = $context->isStudentBoss && !$context->isHumanResourcesManager;
        $groups = [];
        foreach ($pageRows as &$row) {
            $userId = $row['userId'];
            $course = $this->courseRepository->find($row['courseId']);
            $session = $row['sessionId'] > 0 ? $this->sessionRepository->find($row['sessionId']) : null;
            $progress = $course instanceof Course ? $this->trackingStatsHelper->getLpProgressTotal($userId, $course, $session) : null;
            $row['progress'] = null !== $progress && $progress[1] > 0 ? (int) round($progress[0] / $progress[1], 1) : 0;
            $row['completedLearningPaths'] = 100 === $row['progress'] ? 'Yes' : 'No';
            foreach (array_keys($userFields) as $variable) {
                $row['extra_'.$variable] = $values[$userId][$variable] ?? '';
            }
            if ($showGroups) {
                $groups[$userId] ??= implode(', ', array_column((new UserGroupModel())->get_groups_by_user($userId), 'title'));
                $row['group'] = $groups[$userId];
            }
        }
        unset($row);
        if (!$context->showEmailAddresses) {
            $this->removeEmailFromRows($pageRows);
        }

        $columns = [
            ['key' => 'course', 'label' => 'Course', 'type' => 'text', 'sortable' => true],
            ['key' => 'user', 'label' => 'User', 'type' => 'text'],
            ...($context->showEmailAddresses
                ? [['key' => 'email', 'label' => 'E-mail', 'type' => 'text']]
                : []),
            ['key' => 'timeSeconds', 'label' => 'Man hours', 'type' => 'duration'],
            ['key' => 'certificate', 'label' => 'Generated certificate', 'type' => 'status'],
            ['key' => 'completedLearningPaths', 'label' => 'Completed learning paths', 'type' => 'status'],
            ['key' => 'progress', 'label' => 'Progress', 'type' => 'percent'],
            ...$this->userFieldColumns($userFields),
        ];
        if ($showGroups) {
            $columns[] = ['key' => 'group', 'label' => 'Group', 'type' => 'text'];
        }
        $total = \count($rows);

        return $this->result(
            $filters,
            'Corporate report',
            $total,
            [
                ['key' => 'subscriptions', 'label' => 'Subscriptions count', 'value' => $total],
                ['key' => 'users', 'label' => 'Users count', 'value' => \count(array_unique(array_column($rows, 'userId')))],
            ],
            $columns,
            $pageRows,
            [],
            ['canExportCsv' => true, 'canExportXlsx' => true, 'userFieldFilters' => $this->userFieldColumns($userFields)],
        );
    }

    /**
     * @param array<string, mixed>  $filters
     * @param array<string, string> $userFields
     *
     * @return array<int, array<string, mixed>>
     */
    private function getCompanySubscriptions(GlobalReportingContext $context, array $filters, array $userFields): array
    {
        $userIds = $context->isAdministrator
            ? $this->allAccessUrlUserIds($context)
            : $this->dashboardQueryService->getScopedUserIds($context, self::USER_STATUS_STUDENT);
        if ([] === $userIds) {
            return [];
        }

        $where = ['usr.status = :learner'];
        $parameters = [
            'accessUrlId' => $context->accessUrlId,
            'userIds' => $userIds,
            'learner' => self::USER_STATUS_STUDENT,
            'humanResources' => self::COURSE_RELATION_TYPE_HUMAN_RESOURCES,
        ];
        $types = [
            'accessUrlId' => Types::INTEGER,
            'userIds' => ArrayParameterType::INTEGER,
            'learner' => Types::INTEGER,
            'humanResources' => Types::INTEGER,
        ];
        $keyword = trim((string) $filters['keyword']);
        if ('' !== $keyword) {
            $where[] = '(course.title LIKE :keyword OR course.code LIKE :keyword OR course.visual_code LIKE :keyword'
                .' OR usr.firstname LIKE :keyword OR usr.lastname LIKE :keyword OR usr.username LIKE :keyword'
                .' OR usr.official_code LIKE :keyword OR CONCAT(usr.firstname, \' \', usr.lastname) LIKE :keyword)';
            $parameters['keyword'] = '%'.$keyword.'%';
            $types['keyword'] = Types::STRING;
        }
        $index = 0;
        foreach (array_intersect_key($filters['userFields'], $userFields) as $variable => $value) {
            $where[] = 'EXISTS (
                SELECT 1
                  FROM extra_field_values field_value
                  INNER JOIN extra_field field ON field.id = field_value.field_id
                 WHERE field_value.item_id = usr.id
                   AND field.item_type = '.ExtraField::USER_FIELD_TYPE.'
                   AND field.variable = :fieldVariable'.$index.'
                   AND field_value.field_value LIKE :fieldValue'.$index.'
            )';
            $parameters['fieldVariable'.$index] = (string) $variable;
            $parameters['fieldValue'.$index] = '%'.$value.'%';
            $types['fieldVariable'.$index] = Types::STRING;
            $types['fieldValue'.$index] = Types::STRING;
            ++$index;
        }

        $subscriptions = 'SELECT user_id, c_id, 0 AS session_id
                            FROM course_rel_user
                           WHERE relation_type <> :humanResources AND user_id IN (:userIds)';
        if ($context->isAdministrator || ($context->isStudentBoss && !$context->isHumanResourcesManager)) {
            $subscriptions .= ' UNION
                          SELECT session_subscription.user_id, session_subscription.c_id, session_subscription.session_id
                            FROM session_rel_course_rel_user session_subscription
                            INNER JOIN access_url_rel_session access_session
                                ON access_session.session_id = session_subscription.session_id
                               AND access_session.access_url_id = :accessUrlId
                           WHERE session_subscription.user_id IN (:userIds)';
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT course.id AS courseId,
                    course.title AS courseTitle,
                    subscription.session_id AS sessionId,
                    session.title AS sessionTitle,
                    usr.id AS userId,
                    CONCAT(usr.firstname, \' \', usr.lastname) AS user,
                    usr.email,
                    COALESCE(access_metrics.timeSeconds, 0) AS timeSeconds,
                    CASE WHEN EXISTS (
                        SELECT 1
                          FROM gradebook_certificate certificate
                          INNER JOIN gradebook_category category ON category.id = certificate.cat_id
                         WHERE category.c_id = course.id
                           AND COALESCE(category.session_id, 0) = subscription.session_id
                           AND certificate.user_id = usr.id
                    ) THEN \'Yes\' ELSE \'No\' END AS certificate
               FROM ('.$subscriptions.') subscription
               INNER JOIN user usr ON usr.id = subscription.user_id
               INNER JOIN course ON course.id = subscription.c_id
               INNER JOIN access_url_rel_course access_course
                   ON access_course.c_id = course.id AND access_course.access_url_id = :accessUrlId
               LEFT JOIN session ON session.id = subscription.session_id
               LEFT JOIN (
                    SELECT user_id, c_id, COALESCE(session_id, 0) AS session_id,
                           SUM('.$this->sessionTimeLimit->sql('login_course_date', 'COALESCE(logout_course_date, login_course_date)').') AS timeSeconds
                      FROM track_e_course_access
                     WHERE user_id IN (:userIds)
                  GROUP BY user_id, c_id, COALESCE(session_id, 0)
               ) access_metrics
                   ON access_metrics.user_id = usr.id
                  AND access_metrics.c_id = course.id
                  AND access_metrics.session_id = subscription.session_id
              WHERE '.implode(' AND ', $where).'
           ORDER BY course.title '.$this->direction((string) $filters['direction']).', usr.lastname ASC, usr.firstname ASC,
                    usr.id ASC, course.id ASC, subscription.session_id ASC',
            $parameters,
            $types,
        );

        return array_map(static function (array $row): array {
            $sessionId = (int) $row['sessionId'];

            return [
                'id' => $row['courseId'].'-'.$row['userId'].($sessionId > 0 ? '-'.$sessionId : ''),
                'courseId' => (int) $row['courseId'],
                'sessionId' => $sessionId,
                'course' => $row['courseTitle'].($sessionId > 0 ? ' ('.$row['sessionTitle'].')' : ''),
                'userId' => (int) $row['userId'],
                'user' => (string) $row['user'],
                'email' => (string) $row['email'],
                'timeSeconds' => (int) $row['timeSeconds'],
                'certificate' => (string) $row['certificate'],
            ];
        }, $rows);
    }

    /**
     * The user fields that are filters, with their names: the ones of the corporate reports.
     *
     * @return array<string, string>
     */
    private function getFilterableUserFields(): array
    {
        return array_column(UserManager::get_extra_fields(0, 100, null, 'ASC', true, true), 3, 1);
    }

    /**
     * @param array<string, string> $userFields
     *
     * @return array<int, array<string, string>>
     */
    private function userFieldColumns(array $userFields): array
    {
        $columns = [];
        foreach ($userFields as $variable => $label) {
            $columns[] = ['key' => 'extra_'.$variable, 'label' => $label, 'type' => 'text'];
        }

        return $columns;
    }

    /**
     * @param int[]                 $userIds
     * @param array<string, string> $userFields
     *
     * @return array<int, array<string, string>> values by user and field
     */
    private function getUserFieldValues(array $userIds, array $userFields): array
    {
        if ([] === $userIds || [] === $userFields) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT field_value.item_id AS userId, field.variable, field_value.field_value AS value
               FROM extra_field_values field_value
               INNER JOIN extra_field field ON field.id = field_value.field_id
              WHERE field_value.item_id IN (:userIds)
                AND field.item_type = :itemType
                AND field.variable IN (:variables)
           ORDER BY field_value.id ASC',
            ['userIds' => array_values(array_unique($userIds)), 'itemType' => ExtraField::USER_FIELD_TYPE, 'variables' => array_map('strval', array_keys($userFields))],
            ['userIds' => ArrayParameterType::INTEGER, 'itemType' => Types::INTEGER, 'variables' => ArrayParameterType::STRING],
        );
        $values = [];
        foreach ($rows as $row) {
            $values[(int) $row['userId']][(string) $row['variable']] ??= (string) $row['value'];
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getCompanySummary(GlobalReportingContext $context, array $filters): array
    {
        $this->assertCompanyReportAccess($context);
        // The company is the group of the rows, not one of their fields.
        $filterFields = $this->getFilterableUserFields();
        $userFields = array_diff_key($filterFields, ['company' => true, 'ruc' => true]);
        $items = $this->getCompanySubscriptions($context, $filters, $filterFields);
        $userIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row['userId'],
            $items,
        )));
        $organizationByUser = $this->getOrganizationValues($userIds);
        $values = $this->getUserFieldValues($userIds, $userFields);
        $summary = [];
        foreach ($items as $item) {
            $organization = $organizationByUser[(int) $item['userId']] ?? 'Without organization';
            if (!isset($summary[$organization])) {
                $summary[$organization] = [
                    'id' => md5($organization),
                    'company' => $organization,
                    'timeSeconds' => 0,
                    'subscriptions' => 0,
                    'users' => [],
                    'certificates' => 0,
                    'fields' => [],
                ];
            }
            // As before, each field shows the first value found among the users of the company.
            $summary[$organization]['fields'] += array_filter(
                $values[(int) $item['userId']] ?? [],
                static fn (string $value): bool => '' !== $value,
            );
            $summary[$organization]['timeSeconds'] += (int) $item['timeSeconds'];
            ++$summary[$organization]['subscriptions'];
            $summary[$organization]['users'][(int) $item['userId']] = true;
            if ('Yes' === $item['certificate']) {
                ++$summary[$organization]['certificates'];
            }
        }

        $rows = [];
        foreach ($summary as $row) {
            $userCount = \count($row['users']);
            $fields = [];
            foreach (array_keys($userFields) as $variable) {
                $fields['extra_'.$variable] = $row['fields'][$variable] ?? '';
            }
            $rows[] = $fields + [
                'id' => $row['id'],
                'company' => $row['company'],
                'timeSeconds' => $row['timeSeconds'],
                'subscriptions' => $row['subscriptions'],
                'users' => $userCount,
                'averageTimeSeconds' => $userCount > 0 ? (int) round($row['timeSeconds'] / $userCount) : 0,
                'certificates' => $row['certificates'],
            ];
        }
        usort($rows, static fn (array $left, array $right): int => strcasecmp($left['company'], $right['company']));
        $total = \count($rows);

        return $this->result(
            $filters,
            'Corporate report, short version',
            $total,
            [['key' => 'companies', 'label' => 'Company', 'value' => $total]],
            [
                ['key' => 'company', 'label' => 'Company', 'type' => 'text'],
                ['key' => 'timeSeconds', 'label' => 'Hours of accumulated training', 'type' => 'duration'],
                ['key' => 'subscriptions', 'label' => 'Subscriptions count', 'type' => 'number'],
                ['key' => 'users', 'label' => 'Users count', 'type' => 'number'],
                ['key' => 'averageTimeSeconds', 'label' => 'Avg hours/student', 'type' => 'duration'],
                ['key' => 'certificates', 'label' => 'Certificates count', 'type' => 'number'],
                ...$this->userFieldColumns($userFields),
            ],
            \array_slice($rows, $filters['offset'], $filters['itemsPerPage']),
            [],
            ['canExportCsv' => true, 'canExportXlsx' => true, 'userFieldFilters' => $this->userFieldColumns($filterFields)],
        );
    }

    /**
     * The questions of the tests of the learning paths of a course, or, by session, the average score of its users in
     * those tests.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getLearningResults(GlobalReportingContext $context, array $filters, bool $bySession): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $title = $bySession
            ? 'Results of learning paths exercises by session'
            : 'Learning paths exercises results list';
        $courseId = (int) $filters['courseId'];
        $sessionId = (int) $filters['sessionId'];
        $courseOptions = $this->getAdminCourseOptions($context);
        $sessionOptions = $this->getAdminSessionOptions($context, $bySession ? 0 : $courseId);
        if ($bySession && $sessionId <= 0) {
            $sessionId = (int) ($sessionOptions[0]['id'] ?? 0);
        }

        $meta = [
            'supportsCourse' => !$bySession,
            'supportsSession' => true,
            'requiresCourse' => !$bySession,
            'requiresSession' => $bySession,
            'courseOptions' => $courseOptions,
            'sessionOptions' => $sessionOptions,
            'selectedSessionId' => $sessionId,
            'submitLabel' => 'Filter',
            'canExportCsv' => true,
            'canExportXlsx' => true,
            'notices' => $bySession
                ? ['Learner score average is calculated bases on all learning paths and all attempts']
                : [
                    'These questions have been taken from the learning paths',
                    'All learners attempts are considered',
                ],
        ];

        if ($bySession ? $sessionId <= 0 : $courseId <= 0) {
            return $this->result($filters, $title, 0, [], [], [], [], $meta);
        }
        if ($sessionId > 0 && !\in_array($sessionId, array_column($sessionOptions, 'id'), true)) {
            throw new AccessDeniedHttpException('The requested session is outside the reporting scope.');
        }
        $session = $sessionId > 0 ? $this->sessionRepository->find($sessionId) : null;

        if (!$bySession) {
            $course = \in_array($courseId, array_column($courseOptions, 'id'), true) ? $this->courseRepository->find($courseId) : null;
            if (null === $course) {
                throw new AccessDeniedHttpException('The requested course is outside the reporting scope.');
            }

            $rows = array_map(
                static fn (array $question): array => [
                    'id' => $question['id'],
                    'title' => '' !== $question['title']
                        ? $question['title']
                        : get_lang('Untitled').' '.get_lang('Question').' #'.$question['id'],
                    'score' => $question['averageMarks'].' / '.$question['weighting'],
                    'quantity' => $question['quantity'],
                ],
                $this->learningPathExerciseResults->getQuestions($course, $session)
            );

            return $this->result(
                $filters,
                $title,
                \count($rows),
                [],
                [
                    ['key' => 'title', 'label' => 'Question', 'type' => 'text'],
                    ['key' => 'score', 'label' => 'Average score', 'prefix' => (string) $course->getVisualCode(), 'type' => 'text'],
                    ['key' => 'quantity', 'label' => 'Quantity', 'type' => 'number'],
                ],
                \array_slice($rows, $filters['offset'], $filters['itemsPerPage']),
                [],
                $meta,
            );
        }

        return $this->getSessionExerciseResults($session, $filters, $title, $meta);
    }

    /**
     * A row for each user of the session, with his average score and attempts in each course, and a last one with the
     * averages of the courses.
     *
     * @param array<string, mixed> $filters
     * @param array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    private function getSessionExerciseResults(Session $session, array $filters, string $title, array $meta): array
    {
        $columns = [['key' => 'user', 'label' => 'User', 'type' => 'text']];
        $scores = [];
        foreach (SessionManager::get_course_list_by_session_id((int) $session->getId()) as $sessionCourse) {
            $course = $this->courseRepository->find((int) $sessionCourse['real_id']);
            if (null === $course) {
                continue;
            }
            $key = 'course'.$course->getId();
            $columns[] = ['key' => $key, 'label' => 'Average score', 'prefix' => (string) $course->getTitle(), 'type' => 'text'];
            $scores[$key] = $this->learningPathExerciseResults->getScoresByUser($course, $session);
        }
        $columns[] = ['key' => 'averageScore', 'label' => 'Average score', 'type' => 'text'];
        $columns[] = ['key' => 'lastAccess', 'label' => 'Last connexion date', 'type' => 'date-status'];

        $rows = [];
        $courseScores = array_fill_keys(array_keys($scores), []);
        $averages = [];
        // A user of several access URLs comes once for each one.
        foreach (array_column(SessionManager::get_users_by_session((int) $session->getId()), null, 'user_id') as $userId => $user) {
            $row = ['id' => (int) $userId, 'user' => trim($user['firstname'].' '.$user['lastname'])];
            $userScores = [];
            foreach ($scores as $key => $scoresByUser) {
                $result = $scoresByUser[(int) $userId] ?? null;
                $row[$key] = null === $result ? null : $result['score'].'% ('.$result['attempts'].' '.get_lang('Attempts').')';
                if (null !== $result) {
                    $userScores[] = $courseScores[$key][] = $result['score'];
                }
            }
            $row['averageScore'] = null;
            if ([] !== $userScores) {
                $averages[] = $userAverage = round(array_sum($userScores) / \count($userScores), 2);
                $row['averageScore'] = $userAverage.'%';
            }
            $rows[] = $row;
        }

        $pageRows = \array_slice($rows, $filters['offset'], $filters['itemsPerPage']);
        if ([] !== $pageRows) {
            $lastLogins = $this->connection->fetchAllKeyValue(
                'SELECT login_user_id, MAX(login_date) FROM track_e_login WHERE login_user_id IN (:userIds) GROUP BY login_user_id',
                ['userIds' => array_column($pageRows, 'id')],
                ['userIds' => ArrayParameterType::INTEGER]
            );
            foreach ($pageRows as &$row) {
                $row['lastAccess'] = api_get_local_time($lastLogins[$row['id']] ?? null, null, null, true);
            }
            unset($row);

            $average = static fn (array $values): float => round(array_sum($values) / \count($values), 2);
            $pageRows[] = [
                'id' => 'average',
                'user' => get_lang('Average score'),
                ...array_map(static fn (array $values): string => [] === $values ? '0%' : $average($values).'%', $courseScores),
                'averageScore' => [] === $averages ? null : $average($averages).'%',
                'lastAccess' => null,
                'isSummary' => true,
            ];
        }

        return $this->result($filters, $title, \count($rows), [], $columns, $pageRows, [], $meta);
    }

    /**
     * The attempts at a test in every session, with the score of each question category (formerly
     * my_space/exercise_category_report.php). ExerciseLib computes the scores, as in the report of the test.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getExerciseCategories(GlobalReportingContext $context, array $filters, bool $forExport): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $title = 'Exercise report by category for all sessions';
        $courseId = (int) $filters['courseId'];
        $exerciseId = (int) $filters['exerciseId'];
        $meta = [
            'supportsStartDate' => true,
            'supportsCourse' => true,
            'supportsExercise' => true,
            'courseOptions' => $this->getAdminCourseOptions($context),
            'exerciseOptions' => $this->getAdminExerciseOptions($courseId),
            'submitLabel' => 'Search',
            'canExportCsv' => true,
            'canExportXlsx' => true,
        ];

        if ($courseId <= 0 || $exerciseId <= 0) {
            return $this->result($filters, $title, 0, [], [], [], [], $meta);
        }
        if (!\in_array($courseId, $this->allAccessUrlCourseIds($context), true)) {
            throw new AccessDeniedHttpException('The requested course is outside the current access URL.');
        }

        $userFields = $this->getExerciseCategoryUserFields();
        $columns = [
            ['key' => 'firstname', 'label' => 'First name', 'type' => 'text', 'sortable' => true],
            ['key' => 'lastname', 'label' => 'Last name', 'type' => 'text', 'sortable' => true],
            ['key' => 'username', 'label' => 'Login', 'type' => 'text', 'sortable' => true],
        ];
        foreach ($userFields as $variable => $label) {
            $columns[] = ['key' => $variable, 'label' => $label, 'type' => 'text'];
        }
        array_push(
            $columns,
            ['key' => 'session', 'label' => 'Session', 'type' => 'text'],
            ['key' => 'session_access_start_date', 'label' => 'Access start date', 'type' => 'text'],
            ['key' => 'exe_date', 'label' => 'Start date', 'type' => 'text', 'sortable' => true],
        );
        $scores = ['score' => ['Score', 'score_percentage', 'only_score', 'total']];
        foreach (TestCategory::getListOfCategoriesIDForTest($exerciseId, $courseId) as $categoryId => $category) {
            $key = 'category_'.$categoryId;
            $scores[$key] = [strip_tags((string) $category['title']), $key.'_score_percentage', $key.'_only_score', $key.'_total'];
        }
        foreach ($scores as $key => [$label, $percentage, $score, $maximum]) {
            // The file has the percentage, the score and the maximum in separate columns.
            if ($forExport) {
                $columns[] = ['key' => $percentage, 'label' => $label.' - Percentage', 'type' => 'text'];
                $columns[] = ['key' => $score, 'label' => $label.' - Note', 'type' => 'text'];
                $columns[] = ['key' => $maximum, 'label' => $label.' - Test', 'type' => 'text'];
            } else {
                $columns[] = ['key' => $key, 'label' => $label, 'type' => 'text', 'sortable' => 'score' === $key];
            }
        }

        $conditions = ['finished_only' => true];
        if (null !== $filters['startDate']) {
            $conditions['exe_date_after'] = $filters['startDate']->format('Y-m-d');
        }
        $sort = (string) $filters['sort'];
        // The results are empty in the student view, which an administrator may have left on in a course.
        $studentView = ChamiloSession::read('studentview');
        ChamiloSession::erase('studentview');

        try {
            $attempts = ExerciseLib::get_exam_results_data(
                (int) $filters['offset'],
                (int) $filters['itemsPerPage'],
                \in_array($sort, ['firstname', 'lastname', 'username', 'exe_date', 'score'], true) ? $sort : 'firstname',
                $this->direction((string) $filters['direction']),
                $exerciseId,
                $conditions,
                false,
                $courseId,
                true,
                true,
                array_keys($userFields),
                true,
                'true' === $this->getSettingValue($context, 'exercise_category_round_score_in_export'),
            );
            $total = (int) ExerciseLib::get_count_exam_results($exerciseId, $conditions, $courseId, true);
        } finally {
            if (null !== $studentView) {
                ChamiloSession::write('studentview', $studentView);
            }
        }

        $rows = [];
        foreach (\is_array($attempts) ? $attempts : [] as $attempt) {
            $row = ['id' => (int) $attempt['exe_id']];
            foreach ($columns as ['key' => $key]) {
                // The scores and the values of the user fields come as HTML.
                $row[$key] = trim(html_entity_decode(strip_tags((string) ($attempt[$key] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            $rows[] = $row;
        }

        return $this->result(
            $filters,
            $title,
            $total,
            [],
            $columns,
            $rows,
            [],
            $meta,
        );
    }

    /**
     * The user fields of exercise.exercise_category_report_user_extra_fields that exist, with their names.
     *
     * @return array<string, string>
     */
    private function getExerciseCategoryUserFields(): array
    {
        $setting = api_get_setting('exercise.exercise_category_report_user_extra_fields', true);
        $names = [];
        foreach (\is_array($setting) ? (array) ($setting['fields'] ?? []) : [] as $variable) {
            $field = (new LegacyExtraField('user'))->get_handler_field_info_by_field_variable((string) $variable);
            if (\is_array($field)) {
                $names[(string) $variable] = (string) $field['display_text'];
            }
        }

        return $names;
    }

    /**
     * The administrators of the platform, with their e-mail (formerly my_space/admin.php).
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getAdministrators(array $filters, bool $forExport): array
    {
        $firstNameFirst = $forExport
            ? $this->nameConventionHelper->isFirstNameFirst()
            : $this->nameConventionHelper->isSortedByFirstName();
        $rows = array_map(
            static fn (array $user): array => [
                'id' => (int) $user['user_id'],
                'firstname' => (string) $user['firstname'],
                'lastname' => (string) $user['lastname'],
                'email' => (string) $user['email'],
                'emailUrl' => '' === (string) $user['email'] ? null : 'mailto:'.$user['email'],
            ],
            UserManager::getAdministratorRows($firstNameFirst),
        );
        $columns = [
            ['key' => 'firstname', 'label' => 'First name', 'type' => 'text'],
            ['key' => 'lastname', 'label' => 'Last name', 'type' => 'text'],
        ];
        if (!$this->nameConventionHelper->isFirstNameFirst()) {
            $columns = array_reverse($columns);
        }
        $columns[] = ['key' => 'email', 'label' => 'E-mail', 'type' => 'link', 'urlKey' => 'emailUrl'];

        return $this->result(
            $filters,
            'Administrators',
            \count($rows),
            [],
            $columns,
            \array_slice($rows, (int) $filters['offset'], (int) $filters['itemsPerPage']),
            [],
            ['canExportCsv' => true, 'canExportXlsx' => true],
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getSurveyReport(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $columns = [
            ['key' => 'course', 'label' => 'Course', 'type' => 'text'],
            ['key' => 'title', 'label' => 'Survey', 'type' => 'html'],
            ['key' => 'answers', 'label' => 'Answers', 'type' => 'number'],
        ];
        $meta = [
            'renderMode' => 'survey-user',
            'supportsUser' => true,
            'requiresUser' => true,
            'userOptions' => $this->getAdminUserOptions($context, null, 0, 0),
            'submitLabel' => 'Search',
            'canExportCsv' => true,
            'canExportXlsx' => true,
        ];

        if (!$this->hasTables(['c_survey', 'c_survey_answer', 'resource_link'])) {
            return $this->emptyResult($filters, 'Surveys report', $columns, $meta);
        }

        if ((int) $filters['userId'] <= 0) {
            return $this->result($filters, 'Surveys report', 0, [], $columns, [], [], $meta);
        }

        $allowedUserIds = $this->allAccessUrlUserIds($context);
        if (!\in_array((int) $filters['userId'], $allowedUserIds, true)) {
            throw new AccessDeniedHttpException('The requested user is outside the current access URL.');
        }

        $courseIds = $this->allAccessUrlCourseIds($context);
        if ([] === $courseIds) {
            return $this->result($filters, 'Surveys report', 0, [], $columns, [], [], $meta);
        }

        $selectedUser = $this->userRepository->find((int) $filters['userId']);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT survey.iid AS id,
                    course.title AS course,
                    survey.title,
                    COUNT(answer.iid) AS answers
               FROM c_survey survey
               INNER JOIN resource_link ON resource_link.resource_node_id = survey.resource_node_id
               INNER JOIN course ON course.id = resource_link.c_id
               INNER JOIN c_survey_answer answer
                   ON answer.survey_id = survey.iid
                  AND answer.user = :userId
              WHERE resource_link.c_id IN (:courseIds)
                AND resource_link.deleted_at IS NULL
           GROUP BY survey.iid, course.title, survey.title
           ORDER BY course.title ASC, survey.title ASC',
            [
                // c_survey_answer.user is a text column (anonymous answers hold a token): compare it with a text.
                'userId' => (string) (int) $filters['userId'],
                'courseIds' => $courseIds,
            ],
            [
                'userId' => Types::STRING,
                'courseIds' => ArrayParameterType::INTEGER,
            ],
        );
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['answers'] = (int) $row['answers'];
        }
        unset($row);
        $meta['selectedUser'] = null === $selectedUser
            ? null
            : [
                'id' => (int) $selectedUser->getId(),
                'fullName' => trim($selectedUser->getFirstname().' '.$selectedUser->getLastname()),
                'username' => $selectedUser->getUsername(),
            ];

        return $this->result(
            $filters,
            'Surveys report',
            \count($rows),
            [],
            $columns,
            $rows,
            [],
            $meta,
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getTutorPlanning(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $meta = [
            'renderMode' => 'tutor-planning',
            'supportsDateRange' => true,
            'submitLabel' => 'Search',
            'canExportCsv' => false,
            'canExportXlsx' => false,
        ];
        $where = [
            'relation.relation_type = :relationType',
            'access_session.access_url_id = :accessUrlId',
        ];
        $parameters = [
            'relationType' => self::SESSION_RELATION_TYPE_GENERAL_COACH,
            'accessUrlId' => $context->accessUrlId,
        ];
        $types = [
            'relationType' => Types::INTEGER,
            'accessUrlId' => Types::INTEGER,
        ];
        if (null !== $filters['startDate']) {
            $where[] = 'session.display_start_date >= :startDate';
            $parameters['startDate'] = $filters['startDate'];
            $types['startDate'] = Types::DATE_IMMUTABLE;
        }
        if (null !== $filters['endDate']) {
            $where[] = 'session.display_start_date < :endDate';
            $parameters['endDate'] = $filters['endDate']->modify('+1 day');
            $types['endDate'] = Types::DATE_IMMUTABLE;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT usr.id,
                    CONCAT(usr.firstname, \' \', usr.lastname) AS tutor,
                    usr.username,
                    session.id AS sessionId,
                    session.title AS session,
                    session.display_start_date AS startDate,
                    session.display_end_date AS endDate
               FROM session_rel_user relation
               INNER JOIN user usr ON usr.id = relation.user_id
               INNER JOIN session ON session.id = relation.session_id
               INNER JOIN access_url_rel_session access_session
                   ON access_session.session_id = session.id
              WHERE '.implode(' AND ', $where).'
           ORDER BY usr.lastname ASC, usr.firstname ASC, session.display_start_date ASC',
            $parameters,
            $types,
        );

        $tutors = [];
        foreach ($rows as $row) {
            $userId = (int) $row['id'];
            if (!isset($tutors[$userId])) {
                $tutors[$userId] = [
                    'id' => $userId,
                    'tutor' => (string) $row['tutor'],
                    'username' => (string) $row['username'],
                    'sessions' => [],
                ];
            }
            $tutors[$userId]['sessions'][] = [
                'id' => (int) $row['sessionId'],
                'title' => (string) $row['session'],
                'startDate' => $row['startDate'],
                'endDate' => $row['endDate'],
                'url' => '/main/session/resume_session.php?id_session='.(int) $row['sessionId'],
            ];
        }

        return $this->result(
            $filters,
            'General tutor planning',
            \count($tutors),
            [],
            [],
            array_values($tutors),
            [],
            $meta,
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getQuestionStats(GlobalReportingContext $context, array $filters, bool $detailed): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $title = $detailed ? 'Detailed questions stats' : 'Question stats';
        $columns = [
            ['key' => 'course', 'label' => 'Course', 'type' => 'text'],
            ['key' => 'test', 'label' => 'Test', 'type' => 'text'],
            ['key' => 'question', 'label' => 'Question', 'type' => 'html'],
        ];
        if ($detailed) {
            $columns[] = ['key' => 'user', 'label' => 'User', 'type' => 'text'];
        }
        array_push(
            $columns,
            ['key' => 'attempts', 'label' => 'Attempts', 'type' => 'number'],
            ['key' => 'averageMarks', 'label' => 'Average score', 'type' => 'number'],
            ['key' => 'weighting', 'label' => 'Weight', 'type' => 'number'],
            ['key' => 'success', 'label' => 'Percentage', 'type' => 'percent'],
        );

        $meta = [
            'supportsCourse' => true,
            'supportsExercise' => true,
            'supportsUser' => !$detailed,
            'courseOptions' => $this->getAdminCourseOptions($context),
            'exerciseOptions' => $this->getAdminExerciseOptions((int) $filters['courseId']),
            'userOptions' => $this->getAdminUserOptions($context, null, (int) $filters['courseId'], 0),
            'submitLabel' => 'Search',
            'canExportCsv' => true,
            'canExportXlsx' => true,
        ];

        if (!$this->hasTables(['track_e_attempt', 'track_e_exercises', 'c_quiz_question', 'c_quiz'])) {
            return $this->emptyResult($filters, $title, $columns, $meta);
        }

        if ((int) $filters['courseId'] <= 0) {
            return $this->result($filters, $title, 0, [], $columns, [], [], $meta);
        }

        if (!\in_array((int) $filters['courseId'], $this->allAccessUrlCourseIds($context), true)) {
            throw new AccessDeniedHttpException('The requested course is outside the current access URL.');
        }

        $where = ['exercise.c_id = :courseId'];
        $parameters = ['courseId' => (int) $filters['courseId']];
        $types = ['courseId' => Types::INTEGER];
        if ((int) $filters['exerciseId'] > 0) {
            $where[] = 'exercise.exe_exo_id = :exerciseId';
            $parameters['exerciseId'] = (int) $filters['exerciseId'];
            $types['exerciseId'] = Types::INTEGER;
        }
        if ((int) $filters['userId'] > 0) {
            $where[] = 'exercise.exe_user_id = :userId';
            $parameters['userId'] = (int) $filters['userId'];
            $types['userId'] = Types::INTEGER;
        }

        $selectUser = $detailed
            ? ", exercise.exe_user_id AS userId, CONCAT(usr.firstname, ' ', usr.lastname) AS user"
            : '';
        $joinUser = $detailed ? 'LEFT JOIN user usr ON usr.id = exercise.exe_user_id' : '';
        $groupUser = $detailed ? ', exercise.exe_user_id, usr.firstname, usr.lastname' : '';
        $idExpression = $detailed
            ? "CONCAT(attempt.question_id, '-', exercise.exe_user_id)"
            : 'attempt.question_id';

        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.$idExpression.' AS id,
                    course.title AS course,
                    quiz.title AS test,
                    question.question,
                    COUNT(*) AS attempts,
                    ROUND(CAST(AVG(attempt.marks) AS DECIMAL(20, 4)), 2) AS averageMarks,
                    question.ponderation AS weighting'.$selectUser.'
               FROM track_e_attempt attempt
               INNER JOIN track_e_exercises exercise ON exercise.exe_id = attempt.exe_id
               INNER JOIN c_quiz_question question ON question.iid = attempt.question_id
               LEFT JOIN c_quiz quiz ON quiz.iid = exercise.exe_exo_id
               INNER JOIN course ON course.id = exercise.c_id
               '.$joinUser.'
              WHERE '.implode(' AND ', $where).'
           GROUP BY attempt.question_id, question.question, question.ponderation,
                    quiz.iid, quiz.title, course.id, course.title'.$groupUser.'
           ORDER BY quiz.title ASC, attempt.question_id ASC',
            $parameters,
            $types,
        );
        foreach ($rows as &$row) {
            $row['attempts'] = (int) $row['attempts'];
            $row['averageMarks'] = round((float) $row['averageMarks'], 2);
            $row['weighting'] = round((float) $row['weighting'], 2);
            $row['success'] = $row['weighting'] > 0.0
                ? round(100 * $row['averageMarks'] / $row['weighting'], 2)
                : 0.0;
        }
        unset($row);

        return $this->result(
            $filters,
            $title,
            \count($rows),
            [],
            $columns,
            \array_slice($rows, $filters['offset'], $filters['itemsPerPage']),
            [],
            $meta,
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getOrganizationReport(GlobalReportingContext $context, array $filters): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $userIds = $this->allAccessUrlUserIds($context);
        $organizations = $this->getOrganizationValues($userIds);
        $counts = [];
        foreach ($organizations as $organization) {
            $counts[$organization] = ($counts[$organization] ?? 0) + 1;
        }
        $rows = [];
        foreach ($counts as $organization => $users) {
            $rows[] = ['id' => md5($organization), 'organization' => $organization, 'users' => $users];
        }
        usort($rows, static fn (array $left, array $right): int => strcasecmp($left['organization'], $right['organization']));

        return $this->simpleRowsResult(
            $filters,
            'User by organization',
            $rows,
            [
                ['key' => 'organization', 'label' => 'Company', 'type' => 'text'],
                ['key' => 'users', 'label' => 'Users count', 'type' => 'number'],
            ],
        );
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getLearningPathAuthors(GlobalReportingContext $context, array $filters, bool $items): array
    {
        $this->assertAdministratorOrHumanResources($context);
        $courseIds = $this->allAccessUrlCourseIds($context);
        if ([] === $courseIds || !$this->hasTables(['resource_link', 'c_lp'])) {
            return $this->emptyResult($filters, $items ? 'LP item by author' : 'Learning path by author', []);
        }

        $itemAuthor = $this->dialect()->comparableText('field_values.field_value');
        $pathAuthor = $this->dialect()->comparableText('lp.author');
        if ($items) {
            if (!$this->hasTables(['c_lp_item', 'extra_field', 'extra_field_values'])) {
                return $this->emptyResult($filters, 'LP item by author', []);
            }
            $rows = $this->connection->fetchAllAssociative(
                "SELECT MIN(item.iid) AS id,
                        COALESCE(NULLIF(TRIM({$itemAuthor}), ''), 'Unknown') AS author,
                        COUNT(DISTINCT item.iid) AS items,
                        {$this->dialect()->groupConcatDistinct('course.title')} AS courses
                   FROM c_lp_item item
                   INNER JOIN c_lp lp ON lp.iid = item.lp_id
                   INNER JOIN resource_link ON resource_link.resource_node_id = lp.resource_node_id
                   INNER JOIN course ON course.id = resource_link.c_id
                   LEFT JOIN extra_field field ON field.variable = 'authorlpitem'
                   LEFT JOIN extra_field_values field_values
                       ON field_values.field_id = field.id AND field_values.item_id = item.iid
                  WHERE resource_link.c_id IN (:courseIds)
                    AND resource_link.deleted_at IS NULL
               GROUP BY COALESCE(NULLIF(TRIM({$itemAuthor}), ''), 'Unknown')
               ORDER BY author ASC",
                ['courseIds' => $courseIds],
                ['courseIds' => ArrayParameterType::INTEGER],
            );
        } else {
            $rows = $this->connection->fetchAllAssociative(
                "SELECT MIN(lp.iid) AS id,
                        COALESCE(NULLIF(TRIM({$pathAuthor}), ''), 'Unknown') AS author,
                        COUNT(DISTINCT lp.iid) AS items,
                        {$this->dialect()->groupConcatDistinct('course.title')} AS courses
                   FROM c_lp lp
                   INNER JOIN resource_link ON resource_link.resource_node_id = lp.resource_node_id
                   INNER JOIN course ON course.id = resource_link.c_id
                  WHERE resource_link.c_id IN (:courseIds)
                    AND resource_link.deleted_at IS NULL
               GROUP BY COALESCE(NULLIF(TRIM({$pathAuthor}), ''), 'Unknown')
               ORDER BY author ASC",
                ['courseIds' => $courseIds],
                ['courseIds' => ArrayParameterType::INTEGER],
            );
        }

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['items'] = (int) $row['items'];
            $row['courses'] = $this->dialect()->distinctList($row['courses']);
        }
        unset($row);

        return $this->simpleRowsResult(
            $filters,
            $items ? 'LP item by author' : 'Learning path by author',
            $rows,
            [
                ['key' => 'author', 'label' => 'Author', 'type' => 'text'],
                ['key' => 'items', 'label' => $items ? 'Items' : 'Learning paths', 'type' => 'number'],
                ['key' => 'courses', 'label' => 'Courses', 'type' => 'text'],
            ],
        );
    }

    /**
     * @param int[] $userIds
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function getAdminUserCourseOverview(array $userIds): array
    {
        if ([] === $userIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT membership.user_id AS userId,
                    course.id,
                    course.code,
                    course.title,
                    COALESCE((
                        SELECT SUM(
                            CASE
                                WHEN access_log.logout_course_date IS NOT NULL
                                 AND access_log.logout_course_date >= access_log.login_course_date
                                THEN '.$this->sessionTimeLimit->sql('access_log.login_course_date', 'access_log.logout_course_date').'
                                ELSE 0
                            END
                        )
                          FROM track_e_course_access access_log
                         WHERE access_log.user_id = membership.user_id
                           AND access_log.c_id = course.id
                    ), 0) AS timeSeconds,
                    COALESCE((
                        SELECT AVG(lp_view.progress)
                          FROM c_lp_view lp_view
                         WHERE lp_view.user_id = membership.user_id
                           AND lp_view.c_id = course.id
                    ), 0) AS progress,
                    COALESCE((
                        SELECT AVG(
                            CASE
                                WHEN exercise.max_score > 0
                                THEN exercise.score * 100 / exercise.max_score
                                ELSE 0
                            END
                        )
                          FROM track_e_exercises exercise
                         WHERE exercise.exe_user_id = membership.user_id
                           AND exercise.c_id = course.id
                    ), 0) AS testScore,
                    (
                        SELECT AVG(
                            CASE
                                WHEN exercise.max_score > 0
                                THEN exercise.score * 100 / exercise.max_score
                                ELSE 0
                            END
                        )
                          FROM track_e_exercises exercise
                         WHERE exercise.exe_user_id = membership.user_id
                           AND exercise.c_id = course.id
                           AND COALESCE(exercise.orig_lp_id, 0) > 0
                    ) AS averageLearningPathScore,
                    COALESCE((
                        SELECT COUNT(post.iid)
                          FROM c_forum_post post
                          INNER JOIN resource_link post_link
                              ON post_link.resource_node_id = post.resource_node_id
                         WHERE post.poster_id = membership.user_id
                           AND post_link.c_id = course.id
                           AND post_link.deleted_at IS NULL
                    ), 0) AS messages,
                    COALESCE((
                        SELECT COUNT(publication.iid)
                          FROM c_assignment publication
                          INNER JOIN resource_link publication_link
                              ON publication_link.resource_node_id = publication.resource_node_id
                         WHERE publication.user_id = membership.user_id
                           AND publication_link.c_id = course.id
                           AND publication_link.deleted_at IS NULL
                           AND publication.parent_id IS NOT NULL
                    ), 0) AS assignments,
                    COALESCE((
                        SELECT COUNT(exercise.exe_id)
                          FROM track_e_exercises exercise
                         WHERE exercise.exe_user_id = membership.user_id
                           AND exercise.c_id = course.id
                    ), 0) AS testsAnswered,
                    (
                        SELECT MAX(access_log.login_course_date)
                          FROM track_e_course_access access_log
                         WHERE access_log.user_id = membership.user_id
                           AND access_log.c_id = course.id
                    ) AS lastAccess
               FROM (
                    SELECT relation.user_id, relation.c_id
                      FROM course_rel_user relation
                     WHERE relation.user_id IN (:baseUserIds)
                       AND relation.status = :studentStatus
                    UNION
                    SELECT session_relation.user_id, session_relation.c_id
                      FROM session_rel_course_rel_user session_relation
                     WHERE session_relation.user_id IN (:sessionUserIds)
               ) membership
               INNER JOIN course ON course.id = membership.c_id
           ORDER BY membership.user_id ASC, course.title ASC, course.id ASC',
            [
                'baseUserIds' => $userIds,
                'sessionUserIds' => $userIds,
                'studentStatus' => self::USER_STATUS_STUDENT,
            ],
            [
                'baseUserIds' => ArrayParameterType::INTEGER,
                'sessionUserIds' => ArrayParameterType::INTEGER,
                'studentStatus' => Types::INTEGER,
            ],
        );

        $coursesByUser = [];
        foreach ($rows as $row) {
            $userId = (int) $row['userId'];
            $coursesByUser[$userId][] = [
                'id' => (int) $row['id'],
                'code' => (string) $row['code'],
                'title' => (string) $row['title'],
                'timeSeconds' => (int) $row['timeSeconds'],
                'progress' => round((float) $row['progress'], 2),
                'testScore' => round((float) $row['testScore'], 2),
                'averageLearningPathScore' => null === $row['averageLearningPathScore']
                    ? null
                    : round((float) $row['averageLearningPathScore'], 2),
                'messages' => (int) $row['messages'],
                'assignments' => (int) $row['assignments'],
                'testsAnswered' => (int) $row['testsAnswered'],
                'lastAccess' => $row['lastAccess'],
            ];
        }

        return $coursesByUser;
    }

    /**
     * @return array<int, array{id: int, label: string}>
     */
    private function getAdminCourseOptions(GlobalReportingContext $context): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT course.id, course.title
               FROM course
               INNER JOIN access_url_rel_course access_course
                   ON access_course.c_id = course.id
              WHERE access_course.access_url_id = :accessUrlId
           ORDER BY course.title ASC, course.id ASC',
            ['accessUrlId' => $context->accessUrlId],
            ['accessUrlId' => Types::INTEGER],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => (string) $row['title'],
            ],
            $rows,
        );
    }

    /**
     * @return array<int, array{id: int, label: string, courseIds: int[]}>
     */
    private function getAdminSessionOptions(GlobalReportingContext $context, int $courseId = 0): array
    {
        $where = ['access_session.access_url_id = :accessUrlId'];
        $parameters = ['accessUrlId' => $context->accessUrlId];
        $types = ['accessUrlId' => Types::INTEGER];
        if ($courseId > 0) {
            $where[] = 'session_course.c_id = :courseId';
            $parameters['courseId'] = $courseId;
            $types['courseId'] = Types::INTEGER;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT session.id, session.title,
                    session_course.c_id AS courseId
               FROM session
               INNER JOIN access_url_rel_session access_session
                   ON access_session.session_id = session.id
               LEFT JOIN session_rel_course session_course
                   ON session_course.session_id = session.id
              WHERE '.implode(' AND ', $where).'
           ORDER BY session.title ASC, session.id ASC, session_course.c_id ASC',
            $parameters,
            $types,
        );

        return $this->groupSessionCourseIds($rows);
    }

    /**
     * @return array<int, array{id: int, label: string}>
     */
    private function getAdminProfileOptions(): array
    {
        return [
            ['id' => self::USER_STATUS_STUDENT, 'label' => 'Learner'],
            ['id' => self::USER_STATUS_TEACHER, 'label' => 'Teacher'],
            ['id' => self::USER_STATUS_HUMAN_RESOURCES, 'label' => 'Human Resources Manager'],
        ];
    }

    /**
     * @return array<int, array{id: int, label: string, sublabel: string}>
     */
    private function getAdminUserOptions(
        GlobalReportingContext $context,
        ?int $status = null,
        int $courseId = 0,
        int $sessionId = 0,
    ): array {
        $where = [
            'access_user.access_url_id = :accessUrlId',
            'usr.active <> :softDeleted',
        ];
        $parameters = [
            'accessUrlId' => $context->accessUrlId,
            'softDeleted' => User::SOFT_DELETED,
        ];
        $types = [
            'accessUrlId' => Types::INTEGER,
            'softDeleted' => Types::INTEGER,
        ];
        if (null !== $status && $status > 0) {
            $where[] = 'usr.status = :status';
            $parameters['status'] = $status;
            $types['status'] = Types::INTEGER;
        }
        if ($courseId > 0) {
            $where[] = '(
                EXISTS (
                    SELECT 1
                      FROM course_rel_user course_user
                     WHERE course_user.user_id = usr.id
                       AND course_user.c_id = :courseId
                )
                OR EXISTS (
                    SELECT 1
                      FROM session_rel_course_rel_user session_learner
                     WHERE session_learner.user_id = usr.id
                       AND session_learner.c_id = :courseId
                )
            )';
            $parameters['courseId'] = $courseId;
            $types['courseId'] = Types::INTEGER;
        }
        if ($sessionId > 0) {
            $where[] = 'EXISTS (
                SELECT 1
                  FROM session_rel_course_rel_user session_learner
                 WHERE session_learner.user_id = usr.id
                   AND session_learner.session_id = :sessionId
            )';
            $parameters['sessionId'] = $sessionId;
            $types['sessionId'] = Types::INTEGER;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT DISTINCT usr.id, usr.firstname, usr.lastname, usr.username
               FROM user usr
               INNER JOIN access_url_rel_user access_user ON access_user.user_id = usr.id
              WHERE '.implode(' AND ', $where).'
           ORDER BY usr.lastname ASC, usr.firstname ASC, usr.username ASC',
            $parameters,
            $types,
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => trim((string) $row['firstname'].' '.(string) $row['lastname']),
                'sublabel' => (string) $row['username'],
            ],
            $rows,
        );
    }

    /**
     * @return array<int, array{id: int, label: string}>
     */
    private function getAdminExerciseOptions(int $courseId): array
    {
        if ($courseId <= 0 || !$this->hasTables(['c_quiz', 'resource_link'])) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT quiz.iid AS id, quiz.title AS label
               FROM c_quiz quiz
               INNER JOIN resource_link
                   ON resource_link.resource_node_id = quiz.resource_node_id
              WHERE resource_link.c_id = :courseId
                AND resource_link.deleted_at IS NULL
           ORDER BY quiz.title ASC, quiz.iid ASC',
            ['courseId' => $courseId],
            ['courseId' => Types::INTEGER],
        );

        return array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'label' => (string) $row['label'],
            ],
            $rows,
        );
    }

    /**
     * Port of main/mySpace/works_in_session_report.php (1.11.x): one row per learner of the session, with the
     * best score, the progress and the last sent work date of each course.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function getWorksInSession(GlobalReportingContext $context, array $filters): array
    {
        $title = 'Works in session report';
        $sessionIds = $context->isAdministrator
            ? $this->allAccessUrlSessionIds($context)
            : $this->getTrackedSessionIds($context);
        $meta = [
            'supportsKeyword' => false,
            'supportsReset' => false,
            'supportsSession' => true,
            'requiresSession' => true,
            'sessionOptions' => $this->getSessionOptionsByIds($sessionIds),
            'canExportCsv' => true,
            'canExportXlsx' => true,
        ];

        $sessionId = (int) $filters['sessionId'];
        if ($sessionId <= 0) {
            return $this->emptyResult($filters, $title, [], $meta);
        }
        if (!\in_array($sessionId, $sessionIds, true)) {
            throw new AccessDeniedHttpException('The requested session is outside your reporting scope.');
        }
        $session = $this->sessionRepository->find($sessionId);
        if (!$session instanceof Session) {
            return $this->emptyResult($filters, $title, [], $meta);
        }

        // A coach only sees the courses he coaches, and their learners.
        $isCoach = !$context->isAdministrator
            && !$context->isHumanResourcesManager
            && !$context->isSessionAdministratorOnly;
        $coachedCourseIds = $isCoach
            ? $this->getCoachedCourseIdsInSession($context->currentUserId(), $sessionId)
            : null;

        /** @var array<int, User> $users */
        $users = [];
        if (!$isCoach) {
            foreach ($session->getUsers() as $sessionRelUser) {
                if (Session::STUDENT === $sessionRelUser->getRelationType()) {
                    $users[(int) $sessionRelUser->getUser()->getId()] = $sessionRelUser->getUser();
                }
            }
        }

        // The course breaks a tie of positions: without it each database returns equal positions in its own order.
        $sessionCourses = $session->getCourses()->toArray();
        usort(
            $sessionCourses,
            static fn (SessionRelCourse $a, SessionRelCourse $b): int => [$a->getPosition(), $a->getCourse()->getId()]
                <=> [$b->getPosition(), $b->getCourse()->getId()],
        );

        /** @var array<int, Course> $courses */
        $courses = [];
        foreach ($sessionCourses as $sessionRelCourse) {
            $course = $sessionRelCourse->getCourse();
            $courseId = (int) $course->getId();
            if (null !== $coachedCourseIds && !\in_array($courseId, $coachedCourseIds, true)) {
                continue;
            }
            $courses[$courseId] = $course;
            foreach ($session->getSessionRelCourseRelUsersByStatus($course, Session::STUDENT) as $subscription) {
                $student = $subscription->getUser();
                if ($student instanceof User) {
                    $users[(int) $student->getId()] = $student;
                }
            }
        }

        uasort(
            $users,
            static fn (User $a, User $b): int => [mb_strtolower($a->getLastname()), mb_strtolower($a->getFirstname()), $a->getId()]
                <=> [mb_strtolower($b->getLastname()), mb_strtolower($b->getFirstname()), $b->getId()],
        );

        $columns = [
            ['key' => 'code', 'label' => 'Code', 'type' => 'text'],
            ['key' => 'learner', 'label' => 'Learner name', 'type' => 'text'],
            ['key' => 'timeSpent', 'label' => 'Time spent in portal', 'type' => 'duration'],
            ['key' => 'firstLogin', 'label' => 'First login in platform', 'type' => 'date'],
            ['key' => 'lastLogin', 'label' => 'Latest login in platform', 'type' => 'date'],
        ];
        foreach ($courses as $courseId => $course) {
            // The page groups the three columns under the course (group); the export names it in the first one (prefix).
            $group = ['group' => $course->getCode(), 'groupTitle' => $course->getTitle()];
            $columns[] = [
                'key' => 'score'.$courseId,
                'label' => 'Best score',
                'prefix' => $course->getCode(),
                'type' => 'percent',
            ] + $group;
            $columns[] = ['key' => 'progress'.$courseId, 'label' => 'Progress', 'type' => 'percent', 'bar' => true] + $group;
            $columns[] = ['key' => 'lastSentDate'.$courseId, 'label' => 'Last sent work date', 'type' => 'datetime'] + $group;
        }

        $pageUsers = \array_slice($users, $filters['offset'], $filters['itemsPerPage'], true);
        $connections = $this->getPlatformConnectionsByUser(array_keys($pageUsers), $context->accessUrlId);
        $lastSentDates = $this->getLastSentWorkDates($sessionId, array_keys($courses), array_keys($pageUsers));

        $rows = [];
        foreach ($pageUsers as $userId => $user) {
            $row = [
                'id' => $userId,
                'code' => $user->getOfficialCode(),
                'learner' => $this->nameConventionHelper->getCompleteName($user),
                'timeSpent' => $connections[$userId]['timeSeconds'] ?? 0,
                'firstLogin' => $connections[$userId]['firstLogin'] ?? null,
                'lastLogin' => $connections[$userId]['lastLogin'] ?? null,
            ];
            foreach ($courses as $courseId => $course) {
                $row['score'.$courseId] = null;
                $row['progress'.$courseId] = null;
                $row['lastSentDate'.$courseId] = null;
                if (!$session->hasStudentInCourse($user, $course)) {
                    continue;
                }

                $row['score'.$courseId] = $this->trackingStatsHelper->getUserLpScore($userId, $course, $session);
                $row['progress'.$courseId] = $this->trackingStatsHelper->getUserVisibleLpProgress($userId, $course, $session);
                $row['lastSentDate'.$courseId] = $lastSentDates[$userId][$courseId] ?? null;
            }
            $rows[] = $row;
        }

        return $this->result($filters, $title, \count($users), [], $columns, $rows, [], $meta);
    }

    /**
     * @param int[] $sessionIds
     *
     * @return array<int, array{id: int, label: string}>
     */
    private function getSessionOptionsByIds(array $sessionIds): array
    {
        if ([] === $sessionIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, title FROM session WHERE id IN (:sessionIds) ORDER BY title ASC, id ASC',
            ['sessionIds' => $sessionIds],
            ['sessionIds' => ArrayParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'label' => (string) $row['title']],
            $rows,
        );
    }

    /**
     * Port of Tracking::get_courses_followed_by_coach() for one session: every course when the user is a general
     * coach of the session, otherwise the courses he is course coach of.
     *
     * @return int[]
     */
    private function getCoachedCourseIdsInSession(int $userId, int $sessionId): array
    {
        return $this->fetchIntegerColumn(
            'SELECT session_course.c_id
               FROM session_rel_course session_course
              WHERE session_course.session_id = :sessionId
                AND (
                    EXISTS (SELECT 1 FROM session_rel_user general_coach
                             WHERE general_coach.session_id = session_course.session_id
                               AND general_coach.user_id = :userId
                               AND general_coach.relation_type = :generalCoachRelationType)
                 OR EXISTS (SELECT 1 FROM session_rel_course_rel_user course_coach
                             WHERE course_coach.session_id = session_course.session_id
                               AND course_coach.c_id = session_course.c_id
                               AND course_coach.user_id = :userId
                               AND course_coach.status = :courseCoachStatus)
                )',
            [
                'sessionId' => $sessionId,
                'userId' => $userId,
                'generalCoachRelationType' => self::SESSION_RELATION_TYPE_GENERAL_COACH,
                'courseCoachStatus' => self::SESSION_STATUS_COURSE_COACH,
            ],
            [
                'sessionId' => Types::INTEGER,
                'userId' => Types::INTEGER,
                'generalCoachRelationType' => Types::INTEGER,
                'courseCoachStatus' => Types::INTEGER,
            ],
        );
    }

    /**
     * @param int[] $userIds
     *
     * @return array<int, array{timeSeconds: int, firstLogin: ?string, lastLogin: ?string}>
     */
    private function getPlatformConnectionsByUser(array $userIds, int $accessUrlId): array
    {
        if ([] === $userIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT login.login_user_id AS userId,
                    MIN(login.login_date) AS firstLogin,
                    MAX(login.login_date) AS lastLogin,
                    SUM('.$this->sessionTimeLimit->sql('login.login_date', 'COALESCE(login.logout_date, login.login_date)').') AS timeSeconds
               FROM track_e_login login
              WHERE login.login_user_id IN (:userIds)
                AND (login.access_url_id = :accessUrlId OR login.access_url_id IS NULL)
           GROUP BY login.login_user_id',
            ['userIds' => $userIds, 'accessUrlId' => $accessUrlId],
            ['userIds' => ArrayParameterType::INTEGER, 'accessUrlId' => Types::INTEGER],
        );

        $connections = [];
        foreach ($rows as $row) {
            $connections[(int) $row['userId']] = [
                'timeSeconds' => (int) ($row['timeSeconds'] ?? 0),
                'firstLogin' => null === $row['firstLogin'] ? null : (string) $row['firstLogin'],
                'lastLogin' => null === $row['lastLogin'] ? null : (string) $row['lastLogin'],
            ];
        }

        return $connections;
    }

    /**
     * @param int[] $courseIds
     * @param int[] $userIds
     *
     * @return array<int, array<int, string>> sent date by user ID and course ID
     */
    private function getLastSentWorkDates(int $sessionId, array $courseIds, array $userIds): array
    {
        if ([] === $courseIds || [] === $userIds || !$this->hasTables(['c_assignment', 'resource_link'])) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT publication.user_id AS userId,
                    resource_link.c_id AS courseId,
                    MAX(publication.sent_date) AS sentDate
               FROM c_assignment publication
               INNER JOIN resource_link ON resource_link.resource_node_id = publication.resource_node_id
              WHERE resource_link.session_id = :sessionId
                AND resource_link.c_id IN (:courseIds)
                AND resource_link.deleted_at IS NULL
                AND publication.parent_id IS NOT NULL
                AND publication.user_id IN (:userIds)
           GROUP BY publication.user_id, resource_link.c_id',
            ['sessionId' => $sessionId, 'courseIds' => $courseIds, 'userIds' => $userIds],
            [
                'sessionId' => Types::INTEGER,
                'courseIds' => ArrayParameterType::INTEGER,
                'userIds' => ArrayParameterType::INTEGER,
            ],
        );

        $dates = [];
        foreach ($rows as $row) {
            if (null !== $row['sentDate']) {
                $dates[(int) $row['userId']][(int) $row['courseId']] = (string) $row['sentDate'];
            }
        }

        return $dates;
    }

    /**
     * @param array<string, mixed>             $filters
     * @param array<int, array<string, mixed>> $rows
     * @param array<int, array<string, mixed>> $columns
     *
     * @return array<string, mixed>
     */
    private function simpleRowsResult(array $filters, string $title, array $rows, array $columns): array
    {
        $total = \count($rows);

        return $this->result(
            $filters,
            $title,
            $total,
            [['key' => 'rows', 'label' => 'Results', 'value' => $total]],
            $columns,
            \array_slice($rows, $filters['offset'], $filters['itemsPerPage']),
            [],
            ['canExportCsv' => true, 'canExportXlsx' => true],
        );
    }

    /**
     * @param array<string, mixed>             $filters
     * @param array<int, array<string, mixed>> $columns
     *
     * @return array<string, mixed>
     */
    private function emptyResult(
        array $filters,
        string $title,
        array $columns,
        array $meta = ['canExportCsv' => true, 'canExportXlsx' => true],
    ): array {
        return $this->result(
            $filters,
            $title,
            0,
            [],
            $columns,
            [],
            [],
            $meta,
        );
    }

    /**
     * @param array<string, mixed>             $filters
     * @param array<int, array<string, mixed>> $summary
     * @param array<int, array<string, mixed>> $columns
     * @param array<int, array<string, mixed>> $items
     * @param array<int, array<string, mixed>> $sections
     * @param array<string, mixed>             $meta
     *
     * @return array<string, mixed>
     */
    private function result(
        array $filters,
        string $title,
        int $total,
        array $summary,
        array $columns,
        array $items,
        array $sections,
        array $meta,
    ): array {
        return [
            'title' => $title,
            'total' => $total,
            'page' => $filters['page'],
            'itemsPerPage' => $filters['itemsPerPage'],
            'summary' => $summary,
            'columns' => $columns,
            'items' => $items,
            'sections' => $sections,
            'meta' => $meta,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed>
     */
    private function normalizeFilters(array $filters, bool $forExport): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1));
        $itemsPerPage = $forExport ? 100000 : min(100, max(10, (int) ($filters['itemsPerPage'] ?? 20)));
        $active = $filters['active'] ?? null;
        if (null !== $active && '' !== (string) $active) {
            $active = (int) $active;
        } else {
            $active = null;
        }

        return [
            'page' => $page,
            'itemsPerPage' => $itemsPerPage,
            'offset' => ($page - 1) * $itemsPerPage,
            'keyword' => (string) ($filters['keyword'] ?? ''),
            'sort' => (string) ($filters['sort'] ?? ''),
            'direction' => (string) ($filters['direction'] ?? 'ASC'),
            'status' => max(0, (int) ($filters['status'] ?? 0)),
            'active' => $active,
            'sleepingDays' => max(0, (int) ($filters['sleepingDays'] ?? 0)),
            'userId' => max(0, (int) ($filters['userId'] ?? 0)),
            'courseId' => max(0, (int) ($filters['courseId'] ?? 0)),
            'sessionId' => max(0, (int) ($filters['sessionId'] ?? 0)),
            'subscriptionSessionId' => isset($filters['subscriptionSessionId'])
                && '' !== (string) $filters['subscriptionSessionId']
                ? max(0, (int) $filters['subscriptionSessionId'])
                : null,
            'month' => min(12, max(0, (int) ($filters['month'] ?? 0))),
            'year' => trim((string) ($filters['year'] ?? '')),
            'exerciseId' => max(0, (int) ($filters['exerciseId'] ?? 0)),
            'score' => min(100, max(0, (int) ($filters['score'] ?? 70))),
            'startDate' => $this->dateFilter($filters['startDate'] ?? null),
            'endDate' => $this->dateFilter($filters['endDate'] ?? null),
            'mode' => (string) ($filters['mode'] ?? ''),
            'language' => trim((string) ($filters['language'] ?? '')),
            'timeReport' => '1' === (string) ($filters['timeReport'] ?? ''),
            'userFields' => $this->userFieldFilters($filters),
        ];
    }

    /**
     * The filters on user fields come as extra_<variable>.
     *
     * @param array<string, mixed> $filters
     *
     * @return array<string, string>
     */
    private function userFieldFilters(array $filters): array
    {
        $values = [];
        foreach ($filters as $key => $value) {
            if (str_starts_with((string) $key, 'extra_') && \is_string($value) && '' !== trim($value)) {
                $values[substr((string) $key, 6)] = trim($value);
            }
        }

        return $values;
    }

    private function dateFilter(mixed $value): ?DateTimeImmutable
    {
        if (!\is_string($value) || '' === trim($value)) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));

        return false === $date ? null : $date;
    }

    private function direction(string $direction): string
    {
        return 'DESC' === strtoupper($direction) ? 'DESC' : 'ASC';
    }

    private function followedUsersTitle(?int $status): string
    {
        return match ($status) {
            self::USER_STATUS_STUDENT => 'Followed students',
            self::USER_STATUS_STUDENT_BOSS => 'Followed student bosses',
            self::USER_STATUS_TEACHER => 'Followed teachers',
            self::USER_STATUS_HUMAN_RESOURCES => 'Followed HR directors',
            default => 'Followed users',
        };
    }

    private function statusLabel(int $status): string
    {
        return match ($status) {
            self::USER_STATUS_TEACHER => 'Teacher',
            self::USER_STATUS_HUMAN_RESOURCES => 'Human resources manager',
            self::USER_STATUS_STUDENT => 'Learner',
            self::USER_STATUS_STUDENT_BOSS => 'Student boss',
            default => 'User',
        };
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function removeEmailFromRows(array &$rows): void
    {
        foreach ($rows as &$row) {
            unset($row['email']);
        }
        unset($row);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function countActiveRows(array $rows): int
    {
        return \count(array_filter($rows, static fn (array $row): bool => 'Active' === ($row['active'] ?? null)));
    }

    private function assertSectionAccess(GlobalReportingContext $context, string $section): void
    {
        if ('my-progress' === $section) {
            if ($context->blockMyProgressPage) {
                throw new AccessDeniedHttpException('The My progress page is disabled by platform configuration.');
            }

            return;
        }

        if (\in_array($section, self::ADMIN_SECTIONS, true)) {
            if (!$context->isAdministrator) {
                throw new AccessDeniedHttpException('This report is restricted to platform administrators.');
            }

            return;
        }

        if (\in_array($section, ['learners', 'learner-detail'], true)
            && ($context->canViewGlobalReports || $context->isStudentBoss)) {
            return;
        }

        if ('certificates' === $section && ($context->isAdministrator || $context->isStudentBoss)) {
            return;
        }

        if (\in_array($section, ['company', 'company-summary'], true)
            && ($context->isAdministrator || $context->isHumanResourcesManager || $context->isStudentBoss)) {
            return;
        }

        if (!$context->canViewGlobalReports) {
            throw new AccessDeniedHttpException('You are not allowed to view this global reporting section.');
        }
    }

    private function assertAdminWhenRequired(GlobalReportingContext $context, bool $required): void
    {
        if ($required) {
            $this->assertAdministratorOrHumanResources($context);
        }
    }

    private function assertAdministratorOrHumanResources(GlobalReportingContext $context): void
    {
        if (!$context->isAdministrator && !$context->isHumanResourcesManager) {
            throw new AccessDeniedHttpException('This report is restricted to administrators and human resources managers.');
        }
    }

    private function assertCertificateReportAccess(GlobalReportingContext $context): void
    {
        if (!$context->isAdministrator && !$context->isStudentBoss) {
            throw new AccessDeniedHttpException('This report is restricted to platform administrators and student bosses.');
        }
    }

    private function assertCompanyReportAccess(GlobalReportingContext $context): void
    {
        if (
            !$context->isAdministrator
            && !$context->isHumanResourcesManager
            && !$context->isStudentBoss
        ) {
            throw new AccessDeniedHttpException('This report is restricted to administrators, human resources managers, and student bosses.');
        }
    }

    /**
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $types
     *
     * @return int[]
     */
    private function fetchIntegerColumn(string $sql, array $parameters, array $types = []): array
    {
        return array_values(array_map(
            'intval',
            $this->connection->fetchFirstColumn($sql, $parameters, $types),
        ));
    }

    /**
     * @return int[]
     */
    private function allAccessUrlUserIds(GlobalReportingContext $context): array
    {
        return array_values(array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT relation.user_id
                   FROM access_url_rel_user relation
                  INNER JOIN user relation_user ON relation_user.id = relation.user_id
                  WHERE relation.access_url_id = :accessUrlId AND relation_user.active <> :softDeleted
                  ORDER BY relation.user_id',
                ['accessUrlId' => $context->accessUrlId, 'softDeleted' => User::SOFT_DELETED],
                ['accessUrlId' => Types::INTEGER, 'softDeleted' => Types::INTEGER],
            ),
        ));
    }

    /**
     * @return int[]
     */
    private function allAccessUrlCourseIds(GlobalReportingContext $context): array
    {
        return array_values(array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT c_id FROM access_url_rel_course WHERE access_url_id = :accessUrlId ORDER BY c_id',
                ['accessUrlId' => $context->accessUrlId],
                ['accessUrlId' => Types::INTEGER],
            ),
        ));
    }

    /**
     * @return int[]
     */
    private function allAccessUrlSessionIds(GlobalReportingContext $context): array
    {
        return array_values(array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                'SELECT DISTINCT session_id FROM access_url_rel_session WHERE access_url_id = :accessUrlId ORDER BY session_id',
                ['accessUrlId' => $context->accessUrlId],
                ['accessUrlId' => Types::INTEGER],
            ),
        ));
    }

    /**
     * @param int[] $userIds
     *
     * @return array<int, string>
     */
    private function getOrganizationValues(array $userIds): array
    {
        if ([] === $userIds || !$this->hasTables(['extra_field', 'extra_field_values'])) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT values_table.item_id AS userId, values_table.field_value AS organization
               FROM extra_field_values values_table
               INNER JOIN extra_field field ON field.id = values_table.field_id
              WHERE values_table.item_id IN (:userIds)
                AND field.item_type = 1
                AND field.variable IN (\'company\', \'ruc\')
           ORDER BY CASE WHEN field.variable = \'company\' THEN 0 ELSE 1 END',
            ['userIds' => $userIds],
            ['userIds' => ArrayParameterType::INTEGER],
        );
        $values = [];
        foreach ($rows as $row) {
            $userId = (int) $row['userId'];
            if (!isset($values[$userId]) && '' !== trim((string) $row['organization'])) {
                $values[$userId] = trim((string) $row['organization']);
            }
        }

        return $values;
    }

    /**
     * @param string[] $columns
     */
    private function hasColumns(string $table, array $columns): bool
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist([$table])) {
            return false;
        }

        $availableColumns = array_map(
            static fn (Column $column): string => strtolower($column->getName()),
            $schemaManager->listTableColumns($table),
        );

        foreach ($columns as $column) {
            if (!\in_array(strtolower($column), $availableColumns, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $tables
     */
    private function hasTables(array $tables): bool
    {
        $schemaManager = $this->connection->createSchemaManager();
        foreach ($tables as $table) {
            if (!$schemaManager->tablesExist([$table])) {
                return false;
            }
        }

        return true;
    }

    private function dialect(): ReportSqlDialect
    {
        return ReportSqlDialect::fromConnection($this->connection);
    }
}
