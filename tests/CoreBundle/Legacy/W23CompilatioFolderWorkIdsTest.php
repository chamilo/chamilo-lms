<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Compilatio;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Compilatio::getAnalysedWorkIdsOfFolder(): the ids that work/work_list_all.php hands to the JavaScript that polls the
 * state of the anti-plagiarism analyses. The page selected c_student_publication.c_id and .id, which no longer exist.
 */
final class W23CompilatioFolderWorkIdsTest extends AbstractApiTest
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
        if (!class_exists(Compilatio::class)) {
            require_once api_get_path(SYS_CODE_PATH).'inc/lib/Compilatio.php';
        }
    }

    private function publish(CStudentPublication $parent, string $title, int $active, $course, $user): CStudentPublication
    {
        $work = (new CStudentPublication())
            ->setTitle($title)
            ->setParent($parent)
            ->setPublicationParent($parent)
            ->setFiletype('file')
            ->setWeight(100)
            ->setCreator($user)
            ->setUser($user)
            ->setActive($active)
        ;
        $this->getEntityManager()->persist($work);

        return $work;
    }

    private function document(int $courseId, int $workId): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO c_plagiarism_compilatio_docs (c_id, document_id, compilatio_id) VALUES (?, ?, ?)',
            [$courseId, $workId, 'abc']
        );
    }

    public function testOnlyActiveSubmissionsOfTheFolderWithACompilatioDocumentAreListed(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('w23cf-course');
        $teacher = $this->createUser('w23cf-teacher');
        $folder = (new CStudentPublication())
            ->setTitle('w23 folder')->setParent($course)->setFiletype('folder')->setWeight(100)
            ->setCreator($teacher)->setActive(1)->addCourseLink($course, null)
        ;
        $otherFolder = (new CStudentPublication())
            ->setTitle('w23 other folder')->setParent($course)->setFiletype('folder')->setWeight(100)
            ->setCreator($teacher)->setActive(1)->addCourseLink($course, null)
        ;
        $em->persist($folder);
        $em->persist($otherFolder);
        $analysed = $this->publish($folder, 'analysed', 1, $course, $teacher);
        $inactive = $this->publish($folder, 'inactive', 0, $course, $teacher);
        $noDocument = $this->publish($folder, 'nodoc', 1, $course, $teacher);
        $elsewhere = $this->publish($otherFolder, 'elsewhere', 1, $course, $teacher);
        $em->flush();

        $courseId = (int) $course->getId();
        foreach ([$analysed, $inactive, $elsewhere] as $work) {
            $this->document($courseId, (int) $work->getIid());
        }
        $this->document($courseId + 1000, (int) $noDocument->getIid());

        $this->assertSame(
            [(int) $analysed->getIid()],
            Compilatio::getAnalysedWorkIdsOfFolder((int) $folder->getIid(), $courseId)
        );
        $this->assertSame(
            [(int) $elsewhere->getIid()],
            Compilatio::getAnalysedWorkIdsOfFolder((int) $otherFolder->getIid(), $courseId)
        );
        $this->assertSame([], Compilatio::getAnalysedWorkIdsOfFolder((int) $folder->getIid(), $courseId + 5000));
    }
}
