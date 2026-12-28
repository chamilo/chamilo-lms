<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookReportHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const DATE_ATOM;

/**
 * Data of the "Pending assignments" page (Vue, /courses/assignments/pending), which replaces
 * public/main/work/pending.php: the work learners submitted in the courses the user teaches or
 * coaches, so that they can be corrected from one place.
 */
#[Route('/assignments')]
final class PendingAssignmentController extends AbstractController
{
    public const int STATUS_ALL = 1;
    public const int STATUS_NOT_REVIEWED = 2;
    public const int STATUS_REVIEWED = 3;

    // api.lib.php INVITEE: invitees do not take part in the course, their work is not corrected.
    private const int USER_STATUS_INVITEE = 20;
    private const int DEFAULT_PAGE_SIZE = 20;
    private const int MAX_PAGE_SIZE = 100;

    // Sortable columns: the client only ever names a key, never an expression.
    private const array SORT_FIELDS = [
        'course' => 'c.title',
        'assignment' => 'parent.title',
        'student' => 'u.lastname',
        'title' => 'w.title',
        'qualification' => 'w.qualification',
        'sentDate' => 'w.sentDate',
        'status' => 'w.qualificatorId',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly SettingsManager $settingsManager,
        private readonly CourseRepository $courseRepository,
        private readonly GradebookReportHelper $gradebookReportHelper,
    ) {}

    #[IsGranted(new Expression("is_granted('ROLE_ADMIN') or is_granted('ROLE_TEACHER')"))]
    #[Route('/pending-data', name: 'chamilo_core_assignment_pending_data', methods: ['GET'])]
    public function pendingData(Request $request): JsonResponse
    {
        $user = $this->userHelper->getCurrent();
        $accessUrlId = (int) $this->accessUrlHelper->getCurrent()?->getId();
        session_write_close();

        $courseId = max(0, $request->query->getInt('course'));
        $status = $request->query->getInt('status', self::STATUS_ALL);
        if (!\in_array($status, [self::STATUS_ALL, self::STATUS_NOT_REVIEWED, self::STATUS_REVIEWED], true)) {
            $status = self::STATUS_ALL;
        }
        $highlight = (string) $request->query->get('highlight', '');
        if (!\in_array($highlight, [GradebookReportHelper::HIGHLIGHT_YELLOW, GradebookReportHelper::HIGHLIGHT_GREEN], true)) {
            $highlight = '';
        }
        $pageSize = min(self::MAX_PAGE_SIZE, max(1, $request->query->getInt('itemsPerPage', self::DEFAULT_PAGE_SIZE)));
        $page = max(1, $request->query->getInt('page', 1));
        $sortField = self::SORT_FIELDS[(string) $request->query->get('sort', 'sentDate')] ?? self::SORT_FIELDS['sentDate'];
        $sortOrder = 'asc' === strtolower((string) $request->query->get('order', 'desc')) ? 'ASC' : 'DESC';

        $isAdmin = $this->security->isGranted('ROLE_ADMIN');
        $userId = (int) $user?->getId();

        $qb = $this->createPendingQueryBuilder($accessUrlId, $courseId, $status);

        if (!$isAdmin && !$this->restrictToManagedContexts($qb, $userId, $accessUrlId)) {
            return $this->json([
                'items' => [],
                'totalItems' => 0,
                'courseOptions' => [],
            ]);
        }

        if ('' !== $highlight) {
            $this->restrictToHighlightedLearners($qb, $highlight);
        }

        $total = (int) (clone $qb)
            ->select('COUNT(rl.id)')
            ->getQuery()
            ->getSingleScalarResult()
        ;

        $rows = $qb
            ->select(
                'w.iid AS id',
                'w.title AS title',
                'w.description AS description',
                'w.sentDate AS sentDate',
                'w.qualification AS qualification',
                'w.qualificatorId AS qualificatorId',
                'w.extensions AS extensions',
                'w.containsFile AS containsFile',
                'rn.uuid AS resourceNodeUuid',
                'parent.iid AS assignmentId',
                'parent.title AS assignmentTitle',
                'parent.description AS assignmentDescription',
                'parent.qualification AS assignmentQualification',
                'IDENTITY(parent.resourceNode) AS assignmentNodeId',
                'u.id AS userId',
                'u.firstname AS firstname',
                'u.lastname AS lastname',
                'c.id AS courseId',
                'c.title AS courseTitle',
                'IDENTITY(rl.session) AS sessionId',
            )
            ->orderBy($sortField, $sortOrder)
            ->addOrderBy('w.iid', $sortOrder)
            ->setFirstResult(($page - 1) * $pageSize)
            ->setMaxResults($pageSize)
            ->getQuery()
            ->getArrayResult()
        ;

        return $this->json([
            'items' => array_map($this->formatRow(...), $rows),
            'totalItems' => $total,
            'courseOptions' => $isAdmin
                ? $this->getUrlCourses($accessUrlId)
                : $this->courseRepository->getCoursesManagedByUser($userId, $accessUrlId, true),
        ]);
    }

