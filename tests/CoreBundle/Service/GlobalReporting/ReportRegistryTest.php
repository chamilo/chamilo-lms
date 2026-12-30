<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Service\GlobalReporting\ReportDefinitions;
use PHPUnit\Framework\TestCase;

/**
 * Safeguard the report inventory without booting legacy global.inc.php.
 *
 * Standalone Vue reports must have canonical registry URLs, and IDs must
 * remain unique so links and permission metadata cannot become ambiguous.
 */
final class ReportRegistryTest extends TestCase
{
    public function testRegistryIdentifiersAreUnique(): void
    {
        $ids = array_column($this->reports(), 'id');

        self::assertNotEmpty($ids);
        self::assertSame($ids, array_values(array_unique($ids)), 'Every registered report must have a distinct, stable ID.');
    }

    public function testEachStandaloneVueReportingRouteIsRegistered(): void
    {
        $registeredPaths = [];
        foreach ($this->reports() as $report) {
            foreach (['url', 'entry_url'] as $key) {
                if (isset($report[$key])) {
                    $registeredPaths[] = rtrim(explode('?', $report[$key], 2)[0], '/');
                }
            }
        }

        foreach ([
            'globalReporting.js' => '/reporting',
            'courseReporting.js' => '/resources/course-reporting',
        ] as $routerFile => $basePath) {
            $router = $this->readFile('assets/vue/router/'.$routerFile);
            preg_match_all('/^[ ]{6}path:\s*"([^"]*)"/m', $router, $paths);

            self::assertNotEmpty($paths[1], 'Cannot extract reporting routes from '.$routerFile);

            foreach ($paths[1] as $relativePath) {
                // Career diagrams require a career_id query parameter supplied by My progress.
                if (str_contains($relativePath, ':') || ('/reporting' === $basePath && \in_array($relativePath, ['career-diagram', 'career-diagram/compact'], true))) {
                    continue;
                }

                $path = rtrim($basePath.'/'.ltrim($relativePath, '/'), '/');
                self::assertContains(
                    $path,
                    $registeredPaths,
                    'The standalone Vue report '.$path.' is missing from ReportRegistry.',
                );
            }
        }
    }

    public function testReportPermissionsAndContextRequirements(): void
    {
        $translate = static fn (string $key): string => $key;
        $roles = ReportDefinitions::getRoles($translate);
        $categories = ReportDefinitions::getCategories($translate);
        $permissions = ReportDefinitions::getPermissionCategories($translate);
        foreach (ReportDefinitions::getReports($translate) as $report) {
            self::assertArrayHasKey($report['category'], $categories);
            self::assertArrayHasKey($report['permission'], $permissions);
            self::assertSame([], array_diff($report['roles'], array_keys($roles)));
            $requirements = $report['context_requirements'] ?? [];
            if ($requirements) {
                self::assertTrue($report['requires_course_context']);
                self::assertSame([], array_diff($requirements, ['exercise', 'attempt', 'user', 'learning_path']));
            }
            if (\in_array('attempt', $requirements, true)) {
                self::assertContains('exercise', $requirements);
            }
        }
    }

    private function reports(): array
    {
        return ReportDefinitions::getReports(static fn (string $key): string => $key);
    }

    private function readFile(string $path): string
    {
        $filename = \dirname(__DIR__, 4).'/'.$path;
        $contents = file_get_contents($filename);

        self::assertNotFalse($contents, 'Cannot read '.$filename);

        return $contents;
    }
}
