<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Characterization tests for searchSetting() of public/main/admin/settings.lib.php (the settings search box).
 * Fixtures use the token "zzsrch" in the title, the comment or the variable.
 */
final class SettingsSearchCharacterizationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/admin/settings.lib.php');
        $request->setSession($session);
        Container::setRequest($request);
        if (!\function_exists('searchSetting')) {
            require_once __DIR__.'/../../../public/main/admin/settings.lib.php';
        }
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function setting(string $variable, string $category, string $title, ?string $comment): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO settings (access_url, variable, subkey, type, category, selected_value, title, comment, scope, subkeytext, access_url_locked, access_url_changeable, confidential)
             VALUES (1, ?, NULL, \'textfield\', ?, \'v\', ?, ?, NULL, NULL, 0, 0, 0)',
            [$variable, $category, $title, $comment]
        );

        return (int) $this->conn()->lastInsertId();
    }

    /**
     * @return int[]
     */
    private function ids(string $search): array
    {
        return array_map(static fn (array $row): int => (int) $row['id'], searchSetting($search));
    }

    public function testEmptySearchReturnsNothing(): void
    {
        $this->assertSame([], searchSetting(''));
        $this->assertSame([], searchSetting('0'));
    }

    public function testFindsByTitleCaseInsensitivelyInIdOrder(): void
    {
        $first = $this->setting('zzsrch_one', 'Platform', 'Zzsrch Alpha Title', 'plain');
        $second = $this->setting('zzsrch_two', 'Platform', 'other zzsrch alpha title', 'plain');
        $this->setting('zzsrch_three', 'Platform', 'unrelated', 'plain');

        $this->assertSame([$first, $second], $this->ids('ZZSRCH ALPHA TITLE'));
    }

    public function testFindsByComment(): void
    {
        $id = $this->setting('zzsrch_c', 'Platform', 'no match here', 'Contains a zzsrch Beta Comment');
        $this->setting('zzsrch_d', 'Platform', 'no match here', 'nothing');

        $this->assertSame([$id], $this->ids('zzsrch beta comment'));
    }

    public function testFindsByVariableCaseSensitivelyAgainstTheLowercasedSearch(): void
    {
        $lower = $this->setting('zzsrch_gamma_var', 'Platform', 'no match here', 'nothing');
        $this->setting('zzsrch_GAMMA_upper', 'Platform', 'no match here', 'nothing');

        $this->assertSame([$lower], $this->ids('zzsrch_gamma'));
    }

    public function testPluginsCategoryIsExcluded(): void
    {
        $platform = $this->setting('zzsrch_p1', 'Platform', 'zzsrch delta', 'nothing');
        $this->setting('zzsrch_p2', 'Plugins', 'zzsrch delta', 'nothing');

        $this->assertSame([$platform], $this->ids('zzsrch delta'));
    }

    public function testRowKeepsEveryColumnOfTheSettingsTable(): void
    {
        $id = $this->setting('zzsrch_shape', 'Platform', 'zzsrch shape title', 'shape comment');
        $expected = $this->conn()->fetchAssociative('SELECT * FROM settings WHERE id = ?', [$id]);

        $rows = searchSetting('zzsrch shape title');

        $this->assertCount(1, $rows);
        // The column order differs between a schema built from the entities and a migrated one.
        $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($rows[0]));
        foreach ($expected as $key => $value) {
            if (null === $value && $this->isOracle()) {
                // A NULL text column is '' through the mapped read on Oracle, and a NULL one stays NULL.
                $this->assertContains($rows[0][$key], [null, ''], $key);

                continue;
            }
            $this->assertSame($value, $rows[0][$key], $key);
        }
    }

    public function testASettingWithANullCommentDoesNotBreakTheSearch(): void
    {
        $nullComment = $this->setting('zzsrch_null', 'Platform', 'zzsrch epsilon title', null);
        $this->setting('zzsrch_null2', 'Platform', 'unrelated', null);

        $this->assertSame([$nullComment], $this->ids('zzsrch epsilon'));
        $this->assertSame([], $this->ids('zzsrch_nothing_matches'));
        $this->assertContains(
            (int) $this->conn()->fetchOne('SELECT id FROM settings WHERE variable = ?', ['zzsrch_null2']),
            $this->ids('zzsrch_null2')
        );
    }
}