    /**
     * Submitted work (not the assignment folders, not the deleted ones) published in a course of this URL.
     */
    private function createPendingQueryBuilder(int $accessUrlId, int $courseId, int $status): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()
            ->from(CAssignment::class, 'w')
            ->innerJoin('w.publicationParent', 'parent')
            ->innerJoin('w.user', 'u')
            ->innerJoin('w.resourceNode', 'rn')
            ->innerJoin('rn.resourceLinks', 'rl')
            ->innerJoin('rl.course', 'c')
            ->where('w.active IN (0, 1)')
            ->andWhere('u.status <> :invitee')
            ->andWhere('rl.visibility = :published')
            ->andWhere(
                'c.id IN ('.$this->em->createQueryBuilder()
                    ->select('IDENTITY(urlCourse.course)')
                    ->from(AccessUrlRelCourse::class, 'urlCourse')
                    ->where('urlCourse.url = :accessUrl')
                    ->getDQL().')'
            )
            ->setParameter('invitee', self::USER_STATUS_INVITEE)
            ->setParameter('published', ResourceLink::VISIBILITY_PUBLISHED)
            ->setParameter('accessUrl', $accessUrlId)
        ;

        if ($courseId > 0) {
            $qb->andWhere('c.id = :courseId')->setParameter('courseId', $courseId);
        }

        if (self::STATUS_NOT_REVIEWED === $status) {
            $qb->andWhere('w.qualificatorId = 0');
        } elseif (self::STATUS_REVIEWED === $status) {
            $qb->andWhere('w.qualificatorId <> 0');
        }

