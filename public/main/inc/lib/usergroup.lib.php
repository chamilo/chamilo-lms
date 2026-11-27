<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\AccessUrlRelUserGroup;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UserGroupRelUserGroup;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Entity\UsergroupRelCourse;
use Chamilo\CoreBundle\Entity\UsergroupRelSession;
use Chamilo\CoreBundle\Entity\UsergroupRelUser;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ObjectIcon;
use Chamilo\CoreBundle\Enums\ToolIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ConditionOptionsAdapter;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CoreBundle\Helpers\GridFilterApplier;
use Chamilo\CoreBundle\Helpers\SessionConditionHelper;
use Chamilo\CoreBundle\Service\StandardizationService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Symfony\Component\HttpFoundation\File\UploadedFile;


/**
 * Class UserGroup.
 *
 * This class provides methods for the UserGroup management.
 * Include/require it in your code to use its features.
 */
class UserGroupModel extends Model
{
    public const SOCIAL_CLASS = 1;
    public const NORMAL_CLASS = 0;
    public $columns = [
        'id',
        'title',
        'description',
        'group_type',
        'picture',
        'url',
        'allow_members_leave_group',
        'visibility',
        'updated_at',
        'created_at',
    ];

    /**
     * Columns of the usergroup table a jqGrid search rule may filter on (logical name => SQL column of alias "u").
     */
    private const GRID_COLUMNS = [
        'id' => 'u.id',
        'title' => 'u.title',
        'description' => 'u.description',
        'group_type' => 'u.group_type',
        'author_id' => 'u.author_id',
        'url' => 'u.url',
        'visibility' => 'u.visibility',
        'created_at' => 'u.created_at',
        'updated_at' => 'u.updated_at',
        'u.id' => 'u.id',
        'u.title' => 'u.title',
        'u.description' => 'u.description',
        'u.group_type' => 'u.group_type',
        'u.author_id' => 'u.author_id',
        'u.url' => 'u.url',
        'u.visibility' => 'u.visibility',
        'u.created_at' => 'u.created_at',
        'u.updated_at' => 'u.updated_at',
    ];

    /**
     * Columns of the user table getUserListByUserGroup() may be ordered by.
     */
    private const USER_ORDER_COLUMNS = [
        'id', 'username', 'firstname', 'lastname', 'email', 'official_code', 'status', 'active', 'phone',
        'created_at', 'last_login',
    ];

    public $useMultipleUrl = false;
    public $groupType = 0;
    public $showGroupTypeSetting = false;
    public $usergroup_rel_user_table;
    public $usergroup_rel_course_table;
    public $usergroup;
    public $usergroup_rel_session_table;
    public $session_table;
    public $access_url_rel_usergroup;
    public $session_rel_course_table;
    public $access_url_rel_user;
    public $table_course;
    public $table_user;
    public $group_rel_usergroup;
    private string $usergroup_table;

