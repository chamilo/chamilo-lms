<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\StateIcon;
use Chamilo\CoreBundle\Enums\ToolIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CourseBundle\Entity\CQuizCategory;
use ChamiloSession as Session;

require_once __DIR__.'/../global.inc.php';

// 1. Setting variables needed by jqgrid
$action = $_GET['a'];
$page = isset($_REQUEST['page']) ? (int) $_REQUEST['page'] : 1;
$limit = isset($_REQUEST['rows']) ? (int) $_REQUEST['rows'] : 20;
$cid = isset($_REQUEST['cid']) ? (int) $_REQUEST['cid'] : null;
$sid = isset($_REQUEST['sid']) ? (int) $_REQUEST['sid'] : null;
$gid = isset($_REQUEST['gid']) ? (int) $_REQUEST['gid'] : null;

// Makes max row persistence after refreshing the grid
$savedRows = Session::read('max_rows_'.$action);
if (empty($savedRows)) {
    Session::write('max_rows_'.$action, $limit);
} else {
    if ($limit != $savedRows) {
        Session::write('max_rows_'.$action, $limit);
    }
}

$sidx = isset($_REQUEST['sidx']) ? $_REQUEST['sidx'] : ''; // Default to empty string
$sord = isset($_REQUEST['sord']) ? $_REQUEST['sord'] : 'asc';
$exportFilename = isset($_REQUEST['export_filename']) ? $_REQUEST['export_filename'] : '';

if (false !== strpos(strtolower($sidx), 'asc')) {
    $sidx = str_replace(['asc', ','], '', $sidx);
    $sord = 'asc';
}

if (false !== strpos(strtolower($sidx), 'desc')) {
    $sidx = str_replace(['desc', ','], '', $sidx);
    $sord = 'desc';
}

if (!in_array($sord, ['asc', 'desc'])) {
    $sord = 'desc';
}

$courseActions = [
    'get_exercise_results',
    'get_exercise_pending_results',
    'get_work_student_list_overview',
    'get_work_teacher',
    'get_work_student',
    'get_all_work_student',
    'get_work_user_list',
    'get_work_user_list_others',
    'get_work_user_list_all',
    'course_log_events',
    'get_learning_path_calendars',
    'get_calendar_users',
    'get_exercise_categories',
    'get_usergroups_teacher',
    'get_group_reporting',
];

$adminActions = [
    'get_usergroups',
    'get_user_course_report_resumed',
    'get_user_course_report',
    'get_sessions',
    'get_exercise_results_report',
];

$origin = $_REQUEST['origin'] ?? '';

/**
 * Special case: "Diagnosis / load_search" calls get_sessions via AJAX.
 * This must be accessible to DRH, Student Boss and Platform Admin, even if it is an "adminAction".
 */
$isDiagnosisLoadSearch = ('get_sessions' === $action && 'load_search' === $origin);
if ($isDiagnosisLoadSearch) {
    api_block_anonymous_users();

    if (!(api_is_hrm() || api_is_student_boss() || api_is_platform_admin())) {
        api_not_allowed(true);
    }
} elseif ('get_usergroups_users' === $action) {
    api_block_anonymous_users();

    $usergroupId = isset($_REQUEST['id']) ? (int) $_REQUEST['id'] : 0;
    $usergroupAjax = new UserGroupModel();
    $userGroupInfoAjax = $usergroupAjax->get($usergroupId);

    if (empty($userGroupInfoAjax)) {
        api_not_allowed(true);
    }

    $courseInfoAjax = api_get_course_info();
    $sessionIdAjax = api_get_session_id();
    $courseIdAjax = !empty($courseInfoAjax) ? (int) $courseInfoAjax['real_id'] : 0;
    $canViewUsergroupFromCourse = false;

    if (!empty($courseInfoAjax) && api_is_allowed_to_edit()) {
        if ($sessionIdAjax > 0) {
            $table = Database::get_main_table(TABLE_USERGROUP_REL_SESSION);
            $sql = "SELECT session_id
                    FROM $table
                    WHERE usergroup_id = $usergroupId AND session_id = $sessionIdAjax
                    LIMIT 1";
            $result = Database::query($sql);
            $canViewUsergroupFromCourse = Database::num_rows($result) > 0;
        } else {
            $table = Database::get_main_table(TABLE_USERGROUP_REL_COURSE);
            $sql = "SELECT course_id
                    FROM $table
                    WHERE usergroup_id = $usergroupId AND course_id = $courseIdAjax
                    LIMIT 1";
            $result = Database::query($sql);
            $canViewUsergroupFromCourse = Database::num_rows($result) > 0;
        }
    }

    if (!$canViewUsergroupFromCourse) {
        $usergroupAjax->protectScript($userGroupInfoAjax, true, true);
    }
} elseif ('get_work_pending_list' === $action) {
    api_block_anonymous_users();

    if (!api_is_platform_admin(false, true) && false === api_is_teacher()) {
        api_not_allowed(true);
    }
} elseif (in_array($action, $courseActions, true)) {
    api_protect_course_script();

    if (!api_is_allowed_to_edit(null, true)) {
        api_not_allowed(true);
    }
} elseif (api_is_student_boss() && in_array($action, ['get_user_course_report', 'get_user_course_report_resumed'], true)) {
    // Student bosses only see the students they follow (the result set is scoped below).
    api_block_anonymous_users();
    api_block_inactive_user();
} elseif (in_array($action, $adminActions, true)) {
    // Admin actions whose result sets are already scoped to the entities the HR manager
    // (DRH) actually follows. Only these may be opened to DRH; the rest (e.g. get_sessions,
    // which lists every session on the platform) stay admin / session-admin only.
    $drhScopedActions = [
        'get_user_course_report',
        'get_user_course_report_resumed',
    ];
    api_protect_admin_script(true, in_array($action, $drhScopedActions, true));
} else {
    api_protect_admin_script(true);
}

// Scheduled announcements are private to the managed session, including for platform admins in multi-URL mode.
if ('get_programmed_announcements' === $action && !SessionManager::canManageSessionId((int) ($_REQUEST['session_id'] ?? 0))) {
    api_not_allowed(true);
}

// The session reports take the session id from the request, and api_protect_admin_script(true) lets every
// session admin in: a session admin who may not manage every session only gets the ones he manages, and no
// unscoped (empty id) report.
if (in_array($action, [
        'get_session_lp_progress',
        'get_session_progress',
        'get_exercise_progress',
        'get_session_access_overview',
        'get_survey_overview',
    ], true)
    && !api_is_platform_admin()
) {
    $reportSessionId = (int) ($_GET['session_id'] ?? 0);
    $manageAll = 'true' === api_get_setting('session.allow_session_admins_to_manage_all_sessions');
    if (empty($reportSessionId) ? !$manageAll : !SessionManager::canManageSessionId($reportSessionId)) {
        api_not_allowed(true);
    }
}

// Whatever the role, the course of a session report must be one of the session, and the survey of the survey
// overview a resource of that course: an admin may see every session, not the data of another course.
if (!reportScopeIsConsistent($action, $_GET['session_id'] ?? 0, $_GET['course_id'] ?? 0, $_GET['survey_id'] ?? 0)) {
    api_not_allowed(true);
}

// The work grids take the work id from the request: it must be a work of the current course (or its session).
if (in_array($action, ['get_work_user_list_all', 'get_work_user_list_others', 'get_work_user_list'], true)
    && !workBelongsToCourse((int) ($_REQUEST['work_id'] ?? 0), api_get_course_int_id(), api_get_session_id())
) {
    api_not_allowed(true);
}

$toRemove = ['extra_access_start_date', 'extra_access_end_date'];

// Search features

/**
 * Whether the session, course and survey ids of a session report request belong together: the course is one of the
 * session ("T", all the sessions, has no session to check) and, for the survey overview, the survey is a resource of
 * the course or of the session. An action that is not a session report is not concerned.
 *
 * @param mixed $sessionId
 * @param mixed $courseId
 * @param mixed $surveyId
 */
function reportScopeIsConsistent(string $action, $sessionId, $courseId, $surveyId): bool
{
    $reportActions = [
        'get_session_lp_progress',
        'get_session_progress',
        'get_exercise_progress',
        'get_session_access_overview',
        'get_survey_overview',
    ];
    if (!in_array($action, $reportActions, true)) {
        return true;
    }

    $isSurvey = 'get_survey_overview' === $action;
    $allSessions = 'T' === $sessionId && !$isSurvey;
    $sessionId = (int) $sessionId;
    $courseId = (int) $courseId;
    $surveyId = (int) $surveyId;

    if ($allSessions || (empty($courseId) && !$isSurvey)) {
        return true;
    }
    if ($sessionId > 0 || $isSurvey) {
        if (!SessionManager::relation_session_course_exist($sessionId, $courseId)) {
            return false;
        }
    }

    return !$isSurvey || SessionManager::surveyBelongsToCourseSession($surveyId, $courseId, $sessionId);
}

//@todo move this in the display_class or somewhere else
/**
 * @param string $col
 * @param string $oper
 * @param string $val
 *
 * @return string
 */
function getWhereClause($col, $oper, $val)
{
    $ops = [
        'eq' => '=', //equal
        'ne' => '<>', //not equal
        'lt' => '<', //less than
        'le' => '<=', //less than or equal
        'gt' => '>', //greater than
        'ge' => '>=', //greater than or equal
        'bw' => 'LIKE', //begins with
        'bn' => 'NOT LIKE', //doesn't begin with
        'in' => 'LIKE', //is in
        'ni' => 'NOT LIKE', //is not in
        'ew' => 'LIKE', //ends with
        'en' => 'NOT LIKE', //doesn't end with
        'cn' => 'LIKE', //contains
        'nc' => 'NOT LIKE',  //doesn't contain
    ];

    $col = Database::escapeField($col);

    if (empty($col)) {
        return '';
    }

    if ('bw' == $oper || 'bn' == $oper) {
        $val .= '%';
    }
    if ('ew' == $oper || 'en' == $oper) {
        $val = '%'.$val;
    }
    if ('cn' == $oper || 'nc' == $oper || 'in' == $oper || 'ni' == $oper) {
        $val = '%'.$val.'%';
    }
    $val = Database::escape_string($val);

    return " $col {$ops[$oper]} '$val' ";
}

/**
 * The search rules of the usergroup grid as structured filters (no SQL): the same rules getWhereClause() turned into
 * SQL for the other grids. Returns [rules, group operator, single search rule]; the rules are joined by the group
 * operator and the single search rule is AND-ed with them, as in the legacy " 1 = 1 AND ( (search) AND (rules) )".
 *
 * @return array{0: GridFilter[], 1: string, 2: GridFilter|null}
 */
function getUserGroupGridFilters(): array
{
    $search = $_REQUEST['_search'] ?? false;
    $forceSearch = $_REQUEST['_force_search'] ?? false;
    if (!empty($search)) {
        $search = 'true';
    }
    if (!(($search || $forceSearch) && 'false' !== $search)) {
        return [[], 'AND', null];
    }

    $clean = static fn ($field): string => preg_replace('/[^a-zA-Z0-9_.]/', '', (string) $field);
    $searchFilter = null;
    $searchField = $clean($_REQUEST['searchField'] ?? '');
    if ('' !== $searchField) {
        $searchFilter = new GridFilter(
            $searchField,
            (string) ($_REQUEST['searchOper'] ?? ''),
            (string) ($_REQUEST['searchString'] ?? '')
        );
    }

    $filters = isset($_REQUEST['filters']) && !is_array($_REQUEST['filters']) ? json_decode((string) $_REQUEST['filters']) : false;
    if (isset($_REQUEST['filters2']) && !is_array($_REQUEST['filters2'])) {
        $filters = json_decode((string) $_REQUEST['filters2']);
    }
    $rules = [];
    $groupOperator = 'AND';
    if (is_object($filters)) {
        $groupOperator = isset($filters->groupOp) && 'OR' === strtoupper((string) $filters->groupOp) ? 'OR' : 'AND';
        foreach (is_array($filters->rules ?? null) ? $filters->rules : [] as $rule) {
            $field = is_object($rule) ? $clean($rule->field ?? '') : '';
            if ('' === $field) {
                continue;
            }
            $rules[] = new GridFilter($field, (string) ($rule->op ?? ''), (string) ($rule->data ?? ''));
        }
    }

    return [$rules, $groupOperator, $searchFilter];
}

