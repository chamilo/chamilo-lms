<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Compilatio;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Compilatio::getDocumentIdsOfCourse(): the documents of a course already sent to Compilatio, listed by
 * work/work_list_all.php to know which works have an analysis to follow.
 */
final class W22CompilatioDocumentIdsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/work/work_list_all.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        Container::getEntityManager()->clear();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function doc(int $courseId, int $documentId): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO c_plagiarism_compilatio_docs (c_id, document_id, compilatio_id) VALUES (?, ?, ?)',
            [$courseId, $documentId, md5((string) $documentId)]
        );
    }

    public function testOnlyTheDocumentsOfTheCourseAreListed(): void
    {
        $a = (int) $this->createCourse('w22comp-a')->getId();
        $b = (int) $this->createCourse('w22comp-b')->getId();
        $this->doc($a, 101);
        $this->doc($a, 102);
        $this->doc($b, 201);

        $ids = array_map('intval', Compilatio::getDocumentIdsOfCourse($a));
        sort($ids);
        $this->assertSame([101, 102], $ids);
        $this->assertSame([201], array_map('intval', Compilatio::getDocumentIdsOfCourse($b)));
    }

    public function testACourseWithoutDocumentsGivesAnEmptyList(): void
    {
        $c = (int) $this->createCourse('w22comp-c')->getId();

        $this->assertSame([], Compilatio::getDocumentIdsOfCourse($c));
        $this->assertSame([], Compilatio::getDocumentIdsOfCourse($c + 99999));
    }
}
