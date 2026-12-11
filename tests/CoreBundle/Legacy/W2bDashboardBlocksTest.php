<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use DashboardManager;
use Database;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * DashboardManager::get_block_data_without_plugin() and display_dashboard_plugin_checkboxes()
 * (public/main/inc/lib/dashboard.lib.php), the plugin administration list of the dashboard.
 */
final class W2bDashboardBlocksTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/lib/dashboard.lib.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function block(string $path, int $active, ?string $title = null, ?string $description = null): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO block (title, description, path, controller, active) VALUES (?, ?, ?, ?, ?)',
            [$title ?? 'title_'.$path, $description ?? 'desc_'.$path, $path, 'Ctl'.$path, $active]
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function active(int $id): int
    {
        return (int) $this->conn()->fetchOne('SELECT active FROM block WHERE id = ?', [$id]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function disabledByPath(): array
    {
        $byPath = [];
        foreach (DashboardManager::get_block_data_without_plugin() as $row) {
            if (str_starts_with((string) $row['path'], 'w2b_') || 'block_course' === $row['path']) {
                $byPath[$row['path']] = $row;
            }
        }

        return $byPath;
    }

    private function checkboxes(string $path): string
    {
        ob_start();
        DashboardManager::display_dashboard_plugin_checkboxes($path);

        return (string) ob_get_clean();
    }

    public function testABlockWhoseDirectoryIsGoneIsDisabledAndReturned(): void
    {
        $gone = $this->block('w2b_gone', 1, 'Gone title', 'Gone description');

        $disabled = $this->disabledByPath();

        $this->assertSame(0, $this->active($gone));
        $this->assertArrayHasKey('w2b_gone', $disabled);
        $this->assertSame('Gone title', $disabled['w2b_gone']['title']);
        $this->assertSame('Gone description', $disabled['w2b_gone']['description']);
        $this->assertSame('Gone title', $disabled['w2b_gone']['name']);
        $this->assertSame($gone, (int) $disabled['w2b_gone']['id']);
        $this->assertSame('Ctlw2b_gone', $disabled['w2b_gone']['controller']);
    }

    public function testABlockWhoseDirectoryExistsIsEnabledAndNotReturned(): void
    {
        // block_course is a real directory of plugin/Dashboard.
        $present = $this->block('block_course', 0);

        $disabled = $this->disabledByPath();

        $this->assertSame(1, $this->active($present));
        $this->assertArrayNotHasKey('block_course', $disabled);
    }

    public function testEveryRowOfTheSamePathFollowsTheDirectory(): void
    {
        $first = $this->block('w2b_dup', 1);
        $second = $this->block('w2b_dup', 1);
        $present = $this->block('block_course', 0);
        $presentTwin = $this->block('block_course', 0);

        DashboardManager::get_block_data_without_plugin();

        $this->assertSame(0, $this->active($first));
        $this->assertSame(0, $this->active($second));
        $this->assertSame(1, $this->active($present));
        $this->assertSame(1, $this->active($presentTwin));
    }

    public function testTheReturnedRowsAreTheDisabledOnesOnly(): void
    {
        $this->block('w2b_gone_a', 1);
        $this->block('w2b_gone_b', 0);
        $this->block('block_course', 1);

        $disabled = $this->disabledByPath();

        $this->assertSame(['w2b_gone_a', 'w2b_gone_b'], array_keys($disabled));
    }

    public function testTheRowsComeInIdOrderWithTheRawRowShape(): void
    {
        $a = $this->block('w2b_order_a', 0);
        $b = $this->block('w2b_order_b', 0);

        $rows = array_values(array_filter(
            DashboardManager::get_block_data_without_plugin(),
            static fn (array $row): bool => str_starts_with((string) $row['path'], 'w2b_order_')
        ));

        $this->assertSame([$a, $b], array_map(static fn (array $row): int => (int) $row['id'], $rows));
        foreach (['id', 'user_id', 'title', 'description', 'path', 'controller', 'active', 'name'] as $key) {
            $this->assertArrayHasKey($key, $rows[0]);
        }
        $this->assertSame(0, (int) $rows[0]['active']);
    }

    public function testThePathIsNotInterpolatedWhenDisabling(): void
    {
        $path = "w2b_q'uote";
        $id = $this->block($path, 1);
        $other = $this->block('block_course', 1);

        $disabled = $this->disabledByPath();

        $this->assertSame(0, $this->active($id));
        $this->assertSame(1, $this->active($other));
        $this->assertArrayHasKey($path, $disabled);
    }

    public function testTheCheckboxIsCheckedOnlyForAnActiveBlockOfThatPath(): void
    {
        $this->block('w2b_on', 1);
        $this->block('w2b_off', 0);

        $this->assertStringContainsString('checked', $this->checkboxes('w2b_on'));
        $this->assertStringNotContainsString('checked', $this->checkboxes('w2b_off'));
        $this->assertStringNotContainsString('checked', $this->checkboxes('w2b_unknown'));
        $this->assertStringContainsString('name="w2b_off" value="true"', $this->checkboxes('w2b_off'));
    }

    public function testTheCheckboxPathIsMatchedExactlyAndWithoutInjection(): void
    {
        $this->block('w2b_on', 1);

        $this->assertStringNotContainsString('checked', $this->checkboxes('w2b_o'));
        $this->assertStringNotContainsString('checked', $this->checkboxes('w2b%'));
        $this->assertStringNotContainsString('checked', $this->checkboxes("x' OR '1'='1"));
        // The collation of the column ignores case.
        $this->assertStringContainsString('checked', $this->checkboxes('W2B_ON'));
    }
}
