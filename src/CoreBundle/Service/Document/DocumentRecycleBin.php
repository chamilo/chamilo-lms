<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Document;

use Chamilo\CoreBundle\Cache\DocumentListCacheInvalidator;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\DocumentRecycleBinEntry;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\GlideHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\DocumentRecycleBinEntryRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Search\Xapian\DocumentXapianIndexer;
use Chamilo\CoreBundle\Service\RecycleBin\RecycleBinRetentionPolicy;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Hides a deleted course document, restores it, and permanently removes its files on purge.
 *
 * Links that still belong to another course are left in place, and a stored file is deleted
 * only when no remaining resource file uses that path.
 */
final class DocumentRecycleBin
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly DocumentRecycleBinEntryRepository $entries,
        private readonly DocumentRecycleAccess $access,
        private readonly CDocumentRepository $documents,
        private readonly ResourceNodeRepository $resourceNodeRepository,
        private readonly DocumentXapianIndexer $indexer,
        private readonly DocumentListCacheInvalidator $cache,
        private readonly GlideHelper $glide,
        private readonly CidReqHelper $cidReqHelper,
        private readonly UserHelper $userHelper,
    ) {}

    public function archiveFromRequest(CDocument $document): void
    {
        $actor = $this->userHelper->getCurrent();
        if (!$actor instanceof User) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        $courses = $this->publishingCourses($document);
        $current = $this->cidReqHelper->getDoctrineCourseEntity();
        if ($current instanceof Course && (isset($courses[(int) $current->getId()]) || [] === $courses)) {
            $this->archiveInCourse(
                $document,
                $current,
                $actor,
                $this->cidReqHelper->getDoctrineSessionEntity(),
                $this->cidReqHelper->getDoctrineGroupEntity(),
            );

            return;
        }

        if ([] === $courses) {
            throw new BadRequestHttpException('A valid course id is required.');
        }

        // An API client may delete without a course context: the document then leaves every course that shows it.
        foreach ($courses as $course) {
            $this->archiveInCourse($document, $course, $actor);
        }
    }

    /**
     * Move the document, and everything inside it when it is a folder, into the course recycle bin.
     * Links of the same resource in another course stay published.
     */
    public function archiveInCourse(
        CDocument $document,
        Course $course,
        User $actor,
        ?Session $session = null,
        ?CGroup $group = null,
    ): void {
        $root = $document->getResourceNode();
        if (!$root instanceof ResourceNode || (int) $actor->getId() <= 0) {
            throw new NotFoundHttpException('The document could not be archived.');
        }

        $courseId = (int) $course->getId();
        $nodeIds = $this->documentNodeIds($root);
        $forget = [];

        $this->entityManager->wrapInTransaction(function () use ($document, $root, $courseId, $nodeIds, $actor, $session, $group, &$forget): void {
            $liveLinks = $this->liveCourseLinks($nodeIds, $courseId);
            if ([] === $liveLinks) {
                return;
            }

            // What was deleted on its own before its folder keeps its own entry, so restoring the folder leaves it here.
            $kept = $this->entries->findOpenByNodes($courseId, [(int) $root->getId()])[0] ?? null;
            $linkIds = $kept?->getLinkIds() ?? [];
            $mergedNodes = array_values(array_unique(array_merge($nodeIds, $kept?->getNodeIds() ?? [])));

            foreach ($this->softDeleteLinks($liveLinks) as $linkId) {
                $linkIds[] = $linkId;
            }

            $entry = $kept ?? new DocumentRecycleBinEntry();
            $entry
                ->setDocumentId((int) $document->getIid())
                ->setResourceNodeId((int) $root->getId())
                ->setCourseId($courseId)
                ->setSessionId($session instanceof Session && (int) $session->getId() > 0 ? (int) $session->getId() : null)
                ->setGroupId($group instanceof CGroup && (int) $group->getIid() > 0 ? (int) $group->getIid() : null)
                ->setParentResourceNodeId($root->getParent() instanceof ResourceNode ? (int) $root->getParent()->getId() : null)
                ->setTitle($document->getTitle())
                ->setFiletype($document->getFiletype())
                ->setLinkIds($linkIds)
                ->setNodeIds($mergedNodes)
                ->setCourseWide(true)
                ->setDeletedBy((int) $actor->getId())
                ->setDeletedAt(new DateTimeImmutable())
                ->setRestoredAt(null)
                ->setRestoredBy(null)
            ;
            $this->entityManager->persist($entry);
            $this->entityManager->flush();

            foreach ($mergedNodes as $nodeId) {
                if (!$this->access->hasLivePublication($nodeId)) {
                    $forget[] = $nodeId;
                }
            }
        });

        $this->forgetSearch($forget);
        $this->cache->invalidate();
    }

    /**
     * @return list<array{id: int, title: string, filetype: string, deleted_at: string}>
     */
    public function listForCourse(int $courseId): array
    {
        $rows = [];
        foreach ($this->entries->findOpenForCourse($courseId) as $entry) {
            $rows[] = [
                'id' => (int) $entry->getId(),
                'title' => $entry->getTitle(),
                'filetype' => $entry->getFiletype(),
                'deleted_at' => $entry->getDeletedAt()->format('Y-m-d H:i:s'),
            ];
        }

        return $rows;
    }

    public function restore(DocumentRecycleBinEntry $entry, User $actor): void
    {
        if (null !== $entry->getRestoredAt()) {
            throw new ConflictHttpException('The document has already been restored.');
        }

        $course = $this->entityManager->find(Course::class, $entry->getCourseId());
        if (!$course instanceof Course) {
            throw new NotFoundHttpException('The course for this document no longer exists.');
        }

        $nodeIds = $entry->getNodeIds();
        $this->entityManager->wrapInTransaction(function () use ($entry, $actor, $course): void {
            $managed = $this->reload($entry);
            if (null !== $managed->getRestoredAt()) {
                throw new ConflictHttpException('The document has already been restored.');
            }

            $this->withoutSoftDeleteFilter(function () use ($managed): void {
                $this->undeleteLinks($managed->getLinkIds());
            });

            $node = $this->entityManager->find(ResourceNode::class, $managed->getResourceNodeId());
            if ($node instanceof ResourceNode) {
                $this->placeRestoredNode($node, $managed, $course);
            }

            $managed
                ->setRestoredAt(new DateTimeImmutable())
                ->setRestoredBy((int) $actor->getId())
            ;
            $this->entityManager->flush();
        });

        $this->rememberSearch($nodeIds);
        $this->cache->invalidate();
    }

    public function purge(DocumentRecycleBinEntry $entry): void
    {
        $deindex = [];
        $this->entityManager->wrapInTransaction(function () use ($entry, &$deindex): void {
            $managed = $this->reload($entry);
            if (null === $managed->getRestoredAt()) {
                $course = $this->entityManager->find(Course::class, $managed->getCourseId());
                if (!$course instanceof Course) {
                    throw new NotFoundHttpException('The course for this document no longer exists.');
                }
                $deindex = $this->destroyArchivedNodes($managed, $course);
            }
            $this->entityManager->remove($managed);
            $this->entityManager->flush();
        });

        $this->forgetSearch($deindex);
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
        if (!$this->entityManager->getConnection()->createSchemaManager()->tablesExist(['document_recycle_bin'])) {
            return ['document_recycle_bin' => $stats];
        }

        $cutoff = new DateTimeImmutable(RecycleBinRetentionPolicy::cutoff($hours));
        foreach ($this->entries->findExpired($cutoff, $afterId, $limit) as $entry) {
            $id = (int) $entry->getId();
            ++$stats['scanned'];
            $stats['last_id'] = $id;
            ++$stats['eligible'];
            if (!$execute) {
                continue;
            }

            $deindex = [];
            $purged = $this->entityManager->wrapInTransaction(function () use ($entry, $cutoff, &$deindex): bool {
                $managed = $this->entries->find($entry->getId());
                if (!$managed instanceof DocumentRecycleBinEntry) {
                    return false;
                }
                $this->entityManager->lock($managed, LockMode::PESSIMISTIC_WRITE);
                $moment = $managed->getRestoredAt() ?? $managed->getDeletedAt();
                if ($moment > $cutoff) {
                    return false;
                }
                if (null === $managed->getRestoredAt()) {
                    $course = $this->entityManager->find(Course::class, $managed->getCourseId());
                    if ($course instanceof Course) {
                        $deindex = $this->destroyArchivedNodes($managed, $course);
                    }
                }
                $this->entityManager->remove($managed);
                $this->entityManager->flush();

                return true;
            });

            if ($purged) {
                ++$stats['purged'];
                $this->forgetSearch($deindex);
            } else {
                ++$stats['protected'];
                --$stats['eligible'];
            }
        }

        if ($execute && $stats['purged'] > 0) {
            $this->cache->invalidate();
        }

        return ['document_recycle_bin' => $stats];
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
     * @param list<int> $nodeIds
     *
     * @return list<ResourceLink>
     */
    private function liveCourseLinks(array $nodeIds, int $courseId): array
    {
        if ([] === $nodeIds || $courseId <= 0) {
            return [];
        }

        return $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(ResourceLink::class, 'link')
            ->andWhere('link.resourceNode IN (:nodes)')
            ->andWhere('link.course = :course')
            ->andWhere('link.deletedAt IS NULL')
            ->setParameter('nodes', $nodeIds)
            ->setParameter('course', $courseId)
            ->getQuery()
            ->getResult()
        ;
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
     * @param list<ResourceLink> $links
     *
     * @return list<int>
     */
    private function softDeleteLinks(array $links): array
    {
        $ids = [];
        foreach ($links as $link) {
            if (!$link instanceof ResourceLink || null !== $link->getDeletedAt()) {
                continue;
            }
            $id = (int) $link->getId();
            if ($id <= 0) {
                continue;
            }
            $ids[] = $id;
            $this->entityManager->remove($link);
        }

        return $ids;
    }

    /**
     * @param list<int> $linkIds
     */
    private function undeleteLinks(array $linkIds): void
    {
        if ([] === $linkIds) {
            return;
        }

        $links = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(ResourceLink::class, 'link')
            ->where('link.id IN (:ids)')
            ->setParameter('ids', $linkIds)
            ->getQuery()
            ->getResult()
        ;
        foreach ($links as $link) {
            if ($link instanceof ResourceLink) {
                $link->setDeletedAt(null);
            }
        }
    }

    private function placeRestoredNode(ResourceNode $node, DocumentRecycleBinEntry $entry, Course $course): void
    {
        $root = $this->courseRoot($course);
        $parentId = $entry->getParentResourceNodeId();
        $parent = null !== $parentId && $parentId > 0
            ? $this->entityManager->find(ResourceNode::class, $parentId)
            : null;
        $parentInBin = $parent instanceof ResourceNode
            && [] !== $this->entries->findCovering([(int) $parent->getId()]);
        $targetId = DocumentRecycleAccess::chooseRestoreParentId(
            $parentId,
            $parent instanceof ResourceNode,
            $parentInBin,
            // A top-level document hangs from the course node, which has no document link of its own.
            $parent instanceof ResourceNode
                && ($parent === $course->getResourceNode() || $this->access->hasLivePublication((int) $parent->getId())),
            (int) $root->getId(),
        );
        $target = $targetId === (int) $root->getId() ? $root : $parent;
        if ($target instanceof ResourceNode
            && (int) $target->getId() !== (int) $node->getId()
            && (int) $node->getParent()?->getId() !== (int) $target->getId()
        ) {
            $node->setParent($target);
        }
    }

    /**
     * @return list<int> resource node ids whose search records should be removed
     */
    private function destroyArchivedNodes(DocumentRecycleBinEntry $entry, Course $course): array
    {
        $nodeIds = $entry->getNodeIds();
        if ([] === $nodeIds) {
            $nodeIds = [$entry->getResourceNodeId()];
        }

        /** @var list<ResourceNode> $nodes */
        $nodes = $this->entityManager->createQueryBuilder()
            ->select('node')
            ->from(ResourceNode::class, 'node')
            ->where('node.id IN (:ids)')
            ->setParameter('ids', $nodeIds)
            ->getQuery()
            ->getResult()
        ;

        $destroy = [];
        $keep = [];
        foreach ($nodes as $node) {
            if (!$node instanceof ResourceNode) {
                continue;
            }
            $id = (int) $node->getId();
            if ($this->access->hasLivePublication($id)) {
                $keep[$id] = $node;
            } else {
                $destroy[$id] = $node;
            }
        }

        uasort(
            $destroy,
            static fn (ResourceNode $left, ResourceNode $right): int => \strlen((string) $right->getPath()) <=> \strlen((string) $left->getPath()),
        );

        foreach ($destroy as $node) {
            foreach ($node->getChildren() as $child) {
                if (!$child instanceof ResourceNode || isset($destroy[(int) $child->getId()])) {
                    continue;
                }
                $this->reparentAwayFrom($child, $course);
            }
        }
        foreach ($keep as $node) {
            $parentId = (int) $node->getParent()?->getId();
            if ($parentId > 0 && isset($destroy[$parentId])) {
                $this->reparentAwayFrom($node, $course);
            }
        }
        foreach ($this->entries->findOpenByNodes((int) $course->getId(), array_keys($destroy)) as $other) {
            if ($other !== $entry) {
                $this->entityManager->remove($other);
            }
        }
        $this->entityManager->flush();

        $fileIds = [];
        foreach ($destroy as $node) {
            foreach ($node->getResourceFiles() as $file) {
                if ($file instanceof ResourceFile && (int) $file->getId() > 0) {
                    $fileIds[] = (int) $file->getId();
                }
            }
        }

        $consumed = [];
        $deindex = [];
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
            $deindex[] = (int) $node->getId();
            $this->entityManager->remove($node);
        }

        $this->withoutSoftDeleteFilter(function () use ($entry): void {
            $linkIds = $entry->getLinkIds();
            if ([] === $linkIds) {
                return;
            }
            $this->entityManager->createQueryBuilder()
                ->delete(ResourceLink::class, 'link')
                ->where('link.id IN (:ids)')
                ->setParameter('ids', $linkIds)
                ->getQuery()
                ->execute()
            ;
        });

        return $deindex;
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

    private function reload(DocumentRecycleBinEntry $entry): DocumentRecycleBinEntry
    {
        $managed = $this->entries->find($entry->getId());
        if (!$managed instanceof DocumentRecycleBinEntry) {
            throw new NotFoundHttpException('Recycle archive not found.');
        }
        $this->entityManager->lock($managed, LockMode::PESSIMISTIC_WRITE);

        return $managed;
    }

    private function withoutSoftDeleteFilter(callable $callback): void
    {
        $filters = $this->entityManager->getFilters();
        $enabled = $filters->isEnabled('softdeleteable');
        if ($enabled) {
            $filters->disable('softdeleteable');
        }

        try {
            $callback();
        } finally {
            if ($enabled && !$filters->isEnabled('softdeleteable')) {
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
