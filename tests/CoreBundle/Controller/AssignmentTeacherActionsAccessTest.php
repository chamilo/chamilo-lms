<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The submission list of the teacher, the learners who did not submit, the PDF export and the removal
 * of the corrections belong to the teachers of the assignment's course only.
 */
class AssignmentTeacherActionsAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testOnlyTheTeacherReachesTheTeacherActions(): void
    {
        $client = static::createClient();
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $teacher = $this->createUser('assignment_actions_teacher');
        $student = $this->createUser('assignment_actions_student');
        $course = $this->createCourse('Assignment actions course');
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($student);
        $courseRepo->update($course);

        $assignment = (new CStudentPublication())
            ->setTitle('Assignment actions')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $em = $this->getEntityManager();
        $em->persist($assignment);
        $em->flush();

        $id = $assignment->getIid();
        $query = '?cid='.$course->getId();
        $requests = [
            ['GET', '/assignments/'.$id.'/submissions/teacher'.$query],
            ['GET', '/assignments/'.$id.'/unsubmitted-users'.$query],
            ['POST', '/assignments/'.$id.'/unsubmitted-users/email'.$query],
            ['GET', '/assignments/'.$id.'/export/pdf'.$query],
            ['DELETE', '/assignments/'.$id.'/corrections/delete'.$query],
        ];

        $client->loginUser($student);
        foreach ($requests as [$method, $url]) {
            $client->request($method, $url);
            $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $url);
        }

        $client->loginUser($teacher);
        $client->request('GET', '/assignments/'.$id.'/submissions/teacher'.$query);
        $this->assertResponseIsSuccessful();
    }
}
