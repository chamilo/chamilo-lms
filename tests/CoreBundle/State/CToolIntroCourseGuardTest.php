<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Tool;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CourseBundle\Entity\CTool;
use Chamilo\CourseBundle\Entity\CToolIntro;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The teacher of one course cannot write the introduction of another one through the API.
 */
final class CToolIntroCourseGuardTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testATeacherOnlyWritesTheIntroductionsOfTheCurrentCourse(): void
    {
        $teacher = $this->createUser('intro_guard_teacher', '', '', 'ROLE_TEACHER');
        $own = $this->courseTaughtBy('intro_guard_own', $teacher);
        $other = $this->courseTaughtBy('intro_guard_other', $this->createUser('intro_guard_owner'));
        $ownIntro = $this->intro($own);
        $otherIntro = $this->intro($other);
        $token = $this->getUserTokenFromUser($teacher);

        $this->createClientWithCredentials($token)->request(
            'PUT',
            '/api/c_tool_intros/'.$otherIntro->getIid().'?cid='.$own->getId(),
            ['json' => ['introText' => '<p>changed</p>']]
        );
        $this->assertResponseStatusCodeSame(403);

        $this->createClientWithCredentials($token)->request(
            'PUT',
            '/api/c_tool_intros/'.$ownIntro->getIid().'?cid='.$own->getId(),
            ['json' => ['introText' => '<p>changed</p>']]
        );
        $this->assertResponseIsSuccessful();
    }

    private function courseTaughtBy(string $title, User $teacher): Course
    {
        $course = $this->createCourse($title);
        $course->addUserAsTeacher($teacher);
        $this->getEntityManager()->flush();

        return $course;
    }

    private function intro(Course $course): CToolIntro
    {
        $em = $this->getEntityManager();
        $admin = $this->getUser('admin');
        $tool = (new CTool())
            ->setTool($em->getRepository(Tool::class)->findOneBy(['title' => 'course_homepage']))
            ->setTitle('course_homepage')
            ->setCourse($course)
            ->setPosition(1)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $em->persist($tool);
        $intro = (new CToolIntro())
            ->setCourseTool($tool)
            ->setIntroText('<p>original</p>')
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $em->persist($intro);
        $em->flush();

        return $intro;
    }
}
