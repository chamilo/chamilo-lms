<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Career;
use Chamilo\CoreBundle\Entity\Career as CareerEntity;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Career::get_status() (inc/lib/career.lib.php), read by admin/careers.php to tell archived from active careers.
 */
final class W2bCareerGetStatusTest extends AbstractApiTest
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

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function career(int $status): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO career (title, description, status, created_at, updated_at) VALUES ('w2b career', '', ?, NOW(), NOW())",
            [$status]
        );

        return (int) $this->conn()->lastInsertId();
    }

    public function testAnActiveCareerHasTheTruthyStatusOne(): void
    {
        $status = (new Career())->get_status($this->career(1));

        $this->assertEquals(1, $status);
        $this->assertTrue((bool) $status);
    }

    public function testAnArchivedCareerHasTheFalsyStatusZero(): void
    {
        $status = (new Career())->get_status($this->career(0));

        $this->assertNotFalse($status);
        $this->assertEquals(0, $status);
        $this->assertFalse((bool) $status);
    }

    public function testTheStatusIsReadFromTheRequestedCareerOnly(): void
    {
        $active = $this->career(1);
        $archived = $this->career(0);
        $career = new Career();

        $this->assertEquals(1, $career->get_status($active));
        $this->assertEquals(0, $career->get_status($archived));
        $this->assertEquals(1, $career->get_status((string) $active));
    }

    public function testTheStatusIsReadFromTheDatabaseEvenWhenTheEntityIsAlreadyLoaded(): void
    {
        $id = $this->career(1);
        $this->getEntityManager()->find(CareerEntity::class, $id);
        $this->conn()->executeStatement('UPDATE career SET status = 0 WHERE id = ?', [$id]);

        $this->assertEquals(0, (new Career())->get_status($id));
    }

    public function testAnUnknownCareerGivesFalse(): void
    {
        $this->assertFalse((new Career())->get_status(999999999));
        $this->assertFalse((new Career())->get_status(0));
    }

    public function testAnInjectedIdIsCastToAnInteger(): void
    {
        $active = $this->career(1);

        $this->assertEquals(1, (new Career())->get_status($active."' OR '1'='1"));
        $this->assertFalse((new Career())->get_status("0' OR '1'='1"));
    }
}
