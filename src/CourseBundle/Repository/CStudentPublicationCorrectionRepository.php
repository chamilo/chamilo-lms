<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CourseBundle\Entity\CStudentPublicationCorrection;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ResourceRepository<CStudentPublicationCorrection>
 */
final class CStudentPublicationCorrectionRepository extends ResourceRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CStudentPublicationCorrection::class);
    }
}
