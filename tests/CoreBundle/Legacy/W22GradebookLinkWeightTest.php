<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use GradebookUtils;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * GradebookUtils::getLinkWeight(): the weight shown in the survey edition form (survey/create_new_survey.php) for
 * the gradebook link of the survey.
 */
final class W22GradebookLinkWeightTest extends KernelTestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/survey/create_new_survey.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function link(float $weight): int
    {
        $nodeId = (int) $this->conn->fetchOne('SELECT id FROM resource_node ORDER BY id LIMIT 1');
        $courseId = (int) $this->conn->fetchOne('SELECT id FROM course ORDER BY id LIMIT 1');
        $this->conn->executeStatement(
            'INSERT INTO gradebook_link (ref_id, c_id, type, created_at, weight, visible, locked)
             VALUES (?, ?, 8, \'2020-01-01 00:00:00\', ?, 1, 0)',
            [$nodeId, $courseId, $weight]
        );

        return (int) $this->conn->lastInsertId();
    }

    public function testTheWeightOfTheGivenLinkIsReturnedAsAFloat(): void
    {
        $a = $this->link(2.5);
        $b = $this->link(7.0);

        $this->assertSame(2.5, GradebookUtils::getLinkWeight($a));
        $this->assertSame(7.0, GradebookUtils::getLinkWeight($b));
    }

    public function testAZeroWeightIsNotTakenForAMissingLink(): void
    {
        $zero = $this->link(0.0);

        $this->assertSame(0.0, GradebookUtils::getLinkWeight($zero));
        $this->assertNull(GradebookUtils::getLinkWeight($zero + 99999));
    }
}
