<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Search\Xapian;

use Chamilo\CoreBundle\Entity\SearchEngineRef;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Candidate resources for the index inventory, based on live course/session
 * links rather than course ids embedded in old Xapian documents.
 * This is a portal scope, not a user authorization decision.
 */
final class XapianPortalInventory
{
    public function __construct(
        private readonly EntityManagerInterface $em
    ) {}

    /**
     * @return array<string, array<int, int>> indexed kind => resource node id => entity iid
     */
    public function loadResourceIds(?int $portalId): array
    {
        $resources = [];
        foreach ($this->buildQueries($portalId) as $kind => $qb) {
            foreach ($qb->getQuery()->getArrayResult() as $row) {
                $resources[$kind][(int) $row['nodeId']] = (int) $row['entityId'];
            }
        }

        return $resources;
    }

    /**
     * @return array{byDoc: array<int, array<int, true>>, byNode: array<int, true>}
     */
    public function loadReferenceMap(): array
    {
        // Fetch scalar IDs in one query; do not hydrate every reference and its
        // related ResourceNode just to compute the inventory on each request.
        $rows = $this->em->createQueryBuilder()
            ->select('ref.searchDid AS docId, IDENTITY(ref.resourceNode) AS nodeId, node.id AS liveNodeId')
            ->from(SearchEngineRef::class, 'ref')
            ->leftJoin('ref.resourceNode', 'node')
            ->getQuery()->getArrayResult()
        ;
        $byDoc = [];
        $byNode = [];
        foreach ($rows as $row) {
            $nodeId = (int) $row['nodeId'];
            if ($nodeId > 0) {
                if (null === $row['liveNodeId']) {
                    $byDoc[(int) $row['docId']][0] = true;

                    continue;
                }
                $byDoc[(int) $row['docId']][$nodeId] = true;
                $byNode[$nodeId] = true;
            }
        }

        return ['byDoc' => $byDoc, 'byNode' => $byNode];
    }

    /**
     * @return array<string, QueryBuilder>
     */
    private function buildQueries(?int $portalId): array
    {
        $queries = [];
        foreach ([
            'document' => CDocument::class,
            'course_description' => CCourseDescription::class,
            'quiz' => CQuiz::class,
            'learnpath' => CLp::class,
            'question' => CQuiz::class,
        ] as $kind => $class) {
            $qb = $this->em->createQueryBuilder();
            if ('question' === $kind) {
                // Questions use their existing parent quiz's navigation context.
                $qb->from($class, 'quiz')
                    ->innerJoin('quiz.questions', 'relation')
                    ->innerJoin('relation.question', 'resource')
                    ->innerJoin('quiz.resourceNode', 'targetNode')
                    ->andWhere('quiz.iid > 0')
                ;
            } else {
                $qb->from($class, 'resource');
            }
            $qb->select('node.id AS nodeId', 'resource.iid AS entityId')
                ->distinct()
                ->innerJoin('resource.resourceNode', 'node')
                ->innerJoin(('question' === $kind ? 'targetNode' : 'node').'.resourceLinks', 'link')
                ->innerJoin('link.course', 'course')
                ->innerJoin('course.resourceNode', 'root')
                ->leftJoin('link.session', 'scopeSession')
                ->leftJoin('scopeSession.courses', 'sessionCourse', 'WITH', 'IDENTITY(sessionCourse.course) = course.id')
                ->andWhere('resource.iid > 0 AND node.id > 0 AND root.id > 0')
                ->andWhere('link.deletedAt IS NULL AND link.group IS NULL AND link.user IS NULL AND link.userGroup IS NULL')
            ;
            if (null !== $portalId) {
                $qb->innerJoin('course.urls', 'courseUrl', 'WITH', 'IDENTITY(courseUrl.url) = :portalId')
                    ->leftJoin('scopeSession.urls', 'sessionUrl', 'WITH', 'IDENTITY(sessionUrl.url) = :portalId')
                    ->andWhere('(link.session IS NULL OR (sessionCourse.id IS NOT NULL AND sessionUrl.id IS NOT NULL))')
                    ->setParameter('portalId', $portalId)
                ;
            } else {
                $qb->andWhere('(link.session IS NULL OR sessionCourse.id IS NOT NULL)');
            }
            if ('document' === $kind) {
                $qb->innerJoin('node.resourceFiles', 'file')
                    ->innerJoin('node.resourceType', 'resourceType')
                    ->innerJoin('resourceType.tool', 'tool')
                    ->andWhere('resource.filetype <> :folder AND node.uuid IS NOT NULL')
                    ->andWhere('resourceType.title = :resourceType AND tool.title = :tool')
                    ->setParameter('folder', 'folder')
                    ->setParameter('resourceType', 'files')
                    ->setParameter('tool', 'document')
                ;
            }
            $queries[$kind] = $qb;
        }

        return $queries;
    }
}
