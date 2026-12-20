<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * my_space/user_import.php read the course ids of the session with a raw "SELECT c_id FROM session_rel_course" query;
 * SessionManager::getCoursesInSession() gives the same list.
 */
final class W22MySpaceUserImportCourseListTest extends AbstractApiTest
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

    /**
     * The statement the page used to run, kept here as the reference of the behaviour.
     *
     * @return int[]
     */
    private function legacyList(int $idSession): array
    {
        $tbl_session_rel_course = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
        $sql = "SELECT c_id FROM $tbl_session_rel_course WHERE session_id ='$idSession'";
        $result = Database::query($sql);
        $course_list = [];
        while ($row = Database::fetch_array($result)) {
            $course_list[] = (int) $row['c_id'];
        }
        sort($course_list);

        return $course_list;
    }

    private function newList(int $idSession): array
    {
        $list = array_map('intval', SessionManager::getCoursesInSession($idSession));
        sort($list);

        return $list;
    }

    public function testTheCoursesOfTheSessionAreTheSameAsBefore(): void
    {
        $c1 = $this->createCourse('w22ui-c1');
        $c2 = $this->createCourse('w22ui-c2');
        $c3 = $this->createCourse('w22ui-c3');
        $session = $this->createSession('w22ui-s1')->addCourse($c1)->addCourse($c2);
        $other = $this->createSession('w22ui-s2')->addCourse($c3);
        $this->getEntityManager()->flush();

        $this->assertSame([(int) $c1->getId(), (int) $c2->getId()], $this->legacyList((int) $session->getId()));
        $this->assertSame($this->legacyList((int) $session->getId()), $this->newList((int) $session->getId()));
        $this->assertSame([(int) $c3->getId()], $this->newList((int) $other->getId()));
    }

    public function testASessionWithoutCoursesAndAnUnknownSessionGiveAnEmptyList(): void
    {
        $session = $this->createSession('w22ui-s3');
        $this->getEntityManager()->flush();

        $this->assertSame([], $this->legacyList((int) $session->getId()));
        $this->assertSame([], $this->newList((int) $session->getId()));
        $this->assertSame([], $this->newList((int) $session->getId() + 99999));
    }
}
