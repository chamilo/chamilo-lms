<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Service\GlobalReporting\AdminReportContexts;
use Chamilo\CoreBundle\Service\GlobalReporting\ReportDefinitions;

/**
 * Central registry for legacy and modern reporting pages.
 *
 * The registry documents existing reports, their expected audience, their
 * permission category and their legacy/canonical URLs. Canonical report links
 * use this registry to apply a consistent role matrix while preserving the
 * original legacy report implementations.
 */
class ReportRegistry
{
    public const CATEGORY_PLATFORM = ReportDefinitions::CATEGORY_PLATFORM;
    public const CATEGORY_COURSE = ReportDefinitions::CATEGORY_COURSE;
    public const CATEGORY_SECURITY = ReportDefinitions::CATEGORY_SECURITY;
    public const CATEGORY_LEARNING_ANALYTICS = ReportDefinitions::CATEGORY_LEARNING_ANALYTICS;
    public const CATEGORY_GRADEBOOK = ReportDefinitions::CATEGORY_GRADEBOOK;
    public const CATEGORY_SOCIAL = ReportDefinitions::CATEGORY_SOCIAL;
    public const CATEGORY_EXPORT = ReportDefinitions::CATEGORY_EXPORT;

    public static function getRoles(): array
    {
        return ReportDefinitions::getRoles(get_lang(...));
    }

    public static function getCategories(): array
    {
        return ReportDefinitions::getCategories(get_lang(...));
    }

    public static function getPermissionCategories(): array
    {
        return ReportDefinitions::getPermissionCategories(get_lang(...));
    }

    public static function getReports(): array
    {
        return ReportDefinitions::getReports(get_lang(...));
    }

    public static function findReport(string $id): ?array
    {
        foreach (self::getReports() as $report) {
            if ($id === $report['id']) {
                return $report;
            }
        }

        return null;
    }

    public static function getReportsByCategory(): array
    {
        $grouped = [];

        foreach (self::getReports() as $report) {
            $grouped[$report['category']][] = $report;
        }

        return $grouped;
    }

    public static function getLegacyUrl(array $report): string
    {
        return (string) ($report['url'] ?? '#');
    }

    public static function requiresCourseContext(array $report): bool
    {
        return true === ($report['requires_course_context'] ?? false);
    }

    /**
     * @return array<int, string>
     */
    public static function getContextRequirements(array $report): array
    {
        $requirements = $report['context_requirements'] ?? [];

        if (!is_array($requirements)) {
            return [];
        }

        $allowed = ['user', 'exercise', 'attempt', 'learning_path'];

        return array_values(array_filter(
            array_map('strval', $requirements),
            static fn (string $requirement): bool => in_array($requirement, $allowed, true)
        ));
    }

    public static function getEntryUrl(array $report): string
    {
        if (!empty($report['entry_url'])) {
            return (string) $report['entry_url'];
        }

        return self::getLegacyUrl($report);
    }

    public static function getFriendlyUrl(array $report): string
    {
        if (!empty($report['friendly_url'])) {
            return (string) $report['friendly_url'];
        }

        if (empty($report['id'])) {
            return self::getLegacyUrl($report);
        }

        return api_get_path(WEB_CODE_PATH).'admin/report.php?'.http_build_query(['id' => $report['id']]);
    }

    /**
     * Return the current user's selectable course/session contexts.
     *
     * Platform administrators get all courses from the current access URL.
     * Other users get only courses already related to them, including session
     * courses. The canonical report endpoint validates the selected context
     * again before redirecting.
     */
    public static function getSelectableCourseContexts(): array
    {
        $userId = api_get_user_id();
        if ($userId <= 0) {
            return [];
        }

        if (api_is_platform_admin()) {
            return AdminReportContexts::load(Database::getManager(), (int) api_get_current_access_url_id());
        }

        $courses = CourseManager::get_courses_list_by_user_id(
            $userId,
            true,
            true,
            false,
            [],
            false,
            !api_is_platform_admin()
        );

        $courseIds = array_values(array_unique(array_filter(array_map(
            static fn (array $course): int => (int) ($course['real_id'] ?? 0),
            $courses
        ))));
        $courseNodeIds = [];

        if (!empty($courseIds)) {
            $courseEntities = Database::getManager()
                ->getRepository(\Chamilo\CoreBundle\Entity\Course::class)
                ->findBy(['id' => $courseIds]);

            foreach ($courseEntities as $courseEntity) {
                $courseNodeIds[(int) $courseEntity->getId()] = (int) ($courseEntity->getResourceNode()?->getId() ?? 0);
            }
        }

        $contexts = [];

        foreach ($courses as $course) {
            $courseId = (int) ($course['real_id'] ?? 0);
            if ($courseId <= 0) {
                continue;
            }

            $sessionId = (int) ($course['session_id'] ?? 0);
            $courseInfo = [];

            if (empty($course['title'])) {
                $courseInfo = api_get_course_info_by_id($courseId);
                if (!is_array($courseInfo)) {
                    $courseInfo = [];
                }
            }

            $title = (string) ($course['title'] ?? $courseInfo['title'] ?? $course['code'] ?? $courseId);
            $sessionName = (string) ($course['session_name'] ?? '');

            $key = $courseId.':'.$sessionId;
            $contexts[$key] = [
                'course_id' => $courseId,
                'session_id' => $sessionId,
                'resource_node_id' => (int) ($courseNodeIds[$courseId] ?? 0),
                'title' => $title,
                'session_name' => $sessionName,
            ];
        }

        uasort(
            $contexts,
            static function (array $left, array $right): int {
                $leftLabel = $left['title'].' '.$left['session_name'];
                $rightLabel = $right['title'].' '.$right['session_name'];

                return strcasecmp($leftLabel, $rightLabel);
            }
        );

        return $contexts;
    }

