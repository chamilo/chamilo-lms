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
 * session/session_category_edit.php read its category with a raw "SELECT * FROM session_category" query and uses the
 * title and the two dates; SessionManager::get_session_category() gives the same values.
 */
final class W22SessionCategoryEditRowTest extends AbstractApiTest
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

    private function category(string $title, ?string $start, ?string $end): int
    {
        $conn = $this->getEntityManager()->getConnection();
        $conn->executeStatement(
            'INSERT INTO session_category (access_url_id, title, date_start, date_end) VALUES (1, ?, ?, ?)',
            [$title, $start, $end]
        );

        return (int) $conn->lastInsertId();
    }

    /**
     * The statement the page used to run, kept here as the reference of the behaviour.
     */
    private function legacyRow(int $id): array|false|null
    {
        $tbl_session_category = Database::get_main_table(TABLE_MAIN_SESSION_CATEGORY);
        $sql = "SELECT * FROM $tbl_session_category WHERE id = '".$id."' ORDER BY title";

        return Database::fetch_array(Database::query($sql));
    }

    public function testTheUsedColumnsAreTheSameAsBefore(): void
    {
        $id = $this->category('w22cat-dates', '2030-02-03', '2030-04-05');

        $old = $this->legacyRow($id);
        $new = SessionManager::get_session_category($id);

        $this->assertSame('w22cat-dates', $old['title']);
        foreach (['title', 'date_start', 'date_end'] as $key) {
            // A raw read of an Oracle DATE has a time ('2030-02-03 00:00:00'): the day is what the page shows.
            $expected = 'title' === $key ? $old[$key] : substr((string) $old[$key], 0, 10);
            $this->assertSame($expected, $new[$key], $key);
        }
        $this->assertSame('2030-02-03', $new['date_start']);
        $this->assertSame('2030-04-05', $new['date_end']);
    }

    public function testACategoryWithoutDatesAndAnUnknownIdBehaveAsBefore(): void
    {
        $id = $this->category('w22cat-nodates', null, null);

        $new = SessionManager::get_session_category($id);
        $this->assertEmpty($new['date_start']);
        $this->assertEmpty($new['date_end']);
        $this->assertSame('w22cat-nodates', $new['title']);

        $this->assertEmpty($this->legacyRow($id + 99999));
        $this->assertFalse(SessionManager::get_session_category($id + 99999));
    }
}
