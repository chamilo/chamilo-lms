<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CourseBundle\Entity\CAssignmentComment;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ResourceRepository<CAssignmentComment>
 */
final class CAssignmentCommentRepository extends ResourceRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CAssignmentComment::class);
    }
}
