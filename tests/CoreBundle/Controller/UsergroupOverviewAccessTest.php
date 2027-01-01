<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelCourse;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The class overview lists users by name, so it is only for those who manage the classes of the
 * course, and only for a class linked to it.
 */
class UsergroupOverviewAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTeacherSeesAClassOfTheirCourse(): void
    {
        [$client, $course, $usergroup] = $this->setUpClass();
        $teacher = $this->createUser('overview_teacher');
        $course->addUserAsTeacher($teacher);
        $this->getEntityManager()->flush();

        $client->loginUser($teacher);
        $client->request('GET', $this->url($usergroup, $course));

        $this->assertResponseIsSuccessful();
    }

    public function testEnrolledStudentIsForbidden(): void
    {
        [$client, $course, $usergroup] = $this->setUpClass();
        $student = $this->createUser('overview_student');
        $course->addUserAsStudent($student);
        $this->getEntityManager()->flush();

        $client->loginUser($student);
        $client->request('GET', $this->url($usergroup, $course));

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testNonMemberOfAnOpenCourseIsForbidden(): void
    {
        [$client, $course, $usergroup] = $this->setUpClass();

        $client->loginUser($this->createUser('overview_outsider'));
        $client->request('GET', $this->url($usergroup, $course));

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testClassNotLinkedToTheCourseIsNotFound(): void
    {
        [$client, $course] = $this->setUpClass();
        $unrelated = $this->createUserGroup('Unrelated class');
        $teacher = $this->createUser('overview_other_teacher');
        $course->addUserAsTeacher($teacher);
        $this->getEntityManager()->flush();

        $client->loginUser($teacher);
        $client->request('GET', $this->url($unrelated, $course));

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @return array{0: KernelBrowser, 1: Course, 2: Usergroup}
     */
    private function setUpClass(): array
    {
        $client = self::createClient();
        $course = $this->createCourse('Overview access');
        $usergroup = (new Usergroup())
            ->setTitle('Linked class')
            ->setCreator($this->getUser('admin'))
            ->addAccessUrl($this->getAccessUrl())
        ;
        $relation = (new UsergroupRelCourse())->setUsergroup($usergroup)->setCourse($course);
        $em = $this->getEntityManager();
        $em->persist($usergroup);
        $em->persist($relation);
        $em->flush();

        return [$client, $course, $usergroup];
    }

    private function url(Usergroup $usergroup, Course $course): string
    {
        return '/user/usergroup_overview?usergroup='.$usergroup->getId().'&course='.$course->getId();
    }
}
