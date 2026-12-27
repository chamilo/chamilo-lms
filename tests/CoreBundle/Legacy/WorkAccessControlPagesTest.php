<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;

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
}
