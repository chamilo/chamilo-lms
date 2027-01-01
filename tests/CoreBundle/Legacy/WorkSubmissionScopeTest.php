<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Compilatio;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The submission ids of the assignment pages come from the request.
 */
final class WorkSubmissionScopeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testASubmissionIsOnlyActionableInItsFolderCourseAndSession(): void
    {
        require_once __DIR__.'/../../../public/main/work/work.lib.php';
        $em = $this->getEntityManager();
        Container::setContainer(self::getContainer());
        Database::setManager($em);
        Database::setConnection($em->getConnection());

        $course = $this->createCourse('ws scope course');
        $otherCourse = $this->createCourse('ws scope other course');
        $sessionA = $this->createSession('ws scope session a');
        $sessionB = $this->createSession('ws scope session b');
        $admin = $this->getUser('admin');

        $folder = (new CStudentPublication())
            ->setTitle('ws_folder')
            ->setFiletype('folder')
            ->setUser($admin)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $em->persist($folder);
        $submission = (new CStudentPublication())
            ->setTitle('ws_submission')
            ->setFiletype('file')
            ->setUser($admin)
            ->setPublicationParent($folder)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course, $sessionA)
        ;
        $em->persist($submission);
        $em->flush();

        $id = (int) $submission->getIid();
        $folderId = (int) $folder->getIid();
        $courseId = (int) $course->getId();

        $this->assertTrue(workItemIsInFolderOfCourseSession($id, $folderId, $courseId, (int) $sessionA->getId()));
        $this->assertFalse(workItemIsInFolderOfCourseSession($id, $folderId, $courseId, (int) $sessionB->getId()));
        $this->assertFalse(workItemIsInFolderOfCourseSession($id, $folderId, $courseId, 0));
        $this->assertFalse(
            workItemIsInFolderOfCourseSession($id, $folderId, (int) $otherCourse->getId(), (int) $sessionA->getId())
        );
        $this->assertFalse(workItemIsInFolderOfCourseSession($id, $id, $courseId, (int) $sessionA->getId()));
    }

    public function testThePageActionsUseThatCheck(): void
    {
        $page = (string) file_get_contents(__DIR__.'/../../../public/main/work/work_list_all.php');

        $this->assertStringContainsString("['export_to_doc', 'delete', 'make_visible', 'make_invisible']", $page);
        $this->assertStringContainsString(
            'workItemIsInFolderOfCourseSession($itemId, $workId, api_get_course_int_id(), api_get_session_id())',
            $page
        );
    }

    public function testCompilatioOnlyLooksUpAnInteger(): void
    {
        Container::setContainer(self::getContainer());
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        $compilatio = $this->getMockBuilder(Compilatio::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCompilatioId'])
            ->getMock()
        ;
        $compilatio->expects($this->once())
            ->method('getCompilatioId')
            ->with($this->identicalTo(12))
            ->willReturn(null)
        ;

        $compilatio->giveWorkIdState('12 and more');
    }
}
