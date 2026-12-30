<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use AppPlugin;
use Chamilo\CoreBundle\Controller\BaseController;
use Chamilo\CoreBundle\Entity\Page;
use Chamilo\CoreBundle\Entity\PageCategory;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\AdminBlockDisplayedEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\NotificationEventAdministrationAccess;
use Chamilo\CoreBundle\Helpers\PluginHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Installer\InstallerGate;
use Chamilo\CoreBundle\Installer\MigrationHistoryRecorder;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\PageCategoryRepository;
use Chamilo\CoreBundle\Repository\PageRepository;
use Chamilo\CoreBundle\Repository\PluginRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\ContactCategoryVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\GdprAdministrationVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\SecurityReportVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillLevelAdministrationVoter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Plugin;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const FILTER_VALIDATE_BOOL;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
#[Route('/admin/index', name: 'admin_index_blocks')]
class IndexBlocksController extends BaseController
{
    private bool $isAdmin = false;
    private bool $isGlobalAdmin = false;
    private bool $isSessionAdmin = false;
    private bool $isLdapActive;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly SettingsManager $settingsManager,
        private readonly PageRepository $pageRepository,
        private readonly PageCategoryRepository $pageCategoryRepository,
        private readonly SerializerInterface $serializer,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly PluginRepository $pluginRepository,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScope,
        private readonly AccessUrlRepository $accessUrlRepository,
        AuthenticationConfigHelper $authConfigHelper,
        private readonly MigrationHistoryRecorder $migrationHistoryRecorder,
        #[Autowire(service: 'chamilo.admin_index_blocks')]
        private readonly CacheInterface $adminIndexBlocksCache,
        private readonly UserHelper $userHelper,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly PluginHelper $pluginHelper,
    ) {
        $this->isLdapActive = $authConfigHelper->getLdapConfig()['enabled'];
    }

    public function __invoke(Request $request): JsonResponse
    {
        $this->isAdmin = $this->isGranted('ROLE_ADMIN');
        $this->isGlobalAdmin = $this->isGranted('ROLE_GLOBAL_ADMIN');
        $this->isSessionAdmin = $this->isGranted('ROLE_SESSION_MANAGER');

        // Cached per user (not per role bucket): simplest way to guarantee one admin
        // can never see another admin's cached response, and it's what actually serves
        // the goal here — the same admin reloading/navigating back to this page
        // repeatedly. Locale stays in the key too, since a viewer switching their own
        // UI language mid-session would otherwise see their own stale-language cache
        // for up to 120 s. Saving settings clears this cache (SettingsController); other
        // changes made elsewhere (e.g. plugins) can take up to 120 s to appear here.
        $accessUrlId = $this->accessUrlHelper->getCurrent()?->getId() ?? 0;
        $userId = $this->userHelper->getCurrent()?->getId() ?? 0;
        $cacheKey = \sprintf(
            'admin_index_blocks_%d_%d_%s',
            $accessUrlId,
            $userId,
            $request->getLocale()
        );

        $json = $this->adminIndexBlocksCache->get($cacheKey, function (ItemInterface $item): array {
            $item->expiresAfter(120);

            return $this->buildBlocks();
        });

        return $this->json($json);
    }

    private function buildBlocks(): array
    {
        $json = [];

        $adminBlockEvent = new AdminBlockDisplayedEvent($json, AbstractEvent::TYPE_PRE);

        $this->eventDispatcher->dispatch($adminBlockEvent, Events::ADMIN_BLOCK_DISPLAYED);

        $json = $adminBlockEvent->getData();

        $json['users'] = [
            'id' => 'block-admin-users',
            'searchUrl' => '/admin/user-list',
            'editable' => $this->isAdmin,
            'items' => $this->getItemsUsers(),
            'extraContent' => $this->getExtraContent('block-admin-users'),
        ];

        if ($this->isAdmin) {
            $json['courses'] = [
                'id' => 'block-admin-courses',
                'searchUrl' => '/admin/course-list',
                'editable' => true,
                'items' => $this->getItemsCourses(),
                'extraContent' => $this->getExtraContent('block-admin-courses'),
            ];

            $json['rooms'] = [
                'id' => 'block-admin-rooms',
                'editable' => false,
                'items' => $this->getItemsRooms(),
            ];

            $json['platform'] = [
                'id' => 'block-admin-platform',
                'searchUrl' => $this->generateUrl('chamilo_platform_settings_search'),
                'editable' => true,
                'items' => $this->getItemsPlatform(),
                'extraContent' => $this->getExtraContent('block-admin-platform'),
            ];

            $json['tracking'] = [
                'id' => 'block-admin-tracking',
                'editable' => false,
                'items' => $this->getItemsTracking(),
                'extraContent' => $this->getExtraContent('block-admin-tracking'),
            ];

            /* Settings */
            $json['settings'] = [
                'id' => 'block-admin-settings',
                'editable' => false,
                'items' => $this->getItemsSettings(),
                'extraContent' => $this->getExtraContent('block-admin-settings'),
            ];

            // Skills
            if ('true' === $this->settingsManager->getSetting('skill.allow_skills_tool')) {
                $json['skills'] = [
                    'id' => 'block-admin-skills',
                    'editable' => false,
                    'items' => $this->getItemsSkills(),
                    'extraContent' => $this->getExtraContent('block-admin-skills'),
                ];
            }

            if (\in_array($this->settingsManager->getSetting('gradebook.gradebook_dependency', true), ['true', true], true)) {
                $json['gradebook'] = [
                    'id' => 'block-admin-gradebook',
                    'editable' => false,
                    'items' => $this->getItemsGradebook(),
                    'extraContent' => $this->getExtraContent('block-admin-gradebook'),
                ];
            }

            // Data protection
            if ('true' !== $this->settingsManager->getSetting('privacy.disable_gdpr')) {
                $json['data_privacy'] = [
                    'id' => 'block-admin-privacy',
                    'editable' => false,
                    'items' => $this->getItemsPrivacy(),
                    'extraContent' => $this->getExtraContent('block-admin-privacy'),
                ];
            }

            $json['security'] = [
                'id' => 'block-admin-security',
                'editable' => false,
                'items' => $this->getItemsSecurity(),
                'extraContent' => $this->getExtraContent('block-admin-security'),
            ];

            /* Chamilo.org */
            $json['chamilo'] = [
                'id' => 'block-admin-chamilo',
                'editable' => false,
                'items' => $this->getItemsChamilo(),
                'extraContent' => $this->getExtraContent('block-admin-chamilo'),
            ];

            $json['plugins'] = [
                'id' => 'block-admin-plugins',
                'editable' => false,
                'items' => $this->getItemsPlugins(),
            ];

            /* Health check */
            $json['health_check'] = [
                'id' => 'block-admin-health-check',
                'editable' => false,
                'items' => $this->getItemsHealthCheck(),
            ];
        }

        /* Sessions */
        $json['sessions'] = [
            'id' => 'block-admin-sessions',
            'searchUrl' => '/admin/session-list',
            'editable' => $this->isAdmin,
            'items' => $this->getItemsSessions(),
            'extraContent' => $this->getExtraContent('block-admin-sessions'),
        ];

        $adminBlockEvent = new AdminBlockDisplayedEvent($json, AbstractEvent::TYPE_POST);

        $this->eventDispatcher->dispatch($adminBlockEvent, Events::ADMIN_BLOCK_DISPLAYED);

        return $adminBlockEvent->getData();
    }

    private function getItemsSecurity(): array
    {
        $items = [
            [
                'class' => 'item-security-open-badges3',
                'route' => ['name' => 'AdminOpenBadge3'],
                'label' => $this->translator->trans('Open Badges 3.0'),
            ],
            [
                'class' => 'item-security-antivirus',
                'route' => ['name' => 'AdminAntivirusScans'],
                'label' => $this->translator->trans('Antivirus scan report'),
            ],
            [
                'class' => 'item-security-activities-audit',
                'url' => '/admin/activities-audit',
                'label' => $this->translator->trans('Activities audit'),
            ],
            [
                'class' => 'item-security-login-attempts',
                'route' => ['name' => 'AdminLoginAttempts'],
                'label' => $this->translator->trans('Login attempts'),
            ],
            [
                'class' => 'item-security-simple-ids',
                'route' => ['name' => 'AdminSimpleIds'],
                'label' => $this->translator->trans('Simple IDS'),
            ],
            [
                'class' => 'item-security-password-strength',
                'route' => ['name' => 'AdminPasswordStrength'],
                'label' => $this->translator->trans('Password strength checker'),
            ],
            [
                'class' => 'item-security-file-integrity',
                'route' => ['name' => 'AdminFileIntegrity'],
                'label' => $this->translator->trans('File integrity'),
            ],
        ];
        if (!$this->isGranted(SecurityReportVoter::VIEW)) {
            $items = array_values(array_filter($items, static fn (array $item): bool => !\in_array($item['class'], ['item-security-login-attempts', 'item-security-simple-ids', 'item-security-file-integrity'], true)));
        }

        return $items;
    }

    private function getItemsUsers(): array
    {
        $items = [];
        $items[] = [
            'class' => 'item-user-list',
            'route' => ['name' => 'AdminUserList'],
            'label' => $this->translator->trans('User list'),
        ];
        $items[] = [
            'class' => 'item-user-add',
            'route' => ['name' => 'AdminUserAdd'],
            'label' => $this->translator->trans('Add a user'),
        ];

        if ($this->isAdmin) {
            $items[] = [
                'class' => 'item-user-export',
                'route' => ['name' => 'AdminUserExport'],
                'label' => $this->translator->trans('Export users list'),
            ];
            $items[] = [
                'class' => 'item-user-import',
                'route' => ['name' => 'AdminUserImport'],
                'label' => $this->translator->trans('Import users list'),
            ];
            $items[] = [
                'class' => 'item-user-import-update',
                'route' => ['name' => 'AdminUserUpdateImport'],
                'label' => $this->translator->trans('Edit users list'),
            ];
            $items[] = [
                'class' => 'item-user-import-anonymize',
                'route' => ['name' => 'AdminUserAnonymizeImport'],
                'label' => $this->translator->trans('Anonymise users list'),
            ];

            if ($this->isLdapActive) {
                $items[] = [
                    'class' => 'item-user-ldap-list',
                    'route' => ['name' => 'AdminPlatformLdapImport'],
                    'label' => $this->translator->trans('Import LDAP users into the platform'),
                ];
            }

            $items[] = [
                'class' => 'item-user-field',
                'route' => ['name' => 'AdminUserExtraFields'],
                'label' => $this->translator->trans('Profiling'),
            ];
            $items[] = [
                'class' => 'item-user-groups',
                'route' => ['name' => 'AdminUsergroupList'],
                'label' => $this->translator->trans('Classes'),
            ];

            if (\in_array($this->settingsManager->getSetting('admin.show_link_request_hrm_user', true), ['true', true], true)) {
                $items[] = [
                    'class' => 'item-user-linking-requests',
                    'route' => ['name' => 'AdminStudentLinkingRequests'],
                    'label' => $this->translator->trans('Student linking requests'),
                ];
            }
        } else {
            $items[] = [
                'class' => 'item-user-import',
                'route' => ['name' => 'AdminUserImport'],
                'label' => $this->translator->trans('Import users list'),
            ];

            if ('true' === $this->settingsManager->getSetting('session.limit_session_admin_role')) {
                // Matched by 'class', not 'url': both surviving items ('item-user-list',
                // 'item-user-add') are route-based (no 'url' key at all), so matching on
                // 'url' silently dropped them both here.
                $items = array_filter($items, function (array $item) {
                    $classes = [
                        'item-user-list',
                        'item-user-add',
                    ];

                    return \in_array($item['class'], $classes, true);
                });
            }

            if ('true' === $this->settingsManager->getSetting('session.limit_session_admin_list_users')) {
                $items = array_filter($items, function (array $item): bool {
                    $classes = [
                        'item-user-list',
                    ];

                    return !\in_array($item['class'], $classes, true);
                });
            }

            if ('true' === $this->settingsManager->getSetting('session.allow_session_admin_extra_access')) {
                $items[] = [
                    'class' => 'item-user-import-update',
                    'route' => ['name' => 'AdminUserUpdateImport'],
                    'label' => $this->translator->trans('Edit users list'),
                ];
            }
        }

        return array_values($items);
    }

    private function getExtraContent(string $title): ?array
    {
        /** @var Page|null $page */
        $page = $this->pageRepository->findOneBy(['title' => $title]);

        $pageJsonld = $this->serializer->serialize($page, 'jsonld', ['groups' => ['adminblock:read']]);
        $pageArray = json_decode($pageJsonld, true);

        if ($page) {
            return $pageArray;
        }

        /** @var PageCategory $category */
        $category = $this->pageCategoryRepository->findOneBy(['title' => $title]);
        $categoryJsonld = $this->serializer->serialize($category, 'jsonld', ['groups' => ['page:read']]);
        $categoryArray = json_decode($categoryJsonld, true);

        if (empty($categoryArray)) {
            return [];
        }

        return [
            'category' => $categoryArray['@id'],
        ];
    }

    private function getItemsCourses(): array
    {
        $items = [];
        $items[] = [
            'class' => 'item-course-list',
            'route' => ['name' => 'AdminCourseList'],
            'label' => $this->translator->trans('Course list'),
        ];
        $items[] = [
            'class' => 'item-course-add',
            'route' => ['name' => 'AdminCourseAdd'],
            'label' => $this->translator->trans('Add course'),
        ];

        if ('true' === $this->settingsManager->getSetting('course.course_validation')) {
            $items[] = [
                'class' => 'item-course-request',
                'url' => '/admin/course-requests/pending',
                'label' => $this->translator->trans('Review incoming course requests'),
            ];
            $items[] = [
                'class' => 'item-course-request-accepted',
                'url' => '/admin/course-requests/accepted',
                'label' => $this->translator->trans('Accepted course requests'),
            ];
            $items[] = [
                'class' => 'item-course-request-rejected',
                'url' => '/admin/course-requests/rejected',
                'label' => $this->translator->trans('Rejected course requests'),
            ];
        }

        $items[] = [
            'class' => 'item-course-export',
            'route' => ['name' => 'AdminCourseExport'],
            'label' => $this->translator->trans('Export courses'),
        ];
        $items[] = [
            'class' => 'item-course-import',
            'route' => ['name' => 'AdminCourseImport'],
            'label' => $this->translator->trans('Import courses list'),
        ];
        $items[] = [
            'class' => 'item-course-category',
            'url' => '/admin/course-categories',
            'label' => $this->translator->trans('Course categories'),
        ];
        $items[] = [
            'class' => 'item-course-subscription',
            'url' => '/admin/course-enrollment',
            'label' => $this->translator->trans('Add a user to a course'),
        ];
        $items[] = [
            'class' => 'item-course-subscription-import',
            'url' => '/admin/course-user-import',
            'label' => $this->translator->trans('Import users list'),
        ];
        // $items[] = [
        //    'url'=>'course_intro_pdf_import.php',
        //    'label' => $this->translator->$this->trans('Import PDF introductions into courses'),
        // ];

        if ('true' === $this->settingsManager->getSetting('gradebook.gradebook_enable_grade_model')) {
            $items[] = [
                'class' => 'item-grade-model',
                'url' => '/admin/grade-models',
                'label' => $this->translator->trans('Grading model'),
            ];
        }

        if ($this->isLdapActive) {
            $items[] = [
                'class' => 'item-course-subscription-ldap',
                'route' => ['name' => 'AdminCourseLdapImport'],
                'label' => $this->translator->trans('Import LDAP users into a course'),
            ];
        }

        $items[] = [
            'class' => 'item-course-field',
            'route' => ['name' => 'AdminCourseExtraFields'],
            'label' => $this->translator->trans('Manage extra fields for courses'),
        ];
        $items[] = [
            'class' => 'item-question-bank',
            'route' => ['name' => 'AdminQuestionBank'],
            'label' => $this->translator->trans('Questions'),
        ];
        if ($this->isGlobalAdmin) {
            $items[] = [
                'class' => 'item-resource-sequence',
                'route' => ['name' => 'AdminCourseResourceSequence'],
                'label' => $this->translator->trans('Resources sequencing'),
            ];
        }

        return $items;
    }

    private function getItemsPlatform(): array
    {
        $items = [];
        $items[] = [
            'class' => 'item-setting-list',
            'url' => $this->generateUrl('admin_settings'),
            'label' => $this->translator->trans('Configuration settings'),
        ];
        $items[] = [
            'class' => 'item-language-list',
            'route' => ['name' => 'AdminLanguages'],
            'label' => $this->translator->trans('Languages'),
        ];
        $items[] = [
            'class' => 'item-plugin-list',
            'route' => ['name' => 'AdminManagePlugins'],
            'label' => $this->translator->trans('Plugins'),
        ];
        $items[] = [
            'class' => 'item-region-list',
            'route' => ['name' => 'AdminPluginRegions'],
            'label' => $this->translator->trans('Regions'),
        ];
        $items[] = [
            'class' => 'item-global-announcement',
            'route' => ['name' => 'AdminSystemAnnouncements'],
            'label' => $this->translator->trans('Portal news'),
        ];
        $items[] = [
            'class' => 'item-global-agenda',
            'route' => ['name' => 'CCalendarEventList', 'query' => ['type' => 'global', 'admin_origin' => 'platform']],
            'label' => $this->translator->trans('Global agenda'),
        ];
        // Disabled until it is reemplemented to work with Chamilo 2
        /*
        $items[] = [
            'class' => 'item-agenda-reminders',
            'url' => '/main/admin/import_course_agenda_reminders.php',
            'label' => $this->translator->trans('Import course events'),
        ];
        */
        $items[] = [
            'class' => 'item-pages-list',
            'route' => ['name' => 'PageList', 'query' => ['admin_origin' => 'platform']],
            'label' => $this->translator->trans('Pages'),
        ];
        /*
         * Disabled until differentiated with Pages, and reviewed - see GH#6404
        $items[] = [
            'class' => 'item-page-layouts',
            'route' => ['name' => 'PageLayoutList'],
            'label' => $this->translator->trans('Page layouts'),
        ];
        */
        $items[] = [
            'class' => 'item-registration-page',
            'url' => '/register?'.http_build_query(['create_intro_page' => 1]),
            'label' => $this->translator->trans('Setting the registration page'),
        ];
        if (api_get_configuration_value('chamilo_cms')) {
            $items[] = [
                'class' => 'item-cms',
                'url' => $this->accessUrlHelper->getRequestBaseUrl().'web/app_dev.php/administration/dashboard',
                'label' => $this->translator->trans('CMS'),
            ];
        }

        /* Event settings */

        if ($this->isGlobalAdmin) {
            $items[] = [
                'class' => 'item-field',
                'route' => ['name' => 'AdminExtraFieldDirectory'],
                'label' => $this->translator->trans('Extra fields'),
            ];
        }

        if ($this->isGlobalAdmin) {
            // The legacy "Configure multiple access URL" entry is intentionally not
            // listed here anymore: it's reachable from the button on the Multi URLs
            // dashboard itself (assets/vue/views/admin/MultiUrlList.vue), so this
            // panel only needs the one entry point into that feature.
            $items[] = [
                'class' => 'item-access-url',
                'route' => ['name' => 'AdminMultiUrlList'],
                'label' => $this->translator->trans('Multi URLs'),
            ];
        }

        if (filter_var($this->pluginHelper->getPluginSetting('dictionary', 'enable_plugin_dictionary'), FILTER_VALIDATE_BOOL)) {
            $items[] = [
                'class' => 'item-dictionary',
                'url' => $this->accessUrlHelper->getRequestBaseUrl().'plugin/Dictionary/terms.php',
                'label' => $this->translator->trans('Dictionary'),
            ];
        }

        if ('true' === $this->settingsManager->getSetting('registration.allow_terms_conditions', true)) {
            $items[] = [
                'class' => 'item-terms-and-conditions',
                'route' => ['name' => 'TermsConditionsList'],
                'label' => $this->translator->trans('Terms and Conditions'),
            ];
        }

        $items[] = [
            'class' => 'item-mail-template',
            'route' => ['name' => 'AdminMailTemplates'],
            'label' => $this->translator->trans('Mail templates'),
        ];

        if ('true' === $this->settingsManager->getSetting('platform.notification_event', true) && NotificationEventAdministrationAccess::canManage()) {
            $items[] = [
                'class' => 'item-notification-list',
                'route' => ['name' => 'AdminNotificationEvents'],
                'label' => $this->translator->trans('Notifications'),
            ];
        }

        $allowJustification = $this->pluginHelper->isPluginEnabled('justification');

        if ($allowJustification) {
            $items[] = [
                'class' => 'item-justification-list',
                'url' => $this->accessUrlHelper->getRequestBaseUrl().'plugin/Justification/list.php',
                'label' => $this->translator->trans('Justification'),
            ];
        }

        if ($this->isGranted(ContactCategoryVoter::MANAGE)) {
            $items[] = [
                'class' => 'item-contact-category-admin',
                'route' => ['name' => 'AdminContactCategories'],
                'label' => $this->translator->trans('Contact form categories'),
            ];
        }

        $items[] = [
            'class' => 'item-survey-template-admin',
            'route' => ['name' => 'SurveyTemplateList'],
            'label' => $this->translator->trans('Survey templates'),
        ];

        $items[] = [
            'class' => 'item-system-template-admin',
            'route' => ['name' => 'AdminSystemTemplates'],
            'label' => $this->translator->trans('System templates'),
        ];

        $items[] = [
            'class' => 'item-common-files-admin',
            'route' => ['name' => 'AdminCommonFiles'],
            'label' => $this->translator->trans('Common files'),
        ];

        return $items;
    }

    private function getItemsTracking(): array
    {
        $items = [];
        $items[] = [
            'class' => 'item-stats',
            'route' => ['name' => 'AdminStatistics'],
            'label' => $this->translator->trans('Global statistics'),
        ];
        $items[] = [
            'class' => 'item-reports-catalog',
            'route' => ['name' => 'AdminReportsCatalog'],
            'label' => $this->translator->trans('Reports catalog'),
        ];
        $items[] = [
            'class' => 'item-my-space',
            'route' => ['name' => 'GlobalReportingOverview'],
            'label' => $this->translator->trans('Learning analytics'),
        ];
        $items[] = [
            'class' => 'item-quarterly-report',
            'route' => ['name' => 'AdminStatistics', 'query' => ['report' => 'quarterly_report']],
            'label' => $this->translator->trans('Quarterly report'),
        ];
        $items[] = [
            'class' => 'item-teacher-time-report',
            'route' => ['name' => 'AdminTeacherTime'],
            'label' => $this->translator->trans('Teachers time report'),
        ];
        $items[] = [
            'class' => 'item-stats-report',
            'route' => ['name' => 'GlobalReportingCompany'],
            'label' => $this->translator->trans('Corporate report'),
        ];
        $items[] = [
            'class' => 'item-special-export',
            'url' => '/admin/special-exports',
            'label' => $this->translator->trans('Special exports'),
        ];
        $items[] = [
            'class' => 'item-ticket-system',
            'url' => '/tickets',
            'label' => $this->translator->trans('Tickets'),
        ];

        if ('true' === $this->settingsManager->getSetting('ticket.ticket_support_bot_enabled')) {
            $items[] = [
                'class' => 'item-support-bot',
                'route' => ['name' => 'SupportBotTreeList'],
                'label' => $this->translator->trans('Support bot'),
            ];
        }

        return $items;
    }

    private function getItemsSettings(): array
    {
        $items = [];
        $items[] = [
            'class' => 'item-cleanup-temp-uploads',
            'url' => '/admin/cleanup-temp-uploads',
            'label' => $this->translator->trans('Clean temporary files'),
        ];

        $items[] = [
            'class' => 'item-system-status',
            'route' => ['name' => 'AdminSystemStatus'],
            'label' => $this->translator->trans('System status'),
        ];
        $items[] = [
            'class' => 'item-system-update',
            'route' => ['name' => 'AdminSystemUpdate'],
            'label' => $this->translator->trans('System update'),
        ];

        if (is_dir($this->projectDir.'/tests/datafiller/')) {
            $items[] = [
                'class' => 'item-data-filler',
                'url' => '/main/admin/filler.php',
                'label' => $this->translator->trans('Data filler'),
            ];
        }

        if (is_dir($this->projectDir.'/tests/')) {
            $items[] = [
                'class' => 'item-email-tester',
                'url' => '/admin/email_tester',
                'label' => $this->translator->trans('E-mail tester'),
            ];
        }

        // Disabled until it is reemplemented to work with Chamilo 2
        /*
        $items[] = [
            'url' => '/main/session/cron_status.php',
            'label' => $this->translator->trans('Update session status'),
        ];
        */
        $items[] = [
            'class' => 'item-colors',
            'route' => ['name' => 'AdminConfigurationColors'],
            'label' => $this->translator->trans('Colors'),
        ];

        // These pages show the files of all the access URLs, see AdminController::denyAccessUnlessAllUrlsAdmin().
        $user = $this->userHelper->getCurrent();
        if (!$this->accessUrlHelper->isMultiple() || (null !== $user && $this->accessUrlScope->isUnrestricted($user))) {
            $items[] = [
                'class' => 'item-file-info',
                'url' => '/admin/files_info',
                'label' => $this->translator->trans('File info'),
            ];

            $items[] = [
                'class' => 'item-resources-info',
                'url' => '/admin/resources_info',
                'label' => $this->translator->trans('Resources by type'),
            ];
        }

        $items[] = [
            'class' => 'item-list-icons',
            'route' => ['name' => 'AdminListIcons'],
            'label' => $this->translator->trans('List icons'),
        ];

        return $items;
    }

    private function getItemsSkills(): array
    {
        $items = [];
        $items[] = [
            'class' => 'item-skill-wheel',
            'route' => ['name' => 'SkillWheel'],
            'label' => $this->translator->trans('Skills wheel'),
        ];
        if ($this->isGranted(SkillAdministrationVoter::WRITE)) {
            $items[] = [
                'class' => 'item-skill-import',
                'route' => ['name' => 'AdminSkillImport'],
                'label' => $this->translator->trans('Skills import'),
            ];
        }
        $items[] = [
            'class' => 'item-skill-list',
            'route' => ['name' => 'AdminSkillDefinitions'],
            'label' => $this->translator->trans('Manage skills'),
        ];
        if ($this->isGranted(SkillLevelAdministrationVoter::MANAGE)) {
            $items[] = [
                'class' => 'item-skill-level',
                'route' => ['name' => 'AdminSkillLevelAssignments'],
                'label' => $this->translator->trans('Manage skills levels'),
            ];
        }

        $items[] = [
            'class' => 'item-skill-ranking',
            'url' => '/skill/ranking',
            'label' => $this->translator->trans('Skills ranking'),
        ];
        $items[] = [
            'class' => 'item-skill-gradebook',
            'route' => ['name' => 'AdminSkillGradebooks'],
            'label' => $this->translator->trans('Skills and assessments'),
        ];

        /*$items[] = [
            'url' => '/main/skills/skill_badge.php',
            'label' => $this->translator->trans('Badges'),
        ];*/

        return $items;
    }

    private function getItemsGradebook(): array
    {
        $items = [];
        $items[] = [
            'class' => 'item-gradebook-list',
            'route' => ['name' => 'AdminGradebooks'],
            'label' => $this->translator->trans('List'),
        ];

        return $items;
    }

    private function getItemsPrivacy(): array
    {
        $items = [];
        if ($this->isGranted(GdprAdministrationVoter::VIEW)) {
            $items[] = [
                'class' => 'item-privacy-consent',
                'route' => ['name' => 'AdminGdprRequests'],
                'label' => $this->translator->trans('User list'),
            ];
        }
        if ($this->isGranted(GdprAdministrationVoter::SHARED)) {
            $items[] = [
                'class' => 'item-gdpr-parties',
                'route' => ['name' => 'ThirdPartyManager'],
                'label' => $this->translator->trans('Third parties (GDPR)'),
            ];
        }

        return $items;
    }

    private function getItemsChamilo(): array
    {
        $languageInterface = LanguageHelper::getRequestLocale();

        $items = [];
        $items[] = [
            'class' => 'item-software-homepage',
            'url' => 'https://chamilo.org/',
            'label' => $this->translator->trans('Chamilo homepage'),
        ];

        // Custom linking to user guides in the existing languages
        /*$guideLinks = [
            'french' => 'v/1.11.x-fr/',
            'spanish' => 'v/1.11.x-es/',
            'dutch' => 'v/1.11.x-nl/',
            'galician' => 'v/1.11.x-ga/',
        ];*/

        $guideLink = 'https://docs.chamilo.org/';

        /*if (!empty($guideLinks[$languageInterface])) {
            $guideLink .= $guideLinks[$languageInterface];
        }*/

        $items[] = [
            'class' => 'item-user-guides',
            'url' => $guideLink,
            'label' => $this->translator->trans('User guides'),
        ];
        $items[] = [
            'class' => 'item-forum',
            'url' => 'https://github.com/chamilo/chamilo-lms/discussions/',
            'label' => $this->translator->trans('Chamilo forum'),
        ];
        $items[] = [
            'class' => 'item-installation-guide',
            'url' => '/documentation/installation_guide.html',
            'label' => $this->translator->trans('Installation guide'),
        ];
        $items[] = [
            'class' => 'item-changelog',
            'url' => '/documentation/changelog.html',
            'label' => $this->translator->trans('Changes in last version'),
        ];
        $items[] = [
            'class' => 'item-credits',
            'url' => '/documentation/credits.html',
            'label' => $this->translator->trans('Contributors list'),
        ];
        $items[] = [
            'class' => 'item-security',
            'url' => '/documentation/security.html',
            'label' => $this->translator->trans('Security guide'),
        ];
        $items[] = [
            'class' => 'item-optimization',
            'url' => '/documentation/optimization.html',
            'label' => $this->translator->trans('Optimization guide'),
        ];
        /*
        $items[] = [
            'class' => 'item-extensions',
            'url' => 'https://chamilo.org/extensions',
            'label' => $this->translator->trans('Chamilo extensions'),
        ];
        */
        $items[] = [
            'class' => 'item-providers',
            'url' => 'https://chamilo.org/providers',
            'label' => $this->translator->trans('Chamilo official services providers'),
        ];

        return $items;
    }

    private function getItemsSessions(): array
    {
        $items = [];
        $items[] = [
            'class' => 'item-session-list',
            'url' => '/admin/session-list',
            'label' => $this->translator->trans('Training sessions list'),
        ];
        $items[] = [
            'class' => 'item-session-add',
            'url' => '/admin/session-add',
            'label' => $this->translator->trans('Add a training session'),
        ];
        $items[] = [
            'class' => 'item-session-category',
            'url' => '/admin/session-categories',
            'label' => $this->translator->trans('Sessions categories list'),
        ];
        $items[] = [
            'class' => 'item-session-import',
            'url' => '/admin/session-import',
            'label' => $this->translator->trans('Import sessions list'),
        ];
        $items[] = [
            'class' => 'item-session-import-hr',
            'url' => '/admin/session-hrm-import',
            'label' => $this->translator->trans('Import list of HR directors into sessions'),
        ];

        if ($this->isAdmin && $this->isLdapActive) {
            $items[] = [
                'class' => 'item-session-subscription-ldap-import',
                'route' => ['name' => 'AdminSessionLdapImport'],
                'label' => $this->translator->trans('Import LDAP users into a session'),
            ];
        }

        $items[] = [
            'class' => 'item-session-export',
            'url' => '/admin/session-export',
            'label' => $this->translator->trans('Export sessions list'),
        ];

        if ($this->isAdmin) {
            $items[] = [
                'class' => 'item-session-course-copy',
                'url' => '/admin/session-course-copy',
                'label' => $this->translator->trans('Copy from course in session to another session'),
            ];
            $items[] = [
                'class' => 'item-session-user-move',
                'url' => '/admin/session-results-move',
                'label' => $this->translator->trans('Move users results from base course to a session'),
            ];
        }

        if ($this->isAdmin) {
            $items[] = [
                'class' => 'item-session-field',
                'url' => '/admin/session-extra-fields',
                'label' => $this->translator->trans('Manage session fields'),
            ];
        }

        if ($this->isGlobalAdmin) {
            $items[] = [
                'class' => 'item-resource-sequence',
                'route' => ['name' => 'AdminSessionResourceSequence'],
                'label' => $this->translator->trans('Resources sequencing'),
            ];
        }

        $allowCareer = $this->settingsManager->getSetting('session.allow_session_admin_read_careers');

        if ($this->isAdmin || ('true' === $allowCareer && $this->isSessionAdmin)) {
            $items[] = [
                'class' => 'item-career-dashboard',
                'route' => ['name' => 'AdminCareerDashboard'],
                'label' => $this->translator->trans('Careers and promotions'),
            ];
            $items[] = [
                'class' => 'item-export-exercise-results',
                'url' => '/admin/exercise-results-export',
                'label' => $this->translator->trans('Export all results from an exercise'),
            ];
        }

        return $items;
    }

    private function getItemsPlugins(): array
    {
        $items = [];

        $accessUrl = $this->accessUrlHelper->getCurrent();
        $appPlugin = new AppPlugin();
        $plugins = $this->pluginRepository->getInstalledPlugins();

        foreach ($plugins as $plugin) {
            // getPluginInfo() might fail to build the plugin object; never assume 'obj' exists
            $pluginInfo = $appPlugin->getPluginInfo($plugin->getTitle());

            if (empty($pluginInfo)) {
                continue;
            }

            /** @var Plugin|null $objPlugin */
            $objPlugin = $pluginInfo['obj'] ?? null;

            if (!$objPlugin) {
                continue;
            }

            // Per-URL configuration
            $pluginInUrl = $plugin->getOrCreatePluginConfiguration($accessUrl);
            $configuration = $pluginInUrl->getConfiguration() ?: [];

            // Only show plugins that declare the admin menu region
            if (empty($configuration['regions'])
                || !\in_array('menu_administrator', $configuration['regions'], true)
            ) {
                continue;
            }

            // Build admin URL defensively (some plugins may throw when building URLs)
            try {
                $adminUrl = $objPlugin->getAdminUrl();
            } catch (Throwable $e) {
                error_log(\sprintf('[admin:index] Plugin "%s" getAdminUrl() failed: %s', $plugin->getTitle(), $e->getMessage()));

                continue;
            }

            // Label fallback to DB title if pluginInfo misses 'title'
            $label = (string) ($pluginInfo['title'] ?? $plugin->getTitle());

            $items[] = [
                'class' => 'item-plugin-'.strtolower($plugin->getTitle()),
                'url' => $adminUrl,
                'label' => $label,
            ];
        }

        return $items;
    }

    private function getItemsHealthCheck(): array
    {
        $items = [];

        // Check if dsn or email is defined :
        $mailDsn = $this->settingsManager->getSetting('mail.mailer_dsn', true);
        $mailSender = $this->settingsManager->getSetting('mail.mailer_from_email', true);
        $nameSender = $this->settingsManager->getSetting('mail.mailer_from_name', true);
        if ((empty($mailDsn) || 'null://null' == $mailDsn) || empty($mailSender) || empty($nameSender)) {
            $items[] = [
                'class' => 'item-health-check-mail-settings text-error',
                'url' => '/admin/settings/mail',
                'label' => $this->translator->trans('E-mail settings need to be configured'),
            ];
        } else {
            $items[] = [
                'class' => 'item-health-check-mail-settings text-success',
                'url' => '/admin/settings/mail',
                'label' => $this->translator->trans('E-mail settings are OK'),
            ];
        }

        // Multi-URL diagnostics link to global-administrator-only pages.
        if ($this->isGlobalAdmin) {
            if ($this->isInEveryActiveUrl()) {
                $items[] = [
                    'class' => 'item-health-check-admin-urls text-success',
                    'route' => ['name' => 'AccessUrlManage'],
                    'label' => $this->translator->trans('All URLs have at least one admin assigned'),
                ];
            } else {
                $items[] = [
                    'class' => 'item-health-check-admin-urls text-error',
                    'route' => ['name' => 'AccessUrlUsers'],
                    'label' => $this->translator->trans('At least one URL has no admin assigned'),
                ];
            }
        }

        // ---------------------------------------------------------------------
        // File permissions checks
        // ---------------------------------------------------------------------
        $projectDir = (string) $this->getParameter('kernel.project_dir');

        // Help links (optional but avoids null URLs)
        $securityGuideUrl = '/documentation/security.html';
        $optimizationGuideUrl = '/documentation/optimization.html';

        // .env should NOT be writable by the web server user
        $envPath = $projectDir.'/.env';
        $envIsWritable = is_file($envPath) && is_writable($envPath);

        $items[] = [
            'class' => 'item-health-check-env-perms '.($envIsWritable ? 'text-error' : 'text-success'),
            'url' => $securityGuideUrl,
            'label' => \sprintf(
                $this->translator->trans($envIsWritable ? '%s is writeable' : '%s is not writeable'),
                '.env'
            ),
        ];

        // config/ should NOT be writable by the web server user
        $configPath = $projectDir.'/config';
        $configIsWritable = is_dir($configPath) && is_writable($configPath);

        $items[] = [
            'class' => 'item-health-check-config-perms '.($configIsWritable ? 'text-error' : 'text-success'),
            'url' => $securityGuideUrl,
            'label' => \sprintf(
                $this->translator->trans($configIsWritable ? '%s is writeable' : '%s is not writeable'),
                'config/'
            ),
        ];

        // var/cache MUST be writable (Symfony cache)
        $cachePath = $projectDir.'/var/cache';
        $cacheIsWritable = is_dir($cachePath) && is_writable($cachePath);

        $items[] = [
            'class' => 'item-health-check-cache-perms '.($cacheIsWritable ? 'text-success' : 'text-error'),
            'url' => $optimizationGuideUrl,
            'label' => \sprintf(
                $this->translator->trans($cacheIsWritable ? '%s is writeable' : '%s is not writeable'),
                'var/cache'
            ),
        ];

        // public/main/install existence -> orange if present
        $installPath = $projectDir.'/public/main/install';
        $installExists = is_dir($installPath);

        $items[] = [
            'class' => 'item-health-check-install-folder '.($installExists ? 'text-warning' : 'text-success'),
            'url' => $securityGuideUrl.'#install-folder',
            'label' => $this->translator->trans($installExists ? 'Install folder is still present' : 'Install folder is not present'),
        ];

        // The flag file authorises the unauthenticated upgrade endpoints
        // (GHSA-mfgc-693v-xq5v). The installer deletes it once the upgrade finishes;
        // a read-only project root can leave it behind, and nothing else warns the
        // administrator to remove it by hand. Say nothing when it is absent, which is
        // the normal state outside of an upgrade.
        if (InstallerGate::isUpgradeAuthorised($projectDir)) {
            $items[] = [
                'class' => 'item-health-check-upgrade-flag text-error',
                'url' => '/documentation/installation_guide.html#web-upgrade-enable',
                'label' => \sprintf(
                    $this->translator->trans('%s is present in the project root: delete it to close the upgrade endpoints'),
                    InstallerGate::UPGRADE_FLAG_FILE
                ),
            ];
        }

        // An empty migration history blocks every future update. While it is empty the
        // item carries an action and records the history in place; once recorded there is
        // nothing left to do, so it stays as plain text with no destination.
        // A warning, not an error: installs made with 3.0.0 have an empty history and a
        // correct schema, so only the bookkeeping is missing.
        $historyIsEmpty = $this->migrationHistoryRecorder->isEmpty();

        if ($historyIsEmpty) {
            // The counts let the confirmation dialog report what the click will do.
            $migrationHistoryItem = [
                'class' => 'item-health-check-migration-history text-warning',
                'label' => $this->translator->trans('Migration history is empty: fill in the missing records'),
                'action' => 'record-migration-history',
                'recordable' => $this->migrationHistoryRecorder->countRecordable(),
                'pendingAfterRecording' => $this->migrationHistoryRecorder->countPendingAfterRecording(),
            ];
        } else {
            $history = $this->migrationHistoryRecorder->inspectHistory();

            if ($history['gaps'] > 0 || $history['unavailable'] > 0) {
                // Running the update here may replay migrations already applied, so the
                // item asks for a review instead of pointing at the update.
                $problems = [];

                if ($history['gaps'] > 0) {
                    $problems[] = \sprintf(
                        $this->translator->trans('%s migrations older than the last executed one are not recorded'),
                        $history['gaps']
                    );
                }

                if ($history['unavailable'] > 0) {
                    $problems[] = \sprintf(
                        $this->translator->trans('%s records match no migration of this version'),
                        $history['unavailable']
                    );
                }

                $migrationHistoryItem = [
                    'class' => 'item-health-check-migration-history text-error',
                    'url' => '/documentation/installation_guide.html#cli-upgrade-inconsistent-history',
                    'label' => \sprintf(
                        $this->translator->trans('Migration history is inconsistent: %s. Review it before you run the update'),
                        implode('; ', $problems)
                    ),
                ];
            } elseif ($history['pending'] > 0) {
                // Files replaced without running the update: the update executes them.
                $migrationHistoryItem = [
                    'class' => 'item-health-check-migration-history text-warning',
                    'url' => '/documentation/installation_guide.html#cli-upgrade-pending-migrations',
                    'label' => \sprintf(
                        $this->translator->trans('%s migrations pending: execute them from the command line'),
                        $history['pending']
                    ),
                ];
            } else {
                $migrationHistoryItem = [
                    'class' => 'item-health-check-migration-history text-success',
                    'label' => $this->translator->trans('Migration history is recorded'),
                ];
            }
        }

        $items[] = $migrationHistoryItem;

        return $items;
    }

    private function getItemsRooms(): array
    {
        return [
            [
                'class' => 'item-branch-list',
                'route' => ['name' => 'BranchList'],
                'label' => $this->translator->trans('Branches'),
            ],
            [
                'class' => 'item-room-list',
                'route' => ['name' => 'RoomList'],
                'label' => $this->translator->trans('Rooms'),
            ],
            [
                'class' => 'item-room-availability',
                'route' => ['name' => 'RoomAvailability'],
                'label' => $this->translator->trans('Room availability finder'),
            ],
        ];
    }

    private function isInEveryActiveUrl(): bool
    {
        $user = $this->userHelper->getCurrent();
        foreach ($this->accessUrlRepository->findBy(['active' => 1]) as $url) {
            if (null === $user || !$this->accessUrlRepository->isUrlActiveForUser($url, $user)) {
                return false;
            }
        }

        return true;
    }
}
