<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * An admin of one access URL does not
 * manage the courses of another one. A global admin manages the courses of their URL and of its children. The tests
 * run on the first access URL.
 */
final class CourseAccessUrlScopeApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnAdminCannotReadTheCourseOfAnotherAccessUrl(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $childUrl = (new AccessUrl())
            ->setUrl('https://course-scope-'.$suffix.'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($childUrl);

        $otherUrlCourse = (new Course())
            ->setTitle('course of another url '.$suffix)
            ->addAccessUrl($childUrl)
            ->setCreator($this->getAdmin())
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        self::getContainer()->get(CourseRepository::class)->create($otherUrlCourse);
        $currentUrlCourse = $this->createCourse('course of the current url '.$suffix);

        $urlAdmin = $this->createUser('course_scope_url_admin_'.$suffix, '', '', 'ROLE_ADMIN');
        $urlAdminClient = $this->createClientWithCredentials($this->getUserTokenFromUser($urlAdmin));

        $urlAdminClient->request('GET', '/api/courses/'.$otherUrlCourse->getId());
        $this->assertResponseStatusCodeSame(403);

        $urlAdminClient->request('GET', '/api/courses/'.$currentUrlCourse->getId());
        $this->assertResponseIsSuccessful();

        // The fixture admin is a global admin of the first (root) access URL.
        $globalAdminClient = $this->createClientWithCredentials($this->getUserToken([], true));
        $globalAdminClient->request('GET', '/api/courses/'.$otherUrlCourse->getId());
        $this->assertResponseIsSuccessful();
    }
}
