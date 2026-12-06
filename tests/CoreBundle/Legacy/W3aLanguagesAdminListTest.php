<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use SubLanguageManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The list of languages and the bulk "make available / unavailable" action of admin/languages.php, extracted as
 * SubLanguageManager::getAllLanguageRowsInTableOrder() and SubLanguageManager::setLanguagesAvailable().
 */
final class W3aLanguagesAdminListTest extends KernelTestCase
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
        $request = Request::create('/main/admin/languages.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        Container::getEntityManager()->clear();
    }

    private function language(string $name, int $available): int
    {
        $this->conn->executeStatement(
            'INSERT INTO language (parent_id, original_name, english_name, isocode, available) VALUES (NULL, ?, ?, ?, ?)',
            ['Orig '.$name, $name, substr(md5($name), 0, 6), $available]
        );

        return (int) $this->conn->lastInsertId();
    }

    private function available(int $id): int
    {
        return (int) $this->conn->fetchOne('SELECT available FROM language WHERE id = ?', [$id]);
    }

    public function testTheRowsAreInTableOrderWithAllTheColumnsAsStrings(): void
    {
        $suffix = uniqid();
        $z = $this->language('w3a_zz_'.$suffix, 1);
        $a = $this->language('w3a_aa_'.$suffix, 0);

        $rows = SubLanguageManager::getAllLanguageRowsInTableOrder();

        $ids = array_map('intval', array_column($rows, 'id'));
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids, 'in id order, not in name order');
        $this->assertLessThan(array_search($a, $ids, true), array_search($z, $ids, true));
        $row = $rows[array_search($a, $ids, true)];
        $this->assertEqualsCanonicalizing(['id', 'parent_id', 'original_name', 'english_name', 'isocode', 'available'], array_keys($row));
        $this->assertSame('0', (string) $row['available']);
        $this->assertSame('Orig w3a_aa_'.$suffix, $row['original_name']);
        $this->assertNull($row['parent_id']);
        $this->assertSame('1', (string) $rows[array_search($z, $ids, true)]['available']);
    }

    public function testOnlyTheGivenLanguagesAreMadeAvailableOrUnavailable(): void
    {
        $a = $this->language('w3a_a_'.uniqid(), 0);
        $b = $this->language('w3a_b_'.uniqid(), 0);
        $c = $this->language('w3a_c_'.uniqid(), 0);

        SubLanguageManager::setLanguagesAvailable([$a, $b], true);
        $this->assertSame([1, 1, 0], [$this->available($a), $this->available($b), $this->available($c)]);

        SubLanguageManager::setLanguagesAvailable([$b], false);
        $this->assertSame([1, 0, 0], [$this->available($a), $this->available($b), $this->available($c)]);
    }

    public function testAnEmptyListChangesNothing(): void
    {
        $a = $this->language('w3a_e_'.uniqid(), 1);
        $before = $this->conn->fetchOne('SELECT COUNT(*) FROM language WHERE available = 1');

        SubLanguageManager::setLanguagesAvailable([], false);

        $this->assertSame(1, $this->available($a));
        $this->assertEquals($before, $this->conn->fetchOne('SELECT COUNT(*) FROM language WHERE available = 1'));
    }

    public function testTheIdsAreCastToIntegers(): void
    {
        $a = $this->language('w3a_i_'.uniqid(), 0);
        $b = $this->language('w3a_j_'.uniqid(), 0);

        SubLanguageManager::setLanguagesAvailable([(string) $a, $b.' OR 1=1'], true);

        $this->assertSame([1, 1], [$this->available($a), $this->available($b)]);
        $this->assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM language WHERE available = 0 AND english_name LIKE ?', ['w3a_i_%']));
    }
}
