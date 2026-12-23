<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Document;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceHistory;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Service\Resource\ResourceHistoryService;
use Chamilo\CourseBundle\Entity\CDocument;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use const DATE_ATOM;

/**
 * Lists, shows and restores the saved versions of the HTML documents of one course context.
 */
final readonly class DocumentHistoryService
{
    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private CourseHelper $courses,
        private CourseDocumentContentService $documents,
        private ResourceHistoryService $history,
    ) {}

    /**
     * Documents with at least one saved version, the last changed first.
     *
     * @return array{items: list<array<string, mixed>>, totalItems: int}
     */
    public function documents(Course $course, int $sessionId, int $groupId, int $page, int $itemsPerPage): array
    {
        $this->assertTeacher();
        $query = $this->versionQuery($course, $sessionId, $groupId);
        $total = (int) (clone $query)->select('COUNT(DISTINCT d.iid)')->getQuery()->getSingleScalarResult();
        $rows = $query
            ->select('d.iid AS id', 'd.title', 'COUNT(h.id) AS versions', 'MAX(h.id) AS lastId')
            ->groupBy('d.iid')->addGroupBy('d.title')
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
        $items = [];
        foreach ($rows as $row) {
            $change = $last[$row['lastId']];
            $items[] = [
                'id' => (int) $row['id'],
                'title' => $row['title'],
                'versions' => (int) $row['versions'],
                'updatedAt' => $change['createdAt']->format(DATE_ATOM),
                'author' => $authors[(int) $change['actorId']] ?? null,
            ];
        }

        return ['items' => $items, 'totalItems' => $total];
    }

    /**
     * @return array{items: list<array<string, mixed>>, totalItems: int, title: string}
     */
    public function versions(Course $course, int $sessionId, int $groupId, int $documentId, int $page, int $itemsPerPage): array
    {
        $this->assertTeacher();
        $document = $this->documentsInContext($course, $sessionId, $groupId)
            ->select('d.title')->andWhere('d.iid = :document')->setParameter('document', $documentId)
            ->getQuery()->getOneOrNullResult()
        ;
        if (null === $document) {
            throw new NotFoundHttpException('Document not found.');
        }
        $query = $this->versionQuery($course, $sessionId, $groupId)
            ->andWhere('d.iid = :document')->setParameter('document', $documentId)
        ;
        $total = (int) (clone $query)->select('COUNT(h.id)')->getQuery()->getSingleScalarResult();

        // The payload holds the whole document: never load it for a list.
        $rows = $query
            ->select('h.id', 'h.revision', 'h.operation', 'h.createdAt', 'h.actorId', 'h.scopeHash', 'h.nodeId')
            ->addSelect('d.readonly')
            ->addSelect('(SELECT MAX(last.revision) FROM '.ResourceHistory::class.' last WHERE last.file = h.file) AS lastRevision')
            ->orderBy('h.id', 'DESC')
            ->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage)
            ->getQuery()->getArrayResult()
        ;

        $authors = $this->authorNames(array_column($rows, 'actorId'));
        $scopes = $this->history->scopes(array_column($rows, 'nodeId'));
        $items = [];
        foreach ($rows as $row) {
            $current = (int) $row['revision'] === (int) $row['lastRevision'];
            $available = hash_equals($scopes[(int) $row['nodeId']] ?? '', $row['scopeHash']);
            $items[] = [
                'id' => (int) $row['id'],
                'version' => (int) $row['revision'],
                'operation' => $row['operation'],
                'createdAt' => $row['createdAt'] instanceof DateTimeImmutable ? $row['createdAt']->format(DATE_ATOM) : null,
                'author' => $authors[(int) $row['actorId']] ?? null,
                'current' => $current,
                // A document shared with another context since then keeps the row, not its content.
                'available' => $available,
                'restorable' => $available && !$current && !$row['readonly'],
            ];
        }

        return ['items' => $items, 'totalItems' => $total, 'title' => (string) $document['title']];
    }

    /**
     * @return array{id: int, title: string, content: string, currentContent: string, currentSha256: string}
     */
    public function view(Course $course, int $sessionId, int $groupId, int $id): array
    {
        $document = $this->document($course, $sessionId, $groupId, $id);
        $current = $this->documents->readContent($document);

        return [
            'id' => $id,
            'title' => $document->getTitle(),
            'content' => $this->history->read($document->getResourceNode()->getFirstResourceFile(), $id),
            'currentContent' => $current,
            'currentSha256' => hash('sha256', $current),
        ];
    }

    public function restore(Course $course, int $sessionId, int $groupId, int $id, string $expectedSha256): void
    {
        $document = $this->document($course, $sessionId, $groupId, $id);
        $this->documents->restoreRevision($document, $id, $expectedSha256, function (CDocument $document, int $bytes) use ($course, $sessionId, $groupId): bool {
            try {
                $this->courses->assertCanStoreDocumentBytes($course, $bytes);
            } catch (RuntimeException $exception) {
                throw new ConflictHttpException('There is not enough space in the course to restore this version.', $exception);
            }

            // Checked again under the write lock: the document may have moved to another context.
            return null !== $this->documentsInContext($course, $sessionId, $groupId)
                ->select('d.iid')->andWhere('d.iid = :document')->setParameter('document', $document->getIid())
                ->getQuery()->getOneOrNullResult()
            ;
        });
    }

    /**
     * Resolve the document of a version, only inside the given context and with edit permission.
     */
    private function document(Course $course, int $sessionId, int $groupId, int $id): CDocument
    {
        $this->assertTeacher();
        $documentId = $this->versionQuery($course, $sessionId, $groupId)
            ->select('d.iid')->andWhere('h.id = :id')->setParameter('id', $id)
            ->getQuery()->getOneOrNullResult()
        ;
        $document = null === $documentId ? null : $this->em->find(CDocument::class, $documentId['iid']);
        if (!$document instanceof CDocument) {
            throw new NotFoundHttpException('Version not found.');
        }
        if (!$this->security->isGranted(ResourceNodeVoter::EDIT, $document->getResourceNode())) {
            throw new AccessDeniedException();
        }

        return $document;
    }

    private function assertTeacher(): void
    {
        if (!$this->security->isGranted(ResourceNodeVoter::ROLE_CURRENT_COURSE_TEACHER)
            && !$this->security->isGranted(ResourceNodeVoter::ROLE_CURRENT_COURSE_SESSION_TEACHER)) {
            throw new AccessDeniedException();
        }
    }

    private function versionQuery(Course $course, int $sessionId, int $groupId): QueryBuilder
    {
        // Rows without a revision number are the private previews of the AI tools.
        return $this->documentsInContext($course, $sessionId, $groupId)
            ->innerJoin(ResourceHistory::class, 'h', 'WITH', 'h.nodeId = IDENTITY(d.resourceNode)')
            ->andWhere('h.revision IS NOT NULL')
        ;
    }

    /**
     * Same context as the document list: a session only manages its own documents.
     */
    private function documentsInContext(Course $course, int $sessionId, int $groupId): QueryBuilder
    {
        $link = $this->em->createQueryBuilder()
            ->select('l.id')
            ->from(ResourceLink::class, 'l')
            ->where('l.resourceNode = d.resourceNode AND l.course = :course AND l.deletedAt IS NULL')
        ;
        $query = $this->em->createQueryBuilder()
            ->from(CDocument::class, 'd')
            ->setParameter('course', $course->getId())
        ;
        foreach (['session' => $sessionId, 'group' => $groupId] as $field => $value) {
            if ($value > 0) {
                $link->andWhere('l.'.$field.' = :'.$field);
                $query->setParameter($field, $value);
            } else {
                $link->andWhere('l.'.$field.' IS NULL');
            }
        }

        return $query->where("d.filetype = 'file' AND EXISTS (".$link->getDQL().')');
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
