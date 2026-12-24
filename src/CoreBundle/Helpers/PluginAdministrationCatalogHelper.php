<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use AppPlugin;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Plugin;
use Chamilo\CoreBundle\Repository\PluginRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * Plugin metadata, catalog rows and region options for the plugin administration.
 *
 * @psalm-type PluginMetadata = array{
 *     title: string,
 *     version: string,
 *     comment: string,
 *     source: string,
 *     commercial_model: string,
 *     is_commercial: bool,
 *     is_admin_plugin: bool,
 *     is_course_plugin: bool,
 * }
 * @psalm-type PluginRow = array{
 *     name: string,
 *     metadata: PluginMetadata,
 *     plugin: ?Plugin,
 *     source: string,
 *     commercial_model: string,
 *     is_stable: bool,
 *     has_no_regions: bool,
 *     has_readme: bool,
 * }
 */
final class PluginAdministrationCatalogHelper
{
    /**
     * Plugins verified on this version: the catalog hides the others unless asked to show them.
     */
    private const array STABLE_PLUGINS = [
        'Bbb',
        'BuyCourses',
        'CardGame',
        'CStudio',
        'H5pImport',
        'ImsLti',
        'LtiProvider',
        'Onlyoffice',
        'PauseTraining',
        'Pens',
        'Positioning',
        'Test2Pdf',
        'Tour',
        'XApi',
        'ExerciseFocused',
        'ExerciseMonitoring',
        'Zoom',
        'MaintenanceMode',
        'Redirection',
        'TopLinks',
        'ExternalNotificationConnect',
        'CourseHomeNotify',
        'CourseLegal',
        'Static',
        'ShowUserInfo',
        'StudentFollowUp',
        'LearningCalendar',
        'SurveyExportCsv',
        'SurveyExportTxt',
        'UserRemoteService',
        'MigrationMoodle',
        'EmbedRegistry',
        'SearchCourse',
        'Rss',
        'Dictionary',
        'GoogleMaps',
        'BeforeLogin',
        'CourseBlock',
        'CustomFooter',
        'CustomCertificate',
        'NoSearchIndex',
        'NotebookTeacher',
        'Justification',
        'QuestionOptionsEvaluation',
        'ExerciseSignature',
        'GradingElectronic',
        'CheckExtraFieldAuthorCompany',
        'CleanDeletedFiles',
        'Dashboard',
        'ExtraMenuFromWebservice',
        'Mobidico',
        'ShowRegions',
        'HelloWorld',
        'ExtAuthChamiloLogoutButtonBehaviour',
        'Resubscription',
        'Slack',
    ];

    private const array PLUGINS_WITHOUT_REGIONS = ['Onlyoffice'];

    private const array README_FILES = ['README.md', 'Readme.md', 'readme.md', 'README.MD'];

    private const array REGION_LABELS = [
        'menu_administrator' => 'Admin menu',
        'course_tool_plugin' => 'Course tool',
        'content_top' => 'Above page content',
        'content_bottom' => 'Below page content',
        'login_top' => 'Above login form',
        'login_bottom' => 'Below login form',
        'main_top' => 'Top of main layout',
        'main_bottom' => 'Bottom of main layout',
        'pre_footer' => 'Before footer',
        'footer_left' => 'Footer left',
        'footer_center' => 'Footer center',
        'footer_right' => 'Footer right',
    ];

    private const array REGION_DESCRIPTIONS = [
        'menu_administrator' => 'Recommended for admin-only plugins shown in the administration area.',
        'course_tool_plugin' => 'Recommended for plugins that must appear as course tools.',
        'content_top' => 'Displayed above the main page content.',
        'content_bottom' => 'Displayed below the main page content.',
        'login_top' => 'Displayed above the public login form.',
        'login_bottom' => 'Displayed below the public login form.',
        'main_top' => 'Displayed near the top of the main layout shell.',
        'main_bottom' => 'Displayed near the bottom of the main layout shell.',
        'pre_footer' => 'Displayed before the footer area.',
        'footer_left' => 'Displayed in the left footer column.',
        'footer_center' => 'Displayed in the center footer column.',
        'footer_right' => 'Displayed in the right footer column.',
    ];

