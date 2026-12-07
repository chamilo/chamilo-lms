<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelPlugin;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Settings\CourseSettingPolicyManager;

/**
 * BigBlueButton plugin configuration class.
 * Handles plugin options and course settings.
 */
class BbbPlugin extends Plugin
{
    const ROOM_OPEN = 0;
    const ROOM_CLOSE = 1;
    const ROOM_CHECK = 2;

    public $isCoursePlugin = true;

    // Default course settings when creating a new course
    public $course_settings = [
        ['name' => 'big_blue_button_record_and_store', 'type' => 'checkbox'],
        ['name' => 'bbb_enable_conference_in_groups', 'type' => 'checkbox'],
        ['name' => 'bbb_force_record_generation', 'type' => 'checkbox'],
        ['name' => 'big_blue_button_students_start_conference_in_groups', 'type' => 'checkbox'],
    ];

    /**
     * BBBPlugin constructor.
     * Defines all available plugin settings.
     */
    protected function __construct()
    {
        parent::__construct(
            '2.9',
            'Julio Montoya, Yannick Warnier, Angel Fernando Quiroz Campos, Jose Angel Ruiz',
            [
                // Core BBB connection
                'host'  => 'text',
                'salt'  => 'text',

                // Global features
                'enable_global_conference'          => 'boolean',
                'enable_global_conference_per_user' => 'boolean',
                'enable_conference_in_course_groups'=> 'boolean',
                'enable_global_conference_link'     => 'boolean',
                'disable_download_conference_link'  => 'boolean',
                'hide_conference_link'              => 'boolean',
                'disable_course_settings'           => 'boolean',
                'max_users_limit'                   => 'text',
                'meeting_duration'                  => 'text',

                // Roles allowed to see/link global conference
                'global_conference_allow_roles' => [
                    'type'    => 'select',
                    'options' => [
                        PLATFORM_ADMIN => get_lang('Administrator'),
                        COURSEMANAGER  => get_lang('Teacher'),
                        STUDENT        => get_lang('Learner'),
                        STUDENT_BOSS   => get_lang('Superior (n+1)'),
                    ],
                    'attributes' => ['multiple' => 'multiple'],
                ],

                // Recordings
                'allow_regenerate_recording'           => 'boolean',
                'big_blue_button_record_and_store'     => 'checkbox',
                'bbb_enable_conference_in_groups'      => 'checkbox',
                'bbb_force_record_generation'          => 'checkbox',
                'big_blue_button_students_start_conference_in_groups' => 'boolean',
                'delete_recordings_on_course_delete'   => 'boolean',

                // Webhooks (for live metrics → dashboard)
                'webhooks_enabled' => 'boolean',
                'webhooks_scope'   => [
                    'type'    => 'select',
                    'options' => [
                        'per_meeting' => 'Per meeting',
                        'global'      => 'Global',
                    ],
                ],
                'webhooks_hash_algo' => [
                    'type'    => 'select',
                    'options' => [
                        'sha256' => 'SHA-256',
                        'sha1'   => 'SHA-1',
                    ],
                ],
                // Comma-separated BBB event names to subscribe (optional)
                'webhooks_event_filter' => 'text',
            ]
        );

        $this->isAdminPlugin = true;
    }

    /**
     * Returns a singleton instance of the plugin.
     */
    public static function create(): self
    {
        static $result = null;
        return $result ??= new self();
    }

    public function getSettingsForm()
    {
        $form = parent::getSettingsForm();
        $form->protect();

        return $form;
    }

    /**
     * Validates if a course setting is enabled depending on global plugin configuration.
     */
    public function validateCourseSetting($variable): bool
    {
        if ($this->get('disable_course_settings') === 'true') {
            return false;
        }

        switch ($variable) {
            case 'bbb_enable_conference_in_groups':
                return $this->get('enable_conference_in_course_groups') === 'true';
            case 'bbb_force_record_generation':
                return $this->get('allow_regenerate_recording') === 'true';
            default:
                return true;
        }
    }

