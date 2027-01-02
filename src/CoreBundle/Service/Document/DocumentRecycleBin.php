<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Document;

use Chamilo\CoreBundle\Cache\DocumentListCacheInvalidator;
use Chamilo\CoreBundle\Doctrine\Filter\DeletedCourseFilter;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\GlideHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Search\Xapian\DocumentXapianIndexer;
use Chamilo\CoreBundle\Service\RecycleBin\RecycleBinRetentionPolicy;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use RuntimeException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Hides a deleted course document, restores it, and permanently removes its files on purge.
 *
 * The recycle bin is made of the soft-deleted course links of the documents. All the links removed by one
 * deletion share the same deletion date, so restoring a folder leaves what was deleted before it in the bin.
 * Links that still belong to another course are left in place, and a stored file is deleted only when no
 * remaining resource file uses that path.
 */
final class DocumentRecycleBin
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DocumentRecycleAccess $access,
        private readonly CDocumentRepository $documents,
        private readonly ResourceNodeRepository $resourceNodeRepository,
        private readonly DocumentXapianIndexer $indexer,
        private readonly DocumentListCacheInvalidator $cache,
        private readonly GlideHelper $glide,
        private readonly CidReqHelper $cidReqHelper,
        private readonly UserHelper $userHelper,
        private readonly RequestStack $requestStack,
    ) {}

    public function archiveFromRequest(CDocument $document): void
    {
        if (!$this->userHelper->getCurrent() instanceof User) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        $courses = $this->publishingCourses($document);
        $current = $this->cidReqHelper->getDoctrineCourseEntity();
        if ($current instanceof Course && (isset($courses[(int) $current->getId()]) || [] === $courses)) {
            $this->archiveInCourse($document, $current);

            return;
        }

        // A deletion takes effect in one course only. Without a course in the request, it must be obvious which one.
        if (null !== $this->requestStack->getCurrentRequest()?->query->get('cid') || 1 !== \count($courses)) {
            throw new BadRequestHttpException('A valid course id is required.');
        }

        $this->archiveInCourse($document, reset($courses));
    }

    /**
     * Move the document, and everything inside it when it is a folder, into the course recycle bin.
     * Links of the same resource in another course stay published.
     */
    public function archiveInCourse(CDocument $document, Course $course): void
    {
        $root = $document->getResourceNode();
        if (!$root instanceof ResourceNode) {
            throw new NotFoundHttpException('The document could not be archived.');
        }

        $nodeIds = $this->documentNodeIds($root);
        $links = $this->courseLinks($nodeIds, (int) $course->getId(), false);
        if ([] === $links) {
            return;
        }

        // The date names this deletion: move on if something below was deleted in the same second.
        // The column has no microseconds and is read back in UTC, so set the date the same way.
        $taken = [];
        foreach ($this->courseLinks($nodeIds, (int) $course->getId(), true) as $link) {
            $taken[(string) $link->getDeletedAt()?->format('Y-m-d H:i:s')] = true;
        }
        $deletedAt = new DateTime(gmdate('Y-m-d H:i:s'), new DateTimeZone('UTC'));
        while (isset($taken[$deletedAt->format('Y-m-d H:i:s')])) {
            $deletedAt->modify('+1 second');
        }
        foreach ($links as $link) {
            $link->setDeletedAt($deletedAt);
        }
        $this->detachCertificateTemplates($nodeIds, (int) $course->getId());
        $this->entityManager->flush();

        foreach ($links as $link) {
            Event::addEvent(LOG_RESOURCE_LINK_SOFT_DELETE, LOG_RESOURCE_LINK, $link->getId());
        }

        $this->forgetSearch(array_values(array_filter(
            $nodeIds,
            fn (int $nodeId): bool => !$this->access->hasLivePublication($nodeId),
        )));
        $this->cache->invalidate();
    }

    /**
     * The deleted documents of a course. What went into the bin with its folder is not listed on its own.
     *
     * @return list<array{id: int, title: string, filetype: string, deleted_at: string}>
     */
    public function listForCourse(Course $course, User $user, ?Session $session): array
    {
        $courseId = (int) $course->getId();
        $deleted = [];
        foreach ($this->courseLinks(null, $courseId, true) as $link) {
            $nodeId = (int) $link->getResourceNode()->getId();
            $deleted[$nodeId] = max($deleted[$nodeId] ?? '', $link->getDeletedAt()?->format('Y-m-d H:i:s'));
        }
        if ([] === $deleted) {
            return [];
        }

        $rows = [];
        foreach ($this->documents->findBy(['resourceNode' => array_keys($deleted)]) as $document) {
            $node = $document->getResourceNode();
            $deletedAt = $deleted[(int) $node?->getId()] ?? null;
            if (!$node instanceof ResourceNode
                || null === $deletedAt
                || ($deleted[(int) $node->getParent()?->getId()] ?? null) === $deletedAt
                || !$this->access->canManage($this->deletedLinks($node, $courseId), $user, $course, $session)
            ) {
                continue;
            }
            $rows[] = [
                'id' => (int) $document->getIid(),
                'title' => $document->getTitle(),
                'filetype' => $document->getFiletype(),
                'deleted_at' => $deletedAt,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['deleted_at'], $b['id']] <=> [$a['deleted_at'], $a['id']]);

        return $rows;
    }

    public function restore(int $documentId, Course $course, User $user, ?Session $session): void
    {
        $node = $this->binnedNode($documentId, $course, $user, $session);
        $nodeIds = $this->documentNodeIds($node);
        $links = $this->courseLinks($nodeIds, (int) $course->getId(), true);

        $deletedAt = '';
        foreach ($links as $link) {
            if ($link->getResourceNode() === $node) {
                $deletedAt = max($deletedAt, $link->getDeletedAt()?->format('Y-m-d H:i:s'));
            }
        }

        $this->entityManager->wrapInTransaction(function () use ($node, $course, $links, $deletedAt): void {
            foreach ($links as $link) {
                if ($link->getDeletedAt()?->format('Y-m-d H:i:s') === $deletedAt) {
                    $link->setDeletedAt(null);
                }
            }
            $this->placeRestoredNode($node, $course);
        });

        $this->log(LOG_DOCUMENT_RESTORE, $documentId, (string) $node->getTitle(), $course, $session);
        $this->rememberSearch($nodeIds);
        $this->cache->invalidate();
    }

    public function purge(int $documentId, Course $course, User $user, ?Session $session): void
    {
        $node = $this->binnedNode($documentId, $course, $user, $session);
        $title = (string) $node->getTitle();
        $this->forgetSearch($this->entityManager->wrapInTransaction(
            fn (): array => $this->destroy($node, $course),
        ));
        $this->log(LOG_DOCUMENT_PURGE, $documentId, $title, $course, $session);
        $this->cache->invalidate();
    }

    /**
     * @return array<string, array{scanned: int, eligible: int, protected: int, purged: int, last_id: int}>
     */
    public function run(int $hours, int $limit, bool $execute, int $afterId): array
    {
        $stats = [
            'scanned' => 0,
            'eligible' => 0,
            'protected' => 0,
            'purged' => 0,
            'last_id' => $afterId,
        ];

        $expired = $this->withDeletedLinks(fn (): array => $this->entityManager->createQueryBuilder()
            ->select('DISTINCT document.iid AS id, IDENTITY(link.course) AS course')
            ->from(CDocument::class, 'document')
            ->innerJoin('document.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'link')
            ->where('document.iid > :after')
            ->andWhere('link.course IS NOT NULL')
            ->andWhere('link.deletedAt <= :cutoff')
            ->setParameter('after', $afterId)
            ->setParameter('cutoff', new DateTime(RecycleBinRetentionPolicy::cutoff($hours)), Types::DATETIME_MUTABLE)
            ->orderBy('document.iid', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult());

        foreach ($expired as $row) {
            ++$stats['scanned'];
            $stats['last_id'] = (int) $row['id'];

            // A deleted course keeps its documents until they are purged, so it must be found too.
            DeletedCourseFilter::withDeletedCourses($this->entityManager, function () use ($row, $execute, &$stats): void {
                // Gone already when its folder was purged just before.
                $node = $this->entityManager->find(CDocument::class, (int) $row['id'])?->getResourceNode();
                $course = $this->entityManager->find(Course::class, (int) $row['course']);
                if (!$node instanceof ResourceNode || !$course instanceof Course) {
                    ++$stats['protected'];

                    return;
                }

                ++$stats['eligible'];
                if ($execute) {
                    $this->forgetSearch($this->entityManager->wrapInTransaction(
                        fn (): array => $this->destroy($node, $course),
                    ));
                    ++$stats['purged'];
                }
            });
        }

        if ($stats['purged'] > 0) {
            $this->cache->invalidate();
        }

        return ['document_recycle_bin' => $stats];
    }

    /**
     * A deleted document must not stay the certificate template of a gradebook category of the course.
     *
     * @param list<int> $nodeIds
     */
    private function detachCertificateTemplates(array $nodeIds, int $courseId): void
    {
        foreach ($this->documents->findBy(['resourceNode' => $nodeIds]) as $document) {
            foreach ($document->getGradebookCategories() as $category) {
                if ((int) $category->getCourse()->getId() === $courseId) {
                    $category->setDocument(null);
                }
            }
        }
    }

    private function log(string $event, int $documentId, string $title, Course $course, ?Session $session): void
    {
        Event::addEvent(
            $event,
            LOG_DOCUMENT_DATA,
            ['iid' => $documentId, 'title' => $title],
            null,
            (int) $this->userHelper->getCurrent()?->getId(),
            (int) $course->getId(),
            (int) $session?->getId(),
        );
    }

    /**
     * The node of a document this user may restore or purge in this course.
     */
    private function binnedNode(int $documentId, Course $course, User $user, ?Session $session): ResourceNode
    {
        $node = $this->entityManager->find(CDocument::class, $documentId)?->getResourceNode();
        if ($node instanceof ResourceNode) {
            $courseId = (int) $course->getId();
            if ([] !== $this->courseLinks([(int) $node->getId()], $courseId, true)
                && $this->access->canManage($this->deletedLinks($node, $courseId), $user, $course, $session)
            ) {
                return $node;
            }
        }

        throw new NotFoundHttpException('Recycle archive not found.');
    }

    /**
     * The deleted links of the document and of everything below it, in this course.
     *
     * @return list<ResourceLink>
     */
    private function deletedLinks(ResourceNode $node, int $courseId): array
    {
        return $this->courseLinks($this->documentNodeIds($node), $courseId, true);
    }

    /**
     * @return array<int, Course> by id
     */
    private function publishingCourses(CDocument $document): array
    {
        $courses = [];
        foreach ($document->getResourceNode()?->getResourceLinks() ?? [] as $link) {
            $course = $link->getCourse();
            if (null === $link->getDeletedAt() && $course instanceof Course) {
                $courses[(int) $course->getId()] = $course;
            }
        }

        return $courses;
    }

    /**
     * @param list<int>|null $nodeIds all the document nodes of the course when null
     *
     * @return list<ResourceLink>
     */
    private function courseLinks(?array $nodeIds, int $courseId, bool $deleted): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(ResourceLink::class, 'link')
            ->andWhere('link.course = :course')
            ->andWhere($deleted ? 'link.deletedAt IS NOT NULL' : 'link.deletedAt IS NULL')
            ->setParameter('course', $courseId)
        ;
        if (null === $nodeIds) {
            $query->innerJoin(CDocument::class, 'document', 'WITH', 'document.resourceNode = link.resourceNode');
        } else {
            $query->andWhere('link.resourceNode IN (:nodes)')->setParameter('nodes', $nodeIds);
        }

        return $this->withDeletedLinks(fn (): array => $query->getQuery()->getResult());
    }

    /**
     * The document and everything below it. The stored node path holds titles, so follow the parents instead.
     *
     * @return list<int>
     */
    private function documentNodeIds(ResourceNode $root): array
    {
        $ids = [(int) $root->getId() => (int) $root->getId()];
        $level = [$root];
        while ([] !== $level) {
            $children = $this->entityManager->getRepository(ResourceNode::class)->findBy(['parent' => $level]);
            $level = [];
            foreach ($children as $child) {
                $id = (int) $child->getId();
                if (!isset($ids[$id]) && $this->access->isDocumentNode($child)) {
                    $ids[$id] = $id;
                    $level[] = $child;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * Put the document back under its folder when that folder is still available.
     * Otherwise the course documents root is the visible place left for it.
     */
    private function placeRestoredNode(ResourceNode $node, Course $course): void
    {
        $parent = $node->getParent();
        // A top-level document hangs from the course node, which has no document link of its own.
        if (!$parent instanceof ResourceNode
            || $parent === $course->getResourceNode()
            || [] !== $this->courseLinks([(int) $parent->getId()], (int) $course->getId(), false)
        ) {
            return;
        }

        $node->setParent($this->courseRoot($course));
    }

    /**
     * Permanently remove what is in the bin. A resource still published somewhere, or held by another course, is kept.
     *
     * @return list<int> resource node ids whose search records should be removed
     */
    private function destroy(ResourceNode $root, Course $course): array
    {
        $nodeIds = $this->documentNodeIds($root);
        $loadedLinks = $this->courseLinks($nodeIds, (int) $course->getId(), true);
        $destroy = [];
        $keep = [];
        foreach ($this->entityManager->getRepository(ResourceNode::class)->findBy(['id' => $nodeIds]) as $node) {
            if ($this->access->isUsedOutside((int) $node->getId(), (int) $course->getId())) {
                $keep[(int) $node->getId()] = $node;
            } else {
                $destroy[(int) $node->getId()] = $node;
            }
        }

        uasort(
            $destroy,
            static fn (ResourceNode $left, ResourceNode $right): int => \strlen((string) $right->getPath()) <=> \strlen((string) $left->getPath()),
        );

        foreach ($destroy as $node) {
            foreach ($node->getChildren() as $child) {
                if ($child instanceof ResourceNode && !isset($destroy[(int) $child->getId()])) {
                    $this->reparentAwayFrom($child, $course);
                }
            }
        }
        foreach ($keep as $node) {
            if (isset($destroy[(int) $node->getParent()?->getId()])) {
                $this->reparentAwayFrom($node, $course);
            }
        }
        $this->entityManager->flush();

        // What is kept leaves this course's bin; the links of what is destroyed go with their node.
        $binned = $this->courseLinks(array_keys($keep) ?: [0], (int) $course->getId(), true);
        if ([] !== $binned) {
            // The soft-delete filter applies to this statement too.
            $this->withDeletedLinks(fn (): mixed => $this->entityManager->createQueryBuilder()
                ->delete(ResourceLink::class, 'link')
                ->where('link.id IN (:ids)')
                ->setParameter('ids', array_map(static fn (ResourceLink $link): int => (int) $link->getId(), $binned))
                ->getQuery()
                ->execute());
        }

        $fileIds = [];
        foreach ($destroy as $node) {
            foreach ($node->getResourceFiles() as $file) {
                if ($file instanceof ResourceFile && (int) $file->getId() > 0) {
                    $fileIds[] = (int) $file->getId();
                }
            }
        }

        $consumed = [];
        foreach ($destroy as $node) {
            $this->releaseFiles($node, $fileIds, $consumed);
            $document = $this->entityManager->getRepository(CDocument::class)->findOneBy([
                'resourceNode' => (int) $node->getId(),
            ]);
            if ($document instanceof CDocument) {
                foreach ($document->getGradebookCategories() as $category) {
                    $category->setDocument(null);
                }
                $this->entityManager->remove($document);
            }
            $this->entityManager->remove($node);
        }
        $this->entityManager->flush();

        // Their rows are gone, with their node or by the statement above: a later flush must not look at them.
        foreach ($loadedLinks as $link) {
            $this->entityManager->detach($link);
        }

        return array_keys($destroy);
    }

    private function reparentAwayFrom(ResourceNode $node, Course $course): void
    {
        $target = $this->rootForLiveLink($node) ?? $this->courseRoot($course);
        if ((int) $target->getId() === (int) $node->getId()) {
            return;
        }
        if ((int) $node->getParent()?->getId() === (int) $target->getId()) {
            return;
        }
        $node->setParent($target);
    }

    private function rootForLiveLink(ResourceNode $node): ?ResourceNode
    {
        $links = $this->entityManager->createQueryBuilder()
            ->select('link', 'course')
            ->from(ResourceLink::class, 'link')
            ->innerJoin('link.course', 'course')
            ->andWhere('link.resourceNode = :node')
            ->andWhere('link.deletedAt IS NULL')
            ->setParameter('node', (int) $node->getId())
            ->setMaxResults(1)
            ->getQuery()
            ->getResult()
        ;
        $link = $links[0] ?? null;
        if (!$link instanceof ResourceLink || !$link->getCourse() instanceof Course) {
            return null;
        }

        return $this->documents->getCourseDocumentsRootNode($link->getCourse());
    }

    /**
     * @param list<int>           $purgingFileIds
     * @param array<string, true> $consumedPaths
     */
    private function releaseFiles(ResourceNode $node, array $purgingFileIds, array &$consumedPaths): void
    {
        foreach ($node->getResourceFiles() as $file) {
            if (!$file instanceof ResourceFile) {
                continue;
            }
            $path = $this->storagePath($file);
            $title = (string) $file->getTitle();
            $deleteBytes = DocumentRecycleAccess::shouldDeleteStoredFile($this->otherReferences($title, $purgingFileIds));
            $alreadyRemoved = null !== $path && isset($consumedPaths[$path]);
            if (!$deleteBytes || null === $path || $alreadyRemoved) {
                $file->setTitle('');
                $this->entityManager->remove($file);

                continue;
            }
            if (!DocumentRecycleAccess::isSafeRelativeStoragePath($path)) {
                throw new RuntimeException('Refusing to delete an unsafe document path.');
            }

            try {
                $this->glide->getServer()->deleteCache($path);
            } catch (UnableToDeleteDirectory|UnableToDeleteFile) {
                // No cached thumbnail or resized copy was stored for this file.
            }
            $consumedPaths[$path] = true;
            $this->entityManager->remove($file);
        }
    }

    /**
     * @param list<int> $purgingFileIds
     */
    private function otherReferences(string $title, array $purgingFileIds): int
    {
        if ('' === $title) {
            return 0;
        }

        $query = $this->entityManager->createQueryBuilder()
            ->select('COUNT(file.id)')
            ->from(ResourceFile::class, 'file')
            ->where('file.title = :title')
            ->setParameter('title', $title)
        ;
        if ([] !== $purgingFileIds) {
            $query->andWhere('file.id NOT IN (:ids)')->setParameter('ids', $purgingFileIds);
        }

        return (int) $query->getQuery()->getSingleScalarResult();
    }

    private function storagePath(ResourceFile $file): ?string
    {
        try {
            $path = $this->resourceNodeRepository->getFilename($file);
        } catch (Throwable) {
            return null;
        }

        // The resolved URI starts with a slash; the storage paths are relative.
        $path = \is_string($path) ? ltrim($path, '/') : '';

        return '' !== $path ? $path : null;
    }

    private function courseRoot(Course $course): ResourceNode
    {
        // Only some courses have a separate "Documents" node; the others keep their documents on the course node.
        $root = $this->documents->getCourseDocumentsRootNode($course) ?? $course->getResourceNode();
        if (!$root instanceof ResourceNode) {
            throw new RuntimeException('The course documents folder could not be found.');
        }

        return $root;
    }

    private function withDeletedLinks(callable $callback): mixed
    {
        $filters = $this->entityManager->getFilters();
        $enabled = $filters->isEnabled('softdeleteable');
        if ($enabled) {
            $filters->disable('softdeleteable');
        }

        try {
            return $callback();
        } finally {
            if ($enabled) {
                $filters->enable('softdeleteable');
            }
        }
    }

    /**
     * @param list<int> $nodeIds
     */
    private function forgetSearch(array $nodeIds): void
    {
        foreach (array_unique($nodeIds) as $nodeId) {
            if ($nodeId <= 0) {
                continue;
            }

            try {
                $this->indexer->deleteForResourceNodeId($nodeId);
            } catch (Throwable) {
                // The document is already out of the tool. Search can be rebuilt later.
            }
        }
    }

    /**
     * @param list<int> $nodeIds
     */
    private function rememberSearch(array $nodeIds): void
    {
        if ([] === $nodeIds) {
            return;
        }

        $documents = $this->entityManager->createQueryBuilder()
            ->select('document')
            ->from(CDocument::class, 'document')
            ->where('document.resourceNode IN (:nodes)')
            ->setParameter('nodes', $nodeIds)
            ->getQuery()
            ->getResult()
        ;
        foreach ($documents as $document) {
            if (!$document instanceof CDocument) {
                continue;
            }

            try {
                $this->indexer->indexDocument($document);
            } catch (Throwable) {
                // The document is visible again even if the search index is rebuilt later.
            }
        }
    }
}