        return $qb;
    }

    /**
     * Keeps only the work of the learners that the list view of the gradebook of the course (and session)
     * of the work highlights in $highlight. Applied to the query, so that the count and the pages follow it.
     */
    private function restrictToHighlightedLearners(QueryBuilder $qb, string $highlight): void
    {
        $authors = (clone $qb)
            ->select('DISTINCT c.id AS courseId', 'IDENTITY(rl.session) AS sessionId', 'u.id AS userId')
            ->getQuery()
            ->getArrayResult()
        ;

        $userIdsByContext = [];
        foreach ($authors as $author) {
            $userIdsByContext[$author['courseId'].'-'.(int) $author['sessionId']][] = (int) $author['userId'];
        }

        $contexts = $qb->expr()->orX();
        $index = 0;
        foreach ($userIdsByContext as $context => $userIds) {
            [$courseId, $sessionId] = array_map('intval', explode('-', (string) $context));
            $course = $this->em->find(Course::class, $courseId);
            $session = $sessionId > 0 ? $this->em->find(Session::class, $sessionId) : null;
            if (!$course instanceof Course || ($sessionId > 0 && !$session instanceof Session)) {
                continue;
            }

            $highlighted = $this->gradebookReportHelper->getHighlightedUserIds($highlight, $userIds, $course, $session);
            if ([] === $highlighted) {
                continue;
            }

            $sessionCondition = null === $session ? 'rl.session IS NULL' : 'rl.session = :hlSession'.$index;
            $contexts->add('c.id = :hlCourse'.$index.' AND '.$sessionCondition.' AND u.id IN (:hlUsers'.$index.')');
            $qb->setParameter('hlCourse'.$index, $courseId)->setParameter('hlUsers'.$index, $highlighted);
            if (null !== $session) {
                $qb->setParameter('hlSession'.$index, $sessionId);
            }
            ++$index;
        }

        if (0 === $index) {
            $qb->andWhere('1 = 0');

            return;
        }

        $qb->andWhere($contexts);
    }

    /**
     * Limits the list to the contexts the user corrects: the courses they teach (their base course
     * only, or also all its sessions with session.assignment_base_course_teacher_access_to_all_session),
     * and the course of a session they coach. A learner subscription never counts.
     *
     * @return bool false when the user corrects nothing at all
     */
    private function restrictToManagedContexts(QueryBuilder $qb, int $userId, int $accessUrlId): bool
    {
        $contexts = $qb->expr()->orX();

        $taughtCourseIds = array_map(
            'intval',
            array_column(
                $this->em->createQueryBuilder()
                    ->select('IDENTITY(cru.course) AS courseId')
                    ->from(CourseRelUser::class, 'cru')
                    ->where('cru.user = :user')
                    ->andWhere('cru.status = :teacher')
                    ->setParameter('user', $userId)
                    ->setParameter('teacher', CourseRelUser::TEACHER)
                    ->getQuery()
                    ->getArrayResult(),
                'courseId'
            )
        );

        if ([] !== $taughtCourseIds) {
            $allSessions = 'true' === $this->settingsManager->getSetting('session.assignment_base_course_teacher_access_to_all_session', true);
            $contexts->add($allSessions ? 'c.id IN (:taughtCourses)' : '(c.id IN (:taughtCourses) AND rl.session IS NULL)');
            $qb->setParameter('taughtCourses', $taughtCourseIds);
        }

        foreach ($this->getCoachContexts($userId, $accessUrlId) as $index => [$coachCourseId, $coachSessionId]) {
            $contexts->add('(c.id = :coachCourse'.$index.' AND rl.session = :coachSession'.$index.')');
            $qb
                ->setParameter('coachCourse'.$index, $coachCourseId)
                ->setParameter('coachSession'.$index, $coachSessionId)
            ;
        }

        if (0 === $contexts->count()) {
            return false;
        }

        $qb->andWhere($contexts);

        return true;
    }

    /**
     * The (course, session) pairs where the user is the coach of the course in the session, or the
     * general coach of the session (every course of it), for the sessions of this URL.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function getCoachContexts(int $userId, int $accessUrlId): array
    {
        $courseCoach = $this->em->createQueryBuilder()
            ->select('IDENTITY(scu.course) AS courseId', 'IDENTITY(scu.session) AS sessionId')
            ->from(SessionRelCourseRelUser::class, 'scu')
            ->innerJoin(AccessUrlRelSession::class, 'url', 'WITH', 'url.session = scu.session AND url.url = :accessUrl')
            ->where('scu.user = :user')
            ->andWhere('scu.status = :courseCoach')
            ->setParameter('user', $userId)
            ->setParameter('courseCoach', Session::COURSE_COACH)
            ->setParameter('accessUrl', $accessUrlId)
        ;

        $generalCoach = $this->em->createQueryBuilder()
            ->select('IDENTITY(src.course) AS courseId', 'IDENTITY(src.session) AS sessionId')
            ->from(SessionRelUser::class, 'sru')
            ->innerJoin(SessionRelCourse::class, 'src', 'WITH', 'src.session = sru.session')
            ->innerJoin(AccessUrlRelSession::class, 'url', 'WITH', 'url.session = sru.session AND url.url = :accessUrl')
            ->where('sru.user = :user')
            ->andWhere('sru.relationType = :generalCoach')
            ->setParameter('user', $userId)
            ->setParameter('generalCoach', Session::GENERAL_COACH)
            ->setParameter('accessUrl', $accessUrlId)
        ;

        // DQL has no UNION: a pair found by both queries is kept once.
        $contexts = [];
        foreach ([$courseCoach, $generalCoach] as $query) {
            foreach ($query->getQuery()->getArrayResult() as $row) {
                $pair = [(int) $row['courseId'], (int) $row['sessionId']];
                $contexts[$pair[0].'-'.$pair[1]] = $pair;
            }
        }

        return array_values($contexts);
    }

    /**
     * @return array<int, array{id: int, title: string}>
     */
    private function getUrlCourses(int $accessUrlId): array
    {
        return $this->em->createQueryBuilder()
            ->select('c.id', 'c.title')
            ->from(Course::class, 'c')
            ->innerJoin('c.urls', 'urlCourse')
            ->where('urlCourse.url = :accessUrl')
            ->orderBy('c.title')
            ->setParameter('accessUrl', $accessUrlId)
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function formatRow(array $row): array
    {
        $sentDate = $row['sentDate'] instanceof DateTime
            ? $row['sentDate']->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)
            : null;
        $qualification = (float) $row['qualification'];
        $hasFile = 0 !== (int) $row['containsFile'];

        return [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'courseId' => (int) $row['courseId'],
            'courseTitle' => (string) $row['courseTitle'],
            'sessionId' => (int) $row['sessionId'],
            'assignmentId' => (int) $row['assignmentId'],
            'assignmentTitle' => (string) $row['assignmentTitle'],
            // What the "Correct and rate" dialog shows and where it files a correction.
            'assignmentDescription' => (string) $row['assignmentDescription'],
            'assignmentQualification' => (float) $row['assignmentQualification'],
            'assignmentNodeId' => (int) $row['assignmentNodeId'],
            'description' => (string) $row['description'],
            'userId' => (int) $row['userId'],
            'fullName' => trim(trim((string) $row['firstname']).' '.trim((string) $row['lastname'])),
            // As on the legacy page, a score of 0 is shown as "no score".
            'qualification' => 0.0 === $qualification ? null : $qualification,
            'sentDate' => $sentDate,
            'reviewed' => 0 !== (int) $row['qualificatorId'],
            'hasCorrection' => '' !== trim((string) $row['extensions']),
            'downloadUuid' => $hasFile && null !== $row['resourceNodeUuid'] ? (string) $row['resourceNodeUuid'] : null,
        ];
    }
}