    /**
     * Returns course-level plugin settings if not disabled globally.
     */
    public function getCourseSettings(): array
    {
        if ($this->get('disable_course_settings') === 'true') {
            return [];
        }

        return parent::getCourseSettings();
    }

    /**
     * Map the course defaults to the settings that control them in the current portal.
     * In locked mode, keep the historical platform switches for groups and regeneration.
     */
    public function getCourseDefaultFields(): array
    {
        $locked = 'true' === $this->get('disable_course_settings');

        return [
            'big_blue_button_record_and_store' => 'big_blue_button_record_and_store',
            'bbb_enable_conference_in_groups' => $locked ? 'enable_conference_in_course_groups' : 'bbb_enable_conference_in_groups',
            'bbb_force_record_generation' => $locked ? 'allow_regenerate_recording' : 'bbb_force_record_generation',
            'big_blue_button_students_start_conference_in_groups' => 'big_blue_button_students_start_conference_in_groups',
        ];
    }

    public static function isCourseFlagEnabled(mixed $value): bool
    {
        return in_array($value, ['true', '1', 1, true], true);
    }

    /**
     * Unlike the generic legacy installer, an explicitly false BBB default must stay off.
     */
    protected function getInitialCourseSettingValue(array $setting): mixed
    {
        $field = $this->getCourseDefaultFields()[$setting['name']] ?? null;
        if (null === $field) {
            return parent::getInitialCourseSettingValue($setting);
        }

        return self::isCourseFlagEnabled($this->get($field)) ? '1' : '0';
    }

    /**
     * A locked portal uses its own settings at runtime, including on shared courses.
     * On upgrades, an absent student permission keeps the existing course behavior.
     */
    public function isCourseOptionEnabled(string $variable, array $courseInfo = []): bool
    {
        $field = $this->getCourseDefaultFields()[$variable] ?? null;
        if (null === $field) {
            return false;
        }

        $globalValue = $this->get($field);
        if ('true' === $this->get('disable_course_settings') && null !== $globalValue) {
            $value = self::isCourseFlagEnabled($globalValue) ? '1' : '0';
            $policies = Container::$container->get(CourseSettingPolicyManager::class);

            return self::isCourseFlagEnabled($policies->effectiveValue($variable, $value, -1, 'plugin'));
        }

        return self::isCourseFlagEnabled(api_get_course_plugin_setting('bbb', $variable, $courseInfo));
    }

    /**
     * Only declared defaults may be written, and deployment overrides remain read-only.
     * Saving the defaults does not rewrite course settings unless explicitly requested.
     */
    public function saveCourseDefaults(array $submitted, bool $apply): int
    {
        $url = Container::getAccessUrlUtil()->getCurrent();
        $plugin = Container::getPluginRepository()->getInstalledByName($this->get_name());
        $relation = $url && $plugin ? $plugin->getConfigurationsByAccessUrl($url) : null;
        if (!$relation || !$relation->isActive()) {
            throw new InvalidArgumentException('BigBlueButton is not enabled for this portal.');
        }

        $fields = $this->getCourseDefaultFields();
        $overrides = Container::getPluginHelper()->getPluginOverrides($this->get_name());
        $editable = array_diff_key(array_flip($fields), $overrides);
        $configuration = $relation->getConfiguration() ?? [];
        if (array_diff_key($submitted, $editable) || array_diff_key($editable, $submitted)) {
            throw new InvalidArgumentException('Invalid BigBlueButton course defaults.');
        }
        foreach ($submitted as $field => $value) {
            if (!in_array($value, ['true', 'false'], true)) {
                throw new InvalidArgumentException('Invalid BigBlueButton course defaults.');
            }
            $configuration[$field] = $value;
        }

        $effective = array_merge($configuration, $overrides);
        $values = [];
        foreach ($fields as $variable => $field) {
            $values[$variable] = self::isCourseFlagEnabled($effective[$field] ?? null) ? '1' : '0';
        }

        $em = Container::getEntityManager();
        $updated = $em->wrapInTransaction(function () use ($relation, $configuration, $apply, $values, $url): int {
            $relation->setConfiguration($configuration);

            return $apply ? $this->applyCourseDefaults($values, (int) $url->getId()) : 0;
        });
        $this->get_settings(true);

        return $updated;
    }

