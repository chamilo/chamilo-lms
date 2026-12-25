<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\ExtraField as EntityExtraField;
use Chamilo\CoreBundle\Enums\ToolIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilterApplier;
use Chamilo\CoreBundle\Service\Reporting\AccessUrlReportScope;
use Chamilo\CoreBundle\Service\Reporting\ReportSqlDialect;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use ChamiloSession as Session;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;

class TrackingCourseLog
{
    /**
     * Counts course resources using resource_link / resource_node.
     */
    public static function countItemResources(): mixed
    {
        $sessionId = api_get_session_id();
        $courseId = api_get_course_int_id();

        $tableUser = Database::get_main_table(TABLE_MAIN_USER);
        $tableSession = Database::get_main_table(TABLE_MAIN_SESSION);
        $tableResourceLink = Database::get_main_table('resource_link');
        $tableResourceNode = Database::get_main_table('resource_node');
        $tableResourceType = Database::get_main_table('resource_type');

        // Resource types we want to see in this report.
        $allowedTypes = [
            'files',
            'lps',
            'exercises',
            'glossaries',
            'links',
            'course_descriptions',
            'announcements',
            'thematics',
            'thematic_advance',
            'thematic_plan',
        ];

        $qb = self::dbalQueryBuilder()
            ->select('COUNT(*) AS total_number_of_items')
            ->from($tableResourceLink, 'rl')
            ->innerJoin('rl', $tableResourceNode, 'rn', 'rn.id = rl.resource_node_id')
            ->innerJoin('rn', $tableResourceType, 'rt', 'rt.id = rn.resource_type_id')
            ->leftJoin('rn', $tableUser, 'u', 'u.id = rn.creator_id')
            ->leftJoin('rl', $tableSession, 's', 's.id = rl.session_id')
            ->where('rl.c_id = :courseId')
            ->setParameter('courseId', (int) $courseId);

        if (empty($sessionId)) {
            $qb->andWhere('rl.session_id IS NULL');
        } else {
            $qb->andWhere('rl.session_id = :sessionId')->setParameter('sessionId', (int) $sessionId);
        }

        $qb->andWhere('rt.title IN (:allowedTypes)')
            ->setParameter('allowedTypes', $allowedTypes, ArrayParameterType::STRING);

        if (!empty($_GET['keyword'])) {
            $qb->andWhere('(u.username LIKE :keyword OR rn.title LIKE :keyword OR rt.title LIKE :keyword)')
                ->setParameter('keyword', '%'.trim((string) $_GET['keyword']).'%');
        }

        return (int) $qb->executeQuery()->fetchOne();
    }

    /**
     * Retrieves resource log data using resource_link/resource_node.
     *
     * @param mixed $from
     * @param mixed $numberOfItems
     * @param mixed $column
     * @param mixed $direction
     */
    public static function getItemResourcesData($from, $numberOfItems, $column, $direction): array
    {
        $sessionId = api_get_session_id();
        $courseId = api_get_course_int_id();

        $tableUser = Database::get_main_table(TABLE_MAIN_USER);
        $tableSession = Database::get_main_table(TABLE_MAIN_SESSION);
        $tableSessionUser = Database::get_main_table(TABLE_MAIN_SESSION_USER);
        $tableResourceLink = Database::get_main_table('resource_link');
        $tableResourceNode = Database::get_main_table('resource_node');
        $tableResourceType = Database::get_main_table('resource_type');

        $column = (int) $column;
        $direction = strtolower(trim((string) $direction));
        $direction = in_array($direction, ['asc', 'desc'], true) ? $direction : 'asc';

        // Resource types we want to see in this report.
        $allowedTypes = [
            'files',
            'lps',
            'exercises',
            'glossaries',
            'links',
            'course_descriptions',
            'announcements',
            'thematics',
            'thematic_advance',
            'thematic_plan',
        ];

        $qb = self::dbalQueryBuilder()
            ->select(
                'rl.id AS ref',
                'rl.created_at AS col6',
                'rl.visibility AS col7',
                'rn.title AS document_title',
                'rn.parent_id AS parent_resource_node_id',
                'rt.title AS resource_type_title',
                'creator.id AS user_id',
                'creator.username AS col3',
                's.title AS session_name',
                'coach.username AS coach_username'
            )
            ->from($tableResourceLink, 'rl')
            ->innerJoin('rl', $tableResourceNode, 'rn', 'rn.id = rl.resource_node_id')
            ->innerJoin('rn', $tableResourceType, 'rt', 'rt.id = rn.resource_type_id')
            ->leftJoin('rn', $tableUser, 'creator', 'creator.id = rn.creator_id')
            ->leftJoin('rl', $tableSession, 's', 's.id = rl.session_id')
            ->leftJoin('rl', $tableSessionUser, 'su', 'su.session_id = rl.session_id')
            ->leftJoin('su', $tableUser, 'coach', 'coach.id = su.user_id')
            ->where('rl.c_id = :courseId')
            ->setParameter('courseId', (int) $courseId);

        if (empty($sessionId)) {
            $qb->andWhere('rl.session_id IS NULL');
        } else {
            $sessionId = (int) $sessionId;
            $qb->andWhere('rl.session_id = :sessionId')->setParameter('sessionId', $sessionId);
        }

        $qb->andWhere('rt.title IN (:allowedTypes)')
            ->setParameter('allowedTypes', $allowedTypes, ArrayParameterType::STRING);

        if (!empty($_GET['keyword'])) {
            $qb->andWhere('(creator.username LIKE :keyword OR rn.title LIKE :keyword OR rt.title LIKE :keyword)')
                ->setParameter('keyword', '%'.trim((string) $_GET['keyword']).'%');
        }

        // Decide ORDER BY based on requested column.
        switch ($column) {
            case 0: // Tool
                $orderBy = 'rt.title';

                break;

            case 2: // Session
                $orderBy = 's.title';

                break;

            case 3: // Username
                $orderBy = 'creator.username';

                break;

            case 5: // Document
                $orderBy = 'rn.title';

                break;

            case 6: // Date
            default:
                $orderBy = 'rl.created_at';

                break;
        }

        $qb->orderBy($orderBy, strtoupper($direction));

        $from = (int) $from;
        if ($from) {
            $qb->setFirstResult($from)->setMaxResults((int) $numberOfItems);
        }

        $resources = [];

        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $legacyTool = self::mapResourceTypeTitleToLegacyTool((string) $row['resource_type_title']);

            if (null === $legacyTool) {
                // Ignore resource types that do not map to a legacy tool.
                continue;
            }

            // Build a clean row so SortableTable only sees columns 0..6.
            $displayRow = [];

            // Internal legacy columns used by CSV/XLS export.
            $displayRow['ref'] = (int) $row['ref'];
            $displayRow['col6'] = $row['col6']; // created_at
            $displayRow['col7'] = (int) $row['col7']; // visibility
            $displayRow['user_id'] = isset($row['user_id']) ? (int) $row['user_id'] : 0;
            $displayRow['col3'] = $row['col3']; // username
            $displayRow['document_title'] = $row['document_title'] ?? '';
            $displayRow['parent_resource_node_id'] = isset($row['parent_resource_node_id'])
                ? (int) $row['parent_resource_node_id']
                : 0;
            $displayRow['resource_type_title'] = $row['resource_type_title'];
            $displayRow['session_name'] = $row['session_name'] ?? '';
            $displayRow['coach_username'] = $row['coach_username'] ?? '';
            $displayRow['col0'] = $legacyTool;
            $displayRow['col1'] = 'Created';

            // Column 0: Tool.
            $displayRow[0] = get_lang('Tool'.api_ucfirst($legacyTool));

            // Column 1: Event type.
            $displayRow[1] = get_lang($displayRow['col1']);

            // Column 2: Session + coach.
            $sessionText = '';
            if (!empty($displayRow['session_name'])) {
                $sessionText = $displayRow['session_name'];
                if (!empty($displayRow['coach_username'])) {
                    $sessionText .= '<br />'.get_lang('Tutor').': '.$displayRow['coach_username'];
                }
            }
            $displayRow[2] = $sessionText;

            // Column 3: Username (linked to profile).
            $displayRow[3] = '';
            if (!empty($displayRow['col3']) && !empty($displayRow['user_id'])) {
                $userInfo = api_get_user_info($displayRow['user_id']);
                $displayRow['col3'] = Display::url($displayRow['col3'], $userInfo['profile_url']);
                $displayRow[3] = $displayRow['col3'];
            }

            // Column 4: IP address.
            $hideIp = 'true' === api_get_setting('tracking.hide_ip_address');
            $ip = '';
            if (!$hideIp && !empty($displayRow['user_id']) && !empty($displayRow['col6'])) {
                $ip = Tracking::get_ip_from_user_event(
                    (int) $displayRow['user_id'],
                    $displayRow['col6'],
                    true
                );
            }
            if (empty($ip) && !$hideIp) {
                $ip = get_lang('Unknown');
            }
            $displayRow[4] = $ip;

            // Column 5: Document title.
            $documentTitle = Security::remove_XSS($displayRow['document_title']);
            if ('thematic' === $legacyTool && $displayRow['parent_resource_node_id'] > 0) {
                $courseProgressQuery = [
                    'cid' => $courseId,
                    'sid' => (int) $sessionId,
                    'gid' => 0,
                ];
                $courseProgressUrl = api_get_path(WEB_PATH).
                    'resources/course-progress/'.$displayRow['parent_resource_node_id'].'/?'.
                    http_build_query($courseProgressQuery);
                $documentTitle = Display::url($documentTitle, $courseProgressUrl);
            }
            $displayRow[5] = $documentTitle;

            // Column 6: Date.
            $displayRow[6] = api_convert_and_format_date(
                $displayRow['col6'],
                null,
                date_default_timezone_get()
            );

            $resources[] = $displayRow;
        }

