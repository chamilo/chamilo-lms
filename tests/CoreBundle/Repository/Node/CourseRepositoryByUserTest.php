<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * getCoursesByUser() feeds the calendar visibility filter and the admin "user information" page: it must return
 * the subscriptions of the user to the courses of the given URL, nothing else. It used to join the
 * subscriptions with the courses of the URL without any condition (a cross join), so the subscriptions to the
 * courses of ANOTHER URL came back too, as soon as the URL had one course.
 */
class CourseRepositoryByUserTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testOnlySubscriptionsToCoursesOfTheUrlAreReturned(): void
    {
        $em = $this->getEntityManager();
        $student = $this->createUser('bycourse_student');
        $inUrl = $this->createCourse('ByUser in the URL');
        $this->createCourse('ByUser URL course nobody follows');

        // A course that does not belong to the URL, where the same user is subscribed.
        $repo = self::getContainer()->get(CourseRepository::class);
        $otherUrl = (new AccessUrl())
            ->setUrl('https://byuser-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getUser('admin'))
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($otherUrl);
        $elsewhere = (new Course())
            ->setTitle('ByUser other URL')
            ->addAccessUrl($otherUrl)
            ->setCreator($this->getUser('admin'))
            ->setVisibility(Course::OPEN_PLATFORM)
        ;
        $repo->create($elsewhere);

        foreach ([$inUrl, $elsewhere] as $course) {
            $em->persist(
                (new CourseRelUser())
                    ->setCourse($course)
                    ->setUser($student)
                    ->setStatus(CourseRelUser::STUDENT)
                    ->setRelationType(0)
            );
        }
        $em->flush();

        $ids = array_map(
            static fn (CourseRelUser $subscription): int => (int) $subscription->getCourse()->getId(),
            $repo->getCoursesByUser($student, $this->getAccessUrl())
        );

        $this->assertContains((int) $inUrl->getId(), $ids);
        $this->assertNotContains(
            (int) $elsewhere->getId(),
            $ids,
            'A subscription to a course outside the URL must not be listed.'
        );
    }
}