    /**
     * Retain the existing automatic propagation when administrators lock course settings
     * in the general plugin configuration, but never rewrite another portal's courses.
     */
    public function performActionsAfterConfigure(): self
    {
        if ('true' === $this->get('disable_course_settings') && $this->isEnabled()) {
            $values = [];
            foreach ($this->getCourseDefaultFields() as $variable => $field) {
                $value = $this->get($field);
                if ('big_blue_button_students_start_conference_in_groups' === $variable && null === $value) {
                    continue;
                }
                $values[$variable] = self::isCourseFlagEnabled($value) ? '1' : '0';
            }
            $url = Container::getAccessUrlUtil()->getCurrent();
            if ($url) {
                Container::getEntityManager()->wrapInTransaction(fn () => $this->applyCourseDefaults($values, (int) $url->getId(), false));
            }
        }

        return $this;
    }

    /**
     * Course settings are shared across access URLs. Only exclusively linked courses
     * can be updated without changing the configuration of another portal.
     */
    private function applyCourseDefaults(array $values, int $urlId, bool $createMissing = true): int
    {
        $em = Container::getEntityManager();
        $other = $em->createQueryBuilder()
            ->select('1')
            ->from(AccessUrlRelCourse::class, 'other')
            ->where('IDENTITY(other.course) = c.id')
            ->andWhere('IDENTITY(other.url) <> :url')
        ;
        $courses = $em->createQueryBuilder()
            ->select('DISTINCT c.id AS id')
            ->from(Course::class, 'c')
            ->innerJoin('c.urls', 'rel')
            ->where('IDENTITY(rel.url) = :url')
            ->andWhere('NOT EXISTS ('.$other->getDQL().')')
            ->setParameter('url', $urlId)
            ->getQuery()
            ->getArrayResult()
        ;
        $repo = $em->getRepository(CCourseSetting::class);
        foreach (array_chunk($courses, 200) as $batch) {
            $ids = array_map(static fn (array $course): int => (int) $course['id'], $batch);
            $byCourse = [];
            foreach ($repo->findBy(['cId' => $ids, 'variable' => array_keys($values)]) as $setting) {
                $byCourse[$setting->getCId()][$setting->getVariable()][] = $setting;
            }
            foreach ($ids as $courseId) {
                foreach ($values as $variable => $value) {
                    $settings = $byCourse[$courseId][$variable] ?? [];
                    if (!$settings && $createMissing) {
                        $settings = [(new CCourseSetting())
                            ->setCId($courseId)
                            ->setVariable($variable)
                            ->setSubkey($this->get_name())
                            ->setCategory('plugins')
                            ->setType('checkbox')
                            ->setTitle('')];
                    }
                    foreach ($settings as $setting) {
                        $setting->setValue($value);
                        $em->persist($setting);
                    }
                }
            }
        }

        return count($courses);
    }

    /* -----------------------------------------------------------------
     * Recording helpers, driven by the course/session deleted subscribers
     * ----------------------------------------------------------------- */

    // Extracts the recordID from the BBB recording URL
    public function extractRecordId(string $url): ?string
    {
        if (preg_match('/[?&]recordID=([\w-]+)/', $url, $m)) {
            return $m[1];
        }
        if (preg_match('/recordingID[-=](\d+)/', $url, $m)) {
            return $m[1];
        }
        return null;
    }

    // Sends a deleteRecordings API request to BigBlueButton
    public function deleteRecording(string $recordId): void
    {
        $host = rtrim((string)$this->get('host'), '/');
        if ($host === '') {
            return;
        }
        if (!preg_match('#/bigbluebutton$#', $host)) {
            $host .= '/bigbluebutton';
        }

        $salt     = (string)$this->get('salt');
        $query    = 'recordID=' . rawurlencode($recordId);
        $checksum = sha1('deleteRecordings' . $query . $salt);
        $url      = $host . '/api/deleteRecordings?' . $query . '&checksum=' . $checksum;

        // Best-effort request (no exception bubbling here)
        @file_get_contents($url);
    }

