<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceInterface;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CoreBundle\Repository\ResourceWithLinkInterface;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use DateTime;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Routing\RouterInterface;

/**
 * @extends ResourceRepository<CQuiz>
 */
final class CQuizRepository extends ResourceRepository implements ResourceWithLinkInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CQuiz::class);
    }

    public function findAllByCourse(
        Course $course,
        ?Session $session = null,
        ?string $title = null,
        bool $onlyVisibles = false,
        bool $onlyPublished = true,
        ?int $categoryId = null,
        bool $includeDeleted = false
    ): QueryBuilder {
        $qb = $this->getResourcesByCourse(
            $course,
            $session,
            null,
            null,
            $onlyPublished
        );

        if ($onlyPublished) {
            $this->addDateFilterQueryBuilder(new DateTime(), $qb);
        }

        $this->addCategoryQueryBuilder($categoryId, $qb);
        $this->addOnlyVisiblesQueryBuilder($onlyVisibles, $qb, $course);

        if (false === $includeDeleted) {
            $this->addNotDeletedQueryBuilder($qb);
        }

        if (!empty($title)) {
            $this->addTitleQueryBuilder($title, $qb);
        }

        return $qb;
    }

    public function getLink(ResourceInterface $resource, RouterInterface $router, array $extraParams = []): string
    {
        $identifier = $resource->getResourceIdentifier();
        $exerciseId = \is_int($identifier) ? $identifier : 0;
        $courseNodeId = $resource instanceof CQuiz
            ? (int) ($resource->getResourceNode()?->getParent()?->getId() ?? 0)
            : 0;

        if ($exerciseId <= 0 || $courseNodeId <= 0) {
            $params = array_merge(['exerciseId' => $exerciseId], $extraParams);

            return '/main/exercise/overview.php?'.http_build_query($params);
        }

        unset($extraParams['exerciseId'], $extraParams['node'], $extraParams['legacy']);
        $url = '/resources/exercise/'.$courseNodeId.'/'.$exerciseId.'/overview';

        return [] === $extraParams ? $url : $url.'?'.http_build_query($extraParams);
    }

    public function findAutoLaunchableQuizByCourseAndSession(Course $course, ?Session $session = null): ?int
    {
        $qb = $this->getResourcesByCourse($course, $session)
            ->select('resource.iid')
            ->andWhere('resource.autoLaunch = 1')
        ;

        $qb->setMaxResults(1);

        $result = $qb->getQuery()->getOneOrNullResult();

        return $result ? $result['iid'] : null;
    }

    /**
     * The exercise, if it is linked to this course — and, when there is one, to this session or
     * to the base course. Deleted and expired links do not count.
     *
     * Says nothing about visibility: an unpublished exercise still belongs to its course, and
     * the caller decides what to do about that. Returning null for both "no such exercise" and
     * "not in this context" is deliberate, so a caller cannot disclose the difference.
     *
     * The course and session terms come from ResourceRepository, which also treats a link with
     * session 0 as base course content — something the legacy tables do write. The group term of
     * addCourseSessionGroupQueryBuilder() is left out on purpose: it would reject an exercise
     * linked to a group, which still belongs to the course.
     */
    public function findInCourseContext(int $exerciseId, Course $course, ?Session $session): ?CQuiz
    {
        $queryBuilder = $this->createQueryBuilder('quiz')
            ->innerJoin('quiz.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('quiz.iid = :exerciseId')
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->setParameter('exerciseId', $exerciseId)
            ->setMaxResults(1)
        ;

        $this->addCourseQueryBuilder($course, $queryBuilder);

        if (null === $session) {
            $this->addSessionNullQueryBuilder($queryBuilder);
        } else {
            $this->addSessionAndBaseContentQueryBuilder($session, $queryBuilder);
        }

        $quiz = $queryBuilder->getQuery()->getOneOrNullResult();

        return $quiz instanceof CQuiz ? $quiz : null;
    }

    /**
     * The same lookup as findInCourseContext(), plus the visibility of the link it matched.
     *
     * Every exercise endpoint runs this query and then applies its own rule on the visibility —
     * some ignore it, some demand a teacher, some accept an unpublished exercise reached from a
     * learning path. Only the query is shared; the rule stays with the caller.
     *
     * In a session, a base course exercise that was shown or hidden there has a link of its own, and that link
     * comes first: it says whether the exercise is visible in the session.
     *
     * @param bool $sessionOnly exclude base course content when a session is given, as the
     *                          export and notification services do
     *
     * @return array{quiz: CQuiz, visibility: int}|null
     */
    public function findInCourseContextWithVisibility(
        int $exerciseId,
        Course $course,
        ?Session $session,
        bool $sessionOnly = false
    ): ?array {
        $queryBuilder = $this->createQueryBuilder('quiz')
            ->addSelect('links.visibility AS linkVisibility')
            ->innerJoin('quiz.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('quiz.iid = :exerciseId')
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
            ->setParameter('exerciseId', $exerciseId)
            ->setMaxResults(1)
        ;

        $this->addCourseQueryBuilder($course, $queryBuilder);

        if (null === $session) {
            $this->addSessionNullQueryBuilder($queryBuilder);
        } elseif ($sessionOnly) {
            $this->addSessionOnlyQueryBuilder($session, $queryBuilder);
        } else {
            $this->addSessionAndBaseContentQueryBuilder($session, $queryBuilder);
            $queryBuilder
                ->addSelect('CASE WHEN links.session = :session THEN 0 ELSE 1 END AS HIDDEN linkRank')
                ->orderBy('linkRank', 'ASC')
            ;
        }

        $row = $queryBuilder->getQuery()->getOneOrNullResult();
        if (!\is_array($row) || !($row[0] ?? null) instanceof CQuiz) {
            return null;
        }

        return [
            'quiz' => $row[0],
            'visibility' => (int) ($row['linkVisibility'] ?? 0),
        ];
    }

    public function findQuizzesUsingQuestion(int $questionId, int $excludeQuizId = 0): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder();

        $qb
            ->select('quiz', 'rn', 'rl', 'course', 'session')
            ->from(CQuiz::class, 'quiz')
            ->innerJoin('quiz.resourceNode', 'rn')
            ->leftJoin('rn.resourceLinks', 'rl')
            ->leftJoin('rl.course', 'course')
            ->leftJoin('rl.session', 'session')
            // A quiz that uses the question twice is still one quiz: a test of existence, not a join that repeats it.
            ->where('EXISTS (SELECT rel.iid FROM '.CQuizRelQuestion::class.' rel WHERE rel.quiz = quiz AND rel.question = :questionId)')
            ->setParameter('questionId', $questionId)
        ;

        if ($excludeQuizId > 0) {
            $qb
                ->andWhere('quiz.iid != :excludeQuizId')
                ->setParameter('excludeQuizId', $excludeQuizId)
            ;
        }

        return $qb->getQuery()->getResult();
    }

    private function addDateFilterQueryBuilder(DateTime $dateTime, ?QueryBuilder $qb = null): void
    {
        $qb = $this->getOrCreateQueryBuilder($qb);

        $qb
            ->andWhere('(
                (
                    resource.startTime IS NOT NULL AND
                    resource.startTime < :date AND
                    resource.endTime IS NOT NULL AND
                    resource.endTime > :date
                ) OR
                (
                    resource.startTime IS NOT NULL AND
                    resource.startTime < :date AND
                    resource.endTime IS NULL
                ) OR
                (
                    resource.startTime IS NULL AND
                    resource.endTime IS NOT NULL AND
                    resource.endTime > :date
                ) OR
                (
                    resource.startTime IS NULL AND
                    resource.endTime IS NULL
                )
            )')
            ->setParameter('date', $dateTime, Types::DATETIME_MUTABLE)
        ;
    }

    private function addNotDeletedQueryBuilder(?QueryBuilder $qb = null): void
    {
        $qb = $this->getOrCreateQueryBuilder($qb);

        $qb
            ->andWhere('links.deletedAt IS NULL')
            ->andWhere('links.endVisibilityAt IS NULL')
        ;
    }

    private function addCategoryQueryBuilder(?int $categoryId = null, ?QueryBuilder $qb = null): void
    {
        $qb = $this->getOrCreateQueryBuilder($qb);

        if (null !== $categoryId) {
            $qb
                ->andWhere('resource.quizCategory = :category_id')
                ->setParameter('category_id', $categoryId)
            ;
        }
    }

    /**
     * If $onlyVisibles is true, keep published exercises plus exercises the learning path
     * builder demoted to DRAFT visibility solely because they were added to a learning path
     * (learnpath.class.php::add_item(), LearningPathBuilderMutationProcessor) — those stay
     * hidden from direct course browsing but remain legitimately usable, e.g. as a Gradebook
     * link. Mirrors the exception ExerciseLearnpathVisibilityHelper applies on the runtime side.
     * If $onlyVisibles is false, no visibility filter is added here.
     */
    private function addOnlyVisiblesQueryBuilder(bool $onlyVisibles, ?QueryBuilder $qb, Course $course): void
    {
        if (!$onlyVisibles) {
            return;
        }

        $qb = $this->getOrCreateQueryBuilder($qb);

        $lpItemExists = $this->getEntityManager()->createQueryBuilder()
            ->select('1')
            ->from(CLpItem::class, 'lpItem')
            ->innerJoin('lpItem.lp', 'lp')
            ->innerJoin('lp.resourceNode', 'lpNode')
            ->innerJoin('lpNode.resourceLinks', 'lpLink')
            ->andWhere('lpItem.itemType = :lpItemType')
            ->andWhere("lpItem.path = CONCAT(resource.iid, '')")
            ->andWhere('IDENTITY(lpLink.course) = :lpCourseId')
            ->andWhere('lpLink.deletedAt IS NULL')
        ;

        $qb
            ->andWhere($qb->expr()->orX(
                'links.visibility = :visibility',
                $qb->expr()->exists($lpItemExists->getDQL())
            ))
            ->setParameter('visibility', ResourceLink::VISIBILITY_PUBLISHED)
            ->setParameter('lpItemType', 'quiz')
            ->setParameter('lpCourseId', (int) $course->getId())
        ;
    }
}
