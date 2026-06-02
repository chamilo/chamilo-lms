<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The class overview lists users of a course, so it is only for those who can enter that course.
 */
class UsergroupOverviewAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testOverviewOfAPrivateCourseIsForbiddenToOutsiders(): void
    {
        $client = self::createClient();
        $course = $this->createCourse('Overview access');
        $course->setVisibility(Course::REGISTERED);
        $this->getEntityManager()->flush();
        $outsider = $this->createUser('overview_outsider');

        $client->loginUser($outsider);
        $client->request('GET', '/user/usergroup_overview?usergroup=1&course='.$course->getId());

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
