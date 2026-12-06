<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CourseBundle\Entity\CTool;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ResourceRepository<CTool>
 */
final class CToolRepository extends ResourceRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CTool::class);
    }
}