        return $resources;
    }

    /**
     * Displays additional profile fields, excluding specific fields if provided.
     *
     * @param null|mixed $formAction
     */
    public static function displayAdditionalProfileFields(array $exclude = [], $formAction = null): string
    {
        $formAction = $formAction ?: 'courseLog.php';

        // getting all the extra profile fields that are defined by the platform administrator
        $extraFields = UserManager::get_extra_fields(0, 50);

        // creating the form
        $return = '<form action="'.$formAction.'" method="get" name="additional_profile_field_form"
            id="additional_profile_field_form">';
        // the select field with the additional user profile fields, this is where we select the field of which we want to see
        // the information the users have entered or selected.
        $return .= '<div class="form-group">';
        $return .= '<select class="chzn-select" name="additional_profile_field[]" multiple>';
        $return .= '<option value="-">'.get_lang('Select user profile field to add').'</option>';
        $extraFieldsToShow = 0;
        foreach ($extraFields as $field) {
            // exclude extra profile fields by id
            if (in_array($field[3], $exclude)) {
                continue;
            }
            // show only extra fields that are visible + and can be filtered, added by J.Montoya
            if (1 == $field[6] && 1 == $field[8]) {
                if (isset($_GET['additional_profile_field']) && in_array($field[0], $_GET['additional_profile_field'])) {
                    $selected = 'selected="selected"';
                } else {
                    $selected = '';
                }
                $extraFieldsToShow++;
                $return .= '<option value="'.$field[0].'" '.$selected.'>'.$field[3].'</option>';
            }
        }
        $return .= '</select>';
        $return .= '</div>';

        // the form elements for the $_GET parameters (because the form is passed through GET
        foreach ($_GET as $key => $value) {
            if ('additional_profile_field' != $key) {
                $return .= '<input type="hidden" name="'.Security::remove_XSS($key).'" value="'.Security::remove_XSS(
                    $value
                ).'" />';
            }
        }
        // the submit button
        $return .= '<div class="form-group">';
        $return .= '<button class="save btn btn-primary" type="submit">'
            .get_lang('Add user profile field').'</button>';
        $return .= '</div>';
        $return .= '</form>';

        return $extraFieldsToShow > 0 ? $return : '';
    }

    /**
     * This function gets all the information of a certrain ($field_id)
     * additional profile field for a specific list of users is more efficent
     * than get_addtional_profile_information_of_field() function
     * It gets the information of all the users so that it can be displayed
     * in the sortable table or in the csv or xls export.
     *
     * @param int   $fieldId field id
     * @param array $users   list of user ids
     *
     * @author     Julio Montoya <gugli100@gmail.com>
     *
     * @since      Nov 2009
     *
     * @version    1.8.6.2
     */
    public static function getAdditionalProfileInformationOfFieldByUser($fieldId, $users): array
    {
        $resultExtraField = UserManager::get_extra_field_information($fieldId);
        $return = [];
        if (!empty($users)) {
            if (UserManager::USER_FIELD_TYPE_TAG == $resultExtraField['value_type']) {
                foreach ($users as $user_id) {
                    $userResult = UserManager::get_user_tags($user_id, $fieldId);
                    $tagList = [];
                    foreach ($userResult as $item) {
                        $tagList[] = $item['tag'];
                    }
                    $return[$user_id][] = implode(', ', $tagList);
                }
            } else {
                $rows = Container::getEntityManager()->getConnection()->createQueryBuilder()
                    ->select('user.id AS user_id', 'v.field_value AS value')
                    ->from('user', 'user')
                    ->innerJoin('user', 'extra_field_values', 'v', 'user.id = v.item_id')
                    ->innerJoin('v', 'extra_field', 'f', 'f.id = v.field_id')
                    ->where('f.item_type = :itemType')
                    ->andWhere('v.field_id = :fieldId')
                    ->andWhere('user.id IN (:userIds)')
                    ->setParameter('itemType', (int) EntityExtraField::USER_FIELD_TYPE)
                    ->setParameter('fieldId', (int) $fieldId)
                    ->setParameter('userIds', array_map('intval', (array) $users), ArrayParameterType::INTEGER)
                    ->executeQuery()
                    ->fetchAllAssociative();
                foreach ($rows as $row) {
                    // get option value for field type double select by id
                    if (!empty($row['value'])) {
                        if (ExtraField::FIELD_TYPE_DOUBLE_SELECT ==
                            $resultExtraField['value_type']
                        ) {
                            $idDoubleSelect = explode(';', $row['value']);
                            if (is_array($idDoubleSelect)) {
                                $value1 = $resultExtraField['options'][$idDoubleSelect[0]]['option_value'];
                                $value2 = $resultExtraField['options'][$idDoubleSelect[1]]['option_value'];
                                $row['value'] = ($value1.';'.$value2);
                            }
                        }

                        if (ExtraField::FIELD_TYPE_SELECT_WITH_TEXT_FIELD == $resultExtraField['value_type']) {
                            $parsedValue = explode('::', $row['value']);

                            if ($parsedValue) {
                                $value1 = $resultExtraField['options'][$parsedValue[0]]['display_text'];
                                $value2 = $parsedValue[1];

                                $row['value'] = "$value1: $value2";
                            }
                        }

                        if (ExtraField::FIELD_TYPE_TRIPLE_SELECT == $resultExtraField['value_type']) {
                            [$level1, $level2, $level3] = explode(';', $row['value']);

                            $row['value'] = $resultExtraField['options'][$level1]['display_text'].' / ';
                            $row['value'] .= $resultExtraField['options'][$level2]['display_text'].' / ';
                            $row['value'] .= $resultExtraField['options'][$level3]['display_text'];
                        }
                    }
                    // get other value from extra field
                    $return[$row['user_id']][] = $row['value'];
                }
            }
        }

        return $return;
    }

    /**
     * Get number of users for sortable with pagination.
     */
    public static function getNumberOfUsers(array $conditions): int
    {
        $conditions['get_count'] = true;

        return self::getUserData(0, 0, 0, '', $conditions);
    }

    /**
     * SortableTable callback (count): the table hands over the conditions set with setDataFunctionParams(), which
     * carry, next to the ones of getUserData(), the "user_ids", the "session_id" and optionally the "course_code"
     * (the current course by default) of the report.
     */
    public static function getNumberOfUsersForTable(array $params): int
    {
        $userIds = $params['user_ids'] ?? [];
        $sessionId = $params['session_id'] ?? null;
        $courseCode = $params['course_code'] ?? null;
        unset($params['user_ids'], $params['session_id'], $params['course_code']);
        $params['get_count'] = true;

        return (int) self::getUserData(
            0,
            0,
            0,
            '',
            $params,
            true,
            false,
            $courseCode,
            null === $sessionId ? null : (int) $sessionId,
            false,
            (array) $userIds
        );
    }

    /**
     * SortableTable callback (data): same contract as getNumberOfUsersForTable().
     *
     * @param mixed $from
     * @param mixed $numberOfItems
     * @param mixed $column
     * @param mixed $direction
     */
    public static function getUserDataForTable($from, $numberOfItems, $column, $direction, array $params): array
    {
        $userIds = $params['user_ids'] ?? [];
        $sessionId = $params['session_id'] ?? null;
        $courseCode = $params['course_code'] ?? null;
        unset($params['user_ids'], $params['session_id'], $params['course_code']);

        return (array) self::getUserData(
            $from,
            $numberOfItems,
            $column,
            $direction,
            $params,
            true,
            false,
            $courseCode,
            null === $sessionId ? null : (int) $sessionId,
            false,
            (array) $userIds
        );
    }

    /**
     * Get data for users list in sortable with pagination.
     *
     * @param int    $from
     * @param int    $numberOfItems
     * @param int    $column
     * @param string $direction
     *
     * @return array
     */
    public static function getUserData(
        $from,
        $numberOfItems,
        $column,
        $direction,
        array $conditions = [],
        bool $exerciseToCheckConfig = true,
        bool $displaySessionInfo = false,
        ?string $courseCode = null,
        ?int $sessionId = null,
        bool $exportCsv = false,
        array $userIds = []
    ) {
        $includeInvitedUsers = $conditions['include_invited_users'] ?? false;
        $getCount = $conditions['get_count'] ?? false;

        $csvContent = [];
        $tblUser = Database::get_main_table(TABLE_MAIN_USER);
        $tblUrlRelUser = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_USER);
        $accessUrlId = api_get_current_access_url_id();

        // ---------------------------------------------------------------------
        // Resolve course / session context if not explicitly provided
        // ---------------------------------------------------------------------
        if (null === $sessionId) {
            $sessionId = (int) api_get_session_id();
        }

        if (empty($courseCode)) {
            $courseInfo = api_get_course_info(); // current course
        } else {
            $courseInfo = api_get_course_info($courseCode);
        }

        if (empty($courseInfo)) {
            // Failsafe: no course context, nothing to show
            return [];
        }

        $courseId = (int) $courseInfo['real_id'];
        $courseCode = $courseInfo['code'] ?? $courseCode;

        // ---------------------------------------------------------------------
        // Conditions: the users are the ones of the id list, whatever the filters ask for
        // ---------------------------------------------------------------------
        foreach (['where', 'inject_joins', 'inject_where', 'inject_extra_fields', 'order', 'limit', 'field_value_to_join'] as $legacyKey) {
            if (!empty($conditions[$legacyKey])) {
                throw new InvalidArgumentException(
                    'The condition "'.$legacyKey.'" is not supported: use extra_filters, class_id and group_id.'
                );
            }
        }
        $extraFilters = $conditions['extra_filters'] ?? [];
        if (!is_array($extraFilters)) {
            throw new InvalidArgumentException('extra_filters must be a list of ExtraFieldFilter.');
        }
        foreach ($extraFilters as $extraFilter) {
            if (!$extraFilter instanceof ExtraFieldFilter) {
                throw new InvalidArgumentException('extra_filters must be a list of ExtraFieldFilter.');
            }
        }

        $userIds = array_map('intval', array_values($userIds));
        if ([] === $userIds) {
            // No user: nothing matches
            $userIds = [0];
        }

        $qb = self::dbalQueryBuilder()
            ->from($tblUser, 'u')
            ->where('u.id IN (:userIds)')
            ->setParameter('userIds', $userIds, ArrayParameterType::INTEGER);

        // Simple keyword filter
        if (!empty($_GET['user_keyword'])) {
            if (is_array($_GET['user_keyword'])) {
                $qb->andWhere('1 = 0');
            } else {
                $qb->andWhere('(u.firstname LIKE :keyword OR u.lastname LIKE :keyword OR u.username LIKE :keyword OR u.email LIKE :keyword)')
                    ->setParameter('keyword', '%'.trim((string) $_GET['user_keyword']).'%');
            }
        }

        // Multiple URL restriction
        if (api_is_multiple_url_enabled()) {
            $qb->innerJoin(
                'u',
                $tblUrlRelUser,
                'url_users',
                'u.id = url_users.user_id AND url_users.access_url_id = :accessUrlId'
            )->setParameter('accessUrlId', $accessUrlId);
        }

        // Exclude invited users if needed
        if (!$includeInvitedUsers) {
            $qb->andWhere('u.status <> :invitee')->setParameter('invitee', INVITEE);
        }

        // Class and course group of the search form
        $classId = (int) ($conditions['class_id'] ?? 0);
        if ($classId > 0) {
            $qb->andWhere('EXISTS (SELECT 1 FROM '.Database::get_main_table(TABLE_USERGROUP_REL_USER).' ugu WHERE ugu.user_id = u.id AND ugu.usergroup_id = :classId)')
                ->setParameter('classId', $classId);
        }
        $groupId = (int) ($conditions['group_id'] ?? 0);
        if ($groupId > 0) {
            $qb->andWhere('EXISTS (SELECT 1 FROM '.Database::get_course_table(TABLE_GROUP_USER).' cgu WHERE cgu.user_id = u.id AND cgu.group_id = :courseGroupId)')
                ->setParameter('courseGroupId', $groupId);
        }

        // User extra fields of the search form
        ExtraFieldFilterApplier::applyJoins($qb, 'u', array_values($extraFilters), 'AND', 'tcl');

        if ($getCount) {
            return (int) $qb->select('COUNT(DISTINCT u.id) AS count')->executeQuery()->fetchOne();
        }

        // ---------------------------------------------------------------------
        // Sorting / limits
        // ---------------------------------------------------------------------
        $direction = strtoupper((string) $direction);
        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            $direction = 'ASC';
        }

        $column = (int) $column;
        $from = max(0, (int) $from);
        $numberOfItems = max(0, (int) $numberOfItems);

        $sortByFirstName = api_sort_by_first_name();
        if ($sortByFirstName) {
            // Invert columns 1/2 if we sort by firstname
            if (1 === $column) {
                $column = 2;
            } elseif (2 === $column) {
                $column = 1;
            }
        }
        if ($column < 0 || $column > 4) {
            // Only the columns of the select can be sorted on
            $column = 0;
        }

        $qb->select(
            'DISTINCT u.id AS user_id',
            'u.official_code AS col0',
            'u.lastname AS col1',
            'u.firstname AS col2',
            'u.username AS col3',
            'u.email AS col4'
        )
            ->orderBy('col'.$column, $direction)
            ->addOrderBy('user_id')
            ->setFirstResult($from)
            ->setMaxResults($numberOfItems);
        $rows = $qb->executeQuery()->fetchAllAssociative();
        $users = [];

        // ---------------------------------------------------------------------
        // Course data required for progress / scores
        // ---------------------------------------------------------------------
        $totalSurveys = 0;
        $totalExercises = ExerciseLib::get_all_exercises(
            $courseInfo,
            $sessionId
        );

        // Preload survey info only when we are outside a session
        $surveyUserList = [];
        if (empty($sessionId)) {
            $courseCodeForSurvey = $courseCode;
            $surveyList = [];

            if (!empty($courseCodeForSurvey)) {
                $surveyList = SurveyManager::get_surveys($courseCodeForSurvey);
            }

            if (!empty($surveyList)) {
                $totalSurveys = count($surveyList);

                foreach ($surveyList as $survey) {
                    if (!is_array($survey)) {
                        continue;
                    }

                    // Support both "survey_id" and "id"
                    $surveyId = $survey['survey_id'] ?? ($survey['id'] ?? null);
                    $surveyId = (int) $surveyId;

                    if ($surveyId <= 0) {
                        continue;
                    }

                    $userList = SurveyManager::get_people_who_filled_survey(
                        $surveyId,
                        false,
                        $courseId
                    );

                    foreach ($userList as $userId) {
                        if (isset($surveyUserList[$userId])) {
                            $surveyUserList[$userId]++;
                        } else {
                            $surveyUserList[$userId] = 1;
                        }
                    }
                }
            }
        }

        $urlBase = api_get_path(WEB_CODE_PATH).'my_space/myStudents.php?details=true'
            .'&cid='.$courseId
            .'&course='.$courseCode
            .'&origin=tracking_course'
            .'&sid='.$sessionId;

        Session::write('user_id_list', []);
        $userIdList = [];

        // Exercises to show as extra columns (best attempt)
        $exerciseResultsToCheck = [];
        if ($exerciseToCheckConfig) {
            $addExerciseOption = api_get_setting('exercise.add_exercise_best_attempt_in_report', true);
            if (!empty($addExerciseOption)
                && isset($addExerciseOption['courses'], $addExerciseOption['courses'][$courseCode])
            ) {
                foreach ($addExerciseOption['courses'][$courseCode] as $exerciseId) {
                    $exercise = new Exercise();
                    $exercise->read($exerciseId);
                    if (!empty($exercise->iid)) {
                        $exerciseResultsToCheck[] = $exercise;
                    }
                }
            }
        }

        $lpShowMaxProgress = 'true' === api_get_setting('lp.lp_show_max_progress_instead_of_average');
        if ('true' === api_get_setting('lp.lp_show_max_progress_or_average_enable_course_level_redefinition')) {
            $lpShowProgressCourseSetting = api_get_course_setting(
                'lp_show_max_or_average_progress',
                $courseInfo,
                true
            );
            if (in_array($lpShowProgressCourseSetting, ['max', 'average'], true)) {
                $lpShowMaxProgress = ('max' === $lpShowProgressCourseSetting);
            }
        }

        // ---------------------------------------------------------------------
        // Main per-user loop
        // ---------------------------------------------------------------------
        foreach ($rows as $user) {
            $userIdList[] = $user['user_id'];
            $user['official_code'] = $user['col0'];
            $user['username'] = $user['col3'];

            $user['time'] = api_time_to_hms(
                Tracking::get_time_spent_on_the_course(
                    $user['user_id'],
                    $courseId,
                    $sessionId
                )
            );

            $avgStudentScore = Tracking::get_avg_student_score(
                $user['user_id'],
                api_get_course_entity($courseId),
                [],
                api_get_session_entity($sessionId)
            );

            $averageBestScore = Tracking::get_avg_student_score(
                $user['user_id'],
                api_get_course_entity($courseId),
                [],
                api_get_session_entity($sessionId),
                false,
                false,
                true
            );

            $avgStudentProgress = Tracking::get_avg_student_progress(
                $user['user_id'],
                api_get_course_entity($courseId),
                [],
                api_get_session_entity($sessionId)
            );

            if (empty($avgStudentProgress)) {
                $avgStudentProgress = 0;
            }
            $user['average_progress'] = $avgStudentProgress.'%';

            $totalUserExercise = Tracking::get_exercise_student_progress(
                $totalExercises,
                $user['user_id'],
                $courseId,
                $sessionId
            );
            $user['exercise_progress'] = $totalUserExercise;

            $totalUserExercise = Tracking::get_exercise_student_average_best_attempt(
                $totalExercises,
                $user['user_id'],
                $courseId,
                $sessionId
            );
            $user['exercise_average_best_attempt'] = $totalUserExercise;

            $user['student_score'] = is_numeric($avgStudentScore)
                ? $avgStudentScore.'%'
                : $avgStudentScore;

            $user['student_score_best'] = is_numeric($averageBestScore)
                ? $averageBestScore.'%'
                : $averageBestScore;

            // Extra specific exercises as columns
            $exerciseResults = [];
            if (!empty($exerciseResultsToCheck)) {
                foreach ($exerciseResultsToCheck as $exercise) {
                    $bestExerciseResult = Event::get_best_attempt_exercise_results_per_user(
                        $user['user_id'],
                        $exercise->iid,
                        $courseId,
                        $sessionId,
                        false
                    );

                    $best = null;
                    if ($bestExerciseResult) {
                        $best = $bestExerciseResult['exe_result'] / $bestExerciseResult['exe_weighting'];
                        $best = round($best, 2) * 100;
                        $best .= '%';
                    }
                    $exerciseResults['exercise_'.$exercise->iid] = $best;
                }
            }

            $user['first_connection'] = Tracking::get_first_connection_date_on_the_course(
                $user['user_id'],
                $courseId,
                $sessionId,
                !$exportCsv
            );

            $user['last_connection'] = Tracking::get_last_connection_date_on_the_course(
                $user['user_id'],
                $courseInfo,
                $sessionId,
                !$exportCsv
            );

            $user['count_assignments'] = Tracking::countAssignments(
                $courseId,
                $sessionId
            );

            $user['count_messages'] = Tracking::countStudentMessages(
                $courseId,
                $sessionId
            );

            $user['lp_finalization_date'] = Tracking::getCourseLpFinalizationDate(
                $user['user_id'],
                $courseId,
                $sessionId,
                !$exportCsv
            );

            $user['quiz_finalization_date'] = Tracking::getCourseQuizLastFinalizationDate(
                $user['user_id'],
                $courseId,
                $sessionId,
                !$exportCsv
            );

            if ($exportCsv) {
                $user['first_connection'] = !empty($user['first_connection'])
                    ? api_get_local_time($user['first_connection'])
                    : '-';
                $user['last_connection'] = !empty($user['last_connection'])
                    ? api_get_local_time($user['last_connection'])
                    : '-';
                $user['lp_finalization_date'] = !empty($user['lp_finalization_date'])
                    ? api_get_local_time($user['lp_finalization_date'])
                    : '-';
                $user['quiz_finalization_date'] = !empty($user['quiz_finalization_date'])
                    ? api_get_local_time($user['quiz_finalization_date'])
                    : '-';
            }

            if (empty($sessionId)) {
                $filled = $surveyUserList[$user['user_id']] ?? 0;
                $user['survey'] = $totalSurveys > 0
                    ? $filled.' / '.$totalSurveys
                    : '0 / 0';
            }

            $url = $urlBase.'&student='.$user['user_id'];
            $trackingDetailsUrl = api_get_path(WEB_CODE_PATH).'tracking/course_user_details.php?'
                .api_get_cidreq()
                .'&student='.(int) $user['user_id'];
            $user['link'] = Display::url(
                Display::getMdiIcon(
                    'clipboard-text-search-outline',
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_TINY,
                    get_lang('Course tracking details')
                ),
                $trackingDetailsUrl,
                ['title' => get_lang('Course tracking details')]
            ).' '.Display::url(
                Display::getMdiIcon(
                    'chart-box-outline',
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_TINY,
                    get_lang('Learner details')
                ),
                $url,
                ['title' => get_lang('Learner details')]
            );

            // -------------------------------------------------------------
            // Build final row
            // -------------------------------------------------------------
            $userRow = [];
            if ($displaySessionInfo && !empty($sessionId)) {
                $sessionInfo = api_get_session_info($sessionId);
                $userRow['session_name'] = $sessionInfo['name'];
                $userRow['session_startdate'] = $sessionInfo['access_start_date'];
                $userRow['session_enddate'] = $sessionInfo['access_end_date'];
                $userRow['course_name'] = $courseInfo['name'];
            }

            // Profile values are user-supplied: escape them for the HTML table, keep them raw for the CSV.
            $escape = static fn ($value) => $exportCsv ? $value : htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

            $userRow['official_code'] = $escape($user['official_code']);
            if ($sortByFirstName) {
                $userRow['firstname'] = $escape($user['col2']);
                $userRow['lastname'] = $escape($user['col1']);
            } else {
                $userRow['lastname'] = $escape($user['col1']);
                $userRow['firstname'] = $escape($user['col2']);
            }
            $userRow['username'] = $escape($user['username']);
            $userRow['time'] = $user['time'];
            $userRow['average_progress'] = $user['average_progress'];
            $userRow['exercise_progress'] = $user['exercise_progress'];
            $userRow['exercise_average_best_attempt'] = $user['exercise_average_best_attempt'];
            $userRow['student_score'] = $user['student_score'];
            $userRow['student_score_best'] = $user['student_score_best'];

            if (!empty($exerciseResults)) {
                foreach ($exerciseResults as $exerciseId => $bestResult) {
                    $userRow[$exerciseId] = $bestResult;
                }
            }

            $userRow['count_assignments'] = $user['count_assignments'];
            $userRow['count_messages'] = $user['count_messages'];

            $userGroupManager = new UserGroupModel();
            if ($exportCsv) {
                $userRow['classes'] = implode(
                    ',',
                    $userGroupManager->getNameListByUser($user['user_id'], UserGroupModel::NORMAL_CLASS)
                );
            } else {
                $userRow['classes'] = $userGroupManager->getLabelsFromNameList(
                    $user['user_id'],
                    UserGroupModel::NORMAL_CLASS
                );
            }

            if (empty($sessionId)) {
                $userRow['survey'] = $user['survey'];
            } else {
                $userSession = SessionManager::getUserSession($user['user_id'], $sessionId);
                $userRow['registered_at'] = '';
                if ($userSession) {
                    $userRow['registered_at'] = api_get_local_time($userSession['registered_at']);
                }
            }

            $userRow['first_connection'] = $user['first_connection'];
            $userRow['last_connection'] = $user['last_connection'];
            $userRow['lp_finalization_date'] = $user['lp_finalization_date'];
            $userRow['quiz_finalization_date'] = $user['quiz_finalization_date'];

            // Extra profile fields selected by the teacher
            if (isset($_GET['additional_profile_field'])) {
                $data = Session::read('additional_user_profile_info');
                $extraFieldInfo = Session::read('extra_field_info');

                foreach ($_GET['additional_profile_field'] as $fieldId) {
                    if (isset($data[$fieldId], $data[$fieldId][$user['user_id']])) {
                        if (is_array($data[$fieldId][$user['user_id']])) {
                            $userRow[$extraFieldInfo[$fieldId]['variable']] = $escape(implode(
                                ', ',
                                $data[$fieldId][$user['user_id']]
                            ));
                        } else {
                            $userRow[$extraFieldInfo[$fieldId]['variable']] = $escape($data[$fieldId][$user['user_id']]);
                        }
                    } else {
                        $userRow[$extraFieldInfo[$fieldId]['variable']] = '';
                    }
                }
            }

            $data = Session::read('default_additional_user_profile_info');
            $defaultExtraFieldInfo = Session::read('default_extra_field_info');
            if (!empty($defaultExtraFieldInfo) && !empty($data)) {
                foreach ($data as $key => $val) {
                    if (isset($val[$user['user_id']])) {
                        if (is_array($val[$user['user_id']])) {
                            $userRow[$defaultExtraFieldInfo[$key]['variable']] = $escape(implode(
                                ', ',
                                $val[$user['user_id']]
                            ));
                        } else {
                            $userRow[$defaultExtraFieldInfo[$key]['variable']] = $escape($val[$user['user_id']]);
                        }
                    } else {
                        $userRow[$defaultExtraFieldInfo[$key]['variable']] = '';
                    }
                }
            }

            if ('true' === api_get_setting('show_email_addresses')) {
                $userRow['email'] = $escape($user['col4']);
            }

            $userRow['link'] = $user['link'];

            if ($exportCsv) {
                unset($userRow['link']);
                $csvContent[] = $userRow;
            }

            $users[] = array_values($userRow);
        }

        if ($exportCsv) {
            Session::write('csv_content', $csvContent);
        }

        Session::erase('additional_user_profile_info');
        Session::erase('extra_field_info');
        Session::erase('default_additional_user_profile_info');
        Session::erase('default_extra_field_info');
        Session::write('user_id_list', $userIdList);

        return $users;
    }

    /**
     * SortableTable callback (count) of the "total time" report: the users of the global $user_ids, as listed by
     * getTotalTimeReport(). The parameters set with setDataFunctionParams() are not needed.
     */
    public static function getNumberOfTotalTimeReportUsers(array $params = []): int
    {
        $qb = self::totalTimeReportUsersQuery(false);

        return null === $qb ? 0 : (int) $qb->select('COUNT(DISTINCT u.id)')->executeQuery()->fetchOne();
    }

    /**
     * SortableTable callback (data) of the "total time" report: the table also hands over the parameters set with
     * setDataFunctionParams(), which getTotalTimeReport() does not take.
     *
     * @param mixed $from
     * @param mixed $numberOfItems
     * @param mixed $column
     * @param mixed $direction
     */
    public static function getTotalTimeReportForTable($from, $numberOfItems, $column, $direction, array $params = []): array
    {
        return self::getTotalTimeReport($from, $numberOfItems, $column, $direction);
    }

    /**
     * The users of the global $user_ids (a list or a single id) of the "total time" report, or null when the list is empty.
     */
    private static function totalTimeReportUsersQuery(bool $includeInvitedUsers): ?DbalQueryBuilder
    {
        global $user_ids;

        $qb = self::dbalQueryBuilder()
            ->select(
                'u.id AS user_id',
                'u.official_code AS col0',
                'u.lastname AS col1',
                'u.firstname AS col2',
                'u.username AS col3'
            )
            ->from(Database::get_main_table(TABLE_MAIN_USER), 'u');

        // get all users data from a course for sortable with limit
        if (is_array($user_ids)) {
            $user_ids = array_map('intval', $user_ids);
            if (empty($user_ids)) {
                return null;
            }
            $qb->where('u.id IN (:userIds)')->setParameter('userIds', $user_ids, ArrayParameterType::INTEGER);
        } else {
            $user_ids = (int) $user_ids;
            $qb->where('u.id = :userId')->setParameter('userId', $user_ids);
        }

        (new AccessUrlReportScope(Container::getAccessUrlUtil()))->applyToUserQuery($qb, 'u');

        if (!$includeInvitedUsers) {
            $qb->andWhere('u.status <> :inviteeStatus')->setParameter('inviteeStatus', INVITEE);
        }

        return $qb;
    }

    /**
     * Get data for users list in sortable with pagination.
     *
     * @param mixed $from
     * @param mixed $numberOfItems
     * @param mixed $column
     * @param mixed $direction
     */
    public static function getTotalTimeReport(
        $from,
        $numberOfItems,
        $column,
        $direction,
        bool $includeInvitedUsers = false
    ): array {
        global $course_code, $export_csv, $session_id;

        $qb = self::totalTimeReportUsersQuery($includeInvitedUsers);
        if (null === $qb) {
            return [];
        }

        // Only these columns can be sorted on; anything else falls back to the official code, ascending.
        $sortColumns = [0 => 'u.official_code', 1 => 'u.lastname', 2 => 'u.firstname', 3 => 'u.username'];
        $orderBy = $sortColumns[(int) $column] ?? $sortColumns[0];
        $direction = 'DESC' === $direction ? 'DESC' : 'ASC';

        $qb
            ->orderBy($orderBy, $direction)
            ->addOrderBy('u.id', 'ASC')
            ->setFirstResult(max(0, (int) $from))
            ->setMaxResults(max(0, min(1000, (int) $numberOfItems)));

        $res = $qb->executeQuery()->fetchAllAssociative();
        $users = [];

        $sortByFirstName = api_sort_by_first_name();
        $courseInfo = api_get_course_info($course_code);
        $courseId = $courseInfo['real_id'];

        foreach ($res as $user) {
            $user['official_code'] = $user['col0'];
            $user['lastname'] = $user['col1'];
            $user['firstname'] = $user['col2'];
            $user['username'] = $user['col3'];

            $totalCourseTime = Tracking::get_time_spent_on_the_course(
                $user['user_id'],
                $courseId,
                $session_id
            );

            $user['time'] = api_time_to_hms($totalCourseTime);
            $totalLpTime = Tracking::get_time_spent_in_lp(
                $user['user_id'],
                api_get_course_entity($courseId),
                [],
                $session_id
            );

            $warning = '';
            if ($totalLpTime > $totalCourseTime) {
                $warning = '&nbsp;'.Display::label(get_lang('Time difference'), 'danger');
            }

            $user['total_lp_time'] = api_time_to_hms($totalLpTime).$warning;

            $user['first_connection'] = Tracking::get_first_connection_date_on_the_course(
                $user['user_id'],
                $courseId,
                $session_id
            );
            $user['last_connection'] = Tracking::get_last_connection_date_on_the_course(
                $user['user_id'],
                $courseInfo,
                $session_id,
                false === $export_csv
            );

            $user['link'] = '<center>
                             <a href="../my_space/myStudents.php?student='.$user['user_id'].'&details=true&cid='.$courseId.'&sid='.$session_id.'&course='.$course_code.'&origin=tracking_course&id_session='.$session_id.'">
                             '.Display::return_icon('2rightarrow.png', get_lang('Details')).'
                             </a>
                         </center>';

            // store columns in array $users
            $userRow = [];
            $userRow['official_code'] = $user['official_code']; // 0
            if ($sortByFirstName) {
                $userRow['firstname'] = $export_csv ? $user['firstname'] : htmlspecialchars((string) $user['firstname'], ENT_QUOTES, 'UTF-8');
                $userRow['lastname'] = $export_csv ? $user['lastname'] : htmlspecialchars((string) $user['lastname'], ENT_QUOTES, 'UTF-8');
            } else {
                $userRow['lastname'] = $export_csv ? $user['lastname'] : htmlspecialchars((string) $user['lastname'], ENT_QUOTES, 'UTF-8');
                $userRow['firstname'] = $export_csv ? $user['firstname'] : htmlspecialchars((string) $user['firstname'], ENT_QUOTES, 'UTF-8');
            }
            $userRow['username'] = $user['username'];
            $userRow['time'] = $user['time'];
            $userRow['total_lp_time'] = $user['total_lp_time'];
            $userRow['first_connection'] = $user['first_connection'];
            $userRow['last_connection'] = $user['last_connection'];

            $userRow['link'] = $user['link'];
            $users[] = array_values($userRow);
        }

        return $users;
    }

    /**
     * Returns the latest document downloads for a learner in the current course context.
     */
    public static function getCourseUserDownloadedDocuments(
        int $userId,
        int $courseId,
        int $sessionId = 0,
        int $limit = 100
    ): array {
        $userId = (int) $userId;
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $limit = max(1, min(500, (int) $limit));

        $trackDownloadsTable = Database::get_main_table(TABLE_STATISTIC_TRACK_E_DOWNLOADS);
        $resourceLinkTable = Database::get_main_table('resource_link');
        $resourceNodeTable = Database::get_main_table('resource_node');
        $documentTable = Database::get_course_table(TABLE_DOCUMENT);

        $qb = self::dbalQueryBuilder()
            ->select(
                't.down_id',
                't.down_date',
                't.down_doc_path',
                'rl.id AS resource_link_id',
                'rn.id AS resource_node_id',
                'rn.title AS resource_title',
                'rn.path AS resource_path',
                'd.iid AS document_id',
                'd.title AS document_title',
                'd.filetype AS document_filetype'
            )
            ->from($trackDownloadsTable, 't')
            ->innerJoin('t', $resourceLinkTable, 'rl', 'rl.id = t.resource_link_id')
            ->innerJoin('rl', $resourceNodeTable, 'rn', 'rn.id = rl.resource_node_id')
            ->leftJoin('rn', $documentTable, 'd', 'd.resource_node_id = rn.id')
            ->where('t.down_user_id = :userId')
            ->andWhere('rl.c_id = :courseId')
            ->andWhere(self::resourceLinkSessionCondition('rl', $sessionId))
            ->orderBy('t.down_date', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId);
        self::bindSessionParameter($qb, $sessionId);

        return self::fetchRows($qb);
    }

    /**
     * Returns forum posts written by a learner in the current course context.
     */
    public static function getCourseUserForumPosts(
        int $userId,
        int $courseId,
        int $sessionId = 0,
        int $limit = 100
    ): array {
        $userId = (int) $userId;
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $limit = max(1, min(500, (int) $limit));

        $postTable = Database::get_course_table(TABLE_FORUM_POST);
        $threadTable = Database::get_course_table(TABLE_FORUM_THREAD);
        $forumTable = Database::get_course_table(TABLE_FORUM);
        $resourceLinkTable = Database::get_main_table('resource_link');

        $postSessionCondition = self::resourceLinkSessionCondition('rl_post', $sessionId);
        $threadSessionCondition = self::resourceLinkSessionCondition('rl_thread', $sessionId);

        $qb = self::dbalQueryBuilder()
            ->select(
                'p.iid AS post_id',
                'p.title AS post_title',
                'p.post_date',
                'p.visible',
                'p.status',
                't.iid AS thread_id',
                't.title AS thread_title',
                'f.iid AS forum_id',
                'f.title AS forum_title'
            )
            ->from($postTable, 'p')
            ->leftJoin('p', $threadTable, 't', 't.iid = p.thread_id')
            ->leftJoin('p', $forumTable, 'f', 'f.iid = p.forum_id')
            ->leftJoin(
                'p',
                $resourceLinkTable,
                'rl_post',
                "rl_post.resource_node_id = p.resource_node_id AND rl_post.c_id = :courseId AND $postSessionCondition"
            )
            ->leftJoin(
                't',
                $resourceLinkTable,
                'rl_thread',
                "rl_thread.resource_node_id = t.resource_node_id AND rl_thread.c_id = :courseId AND $threadSessionCondition"
            )
            ->where('p.poster_id = :userId')
            ->andWhere('(rl_post.id IS NOT NULL OR rl_thread.id IS NOT NULL)')
            ->orderBy('p.post_date', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId);
        self::bindSessionParameter($qb, $sessionId);

        return self::fetchRows($qb);
    }

    /**
     * Returns forum topics opened by a learner in the current course context.
     */
    public static function getCourseUserForumThreads(
        int $userId,
        int $courseId,
        int $sessionId = 0,
        int $limit = 100
    ): array {
        $userId = (int) $userId;
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $limit = max(1, min(500, (int) $limit));

        $threadTable = Database::get_course_table(TABLE_FORUM_THREAD);
        $forumTable = Database::get_course_table(TABLE_FORUM);
        $resourceLinkTable = Database::get_main_table('resource_link');

        $qb = self::dbalQueryBuilder()
            ->select(
                't.iid AS thread_id',
                't.title AS thread_title',
                't.thread_date',
                't.thread_replies',
                't.thread_views',
                'f.iid AS forum_id',
                'f.title AS forum_title'
            )
            ->from($threadTable, 't')
            ->leftJoin('t', $forumTable, 'f', 'f.iid = t.forum_id')
            ->innerJoin('t', $resourceLinkTable, 'rl', 'rl.resource_node_id = t.resource_node_id')
            ->where('t.thread_poster_id = :userId')
            ->andWhere('rl.c_id = :courseId')
            ->andWhere(self::resourceLinkSessionCondition('rl', $sessionId))
            ->orderBy('t.thread_date', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId);
        self::bindSessionParameter($qb, $sessionId);

        return self::fetchRows($qb);
    }

    /**
     * Returns course access sessions for a learner.
     */
    public static function getCourseUserAccessList(
        int $userId,
        int $courseId,
        int $sessionId = 0,
        int $limit = 100
    ): array {
        $userId = (int) $userId;
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $limit = max(1, min(500, (int) $limit));

        $courseAccessTable = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);

        $qb = self::dbalQueryBuilder()
            ->select('course_access_id', 'login_course_date', 'logout_course_date', 'counter', 'user_ip')
            ->from($courseAccessTable)
            ->where('user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->orderBy('login_course_date', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId);

        return self::fetchRows($qb);
    }

    /**
     * Returns tool/resource usage events for a learner in a course.
     */
    public static function getCourseUserResourceAccessList(
        int $userId,
        int $courseId,
        int $sessionId = 0,
        int $limit = 100
    ): array {
        $userId = (int) $userId;
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $limit = max(1, min(500, (int) $limit));

        $accessTable = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ACCESS);

        $qb = self::dbalQueryBuilder()
            ->select('access_id', 'access_date', 'access_tool', 'user_ip')
            ->from($accessTable)
            ->where('access_user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->orderBy('access_date', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId);

        return self::fetchRows($qb);
    }

    private static function dbalQueryBuilder(): DbalQueryBuilder
    {
        return Container::getEntityManager()->getConnection()->createQueryBuilder();
    }

    /**
     * Condition on the session of a resource link (the base context also matches NULL). Bind the :sessionId
     * parameter with bindSessionParameter().
     */
    private static function resourceLinkSessionCondition(string $alias, int $sessionId): string
    {
        if ($sessionId > 0) {
            return "$alias.session_id = :sessionId";
        }

        return "($alias.session_id IS NULL OR $alias.session_id = 0)";
    }

    private static function bindSessionParameter(DbalQueryBuilder $qb, int $sessionId): void
    {
        if ($sessionId > 0) {
            $qb->setParameter('sessionId', $sessionId);
        }
    }

    /**
     * Rows as Database::fetch_array() returned them: the named columns, each value repeated under a numeric key.
     */
    private static function fetchRows(DbalQueryBuilder $qb): array
    {
        $rows = [];

        foreach ($qb->executeQuery()->fetchAllAssociative() as $data) {
            $row = $data;
            foreach ($data as $value) {
                $row[] = $value;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Returns learners connected to the course since a given date.
     *
     * @param int[] $userIds
     */
    public static function getCourseConnectedUsersSince(
        int $courseId,
        int $sessionId,
        DateTimeInterface $since,
        array $userIds = [],
        int $limit = 500
    ): array {
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $limit = max(1, min(1000, (int) $limit));

        $courseAccessTable = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $userTable = Database::get_main_table(TABLE_MAIN_USER);

        $maxSeconds = SessionTimeLimit::secondsForMinutes((int) api_get_setting('tracking.max_time_spent_per_session_threshold'));
        $durationSql = SessionTimeLimit::sqlForSecondsWithDialect(
            ReportSqlDialect::fromConnection(Container::getEntityManager()->getConnection()),
            'ca.login_course_date',
            'ca.logout_course_date',
            $maxSeconds
        );

        $qb = self::dbalQueryBuilder()
            ->select(
                'u.id AS user_id',
                'u.firstname',
                'u.lastname',
                'u.username',
                'COUNT(ca.course_access_id) AS connection_count',
                'MIN(ca.login_course_date) AS first_access',
                'MAX(ca.login_course_date) AS last_access',
                'SUM(CASE WHEN ca.logout_course_date > ca.login_course_date THEN '.$durationSql.' ELSE 0 END) AS total_seconds'
            )
            ->from($courseAccessTable, 'ca')
            ->innerJoin('ca', $userTable, 'u', 'u.id = ca.user_id')
            ->where('ca.c_id = :courseId')
            ->andWhere('ca.session_id = :sessionId')
            ->andWhere('ca.login_course_date >= :sinceDate')
            ->groupBy('u.id', 'u.firstname', 'u.lastname', 'u.username')
            ->orderBy('last_access', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('sinceDate', $since->format('Y-m-d H:i:s'));
        self::andUserIdIn($qb, $userIds, 'ca.user_id');

        return self::fetchRows($qb);
    }

    /**
     * Returns last course access information indexed by user id.
     *
     * @param int[] $userIds
     */
    public static function getCourseUsersLastAccessMap(
        int $courseId,
        int $sessionId,
        array $userIds = []
    ): array {
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;

        $courseAccessTable = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);

        $qb = self::dbalQueryBuilder()
            ->select('user_id', 'MAX(login_course_date) AS last_access', 'COUNT(course_access_id) AS connection_count')
            ->from($courseAccessTable)
            ->where('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->groupBy('user_id')
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId);
        self::andUserIdIn($qb, $userIds, 'user_id');

        $rows = self::fetchRows($qb);
        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row['user_id']] = $row;
        }

        return $map;
    }

    /**
     * Returns learners who have not connected to the course since a given date.
     *
     * @param array<int|string,array<string,mixed>> $students
     */
    public static function getCourseUsersNotConnectedSince(
        array $students,
        int $courseId,
        int $sessionId,
        DateTimeInterface $since
    ): array {
        $studentRows = [];
        $studentIds = [];

        foreach ($students as $key => $student) {
            if (!is_array($student)) {
                continue;
            }

            $userId = (int) ($student['user_id'] ?? $student['id'] ?? $key);
            if ($userId <= 0) {
                continue;
            }

            $studentRows[$userId] = $student;
            $studentIds[] = $userId;
        }

        if (empty($studentIds)) {
            return [];
        }

        $lastAccessMap = self::getCourseUsersLastAccessMap($courseId, $sessionId, $studentIds);
        $sinceTimestamp = $since->getTimestamp();
        $inactiveUsers = [];

        foreach ($studentRows as $userId => $student) {
            $lastAccess = $lastAccessMap[$userId]['last_access'] ?? null;
            $lastTimestamp = !empty($lastAccess) ? strtotime((string) $lastAccess) : false;

            if (false !== $lastTimestamp && $lastTimestamp >= $sinceTimestamp) {
                continue;
            }

            $inactiveUsers[] = [
                'user_id' => $userId,
                'firstname' => (string) ($student['firstname'] ?? $student['firstName'] ?? ''),
                'lastname' => (string) ($student['lastname'] ?? $student['lastName'] ?? ''),
                'username' => (string) ($student['username'] ?? ''),
                'email' => (string) ($student['email'] ?? ''),
                'last_access' => $lastAccess,
                'connection_count' => (int) ($lastAccessMap[$userId]['connection_count'] ?? 0),
            ];
        }

        usort(
            $inactiveUsers,
            static function (array $a, array $b): int {
                if (empty($a['last_access']) && empty($b['last_access'])) {
                    return strcmp($a['lastname'].$a['firstname'], $b['lastname'].$b['firstname']);
                }

                if (empty($a['last_access'])) {
                    return -1;
                }

                if (empty($b['last_access'])) {
                    return 1;
                }

                return strcmp((string) $a['last_access'], (string) $b['last_access']);
            }
        );

        return $inactiveUsers;
    }

    /**
     * Returns a summary of resource/tool usage since a given date.
     */
    public static function getCourseResourceUsageSummarySince(
        int $courseId,
        int $sessionId,
        DateTimeInterface $since,
        int $limit = 100
    ): array {
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $limit = max(1, min(500, (int) $limit));

        $accessTable = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ACCESS);

        $qb = self::dbalQueryBuilder()
            ->select(
                'access_tool',
                'COUNT(access_id) AS event_count',
                'COUNT(DISTINCT access_user_id) AS user_count',
                'MAX(access_date) AS last_access'
            )
            ->from($accessTable)
            ->where('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->andWhere('access_date >= :sinceDate')
            ->groupBy('access_tool')
            ->orderBy('COUNT(access_id)', 'DESC')
            ->addOrderBy('access_tool', 'ASC')
            ->setMaxResults($limit)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('sinceDate', $since->format('Y-m-d H:i:s'));

        return self::fetchRows($qb);
    }

    /**
     * Returns number of distinct connected users since a given date.
     */
    public static function countCourseConnectedUsersSince(
        int $courseId,
        int $sessionId,
        DateTimeInterface $since,
        array $userIds = []
    ): int {
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $courseAccessTable = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);

        $qb = self::dbalQueryBuilder()
            ->select('COUNT(DISTINCT user_id) AS total')
            ->from($courseAccessTable)
            ->where('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->andWhere('login_course_date >= :sinceDate')
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('sinceDate', $since->format('Y-m-d H:i:s'));
        self::andUserIdIn($qb, $userIds, 'user_id');

        return (int) ($qb->executeQuery()->fetchOne() ?: 0);
    }

    /**
     * Same filter as buildUserIdCondition() on a QueryBuilder: positive ids only, no filter when none is left.
     *
     * @param int[] $userIds
     */
    private static function andUserIdIn(DbalQueryBuilder $qb, array $userIds, string $field): void
    {
        $ids = array_values(
            array_unique(
                array_filter(
                    array_map('intval', $userIds),
                    static fn (int $id): bool => $id > 0
                )
            )
        );

        if (empty($ids)) {
            return;
        }

        $qb->andWhere($field.' IN (:userIds)')->setParameter('userIds', $ids, ArrayParameterType::INTEGER);
    }

    /**
     * @param int[] $userIds
     */
    private static function buildUserIdCondition(array $userIds, string $field): string
    {
        $ids = array_values(
            array_unique(
                array_filter(
                    array_map('intval', $userIds),
                    static fn (int $id): bool => $id > 0
                )
            )
        );

        if (empty($ids)) {
            return '';
        }

        return ' AND '.$field.' IN ('.implode(',', $ids).')';
    }

    /**
     * Determines the remaining actions for a session and returns a string with the results.
     */
    public static function actionsLeft(
        string $current,
        int $sessionId = 0,
        bool $showExtended = false
    ): string {
        // Keep all course/session params consistent across tabs
        $cidReq = api_get_cidreq(true, false);
        $cidQuery = $cidReq ? ('?'.$cidReq) : '';
        $webCodePath = api_get_path(WEB_CODE_PATH);

        $items = [
            'users' => [
                'icon' => ToolIcon::MEMBER,
                'label' => get_lang('Report on learners'),
                'url' => 'courseLog.php'.$cidQuery,
            ],
            'activity' => [
                'icon' => ToolIcon::TRACKING,
                'label' => get_lang('Course activity statistics'),
                'url' => $webCodePath.'tracking/course_activity_statistics.php'.$cidQuery,
            ],
            'groups' => [
                'icon' => ToolIcon::GROUP,
                'label' => get_lang('Group reporting'),
                'url' => 'course_log_groups.php'.$cidQuery,
            ],
            'resources' => [
                'icon' => ToolIcon::DOCUMENT,
                'label' => get_lang('Report on resources'),
                'url' => 'course_log_resources.php'.$cidQuery,
            ],
            'courses' => [
                'icon' => ToolIcon::COURSE,
                'label' => get_lang('Course report'),
                'url' => 'course_log_tools.php'.$cidQuery,
            ],
            'exams' => [
                'icon' => ToolIcon::QUIZ,
                'label' => get_lang('Exam tracking'),
                'url' => $webCodePath.'tracking/exams.php'.$cidQuery,
            ],
            'logs' => [
                'icon' => ToolIcon::SECURITY,
                'label' => get_lang('Audit report'),
                'url' => $webCodePath.'tracking/course_log_events.php'.$cidQuery,
            ],
            'lp' => [
                'icon' => ToolIcon::LP,
                'label' => get_lang('Learning paths generic stats'),
                'url' => $webCodePath.'tracking/lp_report.php'.$cidQuery,
            ],
        ];

        if (!empty($sessionId)) {
            $items['attendance'] = [
                'icon' => ToolIcon::ATTENDANCE,
                'label' => get_lang('Logins'),
                'url' => $webCodePath.'attendance/index.php'.$cidQuery.'&action=calendar_logins',
            ];
        }

        // ---------------------------------------------------------------------
        // Hide tabs that require a single course context when there is no course
        // or when we are in "global" reporting mode (showExtended = true).
        // This avoids linking to courseLog.php which will block with api_not_allowed().
        // ---------------------------------------------------------------------
        $hasCourse = null !== api_get_course_entity();
        $isGlobalContext = $showExtended || !$hasCourse;

        if ($isGlobalContext) {
            unset($items['users'], $items['activity'], $items['lp']);
        }

        $links = [];

        foreach ($items as $key => $config) {
            $isCurrent = ($key === $current);

            // Icon inside the pill
            $iconHtml = Display::getMdiIcon(
                $config['icon'],
                'ch-tool-icon course-log-tab-icon',
                null,
                ICON_SIZE_SMALL,
                $config['label']
            );

            // Base classes for tab look & feel
            $tabClass = 'course-log-tab inline-flex items-center gap-2 px-3 py-1 rounded-full transition ';

            if ($isCurrent) {
                // Active pill
                $tabClass .= 'admin-report-card-active text-gray-90 shadow-sm';
            } else {
                // Inactive pill
                $tabClass .= 'text-gray-90 hover:bg-gray-15 hover:text-gray-90';
            }

            $attrs = [
                'class' => $tabClass,
                'title' => $config['label'],
            ];

            $href = $isCurrent ? '#' : $config['url'];

            $links[] = Display::url(
                $iconHtml.'<span>'.Security::remove_XSS($config['label']).'</span>',
                $href,
                $attrs
            );
        }

        // Horizontal pill container (tabs)
        return
            '<nav class="course-log-nav inline-flex flex-wrap items-center gap-1 '.
            'rounded-full bg-gray-10 border border-gray-25 px-1 py-1 text-body-2">'.
            implode('', $links).
            '</nav>';
    }

    public static function calcBestScoreAverageNotInLP(
        array $exerciseList,
        array $usersInGroup,
        int $cId,
        int $sessionId = 0,
        bool $returnFormatted = false
    ) {
        if (empty($exerciseList) || empty($usersInGroup)) {
            return 0;
        }

        $bestScoreAverageNotInLP = 0;

        foreach ($exerciseList as $exerciseData) {
            foreach ($usersInGroup as $userId) {
                $results = Event::get_best_exercise_results_by_user(
                    $exerciseData['iid'],
                    $cId,
                    $sessionId,
                    $userId
                );

                $scores = array_map(
                    function (array $result) {
                        return empty($result['exe_weighting']) ? 0 : $result['exe_result'] / $result['exe_weighting'];
                    },
                    $results
                );

                $bestScoreAverageNotInLP += $scores ? max($scores) : 0;
            }
        }

        $rounded = round(
            $bestScoreAverageNotInLP / count($exerciseList) * 100 / count($usersInGroup),
            2
        );

        if ($returnFormatted) {
            return sprintf(get_lang('%s %%'), $rounded);
        }

        return $rounded;
    }

    /**
     * Map resource_type.title to legacy "tool" identifier used in old tracking code.
     */
    private static function mapResourceTypeTitleToLegacyTool(string $title): ?string
    {
        static $map = [
            'files' => 'document',
            'lps' => 'learnpath',
            'exercises' => 'quiz',
            'glossaries' => 'glossary',
            'links' => 'link',
            'course_descriptions' => 'course_description',
            'announcements' => 'announcement',
            'thematics' => 'thematic',
            'thematic_advance' => 'thematic_advance',
            'thematic_plan' => 'thematic_plan',
        ];

        $title = trim($title);

        return $map[$title] ?? null;
    }

    public static function getAdditionalProfileExtraFields(): array
    {
        $additionalProfileField = $_GET['additional_profile_field'] ?? [];

        $additionalExtraFieldsInfo = [];

        $objExtraField = new ExtraField('user');

        foreach ($additionalProfileField as $fieldId) {
            $additionalExtraFieldsInfo[$fieldId] = $objExtraField->getFieldInfoByFieldId($fieldId);
        }

        return $additionalExtraFieldsInfo;
    }
}