    /**
     * Plugins whose commercial model does not depend on what their plugin.php declares.
     */
    private const array FORCED_COMMERCIAL_MODELS = [
        'bbb' => 'freemium',
        'bigbluebutton' => 'freemium',
        'buycourse' => 'free',
        'buycourses' => 'free',
        'sellcourse' => 'free',
        'sellcourses' => 'free',
    ];

    /**
     * @var array<string, PluginMetadata>
     */
    private array $metadata = [];

    public function __construct(
        private readonly PluginRepository $plugins,
        #[Autowire('%kernel.project_dir%/public/plugin')]
        private readonly string $pluginDirectory,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * @param list<string> $pluginNames
     *
     * @return list<PluginRow>
     */
    public function getRows(array $pluginNames): array
    {
        $rows = [];

        foreach ($pluginNames as $name) {
            if (!file_exists($this->getPluginPath($name).'plugin.php')) {
                continue;
            }

            $metadata = $this->getMetadata($name);
            $plugin = $this->plugins->findOneBy(['title' => $name]);

            $rows[] = [
                'name' => $name,
                'metadata' => $metadata,
                'plugin' => $plugin,
                'source' => $this->getSource($name, $plugin),
                'commercial_model' => $this->getCommercialModel($name, $metadata),
                'is_stable' => \in_array($name, self::STABLE_PLUGINS, true),
                'has_no_regions' => $this->hasNoRegions($name),
                'has_readme' => $this->hasReadme($name),
            ];
        }

        return $rows;
    }

    /**
     * Reads plugin.php without letting its output or its errors break the page.
     *
     * @return PluginMetadata
     */
    public function getMetadata(string $pluginName): array
    {
        if (isset($this->metadata[$pluginName])) {
            return $this->metadata[$pluginName];
        }

        $info = $this->readPluginInfo($this->getPluginPath($pluginName).'plugin.php', $pluginName);

        return $this->metadata[$pluginName] = [
            'title' => (string) ($info['title'] ?? $info['name'] ?? $pluginName),
            'version' => (string) ($info['version'] ?? '0.0.0'),
            'comment' => (string) ($info['comment'] ?? ''),
            'source' => (string) ($info['source'] ?? ''),
            'commercial_model' => (string) (
                $info['commercial_model']
                ?? $info['business_model']
                ?? $info['pricing']
                ?? $info['license_model']
                ?? ''
            ),
            'is_commercial' => !empty($info['commercial']),
            'is_admin_plugin' => !empty($info['is_admin_plugin']),
            'is_course_plugin' => !empty($info['is_course_plugin']),
        ];
    }

    public function hasNoRegions(string $pluginName): bool
    {
        return \in_array($pluginName, self::PLUGINS_WITHOUT_REGIONS, true);
    }

    /**
     * The regions a plugin can be assigned to, according to its type.
     *
     * @param PluginMetadata $metadata
     *
     * @return array<string, string>
     */
    public function getAvailableRegionOptions(array $metadata, string $pluginName): array
    {
        $regions = match (true) {
            'BeforeLogin' === $pluginName => ['login_top', 'login_bottom'],
            'CourseBlock' === $pluginName => ['pre_footer', 'footer_left', 'footer_center', 'footer_right'],
            'CustomFooter' === $pluginName => ['pre_footer'],
            $metadata['is_admin_plugin'] => ['menu_administrator'],
            $metadata['is_course_plugin'] => ['course_tool_plugin'],
            default => ['menu_administrator', 'content_top', 'content_bottom', 'main_top', 'main_bottom', 'pre_footer'],
        };

        $options = [];
        foreach ($regions as $region) {
            $options[$region] = self::REGION_LABELS[$region].' ('.$region.')';
        }

        return $options;
    }

    public function getRegionLabel(string $region): string
    {
        return self::REGION_LABELS[$region] ?? $region;
    }

    public function getRegionDescription(string $region): string
    {
        return $this->translator->trans(self::REGION_DESCRIPTIONS[$region] ?? 'Displayed in the selected plugin region.');
    }

    /**
     * @return iterable<\Plugin>
     */
    public function activeCoursePlugins(AccessUrl $url): iterable
    {
        foreach ($this->plugins->getInstalledPlugins() as $entity) {
            $name = $entity->getTitle();
            if (!$entity->getConfigurationsByAccessUrl($url)?->isActive()
                || !preg_match('/^[a-zA-Z0-9_-]+$/D', $name)
            ) {
                continue;
            }

            $info = [];
            foreach (array_unique([$name, strtolower($name), ucfirst(strtolower($name))]) as $directory) {
                $file = $this->pluginDirectory.'/'.$directory.'/plugin.php';
                if (is_file($file)) {
                    $info = $this->readPluginInfo($file, $name);

                    break;
                }
            }
            $class = $info['plugin_class'] ?? null;
            if (!\is_string($class) || !is_subclass_of($class, \Plugin::class) || !\is_callable([$class, 'create'])) {
                continue;
            }

            $plugin = $class::create();
            if ($plugin instanceof \Plugin && !empty($plugin->isCoursePlugin)
                && 0 === strcasecmp($name, $plugin->get_name())
            ) {
                yield $plugin;
            }
        }
    }

    private function getPluginPath(string $pluginName): string
    {
        return api_get_path(SYS_PLUGIN_PATH).$pluginName.'/';
    }

    private function hasReadme(string $pluginName): bool
    {
        foreach (self::README_FILES as $file) {
            $path = $this->getPluginPath($pluginName).$file;
            if (is_file($path) && is_readable($path)) {
                return true;
            }
        }

        return false;
    }

    private function getSource(string $pluginName, ?Plugin $plugin): string
    {
        $source = trim((string) $plugin?->getSource());

        if ('' === $source) {
            return AppPlugin::isOfficial($pluginName) ? Plugin::SOURCE_OFFICIAL : Plugin::SOURCE_THIRD_PARTY;
        }

        return Plugin::SOURCE_OFFICIAL === strtolower($source) ? Plugin::SOURCE_OFFICIAL : Plugin::SOURCE_THIRD_PARTY;
    }

    /**
     * Values recognized in plugin.php: free, freemium, commercial_service and commercial.
     *
     * @param PluginMetadata $metadata
     */
    private function getCommercialModel(string $pluginName, array $metadata): string
    {
        $normalizedName = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $pluginName));

