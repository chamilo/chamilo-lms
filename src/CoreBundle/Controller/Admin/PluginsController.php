<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use AppPlugin;
use Chamilo\CoreBundle\Entity\Plugin as PluginEntity;
use Chamilo\CoreBundle\Helpers\PluginAdministrationAccess;
use Chamilo\CoreBundle\Repository\PluginRepository;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class PluginsController extends AbstractController
{
    public function __construct(
        private readonly PluginRepository $plugins,
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('/plugins/', name: 'chamilo_core_plugins_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->redirect('/admin/manage-plugins');
    }

    #[Route('/plugins/add', name: 'chamilo_core_plugins_add', methods: ['GET'])]
    public function pluginsAdd(): Response
    {
        return $this->redirect('/admin/manage-plugins?plugin_tab=all&show_all_plugins=1');
    }

    /**
     * @psalm-suppress UndefinedFunction settings.lib.php is required at run time
     */
    #[Route('/admin/plugin-administration-data', name: 'admin_plugin_administration_list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        $url = PluginAdministrationAccess::requireCurrentPortal($request);
        $this->loadLegacyMetadataHelpers();
        $items = [];
        $allPlugins = (new AppPlugin())->read_plugins_from_path();

        foreach (plugin_get_admin_rows($allPlugins) as $row) {
            $name = $row['name'];
            $plugin = $row['plugin'];
            $metadata = $row['metadata'];
            $configuration = $plugin?->getConfigurationsByAccessUrl($url);
            $installed = $plugin?->isInstalled() ?? false;
            $regions = $this->regions($configuration?->getConfiguration() ?? []);
            $options = [];

            if (!$row['has_no_regions']) {
                foreach ($this->regionOptions($name, $metadata, $regions) as $value => $label) {
                    $value = (string) $value;
                    $options[] = [
                        'value' => $value,
                        'label' => $label,
                        'description' => plugin_get_region_description($value),
                    ];
                }
            }

            // Never expose settings, credentials or plugin objects in the catalog.
            $items[] = [
                'name' => $name,
                'title' => $metadata['title'],
                'version' => $metadata['version'],
                'comment' => $metadata['comment'],
                'source' => $row['source'],
                'commercialModel' => $row['commercial_model'],
                'stable' => $row['is_stable'],
                'installed' => $installed,
                'enabled' => $configuration?->isActive() ?? false,
                'hasNoRegions' => $row['has_no_regions'],
                'adminPlugin' => $metadata['is_admin_plugin'],
                'coursePlugin' => $metadata['is_course_plugin'],
                'regions' => $regions,
                'regionOptions' => $options,
                'configureUrl' => $installed ? '/main/admin/configure_plugin.php?'.http_build_query(['plugin' => $name]) : null,
                'openUrl' => $installed ? $this->openUrl($name) : null,
                'hasReadme' => $row['has_readme'],
            ];
        }

        return $this->reply([
            'items' => $items,
            'canManageLifecycle' => PluginAdministrationAccess::canManageLifecycle(),
        ]);
    }

    /**
     * @psalm-suppress UndefinedFunction settings.lib.php is required at run time
     */
    #[Route('/admin/plugin-administration-data/regions', name: 'admin_plugin_administration_regions', methods: ['POST'], priority: 10)]
    public function saveRegions(Request $request): JsonResponse
    {
        $url = PluginAdministrationAccess::requireCurrentPortal($request);
        $this->loadLegacyMetadataHelpers();

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }

        $changes = $data['changes'] ?? null;
        if (!\is_array($changes) || !array_is_list($changes) || [] === $changes) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }

        $updates = [];
        foreach ($changes as $change) {
            $name = \is_array($change) ? ($change['name'] ?? null) : null;
            $regions = \is_array($change) ? ($change['regions'] ?? null) : null;
            $originalRegions = \is_array($change) ? ($change['originalRegions'] ?? null) : null;

            if (!\is_string($name) || isset($updates[$name]) || !AppPlugin::isValidPluginName($name)
                || !is_file(api_get_path(SYS_PLUGIN_PATH).$name.'/plugin.php') || plugin_has_no_regions($name)
                || !$this->isRegionList($regions) || !$this->isRegionList($originalRegions)
            ) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }

            $plugin = $this->plugins->getInstalledByName($name);
            if (!$plugin instanceof PluginEntity) {
                return $this->reply(['error' => 'Not available'], 404);
            }

            $configuration = $plugin->getConfigurationsByAccessUrl($url)?->getConfiguration() ?? [];
            $existing = $this->regions($configuration);
            sort($originalRegions);

            if ($existing !== $originalRegions) {
                return $this->reply(['error' => 'The configuration has changed. Please reload the page.'], 409);
            }

            $allowed = array_keys($this->regionOptions($name, plugin_get_admin_metadata($name), $existing));
            if (array_diff($regions, $allowed)) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }

            // Validate the complete request before changing any managed entity.
            $configuration['regions'] = array_values(array_unique($regions));
            sort($configuration['regions']);
            $updates[$name] = [$plugin, $configuration];
        }

        foreach ($updates as [$plugin, $configuration]) {
            $plugin->getOrCreatePluginConfiguration($url)->setConfiguration($configuration);
        }

        $this->em->flush();
        Event::addEvent(LOG_CONFIGURATION_SETTINGS_CHANGE, LOG_CONFIGURATION_SETTINGS_CATEGORY, 'Regions', api_get_utc_datetime(), api_get_user_id());

        return $this->reply(['saved' => true]);
    }

    private function loadLegacyMetadataHelpers(): void
    {
        require_once (string) $this->getParameter('kernel.project_dir').'/public/main/admin/settings.lib.php';
    }

    /**
     * @return list<string>
     */
    private function regions(array $configuration): array
    {
        $regions = $configuration['regions'] ?? [];
        if (!\is_array($regions)) {
            return [];
        }

        $regions = array_values(array_unique(array_filter($regions, static fn ($region): bool => \is_string($region) && '' !== $region && '-1' !== $region)));
        sort($regions);

        return $regions;
    }

    /**
     * @psalm-assert-if-true list<string> $regions
     */
    private function isRegionList(mixed $regions): bool
    {
        if (!\is_array($regions) || !array_is_list($regions)) {
            return false;
        }

        foreach ($regions as $region) {
            if (!\is_string($region) || '' === $region || '-1' === $region) {
                return false;
            }
        }

        return \count($regions) === \count(array_unique($regions));
    }

    /**
     * Keep existing assignments selectable even when plugin metadata changes.
     * New assignments must come from the plugin-specific legacy allowlist.
     *
     * @param list<string> $existing
     *
     * @return array<string, string>
     *
     * @psalm-suppress UndefinedFunction settings.lib.php is required at run time
     */
    private function regionOptions(string $name, array $metadata, array $existing): array
    {
        $options = plugin_get_available_region_options($metadata, $name);
        foreach ($existing as $region) {
            $options[$region] ??= plugin_get_region_label($region).' ('.$region.')';
        }

        return $options;
    }

    private function openUrl(string $name): ?string
    {
        foreach (['admin.php', 'configure.php'] as $file) {
            if (is_file(api_get_path(SYS_PLUGIN_PATH).$name.'/'.$file)) {
                return '/plugin/'.rawurlencode($name).'/'.$file;
            }
        }

        return null;
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
