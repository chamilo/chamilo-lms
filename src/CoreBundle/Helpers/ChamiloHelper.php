<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\ResourceRepository;
use ChamiloSession as Session;
use Database;
use DateInterval;
use DateTime;
use DateTimeZone;
use Display;
use DocumentManager;
use Event;
use Exception;
use ExtraFieldValue;
use FormValidator;
use LegalManager;
use MessageManager;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;
use UserManager;

use const ENT_HTML5;
use const ENT_QUOTES;
use const FILTER_VALIDATE_URL;
use const PATHINFO_EXTENSION;
use const PHP_ROUND_HALF_UP;
use const PHP_URL_HOST;
use const PHP_URL_PATH;
use const PHP_URL_SCHEME;

class ChamiloHelper
{
    public const int COURSE_MANAGER = 1;
    public const int SESSION_ADMIN = 3;
    public const int HRM = 4;
    public const int DRH = self::HRM;
    public const int STUDENT = 5;
    public const int ANONYMOUS = 6;

    private static array $configuration;

    public function setConfiguration(array $configuration): void
    {
        self::$configuration = $configuration;
    }

    public static function getConfigurationArray(): array
    {
        return self::$configuration;
    }

    public static function getConfigurationValue(string $variable): mixed
    {
        $configuration = self::getConfigurationArray();
        if (\array_key_exists($variable, $configuration)) {
            return $configuration[$variable];
        }

        return false;
    }

    /**
     * Returns an array of resolutions that can be used for the conversion of documents to images.
     */
    public static function getDocumentConversionSizes(): array
    {
        return [
            '540x405' => '540x405 (3/4)',
            '640x480' => '640x480 (3/4)',
            '720x540' => '720x540 (3/4)',
            '800x600' => '800x600 (3/4)',
            '1024x576' => '1024x576 (16/9)',
            '1024x768' => '1000x750 (3/4)',
            '1280x720' => '1280x720 (16/9)',
            '1280x860' => '1280x960 (3/4)',
            '1400x1050' => '1400x1050 (3/4)',
            '1600x900' => '1600x900 (16/9)',
        ];
    }

    /**
     * Get the platform logo.
     * Return a <img> if the logo image exists.
     * Otherwise, return a <h2> with the institution name.
     *
     * @throws Exception
     */
    public static function getPlatformLogo(
        string $theme = '',
        array $imageAttributes = [],
        bool $getSysPath = false,
        bool $forcedGetter = false
    ): string {
        $configuredLogoUrl = self::getConfiguredPlatformLogoUrl();

        if (null !== $configuredLogoUrl) {
            $logoPath = $configuredLogoUrl;
        } else {
            $logoPath = Container::getThemeHelper()->getThemeAssetUrl('images/header-logo.svg');

            if (empty($logoPath)) {
                $logoPath = Container::getThemeHelper()->getThemeAssetUrl('images/header-logo.png');
            }
        }

        $institution = api_get_setting('Institution');
        $institutionUrl = api_get_setting('InstitutionUrl');
        $siteName = api_get_setting('siteName');

        if (null === $logoPath) {
            $headerLogo = Display::url($siteName, api_get_path(WEB_PATH).'index.php');

            if (!empty($institutionUrl) && !empty($institution)) {
                $headerLogo .= ' - '.Display::url($institution, $institutionUrl);
            }

            $courseInfo = api_get_course_info();
            if (isset($courseInfo['extLink']) && !empty($courseInfo['extLink']['name'])) {
                $headerLogo .= '<span class="extLinkSeparator"> - </span>';

                if (!empty($courseInfo['extLink']['url'])) {
                    $headerLogo .= Display::url(
                        $courseInfo['extLink']['name'],
                        $courseInfo['extLink']['url'],
                        [
                            'class' => 'extLink',
                        ]
                    );
                } elseif (!empty($courseInfo['extLink']['url'])) {
                    $headerLogo .= $courseInfo['extLink']['url'];
                }
            }

            return Display::tag('h2', $headerLogo, [
                'class' => 'text-left',
            ]);
        }

        $image = Display::img($logoPath, $institution, $imageAttributes);

        return Display::url($image, api_get_path(WEB_PATH).'index.php');
    }

    /**
     * Like strip_tags(), but leaves an additional space and removes only the given tags.
     *
     * @param array $tags Tags to be removed
     *
     * @return string The original string without the given tags
     */
    public static function stripGivenTags(string $string, array $tags): string
    {
        foreach ($tags as $tag) {
            $string2 = preg_replace('#</\b'.$tag.'\b[^>]*>#i', ' ', $string);
            if ($string2 !== $string) {
                $string = preg_replace('/<\b'.$tag.'\b[^>]*>/i', ' ', $string2);
            }
        }

        return $string;
    }

    /**
     * Adds or Subtract a time in hh:mm:ss to a datetime.
     *
     * @param string $time      Time to add or subtract in hh:mm:ss format
     * @param string $datetime  Datetime to be modified as accepted by the Datetime class constructor
     * @param bool   $operation True for Add, False to Subtract
     *
     * @throws Exception
     */
    public static function addOrSubTimeToDateTime(
        string $time,
        string $datetime = 'now',
        bool $operation = true
    ): string {
        $date = new DateTime($datetime);
        $hours = 0;
        $minutes = 0;
        $seconds = 0;
        sscanf($time, '%d:%d:%d', $hours, $minutes, $seconds);
        $timeSeconds = isset($seconds) ? $hours * 3600 + $minutes * 60 + $seconds : $hours * 60 + $minutes;
        if ($operation) {
            $date->add(new DateInterval('PT'.$timeSeconds.'S'));
        } else {
            $date->sub(new DateInterval('PT'.$timeSeconds.'S'));
        }

        return $date->format('Y-m-d H:i:s');
    }

