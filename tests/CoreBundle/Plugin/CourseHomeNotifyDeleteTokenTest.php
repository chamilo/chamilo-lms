<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use Chamilo\CoreBundle\Framework\Container;
use CourseHomeNotifyPlugin;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

use const E_ALL;
use const E_WARNING;

/**
 * The course notification is deleted by a link: only the link the teacher's own page printed may do it, once.
 */
final class CourseHomeNotifyDeleteTokenTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/plugin/CourseHomeNotify/configure.php');
        $request->setSession($session);
        Container::setRequest($request);
        self::getContainer()->get('request_stack')->push($request);

        require_once api_get_path(SYS_PLUGIN_PATH).'CourseHomeNotify/CourseHomeNotifyPlugin.php';
    }

    protected function tearDown(): void
    {
        $_GET = [];

        parent::tearDown();
    }

    public function testDeletingNeedsTheTokenOfTheDeleteLink(): void
    {
        // Loading the plugin strings raises a warning on 3.0, unrelated to the token.
        $level = error_reporting(E_ALL & ~E_WARNING);
        $plugin = CourseHomeNotifyPlugin::create();

        parse_str($plugin->getDeleteQueryString(), $query);
        $_GET = ['action' => 'delete'];
        $this->assertFalse($plugin->isDeleteRequestValid(), 'no token');

        parse_str($plugin->getDeleteQueryString(), $query);
        $_GET = array_map(static fn (string $value): string => 'delete' === $value ? $value : 'forged', $query);
        $this->assertFalse($plugin->isDeleteRequestValid(), 'wrong token');

        parse_str($plugin->getDeleteQueryString(), $query);
        $_GET = $query;
        $this->assertTrue($plugin->isDeleteRequestValid());
        $this->assertFalse($plugin->isDeleteRequestValid(), 'the token only works once');
        error_reporting($level);
    }
}
