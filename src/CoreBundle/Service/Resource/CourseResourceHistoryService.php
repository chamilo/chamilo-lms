<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Resource;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceHistory;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\EventSubscriber\ResourceTextHistoryListener;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\ResourceHelper;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Service\Document\CourseDocumentContentService;
use Chamilo\CourseBundle\Entity\CDocument;
use DateTime;
use DateTimeInterface;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Throwable;

use const DATE_ATOM;

/**
 * Lists, shows and restores the saved versions of the resources of one course context:
 * the content of the HTML documents and the texts of the other tools.
 */
final readonly class CourseResourceHistoryService
{
    /**
     * The other fields hold HTML.
     */
    private const array PLAIN_FIELDS = ['title', 'url'];

    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private CourseHelper $courses,
        private CourseDocumentContentService $documents,
        private ResourceHistoryService $history,
        private ResourceTexts $texts,
        private ResourceTextHistoryListener $listener,
        private ResourceHelper $tracking,
    ) {}

    /**
     * Resources with at least one saved version, the last changed first.
     *
     * @param int|null $groupId null for the resources of the course and of all its groups
     *
     * @return array{items: list<array<string, mixed>>, totalItems: int, tools: string[]}
     */
    public function resources(Course $course, int $sessionId, ?int $groupId, string $tool, int $page, int $itemsPerPage): array
    {
        $this->assertTeacher();
        $query = $this->versionQuery($course, $sessionId, $groupId);
        $toolOf = ['files' => 'document'] + $this->texts->tools();
        $types = (clone $query)->select('rt.title')->distinct()->getQuery()->getSingleColumnResult();
        $tools = array_values(array_unique(array_intersect_key($toolOf, array_flip($types))));
        if ('' !== $tool) {
            $query->andWhere('rt.title IN (:types)')->setParameter('types', array_keys($toolOf, $tool, true));
        }
        $total = (int) (clone $query)->select('COUNT(DISTINCT n.id)')->getQuery()->getSingleScalarResult();
        $rows = $query
            ->select('n.id', 'n.title', 'rt.title AS type', 'COUNT(h.id) AS versions', 'MAX(h.id) AS lastId')
            ->groupBy('n.id')->addGroupBy('n.title')->addGroupBy('rt.title')
            ->orderBy('lastId', 'DESC')
            ->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage)
            ->getQuery()->getArrayResult()
        ;
        $last = $this->em->createQueryBuilder()
            ->select('h.id', 'h.createdAt', 'h.actorId')
            ->from(ResourceHistory::class, 'h', 'h.id')
            ->where('h.id IN (:ids)')->setParameter('ids', array_column($rows, 'lastId'))
            ->getQuery()->getArrayResult()
        ;
        $authors = $this->authorNames(array_column($last, 'actorId'));
        $groups = $this->groups($course, $sessionId, array_column($rows, 'id'));
        $items = [];
        foreach ($rows as $row) {
            $change = $last[$row['lastId']];
            $items[] = [
                'id' => (int) $row['id'],
                'title' => $row['title'],
                'tool' => $toolOf[$row['type']] ?? $row['type'],
                // The permissions on a document of a group are only given inside that group.
                'groupId' => $groups[(int) $row['id']] ?? 0,
                'versions' => (int) $row['versions'],
                'updatedAt' => $change['createdAt']->format(DATE_ATOM),
                'author' => $authors[(int) $change['actorId']] ?? null,
            ];
        }

        return ['items' => $items, 'totalItems' => $total, 'tools' => $tools];
    }

    /**
     * @return array{items: list<array<string, mixed>>, totalItems: int, title: string}
     */
    public function versions(Course $course, int $sessionId, int $nodeId, int $page, int $itemsPerPage): array
    {
        $this->assertTeacher();
        $node = $this->nodeQuery($course, $sessionId, null)
            ->select('n')->andWhere('n.id = :node')->setParameter('node', $nodeId)
            ->getQuery()->getOneOrNullResult()
        ;
        if (!$node instanceof ResourceNode) {
            throw new NotFoundHttpException('Resource not found.');
        }
        $query = $this->versionQuery($course, $sessionId, null)->andWhere('n.id = :node')->setParameter('node', $nodeId);
        $summary = (clone $query)->select('COUNT(h.id) AS total', 'MAX(h.id) AS lastId')->getQuery()->getSingleResult();

        // The payload holds the whole content: never load it for a list.
        $rows = $query
            ->select('h.id', 'h.revision', 'h.operation', 'h.createdAt', 'h.actorId', 'h.scopeHash', 'IDENTITY(h.file) AS fileId')
            ->orderBy('h.id', 'DESC')
            ->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage)
            ->getQuery()->getArrayResult()
        ;

        $document = $this->em->getRepository(CDocument::class)->findOneBy(['resourceNode' => $node]);
        $fileId = $document?->getResourceNode()->getFirstResourceFile()?->getId();
        $scope = null === $document ? $this->history->currentTextScope($nodeId) : $this->history->scopes([$nodeId])[$nodeId];
        $authors = $this->authorNames(array_column($rows, 'actorId'));
        $items = [];
        foreach ($rows as $row) {
            $current = (int) $row['id'] === (int) $summary['lastId'];
            // A resource shared with another context since then keeps the row, not its content.
            $available = hash_equals($scope, $row['scopeHash']) && (null === $document || (int) $row['fileId'] === $fileId);
            $items[] = [
                'id' => (int) $row['id'],
                'version' => (int) $row['revision'],
                'operation' => $row['operation'],
                'createdAt' => $row['createdAt'] instanceof DateTimeInterface ? $row['createdAt']->format(DATE_ATOM) : null,
                'author' => $authors[(int) $row['actorId']] ?? null,
                'current' => $current,
                'available' => $available,
                'restorable' => $available && !$current && true !== $document?->getReadonly(),
            ];
        }

        return ['items' => $items, 'totalItems' => (int) $summary['total'], 'title' => $node->getTitle()];
    }

    /**
     * Each field of a version, next to its current value.
     *
     * @return array{id: int, title: string, fields: list<array{name: string, html: bool, content: string, currentContent: string}>, currentSha256: string}
     */
    public function view(Course $course, int $sessionId, int $id): array
    {
        $resource = $this->resource($course, $sessionId, $id);
        $node = $resource->getResourceNode();
        if ($resource instanceof CDocument) {
            $current = ['content' => $this->documents->readContent($resource)];
            $version = ['content' => $this->history->read($node->getFirstResourceFile(), $id)];
            $hash = hash('sha256', $current['content']);
        } else {
            $current = $this->texts->get($resource);
            $version = $this->history->readTexts($node, $id);
            $hash = hash('sha256', ResourceHistoryService::encodeTexts($current));
        }
        $fields = [];
        foreach ($current as $name => $value) {
            $fields[] = [
                'name' => $name,
                'html' => !\in_array($name, self::PLAIN_FIELDS, true),
                'content' => (string) ($version[$name] ?? ''),
                'currentContent' => (string) $value,
            ];
        }

        return ['id' => $id, 'title' => $node->getTitle(), 'fields' => $fields, 'currentSha256' => $hash];
    }

    public function restore(Course $course, int $sessionId, int $id, string $expectedSha256): void
    {
        $resource = $this->resource($course, $sessionId, $id);
        if ($resource instanceof CDocument) {
            $this->restoreDocument($resource, $course, $sessionId, $id, $expectedSha256);

            return;
        }

        $node = $resource->getResourceNode();
        $this->em->wrapInTransaction(function () use ($resource, $node, $course, $sessionId, $id, $expectedSha256): void {
            $this->em->lock($node, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($resource);
            if (!$this->isInContext($node, $course, $sessionId)
                || !hash_equals($expectedSha256, hash('sha256', ResourceHistoryService::encodeTexts($this->texts->get($resource))))) {
                throw new ConflictHttpException('The resource has changed. Reload it before restoring.');
            }
            $this->texts->set($resource, $this->history->readTexts($node, $id));
            $node->setTitle($resource->getResourceName());
            $node->setUpdatedAt(new DateTime());
            $this->listener->restoring(fn () => $this->em->flush());
        });

        try {
            $this->tracking->createAndSaveResourceEvent($node, 'edition');
        } catch (Throwable) {
            // Tracking must not turn a completed restore into a failure.
        }
    }

    private function restoreDocument(CDocument $document, Course $course, int $sessionId, int $id, string $expectedSha256): void
    {
        $this->documents->restoreRevision($document, $id, $expectedSha256, function (CDocument $document, int $bytes) use ($course, $sessionId): bool {
            try {
                $this->courses->assertCanStoreDocumentBytes($course, $bytes);
            } catch (RuntimeException $exception) {
                throw new ConflictHttpException('There is not enough space in the course to restore this version.', $exception);
            }

            // Checked again under the write lock: the document may have moved to another context.
            return $this->isInContext($document->getResourceNode(), $course, $sessionId);
        });
    }

    /**
     * Resolve the resource of a version, only inside the given context.
     */
    private function resource(Course $course, int $sessionId, int $id): AbstractResource
    {
        $this->assertTeacher();
        $node = $this->versionQuery($course, $sessionId, null)
            ->select('n')->andWhere('h.id = :id')->setParameter('id', $id)
            ->getQuery()->getOneOrNullResult()
        ;
        $resource = $node instanceof ResourceNode
            ? $this->em->getRepository(CDocument::class)->findOneBy(['resourceNode' => $node]) ?? $this->texts->find($node)
            : null;
        if (null === $resource || (!$resource instanceof CDocument && [] === $this->texts->get($resource))) {
            throw new NotFoundHttpException('Version not found.');
        }
        // The voter also depends on the recipients. For the other tools, the teacher role of this
        // course context is the rule: an announcement for one learner still belongs to its teachers.
        if ($resource instanceof CDocument && !$this->security->isGranted(ResourceNodeVoter::EDIT, $node)) {
            throw new AccessDeniedException();
        }

        return $resource;
    }

    private function assertTeacher(): void
    {
        if (!$this->security->isGranted(ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER)
            && !$this->security->isGranted(ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER)) {
            throw new AccessDeniedException();
        }
    }

    private function isInContext(ResourceNode $node, Course $course, int $sessionId): bool
    {
        return null !== $this->nodeQuery($course, $sessionId, null)
            ->select('n.id')->andWhere('n.id = :node')->setParameter('node', $node->getId())
            ->getQuery()->getOneOrNullResult()
        ;
    }

    private function versionQuery(Course $course, int $sessionId, ?int $groupId): QueryBuilder
    {
        // Rows without a revision number are the private previews of the AI tools.
        return $this->nodeQuery($course, $sessionId, $groupId)
            ->innerJoin('n.resourceType', 'rt')
            ->innerJoin(ResourceHistory::class, 'h', 'WITH', 'h.nodeId = n.id')
            ->andWhere('h.revision IS NOT NULL')
        ;
    }

    /**
     * A session only manages its own resources. Certificates are documents of another tool.
     */
    private function nodeQuery(Course $course, int $sessionId, ?int $groupId): QueryBuilder
    {
        $link = $this->em->createQueryBuilder()
            ->select('l.id')
            ->from(ResourceLink::class, 'l')
            ->where('l.resourceNode = n AND l.course = :course AND l.deletedAt IS NULL')
        ;
        $query = $this->em->createQueryBuilder()
            ->from(ResourceNode::class, 'n')
            ->setParameter('course', $course->getId())
        ;
        foreach (['session' => $sessionId, 'group' => $groupId] as $field => $value) {
            if ($value > 0) {
                $link->andWhere('l.'.$field.' = :'.$field);
                $query->setParameter($field, $value);
            } elseif (null !== $value) {
                $link->andWhere('l.'.$field.' IS NULL');
            }
        }

        // Some tools delete the resource and leave its node behind: do not list those.
        $exists = ['EXISTS (SELECT d.iid FROM '.CDocument::class." d WHERE d.resourceNode = n AND d.filetype = 'file')"];
        foreach ($this->texts->classes() as $i => $class) {
            $exists[] = \sprintf('EXISTS (SELECT r%1$d.iid FROM %2$s r%1$d WHERE r%1$d.resourceNode = n)', $i, $class);
        }

        return $query
            ->where('EXISTS ('.$link->getDQL().')')
            ->andWhere(implode(' OR ', $exists))
        ;
    }

    /**
     * @param int[] $nodeIds
     *
     * @return array<int, int> node id => group id, for the resources that only belong to a group
     */
    private function groups(Course $course, int $sessionId, array $nodeIds): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('IDENTITY(l.resourceNode) AS nodeId', 'IDENTITY(l.group) AS groupId')
            ->from(ResourceLink::class, 'l')
            ->where('l.resourceNode IN (:nodes) AND l.course = :course AND l.deletedAt IS NULL')
            ->setParameter('nodes', $nodeIds)
            ->setParameter('course', $course->getId())
        ;
        $sessionId > 0
            ? $query->andWhere('l.session = :session')->setParameter('session', $sessionId)
            : $query->andWhere('l.session IS NULL');
        $groups = [];
        foreach ($query->getQuery()->getArrayResult() as $row) {
            $nodeId = (int) $row['nodeId'];
            $groups[$nodeId] = min($groups[$nodeId] ?? (int) $row['groupId'], (int) $row['groupId']);
        }

        return $groups;
    }

    /**
     * @param array<int|null> $ids
     *
     * @return array<int, string>
     */
    private function authorNames(array $ids): array
    {
        $names = [];
        foreach ($this->em->getRepository(User::class)->findBy(['id' => array_unique(array_filter($ids))]) as $user) {
            $names[(int) $user->getId()] = $user->getFullName();
        }

        return $names;
    }
}
