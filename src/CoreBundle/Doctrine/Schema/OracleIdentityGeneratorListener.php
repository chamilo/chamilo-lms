<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Schema;

use Chamilo\CoreBundle\Doctrine\Orm\OracleIdentityGenerator;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Oracle (beta) only: an IDENTITY entity gets a generator that names the sequence of the trigger DBAL creates for its
 * id column (see OracleIdentityGenerator). It does nothing on any other platform.
 */
#[AsDoctrineListener(event: Events::loadClassMetadata)]
final class OracleIdentityGeneratorListener
{
    public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
    {
        $metadata = $args->getClassMetadata();
        $platform = $args->getEntityManager()->getConnection()->getDatabasePlatform();
        if (!$platform instanceof OraclePlatform || $metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
            return;
        }
        if (ClassMetadata::GENERATOR_TYPE_IDENTITY !== $metadata->generatorType) {
            return;
        }

        $metadata->setIdGenerator(new OracleIdentityGenerator(
            $platform->getIdentitySequenceName($metadata->getTableName(), $metadata->getSingleIdentifierColumnName())
        ));
    }
}
