<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use GradebookUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * GradebookUtils::getLinkResourceName(): the name shown for each gradebook link by gradebook/gradebook_edit_all.php,
 * which used to select the row from a per-type course table by a legacy id and read the name by position (the
 * tables moved to iid/title columns, so the page failed).
 */
final class W23GradebookLinkResourceNameTest extends AbstractApiTest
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
    }

    private function link(int $type, int $nodeId, int $courseId): int
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->executeStatement(
            'INSERT INTO gradebook_link (ref_id, c_id, type, created_at, weight, visible, locked)
             VALUES (?, ?, ?, \'2020-01-01 00:00:00\', 1, 1, 0)',
            [$nodeId, $courseId, $type]
        );

        return (int) $conn->lastInsertId();
    }

    public function testTheNameIsTheTitleOfTheLinkedLessonOrAssignment(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('w23gl-course');
        $teacher = $this->createUser('w23gl-teacher');

        $lp = (new CLp())
            ->setTitle('w23 Lesson title')
            ->setTheme('chamilo')
            ->setAuthor('author')
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
        ;
        $em->persist($lp);
        $work = (new CStudentPublication())
            ->setTitle('w23 Assignment title')
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($teacher)
            ->setActive(1)
            ->addCourseLink($course, null)
        ;
        $em->persist($work);
        $em->flush();

        $lpLink = $this->link(LINK_LEARNPATH, (int) $lp->getResourceNode()->getId(), (int) $course->getId());
        $workLink = $this->link(LINK_STUDENTPUBLICATION, (int) $work->getResourceNode()->getId(), (int) $course->getId());
        $em->clear();

        $this->assertSame('w23 Lesson title', GradebookUtils::getLinkResourceName($lpLink));
        $this->assertSame('w23 Assignment title', GradebookUtils::getLinkResourceName($workLink));
    }

    public function testAMissingLinkHasNoName(): void
    {
        $this->assertSame('', GradebookUtils::getLinkResourceName(987654321));
    }
}
