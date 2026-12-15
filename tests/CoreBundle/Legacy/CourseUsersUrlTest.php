<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Legacy pages used to link to main/user/user.php. That page is gone: every link to the course Users tool must go
 * through CourseManager::getCourseUsersUrl(), which targets the Vue tool and keeps the course/session context.
 */
final class CourseUsersUrlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/lib/course.lib.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    public function testUrlTargetsTheVueToolWithCourseAndSessionContext(): void
    {
        $course = $this->createCourse('cuu_course');
        $nodeId = $course->getResourceNode()->getId();

        $url = CourseManager::getCourseUsersUrl((int) $course->getId(), 7, 'classes', ['type' => 1]);

        $this->assertStringContainsString('/resources/course-users/'.$nodeId.'/classes?', $url);
        $this->assertStringContainsString('cid='.$course->getId().'&sid=7&type=1', $url);
        $this->assertStringNotContainsString('user/user.php', $url);
    }

    public function testSessionIsOmittedWhenThereIsNone(): void
    {
        $course = $this->createCourse('cuu_course2');

        $url = CourseManager::getCourseUsersUrl((int) $course->getId());

        $this->assertStringNotContainsString('sid=', $url);
        $this->assertStringContainsString('?cid='.$course->getId(), $url);
    }

    public function testUnknownCourseFallsBackToTheCourseHomeNotToALegacyPage(): void
    {
        $url = CourseManager::getCourseUsersUrl(999999999);

        $this->assertStringContainsString('/course/999999999/home?cid=999999999', $url);
    }
}