    /**
     * Returns the course id (integer) for the given course directory or the current ID if no directory is defined.
     *
     * @param string|null $directory The course directory/path that appears in the URL
     *
     * @throws Exception
     */
    public static function getCourseIdByDirectory(?string $directory = null): int
    {
        if (!empty($directory)) {
            $directory = Database::escape_string($directory);
            $row = Database::select(
                'id',
                Database::get_main_table(TABLE_MAIN_COURSE),
                [
                    'where' => [
                        'directory = ? AND deleted_at IS NULL' => [$directory],
                    ],
                ],
                'first'
            );

            if (\is_array($row) && isset($row['id'])) {
                return $row['id'];
            }

            return 0;
        }

        return (int) Session::read('_real_cid', 0);
    }

    /**
     * Check if the current HTTP request is by AJAX.
     */
    public static function isAjaxRequest(): bool
    {
        $requestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? null;

        return 'XMLHttpRequest' === $requestedWith;
    }

    /**
     * Get a variable name for language file from a text.
     */
    public static function getLanguageVar(string $text, string $prefix = ''): string
    {
        $text = api_replace_dangerous_char($text);
        $text = str_replace(['-', ' ', '.'], '_', $text);
        $text = preg_replace('/_+/', '_', $text);
        // $text = str_replace('_', '', $text);
        $text = api_underscore_to_camel_case($text);

        return $prefix.$text;
    }

    /**
     * Get the stylesheet path for HTML blocks created with CKEditor.
     */
    public static function getEditorBlockStylePath(): string
    {
        $visualTheme = api_get_visual_theme();

        $cssFile = api_get_path(SYS_CSS_PATH).\sprintf('themes/%s/editor_content.css', $visualTheme);

        if (is_file($cssFile)) {
            return api_get_path(WEB_CSS_PATH).\sprintf('themes/%s/editor_content.css', $visualTheme);
        }

        return api_get_path(WEB_CSS_PATH).'editor_content.css';
    }

    /**
     * Get a list of colors from the palette at main/palette/pchart/default.color
     * and return it as an array of strings.
     *
     * @param bool     $decimalOpacity Whether to return the opacity as 0..100 or 0..1
     * @param bool     $wrapInRGBA     Whether to return it as 1,1,1,100 or rgba(1,1,1,100)
     * @param int|null $fillUpTo       If the number of colors is smaller than this number, generate more colors
     *
     * @return array An array of string colors
     */
    public static function getColorPalette(
        bool $decimalOpacity = false,
        bool $wrapInRGBA = false,
        ?int $fillUpTo = null
    ): array {
        $themeHelper = Container::getThemeHelper();
        if ('' !== trim($themeHelper->getAssetContents('palettes/pchart/default.color'))) {
            return $themeHelper->getColorPalette($decimalOpacity, $wrapInRGBA, $fillUpTo ?? 0);
        }

        // Preserve the existing default palette for installations without an override.
        // Get the common colors from the palette used for pchart
        $paletteFile = api_get_path(SYS_CODE_PATH).'palettes/pchart/default.color';
        $palette = file($paletteFile);
        if ($decimalOpacity) {
            // Because the pchart palette has transparency as integer values
            // (0..100) and chartjs uses percentage (0.0..1.0), we need to divide
            // the last value by 100, which is a bit overboard for just one chart
            foreach ($palette as $index => $color) {
                $components = explode(',', trim($color));
                $components[3] = round((int) $components[3] / 100, 1, PHP_ROUND_HALF_UP);
                $palette[$index] = implode(',', $components);
            }
        }
        if ($wrapInRGBA) {
            foreach ($palette as $index => $color) {
                $color = trim($color);
                $palette[$index] = 'rgba('.$color.')';
            }
        }
        // If we want more colors, loop through existing colors
        $count = \count($palette);
        if (isset($fillUpTo) && $fillUpTo > $count) {
            for ($i = $count; $i < $fillUpTo; $i++) {
                $palette[$i] = $palette[$i % $count];
            }
        }

        return $palette;
    }

    /**
     * Get the local time for the midnight.
     *
     * @param null|string $utcTime Optional. The time to ve converted.
     *                             See api_get_local_time.
     *
     * @throws Exception
     */
    public static function getServerMidnightTime(?string $utcTime = null): DateTime
    {
        // UTC -> local time string (already converted using resolved timezone)
        $localTime = DateTimeHelper::localTimeYmdHis($utcTime, null, 'UTC');

        // Resolved timezone (platform/user)
        $tz = DateTimeHelper::resolveTimezone();

        $localMidnight = new DateTime($localTime, new DateTimeZone($tz));
        $localMidnight->modify('midnight');

        return $localMidnight;
    }

    /**
     * Get JavaScript code necessary to load quiz markers-rolls in medialement's Markers Rolls plugin.
     */
    public static function getQuizMarkersRollsJS(): string
    {
        $webCodePath = api_get_path(WEB_CODE_PATH);
        $cidReq = api_get_cidreq(true, true, 'embeddable');
        $colorPalette = self::getColorPalette(false, true);

        return "
            var \$originalNode = $(originalNode),
                    qMarkersRolls = \$originalNode.data('q-markersrolls') || [],
                    qMarkersColor = \$originalNode.data('q-markersrolls-color') || '$colorPalette[0]';

                if (0 == qMarkersRolls.length) {
                    return;
                }

                instance.options.markersRollsColor = qMarkersColor;
                instance.options.markersRollsWidth = 2;
                instance.options.markersRolls = {};

                qMarkersRolls.forEach(function (qMarkerRoll) {
                    var url = '{$webCodePath}exercise/exercise_submit.php?$cidReq&'
                        + $.param({
                            exerciseId: qMarkerRoll[1],
                            learnpath_id: 0,
                            learnpath_item_id: 0,
                            learnpath_item_view_id: 0
                        });

                    instance.options.markersRolls[qMarkerRoll[0]] = url;
                });

                instance.buildmarkersrolls(instance, instance.controls, instance.layers, instance.media);
        ";
    }

    /**
     * Performs a redirection to the specified URL.
     *
     * This method sends a direct HTTP Location header to the client,
     * causing the browser to navigate to the specified URL. It should be
     * used with caution and only in scenarios where Symfony's standard
     * response handling is not applicable. The method terminates script
     * execution after sending the header.
     */
    public static function redirectTo(string $url): void
    {
        if (!empty($url)) {
            header("Location: $url");

            exit;
        }
    }