        if (isset(self::FORCED_COMMERCIAL_MODELS[$normalizedName])) {
            return self::FORCED_COMMERCIAL_MODELS[$normalizedName];
        }

        $value = str_replace(['-', ' '], '_', strtolower(trim($metadata['commercial_model'])));

        if ($metadata['is_commercial'] && '' === $value) {
            $value = 'commercial';
        }

        return match ($value) {
            'freemium' => 'freemium',
            'commercial_service', 'commercial_services', 'service', 'service_backed' => 'commercial_service',
            'commercial', 'paid', 'premium' => 'commercial',
            default => 'free',
        };
    }

    /**
     * plugin.php fills $plugin_info in the scope that requires it.
     */
    private function readPluginInfo(string $file, string $pluginName): array
    {
        $plugin_info = [];

        if (!is_file($file)) {
            return $plugin_info;
        }

        // Same bootstrap guard as AppPlugin::getPluginInfo().
        $fileToLoad = true;
        $bufferLevel = ob_get_level();
        ob_start();

        try {
            require $file;
        } catch (Throwable $e) {
            error_log('[plugins.admin] failed to read '.$pluginName.' metadata: '.$e->getMessage());

            return [];
        } finally {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
        }

        return \is_array($plugin_info) ? $plugin_info : [];
    }
}
