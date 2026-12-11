<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Connection;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * SessionManager::setSessionTitle(): the rename of the sessions of an anonymized user (admin/user_anonymize_import.php).
 */
final class W3aSessionSetTitleTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/admin/user_anonymize_import.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function title(int $id): string
    {
        return (string) $this->conn->fetchOne('SELECT title FROM session WHERE id = ?', [$id]);
    }

    public function testOnlyTheTitleOfTheGivenSessionChanges(): void
    {
        $a = (int) $this->createSession('w3a title a')->getId();
        $b = (int) $this->createSession('w3a title b')->getId();

        SessionManager::setSessionTitle($a, 'anon_session5f.123');

        $this->assertSame('anon_session5f.123', $this->title($a));
        $this->assertSame('w3a title b', $this->title($b));
    }

    public function testAQuoteInTheTitleIsStoredAsIs(): void
    {
        $a = (int) $this->createSession('w3a title q')->getId();

        SessionManager::setSessionTitle($a, "O'Brien \\ \"x\"");

        $this->assertSame("O'Brien \\ \"x\"", $this->title($a));
    }

    public function testAnUnknownSessionChangesNothing(): void
    {
        $a = (int) $this->createSession('w3a title u')->getId();

        SessionManager::setSessionTitle($a + 99999, 'nothing');

        $this->assertSame('w3a title u', $this->title($a));
    }
}