    /* --------------------------------
     * Install / uninstall lifecycle
     * -------------------------------- */

    public function install(): void
    {
        $em = Database::getManager();

        $pluginRepo = Container::getPluginRepository();
        $plugin     = $pluginRepo->findOneByTitle($this->get_name());

        // An existing row comes from the repository, so it is already managed (EntityManager::merge() no longer exists).
        if (!$plugin) {
            $plugin = new \Chamilo\CoreBundle\Entity\Plugin();
            $plugin->setTitle($this->get_name());
        }

        $plugin->setInstalled(true);
        $plugin->setInstalledVersion($this->get_version());
        $plugin->setSource(\Chamilo\CoreBundle\Entity\Plugin::SOURCE_OFFICIAL);
        $em->persist($plugin);

        $accessUrlRepo         = Container::getAccessUrlRepository();
        $accessUrlRelPluginRepo= Container::getAccessUrlRelPluginRepository();

        foreach ($accessUrlRepo->findAll() as $accessUrl) {
            $rel = $accessUrlRelPluginRepo->findOneBy(['plugin' => $plugin, 'url' => $accessUrl]);
            if ($rel) {
                continue;
            }

            $rel = new AccessUrlRelPlugin();
            $rel->setPlugin($plugin);
            $rel->setUrl($accessUrl);
            $rel->setActive(true);

            // Build default configuration values
            $configuration = [];
            foreach ($this->fields as $name => $type) {
                if (is_array($type)) {
                    $configuration[$name] = ($type['type'] === 'boolean' || $type['type'] === 'checkbox') ? 'false' : '';
                } else {
                    $configuration[$name] = in_array($type, ['boolean','checkbox'], true) ? 'false' : '';
                }
            }

            // Explicit defaults for webhooks
            $configuration['webhooks_enabled']      = $configuration['webhooks_enabled']      ?? 'false';
            $configuration['webhooks_scope']        = $configuration['webhooks_scope']        ?? 'per_meeting';
            $configuration['webhooks_hash_algo']    = $configuration['webhooks_hash_algo']    ?? 'sha256';
            $configuration['webhooks_event_filter'] = $configuration['webhooks_event_filter'] ?? '';

            $rel->setConfiguration($configuration);
            $em->persist($rel);
        }

        $em->flush();
    }

    /**
     * Uninstalls the plugin:
     * - Unlinks from access URLs
     * - Marks plugin as not installed
     * (Keeps course-level data for safety)
     */
    public function uninstall(): void
    {
        $em        = Database::getManager();
        $plugin    = Container::getPluginRepository()->findOneByTitle($this->get_name());

        if (!$plugin) {
            return;
        }

        foreach (Container::getAccessUrlRelPluginRepository()->findBy(['plugin' => $plugin]) as $rel) {
            $em->remove($rel);
        }

        $plugin->setInstalled(false);
        $em->persist($plugin);
        $em->flush();
    }

    /* ----------------------------
     * UI helpers / permissions
     * ---------------------------- */

    /** Whether current user can see the global conference link. */
    public function canCurrentUserSeeGlobalConferenceLink(): bool
    {
        $allowed = $this->get('global_conference_allow_roles') ?? [];

        // Stored as array (multi-select) or empty → default to admin only
        if (empty($allowed)) {
            return api_is_platform_admin();
        }

        foreach ($allowed as $status) {
            switch ((int)$status) {
                case PLATFORM_ADMIN:
                    if (api_is_platform_admin()) { return true; }
                    break;
                case COURSEMANAGER:
                    if (api_is_teacher()) { return true; }
                    break;
                case STUDENT:
                    if (api_is_student()) { return true; }
                    break;
                case STUDENT_BOSS:
                    if (api_is_student_boss()) { return true; }
                    break;
            }
        }
        return false;
    }

    /** Setting to decide if the "share link" is shown below the join button. */
    public function showShareLink(): bool
    {
        if (api_get_course_int_id() > 0) {
            $hide = (string)$this->get('hide_conference_link');
            if ($hide === 'true') {
                return false;
            }
        }
        return true;
    }

