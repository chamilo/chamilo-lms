<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use CourseManager;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * CourseManager::get_logged_user_course_html(): the "Unsubscribe" button of the "my courses" list is offered only
 * when the platform setting and the course flag both allow it. The course flag is a boolean, not the string '1'.
 */
final class W22CourseUnregisterButtonTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
        ChamiloSession::erase('_user');
    }

    protected function tearDown(): void
    {
        ChamiloSession::erase('_user');
        parent::tearDown();
    }

    private function listing(int $unsubscribe, string $setting): array
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting(
            'course.enable_unsubscribe_button_on_my_course_page',
            $setting
        );
        $user = $this->createUser('w22unreg'.$unsubscribe.$setting);
        $course = $this->createCourse('w22unreg'.$unsubscribe.$setting);
        $conn = $this->getEntityManager()->getConnection();
        $conn->executeStatement('UPDATE course SET unsubscribe = ?, visibility = ? WHERE id = ?', [$unsubscribe, Course::OPEN_PLATFORM, $course->getId()]);
        $conn->executeStatement(
            'INSERT INTO course_rel_user (c_id, user_id, status, relation_type, visibility, progress, sort, user_course_cat, is_tutor)
             VALUES (?, ?, 5, 0, 1, 0, 0, 0, 0)',
            [$course->getId(), $user->getId()]
        );
        $this->getEntityManager()->clear();
        ChamiloSession::write('_user', ['id' => $user->getId()]);

        return CourseManager::get_logged_user_course_html(['real_id' => $course->getId()]);
    }

    public function testStudentGetsTheButtonWhenCourseAndSettingAllow(): void
    {
        $output = $this->listing(1, 'true');

        $this->assertArrayHasKey('unregister_button', $output[1]);
        $this->assertStringContainsString('action=unsubscribe', $output[1]['unregister_button']);
    }

    public function testStudentGetsNoButtonWhenTheCourseForbidsUnsubscribing(): void
    {
        $output = $this->listing(0, 'true');

        $this->assertArrayNotHasKey('unregister_button', $output[1]);
    }

    public function testStudentGetsNoButtonWhenThePlatformSettingIsOff(): void
    {
        $output = $this->listing(1, 'false');

        $this->assertArrayNotHasKey('unregister_button', $output[1]);
    }
}