/**
 * The options of a report list of SessionManager (session progress, access overview): the search rules of the grid
 * (see getUserGroupGridFilters()), the sort as [column, direction] and the page as [start, count]. No SQL.
 *
 * @return array{filters: GridFilter[], group_operator: string, search_filter: GridFilter|null, order: array{0: mixed, 1: mixed}, limit: array{0: int, 1: int}}
 */
function getReportGridOptions($sidx, $sord, int $start, int $limit): array
{
    [$rules, $groupOperator, $searchFilter] = getUserGroupGridFilters();

    return [
        'filters' => $rules,
        'group_operator' => $groupOperator,
        'search_filter' => $searchFilter,
        'order' => [(string) $sidx, (string) $sord],
        'limit' => [$start, $limit],
    ];
}

/**
 * The conditions of the exam results grids (ExerciseLib::get_exam_results_data()) as structured values, no SQL: the
 * search rules of the grid (see getUserGroupGridFilters()), the user of the toolbar (filter_by_user) and the group of
 * the toolbar (group_id_in_toolbar, a group id: "group_all" is no filter).
 *
 * @return array<string, mixed>
 */
function getExamResultsGridConditions(): array
{
    [$rules, $groupOperator, $searchFilter] = getUserGroupGridFilters();
    $conditions = [
        'filters' => $rules,
        'group_operator' => $groupOperator,
        'search_filter' => $searchFilter,
    ];
    if (!empty($_GET['filter_by_user'])) {
        $conditions['user_id'] = (int) $_GET['filter_by_user'];
    }
    if (!empty($_GET['group_id_in_toolbar'])) {
        $conditions['group_id'] = (int) $_GET['group_id_in_toolbar'];
    }

    return $conditions;
}

/**
 * The conditions of the exam results report (my_space/exercise_category_report.php): the search rules of the grid, the
 * attempts that are finished and, when given, those after the start date.
 *
 * @return array<string, mixed>
 */
function getExamResultsReportConditions(string $startDate): array
{
    [$rules, $groupOperator, $searchFilter] = getUserGroupGridFilters();
    $conditions = [
        'filters' => $rules,
        'group_operator' => $groupOperator,
        'search_filter' => $searchFilter,
        'finished_only' => true,
    ];
    if ('' !== $startDate) {
        $conditions['exe_date_after'] = $startDate;
    }

    return $conditions;
}

/**
 * The options of the sessions admin grid (SessionManager::getSessionsForAdmin()) as structured values, no SQL: the
 * search rules of the request (single search rule, jqGrid filters, the extra field rules as ExtraFieldFilter,
 * the custom access dates), the status filters, and for a list ($paged) the sort and the page.
 *
 * @return array<string, mixed>
 */
function getSessionGridOptions($sidx, $sord, int $start, int $limit, string $listType, bool $paged): array
{
    $options = [
        'filters' => [],
        'group_operator' => 'AND',
        'search_filter' => null,
        'extra_filters' => [],
    ];

    $search = $_REQUEST['_search'] ?? false;
    $forceSearch = $_REQUEST['_force_search'] ?? false;
    if (!empty($search)) {
        $search = 'true';
    }
    $filters = false;
    if (($search || $forceSearch) && 'false' !== $search) {
        $clean = static fn ($field): string => preg_replace('/[^a-zA-Z0-9_.]/', '', (string) $field);
        $searchField = $clean($_REQUEST['searchField'] ?? '');
        if ('' !== $searchField) {
            $options['search_filter'] = new GridFilter(
                $searchField,
                (string) ($_REQUEST['searchOper'] ?? ''),
                (string) ($_REQUEST['searchString'] ?? '')
            );
        }

        $filters = isset($_REQUEST['filters']) && !is_array($_REQUEST['filters']) ? json_decode((string) $_REQUEST['filters']) : false;
        if (isset($_REQUEST['filters2']) && !is_array($_REQUEST['filters2'])) {
            $filters = json_decode((string) $_REQUEST['filters2']);
        }

        if (is_object($filters)) {
            $options['group_operator'] = isset($filters->groupOp) && 'OR' === strtoupper((string) $filters->groupOp) ? 'OR' : 'AND';
            $extraField = new ExtraField('session');
            foreach (is_array($filters->rules ?? null) ? $filters->rules : [] as $rule) {
                if (!is_object($rule)) {
                    continue;
                }
                $field = (string) ($rule->field ?? '');
                $operator = (string) ($rule->op ?? '');
                if (in_array($field, ['extra_access_start_date', 'extra_access_end_date'], true)) {
                    continue;
                }

                if (false === strpos($field, 'extra_')) {
                    // A column of the grid: a rule without a string value (or with -1) is no rule.
                    if (isset($rule->data) && is_string($rule->data) && -1 != $rule->data && '' !== $clean($field)) {
                        $options['filters'][] = new GridFilter($clean($field), $operator, $rule->data);
                    }

                    continue;
                }

                // An extra field of the session: "extra_<variable>", "extra_<variable>_second" for a double select.
                $variable = str_replace(['_second', 'extra_'], '', $field);
                $info = $extraField->get_handler_field_info_by_field_variable($variable);
                if (empty($info)) {
                    continue;
                }
                $fieldId = (int) $info['id'];
                if (false !== strpos($field, '_second')) {
                    $options['extra_filters'][] = new ExtraFieldFilter($fieldId, ExtraFieldFilter::ANY);

                    continue;
                }
                if (!isset($rule->data) || (is_int($rule->data) && -1 === $rule->data)) {
                    continue;
                }
                $values = array_values(array_map('strval', array_filter((array) $rule->data, 'is_scalar')));
                if ([] === $values) {
                    continue;
                }

                switch ((int) $info['value_type']) {
                    case ExtraField::FIELD_TYPE_DOUBLE_SELECT:
                        // The first select of a double select has never produced a condition
                        break;
                    case ExtraField::FIELD_TYPE_TAG:
                        $options['extra_filters'][] = new ExtraFieldFilter($fieldId, ExtraFieldFilter::TAG, $operator, $values);
                        break;
                    case ExtraField::FIELD_TYPE_SELECT:
                        $options['extra_filters'][] = new ExtraFieldFilter($fieldId, ExtraFieldFilter::OPTION, $operator, $values);
                        break;
                    default:
                        $options['extra_filters'][] = new ExtraFieldFilter($fieldId, ExtraFieldFilter::VALUE, $operator, $values);
                        break;
                }
            }

            $customDates = $filters->custom_dates ?? null;
            if (!empty($customDates) && !empty($customDates->start_date)) {
                $options['access_dates'] = [
                    'start' => (string) $customDates->start_date,
                    'end' => !empty($customDates->end_date) ? (string) $customDates->end_date : null,
                ];
            }
        }
    }

    if (is_object($filters) && isset($filters->filter_status)) {
        $options['statuses'] = [(int) $filters->filter_status];
    } elseif ('custom' === $listType) {
        $options['statuses'] = [SessionManager::STATUS_PLANNED, SessionManager::STATUS_PROGRESS];
    }

    if (!$paged) {
        return $options;
    }

    $column = (string) $sidx;
    $direction = (string) $sord;
    if (isset(SessionManager::ADMIN_LIST_COLUMNS[$column])) {
        $options['order'] = [$column, $direction];
    } else {
        // The sort of an extra field column: "extra_<variable>" or "<variable>"
        $info = (new ExtraField('session'))->get_handler_field_info_by_field_variable(
            0 === strpos($column, 'extra_') ? substr($column, 6) : $column
        );
        if (!empty($info)) {
            $options['order_by_extra_field'] = ['field_id' => (int) $info['id'], 'direction' => $direction];
        } else {
            $options['order'] = ['title', $direction];
        }
    }
    $options['limit'] = [$start, $limit];

    return $options;
}

/**
 * The options of the user report lists of CourseManager::getUserListFromCourseId() (get_user_course_report and
 * get_user_course_report_resumed) as structured values, no SQL: the rules of the grid on the columns (GridFilter),
 * on the user extra fields (ExtraFieldFilter), the group operator and the single search rule. As the legacy
 * getExtraFieldRules(): a rule without a string value (or with -1) is no rule, the first select of a double select
 * has no condition, its "_second" rule only asks for a value, and the custom dates of the session grid do not apply.
 *
 * @return array{filters: GridFilter[], extra_filters: ExtraFieldFilter[], group_operator: string, search_filter: GridFilter|null}
 */
function getUserReportGridOptions(): array
{
    $options = [
        'filters' => [],
        'extra_filters' => [],
        'group_operator' => 'AND',
        'search_filter' => null,
    ];

    $search = $_REQUEST['_search'] ?? false;
    $forceSearch = $_REQUEST['_force_search'] ?? false;
    if (!empty($search)) {
        $search = 'true';
    }
    if (!(($search || $forceSearch) && 'false' !== $search)) {
        return $options;
    }

    $clean = static fn ($field): string => preg_replace('/[^a-zA-Z0-9_.]/', '', (string) $field);
    $searchField = $clean($_REQUEST['searchField'] ?? '');
    if ('' !== $searchField) {
        $options['search_filter'] = new GridFilter(
            $searchField,
            (string) ($_REQUEST['searchOper'] ?? ''),
            (string) ($_REQUEST['searchString'] ?? '')
        );
    }

    $filters = isset($_REQUEST['filters']) && !is_array($_REQUEST['filters']) ? json_decode((string) $_REQUEST['filters']) : false;
    if (isset($_REQUEST['filters2']) && !is_array($_REQUEST['filters2'])) {
        $filters = json_decode((string) $_REQUEST['filters2']);
    }
    if (!is_object($filters)) {
        return $options;
    }

    $options['group_operator'] = isset($filters->groupOp) && 'OR' === strtoupper((string) $filters->groupOp) ? 'OR' : 'AND';
    $extraField = new ExtraField('user');
    foreach (is_array($filters->rules ?? null) ? $filters->rules : [] as $rule) {
        if (!is_object($rule)) {
            continue;
        }
        $field = (string) ($rule->field ?? '');
        $operator = (string) ($rule->op ?? '');
        if (in_array($field, ['extra_access_start_date', 'extra_access_end_date'], true)) {
            continue;
        }

        if (false === strpos($field, 'extra_')) {
            // A column of the grid: a rule without a string value (or with -1) is no rule.
            if (isset($rule->data) && is_string($rule->data) && -1 != $rule->data && '' !== $clean($field)) {
                $options['filters'][] = new GridFilter($clean($field), $operator, $rule->data);
            }

            continue;
        }

        // An extra field of the user: "extra_<variable>", "extra_<variable>_second" for a double select.
        $variable = str_replace(['_second', 'extra_'], '', $field);
        $info = $extraField->get_handler_field_info_by_field_variable($variable);
        if (empty($info)) {
            continue;
        }
        $fieldId = (int) $info['id'];
        if (false !== strpos($field, '_second')) {
            $options['extra_filters'][] = new ExtraFieldFilter($fieldId, ExtraFieldFilter::ANY);

            continue;
        }
        if (!isset($rule->data) || (is_int($rule->data) && -1 === $rule->data)) {
            continue;
        }
        $values = array_values(array_map('strval', array_filter((array) $rule->data, 'is_scalar')));
        if ([] === $values) {
            continue;
        }

        switch ((int) $info['value_type']) {
            case ExtraField::FIELD_TYPE_DOUBLE_SELECT:
                // The first select of a double select has never produced a condition
                break;
            case ExtraField::FIELD_TYPE_TAG:
                $options['extra_filters'][] = new ExtraFieldFilter($fieldId, ExtraFieldFilter::TAG, $operator, $values);
                break;
            case ExtraField::FIELD_TYPE_SELECT:
                $options['extra_filters'][] = new ExtraFieldFilter($fieldId, ExtraFieldFilter::OPTION, $operator, $values);
                break;
            default:
                $options['extra_filters'][] = new ExtraFieldFilter($fieldId, ExtraFieldFilter::VALUE, $operator, $values);
                break;
        }
    }

    return $options;
}

