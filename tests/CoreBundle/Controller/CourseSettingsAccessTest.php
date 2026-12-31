<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The course settings form is for the teachers of the course of the route, not of the course named in cid.
 */
class CourseSettingsAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testOnlyTeachersOfTheCourseReachItsSettings(): void
    {
        $client = self::createClient();
        $course = $this->createCourse('Settings access');
        $other = $this->createCourse('Settings other course');
        $student = $this->createUser('settings_student');
        $course->addUserAsStudent($student);
        $otherTeacher = $this->createUser('settings_other_teacher');
        $other->addUserAsTeacher($otherTeacher);
        $this->getEntityManager()->flush();
        $url = '/course/'.$course->getId().'/settings/forum';

        $client->loginUser($student);
        $client->request('GET', $url.'?cid='.$course->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $client->loginUser($otherTeacher);
        $client->request('GET', $url.'?cid='.$other->getId());
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $teacher = $this->createUser('settings_teacher');
        $course = $this->getEntityManager()->find(Course::class, $course->getId());
        $course->addUserAsTeacher($teacher);
        $this->getEntityManager()->flush();

        $client->loginUser($teacher);
        $client->request('GET', $url.'?cid='.$course->getId());
        $this->assertResponseIsSuccessful();
    }
}
