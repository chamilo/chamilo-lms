<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use AppPlugin;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Repository\PluginRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use LogicException;
use Plugin;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/plugin-regions')]
class PluginRegionController extends AbstractController
{
    public function __construct(
        private readonly PluginRepository $pluginRepo,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly CidReqHelper $cidReqHelper,
    ) {}

    /**
     * The blocks of several regions in one request: a page shows several regions at once, and each request of the same
     * browser waits for the previous one (session lock), so one request per region delayed the whole page.
     */
    #[Route('', name: 'chamilo_core_plugin_regions', methods: ['GET'])]
    public function regions(Request $request): JsonResponse
    {
        $requested = $request->query->all('regions');
        $regions = [];
        foreach ($requested as $region) {
            if (!\is_string($region) || !\in_array($region, AppPlugin::$plugin_regions, true)) {
                throw $this->createNotFoundException('Invalid region.');
            }
            $regions[$region] = $region;
        }

        if ([] === $regions) {
            throw $this->createNotFoundException('No region requested.');
        }

        return new JsonResponse(['regions' => $this->renderBlocks(array_values($regions), $request)]);
    }

    #[Route('/{region}', name: 'chamilo_core_plugin_region', methods: ['GET'])]
    public function __invoke(string $region, Request $request): JsonResponse
    {
        if (!\in_array($region, AppPlugin::$plugin_regions, true)) {
            throw $this->createNotFoundException('Invalid region: '.$region);
        }

        return new JsonResponse(['blocks' => $this->renderBlocks([$region], $request)[$region]]);
    }

    /**
     * @param string[] $regions regions already checked against AppPlugin::$plugin_regions
     *
     * @return array<string, list<array{pluginName: string, region: string, html: string}>>
     */
    private function renderBlocks(array $regions, Request $request): array
    {
        $accessUrl = $this->accessUrlHelper->getCurrent();

        if (!$accessUrl) {
            throw new LogicException('Access URL not found');
        }

        $installedPlugins = $this->pluginRepo->getInstalledPlugins();
        $appPlugin = new AppPlugin();
        $context = self::sanitizeContext($request);
        $courseId = $this->cidReqHelper->getCourseId();
        // Course-scoped plugin output is only rendered when the caller can view the
        // current course (defense-in-depth on top of CidReqListener's VIEW enforcement).
        $course = $this->cidReqHelper->getCourseEntity();
        $canViewCourse = $course instanceof Course && $this->isGranted(CourseVoter::VIEW, $course);
        $blocks = array_fill_keys($regions, []);

        foreach ($installedPlugins as $plugin) {
            $configByAccessUrl = $plugin->getConfigurationsByAccessUrl($accessUrl);

            if (!$configByAccessUrl?->isActive()) {
                continue;
            }

            $pluginRegions = $configByAccessUrl->getConfiguration()['regions'] ?? [];
            $title = $plugin->getTitle();
            $pluginInfo = $appPlugin->getPluginInfo($title);
            $rendersCourseRegions = ($pluginInfo['is_course_plugin'] ?? false)
                && $courseId
                && $canViewCourse
                && isset($pluginInfo['obj']) && $pluginInfo['obj'] instanceof Plugin;

            foreach ($regions as $region) {
                $html = '';

                if (\in_array($region, $pluginRegions)) {
                    $html .= $appPlugin->loadRegion($title, $region, $context);
                }

                if ($rendersCourseRegions) {
                    $html .= $pluginInfo['obj']->renderRegion($region);
                }

                if ('' === trim($html)) {
                    continue;
                }

                $blocks[$region][] = [
                    'pluginName' => $title,
                    'region' => $region,
                    'html' => $html,
                ];
            }
        }

        return $blocks;
    }

    private static function sanitizeContext(Request $request): array
    {
        $context = [];

        foreach ($request->query->all() as $key => $value) {
            if (!\is_scalar($value)) {
                continue;
            }

            $key = (string) preg_replace('/[^a-zA-Z0-9_]/', '', (string) $key);
            $context[$key] = htmlspecialchars((string) $value);
        }

        return $context;
    }
}