// If there is no search request sent by jqgrid, $where should be empty
$whereCondition = '';
$operation = isset($_REQUEST['oper']) ? $_REQUEST['oper'] : false;
$exportFormat = isset($_REQUEST['export_format']) ? $_REQUEST['export_format'] : 'csv';
$searchField = isset($_REQUEST['searchField']) ? $_REQUEST['searchField'] : false;
$searchOperator = isset($_REQUEST['searchOper']) ? $_REQUEST['searchOper'] : false;
$searchString = isset($_REQUEST['searchString']) ? $_REQUEST['searchString'] : false;
$search = isset($_REQUEST['_search']) ? $_REQUEST['_search'] : false;
$forceSearch = isset($_REQUEST['_force_search']) ? $_REQUEST['_force_search'] : false;
$extra_fields = [];
$accessStartDate = '';
$accessEndDate = '';
$overwriteColumnHeaderExport = [];

if (!empty($search)) {
    $search = 'true';
}

if (($search || $forceSearch) && ('false' !== $search)) {
    $whereCondition = ' 1 = 1 ';
    $whereConditionInForm = getWhereClause(
        $searchField,
        $searchOperator,
        $searchString
    );

    if (!empty($whereConditionInForm)) {
        $whereCondition .= ' AND ( ';
        $whereCondition .= '  ('.$whereConditionInForm.') ';
    }
    $filters = isset($_REQUEST['filters']) && !is_array($_REQUEST['filters']) ? json_decode(
        $_REQUEST['filters']
    ) : false;
    if (isset($_REQUEST['filters2'])) {
        $filters = json_decode($_REQUEST['filters2']);
    }

    if (!empty($filters) && isset($filters->groupOp)) {
        $op = strtoupper((string) $filters->groupOp);
        $filters->groupOp = in_array($op, ['AND', 'OR'], true) ? $op : 'AND';
    }

    if (!empty($filters)) {
        if (in_array(
            $action,
            [
                'get_user_course_report_resumed',
                'get_user_course_report',
                'get_questions',
                'get_sessions',
            ]
        )) {
            switch ($action) {
                case 'get_user_course_report_resumed':
                case 'get_user_course_report':
                    $type = 'user';
                    break;
                case 'get_questions':
                    $type = 'question';
                    break;
                case 'get_sessions':
                    $type = 'session';
                    break;
            }

            if (!empty($type)) {
                // Extra field.
                $extraField = new ExtraField($type);

                if (is_object($filters)
                    && property_exists($filters, 'rules')
                    && is_array($filters->rules)
                    && !empty($filters->rules)
                ) {
                    foreach ($filters->rules as $key => $data) {
                        if (empty($data)) {
                            continue;
                        }
                        if ('extra_access_start_date' === $data->field) {
                            $accessStartDate = $data->data;
                        }

                        if ('extra_access_end_date' === $data->field) {
                            $accessEndDate = $data->data;
                        }

                        if (in_array($data->field, $toRemove)) {
                            unset($filters->rules[$key]);
                        }
                    }
                }

                $result = $extraField->getExtraFieldRules($filters, 'extra_');

                $extra_fields = $result['extra_fields'];
                $condition_array = $result['condition_array'];
                $extraCondition = '';
                if (!empty($condition_array)) {
                    $extraCondition = $filters->groupOp.' ( ';
                    $extraCondition .= implode($filters->groupOp, $condition_array);
                    $extraCondition .= ' ) ';
                }
                $whereCondition .= $extraCondition;

                // Question field
                $resultQuestion = $extraField->getExtraFieldRules(
                    $filters,
                    'question_'
                );
                $questionFields = $resultQuestion['extra_fields'];
                $condition_array = $resultQuestion['condition_array'];

                $extraQuestionCondition = '';
                if (!empty($condition_array)) {
                    $extraQuestionCondition = $filters->groupOp.' ( ';
                    $extraQuestionCondition .= implode($filters->groupOp, $condition_array);
                    $extraQuestionCondition .= ' ) ';
                    // Remove conditions already added
                    $extraQuestionCondition = str_replace(
                        $extraCondition,
                        '',
                        $extraQuestionCondition
                    );
                }

                $whereCondition .= $extraQuestionCondition;

                if (!empty($filters->custom_dates)) {
                    $userStartDateMinus = isset($filters->custom_dates->start_date)
                        ? Database::escape_string($filters->custom_dates->start_date)
                        : null;
                    $userEndDatePlus = isset($filters->custom_dates->end_date)
                        ? Database::escape_string($filters->custom_dates->end_date)
                        : null;

                    if ($userStartDateMinus) {
                        if (!$userEndDatePlus) {
                            $whereCondition .= " AND (
                                (s.access_start_date >= '$userStartDateMinus') OR
                                ((s.access_start_date = '' OR s.access_start_date IS NULL) AND (s.access_end_date = '' OR s.access_end_date IS NULL))
                            )";
                        } else {
                            $whereCondition .= " AND (
                                (s.access_start_date >= '$userStartDateMinus' AND s.access_end_date < '$userEndDatePlus') OR
                                (s.access_start_date >= '$userStartDateMinus' AND (s.access_end_date = '' OR s.access_end_date IS NULL)) OR
                                ((s.access_start_date = '' OR s.access_start_date IS NULL) AND (s.access_end_date = '' OR s.access_end_date IS NULL))
                            )";
                        }
                    }
                }
            }
        } elseif (!empty($filters->rules)) {
            $whereCondition .= ' AND ( ';
            $counter = 0;
            foreach ($filters->rules as $key => $rule) {
                $whereCondition .= getWhereClause(
                    $rule->field,
                    $rule->op,
                    $rule->data
                );

                if ($counter < count($filters->rules) - 1) {
                    $whereCondition .= $filters->groupOp;
                }
                $counter++;
            }
            $whereCondition .= ' ) ';
        }
    }

    if (!empty($whereConditionInForm)) {
        $whereCondition .= ' ) ';
    }
}

// get index row - i.e. user click to sort $sord = $_GET['sord'];
// get the direction
if (!$sidx) {
    $sidx = 1;
}
$options = [];

//2. Selecting the count FIRST
//@todo rework this

