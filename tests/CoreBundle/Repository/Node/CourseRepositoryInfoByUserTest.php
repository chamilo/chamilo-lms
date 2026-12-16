<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Repository\Node;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * getCoursesInfoByUser() feeds the "search templates" picker and
 * CourseManager::get_course_list_of_user_as_course_admin(): it must return only the
 * courses the user is subscribed to with the given status.
 */
class CourseRepositoryInfoByUserTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testOnlyCoursesOfTheUserAreReturned(): void
    {
        $em = $this->getEntityManager();
        $teacher = $this->createUser('infobyuser_teacher');
        $other = $this->createUser('infobyuser_other');
        $mine = $this->createCourse('InfoByUser mine');
        $notMine = $this->createCourse('InfoByUser not mine');

        foreach ([[$teacher, $mine], [$other, $notMine]] as [$user, $course]) {
            $em->persist(
                (new CourseRelUser())
                    ->setCourse($course)
                    ->setUser($user)
                    ->setStatus(CourseRelUser::TEACHER)
                    ->setRelationType(0)
            );
        }
        $em->flush();

        $repo = self::getContainer()->get(CourseRepository::class);
        $rows = $repo->getCoursesInfoByUser($teacher, $this->getAccessUrl(), CourseRelUser::TEACHER);

        $ids = array_map('intval', array_column($rows, 'id'));
        $this->assertContains((int) $mine->getId(), $ids);
        $this->assertNotContains(
            (int) $notMine->getId(),
            $ids,
            'A course where the user is not subscribed must not be listed.'
        );
    }

    public function testStatusFilterApplies(): void
    {
        $em = $this->getEntityManager();
        $user = $this->createUser('infobyuser_student');
        $course = $this->createCourse('InfoByUser student course');
        $em->persist(
            (new CourseRelUser())
                ->setCourse($course)
                ->setUser($user)
                ->setStatus(CourseRelUser::STUDENT)
                ->setRelationType(0)
        );
        $em->flush();

        $repo = self::getContainer()->get(CourseRepository::class);
        $this->assertSame([], $repo->getCoursesInfoByUser($user, $this->getAccessUrl(), CourseRelUser::TEACHER));
    }
}