    /**
     * Checks if the current user has accepted the Terms & Conditions.
     */
    public static function userHasAcceptedTerms(): bool
    {
        $termRegistered = Session::read('term_and_condition');

        return isset($termRegistered['user_id']);
    }

    /**
     * Redirects to the Terms and Conditions page.
     */
    public static function redirectToTermsAndConditions(): void
    {
        $url = self::getTermsAndConditionsUrl();
        self::redirectTo($url);
    }

    /**
     * Returns the URL of the Terms and Conditions page.
     */
    public static function getTermsAndConditionsUrl(): string
    {
        return api_get_path(WEB_PATH).'main/auth/tc.php';
    }

    /**
     * Returns the URL of the Registration page.
     */
    public static function getRegistrationUrl(): string
    {
        return api_get_path(WEB_PATH).'register';
    }

    /**
     * Terms and conditions the registration form must show, as data for the Vue form (the QuickForm variant of
     * this is addLegalTermsFields()). Returns null when terms are disabled, there is no usable legal content for
     * the current (or default) language, or when nothing readable would be displayed.
     *
     * @return array{acceptType: string, legalInfo: string, sections: list<array{title: string, content: string}>, hideAccept: bool}|null
     */
    public static function getRegistrationLegalTerms(): ?array
    {
        if (!self::isTermsConditionsEnabled()) {
            return null;
        }

        $termPreview = self::getLastConditionForCurrentOrDefaultLanguage();
        if (!$termPreview) {
            return null;
        }

        $version = (int) ($termPreview['version'] ?? 0);
        $langId = (int) ($termPreview['language_id'] ?? 0);

        // ALL legal records of the same version + language (includes the GDPR sections).
        $rows = Database::select(
            '*',
            Database::get_main_table(TABLE_MAIN_LEGAL),
            [
                'where' => [
                    'language_id = ? AND version = ?' => [$langId, $version],
                ],
                'order' => 'type ASC, id ASC',
            ]
        );

        if (!\is_array($rows) || empty($rows)) {
            return null;
        }

        $sectionTitles = [
            1 => 'Personal data collection',
            2 => 'Personal data recording',
            3 => 'Personal data organization',
            4 => 'Personal data structure',
            5 => 'Personal data conservation',
            6 => 'Personal data adaptation or modification',
            7 => 'Personal data extraction',
            8 => 'Personal data queries',
            9 => 'Personal data use',
            10 => 'Personal data communication and sharing',
            11 => 'Personal data interconnection',
            12 => 'Personal data limitation',
            13 => 'Personal data deletion',
            14 => 'Personal data destruction',
            15 => 'Personal data profiling',
        ];

        $sections = [];
        $hasText = false;
        foreach ($rows as $row) {
            $content = trim((string) ($row['content'] ?? ''));
            if ('' === $content) {
                continue;
            }

            $dbTitle = trim((string) ($row['title'] ?? ($row['name'] ?? '')));
            $sections[] = [
                'title' => '' !== $dbTitle ? $dbTitle : (string) ($sectionTitles[(int) ($row['type'] ?? 0)] ?? ''),
                // Content may contain HTML (kept as-is by design: it is authored by platform administrators).
                'content' => $content,
            ];
            $hasText = $hasText || '' !== trim(strip_tags($content));
        }

        if (!$hasText) {
            return null;
        }

        return [
            'acceptType' => $version.':'.$langId,
            'legalInfo' => ((int) ($termPreview['id'] ?? 0)).':'.$langId,
            'sections' => $sections,
            'hideAccept' => 'true' === api_get_setting('registration.hide_legal_accept_checkbox'),
        ];
    }

