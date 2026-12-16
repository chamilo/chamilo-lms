<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Doctrine\Orm;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Id\AbstractIdGenerator;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Oracle (beta) only: the id of an IDENTITY entity is filled in by the trigger DBAL creates for the column, from the
 * "<table>_SEQ" sequence. The ORM's own generator asks the connection for the last id without naming a sequence, and
 * the OCI8 driver then answers nothing (the entity got the id 0). This one names the sequence.
 */
#[Exclude]
final class OracleIdentityGenerator extends AbstractIdGenerator
{
    public function __construct(
        private readonly string $sequenceName
    ) {}

    public function generateId(EntityManagerInterface $em, ?object $entity): int
    {
        return (int) $em->getConnection()->lastInsertId($this->sequenceName);
    }

    public function isPostInsertGenerator(): bool
    {
        return true;
    }
}
