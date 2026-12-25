<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SettingsCurrentRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The two queries of admin/settings.php, extracted as SettingsCurrentRepository::resetCheckboxAndRadioValues() and
 * SettingsCurrentRepository::findSubkeysByVariable().
 */
final class W3aSettingsCurrentAdminTest extends KernelTestCase
{
    private Connection $conn;
    private SettingsCurrentRepository $repo;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $httpSession = new HttpSession(new MockArraySessionStorage());
        Container::setSession($httpSession);
        $request = Request::create('/main/admin/settings.php');
        $request->setSession($httpSession);
        Container::setRequest($request);
        $this->conn = $container->get('doctrine')->getConnection();
        $this->repo = $container->get(SettingsCurrentRepository::class);
    }

    private function otherUrl(): int
    {
        $this->conn->executeStatement(
            "INSERT INTO access_url (lft, lvl, rgt, url, description, active, created_by, is_login_only) VALUES (1, 0, 2, 'http://w3a.example/', '', 1, 1, 0)"
        );

        return (int) $this->conn->lastInsertId();
    }

    private function setting(string $variable, ?string $subkey, string $type, string $value, int $url = 1): int
    {
        $this->conn->executeStatement(
            'INSERT INTO settings (access_url, variable, subkey, type, category, selected_value, title, access_url_changeable) VALUES (?, ?, ?, ?, ?, ?, ?, 1)',
            [$url, $variable, $subkey, $type, 'w3a', $value, 'w3a']
        );

        return (int) $this->conn->lastInsertId();
    }

    private function value(int $id): ?string
    {
        $v = $this->conn->fetchOne('SELECT selected_value FROM settings WHERE id = ?', [$id]);

        return false === $v ? null : (string) $v;
    }

    public function testOnlyTheCheckboxAndRadioRowsOfTheVariableAndTheUrlAreSwitchedOff(): void
    {
        $url2 = $this->otherUrl();
        $var = 'w3a_var_'.uniqid();
        $checkbox = $this->setting($var, 'a', 'checkbox', 'true');
        $radio = $this->setting($var, 'b', 'radio', 'true');
        $text = $this->setting($var, 'c', 'textfield', 'keep');
        $otherUrl = $this->setting($var, 'a', 'checkbox', 'true', $url2);
        $otherVar = $this->setting($var.'_x', 'a', 'checkbox', 'true');

        $this->repo->resetCheckboxAndRadioValues($var, 1);

        $this->assertSame('false', $this->value($checkbox));
        $this->assertSame('false', $this->value($radio));
        $this->assertSame('keep', $this->value($text));
        $this->assertSame('true', $this->value($otherUrl));
        $this->assertSame('true', $this->value($otherVar));
    }

    public function testQuotesInTheVariableDoNotBreakTheUpdate(): void
    {
        $var = 'w3a_q_'.uniqid();
        $checkbox = $this->setting($var."'x", null, 'checkbox', 'true');

        $this->repo->resetCheckboxAndRadioValues($var."'x", 1);
        $this->assertSame('false', $this->value($checkbox));

        $bystander = $this->setting($var.'_b', null, 'checkbox', 'true');
        $this->repo->resetCheckboxAndRadioValues("' OR '1'='1", 1);
        $this->assertSame('true', $this->value($bystander));
    }

    public function testTheSubkeysOfAllTheRowsOfTheVariableAreListed(): void
    {
        $url2 = $this->otherUrl();
        $var = 'w3a_sub_'.uniqid();
        $this->setting($var, 'one', 'checkbox', 'true');
        $this->setting($var, 'two', 'checkbox', 'false');
        $this->setting($var, 'one', 'checkbox', 'true', $url2);
        $this->setting($var, null, 'textfield', 'x');
        $this->setting($var.'_other', 'zzz', 'checkbox', 'true');

        $subkeys = $this->repo->findSubkeysByVariable($var);

        sort($subkeys);
        // A missing subkey is NULL, and '' through a mapped read on Oracle, which has no empty string.
        $noSubkey = $this->conn->getDatabasePlatform() instanceof OraclePlatform ? '' : null;
        $this->assertSame([$noSubkey, 'one', 'one', 'two'], $subkeys);
        $this->assertSame([], $this->repo->findSubkeysByVariable('w3a_missing_'.uniqid()));
    }
}
