<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\ResourceHistory;
use Chamilo\CoreBundle\Service\Resource\ResourceHistoryService;
use Chamilo\CoreBundle\Service\Resource\ResourceTexts;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

/**
 * Keeps a version of the texts of a course resource each time they change, whatever saves them:
 * the API, a legacy page or a web service.
 *
 * Runs before the Gedmo listener, which must see the new versions to audit them.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: 100, connection: 'default')]
final class ResourceTextHistoryListener implements ResetInterface
{
    /**
     * @var WeakMap<object, true>
     */
    private WeakMap $created;

    private string $operation = 'editor';

    public function __construct(
        private readonly ResourceHistoryService $history,
        private readonly ResourceTexts $texts,
        private readonly LoggerInterface $logger,
    ) {
        $this->created = new WeakMap();
    }

    /**
     * Between two requests of the same process.
     */
    public function reset(): void
    {
        $this->created = new WeakMap();
    }

    /**
     * Record the changes flushed by the callback as a restore.
     */
    public function restoring(callable $flush): void
    {
        $this->operation = 'restore';

        try {
            $flush();
        } finally {
            $this->operation = 'editor';
        }
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $unitOfWork = $em->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof AbstractResource) {
                $this->created[$entity] = true;
            }
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            // Some tools save a new resource in several steps: it has no previous version yet.
            if (!$entity instanceof AbstractResource || isset($this->created[$entity])) {
                continue;
            }

            try {
                $revisions = $this->revisions($entity, $unitOfWork->getEntityChangeSet($entity));
            } catch (Throwable $exception) {
                // A missing version must not prevent the teacher from saving.
                $this->logger->error('Could not keep a version of a resource.', ['resource' => $entity::class, 'exception' => $exception]);

                continue;
            }
            foreach ($revisions as $revision) {
                $em->persist($revision);
                $unitOfWork->computeChangeSet($em->getClassMetadata(ResourceHistory::class), $revision);
            }
        }
    }

    /**
     * @return ResourceHistory[]
     */
    private function revisions(AbstractResource $resource, array $changes): array
    {
        $after = $this->texts->get($resource);
        $changed = array_intersect_key($changes, $after);
        $node = $resource->getResourceNode();
        if ([] === $changed || null === $node?->getId()) {
            return [];
        }
        $before = $after;
        $different = false;
        foreach ($changed as $field => [$old]) {
            $before[$field] = null === $old ? null : (string) $old;
            $different = $different || (string) $old !== (string) $after[$field];
        }

        return $different
            ? $this->history->textRevisions($node, ResourceHistoryService::encodeTexts($before), ResourceHistoryService::encodeTexts($after), $this->operation)
            : [];
    }
}