switch ($action) {
    case 'get_exercise_categories':
        $courseId = isset($_REQUEST['c_id']) ? $_REQUEST['c_id'] : 0;
        $repo = Container::getQuizCategoryRepository();
        $courseEntity = api_get_course_entity($courseId);
        // Close the session as we don't need it any further
        session_write_close();

        $qb = $repo->getResourcesByCourse($courseEntity);
        $count = $qb->select('COUNT(resource)')->getQuery()->getSingleScalarResult();

        break;
    case 'get_calendar_users':
        // Close the session as we don't need it any further
        session_write_close();
        $calendarPlugin = LearningCalendarPlugin::create();
        $id = isset($_REQUEST['id']) ? $_REQUEST['id'] : 0;
        $count = $calendarPlugin->getUsersPerCalendarCount($id);
        break;
    case 'get_usergroups_users':
        $usergroup = isset($usergroupAjax) && $usergroupAjax instanceof UserGroupModel
            ? $usergroupAjax
            : new UserGroupModel();

        $id = isset($_REQUEST['id']) ? (int) $_REQUEST['id'] : 0;

        $count = (int) $usergroup->getUserGroupUsers($id, true);

        if (0 === $count) {
            $members = $usergroup->get_users_by_usergroup($id);
            $count = is_array($members) ? count($members) : 0;
        }
        break;
    case 'get_learning_path_calendars':
        $calendarPlugin = LearningCalendarPlugin::create();
        $count = $calendarPlugin->getCalendarCount();
        break;
    case 'course_log_events':
        $courseId = api_get_course_int_id();
        if (empty($courseId)) {
            exit;
        }
        $sessionId = api_get_session_id();
        if (!api_is_allowed_to_edit()) {
            exit;
        }
        // Close the session as we don't need it any further
        session_write_close();
        $count = Statistics::getNumberOfActivities($courseId, $sessionId);
        break;
    case 'get_programmed_announcements':
        $object = new ScheduledAnnouncement();
        $count = (int) Container::getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM scheduled_announcements WHERE session_id = ? AND date IS NOT NULL',
            [(int) ($_REQUEST['session_id'] ?? 0)]
        );
        break;
    case 'get_group_reporting':
        $course_id = isset($_REQUEST['course_id']) ? $_REQUEST['course_id'] : null;
        $group_id = isset($_REQUEST['gidReq']) ? $_REQUEST['gidReq'] : null;
        $sessionId = isset($_REQUEST['session_id']) ? $_REQUEST['session_id'] : null;
        $count = Tracking::get_group_reporting(
            $course_id,
            $sessionId,
            $group_id,
            'count'
        );
        break;
    case 'get_user_course_report':
    case 'get_user_course_report_resumed':
        $userNotAllowed = !api_is_hrm()
            && !api_is_student_boss()
            && !api_is_platform_admin(false, true);

        if ($userNotAllowed) {
            exit;
        }
        $userId = api_get_user_id();
        $sessionId = isset($_GET['session_id']) ? (int) $_GET['session_id'] : 0;
        $courseCodeList = [];
        $userIdList = [];
        $sessionIdList = [];
        $searchByGroups = false;

        if (api_is_hrm()) {
            if (api_hrm_can_access_all_session_content()) {
                $userList = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
                    'drh_all',
                    api_get_user_id()
                );

                if (!empty($userList)) {
                    foreach ($userList as $user) {
                        $userIdList[] = $user['user_id'];
                    }
                }

                $courseList = SessionManager::getAllCoursesFollowedByUser(
                    api_get_user_id(),
                    null
                );
                if (!empty($courseList)) {
                    foreach ($courseList as $course) {
                        $courseCodeList[] = $course['code'];
                    }
                }
            } else {
                $userList = UserManager::get_users_followed_by_hrm(
                    api_get_user_id(),
                    applyReportingWorkflowSetting: true
                );
                if (!empty($userList)) {
                    $userIdList = array_keys($userList);
                }

                $courseList = CourseManager::get_courses_followed_by_hrm(api_get_user_id());
                if (!empty($courseList)) {
                    $courseCodeList = array_keys($courseList);
                }
            }

            if (empty($userIdList) || empty($courseCodeList)) {
                exit;
            }
        } elseif (api_is_student_boss()) {
            $supervisorStudents = UserManager::getUsersFollowedByUser(
                api_get_user_id(),
                api_is_student_boss() ? null : STUDENT,
                false,
                false,
                false,
                null,
                null,
                null,
                null,
                1,
                null,
                api_is_student_boss() ? STUDENT_BOSS : COURSEMANAGER,
                null
            );
            $supervisorStudents = array_column($supervisorStudents, 'user_id');

            // An empty list means "no restriction" for the call below: a boss who follows nobody must see nothing.
            $userIdList = [];
            if (!empty($supervisorStudents)) {
                //get students with course or session
                $userIdList = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
                    'admin',
                    null,
                    false,
                    null,
                    null,
                    null,
                    'asc',
                    null,
                    null,
                    null,
                    [],
                    $supervisorStudents,
                    5
                );
                // Never show a user the boss does not follow.
                $userIdList = array_values(
                    array_intersect(array_column($userIdList, 'user_id'), array_map('intval', $supervisorStudents))
                );
            }

            //get students session courses
            if (-1 == $sessionId) {
                $sessionList = SessionManager::get_sessions_list();
                $sessionIdList = array_column($sessionList, 'id');

                $courseCodeList = [];
                foreach ($sessionList as $session) {
                    $courses = SessionManager::get_course_list_by_session_id($session['id']);
                    $courseCodeList = array_merge($courseCodeList, array_column($courses, 'code'));
                }
            }

            $searchByGroups = true;
        } elseif (api_is_platform_admin()) {
            // Get students with course or session
            $userIdList = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
                'admin',
                null,
                false,
                null,
                null,
                null,
                'asc',
                null,
                null,
                null,
                [],
                [],
                5
            );
            $userIdList = array_column($userIdList, 'user_id');

            //get students session courses
            if (-1 == $sessionId) {
                $sessionList = SessionManager::get_sessions_list();
                $sessionIdList = array_column($sessionList, 'id');
                $courseCodeList = [];
                foreach ($sessionList as $session) {
                    $courses = SessionManager::get_course_list_by_session_id($session['id']);
                    $courseCodeList = array_merge(
                        $courseCodeList,
                        array_column($courses, 'code')
                    );
                }
            }
            $searchByGroups = true;
        }

        if ($searchByGroups) {
            $userGroup = new UserGroupModel();
            $userIdList = array_merge(
                $userIdList,
                $userGroup->getGroupUsersByUser(api_get_user_id())
            );
        }

        if (is_array($userIdList)) {
            $userIdList = array_unique($userIdList);
        }

        if (api_is_student_boss()) {
            $userCourses = [];
            foreach ($userIdList as $userId) {
                $userCourses = array_merge(
                    $userCourses,
                    CourseManager::get_courses_list_by_user_id($userId, true)
                );

                $userSessions = SessionManager::getSessionsFollowedByUser($userId);

                $sessionIdList = array_merge(
                    $sessionIdList,
                    array_column($userSessions, 'id')
                );
            }
            $courseCodeList = array_column($userCourses, 'code');
        }

        if (!empty($courseCodeList)) {
            $courseCodeList = array_unique($courseCodeList);
        }

        if (!empty($sessionIdList)) {
            $sessionIdList = array_unique($sessionIdList);
        }

        if (api_is_student_boss() && empty($userIdList)) {
            $count = 0;
            break;
        }

        if ('get_user_course_report' == $action) {
            $count = CourseManager::get_count_user_list_from_course_code(
                false,
                null,
                $courseCodeList,
                $userIdList,
                $sessionIdList,
                getUserReportGridOptions()
            );
        } else {
            $count = CourseManager::get_count_user_list_from_course_code(
                true,
                ['ruc'],
                $courseCodeList,
                $userIdList,
                $sessionIdList,
                getUserReportGridOptions()
            );
        }
        break;
    case 'get_work_teacher':
        $countResult = getWorkListTeacher(0, $limit, null, null, $whereCondition, true);
        $count = is_array($countResult) ? count($countResult) : (int) $countResult;
        break;
    case 'get_work_student':
        $count = getWorkListStudent(0, $limit, null, null, $whereCondition, true);
        break;
    case 'get_all_work_student':
        $withResults = isset($_REQUEST['with_results']) ? (int) $_REQUEST['with_results'] : 0;
        $count = getAllWorkListStudent(0, $limit, null, null, $whereCondition, true, $withResults);
        break;
    case 'get_work_user_list_all':
        $work_id = $_REQUEST['work_id'];
        $count = get_count_work($work_id);
        break;
    case 'get_work_pending_list':
        $courseId = !empty($_REQUEST['course']) ? (int) $_REQUEST['course'] : null;
        $status = !empty($_REQUEST['status']) ? (int) $_REQUEST['status'] : 0;

        $count = getPendingWorkList(
            null,
            null,
            null,
            null,
            $whereCondition,
            true,
            $courseId,
            $status
        );
        break;
    case 'get_work_user_list_others':
        $work_id = $_REQUEST['work_id'];
        $count = get_count_work($work_id, api_get_user_id());
        break;
    case 'get_work_user_list':
        $work_id = $_REQUEST['work_id'];
        $courseInfo = api_get_course_info();
        $documents = getAllDocumentToWork($work_id, api_get_course_int_id());

        if ('1 = 1' === trim($whereCondition)) {
            $whereCondition = '';
        }

        if (empty($documents)) {
            $whereCondition .= " AND u.id = ".api_get_user_id();
            $count = get_work_user_list(
                0,
                $limit,
                null,
                null,
                $work_id,
                $whereCondition,
                null,
                true
            );
        } else {
            $count = get_work_user_list_from_documents(
                0,
                $limit,
                null,
                null,
                $work_id,
                api_get_user_id(),
                $whereCondition,
                true
            );
        }
        break;
    case 'get_work_student_list_overview':
        if (!(api_is_allowed_to_edit() || api_is_coach())) {
            return 0;
        }
        $workId = isset($_GET['work_id']) ? $_GET['work_id'] : null;
        $count = getWorkUserListData(
            $workId,
            api_get_course_id(),
            api_get_session_id(),
            api_get_group_id(),
            0,
            $limit,
            null,
            null,
            true
        );
        break;
    case 'get_exercise_pending_results':
        if (false === api_is_teacher()) {
            exit;
        }

        $courseId = (int) ($_REQUEST['course_id'] ?? 0);
        // The access check above was made for the current course: the grid cannot count another one.
        if (!empty($courseId) && $courseId !== (int) api_get_course_int_id()) {
            api_not_allowed(true);
        }
        $exerciseId = (int) ($_REQUEST['exercise_id'] ?? 0);
        $status = $_REQUEST['status'] ?? 0;

        $count = ExerciseLib::get_count_exam_results(
            $exerciseId,
            getExamResultsGridConditions(),
            $courseId,
            false,
            true,
            $status
        );

        break;
    case 'get_exercise_results':
        $exercise_id = $_REQUEST['exerciseId'];

        $courseId = (int) ($_REQUEST['course_id'] ?? 0);
        $exerciseId = $_REQUEST['exercise_id'] ?? 0;
        $status = $_REQUEST['status'] ?? 0;

        $count = ExerciseLib::get_count_exam_results(
            $exercise_id,
            getExamResultsGridConditions(),
            api_get_course_int_id()
        );
        break;
    case 'get_exercise_results_report':
        api_protect_admin_script();

        $exerciseId = isset($_REQUEST['exercise_id']) ? (int) $_REQUEST['exercise_id'] : 0;
        $courseId = isset($_REQUEST['course_id']) ? (int) $_REQUEST['course_id'] : 0;
        $courseInfo = [];

        if (!empty($courseId)) {
            $courseInfo = api_get_course_info_by_id($courseId);
        } else {
            $fallbackCourseId = isset($_REQUEST['cid']) ? (int) $_REQUEST['cid'] : 0;
            if (!empty($fallbackCourseId)) {
                $courseInfo = api_get_course_info_by_id($fallbackCourseId);
            }
        }

        if (empty($exerciseId) || empty($courseInfo)) {
            $count = 0;
            break;
        }

        $count = ExerciseLib::get_count_exam_results(
            $exerciseId,
            getExamResultsReportConditions((string) ($_REQUEST['start_date'] ?? '')),
            $courseInfo['real_id'],
            true
        );
        break;
    case 'get_sessions':
        $listType = isset($_REQUEST['list_type']) ? $_REQUEST['list_type'] : 'simple';
        $language = isset($_REQUEST['lang']) ? $_REQUEST['lang'] : '';
        $order = isset($_REQUEST['order']) ? $_REQUEST['order'] : '';

        $sessionColumns = SessionManager::getGridColumns($listType);
        $columns = $sessionColumns['simple_column_name'];

        $loadExtraFields = isset($_REQUEST['load_extra_field']) ? $_REQUEST['load_extra_field'] : '';
        $extraFieldsToLoad = [];
        if (!empty($loadExtraFields)) {
            $loadExtraFields = explode(',', $loadExtraFields);
            foreach ($loadExtraFields as $fieldId) {
                $extraField = new ExtraField('session');
                $fieldData = $extraField->get($fieldId);
                $extraFieldsToLoad[] = $fieldData;
            }
        }

        if (isset($filters->filter_status)) {
            $sStatus = (int) $filters->filter_status;
            $whereCondition .= ' AND s.status = '.$sStatus;
        } else {
            if ($listType === 'custom') {
                $whereCondition .= ' AND (s.status IN ("'.SessionManager::STATUS_PLANNED.'", "'.SessionManager::STATUS_PROGRESS.'") ) ';
            }
        }

        switch ($listType) {
            case 'replication':
            case 'custom':
            case 'simple':
                $count = SessionManager::getSessionsForAdmin(
                    api_get_user_id(),
                    getSessionGridOptions('', '', 0, 0, $listType, false),
                    true,
                    [],
                    $listType,
                    $extraFieldsToLoad,
                    $search,
                    $language
                );
                break;
            case 'active':
            case 'close':
            case 'all':
            default:
                $count = SessionManager::formatSessionsAdminForGrid(
                    getSessionGridOptions('', '', 0, 0, $listType, false),
                    true,
                    [],
                    [],
                    $listType
                );
                break;
        }
        break;
    case 'get_session_lp_progress':
    case 'get_session_progress':
        //@TODO replace this for a more efficient function (not retrieving the whole data)
        $course = api_get_course_info_by_id($_GET['course_id']);
        $users = CourseManager::get_student_list_from_course_code(
            $course['code'],
            true,
            $_GET['session_id'],
            $_GET['date_from'],
            $_GET['date_to']
        );
        $count = count($users);
        break;
    case 'get_exercise_progress':
        //@TODO replace this for a more efficient function (not retrieving the whole data)
        // The count follows the search rules of the grid, but has neither sort nor page.
        $records = Tracking::get_exercise_progress(
            $_GET['session_id'],
            $_GET['course_id'],
            $_GET['exercise_id'],
            $_GET['date_from'],
            $_GET['date_to'],
            array_diff_key(getReportGridOptions('', '', 0, 0), ['order' => true, 'limit' => true])
        );
        $count = count($records);
        break;
    case 'get_session_access_overview':
        // Close the session as we don't need it any further
        session_write_close();
        //@TODO replace this for a more efficient function (not retrieving the whole data)
        $records = SessionManager::get_user_data_access_tracking_overview(
            $_GET['session_id'],
            $_GET['course_id'],
            $_GET['student_id'],
            $_GET['profile'],
            $_GET['date_from'],
            $_GET['date_to'],
            $options
        );
        $count = count($records);
        break;
    case 'get_survey_overview':
        //@TODO replace this for a more efficient function (not retrieving the whole data)
        $records = SessionManager::get_survey_overview(
            $_GET['session_id'],
            $_GET['course_id'],
            $_GET['survey_id'],
            $_GET['date_from'],
            $_GET['date_to'],
            $options
        );
        $count = count($records);
        break;
    case 'get_exercise_grade':
        //@TODO replace this for a more efficient function (not retrieving the whole data)
        $course = api_get_course_info_by_id($_GET['course_id']);
        $users = CourseManager::get_student_list_from_course_code(
            $course['code'],
            true,
            $_GET['session_id']
        );

        $count = count($users);
        break;
    case 'get_extra_fields':
        // Close the session as we don't need it any further
        session_write_close();
        $type = $_REQUEST['type'];
        $obj = new ExtraField($type);
        $count = $obj->get_count();
        break;
    case 'get_extra_field_options':
        // Close the session as we don't need it any further
        session_write_close();
        $type = $_REQUEST['type'];
        $field_id = $_REQUEST['field_id'];
        $obj = new ExtraFieldOption($type);
        $count = $obj->get_count_by_field_id($field_id);
        break;
    case 'get_gradebooks':
        // Close the session as we don't need it any further
        session_write_close();
        $obj = new Gradebook();
        $count = $obj->get_count();
        break;
    case 'get_careers':
        // Close the session as we don't need it any further
        session_write_close();
        $obj = new Career();
        $count = $obj->get_count();
        break;
    case 'get_promotions':
        // Close the session as we don't need it any further
        session_write_close();
        $obj = new Promotion();
        $count = $obj->get_count();
        break;
    case 'get_mail_template':
        // Close the session as we don't need it any further
        session_write_close();
        $obj = new MailTemplateManager();
        $count = $obj->get_count();
        break;
    case 'get_grade_models':
        // Close the session as we don't need it any further
        session_write_close();
        $obj = new GradeModel();
        $count = $obj->get_count();
        break;
    case 'get_usergroups':
        // Close the session as we don't need it any further
        session_write_close();
        $obj = new UserGroupModel();
        $obj->protectScript();
        [$gridFilters, $gridGroupOperator, $gridSearchFilter] = getUserGroupGridFilters();
        $count = $obj->get_count($gridFilters, $gridGroupOperator, $gridSearchFilter);
        break;
    case 'get_usergroups_teacher':
        // Close the session as we don't need it any further
        session_write_close();
        $obj = new UserGroupModel();
        $obj->protectScript(null, false, true);
        $type = isset($_REQUEST['type']) ? $_REQUEST['type'] : 'registered';
        $groupFilter = isset($_REQUEST['group_filter']) ? (int) $_REQUEST['group_filter'] : 0;
        $keyword = isset($_REQUEST['keyword']) ? $_REQUEST['keyword'] : '';

        $course_id = api_get_course_int_id();
        $sessionId = api_get_session_id();
        // Close the session as we don't need it any further
        session_write_close();
        $options = [];
        $options['course_id'] = $course_id;
        $options['session_id'] = $sessionId;

        switch ($type) {
            case 'not_registered':
                if (empty($sessionId)) {
                    $options['where'] = [' course_id IS NULL OR course_id <> ? ' => $course_id];
                } else {
                    $options['where'] = [' session_id IS NULL OR session_id <> ? ' => $sessionId];
                }
                if (!empty($keyword)) {
                    $options['where']['AND title like %?% '] = $keyword;
                }
                $count = $obj->getUserGroupNotInCourse(
                    $options,
                    $groupFilter,
                    true
                );
                break;
            case 'registered':
                if (empty($sessionId)) {
                    $options['where'] = [' usergroup.course_id = ? ' => $course_id];
                } else {
                    $options['where'] = [' usergroup.session_id = ? ' => $sessionId];
                }
                $count = $obj->getUserGroupInCourse(
                    $options,
                    $groupFilter,
                    true
                );
                break;
        }
        break;
    default:
        exit;
}

