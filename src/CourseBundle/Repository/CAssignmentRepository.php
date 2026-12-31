<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ResourceInterface;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CoreBundle\Service\Assignment\AssignmentGroupCategoryResolver;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentComment;
use Chamilo\CourseBundle\Entity\CAssignmentRelDocument;
use Chamilo\CourseBundle\Entity\CAssignmentRelUser;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupCategory;
use DateTimeInterface;
use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * @extends ResourceRepository<CAssignment>
 */
final class CAssignmentRepository extends ResourceRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly UserHelper $userHelper,
    ) {
        parent::__construct($registry, CAssignment::class);
    }

    /**
     * Lock the folder before checking its dependent session copies. The caller
     * must keep the transaction open until the removal or soft deletion finishes.
     * Locking scalar reads avoid stale entities and transaction snapshots.
     */
    public function lockFolderForDeletion(int $publicationId): bool
    {
        if (!$this->getEntityManager()->getConnection()->isTransactionActive()) {
            throw new LogicException('Assignment deletion requires an active transaction.');
        }

        $folder = $this->createQueryBuilder('folder')
            ->select('folder.iid')
            ->where('folder.iid = :id')
            ->andWhere("folder.filetype = 'folder'")
            ->setParameter('id', $publicationId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult()
        ;
        if (null === $folder) {
            return false;
        }

        // Not limited to one row: Oracle refuses to lock a limited query.
        $copies = $this->createQueryBuilder('copy')
            ->select('copy.iid')
            ->where('copy.publicationParent = :id')
            ->andWhere("copy.filetype = 'folder'")
            ->setParameter('id', $publicationId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getSingleColumnResult()
        ;

        return [] === $copies;
    }

    public function delete(ResourceInterface $resource): void
    {
        if (!$resource instanceof CAssignment || 'folder' !== $resource->getFiletype()) {
            parent::delete($resource);

            return;
        }

        $this->getEntityManager()->getConnection()->transactional(function () use ($resource): void {
            $this->assertFolderCanBeDeleted($resource);
            parent::delete($resource);
        });
    }

    public function hardDelete(AbstractResource $resource): void
    {
        if (!$resource instanceof CAssignment || 'folder' !== $resource->getFiletype()) {
            parent::hardDelete($resource);

            return;
        }

        $this->getEntityManager()->getConnection()->transactional(function () use ($resource): void {
            $this->assertFolderCanBeDeleted($resource);
            parent::hardDelete($resource);
        });
    }

    private function assertFolderCanBeDeleted(CAssignment $resource): void
    {
        if (!$this->lockFolderForDeletion((int) $resource->getIid())) {
            throw new ConflictHttpException('This assignment has session copies or no longer exists.');
        }
    }

    public function findAllByCourse(
        Course $course,
        ?Session $session = null,
        ?string $title = null,
        ?int $active = null,
        ?string $fileType = null,
        ?bool $withBaseContentOverride = null
    ): QueryBuilder {
        $qb = $this->getResourcesByCourse($course, $session, withBaseContentOverride: $withBaseContentOverride);

        $this->addTitleQueryBuilder($title, $qb);
        $this->addActiveQueryBuilder($active, $qb);
        $this->addFileTypeQueryBuilder($fileType, $qb);

        return $qb;
    }

    public function getStudentAssignments(
        CAssignment $publication,
        Course $course,
        ?Session $session = null,
        ?CGroup $group = null,
        ?User $user = null
    ): QueryBuilder {
        $qb = $this->getResourcesByCourse($course, $session, $group);

        $this->addNotDeletedPublicationQueryBuilder($qb);
        $qb
            ->andWhere('resource.publicationParent =:publicationParent')
            ->andWhere("resource.filetype = 'file'")
            ->setParameter('publicationParent', (int) $publication->getIid())
        ;

        if (null !== $user) {
            $qb
                ->andWhere('node.creator = :submitter')
                ->setParameter('submitter', (int) $user->getId())
            ;
        }

        return $qb;
    }

    public function getAssignmentByUser(User $user, Course $course, ?Session $session = null): array
    {
        $qb = $this->findAllByCourse($course, $session);

        /** @var CAssignment[] $works */
        $works = $qb->getQuery()->getResult();
        $list = [];
        foreach ($works as $work) {
            $qb = $this->getStudentAssignments($work, $course, $session, null, $user);
            $results = $qb->getQuery()->getResult();
            $list[$work->getIid()]['work'] = $work;
            $list[$work->getIid()]['results'] = $results;
        }

        return $list;
    }

    public function countUserPublications(
        User $user,
        Course $course,
        ?Session $session = null,
        ?CGroup $group = null
    ): int {
        $qb = $this->getResourcesByCourseCreatedByUser($user, $course, $session);
        $qb->andWhere('resource.publicationParent IS NOT NULL')
            ->andWhere("resource.filetype = 'file'")
        ;

        return $this->getCount($qb);
    }

    public function countCoursePublications(Course $course, ?Session $session = null, ?CGroup $group = null): int
    {
        $qb = $this->getResourcesByCourse($course, $session, $group);

        $this->addNotDeletedPublicationQueryBuilder($qb);

        return $this->getCount($qb);
    }

    /**
     * Find all the works registered by a teacher.
     */
    public function findWorksByTeacher(User $user, Course $course, ?Session $session = null): array
    {
        // The works the teacher created (as 1.11 did with work.user_id), not those of the learners linked to the course.
        $qb = $this->getResourcesByCourseCreatedByUser($user, $course, $session);
        $qb->andWhere('resource.publicationParent IS NOT NULL')
            ->andWhere("resource.filetype = 'file'")
        ;

        return $qb
            ->orderBy('resource.sentDate', Criteria::ASC)
            ->getQuery()
            ->getResult()
        ;
    }

    private function addActiveQueryBuilder(?int $active = null, ?QueryBuilder $qb = null): void
    {
        $qb = $this->getOrCreateQueryBuilder($qb);

        if (null !== $active) {
            $qb
                ->andWhere('resource.active = :active')
                ->setParameter('active', $active)
            ;
        }
    }

    private function addNotDeletedPublicationQueryBuilder(?QueryBuilder $qb = null): void
    {
        $qb = $this->getOrCreateQueryBuilder($qb);
        $qb
            ->andWhere('resource.active <> 2')
        ;
    }

    private function addFileTypeQueryBuilder(?string $fileType, ?QueryBuilder $qb = null): void
    {
        $qb = $this->getOrCreateQueryBuilder($qb);
        if (null === $fileType) {
            return;
        }

        $qb
            ->andWhere('resource.filetype = :filetype')
            ->setParameter('filetype', $fileType)
        ;
    }

    public function findVisibleAssignmentsForStudent(Course $course, ?Session $session = null, int $groupId = 0): array
    {
        $userId = $this->userHelper->getCurrentId();

        $qb = $this->createQueryBuilder('resource')
            ->select('resource')
            ->addSelect('(SELECT COUNT(comment.iid) FROM '.CAssignmentComment::class.' comment WHERE comment.publication = resource AND comment.teacherOnly = false) AS commentsCount')
            ->addSelect('(SELECT COUNT(c1.iid) FROM '.CAssignment::class.' c1 WHERE c1.publicationParent = resource AND c1.filetype = \'file\' AND c1.extensions IS NOT NULL AND c1.extensions <> \'\') AS correctionsCount')
            ->addSelect('(SELECT MAX(c2.sentDate) FROM '.CAssignment::class.' c2 WHERE c2.publicationParent = resource AND c2.filetype = \'file\') AS lastUpload')
            ->join('resource.resourceNode', 'rn')
            ->join('rn.resourceLinks', 'rl')
            ->leftJoin(CAssignmentRelUser::class, 'rel', Join::ON, 'rel.publication = resource AND rel.user = :userId')
            ->where('resource.filetype = :filetype')
            ->andWhere('resource.active IN (0, 1)')
            ->setParameter('filetype', 'folder')
            ->andWhere('rl.visibility = 2')
            ->andWhere('rl.deletedAt IS NULL')
            ->andWhere('rl.course = :course')
            ->setParameter('course', (int) $course->getId())
            ->setParameter('userId', $userId)
            ->orderBy('resource.sentDate', 'DESC')
        ;

        if ($session) {
            $qb->andWhere('rl.session = :session')
                ->setParameter('session', (int) $session->getId())
            ;
        } else {
            $qb->andWhere('rl.session IS NULL');
        }

        // Group context filtering:
        // - groupId > 0: direct group resources plus one shared assignment
        //   whose group_category_work_id matches the current group's category.
        // - groupId = 0: keep group-only resources and shared group assignments
        //   out of the normal learner list.
        if ($groupId > 0) {
            $groupCategoryId = $this->findGroupCategoryIdInContext($course, $session, $groupId);
            $groupConditions = $qb->expr()->orX(
                'IDENTITY(rl.group) = :gid',
                'resource.groupCategoryWorkId = :allGroupsWorkId',
            );

            if ($groupCategoryId > 0) {
                $groupConditions->add('resource.groupCategoryWorkId = :groupCategoryWorkId');
                $qb->setParameter('groupCategoryWorkId', $groupCategoryId);
            }

            $qb
                ->andWhere($groupConditions)
                ->setParameter('gid', $groupId)
                ->setParameter('allGroupsWorkId', AssignmentGroupCategoryResolver::ALL_GROUPS)
            ;
        } else {
            $with = 'rl_group.course = :course AND rl_group.group IS NOT NULL';
            if ($session) {
                $with .= ' AND rl_group.session = :session';
            } else {
                $with .= ' AND rl_group.session IS NULL';
            }

            $qb->leftJoin('rn.resourceLinks', 'rl_group', 'WITH', $with)
                ->andWhere('rl_group.id IS NULL')
                ->andWhere('resource.groupCategoryWorkId = 0')
            ;
        }

        $qb->andWhere('
        NOT EXISTS (
            SELECT 1 FROM '.CAssignmentRelUser::class.' rel_all
            WHERE rel_all.publication = resource
        )
        OR rel.iid IS NOT NULL
    ');

        // An assignment comes once per row of its links and recipients. They are told apart here, not with DISTINCT,
        // which Oracle (beta) refuses on an entity that has long text columns.
        $assignments = [];
        foreach ($qb->getQuery()->getResult() as $row) {
            $assignments[$row[0]->getIid()] = $row;
        }

        return array_values($assignments);
    }

    private function findGroupCategoryIdInContext(Course $course, ?Session $session, int $groupId): int
    {
        /** @var CGroupRepository $groupRepository */
        $groupRepository = $this->getEntityManager()->getRepository(CGroup::class);
        $qb = $groupRepository->getResourcesByCourse($course, $session);
        $qb
            ->andWhere('resource.iid = :groupId')
            ->setParameter('groupId', $groupId)
        ;

        $group = $qb->getQuery()->getOneOrNullResult();
        if (!$group instanceof CGroup) {
            return 0;
        }

        $categoryId = (int) ($group->getCategory()?->getIid() ?? 0);
        if ($categoryId > 0) {
            return $categoryId;
        }

        /** @var CGroupCategoryRepository $categoryRepository */
        $categoryRepository = $this->getEntityManager()->getRepository(CGroupCategory::class);
        $categories = $categoryRepository
            ->getResourcesByCourse(
                course: $course,
                session: $session,
                displayOnlyPublished: false,
                displayOrder: true,
            )
            ->getQuery()
            ->getResult()
        ;
        $defaultCategory = $categories[0] ?? null;

        return $defaultCategory instanceof CGroupCategory ? (int) $defaultCategory->getIid() : 0;
    }

    public function findStudentProgressByCourse(Course $course, ?Session $session): array
    {
        $em = $this->getEntityManager();

        $qb = $em->createQueryBuilder();
        $qb->select('sp')
            ->from(CAssignment::class, 'sp')
            ->join('sp.resourceNode', 'rn')
            ->join(ResourceLink::class, 'rl', Join::ON, 'rl.resourceNode = rn')
            ->where('rl.course = :course')
            ->andWhere($session ? 'rl.session = :session' : 'rl.session IS NULL')
            ->andWhere('sp.active IN (0, 1)')
            ->andWhere('sp.filetype = :filetype')
            ->setParameter('course', (int) $course->getId())
            ->setParameter('filetype', 'folder')
        ;

        if ($session) {
            $qb->setParameter('session', (int) $session->getId());
        }

        $workFolders = $qb->getQuery()->getResult();

        if (empty($workFolders)) {
            return [];
        }

        $workIds = array_map(fn (CAssignment $sp) => $sp->getIid(), $workFolders);

        if ($session) {
            $students = $em->getRepository(SessionRelCourseRelUser::class)->findBy([
                'session' => $session,
                'course' => $course,
                'status' => Session::STUDENT,
            ]);
        } else {
            $students = $em->getRepository(CourseRelUser::class)->findBy([
                'course' => $course,
                'status' => CourseRelUser::STUDENT,
            ]);
        }

        if (empty($students)) {
            return [];
        }

        $studentProgress = [];

        foreach ($students as $studentRel) {
            $user = $studentRel->getUser();

            $qb = $em->createQueryBuilder();
            $qb->select('COUNT(DISTINCT sp.publicationParent)')
                ->from(CAssignment::class, 'sp')
                ->where('sp.user = :user')
                ->andWhere('sp.publicationParent IN (:workIds)')
                ->andWhere("sp.filetype = 'file'")
                ->andWhere('sp.active IN (0, 1)')
                ->setParameter('user', (int) $user->getId())
                ->setParameter('workIds', $workIds)
            ;

            $submissionCount = (int) $qb->getQuery()->getSingleScalarResult();

            $studentProgress[] = [
                'id' => $user->getId(),
                'firstname' => $user->getFirstname(),
                'lastname' => $user->getLastname(),
                'submissions' => $submissionCount,
                'totalAssignments' => \count($workIds),
            ];
        }

        return $studentProgress;
    }

    public function findAssignmentSubmissionsPaginated(
        int $assignmentId,
        User $user,
        Course $course,
        ?Session $session,
        int $groupId,
        int $page,
        int $itemsPerPage,
        array $order = []
    ): array {
        $qb = $this->createQueryBuilder('submission')
            ->leftJoin('submission.resourceNode', 'resourceNode')
            ->join('resourceNode.resourceLinks', 'resourceLink')
            ->leftJoin('submission.comments', 'comments')
            ->addSelect('comments')
            ->leftJoin('submission.publicationParent', 'assignment')
            ->addSelect('assignment')
            ->where('submission.publicationParent = :assignmentId')
            ->andWhere('submission.filetype = :filetype')
            ->andWhere('resourceLink.visibility = :publishedVisibility')
            ->andWhere('resourceLink.course = :course')
            ->setParameter('assignmentId', $assignmentId)
            ->setParameter('filetype', 'file')
            ->setParameter('publishedVisibility', 2)
            ->setParameter('course', (int) $course->getId())
        ;

        if ($session instanceof Session) {
            $qb->andWhere('resourceLink.session = :session')
                ->setParameter('session', (int) $session->getId())
            ;
        } else {
            $qb->andWhere('resourceLink.session IS NULL');
        }

        if ($groupId > 0) {
            $qb->andWhere('IDENTITY(resourceLink.group) = :groupId')
                ->setParameter('groupId', $groupId)
            ;
        } else {
            $qb->andWhere('resourceLink.group IS NULL');
        }

        $qb->andWhere('submission.user = :user')
            ->setParameter('user', (int) $user->getId())
        ;

        $allowedOrderFields = ['title', 'sentDate', 'qualification'];
        foreach ($order as $field => $direction) {
            if (!\in_array($field, $allowedOrderFields, true)) {
                continue;
            }

            $sortDirection = 'asc' === strtolower((string) $direction) ? 'ASC' : 'DESC';
            $qb->addOrderBy('submission.'.$field, $sortDirection);
        }

        $qb->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage)
        ;

        $paginator = new Paginator($qb);

        return [
            iterator_to_array($paginator),
            \count($paginator),
        ];
    }

    /**
     * What a learner handed in, in all the assignments of the course or of the session, the latest first.
     *
     * @return list<CAssignment>
     */
    public function findSubmissionsOfLearner(User $learner, Course $course, ?Session $session, ?CGroup $group = null): array
    {
        $qb = $this->createQueryBuilder('submission')
            ->join('submission.publicationParent', 'assignment')
            ->addSelect('assignment')
            ->join('submission.resourceNode', 'resourceNode')
            ->join('resourceNode.resourceLinks', 'resourceLink')
            ->where('submission.user = :learner')
            ->andWhere("submission.filetype = 'file'")
            ->andWhere('submission.active IN (0, 1)')
            ->andWhere('resourceLink.course = :course')
            ->andWhere('resourceLink.deletedAt IS NULL')
            ->setParameter('learner', (int) $learner->getId())
            ->setParameter('course', (int) $course->getId())
            ->orderBy('submission.sentDate', 'DESC')
            ->addOrderBy('submission.iid', 'DESC')
        ;
        if (null !== $session) {
            $qb->andWhere('resourceLink.session = :session')->setParameter('session', (int) $session->getId());
        } else {
            $qb->andWhere('resourceLink.session IS NULL');
        }
        if (null !== $group) {
            $qb->andWhere('IDENTITY(resourceLink.group) = :group')->setParameter('group', (int) $group->getIid());
        }

        return array_values($qb->getQuery()->getResult());
    }

    /**
     * What the other learners handed in for an assignment, of what everybody can see: accepted and published.
     *
     * @return array{list<CAssignment>, int} The page asked for, and how many there are in all
     */
    public function findSubmissionsOfOthers(
        CAssignment $assignment,
        User $viewer,
        Course $course,
        ?Session $session,
        int $groupId,
        int $page,
        int $itemsPerPage,
        string $sort = 'lastname',
        bool $descending = false,
    ): array {
        $sorts = [
            'firstname' => 'user.firstname',
            'lastname' => 'user.lastname',
            'title' => 'submission.title',
            'score' => 'submission.qualification',
            'sentDate' => 'submission.sentDate',
            'reviewed' => 'submission.qualificatorId',
        ];
        $qb = $this->createQueryBuilder('submission')
            ->join('submission.user', 'user')
            ->addSelect('user')
            ->join('submission.resourceNode', 'resourceNode')
            ->join('resourceNode.resourceLinks', 'resourceLink')
            ->where('submission.publicationParent = :assignment')
            ->andWhere("submission.filetype = 'file'")
            ->andWhere('submission.active = 1')
            ->andWhere('submission.accepted = true')
            ->andWhere('submission.user <> :viewer')
            ->andWhere('resourceLink.course = :course')
            ->andWhere('resourceLink.visibility = :published')
            ->andWhere('resourceLink.deletedAt IS NULL')
            ->setParameter('assignment', (int) $assignment->getIid())
            ->setParameter('viewer', (int) $viewer->getId())
            ->setParameter('course', (int) $course->getId())
            ->setParameter('published', ResourceLink::VISIBILITY_PUBLISHED)
            ->orderBy($sorts[$sort] ?? $sorts['lastname'], $descending ? 'DESC' : 'ASC')
            ->addOrderBy('submission.iid', 'ASC')
            ->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage)
        ;
        if (null !== $session) {
            $qb->andWhere('resourceLink.session = :session')->setParameter('session', (int) $session->getId());
        } else {
            $qb->andWhere('resourceLink.session IS NULL');
        }
        if ($groupId > 0) {
            $qb->andWhere('IDENTITY(resourceLink.group) = :group')->setParameter('group', $groupId);
        } else {
            $qb->andWhere('resourceLink.group IS NULL');
        }

        $paginator = new Paginator($qb);

        return [array_values(iterator_to_array($paginator)), \count($paginator)];
    }

    /**
     * The latest submission of a learner for each assignment, and how many comments all of them have.
     *
     * @param list<int> $assignmentIds
     *
     * @return array<int, array{id: int, sentDate: DateTimeInterface|null, score: float, comments: int}>
     */
    public function findLatestSubmissions(User $learner, array $assignmentIds): array
    {
        $rows = $this->createQueryBuilder('submission')
            ->select(
                'submission.iid AS id',
                'IDENTITY(submission.publicationParent) AS assignmentId',
                'submission.sentDate AS sentDate',
                'submission.qualification AS score',
                '(SELECT COUNT(comment.iid) FROM '.CAssignmentComment::class.' comment WHERE comment.publication = submission AND comment.teacherOnly = false) AS comments',
            )
            ->where('submission.user = :learner')
            ->andWhere('IDENTITY(submission.publicationParent) IN (:assignments)')
            ->andWhere("submission.filetype = 'file'")
            ->andWhere('submission.active IN (0, 1)')
            ->setParameter('learner', (int) $learner->getId())
            ->setParameter('assignments', $assignmentIds)
            ->orderBy('submission.sentDate', 'DESC')
            ->addOrderBy('submission.iid', 'DESC')
            ->getQuery()
            ->getArrayResult()
        ;
        $latest = [];
        foreach ($rows as $row) {
            $id = (int) $row['assignmentId'];
            $latest[$id] ??= ['id' => (int) $row['id'], 'sentDate' => $row['sentDate'], 'score' => (float) $row['score'], 'comments' => 0];
            $latest[$id]['comments'] += (int) $row['comments'];
        }

        return $latest;
    }

    /**
     * The documents of an assignment that a learner already answered.
     *
     * @return list<int>
     */
    public function findAnsweredDocumentIds(CAssignment $assignment, User $learner): array
    {
        return array_map(intval(...), $this->createQueryBuilder('submission')
            ->select('DISTINCT submission.documentId')
            ->where('submission.publicationParent = :assignment')
            ->andWhere('submission.user = :learner')
            ->andWhere("submission.filetype = 'file'")
            ->andWhere('submission.active IN (0, 1)')
            ->andWhere('submission.documentId > 0')
            ->setParameter('assignment', (int) $assignment->getIid())
            ->setParameter('learner', (int) $learner->getId())
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * A document that a teacher added to the assignment, for the learners to answer from it.
     */
    public function findDocumentOfAssignment(CAssignment $assignment, int $documentId): ?CDocument
    {
        return $this->getEntityManager()->getRepository(CAssignmentRelDocument::class)->findOneBy([
            'publication' => (int) $assignment->getIid(),
            'document' => $documentId,
        ])?->getDocument();
    }

    /**
     * Whether somebody already sent this file, or another one with the same name, for the assignment.
     */
    public function hasSubmissionNamed(CAssignment $assignment, string $filename): bool
    {
        return (int) $this->createQueryBuilder('submission')
            ->select('COUNT(submission.iid)')
            ->leftJoin('submission.resourceNode', 'resourceNode')
            ->leftJoin('resourceNode.resourceFiles', 'resourceFile')
            ->where('submission.publicationParent = :assignment')
            ->andWhere("submission.filetype = 'file'")
            ->andWhere('submission.active = 1')
            ->andWhere('submission.title = :filename OR resourceFile.originalName = :filename')
            ->setParameter('assignment', (int) $assignment->getIid())
            ->setParameter('filename', $filename)
            ->getQuery()
            ->getSingleScalarResult() > 0
        ;
    }

    public function findAllSubmissionsByAssignment(
        int $assignmentId,
        int $page,
        int $itemsPerPage,
        array $order = [],
        ?int $userId = null,
    ): array {
        $qb = $this->createQueryBuilder('submission')
            ->leftJoin('submission.user', 'user')
            ->addSelect('user')
            ->leftJoin('submission.comments', 'comments')
            ->addSelect('comments')
            ->where('submission.publicationParent = :assignmentId')
            ->andWhere('submission.filetype = :filetype')
            ->setParameter('assignmentId', $assignmentId)
            ->setParameter('filetype', 'file')
        ;

        if (null !== $userId) {
            $qb->andWhere('user.id = :userId')
                ->setParameter('userId', $userId)
            ;
        }

        $allowedOrderFields = [
            'user.fullName' => ['user.lastname', 'user.firstname'],
            'title' => ['submission.title'],
            'sentDate' => ['submission.sentDate'],
            'qualification' => ['submission.qualification'],
        ];
        foreach ($order as $field => $direction) {
            if (!isset($allowedOrderFields[$field])) {
                continue;
            }

            $sortDirection = 'asc' === strtolower((string) $direction) ? 'ASC' : 'DESC';
            foreach ($allowedOrderFields[$field] as $column) {
                $qb->addOrderBy($column, $sortDirection);
            }
        }

        // Keep row positions stable when several submissions share the same sort value.
        $qb->addOrderBy('submission.iid', 'ASC');

        $qb->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage)
        ;

        $paginator = new Paginator($qb);

        return [
            iterator_to_array($paginator),
            \count($paginator),
        ];
    }

    /**
     * Paginate distinct submitters instead of individual files. The underlying
     * teacher submission query remains available for each student's details.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function findSubmissionGroupsByAssignment(
        int $assignmentId,
        int $page,
        int $itemsPerPage,
        array $order = [],
    ): array {
        $qb = $this->createQueryBuilder('submission')
            ->join('submission.user', 'user')
            ->where('submission.publicationParent = :assignmentId')
            ->andWhere('submission.filetype = :filetype')
            ->setParameter('assignmentId', $assignmentId)
            ->setParameter('filetype', 'file')
        ;

        $total = (int) (clone $qb)
            ->select('COUNT(DISTINCT user.id)')
            ->getQuery()
            ->getSingleScalarResult()
        ;

        $qb->select('user.id AS userId', 'user.firstname AS firstname', 'user.lastname AS lastname')
            ->addSelect('COUNT(submission.iid) AS submissionCount')
            ->groupBy('user.id')
            ->addGroupBy('user.firstname')
            ->addGroupBy('user.lastname')
        ;

        $allowedOrderFields = [
            'user.fullName' => ['user.lastname', 'user.firstname'],
            'submissionCount' => ['submissionCount'],
        ];
        $sortField = array_key_first($order);
        $validField = isset($allowedOrderFields[$sortField]);
        $sortColumns = $validField ? $allowedOrderFields[$sortField] : $allowedOrderFields['user.fullName'];
        $requestedDirection = $validField && \is_string($order[$sortField]) ? strtolower($order[$sortField]) : 'asc';
        $sortDirection = 'desc' === $requestedDirection ? 'DESC' : 'ASC';
        foreach ($sortColumns as $column) {
            $qb->addOrderBy($column, $sortDirection);
        }

        $rows = $qb
            ->addOrderBy('user.id', 'ASC')
            ->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage)
            ->getQuery()
            ->getArrayResult()
        ;

        return [
            array_map(static fn (array $row): array => [
                'userId' => (int) $row['userId'],
                'firstname' => (string) $row['firstname'],
                'lastname' => (string) $row['lastname'],
                'submissionCount' => (int) $row['submissionCount'],
            ], $rows),
            $total,
        ];
    }

    public function findUserIdsWithSubmissions(int $assignmentId): array
    {
        $qb = $this->createQueryBuilder('sp')
            ->select('DISTINCT u.id')
            ->join('sp.user', 'u')
            ->where('sp.publicationParent = :assignmentId')
            ->andWhere("sp.filetype = 'file'")
            ->andWhere('sp.active IN (0,1)')
            ->setParameter('assignmentId', $assignmentId)
        ;

        return array_column($qb->getQuery()->getArrayResult(), 'id');
    }

    public function findAllCorrectionsByAssignment(int $assignmentId): array
    {
        return $this->createQueryBuilder('correction')
            ->leftJoin('correction.publicationParent', 'assignment')
            ->where('assignment.iid = :assignmentId')
            ->andWhere('correction.filetype = :filetype')
            ->andWhere('correction.extensions IS NOT NULL')
            ->setParameter('assignmentId', $assignmentId)
            ->setParameter('filetype', 'file')
            ->getQuery()
            ->getResult()
        ;
    }
}
