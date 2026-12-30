<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Migrations\Schema\V310;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Migrations\AbstractMigrationChamilo;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Schema\Schema;

/**
 * Global calendar events were stored with the ResourceLink default (DRAFT).
 * Existing platform events must be published so they appear on every agenda.
 */
final class Version20261225100000 extends AbstractMigrationChamilo
{
    public function getDescription(): string
    {
        return 'Publish the resource links of existing global calendar events.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('resource_link')
            || !$schema->hasTable('resource_node')
            || !$schema->hasTable('resource_type')
        ) {
            return;
        }

        $eventTypeId = $this->connection->createQueryBuilder()
            ->select('id')
            ->from('resource_type')
            ->where('title = :title')
            ->setParameter('title', 'events')
            ->executeQuery()
            ->fetchOne()
        ;

        if (false === $eventTypeId || null === $eventTypeId) {
            return;
        }

        $linkIds = $this->connection->createQueryBuilder()
            ->select('rl.id')
            ->from('resource_link', 'rl')
            ->innerJoin('rl', 'resource_node', 'rn', 'rn.id = rl.resource_node_id')
            ->where('rn.resource_type_id = :type')
            ->andWhere('rl.c_id IS NULL')
            ->andWhere('rl.session_id IS NULL')
            ->andWhere('rl.group_id IS NULL')
            ->andWhere('rl.usergroup_id IS NULL')
            ->andWhere('rl.user_id IS NULL')
            ->andWhere('rl.visibility = :draft')
            ->setParameter('type', (int) $eventTypeId)
            ->setParameter('draft', ResourceLink::VISIBILITY_DRAFT)
            ->executeQuery()
            ->fetchFirstColumn()
        ;

        if ([] === $linkIds) {
            return;
        }

        $this->connection->createQueryBuilder()
            ->update('resource_link')
            ->set('visibility', ':published')
            ->where('id IN (:ids)')
            ->setParameter('published', ResourceLink::VISIBILITY_PUBLISHED)
            ->setParameter('ids', array_map('intval', $linkIds), ArrayParameterType::INTEGER)
            ->executeStatement()
        ;
    }

    public function down(Schema $schema): void
    {
        // Publishing existing global events cannot be undone safely: a later unpublish would be lost.
    }
}