// 3. Calculating first, end, etc
$total_pages = 0;
if ($count > 0) {
    if (!empty($limit)) {
        $total_pages = ceil((float) $count / (float) $limit);
    }
}
if ($page > $total_pages) {
    $page = $total_pages;
}

$start = $limit * $page - $limit;
if ($start < 0) {
    $start = 0;
}

//4. Deleting an element if the user wants to
if (isset($_REQUEST['oper']) && 'del' == $_REQUEST['oper']) {
    $obj->delete($_REQUEST['id']);
}

$is_allowedToEdit = api_is_allowed_to_edit(null, true) || api_is_allowed_to_edit(true) || api_is_hrm();

//5. Querying the DB for the elements
$columns = [];

switch ($action) {
    case 'get_exercise_categories':
        $columns = ['title', 'actions'];
        $qb = $repo->getResourcesByCourse(api_get_course_entity($courseId));
        $items = $qb->getQuery()->getResult();
        /** @var CQuizCategory $item */
        $result = [];
        foreach ($items as $item) {
            $result[] = [
                'id' => $item->getId(),
                'title' => $item->getTitle(),
            ];
        }
        break;
    case 'get_calendar_users':
        $columns = ['firstname', 'lastname', 'exam'];
        $result = $calendarPlugin->getUsersPerCalendar($id);
        break;
    case 'get_usergroups_users':
        $usergroup = isset($usergroupAjax) && $usergroupAjax instanceof UserGroupModel
            ? $usergroupAjax
            : new UserGroupModel();

        $id = isset($_REQUEST['id']) ? (int) $_REQUEST['id'] : 0;
        $columns = ['title', 'actions'];

        if ('true' === api_get_plugin_setting('learning_calendar', 'enabled')) {
            $columns = [
                'title',
                'calendar',
                'gradebook_items',
                'time_spent',
                'lp_day_completed',
                'days_diff',
                'actions',
                'calendar_id',
            ];
        }

        $result = $usergroup->getUserGroupUsers($id, false, $start, $limit);

        if (empty($result)) {
            $members = $usergroup->get_users_by_usergroup($id);
            $members = is_array($members) ? $members : [];

            $fallbackResult = [];
            $position = 0;

            foreach ($members as $memberKey => $member) {
                $userId = 0;
                $fullName = '';

                if (is_array($member)) {
                    if (!empty($member['user_id'])) {
                        $userId = (int) $member['user_id'];
                    } elseif (!empty($member['id_user'])) {
                        $userId = (int) $member['id_user'];
                    } elseif (!empty($member['id'])) {
                        $userId = (int) $member['id'];
                    }

                    $fullName = trim($member['complete_name'] ?? '');
                    if (empty($fullName)) {
                        $firstName = trim($member['firstname'] ?? '');
                        $lastName = trim($member['lastname'] ?? '');
                        $fullName = trim($firstName.' '.$lastName);
                    }

                    if (empty($fullName)) {
                        $fullName = trim($member['username'] ?? '');
                    }
                } elseif (is_numeric($member)) {
                    $userId = (int) $member;
                } elseif (is_string($member)) {
                    $fullName = trim($member);
                }

                // Important: preserve user id when it comes as the array key.
                if ($userId <= 0 && is_numeric($memberKey) && (int) $memberKey > 0) {
                    $userId = (int) $memberKey;
                }

                if ($userId > 0) {
                    $userInfo = api_get_user_info($userId);

                    if (empty($fullName)) {
                        $fullName = trim($userInfo['complete_name'] ?? '');
                        if (empty($fullName)) {
                            $firstName = trim($userInfo['firstname'] ?? '');
                            $lastName = trim($userInfo['lastname'] ?? '');
                            $fullName = trim($firstName.' '.$lastName);
                        }
                        if (empty($fullName)) {
                            $fullName = $userInfo['username'] ?? '';
                        }
                    }
                }

                if (empty($fullName)) {
                    $fullName = $userId > 0 ? 'User #'.$userId : 'User '.($position + 1);
                }

                $row = [
                    'id' => $userId > 0 ? $userId : 'member_'.$position,
                    'title' => $fullName,
                    'actions' => '',
                ];

                if ('true' === api_get_plugin_setting('learning_calendar', 'enabled')) {
                    $row['calendar'] = '';
                    $row['gradebook_items'] = '';
                    $row['time_spent'] = '';
                    $row['lp_day_completed'] = '';
                    $row['days_diff'] = '';
                    $row['calendar_id'] = 0;
                }

                $fallbackResult[] = $row;
                $position++;
            }

            $result = array_slice($fallbackResult, $start, $limit);
        }
        break;
    case 'get_learning_path_calendars':
        $columns = ['title', 'total_hours', 'minutes_per_day', 'actions'];
        $sidx = in_array($sidx, $columns) ? $sidx : 'title';
        $result = $calendarPlugin->getCalendars(
            $start,
            $limit,
            $sidx,
            $sord
        );
        break;
    case 'course_log_events':
        $columns = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        $sidx = in_array($sidx, $columns) ? $sidx : '0';
        $result = Statistics::getActivitiesData(
            $start,
            $limit,
            $sidx,
            $sord,
            $courseId,
            $sessionId
        );
        break;
    case 'get_programmed_announcements':
        $columns = ['subject', 'date', 'sent', 'actions'];
        $sessionId = isset($_REQUEST['session_id']) ? (int) $_REQUEST['session_id'] : 0;

        $sidx = in_array($sidx, ['subject', 'date', 'sent'], true) ? $sidx : 'subject';
        $result = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('*')->from('scheduled_announcements')
            ->where('session_id = :sessionId AND date IS NOT NULL')
            ->setParameter('sessionId', $sessionId)
            ->orderBy($sidx, $sord)
            ->setFirstResult(max(0, (int) $start))->setMaxResults(max(1, (int) $limit))
            ->executeQuery()->fetchAllAssociative();
        if ($result) {
            foreach ($result as &$item) {
                $item['sent'] = 1 == $item['sent'] ? get_lang('Yes') : get_lang('No');
                $item['date'] = api_get_local_time($item['date']);
            }
        }
        break;
    case 'get_group_reporting':
        $columns = ['title', 'time', 'progress', 'score', 'works', 'messages', 'actions'];
        $sidx = in_array($sidx, $columns) ? $sidx : 'title';

        $result = Tracking::get_group_reporting(
            $course_id,
            $sessionId,
            $group_id,
            'all',
            $start,
            $limit,
            $sidx,
            $sord,
            $whereCondition
        );
        break;
    case 'get_user_course_report_resumed':
        $columns = [
            'extra_ruc',
            'training_hours',
            'count_users',
            'count_users_registered',
            'average_hours_per_user',
            'count_certificates',
        ];

        $column_names = [
            get_lang('Company'),
            get_lang('Hours of accumulated training'),
            get_lang('Subscriptions count'),
            get_lang('Users count'),
            get_lang('Avg hours/student'),
            get_lang('Certificates count'),
        ];

        $userExtraFields = UserManager::get_extra_fields(
            0,
            100,
            null,
            'ASC',
            true,
            true
        );

        if (!empty($userExtraFields)) {
            foreach ($userExtraFields as $extra) {
                if ('ruc' == $extra['1']) {
                    continue;
                }
                $columns[] = $extra['1'];
                $column_names[] = $extra['3'];
            }
        }

        if (api_is_student_boss() && empty($userIdList)) {
            $result = [];
            break;
        }

        $result = CourseManager::get_user_list_from_course_code(
            null,
            null,
            [$start, $limit],
            null,
            null,
            null,
            true,
            true,
            ['ruc'],
            $courseCodeList,
            $userIdList,
            null,
            $sessionIdList,
            null,
            getUserReportGridOptions()
        );

        $new_result = [];
        if (!empty($result)) {
            foreach ($result as $row) {
                $row['training_hours'] = api_time_to_hms($row['training_hours']);
                $row['average_hours_per_user'] = api_time_to_hms($row['average_hours_per_user']);
                $new_result[] = $row;
            }
            $result = $new_result;
        }
        break;
    case 'get_user_course_report':
        $columns = [
            'course',
            'user',
            'email',
            'time',
            'certificate',
            'progress_100',
            'progress',
        ];
        $column_names = [
            get_lang('Course'),
            get_lang('User'),
            get_lang('E-mail'),
            get_lang('Man hours'),
            get_lang('Generated certificate'),
            get_lang('Approved'),
            get_lang('Course progress'),
        ];

        $userExtraFields = UserManager::get_extra_fields(
            0,
            100,
            null,
            'ASC',
            true,
            true
        );
        if (!empty($userExtraFields)) {
            foreach ($userExtraFields as $extra) {
                $columns[] = $extra['1'];
                $column_names[] = $extra['3'];
            }
        }

        if (api_is_student_boss()) {
            $columns[] = 'group';
            $column_names[] = get_lang('Group');
        }

        if (!in_array($sidx, ['title'])) {
            $sidx = 'title';
        }

        if (api_is_student_boss() && empty($userIdList)) {
            $result = [];
            break;
        }

        //get sessions
        $sessions = [];
        if (count($sessionIdList) > 0) {
            $sessions = CourseManager::get_user_list_from_course_code(
                null,
                null,
                [$start, $limit],
                [$sidx => $sord],
                null,
                null,
                true,
                false,
                null,
                $courseCodeList,
                $userIdList,
                null,
                $sessionIdList,
                null,
                getUserReportGridOptions()
            );
        }

        //get courses
        $courses = CourseManager::get_user_list_from_course_code(
            null,
            null,
            [$start, $limit],
            [$sidx => $sord],
            null,
            null,
            true,
            false,
            null,
            [],
            $userIdList,
            null,
            null,
            null,
            getUserReportGridOptions()
        );

        //merge courses and sessions
        $result = array_merge($sessions, $courses);

        if (api_is_student_boss()) {
            $userGroup = new UserGroupModel();
            foreach ($result as &$item) {
                $userGroups = $userGroup->get_groups_by_user($item['user_id']);
                $item['group'] = implode(", ", array_column($userGroups, 'title'));
                unset($item['user_id']);
            }
        }

        break;
    case 'get_work_teacher':
        $columns = [
            'type',
            'title',
            'sent_date',
            'expires_on',
            'amount',
            'actions',
        ];
        $sidx = in_array($sidx, $columns) ? $sidx : 'title';
        $result = getWorkListTeacher(
            $start,
            $limit,
            $sidx,
            $sord,
            $whereCondition
        );
        break;
    case 'get_work_student':
        $columns = [
            'type',
            'title',
            'expires_on',
            'feedback',
            'last_upload',
            'others',
        ];
        $sidx = in_array($sidx, $columns) ? $sidx : 'title';
        $result = getWorkListStudent(
            $start,
            $limit,
            $sidx,
            $sord,
            $whereCondition
        );
        break;
    case 'get_all_work_student':
        $columns = [
            'type',
            'title',
            'expires_on',
        ];

        if ($withResults) {
            $columns[] = 'feedback';
            $columns[] = 'last_upload';
        }
        $sidx = in_array($sidx, $columns) ? $sidx : 'title';
        $result = getAllWorkListStudent(
            $start,
            $limit,
            $sidx,
            $sord,
            $whereCondition,
            false,
            $withResults
        );
        break;
    case 'get_work_user_list_all':
        $plagiarismColumns = [];
        if (('true' === api_get_setting('work.allow_compilatio_tool'))) {
            $plagiarismColumns = ['compilatio'];
        }
        if (isset($_GET['type']) && 'simple' === $_GET['type']) {
            $columns = [
                'fullname',
                'title',
                'qualification',
                'sent_date',
                'qualificator_id',
                'correction',
            ];
            $columns = array_merge($columns, $plagiarismColumns);
            $columns[] = 'actions';
        } else {
            $columns = [
                'fullname',
                'title',
                'qualification',
                'sent_date',
                'correction',
            ];
            $columns = array_merge($columns, $plagiarismColumns);
            $columns[] = 'actions';
        }

        $whereCondition = " AND $whereCondition ";
        $columnOrderValidList = array_merge(['firstname', 'lastname'], $columns);
        $sidx = in_array($sidx, $columnOrderValidList) ? $sidx : 'title';

        $result = get_work_user_list(
            $start,
            $limit,
            $sidx,
            $sord,
            $work_id,
            $whereCondition
        );
        break;
    case 'get_work_pending_list':
        api_block_anonymous_users();

        if (!api_is_platform_admin(false, true) && false === api_is_teacher()) {
            exit;
        }

        $courseId = !empty($_REQUEST['course']) ? (int) $_REQUEST['course'] : null;
        $status = !empty($_REQUEST['status']) ? (int) $_REQUEST['status'] : 0;

        $columns = [
            'course',
            'work_name',
            'fullname',
            'title',
            'qualification',
            'sent_date',
            'qualificator_id',
            'correction',
            'actions',
        ];

        $sidx = in_array($sidx, $columns, true) ? $sidx : 'sent_date';

        $result = getPendingWorkList(
            $start,
            $limit,
            $sidx,
            $sord,
            $whereCondition,
            false,
            $courseId,
            $status
        );
        break;
    case 'get_work_user_list_others':
        $plagiarismColumns = [];
        if (('true' === api_get_setting('work.allow_compilatio_tool'))) {
            $plagiarismColumns = ['compilatio'];
        }

        if (isset($_GET['type']) && 'simple' === $_GET['type']) {
            $columns = [
                'type',
                'firstname',
                'lastname',
                'title',
                'qualification',
                'sent_date',
                'qualificator_id',
            ];
            $columns = array_merge($columns, $plagiarismColumns);
            $columns[] = 'actions';
        } else {
            $columns = ['type', 'firstname', 'lastname', 'title', 'sent_date'];
            $columns = array_merge($columns, $plagiarismColumns);
            $columns[] = 'actions';
        }

        if ('1 = 1' === trim($whereCondition)) {
            $whereCondition = '';
        }

        $whereCondition .= " AND u.id <> ".api_get_user_id();

        $sidx = in_array($sidx, $columns) ? $sidx : 'firstname';
        $result = get_work_user_list(
            $start,
            $limit,
            $sidx,
            $sord,
            $work_id,
            $whereCondition
        );
        break;
    case 'get_work_user_list':
        $plagiarismColumns = [];
        if (('true' === api_get_setting('work.allow_compilatio_tool')) && api_is_allowed_to_edit()) {
            $plagiarismColumns = ['compilatio'];
        }
        if (isset($_GET['type']) && 'simple' == $_GET['type']) {
            $columns = [
                'type',
                'title',
                'qualification',
                'sent_date',
                'qualificator_id',
            ];
            $columns = array_merge($columns, $plagiarismColumns);
            $columns[] = 'actions';
        } else {
            $columns = ['type', 'title', 'qualification', 'sent_date'];
            $columns = array_merge($columns, $plagiarismColumns);
            $columns[] = 'actions';
        }
        $documents = getAllDocumentToWork($work_id, api_get_course_int_id());

        if ('1 = 1' === trim($whereCondition)) {
            $whereCondition = '';
        }

        $sidx = in_array($sidx, $columns) ? $sidx : 'title';
        if (empty($documents)) {
            $whereCondition .= ' AND u.id = '.api_get_user_id();
            $result = get_work_user_list(
                $start,
                $limit,
                $sidx,
                $sord,
                $work_id,
                $whereCondition
            );
        } else {
            $result = get_work_user_list_from_documents(
                $start,
                $limit,
                $sidx,
                $sord,
                $work_id,
                api_get_user_id(),
                $whereCondition
            );
        }
        break;
    case 'get_exercise_pending_results':
        $columns = [
            'course',
            'exercise',
            'firstname',
            'lastname',
            'username',
            'exe_duration',
            'start_date',
            'exe_date',
            'score',
            'user_ip',
            'status',
            'actions',
        ];
        if ('true' === api_get_setting('tracking.hide_ip_address')
            || 'true' === api_get_setting('exercise.exercise_hide_ip')) {
            $columns = array_values(array_diff($columns, ['user_ip']));
        }
        $officialCodeInList = api_get_setting('show_official_code_exercise_result_list');
        if ('true' === $officialCodeInList) {
            $columns = array_merge(['official_code'], $columns);
        }

        $sidx = in_array($sidx, $columns) ? $sidx : 'course';

        $result = ExerciseLib::get_exam_results_data(
            $start,
            $limit,
            $sidx,
            $sord,
            $exerciseId,
            getExamResultsGridConditions(),
            false,
            null,
            false,
            false,
            [],
            false,
            false,
            false,
            true,
            $status
        );

        break;
    case 'get_exercise_results':
        $is_allowedToEdit = api_is_allowed_to_edit(null, true) ||
            api_is_hrm() ||
            api_is_student_boss() ||
            api_is_session_admin();
        if ($is_allowedToEdit || api_is_student_boss()) {
            $columns = [
                'firstname',
                'lastname',
                'username',
                'group_name',
                'exe_duration',
                'start_date',
                'exe_date',
                'score',
                'user_ip',
                'status',
                'lp',
                'actions',
            ];
            if ('true' === api_get_setting('tracking.hide_ip_address')
            || 'true' === api_get_setting('exercise.exercise_hide_ip')) {
            $columns = array_values(array_diff($columns, ['user_ip']));
        }
        $officialCodeInList = api_get_setting('show_official_code_exercise_result_list');
            if ('true' === $officialCodeInList) {
                $columns = array_merge(['official_code'], $columns);
            }
        }

        $sidx = in_array($sidx, $columns) ? $sidx : 'firstname';
        $result = ExerciseLib::get_exam_results_data(
            $start,
            $limit,
            $sidx,
            $sord,
            $exercise_id,
            getExamResultsGridConditions(),
            false,
            api_get_course_int_id()
        );
        break;
    case 'get_exercise_results_report':
        $exerciseId = isset($_REQUEST['exercise_id']) ? (int) $_REQUEST['exercise_id'] : 0;
        $courseId = isset($_REQUEST['course_id']) ? (int) $_REQUEST['course_id'] : 0;
        $courseInfo = [];

        if (!empty($courseId)) {
            $courseInfo = api_get_course_info_by_id($courseId);
        } else {
            $fallbackCourseId = isset($_REQUEST['cid']) ? (int) $_REQUEST['cid'] : 0;
            if (!empty($fallbackCourseId)) {
                $courseInfo = api_get_course_info_by_id($fallbackCourseId);
            }
        }

        if (empty($exerciseId) || empty($courseInfo)) {
            $result = [];
            break;
        }

        $columns = [
            'firstname',
            'lastname',
            'username',
        ];
        $extraFieldsToAdd = [];
        $extraFields = api_get_setting('exercise.exercise_category_report_user_extra_fields', true);
        $roundValues = ('true' === api_get_setting('exercise.exercise_category_round_score_in_export'));

        if (!empty($extraFields) && isset($extraFields['fields'])) {
            $extraField = new ExtraField('user');
            foreach ($extraFields['fields'] as $variable) {
                $info = $extraField->get_handler_field_info_by_field_variable($variable);
                if ($info) {
                    $extraFieldsToAdd[] = $variable;
                }
            }
        }
        if (!empty($extraFieldsToAdd)) {
            $columns = array_merge($columns, $extraFieldsToAdd);
        }

        $columns[] = 'session';
        $columns[] = 'session_access_start_date';
        $columns[] = 'exe_date';
        $columns[] = 'score';

        if ('excel' === $operation) {
            $columns = [
                'firstname',
                'lastname',
                'username',
            ];

            if (!empty($extraFieldsToAdd)) {
                $columns = array_merge($columns, $extraFieldsToAdd);
            }

            $columns[] = 'session';
            $columns[] = 'session_access_start_date';
            $columns[] = 'exe_date';
            $columns[] = 'score_percentage';
            $columns[] = 'only_score';
            $columns[] = 'total';

            $overwriteColumnHeaderExport['session_access_start_date'] = get_lang('Access start date');
            $overwriteColumnHeaderExport['exe_date'] = get_lang('Start Date');
            $overwriteColumnHeaderExport['score_percentage'] = get_lang('Score').' - '.get_lang('Percentage');
            $overwriteColumnHeaderExport['only_score'] = get_lang('Score').' - '.get_lang('Note');
            $overwriteColumnHeaderExport['total'] = get_lang('Score').' - '.get_lang('Test');
        }
        $categoryList = TestCategory::getListOfCategoriesIDForTest($exerciseId, $courseId);

        if (!empty($categoryList)) {
            foreach ($categoryList as $categoryInfo) {
                $label = 'category_'.$categoryInfo['id'];
                if ('excel' === $operation) {
                    $columns[] = $label.'_score_percentage';
                    $columns[] = $label.'_only_score';
                    $columns[] = $label.'_total';
                    $overwriteColumnHeaderExport[$label] = $categoryInfo['title'];
                    $overwriteColumnHeaderExport[$label.'_score_percentage'] = $categoryInfo['title'].
                        ' - '.get_lang('Percentage');
                    $overwriteColumnHeaderExport[$label.'_only_score'] = $categoryInfo['title'].
                        ' - '.get_lang('Note');
                    $overwriteColumnHeaderExport[$label.'_total'] = $categoryInfo['title'].
                        ' - '.get_lang('Test');
                } else {
                    $columns[] = $label;
                }
            }
        }

        if ('excel' !== $operation) {
            $columns[] = 'actions';
        }

        $sidx = in_array($sidx, $columns) ? $sidx : 'firstname';
        $result = ExerciseLib::get_exam_results_data(
            $start,
            $limit,
            $sidx,
            $sord,
            $exerciseId,
            getExamResultsReportConditions((string) ($_REQUEST['start_date'] ?? '')),
            false,
            $courseInfo['real_id'],
            true,
            true,
            $extraFieldsToAdd,
            true,
            $roundValues
        );
        break;
    case 'get_work_student_list_overview':
        if (!(api_is_allowed_to_edit() || api_is_coach())) {
            return [];
        }
        $columns = [
            'student',
            'works',
        ];

        $sidx = in_array($sidx, $columns) ? $sidx : 'student';
        $result = getWorkUserListData(
            $workId,
            api_get_course_id(),
            api_get_session_id(),
            api_get_group_id(),
            $start,
            $limit,
            $sidx,
            $sord
        );
        break;
    case 'get_sessions':
        $sessionColumns = SessionManager::getGridColumns($listType);
        $columns = $sessionColumns['simple_column_name'];

        $loadExtraFields = isset($_REQUEST['load_extra_field']) ? $_REQUEST['load_extra_field'] : '';
        $extraFieldsToLoad = [];
        if (!empty($loadExtraFields)) {
            $loadExtraFields = explode(',', $loadExtraFields);
            foreach ($loadExtraFields as $fieldId) {
                $extraField = new ExtraField('session');
                $fieldData = $extraField->get($fieldId);
                $extraFieldsToLoad[] = $fieldData;
            }
        }

        if (isset($_REQUEST['origin'] ) &&  'load_search' === $_REQUEST['origin']) {
            if (!in_array($sidx, $columns)) {
                $sidx = 'display_start_date';
                $sord = 'DESC';
            }
        } else {
            $sidx = in_array($sidx, $columns) ? $sidx : 'title';
        }
        $orderBy = "$sidx $sord, s.title";
        $total_pages = 0;
        if ($count > 0) {
            if (!empty($limit)) {
                $total_pages = ceil((float) $count / (float) $limit);
            }
        }
        if ($page > $total_pages) {
            $page = $total_pages;
        }

        $start = $limit * $page - $limit;
        if ($start < 0) {
            $start = 0;
        }
        switch ($listType) {
            case 'custom':
            case 'simple':
            case 'replication':
                $result = SessionManager::getSessionsForAdmin(
                    api_get_user_id(),
                    getSessionGridOptions($sidx, $sord, $start, $limit, $listType, true),
                    false,
                    $sessionColumns,
                    $listType,
                    $extraFieldsToLoad,
                    $search,
                    $language
                );
                break;
            case 'active':
            case 'close':
            case 'all':
                $result = SessionManager::formatSessionsAdminForGrid(
                    getSessionGridOptions($sidx, $sord, $start, $limit, $listType, true),
                    false,
                    $sessionColumns,
                    $extraFieldsToLoad,
                    $listType
                );
                break;
        }
        break;
    case 'get_exercise_progress':
        $sessionId = (int) $_GET['session_id'];
        $courseId = (int) $_GET['course_id'];
        $exerciseId = (int) $_GET['exercise_id'];
        $date_from = $_GET['date_from'];
        $date_to = $_GET['date_to'];

        $columns = [
            'session',
            'exercise_id',
            'quiz_title',
            'username',
            'lastname',
            'firstname',
            'time',
            'question_id',
            'question',
            'description',
            'answer',
            'correct',
        ];
        $sidx = in_array($sidx, $columns) ? $sidx : 'quiz_title';

        $result = Tracking::get_exercise_progress(
            $sessionId,
            $courseId,
            $exerciseId,
            $date_from,
            $date_to,
            getReportGridOptions($sidx, $sord, $start, $limit)
        );
        break;
    case 'get_session_lp_progress':
        $sessionId = 0;
        $date_from = $_GET['date_from'];
        $date_to = $_GET['date_to'];
        if (!empty($_GET['session_id']) && !empty($_GET['course_id'])) {
            $sessionId = (int) $_GET['session_id'];
            $courseId = (int) $_GET['course_id'];
            $course = api_get_course_info_by_id($courseId);
        }

        /**
         * Add lessons of course.
         */
        $columns = [
            'username',
            'firstname',
            'lastname',
        ];
        $lessons = LearnpathList::get_course_lessons($course['code'], $sessionId);
        foreach ($lessons as $lesson_id => $lesson) {
            $columns[] = $lesson_id;
        }
        $columns[] = 'total';
        $sidx = in_array($sidx, $columns) ? $sidx : 'username';
        $result = SessionManager::get_session_lp_progress(
            $sessionId,
            $courseId,
            $date_from,
            $date_to,
            getReportGridOptions($sidx, $sord, (int) $start, (int) $limit)
        );
        break;
    case 'get_survey_overview':
        $sessionId = 0;
        if (!empty($_GET['session_id']) &&
            !empty($_GET['course_id']) &&
            !empty($_GET['survey_id'])
        ) {
            $sessionId = (int) $_GET['session_id'];
            $courseId = (int) $_GET['course_id'];
            $surveyId = (int) $_GET['survey_id'];
            $date_from = $_GET['date_from'];
            $date_to = $_GET['date_to'];
        }
        /**
         * Add lessons of course.
         */
        $columns = [
            'username',
            'firstname',
            'lastname',
        ];

        $questions = SurveyManager::get_questions($surveyId, $courseId);

        foreach ($questions as $question_id => $question) {
            $columns[] = $question_id;
        }

        $sidx = in_array($sidx, $columns) ? $sidx : 'username';
        $result = SessionManager::get_survey_overview(
            $sessionId,
            $courseId,
            $surveyId,
            $date_from,
            $date_to,
            getReportGridOptions($sidx, $sord, (int) $start, (int) $limit)
        );
        break;
    case 'get_session_progress':
        $columns = [
            'lastname',
            'firstname',
            'username',
            //'profile',
            'total',
            'courses',
            'lessons',
            'exercises',
            'forums',
            'homeworks',
            'wikis',
            'surveys',
            //exercises
            'lessons_total',
            'lessons_done',
            'lessons_left',
            'lessons_progress',
            //exercises
            'exercises_total',
            'exercises_done',
            'exercises_left',
            'exercises_progress',
            //forums
            'forums_total',
            'forums_done',
            'forums_left',
            'forums_progress',
            //assignments
            'assignments_total',
            'assignments_done',
            'assignments_left',
            'assignments_progress',
            //Wiki
            'wiki_total',
            'wiki_revisions',
            'wiki_read',
            'wiki_unread',
            'wiki_progress',
            //surveys
            'surveys_total',
            'surveys_done',
            'surveys_left',
            'surveys_progress',
        ];
        $sessionId = 0;
        if (!empty($_GET['course_id']) && !empty($_GET['session_id'])) {
            $sessionId = intval($_GET['session_id']);
            $courseId = intval($_GET['course_id']);
        }
        $sidx = in_array($sidx, $columns) ? $sidx : 'username';
        $result = SessionManager::get_session_progress(
            $sessionId,
            $courseId,
            null,
            null,
            getReportGridOptions($sidx, $sord, (int) $start, (int) $limit)
        );
        break;
    case 'get_session_access_overview':
        $columns = [
            'logindate',
            'username',
            'lastname',
            'firstname',
            'clicks',
            'ip',
            'timeLoggedIn',
            'session',
        ];
        $sessionId = 0;
        $courseId = 0;
        $studentId = 0;
        $profile = 0;
        $date_from = '';
        $date_to = '';
        if (!empty($_GET['course_id']) && !empty($_GET['session_id'])) {
            $sessionId = intval($_GET['session_id']);
            $courseId = intval($_GET['course_id']);
            $studentId = intval($_GET['student_id'] ?? 0);
            $profile = intval($_GET['profile'] ?? 0);
            // The overview filters on whole days given as YYYY-MM-DD strings; anything else means no date filter.
            $dateFormat = '/^\d{4}-\d{2}-\d{2}$/';
            $date_from = preg_match($dateFormat, (string) ($_GET['date_from'] ?? '')) ? $_GET['date_from'] : '';
            $date_to = preg_match($dateFormat, (string) ($_GET['date_to'] ?? '')) ? $_GET['date_to'] : '';
        }
        $sidx = in_array($sidx, $columns) ? $sidx : 'logindate';

        $result = SessionManager::get_user_data_access_tracking_overview(
            $sessionId,
            $courseId,
            $studentId,
            $profile,
            $date_from,
            $date_to,
            getReportGridOptions($sidx, $sord, (int) $start, (int) $limit)
        );
        break;
    case 'get_gradebooks':
        $columns = ['title', 'certificates', 'skills', 'actions', 'has_certificates'];
        if (!in_array($sidx, $columns)) {
            $sidx = 'title';
        }
        $result = Database::select(
            '*',
            $obj->table,
            ['order' => "$sidx $sord", 'LIMIT' => "$start , $limit"]
        );
        $new_result = [];
        foreach ($result as $item) {
            if (0 != $item['parent_id']) {
                continue;
            }
            $skills = $obj->getSkillsByGradebook($item['id']);
            $courseId = $item['c_id'];
            $courseInfo = api_get_course_info_by_id($courseId);

            //Fixes bug when gradebook doesn't have names
            if (empty($item['title'])) {
                $item['title'] = $courseInfo['code'];
            }

            $item['title'] = Display::url(
                $item['title'],
                api_get_path(WEB_PATH).'gradebook/redirect?view=overview&sid=0&gid=0&cid='.$courseInfo['real_id']
            );

            if (!empty($item['certif_min_score']) && !empty($item['document_id'])) {
                $item['certificates'] = Display::getMdiIcon(
                    StateIcon::COMPLETE,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('With Certificate')
                );
                $item['has_certificates'] = '1';
            } else {
                $item['certificates'] = Display::getMdiIcon(
                    StateIcon::WARNING,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('No certificate')
                );
                $item['has_certificates'] = '0';
            }

            if (!empty($skills)) {
                $item['skills'] = '';
                foreach ($skills as $skill) {
                    $item['skills'] .= Display::span($skill['name'], ['class' => 'label_tag skill']);
                }
            }
            $new_result[] = $item;
        }
        $result = $new_result;
        break;
    case 'get_careers':
        $columns = ['title', 'description', 'actions'];
        if (!in_array($sidx, $columns)) {
            $sidx = 'title';
        }
        $result = Database::select(
            '*',
            $obj->table,
            ['order' => "$sidx $sord", 'LIMIT' => "$start , $limit"]
        );
        $new_result = [];
        foreach ($result as $item) {
            if (!$item['status']) {
                $item['title'] = '<font style="color:#AAA">'.$item['title'].'</font>';
            }
            $new_result[] = $item;
        }
        $result = $new_result;
        break;
    case 'get_promotions':
        $columns = ['title', 'career', 'description', 'actions'];
        if (!in_array($sidx, $columns)) {
            $sidx = 'title';
        }

        $result = Database::select(
            'p.id,p.title, p.description, c.title as career, p.status',
            "$obj->table p LEFT JOIN ".Database::get_main_table(TABLE_CAREER)." c  ON c.id = p.career_id ",
            ['order' => "$sidx $sord", 'LIMIT' => "$start , $limit"]
        );

        $new_result = [];
        foreach ($result as $item) {
            if (!$item['status']) {
                $item['title'] = '<font style="color:#AAA">'.$item['title'].'</font>';
            }
            $new_result[] = $item;
        }
        $result = $new_result;
        break;
    case 'get_mail_template':
        $columns = ['title', 'type', 'default_template', 'actions'];
        if (!in_array($sidx, $columns)) {
            $sidx = 'title';
        }

        if (!in_array($sidx, $columns)) {
            $sidx = 'title';
        }

        $result = Database::select(
            '*',
            $obj->table,
            [
                'where' => ['url_id = ? ' => api_get_current_access_url_id()],
                'order' => "$sidx $sord",
                'LIMIT' => "$start , $limit",
            ]
        );

        $new_result = [];
        foreach ($result as $item) {
            $new_result[] = $item;
        }
        $result = $new_result;
        break;
    case 'get_grade_models':
        $columns = ['title', 'description', 'actions'];
        if (!in_array($sidx, $columns)) {
            $sidx = 'title';
        }
        $result = Database::select(
            '*',
            "$obj->table ",
            ['order' => "$sidx $sord", 'LIMIT' => "$start , $limit"]
        );
        $new_result = [];
        foreach ($result as $item) {
            $new_result[] = $item;
        }
        $result = $new_result;
        break;
    case 'get_usergroups':
        $obj->protectScript();
        $columns = ['title', 'users', 'courses', 'sessions', 'group_type', 'actions'];
        $sidx = in_array($sidx, $columns) ? $sidx : 'title';
        [$gridFilters, $gridGroupOperator, $gridSearchFilter] = getUserGroupGridFilters();
        $result = $obj->getUsergroupsPagination($sidx, $sord, $start, $limit, $gridFilters, $gridGroupOperator, $gridSearchFilter);
        break;
    case 'get_extra_fields':
        $obj = new ExtraField($type);
        $columns = [
            'display_text',
            'variable',
            'value_type',
            'changeable',
            'visible_to_self',
            'visible_to_others',
            'filter',
            'field_order',
        ];

        if ($type === 'user') {
            $columns[] = 'auto_remove';
        }
        $sidx = in_array($sidx, $columns) ? $sidx : 'display_text';
        $result = $obj->getAllGrid($sidx, $sord, $start, $limit);
        $new_result = [];
        if (!empty($result)) {
            $checkIcon = Display::getMdiIcon(
                ActionIcon::ACCEPT,
                'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                get_lang('Yes')
            );
            $timesIcon = Display::getMdiIcon(
                ActionIcon::REJECT,
                'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                get_lang('No')
            );
            foreach ($result as $item) {
                $new_result[] = [
                    'id' => $item->getId(),
                    'variable' => $item->getVariable(),
                    'display_text' => $item->getDisplayText(),
                    'value_type' => $obj->get_field_type_by_id($item->getValueType()),
                    'changeable' => $item->isChangeable() ? $checkIcon : $timesIcon,
                    'visible_to_self' => $item->isVisibleToSelf() ? $checkIcon : $timesIcon,
                    'visible_to_others' => $item->isVisibleToOthers() ? $checkIcon : $timesIcon,
                    'filter' => $item->isFilter() ? $checkIcon : $timesIcon,
                    'auto_remove' => $item->getAutoRemove() ? $checkIcon : $timesIcon,
                ];
            }
            $result = $new_result;
        }
        break;
    case 'get_exercise_grade':
        $objExercise = new Exercise();
        $exercises = $objExercise->getExercisesByCourseSession($_GET['course_id'], $_GET['session_id']);
        $cntExer = 4;
        if (!empty($exercises)) {
            $cntExer += count($exercises);
        }

        $columns = [];
        //Get dynamic column names
        $i = 1;
        $column_names = [];
        foreach (range(1, $cntExer) as $cnt) {
            switch ($cnt) {
                case 1:
                    $columns[] = 'session';
                    $column_names[] = get_lang('Section');
                    break;
                case 2:
                    $columns[] = 'username';
                    $column_names[] = get_lang('Username');
                    break;
                case 3:
                    $columns[] = 'title';
                    $column_names[] = get_lang('Title');
                    break;
                case $cntExer:
                    $columns[] = 'finalScore';
                    $column_names[] = get_lang('Final score');
                    break;
                default:
                    $title = '';
                    if (!empty($exercises[$cnt - 4]['title'])) {
                        $title = ucwords(strtolower(trim($exercises[$cnt - 4]['title'])));
                    }
                    $columns[] = 'exer'.$i;
                    $column_names[] = $title;
                    $i++;
                    break;
            }
        }

        $quizIds = [];
        if (!empty($exercises)) {
            foreach ($exercises as $exercise) {
                $quizIds[] = $exercise['id'];
            }
        }

        $course = api_get_course_info_by_id($_GET['course_id']);
        $listUserSess = CourseManager::get_student_list_from_course_code(
            $course['code'],
            true,
            $_GET['session_id']
        );

        $usersId = array_keys($listUserSess);
        $users = UserManager::get_user_list_by_ids(
            $usersId,
            null,
            "lastname, firstname",
            "$start , $limit"
        );
        $exeResults = $objExercise->getExerciseAndResult(
            $_GET['course_id'],
            $_GET['session_id'],
            $quizIds
        );

        $arrGrade = [];
        foreach ($exeResults as $exeResult) {
            $arrGrade[$exeResult['exe_user_id']][$exeResult['exe_exo_id']] = $exeResult['score'];
        }

        $result = [];
        $i = 0;
        foreach ($users as $user) {
            $sessionInfo = SessionManager::fetch($listUserSess[$user['user_id']]['id_session']);
            $result[$i]['session'] = $sessionInfo['title'];
            $result[$i]['username'] = $user['username'];
            $result[$i]['name'] = $user['lastname']." ".$user['firstname'];
            $j = 1;
            $finalScore = 0;
            foreach ($quizIds as $quizID) {
                $grade = '';
                if (!empty($arrGrade[$user['user_id']][$quizID]) || 0 == $arrGrade[$user['user_id']][$quizID]) {
                    $finalScore += $grade = $arrGrade[$user['user_id']][$quizID];
                }
                $result[$i]['exer'.$j] = $grade;
                $j++;
            }

            if ($finalScore > 20) {
                $finalScore = 20;
            }

            $result[$i]['finalScore'] = number_format($finalScore, 2);

            $i++;
        }
        break;
    case 'get_extra_field_options':
        $obj = new ExtraFieldOption($type);
        $columns = ['display_text', 'option_value', 'option_order'];
        $sidx = in_array($sidx, $columns) ? $sidx : 'display_text';
        $result = $obj->get_all([
            'where' => ['field_id = ? ' => $field_id],
            'order' => "$sidx $sord",
            'LIMIT' => "$start , $limit",
        ]);
        break;
    case 'get_usergroups_teacher':
        $columns = ['title', 'users', 'status', 'group_type', 'actions'];
        $options['order'] = "title $sord";
        $options['limit'] = "$start , $limit";
        $options['session_id'] = $sessionId;
        switch ($type) {
            case 'not_registered':
                if (empty($sessionId)) {
                    $options['where'] = [' course_id IS NULL OR course_id <> ? ' => $course_id];
                } else {
                    $options['where'] = [' session_id IS NULL OR session_id <> ? ' => $sessionId];
                }
                if (!empty($keyword)) {
                    $options['where']['AND title like %?% '] = $keyword;
                }
                $result = $obj->getUserGroupNotInCourse(
                    $options,
                    $groupFilter
                );
                break;
            case 'registered':
                $result = $obj->getUserGroupInCourse($options, $groupFilter);
                break;
        }

        $new_result = [];
        $currentUserId = api_get_user_id();
        $isAllow = api_is_allowed_to_edit();
        if (!empty($result)) {
            $urlUserGroup = '/admin/usergroup-users/';
            // Admins and session admins may preview any class; course editors only the classes
            // linked to this course (see UsergroupMembersController, which enforces the same rule).
            $canPreviewAnyClass = api_is_platform_admin()
                || (api_is_session_admin() && 'true' !== api_get_setting('session.limit_session_admin_role'));
            foreach ($result as $group) {
                // Same members, and so the same number, as the members preview.
                $countUsers = (int) $obj->getUserGroupUsers($group['id'], true);
                $group['users'] = $countUsers;
                $wasAddedInCourse = $obj->usergroup_was_added_in_course(
                    $group['id'],
                    $course_id,
                    api_get_session_id()
                );

                if ($countUsers > 0 && ($wasAddedInCourse || $canPreviewAnyClass)) {
                    $group['users'] = Display::url(
                        (string) $countUsers,
                        '#',
                        [
                            'class' => 'usergroup-members-link',
                            'data-usergroup-id' => (int) $group['id'],
                            'data-usergroup-title' => htmlspecialchars((string) $group['title'], ENT_QUOTES, 'UTF-8'),
                            'title' => get_lang('Class members'),
                        ]
                    );
                }

                if ($wasAddedInCourse) {
                    $actions = [
                        [
                            'icon' => Display::getMdiIcon(ActionIcon::VIEW_LIST, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Overview students subscribed to the class')),
                            'url' => api_get_path(WEB_PATH).'user/usergroup_overview?usergroup='.$group['id'].'&course='.$course_id,
                        ],
                        [
                            'icon' => Display::getMdiIcon(ActionIcon::RESET, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Remove the class without removing students')),
                            'url' => 'class.php?action=remove_only_usergroup_from_course&id='.$group['id'].'&'.api_get_cidreq().'&id_session='.api_get_session_id(),
                            'onclick' => "if (!confirm('".get_lang('Are you sure you want to remove the class without removing users?')."')) return false;"
                        ],
                        [
                            'icon' => Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Remove')),
                            'url' => 'class.php?action=remove_usergroup_from_course&id='.$group['id'].'&'.api_get_cidreq().'&id_session='.api_get_session_id(),
                            'onclick' => "if (!confirm('".get_lang('Are you sure you want to remove the class?')."')) return false;"
                        ],
                    ];
                } else {
                    $actions = [
                        [
                            'icon' => Display::getMdiIcon(ActionIcon::ADD, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Add')),
                            'url' => 'class.php?action=add_usergroup_to_course&id='.$group['id'].'&'.api_get_cidreq().'&type=not_registered',
                        ]
                    ];
                }

                switch ($group['group_type']) {
                    case 0:
                        $group['group_type'] = Display::label(get_lang('Class'), 'primary');
                        break;
                    case 1:
                        $group['group_type'] = Display::label(get_lang('Social'), 'success');
                        break;
                }

                $role = $obj->getUserRoleToString(api_get_user_id(), $group['id']);
                $group['status'] = $role;
                $group['actions'] = '';

                if ($isAllow) {
                    if ($obj->allowTeachers() && $group['author_id'] == $currentUserId) {
                        $group['actions'] .= Display::url(
                                Display::getMdiIcon(ToolIcon::TRACKING, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Statistics')),
                                $urlUserGroup.'&id='.$group['id']
                            ).'&nbsp;';
                    }

                    for ($i = 0; $i < count($actions); $i++) {
                        $group['actions'] .= Display::url(
                            $actions[$i]['icon'],
                            $actions[$i]['url'] ?? null,
                            ['onclick' => $actions[$i]['onclick'] ?? '']
                        );
                    }
                }
                $new_result[] = $group;
            }
            $result = $new_result;
        }

        if (!in_array($sidx, $columns)) {
            $sidx = 'title';
        }
        // Multidimensional sort
        $result = msort($result, $sidx, $sord);
        break;
    default:
        exit;
}

$allowed_actions = [
    'get_careers',
    'get_promotions',
    'get_mail_template',
    'get_usergroups',
    'get_usergroups_teacher',
    'get_gradebooks',
    'get_sessions',
    'get_session_access_overview',
    'get_session_lp_progress',
    'get_survey_overview',
    'get_session_progress',
    'get_exercise_progress',
    'get_exercise_results',
    'get_exercise_pending_results',
    'get_exercise_results_report',
    'get_work_student_list_overview',
    'get_work_teacher',
    'get_work_student',
    'get_all_work_student',
    'get_work_user_list',
    'get_work_user_list_others',
    'get_work_user_list_all',
    'get_work_pending_list',
    'get_timelines',
    'get_grade_models',
    'get_extra_fields',
    'get_extra_field_options',
    'get_user_course_report',
    'get_user_course_report_resumed',
    'get_exercise_grade',
    'get_group_reporting',
    'get_programmed_announcements',
    'course_log_events',
    'get_learning_path_calendars',
    'get_usergroups_users',
    'get_calendar_users',
    'get_exercise_categories',
];

// 5. Creating an obj to return a json
if (in_array($action, $allowed_actions)) {
    $response = new stdClass();
    $response->page = $page;
    $response->total = $total_pages;
    $response->records = $count;

    if ($operation && 'excel' == $operation) {
        $j = 1;
        $array = [];
        if (empty($column_names)) {
            $column_names = $columns;
        }

        // Headers
        foreach ($column_names as $col) {
            // Overwrite titles
            if (isset($overwriteColumnHeaderExport[$col])) {
                $col = $overwriteColumnHeaderExport[$col];
            }
            $array[0][] = $col;
        }

        foreach ($result as $row) {
            foreach ($columns as $col) {
                $array[$j][] = strip_tags($row[$col]);
            }
            $j++;
        }

        $fileName = !empty($action) ? $action : 'company_report';
        if (!empty($exportFilename)) {
            $fileName = $exportFilename;
        }

        switch ($exportFormat) {
            case 'xls':
                Export::arrayToXls($array, $fileName);
                break;
            case 'xls_html':
                //TODO add date if exists
                Export::export_table_xls_html($array, $fileName);
                break;
            case 'csv':
            default:
                Export::arrayToCsv($array, $fileName);
                break;
        }
        exit;
    }
    $i = 0;
    if (!empty($result)) {
        foreach ($result as $row) {
            // if results tab give not id, set id to $i otherwise id="null"
            // for all <tr> of the jqgrid - ref #4235
            if (!isset($row['id']) || isset($row['id']) && '' == $row['id']) {
                $response->rows[$i]['id'] = $i;
            } else {
                $response->rows[$i]['id'] = $row['id'];
            }
            $array = [];
            foreach ($columns as $col) {
                if (in_array($col, ['correction', 'actions'])) {
                    $array[] = isset($row[$col]) ? $row[$col] : '';
                } else {
                    $array[] = isset($row[$col]) ? Security::remove_XSS($row[$col]) : '';
                }
            }
            $response->rows[$i]['cell'] = $array;
            $i++;
        }
    }

    header('Content-Type: application/json;charset=utf-8');
    echo json_encode($response);
}
exit;
