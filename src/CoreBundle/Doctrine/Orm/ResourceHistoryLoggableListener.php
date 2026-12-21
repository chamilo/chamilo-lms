<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Orm;

use Chamilo\CoreBundle\Entity\ResourceHistory;
use Doctrine\Common\EventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Gedmo\Loggable\Entity\LogEntry;
use Gedmo\Loggable\LoggableListener;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * @extends LoggableListener<object>
 */
#[Exclude]
final class ResourceHistoryLoggableListener extends LoggableListener
{
    public function postPersist(EventArgs $args): void
    {
        if (!$args instanceof PostPersistEventArgs || !$args->getObject() instanceof ResourceHistory) {
            parent::postPersist($args);

            return;
        }

        $history = $args->getObject();
        $key = spl_object_id($history);
        $entry = $this->pendingLogEntryInserts[$key] ?? null;
        if (!$entry instanceof LogEntry || null === $entry->getId() || null === $history->getId()) {
            throw new LogicException('Missing generated identifiers for the resource history audit entry.');
        }

        // ORM 3 dispatches postPersist after all inserts, inside the flush transaction.
        // Bind the exact pair held by Gedmo without scheduling another ORM update.
        $em = $args->getObjectManager();
        $id = (string) $history->getId();
        $affected = $em->getConnection()->update('ext_log_entries', ['object_id' => $id], [
            'id' => $entry->getId(),
            'object_class' => ResourceHistory::class,
            'action' => 'create',
            'object_id' => null,
        ]);
        if (1 !== $affected) {
            throw new LogicException('Could not bind the resource history audit entry.');
        }

        $entry->setObjectId($id);
        $em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($entry), 'objectId', $id);
        unset($this->pendingLogEntryInserts[$key]);
        parent::postPersist($args);
    }
}