    /**
     * Adds legal terms acceptance fields into a registration form.
     */
    public static function addLegalTermsFields(FormValidator $form, bool $userAlreadyRegisteredShowTerms): void
    {
        if (!self::isTermsConditionsEnabled() || $userAlreadyRegisteredShowTerms) {
            return;
        }

        $termPreview = self::getLastConditionForCurrentOrDefaultLanguage();

        if (!$termPreview) {
            return;
        }

        $version = (int) ($termPreview['version'] ?? 0);
        $langId = (int) ($termPreview['language_id'] ?? 0);

        // Track acceptance context
        $form->addElement('hidden', 'legal_accept_type', $version.':'.$langId);
        $form->addElement('hidden', 'legal_info', ((int) ($termPreview['id'] ?? 0)).':'.$langId);

        // Fetch ALL legal records for the same version + language (includes GDPR sections now)
        $table = Database::get_main_table(TABLE_MAIN_LEGAL);

        $rows = Database::select(
            '*',
            $table,
            [
                'where' => [
                    'language_id = ? AND version = ?' => [$langId, $version],
                ],
                'order' => 'type ASC, id ASC',
            ]
        );

        if (!\is_array($rows) || empty($rows)) {
            return;
        }

        // GDPR section titles indexed by "type" (1..15).
        $getSectionTitle = static function (int $type): string {
            $map = [
                1 => 'Personal data collection',
                2 => 'Personal data recording',
                3 => 'Personal data organization',
                4 => 'Personal data structure',
                5 => 'Personal data conservation',
                6 => 'Personal data adaptation or modification',
                7 => 'Personal data extraction',
                8 => 'Personal data queries',
                9 => 'Personal data use',
                10 => 'Personal data communication and sharing',
                11 => 'Personal data interconnection',
                12 => 'Personal data limitation',
                13 => 'Personal data deletion',
                14 => 'Personal data destruction',
                15 => 'Personal data profiling',
            ];

            return $map[$type] ?? '';
        };

        $fullHtml = '';

        foreach ($rows as $row) {
            $content = trim((string) ($row['content'] ?? ''));
            if ('' === $content) {
                continue;
            }

            $type = (int) ($row['type'] ?? 0);
            $dbTitle = trim((string) ($row['title'] ?? ($row['name'] ?? '')));
            $title = '' !== $dbTitle ? $dbTitle : $getSectionTitle($type);

            $fullHtml .= '<div class="mt-4">';

            if ('' !== $title) {
                $fullHtml .= '<h4 class="text-base font-semibold text-gray-90">'
                    .htmlspecialchars($title, ENT_QUOTES | ENT_HTML5)
                    .'</h4>';
            }

            // Content may contain HTML (kept as-is by design).
            $fullHtml .= '<div class="mt-2 text-sm text-gray-90">'.$content.'</div>';
            $fullHtml .= '</div>';
        }

        if ('' === trim(strip_tags($fullHtml))) {
            // Nothing meaningful to show
            return;
        }

        // Render the whole block at the bottom
        $form->addHtml('
        <div class="mt-6">
            <div class="text-lg font-semibold text-gray-90 mb-2">'.get_lang('Terms and Conditions').'</div>
            <div class="bg-gray-15 border border-gray-25 rounded-xl p-4 max-h-72 overflow-y-auto shadow-sm">
                '.$fullHtml.'
            </div>
        </div>
    ');

        // Acceptance checkbox (or hidden accept if configured)
        $hideAccept = 'true' === api_get_setting('registration.hide_legal_accept_checkbox');
        if ($hideAccept) {
            $form->addElement('hidden', 'legal_accept', '1');
        } else {
            $form->addElement(
                'checkbox',
                'legal_accept',
                null,
                'I have read and agree to the <a href="tc.php" target="_blank" rel="noopener noreferrer">Terms and Conditions</a>'
            );
            $form->addRule('legal_accept', 'This field is required', 'required');
        }
    }

    /**
     * Persists the user's acceptance of the terms & conditions.
     *
     * @param string $legalAcceptType version:language_id
     */
    public static function saveUserTermsAcceptance(int $userId, string $legalAcceptType): void
    {
        // Split and build the stored value
        [$version, $languageId] = explode(':', $legalAcceptType);
        $timestamp = time();
        $toSave = (int) $version.':'.(int) $languageId.':'.$timestamp;

        // Save in extra-field
        UserManager::update_extra_field_value($userId, 'legal_accept', $toSave);

        // Log event (UTC datetime for DB/log consistency)
        Event::addEvent(
            LOG_TERM_CONDITION_ACCEPTED,
            LOG_USER_OBJECT,
            api_get_user_info($userId),
            DateTimeHelper::localTimeYmdHis($timestamp, 'UTC', 'UTC')
        );

        $bossList = UserManager::getStudentBossList($userId);
        if (!empty($bossList)) {
            $bossIds = array_column($bossList, 'boss_id');
            $current = api_get_user_info($userId);

            // Localized datetime string (platform/user TZ)
            $dateStr = DateTimeHelper::localTime(
                $timestamp,
                null,
                'UTC',
                false,
                true,
                false,
                'Y-m-d H:i:s'
            ) ?? '';

            foreach ($bossIds as $bossId) {
                $subject = \sprintf(get_lang('User %s signed the agreement.'), $current['complete_name']);
                $content = \sprintf(get_lang('User %s signed the agreement the %s.'), $current['complete_name'], $dateStr);
                MessageManager::send_message_simple($bossId, $subject, $content, $userId);
            }
        }
    }

    /**
     * Displays the Terms and Conditions page.
     */
    public static function displayLegalTermsPage(string $returnUrl = '/home', bool $canAccept = true, string $infoMessage = ''): void
    {
        $safeReturnUrl = self::normalizeReturnUrl($returnUrl);

        if (!self::isTermsConditionsEnabled()) {
            Session::write('term_and_condition', null);
            self::redirectTo($safeReturnUrl);
        }

        $payload = self::getRenderableTermsConditionsPayload();

        // If there is no renderable legal content in the current language
        // nor in the platform fallback language, do not block the user.
        if (null === $payload) {
            Session::write('term_and_condition', null);
            self::redirectTo($safeReturnUrl);
        }

        $term = $payload['term'];
        $fullHtml = $payload['html'];

        Display::display_header(get_lang('Terms and Conditions'));

        echo '<div class="max-w-3xl mx-auto bg-white shadow p-8 rounded">';
        echo '<h1 class="text-2xl font-bold text-primary mb-6">'.get_lang('Terms and Conditions').'</h1>';

        if (!empty($infoMessage)) {
            echo '<div class="mb-4">'.$infoMessage.'</div>';
        }

        echo '<div class="prose prose-sm max-w-none mb-6">'.$fullHtml.'</div>';

        $extra = new ExtraFieldValue('terms_and_condition');
        foreach ($extra->getAllValuesByItem($term['id']) as $field) {
            if (!empty($field['field_value'])) {
                echo '<div class="mb-4">';
                echo '<h3 class="text-lg font-semibold text-primary">'.$field['display_text'].'</h3>';
                echo '<p class="text-gray-90 mt-1">'.$field['field_value'].'</p>';
                echo '</div>';
            }
        }

        echo '<form method="post" action="tc.php?return='.urlencode($safeReturnUrl).'" class="space-y-6">';
        echo '<input type="hidden" name="legal_accept_type" value="'.$term['version'].':'.$term['language_id'].'">';
        echo '<input type="hidden" name="return" value="'.htmlspecialchars($safeReturnUrl).'">';

        if ($canAccept) {
            $hide = 'true' === api_get_setting('registration.hide_legal_accept_checkbox');
            if ($hide) {
                echo '<input type="hidden" name="legal_accept" value="1">';
            } else {
                echo '<label class="flex items-start space-x-2">';
                echo '<input type="checkbox" name="legal_accept" value="1" required class="rounded border-gray-300 text-primary focus:ring-primary">';
                echo '<span class="text-gray-90 text-sm">'.get_lang('I have read and agree to the').' ';
                echo '<a href="tc.php?preview=1" target="_blank" class="text-primary hover:underline">'.get_lang('Terms and Conditions').'</a>';
                echo '</span>';
                echo '</label>';
            }

            echo '<div><button type="submit" class="inline-block bg-primary text-white font-semibold px-6 py-3 rounded hover:opacity-90 transition">'.get_lang('Accept Terms and Conditions').'</button></div>';
        } else {
            echo '<div><button type="button" class="inline-block bg-gray-400 text-white font-semibold px-6 py-3 rounded cursor-not-allowed" disabled>'.get_lang('Accept Terms and Conditions').'</button></div>';
        }

        echo '</form>';
        echo '</div>';

        Display::display_footer();

        exit;
    }

    /**
     * Try to add a legacy file to a Resource using the repository's addFile() API.
     * Falls back to attachLegacyFileToResource() if addFile() is not available.
     *
     * Returns true on success, false otherwise. Logs in English.
     */
    public static function addLegacyFileToResource(
        string $filePath,
        ResourceRepository $repo,
        AbstractResource $resource,
        string $fileName = '',
        string $description = ''
    ): bool {
        $class = $resource::class;
        $basename = basename($filePath);

        if (!self::legacyFileUsable($filePath)) {
            error_log("LEGACY_FILE: Cannot attach to {$class} – file not found or unreadable: {$basename}");

            return false;
        }

        // If the repository doesn't expose addFile(), use the Asset flow.
        if (!method_exists($repo, 'addFile')) {
            error_log('LEGACY_FILE: Repository '.$repo::class.' has no addFile(), falling back to Asset flow');

            return self::attachLegacyFileToResource($filePath, $resource, $fileName);
        }

        try {
            $mimeType = self::legacyDetectMime($filePath);
            $finalName = '' !== $fileName ? $fileName : $basename;

            // UploadedFile in "test mode" (last arg true) avoids PHP upload checks.
            $uploaded = new UploadedFile($filePath, $finalName, $mimeType, null, true);
            $repo->addFile($resource, $uploaded, $description);

            return true;
        } catch (Throwable $e) {
            error_log('LEGACY_FILE EXCEPTION (addFile): '.$e->getMessage());

            return false;
        }
    }

    /**
     * Create an Asset for a legacy file and attach it to the resource's node.
     * Generic path that works for any AbstractResource with a ResourceNode.
     *
     * Returns true on success, false otherwise. Logs in English.
     */
    public static function attachLegacyFileToResource(
        string $filePath,
        AbstractResource $resource,
        string $fileName = ''
    ): bool {
        $class = $resource::class;
        $basename = basename($filePath);

        if (!self::legacyFileUsable($filePath)) {
            error_log("LEGACY_FILE: Cannot attach Asset to {$class} – file not found or unreadable: {$basename}");

            return false;
        }

        if (!method_exists($resource, 'getResourceNode') || null === $resource->getResourceNode()) {
            error_log("LEGACY_FILE: Resource has no ResourceNode – cannot attach Asset (class: {$class})");

            return false;
        }

        try {
            $assetRepo = Container::getAssetRepository();

            // Prefer a dedicated helper if available.
            if (method_exists($assetRepo, 'createFromLocalPath')) {
                $asset = $assetRepo->createFromLocalPath(
                    $filePath,
                    '' !== $fileName ? $fileName : $basename
                );
            } else {
                // Fallback: simulate an upload-like array for createFromRequest().
                $mimeType = self::legacyDetectMime($filePath);
                $fakeUpload = [
                    'tmp_name' => $filePath,
                    'name' => '' !== $fileName ? $fileName : $basename,
                    'type' => $mimeType,
                    'size' => @filesize($filePath) ?: null,
                    'error' => 0,
                ];

                $asset = (new Asset())
                    ->setTitle($fakeUpload['name'])
                    ->setCompressed(false)
                ;

                // AssetRepository::createFromRequest(Asset $asset, array $uploadLike)
                $assetRepo->createFromRequest($asset, $fakeUpload);
            }

            // Attach to the resource's node.
            if (method_exists($assetRepo, 'attachToNode')) {
                $assetRepo->attachToNode($asset, $resource->getResourceNode());

                return true;
            }

            // If the resource repository exposes a direct helper:
            $repo = self::guessResourceRepository($resource);
            if ($repo && method_exists($repo, 'attachAssetToResource')) {
                $repo->attachAssetToResource($resource, $asset);

                return true;
            }

            error_log('LEGACY_FILE: No method to attach Asset to node (missing attachToNode/attachAssetToResource)');

            return false;
        } catch (Throwable $e) {
            error_log('LEGACY_FILE EXCEPTION (Asset attach): '.$e->getMessage());

            return false;
        }
    }

    private static function legacyFileUsable(string $filePath): bool
    {
        return is_file($filePath) && is_readable($filePath);
    }

    private static function legacyDetectMime(string $filePath): string
    {
        $mime = @mime_content_type($filePath);

        return $mime ?: 'application/octet-stream';
    }

    /**
     * Best-effort guess to find the resource repository via Doctrine.
     * Returns null if the repo is not a ResourceRepository.
     */
    private static function guessResourceRepository(AbstractResource $resource): ?ResourceRepository
    {
        try {
            $em = Database::getManager();
            $repo = $em->getRepository($resource::class);

            return $repo instanceof ResourceRepository ? $repo : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Scan HTML for legacy /courses/<dir>/document/... references found in a ZIP,
     * ensure those files are created as Documents, and return URL maps to rewrite the HTML.
     *
     * Returns: ['byRel' => [ "document/..." => "public-url" ],
     *           'byBase'=> [ "file.ext"     => "public-url" ] ]
     *
     * @param mixed $docRepo
     * @param mixed $courseEntity
     * @param mixed $session
     * @param mixed $group
     */
    public static function buildUrlMapForHtmlFromPackage(
        string $html,
        string $courseDir,
        string $srcRoot,
        array &$folders,
        callable $ensureFolder,
        $docRepo,
        $courseEntity,
        $session,
        $group,
        int $session_id,
        int $file_option,
        ?callable $dbg = null
    ): array {
        $byRel = [];
        $byBase = [];
        $iidByRel = [];
        $iidByBase = [];

        $DBG = $dbg ?: static function ($m, $c = []): void { /* no-op */ };

        // src|href pointing to …/courses/<dir>/document/... (host optional)
        $depRegex = '/(?P<attr>src|href)\s*=\s*["\'](?P<full>(?:(?P<scheme>https?:)?\/\/[^"\']+)?(?P<path>\/(?:app\/)?courses\/[^\/]+\/document\/[^"\']+\.[a-z0-9]{1,8}))["\']/i';

        if (!preg_match_all($depRegex, $html, $mm) || empty($mm['full'])) {
            return ['byRel' => $byRel, 'byBase' => $byBase];
        }

        // Normalize a full URL to a "document/..." relative path inside the package
        $toRel = static function (string $full) use ($courseDir): string {
            $urlPath = parse_url(html_entity_decode($full, ENT_QUOTES | ENT_HTML5), PHP_URL_PATH) ?: $full;
            $urlPath = preg_replace('#^/(?:app/)?courses/([^/]+)/#i', '/courses/'.$courseDir.'/', $urlPath);
            $rel = preg_replace('#^/(?:app/)?courses/'.preg_quote($courseDir, '#').'/#i', '', $urlPath) ?: $urlPath;

            return ltrim($rel, '/'); // "document/..."
        };

        foreach ($mm['full'] as $fullUrl) {
            $rel = $toRel($fullUrl); // e.g. "document/img.png"
            // Do not auto-create HTML files here (they are handled by the main import loop).
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (\in_array($ext, ['html', 'htm'], true)) {
                continue;
            }
            if (!str_starts_with($rel, 'document/')) {
                continue;
            }   // STRICT: only /document/*
            if (isset($byRel[$rel])) {
                continue;
            }

            $basename = basename(parse_url($fullUrl, PHP_URL_PATH) ?: $fullUrl);
            $byBase[$basename] = $byBase[$basename] ?? null;

            // Convert "document/..." (package rel) to destination rel "/..."
            $dstRel = '/'.ltrim(substr($rel, \strlen('document/')), '/'); // e.g. "/Videos/img.png"
            $depTitle = basename($dstRel);

            // Security: $rel is derived from the (untrusted) HTML of the backup and may carry
            // traversal; confine the resolved source file to $srcRoot so a crafted reference
            // cannot read a file outside the extracted backup and publish it as a document.
            $srcRootReal = realpath($srcRoot);
            $depAbs = realpath(rtrim($srcRoot, '/').'/'.$rel);
            if (false === $srcRootReal || false === $depAbs
                || !str_starts_with($depAbs.'/', rtrim($srcRootReal, '/').'/')
            ) {
                $DBG('helper.dep.unsafe', ['rel' => $rel]);

                continue;
            }

            // Destination parent folder (no "/document" prefix in destination)
            $parentRelPath = rtrim(\dirname($dstRel), '/');
            if ('' === $parentRelPath || '.' === $parentRelPath) {
                $parentRelPath = '/';
            }

            $parentId = 0;
            if ('/' !== $parentRelPath) {
                $parentId = $folders[$parentRelPath] ?? 0;
                if (!$parentId) {
                    $parentId = $ensureFolder($parentRelPath);
                    $folders[$parentRelPath] = $parentId;
                    $DBG('helper.ensureFolder', ['parentRelPath' => $parentRelPath, 'parentId' => $parentId]);
                }
            }

            if (!is_file($depAbs) || !is_readable($depAbs)) {
                $DBG('helper.dep.missing', ['rel' => $rel, 'abs' => $depAbs]);

                continue;
            }

            // Collision check under parent
            $parentRes = $parentId ? $docRepo->find($parentId) : $courseEntity;
            $findExisting = function ($t) use ($docRepo, $parentRes, $courseEntity, $session, $group) {
                $e = $docRepo->findCourseResourceByTitle($t, $parentRes->getResourceNode(), $courseEntity, $session, $group);

                return $e && method_exists($e, 'getIid') ? $e->getIid() : null;
            };

            $finalTitle = $depTitle;
            $existsIid = $findExisting($finalTitle);
            if ($existsIid) {
                $FILE_SKIP = \defined('FILE_SKIP') ? FILE_SKIP : 2;
                if ($file_option === $FILE_SKIP) {
                    $existingDoc = $docRepo->find($existsIid);
                    if ($existingDoc) {
                        $url = $docRepo->getResourceFileUrl($existingDoc);
                        if ($url) {
                            $byRel[$rel] = $url;
                            $byBase[$basename] = $byBase[$basename] ?: $url;

                            $iidByRel[$rel] = (int) $existsIid;
                            $iidByBase[$basename] = $iidByBase[$basename] ?? (int) $existsIid;

                            $DBG('helper.dep.reuse', ['rel' => $rel, 'iid' => $existsIid, 'url' => $url]);
                        }
                    }

                    continue;
                }
                // Rename on collision
                $pi = pathinfo($depTitle);
                $name = $pi['filename'] ?? $depTitle;
                $ext2 = isset($pi['extension']) && '' !== $pi['extension'] ? '.'.$pi['extension'] : '';
                $i = 1;
                while ($findExisting($finalTitle)) {
                    $finalTitle = $name.'_'.$i.$ext2;
                    $i++;
                }
            }

            // Create the non-HTML dependency from the package
            try {
                $entity = DocumentManager::addDocument(
                    ['real_id' => $courseEntity->getId(), 'code' => method_exists($courseEntity, 'getCode') ? $courseEntity->getCode() : null],
                    $dstRel, // metadata path (no "/document" root)
                    'file',
                    (int) (@filesize($depAbs) ?: 0),
                    $finalTitle,
                    null,
                    0,
                    null,
                    0,
                    (int) $session_id,
                    0,
                    false,
                    '',
                    $parentId,
                    $depAbs
                );
                $iid = method_exists($entity, 'getIid') ? $entity->getIid() : 0;
                $url = $docRepo->getResourceFileUrl($entity);
                $iidByRel[$rel] = (int) $iid;
                $iidByBase[$basename] = $iidByBase[$basename] ?? (int) $iid;

                $DBG('helper.dep.created', ['rel' => $rel, 'iid' => $iid, 'url' => $url]);

                if ($url) {
                    $byRel[$rel] = $url;
                    $byBase[$basename] = $byBase[$basename] ?: $url;
                }
            } catch (Throwable $e) {
                $DBG('helper.dep.error', ['rel' => $rel, 'err' => $e->getMessage()]);
            }
        }

        $byBase = array_filter($byBase);

        return [
            'byRel' => $byRel,
            'byBase' => $byBase,
            'iidByRel' => $iidByRel,
            'iidByBase' => $iidByBase,
        ];
    }

    /**
     * Rewrite src|href that point to /courses/<dir>/document/... using:
     *  - exact match by relative path ("document/...") via $urlMapByRel
     *  - basename fallback ("file.ext") via $urlMapByBase
     *
     * Returns: ['html'=>..., 'replaced'=>N, 'misses'=>M]
     */
    public static function rewriteLegacyCourseUrlsWithMap(
        string $html,
        string $courseDir,
        array $urlMapByRel,
        array $urlMapByBase,
        array $urlMapByUuid = []
    ): array {
        $replaced = 0;
        $misses = 0;

        $pattern = '/(?P<attr>src|href)\s*=\s*["\'](?P<full>(?:(?P<scheme>https?:)?\/\/[^"\']+)?(?P<path>\/(?:app\/)?courses\/(?P<dir>[^\/]+)\/document\/[^"\']+\.[a-z0-9]{1,8}))["\']/i';

        $html = preg_replace_callback($pattern, function ($m) use ($courseDir, $urlMapByRel, $urlMapByBase, &$replaced, &$misses) {
            $attr = $m['attr'];
            $fullUrl = html_entity_decode($m['full'], ENT_QUOTES | ENT_HTML5);
            $path = $m['path']; // /courses/<dir>/document/...
            $matchDir = $m['dir'];

            // Normalize to current course directory
            $effectivePath = $path;
            if (0 !== strcasecmp($matchDir, $courseDir)) {
                $effectivePath = preg_replace(
                    '#^/(?:app/)?courses/'.preg_quote($matchDir, '#').'/#i',
                    '/courses/'.$courseDir.'/',
                    $path
                ) ?: $path;
            }

            $relInPackage = preg_replace(
                '#^/(?:app/)?courses/'.preg_quote($courseDir, '#').'/#i',
                '',
                $effectivePath
            ) ?: $effectivePath;

            $relInPackage = ltrim($relInPackage, '/'); // document/...

            // 1) exact rel match
            if (isset($urlMapByRel[$relInPackage])) {
                $newUrl = $urlMapByRel[$relInPackage];
                $replaced++;

                return $attr.'="'.htmlspecialchars($newUrl, ENT_QUOTES | ENT_HTML5).'"';
            }

            // 2) basename fallback
            $base = basename(parse_url($effectivePath, PHP_URL_PATH) ?: $effectivePath);
            if (isset($urlMapByBase[$base])) {
                $newUrl = $urlMapByBase[$base];
                $replaced++;

                return $attr.'="'.htmlspecialchars($newUrl, ENT_QUOTES | ENT_HTML5).'"';
            }

            // Not found → keep original
            $misses++;

            return $m[0];
        }, $html) ?? $html;

        // Modern resource viewer URLs: /r/document/files/{uuid}/view|download|link
        // (optionally with host and query string). These are the common form produced
        // by TinyMCE embeds in Chamilo 2.
        if (!empty($urlMapByUuid)) {
            $modern = self::rewriteModernResourceUrlsWithMap($html, $urlMapByUuid);
            $html = (string) ($modern['html'] ?? $html);
            $replaced += (int) ($modern['replaced'] ?? 0);
            $misses += (int) ($modern['misses'] ?? 0);
        }

        return ['html' => $html, 'replaced' => $replaced, 'misses' => $misses];
    }

    /**
     * Rewrite modern /r/document/files/{uuid}/… embeds using an old-uuid → new-url map.
     *
     * @param array<string,string> $urlMapByUuid lowercase uuid => destination resource URL
     *
     * @return array{html:string,replaced:int,misses:int}
     */
    public static function rewriteModernResourceUrlsWithMap(string $html, array $urlMapByUuid): array
    {
        $replaced = 0;
        $misses = 0;

        if ('' === $html || empty($urlMapByUuid)) {
            return ['html' => $html, 'replaced' => 0, 'misses' => 0];
        }

        // Normalize map keys to lowercase for case-insensitive UUID matching.
        $map = [];
        foreach ($urlMapByUuid as $k => $v) {
            $kk = strtolower(trim((string) $k));
            $vv = trim((string) $v);
            if ('' !== $kk && '' !== $vv) {
                $map[$kk] = $vv;
            }
        }
        if (empty($map)) {
            return ['html' => $html, 'replaced' => 0, 'misses' => 0];
        }

        $pattern = '/(?P<attr>src|href)\s*=\s*["\'](?P<full>(?:(?:https?:)?\/\/[^"\']+)?\/r\/document\/files\/(?P<uuid>[0-9a-fA-F-]{16,64})\/(?P<mode>view|download|link)(?:\?[^"\']*)?)["\']/i';

        $html = preg_replace_callback(
            $pattern,
            static function (array $m) use ($map, &$replaced, &$misses): string {
                $uuid = strtolower((string) ($m['uuid'] ?? ''));
                if ('' === $uuid || !isset($map[$uuid])) {
                    $misses++;

                    return $m[0];
                }

                $newUrl = $map[$uuid];
                // Preserve requested mode when the mapped URL is a view URL and caller used download/link.
                $mode = strtolower((string) ($m['mode'] ?? 'view'));
                if ('view' !== $mode && str_ends_with($newUrl, '/view')) {
                    $newUrl = substr($newUrl, 0, -\strlen('/view')).'/'.$mode;
                }

                $replaced++;

                return $m['attr'].'="'.htmlspecialchars($newUrl, ENT_QUOTES | ENT_HTML5).'"';
            },
            $html
        ) ?? $html;

        // Also rewrite bare URLs in CSS url(...) if present.
        $html = preg_replace_callback(
            '/url\(\s*([\'"]?)(?P<full>(?:(?:https?:)?\/\/[^)\'"]+)?\/r\/document\/files\/(?P<uuid>[0-9a-fA-F-]{16,64})\/(?:view|download|link)(?:\?[^)\'"]*)?)\1\s*\)/i',
            static function (array $m) use ($map, &$replaced, &$misses): string {
                $uuid = strtolower((string) ($m['uuid'] ?? ''));
                if ('' === $uuid || !isset($map[$uuid])) {
                    $misses++;

                    return $m[0];
                }
                $replaced++;

                return 'url('.$m[1].$map[$uuid].$m[1].')';
            },
            $html
        ) ?? $html;

        return ['html' => $html, 'replaced' => $replaced, 'misses' => $misses];
    }

    private static function getLastConditionForCurrentOrDefaultLanguage(): ?array
    {
        $languageIso = api_get_language_isocode();
        $languageId = api_get_language_id($languageIso);

        $term = LegalManager::get_last_condition($languageId);
        if ($term) {
            return $term;
        }

        $defaultIso = (string) api_get_setting('language.platform_language');
        if ('' === $defaultIso || 'false' === $defaultIso) {
            $defaultIso = (string) api_get_setting('platformLanguage');
        }

        if ('' === $defaultIso || 'false' === $defaultIso) {
            return null;
        }

        $defaultLangId = api_get_language_id($defaultIso);
        if ($defaultLangId <= 0 || $defaultLangId === $languageId) {
            return null;
        }

        $term = LegalManager::get_last_condition($defaultLangId);

        return $term ?: null;
    }

    private static function isTermsConditionsEnabled(): bool
    {
        return 'true' === (string) api_get_setting('allow_terms_conditions')
            || 'true' === (string) api_get_setting('registration.allow_terms_conditions');
    }

    private static function hasRenderableLegalContent(array $term): bool
    {
        $content = (string) ($term['content'] ?? '');

        return '' !== trim(strip_tags($content));
    }

    public static function normalizeReturnUrl(string $returnUrl): string
    {
        $returnUrl = trim($returnUrl);

        // Only return to this platform.
        if ('' === $returnUrl || str_contains($returnUrl, '\\') || preg_match('/[\x00-\x1F\x7F]/', $returnUrl)) {
            return api_get_path(WEB_PATH);
        }

        if (preg_match('/^https?:\/\//i', $returnUrl)) {
            $host = parse_url($returnUrl, PHP_URL_HOST);
            $platformHost = parse_url(api_get_path(WEB_PATH), PHP_URL_HOST);

            return \is_string($host) && \is_string($platformHost) && 0 === strcasecmp($host, $platformHost)
                ? $returnUrl
                : api_get_path(WEB_PATH);
        }

        if (str_starts_with($returnUrl, '/')) {
            return str_starts_with($returnUrl, '//') ? api_get_path(WEB_PATH) : $returnUrl;
        }

        return api_get_path(WEB_PATH).ltrim($returnUrl, '/');
    }

    public static function hasRenderableTermsConditionsContent(): bool
    {
        return null !== self::getRenderableTermsConditionsPayload();
    }

    private static function getRenderableTermsConditionsPayload(): ?array
    {
        $term = self::getLastConditionForCurrentOrDefaultLanguage();

        if (!$term) {
            return null;
        }

        $version = (int) ($term['version'] ?? 0);
        $languageId = (int) ($term['language_id'] ?? 0);

        if ($version <= 0 || $languageId <= 0) {
            return null;
        }

        $rows = self::getLegalRowsByLanguageAndVersion($languageId, $version);

        if (empty($rows)) {
            return null;
        }

        $fullHtml = '';

        foreach ($rows as $row) {
            $content = trim((string) ($row['content'] ?? ''));
            if ('' === $content) {
                continue;
            }

            $type = (int) ($row['type'] ?? 0);
            $dbTitle = trim((string) ($row['title'] ?? ($row['name'] ?? '')));
            $title = '' !== $dbTitle ? $dbTitle : self::getLegalSectionTitle($type);

            $fullHtml .= '<div class="mt-4">';

            if ('' !== $title) {
                $fullHtml .= '<h4 class="text-base font-semibold text-gray-90">'
                    .htmlspecialchars($title, ENT_QUOTES | ENT_HTML5)
                    .'</h4>';
            }

            $fullHtml .= '<div class="mt-2 text-sm text-gray-90">'.$content.'</div>';
            $fullHtml .= '</div>';
        }

        if ('' === trim(strip_tags($fullHtml))) {
            return null;
        }

        return [
            'term' => $term,
            'html' => $fullHtml,
        ];
    }

    private static function getLegalRowsByLanguageAndVersion(int $languageId, int $version): array
    {
        $table = Database::get_main_table(TABLE_MAIN_LEGAL);

        $rows = Database::select(
            '*',
            $table,
            [
                'where' => [
                    'language_id = ? AND version = ?' => [$languageId, $version],
                ],
                'order' => 'type ASC, id ASC',
            ]
        );

        return \is_array($rows) ? $rows : [];
    }

    private static function getLegalSectionTitle(int $type): string
    {
        $map = [
            1 => 'Personal data collection',
            2 => 'Personal data recording',
            3 => 'Personal data organization',
            4 => 'Personal data structure',
            5 => 'Personal data conservation',
            6 => 'Personal data adaptation or modification',
            7 => 'Personal data extraction',
            8 => 'Personal data queries',
            9 => 'Personal data use',
            10 => 'Personal data communication and sharing',
            11 => 'Personal data interconnection',
            12 => 'Personal data limitation',
            13 => 'Personal data deletion',
            14 => 'Personal data destruction',
            15 => 'Personal data profiling',
        ];

        return $map[$type] ?? '';
    }

    private static function getConfiguredPlatformLogoUrl(): ?string
    {
        $url = trim((string) api_get_setting('platform.platform_logo_url'));

        if ('' === $url || !self::isSafeImageLogoUrl($url)) {
            return null;
        }

        return $url;
    }

    private static function isSafeImageLogoUrl(string $url): bool
    {
        if (str_starts_with($url, '/')) {
            return self::hasAllowedLogoExtension($url);
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (!\in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        return false !== filter_var($url, FILTER_VALIDATE_URL)
            && self::hasAllowedLogoExtension($url);
    }

    private static function hasAllowedLogoExtension(string $url): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return \in_array($extension, ['svg', 'png', 'jpg', 'jpeg', 'gif', 'webp'], true);
    }
}
