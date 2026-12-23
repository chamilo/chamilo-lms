<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Resource;

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceHistory;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

use const JSON_THROW_ON_ERROR;

final readonly class ResourceHistoryService
{
    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private AccessUrlHelper $accessUrls,
    ) {}

    /**
     * Called once per file inside the writer's transaction, with the node already locked.
     */
    public function record(ResourceNode $node, ResourceFile $file, string $before, string $after, string $operation): void
    {
        if (!$this->em->getConnection()->isTransactionActive() || null === $node->getId() || null === $file->getId()
            || $file->getResourceNode()?->getId() !== $node->getId()) {
            throw new LogicException('A managed file and an active transaction are required.');
        }
        if ($before === $after) {
            return;
        }

        $scope = $this->scope($node);
        $last = $this->em->createQueryBuilder()
            ->select('h.revision', 'h.checksum', 'h.nodeId', 'h.scopeHash')
            ->from(ResourceHistory::class, 'h')
            ->where('h.file = :file AND h.revision IS NOT NULL')
            ->setParameter('file', $file->getId())
            ->orderBy('h.revision', 'DESC')
            ->setMaxResults(1)
            ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult()
        ;
        $revision = (int) ($last['revision'] ?? 0);
        // Capture existing files and any changes made outside the participating writers.
        if (null === $last || $last['scopeHash'] !== $scope || (int) $last['nodeId'] !== $node->getId() || !hash_equals($last['checksum'], hash('sha256', $before))) {
            $this->em->persist(new ResourceHistory($file, $node->getId(), ++$revision, $scope, 'baseline', $before, null));
        }
        $actor = $this->security->getUser();
        $this->em->persist(new ResourceHistory($file, $node->getId(), ++$revision, $scope, $operation, $after, $actor instanceof User ? $actor->getId() : null));
    }

    /**
     * Do not carry old revisions across changes of course, session, group or user links.
     */
    private function scope(ResourceNode $node): string
    {
        return $this->scopes([(int) $node->getId()])[(int) $node->getId()];
    }

    /**
     * Current scope of each node: a stored revision can only be read while its own still matches.
     *
     * @param int[] $nodeIds
     *
     * @return array<int, string>
     */
    public function scopes(array $nodeIds): array
    {
        $links = array_fill_keys(array_map('intval', $nodeIds), []);
        if ([] === $links) {
            return [];
        }
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(l.resourceNode) AS nodeId', 'IDENTITY(l.course) AS courseId', 'IDENTITY(l.session) AS sessionId', 'IDENTITY(l.group) AS groupId', 'IDENTITY(l.userGroup) AS userGroupId', 'IDENTITY(l.user) AS userId')
            ->from(ResourceLink::class, 'l')
            ->where('l.resourceNode IN (:nodes) AND l.deletedAt IS NULL')
            ->setParameter('nodes', array_keys($links))
            ->orderBy('l.id', 'ASC')
            ->getQuery()->getArrayResult()
        ;
        foreach ($rows as $row) {
            $nodeId = (int) $row['nodeId'];
            // Not part of the hash: the scopes already stored do not include it.
            unset($row['nodeId']);
            $links[$nodeId][] = $row;
        }
        $url = $this->accessUrls->getCurrent()?->getId();

        return array_map(static fn (array $scope): string => hash('sha256', json_encode([$url, $scope], JSON_THROW_ON_ERROR)), $links);
    }

    /**
     * Internal lookup. The calling tool must authorize access to the current file first.
     */
    public function read(ResourceFile $file, int $revisionId): string
    {
        if (null === $file->getResourceNode() || null === $file->getId()) {
            throw new ConflictHttpException('The resource file is unavailable.');
        }
        $revision = $this->em->getRepository(ResourceHistory::class)->findOneBy([
            'id' => $revisionId,
            'file' => $file->getId(),
            'nodeId' => $file->getResourceNode()?->getId(),
            'scopeHash' => $this->scope($file->getResourceNode()),
        ]);
        if (!$revision instanceof ResourceHistory || null === $revision->getRevision()) {
            throw new ConflictHttpException('The requested resource revision is unavailable.');
        }

        return $revision->read($file);
    }
}
