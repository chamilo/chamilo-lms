<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use CourseManager;
use Database;
use SessionManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * SessionManager::setPosition() and CourseManager::getIdAndTitleListByIds(): what inc/ajax/session.ajax.php writes
 * (drag and drop order of the sessions) and reads (courses of a session) for its select lists.
 */
final class W22SessionAjaxHelpersTest extends AbstractApiTest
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

    private function position(int $sessionId): int
    {
        return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT position FROM session WHERE id = ?', [$sessionId]);
    }

    public function testThePositionIsSetOnlyOnTheGivenSession(): void
    {
        $a = $this->createSession('w22pos-a');
        $b = $this->createSession('w22pos-b');
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE session SET position = 4 WHERE id = ?', [$b->getId()]);

        SessionManager::setPosition((int) $a->getId(), 7);

        $this->assertSame(7, $this->position((int) $a->getId()));
        $this->assertSame(4, $this->position((int) $b->getId()));
    }

    public function testAnUnknownSessionAndAZeroPositionAreHandled(): void
    {
        $a = $this->createSession('w22pos-c');
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE session SET position = 5 WHERE id = ?', [$a->getId()]);

        SessionManager::setPosition((int) $a->getId() + 99999, 9);
        $this->assertSame(5, $this->position((int) $a->getId()));

        SessionManager::setPosition((int) $a->getId(), 0);
        $this->assertSame(0, $this->position((int) $a->getId()));
    }

    public function testTheCoursesAreListedByTitleAndOnlyThoseAsked(): void
    {
        $b = $this->createCourse('w22crs-b');
        $a = $this->createCourse('w22crs-a');
        $this->createCourse('w22crs-not-asked');

        $rows = CourseManager::getIdAndTitleListByIds([(int) $b->getId(), (int) $a->getId(), (int) $b->getId() + 99999]);

        $this->assertSame(['w22crs-a', 'w22crs-b'], array_column($rows, 'title'));
        $this->assertSame([(int) $a->getId(), (int) $b->getId()], array_map('intval', array_column($rows, 'id')));
        $this->assertSame(['id', 'title'], array_keys($rows[0]));
    }
}