    /* ----------------------------
     * Webhooks helpers & health
     * ---------------------------- */

    /** Toggle: are webhooks enabled for this access URL? */
    public function webhooksEnabled(): bool
    {
        return $this->get('webhooks_enabled') === 'true';
    }

    /** Scope: "per_meeting" (default) or "global". */
    public function webhooksScope(): string
    {
        $v = (string)($this->get('webhooks_scope') ?? 'per_meeting');
        return in_array($v, ['per_meeting', 'global'], true) ? $v : 'per_meeting';
    }

    /**
     * Hash algorithm used to sign the callback URL (HMAC).
     * Note: This is *our* HMAC for webhook.php protection (sha256|sha1),
     * while BBB hook API checksums are always sha1(call+query+salt).
     */
    public function webhooksHashAlgo(): string
    {
        $v = (string)($this->get('webhooks_hash_algo') ?? 'sha256');
        return in_array($v, ['sha256', 'sha1'], true) ? $v : 'sha256';
    }

    /** Optional event filter sent to BBB hooks/create (comma-separated). */
    public function webhooksEventFilter(): string
    {
        return (string)($this->get('webhooks_event_filter') ?? '');
    }

    /**
     * Quick health check: verify BBB hooks/list responds SUCCESS.
     * Uses sha1(call+query+salt) per BBB spec.
     */
    public function checkWebhooksHealth(): array
    {
        if (!$this->webhooksEnabled()) {
            return ['enabled' => false, 'ok' => false, 'reason' => 'disabled'];
        }
        $host = rtrim((string)$this->get('host'), '/');
        $salt = (string)$this->get('salt');
        if ($host === '' || $salt === '') {
            return ['enabled' => true, 'ok' => false, 'reason' => 'missing_config'];
        }

        if (!preg_match('#/bigbluebutton$#', $host)) {
            $host .= '/bigbluebutton';
        }

        $call     = 'hooks/list';
        $query    = ''; // no params
        $checksum = sha1($call . $query . $salt);
        $url = $host . '/api/' . $call . '?checksum=' . $checksum;

        // Fetch XML over HTTP(S) using cURL to avoid allowing the XML parser
        // to perform network requests or entity resolution (prevents XXE/SSRF).
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $content = curl_exec($ch);
        $curlErr = curl_errno($ch);
        curl_close($ch);

        if ($content === false || $curlErr) {
            return ['enabled' => true, 'ok' => false, 'reason' => 'connection_failed'];
        }

        // Disable external entity loader when available (PHP 8+ deprecates it,
        // so check for existence). Also use internal errors and LIBXML_NONET.
        $prevEntityLoader = null;
        if (function_exists('libxml_disable_entity_loader')) {
            $prevEntityLoader = libxml_disable_entity_loader(true);
        }
        libxml_use_internal_errors(true);
        $xml = @simplexml_load_string($content, \SimpleXMLElement::class, LIBXML_NONET);
        if ($prevEntityLoader !== null) {
            libxml_disable_entity_loader($prevEntityLoader);
        }
        libxml_clear_errors();

        if ($xml && (string)($xml->returncode ?? '') === 'SUCCESS') {
            return ['enabled' => true, 'ok' => true];
        }
        $reason = '';
        if ($xml && isset($xml->messageKey)) {
            $reason = (string)$xml->messageKey;
        }
        return ['enabled' => true, 'ok' => false, 'reason' => $reason ?: 'no_response'];
    }

    /**
     * Admin banner if hooks are enabled but not installed on server.
     */
    public function getWebhooksAdminWarningHtml(): ?string
    {
        $h = $this->checkWebhooksHealth();
        if ($h['enabled'] && !$h['ok']) {
            $msg = 'Webhooks are not installed on the BBB server — running in reduced mode (basic callbacks only).';
            if (!empty($h['reason'])) {
                $msg .= ' [' . htmlspecialchars($h['reason'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ']';
            }
            return '<div class="alert alert-warning" role="alert">' . $msg . '</div>';
        }
        return null;
    }
}
