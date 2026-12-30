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
 * Updating and deleting a course through the API is reserved to admins, and an admin of one access URL does not
 * manage the courses of another one. A global admin manages the courses of their URL and of its children. The tests
 * run on the first access URL.
 */
final class CourseAccessUrlScopeApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testAnAdminCannotUpdateOrDeleteTheCourseOfAnotherAccessUrl(): void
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

        $urlAdminClient->request('PATCH', '/api/courses/'.$otherUrlCourse->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['sticky' => true],
        ]);
        $this->assertResponseStatusCodeSame(403);

        $urlAdminClient->request('DELETE', '/api/courses/'.$otherUrlCourse->getId());
        $this->assertResponseStatusCodeSame(403);

        $urlAdminClient->request('PATCH', '/api/courses/'.$currentUrlCourse->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['sticky' => true],
        ]);
        $this->assertResponseIsSuccessful();

        // The fixture admin is a global admin of the first (root) access URL.
        $globalAdminClient = $this->createClientWithCredentials($this->getUserToken([], true));
        $globalAdminClient->request('PATCH', '/api/courses/'.$otherUrlCourse->getId(), [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => ['sticky' => true],
        ]);
        $this->assertResponseIsSuccessful();
    }
}
