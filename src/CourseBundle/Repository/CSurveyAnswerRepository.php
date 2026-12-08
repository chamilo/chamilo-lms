<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Repository;

use Chamilo\CoreBundle\Repository\ResourceRepository;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ResourceRepository<CSurveyAnswer>
 */
final class CSurveyAnswerRepository extends ResourceRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CSurveyAnswer::class);
    }
}
