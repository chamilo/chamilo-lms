<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * view.php only ran protectWork() on the parent folder: the submission itself must also belong to the
 * current course, or its session.
 */
final class WorkAccessControlPagesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testASubmissionOfASessionDoesNotBelongToAnotherContext(): void
    {
        require_once __DIR__.'/../../../public/main/work/work.lib.php';
        $em = $this->getEntityManager();
        Container::setContainer(self::getContainer());
        Database::setManager($em);
        Database::setConnection($em->getConnection());

        $course = $this->createCourse('wp view course');
        $sessionA = $this->createSession('wp view session a');
        $sessionB = $this->createSession('wp view session b');
        $work = (new CStudentPublication())
            ->setTitle('wp_submission')
            ->setFiletype('file')
            ->setUser($this->getUser('admin'))
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course, $sessionA)
        ;
        $em->persist($work);
        $em->flush();

        $id = (int) $work->getIid();
        $courseId = (int) $course->getId();

        $this->assertTrue(workBelongsToCourse($id, $courseId, (int) $sessionA->getId()));
        $this->assertFalse(workBelongsToCourse($id, $courseId, (int) $sessionB->getId()));
        $this->assertFalse(workBelongsToCourse($id, $courseId, 0));
    }

    public function testViewAndEditPagesNeedTheExactCourseAndSessionOfTheSubmission(): void
    {
        $dir = __DIR__.'/../../../public/main/work/';

        $this->assertStringContainsString(
            'workIsInCourseSession($id, api_get_course_int_id(), api_get_session_id())',
            (string) file_get_contents($dir.'view.php')
        );
        $this->assertStringContainsString(
            'workIsInCourseSession($item_id, $course_id, $session_id)',
            (string) file_get_contents($dir.'edit.php')
        );
        $this->assertStringContainsString(
            'workItemIsInFolder($item_id, $work_id)',
            (string) file_get_contents($dir.'edit.php')
        );
    }

    public function testActionTokenIsStableAndChecked(): void
    {
        $this->pushLegacySession();
        $token = workActionToken();
        $this->assertNotSame('', $token);
        $this->assertSame($token, workActionToken(), 'opening a second tab must not invalidate the links of the first');

        $_GET = [];
        $this->assertFalse(workActionTokenIsValid(), 'no token');
        $_GET['work_sec_token'] = 'forged';
        $this->assertFalse(workActionTokenIsValid(), 'wrong token');
        $_GET['work_sec_token'] = $token;
        $this->assertTrue(workActionTokenIsValid());
    }

    public function testActionUrlCarriesTheToken(): void
    {
        $this->pushLegacySession();
        $url = workActionUrl('http://x.test/main/work/work_list_all.php?cid=1&action=delete');
        $this->assertStringContainsString('&work_sec_token='.workActionToken(), $url);
    }
    private function pushLegacySession(): void
    {
        require_once __DIR__.'/../../../public/main/work/work.lib.php';
        self::bootKernel();
        Container::setContainer(self::getContainer());
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
    }
}
