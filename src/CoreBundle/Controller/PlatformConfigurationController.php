<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Bbb;
use BuyCoursesPlugin;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AiFeatureAccessHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\ForcedLoginRedirectHelper;
use Chamilo\CoreBundle\Helpers\PluginHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\ThemeHelper;
use Chamilo\CoreBundle\Helpers\TicketProjectHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Security\Authenticator\Cas\CasConfiguration;
use Chamilo\CoreBundle\Security\TwoFactor\TwoFactorPolicy;
use Chamilo\CoreBundle\Service\Conference\TeamsPluginConfigurationInterface;
use Chamilo\CoreBundle\Service\Mcp\McpAccessPolicy;
use Chamilo\CoreBundle\Settings\CourseSettingPolicyManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\Traits\ControllerTrait;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Settings\SettingsCourseManager;
use DashboardPlugin;
use DictionaryPlugin;
use Doctrine\ORM\EntityManagerInterface;
use OnlyofficePlugin;
use RssPlugin;
use SearchCoursePlugin;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Tour;

use const ARRAY_FILTER_USE_KEY;

#[Route('/platform-config')]
class PlatformConfigurationController extends AbstractController
{
    use ControllerTrait;

    public function __construct(
        private readonly UserHelper $userHelper,
        private readonly ThemeHelper $themeHelper,
        private readonly StudentViewHelper $studentViewHelper,
        private readonly CourseSettingPolicyManager $courseSettingPolicyManager,
    ) {}