    public function __construct()
    {
        parent::__construct();
        $this->table = Database::get_main_table(TABLE_USERGROUP);
        $this->usergroup_rel_user_table = Database::get_main_table(TABLE_USERGROUP_REL_USER);
        $this->usergroup_rel_course_table = Database::get_main_table(TABLE_USERGROUP_REL_COURSE);
        $this->usergroup_rel_session_table = Database::get_main_table(TABLE_USERGROUP_REL_SESSION);
        $this->session_table = Database::get_main_table(TABLE_MAIN_SESSION);
        $this->usergroup_table = Database::get_main_table(TABLE_USERGROUP);
        $this->access_url_rel_usergroup = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_USERGROUP);
        $this->session_rel_course_table = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
        $this->access_url_rel_user = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_USER);
        $this->table_course = Database::get_main_table(TABLE_MAIN_COURSE);
        $this->table_user = Database::get_main_table(TABLE_MAIN_USER);
        $this->group_rel_usergroup = Database::get_course_table(TABLE_GROUP_CLASS);
        $this->useMultipleUrl = api_get_multiple_access_url();
        if ($this->allowTeachers()) {
            $this->columns[] = 'author_id';
        }
    }

    /**
     * @return bool
     */
    public function getUseMultipleUrl()
    {
        return $this->useMultipleUrl;
    }

    /**
     * @return int
     */
    public function getTotalCount()
    {
        $options = [];
        $from = $this->table;

        if ($this->getUseMultipleUrl()) {
            $urlId = api_get_current_access_url_id();
            $options = [
                'where' => [
                    'access_url_id = ?' => [
                        $urlId,
                    ],
                ],
            ];
            $from = " $this->table u
                      INNER JOIN $this->access_url_rel_usergroup a
                      ON (u.id = a.usergroup_id) ";
        }
        $row = Database::select('count(*) as count', $from, $options, 'first');

        return $row['count'];
    }

    /**
     * @param int  $id       user group id
     * @param bool $getCount
     *
     * @return array|int
     */
    public function getUserGroupUsers($id, $getCount = false, $start = 0, $limit = 0)
    {
        $id = (int) $id;
        $start = (int) $start;
        $limit = (int) $limit;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->from(UsergroupRelUser::class, 'u')
            ->where('IDENTITY(u.usergroup) = :id')
            ->setParameter('id', $id)
        ;
        if ($getCount) {
            $qb->select('COUNT(u.id) AS count');
        } else {
            $qb->select(
                'u.id AS id',
                'IDENTITY(u.user) AS user_id',
                'IDENTITY(u.usergroup) AS usergroup_id',
                'u.relationType AS relation_type'
            );
        }

        if ($this->getUseMultipleUrl()) {
            $qb
                ->innerJoin(AccessUrlRelUser::class, 'a', 'WITH', 'IDENTITY(a.user) = IDENTITY(u.user)')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', (int) api_get_current_access_url_id())
            ;
        }
        if (!empty($limit) && !$getCount) {
            $qb->setFirstResult($start)->setMaxResults($limit);
        }

        $rows = $qb->getQuery()->getArrayResult();

        if ($getCount) {
            return $rows[0]['count'] ?? 0;
        } else {
            $list = [];
            $showCalendar = 'true' === api_get_plugin_setting('learning_calendar', 'enabled');
            $calendarPlugin = null;
            if ($showCalendar) {
                $calendarPlugin = LearningCalendarPlugin::create();
            }
            $url = api_get_path(WEB_PLUGIN_PATH).'LearningCalendar/calendar.php?';
            foreach ($rows as $data) {
                $userId = $data['user_id'];
                $userInfo = api_get_user_info($userId);
                $userTitle = $userInfo['complete_name_with_username'];
                $officialCode = trim((string) ($userInfo['official_code'] ?? ''));
                if ('' !== $officialCode) {
                    if ('true' === api_get_setting('display.order_user_list_by_official_code')) {
                        $userTitle = $officialCode.' - '.$userTitle;
                    } else {
                        $userTitle .= ' - '.$officialCode;
                    }
                }
                $data['title'] = $userTitle;

                if ($showCalendar) {
                    $calendar = $calendarPlugin->getUserCalendar($userId);
                    $data['calendar_id'] = 0;
                    $data['calendar'] = '';
                    if (!empty($calendar)) {
                        $calendarInfo = $calendarPlugin->getCalendar($calendar['calendar_id']);
                        if ($calendarInfo) {
                            $data['calendar_id'] = $calendar['calendar_id'];
                            $data['calendar'] = Display::url(
                                $calendarInfo['title'],
                                $url.'&id='.$calendar['calendar_id']
                            );
                        }
                    }

                    $courseAndSessionList = Tracking::show_user_progress(
                        $userId,
                        0,
                        '',
                        true,
                        true,
                        true
                    );

                    $stats = $calendarPlugin->getUserStats($userId, $courseAndSessionList);
                    $evaluations = $calendarPlugin->getGradebookEvaluationListToString($userId, $courseAndSessionList);
                    $data['gradebook_items'] = $evaluations;
                    $totalTime = 0;
                    foreach ($courseAndSessionList as $sessionId => $course) {
                        foreach ($course as $courseId) {
                            $totalTime += Tracking::get_time_spent_on_the_course($userId, $courseId, $sessionId);
                        }
                    }

                    $data['time_spent'] = api_time_to_hms($totalTime);
                    $data['lp_day_completed'] = $stats['completed'];
                    $data['days_diff'] = $stats['completed'] - $stats['user_event_count'];
                }
                $data['id'] = $data['user_id'];
                $list[] = $data;
            }

            return $list;
        }
    }

    /**
     * Returns all user groups (id + title), ordered by title.
     * This method ignores multi-URL restrictions because it's used
     * for initial assignment of groups to access URLs.
     */
    public function getAllUserGroups(): array
    {
        $sql = "SELECT id, title FROM {$this->table} ORDER BY title";

        $stmt = Database::getManager()->getConnection()->executeQuery($sql);

        return Database::store_result($stmt, 'ASSOC');
    }

    /**
     * @param GridFilter|GridFilter[]|null $filters        jqGrid search rules, joined by $groupOperator
     * @param string                       $groupOperator  AND or OR
     * @param GridFilter|null              $searchFilter   the single search rule of the grid, always AND-ed with the rest
     *
     * @return int
     */
    public function get_count($filters = null, string $groupOperator = 'AND', ?GridFilter $searchFilter = null)
    {
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('COUNT(u.id) AS count')
            ->from($this->table, 'u')
        ;

        if ($this->getUseMultipleUrl()) {
            $qb
                ->innerJoin('u', $this->access_url_rel_usergroup, 'a', 'u.id = a.usergroup_id')
                ->andWhere('a.access_url_id = :urlId')
                ->setParameter('urlId', (int) api_get_current_access_url_id())
            ;
        }

        $this->restrictToTheAuthorWhenTeachersManageClasses($qb);
        $this->applyGridFilters($qb, $filters, $groupOperator, $searchFilter);

        $row = $qb->executeQuery()->fetchAssociative();

        return false !== $row ? $row['count'] : 0;
    }

    /**
     * Teachers allowed to manage classes only see their own groups (platform administrators see them all).
     */
    private function restrictToTheAuthorWhenTeachersManageClasses(DbalQueryBuilder $qb): void
    {
        if ($this->allowTeachers() && !api_is_platform_admin()) {
            $qb->andWhere('u.author_id = :authorId')->setParameter('authorId', (int) api_get_user_id());
        }
    }

    /**
     * Applies the search rules of a jqGrid request, with the matching semantics of getWhereClause() in
     * model.ajax.php (LIKE wildcards typed by the user stay wildcards). The result is: searchFilter AND (filters
     * joined by the group operator). Values are bound, columns come from the allowlist.
     *
     * @param GridFilter|GridFilter[]|string|null $filters
     */
    private function applyGridFilters(
        DbalQueryBuilder $qb,
        $filters,
        string $groupOperator,
        ?GridFilter $searchFilter
    ): void {
        if (\is_string($filters) && '' !== trim($filters)) {
            throw new InvalidArgumentException('Free-form SQL conditions are not accepted: pass GridFilter objects.');
        }
        $groupOperator = 'OR' === strtoupper($groupOperator) ? 'OR' : 'AND';
        if (null !== $searchFilter) {
            GridFilterApplier::apply($qb, $searchFilter, self::GRID_COLUMNS, 'grid_search');
        }
        if ($filters instanceof GridFilter) {
            $filters = [$filters];
        }
        if (!\is_array($filters)) {
            return;
        }
        $predicates = [];
        foreach (array_values($filters) as $index => $filter) {
            $predicate = GridFilterApplier::predicate($qb, $filter, self::GRID_COLUMNS, 'grid_rule_'.$index);
            if (null !== $predicate) {
                $predicates[] = $predicate;
            }
        }
        if ([] !== $predicates) {
            $qb->andWhere('('.implode(' '.$groupOperator.' ', $predicates).')');
        }
    }

    /**
     * @param int $course_id
     * @param int $type
     *
     * @return mixed
     */
    public function getUserGroupByCourseWithDataCount($course_id, $type = -1)
    {
        $course_id = (int) $course_id;
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(c.id) AS count')
            ->from(UsergroupRelCourse::class, 'c')
            ->where('IDENTITY(c.course) = :courseId')
            ->setParameter('courseId', $course_id)
        ;
        if ($this->getUseMultipleUrl()) {
            // The group type is not applied in multi-URL mode.
            $qb
                ->innerJoin(AccessUrlRelUserGroup::class, 'a', 'WITH', 'IDENTITY(a.userGroup) = IDENTITY(c.usergroup)')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', (int) api_get_current_access_url_id())
            ;
        } else {
            $qb->innerJoin(Usergroup::class, 'a', 'WITH', 'a.id = IDENTITY(c.usergroup)');
            if (-1 != $type) {
                $qb->andWhere('a.groupType = :groupType')->setParameter('groupType', (int) $type);
            }
        }

        return $qb->getQuery()->getArrayResult()[0]['count'] ?? 0;
    }

    /**
     * @param string $name
     *
     * @return int
     */
    public function getIdByName($name)
    {
        $row = Database::select(
            'id',
            $this->table,
            ['where' => ['title = ?' => $name]],
            'first'
        );

        if ($row) {
            return (int) $row['id'];
        }

        return 0;
    }

    /**
     * Displays the title + grid.
     */
    public function returnGrid()
    {
        $html = '';
        $actions = '';
        if (api_is_platform_admin()) {
            $actions .= '<a href="../admin/index.php">'.
                Display::getMdiIcon(
                    ActionIcon::BACK,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_MEDIUM,
                    get_lang('Back to').' '.get_lang('Administration')
                ).
                '</a>';
        }

        $actions .= '<a href="'.api_get_self().'?action=add">'.
            Display::getMdiIcon(ActionIcon::ADD, 'ch-tool-icon-success', null, ICON_SIZE_MEDIUM, get_lang('Add classes')).
            '</a>';
        $actions .= Display::url(
            Display::getMdiIcon(ActionIcon::IMPORT_ARCHIVE, 'ch-tool-icon-success', null, ICON_SIZE_MEDIUM, get_lang('Import')),
            '/admin/usergroup-import'
        );
        $actions .= Display::url(
            Display::getMdiIcon(ActionIcon::EXPORT_CSV, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Export')),
            '/admin/usergroups-data/export'
        );
        $html .= Display::toolbarAction('toolbar', [$actions]);
        $html .= Display::grid_html('usergroups');

        return $html;
    }

    /**
     * Displays the title + grid.
     */
    public function displayToolBarUserGroupUsers()
    {
        // action links
        echo '<div class="actions">';
        $courseInfo = api_get_course_info();
        if (empty($courseInfo)) {
            echo '<a href="../admin/usergroups.php">'.
                Display::getMdiIcon(
                    ActionIcon::BACK,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_MEDIUM,
                    get_lang('Back to').' '.get_lang('Administration')
                ).
                '</a>';
        } else {
            echo Display::url(
                Display::getMdiIcon(
                    ActionIcon::BACK,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_MEDIUM,
                    get_lang('Back to').' '.get_lang('Administration')
                ),
                api_get_path(WEB_CODE_PATH).'user/class.php?'.api_get_cidreq()
            );
        }

        echo '</div>';
        echo Display::grid_html('usergroups');
    }

    /**
     * Get HTML grid.
     */
    public function display_teacher_view()
    {
        echo Display::grid_html('usergroups');
    }

    /**
     * Gets a list of course ids by user group.
     *
     * @param int  $id             user group id
     * @param bool $loadCourseData
     *
     * @return array
     */
    public function get_courses_by_usergroup($id, $loadCourseData = false)
    {
        if ($this->getUseMultipleUrl()) {
            $urlId = api_get_current_access_url_id();
            $from = $this->usergroup_rel_course_table." c
                    INNER JOIN {$this->access_url_rel_usergroup} a
                    ON (a.usergroup_id = c.usergroup_id) ";
            $whereConditionSql = 'a.usergroup_id = ? AND access_url_id = ? ';
            $whereConditionValues = [$id, $urlId];
        } else {
            $whereConditionSql = 'usergroup_id = ?';
            $whereConditionValues = [$id];
            $from = $this->usergroup_rel_course_table.' c ';
        }

        if ($loadCourseData) {
            $from .= " INNER JOIN {$this->table_course} as course ON c.course_id = course.id";
        }

        $where = ['where' => [$whereConditionSql => $whereConditionValues]];

        $select = 'course_id';
        if ($loadCourseData) {
            $select = 'course.*';
        }

        $results = Database::select(
            $select,
            $from,
            $where
        );

        $array = [];
        if (!empty($results)) {
            foreach ($results as $row) {
                if ($loadCourseData) {
                    $array[$row['id']] = $row;
                } else {
                    $array[] = $row['course_id'];
                }
            }
        }

        return $array;
    }

    /**
     * Gets all users that are part of a group or class.
     *
     * Example to obtain the number of registered:
     * <code>
     * <?php
     *
     * $options['where'] = [' usergroup.course_id = ? ' => $course_id];
     * $obj = new UserGroupModel();
     * $count = $obj->getUserGroupInCourse(
     * $options,
     * -1,
     * true,
     * true
     * );
     * echo "<pre>".var_export($count,true)."</pre>";
     * ?>
     * </code>
     *
     *
     * Example to obtain the list of classes or groups registered:
     * <code>
     * <?php
     *
     * $options['where'] = [' usergroup.course_id = ? ' => $course_id];
     * $obj = new UserGroupModel();
     * $students = $obj->getUserGroupInCourse(
     * $options,
     * -1,
     * false,
     * true
     * );
     * echo "<pre>".var_export($students,true)."</pre>";
     * ?>
     * </code>
     *
     * @param array $options
     * @param int   $type        0 = classes / 1 = social groups
     * @param bool  $withClasses Return with classes.
     *
     * @return array
     */
    public function getUserGroupInCourse(
        $options = [],
        $type = -1,
        $getCount = false,
        $withClasses = false
    ) {
        $data = [];
        $sqlClasses = '';
        $whereClasess = '';
        $resultClasess = null;
        $counts = 0;
        $select = 'DISTINCT u.*';
        if ($getCount) {
            $select = 'count(u.id) as count';
        }

        if (
            true == $withClasses &&
            isset($options['session_id']) &&
            0 != (int) $options['session_id']
        ) {
            $sessionId = (int) $options['session_id'];
            $courseId = (int) $options['course_id'];
            unset($options['session_id']);
            $whereClasess = " WHERE ur.session_id = $sessionId AND sc.c_id = $courseId ";
        } else {
            $withClasses = false;
        }

        if ($this->getUseMultipleUrl()) {
            if (true != $withClasses) {
                $sql = "SELECT $select
                    FROM {$this->usergroup_rel_course_table} usergroup
                    INNER JOIN {$this->table} u
                    ON (u.id = usergroup.usergroup_id)
                    INNER JOIN {$this->table_course} c
                    ON (usergroup.course_id = c.id)
                    INNER JOIN {$this->access_url_rel_usergroup} a
                    ON (a.usergroup_id = u.id)
                   ";
            } else {
                $sqlClasses = "SELECT".
                    " $select ".
                    " FROM".
                    " {$this->usergroup_rel_session_table} ur".
                    " INNER JOIN {$this->usergroup_table} u ON  u.id = ur.usergroup_id ".
                    " INNER JOIN `{$this->session_table}` s ON  s.id = ur.session_id".
                    " INNER JOIN {$this->access_url_rel_usergroup} a ON (a.usergroup_id = u.id) ".
                    " INNER JOIN {$this->session_rel_course_table} sc ON s.id = sc.session_id ".
                    " $whereClasess ";
            }
        } else {
            if (true != $withClasses) {
                $sql = "SELECT $select
                    FROM {$this->usergroup_rel_course_table} usergroup
                    INNER JOIN {$this->table} u
                    ON (u.id = usergroup.usergroup_id)
                    INNER JOIN {$this->table_course} c
                    ON (usergroup.course_id = c.id)
                   ";
            } else {
                $sqlClasses = "SELECT".
                    " $select ".
                    " FROM".
                    " {$this->usergroup_rel_session_table} ur".
                    " INNER JOIN {$this->usergroup_table} u ON  u.id = ur.usergroup_id ".
                    " INNER JOIN `{$this->session_table}` s ON  s.id = ur.session_id".
                    " INNER JOIN {$this->session_rel_course_table} sc ON s.id = sc.session_id ".
                    " $whereClasess ";
            }
        }
        if (-1 != $type) {
            $type = (int) $type;
            $options['where']['AND group_type = ? '] = $type;
        }
        if ($this->getUseMultipleUrl()) {
            $urlId = api_get_current_access_url_id();
            $options['where']['AND access_url_id = ? '] = $urlId;
        }

        $conditions = Database::parse_conditions($options);
        if (true == $withClasses) {
            // TODO(db-neutral): free-form WHERE options parsed by Database::parse_conditions() (callers pass SQL fragments)
            $resultClasess = Database::query($sqlClasses);
        } else {
            $sql .= $conditions;

            // TODO(db-neutral): free-form WHERE options parsed by Database::parse_conditions() (callers pass SQL fragments)
            $result = Database::query($sql);
        }

        if ($getCount) {
            if (!empty($result)) {
                if (Database::num_rows($result)) {
                    $row = Database::fetch_array($result);
                    $counts += $row['count'];
                }
            }
            if (!empty($sqlClasses)) {
                if (Database::num_rows($resultClasess)) {
                    $row = Database::fetch_array($resultClasess);
                    $counts += $row['count'];
                }
            }

            return $counts;
        }
        if (!empty($result)) {
            if (Database::num_rows($result) > 0) {
                while ($row = Database::fetch_assoc($result)) {
                    $data[] = $row;
                }
            }
        }
        if (!empty($sqlClasses)) {
            if (Database::num_rows($resultClasess) > 0) {
                while ($row = Database::fetch_assoc($resultClasess)) {
                    $data[] = $row;
                }
            }
        }

        return $data;
    }

    /**
     * @param array $options
     * @param int   $type
     * @param bool  $getCount
     * @param bool  $withClasses
     *
     * @return array|bool
     */
    public function getUserGroupNotInCourse(
        $options = [],
        $type = -1,
        $getCount = false,
        $withClasses = false
    ) {
        $data = [];
        $sqlClasses = '';
        $whereClasess = '';
        $resultClasess = null;
        $course_id = null;
        if (isset($options['course_id'])) {
            $course_id = (int) $options['course_id'];
            unset($options['course_id']);
        }

        if (empty($course_id)) {
            return false;
        }

        $select = 'DISTINCT u.*';
        if ($getCount) {
            $select = 'count(u.id) as count';
        }

        if (
            true == $withClasses &&
            isset($options['session_id']) &&
            0 != (int) $options['session_id']
        ) {
            $sessionId = (int) $options['session_id'];
            unset($options['session_id']);
            $whereClasess = " WHERE ur.session_id != $sessionId ";
        } else {
            $withClasses = false;
        }

        if ($this->getUseMultipleUrl()) {
            if (false == $withClasses) {
                $sql = "SELECT $select
                    FROM {$this->table} u
                    INNER JOIN {$this->access_url_rel_usergroup} a
                    ON (a.usergroup_id = u.id)
                    LEFT OUTER JOIN {$this->usergroup_rel_course_table} urc
                    ON (u.id = urc.usergroup_id AND course_id = $course_id)
            ";
            } else {
                $sqlClasses = " SELECT".
                    " $select".
                    " FROM".
                    " {$this->usergroup_rel_session_table} ur".
                    " LEFT OUTER  JOIN {$this->usergroup_table} u ON u.id = ur.usergroup_id".
                    " INNER JOIN {$this->access_url_rel_usergroup} a ON (a.usergroup_id = u.id) ".
                    " LEFT JOIN `{$this->session_table}` s ON s.id = ur.session_id".
                    " LEFT JOIN {$this->session_rel_course_table} sc ON s.id = sc.session_id ".
                    " $whereClasess ";
            }
        } else {
            if (false == $withClasses) {
                $sql = "SELECT $select
                    FROM {$this->table} u
                    LEFT OUTER JOIN {$this->usergroup_rel_course_table} urc
                    ON (u.id = urc.usergroup_id AND course_id = $course_id)
            ";
            } else {
                $sqlClasses = " SELECT".
                    " $select".
                    " FROM".
                    " {$this->usergroup_rel_session_table} ur".
                    " LEFT OUTER  JOIN {$this->usergroup_table} u ON u.id = ur.usergroup_id".
                    " LEFT JOIN `{$this->session_table}` s ON s.id = ur.session_id".
                    " LEFT JOIN {$this->session_rel_course_table} sc ON s.id = sc.session_id ".
                    " $whereClasess ";
            }
        }

        if (-1 != $type) {
            $type = (int) $type;
            $options['where']['AND group_type = ? '] = $type;
        }
        if ($this->getUseMultipleUrl()) {
            $urlId = api_get_current_access_url_id();
            $options['where']['AND access_url_id = ? '] = $urlId;
        }

        /*if ($this->allowTeachers()) {
            if (!api_is_platform_admin()) {
                $userId = api_get_user_id();
                $options['where']['AND author_id = ? '] = $userId;
            }
        }*/

        $conditions = Database::parse_conditions($options);

        if (true == $withClasses) {
            // TODO(db-neutral): free-form WHERE options parsed by Database::parse_conditions() (callers pass SQL fragments)
            $resultClasess = Database::query($sqlClasses);
        } else {
            $sql .= $conditions;
            // TODO(db-neutral): free-form WHERE options parsed by Database::parse_conditions() (callers pass SQL fragments)
            $result = Database::query($sql);
        }

        if ($getCount) {
            if (!empty($result)) {
                // TODO(db-neutral): free-form WHERE options parsed by Database::parse_conditions() (callers pass SQL fragments)
                $result = Database::query($sql);
                $array = Database::fetch_assoc($result);

                return $array['count'];
            }
            if (!empty($sqlClasses)) {
                if (Database::num_rows($resultClasess)) {
                    $row = Database::fetch_array($resultClasess);

                    return $row['count'];
                }
            }
        }
        if (!empty($result)) {
            if (Database::num_rows($result) > 0) {
                while ($row = Database::fetch_assoc($result)) {
                    $data[] = $row;
                }
            }
        }
        if (!empty($sqlClasses)) {
            if (Database::num_rows($resultClasess) > 0) {
                while ($row = Database::fetch_assoc($resultClasess)) {
                    $data[] = $row;
                }
            }
        }

        return $data;
    }

    /**
     * @param int $usergroup_id
     * @param int $course_id
     *
     * @return bool
     */
    public function usergroup_was_added_in_course(
        $usergroup_id,
        $course_id,
        $Session = 0
    ) {
        $Session = (int) $Session;
        $results = Database::select(
            'usergroup_id',
            $this->usergroup_rel_course_table,
            ['where' => ['course_id = ? AND usergroup_id = ?' => [$course_id, $usergroup_id]]]
        );

        $resultSession = Database::select(
            'usergroup_id',
            $this->usergroup_rel_session_table,
            ['where' => ['session_id = ? AND usergroup_id = ?' => [$Session, $usergroup_id]]]
        );

        if (empty($results) && 0 == $Session) {
            return false;
        }
        if ((empty($resultSession)) && 0 != $Session) {
            return false;
        }

        return true;
    }

    /**
     * Gets a list of session ids by user group.
     *
     * @param int $id group id
     *
     * @return array
     */
    public function get_sessions_by_usergroup($id)
    {
        $results = Database::select(
            'session_id',
            $this->usergroup_rel_session_table,
            ['where' => ['usergroup_id = ?' => $id]]
        );

        $array = [];
        if (!empty($results)) {
            foreach ($results as $row) {
                $array[] = $row['session_id'];
            }
        }

        return $array;
    }

    /**
     * Gets a list of user ids by user group.
     *
     * @param int   $id    user group id
     * @param array $roles
     *
     * @return array with a list of user ids
     */
    public function get_users_by_usergroup($id = null, $roles = [])
    {
        $relationCondition = '';
        if (!empty($roles)) {
            $relationConditionArray = [];
            foreach ($roles as $relation) {
                $relation = (int) $relation;

                if (0 === $relation) {
                    $relationConditionArray[] =
                        ' (relation_type = '.GROUP_USER_PERMISSION_READER.' OR relation_type = 2 OR relation_type IS NULL OR relation_type = \'\') ';
                } else {
                    $relationConditionArray[] = " relation_type = $relation ";
                }
            }
            $relationCondition = ' AND ( ';
            $relationCondition .= implode('OR', $relationConditionArray);
            $relationCondition .= ' ) ';
        }

        if (empty($id)) {
            $conditions = [];
        } else {
            $conditions = ['where' => ["usergroup_id = ? $relationCondition " => $id]];
        }

        $results = Database::select(
            'user_id',
            $this->usergroup_rel_user_table,
            $conditions
        );

        $array = [];
        if (!empty($results)) {
            foreach ($results as $row) {
                $array[] = $row['user_id'];
            }
        }

        return $array;
    }

    /**
     * Gets a list of user ids by user group and relation type.
     *
     * @param int $id       user group id
     * @param int $relation relation type
     *
     * @return array with a list of user ids
     */
    public function getUsersByUsergroupAndRelation($id, $relation = 0)
    {
        $relation = (int) $relation;

        if (0 === $relation) {
            // Default reader role: include canonical (0) + legacy (2) + null / empty
            $conditions = [
                'where' => [
                    'usergroup_id = ? AND (relation_type = ? OR relation_type = 2 OR relation_type IS NULL OR relation_type = \'\') ' => [
                        $id,
                        GROUP_USER_PERMISSION_READER,
                    ],
                ],
            ];
        } else {
            $conditions = [
                'where' => [
                    'usergroup_id = ? AND relation_type = ?' => [$id, $relation],
                ],
            ];
        }

        $results = Database::select(
            'user_id',
            $this->usergroup_rel_user_table,
            $conditions
        );

        $array = [];
        if (!empty($results)) {
            foreach ($results as $row) {
                $array[] = $row['user_id'];
            }
        }

        return $array;
    }

    /**
     * Get the group list for a user.
     *
     * @param int $userId       The user ID
     * @param int $filterByType Optional. The type of group
     *
     * @return array
     */
    public function getUserGroupListByUser($userId, $filterByType = null)
    {
        $userId = (int) $userId;
        if ($this->getUseMultipleUrl()) {
            $urlId = api_get_current_access_url_id();
            $from = $this->usergroup_rel_user_table." u
                INNER JOIN {$this->access_url_rel_usergroup} a
                ON (a.usergroup_id = u.usergroup_id)
                INNER JOIN {$this->table} g
                ON (u.usergroup_id = g.id)
                ";
            $where = ['where' => ['user_id = ? AND access_url_id = ? ' => [$userId, $urlId]]];
        } else {
            $from = $this->usergroup_rel_user_table." u
                INNER JOIN {$this->table} g
                ON (u.usergroup_id = g.id)
                ";
            $where = ['where' => ['user_id = ?' => $userId]];
        }

        if (null !== $filterByType) {
            $where['where'][' AND g.group_type = ?'] = (int) $filterByType;
        }

        $results = Database::select(
            'g.*',
            $from,
            $where
        );
        $array = [];
        if (!empty($results)) {
            foreach ($results as $row) {
                $array[] = $row;
            }
        }

        return $array;
    }

    /**
     * Gets the usergroup id list by user id.
     *
     * @param int $userId user id
     *
     * @return array
     */
    public function get_usergroup_by_user($userId)
    {
        $userId = (int) $userId;
        if ($this->getUseMultipleUrl()) {
            $urlId = api_get_current_access_url_id();
            $from = $this->usergroup_rel_user_table." u
                    INNER JOIN {$this->access_url_rel_usergroup} a
                    ON (a.usergroup_id = u.usergroup_id) ";
            $where = ['where' => ['user_id = ? AND access_url_id = ? ' => [$userId, $urlId]]];
        } else {
            $from = $this->usergroup_rel_user_table.' u ';
            $where = ['where' => ['user_id = ?' => $userId]];
        }

        $results = Database::select(
            'u.usergroup_id',
            $from,
            $where
        );

        $array = [];
        if (!empty($results)) {
            foreach ($results as $row) {
                $array[] = $row['usergroup_id'];
            }
        }

        return $array;
    }

    /**
     * Subscribes sessions to a group  (also adding the members of the group in the session and course).
     *
     * @param int   $usergroup_id          usergroup id
     * @param array $list                  list of session ids
     * @param bool  $deleteCurrentSessions Optional. Empty the session list for the usergroup (class)
     */
    public function subscribe_sessions_to_usergroup($usergroup_id, $list, $deleteCurrentSessions = true)
    {
        $current_list = $this->get_sessions_by_usergroup($usergroup_id);
        $user_list = $this->get_users_by_usergroup($usergroup_id);

        $delete_items = $new_items = [];
        if (!empty($list)) {
            foreach ($list as $session_id) {
                if (!in_array($session_id, $current_list)) {
                    $new_items[] = $session_id;
                }
            }
        }
        if ($deleteCurrentSessions) {
            if (!empty($current_list)) {
                foreach ($current_list as $session_id) {
                    if (!in_array($session_id, $list)) {
                        $delete_items[] = $session_id;
                    }
                }
            }

            // Deleting items
            if (!empty($delete_items)) {
                $keepUsersInSession = $this->isWorkflowSettingEnabled(
                    'usergroup_do_not_unsubscribe_users_from_session_on_session_unsubscribe'
                );

                foreach ($delete_items as $session_id) {
                    if (!$keepUsersInSession && !empty($user_list)) {
                        foreach ($user_list as $user_id) {
                            if ($this->userBelongsToAnotherUsergroupInSession((int) $user_id, (int) $session_id, (int) $usergroup_id)) {
                                continue;
                            }

                            SessionManager::unsubscribe_user_from_session($session_id, $user_id);
                        }
                    }
                    Database::delete(
                        $this->usergroup_rel_session_table,
                        ['usergroup_id = ? AND session_id = ?' => [$usergroup_id, $session_id]]
                    );
                }
            }
        }

        // Adding new relationships.
        if (!empty($new_items)) {
            foreach ($new_items as $session_id) {
                $params = ['session_id' => $session_id, 'usergroup_id' => $usergroup_id];
                Database::insert($this->usergroup_rel_session_table, $params);

                if (!empty($user_list)) {
                    SessionManager::subscribeUsersToSession(
                        $session_id,
                        $user_list,
                        null,
                        false
                    );
                }
            }
        }
    }

    /**
     * Subscribes courses to a group (also adding the members of the group in the course).
     *
     * @param int   $usergroup_id  usergroup id
     * @param array $list          list of course ids (integers)
     * @param bool  $delete_groups
     */
    public function subscribe_courses_to_usergroup($usergroup_id, $list, $delete_groups = true)
    {
        $current_list = $this->get_courses_by_usergroup($usergroup_id);
        $user_list = $this->get_users_by_usergroup($usergroup_id);

        $delete_items = [];
        $new_items    = [];

        // Detect new course assignments
        if (!empty($list)) {
            foreach ($list as $course_id) {
                if (!in_array($course_id, $current_list)) {
                    $new_items[] = (int) $course_id;
                }
            }
        }

        // Detect removed course assignments
        if (!empty($current_list)) {
            foreach ($current_list as $course_id) {
                if (!in_array($course_id, $list)) {
                    $delete_items[] = (int) $course_id;
                }
            }
        }

        // Remove old relations if required
        if ($delete_groups && !empty($delete_items)) {
            $this->unsubscribe_courses_from_usergroup($usergroup_id, $delete_items);
        }

        // Hosting / platform user limit
        $userLimit = (int) api_get_setting('platform.hosting_limit_users_per_course');

        // Add new course relations
        if (!empty($new_items)) {
            foreach ($new_items as $course_id) {
                $course_info = api_get_course_info_by_id($course_id);
                if (empty($course_info)) {
                    continue;
                }

                // Count current users already subscribed to the course
                $currentCourseUsers = CourseManager::get_user_list_from_course_code(
                    $course_info['code'],
                    null,
                    null,
                    null,
                    true
                );
                $currentUserCount = is_array($currentCourseUsers) ? count($currentCourseUsers) : 0;

                // Number of users coming from the class
                $incomingUsersCount = is_array($user_list) ? count($user_list) : 0;

                // Validate hosting user limit
                if ($userLimit > 0 && ($currentUserCount + $incomingUsersCount) > $userLimit) {
                    // Skip this course assignment silently
                    // Reason: assigning this class would exceed the user limit
                    continue;
                }

                // Subscribe users to course
                if (!empty($user_list)) {
                    foreach ($user_list as $user_id) {
                        CourseManager::subscribeUser($user_id, $course_id);
                    }
                }

                // Persist relation usergroup ↔ course
                Database::insert(
                    $this->usergroup_rel_course_table,
                    [
                        'course_id'    => $course_id,
                        'usergroup_id' => $usergroup_id,
                    ]
                );
            }
        }
    }

    /**
     * @param int   $usergroup_id
     * @param array $delete_items
     */
    public function unsubscribe_courses_from_usergroup($usergroup_id, $delete_items, $sessionId = 0)
    {
        $sessionId = (int) $sessionId;

        if (empty($delete_items)) {
            return;
        }

        $user_list = $this->get_users_by_usergroup($usergroup_id);
        $keepUsersInCourse = $this->isWorkflowSettingEnabled(
            'usergroup_do_not_unsubscribe_users_from_course_on_course_unsubscribe'
        );

        foreach ($delete_items as $course_id) {
            $course_info = api_get_course_info_by_id((int) $course_id);

            if (!$course_info) {
                continue;
            }

            GroupManager::cleanupGroupsLinkedToUsergroupForCourse(
                (int) $usergroup_id,
                (int) $course_id,
                $sessionId
            );

            if (!$keepUsersInCourse && !empty($user_list)) {
                foreach ($user_list as $user_id) {
                    if ($this->userBelongsToAnotherUsergroupInCourse(
                        (int) $user_id,
                        (int) $course_id,
                        (int) $usergroup_id
                    )) {
                        continue;
                    }

                    CourseManager::unsubscribe_user(
                        $user_id,
                        $course_info['code'],
                        $sessionId
                    );
                }
            }

            Database::delete(
                $this->usergroup_rel_course_table,
                [
                    'usergroup_id = ? AND course_id = ?' => [
                        $usergroup_id,
                        (int) $course_id,
                    ],
                ]
            );
        }
    }

    /**
     * Remove a usergroup from courses without unsubscribing the individual users.
     *
     * Only the usergroup↔course link is deleted; students remain enrolled
     * in the course independently.
     */
    public function unsubscribeOnlyCoursesFromUsergroup(int $usergroup_id, array $delete_items): void
    {
        if (empty($delete_items)) {
            return;
        }

        foreach ($delete_items as $course_id) {
            $course_info = api_get_course_info_by_id((int) $course_id);
            if (!empty($course_info)) {
                Database::delete(
                    $this->usergroup_rel_course_table,
                    [
                        'usergroup_id = ? AND course_id = ?' => [
                            $usergroup_id,
                            (int) $course_id,
                        ],
                    ]
                );
            }
        }
    }

    /**
     * Checks whether a user still belongs to another class subscribed to the same course.
     */
    private function userBelongsToAnotherUsergroupInCourse(int $userId, int $courseId, int $excludedUsergroupId): bool
    {
        if ($userId <= 0 || $courseId <= 0 || $excludedUsergroupId <= 0) {
            return false;
        }

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('uru.id')
            ->from(UsergroupRelUser::class, 'uru')
            ->innerJoin(UsergroupRelCourse::class, 'ugc', 'WITH', 'ugc.usergroup = uru.usergroup')
            ->where('IDENTITY(uru.user) = :userId')
            ->andWhere('IDENTITY(ugc.course) = :courseId')
            ->andWhere('IDENTITY(uru.usergroup) <> :excludedUsergroupId')
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId)
            ->setParameter('excludedUsergroupId', $excludedUsergroupId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;

        return [] !== $rows;
    }

    /**
     * A session subscription must survive removal of one of its granting classes.
     */
    private function userBelongsToAnotherUsergroupInSession(int $userId, int $sessionId, int $excludedUsergroupId): bool
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('uru.id')
            ->from(UsergroupRelUser::class, 'uru')
            ->innerJoin('uru.usergroup', 'ug')
            ->innerJoin('ug.sessions', 'ugs')
            ->where('IDENTITY(uru.user) = :userId')
            ->andWhere('IDENTITY(ugs.session) = :sessionId')
            ->andWhere('ug.id <> :excludedUsergroupId')
            ->setParameter('userId', $userId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('excludedUsergroupId', $excludedUsergroupId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;

        return [] !== $rows;
    }

    /**
     * Subscribe users to a group.
     *
     * @param int   $usergroup_id                     usergroup id
     * @param array $list                             list of user ids
     * @param bool  $delete_users_not_present_in_list
     * @param int   $relationType
     */
    public function subscribe_users_to_usergroup(
        $usergroup_id,
        $list,
        $delete_users_not_present_in_list = true,
        $relationType = 0
    ) {
        // Normalize relation type
        $relationType = (int) $relationType;

        // Detect group type to keep legacy behaviour for classic classes
        $groupInfo = $this->get($usergroup_id);
        $isSocialGroup = isset($groupInfo['group_type']) && (int) $groupInfo['group_type'] === Usergroup::SOCIAL_CLASS;
        $isClassGroup  = isset($groupInfo['group_type']) && (int) $groupInfo['group_type'] === Usergroup::NORMAL_CLASS;

        if ($isSocialGroup) {
            $current_list = $this->getUsersByUsergroupAndRelation($usergroup_id, $relationType);
        } else {
            $current_list = $this->get_users_by_usergroup($usergroup_id);
        }

        $course_list  = $this->get_courses_by_usergroup($usergroup_id);
        $session_list = $this->get_sessions_by_usergroup($usergroup_id);
        $session_list = array_filter($session_list);

        $delete_items = [];
        $new_items    = [];

        // Compute new users to add
        if (!empty($list)) {
            foreach ($list as $user_id) {
                if (!in_array($user_id, $current_list)) {
                    $new_items[] = $user_id;
                }
            }
        }

        // Compute users to delete (present before, not present now)
        if (!empty($current_list)) {
            foreach ($current_list as $user_id) {
                if (!in_array($user_id, $list)) {
                    $delete_items[] = $user_id;
                }
            }
        }

        // Deleting items
        if (!empty($delete_items) && $delete_users_not_present_in_list) {
            $keepUsersInCourseAndSession = $this->isWorkflowSettingEnabled(
                'usergroup_do_not_unsubscribe_users_from_course_nor_session_on_user_unsubscribe'
            );

            foreach ($delete_items as $user_id) {
                if (!$keepUsersInCourseAndSession) {
                    // Remove course subscriptions
                    if (!empty($course_list)) {
                        foreach ($course_list as $course_id) {
                            $course_info = api_get_course_info_by_id($course_id);

                            if (!empty($course_info)) {
                                CourseManager::unsubscribe_user($user_id, $course_info['code']);
                            }
                        }
                    }

                    // Remove session subscriptions
                    if (!empty($session_list)) {
                        foreach ($session_list as $session_id) {
                            if ($this->userBelongsToAnotherUsergroupInSession((int) $user_id, (int) $session_id, (int) $usergroup_id)) {
                                continue;
                            }

                            SessionManager::unsubscribe_user_from_session($session_id, $user_id);
                        }
                    }
                }

                // Remove from usergroup_rel_user:
                // - Social groups: delete exactly this role (even if it is 0 = reader).
                // - Normal classes: keep legacy default behaviour.
                if ($isSocialGroup) {
                    // Strict per-role deletion, with reader-role legacy tolerance
                    if ($relationType === 0) {
                        // Default reader role: treat legacy 2 as equivalent
                        Database::delete(
                            $this->usergroup_rel_user_table,
                            [
                                'usergroup_id = ? AND user_id = ? AND (relation_type = "0" OR relation_type = "2" OR relation_type IS NULL OR relation_type = "")' => [
                                    $usergroup_id,
                                    $user_id,
                                ],
                            ]
                        );
                    } else {
                        // Other roles: delete only this specific role
                        Database::delete(
                            $this->usergroup_rel_user_table,
                            [
                                'usergroup_id = ? AND user_id = ? AND relation_type = ?' => [
                                    $usergroup_id,
                                    $user_id,
                                    $relationType,
                                ],
                            ]
                        );
                    }
                } else {
                    // Legacy: default/empty relation_type
                    Database::delete(
                        $this->usergroup_rel_user_table,
                        [
                            'usergroup_id = ? AND user_id = ? AND (relation_type = "0" OR relation_type = "2" OR relation_type IS NULL OR relation_type = "")' => [
                                $usergroup_id,
                                $user_id,
                            ],
                        ]
                    );
                }
            }
        }

        // Adding new relationships
        if (!empty($new_items)) {
            // Add sessions
            if (!empty($session_list)) {
                foreach ($session_list as $session_id) {
                    SessionManager::subscribeUsersToSession($session_id, $new_items, null, false);
                }
            }

            foreach ($new_items as $user_id) {
                // Add courses
                if (!empty($course_list)) {
                    foreach ($course_list as $course_id) {
                        CourseManager::subscribeUser($user_id, $course_id);
                    }
                }

                // Persist relation in usergroup_rel_user
                $params = [
                    'user_id'      => $user_id,
                    'usergroup_id' => $usergroup_id,
                    'relation_type'=> $relationType,
                ];

                Database::insert($this->usergroup_rel_user_table, $params);
            }
        }

        // Keep course groups linked to this class consistent with the final class membership.
        GroupManager::synchronizeGroupsLinkedToUsergroup((int) $usergroup_id, $this->get_users_by_usergroup($usergroup_id));

    }

    /**
     * Gets a list of groups ids by user group
     * @param   int  $id   user group id
     * @return  array
     */
    /**
     * Gets groups linked to a usergroup, optionally filtered by course, category and session.
     *
     * @return array<array{groupId: int, cId: int}>
     */
    public function getGroupsByUsergroup(int $id, ?int $c_id = null, ?int $category_id = null, ?int $id_session = null): array
    {
        $id_session = $id_session ?? 0;
        $em = Database::getManager();

        $qb = $em->createQueryBuilder();
        $qb->select('IDENTITY(rel.group) AS groupId, IDENTITY(rel.course) AS cId')
            ->from(\Chamilo\CourseBundle\Entity\CGroupRelUsergroup::class, 'rel')
            ->innerJoin('rel.group', 'g')
            ->where('rel.usergroup = :ugId')
            ->andWhere('rel.session = :sid OR (rel.session IS NULL AND :sid = 0)')
            ->setParameter('ugId', $id, \Doctrine\DBAL\Types\Types::INTEGER)
            ->setParameter('sid', $id_session, \Doctrine\DBAL\Types\Types::INTEGER)
        ;

        if (null !== $c_id) {
            $qb->andWhere('rel.course = :cId')
                ->setParameter('cId', $c_id, \Doctrine\DBAL\Types\Types::INTEGER);
        }

        if (null !== $category_id) {
            $qb->andWhere('g.category = :catId')
                ->setParameter('catId', $category_id, \Doctrine\DBAL\Types\Types::INTEGER);
        }

        $results = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $results[] = [
                'groupId' => (int) $row['groupId'],
                'cId' => (int) $row['cId'],
            ];
        }

        return $results;
    }




    /**
     * @deprecated Use UsergroupRepository::getByTitleInUrl().
     *
     * @param string $title
     *
     * @return bool
     * @throws Exception
     */
    public function usergroup_exists(string $title): bool
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('u.id')
            ->from(Usergroup::class, 'u')
            ->where('u.title = :title')
            ->setParameter('title', $title)
            ->setMaxResults(1)
        ;
        if ($this->getUseMultipleUrl()) {
            $qb
                ->innerJoin(AccessUrlRelUserGroup::class, 'a', 'WITH', 'IDENTITY(a.userGroup) = u.id')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', (int) api_get_current_access_url_id())
            ;
        }

        return [] !== $qb->getQuery()->getArrayResult();
    }

    private function isWorkflowSettingEnabled(string $variable): bool
    {
        $value = api_get_setting('workflows.'.$variable);

        if (true === $value || 1 === $value) {
            return true;
        }

        $normalized = strtolower(trim((string) $value));

        return 'true' === $normalized || '1' === $normalized;
    }

    /**
     * @return bool
     */
    public function allowTeachers()
    {
        return 'true' === api_get_setting('profile.allow_teachers_to_classes');
    }

    /**
     * @param int                          $sidx
     * @param int                          $sord
     * @param int                          $start
     * @param int                          $limit
     * @param GridFilter|GridFilter[]|null $filters       jqGrid search rules, joined by $groupOperator
     * @param string                       $groupOperator AND or OR
     * @param GridFilter|null              $searchFilter  the single search rule of the grid, AND-ed with the rest
     *
     * @return array
     */
    public function getUsergroupsPagination(
        $sidx,
        $sord,
        $start,
        $limit,
        $filters = null,
        string $groupOperator = 'AND',
        ?GridFilter $searchFilter = null
    ) {
        $sord = in_array(strtolower($sord), ['asc', 'desc']) ? $sord : 'desc';

        $start = (int) $start;
        $limit = (int) $limit;

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('u.*')
            ->distinct()
            ->from($this->table, 'u')
        ;

        if ($this->getUseMultipleUrl()) {
            $qb
                ->innerJoin('u', $this->access_url_rel_usergroup, 'a', 'u.id = a.usergroup_id')
                ->andWhere('a.access_url_id = :urlId')
                ->setParameter('urlId', (int) api_get_current_access_url_id())
            ;
        }

        $this->restrictToTheAuthorWhenTeachersManageClasses($qb);
        $this->applyGridFilters($qb, $filters, $groupOperator, $searchFilter);

        $result = $qb
            ->orderBy('u.title', 'DESC' === strtoupper((string) $sord) ? 'DESC' : 'ASC')
            ->setFirstResult($start)
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative()
        ;

        $new_result = [];
        if (!empty($result)) {
            foreach ($result as $group) {
                $group['sessions'] = count($this->get_sessions_by_usergroup($group['id']));
                $validCourses = $this->get_courses_by_usergroup($group['id'], true);
                $group['courses'] = is_array($validCourses) ? count($validCourses) : 0;
                $roles = [];
                switch ($group['group_type']) {
                    case 0:
                        $group['group_type'] = Display::label(get_lang('Class'), 'info');
                        $roles = [0];
                        break;
                    case 1:
                        $group['group_type'] = Display::label(get_lang('Social'), 'success');
                        $roles = [
                            GROUP_USER_PERMISSION_ADMIN,
                            GROUP_USER_PERMISSION_READER,
                            GROUP_USER_PERMISSION_MODERATOR,
                            GROUP_USER_PERMISSION_HRM,
                        ];
                        break;
                }
                $group['users'] = Display::url(
                    count($this->get_users_by_usergroup($group['id'], $roles)),
                    '/admin/usergroup-users/'.$group['id']
                );
                $new_result[] = $group;
            }
            $result = $new_result;
        }
        $columns = ['title', 'users', 'courses', 'sessions', 'group_type'];

        if (!in_array($sidx, $columns)) {
            $sidx = 'title';
        }

        // Multidimensional sort
        $result = msort($result, $sidx, $sord);

        return $result;
    }

    /**
     * @param array $options
     *
     * @return array
     */
    public function getDataToExport($options = [])
    {
        if ($this->getUseMultipleUrl()) {
            $urlId = api_get_current_access_url_id();
            $from = $this->table." u
                    INNER JOIN {$this->access_url_rel_usergroup} a
                    ON (u.id = a.usergroup_id)";
            $options = ['where' => ['access_url_id = ? ' => $urlId]];
            if ($this->allowTeachers()) {
                $options['where'] = [' author_id = ? ' => api_get_user_id()];
            }
            $classes = Database::select('a.id, title, description', $from, $options);
        } else {
            if ($this->allowTeachers()) {
                $options['where'] = [' author_id = ? ' => api_get_user_id()];
            }
            $classes = Database::select('id, title, description', $this->table, $options);
        }

        $result = [];
        if (!empty($classes)) {
            foreach ($classes as $data) {
                $users = $this->getUserListByUserGroup($data['id']);
                $userToString = null;
                if (!empty($users)) {
                    $userNameList = [];
                    foreach ($users as $userData) {
                        $userNameList[] = $userData['username'];
                    }
                    $userToString = implode(',', $userNameList);
                }
                $data['users'] = $userToString;
                $result[] = $data;
            }
        }

        return $result;
    }

    /**
     * @param string $firstLetter
     * @param int    $limit
     *
     * @return array
     */
    public function filterByFirstLetter($firstLetter, $limit = 0)
    {
        $limit = (int) $limit;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('g.id AS id', 'g.title AS title')
            ->from(Usergroup::class, 'g')
            ->where('g.title LIKE :letter OR g.title LIKE :lowerLetter')
            ->orderBy('g.title', 'DESC')
            ->setParameter('letter', $firstLetter.'%')
            ->setParameter('lowerLetter', api_strtolower($firstLetter).'%')
        ;
        if ($this->getUseMultipleUrl()) {
            $qb
                ->innerJoin(AccessUrlRelUserGroup::class, 'a', 'WITH', 'IDENTITY(a.userGroup) = g.id')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', (int) api_get_current_access_url_id())
            ;
        }
        if (!empty($limit)) {
            $qb->setMaxResults($limit);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Select user group not in list.
     */
    public function getUserGroupNotInList(array $list, int $accessUrlId): array
    {
        $params = [];

        $sql = "SELECT g.*
            FROM {$this->table} g";

        if ($this->getUseMultipleUrl()) {
            $sql .= " LEFT JOIN {$this->access_url_rel_usergroup} a
                  ON (g.id = a.usergroup_id AND a.access_url_id = ?)";
            $params[] = $accessUrlId;
            $sql .= " WHERE a.usergroup_id IS NULL";
        } else {
            $sql .= " WHERE 1=1";
        }

        if (!empty($list)) {
            $placeholders = implode(',', array_fill(0, count($list), '?'));
            $sql .= " AND g.id NOT IN ($placeholders)";
            $params = array_merge($params, array_map('intval', $list));
        }

        $sql .= " ORDER BY g.title";

        $stmt = Database::getManager()->getConnection()->executeQuery($sql, $params);

        return Database::store_result($stmt, 'ASSOC');
    }

    /**
     * @param $params
     * @param bool $showQuery
     *
     * @return bool|int
     */
    public function save($params, $showQuery = false)
    {
        $params['updated_at'] = $params['created_at'] = api_get_utc_datetime();
        $params['group_type'] = isset($params['group_type']) ? Usergroup::SOCIAL_CLASS : Usergroup::NORMAL_CLASS;
        $params['allow_members_leave_group'] = isset($params['allow_members_leave_group']) ? 1 : 0;
        $params['url'] = $params['url'] ?? "";
        $params['visibility'] = $params['visibility'] ?? Usergroup::GROUP_PERMISSION_OPEN;

        $userGroupExists = $this->usergroup_exists(trim($params['title']));
        if (false === $userGroupExists) {
            $userGroup = new Usergroup();
            $repo = Container::getUsergroupRepository();
            $userGroup
                ->setTitle(trim($params['title']))
                ->setDescription($params['description'])
                ->setUrl($params['url'])
                ->setVisibility($params['visibility'])
                ->setGroupType($params['group_type'])
                ->setAllowMembersToLeaveGroup($params['allow_members_leave_group'])
            ;
            if ($this->allowTeachers()) {
                $userGroup->setAuthorId(api_get_user_id());
            }

            $repo->create($userGroup);

            $id = $userGroup->getId();
            if ($id) {
                if ($this->getUseMultipleUrl()) {
                    $this->subscribeToUrl($id, api_get_current_access_url_id());
                }

                if (Usergroup::SOCIAL_CLASS == $params['group_type']) {
                    $this->add_user_to_group(
                        api_get_user_id(),
                        $id,
                        $params['group_type']
                    );
                }
                $request = Container::getRequest();
                $file = $request->files->get('picture');
                if (null !== $file) {
                    $this->manageFileUpload($userGroup, $file);
                }
            }

            return $id;
        }

        return false;
    }

    public function update($params, $showQuery = false): bool
    {
        $em = Database::getManager();
        $repo = Container::getUsergroupRepository();
        /** @var Usergroup $userGroup */
        $userGroup = $repo->find($params['id']);
        if (null === $userGroup) {
            return false;
        }

        if (isset($params['title'])) {
            $userGroup->setTitle($params['title']);
        }

        if (isset($params['description'])) {
            $userGroup->setDescription($params['description']);
        }

        if (isset($params['visibility'])) {
            $userGroup->setVisibility($params['visibility']);
        }

        if (isset($params['url'])) {
            $userGroup->setUrl($params['url']);
        }

        $userGroup
            ->setGroupType(isset($params['group_type']) ? Usergroup::SOCIAL_CLASS : Usergroup::NORMAL_CLASS)
            ->setAllowMembersToLeaveGroup(isset($params['allow_members_leave_group']) ? 1 : 0)
        ;
        $cropImage = $params['picture_crop_result'] ?? null;
        $picture = $_FILES['picture'] ?? null;
        if (!empty($picture)) {
            $request = Container::getRequest();
            $file = $request->files->get('picture');
            if (null !== $file) {
                $this->manageFileUpload($userGroup, $file, $cropImage);
            }
        }

        $em->persist($userGroup);
        $em->flush();

        if (isset($params['delete_picture'])) {
            $this->delete_group_picture($params['id']);
        }

        return true;
    }

    public function manageFileUpload(
        Usergroup $userGroup,
        UploadedFile $picture,
        string $cropParameters = ''
    ): ?ResourceFile {
        $illustrationRepo = Container::getIllustrationRepository();

        return $illustrationRepo->addIllustration($userGroup, api_get_user_entity(), $picture, $cropParameters);
    }

    /**
     * @param int $groupId
     *
     * @return string
     */
    public function delete_group_picture($groupId)
    {
        $repo = Container::getUsergroupRepository();
        $userGroup = $repo->find($groupId);
        if ($userGroup) {
            $illustrationRepo = Container::getIllustrationRepository();
            $illustrationRepo->deleteIllustration($userGroup);
        }
    }

    /**
     * @return mixed
     */
    public function getGroupType()
    {
        return $this->groupType;
    }

    /**
     * @param int $id
     *
     * @return bool|void
     */
    public function delete($id)
    {
        $id = (int) $id;
        if ($this->getUseMultipleUrl()) {
            $this->unsubscribeToUrl($id, api_get_current_access_url_id());
        }

        $em = Container::getEntityManager();
        foreach ([UsergroupRelUser::class, UsergroupRelCourse::class, UsergroupRelSession::class] as $relationClass) {
            $em->createQueryBuilder()
                ->delete($relationClass, 'r')
                ->where('IDENTITY(r.usergroup) = :id')
                ->setParameter('id', $id)
                ->getQuery()
                ->execute()
            ;
        }

        $repo = Container::getUsergroupRepository();
        $userGroup = $repo->find($id);
        $repo->delete($userGroup);
    }

    /**
     * @param int $id
     * @param int $urlId
     */
    public function subscribeToUrl($id, $urlId)
    {
        Database::insert(
            $this->access_url_rel_usergroup,
            [
                'access_url_id' => $urlId,
                'usergroup_id' => $id,
            ]
        );
    }

    /**
     * @param int $id
     * @param int $urlId
     */
    public function unsubscribeToUrl($id, $urlId)
    {
        Database::delete(
            $this->access_url_rel_usergroup,
            [
                'access_url_id = ? AND usergroup_id = ? ' => [$urlId, $id],
            ]
        );
    }

    /**
     * @param $needle
     *
     * @return xajaxResponse
     */
    public static function searchUserGroupAjax($needle)
    {
        $response = new xajaxResponse();
        $return = '';

        if (!empty($needle)) {
            // xajax send utf8 datas... datas in db can be non-utf8 datas
            $charset = api_get_system_encoding();
            $needle = api_convert_encoding($needle, $charset, 'utf-8');

            $rows = Container::getEntityManager()->createQueryBuilder()
                ->select('u.id AS id', 'u.title AS title')
                ->from(Usergroup::class, 'u')
                ->where('u.title LIKE :needle')
                ->orderBy('u.title', 'ASC')
                ->setParameter('needle', $needle.'%')
                ->setMaxResults(11)
                ->getQuery()
                ->getArrayResult()
            ;
            $i = 0;
            foreach ($rows as $data) {
                $i++;
                if ($i <= 10) {
                    $return .= '<a
                    href="javascript: void(0);"
                    onclick="javascript: add_user_to_url(\''.addslashes($data['id']).'\',\''.addslashes($data['title']).' \')">'.$data['title'].' </a><br />';
                } else {
                    $return .= '...<br />';
                }
            }
        }
        $response->addAssign('ajax_list_courses', 'innerHTML', api_utf8_encode($return));

        return $response;
    }

    /**
     * Get user list by usergroup.
     *
     * @param int    $id
     * @param string $orderBy
     *
     * @return array
     */
    public function getUserListByUserGroup($id, $orderBy = '')
    {
        $connection = Container::getEntityManager()->getConnection();
        $qb = $connection->createQueryBuilder()
            ->select('u.*')
            ->from($connection->quoteIdentifier($this->table_user), 'u')
            ->innerJoin('u', $this->usergroup_rel_user_table, 'c', 'c.user_id = u.id')
            ->where('u.active <> :softDeleted')
            ->andWhere('c.usergroup_id = :groupId')
            ->setParameter('softDeleted', USER_SOFT_DELETED)
            ->setParameter('groupId', (int) $id)
        ;
        // Only allowlisted columns may order the list; anything else falls back to the id.
        $order = $this->parseUserOrder((string) $orderBy);
        if ([] === $order) {
            $order = ['u.id' => 'ASC'];
        }
        foreach ($order as $column => $direction) {
            $qb->addOrderBy($column, $direction);
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Parses "col [ASC|DESC], u.col2 DESC" against the user order allowlist.
     *
     * @return array<string, string> SQL column => direction, empty when the string is empty or not allowed
     */
    private function parseUserOrder(string $orderBy): array
    {
        $order = [];
        foreach (explode(',', $orderBy) as $element) {
            $bits = array_values(array_filter(explode(' ', trim($element)), static fn (string $bit): bool => '' !== $bit));
            $column = isset($bits[0]) ? preg_replace('/^u\./', '', $bits[0]) : '';
            $direction = isset($bits[1]) ? strtoupper($bits[1]) : 'ASC';
            if ('' === $column
                || \count($bits) > 2
                || !\in_array($column, self::USER_ORDER_COLUMNS, true)
                || !\in_array($direction, ['ASC', 'DESC'], true)
            ) {
                return [];
            }
            $order['u.'.$column] = $direction;
        }

        return $order;
    }

    /**
     * @param FormValidator $form
     * @param string        $type
     */
    public function setForm($form, $type = 'add', Usergroup $userGroup = null)
    {
        $header = '';
        switch ($type) {
            case 'add':
                $header = get_lang('Add');
                break;
            case 'edit':
                $header = get_lang('Edit');
                break;
        }

        $form->addHeader($header);

        // Name
        $form->addText('title', get_lang('Title'), true, ['maxlength' => 255]);
        $form->addRule('title', '', 'maxlength', 255);

        // Description
        $form->addHtmlEditor(
            'description',
            get_lang('Description'),
            false,
            false,
            [
                'ToolbarSet' => 'Minimal',
            ]
        );
        $form->applyFilter('description', 'trim');

        if ($this->showGroupTypeSetting) {
            $form->addElement(
                'checkbox',
                'group_type',
                null,
                get_lang('Social group')
            );
        }

        // url
        $form->addText('url', get_lang('URL'), false);

        // Picture
        //$allowed_picture_types = $this->getAllowedPictureExtensions();

        // Picture
        $form->addFile(
            'picture',
            get_lang('Add a picture'),
            ['id' => 'picture', 'class' => 'picture-form', 'crop_image' => true, 'crop_ratio' => '1 / 1']
        );

        $repo = Container::getIllustrationRepository();
        if ($userGroup && $repo->hasIllustration($userGroup)) {
            $picture = $repo->getIllustrationUrl($userGroup);
            $img = '<img src="'.$picture.'" />';
            $form->addLabel(null, $img);
            $form->addElement('checkbox', 'delete_picture', '', get_lang('Remove picture'));
        }

        $form->addSelect('visibility', get_lang('Group permissions'), $this->getGroupStatusList());
        $form->setRequiredNote('<span class="form_required">*</span> <small>'.get_lang('Required field').'</small>');
        $form->addElement('checkbox', 'allow_members_leave_group', '', get_lang('Allow members to leave group'));

        // Setting the form elements
        if ('add' === $type) {
            $form->addButtonCreate($header);
        } else {
            $form->addButtonUpdate($header);
        }
    }

    /**
     * Gets the current group image.
     *
     * @param string $id group id
     * @param string picture group name
     * @param string height
     * @param int $size_picture picture size it can be small_,  medium_  or  big_
     * @param string style css
     *
     * @return string
     */
    public function get_picture_group(
        $id,
        $picture_file,
        $height,
        $size_picture = GROUP_IMAGE_SIZE_MEDIUM,
        $style = ''
    ) {
        $repoIllustration = Container::getIllustrationRepository();
        $repoUserGroup = Container::getUsergroupRepository();
        $userGroup = $repoUserGroup->find($id);

        return $repoIllustration->getIllustrationUrl($userGroup);

        /*
        $picture = [];
        //$picture['style'] = $style;
        if ('unknown.jpg' === $picture_file) {
            $picture['file'] = Display::returnIconPath($picture_file);

            return $picture;
        }

        switch ($size_picture) {
            case GROUP_IMAGE_SIZE_ORIGINAL:
                $size_picture = '';
                break;
            case GROUP_IMAGE_SIZE_BIG:
                $size_picture = 'big_';
                break;
            case GROUP_IMAGE_SIZE_MEDIUM:
                $size_picture = 'medium_';
                break;
            case GROUP_IMAGE_SIZE_SMALL:
                $size_picture = 'small_';
                break;
            default:
                $size_picture = 'medium_';
        }

        $image_array_sys = $this->get_group_picture_path_by_id($id, 'system', false, true);
        $image_array = $this->get_group_picture_path_by_id($id, 'web', false, true);
        $file = $image_array_sys['dir'].$size_picture.$picture_file;
        if (file_exists($file)) {
            $picture['file'] = $image_array['dir'].$size_picture.$picture_file;
            //$picture['style'] = '';
            if ($height > 0) {
                $dimension = api_getimagesize($picture['file']);
                $margin = ($height - $dimension['width']) / 2;
                //@ todo the padding-top should not be here
            }
        } else {
            $file = $image_array_sys['dir'].$picture_file;
            if (file_exists($file) && !is_dir($file)) {
                $picture['file'] = $image_array['dir'].$picture_file;
            } else {
                $picture['file'] = Display::returnIconPath('group_na.png', 64);
            }
        }

        return $picture;*/
    }

    /**
     * @return array
     */
    public function getAllowedPictureExtensions()
    {
        return ['jpg', 'jpeg', 'png', 'gif'];
    }

    public function getGroupStatusList(): array
    {
        return [
            GROUP_PERMISSION_OPEN => get_lang('Open'),
            GROUP_PERMISSION_CLOSED => get_lang('Closed'),
        ];
    }

    /**
     * @param int $type
     */
    public function setGroupType($type)
    {
        $this->groupType = (int) $type;
    }

    /**
     * @param int $group_id
     * @param int $user_id
     *
     * @return bool
     */
    public function is_group_admin($group_id, $user_id = 0)
    {
        if (empty($user_id)) {
            $user_id = api_get_user_id();
        }
        $user_role = $this->get_user_group_role($user_id, $group_id);
        if (in_array($user_role, [GROUP_USER_PERMISSION_ADMIN])) {
            return true;
        }

        return false;
    }

    /**
     * @param int $group_id
     * @param int $user_id
     *
     * @return bool
     */
    public function isGroupModerator($group_id, $user_id = 0)
    {
        if (empty($user_id)) {
            $user_id = api_get_user_id();
        }
        $user_role = $this->get_user_group_role($user_id, $group_id);
        if (in_array($user_role, [GROUP_USER_PERMISSION_ADMIN, GROUP_USER_PERMISSION_MODERATOR])) {
            return true;
        } else {
            return false;
        }
    }

    /**
     * Whether the user may invite other users into the group: platform admins,
     * group admins and group moderators (a plain member or a stranger may not).
     *
     * @param int $group_id
     * @param int $user_id  0 for the current user
     *
     * @return bool
     */
    public function canInviteToGroup($group_id, $user_id = 0)
    {
        if (api_is_platform_admin()) {
            return true;
        }

        return $this->isGroupModerator($group_id, $user_id);
    }

    /**
     * Ids of the confirmed friends of a user (friends and good friends: not pending friend requests,
     * deleted relations, HR managers or bosses).
     *
     * @param int $user_id
     *
     * @return int[]
     */
    public function getFriendIds($user_id)
    {
        $user_id = (int) $user_id;
        if (empty($user_id)) {
            return [];
        }
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(r.friend) AS friend_user_id')
            ->from(UserRelUser::class, 'r')
            ->where('IDENTITY(r.user) = :userId')
            ->andWhere('IDENTITY(r.friend) <> :userId')
            ->andWhere('r.relationType IN (:types)')
            ->setParameter('userId', $user_id)
            ->setParameter('types', [UserRelUser::USER_RELATION_TYPE_FRIEND, UserRelUser::USER_RELATION_TYPE_GOODFRIEND])
            ->getQuery()
            ->getArrayResult()
        ;
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['friend_user_id'];
        }

        return $ids;
    }

    /**
     * Keeps, among the posted user ids, those the user may invite to the group. Nobody but a platform
     * admin or the group admin/moderator may invite (empty result otherwise). With the platform setting
     * group.allow_invite_non_friends_to_social_groups off (default) only the inviter's friends are kept;
     * when on, any existing, not deleted user is. Ids are cast to int and de-duplicated, order is kept.
     *
     * @param array $user_ids
     * @param int   $group_id
     * @param int   $inviter_id 0 for the current user
     *
     * @return int[]
     */
    public function getInvitableUserIds($user_ids, $group_id, $inviter_id = 0)
    {
        if (empty($inviter_id)) {
            $inviter_id = api_get_user_id();
        }
        if (!is_array($user_ids) || !$this->canInviteToGroup($group_id, $inviter_id)) {
            return [];
        }
        $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids), static fn ($id) => $id > 0)));
        if (empty($user_ids)) {
            return [];
        }

        if ('true' === api_get_setting('group.allow_invite_non_friends_to_social_groups')) {
            $rows = Container::getEntityManager()->createQueryBuilder()
                ->select('u.id AS id')
                ->from(User::class, 'u')
                ->where('u.id IN (:ids)')
                ->andWhere('u.active <> :deleted')
                ->setParameter('ids', $user_ids)
                ->setParameter('deleted', USER_SOFT_DELETED)
                ->getQuery()
                ->getArrayResult()
            ;
            $allowed = [];
            foreach ($rows as $row) {
                $allowed[(int) $row['id']] = true;
            }
        } else {
            $allowed = array_flip($this->getFriendIds($inviter_id));
        }

        return array_values(array_filter($user_ids, static fn ($id) => isset($allowed[$id])));
    }

    /**
     * Whether a row exists in usergroup_rel_user for this user and group, whatever its role.
     * get_user_group_role() cannot tell: it returns 0 both for a reader and for "no relation".
     *
     * @param int $group_id
     * @param int $user_id
     *
     * @return bool
     */
    public function hasRelation($group_id, $user_id)
    {
        $user_id = (int) $user_id;
        $group_id = (int) $group_id;
        if (empty($user_id) || empty($group_id)) {
            return false;
        }
        return $this->usergroupRelUserExists($group_id, $user_id);
    }

    /**
     * Whether a usergroup_rel_user row exists for this group and user, whatever its role.
     */
    private function usergroupRelUserExists(int $groupId, int $userId): bool
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('uru.id')
            ->from(UsergroupRelUser::class, 'uru')
            ->where('IDENTITY(uru.usergroup) = :groupId')
            ->andWhere('IDENTITY(uru.user) = :userId')
            ->setParameter('groupId', $groupId)
            ->setParameter('userId', $userId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;

        return [] !== $rows;
    }

    /**
     * Whether the user may see the members list of the group: group admin, moderator or a reader
     * who really has a relation row (a stranger also gets role 0).
     *
     * @param int $group_id
     * @param int $user_id  0 for the current user
     *
     * @return bool
     */
    public function canViewGroupMembers($group_id, $user_id = 0)
    {
        if (empty($user_id)) {
            $user_id = api_get_user_id();
        }
        $user_role = $this->get_user_group_role($user_id, $group_id);
        if (in_array($user_role, [GROUP_USER_PERMISSION_ADMIN, GROUP_USER_PERMISSION_MODERATOR])) {
            return true;
        }

        return GROUP_USER_PERMISSION_READER === $user_role && $this->hasRelation($group_id, $user_id);
    }

    /**
     * @param int $group_id
     * @param int $user_id
     *
     * @return bool
     */
    public function is_group_member($group_id, $user_id = 0)
    {
        if (api_is_platform_admin()) {
            return true;
        }
        if (empty($user_id)) {
            $user_id = api_get_user_id();
        }
        $roles = [
            GROUP_USER_PERMISSION_ADMIN,
            GROUP_USER_PERMISSION_MODERATOR,
            GROUP_USER_PERMISSION_READER,
            GROUP_USER_PERMISSION_HRM,
        ];
        $user_role = $this->get_user_group_role($user_id, $group_id);
        if (!in_array($user_role, $roles)) {
            return false;
        }
        if (GROUP_USER_PERMISSION_READER == $user_role) {
            // get_user_group_role() also returns 0 when there is no relation at all:
            // a reader must have an actual row in the relation table.
            $user_id = (int) $user_id;
            $group_id = (int) $group_id;
            if (empty($user_id) || empty($group_id)) {
                return false;
            }

            return $this->usergroupRelUserExists($group_id, $user_id);
        }

        return true;
    }

    /**
     * Gets the relationship between a group and a User.
     *
     * @author Julio Montoya
     *
     * @param int $user_id
     * @param int $group_id
     *
     * @return int 0 if there is no relationship; otherwise the normalized role
     */
    public function get_user_group_role($user_id, $group_id)
    {
        $table_group_rel_user = $this->usergroup_rel_user_table;
        $return_value = 0;
        $user_id = (int) $user_id;
        $group_id = (int) $group_id;

        if (!empty($user_id) && !empty($group_id)) {
            // The first row found (ordered by id, as the table scan was) decides the role.
            $rows = Container::getEntityManager()->createQueryBuilder()
                ->select('uru.relationType AS relation_type')
                ->from(UsergroupRelUser::class, 'uru')
                ->where('IDENTITY(uru.usergroup) = :groupId')
                ->andWhere('IDENTITY(uru.user) = :userId')
                ->orderBy('uru.id', 'ASC')
                ->setParameter('groupId', $group_id)
                ->setParameter('userId', $user_id)
                ->setMaxResults(1)
                ->getQuery()
                ->getArrayResult()
            ;
            if ([] !== $rows) {
                $relationType = (int) $rows[0]['relation_type'];

                // Normalize legacy reader (2) to the canonical reader role
                if (2 === $relationType) {
                    $relationType = GROUP_USER_PERMISSION_READER;
                }

                $return_value = $relationType;
            }
        }

        return $return_value;
    }

    /**
     * @param int $userId
     * @param int $groupId
     *
     * @return string
     */
    public function getUserRoleToString($userId, $groupId)
    {
        $role = $this->get_user_group_role($userId, $groupId);
        $roleToString = '';

        switch ($role) {
            case GROUP_USER_PERMISSION_ADMIN:
                $roleToString = get_lang('Admin');
                break;
            case GROUP_USER_PERMISSION_READER:
                $roleToString = get_lang('Reader');
                break;
            case GROUP_USER_PERMISSION_PENDING_INVITATION:
                $roleToString = get_lang('Pending invitation');
                break;
            case GROUP_USER_PERMISSION_MODERATOR:
                $roleToString = get_lang('Moderator');
                break;
            case GROUP_USER_PERMISSION_HRM:
                $roleToString = get_lang('Human Resources Manager');
                break;
        }

        return $roleToString;
    }

    /**
     * Add a group of users into a group of URLs.
     *
     * @author Julio Montoya
     *
     * @param array $user_list
     * @param array $group_list
     * @param int   $relation_type
     *
     * @return array
     */
    public function add_users_to_groups($user_list, $group_list, $relation_type = GROUP_USER_PERMISSION_READER)
    {
        $table_url_rel_group = $this->usergroup_rel_user_table;
        $result_array = [];
        $relation_type = (int) $relation_type;

        if (is_array($user_list) && is_array($group_list)) {
            foreach ($group_list as $group_id) {
                foreach ($user_list as $user_id) {
                    $user_id = (int) $user_id;
                    $group_id = (int) $group_id;

                    // A reader has role 0 like "no relation": look for the row itself.
                    if (!$this->usergroupRelUserExists($group_id, $user_id)) {
                        $sql = "INSERT INTO $table_url_rel_group
		               			SET
		               			    user_id = $user_id ,
		               			    usergroup_id = $group_id ,
		               			    relation_type = $relation_type ";

                        // usergroup_rel_user is UNIQUE(usergroup_id, user_id): a concurrent request that
                        // inserted the same pair after the check above is a no-op, not an error.
                        try {
                            $result = Database::getManager()->getConnection()->executeStatement($sql);
                        } catch (UniqueConstraintViolationException) {
                            continue;
                        }
                        if ($result) {
                            $result_array[$group_id][$user_id] = 1;
                        } else {
                            $result_array[$group_id][$user_id] = 0;
                        }
                    }
                }
            }
        }

        return $result_array;
    }

    /**
     * Deletes an url and session relationship.
     *
     * @author Julio Montoya
     *
     * @param int $userId
     * @param int $groupId
     *
     * @return bool true if success
     * */
    public function delete_user_rel_group($userId, $groupId)
    {
        $userId = (int) $userId;
        $groupId = (int) $groupId;
        if (empty($userId) || empty($groupId)) {
            return false;
        }

        Container::getEntityManager()->createQueryBuilder()
            ->delete(UsergroupRelUser::class, 'uru')
            ->where('IDENTITY(uru.user) = :userId')
            ->andWhere('IDENTITY(uru.usergroup) = :groupId')
            ->setParameter('userId', $userId)
            ->setParameter('groupId', $groupId)
            ->getQuery()
            ->execute()
        ;

        return true;
    }

    /**
     * Add a user into a group.
     *
     * @author Julio Montoya
     *
     * @param int $user_id
     * @param int $group_id
     * @param int $relation_type
     *
     * @return bool true if success
     */
    public function add_user_to_group($user_id, $group_id, $relation_type = GROUP_USER_PERMISSION_READER)
    {
        $table_rel = $this->usergroup_rel_user_table;
        $user_id = (int) $user_id;
        $group_id = (int) $group_id;
        $relation_type = (int) $relation_type;

        if (empty($user_id) || empty($group_id)) {
            return false;
        }

        // Normalize relation type for classes vs social groups
        $groupInfo = $this->get($group_id); // returns ['group_type' => ...] among others
        if (!empty($groupInfo) && isset($groupInfo['group_type'])) {
            if ((int) $groupInfo['group_type'] === self::NORMAL_CLASS) {
                // For class memberships, we want relation_type = 0 as the canonical "reader"
                if ($relation_type === GROUP_USER_PERMISSION_READER) {
                    $relation_type = 0;
                }
            }
        }

        // Current role (raw value from usergroup_rel_user)
        $role = $this->get_user_group_role($user_id, $group_id);

        if (0 === $role) {
            // Role 0 is also "reader": an existing row must not be inserted a second time.
            if ($this->hasRelation($group_id, $user_id)) {
                return true;
            }
            // No relationship yet → insert normalized relation_type
            Container::getEntityManager()->getConnection()->insert($table_rel, [
                'user_id' => $user_id,
                'usergroup_id' => $group_id,
                'relation_type' => $relation_type,
            ]);
        } elseif (GROUP_USER_PERMISSION_PENDING_INVITATION === $role) {
            // If somebody already invited the user, upgrade to final role
            self::update_user_role(
                $user_id,
                $group_id,
                $relation_type ?: GROUP_USER_PERMISSION_READER
            );
        } elseif (
            // Backward-compatibility: old "reader = 2" for classes → normalize to 0
            GROUP_USER_PERMISSION_READER === $role
            && $relation_type === 0
        ) {
            self::update_user_role($user_id, $group_id, 0);
        }

        return true;
    }

    /**
     * Updates the group_rel_user table  with a given user and group ids.
     *
     * @author Julio Montoya
     *
     * @param int $user_id
     * @param int $group_id
     * @param int $relation_type
     */
    public function update_user_role($user_id, $group_id, $relation_type = GROUP_USER_PERMISSION_READER)
    {
        $table_group_rel_user = $this->usergroup_rel_user_table;
        $group_id = (int) $group_id;
        $user_id = (int) $user_id;
        $relation_type = (int) $relation_type;

        Container::getEntityManager()->createQueryBuilder()
            ->update(UsergroupRelUser::class, 'uru')
            ->set('uru.relationType', ':relationType')
            ->where('IDENTITY(uru.user) = :userId')
            ->andWhere('IDENTITY(uru.usergroup) = :groupId')
            ->setParameter('relationType', $relation_type)
            ->setParameter('userId', $user_id)
            ->setParameter('groupId', $group_id)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Gets the inner join from users and group table.
     *
     * @return array|int Database::store_result of the result
     *
     * @author Julio Montoya
     * */
    public function get_groups_by_user($user_id, $relationType = GROUP_USER_PERMISSION_READER, $with_image = false)
    {
        $user_id = (int) $user_id;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'g.picture AS picture',
                'g.title AS title',
                'g.description AS description',
                'g.id AS id',
                'gu.relationType AS relation_type'
            )
            ->from(Usergroup::class, 'g')
            ->innerJoin(UsergroupRelUser::class, 'gu', 'WITH', 'IDENTITY(gu.usergroup) = g.id')
            ->where('g.groupType = :groupType')
            ->andWhere('IDENTITY(gu.user) = :userId')
            ->orderBy('g.createdAt', 'DESC')
            ->setParameter('groupType', Usergroup::SOCIAL_CLASS)
            ->setParameter('userId', $user_id)
        ;
        if (0 != $relationType) {
            $qb
                ->andWhere('gu.relationType IN (:relationTypes)')
                ->setParameter('relationTypes', is_array($relationType) ? array_map('intval', $relationType) : [(int) $relationType])
            ;
        }
        if ($this->getUseMultipleUrl()) {
            $qb
                ->innerJoin(AccessUrlRelUserGroup::class, 'a', 'WITH', 'IDENTITY(a.userGroup) = g.id')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', (int) api_get_current_access_url_id())
            ;
        }

        $array = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if ($with_image) {
                $picture = $this->get_picture_group($row['id'], $row['picture'], 80);
                $img = '<img src="'.$picture['file'].'" />';
                $row['picture'] = $img;
            }
            $array[$row['id']] = $row;
        }

        return $array;
    }

    /**
     * Social groups with the number of members holding one of the given roles, best ordered first
     * (the order expression is one of the two fixed ones of the callers, never user input).
     *
     * @param int[] $roles
     */
    private function socialGroupsWithMemberCount(array $roles, string $orderExpression, int $limit): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'COUNT(IDENTITY(gu.user)) AS count',
                'g.picture AS picture',
                'g.title AS title',
                'g.description AS description',
                'g.id AS id'
            )
            ->from(Usergroup::class, 'g')
            ->innerJoin(UsergroupRelUser::class, 'gu', 'WITH', 'IDENTITY(gu.usergroup) = g.id')
            ->where('g.groupType = :groupType')
            ->andWhere('gu.relationType IN (:roles)')
            ->groupBy('g.id')
            ->orderBy($orderExpression, 'DESC')
            ->setMaxResults($limit)
            ->setParameter('groupType', Usergroup::SOCIAL_CLASS)
            ->setParameter('roles', $roles)
        ;
        if ($this->getUseMultipleUrl()) {
            $qb
                ->innerJoin(AccessUrlRelUserGroup::class, 'a', 'WITH', 'IDENTITY(a.userGroup) = g.id')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', (int) api_get_current_access_url_id())
            ;
        }

        return $qb->getQuery()->getArrayResult();
    }

    /** Gets the inner join of users and group table.
     * @param int  quantity of records
     * @param bool show groups with image or not
     *
     * @return array with group content
     *
     * @author Julio Montoya
     * */
    public function get_groups_by_popularity($num = 6, $with_image = true)
    {
        if (empty($num)) {
            $num = 6;
        } else {
            $num = (int) $num;
        }
        // only show admins and readers
        $rows = $this->socialGroupsWithMemberCount(
            [GROUP_USER_PERMISSION_ADMIN, GROUP_USER_PERMISSION_READER, GROUP_USER_PERMISSION_HRM],
            'COUNT(IDENTITY(gu.user))',
            $num
        );
        $array = [];
        foreach ($rows as $row) {
            if ($with_image) {
                $picture = $this->get_picture_group($row['id'], $row['picture'], 80);
                $img = '<img src="'.$picture['file'].'" />';
                $row['picture'] = $img;
            }
            if (empty($row['id'])) {
                continue;
            }
            $array[$row['id']] = $row;
        }

        return $array;
    }

    /** Gets the last groups created.
     * @param int  $num       quantity of records
     * @param bool $withImage show groups with image or not
     *
     * @return array with group content
     *
     * @author Julio Montoya
     * */
    public function get_groups_by_age($num = 6, $withImage = true)
    {
        if (empty($num)) {
            $num = 6;
        } else {
            $num = (int) $num;
        }

        $rows = $this->socialGroupsWithMemberCount(
            [
                GROUP_USER_PERMISSION_ADMIN,
                GROUP_USER_PERMISSION_READER,
                GROUP_USER_PERMISSION_MODERATOR,
                GROUP_USER_PERMISSION_HRM,
            ],
            'g.createdAt',
            $num
        );
        $array = [];
        foreach ($rows as $row) {
            if ($withImage) {
                $picture = $this->get_picture_group($row['id'], $row['picture'], 80);
                $img = '<img src="'.$picture['file'].'" />';
                $row['picture'] = $img;
            }
            if (empty($row['id'])) {
                continue;
            }
            $array[$row['id']] = $row;
        }

        return $array;
    }

    /**
     * Gets the group's members.
     *
     * @param int group id
     * @param bool show image or not of the group
     * @param array list of relation type use constants
     * @param int from value
     * @param int limit
     * @param array image configuration, i.e array('height'=>'20px', 'size'=> '20px')
     *
     * @return array list of users in a group
     */
    public function get_users_by_group(
        $group_id,
        $withImage = false,
        $relation_type = [],
        $from = null,
        $limit = null,
        $image_conf = ['size' => USER_IMAGE_SIZE_MEDIUM, 'height' => 80]
    ) {
        $group_id = (int) $group_id;

        if (empty($group_id)) {
            return [];
        }

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'u.pictureUri AS image',
                'u.id AS id',
                "CONCAT(u.firstname, ' ', u.lastname) AS fullname",
                'gu.relationType AS relation_type'
            )
            ->from(User::class, 'u')
            ->innerJoin(UsergroupRelUser::class, 'gu', 'WITH', 'IDENTITY(gu.user) = u.id')
            ->where('u.active <> :deleted')
            ->andWhere('IDENTITY(gu.usergroup) = :groupId')
            ->orderBy('gu.relationType', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->setParameter('deleted', USER_SOFT_DELETED)
            ->setParameter('groupId', $group_id)
        ;
        if (isset($from) && isset($limit)) {
            $qb->setFirstResult((int) $from)->setMaxResults((int) $limit);
        }
        if (0 != count($relation_type)) {
            $qb
                ->andWhere('gu.relationType IN (:relationTypes)')
                ->setParameter('relationTypes', array_map('intval', $relation_type))
            ;
        }
        $rows = $qb->getQuery()->getArrayResult();

        $array = [];
        foreach ($rows as $row) {
            if ($withImage) {
                $userInfo = api_get_user_info($row['id']);
                $userPicture = UserManager::getUserPicture($row['id']);
                $row['image'] = '<img src="'.$userPicture.'"  />';
                $row['user_info'] = $userInfo;
            }

            $row['user_id'] = $row['id'];
            $array[$row['id']] = $row;
        }

        return $array;
    }

    /**
     * Gets all the members of a group no matter the relationship for
     * more specifications use get_users_by_group.
     *
     * @param int group id
     *
     * @return array
     */
    public function get_all_users_by_group($group_id)
    {
        $group_id = (int) $group_id;

        if (empty($group_id)) {
            return [];
        }

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('u.id AS id', 'u.firstname AS firstname', 'u.lastname AS lastname', 'gu.relationType AS relation_type')
            ->from(User::class, 'u')
            ->innerJoin(UsergroupRelUser::class, 'gu', 'WITH', 'IDENTITY(gu.user) = u.id')
            ->where('u.active <> :deleted')
            ->andWhere('IDENTITY(gu.usergroup) = :groupId')
            ->orderBy('gu.relationType', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->setParameter('deleted', USER_SOFT_DELETED)
            ->setParameter('groupId', $group_id)
            ->getQuery()
            ->getArrayResult()
        ;
        $array = [];
        foreach ($rows as $row) {
            $array[$row['id']] = $row;
        }

        return $array;
    }

    /**
     * Shows the left column of the group page.
     *
     * @param int    $group_id
     * @param int    $user_id
     * @param string $show
     *
     * @return string
     */
    public function show_group_column_information($group_id, $user_id, $show = '')
    {
        $html = '';
        $group_info = $this->get($group_id);

        //my relation with the group is set here
        $my_group_role = $this->get_user_group_role($user_id, $group_id);

        // Loading group permission
        $links = '';
        switch ($my_group_role) {
            case GROUP_USER_PERMISSION_READER:
                // I'm just a reader
                $relation_group_title = get_lang('I am a reader');
                $links .= '<li class="'.('invite_friends' == $show ? 'active' : '').'"><a href="group_invitation.php?id='.$group_id.'">'.
                    Display::getMdiIcon(ObjectIcon::INVITATION, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Invite friends')).get_lang('Invite friends').'</a></li>';
                if (self::canLeave($group_info)) {
                    $links .= '<li><a href="group_view.php?id='.$group_id.'&action=leave&u='.api_get_user_id().'">'.
                        Display::getMdiIcon(ActionIcon::EXIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Leave group')).get_lang('Leave group').'</a></li>';
                }
                break;
            case GROUP_USER_PERMISSION_ADMIN:
                $relation_group_title = get_lang('I am an admin');
                $links .= '<li class="'.('group_edit' == $show ? 'active' : '').'"><a href="group_edit.php?id='.$group_id.'">'.
                    Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, ICON_SIZE_MEDIUM, get_lang('Edit this group')).get_lang('Edit this group').'</a></li>';
                $links .= '<li class="'.('member_list' == $show ? 'active' : '').'"><a href="group_waiting_list.php?id='.$group_id.'">'.
                    Display::getMdiIcon(ObjectIcon::WAITING_LIST, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Waiting list')).get_lang('Waiting list').'</a></li>';
                $links .= '<li class="'.('invite_friends' == $show ? 'active' : '').'"><a href="group_invitation.php?id='.$group_id.'">'.
                    Display::getMdiIcon(ObjectIcon::INVITATION, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Invite friends')).get_lang('Invite friends').'</a></li>';
                if (self::canLeave($group_info)) {
                    $links .= '<li><a href="group_view.php?id='.$group_id.'&action=leave&u='.api_get_user_id().'">'.
                        Display::getMdiIcon(ActionIcon::EXIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Leave group')).get_lang('Leave group').'</a></li>';
                }
                break;
            case GROUP_USER_PERMISSION_PENDING_INVITATION:
//				$links .=  '<li><a href="groups.php?id='.$group_id.'&action=join&u='.api_get_user_id().'">'.Display::return_icon('addd.gif', get_lang('You have been invited to join now'), array('hspace'=>'6')).'<span class="social-menu-text4" >'.get_lang('You have been invited to join now').'</span></a></li>';
                break;
            case GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER:
                $relation_group_title = get_lang('Waiting for admin response');
                break;
            case GROUP_USER_PERMISSION_MODERATOR:
                $relation_group_title = get_lang('I am a moderator');
                //$links .=  '<li><a href="'.api_get_path(WEB_CODE_PATH).'social/message_for_group_form.inc.php?view_panel=1&height=400&width=610&&user_friend='.api_get_user_id().'&group_id='.$group_id.'&action=add_message_group" class="thickbox" title="'.get_lang('Compose message').'">'.Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Create thread')).'<span class="social-menu-text4" >'.get_lang('Create thread').'</span></a></li>';
                //$links .=  '<li><a href="groups.php?id='.$group_id.'">'.				Display::getMdiIcon(ToolIcon::MESSAGE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Messages list')).'<span class="'.($show=='messages_list'?'social-menu-text-active':'social-menu-text4').'" >'.get_lang('Messages list').'</span></a></li>';
                //$links .=  '<li><a href="group_members.php?id='.$group_id.'">'.		Display::getMdiIcon(ObjectIcon::GROUP, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Members list')).'<span class="'.($show=='member_list'?'social-menu-text-active':'social-menu-text4').'" >'.get_lang('Members list').'</span></a></li>';
                if (GROUP_PERMISSION_CLOSED == $group_info['visibility']) {
                    $links .= '<li><a href="group_waiting_list.php?id='.$group_id.'">'.
                        Display::getMdiIcon(ObjectIcon::WAITING_LIST, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Waiting list')).get_lang('Waiting list').'</a></li>';
                }
                $links .= '<li><a href="group_invitation.php?id='.$group_id.'">'.
                    Display::getMdiIcon(ObjectIcon::INVITATION, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Invite friends')).get_lang('Invite friends').'</a></li>';
                if (self::canLeave($group_info)) {
                    $links .= '<li><a href="group_view.php?id='.$group_id.'&action=leave&u='.api_get_user_id().'">'.
                        Display::getMdiIcon(ActionIcon::EXIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Leave group')).get_lang('Leave group').'</a></li>';
                }
                break;
            case GROUP_USER_PERMISSION_HRM:
                $relation_group_title = get_lang('I am a human resources manager');
                $links .= '<li><a href="'.api_get_path(WEB_CODE_PATH).'social/message_for_group_form.inc.php?view_panel=1&height=400&width=610&&user_friend='.api_get_user_id().'&group_id='.$group_id.'&action=add_message_group" class="ajax" title="'.get_lang('Compose message').'" data-size="lg" data-title="'.get_lang('Compose message').'">'.
                    Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Create thread')).get_lang('Create thread').'</a></li>';
                $links .= '<li><a href="group_view.php?id='.$group_id.'">'.
                    Display::getMdiIcon(ToolIcon::MESSAGE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Messages list')).get_lang('Messages list').'</a></li>';
                $links .= '<li><a href="group_invitation.php?id='.$group_id.'">'.
                    Display::getMdiIcon(ObjectIcon::INVITATION, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Invite friends')).get_lang('Invite friends').'</a></li>';
                $links .= '<li><a href="group_members.php?id='.$group_id.'">'.
                    Display::getMdiIcon(ObjectIcon::GROUP, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Members list')).get_lang('Members list').'</a></li>';
                $links .= '<li><a href="group_view.php?id='.$group_id.'&action=leave&u='.api_get_user_id().'">'.
                    Display::getMdiIcon(ActionIcon::EXIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Leave group')).get_lang('Leave group').'</a></li>';
                break;
            default:
                //$links .=  '<li><a href="groups.php?id='.$group_id.'&action=join&u='.api_get_user_id().'">'.Display::return_icon('addd.gif', get_lang('Join group'), array('hspace'=>'6')).'<span class="social-menu-text4" >'.get_lang('Join group').'</a></span></li>';
                break;
        }
        if (!empty($links)) {
            $list = '<ul class="nav nav-pills">';
            $list .= $links;
            $list .= '</ul>';
            $html .= Display::panelCollapse(
                get_lang('Social groups'),
                $list,
                'sm-groups',
                [],
                'groups-acordeon',
                'groups-collapse'
            );
        }

        return $html;
    }

    /**
     * @param int $group_id
     * @param int $topic_id
     */
    public function delete_topic($group_id, $topic_id)
    {
        $topic_id = (int) $topic_id;
        $group_id = (int) $group_id;

        Container::getEntityManager()->createQueryBuilder()
            ->update(Message::class, 'm')
            ->set('m.msgType', 3)
            ->where('IDENTITY(m.group) = :groupId')
            ->andWhere('m.id = :topicId OR IDENTITY(m.parent) = :topicId')
            ->setParameter('groupId', $group_id)
            ->setParameter('topicId', $topic_id)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * @param string $tag
     * @param int    $from
     * @param int    $number_of_items
     *
     * @return array
     */
    public function get_all_group_tags($tag, $from = 0, $number_of_items = 10, $getCount = false)
    {
        $from = (int) $from;
        $number_of_items = (int) $number_of_items;
        $return = [];

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('g.id AS id', 'g.title AS title', 'g.description AS description', 'g.url AS url', 'g.picture AS picture')
            ->from(Usergroup::class, 'g')
            ->where('g.title LIKE :keyword OR g.description LIKE :keyword OR g.url LIKE :keyword')
            ->setParameter('keyword', '%'.$tag.'%')
            ->setFirstResult($from)
            ->setMaxResults($number_of_items)
        ;
        if ($this->getUseMultipleUrl()) {
            $qb
                ->innerJoin(AccessUrlRelUserGroup::class, 'a', 'WITH', 'IDENTITY(a.userGroup) = g.id')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', (int) api_get_current_access_url_id())
            ;
        }

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if (!in_array($row['id'], $return)) {
                $return[$row['id']] = $row;
            }
        }

        return $return;
    }

    /**
     * @param int $group_id
     *
     * @return array
     */
    public static function get_parent_groups($group_id)
    {
        $group_id = (int) $group_id;

        $max_level = 10;
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->from(UserGroupRelUserGroup::class, 'rg0')
            ->where('rg0.subgroupId = :groupId')
            ->setParameter('groupId', $group_id)
            ->setMaxResults(1)
        ;
        for ($i = 1; $i <= $max_level; $i++) {
            $rg_number = $i - 1;
            $qb->addSelect("rg$rg_number.groupId AS id_$rg_number");
            $qb->leftJoin(UserGroupRelUserGroup::class, "rg$i", 'WITH', "rg$rg_number.groupId = rg$i.subgroupId");
        }
        $temp_arr = $qb->getQuery()->getArrayResult()[0] ?? null;
        $toReturn = [];
        if (is_array($temp_arr)) {
            foreach ($temp_arr as $elt) {
                if (isset($elt)) {
                    $toReturn[] = $elt;
                }
            }
        }

        return $toReturn;
    }

    /**
     * Get the group member list by a user and his group role.
     *
     * @param int  $userId                The user ID
     * @param int  $relationType          Optional. The relation type. GROUP_USER_PERMISSION_ADMIN by default
     * @param bool $includeSubgroupsUsers Optional. Whether include the users from subgroups
     *
     * @return array
     */
    public function getGroupUsersByUser(
        $userId,
        $relationType = GROUP_USER_PERMISSION_ADMIN,
        $includeSubgroupsUsers = true
    ) {
        $userId = (int) $userId;
        $groups = $this->get_groups_by_user($userId, $relationType);
        $groupsId = array_keys($groups);
        $subgroupsId = [];
        $userIdList = [];

        if ($includeSubgroupsUsers) {
            foreach ($groupsId as $groupId) {
                $subgroupsId = array_merge($subgroupsId, self::getGroupsByDepthLevel($groupId));
            }

            $groupsId = array_merge($groupsId, $subgroupsId);
        }

        $groupsId = array_unique($groupsId);

        if (empty($groupsId)) {
            return [];
        }

        foreach ($groupsId as $groupId) {
            $groupUsers = $this->get_users_by_group($groupId);

            if (empty($groupUsers)) {
                continue;
            }

            foreach ($groupUsers as $member) {
                if ($member['user_id'] == $userId) {
                    continue;
                }

                $userIdList[] = (int) $member['user_id'];
            }
        }

        return array_unique($userIdList);
    }

    /**
     * Get the subgroups ID from a group.
     * The default $levels value is 10 considering it as a extensive level of depth.
     *
     * @param int $groupId The parent group ID
     * @param int $levels  The depth levels
     *
     * @return array The list of ID
     */
    public static function getGroupsByDepthLevel($groupId, $levels = 10)
    {
        $groups = [];
        $groupId = (int) $groupId;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->from(Usergroup::class, 'g1')
            ->innerJoin(
                UserGroupRelUserGroup::class,
                'gg0',
                'WITH',
                'g1.id = gg0.subgroupId AND gg0.groupId = :groupId'
            )
            ->setParameter('groupId', $groupId)
        ;

        for ($i = 1; $i <= $levels; $i++) {
            $qb->addSelect("g$i.id AS id_$i");

            if ($i > 1) {
                $joinNumber = $i - 1;
                $qb->leftJoin(UserGroupRelUserGroup::class, "gg$joinNumber", 'WITH', "g$joinNumber.id = gg$joinNumber.groupId");
                $qb->leftJoin(Usergroup::class, "g$i", 'WITH', "gg$joinNumber.subgroupId = g$i.id");
            }
        }

        foreach ($qb->getQuery()->getArrayResult() as $item) {
            foreach ($item as $myGroupId) {
                if (!empty($myGroupId)) {
                    $groups[] = $myGroupId;
                }
            }
        }

        return array_map('intval', $groups);
    }

    /**
     * Set a parent group.
     *
     * @param int $group_id
     * @param int $parent_group_id if 0, we delete the parent_group association
     * @param int $relation_type
     *
     * @return bool
     */
    public function setParentGroup($group_id, $parent_group_id, $relation_type = 1)
    {
        $group_id = (int) $group_id;
        $parent_group_id = (int) $parent_group_id;
        $em = Container::getEntityManager();
        if (0 == $parent_group_id) {
            $em->createQueryBuilder()
                ->delete(UserGroupRelUserGroup::class, 'r')
                ->where('r.subgroupId = :groupId')
                ->setParameter('groupId', $group_id)
                ->getQuery()
                ->execute()
            ;

            return true;
        }

        $existing = $em->createQueryBuilder()
            ->select('r.groupId AS group_id')
            ->from(UserGroupRelUserGroup::class, 'r')
            ->where('r.subgroupId = :groupId')
            ->setParameter('groupId', $group_id)
            ->getQuery()
            ->getArrayResult()
        ;
        if ([] === $existing) {
            $em->getConnection()->insert(Database::get_main_table(TABLE_USERGROUP_REL_USERGROUP), [
                'group_id' => $parent_group_id,
                'subgroup_id' => $group_id,
                'relation_type' => (int) $relation_type,
            ]);

            return true;
        }

        $em->createQueryBuilder()
            ->update(UserGroupRelUserGroup::class, 'r')
            ->set('r.groupId', ':parentGroupId')
            ->set('r.relationType', ':relationType')
            ->where('r.subgroupId = :groupId')
            ->setParameter('parentGroupId', $parent_group_id)
            ->setParameter('relationType', (int) $relation_type)
            ->setParameter('groupId', $group_id)
            ->getQuery()
            ->execute()
        ;

        return true;
    }

    /**
     * Filter the groups/classes info to get a name list only.
     *
     * @param int $userId       The user ID
     * @param int $filterByType Optional. The type of group
     *
     * @return array
     */
    public function getNameListByUser($userId, $filterByType = null)
    {
        $userClasses = $this->getUserGroupListByUser($userId, $filterByType);

        return array_column($userClasses, 'title');
    }

    /**
     * Get the HTML necessary for display the groups/classes name list.
     *
     * @param int $userId       The user ID
     * @param int $filterByType Optional. The type of group
     *
     * @return string
     */
    public function getLabelsFromNameList($userId, $filterByType = null)
    {
        $groupsNameListParsed = $this->getNameListByUser($userId, $filterByType);

        if (empty($groupsNameListParsed)) {
            return '';
        }

        $nameList = '<ul class="list-unstyled">';
        foreach ($groupsNameListParsed as $name) {
            $nameList .= '<li>'.Display::span($name, ['class' => 'label label-info']).'</li>';
        }

        $nameList .= '</ul>';

        return $nameList;
    }

    /**
     * @param array $groupInfo
     *
     * @return bool
     */
    public static function canLeave($groupInfo)
    {
        return 1 == $groupInfo['allow_members_leave_group'] ? true : false;
    }

    /**
     * Check permissions and blocks the page.
     *
     * @param array $userGroupInfo
     * @param bool  $checkAuthor
     * @param bool  $checkCourseIsAllow
     */
    public function protectScript($userGroupInfo = [], $checkAuthor = true, $checkCourseIsAllow = false)
    {
        api_block_anonymous_users();

        if (api_is_platform_admin()) {
            return true;
        }

        if ($checkCourseIsAllow) {
            if (api_is_allowed_to_edit()) {
                return true;
            }
        }

        if ($this->allowTeachers() && api_is_teacher()) {
            if ($checkAuthor && !empty($userGroupInfo)) {
                if (isset($userGroupInfo['author_id']) && $userGroupInfo['author_id'] != api_get_user_id()) {
                    api_not_allowed(true);
                }
            }

            return true;
        } else {
            api_protect_admin_script(true);
            api_protect_limit_for_session_admin();
        }
    }

    public function getGroupsByLp($lpId, $courseId, $sessionId)
    {
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('usergroup_id')
            ->from(Database::get_course_table(TABLE_LP_REL_USERGROUP))
            ->where('c_id = :courseId')
            ->andWhere('lp_id = :lpId')
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('lpId', (int) $lpId)
        ;
        SessionConditionHelper::applyToDbal($qb, (int) $sessionId);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    public function getGroupsByLpCategory($categoryId, $courseId, $sessionId)
    {
        $categoryId = (int) $categoryId;
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $sessionCondition = api_get_session_condition($sessionId, true);

        $table = Database::get_course_table(TABLE_LP_CATEGORY_REL_USERGROUP);
        $sql = "SELECT usergroup_id FROM $table
                WHERE
                    c_id = $courseId AND
                    lp_category_id = $categoryId
                    $sessionCondition
                ";
        // TODO(db-neutral): broken today, left raw: the table c_lp_category_rel_usergroup does not exist (SQL error "table doesn't exist"); callers: lp_subscribe_users_to_category.php
        $result = Database::query($sql);

        return Database::store_result($result, 'ASSOC');
    }

    public function getUsersInAndOutOfCourse(int $usergroupId, int $courseId): array
    {
        $usersInUsergroup = $this->get_users_by_usergroup($usergroupId);

        $data = [
            'error' => null,
            'warning' => null,
            'usersSubscribedToCourse' => [],
            'usersNotSubscribedToCourse' => [],
        ];

        if (count($usersInUsergroup) > 0) {
            $courseCode = \CourseManager::get_course_code_from_course_id($courseId);
            $usersInCourse = \CourseManager::get_user_list_from_course_code($courseCode);
            $em = Container::getEntityManager();

            $usersSubscribedToCourse = [];
            $usersNotSubscribedToCourse = [];
            foreach ($usersInUsergroup as $userId) {
                $user = $em->getRepository(User::class)->find($userId);
                if (array_key_exists($userId, $usersInCourse)) {
                    $usersSubscribedToCourse[] = $user;
                } else {
                    $usersNotSubscribedToCourse[] = $user;
                }
            }

            $data['usersSubscribedToCourse'] = StandardizationService::sortByNameByCountryAndStandardizeName($usersSubscribedToCourse, true);
            $data['usersNotSubscribedToCourse'] = StandardizationService::sortByNameByCountryAndStandardizeName($usersNotSubscribedToCourse, true);;
        } else {
            $data['warning'] = get_lang('No user is subscribed to this class');
        }

        return $data;
    }

    public function getUsersAndCoursesSubscribedToAUserGroup(int $usergroupId): array
    {
        $data = [
            'error' => null,
            'warning' => null,
            'usersSubscribedToUsergroup' => [],
            'coursesSubscribedToUsergroup' => [],
        ];

        $em = Container::getEntityManager();

        $usersSubscribedToUsergroupIds = $this->get_users_by_usergroup($usergroupId);
        if (!empty($usersSubscribedToUsergroupIds)) {
            $usersSubscribedToUsergroup = [];
            foreach ($usersSubscribedToUsergroupIds as $userId) {
                $user = $em->getRepository(User::class)->find($userId);
                if (null !== $user) {
                    $usersSubscribedToUsergroup[] = $user;
                }
            }
            $data['usersSubscribedToUsergroup'] = StandardizationService::sortByNameByCountryAndStandardizeName($usersSubscribedToUsergroup, true);
        }

        $coursesSubscribedToUsergroupIds = $this->get_courses_by_usergroup($usergroupId);
        if (!empty($coursesSubscribedToUsergroupIds)) {
            $coursesSubscribedToUsergroup = [];
            foreach ($coursesSubscribedToUsergroupIds as $courseId) {
                $code = \CourseManager::get_course_code_from_course_id($courseId);
                $coursesSubscribedToUsergroup[] = [
                    'code' => $code,
                    'name' => \CourseManager::getCourseNameFromCode($code),
                ];
            }
            $data['coursesSubscribedToUsergroup'] = StandardizationService::sort($coursesSubscribedToUsergroup);
        }

        if (0 === count($usersSubscribedToUsergroupIds) + count($coursesSubscribedToUsergroupIds)) {
            $data['warning'] = get_lang('No user and no course are subscribed to this class');
        } elseif (0 === count($usersSubscribedToUsergroupIds)) {
            $data['warning'] = get_lang('No user are subscribed to this class');
        } elseif (0 === count($coursesSubscribedToUsergroupIds)) {
            $data['warning'] = get_lang('No course are subscribed to this class');
        }

        return $data;
    }


    public static function getRoleName($relation)
    {
        switch ((int) $relation) {
            case GROUP_USER_PERMISSION_ADMIN:
                return get_lang('Admin');
            case GROUP_USER_PERMISSION_READER:
                return get_lang('Reader');
            case GROUP_USER_PERMISSION_PENDING_INVITATION:
                return get_lang('Pending invitation');
            case GROUP_USER_PERMISSION_MODERATOR:
                return get_lang('Moderator');
            case GROUP_USER_PERMISSION_HRM:
                return get_lang('Human Resources Manager');
            default:
                return get_lang('Custom or undefined role');
        }
    }
}