    public static function getCurrentUserRoles(): array
    {
        $roles = [];

        foreach (array_keys(self::getRoles()) as $role) {
            if (function_exists('api_user_has_role') && api_user_has_role($role)) {
                $roles[] = $role;
            }
        }

        if (function_exists('api_is_platform_admin') && api_is_platform_admin()) {
            $roles[] = 'ROLE_ADMIN';
        }

        if (function_exists('api_is_global_platform_admin') && api_is_global_platform_admin()) {
            $roles[] = 'ROLE_GLOBAL_ADMIN';
        }

        if (function_exists('api_is_session_admin') && api_is_session_admin()) {
            $roles[] = 'ROLE_SESSION_MANAGER';
        }

        if (function_exists('api_is_drh') && api_is_hrm()) {
            $roles[] = 'ROLE_HR';
        }

        if (function_exists('api_is_student_boss') && api_is_student_boss()) {
            $roles[] = 'ROLE_STUDENT_BOSS';
        }

        if (function_exists('api_is_teacher') && api_is_teacher()) {
            $roles[] = 'ROLE_TEACHER';
        }

        if (function_exists('api_is_student') && api_is_student()) {
            $roles[] = 'ROLE_STUDENT';
        }

        if (function_exists('api_is_invitee') && api_is_invitee()) {
            $roles[] = 'ROLE_INVITEE';
        }

        return array_values(array_unique($roles));
    }

    public static function currentUserCanAccessReport(array $report): bool
    {
        if (function_exists('api_is_global_platform_admin') && api_is_global_platform_admin()) {
            return true;
        }

        if (function_exists('api_is_platform_admin') && api_is_platform_admin()) {
            return true;
        }

        $allowedRoles = $report['roles'] ?? [];
        if (empty($allowedRoles)) {
            return false;
        }

        foreach (self::getCurrentUserRoles() as $role) {
            if (in_array($role, $allowedRoles, true)) {
                return true;
            }
        }

        return false;
    }

    public static function assertCurrentUserCanAccessReport(string $reportId): array
    {
        $report = self::findReport($reportId);

        if (null === $report) {
            api_not_allowed(true);
        }

        if (!self::currentUserCanAccessReport($report)) {
            api_not_allowed(true);
        }

        return $report;
    }

    public static function getReportAccessPolicySummary(array $report): string
    {
        $permission = (string) ($report['permission'] ?? '');
        $permissionCategories = self::getPermissionCategories();

        if ($permission && isset($permissionCategories[$permission])) {
            return (string) $permissionCategories[$permission]['label'];
        }

        return get_lang('Not classified');
    }

    public static function renderReportActionBar(
        string $currentReportId = '',
        string $backUrl = '',
        array $extraButtons = []
    ): string {
        $buttons = [];

        /*
         * Keep regular report pages focused on the current report.
         * The role matrix and permission category views are administrative
         * views of the reports catalog itself, so they remain available from
         * /admin/reports-catalog instead of being repeated on every
         * report page.
         */
        $buttons[] = Display::toolbarButton(
            get_lang('Reports catalog'),
            api_get_path(WEB_PATH).'admin/reports-catalog',
            'format-list-bulleted',
            'secondary-outline'
        );

        foreach ($extraButtons as $button) {
            if (!empty($button)) {
                $buttons[] = $button;
            }
        }

        if ($backUrl) {
            $buttons[] = Display::toolbarButton(
                get_lang('Back'),
                $backUrl,
                'arrow-left',
                'secondary-outline'
            );
        }

        return Display::toolbarAction(
            'report-action-bar'.($currentReportId ? '-'.Security::remove_XSS($currentReportId) : ''),
            [implode('', $buttons)]
        );
    }

    public static function roleIsAllowed(array $report, string $role): bool
    {
        return in_array($role, $report['roles'] ?? [], true);
    }

    public static function getRoleMatrix(): array
    {
        $roles = array_keys(self::getRoles());
        $matrix = [];

        foreach (self::getReports() as $report) {
            $row = [
                'report' => $report,
                'roles' => [],
            ];

            foreach ($roles as $role) {
                $row['roles'][$role] = self::roleIsAllowed($report, $role);
            }

            $matrix[] = $row;
        }

        return $matrix;
    }
}
