<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CourseBundle\Entity\CAssignmentCorrection;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ResourceRepository<CAssignmentCorrection>
 */
final class CAssignmentCorrectionRepository extends ResourceRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CAssignmentCorrection::class);
    }
}
