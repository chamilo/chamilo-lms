<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * A controller that redirects to a route name that does not exist fails with a 500, and only in the case in which
 * it redirects: /account/chat redirected to "homepage" (the route is "home") whenever the global chat was off, and
 * nothing noticed until a crawl opened it on a platform where it is off.
 */
final class RedirectTargetsExistTest extends KernelTestCase
{
    public function testEveryRouteNameACoreControllerRedirectsToExists(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = $router->getRouteCollection();

        $root = \dirname(__DIR__, 3).'/src';
        $missing = [];
        $checked = 0;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ('php' !== $file->getExtension() || !str_contains($file->getPathname(), '/Controller/')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            // A controller whose #[Route] attributes are removed (LtiBundle's AdminController, until the plugin is
            // finished) is never reached: what it redirects to does not matter
            if (!str_contains($source, '#[Route(')) {
                continue;
            }
            // Only a literal name can be checked: a name built at run time has no "'" right after the parenthesis
            if (preg_match_all("/redirectToRoute\\(\\s*'([^'\$]+)'/", $source, $found) < 1) {
                continue;
            }
            foreach ($found[1] as $name) {
                ++$checked;
                if (null === $routes->get($name)) {
                    $missing[] = substr($file->getPathname(), \strlen($root) + 1).' -> '.$name;
                }
            }
        }

        $this->assertGreaterThan(20, $checked, 'The scan found almost no redirect: it is looking at the wrong place');
        $this->assertSame([], $missing, 'These redirect to a route name that does not exist');
    }
}
