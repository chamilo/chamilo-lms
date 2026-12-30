<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\CoreBundle\Helpers\PageHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

class IndexController extends BaseController
{
    #[Route('/', name: 'index', methods: ['GET', 'POST'])]
    #[Route('/sessions', name: 'sessions')]
    #[Route('/sessions/{extra}', name: 'sessions_options')]
    #[Route('/admin/{vueRouting}', name: 'admin_vue_entrypoint', requirements: ['vueRouting' => '.+'])]
    #[Route('/home', name: 'home', methods: ['GET', 'POST'])]
    #[Route('/login', name: 'login', methods: ['GET', 'POST'])]
    #[Route('/faq', name: 'faq', methods: ['GET', 'POST'])]
    #[Route('/demo', name: 'demo', methods: ['GET', 'POST'])]
    #[Route('/course/{cid}/home', name: 'chamilo_core_course_home')]
    #[Route('/session-subscription/{vueRouting}', name: 'session_subscription_vue_entrypoint', requirements: ['vueRouting' => 'mine|approvals|queue|decide/\d+'], methods: ['GET'])]
    #[Route('/courses', name: 'courses', methods: ['GET', 'POST'])]
    #[Route('/courses/{vueRouting}', name: 'courses_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/catalogue/{slug}', name: 'catalogue', methods: ['GET', 'POST'])]
    #[Route('/resources/ccalendarevent', name: 'resources_ccalendarevent', methods: ['GET'])]
    #[Route('/resources/courses', name: 'resources_courses', methods: ['GET'])]
    #[Route('/resources/courses/{vueRouting}', name: 'resources_courses_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/document/{nodeId}/manager', name: 'resources_filemanager', methods: ['GET'])]
    #[Route('/resources/lp/{node}/{lpId}/builder', name: 'resources_lp_builder', requirements: ['node' => '\d+', 'lpId' => '\d+'], methods: ['GET'])]
    #[Route('/resources/lp/{node}/{lpId}/runtime', name: 'resources_lp_runtime', requirements: ['node' => '\d+', 'lpId' => '\d+'], methods: ['GET'])]
    #[Route('/resources/lp/{node}/{lpId}/reporting', name: 'resources_lp_reporting', requirements: ['node' => '\d+', 'lpId' => '\d+'], methods: ['GET'])]
    #[Route('/resources/lp/{node}/{lpId}/update-scorm', name: 'resources_lp_scorm_update', requirements: ['node' => '\d+', 'lpId' => '\d+'], methods: ['GET'])]
    #[Route(
        '/resources/lp/{node}/import',
        name: 'resources_lp_scorm_import',
        requirements: ['node' => '\d+'],
        methods: ['GET'],
    )]
    #[Route('/resources/lp/{node}/advanced-access', name: 'resources_lp_advanced_access', methods: ['GET'])]
    #[Route('/resources/lp/{node}/categories/{categoryId}/subscriptions', name: 'resources_lp_category_subscriptions', requirements: ['node' => '\d+', 'categoryId' => '\d+'], methods: ['GET'])]
    #[Route('/resources/forum/{vueRouting}', name: 'resources_forum_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/survey/{vueRouting}', name: 'resources_survey_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/exercise/{vueRouting}', name: 'resources_exercise_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/gradebook/{vueRouting}', name: 'resources_gradebook_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/course-description/{vueRouting}', name: 'resources_course_description_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/course-invitation', name: 'resources_course_invitation_vue_root', methods: ['GET'])]
    #[Route('/resources/course-invitation/', name: 'resources_course_invitation_vue_root_slash', methods: ['GET'])]
    #[Route('/resources/course-invitation/{vueRouting}', name: 'resources_course_invitation_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/notebook/{vueRouting}', name: 'resources_notebook_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/portfolio/{vueRouting}', name: 'resources_portfolio_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/wiki/{vueRouting}', name: 'resources_wiki_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/course-progress/{vueRouting}', name: 'resources_course_progress_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/course-settings/{vueRouting}', name: 'resources_course_settings_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/student-success/me', name: 'resources_student_success_learner', methods: ['GET'])]
    #[Route('/resources/course-reporting/', name: 'resources_course_reporting_vue_entrypoint', methods: ['GET'])]
    #[Route('/resources/course-reporting/{vueRouting}', name: 'resources_course_reporting_vue_nested_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/reporting', name: 'global_reporting_vue_entrypoint', methods: ['GET'])]
    #[Route('/reporting/{vueRouting}', name: 'global_reporting_vue_nested_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/course-users/{vueRouting}', name: 'resources_course_users_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/resources/announcement/{vueRouting}', name: 'resources_announcement_vue_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/welfare', name: 'welfare_vue_entrypoint', methods: ['GET'])]
    #[Route('/welfare/{vueRouting}', name: 'welfare_vue_nested_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/tickets', name: 'tickets_vue_entrypoint', methods: ['GET'])]
    #[Route('/tickets/{vueRouting}', name: 'tickets_vue_nested_entrypoint', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/survey/pending', name: 'survey_pending_vue_entrypoint', methods: ['GET'])]
    #[Route('/my-certificates', name: 'my_certificates_vue_entrypoint', methods: ['GET'])]
    #[Route('/transcript', name: 'transcript_vue_entrypoint', methods: ['GET'])]
    #[Route('/certificates/search', name: 'certificate_search_vue_entrypoint', methods: ['GET'])]
    #[Route('/resources/accessurl/{id}/delete', name: 'access_url_delete', methods: ['GET'])]
    #[Route('/account/home', name: 'chamilo_core_account_home')]
    #[Route('/social', name: 'chamilo_core_socialnetwork')]
    #[Route('/social/{vueRouting}', name: 'chamilo_core_socialnetwork_vue_entrypoint', requirements: ['vueRouting' => '.+'])]
    #[Route('/admin', name: 'admin')]
    #[Route('/admin-dashboard', name: 'admin_dashboard_entry')]
    #[Route('/admin-dashboard/{vueRouting}', name: 'admin_dashboard_vue_entry', requirements: ['vueRouting' => '.+'])]
    #[Route('/course-sessions', name: 'course_sessions_entry', methods: ['GET'])]
    #[Route('/course-sessions/{vueRouting}', name: 'course_sessions_vue_entry', requirements: ['vueRouting' => '.+'], methods: ['GET'])]
    #[Route('/my-classes', name: 'my_classes_entry', methods: ['GET'])]
    #[Route('/my-services', name: 'my_services_entry')]
    #[Route('/my-services/{vueRouting}', name: 'my_services_vue_entry', requirements: ['vueRouting' => '.+'])]
    #[Route('/p/{slug}', name: 'public_page')]
    #[Route('/skill/wheel', name: 'skill_wheel')]
    #[Route('/skill/ranking', name: 'skill_ranking')]
    #[Route('/skill/my-skills', name: 'my_skills_vue_entrypoint', methods: ['GET'])]
    #[Route('/skill/assign/{userId}', name: 'skill_assign_vue_entrypoint', requirements: ['userId' => '\d+'], methods: ['GET'])]
    #[Route('/access-url/auth-sources', methods: ['GET'])]
    public function index(Request $request, PageHelper $pageHelper): Response
    {
        $customPageResponse = $pageHelper->getCustomAccessPageResponse(
            $request,
            null !== $this->getUser()
        );

        if (null !== $customPageResponse) {
            return $customPageResponse;
        }

        return $this->render('@ChamiloCore/Layout/no_layout.html.twig', ['content' => '']);
    }

    /**
     * The home page offering only the authentication method that declares this route in authentication.yaml.
     * Last of all routes, so a configured route never shadows a page of the platform.
     */
    #[Route('/{loginRoute}', name: 'authentication_login_route', requirements: ['loginRoute' => '[A-Za-z0-9_-]+'], methods: ['GET', 'POST'], priority: -100)]
    public function loginRoute(
        string $loginRoute,
        Request $request,
        PageHelper $pageHelper,
        AuthenticationConfigHelper $authenticationConfigHelper,
    ): Response {
        if (!\array_key_exists($loginRoute, $authenticationConfigHelper->getLoginRoutes())) {
            throw $this->createNotFoundException();
        }

        return $this->index($request, $pageHelper);
    }

    #[Route('/register', name: 'custom_register', methods: ['GET'])]
    public function register(Request $request, PageHelper $pageHelper): Response
    {
        if (!$request->query->has('normal') && null === $this->getUser()) {
            $customPageResponse = $pageHelper->getCustomPageResponse(
                PageHelper::CUSTOM_PAGE_REGISTRATION
            );

            if (null !== $customPageResponse) {
                return $customPageResponse;
            }
        }

        $response = $this->render('@ChamiloCore/Layout/no_layout.html.twig', ['content' => '']);
        // The address can carry an invitation token: never leak it through the Referer header.
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        return $response;
    }

    #[Route('/registration', name: 'custom_registration', methods: ['GET'])]
    public function registration(Request $request): Response
    {
        $target = $request->getBasePath().'/register';
        $queryString = $request->getQueryString();
        if (null !== $queryString && '' !== $queryString) {
            $target .= '?'.$queryString;
        }

        return $this->redirect($target);
    }

    #[Route('/registration-feedback', name: 'custom_registration_feedback', methods: ['GET'])]
    public function registrationFeedback(Request $request, PageHelper $pageHelper): Response
    {
        if (!$request->query->has('normal') && null === $this->getUser()) {
            $customPageResponse = $pageHelper->getCustomPageResponse(
                PageHelper::CUSTOM_PAGE_REGISTRATION_FEEDBACK
            );

            if (null !== $customPageResponse) {
                return $customPageResponse;
            }
        }

        return $this->redirect($request->getBasePath().'/login?normal=1');
    }

    #[Route('/lost-password', name: 'custom_lost_password', methods: ['GET'])]
    public function lostPassword(Request $request, PageHelper $pageHelper, SettingsManager $settingsManager, TranslatorInterface $translator): Response
    {
        if (!$request->query->has('normal') && null === $this->getUser()) {
            $customPageResponse = $pageHelper->getCustomPageResponse(
                PageHelper::CUSTOM_PAGE_LOST_PASSWORD
            );

            if (null !== $customPageResponse) {
                return $customPageResponse;
            }
        }

        if ('false' === $settingsManager->getSetting('allow_lostpassword', true)) {
            return new Response($translator->trans('You are not allowed to see this page.'), Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        if (null !== $this->getUser()) {
            return $this->redirect($request->getBasePath().'/');
        }

        $customPasswordReminderLink = trim((string) $settingsManager->getSetting('profile.pass_reminder_custom_link', true));
        if ('' !== $customPasswordReminderLink && $this->isSafePasswordReminderCustomLink($customPasswordReminderLink)) {
            return $this->redirect($customPasswordReminderLink);
        }

        return $this->render('@ChamiloCore/Layout/no_layout.html.twig', ['content' => '']);
    }

    /**
     * Toggle the student view action.
     */
    #[Route('/toggle_student_view', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function toggleStudentView(Request $request, SettingsManager $settingsManager): Response
    {
        if ('true' !== $settingsManager->getSetting('course.student_view_enabled')) {
            throw $this->createAccessDeniedException();
        }

        // Teachers and coaches of the current course may toggle too. The contextual
        // roles are resolved from the cid/sid query params by CidReqListener +
        // CourseContextRoleListener; ROLE_ADMIN reaches them through the role
        // hierarchy, so platform admins are covered as well.
        if (
            !$this->isGranted('ROLE_ADMIN')
            && !$this->isGranted('ROLE_CURRENT_COURSE_TEACHER')
            && !$this->isGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')
        ) {
            throw $this->createAccessDeniedException();
        }

        $sessionHandler = $request->getSession();
        $current = $sessionHandler->get('studentview', 'teacherview');

        $requestedStudentView = $request->query->get('isStudentView');
        $next = null;

        if (null !== $requestedStudentView) {
            $requestedStudentView = strtolower((string) $requestedStudentView);

            if (\in_array($requestedStudentView, ['1', 'true', 'yes', 'on'], true)) {
                $next = 'studentview';
            } elseif (\in_array($requestedStudentView, ['0', 'false', 'no', 'off'], true)) {
                $next = 'teacherview';
            }
        }

        if (null === $next) {
            // Default to teacher view when not set, then flip to student view on the first click.
            // This ensures the first click really enters Student View.
            $next = ('studentview' === $current) ? 'teacherview' : 'studentview';
        }

        $sessionHandler->set('studentview', $next);

        // Keep a plain text response to avoid breaking existing callers.
        return new Response($next);
    }

    private function isSafePasswordReminderCustomLink(string $url): bool
    {
        $url = trim($url);

        if ('' === $url || preg_match('/[\r\n]/', $url)) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//');
        }

        $parts = parse_url($url);
        if (false === $parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        return \in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true);
    }
}
