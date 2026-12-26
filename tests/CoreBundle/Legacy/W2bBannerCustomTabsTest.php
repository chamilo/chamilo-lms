<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use ChamiloSession;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * getCustomTabs() (inc/lib/banner.lib.php): the custom_tab_* rows of the show_tabs setting of the current access URL,
 * minus the ones filtered out by the role of the user.
 */
final class W2bBannerCustomTabsTest extends AbstractApiTest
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

        require_once __DIR__.'/../../../public/main/inc/lib/banner.lib.php';
        $this->conn()->executeStatement("DELETE FROM settings WHERE variable = 'show_tabs' AND subkey LIKE 'custom%'");
    }

    protected function tearDown(): void
    {
        self::getContainer()->get('security.token_storage')->setToken(null);
        ChamiloSession::erase('_user');
        parent::tearDown();
    }

    private function conn(): Connection
    {
        return $this->getEntityManager()->getConnection();
    }

    private function tab(string $variable, ?string $subkey, int $urlId, ?string $subkeytext = 'MyTabs'): void
    {
        if (null === $subkey) {
            // The setting installed with the platform is already there: Oracle's unique index refuses a second row
            // without a subkey, which MySQL's lets through.
            $this->conn()->executeStatement('DELETE FROM settings WHERE variable = ? AND access_url = ? AND subkey IS NULL', [$variable, $urlId]);
        }
        $this->conn()->executeStatement(
            'INSERT INTO settings (access_url, variable, subkey, subkeytext, title, access_url_changeable, selected_value)
             VALUES (?, ?, ?, ?, \'t\', 1, \'true\')',
            [$urlId, $variable, $subkey, $subkeytext]
        );
    }

    private function otherUrl(): int
    {
        $this->conn()->executeStatement(
            "INSERT INTO access_url (url, description, active, created_by, lft, lvl, rgt, is_login_only)
             VALUES ('http://w2b-other.example/', '', 1, 1, 1, 0, 2, 0)"
        );

        return (int) $this->conn()->lastInsertId();
    }

    /**
     * @return list<string>
     */
    private function subkeys(): array
    {
        $subkeys = array_column(getCustomTabs(), 'subkey');
        sort($subkeys);

        return $subkeys;
    }

    private function loginAsStudent(): void
    {
        $user = $this->createUser('w2bbanner', '', '', 'ROLE_STUDENT');
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        self::getContainer()->get('security.token_storage')->setToken($token);
        $this->getEntityManager()->clear();
    }

    public function testOnlyTheCustomTabsOfTheShowTabsSettingAreReturned(): void
    {
        $this->tab('show_tabs', 'custom_tab_1', 1);
        $this->tab('show_tabs', 'custom_tab_zz', 1);
        $this->tab('show_tabs', 'not_custom', 1);
        $this->tab('show_tabs', null, 1);
        $this->tab('other_variable', 'custom_tab_9', 1);

        $this->assertSame(['custom_tab_1', 'custom_tab_zz'], $this->subkeys());
    }

    public function testTheTabsOfAnotherAccessUrlAreIgnored(): void
    {
        $other = $this->otherUrl();
        $this->tab('show_tabs', 'custom_tab_mine', 1);
        $this->tab('show_tabs', 'custom_tab_theirs', $other);

        $this->assertSame(['custom_tab_mine'], $this->subkeys());
    }

    public function testTheRowKeepsTheColumnsTheMenuCodeReads(): void
    {
        $this->tab('show_tabs', 'custom_tab_row', 1, 'RowTabs');

        $tabs = getCustomTabs();
        $this->assertCount(1, $tabs);
        $this->assertSame('show_tabs', $tabs[0]['variable']);
        $this->assertSame('custom_tab_row', $tabs[0]['subkey']);
        $this->assertSame('RowTabs', $tabs[0]['subkeytext']);
        $this->assertSame('true', $tabs[0]['selected_value']);
        $this->assertSame('t', $tabs[0]['title']);
        $this->assertArrayHasKey('id', $tabs[0]);
    }

    public function testTheSubkeyPatternKeepsItsUnderscoreWildcards(): void
    {
        // PINNED QUIRK: LIKE 'custom_tab_%' reads the underscores as single-character wildcards.
        $this->tab('show_tabs', 'customXtabXwild', 1);

        $this->assertSame(['customXtabXwild'], $this->subkeys());
    }

    public function testAnonymousVisitorsGetEveryTabIncludingTheStudentFilteredOnes(): void
    {
        $this->tab('show_tabs', 'custom_tab_a', 1);
        $this->tab('show_tabs', 'custom_tab_b::no-student', 1);
        $this->tab('show_tabs', 'custom_tab_c::only-student', 1);

        // Not a student: the no-student tab stays, the only-student tab goes.
        $this->assertSame(['custom_tab_a', 'custom_tab_b::no-student'], $this->subkeys());
    }

    public function testAStudentDoesNotGetTheNoStudentTabsButGetsTheOnlyStudentOnes(): void
    {
        $this->tab('show_tabs', 'custom_tab_a', 1);
        $this->tab('show_tabs', 'custom_tab_b::no-student', 1);
        $this->tab('show_tabs', 'custom_tab_c::only-student', 1);
        $this->loginAsStudent();

        $this->assertSame(['custom_tab_a', 'custom_tab_c::only-student'], $this->subkeys());
    }

    public function testNoRowGivesAnEmptyList(): void
    {
        $this->assertSame([], getCustomTabs());
    }
}
