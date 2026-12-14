<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Schema;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Id\SequenceGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Oracle (beta) only: gives a distinct name to the sequence of an entity whose default one ("<table>_id_seq") is longer
 * than Oracle accepts. The ORM cuts it to the maximum length, and for a table whose name is exactly that long
 * (access_url_rel_course_category, c_student_publication_rel_user, ...) the cut sequence is named like the table
 * itself, so the table cannot be created. The name becomes the start of the table name and a hash of the full name,
 * and is used by the schema and by the SQL the ORM writes alike. A sequence an entity names itself is left alone.
 *
 * It does nothing on any other platform.
 */
#[AsDoctrineListener(event: Events::loadClassMetadata)]
final class OracleSequenceNameListener
{
    private const MAX_LENGTH = 30;

    public function loadClassMetadata(LoadClassMetadataEventArgs $args): void
    {
        $metadata = $args->getClassMetadata();
        if (!$args->getEntityManager()->getConnection()->getDatabasePlatform() instanceof OraclePlatform) {
            return;
        }
        if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass || !$metadata->isIdGeneratorSequence()) {
            return;
        }
        $definition = $metadata->sequenceGeneratorDefinition;
        if (!\is_array($definition) || !isset($definition['sequenceName'])) {
            return;
        }

        $name = self::sequenceName($metadata);
        if (null === $name || $definition['sequenceName'] !== substr(self::defaultName($metadata), 0, self::MAX_LENGTH)) {
            return;
        }

        $definition['sequenceName'] = $name;
        $metadata->setSequenceGeneratorDefinition($definition);
        $metadata->setIdGenerator(new SequenceGenerator($name, (int) ($definition['allocationSize'] ?? 1)));
    }

    /**
     * The sequence name of an entity whose default name is too long, null when the default one fits.
     */
    public static function sequenceName(ClassMetadata $metadata): ?string
    {
        $full = self::defaultName($metadata);
        if (\strlen($full) <= self::MAX_LENGTH) {
            return null;
        }

        // 20 characters of the table, '_', 9 of the hash: 30.
        return substr($metadata->getTableName(), 0, 20).'_'.substr(md5($full), 0, 9);
    }

    private static function defaultName(ClassMetadata $metadata): string
    {
        return $metadata->getTableName().'_'.$metadata->getSingleIdentifierColumnName().'_seq';
    }
}