    #[Route('/list', name: 'platform_config_list', methods: ['GET'])]
    public function list(
        SettingsManager $settingsManager,
        AuthenticationConfigHelper $authenticationConfigHelper,
        McpAccessPolicy $mcpAccessPolicy,
        UrlGeneratorInterface $urlGenerator,
        PluginHelper $pluginHelper,
        ForcedLoginRedirectHelper $forcedLoginRedirectHelper,
        TicketProjectHelper $ticketProjectHelper,
        TeamsPluginConfigurationInterface $teamsPluginConfiguration,
        CasConfiguration $casConfiguration,
        Request $request,
        TwoFactorPolicy $twoFactorPolicy,
        TokenStorageInterface $tokens,
    ): Response {
        $requestSession = $request->getSession();
        $currentUser = $this->userHelper->getCurrent();
        $token = $tokens->getToken();
        $temporaryPassword = true === $currentUser?->mustChangePassword();
        $restrictedBootstrap = $temporaryPassword || ($currentUser instanceof User && null !== $token && $twoFactorPolicy->restricted($currentUser, $token));

        $enabledOAuthProviders = $authenticationConfigHelper->getEnabledOAuthProviders();

        // The escape hatch also drops force_as_login_method: otherwise the page would
        // still offer the provider button alone.
        $forcedLoginMethod = $forcedLoginRedirectHelper->isEscapeActive($request)
            ? null
            : $authenticationConfigHelper->getForcedLoginMethod();

        $casPortal = $casConfiguration->resolvePortal($request);
        $casEnabled = null !== $casPortal && null !== $casConfiguration->get($casPortal);
        if ('cas' === $forcedLoginMethod && !$casEnabled) {
            $forcedLoginMethod = null;
        }

        // A method with its own login route stays in the payload whatever is forced: the Vue store offers it on
        // that route only.
        $loginRoutes = $authenticationConfigHelper->getLoginRoutes();

        if ($forcedLoginMethod) {
            $enabledOAuthProviders = array_filter(
                $enabledOAuthProviders,
                static fn (string $providerName): bool => $providerName === $forcedLoginMethod
                    || \in_array($providerName, $loginRoutes, true),
                ARRAY_FILTER_USE_KEY
            );
        }

        $oauth2Providers = [];
        foreach ($enabledOAuthProviders as $providerName => $providerParams) {
            $oauth2Providers[] = [
                'name' => $providerName,
                'title' => $providerParams['title'] ?? ucwords($providerName),
                'url' => $urlGenerator->generate(\sprintf('chamilo.oauth2_%s_start', $providerName)),
            ];
        }

        $configuration = [
            'settings' => [],
            // Through the helper, so the payload cannot report the student view as active
            // after an administrator turned course.student_view_enabled off while a session
            // still carries the key. Keeps the string shape the Vue store compares against.
            'studentview' => $this->studentViewHelper->isActive() ? 'studentview' : 'teacherview',
            'plugins' => [],
            'visual_theme' => $this->themeHelper->getVisualTheme(),
            'page_backgrounds' => $this->themeHelper->getPageBackgroundUrls(),
            'oauth2_providers' => $oauth2Providers,
            'cas_auth' => $casEnabled && (\in_array($forcedLoginMethod, [null, 'cas'], true) || \in_array('cas', $loginRoutes, true))
                ? ['title' => 'CAS', 'url' => $urlGenerator->generate('chamilo.cas_start')]
                : null,
            'ldap_auth' => null,
            'forced_login_method' => $forcedLoginMethod,
            'login_routes' => (object) $loginRoutes,
        ];

        if ($requestSession->isStarted()) {
            $requestSession->save();
        }

        $ldapConfig = $authenticationConfigHelper->getLdapConfig();

        if ($ldapConfig['enabled'] && (\in_array($forcedLoginMethod, ['ldap', null], true) || \in_array('ldap', $loginRoutes, true))) {
            $configuration['ldap_auth'] = [
                'enabled' => true,
                'title' => $ldapConfig['title'],
            ];
        }

        $configuration['settings']['security.remember_me_days'] = $settingsManager->getSetting('security.remember_me_days', true);
        $configuration['settings']['registration.allow_registration'] = $settingsManager->getSetting('registration.allow_registration', true);
        $configuration['settings']['catalog.course_catalog_published'] = $settingsManager->getSetting('catalog.course_catalog_published', true);
        $configuration['settings']['catalog.hide_public_link'] = $settingsManager->getSetting('catalog.hide_public_link', true);
        $configuration['settings']['catalog.course_catalog_display_in_home'] = $settingsManager->getSetting('catalog.course_catalog_display_in_home', true);
        $configuration['settings']['catalog.only_show_course_from_selected_category'] = $settingsManager->getSetting('catalog.only_show_course_from_selected_category', true);
        $configuration['settings']['catalog.allow_students_to_browse_courses'] = $settingsManager->getSetting('catalog.allow_students_to_browse_courses', true);
        $configuration['settings']['catalog.allow_session_auto_subscription'] = $settingsManager->getSetting('catalog.allow_session_auto_subscription', true);
        $configuration['settings']['catalog.course_subscription_in_user_s_session'] = $settingsManager->getSetting('catalog.course_subscription_in_user_s_session', true);
        $configuration['settings']['catalog.course_catalog_settings'] = $this->decodeSetting($settingsManager->getSetting('catalog.course_catalog_settings', true));
        $configuration['settings']['catalog.session_catalog_settings'] = $this->decodeSetting($settingsManager->getSetting('catalog.session_catalog_settings', true));
        $configuration['settings']['course.hide_course_rating'] = $settingsManager->getSetting('course.hide_course_rating', true);
        $configuration['settings']['display.display_categories_on_homepage'] = $settingsManager->getSetting('display.display_categories_on_homepage', true);
        $configuration['settings']['admin.chamilo_latest_news'] = $settingsManager->getSetting('admin.chamilo_latest_news', true);
        $configuration['settings']['admin.automatic_update_checks'] = $settingsManager->getSetting('admin.automatic_update_checks', true);
        $configuration['settings']['admin.chamilo_support'] = $settingsManager->getSetting('admin.chamilo_support', true);
        $configuration['settings']['platform.session_admin_access_to_all_users_on_all_urls'] = $settingsManager->getSetting('platform.session_admin_access_to_all_users_on_all_urls', true);
        $configuration['settings']['profile.login_is_email'] = $settingsManager->getSetting('profile.login_is_email', true);
        $configuration['settings']['platform.timepicker_increment'] = (int) $settingsManager->getSetting('platform.timepicker_increment', true);
        $configuration['settings']['course.course_student_info'] = $this->decodeSetting($settingsManager->getSetting('course.course_student_info', true));
        $configuration['settings']['course.display_coursecode_in_courselist'] = $settingsManager->getSetting('course.display_coursecode_in_courselist', true);
        $configuration['settings']['course.display_teacher_in_courselist'] = $settingsManager->getSetting('course.display_teacher_in_courselist', true);
        $configuration['settings']['course.course_images_in_courses_list'] = $settingsManager->getSetting('course.course_images_in_courses_list', true);
        $configuration['settings']['course.enable_unsubscribe_button_on_my_course_page'] = $settingsManager->getSetting('course.enable_unsubscribe_button_on_my_course_page', true);
        $configuration['settings']['platform.institution_address'] = $settingsManager->getSetting('platform.institution_address', true);
        $configuration['settings']['platform.platform_logo_url'] = $settingsManager->getSetting('platform.platform_logo_url', true);
        $configuration['settings']['platform.disable_copy_paste'] = $settingsManager->getSetting('platform.disable_copy_paste', true);
        $configuration['settings']['platform.use_virtual_keyboard'] = $settingsManager->getSetting('platform.use_virtual_keyboard', true);
        $configuration['settings']['platform.use_custom_pages'] = $settingsManager->getSetting('platform.use_custom_pages', true);
        $configuration['settings']['editor.enabled_support_svg'] = $settingsManager->getSetting('editor.enabled_support_svg', true);

        $configuration['plugins']['buycourses'] = $this->getBuyCoursesFrontendConfig();
        $configuration['plugins']['dashboard'] = $this->getDashboardFrontendConfig();
        $configuration['plugins']['tour'] = $this->getTourFrontendConfig();
        $configuration['plugins']['searchcourse'] = $this->getSearchCourseFrontendConfig();
        $configuration['plugins']['rss'] = $this->getRssFrontendConfig();
        $configuration['plugins']['dictionary'] = $this->getDictionaryFrontendConfig();

        // A restricted password-change session may only receive the public configuration.
        if (!$restrictedBootstrap && $this->isGranted('ROLE_USER')) {
            $variables = [
                'platform.site_name',
                'platform.timezone',
                'platform.registered',
                'platform.donotlistcampus',
                'workflows.load_term_conditions_section',
                'workflows.session_subscription_requests_enabled',
                'platform.cookie_warning',
                'display.show_tabs',
                'catalog.show_courses_sessions',
                'admin.administrator_name',
                'admin.administrator_surname',
                'editor.enabled_mathjax',
                'editor.enabled_imgmap',
                'editor.translate_html',
                'editor.block_copy_paste_for_students',
                'editor.youtube_for_students',
                'editor.enabled_insertHtml',
                'editor.enable_iframe_inclusion',
                'editor.enable_uploadimage_editor',
                'editor.video_context_menu_hidden',
                'display.accessibility_font_resize',
                'display.enable_help_link',
                'registration.allow_terms_conditions',
                'agenda.allow_personal_agenda',
                'agenda.personal_calendar_show_sessions_occupation',
                'social.social_enable_messages_feedback',
                'social.disable_dislike_option',
                'skill.allow_skills_tool',
                'skill.allow_hr_skills_management',
                'gradebook.gradebook_enable_grade_model',
                'gradebook.gradebook_dependency',
                'course.course_validation',
                'course.student_view_enabled',
                'session.allow_edit_tool_visibility_in_session',
                'session.allow_session_course_copy_for_teachers',
                'session.limit_session_admin_role',
                'session.allow_session_admin_read_careers',
                'session.limit_session_admin_list_users',
                'workflows.redirect_index_to_url_for_logged_users',
                'language.platform_language',
                'language.language_by_resource',
                'language.language_priority_1',
                'language.language_priority_2',
                'language.language_priority_3',
                'language.language_priority_4',
                'profile.allow_social_map_fields',
                'forum.global_forums_course_id',
                'document.students_download_folders',
                'social.hide_social_groups_block',
                'course.show_course_duration',
                'attendance.attendance_allow_comments',
                'attendance.multilevel_grading',
                'attendance.enable_sign_attendance_sheet',
                'attendance.attendance_add_official_code',
                'exercise.allow_exercise_auto_launch',
                'document.access_url_specific_files',
                'catalog.show_courses_descriptions_in_catalog',
                'session.session_automatic_creation_user_id',
                'session.session_list_view_remaining_days',
                'profile.use_users_timezone',
                'display.show_tabs_per_role',
                'workflows.session_admin_user_subscription_search_extra_field_to_search',
                'session.user_session_display_mode',
                'course.resource_sequence_show_dependency_in_course_intro',
                'message.allow_message_tool',
                'lp.hide_scorm_export_link',
                'ai_helpers.enable_ai_helpers',
                'ai_helpers.course_analyser',
                'ai_helpers.student_success_self_service',
                'lp.hide_scorm_pdf_link',
                'display.table_default_row',
                'display.table_row_list',
                'social.allow_social_tool',
                'social.allow_students_to_create_groups_in_social',
                'chat.allow_global_chat',
                'chat.hide_chat_video',
                'survey.show_pending_survey_in_menu',
                'search.search_enabled',
                'search.search_prefilter_prefix',
                'search.search_show_unlinked_results',
                'certificate.allow_general_certificate',
                'language.show_different_course_language',
                'workflows.allow_users_to_create_courses',
                'workflows.teacher_can_select_course_template',
                'work.allow_only_one_assignment_per_user',
                'work.add_fullname_in_file_download',
                'work.block_assignment_score_edition',
                'work.block_assignment_edition',
                'work.block_assignment_add_documents',
                'work.allow_redirect_to_main_page_after_work_upload',
                'course.course_creation_form_hide_course_code',
                'course.course_creation_form_set_course_category_mandatory',
                'display.hide_logout_button',
                'document.documents_hide_download_icon',
                'platform.allow_my_files',
                'document.users_copy_files',
                'agenda.allow_careers_in_global_agenda',
                'display.display_categories_on_homepage',
                'security.hide_breadcrumb_if_not_allowed',
                'security.access_to_personal_file_for_all',
                'lp.show_invisible_lp_in_course_home',
                'lp.lp_start_and_end_date_visible_in_student_view',
                'lp.lp_allow_export_to_students',
                'course.enable_tool_introduction',
                'course.show_toolshortcuts',
                'work.my_courses_show_pending_work',
                'exercise.my_courses_show_pending_exercise_attempts',
                'certificate.allow_public_certificates',
                'certificate.allow_certificates_search',
                'certificate.transcript_enabled',
            ];

            foreach ($variables as $variable) {
                $configuration['settings'][$variable] = $settingsManager->getSetting($variable, true);
            }

            $configuration['settings']['platform.push_notification_settings'] = $this->getPublicPushNotificationSettings(
                $settingsManager->getSetting('platform.push_notification_settings', true)
            );

            $user = $this->userHelper->getCurrent();

            $configuration['settings']['security.oauth_server_enabled'] = $settingsManager->getSetting(
                'security.oauth_server_enabled',
                true,
            );
            $configuration['settings']['security.mcp_access_allowed'] = $mcpAccessPolicy->canUse($user);

            $configuration['settings']['ticket.show_link_ticket_notification'] = $settingsManager->getSetting(
                'ticket.show_link_ticket_notification'
            );
            // Like the legacy header, the ticket icon is only offered to users allowed in the
            // default project (1) by ticket.ticket_project_user_roles.
            $configuration['settings']['ticket.user_allowed_in_default_project'] = $ticketProjectHelper->userIsAllowInProject(1);

            // Expose only feature availability. Microsoft credentials stay server-side.
            $teamsEnabled = $teamsPluginConfiguration->isEnabled();
            $configuration['plugins']['teams'] = [
                'enabled' => $teamsEnabled,
                'personalEnabled' => $teamsEnabled && $teamsPluginConfiguration->isPersonalConferenceEnabled(),
                'globalEnabled' => $teamsEnabled && $teamsPluginConfiguration->isGlobalConferenceEnabled(),
            ];

            $configuration['plugins']['bbb'] = [
                'show_global_conference_link' => Bbb::showGlobalConferenceLink([
                    'username' => $user->getUserIdentifier(),
                    'status' => $user->getStatus(),
                ]),
                'listingURL' => (new Bbb('', '', true, $user->getId()))->getListingUrl(),
            ];

            $configuration['plugins']['onlyoffice'] = $this->getOnlyofficeFrontendConfig();
            $configuration['plugins']['extauthchamilologoutbuttonbehaviour'] = [
                'enabled' => $pluginHelper->isPluginEnabled('ExtAuthChamiloLogoutButtonBehaviour'),
            ];
            $configuration['plugins']['justification'] = [
                'enabled' => $pluginHelper->isPluginEnabled('Justification'),
            ];
            $configuration['plugins']['courselegal'] = [
                'enabled' => $pluginHelper->isPluginEnabled('CourseLegal'),
            ];
        } else {
            $configuration['settings']['security.allow_captcha'] = $settingsManager->getSetting('security.allow_captcha', true);
        }

        $response = new JsonResponse($configuration);
        if ($restrictedBootstrap) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    #[Route('/list/course_settings', name: 'course_settings_list', methods: ['GET'])]
    public function courseSettingsList(
        SettingsCourseManager $courseSettingsManager,
        CourseRepository $courseRepository,
        EntityManagerInterface $entityManager,
        AiFeatureAccessHelper $aiFeatureAccessHelper,
        Request $request
    ): JsonResponse {
        $courseId = $request->query->get('cid');
        if (!$courseId) {
            return new JsonResponse(['error' => 'Course ID is required'], Response::HTTP_BAD_REQUEST);
        }

        $course = $courseRepository->find($courseId);
        if (!$course) {
            return new JsonResponse(['error' => 'Course not found'], Response::HTTP_NOT_FOUND);
        }

        $courseId = (int) $course->getId();
        $courseSettingsManager->setCourse($course);
        $settings = [
            'show_course_in_user_language' => $courseSettingsManager->getCourseSettingValue('show_course_in_user_language'),
            'allow_user_edit_agenda' => $courseSettingsManager->getCourseSettingValue('allow_user_edit_agenda'),
            'enable_document_auto_launch' => $courseSettingsManager->getCourseSettingValue('enable_document_auto_launch'),
            'enable_exercise_auto_launch' => $courseSettingsManager->getCourseSettingValue('enable_exercise_auto_launch'),
            'enable_lp_auto_launch' => $courseSettingsManager->getCourseSettingValue('enable_lp_auto_launch'),
            'enable_forum_auto_launch' => $courseSettingsManager->getCourseSettingValue('enable_forum_auto_launch'),
            'display_info_advance_inside_homecourse' => $courseSettingsManager->getCourseSettingValue('display_info_advance_inside_homecourse'),
            'student_validate_own_attendance' => $courseSettingsManager->getCourseSettingValue('student_validate_own_attendance'),
            'introduction_position' => $courseSettingsManager->getCourseSettingValue('introduction_position') ?: 'above',
        ];

        $aiSettings = [
            'learning_path_generator',
            'exercise_generator',
            'open_answers_grader',
            'tutor_chatbot',
            'task_grader',
            'content_analyser',
            'image_generator',
            'glossary_terms_generator',
            'video_generator',
            'course_analyser',
            'student_success_self_service',
        ];

        $settingsByCategory = [
            'ai_helpers' => [],
        ];

        foreach ($aiSettings as $variable) {
            $value = 'false';

            if ($aiFeatureAccessHelper->isFeatureConfigurableForCourse($variable, $courseId)) {
                $value = $this->getCourseSettingValueByCategory(
                    $entityManager,
                    $courseId,
                    $variable,
                    'ai_helpers'
                ) ?? 'false';
            }

            $settingsByCategory['ai_helpers'][$variable] = $value;

            // Backward compatibility for current frontend calls.
            $settings[$variable] = $value;
            $settings['ai_helpers.'.$variable] = $value;
        }

        // Backward compatibility with the previous frontend typo/name.
        $settings['content_analyzer'] = $settingsByCategory['ai_helpers']['content_analyser'] ?? null;

        return new JsonResponse([
            'settings' => $settings,
            'settings_by_category' => $settingsByCategory,
        ]);
    }

    private function getCourseSettingValueByCategory(
        EntityManagerInterface $entityManager,
        int $courseId,
        string $variable,
        string $category
    ): ?string {
        $repository = $entityManager->getRepository(CCourseSetting::class);

        /** @var CCourseSetting|null $categorized */
        $categorized = $repository->findOneBy([
            'cId' => $courseId,
            'variable' => $variable,
            'category' => $category,
        ]);

        if ($categorized instanceof CCourseSetting) {
            return (string) $this->courseSettingPolicyManager->effectiveValue($variable, $categorized->getValue(), null, $category);
        }

        /**
         * Temporary compatibility with legacy rows created without category.
         * New writes should use the category.
         */
        /** @var CCourseSetting|null $legacyNullCategory */
        $legacyNullCategory = $repository->findOneBy([
            'cId' => $courseId,
            'variable' => $variable,
            'category' => null,
        ]);

        if ($legacyNullCategory instanceof CCourseSetting) {
            return (string) $this->courseSettingPolicyManager->effectiveValue($variable, $legacyNullCategory->getValue(), null, $category);
        }

        /** @var CCourseSetting|null $legacyEmptyCategory */
        $legacyEmptyCategory = $repository->findOneBy([
            'cId' => $courseId,
            'variable' => $variable,
            'category' => '',
        ]);

        if ($legacyEmptyCategory instanceof CCourseSetting) {
            return (string) $this->courseSettingPolicyManager->effectiveValue($variable, $legacyEmptyCategory->getValue(), null, $category);
        }

        $value = $this->courseSettingPolicyManager->effectiveValue($variable, null, null, $category);

        return null === $value ? null : (string) $value;
    }

    /**
     * Decodes a setting stored as a JSON string or native array.
     * Returns the string 'false' unchanged (used as a sentinel by the settings system).
     */
    /**
     * Only the values the browser needs to subscribe: the Gotify token and the VAPID private key stay on the server.
     */
    private function getPublicPushNotificationSettings(mixed $setting): string
    {
        $decoded = \is_string($setting) ? json_decode($setting, true) : null;

        if (!\is_array($decoded)) {
            return '';
        }

        return (string) json_encode([
            'enabled' => (bool) ($decoded['enabled'] ?? false),
            'vapid_public_key' => (string) ($decoded['vapid_public_key'] ?? ''),
        ]);
    }

    private function decodeSetting(mixed $setting): mixed
    {
        if ('false' === $setting) {
            return 'false';
        }

        if (\is_array($setting)) {
            return $setting;
        }

        if (\is_string($setting)) {
            $json = json_decode($setting, true);

            if (\is_array($json)) {
                return $json;
            }
        }

        return [];
    }

    private function getDashboardFrontendConfig(): array
    {
        if (!$this->loadLegacyPluginClass('Dashboard/src/DashboardPlugin.php')
            || !class_exists('DashboardPlugin')
        ) {
            return ['enabled' => false];
        }

        $plugin = DashboardPlugin::create();
        $enabled = $plugin->isEnabled();

        return [
            'enabled' => $enabled,
            'title' => $enabled ? $plugin->get_title() : '',
            'adminPath' => '/plugin/Dashboard/admin.php',
        ];
    }

    private function getSearchCourseFrontendConfig(): array
    {
        if (!$this->loadLegacyPluginClass('SearchCourse/lib/search_course_plugin.class.php')
            || !class_exists('SearchCoursePlugin')
        ) {
            return ['enabled' => false];
        }

        $plugin = SearchCoursePlugin::create();
        $enabled = $plugin->isEnabled();

        return [
            'enabled' => $enabled,
            'title' => $enabled ? $plugin->get_title() : '',
            'indexPath' => '/plugin/SearchCourse/index.php',
        ];
    }

    private function getRssFrontendConfig(): array
    {
        if (!$this->loadLegacyPluginClass('Rss/lib/rss_plugin.class.php')
            || !class_exists('RssPlugin')
        ) {
            return ['enabled' => false];
        }

        $plugin = RssPlugin::create();
        $enabled = $plugin->isEnabled();

        return [
            'enabled' => $enabled,
            'title' => $enabled ? $plugin->get_title() : '',
            'indexPath' => '/plugin/Rss/index.php',
        ];
    }

    private function getDictionaryFrontendConfig(): array
    {
        if (!$this->loadLegacyPluginClass('Dictionary/DictionaryPlugin.php')
            || !class_exists('DictionaryPlugin')
        ) {
            return ['enabled' => false];
        }

        $plugin = DictionaryPlugin::create();
        $enabled = $plugin->isEnabled();

        return [
            'enabled' => $enabled,
            'title' => $enabled ? $plugin->get_title() : '',
            'indexPath' => '/plugin/Dictionary/index.php',
        ];
    }

    private function loadLegacyPluginClass(string $relativePath): bool
    {
        $filePath = \dirname(__DIR__, 3).'/public/plugin/'.$relativePath;

        if (!is_file($filePath)) {
            return false;
        }

        require_once $filePath;

        return true;
    }

    private function getOnlyofficeFrontendConfig(): array
    {
        $onlyoffice = OnlyofficePlugin::create();
        $enabled = $onlyoffice->isEnabled();
        $documentServerUrl = (string) ($onlyoffice->get('document_server_url') ?? '');
        $jwtSecret = (string) ($onlyoffice->get('jwt_secret') ?? '');
        $demoData = $onlyoffice->get('onlyoffice_connect_demo_data');

        $demoEnabled = false;

        if (\is_string($demoData) && '' !== trim($demoData)) {
            $decodedDemo = json_decode($demoData, true);
            if (\is_array($decodedDemo)) {
                $demoEnabled = !empty($decodedDemo['enabled']);
            }
        } elseif (\is_array($demoData)) {
            $demoEnabled = !empty($demoData['enabled']);
        }

        $configured = $demoEnabled || (
            '' !== trim($documentServerUrl)
                && '' !== trim($jwtSecret)
        );

        return [
            'enabled' => $enabled,
            'configured' => $configured,
            'editorPath' => '/plugin/Onlyoffice/editor.php',
        ];
    }

    private function getTourFrontendConfig(): array
    {
        $tour = Tour::create();
        $enabled = $tour->isEnabled();

        $config = [
            'enabled' => $enabled,
        ];

        if ($enabled) {
            $theme = trim((string) ($tour->get('theme') ?? ''));
            $themeCssPath = null;

            if ('' !== $theme) {
                $themeCssPath = '/plugin/Tour/intro.js/introjs-'.$theme.'.css';
            }

            $config['showTour'] = $tour->get('show_tour');
            $config['theme'] = $theme;
            $config['introCss'] = '/plugin/Tour/intro.js/introjs.min.css';
            $config['introThemeCss'] = $themeCssPath;
            $config['introJs'] = '/plugin/Tour/intro.js/intro.min.js';
            $config['stepsAjax'] = '/plugin/Tour/ajax/steps.ajax.php';
            $config['saveAjax'] = '/plugin/Tour/ajax/save.ajax.php';
        }

        return $config;
    }

    private function getBuyCoursesFrontendConfig(): array
    {
        $buyCourses = BuyCoursesPlugin::create();
        $enabled = $buyCourses->isEnabled();

        $config = [
            'enabled' => $enabled,
        ];

        if ($enabled) {
            $showMainMenuTab = $buyCourses->get('show_main_menu_tab');
            $publicMainMenuTab = $buyCourses->get('public_main_menu_tab');
            $allowAnonymousUsers = $buyCourses->get('unregistered_users_enable');

            $config['showMainMenuTab'] = $showMainMenuTab;
            $config['publicMainMenuTab'] = $publicMainMenuTab;
            $config['allowAnonymousUsers'] = $allowAnonymousUsers;
            $config['visibleForAuthenticatedUsers'] = $showMainMenuTab;
            $config['visibleForAnonymousUsers'] = $showMainMenuTab && $publicMainMenuTab;
            $config['indexPath'] = '/plugin/BuyCourses/index.php';
        }

        return $config;
    }
}
