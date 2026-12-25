<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The AI skills mapping page belongs to the teachers of that course. A platform
 * setting that only controls Gradebook skill assignment must not turn a GET of
 * the page into HTTP 403 for a plain ROLE_TEACHER of the course.
 */
final class AiCourseSkillMappingAccessTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTeacherOfTheCourseCanOpenTheMappingPage(): void
    {
        $client = self::createClient();
        $this->enableSkillsToolWithoutTeacherGradebookAssignment();
        $course = $this->createCourse('AI skills mapping own course');
        $teacher = $this->createTeacherOf($course, 'ai_skills_own_teacher');

        $client->loginUser($teacher);
        $client->request('GET', '/ai/course/'.$course->getId().'/skills');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'AI-assisted skills mapping');

        $client->request('POST', '/ai/course/'.$course->getId().'/skills', [
            'action' => 'suggest',
        ]);
        self::assertResponseIsSuccessful();
    }

    public function testTeacherOfAnotherCourseCannotOpenTheMappingPage(): void
    {
        $client = self::createClient();
        $this->enableSkillsToolWithoutTeacherGradebookAssignment();
        $course = $this->createCourse('AI skills mapping victim course');
        $this->createTeacherOf($course, 'ai_skills_victim_teacher');

        $otherCourse = $this->createCourse('AI skills mapping other course');
        $otherTeacher = $this->createTeacherOf($otherCourse, 'ai_skills_other_teacher');

        $client->loginUser($otherTeacher);
        $client->request('GET', '/ai/course/'.$course->getId().'/skills');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testLearnerCannotOpenTheMappingPage(): void
    {
        $client = self::createClient();
        $this->enableSkillsToolWithoutTeacherGradebookAssignment();
        $course = $this->createCourse('AI skills mapping learner course');
        $learner = $this->createUser('ai_skills_learner');
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $client->loginUser($learner);
        $client->request('GET', '/ai/course/'.$course->getId().'/skills');

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAdministratorCanOpenTheMappingPage(): void
    {
        $client = self::createClient();
        $this->enableSkillsToolWithoutTeacherGradebookAssignment();
        $course = $this->createCourse('AI skills mapping admin course');

        $client->loginUser($this->getAdmin());
        $client->request('GET', '/ai/course/'.$course->getId().'/skills');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'AI-assisted skills mapping');
    }

    public function testTeacherOfAnotherCourseCannotApproveSkills(): void
    {
        $client = self::createClient();
        $this->enableSkillsToolWithoutTeacherGradebookAssignment();
        $course = $this->createCourse('AI skills mapping approve victim');
        $otherCourse = $this->createCourse('AI skills mapping approve attacker');
        $attacker = $this->createTeacherOf($otherCourse, 'ai_skills_approve_attacker');

        $client->loginUser($attacker);
        $client->request('POST', '/ai/course/'.$course->getId().'/skills', [
            'action' => 'approve',
            'selected' => ['0'],
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    private function enableSkillsToolWithoutTeacherGradebookAssignment(): void
    {
        $settingsManager = self::getContainer()->get(SettingsManager::class);
        $settingsManager->updateSetting('skill.allow_skills_tool', 'true');
        $settingsManager->updateSetting('skill.skills_teachers_can_assign_skills', 'false');
    }

    private function createTeacherOf(Course $course, string $username): User
    {
        $teacher = $this->createUser($username, '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        return $teacher;
    }
}
