<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Type\OracleStringType;
use Chamilo\CoreBundle\Doctrine\Type\OracleTextType;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;

/**
 * Oracle (beta) only: the string and text fields of the entities read a NULL back as the empty string, because Oracle
 * cannot tell the two apart and the entities declare plain strings (OracleStringType, OracleTextType). The "string" type
 * itself is left alone: the ORM reads the result of IDENTITY(), of the aggregates and of the other functions as
 * "string", and a NULL there has to stay NULL. It does nothing on any other platform.
 */
// After the Gedmo listeners (priority 0), which check that their fields are of the type "string" and the like.
#[AsDoctrineListener(event: Events::loadClassMetadata, priority: -100)]
final class OracleEntityTypesListener
{
    public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
    {
        if (!$args->getEntityManager()->getConnection()->getDatabasePlatform() instanceof OraclePlatform) {
            return;
        }

        $metadata = $args->getClassMetadata();
        $types = [Types::STRING => OracleStringType::NAME, Types::TEXT => OracleTextType::NAME];
        foreach ($metadata->fieldMappings as $mapping) {
            if (isset($types[$mapping->type])) {
                $mapping->type = $types[$mapping->type];
            }
        }
    }
}
