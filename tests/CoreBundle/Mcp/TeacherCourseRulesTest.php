<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Mcp;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Mcp\ManageCourseToolVisibilityTool;
use Chamilo\CoreBundle\Mcp\SetResourceVisibilityTool;
use Chamilo\CoreBundle\Mcp\UpdateCourseSettingsTool;
use Chamilo\CoreBundle\Mcp\UpdateCourseTestSettingsTool;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Mcp\Exception\ToolCallException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A teacher has the same limits in the MCP tools as in the web pages.
 */
final class TeacherCourseRulesTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $request = Request::create('/');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
    }

    public function testATeacherCannotShowACourseThatAnAdminHid(): void
    {
        $course = $this->createCourseWithTeacher('hidden', Course::HIDDEN);

        self::assertSame('The course was not found or is not managed by the authenticated teacher.', $this->error(
            fn () => self::getContainer()->get(UpdateCourseSettingsTool::class)
                ->updateCourseSettings((int) $course->getId(), visibility: Course::OPEN_WORLD)
        ));
        self::assertSame(Course::HIDDEN, $course->getVisibility());
    }

    public function testATeacherCannotHideACourseButCanCloseIt(): void
    {
        $course = $this->createCourseWithTeacher('open', Course::REGISTERED);
        $tool = self::getContainer()->get(UpdateCourseSettingsTool::class);
        $courseId = (int) $course->getId();

        self::assertSame(
            'Only platform administrators can hide a course.',
            $this->error(fn () => $tool->updateCourseSettings($courseId, visibility: Course::HIDDEN))
        );
        self::assertSame(['visibility'], $tool->updateCourseSettings($courseId, visibility: Course::CLOSED)['changed_fields']);
    }

    public function testATeacherCannotPublishATestWhenOnlyAdminsMay(): void
    {
        $course = $this->createCourseWithTeacher('test', Course::REGISTERED);
        $quiz = $this->createDraftTest($course);
        $courseId = (int) $course->getId();
        $byTest = fn () => self::getContainer()->get(UpdateCourseTestSettingsTool::class)
            ->updateCourseTestSettings($courseId, (int) $quiz->getIid(), publish: true)
        ;
        $byResource = fn () => self::getContainer()->get(SetResourceVisibilityTool::class)
            ->setResourceVisibility($courseId, (int) $quiz->getResourceNode()->getId(), true)
        ;

        self::getContainer()->get(SettingsManager::class)->updateSetting('exercise.limit_exercise_teacher_access', 'true');
        self::assertSame('You are not allowed to change this exercise visibility.', $this->error($byTest));
        self::assertSame('You are not allowed to change this exercise visibility.', $this->error($byResource));

        self::getContainer()->get(SettingsManager::class)->updateSetting('exercise.limit_exercise_teacher_access', 'false');
        self::assertTrue($byResource()['updated']);
    }

    public function testATeacherCannotPublishATestThatALearningPathManages(): void
    {
        $course = $this->createCourseWithTeacher('lp_test', Course::REGISTERED);
        $courseId = (int) $course->getId();
        $quiz = $this->createDraftTest($course);
        $lp = (new CLp())
            ->setTitle('Learning path')
            ->setLpType(CLp::LP_TYPE)
            ->setCreator($this->getUser('admin'))
            ->setParent($course)
            ->addCourseLink($course)
        ;
        $em = $this->getEntityManager();
        $em->persist($lp);
        $em->persist(
            (new CLpItem())
                ->setLp($lp)
                ->setItemType('quiz')
                ->setTitle('Test')
                ->setPath((string) $quiz->getIid())
                ->setRef((string) $quiz->getIid())
                ->setDisplayOrder(1)
        );
        $em->flush();
        $byTest = fn () => self::getContainer()->get(UpdateCourseTestSettingsTool::class)
            ->updateCourseTestSettings($courseId, (int) $quiz->getIid(), publish: true)
        ;
        $byResource = fn () => self::getContainer()->get(SetResourceVisibilityTool::class)
            ->setResourceVisibility($courseId, (int) $quiz->getResourceNode()->getId(), true)
        ;
        $message = 'This exercise visibility is managed from the learning path.';

        self::assertSame($message, $this->error($byTest));
        self::assertSame($message, $this->error($byResource));

        self::getContainer()->get(SettingsManager::class)->updateSetting('lp.force_edit_exercise_in_lp', 'true');
        self::assertSame(['visibility'], $byTest()['changed_fields']);
    }

    public function testATeacherCannotHideALockedCourseToolAsAResource(): void
    {
        $course = $this->createCourseWithTeacher('tool', Course::OPEN_WORLD);
        $courseId = (int) $course->getId();
        $tools = self::getContainer()->get(ManageCourseToolVisibilityTool::class)->listCourseTools($courseId)['tools'];
        $nodeIds = array_column($tools, 'resource_node_id', 'name');
        $hide = fn (string $name) => self::getContainer()->get(SetResourceVisibilityTool::class)
            ->setResourceVisibility($courseId, $nodeIds[$name], false)
        ;

        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('privacy.disable_change_user_visibility_for_public_courses', 'true')
        ;
        self::assertSame('The visibility of this tool is locked on this platform.', $this->error(fn () => $hide('member')));
        self::assertTrue($hide('document')['updated']);
    }

    private function createDraftTest(Course $course): CQuiz
    {
        $quiz = (new CQuiz())
            ->setTitle('Restricted test')
            ->setCreator($this->getUser('admin'))
            ->setParent($course)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_DRAFT)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return $quiz;
    }

    private function error(callable $call): string
    {
        try {
            $call();
        } catch (ToolCallException $exception) {
            return $exception->getMessage();
        }

        return '';
    }

    private function createCourseWithTeacher(string $suffix, int $visibility): Course
    {
        $course = $this->createCourse('MCP rules '.$suffix);
        $course->setVisibility($visibility);
        $teacher = $this->createUser('mcp_rules_'.$suffix, '', '', 'ROLE_TEACHER');

        $em = $this->getEntityManager();
        $em->persist(
            (new CourseRelUser())->setCourse($course)->setUser($teacher)->setStatus(CourseRelUser::TEACHER)->setRelationType(0)
        );
        $em->flush();
        $em->refresh($course);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(
            new UsernamePasswordToken($teacher, 'api', $teacher->getRoles())
        );

        return $course;
    }
}
