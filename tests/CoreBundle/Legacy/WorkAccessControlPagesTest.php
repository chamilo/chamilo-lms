<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CStudentPublicationAssignment;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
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

    public function testALearnerCannotSubmitAfterTheEndDate(): void
    {
        require_once __DIR__.'/../../../public/main/work/work.lib.php';
        $em = $this->getEntityManager();
        Container::setContainer(self::getContainer());
        Database::setManager($em);
        Database::setConnection($em->getConnection());
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/work/upload.php');
        $request->setSession($session);
        Container::setRequest($request);

        $course = $this->createCourse('wp late course');
        $learner = $this->createUser('wp_late_learner');
        $assignment = (new CStudentPublication())
            ->setTitle('wp_assignment')
            ->setFiletype('folder')
            ->setUser($this->getUser('admin'))
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        $em->persist($assignment);
        $em->flush();
        $settings = (new CStudentPublicationAssignment())
            ->setPublication($assignment)
            ->setEndsOn(new DateTime('-1 day'))
        ;
        $em->persist($settings);
        $em->flush();
        $iid = (int) $assignment->getIid();
        $em->clear();

        $count = static fn (): int => (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM c_student_publication');
        $before = $count();

        $result = processWorkForm(
            ['iid' => $iid],
            ['title' => 'wp_late', 'description' => '', 'contains_file' => 0],
            ['real_id' => (int) $course->getId()],
            0,
            0,
            (int) $learner->getId(),
            [],
            false,
            false
        );

        $this->assertNull($result);
        $this->assertSame($before, $count());
    }

    public function testActionTokenIsStableAndChecked(): void
    {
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
        $url = workActionUrl('http://x.test/main/work/work_list_all.php?cid=1&action=delete');
        $this->assertStringContainsString('&work_sec_token='.workActionToken(), $url);
    }
}
