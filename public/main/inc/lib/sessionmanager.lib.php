<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Enums\ObjectIcon;
use Chamilo\CoreBundle\Enums\StateIcon;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\CourseUserSubscriptionCheckEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\SessionDeletedEvent;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilterApplier;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CoreBundle\Helpers\GridFilterApplier;
use Chamilo\CoreBundle\Helpers\GridOrder;
use Chamilo\CoreBundle\Helpers\GridReportOptionsApplier;
use Chamilo\CoreBundle\Repository\ResourceLinkRepository;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSessionDuplicator;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\QueryBuilder as OrmQueryBuilder;
use ExtraField as ExtraFieldModel;
use Monolog\Logger;

/**
 * This is the session library for Chamilo
 * (as in courses>session, not as in PHP session)
 * All main sessions functions should be placed here.
 * This class provides methods for sessions management.
 * Include/require it in your code to use its features.
 */
class SessionManager
{
    public const STATUS_PLANNED = 1;
    public const STATUS_PROGRESS = 2;
    public const STATUS_FINISHED = 3;
    public const STATUS_CANCELLED = 4;
    // See BT#4871
    public const SESSION_CHANGE_USER_REASON_SCHEDULE = 1;
    public const SESSION_CHANGE_USER_REASON_CLASSROOM = 2;
    public const SESSION_CHANGE_USER_REASON_LOCATION = 3;
    public const SESSION_CHANGE_USER_REASON_ENROLLMENT_ANNULATION = 4;
    public const DEFAULT_VISIBILITY = 4;  //SESSION_AVAILABLE

    public function __construct()
    {
    }

    /**
     * Fetches a session from the database.
     *
     * @param int $id Session Id
     *
     * @return array Session details
     */
    public static function fetch($id)
    {
        if (empty($id)) {
            return [];
        }

        $session = api_get_session_entity($id);

        if (!$session) {
            return [];
        }

        $result = [
            'id' => $session->getId(),
            'session_category_id' => $session->getCategory() ? $session->getCategory()->getId() : null,
            'name' => $session->getTitle(), // only provided for backwards compatibility - should be removed in the long run
            'title' => $session->getTitle(),
            'description' => $session->getDescription(),
            'show_description' => $session->getShowDescription(),
            'duration' => $session->getDuration(),
            'nbr_courses' => $session->getNbrCourses(),
            'nbr_users' => $session->getNbrUsers(),
            'nbr_classes' => $session->getNbrClasses(),
            'visibility' => $session->getVisibility(),
            'promotion_id' => $session->getPromotion() ? $session->getPromotion()->getId() : 0,
            'display_start_date' => $session->getDisplayStartDate()?->format('Y-m-d H:i:s'),
            'display_end_date' => $session->getDisplayEndDate()?->format('Y-m-d H:i:s'),
            'access_start_date' => $session->getAccessStartDate()?->format('Y-m-d H:i:s'),
            'access_end_date' => $session->getAccessEndDate()?->format('Y-m-d H:i:s'),
            'coach_access_start_date' => $session->getCoachAccessStartDate()?->format('Y-m-d H:i:s'),
            'coach_access_end_date' => $session->getCoachAccessEndDate()?->format('Y-m-d H:i:s'),
            'send_subscription_notification' => $session->getSendSubscriptionNotification(),
            'status' => $session->getStatus(),
            'status_label' => self::getStatusLabel($session->getStatus()),
        ];

        // Converted to local values
        $variables = [
            'display_start_date',
            'display_end_date',
            'access_start_date',
            'access_end_date',
            'coach_access_start_date',
            'coach_access_end_date',
        ];

        foreach ($variables as $value) {
            $result[$value.'_to_local_time'] = null;
            if (!empty($result[$value])) {
                $result[$value.'_to_local_time'] = api_get_local_time($result[$value]);
            }
        }

        return $result;
    }

    /**
     * Gets the sessions whose certificates the current user can list in the certificate reports:
     * an HR manager only gets the sessions assigned to them, and everybody only the sessions of
     * the current access URL.
     *
     * @return array<int, string> Session titles, indexed by session id
     */
    public static function getSessionsForCertificateReport(): array
    {
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('s.id', 's.title')
            ->distinct()
            ->from('session', 's')
            ->orderBy('s.title');

        if (api_is_hrm()) {
            $qb
                ->innerJoin('s', 'session_rel_user', 'session_rel_user', 's.id = session_rel_user.session_id')
                ->andWhere('session_rel_user.user_id = :userId')
                ->setParameter('userId', (int) api_get_user_id());
        }

        if (api_is_multiple_url_enabled()) {
            $accessUrlId = api_get_current_access_url_id();
            if (-1 != $accessUrlId) {
                $qb
                    ->innerJoin('s', 'access_url_rel_session', 'session_rel_url', 's.id = session_rel_url.session_id')
                    ->andWhere('session_rel_url.access_url_id = :accessUrlId')
                    ->setParameter('accessUrlId', (int) $accessUrlId);
            }
        }

        $sessions = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $sessions[(int) $row['id']] = $row['title'];
        }

        return $sessions;
    }

    /**
     * Create a session.
     *
     * @author Carlos Vargas <carlos.vargas@beeznest.com>, from existing code
     *
     * @param string $name
     * @param string $startDate                    (YYYY-MM-DD hh:mm:ss)
     * @param string $endDate                      (YYYY-MM-DD hh:mm:ss)
     * @param string $displayStartDate             (YYYY-MM-DD hh:mm:ss)
     * @param string $displayEndDate               (YYYY-MM-DD hh:mm:ss)
     * @param string $coachStartDate               (YYYY-MM-DD hh:mm:ss)
     * @param string $coachEndDate                 (YYYY-MM-DD hh:mm:ss)
     * @param array  $coachesId                      If int, this is the session coach id,
     *                                             if string, the coach ID will be looked for from the user table
     * @param int    $sessionCategoryId            ID of the session category in which this session is registered
     * @param int    $visibility                   Visibility after end date (0 = read-only, 1 = invisible, 2 = accessible)
     * @param bool   $fixSessionNameIfExists
     * @param string $duration
     * @param string $description                  Optional. The session description
     * @param int    $showDescription              Optional. Whether show the session description
     * @param array  $extraFields
     * @param int    $sessionAdminId               Optional. If this sessions was created by a session admin, assign it to him
     * @param bool   $sendSubscriptionNotification Optional.
     *                                             Whether send a mail notification to users being subscribed
     * @param int    $accessUrlId                  Optional.
     * @param int    $status
     *
     * @return mixed Session ID on success, error message otherwise
     *
     * @todo use an array to replace all this parameters or use the model.lib.php ...
     */
    public static function create_session(
        $name,
        $startDate,
        $endDate,
        $displayStartDate,
        $displayEndDate,
        $coachStartDate,
        $coachEndDate,
        array $coachesId,
        $sessionCategoryId,
        $visibility = 1,
        $fixSessionNameIfExists = false,
        $duration = null,
        $description = null,
        $showDescription = 0,
        $extraFields = [],
        $sessionAdminId = 0,
        $sendSubscriptionNotification = false,
        $accessUrlId = 0,
        $status = 0,
        $notifyBoss = false,
        $parentId = null,
        $daysBeforeFinishingForReinscription = null,
        $lastRepetition = false,
        $daysBeforeFinishingToCreateNewRepetition = null,
        $validityInDays = null
    ) {
        global $_configuration;

        // Check portal limits
        $accessUrlId = api_is_multiple_url_enabled()
            ? (empty($accessUrlId) ? api_get_current_access_url_id() : (int) $accessUrlId)
            : 1;

        $hostingLimitSessions = get_hosting_limit($accessUrlId, 'sessions');

        if ($hostingLimitSessions !== null && $hostingLimitSessions > 0) {
            $num = self::count_sessions();
            if ($num >= $hostingLimitSessions) {
                api_warn_hosting_contact('hosting_limit_sessions');

                return get_lang('The number of sessions limit for this portal has been reached');
            }
        }

        $name = trim($name);
        $sessionCategoryId = (int) $sessionCategoryId;
        $visibility = (int) $visibility;
        $tbl_session = Database::get_main_table(TABLE_MAIN_SESSION);

        if (empty($name)) {
            return get_lang('A title is required');
        } elseif (!empty($startDate) && !api_is_valid_date($startDate, 'Y-m-d H:i') &&
            !api_is_valid_date($startDate, 'Y-m-d H:i:s')
        ) {
            return get_lang('Invalid start date was given.');
        } elseif (!empty($endDate) && !api_is_valid_date($endDate, 'Y-m-d H:i') &&
            !api_is_valid_date($endDate, 'Y-m-d H:i:s')
        ) {
            return get_lang('Invalid end date was given.');
        } elseif (!empty($startDate) && !empty($endDate) && $startDate >= $endDate) {
            return get_lang('The first date should be before the end date');
        } else {
            $ready_to_create = false;
            if ($fixSessionNameIfExists) {
                $name = self::generateNextSessionName($name);
                if ($name) {
                    $ready_to_create = true;
                } else {
                    return get_lang('Session title already exists');
                }
            } else {
                $sessionRepo = Database::getManager()->getRepository(Session::class);
                $existingSession = $sessionRepo->findOneBy(['title' => $name]);
                if ($existingSession !== null) {
                    return get_lang('Session title already exists');
                }
                $ready_to_create = true;
            }

            if ($ready_to_create) {
                $session = new Session();
                $session
                    ->setTitle($name)
                    ->setVisibility($visibility)
                    ->setShowDescription(1 === $showDescription)
                    ->setSendSubscriptionNotification((bool) $sendSubscriptionNotification)
                    ->setNotifyBoss((bool) $notifyBoss)
                    ->setParentId($parentId)
                    ->setDaysToReinscription((int) $daysBeforeFinishingForReinscription)
                    ->setLastRepetition($lastRepetition)
                    ->setDaysToNewRepetition((int) $daysBeforeFinishingToCreateNewRepetition)
                    ->setValidityInDays((int) $validityInDays)
                    ->setStatus($status)
                ;

                // Session::setDescription() only takes a string: leave the description unset when none is given.
                if (null !== $description) {
                    $session->setDescription((string) $description);
                }

                if ($sessionCategoryId > 0) {
                    $category = Database::getManager()->getRepository(SessionCategory::class)->find($sessionCategoryId);
                    if (null !== $category) {
                        $session->setCategory($category);
                    }
                }

                if (!empty($duration)) {
                    $session
                        ->setDuration((int) $duration)
                        ->setAccessStartDate(null)
                        ->setAccessEndDate(null)
                        ->setDisplayStartDate(null)
                        ->setDisplayEndDate(null)
                        ->setCoachAccessStartDate(null)
                        ->setCoachAccessEndDate(null)
                    ;
                } else {
                    [$coachStartDate, $coachEndDate] = self::applyDefaultCoachAccessDates(
                        $startDate,
                        $endDate,
                        $coachStartDate,
                        $coachEndDate
                    );

                    $startDate = $startDate ? api_get_utc_datetime($startDate, true, true) : null;
                    $endDate = $endDate ? api_get_utc_datetime($endDate, true, true) : null;
                    $displayStartDate = $displayStartDate ? api_get_utc_datetime($displayStartDate, true, true) : null;
                    $displayEndDate = $displayEndDate ? api_get_utc_datetime($displayEndDate, true, true) : null;
                    $coachStartDate = $coachStartDate ? api_get_utc_datetime($coachStartDate, true, true) : null;
                    $coachEndDate = $coachEndDate ? api_get_utc_datetime($coachEndDate, true, true) : null;

                    $session->setAccessStartDate($startDate);
                    $session->setAccessEndDate($endDate);
                    $session->setDisplayStartDate($displayStartDate);
                    $session->setDisplayEndDate($displayEndDate);
                    $session->setCoachAccessStartDate($coachStartDate);
                    $session->setCoachAccessEndDate($coachEndDate);
                }

                foreach ($coachesId as $coachId) {
                    $session->addGeneralCoach(api_get_user_entity($coachId));
                }

                $sessionAdminId = !empty($sessionAdminId) ? $sessionAdminId : api_get_user_id();

                $session->addSessionAdmin(api_get_user_entity($sessionAdminId));

                $em = Database::getManager();
                $em->persist($session);
                $em->flush();
                $session_id = $session->getId();

                if (!empty($session_id)) {
                    $extraFields['item_id'] = $session_id;
                    $sessionFieldValue = new ExtraFieldValue('session');
                    $sessionFieldValue->saveFieldValues($extraFields);

                    // add event to system log
                    $user_id = api_get_user_id();
                    Event::addEvent(
                        LOG_SESSION_CREATE,
                        LOG_SESSION_ID,
                        $session_id,
                        api_get_utc_datetime(),
                        $user_id
                    );
                }

                return $session_id;
            }
        }
    }

    /**
     * @param string $name
     *
     * @return bool
     */
    public static function sessionNameExists($name)
    {
        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(Session::class, 's')
            ->where('s.title = :title')
            ->setParameter('title', (string) $name)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Largest id list bound in one IN condition of getAllUsersFromCoursesFromAllSessionFromStatus() (the database
     * allows about 65000 placeholders per statement). Public only so that a test can lower it.
     */
    public static int $inListChunkSize = 30000;

    /**
     * Columns of the sessions admin grid (name as the grid sends it => SQL column) it may filter and sort on.
     */
    public const ADMIN_LIST_COLUMNS = [
        'id' => 's.id',
        's.id' => 's.id',
        'title' => 's.title',
        's.title' => 's.title',
        'category_name' => 'sc.title',
        'sc.title' => 'sc.title',
        'display_start_date' => 's.display_start_date',
        'display_end_date' => 's.display_end_date',
        'access_start_date' => 's.access_start_date',
        'access_end_date' => 's.access_end_date',
        'visibility' => 's.visibility',
        'status' => 's.status',
    ];

    /**
     * Get session list for a session admin or platform admin.
     *
     * The grid request comes as structured values, never as SQL ($options keys, all optional):
     * - filters: GridFilter[] on the columns of ADMIN_LIST_COLUMNS, joined by group_operator (AND or OR) together
     *   with extra_filters (ExtraFieldFilter[]); search_filter: the single GridFilter of the grid, AND-ed;
     * - access_dates: ['start' => string, 'end' => ?string], the custom access dates of the search form;
     * - statuses: int[], the session statuses to keep;
     * - order: [column, direction] (column of ADMIN_LIST_COLUMNS), or order_by_extra_field:
     *   ['field_id' => int, 'direction' => string] to sort by the value of a session extra field; ties are broken
     *   by title. Without an order the list is sorted by title (by position when session_list_order is on);
     * - limit: [start, count]. Order and limit are ignored by a count.
     * A non-empty string in where, order or limit throws InvalidArgumentException.
     *
     * @param int   $userId   User Id for the session admin.
     * @param array $options  Grid options, see above.
     * @param bool  $getCount Whether to get all the results or only the count.
     * @param array $columns  Columns from jqGrid.
     * @param string $listType
     * @param array $extraFieldsToLoad
     * @param bool  $formatted
     *
     * @return array
     */
    public static function getSessionsForAdmin(
        $userId,
        $options = [],
        $getCount = false,
        $columns = [],
        $listType = 'all',
        $extraFieldsToLoad = [],
        $formatted = false,
        $language = ''
    ) {
        $userId = (int) $userId;
        $qb = self::sessionsForAdminQueryBuilder(
            $userId,
            (array) $options,
            true === $getCount,
            (string) $listType,
            (array) $extraFieldsToLoad,
            (string) $language
        );

        $showCountUsers = false;
        if (true !== $getCount && !empty($columns['column_model'])) {
            foreach ($columns['column_model'] as $column) {
                if ('users' == $column['name']) {
                    $showCountUsers = true;
                    break;
                }
            }
        }

        if ('replication' === $listType) {
            $formatted = false;
        }

        if (!$formatted) {
            $sessions = $qb->executeQuery()->fetchAllAssociative();
            if ($showCountUsers && !$getCount) {
                $countQuery = Database::getManager()->getConnection()->createQueryBuilder()
                    ->select('COUNT(sru.session_id) AS nbr')
                    ->from('session_rel_user', 'sru')
                    ->where('sru.session_id = :sessionId')
                    ->andWhere('sru.relation_type = :relationType')
                    ->setParameter('relationType', Session::STUDENT)
                ;
                foreach ($sessions as &$session) {
                    $session['users'] = $countQuery
                        ->setParameter('sessionId', (int) $session['id'])
                        ->executeQuery()
                        ->fetchAssociative()['nbr'];
                }
                unset($session);
            }

            if ('replication' === $listType) {
                $formattedSessions = [];
                foreach ($sessions as $session) {
                    $formattedSessions[] = $session;
                    if (isset($session['id'])) {
                        $childSessions = array_filter($sessions, fn($s) => isset($s['parent_id']) && $s['parent_id'] === $session['id']);
                        foreach ($childSessions as $childSession) {
                            $childSession['title'] = '-- ' . $childSession['title'];
                            $formattedSessions[] = $childSession;
                        }
                    }
                }

                return $formattedSessions;
            }

            if ('all' === $listType) {
                if ($getCount) {
                    return $sessions[0]['total_rows'];
                }
                return $sessions;
            }
            return $sessions;
        }

        // For search diagnosis format (Ofaj)
        $categories = self::get_all_session_category();
        $orderedCategories = [];
        if (!empty($categories)) {
            foreach ($categories as $category) {
                $orderedCategories[$category['id']] = $category['title'];
            }
        }
        $sessions = $qb->executeQuery()->fetchAllAssociative();
        $formattedSessions = [];
        if (\count($sessions) > 0) {
            if ($getCount) {
                return $sessions[0]['total_rows'];
            }

            $activeIcon = Display::getMdiIcon(StateIcon::ACTIVE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Active'));
            $inactiveIcon = Display::getMdiIcon(StateIcon::INACTIVE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Inactive'));

            foreach ($sessions as $session) {
                $session_id = $session['id'];
                if ($showCountUsers) {
                    $session['users'] = self::get_users_by_session(
                        $session['id'],
                        0,
                        true
                    );
                    $usersLang = self::getCountUsersLangBySession($session['id'], api_get_current_access_url_id(), Session::STUDENT);
                    $tooltipUserLangs = '';
                    if (!empty($usersLang)) {
                        $tooltipUserLangs = implode(' | ', $usersLang);
                    }
                    $session['users'] = '<a href="#" title="'.$tooltipUserLangs.'">'.$session['users'].'</a>';
                    $courses = self::getCoursesInSession($session_id);
                    $teachers = '';
                    foreach ($courses as $courseId) {
                        $courseInfo = api_get_course_info_by_id($courseId);

                        // Ofaj
                        $teachers = CourseManager::get_coachs_from_course_to_string($session_id, $courseInfo['real_id']);
                    }
                    // ofaj
                    $session['teachers'] = '';
                    if (!empty($teachers)) {
                        $session['teachers'] = Display::getMdiIcon(ObjectIcon::TEACHER, 'ch-tool-icon', null, ICON_SIZE_SMALL, addslashes($teachers));
                    }
                }
                $url = api_get_path(WEB_CODE_PATH).'session/resume_session.php?id_session='.$session['id'];
                if (api_is_drh()) {
                    $url = api_get_path(WEB_CODE_PATH).'session/about.php?session_id='.$session['id'];
                }
                if (api_is_platform_admin()) {
                    $url = api_get_path(WEB_CODE_PATH).'session/resume_session.php?id_session='.$session['id'];
                }

                if ($extraFieldsToLoad) {
                    $url = api_get_path(WEB_CODE_PATH).'session/about.php?session_id='.$session['id'];
                }
                $session['title'] = Display::url($session['title'], $url);

                if (isset($session['session_active']) && $session['session_active'] == 1) {
                    $session['session_active'] = $activeIcon;
                } else {
                    $session['session_active'] = $inactiveIcon;
                }

                $session = self::convert_dates_to_local($session, true);

                switch ($session['visibility']) {
                    case SESSION_VISIBLE_READ_ONLY: //1
                        $session['visibility'] = get_lang('Read only');
                        break;
                    case SESSION_VISIBLE:           //2
                    case SESSION_AVAILABLE:         //4
                        $session['visibility'] = get_lang('Visible');
                        break;
                    case SESSION_INVISIBLE:         //3
                        $session['visibility'] = api_ucfirst(get_lang('Invisible'));
                        break;
                }

                if (!empty($extraFieldsToLoad)) {
                    foreach ($extraFieldsToLoad as $field) {
                        $extraFieldValue = new ExtraFieldValue('session');
                        $fieldData = $extraFieldValue->getAllValuesByItemAndField(
                            $session['id'],
                            $field['id']
                        );
                        $fieldDataArray = [];
                        $fieldDataToString = '';
                        if (!empty($fieldData)) {
                            foreach ($fieldData as $data) {
                                $fieldDataArray[] = $data['field_value'];
                            }
                            $fieldDataToString = implode(', ', $fieldDataArray);
                        }
                        $session[$field['variable']] = $fieldDataToString;
                    }
                }

                $categoryName = $orderedCategories[$session['session_category_id']] ?? '';
                $session['category_name'] = $categoryName;
                if (isset($session['status'])) {
                    $session['status'] = self::getStatusLabel($session['status']);
                }

                $formattedSessions[] = $session;
            }
        }

        return $formattedSessions;
    }

    /**
     * The query of the sessions admin list (see getSessionsForAdmin() for the options): every condition is a bound
     * parameter or an allowlisted column, the joins that could duplicate a session (language, session admin /
     * teacher restriction, access url, extra fields) are EXISTS predicates, so a session is listed once.
     */
    private static function sessionsForAdminQueryBuilder(
        int $userId,
        array $options,
        bool $getCount,
        string $listType,
        array $extraFieldsToLoad,
        string $language
    ): QueryBuilder {
        foreach (['where', 'order', 'limit'] as $key) {
            if (isset($options[$key]) && \is_string($options[$key]) && '' !== trim($options[$key])) {
                throw new InvalidArgumentException('The grid option "'.$key.'" is not an SQL fragment: use filters, search_filter, extra_filters, order and limit.');
            }
        }

        $connection = Database::getManager()->getConnection();
        $qb = $connection->createQueryBuilder()
            ->from('session', 's')
            ->leftJoin('s', 'session_category', 'sc', 's.session_category_id = sc.id')
        ;

        if ($getCount) {
            $qb->select('COUNT(DISTINCT s.id) AS total_rows');
        } elseif (!empty($extraFieldsToLoad)) {
            $qb->select('s.*');
        } else {
            $qb->select(
                's.title',
                's.display_start_date',
                's.display_end_date',
                's.access_start_date',
                's.access_end_date',
                's.visibility',
                's.session_category_id',
                's.id',
                's.status'
            );
            if ('replication' === $listType) {
                $qb->addSelect('s.parent_id');
            }
        }

        self::applyAdminListFilters($qb, $options);

        if (!empty($language)) {
            self::applyAdminListLanguage($qb, $connection, $language);
        }

        $allowSessionAdminsToManageAllSessions = !api_is_platform_admin()
            && api_is_session_admin()
            && 'false' === api_get_setting('allow_session_admins_to_manage_all_sessions');

        $allowTeachersToCreateSessions = !api_is_platform_admin()
            && api_is_teacher()
            && 'true' === api_get_setting('allow_teachers_to_create_sessions');

        if ($allowSessionAdminsToManageAllSessions || $allowTeachersToCreateSessions) {
            $relationTypeList = [];
            if ($allowSessionAdminsToManageAllSessions) {
                $relationTypeList[] = Session::SESSION_ADMIN;
            }
            if ($allowTeachersToCreateSessions) {
                $relationTypeList[] = Session::GENERAL_COACH;
            }

            $qb->andWhere(
                'EXISTS (SELECT 1 FROM session_rel_user sru WHERE sru.session_id = s.id AND sru.user_id = :restrict_user_id'
                .' AND sru.relation_type IN (:restrict_relation_types))'
            )
                ->setParameter('restrict_user_id', $userId)
                ->setParameter('restrict_relation_types', $relationTypeList, ArrayParameterType::INTEGER)
            ;
        }

        if (api_is_multiple_url_enabled()) {
            $accessUrlId = (int) api_get_current_access_url_id();
            if (-1 !== $accessUrlId) {
                $qb->andWhere('EXISTS (SELECT 1 FROM access_url_rel_session ar WHERE ar.session_id = s.id AND ar.access_url_id = :access_url_id)')
                    ->setParameter('access_url_id', $accessUrlId)
                ;
            }
        }

        self::applyAdminListType($qb, $listType);

        if ($getCount) {
            return $qb;
        }

        $extraSort = $options['order_by_extra_field'] ?? null;
        $order = $options['order'] ?? null;
        if (\is_array($extraSort) && isset($extraSort['field_id'])) {
            $direction = 'DESC' === strtoupper((string) ($extraSort['direction'] ?? 'ASC')) ? 'DESC' : 'ASC';
            $qb->addOrderBy(
                '(SELECT MIN(xs.field_value) FROM extra_field_values xs WHERE xs.item_id = s.id AND xs.field_id = :sort_extra_field_id)',
                $direction
            )
                ->setParameter('sort_extra_field_id', (int) $extraSort['field_id'])
                ->addOrderBy('s.title', 'ASC')
            ;
        } elseif (\is_array($order) && [] !== $order) {
            $gridOrder = new GridOrder((string) ($order[0] ?? ''), (string) ($order[1] ?? 'ASC'), self::ADMIN_LIST_COLUMNS);
            $gridOrder->apply($qb);
            if ('s.title' !== $gridOrder->sqlColumn) {
                $qb->addOrderBy('s.title', 'ASC');
            }
        } elseif ('true' === api_get_setting('session.session_list_order')) {
            // When session_list_order is enabled, sort by position by default
            $qb->orderBy('s.position', 'ASC');
        } else {
            $qb->orderBy('s.title', 'ASC');
        }

        if (\is_array($options['limit'] ?? null)) {
            $qb->setFirstResult(max(0, (int) ($options['limit'][0] ?? 0)))
                ->setMaxResults(max(0, (int) ($options['limit'][1] ?? 0)))
            ;
        }

        return $qb;
    }

    /**
     * The grid rules of the sessions admin list (see getSessionsForAdmin()): the single search rule, the rules and
     * extra field filters joined by the group operator, the custom access dates and the statuses.
     */
    private static function applyAdminListFilters(QueryBuilder $qb, array $options): void
    {
        $searchFilter = $options['search_filter'] ?? null;
        if ($searchFilter instanceof GridFilter) {
            GridFilterApplier::apply($qb, $searchFilter, self::ADMIN_LIST_COLUMNS, 'grid_search');
        }

        $groupOperator = 'OR' === strtoupper((string) ($options['group_operator'] ?? 'AND')) ? 'OR' : 'AND';
        $predicates = [];
        foreach (array_values((array) ($options['filters'] ?? [])) as $index => $filter) {
            $predicate = GridFilterApplier::predicate($qb, $filter, self::ADMIN_LIST_COLUMNS, 'grid_rule_'.$index);
            if (null !== $predicate) {
                $predicates[] = $predicate;
            }
        }
        foreach (array_values((array) ($options['extra_filters'] ?? [])) as $index => $filter) {
            $predicates[] = ExtraFieldFilterApplier::predicate($qb, $filter, 's.id', 'grid_extra_'.$index);
        }
        if ([] !== $predicates) {
            $qb->andWhere('('.implode(' '.$groupOperator.' ', $predicates).')');
        }

        $dates = $options['access_dates'] ?? null;
        if (\is_array($dates) && !empty($dates['start'])) {
            $qb->setParameter('access_from_1', (string) $dates['start'])
                ->setParameter('access_from_2', (string) $dates['start'])
                ->setParameter('access_from_3', (string) $dates['start'])
            ;
            if (empty($dates['end'])) {
                $qb->andWhere(
                    '(s.access_start_date >= :access_from_1'
                    .' OR (s.access_start_date IS NULL AND s.access_end_date IS NULL))'
                );
            } else {
                $qb->setParameter('access_to_1', (string) $dates['end']);
                $qb->andWhere(
                    '((s.access_start_date >= :access_from_1 AND s.access_end_date < :access_to_1)'
                    .' OR (s.access_start_date >= :access_from_2 AND s.access_end_date IS NULL)'
                    .' OR (s.access_start_date IS NULL AND s.access_end_date IS NULL))'
                );
            }
        }

        if (!empty($options['statuses'])) {
            $qb->andWhere('s.status IN (:grid_statuses)')
                ->setParameter('grid_statuses', array_map('intval', (array) $options['statuses']), ArrayParameterType::INTEGER)
            ;
        }
    }

    /**
     * Keeps the sessions with a course of the given language (the course language, or the "multiple_language"
     * extra field of the course when the platform allows courses in several languages).
     */
    private static function applyAdminListLanguage(QueryBuilder $qb, Connection $connection, string $language): void
    {
        $languageId = (int) api_get_language_id($language);

        $course = $connection->createQueryBuilder()
            ->select('1')
            ->from('session_rel_course', 'src')
            ->innerJoin('src', 'course', 'c', 'src.c_id = c.id')
            ->where('src.session_id = s.id')
        ;

        if ('true' === api_get_setting('language.allow_course_multiple_languages')) {
            $fieldId = $connection->createQueryBuilder()
                ->select('ef.id')
                ->from('extra_field', 'ef')
                ->where('ef.item_type = :course_field_type')
                ->andWhere('ef.variable = :multiple_language')
                ->setParameter('course_field_type', ExtraField::COURSE_FIELD_TYPE)
                ->setParameter('multiple_language', 'multiple_language')
                ->executeQuery()
                ->fetchOne()
            ;
            if (false !== $fieldId) {
                $course->leftJoin('c', 'extra_field_values', 'cfv', 'c.id = cfv.item_id AND cfv.field_id = :language_field_id');
                $qb->setParameter('language_field_id', (int) $fieldId)
                    ->setParameter('language_like', '%'.$language.'%')
                ;
                if ($languageId > 0) {
                    $course->andWhere('(c.language_id = :language_id OR cfv.field_value LIKE :language_like)');
                } else {
                    $course->andWhere('cfv.field_value LIKE :language_like');
                }
            } elseif ($languageId > 0) {
                $course->andWhere('c.language_id = :language_id');
            } else {
                $course->andWhere('1 = 0');
            }
        } elseif ($languageId > 0) {
            $course->andWhere('c.language_id = :language_id');
        } else {
            $course->andWhere('1 = 0');
        }

        if ($languageId > 0) {
            $qb->setParameter('language_id', $languageId);
        }
        $qb->andWhere('EXISTS ('.$course->getSQL().')');
    }

    /**
     * The access date conditions of the list types of the sessions admin list (all adds none).
     */
    private static function applyAdminListType(QueryBuilder $qb, string $listType): void
    {
        $date = api_get_utc_datetime();

        switch ($listType) {
            case 'active':
                $qb->andWhere(
                    '(s.access_end_date IS NULL'
                    .' OR (s.access_start_date IS NOT NULL AND s.access_end_date IS NOT NULL AND s.access_start_date <= :active_now_1 AND s.access_end_date >= :active_now_2)'
                    .' OR (s.access_start_date IS NULL AND s.access_end_date IS NOT NULL AND s.access_end_date >= :active_now_3))'
                )
                    ->setParameter('active_now_1', $date)
                    ->setParameter('active_now_2', $date)
                    ->setParameter('active_now_3', $date)
                ;

                break;

            case 'close':
                $qb->andWhere(
                    '((s.access_start_date IS NOT NULL AND s.access_end_date IS NOT NULL AND s.access_start_date <= :close_now_1 AND s.access_end_date <= :close_now_2)'
                    .' OR (s.access_start_date IS NULL AND s.access_end_date IS NOT NULL AND s.access_end_date <= :close_now_3))'
                )
                    ->setParameter('close_now_1', $date)
                    ->setParameter('close_now_2', $date)
                    ->setParameter('close_now_3', $date)
                ;

                break;

            case 'replication':
                $qb->andWhere('s.days_to_new_repetition IS NOT NULL')
                    ->andWhere('(SELECT COUNT(child.id) FROM session child WHERE child.parent_id = s.id) <= 1')
                ;

                break;
        }
    }

    /**
     * Get the count of users by language and session
     *
     * @param $sid
     * @param int $urlId
     * @param null $status
     *
     * @return array A list of ISO lang of users registered in the session , ex: FR 6
     */
    public static function getCountUsersLangBySession(
        $sid,
        $urlId = 0,
        $status = null
    ): array
    {
        $sid = (int) $sid;
        $urlId = empty($urlId) ? api_get_current_access_url_id() : (int) $urlId;

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('l.isocode', 'count(u.id) AS cLang')
            ->from('session_rel_user', 'su')
            ->innerJoin('su', 'user', 'u', 'u.id = su.user_id')
            ->innerJoin('u', 'language', 'l', 'l.isocode = u.locale')
            ->leftJoin('u', 'access_url_rel_user', 'au', 'au.user_id = u.id')
            ->where('(au.access_url_id = :urlId OR au.access_url_id IS NULL)')
            ->andWhere('su.session_id = :sessionId')
            ->groupBy('l.isocode')
            ->setParameter('urlId', $urlId)
            ->setParameter('sessionId', $sid);

        if (is_numeric($status)) {
            $qb->andWhere('su.relation_type = :relationType')
                ->setParameter('relationType', (int) $status);
        }

        $usersLang = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $usersLang[] = strtoupper($row['isocode'])." ".$row['cLang'];
        }

        return $usersLang;
    }

    /**
     * Gets the admin session list callback of the session/session_list.php page.
     *
     * @param array  $options           structured grid options (filters, search_filter, extra_filters, access_dates,
     *                                  statuses, order, order_by_extra_field, limit), see getSessionsForAdmin()
     * @param bool   $getCount          Whether to get all the results or only the count
     * @param array  $columns
     * @param array  $extraFieldsToLoad
     * @param string $listType
     *
     * @return mixed Integer for number of rows, or array of results
     * @assert ([],true) !== false
     */
    public static function formatSessionsAdminForGrid(
        $options = [],
        $getCount = false,
        $columns = [],
        $extraFieldsToLoad = [],
        $listType = 'all'
    ) {
        $showCountUsers = false;
        if (!$getCount && !empty($columns['column_model'])) {
            foreach ($columns['column_model'] as $column) {
                if ('users' === $column['name']) {
                    $showCountUsers = true;
                }
            }
        }

        $userId = api_get_user_id();
        $sessions = self::getSessionsForAdmin($userId, $options, $getCount, $columns, $listType, $extraFieldsToLoad);
        if ($getCount) {
            return (int) $sessions;
        }

        $formattedSessions = [];
        $categories = self::get_all_session_category();
        $orderedCategories = [];
        if (!empty($categories)) {
            foreach ($categories as $category) {
                $orderedCategories[$category['id']] = $category['title'];
            }
        }

        $activeIcon = Display::getMdiIcon(StateIcon::ACTIVE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Active'));
        $inactiveIcon = Display::getMdiIcon(StateIcon::INACTIVE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Inactive'));

        foreach ($sessions as $session) {
            if ($showCountUsers) {
                $session['users'] = self::get_users_by_session($session['id'], 0, true);
                $usersLang = self::getCountUsersLangBySession($session['id'], api_get_current_access_url_id(), Session::STUDENT);
                $tooltipUserLangs = '';
                if (!empty($usersLang)) {
                    $tooltipUserLangs = implode(' | ', $usersLang);
                }
                $session['users'] = '<a href="#" title="'.$tooltipUserLangs.'">'.$session['users'].'</a>';
                $courses = self::getCoursesInSession($session['id']);
                $teachers = '';
                foreach ($courses as $courseId) {
                    $courseInfo = api_get_course_info_by_id($courseId);

                    // Ofaj
                    $teachers = CourseManager::get_coachs_from_course_to_string($session['id'], $courseInfo['real_id']);
                }
                // ofaj
                $session['teachers'] = '';
                if (!empty($teachers)) {
                    $session['teachers'] = Display::getMdiIcon(ObjectIcon::TEACHER, 'ch-tool-icon', null, ICON_SIZE_SMALL, addslashes($teachers));
                }
            }
            $url = api_get_path(WEB_CODE_PATH).'session/resume_session.php?id_session='.$session['id'];
            if ($extraFieldsToLoad || api_is_drh()) {
                $url = api_get_path(WEB_PATH).'sessions/'.$session['id'].'/about/';
            }

            $session['title'] = Display::url($session['title'], $url);

            if (!empty($extraFieldsToLoad)) {
                foreach ($extraFieldsToLoad as $field) {
                    $extraFieldValue = new ExtraFieldValue('session');
                    $fieldData = $extraFieldValue->getAllValuesByItemAndField(
                        $session['id'],
                        $field['id']
                    );
                    $fieldDataArray = [];
                    $fieldDataToString = '';
                    if (!empty($fieldData)) {
                        foreach ($fieldData as $data) {
                            $fieldDataArray[] = $data['field_value'];
                        }
                        $fieldDataToString = implode(', ', $fieldDataArray);
                    }
                    $session[$field['variable']] = $fieldDataToString;
                }
            }

            if (isset($session['session_active']) && 1 == $session['session_active']) {
                $session['session_active'] = $activeIcon;
            } else {
                $session['session_active'] = $inactiveIcon;
            }

            $session = self::convert_dates_to_local($session, true);

            switch ($session['visibility']) {
                case SESSION_VISIBLE_READ_ONLY: //1
                    $session['visibility'] = get_lang('Read only');
                    break;
                case SESSION_VISIBLE:           //2
                case SESSION_AVAILABLE:         //4
                    $session['visibility'] = get_lang('Visible');
                    break;
                case SESSION_INVISIBLE:         //3
                    $session['visibility'] = api_ucfirst(get_lang('Invisible'));
                    break;
            }

            // Cleaning double selects.
            foreach ($session as $key => &$value) {
                /*if (isset($optionsByDouble[$key]) || isset($optionsByDouble[$key.'_second'])) {
                    $options = explode('::', $value);
                }*/
                $original_key = $key;
                if (false !== strpos($key, '_second')) {
                    $key = str_replace('_second', '', $key);
                }

                /*if (isset($optionsByDouble[$key]) &&
                    isset($options[0]) &&
                    isset($optionsByDouble[$key][$options[0]])
                ) {
                    if (false === strpos($original_key, '_second')) {
                        $value = $optionsByDouble[$key][$options[0]]['option_display_text'];
                    } else {
                        $value = $optionsByDouble[$key][$options[1]]['option_display_text'];
                    }
                }*/
            }

            $categoryName = isset($orderedCategories[$session['session_category_id']]) ? $orderedCategories[$session['session_category_id']] : '';
            $session['category_name'] = $categoryName;
            if (isset($session['status'])) {
                $session['status'] = self::getStatusLabel($session['status']);
            }

            $formattedSessions[] = $session;
        }

        return $formattedSessions;
    }

    /**
     * Gets the progress of learning paths in the given session.
     *
     * @param int    $sessionId
     * @param int    $courseId
     * @param string $date_from
     * @param string $date_to
     * @param array options filters, group_operator, search_filter, order and limit keys (see applyGridReportOptions())
     *
     * @return array table with user name, lp name, progress (the lesson columns are keyed by learning path iid)
     */
    public static function get_session_lp_progress(
        $sessionId,
        $courseId,
        $date_from,
        $date_to,
        $options
    ) {
        $allSessions = 'T' === $sessionId;
        $sessionId = $allSessions ? 0 : (int) $sessionId;
        $courseId = (int) $courseId;

        // The course must be one of the session (the "all sessions" report is the only one without a session).
        if (!$allSessions && !self::relation_session_course_exist($sessionId, $courseId)) {
            return [];
        }

        $session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $user = Database::get_main_table(TABLE_MAIN_USER);
        $tbl_course_lp_view = Database::get_course_table(TABLE_LP_VIEW);
        $connection = Database::getManager()->getConnection();

        $course = api_get_course_info_by_id($courseId);
        $courseRealId = (int) $course['real_id'];

        $usersQuery = $connection->createQueryBuilder()
            ->select('u.id AS user_id', 'u.lastname', 'u.firstname', 'u.username', 'u.email', 's.c_id')
            ->from($session_course_user, 's')
            ->innerJoin('s', $user, 'u', 'u.id = s.user_id')
            ->where('s.c_id = :courseId')
            ->andWhere('s.status = :status')
            ->setParameter('courseId', $courseRealId)
            ->setParameter('status', Session::STUDENT)
        ;
        if (!$allSessions) {
            $usersQuery->andWhere('s.session_id = :sessionId')->setParameter('sessionId', $sessionId);
        }
        self::applyGridReportOptions($usersQuery, (array) $options, self::GRID_REPORT_USER_COLUMNS, self::GRID_REPORT_USER_COLUMNS, 'username');

        $users = [];
        foreach ($usersQuery->executeQuery()->fetchAllAssociative() as $row) {
            $users[$row['user_id']] = $row;
        }

        // Get lessons (keyed by learning path iid, the value of c_lp_view.lp_id)
        $lessons = LearnpathList::get_course_lessons($course['code'], $allSessions ? 'T' : $sessionId);

        $table = [];
        foreach ($users as $user) {
            $data = [
                'lastname' => $user['lastname'],
                'firstname' => $user['firstname'],
                'username' => $user['username'],
            ];

            // Get lessons progress by user
            $viewQuery = $connection->createQueryBuilder()
                ->select('v.lp_id AS id', 'v.progress')
                ->from($tbl_course_lp_view, 'v')
                ->where('v.c_id = :courseId')
                ->andWhere('v.user_id = :userId')
                ->orderBy('v.iid', 'ASC')
                ->setParameter('courseId', $courseRealId)
                ->setParameter('userId', (int) $user['user_id'])
            ;
            if (!$allSessions) {
                $viewQuery->andWhere('v.session_id = :sessionId')->setParameter('sessionId', $sessionId);
            }

            $user_lessons = [];
            foreach ($viewQuery->executeQuery()->fetchAllAssociative() as $row) {
                $user_lessons[$row['id']] = $row;
            }

            // Match course lessons with user progress
            $progress = 0;
            $count = 0;
            foreach ($lessons as $lesson) {
                $data[$lesson['id']] = (!empty($user_lessons[$lesson['id']]['progress'])) ? (int) $user_lessons[$lesson['id']]['progress'] : 0;
                $progress += $data[$lesson['id']];
                $data[$lesson['id']] = $data[$lesson['id']].'%';
                $count++;
            }
            if (0 == $count) {
                $data['total'] = 0;
            } else {
                $data['total'] = round($progress / $count, 2).'%';
            }
            $table[] = $data;
        }

        return $table;
    }

    /**
     * Gets the survey answers.
     *
     * @param int $sessionId
     * @param int $courseId
     * @param int $surveyId
     * @param array options filters, group_operator, search_filter, order and limit keys (see applyGridReportOptions())
     *
     * @return array table with username, lp name, progress
     */
    public static function get_survey_overview(
        $sessionId,
        $courseId,
        $surveyId,
        $date_from,
        $date_to,
        $options
    ) {
        $sessionId = (int) $sessionId;
        $courseId = (int) $courseId;
        $surveyId = (int) $surveyId;

        self::assertStructuredGridOptions((array) $options);

        // The course must be one of the session and the survey a resource of that course (or of the session).
        if (!self::relation_session_course_exist($sessionId, $courseId)
            || !self::surveyBelongsToCourseSession($surveyId, $courseId, $sessionId)
        ) {
            return [];
        }

        /** @var CSurvey|null $survey */
        $survey = Container::getSurveyRepository()->find($surveyId);
        if (null === $survey) {
            return [];
        }
        $anonymous = 1 == $survey->getAnonymous();

        $session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $user = Database::get_main_table(TABLE_MAIN_USER);
        $connection = Database::getManager()->getConnection();
        $em = Database::getManager();

        $course = api_get_course_info_by_id($courseId);

        // The identity columns (names, username, email) are never selected for an anonymous survey, and its grid
        // filters and order are ignored: they would let the viewer re-identify the rows.
        $usersQuery = $connection->createQueryBuilder()
            ->select('u.id AS user_id', 's.c_id')
            ->from($session_course_user, 's')
            ->innerJoin('s', $user, 'u', 'u.id = s.user_id')
            ->where('s.c_id = :courseId')
            ->andWhere('s.status = :status')
            ->andWhere('s.session_id = :sessionId')
            ->setParameter('courseId', (int) $course['real_id'])
            ->setParameter('status', Session::STUDENT)
            ->setParameter('sessionId', $sessionId)
        ;
        if (!$anonymous) {
            $usersQuery->addSelect('u.lastname', 'u.firstname', 'u.username');
            self::applyGridReportOptions($usersQuery, (array) $options, self::GRID_SURVEY_USER_COLUMNS, self::GRID_SURVEY_USER_COLUMNS, 'username');
        }

        $users = [];
        foreach ($usersQuery->executeQuery()->fetchAllAssociative() as $row) {
            $users[$row['user_id']] = $row;
        }

        if ($anonymous) {
            // Order by the first answer of the learner (the order the answers were given in), then by user id for
            // the learners without answer: nothing that identifies a learner. The page is cut here, after it.
            $firstAnswers = [];
            $firstAnswerRows = $em->createQueryBuilder()
                ->select('a.user AS user_id', 'MIN(a.iid) AS first_answer')
                ->from(CSurveyAnswer::class, 'a')
                ->where('a.survey = :surveyId')
                ->groupBy('a.user')
                ->setParameter('surveyId', $surveyId)
                ->getQuery()
                ->getArrayResult();
            foreach ($firstAnswerRows as $row) {
                $firstAnswers[(string) $row['user_id']] = (int) $row['first_answer'];
            }
            uasort($users, static function (array $a, array $b) use ($firstAnswers): int {
                return [$firstAnswers[(string) $a['user_id']] ?? PHP_INT_MAX, (int) $a['user_id']]
                    <=> [$firstAnswers[(string) $b['user_id']] ?? PHP_INT_MAX, (int) $b['user_id']];
            });
            $limit = ((array) $options)['limit'] ?? null;
            if (\is_array($limit)) {
                $users = \array_slice($users, max(0, (int) ($limit[0] ?? 0)), max(0, (int) ($limit[1] ?? 0)), true);
            }
        }

        $questions = $survey->getQuestions();
        $anonymous = 1 == $survey->getAnonymous();

        $table = [];
        foreach ($users as $user) {
            $data = [
                'lastname' => ($anonymous ? '***' : $user['lastname']),
                'firstname' => ($anonymous ? '***' : $user['firstname']),
                'username' => ($anonymous ? '***' : $user['username']),
            ];

            // Answers of the learner: the survey scopes them (the survey is a resource of the course); not
            // filtered by session, as before.
            $answerRows = $em->createQueryBuilder()
                ->select('IDENTITY(a.question) AS question_id', 'a.optionId AS option_id', 'q.type AS type')
                ->from(CSurveyAnswer::class, 'a')
                ->innerJoin('a.question', 'q')
                ->where('a.survey = :surveyId')
                ->andWhere('a.user = :userId')
                ->orderBy('a.iid', 'ASC')
                ->setParameter('surveyId', $surveyId)
                ->setParameter('userId', (string) $user['user_id'])
                ->getQuery()
                ->getArrayResult();

            // option_id holds the option iid of a choice question: resolve their texts in one query.
            $optionIds = [];
            foreach ($answerRows as $row) {
                if ('open' !== $row['type'] && ctype_digit((string) $row['option_id'])) {
                    $optionIds[] = (int) $row['option_id'];
                }
            }
            $optionTexts = [];
            if ([] !== $optionIds) {
                $optionRows = $em->createQueryBuilder()
                    ->select('o.iid AS iid', 'o.optionText AS option_text')
                    ->from(CSurveyQuestionOption::class, 'o')
                    ->where('o.survey = :surveyId')
                    ->andWhere('o.iid IN (:optionIds)')
                    ->setParameter('surveyId', $surveyId)
                    ->setParameter('optionIds', array_values(array_unique($optionIds)))
                    ->getQuery()
                    ->getArrayResult();
                foreach ($optionRows as $row) {
                    $optionTexts[(int) $row['iid']] = $row['option_text'];
                }
            }

            $user_questions = [];
            foreach ($answerRows as $row) {
                $value = $row['option_id'];
                if ('open' !== $row['type']) {
                    $value = ctype_digit((string) $row['option_id']) ? ($optionTexts[(int) $row['option_id']] ?? '') : '';
                }
                $user_questions[(int) $row['question_id']] = $value;
            }

            // Match the survey questions with the answers (an empty value when the learner skipped one)
            foreach ($questions as $question) {
                $questionId = $question->getIid();
                $data[$questionId] = $user_questions[$questionId] ?? '';
            }
            $table[] = $data;
        }

        return $table;
    }

    /**
     * Columns of the user table the survey overview may filter or sort on: no email.
     */
    private const GRID_SURVEY_USER_COLUMNS = [
        'username' => 'u.username',
        'firstname' => 'u.firstname',
        'lastname' => 'u.lastname',
        'u.username' => 'u.username',
        'u.firstname' => 'u.firstname',
        'u.lastname' => 'u.lastname',
    ];

    /**
     * Whether the survey is a resource of the course: it has a live resource link with the course, in the base
     * course or in the given session.
     */
    public static function surveyBelongsToCourseSession(int $surveyId, int $courseId, int $sessionId): bool
    {
        if ($surveyId <= 0 || $courseId <= 0) {
            return false;
        }

        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from(CSurvey::class, 'sv')
            ->innerJoin('sv.resourceNode', 'n')
            ->innerJoin('n.resourceLinks', 'l')
            ->where('sv.iid = :surveyId')
            ->andWhere('IDENTITY(l.course) = :courseId')
            ->andWhere('l.session IS NULL OR IDENTITY(l.session) = :sessionId')
            ->setParameter('surveyId', $surveyId)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Columns of the user table the jqGrid report lists (session progress, access overview) may filter or sort on
     * (logical name, with or without the "u." prefix => SQL column).
     */
    private const GRID_REPORT_USER_COLUMNS = [
        'username' => 'u.username',
        'firstname' => 'u.firstname',
        'lastname' => 'u.lastname',
        'email' => 'u.email',
        'u.username' => 'u.username',
        'u.firstname' => 'u.firstname',
        'u.lastname' => 'u.lastname',
        'u.email' => 'u.email',
    ];

    private static function assertStructuredGridOptions(array $options): void
    {
        foreach (['where', 'order', 'limit'] as $key) {
            if (isset($options[$key]) && \is_string($options[$key]) && '' !== trim($options[$key])) {
                throw new InvalidArgumentException('The grid option "'.$key.'" is not an SQL fragment: use filters, search_filter, order and limit.');
            }
        }
    }

    /**
     * Applies the grid options of a report list to a DBAL query: no SQL fragment is accepted, only structured values
     * (a non-empty string in where, order or limit throws InvalidArgumentException).
     * - filters: GridFilter[] joined by group_operator (AND or OR), search_filter: the single GridFilter of the grid,
     *   AND-ed with them; columns must be keys of $filterColumns;
     * - order: [column, direction], the column must be a key of $orderColumns, otherwise $fallbackOrder is used (an
     *   invalid direction means ASC); no order key, no ORDER BY;
     * - limit: [start, count].
     *
     * @param array<string, string> $filterColumns
     * @param array<string, string> $orderColumns
     */
    private static function applyGridReportOptions(
        QueryBuilder $qb,
        array $options,
        array $filterColumns,
        array $orderColumns,
        string $fallbackOrder
    ): void {
        GridReportOptionsApplier::apply($qb, $options, $filterColumns, $orderColumns, $fallbackOrder);
    }

    /**
     * Gets the progress of the given session.
     *
     * @param int $sessionId
     * @param int $courseId
     * @param array options order and limit keys
     *
     * @return array table with username, lp name, progress
     */
    public static function get_session_progress(
        $sessionId,
        $courseId,
        $date_from,
        $date_to,
        $options
    ) {
        $sessionId = (int) $sessionId;

        $getAllSessions = false;
        if (empty($sessionId)) {
            $sessionId = 0;
            $getAllSessions = true;
        }

        //tables
        $session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $user = Database::get_main_table(TABLE_MAIN_USER);
        $wiki = Database::get_course_table(TABLE_WIKI);
        $table_stats_default = Database::get_main_table(TABLE_STATISTIC_TRACK_E_DEFAULT);
        $table_stats_access = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ACCESS);
        $connection = Database::getManager()->getConnection();

        $course = api_get_course_info_by_id($courseId);
        $courseEntity = api_get_course_entity((int) $course['real_id']);
        $courseRealId = (int) $course['real_id'];
        $wikiNodeId = (int) ($courseEntity?->getResourceNode()?->getId() ?? 0);
        $usersQuery = $connection->createQueryBuilder()
            ->select('u.id AS user_id', 'u.lastname', 'u.firstname', 'u.username', 'u.email', 's.c_id', 's.session_id')
            ->from($session_course_user, 's')
            ->innerJoin('s', $user, 'u', 'u.id = s.user_id')
            ->where('s.c_id = :courseId')
            ->andWhere('s.status = :status')
            ->setParameter('courseId', $courseRealId)
            ->setParameter('status', Session::STUDENT)
        ;
        //TODO, fix create report without session
        if (!empty($sessionId)) {
            $usersQuery->andWhere('s.session_id = :sessionId')->setParameter('sessionId', $sessionId);
        }
        self::applyGridReportOptions($usersQuery, (array) $options, self::GRID_REPORT_USER_COLUMNS, self::GRID_REPORT_USER_COLUMNS, 'username');

        $users = [];
        $table = [];
        foreach ($usersQuery->executeQuery()->fetchAllAssociative() as $user) {
            $users[$user['user_id']] = $user;
        }

        // Lessons: the learning paths linked to the course, counted per session (see countCourseResources()).
        $session = $sessionId > 0 ? api_get_session_entity($sessionId) : null;
        $exercises = [];
        if (null !== $courseEntity) {
            $exercises = Container::getQuizRepository()->findAllByCourse($courseEntity, $session)->getQuery()->getResult();
        }
        $exercises_total = count($exercises);

        // Assignments: the root publications of the course (or of the session), not the deleted ones.
        $assignments_total = self::countCourseResources(
            CStudentPublication::class,
            $courseRealId,
            $sessionId,
            $getAllSessions,
            ["r.filetype = 'folder'", 'r.active IN (0, 1)']
        );

        // Wiki: distinct pages.
        $wikiTotalQuery = $connection->createQueryBuilder()
            ->select('COUNT(DISTINCT page_id)')
            ->from($wiki)
            ->where('c_id = :courseId')
            ->setParameter('courseId', $courseRealId);
        if (!$getAllSessions) {
            $wikiTotalQuery->andWhere('session_id = :sessionId')->setParameter('sessionId', $sessionId);
        }
        $wiki_total = (int) $wikiTotalQuery->executeQuery()->fetchOne();

        /**
         * Surveys.
         */
        $survey_user_list = [];
        // Not SurveyManager::get_surveys(): it lists the surveys of the current course context, not of this course.
        $survey_list = [];
        if (null !== $courseEntity) {
            $survey_list = Container::getSurveyRepository()
                ->getResourcesByCourse($courseEntity, $session, null, null, true, true)
                ->getQuery()
                ->getResult();
        }

        $surveys_total = count($survey_list);
        foreach ($survey_list as $survey) {
            $user_list = SurveyManager::get_people_who_filled_survey(
                $survey->getIid(),
                false,
                $course['real_id']
            );
            foreach ($user_list as $user_id) {
                isset($survey_user_list[$user_id]) ? $survey_user_list[$user_id]++ : $survey_user_list[$user_id] = 1;
            }
        }

        /**
         * Forums.
         */
        $forums_total = CourseManager::getCountForum(
            $course['real_id'],
            $sessionId,
            $getAllSessions
        );

        $wikiQuery = [
            'cid' => (int) $course['real_id'],
            'report' => 'statistics',
        ];
        if ($sessionId > 0) {
            $wikiQuery['sid'] = $sessionId;
        }
        $linkWiki = '%s';
        if ($wikiNodeId > 0) {
            $linkWiki = '<a href="'.api_get_path(WEB_PATH).'resources/wiki/'.$wikiNodeId.'/reports?'.
                http_build_query($wikiQuery).'"> %s </a>';
        }

        //process table info
        foreach ($users as $user) {
            // The session the learner is subscribed in: the requested one, or each own one in the all-sessions report.
            $userId = (int) $user['user_id'];
            $userSessionId = (int) $user['session_id'];
            $userSession = $userSessionId > 0 ? api_get_session_entity($userSessionId) : null;
            $userEntity = Database::getManager()->getRepository(User::class)->find($userId);

            //Course description
            $courseDescriptionVisits = (int) $connection->createQueryBuilder()
                ->select('COUNT(*)')
                ->from($table_stats_access)
                ->where("access_tool = 'course_description'")
                ->andWhere('c_id = :courseId')
                ->andWhere('session_id = :sessionId')
                ->andWhere('access_user_id = :userId')
                ->setParameter('courseId', $courseRealId)
                ->setParameter('sessionId', $userSessionId)
                ->setParameter('userId', $userId)
                ->executeQuery()
                ->fetchOne();
            $course_description_progress = ($courseDescriptionVisits > 0) ? 100 : 0;

            // The learning paths of the session of the learner, or the ones of the base course when it has none.
            $lessons_total = self::countCourseResources(CLp::class, $courseRealId, $userSessionId, false);
            if (0 === $lessons_total && $userSessionId > 0) {
                $lessons_total = self::countCourseResources(CLp::class, $courseRealId, 0, false);
            }

            //Lessons
            //TODO: Lessons done and left is calculated by progress per item in lesson,
            // maybe we should calculate it only per completed lesson?
            $lessons_progress = null !== $courseEntity
                ? Tracking::get_avg_student_progress($userId, $courseEntity, [], $userSession)
                : false;
            // No learning path to follow: no progress.
            if (false === $lessons_progress) {
                $lessons_progress = 0;
            }
            $lessons_done = ($lessons_progress * $lessons_total) / 100;
            $lessons_left = $lessons_total - $lessons_done;

            // Exercises
            $exercises_progress = str_replace(
                '%',
                '',
                Tracking::get_exercise_student_progress(
                    $exercises,
                    $userId,
                    $courseRealId,
                    $userSessionId
                )
            );
            $exercises_done = round(($exercises_progress * $exercises_total) / 100);
            $exercises_left = $exercises_total - $exercises_done;

            //Assignments
            $assignments_done = (null !== $userEntity && null !== $courseEntity)
                ? Container::getStudentPublicationRepository()->countUserPublications(
                    $userEntity,
                    $courseEntity,
                    $userSession
                )
                : 0;
            $assignments_left = $assignments_total - $assignments_done;
            if (!empty($assignments_total)) {
                $assignments_progress = round((($assignments_done * 100) / $assignments_total), 2);
            } else {
                $assignments_progress = 0;
            }

            // Wiki
            // total revisions per user
            $wiki_revisions = (int) $connection->createQueryBuilder()
                ->select('COUNT(*)')
                ->from($wiki)
                ->where('c_id = :courseId')
                ->andWhere('session_id = :sessionId')
                ->andWhere('user_id = :userId')
                ->setParameter('courseId', $courseRealId)
                ->setParameter('sessionId', $userSessionId)
                ->setParameter('userId', $userId)
                ->executeQuery()
                ->fetchOne();
            //count visited wiki pages
            $wiki_read = (int) $connection->createQueryBuilder()
                ->select('COUNT(DISTINCT default_value)')
                ->from($table_stats_default)
                ->where('default_user_id = :userId')
                ->andWhere("default_event_type = 'wiki_page_view'")
                ->andWhere("default_value_type = 'wiki_page_id'")
                ->andWhere('c_id = :courseId')
                ->setParameter('userId', $userId)
                ->setParameter('courseId', $courseRealId)
                ->executeQuery()
                ->fetchOne();
            $wiki_unread = $wiki_total - $wiki_read;
            if (!empty($wiki_total)) {
                $wiki_progress = round((($wiki_read * 100) / $wiki_total), 2);
            } else {
                $wiki_progress = 0;
            }

            // Surveys
            $surveys_done = $survey_user_list[$userId] ?? 0;
            $surveys_left = $surveys_total - $surveys_done;
            if (!empty($surveys_total)) {
                $surveys_progress = round((($surveys_done * 100) / $surveys_total), 2);
            } else {
                $surveys_progress = 0;
            }

            //Forums
            $forums_done = CourseManager::getCountForumPerUser(
                $userId,
                $courseRealId,
                $userSessionId
            );
            $forums_left = $forums_total - $forums_done;
            if (!empty($forums_total)) {
                $forums_progress = round((($forums_done * 100) / $forums_total), 2);
            } else {
                $forums_progress = 0;
            }

            // Overall Total
            $overall_total = ($course_description_progress + $exercises_progress + $forums_progress + $assignments_progress + $wiki_progress + $surveys_progress) / 6;

            $link = '<a href="/reporting/learners/'.$userId.'/courses/'.(int) $course['real_id'].'?'.http_build_query([
                'sid' => (int) $sessionId,
            ]).'"> %s </a>';
            $linkForum = '<a href="'.getForumToolUrl((int) $course['real_id'], (int) $sessionId).'"> %s </a>';
            $linkWork = '<a href="'.api_get_path(WEB_CODE_PATH).'work/work.php?cid='.$course['real_id'].'&sid='.$sessionId.'"> %s </a>';
            // The survey tool lives at /resources/survey/{courseResourceNodeId}/; the legacy
            // list it used to point at links on to survey/reporting.php, which now denies
            // access. Without a resource node there is nothing to link to, so plain text.
            $surveyNodeId = (int) (api_get_course_entity((int) $course['real_id'])?->getResourceNode()?->getId() ?? 0);
            $linkSurvey = $surveyNodeId > 0
                ? '<a href="'.api_get_path(WEB_PATH).'resources/survey/'.$surveyNodeId.'/?'.http_build_query(
                    ['cid' => (int) $course['real_id'], 'sid' => (int) $sessionId, 'gid' => 0]
                ).'"> %s </a>'
                : ' %s ';

            $table[] = [
                'lastname' => $user['lastname'],
                'firstname' => $user['firstname'],
                'username' => $user['username'],
                //'profile'   => '',
                'total' => round($overall_total, 2).'%',
                'courses' => sprintf($link, $course_description_progress.'%'),
                'lessons' => sprintf($link, $lessons_progress.'%'),
                'exercises' => sprintf($link, $exercises_progress.'%'),
                'forums' => sprintf($link, $forums_progress.'%'),
                'homeworks' => sprintf($link, $assignments_progress.'%'),
                'wikis' => sprintf($link, $wiki_progress.'%'),
                'surveys' => sprintf($link, $surveys_progress.'%'),
                //course description
                'course_description_progress' => $course_description_progress.'%',
                //lessons
                'lessons_total' => sprintf($link, $lessons_total),
                'lessons_done' => sprintf($link, $lessons_done),
                'lessons_left' => sprintf($link, $lessons_left),
                'lessons_progress' => sprintf($link, $lessons_progress.'%'),
                //exercises
                'exercises_total' => sprintf($link, $exercises_total),
                'exercises_done' => sprintf($link, $exercises_done),
                'exercises_left' => sprintf($link, $exercises_left),
                'exercises_progress' => sprintf($link, $exercises_progress.'%'),
                //forums
                'forums_total' => sprintf($linkForum, $forums_total),
                'forums_done' => sprintf($linkForum, $forums_done),
                'forums_left' => sprintf($linkForum, $forums_left),
                'forums_progress' => sprintf($linkForum, $forums_progress.'%'),
                //assignments
                'assignments_total' => sprintf($linkWork, $assignments_total),
                'assignments_done' => sprintf($linkWork, $assignments_done),
                'assignments_left' => sprintf($linkWork, $assignments_left),
                'assignments_progress' => sprintf($linkWork, $assignments_progress.'%'),
                //wiki
                'wiki_total' => sprintf($linkWiki, $wiki_total),
                'wiki_revisions' => sprintf($linkWiki, $wiki_revisions),
                'wiki_read' => sprintf($linkWiki, $wiki_read),
                'wiki_unread' => sprintf($linkWiki, $wiki_unread),
                'wiki_progress' => sprintf($linkWiki, $wiki_progress.'%'),
                //survey
                'surveys_total' => sprintf($linkSurvey, $surveys_total),
                'surveys_done' => sprintf($linkSurvey, $surveys_done),
                'surveys_left' => sprintf($linkSurvey, $surveys_left),
                'surveys_progress' => sprintf($linkSurvey, $surveys_progress.'%'),
            ];
        }

        return $table;
    }

    /**
     * Counts the course resources (learning paths, assignments...) that the resource links attach to a course:
     * to its base content (session 0), to one session, or to any of them.
     *
     * @param class-string $entityClass
     * @param string[]     $conditions  extra DQL conditions on the resource, whose alias is "r"
     */
    private static function countCourseResources(
        string $entityClass,
        int $courseId,
        int $sessionId,
        bool $getAllSessions,
        array $conditions = []
    ): int {
        $queryBuilder = Database::getManager()->createQueryBuilder()
            ->select('COUNT(DISTINCT r.iid)')
            ->from($entityClass, 'r')
            ->innerJoin('r.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->where('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->setParameter('courseId', $courseId);
        foreach ($conditions as $condition) {
            $queryBuilder->andWhere($condition);
        }
        if (!$getAllSessions) {
            if ($sessionId > 0) {
                $queryBuilder->andWhere('IDENTITY(links.session) = :sessionId')->setParameter('sessionId', $sessionId);
            } else {
                $queryBuilder->andWhere('links.session IS NULL');
            }
        }

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * Get the ip, total of clicks, login date and time logged in for all user, in one session.
     *
     * @todo track_e_course_access table should have ip so we dont have to look for it in track_e_login
     *
     * @author César Perales <cesar.perales@beeznest.com>, Beeznest Team
     *
     * @version 1.9.6
     */
    public static function get_user_data_access_tracking_overview(
        $sessionId,
        $courseId,
        $studentId = 0,
        $profile = '',
        $date_from = '',
        $date_to = '',
        $options = []
    ) {
        $sessionId = (int) $sessionId;
        $courseId = (int) $courseId;
        $studentId = (int) $studentId;
        $profile = (int) $profile;

        // database table definition
        $user = Database::get_main_table(TABLE_MAIN_USER);
        $course = Database::get_main_table(TABLE_MAIN_COURSE);
        $track_e_login = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LOGIN);
        $track_e_course_access = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $sessionTable = Database::get_main_table(TABLE_MAIN_SESSION);
        $connection = Database::getManager()->getConnection();

        global $export_csv;
        if ($export_csv) {
            $is_western_name_order = api_is_western_name_order(PERSON_NAME_DATA_EXPORT);
        } else {
            $is_western_name_order = api_is_western_name_order();
        }

        $accessQuery = $connection->createQueryBuilder()
            ->select('a.login_course_date', 'u.username')
            ->from($track_e_course_access, 'a')
            ->innerJoin('a', $user, 'u', 'a.user_id = u.id')
            ->innerJoin('a', $course, 'c', 'a.c_id = c.id')
        ;
        //TODO add course name
        if ($is_western_name_order) {
            $accessQuery->addSelect('u.firstname', 'u.lastname');
        } else {
            $accessQuery->addSelect('u.lastname', 'u.firstname');
        }
        $accessQuery->addSelect('a.logout_course_date', 'a.counter', 'c.title', 'c.code', 'u.id AS user_id', 'a.session_id');
        if (!empty($sessionId)) {
            $accessQuery->andWhere('a.session_id = :sessionId')->setParameter('sessionId', $sessionId);
        }
        if (!empty($courseId)) {
            $accessQuery->andWhere('c.id = :courseId')->setParameter('courseId', $courseId);
        }
        if (!empty($studentId)) {
            $accessQuery->andWhere('u.id = :studentId')->setParameter('studentId', $studentId);
        }
        if (!empty($profile)) {
            $accessQuery->andWhere('u.status = :profile')->setParameter('profile', $profile);
        }
        $dateFormat = '/^\d{4}-\d{2}-\d{2}$/';
        if (preg_match($dateFormat, (string) $date_from) && preg_match($dateFormat, (string) $date_to)) {
            $accessQuery
                ->andWhere('a.login_course_date >= :dateFrom AND a.login_course_date <= :dateTo')
                ->setParameter('dateFrom', $date_from.' 00:00:00')
                ->setParameter('dateTo', $date_to.' 23:59:59')
            ;
        }

        // The grid sorts by the names of its columns, which are not all columns of the query.
        $orderColumns = [
            'logindate' => 'a.login_course_date',
            'username' => 'u.username',
            'lastname' => 'u.lastname',
            'firstname' => 'u.firstname',
            'clicks' => 'a.counter',
        ];
        self::applyGridReportOptions($accessQuery, (array) $options, self::GRID_REPORT_USER_COLUMNS, $orderColumns, 'logindate');

        $data = $accessQuery->executeQuery()->fetchAllAssociative();

        $return = [];
        foreach ($data as $info) {
            $sessionTitle = $connection->createQueryBuilder()
                ->select('title')
                ->from($sessionTable)
                ->where('id = :sessionId')
                ->setParameter('sessionId', (int) $info['session_id'])
                ->executeQuery()
                ->fetchOne();

            // building array to display
            $return[] = [
                'user_id' => $info['user_id'],
                'logindate' => $info['login_course_date'],
                'username' => $info['username'],
                'firstname' => $info['firstname'],
                'lastname' => $info['lastname'],
                'clicks' => $info['counter'], //+ $clicks[$info['user_id']],
                'ip' => '',
                'timeLoggedIn' => gmdate("H:i:s", strtotime($info['logout_course_date']) - strtotime($info['login_course_date'])),
                'session' => false === $sessionTitle ? '' : $sessionTitle,
            ];
        }

        if ('true' === api_get_setting('tracking.hide_ip_address')) {
            return $return;
        }

        foreach ($return as $key => $info) {
            //Search for ip, we do less querys if we iterate the final array
            $ip = $connection->createQueryBuilder()
                ->select('user_ip')
                ->from($track_e_login)
                ->where('login_user_id = :userId')
                ->andWhere('login_date < :loginDate')
                ->andWhere(Tracking::getLoginAccessUrlCondition())
                ->orderBy('login_date', 'DESC')
                ->setMaxResults(1)
                ->setParameter('userId', (int) $info['user_id'])
                ->setParameter('loginDate', $info['logindate'])
                ->executeQuery()
                ->fetchOne();
            //if no ip founded, we search the closest higher ip
            if (empty($ip)) {
                $ip = $connection->createQueryBuilder()
                    ->select('user_ip')
                    ->from($track_e_login)
                    ->where('login_user_id = :userId')
                    ->andWhere('login_date > :loginDate')
                    ->andWhere(Tracking::getLoginAccessUrlCondition())
                    ->orderBy('login_date', 'ASC')
                    ->setMaxResults(1)
                    ->setParameter('userId', (int) $info['user_id'])
                    ->setParameter('loginDate', $info['logindate'])
                    ->executeQuery()
                    ->fetchOne();
            }
            //add ip to final array
            $return[$key]['ip'] = false === $ip ? '' : $ip;
        }

        return $return;
    }

    /**
     * Creates a new course code based in given code.
     *
     * @param string $session_name
     *                             <code>
     *                             $wanted_code = 'curse' if there are in the DB codes like curse1 curse2 the function will return: course3
     *                             if the course code doest not exist in the DB the same course code will be returned
     *                             </code>
     *
     * @return string wanted unused code
     */
    public static function generateNextSessionName($session_name)
    {
        $session_name_ok = !self::sessionNameExists($session_name);
        if (!$session_name_ok) {
            $session_name = (string) $session_name;
            $count = (int) Container::getEntityManager()->createQueryBuilder()
                ->select('COUNT(s.id)')
                ->from(Session::class, 's')
                ->where('s.title LIKE :prefix')
                ->setParameter('prefix', $session_name.'%')
                ->getQuery()
                ->getSingleScalarResult();
            $count++;
            $session_name = $session_name.'_'.$count;
            $result = self::sessionNameExists($session_name);
            if (!$result) {
                return $session_name;
            }

            return false;
        }

        return $session_name;
    }

    /**
     * Edit a session.
     *
     * @author Carlos Vargas from existing code
     *
     * @param int    $id                           Session primary key
     * @param string $name
     * @param string $startDate
     * @param string $endDate
     * @param string $displayStartDate
     * @param string $displayEndDate
     * @param string $coachStartDate
     * @param string $coachEndDate
     * @param array  $coachesId
     * @param int    $sessionCategoryId
     * @param int    $visibility
     * @param string $description
     * @param int    $showDescription
     * @param int    $duration
     * @param array  $extraFields
     * @param int    $sessionAdminId
     * @param bool   $sendSubscriptionNotification Optional. Whether send a mail notification to users being subscribed
     * @param int    $status
     *
     * @return mixed
     */
    public static function edit_session(
        $id,
        $name,
        $startDate,
        $endDate,
        $displayStartDate,
        $displayEndDate,
        $coachStartDate,
        $coachEndDate,
        $coachesId,
        $sessionCategoryId,
        $visibility,
        $description = null,
        $showDescription = 0,
        $duration = 0,
        $extraFields = [],
        $sessionAdminId = 0,
        $sendSubscriptionNotification = false,
        $status = 0,
        $notifyBoss = 0,
        $parentId = 0,
        $daysBeforeFinishingForReinscription = null,
        $daysBeforeFinishingToCreateNewRepetition = null,
        $lastRepetition = false,
        $validityInDays = null
    ) {
        $id = (int) $id;
        $status = (int) $status;
        $coachesId = array_map(fn($id) => (int) $id, $coachesId);
        $sessionCategoryId = (int) $sessionCategoryId;
        $visibility = (int) $visibility;
        $duration = (int) $duration;

        $em = Database::getManager();

        if (empty($name)) {
            Display::addFlash(
                Display::return_message(get_lang('A name is required for the session'), 'warning')
            );

            return false;
        } elseif (!empty($startDate) &&
            !api_is_valid_date($startDate, 'Y-m-d H:i') &&
            !api_is_valid_date($startDate, 'Y-m-d H:i:s')
        ) {
            Display::addFlash(
                Display::return_message(get_lang('Invalid start date was given.'), 'warning')
            );

            return false;
        } elseif (!empty($endDate) &&
            !api_is_valid_date($endDate, 'Y-m-d H:i') &&
            !api_is_valid_date($endDate, 'Y-m-d H:i:s')
        ) {
            Display::addFlash(
                Display::return_message(get_lang('Invalid end date was given.'), 'warning')
            );

            return false;
        } elseif (!empty($startDate) && !empty($endDate) && $startDate >= $endDate) {
            Display::addFlash(
                Display::return_message(get_lang('The first date should be before the end date'), 'warning')
            );

            return false;
        } else {
            $sessionInfo = self::get_session_by_name($name);
            $exists = false;
            if (!empty($sessionInfo) && (int) $sessionInfo['id'] !== $id) {
                $exists = true;
            }

            if ($exists) {
                Display::addFlash(
                    Display::return_message(get_lang('Session title already exists'), 'warning')
                );

                return false;
            } else {
                $sessionEntity = api_get_session_entity($id);
                $sessionEntity
                    ->setTitle($name)
                    ->setDuration($duration)
                    ->setDescription($description)
                    ->setShowDescription(1 === $showDescription)
                    ->setVisibility($visibility)
                    ->setSendSubscriptionNotification((bool) $sendSubscriptionNotification)
                    ->setNotifyBoss((bool) $notifyBoss)
                    ->setParentId($parentId)
                    ->setDaysToReinscription((int) $daysBeforeFinishingForReinscription)
                    ->setLastRepetition($lastRepetition)
                    ->setDaysToNewRepetition((int) $daysBeforeFinishingToCreateNewRepetition)
                    ->setValidityInDays((int) $validityInDays)
                    ->setAccessStartDate(null)
                    ->setAccessStartDate(null)
                    ->setDisplayStartDate(null)
                    ->setDisplayEndDate(null)
                    ->setCoachAccessStartDate(null)
                    ->setCoachAccessEndDate(null)
                ;

                if ($parentId) {
                    $sessionEntity->setParentId($parentId);
                } else {
                    $sessionEntity->setParentId(null);
                }

                $sessionEntity->setDaysToReinscription('' !== (string) $daysBeforeFinishingForReinscription ? (int) $daysBeforeFinishingForReinscription : null);
                $sessionEntity->setLastRepetition($lastRepetition);
                $sessionEntity->setDaysToNewRepetition('' !== (string) $daysBeforeFinishingToCreateNewRepetition ? (int) $daysBeforeFinishingToCreateNewRepetition : null);

                $newGeneralCoaches = array_map(
                    fn($coachId) => api_get_user_entity($coachId),
                    $coachesId
                );
                $currentGeneralCoaches = $sessionEntity->getGeneralCoaches();

                foreach ($newGeneralCoaches as $generalCoach) {
                    if (!$sessionEntity->hasUserAsGeneralCoach($generalCoach)) {
                        $sessionEntity->addGeneralCoach($generalCoach);
                    }
                }

                foreach ($currentGeneralCoaches as $generalCoach) {
                    if (!in_array($generalCoach, $newGeneralCoaches, true)) {
                        $sessionEntity->removeGeneralCoach($generalCoach);
                    }
                }

                if (!empty($sessionAdminId)) {
                    $sessionEntity->addSessionAdmin(api_get_user_entity($sessionAdminId));
                }

                if (!empty($startDate)) {
                    $sessionEntity->setAccessStartDate(
                        api_get_utc_datetime($startDate, true, true),
                        true
                    );
                }

                if (!empty($endDate)) {
                    $sessionEntity->setAccessEndDate(
                        api_get_utc_datetime($endDate, true, true),
                        true
                    );
                }

                if (!empty($displayStartDate)) {
                    $sessionEntity->setDisplayStartDate(api_get_utc_datetime($displayStartDate, true, true));
                }

                if (!empty($displayEndDate)) {
                    $sessionEntity->setDisplayEndDate(api_get_utc_datetime($displayEndDate, true, true));
                }

                if (!empty($coachStartDate)) {
                    $sessionEntity->setCoachAccessStartDate(
                        api_get_utc_datetime($coachStartDate, true, true),
                        true,
                        true
                    );
                }

                if (!empty($coachEndDate)) {
                    $sessionEntity->setCoachAccessEndDate(
                        api_get_utc_datetime($coachEndDate, true, true),
                        true,
                        true
                    );
                }

                if (!empty($sessionCategoryId)) {
                    $category = $em->getRepository(SessionCategory::class)->find($sessionCategoryId);
                    $sessionEntity->setCategory($category);
                } else {
                    $sessionEntity->setCategory(null);
                }
                $sessionEntity->setStatus($status);

                $em->flush();

                if (!empty($extraFields)) {
                    $extraFields['item_id'] = $id;
                    $sessionFieldValue = new ExtraFieldValue('session');
                    $sessionFieldValue->saveFieldValues($extraFields);
                }

                return $id;
            }
        }
    }

    /**
     * Delete session.
     *
     * @author Carlos Vargas  from existing code
     *
     * @param array|int $idChecked a session id, or an array of session ids to delete
     * @param bool  $fromWs    optional, true if the function is called
     *                          by a webservice, false otherwise
     *
     * @return bool
     * */
    public static function delete($idChecked, $fromWs = false)
    {
        $sessionId = null;
        if (is_array($idChecked)) {
            foreach ($idChecked as $sessionId) {
                self::delete($sessionId);
            }
        } else {
            $sessionId = (int) $idChecked;
        }

        if (empty($sessionId)) {
            return false;
        }

        $tblSessionRelCourse = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
        $tblSessionRelCourseRelUser = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $tblSessionRelUser = Database::get_main_table(TABLE_MAIN_SESSION_USER);
        $tblUrlSession = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_SESSION);
        $userGroupSessionTable = Database::get_main_table(TABLE_USERGROUP_REL_SESSION);
        $trackCourseAccess = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $trackAccess = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ACCESS);

        $ticket = Database::get_main_table(TABLE_TICKET_TICKET);
        $em = Database::getManager();
        $userId = api_get_user_id();
        $user = api_get_user_entity();

        $repo = Container::getSequenceResourceRepository();
        $sequenceResource = $repo->findRequirementForResource(
            $sessionId,
            SequenceResource::SESSION_TYPE
        );

        $sessionEntity = api_get_session_entity($sessionId);
        if (null === $sessionEntity) {
            return false;
        }

        if ($sequenceResource) {
            Display::addFlash(
                Display::return_message(
                    get_lang('There is a sequence resource linked to this session. You must delete this link first.'),
                    'error'
                )
            );

            return false;
        }

        // The caller must be allowed to manage this very session (platform admin, session admin of the session or
        // with the manage-all setting, general coach when teachers may create sessions). The check used to be
        // inverted: it only ran for the users allowed to manage the session and let the others delete it.
        if (!$fromWs && !self::cantEditSession($sessionEntity)) {
            api_not_allowed(true);
        }

        Container::getEventDispatcher()->dispatch(
            new SessionDeletedEvent(['session' => $sessionEntity], AbstractEvent::TYPE_PRE),
            Events::SESSION_DELETED
        );

        // Delete Picture Session
        SessionManager::deleteAsset($sessionId);

        $sessionName = $sessionEntity->getTitle();
        $em->remove($sessionEntity);
        $em->flush();

        // Delete explicitly from tables not directly related to 'session'
        $tables = [
            'track_e_lastaccess',
            'track_e_default',
            'track_e_exercise_confirmation',
            'track_e_links',
            'track_e_online',
            'track_e_attempt_qualify',
            'track_e_access_complete',
            'track_e_uploads',
            'c_dropbox_file',
            'c_forum_thread_qualify_log',
            'c_dropbox_post',
            'c_survey_answer',
            'c_wiki_mailcue',
            'c_dropbox_category',
            'skill_rel_item',
            'scheduled_announcements',
            'sequence_row_entity',
        ];

        foreach ($tables as $table) {
            Database::delete($table, ['session_id = ?' => $sessionId]);
        }

        // Delete other related tables
        Database::delete($userGroupSessionTable, ['session_id = ?' => $sessionId]);
        Database::delete($tblSessionRelCourse, ['session_id = ?' => $sessionId]);
        Database::delete($tblSessionRelCourseRelUser, ['session_id = ?' => $sessionId]);
        Database::delete($tblSessionRelUser, ['session_id = ?' => $sessionId]);
        Database::delete($tblUrlSession, ['session_id = ?' => $sessionId]);
        Database::delete($trackCourseAccess, ['session_id = ?' => $sessionId]);
        Database::delete($trackAccess, ['session_id = ?' => $sessionId]);
        Database::update($ticket, ['session_id' => null], ['session_id = ?' => $sessionId]);

        $extraFieldValue = new ExtraFieldValue('session');
        $extraFieldValue->deleteValuesByItem($sessionId);

        $repo->deleteSequenceResource($sessionId, SequenceResource::SESSION_TYPE);

        // Add event to system log
        Event::addEvent(
            LOG_SESSION_DELETE,
            LOG_SESSION_ID,
            $sessionName.' - id:'.$sessionId,
            api_get_utc_datetime(),
            $userId
        );

        return true;
    }

    /**
     * @param int $id promotion id
     *
     * @return bool
     */
    public static function clear_session_ref_promotion(int $promotionId): bool
    {
        if ($promotionId <= 0) {
            return false;
        }

        $sessionTable = Database::get_main_table(TABLE_MAIN_SESSION);

        return (bool) Database::update(
            $sessionTable,
            ['promotion_id' => null],
            ['promotion_id = ?' => $promotionId]
        );
    }

    /**
     * Subscribes students to the given session and optionally (default)
     * unsubscribes previous users.
     *
     * @author Carlos Vargas from existing code
     * @author Julio Montoya. Cleaning code.
     *
     * @param int      $sessionId
     * @param array    $userList
     * @param int|null $session_visibility null falls back to the session's own visibility
     * @param bool     $empty_users
     * @param bool     $registerUsersToAllCourses
     *
     * @return bool
     */
    public static function subscribeUsersToSession(
        $sessionId,
        $userList,
        $session_visibility = SESSION_VISIBLE_READ_ONLY,
        $empty_users = true,
        $registerUsersToAllCourses = true
    ) {
        $sessionId = (int) $sessionId;

        if (empty($sessionId)) {
            return false;
        }

        foreach ($userList as $intUser) {
            if ($intUser != strval(intval($intUser))) {
                return false;
            }
        }

        $tbl_session_rel_user = Database::get_main_table(TABLE_MAIN_SESSION_USER);

        $session = api_get_session_entity($sessionId);

        // from function parameter
        if (empty($session_visibility)) {
            $session_visibility = $session->getVisibility();
            //default status loaded if empty
            // by default readonly 1
            if (empty($session_visibility)) {
                $session_visibility = SESSION_VISIBLE_READ_ONLY;
            }
        } elseif (!in_array($session_visibility, [SESSION_VISIBLE_READ_ONLY, SESSION_VISIBLE, SESSION_INVISIBLE])) {
            $session_visibility = SESSION_VISIBLE_READ_ONLY;
        }

        $connection = Container::getEntityManager()->getConnection();

        $course_list = array_column(
            $connection->createQueryBuilder()
                ->select('c_id')
                ->from('session_rel_course')
                ->where('session_id = :sessionId')
                ->setParameter('sessionId', $sessionId)
                ->executeQuery()
                ->fetchAllAssociative(),
            'c_id'
        );

        if ($session->getSendSubscriptionNotification() && is_array($userList)) {
            $showUsername = 'true' === api_get_setting(
                    'session.email_template_subscription_to_session_confirmation_username'
                );
            $showLostPasswordLink = 'true' === api_get_setting(
                    'session.email_template_subscription_to_session_confirmation_lost_password'
                );
            $lostPasswordUrl = api_get_path(WEB_CODE_PATH).'auth/lostPassword.php';

            foreach ($userList as $user_id) {
                $tplSubject = new Template(
                    null,
                    false,
                    false,
                    false,
                    false,
                    false
                );
                $subject = '';
                $mailTemplateManagerSubject = new MailTemplateManager();
                $subjectTemplateText = $mailTemplateManagerSubject->getTemplateByType(
                    'subject_subscription_to_session_confirmation.html.twig'
                );
                if (!empty($subjectTemplateText)) {
                    // Stored mail templates are admin-edited and therefore untrusted: render
                    // them through a sandboxed Twig environment instead of compiling the raw
                    // string with the full application Twig (which would allow SSTI → RCE).
                    $subject = MailTemplateManager::renderSandboxedTemplate($subjectTemplateText, $tplSubject->params);
                }
                if (empty($subject)) {
                    $layoutSubject = $tplSubject->get_template(
                        'mail/subject_subscription_to_session_confirmation.tpl'
                    );
                    $subject = $tplSubject->fetch($layoutSubject);
                }

                $user_info = api_get_user_info($user_id);

                $username = $user_info['username'] ?? $user_info['user_name'] ?? '';

                $tplContent = new Template(
                    null,
                    false,
                    false,
                    false,
                    false,
                    false
                );

                // Variables for default template.
                $tplContent->assign('complete_name', stripslashes($user_info['complete_name']));
                $tplContent->assign('session_name', $session->getTitle());
                $tplContent->assign(
                    'session_coaches',
                    $session->getGeneralCoaches()->map(fn(User $coach) => UserManager::formatUserFullName($coach))
                );

                // Optional variables controlled by session settings.
                $tplContent->assign('show_username', $showUsername);
                $tplContent->assign('username', $username);
                $tplContent->assign('username_label', get_lang('Username'));
                $tplContent->assign('show_lost_password_link', $showLostPasswordLink);
                $tplContent->assign('lost_password_url', $lostPasswordUrl);
                $tplContent->assign('lost_password_link_label', get_lang('Recover your password'));

                $content = '';
                $mailTemplateManager = new MailTemplateManager();
                $templateText = $mailTemplateManager->getTemplateByType(
                    'content_subscription_to_session_confirmation.html.twig'
                );
                if (!empty($templateText)) {
                    // Stored mail templates are admin-edited and therefore untrusted: render
                    // them through a sandboxed Twig environment instead of compiling the raw
                    // string with the full application Twig (which would allow SSTI → RCE).
                    $content = MailTemplateManager::renderSandboxedTemplate($templateText, $tplContent->params);
                }
                if (empty($content)) {
                    $layoutContent = $tplContent->get_template(
                        'mail/content_subscription_to_session_confirmation.tpl'
                    );
                    $content = $tplContent->fetch($layoutContent);
                }

                // Send email.
                api_mail_html(
                    $user_info['complete_name'],
                    $user_info['mail'],
                    $subject,
                    $content
                );

                // Record message in system, without a second email.
                MessageManager::send_message_simple(
                    $user_id,
                    $subject,
                    $content,
                    api_get_user_id(),
                    false,
                    true,
                    sendEmailNotification: false
                );
            }
        }

        if ($session->getNotifyBoss()) {
            foreach ($userList as $user_id) {
                $studentBossList = UserManager::getStudentBossList($user_id);

                if (!empty($studentBossList)) {
                    $studentBossList = array_column($studentBossList, 'boss_id');
                    foreach ($studentBossList as $bossId) {
                        $boss = api_get_user_entity($bossId);
                        self::notifyBossOfInscription($boss, $session, $user_id);
                    }
                }
            }
        }

        if ($registerUsersToAllCourses) {
            foreach ($course_list as $courseId) {
                // for each course in the session
                $nbr_users = 0;
                $courseId = (int) $courseId;

                $existingUsers = array_column(
                    $connection->createQueryBuilder()
                        ->select('DISTINCT user_id')
                        ->from('session_rel_course_rel_user')
                        ->where('session_id = :sessionId')
                        ->andWhere('c_id = :courseId')
                        ->andWhere('status = :status')
                        ->setParameter('sessionId', $sessionId)
                        ->setParameter('courseId', $courseId)
                        ->setParameter('status', Session::STUDENT)
                        ->executeQuery()
                        ->fetchAllAssociative(),
                    'user_id'
                );

                // Delete existing users
                if ($empty_users) {
                    foreach ($existingUsers as $existing_user) {
                        if (!in_array($existing_user, $userList)) {
                            self::unSubscribeUserFromCourseSession($existing_user, $courseId, $sessionId);
                        }
                    }
                }

                $usersToSubscribeInCourse = array_filter(
                    $userList,
                    function ($userId) use ($existingUsers) {
                        return !in_array($userId, $existingUsers);
                    }
                );

                self::insertUsersInCourse(
                    $usersToSubscribeInCourse,
                    $courseId,
                    $sessionId,
                    ['visibility' => $session_visibility],
                    false
                );
            }
        }

        // Delete users from the session
        if (true === $empty_users) {
            $deleteQb = $connection->createQueryBuilder()
                ->delete('session_rel_user')
                ->where('session_id = :sessionId')
                ->andWhere('relation_type = :relationType')
                ->setParameter('sessionId', $sessionId)
                ->setParameter('relationType', Session::STUDENT);
            // Don't reset session_rel_user.registered_at of users that will be registered later anyways.
            if (!empty($userList)) {
                $deleteQb->andWhere('user_id NOT IN (:avoidDeleteThisUsers)')
                    ->setParameter('avoidDeleteThisUsers', array_map('intval', $userList), ArrayParameterType::INTEGER);
            }
            Event::addEvent(
                LOG_SESSION_DELETE_USER,
                LOG_USER_ID,
                'all',
                api_get_utc_datetime(),
                api_get_user_id(),
                null,
                $sessionId
            );
            $deleteQb->executeStatement();
        }

        // Insert missing users into session
        foreach ($userList as $enreg_user) {
            $isUserSubscribed = self::isUserSubscribedAsStudent($sessionId, $enreg_user);
            if (false === $isUserSubscribed) {
                $enreg_user = (int) $enreg_user;
                $sessionUserValues = [
                    'relation_type' => Session::STUDENT,
                    'session_id' => (int) $sessionId,
                    'user_id' => $enreg_user,
                    'duration' => 0,
                    'registered_at' => api_get_utc_datetime(),
                ];
                if (!($session->getDuration() > 0)) {
                    $sessionUserValues['access_start_date'] = null != ($accessStartDate = $session->getAccessStartDate())
                        ? $accessStartDate->format('Y-m-d H:i:s')
                        : null;
                    $sessionUserValues['access_end_date'] = null != ($accessEndDate = $session->getAccessEndDate())
                        ? $accessEndDate->format('Y-m-d H:i:s')
                        : null;
                }
                Database::insertIfAbsent('session_rel_user', $sessionUserValues, ['session_id', 'user_id', 'relation_type']);
                Event::addEvent(
                    LOG_SESSION_ADD_USER,
                    LOG_USER_ID,
                    $enreg_user,
                    api_get_utc_datetime(),
                    api_get_user_id(),
                    null,
                    $sessionId
                );
            }
        }

        // update number of users in the session
        $connection->createQueryBuilder()
            ->update('session')
            ->set('nbr_users', '(SELECT COUNT(user_id) FROM session_rel_user WHERE session_id = :sessionId)')
            ->where('id = :sessionId')
            ->setParameter('sessionId', $sessionId)
            ->executeStatement();

        return true;
    }

    /**
     * Sends a notification email to the student's boss when the student is enrolled in a session.
     *
     * @param User $boss The boss of the student to be notified.
     * @param Session $session The session the student has been enrolled in.
     * @param int $userId The ID of the student being enrolled.
     */
    public static function notifyBossOfInscription(User $boss, Session $session, int $userId): void
    {
        $tpl = Container::getTwig();

        $user_info = api_get_user_info($userId);

        $subject = $tpl->render(
            '@ChamiloCore/Mailer/Legacy/subject_subscription_to_boss_notification.html.twig',
            [
                'locale' => $boss->getLocale(),
                'boss_name' => $boss->getFullName(),
                'student_name' => $user_info['complete_name'],
                'session_name' => $session->getTitle(),
            ]
        );

        $content = $tpl->render(
            '@ChamiloCore/Mailer/Legacy/content_subscription_to_boss_notification.html.twig',
            [
                'locale' => $boss->getLocale(),
                'boss_name' => $boss->getFullName(),
                'student_name' => $user_info['complete_name'],
                'session_name' => $session->getTitle(),
            ]
        );

        // Send email
        api_mail_html(
            $boss->getFullName(),
            $boss->getEmail(),
            $subject,
            $content
        );

        // Record message in system, without a second email
        MessageManager::send_message_simple(
            $boss->getId(),
            $subject,
            $content,
            api_get_user_id(),
            false,
            true,
            sendEmailNotification: false
        );
    }

    /**
     * Returns user list of the current users subscribed in the course-session.
     *
     * @param int   $sessionId
     * @param array $courseInfo
     * @param int   $status
     *
     * @return array
     */
    public static function getUsersByCourseSession(
        $sessionId,
        $courseInfo,
        $status = null
    ) {
        $sessionId = (int) $sessionId;
        $courseId = (int) $courseInfo['real_id'];

        if (empty($sessionId) || empty($courseId)) {
            return [];
        }

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(scru.user) AS user_id')
            ->from(SessionRelCourseRelUser::class, 'scru')
            ->where('IDENTITY(scru.session) = :sessionId')
            ->andWhere('IDENTITY(scru.course) = :courseId')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId);

        if (isset($status)) {
            $qb->andWhere('scru.status = :status')
                ->setParameter('status', (int) $status);
        }

        return array_column($qb->getQuery()->getArrayResult(), 'user_id');
    }

    /**
     * Returns user list of the current users subscribed in the course-session.
     *
     * @param array $sessionList
     * @param array $courseList
     * @param int   $status
     * @param int   $start
     * @param int   $limit
     *
     * @return array
     */
    public static function getUsersByCourseAndSessionList(
        $sessionList,
        $courseList,
        $status = null,
        $start = null,
        $limit = null
    ) {
        if (empty($sessionList) || empty($courseList)) {
            return [];
        }

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(scru.user) AS user_id')
            ->from(SessionRelCourseRelUser::class, 'scru')
            ->where('IDENTITY(scru.session) IN (:sessionList)')
            ->andWhere('IDENTITY(scru.course) IN (:courseList)')
            ->setParameter('sessionList', array_map('intval', array_values($sessionList)))
            ->setParameter('courseList', array_map('intval', array_values($courseList)));

        if (isset($status)) {
            $qb->andWhere('scru.status = :status')
                ->setParameter('status', (int) $status);
        }

        $query = $qb->getQuery();
        if (!is_null($start) && !is_null($limit)) {
            $query->setFirstResult((int) $start)
                ->setMaxResults((int) $limit);
        }

        return array_column($query->getArrayResult(), 'user_id');
    }

    /**
     * Remove a list of users from a course-session.
     *
     * @param array     $userList
     * @param int       $sessionId
     * @param array|int $courseInfo Course information or course ID
     * @param int       $status
     * @param bool      $updateTotal
     *
     * @return bool
     */
    public static function removeUsersFromCourseSession(
        $userList,
        $sessionId,
        $courseInfo,
        $status = null,
        $updateTotal = true
    ) {
        $connection = Container::getEntityManager()->getConnection();
        $sessionId = (int) $sessionId;

        if (empty($sessionId) || empty($userList) || empty($courseInfo)) {
            return false;
        }

        $courseId = (int) (is_array($courseInfo) ? $courseInfo['real_id'] : $courseInfo);

        foreach ($userList as $userId) {
            $userId = (int) $userId;
            $deleteQb = $connection->createQueryBuilder()
                ->delete('session_rel_course_rel_user')
                ->where('session_id = :sessionId')
                ->andWhere('c_id = :courseId')
                ->andWhere('user_id = :userId')
                ->setParameter('sessionId', $sessionId)
                ->setParameter('courseId', $courseId)
                ->setParameter('userId', $userId);
            if (isset($status)) {
                $deleteQb->andWhere('status = :status')
                    ->setParameter('status', (int) $status);
            }
            $deleteQb->executeStatement();

            Event::addEvent(
                LOG_SESSION_DELETE_USER_COURSE,
                LOG_USER_ID,
                $userId,
                api_get_utc_datetime(),
                api_get_user_id(),
                $courseId,
                $sessionId
            );
        }

        if ($updateTotal) {
            // Count users in this session-course relation
            $userCount = (int) $connection->createQueryBuilder()
                ->select('COUNT(user_id) AS nbUsers')
                ->from('session_rel_course_rel_user')
                ->where('session_id = :sessionId')
                ->andWhere('c_id = :courseId')
                ->andWhere('status = :status')
                ->setParameter('sessionId', $sessionId)
                ->setParameter('courseId', $courseId)
                ->setParameter('status', Session::STUDENT)
                ->executeQuery()
                ->fetchOne();

            // update the session-course relation to add the users total
            $connection->createQueryBuilder()
                ->update('session_rel_course')
                ->set('nbr_users', ':userCount')
                ->where('session_id = :sessionId')
                ->andWhere('c_id = :courseId')
                ->setParameter('userCount', $userCount)
                ->setParameter('sessionId', $sessionId)
                ->setParameter('courseId', $courseId)
                ->executeStatement();
        }
    }

    /**
     * Subscribe users to a specific course inside a session.
     *
     * @param array|int $user_list
     * @param int       $session_id
     * @param string    $course_code
     * @param int       $session_visibility
     * @param bool      $removeUsersNotInList
     *
     * @return bool
     */
    public static function subscribe_users_to_session_course(
        $user_list,
        $session_id,
        $course_code,
        $session_visibility = SESSION_VISIBLE_READ_ONLY,
        $removeUsersNotInList = false
    ) {
        if (empty($session_id) || empty($course_code)) {
            return false;
        }

        $session_id = (int) $session_id;
        $session_visibility = (int) $session_visibility;
        $course_code = Database::escape_string($course_code);
        $courseInfo = api_get_course_info($course_code);

        if (empty($courseInfo) || empty($courseInfo['real_id'])) {
            return false;
        }

        $courseId = (int) $courseInfo['real_id'];

        if (!is_array($user_list)) {
            $user_list = [$user_list];
        }

        $user_list = array_values(array_unique(array_filter(array_map('intval', $user_list))));

        if ($removeUsersNotInList) {
            $currentUsers = self::getUsersByCourseSession($session_id, $courseInfo, 0);

            if (!empty($user_list)) {
                $userToDelete = array_diff($currentUsers, $user_list);
            } else {
                $userToDelete = $currentUsers;
            }

            if (!empty($userToDelete)) {
                self::removeUsersFromCourseSession(
                    $userToDelete,
                    $session_id,
                    $courseInfo,
                    0,
                    true
                );
            }
        }

        if (!empty($user_list)) {
            $subscriptionCheckEvent = new CourseUserSubscriptionCheckEvent(
                [
                    'course_id' => $courseId,
                    'user_ids' => $user_list,
                    'status' => STUDENT,
                    'session_id' => $session_id,
                ],
                AbstractEvent::TYPE_PRE
            );

            Container::getEventDispatcher()->dispatch(
                $subscriptionCheckEvent,
                Events::COURSE_USER_SUBSCRIPTION_CHECK
            );

            if (!$subscriptionCheckEvent->isAllowed()) {
                Display::addFlash(
                    Display::return_message(
                        $subscriptionCheckEvent->getMessage() ?: get_lang('Subscription not allowed'),
                        'warning'
                    )
                );

                return false;
            }
        }

        self::insertUsersInCourse(
            $user_list,
            $courseId,
            $session_id,
            ['visibility' => $session_visibility],
            true,
            true
        );

        return true;
    }

    private static function subscribeUsersToCourseForumNotifications(
        array $studentIds,
        int $courseId,
        int $sessionId
    ): void {
        $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds))));

        if (empty($studentIds) || empty($courseId) || empty($sessionId)) {
            return;
        }

        $courseInfo = api_get_course_info_by_id($courseId);

        if (empty($courseInfo)) {
            return;
        }

        $subscribe = (int) api_get_course_setting(
            'subscribe_users_to_forum_notifications',
            $courseInfo
        );

        if (1 !== $subscribe) {
            return;
        }

        $forums = self::getForumsForNotificationSubscription($courseId, $sessionId);

        if (empty($forums)) {
            return;
        }

        self::loadForumNotificationFunctions();

        foreach ($studentIds as $studentId) {
            $userInfo = api_get_user_info($studentId);

            if (empty($userInfo)) {
                continue;
            }

            foreach ($forums as $forum) {
                $forumId = self::getForumIdForNotificationSubscription($forum);

                if (empty($forumId)) {
                    continue;
                }

                set_notification('forum', $forumId, true, $userInfo, $courseInfo);
            }
        }
    }

    private static function getForumsForNotificationSubscription(int $courseId, int $sessionId): array
    {
        if (empty($courseId) || empty($sessionId)) {
            return [];
        }

        self::loadForumNotificationFunctions();

        $forumsById = [];

        foreach (get_forums($courseId, $sessionId) as $forum) {
            $forumId = self::getForumIdForNotificationSubscription($forum);

            if (empty($forumId)) {
                continue;
            }

            $forumsById[$forumId] = $forum;
        }

        $includeBaseCourseForums = 'true' === api_get_setting(
                'forum.subscribe_users_to_forum_notifications_also_in_base_course'
            );

        if ($includeBaseCourseForums) {
            foreach (get_forums($courseId, 0) as $forum) {
                $forumId = self::getForumIdForNotificationSubscription($forum);

                if (empty($forumId)) {
                    continue;
                }

                $forumsById[$forumId] = $forum;
            }
        }

        return array_values($forumsById);
    }

    private static function getForumIdForNotificationSubscription($forum): int
    {
        if (is_object($forum) && method_exists($forum, 'getIid')) {
            return (int) $forum->getIid();
        }

        if (is_array($forum)) {
            return (int) ($forum['iid'] ?? $forum['forum_id'] ?? 0);
        }

        return 0;
    }

    private static function loadForumNotificationFunctions(): void
    {
        if (function_exists('get_forums') && function_exists('set_notification')) {
            return;
        }

        require_once api_get_path(SYS_CODE_PATH).'forum/forumfunction.inc.php';
    }

    /**
     * Unsubscribe user from session.
     *
     * @param int Session id
     * @param int User id
     *
     * @return bool True in case of success, false in case of error
     */
    public static function unsubscribe_user_from_session($session_id, $user_id)
    {
        $session_id = (int) $session_id;
        $user_id = (int) $user_id;

        $connection = Container::getEntityManager()->getConnection();

        $removed = $connection->createQueryBuilder()
            ->delete('session_rel_user')
            ->where('session_id = :sessionId')
            ->andWhere('user_id = :userId')
            ->setParameter('sessionId', $session_id)
            ->setParameter('userId', $user_id)
            ->executeStatement();

        // Update number of users, only when a subscription was actually removed: the counter went negative when
        // this was called for a user who was not subscribed (for example when removing a class member from a class).
        if ($removed > 0) {
            $connection->createQueryBuilder()
                ->update('session')
                ->set('nbr_users', 'nbr_users - 1')
                ->where('id = :sessionId')
                ->setParameter('sessionId', $session_id)
                ->executeStatement();
        }

        Event::addEvent(
            LOG_SESSION_DELETE_USER,
            LOG_USER_ID,
            $user_id,
            api_get_utc_datetime(),
            api_get_user_id(),
            null,
            $session_id
        );

        // Get the list of courses related to this session
        $course_list = self::get_course_list_by_session_id($session_id);
        if (!empty($course_list)) {
            foreach ($course_list as $course) {
                self::unSubscribeUserFromCourseSession($user_id, $course['id'], $session_id);
            }
        }

        return true;
    }

    /**
     * @param int $user_id
     * @param int $courseId
     * @param int $session_id
     */
    public static function unSubscribeUserFromCourseSession($user_id, $courseId, $session_id)
    {
        $user_id = (int) $user_id;
        $courseId = (int) $courseId;
        $session_id = (int) $session_id;

        $connection = Container::getEntityManager()->getConnection();

        // Delete user from course
        $removed = $connection->createQueryBuilder()
            ->delete('session_rel_course_rel_user')
            ->where('session_id = :sessionId')
            ->andWhere('c_id = :courseId')
            ->andWhere('user_id = :userId')
            ->setParameter('sessionId', $session_id)
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $user_id)
            ->executeStatement();

        if ($removed) {
            // Update number of users in this relation
            $connection->createQueryBuilder()
                ->update('session_rel_course')
                ->set('nbr_users', 'nbr_users - 1')
                ->where('session_id = :sessionId')
                ->andWhere('c_id = :courseId')
                ->setParameter('sessionId', $session_id)
                ->setParameter('courseId', $courseId)
                ->executeStatement();
        }

        Event::addEvent(
            LOG_SESSION_DELETE_USER_COURSE,
            LOG_USER_ID,
            $user_id,
            api_get_utc_datetime(),
            api_get_user_id(),
            $courseId,
            $session_id
        );
    }

    /**
     * Subscribes courses to the given session and optionally (default)
     * unsubscribe previous users.
     *
     * @author Carlos Vargas from existing code
     *
     * @param int   $sessionId
     * @param array $courseList                     List of courses int ids
     * @param bool  $removeExistingCoursesWithUsers Whether to unsubscribe
     *                                              existing courses and users (true, default) or not (false)
     * @param bool  $copyEvaluation                 from base course to session course
     * @param bool  $copyCourseTeachersAsCoach
     * @param bool  $importAssignments
     *
     * @throws Exception
     *
     * @return bool False on failure, true otherwise
     * */
    public static function add_courses_to_session(
        $sessionId,
        $courseList,
        $removeExistingCoursesWithUsers = true,
        $copyEvaluation = false,
        $copyCourseTeachersAsCoach = false,
        $importAssignments = false
    ) {
        $sessionId = (int) $sessionId;

        if (empty($sessionId) || empty($courseList)) {
            return false;
        }

        $session = api_get_session_entity($sessionId);

        if (!$session) {
            return false;
        }
        $sessionVisibility = $session->getVisibility();

        $connection = Container::getEntityManager()->getConnection();

        // Get list of courses subscribed to this session
        $existingCourses = $connection->createQueryBuilder()
            ->select('c_id')
            ->from('session_rel_course')
            ->where('session_id = :sessionId')
            ->setParameter('sessionId', $sessionId)
            ->executeQuery()
            ->fetchAllAssociative();
        $nbr_courses = count($existingCourses);

        // Get list of users subscribed to this session
        $user_list = $connection->createQueryBuilder()
            ->select('user_id')
            ->from('session_rel_user')
            ->where('session_id = :sessionId')
            ->andWhere('relation_type = :relationType')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('relationType', Session::STUDENT)
            ->executeQuery()
            ->fetchAllAssociative();

        // Remove existing courses from the session.
        if (true === $removeExistingCoursesWithUsers && !empty($existingCourses)) {
            foreach ($existingCourses as $existingCourse) {
                if (!in_array($existingCourse['c_id'], $courseList)) {
                    foreach (['session_rel_course', 'session_rel_course_rel_user'] as $relationTable) {
                        $connection->createQueryBuilder()
                            ->delete($relationTable)
                            ->where('c_id = :courseId')
                            ->andWhere('session_id = :sessionId')
                            ->setParameter('courseId', (int) $existingCourse['c_id'])
                            ->setParameter('sessionId', $sessionId)
                            ->executeStatement();
                    }

                    Event::addEvent(
                        LOG_SESSION_DELETE_COURSE,
                        LOG_COURSE_ID,
                        $existingCourse['c_id'],
                        api_get_utc_datetime(),
                        api_get_user_id(),
                        $existingCourse['c_id'],
                        $sessionId
                    );

                    CourseManager::remove_course_ranking($existingCourse['c_id']);
                    $nbr_courses--;
                }
            }
        }

        // Pass through the courses list we want to add to the session
        foreach ($courseList as $courseId) {
            $courseInfo = api_get_course_info_by_id($courseId);

            // If course doesn't exist continue!
            if (empty($courseInfo)) {
                continue;
            }

            $exists = false;
            // check if the course we want to add is already subscribed
            foreach ($existingCourses as $existingCourse) {
                if ($courseId == $existingCourse['c_id']) {
                    $exists = true;
                }
            }

            if (!$exists) {
                $generateCertificate = false;
                if ($copyEvaluation || $importAssignments) {
                    $em = Container::getEntityManager();
                    $course = api_get_course_entity($courseId);
                    $duplicator = Container::$container->get(AssignmentSessionDuplicator::class);
                    $duplicator->assertAdministrativeCourseScope($course);

                    // Establish the course subscription before copying resources. A failed copy must
                    // not leave a partially imported course or gradebook in the session.
                    $em->wrapInTransaction(function () use ($em, $course, $session, $courseId, $sessionId, $courseInfo, $copyEvaluation, $importAssignments, $duplicator, $nbr_courses, &$generateCertificate) {
                        $relation = (new SessionRelCourse())->setCourse($course);
                        $session->addCourses($relation);
                        $em->persist($relation);
                        $em->flush();

                        if ($importAssignments) {
                            $duplicator->duplicateCourseAssignments($course, $session);
                        }

                        // Copy gradebook categories and links (from base course)
                        // to the new course session
                        if ($copyEvaluation) {
                            $cats = Category::load(null, null, $courseId, null, null, 0);
                            if (!empty($cats)) {
                                $sessionCategory = Category:: load(
                                    null,
                                    null,
                                    $courseId,
                                    null,
                                    null,
                                    $sessionId,
                                    null
                                );

                                // @todo remove commented code
                                if (empty($sessionCategory)) {
                                    // There is no category for this course+session, so create one
                                    $cat = new Category();
                                    $sessionName = $session->getTitle();
                                    $cat->set_name($courseInfo['code'].' - '.get_lang('Session').' '.$sessionName);
                                    $cat->set_session_id($sessionId);
                                    $cat->setCourseId($courseId);
                                    $cat->set_description(null);
                                    //$cat->set_user_id($stud_id);
                                    $cat->set_parent_id(0);
                                    $cat->set_weight(100);
                                    $cat->set_visible(0);
                                    $cat->set_certificate_min_score(75);
                                    $cat->setGenerateCertificates(1);
                                    $cat->setIsRequirement(1);
                                    $cat->add();
                                    $sessionGradeBookCategoryId = $cat->get_id();
                                } else {
                                    if (!empty($sessionCategory[0])) {
                                        $sessionGradeBookCategoryId = $sessionCategory[0]->get_id();
                                    }
                                }

                                $categoryIdList = [];
                                /** @var Category $cat */
                                foreach ($cats as $cat) {
                                    $categoryIdList[$cat->get_id()] = $cat->get_id();
                                }

                                $newCategoryIdList = [];
                                foreach ($cats as $cat) {
                                    $links = $cat->get_links(
                                        null,
                                        false,
                                        $courseId,
                                        $sessionId
                                    );

                                    //$cat->set_session_id($sessionId);
                                    //$oldCategoryId = $cat->get_id();
                                    //$newId = $cat->add();
                                    //$newCategoryIdList[$oldCategoryId] = $newId;
                                    //$parentId = $cat->get_parent_id();

                                    /*if (!empty($parentId)) {
                                        $newParentId = $newCategoryIdList[$parentId];
                                        $cat->set_parent_id($newParentId);
                                        $cat->save();
                                    }*/

                                    if (!empty($links)) {
                                        /** @var AbstractLink $link */
                                        foreach ($links as $link) {
                                            //$newCategoryId = $newCategoryIdList[$link->get_category_id()];
                                            if (LINK_STUDENTPUBLICATION === (int) $link->get_type()) {
                                                $originalAssignment = Container::getStudentPublicationRepository()->find($link->get_ref_id());
                                                if (!$originalAssignment instanceof CStudentPublication) {
                                                    throw new InvalidArgumentException('The gradebook assignment could not be found.');
                                                }
                                                $copy = $duplicator->getOrCreate($originalAssignment, $course, $session);
                                                $link->set_ref_id($copy->getIid());
                                            }
                                            $link->set_category_id($sessionGradeBookCategoryId);
                                            $link->add();
                                        }
                                    }

                                    $evaluationList = $cat->get_evaluations(
                                        null,
                                        false,
                                        $courseId,
                                        $sessionId
                                    );

                                    if (!empty($evaluationList)) {
                                        /** @var Evaluation $evaluation */
                                        foreach ($evaluationList as $evaluation) {
                                            //$evaluationId = $newCategoryIdList[$evaluation->get_category_id()];
                                            $evaluation->set_category_id($sessionGradeBookCategoryId);
                                            $evaluation->add();
                                        }
                                    }
                                }

                                $generateCertificate = true;
                            }
                        }
                        $session->setNbrCourses($nbr_courses + 1);
                    });
                } else {
                    // If the course isn't subscribed yet
                    $connection->createQueryBuilder()
                        ->insert('session_rel_course')
                        ->values([
                            'session_id' => ':sessionId',
                            'c_id' => ':courseId',
                            'nbr_users' => '0',
                            'position' => '0',
                        ])
                        ->setParameter('sessionId', $sessionId)
                        ->setParameter('courseId', (int) $courseId)
                        ->executeStatement();
                }

                Event::addEvent(
                    LOG_SESSION_ADD_COURSE,
                    LOG_COURSE_ID,
                    $courseId,
                    api_get_utc_datetime(),
                    api_get_user_id(),
                    $courseId,
                    $sessionId
                );

                // We add the current course in the existing courses array,
                // to avoid adding another time the current course
                $existingCourses[] = ['c_id' => $courseId];
                $nbr_courses++;

                // Subscribe all the users from the session to this course inside the session
                self::insertUsersInCourse(
                    array_column($user_list, 'user_id'),
                    $courseId,
                    $sessionId,
                    ['visibility' => $sessionVisibility],
                    false
                );

                if ($generateCertificate) {
                    DocumentManager::generateDefaultCertificate($courseInfo, true, $sessionId);
                }
            }

            if ($copyCourseTeachersAsCoach) {
                $teachers = CourseManager::get_teacher_list_from_course_code($courseInfo['code']);
                if (!empty($teachers)) {
                    foreach ($teachers as $teacher) {
                        self::updateCoaches(
                            $sessionId,
                            $courseId,
                            [$teacher['user_id']],
                            false
                        );
                    }
                }
            }
        }

        $connection->createQueryBuilder()
            ->update('session')
            ->set('nbr_courses', ':nbrCourses')
            ->where('id = :sessionId')
            ->setParameter('nbrCourses', $nbr_courses)
            ->setParameter('sessionId', $sessionId)
            ->executeStatement();

        return true;
    }

    /**
     * Unsubscribe course from a session.
     *
     * @param int $session_id
     * @param int $course_id
     *
     * @return bool True in case of success, false otherwise
     */
    public static function unsubscribe_course_from_session($session_id, $course_id)
    {
        $session_id = (int) $session_id;
        $course_id = (int) $course_id;

        if (empty($course_id) || empty($session_id)) {
            return false;
        }

        $connection = Container::getEntityManager()->getConnection();

        // Unsubscribe course.
        $nb_affected = $connection->createQueryBuilder()
            ->delete('session_rel_course')
            ->where('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->setParameter('courseId', $course_id)
            ->setParameter('sessionId', $session_id)
            ->executeStatement();

        $connection->createQueryBuilder()
            ->delete('session_rel_course_rel_user')
            ->where('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->setParameter('courseId', $course_id)
            ->setParameter('sessionId', $session_id)
            ->executeStatement();

        Event::addEvent(
            LOG_SESSION_DELETE_COURSE,
            LOG_COURSE_ID,
            $course_id,
            api_get_utc_datetime(),
            api_get_user_id(),
            $course_id,
            $session_id
        );

        if ($nb_affected > 0) {
            // Update number of courses in the session
            $connection->createQueryBuilder()
                ->update('session')
                ->set('nbr_courses', 'nbr_courses - :removed')
                ->where('id = :sessionId')
                ->setParameter('removed', (int) $nb_affected)
                ->setParameter('sessionId', $session_id)
                ->executeStatement();

            return true;
        }

        return false;
    }

    /**
     * Creates a new extra field for a given session.
     *
     * @param string $variable    Field's internal variable name
     * @param int    $fieldType   Field's type
     * @param string $displayText Field's language var name
     * @param string $default     Field's default value
     *
     * @return int new extra field id
     */
    public static function create_session_extra_field(
        $variable,
        $valueType,
        $displayText,
        $default = ''
    ) {
        $extraField = new ExtraFieldModel('session');
        $params = [
            'variable' => $variable,
            'value_type' => $valueType,
            'display_text' => $displayText,
            'default_value' => $default,
        ];

        return $extraField->save($params);
    }

    /**
     * Update an extra field value for a given session.
     *
     * @param int    $sessionId Session ID
     * @param string $variable  Field variable name
     * @param string $value     Optional. Default field value
     *
     * @return bool|int An integer when register a new extra field. And boolean when update the extrafield
     */
    public static function update_session_extra_field_value($sessionId, $variable, $value = '')
    {
        $extraFieldValue = new ExtraFieldValue('session');
        $params = [
            'item_id' => $sessionId,
            'variable' => $variable,
            'field_value' => $value,
        ];

        return $extraFieldValue->save($params);
    }

    /**
     * Checks the relationship between a session and a course.
     *
     * @param int $session_id
     * @param int $courseId
     *
     * @return bool returns TRUE if the session and the course are related, FALSE otherwise
     * */
    public static function relation_session_course_exist($session_id, $courseId)
    {
        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(src.id)')
            ->from(SessionRelCourse::class, 'src')
            ->where('IDENTITY(src.session) = :sessionId')
            ->andWhere('IDENTITY(src.course) = :courseId')
            ->setParameter('sessionId', (int) $session_id)
            ->setParameter('courseId', (int) $courseId)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Links a course to a session and subscribes users to it as students, then refreshes the student count of the
     * session-course. Idempotent: what is already there is left as it is (used by the session CSV import).
     *
     * @param int[] $userIds
     */
    public static function ensureStudentsInSessionCourse(int $sessionId, int $courseId, array $userIds): void
    {
        $tblSessionCourse = Database::get_main_table(TABLE_MAIN_SESSION_COURSE); // session_rel_course
        $tblSessionCourseUser = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER); // session_rel_course_rel_user

        // (session_id, c_id) is the unique key of session_rel_course.
        Database::insertIfAbsent(
            $tblSessionCourse,
            ['c_id' => $courseId, 'session_id' => $sessionId, 'position' => 0, 'nbr_users' => 0],
            ['session_id', 'c_id']
        );

        // (session_id, c_id, user_id, status) is the unique key of session_rel_course_rel_user.
        foreach ($userIds as $userId) {
            Database::insertIfAbsent(
                $tblSessionCourseUser,
                [
                    'user_id' => (int) $userId,
                    'session_id' => $sessionId,
                    'c_id' => $courseId,
                    'status' => STUDENT,
                    'visibility' => 1,
                    'legal_agreement' => 0,
                    'progress' => 0,
                ],
                ['session_id', 'c_id', 'user_id', 'status']
            );
        }

        $connection = Database::getConnection();
        $students = (int) $connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($tblSessionCourseUser)
            ->where('session_id = :session', 'c_id = :course', 'status = :status')
            ->setParameter('session', $sessionId)
            ->setParameter('course', $courseId)
            ->setParameter('status', STUDENT)
            ->executeQuery()
            ->fetchOne();

        $connection->createQueryBuilder()
            ->update($tblSessionCourse)
            ->set('nbr_users', ':students')
            ->where('session_id = :session', 'c_id = :course')
            ->setParameter('students', $students)
            ->setParameter('session', $sessionId)
            ->setParameter('course', $courseId)
            ->executeStatement();
    }

    /**
     * Subscribes a human resources manager to sessions (relation type DRH). A session he is already subscribed to is
     * left as it is.
     *
     * @param int[] $sessionIds
     */
    public static function subscribeDrhToSessions(int $userId, array $sessionIds): void
    {
        $tblSessionRelUser = Database::get_main_table(TABLE_MAIN_SESSION_USER);
        $registeredAt = api_get_utc_datetime();

        foreach ($sessionIds as $sessionId) {
            // (session_id, user_id, relation_type) is the unique key of session_rel_user.
            Database::insertIfAbsent(
                $tblSessionRelUser,
                [
                    'session_id' => (int) $sessionId,
                    'user_id' => $userId,
                    'relation_type' => Session::DRH,
                    'duration' => 0,
                    'registered_at' => $registeredAt,
                ],
                ['session_id', 'user_id', 'relation_type']
            );
        }
    }

    /**
     * Links a user to a session with the given relation type (session_rel_user), leaving an existing link as it is
     * (the session XML import ran INSERT IGNORE for this).
     *
     * @return bool true when the link was created, false when it already existed
     */
    public static function addUserRelationIfAbsent(int $sessionId, int $userId, int $relationType): bool
    {
        // (session_id, user_id, relation_type) is the unique key of session_rel_user.
        return Database::insertIfAbsent(
            'session_rel_user',
            [
                'session_id' => $sessionId,
                'user_id' => $userId,
                'relation_type' => $relationType,
                'duration' => 0,
                'registered_at' => api_get_utc_datetime(),
            ],
            ['session_id', 'user_id', 'relation_type']
        );
    }

    /**
     * Changes the title of a session (used to rename the sessions of an anonymized user).
     */
    public static function setSessionTitle(int $sessionId, string $title): void
    {
        Container::getEntityManager()->createQueryBuilder()
            ->update(Session::class, 's')
            ->set('s.title', ':title')
            ->where('s.id = :id')
            ->setParameter('title', $title)
            ->setParameter('id', $sessionId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Ids of the sessions a human resources manager follows (DRH relation), restricted to the sessions of the
     * given access URL when one is passed.
     *
     * @return int[]
     */
    public static function getDrhSessionIds(int $userId, ?int $accessUrlId = null): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(sru.session) AS sessionId')
            ->from(SessionRelUser::class, 'sru')
            ->where('sru.user = :userId')
            ->andWhere('sru.relationType = :relationType')
            ->setParameter('userId', $userId)
            ->setParameter('relationType', Session::DRH)
        ;

        if (null !== $accessUrlId) {
            $qb
                ->innerJoin(AccessUrlRelSession::class, 'a', 'WITH', 'a.session = sru.session')
                ->andWhere('a.url = :accessUrlId')
                ->setParameter('accessUrlId', $accessUrlId)
            ;
        }

        return array_map('intval', array_column($qb->getQuery()->getArrayResult(), 'sessionId'));
    }

    /**
     * Id and title (as "name") of the given sessions, indexed by id and ordered by title.
     *
     * @param int[] $sessionIds
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function getSessionNamesByIds(array $sessionIds): array
    {
        $sessionIds = array_map('intval', $sessionIds);
        if (empty($sessionIds)) {
            return [];
        }

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('s.id AS id', 's.title AS name')
            ->from(Session::class, 's')
            ->where('s.id IN (:sessionIds)')
            ->orderBy('s.title', 'ASC')
            ->setParameter('sessionIds', $sessionIds)
            ->getQuery()
            ->getArrayResult()
        ;

        $sessions = [];
        foreach ($rows as $row) {
            $sessions[(int) $row['id']] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $sessions;
    }

    /**
     * Remove the DRH relation of a user to sessions: to the given ones, or to all of them when $sessionIds is null.
     *
     * @param int[]|null $sessionIds
     */
    public static function unsubscribeDrhFromSessions(int $userId, ?array $sessionIds = null): void
    {
        if (null !== $sessionIds && empty($sessionIds)) {
            return;
        }

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->delete(SessionRelUser::class, 'sru')
            ->where('sru.user = :userId')
            ->andWhere('sru.relationType = :relationType')
            ->setParameter('userId', $userId)
            ->setParameter('relationType', Session::DRH)
        ;

        if (null !== $sessionIds) {
            $qb
                ->andWhere('sru.session IN (:sessionIds)')
                ->setParameter('sessionIds', array_map('intval', $sessionIds))
            ;
        }

        $qb->getQuery()->execute();
    }

    /**
     * Sessions whose title starts with $prefix (case-insensitive, "%" and "_" are taken literally), id and title
     * (as "name") ordered by title, optionally without some ids and restricted to an access URL.
     *
     * @param int[] $excludedIds
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function searchSessionNamesByTitlePrefix(
        string $prefix,
        array $excludedIds = [],
        ?int $accessUrlId = null
    ): array {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('s.id AS id', 's.title AS name')
            ->from(Session::class, 's')
            ->where('LOWER(s.title) LIKE :prefix')
            ->orderBy('s.title', 'ASC')
            ->setParameter('prefix', addcslashes(mb_strtolower($prefix), '%_\\').'%')
        ;

        $excludedIds = array_map('intval', $excludedIds);
        if (!empty($excludedIds)) {
            $qb
                ->andWhere('s.id NOT IN (:excludedIds)')
                ->setParameter('excludedIds', $excludedIds)
            ;
        }

        if (null !== $accessUrlId) {
            $qb
                ->innerJoin(AccessUrlRelSession::class, 'a', 'WITH', 'a.session = s')
                ->andWhere('a.url = :accessUrlId')
                ->setParameter('accessUrlId', $accessUrlId)
            ;
        }

        $sessions = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $sessions[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $sessions;
    }

    /**
     * Get the session information by name.
     *
     * @param string $name
     *
     * @return mixed false if the session does not exist, array if the session exist
     */
    public static function get_session_by_name($name)
    {
        $name = trim((string) $name);
        if (empty($name)) {
            return false;
        }

        // Wide table read as is (legacy row shape): DBAL QueryBuilder; callers only read named keys.
        $row = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('*')
            ->from('session')
            ->where('title = :name')
            ->setParameter('name', $name)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        return false === $row ? false : $row;
    }

    /**
     * @param int $sessionId
     * @param int $name
     *
     * @return bool
     */
    public static function sessionNameExistBesidesMySession($sessionId, $name)
    {
        $name = trim((string) $name);
        $sessionId = (int) $sessionId;

        if (empty($name)) {
            return false;
        }

        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(Session::class, 's')
            ->where('s.title = :title')
            ->andWhere('s.id <> :id')
            ->setParameter('title', $name)
            ->setParameter('id', $sessionId)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Create a session category.
     *
     * @author Jhon Hinojosa <jhon.hinojosa@dokeos.com>, from existing code
     *
     * @param string        name
     * @param int        year_start
     * @param int        month_start
     * @param int        day_start
     * @param int        year_end
     * @param int        month_end
     * @param int        day_end
     *
     * @return int session ID
     * */
    public static function create_category_session(
        $sname,
        $syear_start,
        $smonth_start,
        $sday_start,
        $syear_end,
        $smonth_end,
        $sday_end
    ) {
        $tbl_session_category = Database::get_main_table(TABLE_MAIN_SESSION_CATEGORY);
        $name = Security::remove_XSS(trim($sname));
        $year_start = intval($syear_start);
        $month_start = intval($smonth_start);
        $day_start = intval($sday_start);
        $year_end = intval($syear_end);
        $month_end = intval($smonth_end);
        $day_end = intval($sday_end);

        $date_start = "$year_start-".(($month_start < 10) ? "0$month_start" : $month_start)."-".(($day_start < 10) ? "0$day_start" : $day_start);
        $date_end = "$year_end-".(($month_end < 10) ? "0$month_end" : $month_end)."-".(($day_end < 10) ? "0$day_end" : $day_end);

        if (empty($name)) {
            $msg = get_lang('Please give a name to the sessions category');

            return $msg;
        } elseif (!$month_start || !$day_start || !$year_start || !checkdate($month_start, $day_start, $year_start)) {
            $msg = get_lang('Invalid start date was given.');

            return $msg;
        } elseif (!$month_end && !$day_end && !$year_end) {
            $date_end = '';
        } elseif (!$month_end || !$day_end || !$year_end || !checkdate($month_end, $day_end, $year_end)) {
            $msg = get_lang('Invalid end date was given.');

            return $msg;
        } elseif ($date_start >= $date_end) {
            $msg = get_lang('The first date should be before the end date');

            return $msg;
        }

        $access_url_id = api_get_current_access_url_id();
        $params = [
            'title' => $name,
            'date_start' => $date_start,
            'access_url_id' => $access_url_id,
        ];

        if (!empty($date_end)) {
            $params['date_end'] = $date_end;
        }

        $id = Database::insert($tbl_session_category, $params);

        // Add event to system log
        $user_id = api_get_user_id();
        Event::addEvent(
            LOG_SESSION_CATEGORY_CREATE,
            LOG_SESSION_CATEGORY_ID,
            $id,
            api_get_utc_datetime(),
            $user_id
        );

        return $id;
    }

    /**
     * Edit a sessions category.
     *
     * @author Jhon Hinojosa <jhon.hinojosa@dokeos.com>,from existing code
     *
     * @param int        id
     * @param string        name
     * @param int        year_start
     * @param int        month_start
     * @param int        day_start
     * @param int        year_end
     * @param int        month_end
     * @param int        day_end
     *
     * @return bool
     *              The parameter id is a primary key
     * */
    public static function edit_category_session(
        $id,
        $sname,
        $syear_start,
        $smonth_start,
        $sday_start,
        $syear_end,
        $smonth_end,
        $sday_end
    ) {
        $name = trim((string) $sname);
        $year_start = intval($syear_start);
        $month_start = intval($smonth_start);
        $day_start = intval($sday_start);
        $year_end = intval($syear_end);
        $month_end = intval($smonth_end);
        $day_end = intval($sday_end);
        $id = intval($id);
        $date_start = "$year_start-".(($month_start < 10) ? "0$month_start" : $month_start)."-".(($day_start < 10) ? "0$day_start" : $day_start);
        $date_end = "$year_end-".(($month_end < 10) ? "0$month_end" : $month_end)."-".(($day_end < 10) ? "0$day_end" : $day_end);

        if (empty($name)) {
            $msg = get_lang('Please give a name to the sessions category');

            return $msg;
        } elseif (!$month_start || !$day_start || !$year_start || !checkdate($month_start, $day_start, $year_start)) {
            $msg = get_lang('Invalid start date was given.');

            return $msg;
        } elseif (!$month_end && !$day_end && !$year_end) {
            $date_end = null;
        } elseif (!$month_end || !$day_end || !$year_end || !checkdate($month_end, $day_end, $year_end)) {
            $msg = get_lang('Invalid end date was given.');

            return $msg;
        } elseif ($date_start >= $date_end) {
            $msg = get_lang('The first date should be before the end date');

            return $msg;
        }
        Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->update('session_category')
            ->set('title', ':title')
            ->set('date_start', ':dateStart')
            ->set('date_end', ':dateEnd')
            ->where('id = :id')
            ->setParameter('title', $name)
            ->setParameter('dateStart', $date_start)
            ->setParameter('dateEnd', $date_end)
            ->setParameter('id', $id)
            ->executeStatement();

        return true;
    }

    /**
     * Delete sessions categories.
     *
     * @param array|int $categoryId
     * @param bool      $deleteSessions Optional. Include delete session.
     * @param bool      $fromWs         Optional. True if the function is called by a webservice, false otherwise.
     *
     * @return bool Nothing, or false on error
     *              The parameters is a array to delete sessions
     *
     * @author Jhon Hinojosa <jhon.hinojosa@dokeos.com>, from existing code
     */
    public static function delete_session_category($categoryId, $deleteSessions = false, $fromWs = false)
    {
        $connection = Container::getEntityManager()->getConnection();

        if (is_array($categoryId)) {
            $categoryIds = array_map('intval', $categoryId);
        } else {
            $categoryIds = [(int) $categoryId];
        }

        $categoryId = implode(', ', $categoryIds);

        if ($deleteSessions) {
            $sessionIds = $connection->createQueryBuilder()
                ->select('id')
                ->from('session')
                ->where('session_category_id IN (:categoryIds)')
                ->setParameter('categoryIds', $categoryIds, ArrayParameterType::INTEGER)
                ->executeQuery()
                ->fetchFirstColumn();
            foreach ($sessionIds as $sessionId) {
                self::delete($sessionId, $fromWs);
            }
        } else {
            $connection->createQueryBuilder()
                ->update('session')
                ->set('session_category_id', 'NULL')
                ->where('session_category_id IN (:categoryIds)')
                ->setParameter('categoryIds', $categoryIds, ArrayParameterType::INTEGER)
                ->executeStatement();
        }

        $connection->createQueryBuilder()
            ->delete('session_category')
            ->where('id IN (:categoryIds)')
            ->setParameter('categoryIds', $categoryIds, ArrayParameterType::INTEGER)
            ->executeStatement();

        // Add event to system log
        Event::addEvent(
            LOG_SESSION_CATEGORY_DELETE,
            LOG_SESSION_CATEGORY_ID,
            $categoryId,
            api_get_utc_datetime(),
            api_get_user_id()
        );

        return true;
    }

    /**
     * Get a list of sessions of which the given conditions match with an = 'cond'.
     *
     * @param array $conditions          a list of condition example :
     *                                   array('status' => STUDENT) or
     *                                   array('s.title' => array('operator' => 'LIKE', value = '%$needle%'))
     * @param array $order_by            a list of fields on which sort
     * @param int   $urlId
     * @param array $onlyThisSessionList
     *
     * @return array an array with all sessions of the platform
     *
     * @todo   optional course code parameter, optional sorting parameters...
     */
    public static function get_sessions_list(
        $conditions = [],
        $order_by = [],
        $from = null,
        $to = null,
        $urlId = 0,
        $onlyThisSessionList = []
    ) {
        $urlId = empty($urlId) ? api_get_current_access_url_id() : (int) $urlId;
        $return_array = [];

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select(
                'DISTINCT s.id',
                's.title',
                's.nbr_courses',
                's.access_start_date',
                's.access_end_date',
                'sc.title AS category_name',
                's.promotion_id'
            )
            ->from('session', 's')
            ->innerJoin('s', 'access_url_rel_session', 'ar', 'ar.session_id = s.id')
            ->leftJoin('s', 'session_category', 'sc', 's.session_category_id = sc.id')
            ->leftJoin('s', 'session_rel_course', 'sco', 'sco.session_id = s.id')
            ->leftJoin('sco', 'course', 'c', 'sco.c_id = c.id')
            ->where('ar.access_url_id = :urlId')
            ->setParameter('urlId', $urlId);

        $availableFields = [
            's.id',
            's.title',
            'c.id',
        ];

        $availableOperator = [
            'like',
            '>=',
            '<=',
            '=',
        ];

        if (count($conditions) > 0) {
            $index = 0;
            foreach ($conditions as $field => $options) {
                $operator = strtolower($options['operator']);
                if (in_array($field, $availableFields) && in_array($operator, $availableOperator)) {
                    $qb->andWhere($field.' '.$operator.' :condition'.$index)
                        ->setParameter('condition'.$index, (string) $options['value']);
                    $index++;
                }
            }
        }

        if (!empty($onlyThisSessionList)) {
            $qb->andWhere('s.id IN (:onlyThisSessionList)')
                ->setParameter('onlyThisSessionList', array_map('intval', $onlyThisSessionList), ArrayParameterType::INTEGER);
        }

        $orderAvailableList = ['title'];
        if (count($order_by) > 0) {
            $order = null;
            $direction = 'ASC';
            if (isset($order_by[0]) && in_array($order_by[0], $orderAvailableList)) {
                $order = $order_by[0];
            }
            if (isset($order_by[1]) && in_array(strtolower($order_by[1]), ['desc', 'asc'])) {
                $direction = strtoupper($order_by[1]);
            }

            if (!empty($order)) {
                $qb->orderBy('s.'.$order, $direction);
            }
        }

        if (!is_null($from) && !is_null($to)) {
            $qb->setFirstResult((int) $from)
                ->setMaxResults((int) $to);
        }

        foreach ($qb->executeQuery()->fetchAllAssociative() as $result) {
            $return_array[$result['id']] = $result;
        }

        return $return_array;
    }

    /**
     * Get the session category information by id.
     *
     * @param string session category ID
     *
     * @return mixed false if the session category does not exist, array if the session category exists
     */
    public static function get_session_category($id)
    {
        $row = self::sessionCategoryRowsQueryBuilder(false)
            ->where('sc.id = :id')
            ->setParameter('id', (int) $id)
            ->getQuery()
            ->getArrayResult()[0] ?? null;

        // Only the named keys are returned: no caller reads the numeric indexes fetch_array() used to add.
        return null === $row ? false : self::toLegacySessionCategoryRow($row);
    }

    /**
     * The session_category columns, aliased to the snake_case keys the legacy callers read.
     */
    private static function sessionCategoryRowsQueryBuilder(bool $withAccessUrl = true): \Doctrine\ORM\QueryBuilder
    {
        $qb = Container::getEntityManager()->createQueryBuilder()->select('sc.id AS id');
        if ($withAccessUrl) {
            $qb->addSelect('IDENTITY(sc.url) AS access_url_id');
        }

        return $qb
            ->addSelect('sc.title AS title', 'sc.dateStart AS date_start', 'sc.dateEnd AS date_end')
            ->from(SessionCategory::class, 'sc');
    }

    /**
     * The raw table row used to carry the two date columns as Y-m-d strings (or NULL).
     */
    private static function toLegacySessionCategoryRow(array $row): array
    {
        foreach (['date_start', 'date_end'] as $key) {
            $row[$key] = $row[$key] instanceof \DateTimeInterface ? $row[$key]->format('Y-m-d') : null;
        }

        return $row;
    }

    /**
     * Get all session categories (filter by access_url_id).
     *
     * @return mixed false if the session category does not exist, array if the session category exists
     */
    public static function get_all_session_category()
    {
        $rows = self::sessionCategoryRowsQueryBuilder()
            ->where('IDENTITY(sc.url) = :urlId')
            ->setParameter('urlId', (int) api_get_current_access_url_id())
            ->orderBy('sc.title', 'ASC')
            ->getQuery()
            ->getArrayResult();

        if ([] === $rows) {
            return false;
        }

        return array_map([self::class, 'toLegacySessionCategoryRow'], $rows);
    }

    /**
     * Assign a coach to course in session with status = 2.
     *
     * @param int  $userId
     * @param int  $sessionId
     * @param int  $courseId
     * @param bool $noCoach   optional, if is true the user don't be a coach now,
     *                        otherwise it'll assign a coach
     *
     * @return bool true if there are affected rows, otherwise false
     */
    public static function set_coach_to_course_session(
        $userId,
        $sessionId = 0,
        $courseId = 0,
        $noCoach = false
    ) {
        $userId = (int) $userId;

        $sessionId = !empty($sessionId) ? (int) $sessionId : api_get_session_id();
        $courseId = !empty($courseId) ? (int) $courseId : api_get_course_id();

        if (empty($sessionId) || empty($courseId) || empty($userId)) {
            return false;
        }

        $connection = Container::getEntityManager()->getConnection();

        $user = api_get_user_entity($userId);

        if (null === $user || !$user->isTeacher()) {
            return false;
        }

        if ($noCoach) {
            // Delete the course-specific coach record
            $removed = $connection->createQueryBuilder()
                ->delete('session_rel_course_rel_user')
                ->where('session_id = :sessionId')
                ->andWhere('c_id = :courseId')
                ->andWhere('user_id = :userId')
                ->andWhere('status = :status')
                ->setParameter('sessionId', $sessionId)
                ->setParameter('courseId', $courseId)
                ->setParameter('userId', $userId)
                ->setParameter('status', Session::COURSE_COACH)
                ->executeStatement();

            // Check if the user is still a coach for any course in this session
            $remaining = (int) $connection->createQueryBuilder()
                ->select('COUNT(*) AS count')
                ->from('session_rel_course_rel_user')
                ->where('session_id = :sessionId')
                ->andWhere('user_id = :userId')
                ->andWhere('status = :status')
                ->setParameter('sessionId', $sessionId)
                ->setParameter('userId', $userId)
                ->setParameter('status', Session::COURSE_COACH)
                ->executeQuery()
                ->fetchOne();

            // If the user is no longer a coach for any course in this session, remove the session relationship
            if (0 === $remaining) {
                $connection->createQueryBuilder()
                    ->delete('session_rel_user')
                    ->where('session_id = :sessionId')
                    ->andWhere('user_id = :userId')
                    ->andWhere('relation_type = :relationType')
                    ->setParameter('sessionId', $sessionId)
                    ->setParameter('userId', $userId)
                    ->setParameter('relationType', Session::COURSE_COACH)
                    ->executeStatement();
            }

            return $removed > 0;
        }

        // Assign user as a coach to course
        // First check if the user is registered to the course
        $registered = $connection->createQueryBuilder()
            ->select('user_id')
            ->from('session_rel_course_rel_user')
            ->where('session_id = :sessionId')
            ->andWhere('c_id = :courseId')
            ->andWhere('user_id = :userId')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $userId)
            ->executeQuery()
            ->fetchAllAssociative();

        // Then update or insert.
        if (count($registered) > 0) {
            $updated = $connection->createQueryBuilder()
                ->update('session_rel_course_rel_user')
                ->set('status', ':status')
                ->where('session_id = :sessionId')
                ->andWhere('c_id = :courseId')
                ->andWhere('user_id = :userId')
                ->setParameter('status', Session::COURSE_COACH)
                ->setParameter('sessionId', $sessionId)
                ->setParameter('courseId', $courseId)
                ->setParameter('userId', $userId)
                ->executeStatement();

            return $updated > 0;
        }

        $em = Container::getEntityManager();
        $em->clear();
        $session = $em->getRepository(Session::class)->find($sessionId);
        $course = api_get_course_entity($courseId);
        if (!$session->hasCourse($course)) {
            $session->addCourse($course);
        }
        $sessionRepo = Container::getSessionRepository();
        $sessionRepo->addUserInCourse(
            Session::COURSE_COACH,
            api_get_user_entity($userId),
            $course,
            $session
        );

        $sessionRepo->update($session);

        return true;
    }

    /**
     * Subscribes sessions to human resource manager (Dashboard feature).
     *
     * @param array $userInfo               Human Resource Manager info
     * @param array $sessions_list          Sessions id
     * @param bool  $sendEmail
     * @param bool  $removeSessionsFromUser
     *
     * @return int
     * */
    public static function subscribeSessionsToDrh(
        $userInfo,
        $sessions_list,
        $sendEmail = false,
        $removeSessionsFromUser = true
    ) {
        if (empty($userInfo)) {
            return 0;
        }

        $userId = (int) $userInfo['user_id'];
        $user = api_get_user_entity($userId);

        if (null === $user) {
            return 0;
        }

        // Only subscribe DRH users.
        $rolesAllowed = [
            DRH,
            SESSIONADMIN,
            PLATFORM_ADMIN,
            COURSE_TUTOR,
        ];
        $isAdmin = api_is_platform_admin_by_id($userInfo['user_id']);
        $currentUserCanAssignFromDashboard = api_is_platform_admin();
        if (!$isAdmin && !$currentUserCanAssignFromDashboard && !in_array($userInfo['status'], $rolesAllowed)) {
            return 0;
        }

        $affected_rows = 0;
        $touchedSessionIds = [];
        // Deleting assigned sessions to hrm_id.
        if ($removeSessionsFromUser) {
            $connection = Container::getEntityManager()->getConnection();
            $drhSessionsQb = $connection->createQueryBuilder()
                ->select('s.session_id')
                ->from('session_rel_user', 's')
                ->where('s.user_id = :userId')
                ->andWhere('s.relation_type = :relationType')
                ->setParameter('userId', $userId)
                ->setParameter('relationType', Session::DRH);
            if (api_is_multiple_url_enabled()) {
                $drhSessionsQb
                    ->innerJoin('s', 'access_url_rel_session', 'a', 'a.session_id = s.session_id')
                    ->andWhere('a.access_url_id = :accessUrlId')
                    ->setParameter('accessUrlId', (int) api_get_current_access_url_id());
            }

            foreach ($drhSessionsQb->executeQuery()->fetchFirstColumn() as $drhSessionId) {
                $connection->createQueryBuilder()
                    ->delete('session_rel_user')
                    ->where('session_id = :sessionId')
                    ->andWhere('user_id = :userId')
                    ->andWhere('relation_type = :relationType')
                    ->setParameter('sessionId', (int) $drhSessionId)
                    ->setParameter('userId', $userId)
                    ->setParameter('relationType', Session::DRH)
                    ->executeStatement();
                $touchedSessionIds[] = (int) $drhSessionId;
            }
        }

        // Inserting new sessions list.
        if (!empty($sessions_list) && is_array($sessions_list)) {
            foreach ($sessions_list as $session_id) {
                $session = api_get_session_entity($session_id);

                if (!$session->hasUserInSession($user, Session::DRH)) {
                    $session->addUserInSession(Session::DRH, $user);
                    $touchedSessionIds[] = (int) $session_id;

                    $affected_rows++;
                }
            }
        }

        if ($affected_rows > 0) {
            // The rows removed above were deleted with raw SQL, so persist the new ones as well, then bring
            // session.nbr_users (which counts every session_rel_user row) back in line with the table.
            Database::getManager()->flush();
        }
        foreach (array_unique($touchedSessionIds) as $touchedSessionId) {
            Container::getEntityManager()->getConnection()->createQueryBuilder()
                ->update('session')
                ->set('nbr_users', '(SELECT COUNT(user_id) FROM session_rel_user WHERE session_id = :sessionId)')
                ->where('id = :sessionId')
                ->setParameter('sessionId', $touchedSessionId)
                ->executeStatement();
        }

        return $affected_rows;
    }

    /**
     * @param int $sessionId
     *
     * @return array
     */
    public static function getDrhUsersInSession($sessionId)
    {
        return self::get_users_by_session($sessionId, Session::DRH);
    }

    /**
     * Get the session followed by a human resources manager.
     * The legacy method remains available for third-party consumers.
     */
    public static function getSessionFollowedByHrm($userId, $sessionId)
    {
        return self::getSessionFollowedByDrh($userId, $sessionId);
    }

    /**
     * @param int $userId
     * @param int $sessionId
     *
     * @return array
     */
    public static function getSessionFollowedByDrh($userId, $sessionId)
    {
        $userId = (int) $userId;
        $sessionId = (int) $sessionId;

        // Explicit columns: SELECT * over session + session_rel_user made "id" the relation id, not the session id.
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('s.*', 'sru.session_id', 'sru.user_id', 'sru.relation_type')
            ->from('session', 's')
            ->innerJoin('s', 'session_rel_user', 'sru', 'sru.session_id = s.id')
            ->where('sru.user_id = :userId')
            ->andWhere('sru.session_id = :sessionId')
            ->andWhere('sru.relation_type = :relationType')
            ->setParameter('userId', $userId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('relationType', Session::DRH);

        if (api_is_multiple_url_enabled()) {
            $qb->addSelect('a.access_url_id')
                ->leftJoin('s', 'access_url_rel_session', 'a', 's.id = a.session_id')
                ->andWhere('a.access_url_id = :accessUrlId')
                ->setParameter('accessUrlId', (int) api_get_current_access_url_id());
        }

        $row = $qb->executeQuery()->fetchAssociative();
        if (false !== $row) {
            $row['course_list'] = self::get_course_list_by_session_id($sessionId);

            return $row;
        }

        return [];
    }

    /**
     * Get sessions followed by human resources manager.
     *
     * @param int    $userId
     * @param int    $start
     * @param int    $limit
     * @param bool   $getCount
     * @param bool   $getOnlySessionId
     * @param bool   $getSql
     * @param string $orderCondition
     * @param string $keyword
     * @param string $description
     * @param array  $options
     *
     * @return array sessions
     */
    public static function get_sessions_followed_by_hrm(
        $userId,
        $start = null,
        $limit = null,
        $getCount = false,
        $getOnlySessionId = false,
        $getSql = false,
        $orderCondition = null,
        $keyword = '',
        $description = '',
        $options = []
    ) {
        return self::getSessionsFollowedByUser(
            $userId,
            DRH,
            $start,
            $limit,
            $getCount,
            $getOnlySessionId,
            $getSql,
            $orderCondition,
            $keyword,
            $description,
            $options
        );
    }

    /**
     * @deprecated Use get_sessions_followed_by_hrm().
     */
    public static function get_sessions_followed_by_drh(
        $userId,
        $start = null,
        $limit = null,
        $getCount = false,
        $getOnlySessionId = false,
        $getSql = false,
        $orderCondition = null,
        $keyword = '',
        $description = '',
        $options = []
    ) {
        return self::get_sessions_followed_by_hrm(
            $userId,
            $start,
            $limit,
            $getCount,
            $getOnlySessionId,
            $getSql,
            $orderCondition,
            $keyword,
            $description,
            $options
        );
    }

    /**
     * Columns of the session table the followed sessions list may be sorted on (name => SQL column).
     */
    private const FOLLOWED_SESSIONS_ORDER_COLUMNS = [
        'id' => 's.id',
        'title' => 's.title',
        'description' => 's.description',
        'visibility' => 's.visibility',
        'status' => 's.status',
        'position' => 's.position',
        'nbr_courses' => 's.nbr_courses',
        'nbr_users' => 's.nbr_users',
        'display_start_date' => 's.display_start_date',
        'display_end_date' => 's.display_end_date',
        'access_start_date' => 's.access_start_date',
        'access_end_date' => 's.access_end_date',
        'coach_access_start_date' => 's.coach_access_start_date',
        'coach_access_end_date' => 's.coach_access_end_date',
    ];

    /**
     * The extra field rules of the options of getSessionsFollowedByUser(): extra_filters (ExtraFieldFilter[]), joined
     * by group_operator (AND or OR). SQL (where, extra) is refused.
     *
     * @return list<ExtraFieldFilter>
     */
    private static function followedSessionsExtraFilters(array $options): array
    {
        foreach (['where', 'extra', 'order', 'limit'] as $key) {
            if (!empty($options[$key])) {
                throw new InvalidArgumentException('The option "'.$key.'" is not supported: use extra_filters and group_operator.');
            }
        }
        $filters = array_values((array) ($options['extra_filters'] ?? []));
        foreach ($filters as $filter) {
            if (!$filter instanceof ExtraFieldFilter) {
                throw new InvalidArgumentException('extra_filters must be a list of ExtraFieldFilter.');
            }
        }

        return $filters;
    }

    private static function followedSessionsGroupOperator(array $options): string
    {
        return 'OR' === strtoupper((string) ($options['group_operator'] ?? 'AND')) ? 'OR' : 'AND';
    }

    /**
     * The sort of the followed sessions list: [column, direction] with a column of
     * FOLLOWED_SESSIONS_ORDER_COLUMNS, or the legacy "ORDER BY s.column [ASC|DESC]" string. Title ascending by default.
     *
     * @param array|string|null $order
     *
     * @return array{0: string, 1: string} SQL column and direction
     */
    private static function followedSessionsOrder($order): array
    {
        if (empty($order)) {
            return ['s.title', 'ASC'];
        }
        if (\is_string($order)) {
            if (1 !== preg_match('/^\s*ORDER\s+BY\s+(?:s\.)?([a-z_]+)(?:\s+(ASC|DESC))?\s*$/i', $order, $matches)) {
                throw new InvalidArgumentException('The sort must be a column of the session table and a direction.');
            }
            $order = [$matches[1], $matches[2] ?? 'ASC'];
        }
        $gridOrder = new GridOrder((string) ($order[0] ?? ''), (string) ($order[1] ?? 'ASC'), self::FOLLOWED_SESSIONS_ORDER_COLUMNS);

        return [$gridOrder->sqlColumn, $gridOrder->direction];
    }

    /**
     * Get sessions followed by human resources manager.
     *
     * @param int    $userId
     * @param int    $status           DRH Optional
     * @param int    $start
     * @param int    $limit            Both are needed for a page; ignored by a count
     * @param bool   $getCount
     * @param bool   $getOnlySessionId
     * @param bool   $getSql           Return the matching session ids (int[]; it used to be an SQL string)
     * @param array|string|null $orderCondition [column, direction] of the session table ("ORDER BY s.column [ASC|DESC]" still accepted)
     * @param string $keyword
     * @param string $description
     * @param array  $options          extra_filters (ExtraFieldFilter[]) and group_operator (AND|OR); no SQL
     *
     * @return array|int sessions keyed by id, the count, or the ids when $getSql
     */
    public static function getSessionsFollowedByUser(
        $userId,
        $status = null,
        $start = null,
        $limit = null,
        $getCount = false,
        $getOnlySessionId = false,
        $getSql = false,
        $orderCondition = null,
        $keyword = '',
        $description = '',
        $options = []
    ) {
        $userId = (int) $userId;
        $user = api_get_user_entity($userId);
        if (null === $user) {
            // An unknown user follows no session.
            return $getSql ? [] : ($getCount ? 0 : []);
        }

        $filters = self::followedSessionsExtraFilters($options);

        switch ($status) {
            case DRH:
                $sessionsQuery = array_map(
                    fn(Session $session) => $session->getId(),
                    $user->getDRHSessions()
                );
                break;
            case COURSEMANAGER:
                $coachSessions = array_map(
                    fn(Session $session) => $session->getId(),
                    $user->getSessionsByStatusInCourseSubscription(Session::COURSE_COACH)->getValues()
                );
                $generalCoachSessions = array_map(
                    fn(Session $session) => $session->getId(),
                    $user->getSessionsAsGeneralCoach()
                );

                $sessionsQuery = array_merge($coachSessions, $generalCoachSessions);
                break;
            case SESSIONADMIN:
                $sessionsQuery = array_map(
                    fn(Session $session) => $session->getId(),
                    $user->getSessionsAsAdmin()
                );
                break;
            default:
                $sessionsQuery = array_map(
                    fn(Session $session) => $session->getId(),
                    $user->getSessionsAsStudent()
                );
                break;
        }

        // A user who follows no session must see no session.
        if (empty($sessionsQuery)) {
            return $getSql ? [] : ($getCount ? 0 : []);
        }

        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->from('session', 's')
            ->innerJoin('s', 'access_url_rel_session', 'a', 's.id = a.session_id')
            ->where('a.access_url_id = :access_url_id')
            ->andWhere('s.id IN (:followed_ids)')
            ->setParameter('access_url_id', (int) api_get_current_access_url_id())
            ->setParameter('followed_ids', array_values(array_unique(array_map('intval', $sessionsQuery))), ArrayParameterType::INTEGER)
        ;

        if (!empty($keyword)) {
            $qb->setParameter('keyword', '%'.$keyword.'%');
            if (!empty($description)) {
                $qb->setParameter('description', '%'.$description.'%');
                $qb->andWhere('(s.title LIKE :keyword OR s.description LIKE :description)');
            } else {
                $qb->andWhere('s.title LIKE :keyword');
            }
        }

        // The rules of the extra fields: INNER JOINs on the values, so the session is repeated once per value row.
        ExtraFieldFilterApplier::applyJoins($qb, 's', $filters, self::followedSessionsGroupOperator($options), 'fsx');

        if ($getCount && !$getSql) {
            return (int) $qb->select('COUNT(DISTINCT s.id)')->executeQuery()->fetchOne();
        }

        // s.* and not *: the join with access_url_rel_session also has an id column that would replace the
        // session id. GROUP BY the primary key is the DISTINCT of the session rows, and lets the order use any
        // column of the session.
        $qb->select($getOnlySessionId || $getSql ? 's.id' : 's.*')->groupBy('s.id');
        $order = self::followedSessionsOrder($orderCondition);
        $qb->orderBy($order[0], $order[1]);
        if ('s.id' !== $order[0]) {
            $qb->addOrderBy('s.id', 'ASC');
        }
        if (!is_null($start) && !is_null($limit)) {
            $qb->setFirstResult(max(0, (int) $start))->setMaxResults(max(0, (int) $limit));
        }

        if ($getSql) {
            // Formerly an SQL string to embed in other queries: the matching session ids (int[]) instead.
            return array_map('intval', $qb->executeQuery()->fetchFirstColumn());
        }

        $sessions = [];
        $rows = $qb->executeQuery()->fetchAllAssociative();
        if (!empty($rows)) {
            $imgPath = Display::return_icon(
                'session_default_small.png',
                null,
                [],
                ICON_SIZE_SMALL,
                false,
                true
            );

            $extraFieldValue = new ExtraFieldValue('session');
            foreach ($rows as $row) {
                if ($getOnlySessionId) {
                    $sessions[$row['id']] = $row;
                    continue;
                }

                $extraFieldImage = $extraFieldValue->get_values_by_handler_and_field_variable($row['id'], 'image');
                $image = $imgPath;
                if (!empty($extraFieldImage) && isset($extraFieldImage['url'])) {
                    $image = $extraFieldImage['url'];
                }
                $row['image'] = $image;
                if ('0000-00-00 00:00:00' === $row['display_start_date'] || '0000-00-00' === $row['display_start_date']) {
                    $row['display_start_date'] = null;
                }

                if ('0000-00-00 00:00:00' === $row['display_end_date'] || '0000-00-00' === $row['display_end_date']) {
                    $row['display_end_date'] = null;
                }

                if ('0000-00-00 00:00:00' === $row['access_start_date'] || '0000-00-00' === $row['access_start_date']) {
                    $row['access_start_date'] = null;
                }

                if ('0000-00-00 00:00:00' === $row['access_end_date'] || '0000-00-00' === $row['access_end_date']) {
                    $row['access_end_date'] = null;
                }

                if ('0000-00-00 00:00:00' === $row['coach_access_start_date'] ||
                    '0000-00-00' === $row['coach_access_start_date']
                ) {
                    $row['coach_access_start_date'] = null;
                }

                if ('0000-00-00 00:00:00' === $row['coach_access_end_date'] ||
                    '0000-00-00' === $row['coach_access_end_date']
                ) {
                    $row['coach_access_end_date'] = null;
                }

                $sessions[$row['id']] = $row;
            }
        }

        return $sessions;
    }

    /**
     * Gets the list (or the count) of courses by session filtered by access_url.
     *
     * @param int    $session_id  The session id
     * @param string $course_name The course code
     * @param string $orderBy     Field to order the data
     * @param bool   $getCount    Optional. Count the session courses
     *
     * @return array|int List of courses. Whether $getCount is true, return the count
     */
    public static function get_course_list_by_session_id(
        $session_id,
        $course_name = '',
        $orderBy = null,
        $getCount = false
    ) {
        $session_id = (int) $session_id;

        // Joined wide rows (course + session_rel_course columns, legacy shape): DBAL QueryBuilder.
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->from('course', 'c')
            ->innerJoin('c', 'session_rel_course', 'src', 'c.id = src.c_id')
            ->where('src.session_id = :sessionId')
            ->setParameter('sessionId', $session_id);

        if ($getCount) {
            $qb->select('COUNT(1) AS count');
        } else {
            $qb->select('*', 'c.id', 'c.id AS real_id', 'c.code AS course_code');
        }

        if (!empty($course_name)) {
            $qb->andWhere('c.title LIKE :courseName')
                ->setParameter('courseName', '%'.$course_name.'%');
        }

        // Allowlist for the sort: "<title|position|code|id> [ASC|DESC]"; anything else uses the default order.
        $orderColumns = ['title' => 'c.title', 'position' => 'src.position', 'code' => 'c.code', 'id' => 'c.id'];
        $orderColumn = null;
        $orderDirection = 'ASC';
        if (!empty($orderBy) && preg_match('/^\s*(\w+)(?:\s+(ASC|DESC))?\s*$/i', (string) $orderBy, $matches)
            && isset($orderColumns[strtolower($matches[1])])
        ) {
            $orderColumn = $orderColumns[strtolower($matches[1])];
            $orderDirection = isset($matches[2]) ? strtoupper($matches[2]) : 'ASC';
        }
        if (null === $orderColumn) {
            $orderColumn = self::orderCourseIsEnabled() ? 'src.position' : 'c.title';
        }
        if ($getCount) {
            $count = $qb->executeQuery()->fetchAssociative();

            return false === $count ? [] : (int) $count['count'];
        }

        $qb->orderBy($orderColumn, $orderDirection);

        $courses = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $courses[$row['real_id']] = $row;
        }

        return $courses;
    }

    /**
     * Gets the list of courses by session filtered by access_url.
     *
     * @param $userId
     * @param $sessionId
     * @param null   $from
     * @param null   $limit
     * @param null   $column
     * @param null   $direction
     * @param bool   $getCount
     * @param string $keyword
     *
     * @return array
     */
    public static function getAllCoursesFollowedByUser(
        $userId,
        $sessionId,
        $from = null,
        $limit = null,
        $column = null,
        $direction = null,
        $getCount = false,
        $keyword = ''
    ) {
        if (empty($sessionId)) {
            $sessionIds = array_map(
                'intval',
                array_keys(
                    self::get_sessions_followed_by_drh($userId, null, null, false, true)
                )
            );
        } else {
            $sessionIds = [(int) $sessionId];
        }

        // A user who follows no session must see no course: never drop the session condition.
        if (empty($sessionIds)) {
            return $getCount ? 0 : [];
        }

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->from('course', 'c')
            ->innerJoin('c', 'language', 'language', 'language.id = c.language_id')
            ->innerJoin('c', 'session_rel_course', 'src', 'c.id = src.c_id')
            ->where('src.session_id IN (:sessionIds)')
            ->setParameter('sessionIds', $sessionIds, ArrayParameterType::INTEGER);

        if ($getCount) {
            $qb->select('COUNT(DISTINCT(c.code)) AS count');
        } else {
            $qb->select('DISTINCT c.*', 'language.isocode AS course_language');
        }

        if (!empty($keyword)) {
            $qb->andWhere('(c.code LIKE :keyword OR c.title LIKE :keyword)')
                ->setParameter('keyword', '%'.$keyword.'%');
        }

        if ($getCount) {
            $row = $qb->executeQuery()->fetchAssociative();

            return $row['count'];
        }

        if (isset($from) && isset($limit)) {
            $qb->setFirstResult((int) $from)->setMaxResults((int) $limit);
        }

        $courses = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $courses[$row['id']] = $row;
        }

        return $courses;
    }

    /**
     * Gets the list of courses by session filtered by access_url.
     *
     * @param int    $session_id
     * @param string $course_name
     *
     * @return array list of courses
     */
    public static function get_course_list_by_session_id_like($session_id, $course_name = '')
    {
        $session_id = (int) $session_id;

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('c.id', 'c.title')
            ->from('course', 'c')
            ->innerJoin('c', 'session_rel_course', 'src', 'c.id = src.c_id')
            ->orderBy('c.title', 'ASC');

        if (!empty($session_id)) {
            $qb->andWhere('src.session_id = :sessionId')
                ->setParameter('sessionId', $session_id);
        }

        if (!empty($course_name)) {
            $qb->andWhere('UPPER(c.title) LIKE UPPER(:courseName)')
                ->setParameter('courseName', '%'.$course_name.'%');
        }

        $courses = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $courses[$row['id']] = $row;
        }

        return $courses;
    }

    /**
     * Gets the count of courses by session filtered by access_url.
     *
     * @param int session id
     * @param string $keyword
     *
     * @return array list of courses
     */
    public static function getCourseCountBySessionId($session_id, $keyword = '')
    {
        $session_id = (int) $session_id;

        // select the courses
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(c.code)')
            ->from(SessionRelCourse::class, 'src')
            ->innerJoin('src.course', 'c')
            ->where('IDENTITY(src.session) = :sessionId')
            ->setParameter('sessionId', $session_id);

        if (!empty($keyword)) {
            $qb->andWhere('(c.code LIKE :keyword OR c.title LIKE :keyword)')
                ->setParameter('keyword', '%'.$keyword.'%');
        }

        return $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Get the session id based on the original id and field name in the extra fields.
     * Returns 0 if session was not found.
     *
     * @param string $value    Original session id
     * @param string $variable Original field name
     *
     * @return int Session id
     */
    public static function getSessionIdFromOriginalId($value, $variable)
    {
        $extraFieldValue = new ExtraFieldValue('session');
        $result = $extraFieldValue->get_item_id_from_field_variable_and_field_value(
            $variable,
            $value
        );

        if (!empty($result)) {
            return $result['item_id'];
        }

        return 0;
    }

    /**
     * Get users by session.
     *
     * @param int  $id       session id
     * @param int  $status   filter by status coach = 2
     * @param bool $getCount Optional. Allow get the number of rows from the result
     * @param int  $urlId
     *
     * @return array|int A list with an user list. If $getCount is true then return a the count of registers
     */
    public static function get_users_by_session(
        $id,
        $status = null,
        $getCount = false,
        $urlId = 0
    ) {
        if (empty($id)) {
            return [];
        }
        $id = (int) $id;
        $urlId = empty($urlId) ? api_get_current_access_url_id() : (int) $urlId;

        // Joins on user/relation tables, legacy row shape: DBAL QueryBuilder.
        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->from('user', 'u')
            ->innerJoin('u', 'session_rel_user', 'su', 'u.id = su.user_id AND su.session_id = :sessionId')
            ->leftJoin('u', 'access_url_rel_user', 'au', 'au.user_id = u.id')
            ->where('(au.access_url_id = :urlId OR au.access_url_id IS NULL)')
            ->andWhere('u.active <> :softDeleted')
            ->setParameter('sessionId', $id)
            ->setParameter('urlId', $urlId)
            ->setParameter('softDeleted', USER_SOFT_DELETED);

        if (is_numeric($status)) {
            $qb->andWhere('su.relation_type = :relationType')
                ->setParameter('relationType', (int) $status);
        }

        if ($getCount) {
            $qb->select('count(1) AS count');
        } else {
            $qb->select(
                'u.id AS user_id',
                'u.lastname',
                'u.firstname',
                'u.username',
                'su.relation_type',
                'au.access_url_id',
                'su.moved_to',
                'su.moved_status',
                'su.moved_at',
                'su.registered_at'
            );
        }

        if (!$getCount) {
            // A count has no row to sort (and PostgreSQL refuses to sort an aggregate by a plain column).
            $qb->orderBy('su.relation_type');
            if (api_sort_by_first_name()) {
                $qb->addOrderBy('u.firstname')->addOrderBy('u.lastname');
            } else {
                $qb->addOrderBy('u.lastname')->addOrderBy('u.firstname');
            }
        }

        if ($getCount) {
            $count = $qb->executeQuery()->fetchAssociative();

            return $count ? (int) $count['count'] : 0;
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * The general coach (session_rel_user.relation_type = Session::GENERAL_COACH).
     *
     * @param int  $user_id         user id
     * @param bool $asPlatformAdmin The user is platform admin, return everything
     *
     * @return array
     */
    public static function get_sessions_by_general_coach($user_id, $asPlatformAdmin = false)
    {
        $user_id = (int) $user_id;

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('s.*')
            ->from('session', 's')
            ->orderBy('s.title', 'ASC');

        if (!$asPlatformAdmin) {
            $qb->innerJoin('s', 'session_rel_user', 'sru', 's.id = sru.session_id')
                ->andWhere('sru.user_id = :userId')
                ->andWhere('sru.relation_type = :relationType')
                ->setParameter('userId', $user_id)
                ->setParameter('relationType', Session::GENERAL_COACH);
        }

        if (api_is_multiple_url_enabled()) {
            $access_url_id = api_get_current_access_url_id();

            if (-1 != $access_url_id) {
                $qb->innerJoin('s', 'access_url_rel_session', 'access_url_rel_session', 's.id = access_url_rel_session.session_id')
                    ->andWhere('access_url_rel_session.access_url_id = :accessUrlId')
                    ->setParameter('accessUrlId', (int) $access_url_id);
            }
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * @param int $user_id
     * @param int $courseId
     * @param int $session_id
     *
     * @return array|bool
     */
    public static function get_user_status_in_course_session($user_id, $courseId, $session_id)
    {
        $status = Container::getEntityManager()->createQueryBuilder()
            ->select('scru.status')
            ->from(SessionRelCourseRelUser::class, 'scru')
            ->where('IDENTITY(scru.session) = :sessionId')
            ->andWhere('IDENTITY(scru.course) = :courseId')
            ->andWhere('IDENTITY(scru.user) = :userId')
            ->setParameter('sessionId', (int) $session_id)
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('userId', (int) $user_id)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null === $status ? false : $status['status'];
    }

    /**
     * Gets user status within a session.
     *
     * @param int $userId
     * @param int $sessionId
     *
     * @return SessionRelUser
     */
    public static function getUserStatusInSession($userId, $sessionId)
    {
        $em = Database::getManager();
        $subscriptions = $em
            ->getRepository(SessionRelUser::class)
            ->findBy(['session' => $sessionId, 'user' => $userId]);

        /** @var SessionRelUser $subscription */
        $subscription = current($subscriptions);

        return $subscription;
    }

    /**
     * @param int $id
     *
     * @return array
     */
    public static function get_all_sessions_by_promotion($id)
    {
        $table = Database::get_main_table(TABLE_MAIN_SESSION);

        return Database::select(
            '*',
            $table,
            ['where' => ['promotion_id = ?' => $id]]
        );
    }

    /**
     * @param int   $promotion_id
     * @param array $list
     */
    public static function subscribe_sessions_to_promotion($promotion_id, $list)
    {
        $table = Database::get_main_table(TABLE_MAIN_SESSION);
        $params = [];
        $params['promotion_id'] = 0;
        Database::update(
            $table,
            $params,
            ['promotion_id = ?' => $promotion_id]
        );

        $params['promotion_id'] = $promotion_id;
        if (!empty($list)) {
            foreach ($list as $session_id) {
                $session_id = (int) $session_id;
                Database::update($table, $params, ['id = ?' => $session_id]);
            }
        }
    }

    /**
     * Updates a session status.
     *
     * Note: this writes session.visibility on purpose, not session.status. Its only callers (the promotion and
     * career status toggles) pass the promotion's 1/0 active flag, which is a visibility switch; session.status
     * holds the lifecycle (Session::STATUS_PLANNED/PROGRESS/FINISHED/CANCELLED), where 1 would mean "planned".
     *
     * @param int session id
     * @param int status
     */
    public static function set_session_status($session_id, $status)
    {
        $t = Database::get_main_table(TABLE_MAIN_SESSION);
        $params['visibility'] = $status;
        Database::update($t, $params, ['id = ?' => $session_id]);
    }

    /**
     * Copies a session with the same data to a new session.
     * The new copy is not assigned to the same promotion.
     *
     * @param int  $id                         Session ID
     * @param bool $copy_courses               Whether to copy the relationship with courses
     * @param bool $copyTeachersAndDrh
     * @param bool $create_new_courses         New courses will be created
     * @param bool $set_exercises_lp_invisible Set exercises and LPs in the new session to invisible by default
     * @param bool $copyWithSessionContent     Copy course session content into the courses
     *
     * @return int The new session ID on success, 0 otherwise
     *
     * @see subscribe_sessions_to_promotions() for that.
     *
     * @todo make sure the extra session fields are copied too
     */
    public static function copy(
        int $id,
        bool $copy_courses = true,
        bool $copyTeachersAndDrh = true,
        bool $create_new_courses = false,
        bool $set_exercises_lp_invisible = false,
        bool $copyWithSessionContent = false,
    ) {
        $id = (int) $id;
        $s = self::fetch($id);

        if (empty($s)) {
            return false;
        }

        // Check all dates before copying
        // Get timestamp for now in UTC - see http://php.net/manual/es/function.time.php#117251
        $now = time() - date('Z');
        // Timestamp in one month
        $inOneMonth = $now + (30 * 24 * 3600);
        $inOneMonth = api_get_local_time($inOneMonth);
        if (api_strtotime($s['access_start_date']) < $now) {
            $s['access_start_date'] = api_get_local_time($now);
        } else {
            $s['access_start_date'] = api_get_local_time($s['access_start_date']);
        }
        if (api_strtotime($s['display_start_date']) < $now) {
            $s['display_start_date'] = api_get_local_time($now);
        } else {
            $s['display_start_date'] = api_get_local_time($s['display_start_date']);
        }
        if (api_strtotime($s['coach_access_start_date']) < $now) {
            $s['coach_access_start_date'] = api_get_local_time($now);
        } else {
            $s['coach_access_start_date'] = api_get_local_time($s['coach_access_start_date']);
        }
        if (api_strtotime($s['access_end_date']) < $now) {
            $s['access_end_date'] = $inOneMonth;
        } else {
            $s['access_end_date'] = api_get_local_time($s['access_end_date']);
        }
        if (api_strtotime($s['display_end_date']) < $now) {
            $s['display_end_date'] = $inOneMonth;
        } else {
            $s['display_end_date'] = api_get_local_time($s['display_end_date']);
        }
        if (api_strtotime($s['coach_access_end_date']) < $now) {
            $s['coach_access_end_date'] = $inOneMonth;
        } else {
            $s['coach_access_end_date'] = api_get_local_time($s['coach_access_end_date']);
        }

        $extraFieldValue = new ExtraFieldValue('session');
        $extraFieldsValues = $extraFieldValue->getAllValuesByItem($id);
        $extraFieldsValuesToCopy = [];
        if (!empty($extraFieldsValues)) {
            foreach ($extraFieldsValues as $extraFieldValue) {
                //$extraFieldsValuesToCopy['extra_'.$extraFieldValue['variable']] = $extraFieldValue['value'];
                $extraFieldsValuesToCopy['extra_'.$extraFieldValue['variable']]['extra_'.$extraFieldValue['variable']] = $extraFieldValue['value'];
            }
        }

        // @todo fix session image url copy.
        /*if (isset($extraFieldsValuesToCopy['extra_image']) &&
            isset($extraFieldsValuesToCopy['extra_image']['extra_image'])
        ) {
            $extraFieldsValuesToCopy['extra_image'] = [
                'tmp_name' => api_get_path(SYS_UPLOAD_PATH).$extraFieldsValuesToCopy['extra_image']['extra_image'],
                'error' => 0,
            ];
        }*/

        $generalCoaches = self::getGeneralCoachesIdForSession($id);

        // Now try to create the session
        $sid = self::create_session(
            $s['title'].' '.get_lang('Copy'),
            $s['access_start_date'],
            $s['access_end_date'],
            $s['display_start_date'],
            $s['display_end_date'],
            $s['coach_access_start_date'],
            $s['coach_access_end_date'],
            $generalCoaches,
            $s['session_category_id'],
            (int) $s['visibility'],
            true,
            $s['duration'],
            $s['description'],
            $s['show_description'],
            $extraFieldsValuesToCopy
        );

        if (!is_numeric($sid) || empty($sid)) {
            return false;
        }

        if ($copy_courses) {
            // Register courses from the original session to the new session
            $courses = self::get_course_list_by_session_id($id);
            $short_courses = $new_short_courses = [];
            if (is_array($courses) && count($courses) > 0) {
                foreach ($courses as $course) {
                    $short_courses[] = $course;
                }
            }

            // We will copy the current courses of the session to new courses
            if (!empty($short_courses)) {
                if ($create_new_courses) {
                    api_set_more_memory_and_time_limits();
                    $params = [];
                    $params['skip_lp_dates'] = true;

                    foreach ($short_courses as $course_data) {
                        $course = CourseManager::copy_course_simple(
                            $course_data['title'].' '.get_lang('Copy'),
                            $course_data['course_code'],
                            $id,
                            $sid,
                            $params
                        );

                        if (null !== $course) {
                            $course_info = api_get_course_info($course->getCode());
                            //By default new elements are invisible
                            if ($set_exercises_lp_invisible) {
                                $list = new LearnpathList('', $course_info, $sid);
                                $flat_list = $list->get_flat_list();
                                if (!empty($flat_list)) {
                                    foreach ($flat_list as $lp_id => $data) {
                                        // @todo fix
                                        /*api_item_property_update(
                                            $course_info,
                                            TOOL_LEARNPATH,
                                            $lp_id,
                                            'invisible',
                                            api_get_user_id(),
                                            0,
                                            0,
                                            0,
                                            0,
                                            $sid
                                        );*/
                                    }
                                }
                                self::setSessionExercisesInvisible((int) $course_info['real_id'], (int) $sid);
                            }
                            $new_short_courses[] = $course_info['real_id'];
                        }
                    }
                } else {
                    foreach ($short_courses as $course_data) {
                        $new_short_courses[] = $course_data['id'];
                    }
                }

                $short_courses = $new_short_courses;
                self::add_courses_to_session($sid, $short_courses, true);

                if ($copyWithSessionContent) {
                    foreach ($courses as $course) {
                        CourseManager::copy_course(
                            $course['code'],
                            $id,
                            $course['code'],
                            $sid,
                            [],
                            false,
                            true
                        );
                    }
                }

                if (false === $create_new_courses && $copyTeachersAndDrh) {
                    foreach ($short_courses as $courseItemId) {
                        $coachList = self::getCoachesByCourseSession($id, $courseItemId);
                        foreach ($coachList as $userId) {
                            self::set_coach_to_course_session($userId, $sid, $courseItemId);
                        }
                    }
                }
            }
        }

        if ($copyTeachersAndDrh) {
            // Register users from the original session to the new session
            $users = self::get_users_by_session($id);
            if (!empty($users)) {
                $userListByStatus = [];
                foreach ($users as $userData) {
                    $userData['relation_type'] = (int) $userData['relation_type'];
                    $userListByStatus[$userData['relation_type']][] = $userData;
                }

                foreach ($userListByStatus as $status => $userList) {
                    $userList = array_column($userList, 'user_id');
                    switch ($status) {
                        case 0:
                            /*self::subscribeUsersToSession(
                                $sid,
                                $userList,
                                SESSION_VISIBLE_READ_ONLY,
                                false,
                                true
                            );*/
                            break;
                        case 1:
                            // drh users
                            foreach ($userList as $drhId) {
                                $userInfo = api_get_user_info($drhId);
                                self::subscribeSessionsToDrh($userInfo, [$sid], false, false);
                            }
                            break;
                    }
                }
            }
        }

        return $sid;
    }

    private static function setSessionExercisesInvisible(int $courseId, int $sessionId): void
    {
        $course = api_get_course_entity($courseId);
        $session = api_get_session_entity($sessionId);

        if (null === $course || null === $session) {
            return;
        }

        /** @var ResourceLinkRepository $resourceLinkRepository */
        $resourceLinkRepository = Container::$container->get(ResourceLinkRepository::class);
        $links = $resourceLinkRepository->createQueryBuilder('link')
            ->innerJoin('link.resourceNode', 'node')
            ->innerJoin('node.resourceType', 'type')
            ->where('link.course = :course')
            ->andWhere('link.session = :session')
            ->andWhere('link.deletedAt IS NULL')
            ->andWhere('type.title = :resourceType')
            ->setParameter('course', $course)
            ->setParameter('session', $session)
            ->setParameter('resourceType', 'exercises')
            ->getQuery()
            ->getResult()
        ;

        if ([] === $links) {
            return;
        }

        $entityManager = Database::getManager();

        /** @var ResourceLink $link */
        foreach ($links as $link) {
            $link->setVisibility(ResourceLink::VISIBILITY_DRAFT);
            $entityManager->persist($link);
        }

        $entityManager->flush();
    }

    /**
     * Get the number of sessions.
     *
     * @param int $access_url_id ID of the URL we want to filter on (optional)
     *
     * @return int Number of sessions
     */
    public static function count_sessions($access_url_id = 0)
    {
        $access_url_id = (int) $access_url_id;
        $qb = Container::getEntityManager()->createQueryBuilder()->select('COUNT(s.id)');
        if (!empty($access_url_id)) {
            $qb->from(AccessUrlRelSession::class, 'u')
                ->innerJoin('u.session', 's')
                ->where('IDENTITY(u.url) = :urlId')
                ->setParameter('urlId', $access_url_id);
        } else {
            $qb->from(Session::class, 's');
        }

        return $qb->getQuery()->getSingleScalarResult();
    }

    public static function cantEditSession(?Session $session = null, bool $checkSession = true): bool
    {
        if (!self::allowToManageSessions()) {
            return false;
        }

        if (!self::isSessionInUserUrlScope($session)) {
            return false;
        }

        if (api_is_platform_admin() && self::allowed($session)) {
            return true;
        }

        if ($checkSession) {
            if (self::allowed($session)) {
                return true;
            }

            return false;
        }

        return true;
    }

    /**
     * Access URL tenancy of a session: on a multi-URL install, only an unrestricted admin (registered on a root URL)
     * reaches every session. A subtree-scoped admin reaches the sessions linked to a URL it manages; anybody else
     * (session admin, coach, teacher) the sessions linked to the current URL. A session without any
     * access_url_rel_session row belongs to no URL (the session lists INNER JOIN that table), so only the
     * unrestricted admins reach it. Single-URL installs, calls without a session and calls without a user
     * (cron/CLI) are not restricted.
     */
    private static function isSessionInUserUrlScope(?Session $session): bool
    {
        if (null === $session || !api_get_multiple_access_url()) {
            return true;
        }

        $user = api_get_user_entity();
        if (null === $user) {
            return true;
        }

        $urlIds = [(int) api_get_current_access_url_id()];
        if (api_is_platform_admin()) {
            $managed = Container::getAccessUrlScopeHelper()->getManagedUrlIds($user);
            if (null === $managed) {
                return true;
            }
            $urlIds = $managed;
        }

        if ([] === $urlIds) {
            return false;
        }

        $found = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('1')
            ->from('access_url_rel_session')
            ->where('session_id = :sessionId')
            ->andWhere('access_url_id IN (:urlIds)')
            ->setParameter('sessionId', (int) $session->getId())
            ->setParameter('urlIds', array_map('intval', $urlIds), ArrayParameterType::INTEGER)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();

        return false !== $found;
    }

    /**
     * Protect a session to be edited.
     *
     * @return mixed | bool true if pass the check, api_not_allowed otherwise
     */
    public static function protectSession(?Session $session = null, bool $checkSession = true)
    {
        if (!self::cantEditSession($session, $checkSession)) {
            api_not_allowed(true);
        }
    }

    /**
     * Whether the current user may manage the session with this id: the session exists, belongs to the current
     * access URL (when several are enabled) and cantEditSession() accepts it. Use it for every session id that
     * comes from a request, including the ones posted next to the session the page was protected for.
     */
    public static function canManageSessionId(int $sessionId): bool
    {
        if ($sessionId <= 0) {
            return false;
        }

        $session = api_get_session_entity($sessionId);
        if (null === $session) {
            return false;
        }

        if (api_get_multiple_access_url()) {
            $inUrl = Container::getEntityManager()->getConnection()->createQueryBuilder()
                ->select('1')
                ->from('access_url_rel_session')
                ->where('session_id = :sessionId')
                ->andWhere('access_url_id = :accessUrlId')
                ->setParameter('sessionId', $sessionId)
                ->setParameter('accessUrlId', (int) api_get_current_access_url_id())
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchOne();
            if (false === $inUrl) {
                return false;
            }
        }

        return self::cantEditSession($session);
    }

    /**
     * Whether an import that "updates existing sessions" may overwrite this session, matched by name. The CLI cron
     * import runs without a logged in user and is trusted; any import done by a user must be allowed to manage the
     * session.
     */
    public static function canImportOverwriteSession(int $sessionId): bool
    {
        if ('cli' === PHP_SAPI && empty(api_get_user_id())) {
            return true;
        }

        return self::canManageSessionId($sessionId);
    }

    /**
     * Keeps, from a list of session ids taken from a request, the ones the current user may manage.
     *
     * @param mixed $sessionIds
     *
     * @return int[]
     */
    public static function filterManageableSessionIds($sessionIds): array
    {
        if (!is_array($sessionIds)) {
            return [];
        }

        $allowed = [];
        foreach (array_unique(array_map('intval', $sessionIds)) as $sessionId) {
            if (self::canManageSessionId($sessionId)) {
                $allowed[] = $sessionId;
            }
        }

        return $allowed;
    }

    /**
     * Whether the current user may delete this session category: platform admins and session admins only, the
     * category must belong to the current access URL, and every session in it must be manageable by the user
     * (deleting a category either unlinks or deletes the sessions in it).
     */
    public static function canDeleteSessionCategory(int $categoryId): bool
    {
        if ($categoryId <= 0 || (!api_is_platform_admin() && !api_is_session_admin())) {
            return false;
        }

        $connection = Container::getEntityManager()->getConnection();
        $inUrl = $connection->createQueryBuilder()
            ->select('id')
            ->from('session_category')
            ->where('id = :categoryId')
            ->andWhere('access_url_id = :accessUrlId')
            ->setParameter('categoryId', $categoryId)
            ->setParameter('accessUrlId', (int) api_get_current_access_url_id())
            ->executeQuery()
            ->fetchOne();
        if (false === $inUrl) {
            return false;
        }

        $sessionIds = $connection->createQueryBuilder()
            ->select('id')
            ->from('session')
            ->where('session_category_id = :categoryId')
            ->setParameter('categoryId', $categoryId)
            ->executeQuery()
            ->fetchFirstColumn();
        foreach ($sessionIds as $sessionId) {
            $session = api_get_session_entity((int) $sessionId);
            if (null === $session || !self::cantEditSession($session)) {
                return false;
            }
        }

        return true;
    }

    public static function allowToManageSessions(): bool
    {
        if (self::allowManageAllSessions()) {
            return true;
        }

        if (api_is_teacher() && 'true' === api_get_setting('allow_teachers_to_create_sessions')) {
            return true;
        }

        return false;
    }

    /**
     * @return bool
     */
    public static function allowOnlyMySessions()
    {
        if (self::allowToManageSessions() &&
            !api_is_platform_admin() &&
            api_is_teacher()
        ) {
            return true;
        }

        return false;
    }

    /**
     * @return bool
     */
    public static function allowManageAllSessions()
    {
        if (api_is_platform_admin() || api_is_session_admin()) {
            return true;
        }

        return false;
    }

    /**
     * @param $id
     *
     * @return bool
     */
    public static function protect_teacher_session_edit($id)
    {
        if (!api_is_coach($id) && !api_is_platform_admin()) {
            api_not_allowed(true);
        } else {
            return true;
        }
    }

    /**
     * @param int $courseId
     *
     * @return array
     */
    public static function get_session_by_course($courseId)
    {
        $courseId = (int) $courseId;
        $urlId = api_get_current_access_url_id();

        if (empty($courseId)) {
            return [];
        }

        return Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('s.title', 's.id')
            ->from('session_rel_course', 'sc')
            ->innerJoin('sc', 'session', 's', 'sc.session_id = s.id')
            ->innerJoin('s', 'access_url_rel_session', 'u', 'u.session_id = s.id')
            ->where('u.access_url_id = :urlId')
            ->andWhere('sc.c_id = :courseId')
            ->setParameter('urlId', (int) $urlId)
            ->setParameter('courseId', $courseId)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Session/course subscriptions of a user as student or coach (my_space/myStudents.php).
     *
     * @return array<int, array{session_id: int, c_id: int}>
     */
    public static function getCourseSubscriptionsOfUser(int $userId): array
    {
        $rows = Database::getManager()->createQueryBuilder()
            ->select('IDENTITY(scu.session) AS sessionId', 'IDENTITY(scu.course) AS courseId')
            ->from(SessionRelCourseRelUser::class, 'scu')
            ->where('IDENTITY(scu.user) = :userId')
            ->orderBy('scu.id', 'ASC')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => ['session_id' => (int) $row['sessionId'], 'c_id' => (int) $row['courseId']],
            $rows
        );
    }

    /**
     * Users a tutor can subscribe to a session as students, whether they already are or not
     * (user/add_users_to_session.php): not removed, not human resources managers, not status 6.
     *
     * @param bool       $onlySubscribed    keep only the students already subscribed to the session
     * @param int[]|null $restrictToUserIds keep only these users (null: no restriction; empty: nobody)
     * @param int|null   $accessUrlId       keep only the users of this access URL (null: no restriction)
     *
     * @return array<int, array{user_id: int, lastname: string, firstname: string, username: string, in_session: bool}>
     */
    public static function getUsersToSubscribeToSession(
        int $sessionId,
        bool $onlySubscribed,
        ?array $restrictToUserIds,
        ?int $accessUrlId,
        bool $sortByFirstName
    ): array {
        if (null !== $restrictToUserIds && [] === $restrictToUserIds) {
            return [];
        }

        $qb = Database::getManager()->createQueryBuilder()
            ->select(
                'u.id AS user_id',
                'u.lastname AS lastname',
                'u.firstname AS firstname',
                'u.username AS username',
                'sru.id AS subscriptionId'
            )
            ->from(User::class, 'u')
            ->leftJoin(
                SessionRelUser::class,
                'sru',
                'WITH',
                'sru.user = u AND IDENTITY(sru.session) = :sessionId AND sru.relationType = :student'
            )
            ->where('u.active <> :softDeleted')
            ->andWhere('u.status NOT IN (:excludedStatuses)')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('student', Session::STUDENT)
            ->setParameter('softDeleted', USER_SOFT_DELETED)
            ->setParameter('excludedStatuses', [DRH, 6]);

        if ($onlySubscribed) {
            $qb->andWhere('sru.id IS NOT NULL');
        }
        if (null !== $restrictToUserIds) {
            $qb->andWhere('u.id IN (:restrictToUserIds)')
                ->setParameter('restrictToUserIds', array_map('intval', $restrictToUserIds));
        }
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'url', 'WITH', 'url.user = u')
                ->andWhere('IDENTITY(url.url) = :accessUrlId')
                ->setParameter('accessUrlId', $accessUrlId);
        }

        $sortFields = $sortByFirstName ? ['firstname', 'lastname', 'username'] : ['lastname', 'firstname', 'username'];
        foreach ($sortFields as $field) {
            $qb->addOrderBy('u.'.$field, 'ASC');
        }

        return array_map(
            static fn (array $row): array => [
                'user_id' => (int) $row['user_id'],
                'lastname' => (string) $row['lastname'],
                'firstname' => (string) $row['firstname'],
                'username' => (string) $row['username'],
                'in_session' => null !== $row['subscriptionId'],
            ],
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * Users matching what a tutor typed in the search of user/add_users_to_session.php. $type is "single" (the
     * needle starts the username, first name or last name; at most $limit rows), "multiple" (it starts the first or
     * the last name, following the name order of the platform; students of the session left out) or "any_session"
     * (users subscribed to no session at all; students of the session left out). Same exclusions as
     * getUsersToSubscribeToSession().
     *
     * @return array<int, array{user_id: int, username: string, lastname: string, firstname: string}>
     */
    public static function searchUsersToSubscribeToSession(
        string $needle,
        string $type,
        int $sessionId,
        ?int $accessUrlId,
        bool $sortByFirstName,
        int $limit = 0
    ): array {
        if (!in_array($type, ['single', 'multiple', 'any_session'], true)) {
            return [];
        }

        $qb = Database::getManager()->createQueryBuilder()
            ->select('DISTINCT u.id AS user_id', 'u.username AS username', 'u.lastname AS lastname', 'u.firstname AS firstname')
            ->from(User::class, 'u')
            ->where('u.active <> :softDeleted')
            ->andWhere('u.status NOT IN (:excludedStatuses)')
            ->setParameter('softDeleted', USER_SOFT_DELETED)
            ->setParameter('excludedStatuses', [DRH, 6]);

        $like = $needle.'%';
        if ('single' === $type) {
            $qb->andWhere('(u.username LIKE :needle OR u.firstname LIKE :needle OR u.lastname LIKE :needle)');
            $qb->setParameter('needle', $like);
        } else {
            if ('multiple' === $type) {
                $qb->andWhere('u.'.($sortByFirstName ? 'firstname' : 'lastname').' LIKE :needle')
                    ->setParameter('needle', $like);
            } else {
                $qb->andWhere(
                    $qb->expr()->not(
                        $qb->expr()->exists(
                            'SELECT 1 FROM '.SessionRelUser::class.' anySru WHERE anySru.user = u'
                        )
                    )
                );
            }
            if ($sessionId > 0) {
                $qb->andWhere(
                    $qb->expr()->not(
                        $qb->expr()->exists(
                            'SELECT 1 FROM '.SessionRelUser::class.' inSru WHERE inSru.user = u'
                            .' AND IDENTITY(inSru.session) = :sessionId AND inSru.relationType = :student'
                        )
                    )
                );
                $qb->setParameter('sessionId', $sessionId)->setParameter('student', Session::STUDENT);
            }
        }

        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'url', 'WITH', 'url.user = u')
                ->andWhere('IDENTITY(url.url) = :accessUrlId')
                ->setParameter('accessUrlId', $accessUrlId);
        }

        $sortFields = $sortByFirstName ? ['firstname', 'lastname', 'username'] : ['lastname', 'firstname', 'username'];
        foreach ($sortFields as $field) {
            $qb->addOrderBy('u.'.$field, 'ASC');
        }
        if ($limit > 0) {
            $qb->setMaxResults($limit);
        }

        return array_map(
            static fn (array $row): array => [
                'user_id' => (int) $row['user_id'],
                'username' => (string) $row['username'],
                'lastname' => (string) $row['lastname'],
                'firstname' => (string) $row['firstname'],
            ],
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * Students of a session for the overview of user/resume_session.php, removed users left out. With an access URL
     * only the users of that URL or of no URL at all are kept ("in_url" tells which).
     *
     * @return array<int, array{user_id: int, lastname: string, firstname: string, username: string, in_url: bool}>
     */
    public static function getSessionStudentsWithAccessUrl(int $sessionId, ?int $accessUrlId, bool $sortByFirstName): array
    {
        $qb = Database::getManager()->createQueryBuilder()
            ->select(
                'u.id AS user_id',
                'u.lastname AS lastname',
                'u.firstname AS firstname',
                'u.username AS username'
            )
            ->from(User::class, 'u')
            ->innerJoin(
                SessionRelUser::class,
                'sru',
                'WITH',
                'sru.user = u AND IDENTITY(sru.session) = :sessionId AND sru.relationType = :student'
            )
            ->where('u.active <> :softDeleted')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('student', Session::STUDENT)
            ->setParameter('softDeleted', USER_SOFT_DELETED);

        if (null !== $accessUrlId) {
            $qb->addSelect('uu.id AS urlRelationId')
                ->leftJoin(AccessUrlRelUser::class, 'uu', 'WITH', 'uu.user = u')
                ->andWhere('(IDENTITY(uu.url) = :accessUrlId OR uu.id IS NULL)')
                ->setParameter('accessUrlId', $accessUrlId);
        }

        $sortFields = $sortByFirstName ? ['firstname', 'lastname'] : ['lastname', 'firstname'];
        foreach ($sortFields as $field) {
            $qb->addOrderBy('u.'.$field, 'ASC');
        }
        $qb->addOrderBy('u.id', 'ASC');

        return array_map(
            static fn (array $row): array => [
                'user_id' => (int) $row['user_id'],
                'lastname' => (string) $row['lastname'],
                'firstname' => (string) $row['firstname'],
                'username' => (string) $row['username'],
                'in_url' => null === $accessUrlId || null !== $row['urlRelationId'],
            ],
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * Titles of a session and of one of its courses, or null when the course is not in the session
     * (session/session_course_user_list.php).
     *
     * @return array{0: string, 1: string}|null [session title, course title]
     */
    public static function getSessionAndCourseTitles(int $sessionId, int $courseId): ?array
    {
        $rows = Database::getManager()->createQueryBuilder()
            ->select('s.title AS sessionTitle', 'c.title AS courseTitle')
            ->from(SessionRelCourse::class, 'src')
            ->innerJoin('src.session', 's')
            ->innerJoin('src.course', 'c')
            ->where('IDENTITY(src.session) = :sessionId')
            ->andWhere('IDENTITY(src.course) = :courseId')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult();

        if (empty($rows)) {
            return null;
        }
        $row = $rows[0];

        return [(string) $row['sessionTitle'], (string) $row['courseTitle']];
    }

    /**
     * Statuses (Session::STUDENT, Session::COURSE_COACH...) a user holds in a course of a session.
     *
     * @return int[]
     */
    public static function getUserStatusesInCourseSession(int $sessionId, int $courseId, int $userId): array
    {
        $rows = Database::getManager()->createQueryBuilder()
            ->select('scru.status AS status')
            ->from(SessionRelCourseRelUser::class, 'scru')
            ->where('IDENTITY(scru.session) = :sessionId')
            ->andWhere('IDENTITY(scru.course) = :courseId')
            ->andWhere('IDENTITY(scru.user) = :userId')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['status'], $rows);
    }

    /**
     * One page of the learners and coaches of a course in a session, restricted to the users of an access URL
     * (session/session_course_user_list.php). A user who is both learner and coach shows once, with the highest
     * status. $sort is one of lastname, firstname, username or status (anything else: lastname).
     *
     * @return array<int, array{user_id: int, firstname: string, lastname: string, username: string, course_status: int}>
     */
    public static function getCourseSessionUsersPage(
        int $sessionId,
        int $courseId,
        int $accessUrlId,
        string $sort,
        bool $descending,
        int $limit,
        int $from
    ): array {
        $direction = $descending ? 'DESC' : 'ASC';
        $orderings = match ($sort) {
            'firstname' => ['u.firstname' => $direction, 'u.lastname' => $direction],
            'username' => ['u.username' => $direction],
            'status' => ['MAX(scru.status)' => $direction, 'u.lastname' => $direction, 'u.firstname' => $direction],
            default => ['u.lastname' => $direction, 'u.firstname' => $direction],
        };

        $qb = Database::getManager()->createQueryBuilder()
            ->select(
                'u.id AS user_id',
                'u.firstname AS firstname',
                'u.lastname AS lastname',
                'u.username AS username',
                'MAX(scru.status) AS course_status'
            )
            ->from(SessionRelCourseRelUser::class, 'scru')
            ->innerJoin('scru.user', 'u')
            ->innerJoin(AccessUrlRelUser::class, 'url', 'WITH', 'url.user = u')
            ->where('IDENTITY(scru.session) = :sessionId')
            ->andWhere('IDENTITY(scru.course) = :courseId')
            ->andWhere('scru.status IN (:statuses)')
            ->andWhere('IDENTITY(url.url) = :accessUrlId')
            ->groupBy('u.id, u.firstname, u.lastname, u.username')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('statuses', [Session::STUDENT, Session::COURSE_COACH])
            ->setParameter('accessUrlId', $accessUrlId)
            ->setFirstResult($from)
            ->setMaxResults($limit);

        foreach ($orderings as $expression => $dir) {
            $qb->addOrderBy($expression, $dir);
        }

        return array_map(
            static fn (array $row): array => [
                'user_id' => (int) $row['user_id'],
                'firstname' => (string) $row['firstname'],
                'lastname' => (string) $row['lastname'],
                'username' => (string) $row['username'],
                'course_status' => (int) $row['course_status'],
            ],
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * @param int  $userId
     * @param bool $ignoreVisibilityForAdmins
     * @param bool $ignoreTimeLimit
     *
     * @return array
     */
    public static function get_sessions_by_user(
        $userId,
        $ignoreVisibilityForAdmins = false,
        $ignoreTimeLimit = false
    ) {
        $sessionCategories = UserManager::get_sessions_by_category(
            $userId,
            false,
            $ignoreVisibilityForAdmins,
            $ignoreTimeLimit
        );

        $sessionArray = [];
        if (!empty($sessionCategories)) {
            foreach ($sessionCategories as $category) {
                if (isset($category['sessions'])) {
                    foreach ($category['sessions'] as $session) {
                        $sessionArray[] = $session;
                    }
                }
            }
        }

        return $sessionArray;
    }

    /**
     * Keeps, in the by-reference backup lists of importCSV(), the base-course subscription and the group
     * memberships (as user and as tutor) of a teacher the import is about to unsubscribe from the course.
     */
    private static function importBackupTeacherRows(
        int $teacherId,
        string $courseCode,
        int $courseId,
        array &$teacherBackupList,
        array &$groupBackup
    ): void {
        $connection = Container::getEntityManager()->getConnection();

        $userCourseData = $connection->createQueryBuilder()
            ->select('*')
            ->from('course_rel_user')
            ->where('user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->setParameter('userId', $teacherId)
            ->setParameter('courseId', $courseId)
            ->executeQuery()
            ->fetchAssociative();
        if (!empty($userCourseData)) {
            $teacherBackupList[$teacherId][$courseCode] = $userCourseData;
        }

        $groupUsers = $connection->createQueryBuilder()
            ->select('*')
            ->from('c_group_rel_user')
            ->where('user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->setParameter('userId', $teacherId)
            ->setParameter('courseId', $courseId)
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($groupUsers as $groupData) {
            $groupBackup['user'][$teacherId][$courseCode][$groupData['group_id']] = $groupData;
        }

        $groupTutors = $connection->createQueryBuilder()
            ->select('*')
            ->from('c_group_rel_tutor')
            ->where('user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->setParameter('userId', $teacherId)
            ->setParameter('courseId', $courseId)
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($groupTutors as $groupData) {
            $groupBackup['tutor'][$teacherId][$courseCode][$groupData['group_id']] = $groupData;
        }
    }

    /**
     * Clears what an "update existing session" CSV import rewrites: the students of the session, its courses
     * and the course students, plus the course coaches when asked to (or when the file lists a single course).
     */
    private static function importClearSessionRelations(
        int $sessionId,
        bool $updateCourseCoaches,
        bool $deleteOnlyCourseCoaches
    ): void {
        $connection = Container::getEntityManager()->getConnection();

        // Delete session-user relation only for students
        $connection->createQueryBuilder()
            ->delete('session_rel_user')
            ->where('session_id = :sessionId')
            ->andWhere('relation_type = :relationType')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('relationType', Session::STUDENT)
            ->executeStatement();

        $connection->createQueryBuilder()
            ->delete('session_rel_course')
            ->where('session_id = :sessionId')
            ->setParameter('sessionId', $sessionId)
            ->executeStatement();

        // Delete session-course-user relationships students and coaches, or *only* students.
        $statuses = $updateCourseCoaches ? [Session::STUDENT, Session::COURSE_COACH] : [Session::STUDENT];
        $connection->createQueryBuilder()
            ->delete('session_rel_course_rel_user')
            ->where('session_id = :sessionId')
            ->andWhere('status IN (:statuses)')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('statuses', $statuses, ArrayParameterType::INTEGER)
            ->executeStatement();

        if ($deleteOnlyCourseCoaches) {
            $connection->createQueryBuilder()
                ->delete('session_rel_course_rel_user')
                ->where('session_id = :sessionId')
                ->andWhere('status = :status')
                ->setParameter('sessionId', $sessionId)
                ->setParameter('status', Session::COURSE_COACH)
                ->executeStatement();
        }
    }

    /**
     * Imports sessions from a CSV file, creating or updating sessions with related users and courses.
     *
     * @return array Contains the import result with errors, counters, and session IDs.
     */
    public static function importCSV(
        string $file,
        bool $updateSession,
        ?int $defaultUserId = null,
        ?Logger $logger = null,
        array $extraFields = [],
        ?string $extraFieldId = null,
        ?int $daysCoachAccessBeforeBeginning = null,
        ?int $daysCoachAccessAfterBeginning = null,
        int $sessionVisibility = 1,
        array $fieldsToAvoidUpdate = [],
        bool $deleteUsersNotInList = false,
        bool $updateCourseCoaches = false,
        bool $sessionWithCoursesModifier = false,
        bool $addOriginalCourseTeachersAsCourseSessionCoaches = true,
        bool $removeAllTeachersFromCourse = true,
        ?int $showDescription = null,
        array &$teacherBackupList = [],
        array &$groupBackup = []
    ): array {

        $sepCheck = Import::assertCommaSeparated($file, true);
        if ($sepCheck !== true) {
            return [
                'error_message'   => $sepCheck,
                'session_counter' => 0,
                'session_list'    => [],
            ];
        }

        $error_message = null;
        $session_counter = 0;
        $defaultUserId = empty($defaultUserId) ? api_get_user_id() : (int) $defaultUserId;
        $defaultUser = api_get_user_entity($defaultUserId);

        $eol = PHP_SAPI != 'cli' ? '<br />' : PHP_EOL;

        $debug = isset($logger);
        $tbl_session = Database::get_main_table(TABLE_MAIN_SESSION);
        $tbl_session_user = Database::get_main_table(TABLE_MAIN_SESSION_USER);
        $tbl_session_course = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);

        $rows = Import::csvToArray($file);
        if (empty($rows) || !is_array($rows)) {
            return [
                'error_message'   => get_lang('The specified file is not CSV format !'),
                'session_counter' => 0,
                'session_list'    => [],
            ];
        }

        $normalizeKey = static function (string $k): string {
            return trim(ltrim($k, "\xEF\xBB\xBF"));
        };

        $normalizedRows = [];
        foreach ($rows as $r) {
            $nr = [];
            foreach ($r as $k => $v) {
                $nr[$normalizeKey($k)] = $v;
            }
            $normalizedRows[] = $nr;
        }
        $rows = $normalizedRows;
        $first = $rows[0] ?? [];
        $required = ['SessionName', 'DateStart', 'DateEnd'];
        foreach ($required as $col) {
            if (!array_key_exists($col, $first)) {
                return [
                    'error_message'   => get_lang("The specified file doesn't contain all needed data !"),
                    'session_counter' => 0,
                    'session_list'    => [],
                ];
            }
        }

        $sessions = $rows;
        $sessionList = [];
        $report = [];
        foreach ($sessions as $enreg) {
            $user_counter = 0;
            $course_counter = 0;

            if (!empty($extraFields)) {
                foreach ($extraFields as $original => $to) {
                    $enreg[$to] = $enreg[$original] ?? null;
                }
            }

            $session_name = $enreg['SessionName'];

            if ($debug) {
                $logger->debug('---------------------------------------');
                $logger->debug("Sessions - Start process of session: $session_name");
                $logger->debug('---------------------------------------');
            }

            // Default visibility
            $visibilityAfterExpirationPerSession = $sessionVisibility;
            if (isset($enreg['VisibilityAfterExpiration'])) {
                $visibility = $enreg['VisibilityAfterExpiration'];
                switch ($visibility) {
                    case 'read_only':
                        $visibilityAfterExpirationPerSession = SESSION_VISIBLE_READ_ONLY;
                        break;
                    case 'accessible':
                        $visibilityAfterExpirationPerSession = SESSION_VISIBLE;
                        break;
                    case 'not_accessible':
                        $visibilityAfterExpirationPerSession = SESSION_INVISIBLE;
                        break;
                }
            }

            if (empty($session_name)) {
                continue;
            }

            $displayAccessStartDate = $enreg['DisplayStartDate'] ?? $enreg['DateStart'];
            $displayAccessEndDate = $enreg['DisplayEndDate'] ?? $enreg['DateEnd'];
            $coachAccessStartDate = $enreg['TutorStartDate'] ?? $enreg['CoachStartDate'] ?? $enreg['DateStart'];
            $coachAccessEndDate = $enreg['TutorEndDate'] ?? $enreg['CoachEndDate'] ?? $enreg['DateEnd'];
            $dateStart = date('Y-m-d H:i:s', strtotime(trim($enreg['DateStart'])));
            $displayAccessStartDate = date('Y-m-d H:i:s', strtotime(trim($displayAccessStartDate)));
            $coachAccessStartDate = date('Y-m-d H:i:s', strtotime(trim($coachAccessStartDate)));
            $dateEnd = self::normalizeDateEnd($enreg['DateEnd']);
            $displayAccessEndDate = self::normalizeDateEnd($displayAccessEndDate);
            $coachAccessEndDate = self::normalizeDateEnd($coachAccessEndDate);
            $session_category_id = $enreg['SessionCategory'] ?? null;
            $sessionDescription = $enreg['SessionDescription'] ?? null;
            $classes = isset($enreg['Classes']) ? explode('|', $enreg['Classes']) : [];
            $extraParams = [];
            if (!is_null($showDescription)) {
                $extraParams['show_description'] = intval($showDescription);
            }

            $coachBefore = '';
            $coachAfter = '';
            if (!empty($daysCoachAccessBeforeBeginning) && !empty($daysCoachAccessAfterBeginning)) {
                $date = new \DateTime($dateStart);
                $interval = new DateInterval('P'.$daysCoachAccessBeforeBeginning.'D');
                $date->sub($interval);
                $coachBefore = $date->format('Y-m-d h:i');
                $coachAccessStartDate = $coachBefore;
                $coachBefore = api_get_utc_datetime($coachBefore);

                $date = new \DateTime($dateEnd);
                $interval = new DateInterval('P'.$daysCoachAccessAfterBeginning.'D');
                $date->add($interval);
                $coachAfter = $date->format('Y-m-d h:i');
                $coachAccessEndDate = $coachAfter;
                $coachAfter = api_get_utc_datetime($coachAfter);
            }

            $dateStart = api_get_utc_datetime($dateStart);
            $dateEnd = api_get_utc_datetime($dateEnd);
            $displayAccessStartDate = api_get_utc_datetime($displayAccessStartDate);
            $displayAccessEndDate = api_get_utc_datetime($displayAccessEndDate);
            $coachAccessStartDate = api_get_utc_datetime($coachAccessStartDate);
            $coachAccessEndDate = api_get_utc_datetime($coachAccessEndDate);

            if (!empty($sessionDescription)) {
                $extraParams['description'] = $sessionDescription;
            }

            if (!empty($session_category_id)) {
                $extraParams['session_category_id'] = $session_category_id;
            }

            // Searching a general tutor.
            $tutorUsername = $enreg['Tutor'] ?? $enreg['Coach'] ?? '';
            if (!empty($tutorUsername)) {
                $coach_id = UserManager::get_user_id_from_username($tutorUsername);
                if (false === $coach_id) {
                    // If the tutor user does not exist, use the default user.
                    $coach_id = $defaultUserId;
                }
            } else {
                $coach_id = $defaultUserId;
            }

            $coach = api_get_user_entity($coach_id);

            $usersRaw = (string)($enreg['Users'] ?? '');
            $users = $usersRaw === ''
                ? []
                : array_values(array_filter(array_map('trim', explode('|', $usersRaw)), 'strlen'));
            $courses = isset($enreg['Courses']) && $enreg['Courses'] !== '' ? explode('|', $enreg['Courses']) : [];

            $deleteOnlyCourseCoaches = false;
            if (1 == count($courses)) {
                if ($logger) {
                    $logger->debug('Only one course: delete the old tutor list');
                }
                $deleteOnlyCourseCoaches = true;
            }

            if (!$updateSession) {
                // Create a session.
                $unique_name = false;
                $i = 0;
                // Change session name, verify that session doesn't exist.
                $suffix = null;
                while (!$unique_name) {
                    if ($i > 1) {
                        $suffix = ' - '.$i;
                    }
                    $existingId = Container::getEntityManager()->getConnection()->createQueryBuilder()
                        ->select('id')
                        ->from('session')
                        ->where('title = :title')
                        ->setParameter('title', $session_name.$suffix)
                        ->executeQuery()
                        ->fetchOne();
                    if ($existingId) {
                        $i++;
                    } else {
                        $unique_name = true;
                        $session_name .= $suffix;
                    }
                }

                $sessionParams = [
                    'title' => $session_name,
                    'access_start_date' => $dateStart,
                    'access_end_date' => $dateEnd,
                    'display_start_date' => $displayAccessStartDate,
                    'display_end_date' => $displayAccessEndDate,
                    'coach_access_start_date' => $coachAccessStartDate,
                    'coach_access_end_date' => $coachAccessEndDate,
                    'visibility' => $visibilityAfterExpirationPerSession,
                    'nbr_users' => 0,
                    'nbr_courses' => 0,
                    'nbr_classes' => 0,
                    'status' => 0,
                    'duration' => 0,
                ];

                if (!empty($extraParams)) {
                    $sessionParams = array_merge($sessionParams, $extraParams);
                }
                // Creating the session.
                $session_id = Database::insert($tbl_session, $sessionParams);
                $session = api_get_session_entity($session_id);
                if ($session_id) {

                    $em = Database::getManager();
                    // Processing a previous row can detach these entities (ORM 3 has no merge()): reload them.
                    $coach = $em->contains($coach) ? $coach : $em->find(User::class, (int) $coach->getId());
                    $defaultUser = $em->contains($defaultUser) ? $defaultUser : $em->find(User::class, (int) $defaultUser->getId());

                    $session->addUserInSession(Session::GENERAL_COACH, $coach);
                    $session->addUserInSession(Session::GENERAL_COACH, $defaultUser);
                    $em->flush();

                    foreach ($enreg as $key => $value) {
                        if ('extra_' === substr($key, 0, 6)) { //an extra field
                            self::update_session_extra_field_value($session_id, substr($key, 6), $value);
                        }
                    }
                    if ($debug) {
                        $logger->debug("Session created: #$session_id - $session_name");
                    }
                } else {
                    if ($debug) {
                        $message = "Sessions - Session NOT created: $session_name";
                        $logger->debug($message);
                        $report[] = $message;
                    }
                }
                $session_counter++;
            } else {
                $sessionId = null;
                if (isset($extraFields) && !empty($extraFields) && !empty($enreg['extra_'.$extraFieldId])) {
                    $sessionId = self::getSessionIdFromOriginalId($enreg['extra_'.$extraFieldId], $extraFieldId);
                    if (empty($sessionId)) {
                        $my_session_result = false;
                    } else {
                        $my_session_result = true;
                    }
                } else {
                    $my_session_result = self::get_session_by_name($enreg['SessionName']);
                }

                if (false === $my_session_result) {
                    // One more check
                    $sessionExistsWithName = self::get_session_by_name($session_name);
                    if ($sessionExistsWithName) {
                        if ($debug) {
                            $message = "Skip Session - Trying to update a session, but name already exists: $session_name";
                            $logger->debug($message);
                            $report[] = $message;
                        }
                        continue;
                    }

                    $sessionParams = [
                        'title' => $session_name,
                        'access_start_date' => $dateStart,
                        'access_end_date' => $dateEnd,
                        'display_start_date' => $displayAccessStartDate,
                        'display_end_date' => $displayAccessEndDate,
                        'coach_access_start_date' => $coachAccessStartDate,
                        'coach_access_end_date' => $coachAccessEndDate,
                        'visibility' => $visibilityAfterExpirationPerSession,
                        'nbr_users' => 0,
                        'nbr_courses' => 0,
                        'nbr_classes' => 0,
                        'status' => 0,
                        'duration' => 0,
                    ];

                    if (!empty($extraParams)) {
                        $sessionParams = array_merge($sessionParams, $extraParams);
                    }
                    $session_id = Database::insert($tbl_session, $sessionParams);

                    if ($session_id) {
                        $session = api_get_session_entity($session_id);

                        $session
                            ->addUserInSession(Session::GENERAL_COACH, $coach)
                            ->addUserInSession(Session::GENERAL_COACH, $defaultUser)
                        ;
                        Database::getManager()->flush();

                        foreach ($enreg as $key => $value) {
                            if ('extra_' == substr($key, 0, 6)) { //an extra field
                                self::update_session_extra_field_value($session_id, substr($key, 6), $value);
                            }
                        }
                        if ($debug) {
                            $logger->debug("Sessions - #$session_id created: $session_name");
                        }

                        self::importClearSessionRelations((int) $session_id, $updateCourseCoaches, $deleteOnlyCourseCoaches);
                    }
                } else {
                    // Updating the session.
                    $params = [
                        'access_start_date' => $dateStart,
                        'access_end_date' => $dateEnd,
                        'display_start_date' => $displayAccessStartDate,
                        'display_end_date' => $displayAccessEndDate,
                        'coach_access_start_date' => $coachAccessStartDate,
                        'coach_access_end_date' => $coachAccessEndDate,
                        'visibility' => $visibilityAfterExpirationPerSession,
                        'session_category_id' => $session_category_id,
                    ];

                    if (!empty($sessionDescription)) {
                        $params['description'] = $sessionDescription;
                    }

                    if (!empty($fieldsToAvoidUpdate)) {
                        foreach ($fieldsToAvoidUpdate as $field) {
                            unset($params[$field]);
                        }
                    }

                    if (isset($sessionId) && !empty($sessionId)) {
                        $session_id = $sessionId;
                        if (!self::canImportOverwriteSession((int) $session_id)) {
                            $error_message .= $eol.get_lang('Not allowed').': '.$session_name;
                            continue;
                        }
                        if (!empty($enreg['SessionName'])) {
                            $sessionExistsWithName = self::get_session_by_name($session_name);
                            if (false === $sessionExistsWithName) {
                                Container::getEntityManager()->getConnection()->createQueryBuilder()
                                    ->update('session')
                                    ->set('title', ':title')
                                    ->where('id = :id')
                                    ->setParameter('title', $enreg['SessionName'])
                                    ->setParameter('id', (int) $session_id)
                                    ->executeStatement();
                                $logger->debug(
                                    "Session #$session_id name IS updated with: '$session_name' External id: ".$enreg['extra_'.$extraFieldId]
                                );
                            } else {
                                $sessionExistsBesidesMe = self::sessionNameExistBesidesMySession(
                                    $session_id,
                                    $session_name
                                );
                                if (true === $sessionExistsBesidesMe) {
                                    if ($debug) {
                                        $message = "Skip Session. Error when update session Session #$session_id Name: '$session_name'. Other session has the same name. External id: ".$enreg['extra_'.$extraFieldId];
                                        $logger->debug($message);
                                        $report[] = $message;
                                    }
                                    continue;
                                } else {
                                    if ($debug) {
                                        $logger->debug(
                                            "Session #$session_id name is not updated because it didn't change (but update of other session values will continue) Name: '$session_name' External id: ".$enreg['extra_'.$extraFieldId]
                                        );
                                    }
                                }
                            }
                        }
                    } else {
                        $my_session_result = self::get_session_by_name($session_name);
                        $session_id = $my_session_result['id'];
                        if (!self::canImportOverwriteSession((int) $session_id)) {
                            $error_message .= $eol.get_lang('Not allowed').': '.$session_name;
                            continue;
                        }
                    }

                    if ($debug) {
                        $logger->debug("Session #$session_id to be updated: '$session_name'");
                    }

                    if ($session_id) {
                        $sessionInfo = api_get_session_info($session_id);
                        $params['show_description'] = (int) ($sessionInfo['show_description'] ?? $showDescription);

                        if (!empty($daysCoachAccessBeforeBeginning) && !empty($daysCoachAccessAfterBeginning)) {
                            if (empty($sessionInfo['nb_days_access_before_beginning']) ||
                                (!empty($sessionInfo['nb_days_access_before_beginning']) &&
                                    $sessionInfo['nb_days_access_before_beginning'] < $daysCoachAccessBeforeBeginning)
                            ) {
                                $params['coach_access_start_date'] = $coachBefore;
                            }

                            if (empty($sessionInfo['nb_days_access_after_end']) ||
                                (!empty($sessionInfo['nb_days_access_after_end']) &&
                                    $sessionInfo['nb_days_access_after_end'] < $daysCoachAccessAfterBeginning)
                            ) {
                                $params['coach_access_end_date'] = $coachAfter;
                            }
                        }

                        Database::update($tbl_session, $params, ['id = ?' => $session_id]);
                        Database::delete(
                            $tbl_session_user,
                            ['session_id = ? AND relation_type = ?' => [$session_id, Session::GENERAL_COACH]]
                        );

                        $em = Database::getManager();
                        $coach = $em->contains($coach) ? $coach : $em->find(User::class, (int) $coach->getId());
                        api_get_session_entity($session_id)->addUserInSession(Session::GENERAL_COACH, $coach);
                        $em->flush();

                        foreach ($enreg as $key => $value) {
                            if ('extra_' == substr($key, 0, 6)) { //an extra field
                                self::update_session_extra_field_value($session_id, substr($key, 6), $value);
                            }
                        }

                        if ($debug) {
                            $logger->debug("Session updated #$session_id");
                        }

                        self::importClearSessionRelations((int) $session_id, $updateCourseCoaches, $deleteOnlyCourseCoaches);
                    } else {
                        if ($debug) {
                            $logger->debug(
                                "Sessions - Session not found"
                            );
                        }
                    }
                }
                $session_counter++;
            }

            $sessionList[] = $session_id;

            // Adding the relationship "Session - User" for students
            $userList = [];
            if (is_array($users)) {
                $extraFieldValueCareer = new ExtraFieldValue('career');
                $careerList = isset($enreg['extra_careerid']) && !empty($enreg['extra_careerid']) ? $enreg['extra_careerid'] : [];
                $careerList = str_replace(['[', ']'], '', $careerList);
                if (!empty($careerList)) {
                    $careerList = explode(',', $careerList);
                    $finalCareerIdList = [];
                    foreach ($careerList as $careerId) {
                        $realCareerIdList = $extraFieldValueCareer->get_item_id_from_field_variable_and_field_value(
                            'external_career_id',
                            $careerId
                        );
                        if (isset($realCareerIdList['item_id'])) {
                            $finalCareerIdList[] = $realCareerIdList['item_id'];
                        }
                    }
                }

                foreach ($users as $user) {
                    $user_id = UserManager::get_user_id_from_username($user);
                    if (false !== $user_id) {
                        if (!empty($finalCareerIdList)) {
                            foreach ($finalCareerIdList as $careerId) {
                                UserManager::addUserCareer($user_id, $careerId);
                            }
                        }

                        $userEntity = api_get_user_entity($user_id);
                        $sessionEntity = api_get_session_entity($session_id);
                        $sessionEntity->addUserInSession(Session::STUDENT, $userEntity);

                        if ($debug) {
                            $logger->debug("Adding User #$user_id ($user) to session #$session_id");
                        }
                        $user_counter++;
                    }
                }
            }

            if ($deleteUsersNotInList) {
                // Getting user in DB in order to compare to the new list.
                $usersListInDatabase = self::get_users_by_session($session_id, 0);
                if (!empty($usersListInDatabase)) {
                    if (empty($userList)) {
                        foreach ($usersListInDatabase as $userInfo) {
                            self::unsubscribe_user_from_session($session_id, $userInfo['user_id']);
                        }
                    } else {
                        foreach ($usersListInDatabase as $userInfo) {
                            if (!in_array($userInfo['user_id'], $userList)) {
                                self::unsubscribe_user_from_session($session_id, $userInfo['user_id']);
                            }
                        }
                    }
                }
            }

            // See BT#6449
            $onlyAddFirstCoachOrTeacher = false;
            if ($sessionWithCoursesModifier) {
                if (count($courses) >= 2) {
                    // Only first teacher in course session;
                    $onlyAddFirstCoachOrTeacher = true;
                    // Remove all teachers from course.
                    $removeAllTeachersFromCourse = false;
                }
            }

            foreach ($courses as $course) {
                $courseArray = bracketsToArray($course);
                $course_code = $courseArray[0];

                if (CourseManager::course_exists($course_code)) {
                    $courseInfo = api_get_course_info($course_code);
                    $courseId = $courseInfo['real_id'];

                    // Adding the course to a session.
                    // A repeated course in the file is a no-op.
                    Database::insertIfAbsent(
                        'session_rel_course',
                        ['c_id' => (int) $courseId, 'session_id' => (int) $session_id, 'position' => 0, 'nbr_users' => 0],
                        ['session_id', 'c_id']
                    );

                    self::installCourse($session_id, $courseInfo['real_id']);

                    if ($debug) {
                        $logger->debug("Adding course '$course_code' to session #$session_id");
                    }

                    $course_counter++;
                    $course_coaches = array_values(
                        array_filter(
                            array_map('trim', explode(',', (string)($courseArray[1] ?? ''))),
                            'strlen'
                        )
                    );
                    $course_users = array_values(
                        array_filter(
                            array_map('trim', explode(',', (string)($courseArray[2] ?? ''))),
                            'strlen'
                        )
                    );

                    // Checking if the flag is set TeachersWillBeAddedAsCoachInAllCourseSessions (course_edit.php)
                    $addTeachersToSession = true;

                    if (array_key_exists('add_teachers_to_sessions_courses', $courseInfo)) {
                        $addTeachersToSession = $courseInfo['add_teachers_to_sessions_courses'];
                    }

                    // If any user provided for a course, use the users array.
                    if (empty($course_users)) {
                        if (!empty($userList)) {
                            self::subscribe_users_to_session_course(
                                $userList,
                                $session_id,
                                $course_code
                            );
                            if ($debug) {
                                $msg = "Adding student list ".implode(', #', $userList)." to course: '$course_code' and session #$session_id";
                                $logger->debug($msg);
                            }
                        }
                    }

                    // Adding coaches to session course user.
                    if (!empty($course_coaches)) {
                        $savedCoaches = [];
                        // only edit if add_teachers_to_sessions_courses is set.
                        if ($addTeachersToSession) {
                            if ($addOriginalCourseTeachersAsCourseSessionCoaches) {
                                // Adding course teachers as course session teachers.
                                $alreadyAddedTeachers = CourseManager::get_teacher_list_from_course_code(
                                    $course_code
                                );

                                if (!empty($alreadyAddedTeachers)) {
                                    $teachersToAdd = [];
                                    foreach ($alreadyAddedTeachers as $user) {
                                        $teachersToAdd[] = $user['username'];
                                    }
                                    $course_coaches = array_merge(
                                        $course_coaches,
                                        $teachersToAdd
                                    );
                                }
                            }

                            foreach ($course_coaches as $course_coach) {
                                $coach_id = UserManager::get_user_id_from_username($course_coach);
                                if (false !== $coach_id) {
                                    // Just insert new coaches
                                    self::updateCoaches(
                                        $session_id,
                                        $courseId,
                                        [$coach_id],
                                        false
                                    );

                                    if ($debug) {
                                        $logger->debug("Adding course tutor: user #$coach_id ($course_coach) to course: '$course_code' and session #$session_id");
                                    }
                                    $savedCoaches[] = $coach_id;
                                } else {
                                    $badCoach = trim((string)$course_coach);
                                    $error_message .= get_lang("This user doesn't exist").': "'.$badCoach.'"'.$eol;
                                }
                            }
                        }

                        // Custom courses/session coaches
                        $teacherToAdd = null;
                        // Only one coach is added.
                        if (true == $onlyAddFirstCoachOrTeacher) {
                            if ($debug) {
                                $logger->debug("onlyAddFirstCoachOrTeacher : true");
                            }

                            foreach ($course_coaches as $course_coach) {
                                $coach_id = UserManager::get_user_id_from_username($course_coach);
                                if (false !== $coach_id) {
                                    $teacherToAdd = $coach_id;
                                    break;
                                }
                            }

                            // Un subscribe everyone that's not in the list.
                            $teacherList = CourseManager::get_teacher_list_from_course_code($course_code);
                            if (!empty($teacherList)) {
                                foreach ($teacherList as $teacher) {
                                    if ($teacherToAdd != $teacher['user_id']) {
                                        self::importBackupTeacherRows(
                                            (int) $teacher['user_id'],
                                            $course_code,
                                            (int) $courseId,
                                            $teacherBackupList,
                                            $groupBackup
                                        );

                                        CourseManager::unsubscribe_user(
                                            $teacher['user_id'],
                                            $course_code
                                        );

                                        if ($debug) {
                                            $logger->debug("Delete user #".$teacher['user_id']." from base course: $course_code");
                                        }
                                    }
                                }
                            }

                            if (!empty($teacherToAdd)) {
                                self::updateCoaches(
                                    $session_id,
                                    $courseId,
                                    [$teacherToAdd],
                                    true
                                );

                                if ($debug) {
                                    $logger->debug("Add tutor #$teacherToAdd to course $courseId and session $session_id");
                                }

                                $userCourseCategory = '';
                                if (isset($teacherBackupList[$teacherToAdd]) &&
                                    isset($teacherBackupList[$teacherToAdd][$course_code])
                                ) {
                                    $courseUserData = $teacherBackupList[$teacherToAdd][$course_code];
                                    $userCourseCategory = $courseUserData['user_course_cat'];
                                }

                                CourseManager::subscribeUser(
                                    $teacherToAdd,
                                    $courseId,
                                    COURSEMANAGER,
                                    0,
                                    $userCourseCategory
                                );

                                if ($debug) {
                                    $logger->debug("Subscribe user #$teacherToAdd as teacher in course $course_code with user userCourseCategory $userCourseCategory");
                                }

                                if (isset($groupBackup['user'][$teacherToAdd]) &&
                                    isset($groupBackup['user'][$teacherToAdd][$course_code]) &&
                                    !empty($groupBackup['user'][$teacherToAdd][$course_code])
                                ) {
                                    foreach ($groupBackup['user'][$teacherToAdd][$course_code] as $data) {
                                        GroupManager::subscribeUsers(
                                            $teacherToAdd,
                                            api_get_group_entity($data['group_id']),
                                            $data['c_id']
                                        );
                                    }
                                }

                                if (isset($groupBackup['tutor'][$teacherToAdd]) &&
                                    isset($groupBackup['tutor'][$teacherToAdd][$course_code]) &&
                                    !empty($groupBackup['tutor'][$teacherToAdd][$course_code])
                                ) {
                                    foreach ($groupBackup['tutor'][$teacherToAdd][$course_code] as $data) {
                                        GroupManager::subscribeTutors(
                                            $teacherToAdd,
                                            api_get_group_entity($data['group_id']),
                                            $data['c_id']
                                        );
                                    }
                                }
                            }
                        }

                        // See BT#6449#note-195
                        // All coaches are added.
                        if ($removeAllTeachersFromCourse) {
                            if ($debug) {
                                $logger->debug("removeAllTeachersFromCourse true");
                            }
                            $teacherToAdd = null;
                            foreach ($course_coaches as $course_coach) {
                                $coach_id = UserManager::get_user_id_from_username(
                                    $course_coach
                                );
                                if (false !== $coach_id) {
                                    $teacherToAdd[] = $coach_id;
                                }
                            }

                            if (!empty($teacherToAdd)) {
                                // Deleting all course teachers and adding the only coach as teacher.
                                $teacherList = CourseManager::get_teacher_list_from_course_code($course_code);

                                if (!empty($teacherList)) {
                                    foreach ($teacherList as $teacher) {
                                        if (!in_array($teacher['user_id'], $teacherToAdd)) {
                                            self::importBackupTeacherRows(
                                                (int) $teacher['user_id'],
                                                $course_code,
                                                (int) $courseId,
                                                $teacherBackupList,
                                                $groupBackup
                                            );

                                            CourseManager::unsubscribe_user(
                                                $teacher['user_id'],
                                                $course_code
                                            );

                                            if ($debug) {
                                                $logger->debug("Delete user #".$teacher['user_id']." from base course: $course_code");
                                            }
                                        }
                                    }
                                }

                                foreach ($teacherToAdd as $teacherId) {
                                    $userCourseCategory = '';
                                    if (isset($teacherBackupList[$teacherId]) &&
                                        isset($teacherBackupList[$teacherId][$course_code])
                                    ) {
                                        $courseUserData = $teacherBackupList[$teacherId][$course_code];
                                        $userCourseCategory = $courseUserData['user_course_cat'];
                                    }

                                    CourseManager::subscribeUser(
                                        $teacherId,
                                        $courseInfo['real_id'],
                                        COURSEMANAGER,
                                        0,
                                        $userCourseCategory
                                    );

                                    if ($debug) {
                                        $logger->debug("Add user as teacher #".$teacherId." in base course: $course_code with userCourseCategory: $userCourseCategory");
                                    }

                                    if (isset($groupBackup['user'][$teacherId]) &&
                                        isset($groupBackup['user'][$teacherId][$course_code]) &&
                                        !empty($groupBackup['user'][$teacherId][$course_code])
                                    ) {
                                        foreach ($groupBackup['user'][$teacherId][$course_code] as $data) {
                                            GroupManager::subscribeUsers(
                                                $teacherId,
                                                api_get_group_entity($data['group_id']),
                                                $data['c_id']
                                            );
                                        }
                                    }

                                    if (isset($groupBackup['tutor'][$teacherId]) &&
                                        isset($groupBackup['tutor'][$teacherId][$course_code]) &&
                                        !empty($groupBackup['tutor'][$teacherId][$course_code])
                                    ) {
                                        foreach ($groupBackup['tutor'][$teacherId][$course_code] as $data) {
                                            GroupManager::subscribeTutors(
                                                $teacherId,
                                                api_get_group_entity($data['group_id']),
                                                $data['c_id']
                                            );
                                        }
                                    }
                                }
                            }
                        }

                        // Continue default behaviour.
                        if (false == $onlyAddFirstCoachOrTeacher) {
                            // Checking one more time see BT#6449#note-149
                            $coaches = self::getCoachesByCourseSession($session_id, $courseId);
                            // Update coaches if only there's 1 course see BT#6449#note-189
                            if (empty($coaches) || 1 == count($courses)) {
                                foreach ($course_coaches as $course_coach) {
                                    $course_coach = trim($course_coach);
                                    $coach_id = UserManager::get_user_id_from_username($course_coach);
                                    if (false !== $coach_id) {
                                        // Just insert new coaches
                                        self::updateCoaches(
                                            $session_id,
                                            $courseId,
                                            [$coach_id],
                                            false
                                        );

                                        if ($debug) {
                                            $logger->debug("Sessions - Adding course tutor: user #$coach_id ($course_coach) to course: '$course_code' and session #$session_id");
                                        }
                                        $savedCoaches[] = $coach_id;
                                    } else {
                                        $badCoach = trim((string)$course_coach);
                                        $error_message .= get_lang("This user doesn't exist").': "'.$badCoach.'"'.$eol;
                                    }
                                }
                            }
                        }
                    }

                    // Adding Students, updating relationship "Session - Course - User".
                    $course_users = array_filter($course_users);
                    if (!empty($course_users)) {
                        foreach ($course_users as $user) {
                            $user_id = UserManager::get_user_id_from_username($user);

                            if (false !== $user_id) {
                                self::subscribe_users_to_session_course(
                                    [$user_id],
                                    $session_id,
                                    $course_code
                                );
                                if ($debug) {
                                    $logger->debug("Adding student: user #$user_id ($user) to course: '$course_code' and session #$session_id");
                                }
                            } else {
                                $badUser = trim((string)$user);
                                $error_message .= get_lang("This user doesn't exist").': "'.$badUser.'"'.$eol;
                            }
                        }
                    }
                    $inserted_in_course[$course_code] = $courseInfo['title'];
                }
            }
            $access_url_id = api_get_current_access_url_id();
            UrlManager::add_session_to_url($session_id, $access_url_id);
            Container::getEntityManager()->getConnection()->createQueryBuilder()
                ->update('session')
                ->set('nbr_users', ':users')
                ->set('nbr_courses', ':courses')
                ->where('id = :id')
                ->setParameter('users', $user_counter)
                ->setParameter('courses', $course_counter)
                ->setParameter('id', (int) $session_id)
                ->executeStatement();

            self::addClassesByName($session_id, $classes, false);

            if ($debug) {
                $logger->debug("End process session #$session_id -------------------- ");
            }
        }

        if (!empty($report)) {
            if ($debug) {
                $logger->debug("--Summary--");
                foreach ($report as $line) {
                    $logger->debug($line);
                }
            }
        }

        return [
            'error_message' => $error_message,
            'session_counter' => $session_counter,
            'session_list' => $sessionList,
        ];
    }

    /**
     * Imports sessions from an XML file and returns the result of the operation.
     */
    public static function importXML(
        string $file,
        bool $updateSession = false,
        int $defaultUserId = null,
        bool $sendMail = false,
        int $sessionVisibility = SESSION_VISIBLE,
        array &$insertedInCourse = [],
        ?string &$errorMessage = ''
    ): array {
        $defaultUserId = $defaultUserId ?? api_get_user_id();
        $tblSession = Database::get_main_table(TABLE_MAIN_SESSION);
        $tblSessionCourse = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
        $tblSessionCourseUser = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);

        $sessionCounter = 0;
        $sessionList = [];

        $content = file_get_contents($file);
        $content = api_utf8_encode_xml($content);
        $root = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);

        if (!is_object($root)) {
            $errorMessage .= get_lang('XML document is not valid');
            return [];
        }

        // === USERS ===
        if (isset($root->Users->User)) {
            foreach ($root->Users->User as $nodeUser) {
                $username = trim(api_utf8_decode($nodeUser->Username));
                $password = api_utf8_decode($nodeUser->Password);
                $firstname = api_utf8_decode($nodeUser->Firstname);
                $lastname = api_utf8_decode($nodeUser->Lastname);
                $email = trim(api_utf8_decode($nodeUser->Email));
                $officialCode = trim(api_utf8_decode($nodeUser->OfficialCode));
                $phone = trim(api_utf8_decode($nodeUser->Phone));
                $statusStr = strtolower(trim(api_utf8_decode($nodeUser->Status)));
                $status = $statusStr === 'teacher' ? 1 : 5;

                if (Container::getUserRepository()->isUsernameAvailable($username)) {
                    if (empty($password)) {
                        $password = api_generate_password();
                    }
                    UserManager::create_user(
                        $firstname,
                        $lastname,
                        $status,
                        $email,
                        $username,
                        $password,
                        $officialCode,
                        null,
                        $phone,
                        null,
                        [UserAuthSource::PLATFORM],
                        null,
                        1,
                        0,
                        null,
                        null,
                        $sendMail
                    );
                } else {
                    $userId = UserManager::get_user_id_from_username($username);
                    if ($userId) {
                        UserManager::update_user(
                            $userId,
                            $firstname,
                            $lastname,
                            $username,
                            $password,
                            [],
                            $email,
                            $status,
                            $officialCode,
                            $phone,
                            null,
                            null,
                            1,
                            null,
                            0
                        );
                    }
                }
            }
        }

        // === COURSES ===
        if (isset($root->Courses->Course)) {
            foreach ($root->Courses->Course as $nodeCourse) {
                $courseCode = api_utf8_decode($nodeCourse->CourseCode);
                $courseTitle = api_utf8_decode($nodeCourse->CourseTitle ?: $courseCode);
                $courseLang = api_utf8_decode($nodeCourse->CourseLanguage);
                $teacherUsername = trim(api_utf8_decode($nodeCourse->CourseTeacher));

                $teacherId = UserManager::get_user_id_from_username($teacherUsername) ?: $defaultUserId;

                if (!CourseManager::course_exists($courseCode)) {
                    CourseManager::create_course([
                        'wanted_code' => $courseCode,
                        'title' => $courseTitle,
                        'course_language' => $courseLang,
                        'user_id' => $defaultUserId,
                        'teachers' => $teacherId,
                    ]);
                }
            }
        }

        // === SESSIONS ===
        if (isset($root->Session)) {
            foreach ($root->Session as $nodeSession) {
                $sessionName = trim(api_utf8_decode($nodeSession->SessionName));
                $tutorNode = isset($nodeSession->Tutor) ? $nodeSession->Tutor : $nodeSession->Coach;
                $coachUsername = trim(api_utf8_decode((string) $tutorNode));
                $coachId = UserManager::get_user_id_from_username($coachUsername) ?: $defaultUserId;
                $dateStart = api_utf8_decode($nodeSession->DateStart);
                $dateEnd = api_utf8_decode($nodeSession->DateEnd);
                $sessionCategoryId = (int) trim(api_utf8_decode($nodeSession->SessionCategory));
                $categoryExists = false;
                if (!empty($sessionCategoryId)) {
                    $result = Database::select(
                        'id',
                        Database::get_main_table(TABLE_MAIN_SESSION_CATEGORY),
                        ['where' => ['id = ?' => $sessionCategoryId]],
                        'first'
                    );

                    $categoryExists = !empty($result);
                }
                if (!$categoryExists) {
                    $sessionCategoryId = null;
                }
                $visibilityStr = strtolower(api_utf8_decode($nodeSession->VisibilityAfterExpiration));
                $visibility = match ($visibilityStr) {
                    'read_only' => SESSION_VISIBLE_READ_ONLY,
                    'not_accessible' => SESSION_INVISIBLE,
                    default => $sessionVisibility,
                };

                // Normalize dates
                $dateStart = date('Y-m-d H:i:s', strtotime($dateStart));
                $dateEnd = date('Y-m-d H:i:s', strtotime($dateEnd));

                $sessionId = null;
                $mySession = SessionManager::get_session_by_name($sessionName);

                if ($updateSession && $mySession) {
                    $sessionId = $mySession['id'];
                    if (!self::canImportOverwriteSession((int) $sessionId)) {
                        $errorMessage .= get_lang('Not allowed').': '.$sessionName.' ';
                        continue;
                    }
                    Database::update($tblSession, [
                        'access_start_date' => $dateStart,
                        'access_end_date' => $dateEnd,
                        'visibility' => $visibility,
                        'session_category_id' => $sessionCategoryId,
                    ], ['id = ?' => $sessionId]);

                    $connection = Container::getEntityManager()->getConnection();
                    foreach (['session_rel_user', 'session_rel_course', 'session_rel_course_rel_user'] as $relationTable) {
                        $connection->createQueryBuilder()
                            ->delete($relationTable)
                            ->where('session_id = :sessionId')
                            ->setParameter('sessionId', (int) $sessionId)
                            ->executeStatement();
                    }
                } else {
                    $sessionId = Database::insert($tblSession, [
                        'title' => $sessionName,
                        'access_start_date' => $dateStart,
                        'access_end_date' => $dateEnd,
                        'visibility' => $visibility,
                        'nbr_users' => 0,
                        'nbr_courses' => 0,
                        'nbr_classes' => 0,
                        'status' => 0,
                        'duration' => 0,
                        'session_category_id' => $sessionCategoryId,
                    ]);
                }

                if ($sessionId) {
                    self::addUserRelationIfAbsent((int) $sessionId, (int) $coachId, Session::GENERAL_COACH);

                    self::addUserRelationIfAbsent((int) $sessionId, (int) $defaultUserId, Session::SESSION_ADMIN);
                    $sessionCounter++;
                    $sessionList[] = $sessionId;
                }

                // Add Users to session
                foreach ($nodeSession->User as $nodeUser) {
                    $username = UserManager::purify_username(api_utf8_decode($nodeUser));
                    $userId = UserManager::get_user_id_from_username($username);
                    if ($userId) {
                        self::addUserRelationIfAbsent((int) $sessionId, (int) $userId, Session::STUDENT);
                    }
                }

                // Add Courses to session
                foreach ($nodeSession->Course as $nodeCourse) {
                    $courseCode = api_utf8_decode($nodeCourse->CourseCode);
                    $courseInfo = api_get_course_info($courseCode);
                    if ($courseInfo) {
                        $courseId = $courseInfo['real_id'];
                        Database::insert($tblSessionCourse, [
                            'c_id' => $courseId,
                            'session_id' => $sessionId,
                            'nbr_users' => 0,
                            'position' => 0,
                        ]);
                        $tutorNode = isset($nodeCourse->Tutor) ? $nodeCourse->Tutor : $nodeCourse->Coach;
                        $courseCoachUsernames = explode(',', (string) $tutorNode);
                        foreach ($courseCoachUsernames as $coachUname) {
                            $coachId = UserManager::get_user_id_from_username(trim($coachUname));
                            if ($coachId) {
                                Database::insert($tblSessionCourseUser, [
                                    'user_id' => $coachId,
                                    'c_id' => $courseId,
                                    'session_id' => $sessionId,
                                    'status' => Session::COURSE_COACH,
                                    'visibility' => 1,
                                    'legal_agreement' => 0,
                                    'progress' => 0,
                                ]);
                            }
                        }

                        // Users in the course
                        $userCounter = 0;
                        foreach ($nodeCourse->User as $userNode) {
                            $username = UserManager::purify_username(api_utf8_decode($userNode));
                            $userId = UserManager::get_user_id_from_username($username);
                            if ($userId) {
                                self::addUserRelationIfAbsent((int) $sessionId, (int) $userId, Session::STUDENT);
                                Database::insert($tblSessionCourseUser, [
                                    'user_id' => $userId,
                                    'c_id' => $courseId,
                                    'session_id' => $sessionId,
                                    'status' => Session::STUDENT,
                                    'visibility' => 1,
                                    'legal_agreement' => 0,
                                    'progress' => 0,
                                ]);
                                $userCounter++;
                            }
                        }

                        Database::update(
                            $tblSessionCourse,
                            ['nbr_users' => $userCounter],
                            ['c_id = ? AND session_id = ?' => [$courseId, $sessionId]],
                        );
                    }
                }

                Database::update($tblSession, [
                    'nbr_users' => count($nodeSession->User),
                    'nbr_courses' => count($nodeSession->Course),
                ], ['id = ?' => $sessionId]);

                UrlManager::add_session_to_url($sessionId, api_get_current_access_url_id());
            }
        }

        return [
            'session_counter' => $sessionCounter,
            'session_list' => $sessionList,
        ];
    }

    /**
     * Normalizes the end date format to include time if missing.
     */
    private static function normalizeDateEnd(string $date): string
    {
        $dt = new \DateTime(trim($date));
        if ($dt->format('H:i:s') === '00:00:00') {
            $dt->setTime(23, 59, 59);
        }
        return $dt->format('Y-m-d H:i:s');
    }

    /**
     * @param int $sessionId
     * @param int $courseId
     *
     * @return array
     */
    public static function getCoachesByCourseSession($sessionId, $courseId)
    {
        $sessionId = (int) $sessionId;
        $courseId = (int) $courseId;

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(scru.user) AS user_id')
            ->from(SessionRelCourseRelUser::class, 'scru')
            ->where('IDENTITY(scru.session) = :sessionId')
            ->andWhere('IDENTITY(scru.course) = :courseId')
            ->andWhere('scru.status = :status')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('status', Session::COURSE_COACH)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'user_id');
    }

    /**
     * @param int    $sessionId
     * @param int    $courseId
     * @param string $separator
     *
     * @return string
     */
    public static function getCoachesByCourseSessionToString(
        $sessionId,
        $courseId,
        $separator = ''
    ) {
        $coaches = self::getCoachesByCourseSession($sessionId, $courseId);
        $list = [];
        if (!empty($coaches)) {
            foreach ($coaches as $coachId) {
                $userInfo = api_get_user_info($coachId);
                if ($userInfo) {
                    $list[] = $userInfo['complete_name'];
                }
            }
        }

        $separator = empty($separator) ? CourseManager::USER_SEPARATOR : $separator;

        return array_to_string($list, $separator);
    }

    /**
     * Get all coaches added in the session - course relationship.
     *
     * @param int $sessionId
     *
     * @return array
     */
    public static function getCoachesBySession($sessionId)
    {
        $sessionId = (int) $sessionId;

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT IDENTITY(scru.user) AS user_id')
            ->from(SessionRelCourseRelUser::class, 'scru')
            ->where('IDENTITY(scru.session) = :sessionId')
            ->andWhere('scru.status = :status')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('status', Session::COURSE_COACH)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'user_id');
    }

    /**
     * @param int $userId
     *
     * @return array
     */
    public static function getAllCoursesFromAllSessionFromDrh($userId)
    {
        $sessions = self::get_sessions_followed_by_drh($userId);
        $coursesFromSession = [];
        if (!empty($sessions)) {
            foreach ($sessions as $session) {
                $courseList = self::get_course_list_by_session_id($session['id']);
                foreach ($courseList as $course) {
                    $coursesFromSession[] = $course['code'];
                }
            }
        }

        return $coursesFromSession;
    }

    /**
     * getAllCoursesFromAllSessions.
     *
     * @return array
     */
    public static function getAllCoursesFromAllSessions()
    {
        $sessions = self::get_sessions_list();
        $coursesFromSession = [];
        if (!empty($sessions)) {
            foreach ($sessions as $session) {
                $courseList = self::get_course_list_by_session_id($session['id']);
                foreach ($courseList as $course) {
                    $coursesFromSession[$course['code'].':'.$session['id']] = $course['visual_code'].' - '.$course['title'].' ('.$session['title'].')';
                }
            }
        }

        return $coursesFromSession;
    }

    /**
     * Return user id list or count of users depending of the $getCount parameter.
     *
     * @param string $status
     * @param int    $userId
     * @param bool   $getCount
     * @param int    $from
     * @param int    $numberItems
     * @param string $column
     * @param string $direction
     * @param string $keyword
     * @param string $active
     * @param string $lastConnectionDate
     * @param array  $sessionIdList
     * @param array  $studentIdList
     * @param int    $filterByStatus
     *
     * @return array|int
     */
    public static function getAllUsersFromCoursesFromAllSessionFromStatus(
        $status,
        $userId,
        $getCount = false,
        $from = null,
        $numberItems = null,
        $column = '',
        $direction = 'asc',
        $keyword = null,
        $active = null,
        $lastConnectionDate = null,
        $sessionIdList = [],
        $studentIdList = [],
        $filterByStatus = null
    ) {
        $filterByStatus = (int) $filterByStatus;
        $userId = (int) $userId;

        if (empty($column)) {
            $column = 'u.lastname';
            if (api_is_western_name_order()) {
                $column = 'u.firstname';
            }
        }
        $direction = in_array(strtolower($direction), ['asc', 'desc']) ? $direction : 'asc';

        $urlId = api_get_current_access_url_id();

        $sessionIds = null;
        $courseIds = null;
        $userIds = null;

        $courseList = CourseManager::get_courses_followed_by_drh($userId, DRH);
        if (!empty($courseList)) {
            $courseIds = array_map('intval', array_column($courseList, 'id'));
        }

        // Classic DRH
        if (empty($studentIdList)) {
            $studentListFollowed = UserManager::get_users_followed_by_drh(
                $userId,
                $filterByStatus,
                true,
                false
            );
            if (!empty($studentListFollowed)) {
                $userIds = array_map('intval', array_keys($studentListFollowed));
            }
        } else {
            $userIds = array_map('intval', $studentIdList);
        }

        switch ($status) {
            case 'admin':
            case 'drh':
                break;
            case 'drh_all':
                // Show all by DRH
                if (empty($sessionIdList)) {
                    $sessionListFollowed = self::get_sessions_followed_by_drh(
                        $userId,
                        null,
                        null,
                        false,
                        true
                    );

                    if (!empty($sessionListFollowed)) {
                        $sessionIdList = array_column($sessionListFollowed, 'id');
                    }
                }

                // A manager who follows no session (or no course) sees the users of none: the condition is never dropped.
                $sessionIds = !empty($sessionIdList) ? array_map('intval', $sessionIdList) : [];
                $courseIds = $courseIds ?? [];

                break;
            case 'teacher':
            case 'session_admin':
                $sessionIds = array_map(
                    fn(Session $session) => $session->getId(),
                    api_get_user_entity($userId)->getSessionsAsGeneralCoach()
                );
                $userIds = null;
                break;
        }

        $connection = Container::getEntityManager()->getConnection();

        // Conditions on the user, shared by the three selects. The two zero-date tests of the last connection
        // were redundant (a zero date is lower than any date), so they are no longer written.
        $applyUserConditions = function (QueryBuilder $qb) use ($active, $filterByStatus, $lastConnectionDate, $keyword): void {
            $qb->andWhere('u.active <> :softDeleted')
                ->setParameter('softDeleted', USER_SOFT_DELETED);

            if (isset($active)) {
                $qb->andWhere('u.active = :active')
                    ->setParameter('active', (int) $active);
            }

            if (!empty($filterByStatus)) {
                $qb->andWhere('u.status = :userStatus')
                    ->setParameter('userStatus', $filterByStatus);
            }

            if (!empty($lastConnectionDate)) {
                $qb->andWhere('(u.last_login IS NULL OR u.last_login <= :lastConnectionDate)')
                    ->setParameter('lastConnectionDate', $lastConnectionDate);
            }

            if (!empty($keyword)) {
                $qb->andWhere(
                    '(u.username LIKE :keyword OR u.firstname LIKE :keyword OR u.lastname LIKE :keyword'
                    .' OR u.official_code LIKE :keyword OR u.email LIKE :keyword)'
                )->setParameter('keyword', '%'.$keyword.'%');
            }
        };

        $newSelect = function () use ($connection, $applyUserConditions): QueryBuilder {
            $qb = $connection->createQueryBuilder()->select('DISTINCT u.id')->from('user', 'u');
            $applyUserConditions($qb);

            return $qb;
        };

        // The three selects of the former UNION: they are run apart and merged (without duplicates) here. Every
        // id list is cut in chunks so that no query exceeds the placeholder limit of the database.
        $chunks = static fn (?array $list): array => null === $list ? [null] : array_chunk($list, self::$inListChunkSize);

        $found = [];
        $collect = function (QueryBuilder $qb) use (&$found): void {
            foreach ($qb->executeQuery()->fetchFirstColumn() as $id) {
                $found[(int) $id] = true;
            }
        };
        $restrictUsers = static function (QueryBuilder $qb, ?array $chunk): void {
            if (null !== $chunk) {
                $qb->andWhere('u.id IN (:userIds)')
                    ->setParameter('userIds', $chunk, ArrayParameterType::INTEGER);
            }
        };

        // An empty list of sessions (or of courses) selects nobody in its branch.
        if ([] !== $sessionIds) {
            foreach ($chunks($sessionIds) as $sessionChunk) {
                foreach ($chunks($userIds) as $userChunk) {
                    $qb = $newSelect()
                        ->innerJoin('u', 'session_rel_course_rel_user', 'su', 'u.id = su.user_id')
                        ->innerJoin('su', 'session', 's', 's.id = su.session_id')
                        ->innerJoin('s', 'access_url_rel_session', 'url', 'url.session_id = s.id')
                        ->andWhere('url.access_url_id = :urlId')
                        ->setParameter('urlId', $urlId);
                    if (null !== $sessionChunk) {
                        $qb->andWhere('s.id IN (:sessionIds)')
                            ->setParameter('sessionIds', $sessionChunk, ArrayParameterType::INTEGER);
                    }
                    $restrictUsers($qb, $userChunk);
                    $collect($qb);
                }
            }
        }

        if ([] !== $courseIds) {
            foreach ($chunks($courseIds) as $courseChunk) {
                foreach ($chunks($userIds) as $userChunk) {
                    $qb = $newSelect()
                        ->innerJoin('u', 'course_rel_user', 'cu', 'u.id = cu.user_id')
                        ->innerJoin('cu', 'course', 'c', 'cu.c_id = c.id')
                        ->innerJoin('c', 'access_url_rel_course', 'url', 'url.c_id = c.id')
                        ->andWhere('url.access_url_id = :urlId')
                        ->setParameter('urlId', $urlId);
                    if (null !== $courseChunk) {
                        $qb->andWhere('c.id IN (:courseIds)')
                            ->setParameter('courseIds', $courseChunk, ArrayParameterType::INTEGER);
                    }
                    $restrictUsers($qb, $userChunk);
                    $collect($qb);
                }
            }
        }

        // The followed students themselves, even when they are in no session nor course.
        if (!empty($userIds)) {
            foreach ($chunks($userIds) as $userChunk) {
                $qb = $newSelect()
                    ->innerJoin('u', 'access_url_rel_user', 'url', 'url.user_id = u.id')
                    ->andWhere('url.access_url_id = :urlId')
                    ->setParameter('urlId', $urlId);
                $restrictUsers($qb, $userChunk);
                $collect($qb);
            }
        }

        $found = array_keys($found);

        if ($getCount) {
            return count($found);
        }

        if (empty($found)) {
            return [];
        }

        // Allowlist for the sort: any column of the user table ("u." prefix and "user_id" alias accepted).
        $column = preg_replace('/^u\./', '', (string) $column);
        if ('user_id' === $column) {
            $column = 'id';
        }
        $userColumns = Container::getEntityManager()->getClassMetadata(User::class)->getColumnNames();
        if (!in_array($column, $userColumns, true)) {
            $column = api_is_western_name_order() ? 'firstname' : 'lastname';
        }

        $offset = isset($from) && isset($numberItems) ? (int) $from : 0;
        $length = isset($from) && isset($numberItems) ? (int) $numberItems : null;

        if (count($found) > self::$inListChunkSize) {
            // Too many ids for one IN list: read every user id in the requested order and keep the found ones.
            $wanted = array_flip($found);
            $ordered = $connection->createQueryBuilder()
                ->select('u.id')
                ->from('user', 'u')
                ->orderBy('u.'.$column, $direction)
                ->addOrderBy('u.id', 'ASC')
                ->executeQuery()
                ->fetchFirstColumn();
            $rows = [];
            foreach ($ordered as $id) {
                if (isset($wanted[(int) $id])) {
                    $rows[] = ['id' => (int) $id, 'user_id' => (int) $id];
                }
            }

            return array_slice($rows, $offset, $length);
        }

        $qb = $connection->createQueryBuilder()
            ->select('u.id AS id', 'u.id AS user_id')
            ->from('user', 'u')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $found, ArrayParameterType::INTEGER)
            ->orderBy('u.'.$column, $direction)
            ->addOrderBy('u.id', 'ASC');

        if (null !== $length) {
            $qb->setFirstResult($offset)->setMaxResults($length);
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * @param int   $sessionId
     * @param int   $courseId
     * @param array $coachList
     * @param bool  $deleteCoachesNotInList
     */
    public static function updateCoaches(
        $sessionId,
        $courseId,
        $coachList,
        $deleteCoachesNotInList = false
    ) {
        $currentCoaches = self::getCoachesByCourseSession($sessionId, $courseId);

        if (!empty($coachList)) {
            foreach ($coachList as $userId) {
                self::set_coach_to_course_session($userId, $sessionId, $courseId);
            }
        }

        if ($deleteCoachesNotInList) {
            if (!empty($coachList)) {
                $coachesToDelete = array_diff($currentCoaches, $coachList);
            } else {
                $coachesToDelete = $currentCoaches;
            }

            if (!empty($coachesToDelete)) {
                foreach ($coachesToDelete as $userId) {
                    self::set_coach_to_course_session(
                        $userId,
                        $sessionId,
                        $courseId,
                        true
                    );
                }
            }
        }
    }

    /**
     * @param array $sessions
     * @param array $sessionsDestination
     *
     * @return array
     */
    public static function copyStudentsFromSession($sessions, $sessionsDestination)
    {
        $messages = [];
        if (!empty($sessions)) {
            foreach ($sessions as $sessionId) {
                $sessionInfo = self::fetch($sessionId);
                $userList = self::get_users_by_session($sessionId, 0);
                if (!empty($userList)) {
                    $newUserList = [];
                    $userToString = null;
                    foreach ($userList as $userInfo) {
                        $newUserList[] = $userInfo['user_id'];
                        $userToString .= $userInfo['firstname'].' '.$userInfo['lastname'].'<br />';
                    }

                    if (!empty($sessionsDestination)) {
                        foreach ($sessionsDestination as $sessionDestinationId) {
                            $sessionDestinationInfo = self::fetch($sessionDestinationId);
                            $messages[] = Display::return_message(
                                sprintf(
                                    get_lang(
                                        'Adding students from session %s to session %s'
                                    ),
                                    $sessionInfo['title'],
                                    $sessionDestinationInfo['title']
                                ),
                                'info',
                                false
                            );
                            if ($sessionId == $sessionDestinationId) {
                                $messages[] = Display::return_message(
                                    sprintf(
                                        get_lang('Session %s skipped'),
                                        $sessionDestinationId
                                    ),
                                    'warning',
                                    false
                                );
                                continue;
                            }
                            $messages[] = Display::return_message(get_lang('Learner list').'<br />'.$userToString, 'info', false);
                            self::subscribeUsersToSession(
                                $sessionDestinationId,
                                $newUserList,
                                SESSION_VISIBLE_READ_ONLY,
                                false
                            );
                        }
                    } else {
                        $messages[] = Display::return_message(get_lang('No destination session provided'), 'warning');
                    }
                } else {
                    $messages[] = Display::return_message(
                        get_lang('No student found for the session').' #'.$sessionInfo['title'],
                        'warning'
                    );
                }
            }
        } else {
            $messages[] = Display::return_message(get_lang('No data available'), 'warning');
        }

        return $messages;
    }

    /**
     * Assign tutors of a session(s) as teachers to a given course (or courses).
     *
     * @param array A list of session IDs
     * @param array A list of course IDs
     *
     * @return string
     */
    public static function copyCoachesFromSessionToCourse($sessions, $courses)
    {
        $coachesPerSession = [];
        foreach ($sessions as $sessionId) {
            $coaches = self::getCoachesBySession($sessionId);
            $coachesPerSession[$sessionId] = $coaches;
        }

        $result = [];

        if (!empty($courses)) {
            foreach ($courses as $courseId) {
                $courseInfo = api_get_course_info_by_id($courseId);
                foreach ($coachesPerSession as $sessionId => $coachList) {
                    CourseManager::updateTeachers(
                        $courseInfo,
                        $coachList,
                        false,
                        false,
                        false
                    );
                    $result[$courseInfo['code']][$sessionId] = $coachList;
                }
            }
        }
        $sessionUrl = api_get_path(WEB_CODE_PATH).'session/resume_session.php?id_session=';
        $htmlResult = null;

        if (!empty($result)) {
            foreach ($result as $courseCode => $data) {
                $url = api_get_course_url($courseCode);
                $htmlResult .= sprintf(
                    get_lang('Tutors subscribed as teachers in course %s'),
                    Display::url($courseCode, $url, ['target' => '_blank'])
                );
                foreach ($data as $sessionId => $coachList) {
                    $sessionInfo = self::fetch($sessionId);
                    $htmlResult .= '<br />';
                    $htmlResult .= Display::url(
                        get_lang('Session').': '.$sessionInfo['title'].' <br />',
                        $sessionUrl.$sessionId,
                        ['target' => '_blank']
                    );
                    $teacherList = [];
                    foreach ($coachList as $coachId) {
                        $userInfo = api_get_user_info($coachId);
                        $teacherList[] = $userInfo['complete_name'];
                    }
                    if (!empty($teacherList)) {
                        $htmlResult .= implode(', ', $teacherList);
                    } else {
                        $htmlResult .= get_lang('Nothing to add');
                    }
                }
                $htmlResult .= '<br />';
            }
            $htmlResult = Display::return_message($htmlResult, 'normal', false);
        }

        return $htmlResult;
    }

    /**
     * @param string $keyword
     * @param string $active
     * @param string $lastConnectionDate
     * @param array  $sessionIdList
     * @param array  $studentIdList
     * @param int    $filterUserStatus   STUDENT|COURSEMANAGER constants
     *
     * @return array|int
     */
    public static function getCountUserTracking(
        $keyword = null,
        $active = null,
        $lastConnectionDate = null,
        $sessionIdList = [],
        $studentIdList = [],
        $filterUserStatus = null
    ) {
        $userId = api_get_user_id();
        $drhLoaded = false;

        if (api_is_drh()) {
            if (api_drh_can_access_all_session_content()) {
                $count = self::getAllUsersFromCoursesFromAllSessionFromStatus(
                    'drh_all',
                    $userId,
                    true,
                    null,
                    null,
                    null,
                    null,
                    $keyword,
                    $active,
                    $lastConnectionDate,
                    $sessionIdList,
                    $studentIdList,
                    $filterUserStatus
                );
                $drhLoaded = true;
            }
        }

        if (false == $drhLoaded) {
            $count = UserManager::getUsersFollowedByUser(
                $userId,
                $filterUserStatus,
                false,
                false,
                true,
                null,
                null,
                null,
                null,
                $active,
                $lastConnectionDate,
                api_is_student_boss() ? STUDENT_BOSS : COURSEMANAGER,
                $keyword
            );
        }

        return $count;
    }

    /**
     * Get teachers followed by a user.
     *
     * @param int    $userId
     * @param int    $active
     * @param string $lastConnectionDate
     * @param bool   $getCount
     * @param array  $sessionIdList
     *
     * @return array|int
     */
    public static function getTeacherTracking(
        $userId,
        $active = 1,
        $lastConnectionDate = null,
        $getCount = false,
        $sessionIdList = []
    ) {
        $teacherListId = [];
        if (api_is_drh() || api_is_platform_admin()) {
            // Followed teachers by drh
            if (api_drh_can_access_all_session_content()) {
                if (empty($sessionIdList)) {
                    $sessions = self::get_sessions_followed_by_drh($userId);
                    $sessionIdList = [];
                    foreach ($sessions as $session) {
                        $sessionIdList[] = $session['id'];
                    }
                }

                $sessionIdList = array_map('intval', $sessionIdList);

                // Select the teachers (an empty session list matches no row).
                $teacherRows = [];
                if (!empty($sessionIdList)) {
                    $teacherRows = Container::getEntityManager()->getConnection()->createQueryBuilder()
                        ->select('DISTINCT cu.user_id')
                        ->from('course', 'c')
                        ->innerJoin('c', 'session_rel_course', 'src', 'c.id = src.c_id')
                        ->innerJoin('c', 'course_rel_user', 'cu', 'cu.c_id = c.id')
                        ->where('src.session_id IN (:sessionIdList)')
                        ->andWhere('cu.status = 1')
                        ->setParameter('sessionIdList', $sessionIdList, ArrayParameterType::INTEGER)
                        ->executeQuery()
                        ->fetchAllAssociative();
                }
                foreach ($teacherRows as $row) {
                    $teacherListId[$row['user_id']] = $row['user_id'];
                }
            } else {
                $teacherResult = UserManager::get_users_followed_by_drh($userId, COURSEMANAGER);
                foreach ($teacherResult as $userInfo) {
                    $teacherListId[] = $userInfo['user_id'];
                }
            }
        }

        if (!empty($teacherListId)) {
            // Wide user rows (legacy shape): DBAL QueryBuilder.
            $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
                ->select($getCount ? 'count(DISTINCT(u.id)) AS count' : 'DISTINCT u.*')
                ->from('user', 'u')
                ->where('u.active = :active')
                ->andWhere('u.id IN (:teacherListId)')
                ->setParameter('active', (int) $active)
                ->setParameter('teacherListId', array_map('intval', array_values($teacherListId)), ArrayParameterType::INTEGER);

            $rows = $qb->executeQuery()->fetchAllAssociative();
            if (count($rows) > 0) {
                if ($getCount) {
                    return $rows[0]['count'];
                }

                return $rows;
            }
        }

        return 0;
    }

    /**
     * Get the list of course tools that have to be dealt with in case of
     * registering any course to a session.
     *
     * @return array The list of tools to be dealt with (literal names)
     */
    public static function getCourseToolToBeManaged()
    {
        return [
            'courseDescription',
            'courseIntroduction',
        ];
    }

    /**
     * Calls the methods bound to each tool when a course is registered into a session.
     *
     * @param int $sessionId
     * @param int $courseId
     *
     * @return bool
     */
    public static function installCourse($sessionId, $courseId)
    {
        return true;
        $toolList = self::getCourseToolToBeManaged();

        foreach ($toolList as $tool) {
            $method = 'add'.$tool;
            if (method_exists(get_class(), $method)) {
                self::$method($sessionId, $courseId);
            }
        }
    }

    /**
     * Calls the methods bound to each tool when a course is unregistered from
     * a session.
     *
     * @param int $sessionId
     * @param int $courseId
     */
    public static function unInstallCourse($sessionId, $courseId)
    {
        return true;
        $toolList = self::getCourseToolToBeManaged();

        foreach ($toolList as $tool) {
            $method = 'remove'.$tool;
            if (method_exists(get_class(), $method)) {
                self::$method($sessionId, $courseId);
            }
        }
    }

    /**
     * @param array $userSessionList        format see self::importSessionDrhCSV()
     * @param bool  $sendEmail
     * @param bool  $removeOldRelationShips
     */
    public static function subscribeDrhToSessionList(
        $userSessionList,
        $sendEmail,
        $removeOldRelationShips
    ) {
        if (!empty($userSessionList)) {
            foreach ($userSessionList as $userId => $data) {
                $sessionList = [];
                foreach ($data['session_list'] as $sessionInfo) {
                    $sessionList[] = $sessionInfo['session_id'];
                }
                $userInfo = $data['user_info'];
                self::subscribeSessionsToDrh(
                    $userInfo,
                    $sessionList,
                    $sendEmail,
                    $removeOldRelationShips
                );
            }
        }
    }

    /**
     * @param array $userSessionList format see self::importSessionDrhCSV()
     *
     * @return string
     */
    public static function checkSubscribeDrhToSessionList($userSessionList)
    {
        $message = null;
        if (!empty($userSessionList)) {
            if (!empty($userSessionList)) {
                foreach ($userSessionList as $userId => $data) {
                    $userInfo = $data['user_info'];

                    $sessionListSubscribed = self::get_sessions_followed_by_drh($userId);
                    if (!empty($sessionListSubscribed)) {
                        $sessionListSubscribed = array_keys($sessionListSubscribed);
                    }

                    $sessionList = [];
                    if (!empty($data['session_list'])) {
                        foreach ($data['session_list'] as $sessionInfo) {
                            if (in_array($sessionInfo['session_id'], $sessionListSubscribed)) {
                                $sessionList[] = $sessionInfo['session_info']['title'];
                            }
                        }
                    }

                    $message .= '<strong>'.get_lang('User').'</strong>: ';
                    $message .= $userInfo['complete_name_with_username'].' <br />';

                    if (!in_array($userInfo['status'], [DRH]) && !api_is_platform_admin_by_id($userInfo['user_id'])) {
                        $message .= get_lang('Users must have the HR director role').'<br />';
                        continue;
                    }

                    if (!empty($sessionList)) {
                        $message .= '<strong>'.get_lang('Course sessions').':</strong> <br />';
                        $message .= implode(', ', $sessionList).'<br /><br />';
                    } else {
                        $message .= get_lang('No session provided').' <br /><br />';
                    }
                }
            }
        }

        return $message;
    }

    /**
     * @param string $file
     * @param bool   $sendEmail
     * @param bool   $removeOldRelationShips
     *
     * @return string
     */
    public static function importSessionDrhCSV($file, $sendEmail, $removeOldRelationShips)
    {
        $list = Import::csv_reader($file);

        if (!empty($list)) {
            $userSessionList = [];
            foreach ($list as $data) {
                $sessionInfo = [];
                if (isset($data['SessionId'])) {
                    $sessionInfo = api_get_session_info($data['SessionId']);
                }

                if (isset($data['SessionName']) && empty($sessionInfo)) {
                $sessionInfo = self::get_session_by_name($data['SessionName']);
                }

                if (empty($sessionInfo)) {
                    $sessionData = isset($data['SessionName']) ? $data['SessionName'] : $data['SessionId'];
                    Display::addFlash(
                        Display::return_message(get_lang('Session not found.').' - '.$sessionData, 'warning')
                    );
                    continue;
                }
                $userList = explode(',', $data['Username']);

                foreach ($userList as $username) {
                    $userInfo = api_get_user_info_from_username($username);

                if (empty($userInfo)) {
                        Display::addFlash(
                            Display::return_message(get_lang("This user doesn't exist").' - '.$username, 'warning')
                        );
                        continue;
                }

                if (!empty($userInfo) && !empty($sessionInfo)) {
                    $userSessionList[$userInfo['user_id']]['session_list'][] = [
                        'session_id' => $sessionInfo['id'],
                        'session_info' => $sessionInfo,
                    ];
                    $userSessionList[$userInfo['user_id']]['user_info'] = $userInfo;
                    }
                }
            }

            self::subscribeDrhToSessionList($userSessionList, $sendEmail, $removeOldRelationShips);

            return self::checkSubscribeDrhToSessionList($userSessionList);
        }
    }

    /**
     * Courses re-ordering in resume_session.php flag see BT#8316.
     */
    public static function orderCourseIsEnabled()
    {
        $sessionCourseOrder = api_get_setting('session_course_ordering');
        if ('true' === $sessionCourseOrder) {
            return true;
        }

        return false;
    }

    /**
     * @param string $direction (up/down)
     * @param int    $sessionId
     * @param int    $courseId
     *
     * @return bool
     */
    public static function move($direction, $sessionId, $courseId)
    {
        if (!self::orderCourseIsEnabled()) {
            return false;
        }

        $sessionId = intval($sessionId);
        $courseId = intval($courseId);

        $connection = Container::getEntityManager()->getConnection();
        $courseList = self::get_course_list_by_session_id($sessionId, null, 'position');

        $position = [];
        $count = 0;
        foreach ($courseList as $course) {
            if ('' == $course['position']) {
                $course['position'] = $count;
            }
            $position[$course['code']] = $course['position'];
            // Saving current order.
            $connection->createQueryBuilder()
                ->update('session_rel_course')
                ->set('position', ':position')
                ->where('session_id = :sessionId')
                ->andWhere('c_id = :courseId')
                ->setParameter('position', $count)
                ->setParameter('sessionId', $sessionId)
                ->setParameter('courseId', (int) $course['real_id'])
                ->executeStatement();
            $count++;
        }

        // Loading new positions.
        $courseList = self::get_course_list_by_session_id($sessionId, null, 'position');

        $found = false;

        switch ($direction) {
            case 'up':
                $courseList = array_reverse($courseList);
                break;
            case 'down':
                break;
        }

        foreach ($courseList as $course) {
            if ($found) {
                $nextId = $course['real_id'];
                $nextOrder = $course['position'];
                break;
            }

            if ($courseId == $course['real_id']) {
                $thisCourseCode = $course['real_id'];
                $thisOrder = $course['position'];
                $found = true;
            }
        }

        // The course is unknown in this session or already at the end of the list: nothing to swap.
        if (!isset($nextId, $thisCourseCode)) {
            return false;
        }

        foreach ([[$thisCourseCode, $nextOrder], [$nextId, $thisOrder]] as [$swapCourseId, $swapPosition]) {
            $connection->createQueryBuilder()
                ->update('session_rel_course')
                ->set('position', ':position')
                ->where('session_id = :sessionId')
                ->andWhere('c_id = :courseId')
                ->setParameter('position', (int) $swapPosition)
                ->setParameter('sessionId', $sessionId)
                ->setParameter('courseId', (int) $swapCourseId)
                ->executeStatement();
        }

        return true;
    }

    /**
     * @param int $sessionId
     * @param int $courseId
     *
     * @return bool
     */
    public static function moveUp($sessionId, $courseId)
    {
        return self::move('up', $sessionId, $courseId);
    }

    /**
     * @param int $sessionId
     * @param int $courseCode Course ID
     *
     * @return bool
     */
    public static function moveDown($sessionId, $courseCode)
    {
        return self::move('down', $sessionId, $courseCode);
    }

    /**
     * Use the session duration to allow/block user access see BT#8317
     * Needs these DB changes
     * ALTER TABLE session ADD COLUMN duration int;
     * ALTER TABLE session_rel_user ADD COLUMN duration int;.
     */
    public static function durationPerUserIsEnabled()
    {
        return api_get_configuration_value('session_duration_feature');
    }

    /**
     * Returns the number of days the student has left in a session when using
     * sessions durations.
     *
     * @param int $userId
     *
     * @return int
     */
    public static function getDayLeftInSession(array $sessionInfo, $userId)
    {
        $sessionId = $sessionInfo['id'];
        $subscription = self::getUserSession($userId, $sessionId);
        $duration = empty($subscription['duration'])
            ? $sessionInfo['duration']
            : $sessionInfo['duration'] + $subscription['duration'];

        // Get an array with the details of the first access of the student to
        // this session
        $courseAccess = CourseManager::getFirstCourseAccessPerSessionAndUser(
            $sessionId,
            $userId
        );

        $currentTime = time();

        // If no previous access, return false
        if (0 == count($courseAccess)) {
            return $duration;
        }

        $firstAccess = api_strtotime($courseAccess['login_course_date'], 'UTC');
        $endDateInSeconds = $firstAccess + $duration * 24 * 60 * 60;
        $leftDays = round(($endDateInSeconds - $currentTime) / 60 / 60 / 24);

        return $leftDays;
    }

    /**
     * @param int $duration
     * @param int $userId
     * @param int $sessionId
     *
     * @return bool
     */
    public static function editUserSessionDuration($duration, $userId, $sessionId)
    {
        $duration = (int) $duration;
        $userId = (int) $userId;
        $sessionId = (int) $sessionId;

        if (empty($userId) || empty($sessionId)) {
            return false;
        }

        $table = Database::get_main_table(TABLE_MAIN_SESSION_USER);
        $parameters = ['duration' => $duration];
        $where = ['session_id = ? AND user_id = ? ' => [$sessionId, $userId]];
        Database::update($table, $parameters, $where);

        return true;
    }

    /**
     * Gets one row from the session_rel_user table.
     *
     * @param int $userId
     * @param int $sessionId
     *
     * @return array
     */
    public static function getUserSession($userId, $sessionId)
    {
        $userId = (int) $userId;
        $sessionId = (int) $sessionId;

        if (empty($userId) || empty($sessionId)) {
            return false;
        }

        $values = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('*')
            ->from('session_rel_user')
            ->where('session_id = :sessionId')
            ->andWhere('user_id = :userId')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('userId', $userId)
            ->executeQuery()
            ->fetchAssociative();

        return false === $values ? [] : $values;
    }

    /**
     * Check if user is subscribed inside a session as student.
     *
     * @param int $sessionId The session id
     * @param int $userId    The user id
     *
     * @return bool Whether is subscribed
     */
    public static function isUserSubscribedAsStudent($sessionId, $userId)
    {
        $sessionId = (int) $sessionId;
        $userId = (int) $userId;

        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(sru.id)')
            ->from(SessionRelUser::class, 'sru')
            ->where('IDENTITY(sru.session) = :sessionId')
            ->andWhere('IDENTITY(sru.user) = :userId')
            ->andWhere('sru.relationType = :relationType')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('userId', $userId)
            ->setParameter('relationType', Session::STUDENT)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Check if user is subscribed inside a session as a HRM.
     *
     * @param int $sessionId The session id
     * @param int $userId    The user id
     *
     * @return bool Whether is subscribed
     */
    public static function isUserSubscribedAsHRM($sessionId, $userId)
    {
        $sessionId = (int) $sessionId;
        $userId = (int) $userId;

        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(sru.id)')
            ->from(SessionRelUser::class, 'sru')
            ->where('IDENTITY(sru.session) = :sessionId')
            ->andWhere('IDENTITY(sru.user) = :userId')
            ->andWhere('sru.relationType = :relationType')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('userId', $userId)
            ->setParameter('relationType', Session::DRH)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Get the session coached by a user (general coach and course-session coach).
     *
     * @param int  $coachId                       The coach id
     * @param bool $checkSessionRelUserVisibility Check the session visibility
     * @param bool $asPlatformAdmin               The user is a platform admin and we want all sessions
     *
     * @return array The session list
     */
    public static function getSessionsCoachedByUser(
        $coachId,
        $checkSessionRelUserVisibility = false,
        $asPlatformAdmin = false
    ) {
        // Get all sessions where $coachId is the general coach
        $sessions = self::get_sessions_by_general_coach($coachId, $asPlatformAdmin);
        // Get all sessions where $coachId is the course - session coach
        $courseSessionList = self::getCoursesListByCourseCoach($coachId);
        $sessionsByCoach = [];
        if (!empty($courseSessionList)) {
            foreach ($courseSessionList as $userCourseSubscription) {
                $session = $userCourseSubscription->getSession();
                $sessionsByCoach[$session->getId()] = api_get_session_info(
                    $session->getId()
                );
            }
        }

        if (!empty($sessionsByCoach)) {
            $sessions = array_merge($sessions, $sessionsByCoach);
        }

        // Remove repeated sessions
        if (!empty($sessions)) {
            $cleanSessions = [];
            foreach ($sessions as $session) {
                $cleanSessions[$session['id']] = $session;
            }
            $sessions = $cleanSessions;
        }

        if ($checkSessionRelUserVisibility) {
            if (!empty($sessions)) {
                $newSessions = [];
                foreach ($sessions as $session) {
                    $visibility = api_get_session_visibility($session['id']);
                    if (SESSION_INVISIBLE == $visibility) {
                        continue;
                    }
                    $newSessions[] = $session;
                }
                $sessions = $newSessions;
            }
        }

        return $sessions;
    }

    /**
     * Check if the course belongs to the session.
     *
     * @param int    $sessionId  The session id
     * @param string $courseCode The course code
     *
     * @return bool
     */
    public static function sessionHasCourse($sessionId, $courseCode)
    {
        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(src.id)')
            ->from(SessionRelCourse::class, 'src')
            ->innerJoin('src.course', 'c')
            ->where('IDENTITY(src.session) = :sessionId')
            ->andWhere('c.code = :code')
            ->setParameter('sessionId', (int) $sessionId)
            ->setParameter('code', (string) $courseCode)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Calculate the total user time in the platform.
     *
     * @param int    $userId The user id
     * @param string $from   Optional. From date
     * @param string $until  Optional. Until date
     *
     * @return string The time (hh:mm:ss)
     */
    public static function getTotalUserTimeInPlatform($userId, $from = '', $until = '')
    {
        $userId = (int) $userId;
        $trackLoginTable = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LOGIN);
        $whereConditions = [
            'login_user_id = ? ' => $userId,
        ];

        if (!empty($from) && !empty($until)) {
            $whereConditions["AND (login_date >= '?' "] = $from;
            $untilBound = Tracking::getInclusiveUntilBound((string) $until);
            if (null === $untilBound) {
                $whereConditions['AND 1 = 0) '] = true;
            } else {
                $whereConditions["AND logout_date <= '?') "] = $untilBound;
            }
        }
        $whereConditions['AND '.Tracking::getLoginAccessUrlCondition().' '] = true;

        $maxSeconds = \Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit::secondsForMinutes((int) api_get_setting('tracking.max_time_spent_per_session_threshold'));
        $durationSql = \Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit::sqlForSeconds('login_date', 'logout_date', $maxSeconds);
        $trackResult = Database::select(
            "SUM($durationSql) as total_time",
            $trackLoginTable,
            [
                'where' => $whereConditions,
            ],
            'first'
        );

        if (false != $trackResult) {
            // The seconds are formatted here: SEC_TO_TIME() is MySQL-only.
            return api_time_to_hms((int) round((float) $trackResult['total_time']));
        }

        return '00:00:00';
    }

    /**
     * Get the courses list by a course coach.
     *
     * @param int $coachId The coach id
     *
     * @return array (id, user_id, session_id, c_id, visibility, status, legal_agreement)
     */
    public static function getCoursesListByCourseCoach($coachId)
    {
        $entityManager = Database::getManager();
        $repo = $entityManager->getRepository(SessionRelCourseRelUser::class);

        return $repo->findBy([
            'user' => $coachId,
            'status' => Session::COURSE_COACH,
        ]);
    }

    /**
     * Get the count of user courses in session.
     *
     * @param int $sessionId
     * @param int $courseId
     *
     * @return array
     */
    public static function getTotalUserCoursesInSession($sessionId, $courseId = 0)
    {
        $sessionId = (int) $sessionId;

        if (empty($sessionId)) {
            return [];
        }

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('COUNT(u.id) AS count', 'u.id', 'MIN(scu.status) AS status_in_session', 'u.status AS user_status')
            ->from('session_rel_course_rel_user', 'scu')
            ->innerJoin('scu', 'user', 'u', 'scu.user_id = u.id')
            ->where('scu.session_id = :sessionId')
            ->groupBy('u.id')
            ->setParameter('sessionId', $sessionId);

        if (!empty($courseId)) {
            $qb->andWhere('scu.c_id = :courseId')
                ->setParameter('courseId', (int) $courseId);
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Return the Session Category id searched by name.
     *
     * @param string $categoryName Name attribute of session category used for search query
     * @param bool   $force        boolean used to get even if something is wrong (e.g not unique name)
     *
     * @return int|array If success, return category id (int), else it will return an array
     *                   with the next structure:
     *                   array('error' => true, 'errorMessage' => ERROR_MESSAGE)
     */
    public static function getSessionCategoryIdByName($categoryName, $force = false)
    {
        // Start error result
        $errorResult = ['error' => true, 'errorMessage' => get_lang('There was an error.')];
        $categoryName = Database::escape_string($categoryName);
        // Check if is not empty category name
        if (!empty($categoryName)) {
            $sessionCategoryTable = Database::get_main_table(TABLE_MAIN_SESSION_CATEGORY);
            // Get all session category with same name
            $result = Database::select(
                'id',
                $sessionCategoryTable,
                [
                    'where' => [
                        'title = ?' => $categoryName,
                    ],
                ]
            );
            // Check the result
            if ($result < 1) {
                // If not found any result, update error message
                $errorResult['errorMessage'] = 'Not found any session category name '.$categoryName;
            } elseif (count($result) > 1 && !$force) {
                // If found more than one result and force is disabled, update error message
                $errorResult['errorMessage'] = 'Found many session categories';
            } elseif (1 == count($result) || $force) {
                // If found just one session category or force option is enabled

                return key($result);
            }
        } else {
            // category name is empty, update error message
            $errorResult['errorMessage'] = 'Not valid category name';
        }

        return $errorResult;
    }

    /**
     * Return session description from session id.
     *
     * @param int $sessionId
     *
     * @return string
     */
    public static function getDescriptionFromSessionId($sessionId)
    {
        // Init variables
        $sessionId = (int) $sessionId;
        $description = '';
        // Check if session id is valid
        if ($sessionId > 0) {
            // Select query from session id
            $rows = Database::select(
                'description',
                Database::get_main_table(TABLE_MAIN_SESSION),
                [
                    'where' => [
                        'id = ?' => $sessionId,
                    ],
                ]
            );

            // Check if select query result is not empty
            if (!empty($rows)) {
                // Get session description
                $description = $rows[0]['description'];
            }
        }

        return $description;
    }

    /**
     * Get a session list filtered by name, description or any of the given extra fields.
     *
     * @param string $term                 The term to search
     * @param array  $extraFieldsToInclude Extra fields to include in the session data
     *
     * @return array The list
     */
    public static function searchSession($term, $extraFieldsToInclude = [])
    {
        $sTable = Database::get_main_table(TABLE_MAIN_SESSION);
        $extraFieldTable = Database::get_main_table(TABLE_EXTRA_FIELD);
        $sfvTable = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $term = Database::escape_string($term);
        $extraFieldType = ExtraField::SESSION_FIELD_TYPE;
        if (is_array($extraFieldsToInclude) && count($extraFieldsToInclude) > 0) {
            $resultData = Database::select('*', $sTable, [
                'where' => [
                    "title LIKE %?% " => $term,
                    " OR description LIKE %?% " => $term,
                    " OR id IN (
                    SELECT item_id
                    FROM $sfvTable v INNER JOIN $extraFieldTable e
                    ON (v.field_id = e.id)
                    WHERE field_value LIKE %?% AND item_type = $extraFieldType
                ) " => $term,
                ],
            ]);
        } else {
            $resultData = Database::select('*', $sTable, [
                'where' => [
                    "title LIKE %?% " => $term,
                    "OR description LIKE %?% " => $term,
                ],
            ]);

            return $resultData;
        }

        foreach ($resultData as $id => &$session) {
            $session['extra'] = self::getFilteredExtraFields($id, $extraFieldsToInclude);
        }

        return $resultData;
    }

    /**
     * @param int   $sessionId
     * @param array $extraFieldsToInclude (empty means all)
     *
     * @return array
     */
    public static function getFilteredExtraFields($sessionId, $extraFieldsToInclude = [])
    {
        $extraData = [];
        $variables = [];
        $variablePlaceHolders = [];

        foreach ($extraFieldsToInclude as $sessionExtraField) {
            $variablePlaceHolders[] = "?";
            $variables[] = $sessionExtraField;
        }

        $sessionExtraField = new ExtraFieldModel('session');
        $fieldList = $sessionExtraField->get_all(empty($extraFieldsToInclude) ? [] : [
            "variable IN ( ".implode(", ", $variablePlaceHolders)." ) " => $variables,
        ]);

        if (empty($fieldList)) {
            return [];
        }

        $fields = [];

        // Index session fields
        foreach ($fieldList as $field) {
            $fields[$field['id']] = $field['variable'];
        }

        // Get session field values
        $extra = new ExtraFieldValue('session');
        $sessionFieldValueList = [];
        foreach (array_keys($fields) as $fieldId) {
            $sessionFieldValue = $extra->get_values_by_handler_and_field_id($sessionId, $fieldId);
            if (false != $sessionFieldValue) {
                $sessionFieldValueList[$fieldId] = $sessionFieldValue;
            }
        }

        foreach ($sessionFieldValueList as $sessionFieldValue) {
            // Match session field values to session
            if ($sessionFieldValue['item_id'] != $sessionId) {
                continue;
            }

            // Check if session field value is set in session field list
            if (!isset($fields[$sessionFieldValue['field_id']])) {
                continue;
            }

            $extrafieldVariable = $fields[$sessionFieldValue['field_id']];
            $extrafieldValue = $sessionFieldValue['value'];

            $extraData[] = [
                'variable' => $extrafieldVariable,
                'value' => $extrafieldValue,
            ];
        }

        return $extraData;
    }

    /**
     * @param int $sessionId
     *
     * @return bool
     */
    public static function isValidId($sessionId)
    {
        $sessionId = (int) $sessionId;
        if ($sessionId > 0) {
            $rows = Database::select(
                'id',
                Database::get_main_table(TABLE_MAIN_SESSION),
                ['where' => ['id = ?' => $sessionId]]
            );
            if (!empty($rows)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get list of sessions based on users of a group for a group admin.
     *
     * @param int $userId The user id
     *
     * @return array
     */
    public static function getSessionsFollowedForGroupAdmin($userId)
    {
        $userGroup = new UserGroupModel();
        $userIdList = $userGroup->getGroupUsersByUser($userId);

        if (empty($userIdList)) {
            return [];
        }

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('DISTINCT s.*')
            ->from('session', 's')
            ->innerJoin('s', 'session_rel_user', 'sru', 's.id = sru.session_id')
            ->where('sru.user_id IN (:userIdList)')
            ->andWhere('sru.relation_type = :relationType')
            ->setParameter('userIdList', array_map('intval', $userIdList), ArrayParameterType::INTEGER)
            ->setParameter('relationType', Session::STUDENT);

        if (api_is_multiple_url_enabled()) {
            $accessUrlId = api_get_current_access_url_id();

            if (-1 != $accessUrlId) {
                $qb->innerJoin('s', 'access_url_rel_session', 'srau', 's.id = srau.session_id')
                    ->andWhere('srau.access_url_id = :accessUrlId')
                    ->setParameter('accessUrlId', (int) $accessUrlId);
            }
        }

        return $qb->executeQuery()->fetchAllAssociative();
    }

    public static function getSessionVisibility(Session $session) : string
    {
        switch ($session->getVisibility()) {
            case 1:
                return get_lang('Read only');
            case 2:
                return get_lang('Visible');
            case 3:
                return api_ucfirst(get_lang('invisible'));
        }

        return '';
    }

    /**
     * Returns a human readable string.
     *
     * @return array
     */
    public static function parseSessionDates(Session $session, bool $showTime = false)
    {
        $displayDates = self::convertSessionDateToString(
            $session->getDisplayStartDate(),
            $session->getDisplayEndDate(),
            $showTime,
            true
        );
        $accessDates = self::convertSessionDateToString(
            $session->getAccessStartDate(),
            $session->getAccessEndDate(),
            $showTime,
            true
        );

        $coachDates = self::convertSessionDateToString(
            $session->getCoachAccessStartDate(),
            $session->getCoachAccessEndDate(),
            $showTime,
            true
        );

        return [
            'access' => $accessDates,
            'display' => $displayDates,
            'coach' => $coachDates,
        ];
    }

    /**
     * @throws Exception
     */
    public static function setForm(FormValidator $form, Session $session = null, $fromSessionId = null): array
    {
        $categoriesList = self::get_all_session_category();

        $categoriesOptions = [
            '0' => get_lang('none'),
        ];

        if (false != $categoriesList) {
            foreach ($categoriesList as $categoryItem) {
                $categoriesOptions[$categoryItem['id']] = $categoryItem['title'];
            }
        }

        // Database Table Definitions

        $form->addText(
            'title',
            get_lang('Session name'),
            true,
            ['maxlength' => 150, 'aria-label' => get_lang('Session name')]
        );
        $form->addRule('title', get_lang('Session title already exists'), 'callback', 'check_session_name');

        if (!api_is_platform_admin() && api_is_teacher()) {
            $form->addSelectFromCollection(
                'coach_username',
                [get_lang('Tutor name'), get_lang('Session tutors are coordinators for the session and can act as tutors for each course in the session. Only users with the teacher role can be selected as session tutors.')],
                [api_get_user_entity()],
                [
                    'id' => 'coach_username',
                    'style' => 'width:370px;',
                    'multiple' => true,
                ],
                false,
                'getFullname'
            );
        } else {
            $connection = Container::getEntityManager()->getConnection();
            $countUsers = (int) $connection->createQueryBuilder()
                ->select('COUNT(1)')
                ->from('user')
                ->where('active <> :softDeleted')
                ->andWhere('status = 1')
                ->setParameter('softDeleted', USER_SOFT_DELETED)
                ->executeQuery()
                ->fetchOne();

            if ($countUsers < 1) {
                $coachesQb = $connection->createQueryBuilder()
                    ->select('u.id AS user_id', 'u.lastname', 'u.firstname', 'u.username')
                    ->from('user', 'u')
                    ->where('u.active <> -1')
                    ->andWhere('u.status = 1');

                if (api_is_multiple_url_enabled()) {
                    $accessUrlId = api_get_current_access_url_id();
                    if (-1 != $accessUrlId) {
                        $coachesQb
                            ->innerJoin('u', 'access_url_rel_user', 'url_user', 'url_user.user_id = u.id')
                            ->andWhere('url_user.access_url_id = :accessUrlId')
                            ->setParameter('accessUrlId', (int) $accessUrlId);
                    }
                }

                if (api_sort_by_first_name()) {
                    $coachesQb->orderBy('u.firstname')->addOrderBy('u.lastname')->addOrderBy('u.username');
                } else {
                    $coachesQb->orderBy('u.lastname')->addOrderBy('u.firstname')->addOrderBy('u.username');
                }

                $coachesList = $coachesQb->executeQuery()->fetchAllAssociative();
                $coachesOptions = [];
                foreach ($coachesList as $coachItem) {
                    $coachesOptions[$coachItem['user_id']] =
                        api_get_person_name($coachItem['firstname'], $coachItem['lastname']).' ('.$coachItem['username'].')';
                }

                $form->addSelect(
                    'coach_username',
                    [get_lang('Tutor name'), get_lang('Session tutors are coordinators for the session and can act as tutors for each course in the session. Only users with the teacher role can be selected as session tutors.')],
                    $coachesOptions,
                    [
                        'id' => 'coach_username',
                        'style' => 'width:370px;',
                        'multiple' => true,
                    ]
                );
            } else {
                $coaches = [];

                if ($session) {
                    foreach ($session->getGeneralCoaches() as $coach) {
                        $coaches[$coach->getId()] = $coach->getFullName();
                    }
                }

                $form->addSelectAjax(
                    'coach_username',
                    [get_lang('Tutor name'), get_lang('Session tutors are coordinators for the session and can act as tutors for each course in the session. Only users with the teacher role can be selected as session tutors.')],
                    $coaches,
                    [
                        'url' => api_get_path(WEB_AJAX_PATH).'session.ajax.php?a=search_general_coach',
                        'width' => '100%',
                        'id' => 'coach_username',
                        'multiple' => true,
                    ]
                );
            }
        }

        $form->addButtonAdvancedSettings('advanced_params');
        $form->addElement('html', '<div id="advanced_params_options" style="'.(isset($fromSessionId) ? 'display:block' : 'display:none').'">');

        if (null === $session) {
            $form->addSelectAjax(
                'session_template',
                get_lang('Session template'),
                [],
                [
                    'url' => api_get_path(WEB_AJAX_PATH).'session.ajax.php?a=search_template_session',
                    'id' => 'system_template',
                ]
            );
        }

        if (isset($fromSessionId)) {
            $session = api_get_session_entity($fromSessionId);
        }
        $form->addSelect(
            'session_category',
            get_lang('Sessions categories'),
            $categoriesOptions,
            [
                'id' => 'session_category',
            ]
        );

        $statusList = self::getStatusList();
        $form->addSelect(
            'status',
            get_lang('Session status'),
            $statusList,
            [
                'id' => 'status',
            ]
        );

        $form->addHtmlEditor(
            'description',
            get_lang('Description'),
            false,
            false,
            [
                'ToolbarSet' => 'Minimal',
            ]
        );

        $form->addElement('checkbox', 'show_description', null, get_lang('Show description'));

        $visibilityGroup = [];
        $visibilityGroup[] = $form->createElement(
            'select',
            'session_visibility',
            null,
            [
                SESSION_VISIBLE_READ_ONLY => get_lang('Read only'),
                SESSION_VISIBLE => get_lang('Accessible'),
                SESSION_INVISIBLE => api_ucfirst(get_lang('Not accessible')),
            ],
            []
        );
        $form->addGroup(
            $visibilityGroup,
            'visibility_group',
            get_lang('Visibility after end date'),
            null,
            false
        );

        $options = [
            0 => get_lang('By duration'),
            1 => get_lang('By dates'),
        ];

        $form->addSelect('access', get_lang('Access'), $options, [
            'onchange' => 'accessSwitcher(this.value)',
            'id' => 'access',
        ]);

        $form->addHtml('<div id="duration_div" style="display:none">');
        $form->addElement(
            'number',
            'duration',
            [
                get_lang('Session duration'),
                get_lang("The session duration allows you to set a number of days of access starting from the first access date of the user to the session. This way, you can set a session to 'last for 15 days' instead of starting at a fixed date for all students."),
            ],
            [
                'maxlength' => 50,
            ]
        );

        $form->addHtml('</div>');
        $form->addHtml('<div id="date_fields" style="display:none">');

        // Dates
        $form->addDateTimePicker(
            'access_start_date',
            [get_lang('Access start date'), get_lang('Date on which the session is made available to all')],
            ['id' => 'access_start_date']
        );

        $form->addDateTimePicker(
            'access_end_date',
            [get_lang('Access end date'), get_lang('Date on which the session is closed')],
            ['id' => 'access_end_date']
        );

        $form->addRule(
            ['access_start_date', 'access_end_date'],
            get_lang('Start date must be before the end date'),
            'compare_datetime_text',
            '< allow_empty'
        );

        $form->addDateTimePicker(
            'display_start_date',
            [
                get_lang('Start date to display'),
                get_lang('Date that will be shown in the session information as the date on which the session starts'),
            ],
            ['id' => 'display_start_date']
        );

        $form->addDateTimePicker(
            'display_end_date',
            [
                get_lang('End date to display'),
                get_lang('Date that will be shown in the session information as the date on which the session ends'),
            ],
            ['id' => 'display_end_date']
        );

        $form->addRule(
            ['display_start_date', 'display_end_date'],
            get_lang('Start date must be before the end date'),
            'compare_datetime_text',
            '< allow_empty'
        );

        $form->addDateTimePicker(
            'coach_access_start_date',
            [
                get_lang('Access start date for tutors'),
                get_lang('Date on which the session is made available to tutors, so they can prepare it before the students get connected'),
            ],
            ['id' => 'coach_access_start_date']
        );

        $form->addDateTimePicker(
            'coach_access_end_date',
            [
                get_lang('Access end date for tutors'),
                get_lang('Date on which the session is closed to tutors. The additional delay will allow them to export all relevant tracking information'),
            ],
            ['id' => 'coach_access_end_date']
        );

        $form->addRule(
            ['coach_access_start_date', 'coach_access_end_date'],
            get_lang('Start date must be before the end date'),
            'compare_datetime_text',
            '< allow_empty'
        );

        $form->addElement('html', '</div>');

        $form->addCheckBox(
            'send_subscription_notification',
            get_lang('Send an email when a user being subscribed to session'),
        );

        $form->addCheckBox(
            'notify_boss',
            get_lang('Notify subscription of user to student boss')
        );

        // Picture
        $form->addFile(
            'picture',
            get_lang('Add image'),
            ['id' => 'picture', 'class' => 'picture-form', 'crop_image' => true]
        );
        $allowedPictureTypes = api_get_supported_image_extensions(false);
        $form->addRule('picture', get_lang('Only PNG, JPG or GIF images allowed').' ('.implode(',', $allowedPictureTypes).')', 'filetype', $allowedPictureTypes);

        if ($session && $session->getImage()) {
            if (isset($fromSessionId)) {
                $imageUrl = self::getSessionPictureUrl($session);
                $form->addLabel(get_lang('Image'), "<img src = '$imageUrl' />");
                $form->addHidden('image_session_template', $imageUrl);

            } else {
                $form->addElement('checkbox', 'delete_picture', null, get_lang('Delete picture'));
                $imageUrl = self::getSessionPictureUrl($session);
                $form->addLabel(get_lang('Image'), "<img src = '$imageUrl' />");
            }
        }

        // Extra fields
        $extra_field = new ExtraFieldModel('session');
        $extra = $extra_field->addElements(
            $form,
            $session ? $session->getId() : 0,
            ['image'],
            adminPermissions: api_is_platform_admin()
        );

        if ('true' === api_get_setting('session.enable_auto_reinscription')) {
            $form->addElement(
                'text',
                'days_before_finishing_for_reinscription',
                get_lang('Days before finishing for re-enrollment'),
                ['maxlength' => 5]
            );
            $form->addRule(
                'days_before_finishing_for_reinscription',
                get_lang('The field must be empty or a positive integer'),
                'regex',
                '/^\d*$/'
            );
        }

        if ('true' === api_get_setting('session.enable_session_replication')) {
            $form->addElement(
                'text',
                'days_before_finishing_to_create_new_repetition',
                get_lang('Days before finishing automated creation of new repetitions'),
                ['maxlength' => 5]
            );
            $form->addRule(
                'days_before_finishing_to_create_new_repetition',
                get_lang('The field must be empty or a positive integer'),
                'regex',
                '/^\d*$/'
            );
        }

        if ('true' === api_get_setting('session.enable_auto_reinscription') || 'true' === api_get_setting('session.enable_session_replication')) {
            $form->addElement(
                'checkbox',
                'last_repetition',
                get_lang('Last repetition')
            );

            $form->addElement(
                'number',
                'validity_in_days',
                get_lang('Validity (days)'),
                [
                    'min' => 0,
                    'max' => 365,
                    'step' => 1,
                    'placeholder' => get_lang('Number of days'),
                ]
            );

            $form->addRule(
                'validity_in_days',
                get_lang('The field must be a positive integer'),
                'numeric',
                null,
                'client'
            );
        }

        /** @var HTML_QuickForm_select $element */
        $element = $form->createElement(
            'select',
            'parent_id',
            get_lang('Parent session'),
            [],
            ['class' => 'form-control']
        );

        $element->addOption(get_lang('None'), 0, []);
        $sessions = SessionManager::getListOfParentSessions();
        $currentSessionId = $session?->getId();
        foreach ($sessions as $id => $title) {
            if ($id !== $currentSessionId) {
                $attributes = [];
                $element->addOption($title, $id, $attributes);
            }
        }
        $element->setSelected($session?->getParentId() ?? 0);
        $form->addElement($element);

        $form->addElement('html', '</div>');

        $js = $extra['jquery_ready_content'];

        return ['js' => $js];
    }

    /**
     * Saves the session picture.
     *
     * @param int    $sessionId
     * @param array  $file
     * @param string $crop
     *
     * @return false
     */
    public static function updateSessionPicture(
        $sessionId,
        $file,
        string $crop = ''
    ) {
        if (empty($file)) {
            return false;
        }

        $sessionRepo = Container::getSessionRepository();
        $assetRepo = Container::getAssetRepository();

        $asset = (new Asset())
            ->setCategory(Asset::SESSION)
            ->setTitle($file['name'])
        ;
        if (!empty($crop)) {
            $asset->setCrop($crop);
        }
        $asset = $assetRepo->createFromRequest($asset, $file);

        /** @var Session $session */
        $session = $sessionRepo->find($sessionId);
        $session->setImage($asset);
        $sessionRepo->update($session);
    }

    /**
     * Deletes de session picture as asset.
     *
     * @param int $sessionId
     */
    public static function deleteAsset(int $sessionId): void
    {
        $sessionRepo = Container::getSessionRepository();

        /** @var Session $session */
        $session = $sessionRepo->find($sessionId);
        $em = Database::getManager();
        if ($session->hasImage()) {
            $asset = $session->getImage();
            $em->remove($asset);
            $em->flush();
        }
    }

    /**
     * Get the session picture url.
     *
     * @param Session $session
     * @return string
     */
    public static function getSessionPictureUrl(Session $session): string
    {
        $assetRepo = Container::getAssetRepository();
        $imageUrl = $assetRepo->getAssetUrl($session->getImage());

        return $imageUrl;
    }

    /**
     * @param string $listType
     * @param array  $extraFields
     *
     * @return array
     */
    public static function getGridColumns(
        $listType = 'all',
        $extraFields = [],
        $addExtraFields = true
    ) {
        $showCount = ('true' === api_get_setting('session.session_list_show_count_users'));
        // Column config
        $operators = ['cn', 'nc'];
        $date_operators = ['gt', 'ge', 'lt', 'le'];

        switch ($listType) {
            case 'all':
            case 'active':
            case 'close':
                $columns = [
                    '#',
                    get_lang('Title'),
                    get_lang('Category'),
                    get_lang('Start date to display'),
                    get_lang('End date to display'),
                    get_lang('Visibility'),
                ];

                $columnModel = [
                    [
                        'name' => 'id',
                        'index' => 's.id',
                        'hidden' => 'true',
                    ],
                    [
                        'name' => 'title',
                        'index' => 's.title',
                        'width' => '300',
                        'align' => 'left',
                        'search' => 'true',
                        'searchoptions' => ['sopt' => $operators],
                    ],
                    [
                        'name' => 'category_name',
                        'index' => 'category_name',
                        'align' => 'left',
                        'search' => 'true',
                        'searchoptions' => ['sopt' => $operators],
                    ],
                    [
                        'name' => 'display_start_date',
                        'index' => 'display_start_date',
                        'align' => 'left',
                        'width' => '200',
                        'search' => 'true',
                        'searchoptions' => [
                            'dataInit' => 'date_pick_today',
                            'sopt' => $date_operators,
                        ],
                    ],
                    [
                        'name' => 'display_end_date',
                        'index' => 'display_end_date',
                        'align' => 'left',
                        'width' => '200',
                        'search' => 'true',
                        'searchoptions' => [
                            'dataInit' => 'date_pick_one_month',
                            'sopt' => $date_operators,
                        ],
                    ],
                    [
                        'name' => 'visibility',
                        'index' => 'visibility',
                        'align' => 'left',
                        'search' => 'false',
                    ],
                ];

                if ($showCount) {
                    $columns[] = get_lang('Users');
                    $columnModel[] = [
                        'name' => 'users',
                        'index' => 'users',
                        'align' => 'left',
                        'width' => '100',
                        'search' => 'false',
                    ];

                    // ofaj
                    $columns[] = get_lang('Teachers');
                    $columnModel[] = [
                        'name' => 'teachers',
                        'index' => 'teachers',
                        'align' => 'left',
                        'search' => 'false',
                    ];
                }

                $columns[] = get_lang('Session status');
                $list = self::getStatusList();
                $listToString = '';
                foreach ($list as $statusId => $status) {
                    $listToString .= $statusId.':'.$status.';';
                }

                $columnModel[] = [
                    'name' => 'status',
                    'index' => 'status',
                    'align' => 'left',
                    'width' => '120',
                    'search' => 'true',
                    'stype' => 'select',
                    // for the bottom bar
                    'searchoptions' => [
                        'defaultValue' => '1',
                        'value' => $listToString,
                    ],
                ];

                break;

            case 'simple':
                $columns = [
                    '#',
                    get_lang('Title'),
                    get_lang('Category'),
                    get_lang('Start date to display'),
                    get_lang('End date to display'),
                    get_lang('Visibility'),
                ];

                $columnModel = [
                    [
                        'name' => 'id',
                        'index' => 's.id',
                        'hidden' => 'true',
                    ],
                    [
                        'name' => 'title',
                        'index' => 's.title',
                        'width' => '300',
                        'align' => 'left',
                        'search' => 'true',
                        'searchoptions' => ['sopt' => $operators],
                    ],
                    [
                        'name' => 'category_name',
                        'index' => 'category_name',
                        'align' => 'left',
                        'search' => 'true',
                        'searchoptions' => ['sopt' => $operators],
                    ],
                    [
                        'name' => 'display_start_date',
                        'index' => 'display_start_date',
                        'align' => 'left',
                        'width' => '200',
                        'search' => 'true',
                        'searchoptions' => [
                            'dataInit' => 'date_pick_today',
                            'sopt' => $date_operators,
                        ],
                    ],
                    [
                        'name' => 'display_end_date',
                        'index' => 'display_end_date',
                        'align' => 'left',
                        'width' => '200',
                        'search' => 'true',
                        'searchoptions' => [
                            'dataInit' => 'date_pick_one_month',
                            'sopt' => $date_operators,
                        ],
                    ],
                    [
                        'name' => 'visibility',
                        'index' => 'visibility',
                        'align' => 'left',
                        'search' => 'false',
                    ],
                ];

                if ($showCount) {
                    $columns[] = get_lang('Users');
                    $columnModel[] = [
                        'name' => 'users',
                        'index' => 'users',
                        'align' => 'left',
                        'width' => '100',
                        'search' => 'false',
                    ];

                    // ofaj
                    $columns[] = get_lang('Teachers');
                    $columnModel[] = [
                        'name' => 'teachers',
                        'index' => 'teachers',
                        'align' => 'left',
                        'search' => 'false',
                    ];
                }

                $columns[] = get_lang('Session status');
                $list = self::getStatusList();
                $listToString = '';
                foreach ($list as $statusId => $status) {
                    $listToString .= $statusId.':'.$status.';';
                }

                $columnModel[] = ['name' => 'status', 'index' => 'status', 'align' => 'left', 'search' => 'true', 'stype' => 'select',
                    // for the bottom bar
                    'searchoptions' => [
                        'defaultValue' => '1',
                        'value' => $listToString,
                    ],
                ];

                break;
            case 'replication':
            case 'custom':
                $columns = [
                    '#',
                    get_lang('Title'),
                    get_lang('Category'),
                    get_lang('Start date to display'),
                    get_lang('End date to display'),
                    get_lang('Visibility'),
                ];
                $columnModel = [
                    [
                        'name' => 'id',
                        'index' => 's.id',
                        'hidden' => 'true',
                    ],
                    [
                        'name' => 'title',
                        'index' => 's.title',
                        'width' => '260px',
                        'width' => '300',
                        'align' => 'left',
                        'search' => 'true',
                        'searchoptions' => ['sopt' => $operators],
                    ],
                    [
                        'name' => 'category_name',
                        'index' => 'category_name',
                        'align' => 'left',
                        'search' => 'true',
                        'searchoptions' => ['sopt' => $operators],
                    ],
                    [
                        'name' => 'display_start_date',
                        'index' => 'display_start_date',
                        'align' => 'left',
                        'width' => '200',
                        'search' => 'true',
                        'searchoptions' => [
                            'dataInit' => 'date_pick_today',
                            'sopt' => $date_operators,
                        ],
                    ],
                    [
                        'name' => 'display_end_date',
                        'index' => 'display_end_date',
                        'align' => 'left',
                        'width' => '200',
                        'search' => 'true',
                        'searchoptions' => [
                            'dataInit' => 'date_pick_one_month',
                            'sopt' => $date_operators,
                        ],
                    ],
                    [
                        'name' => 'visibility',
                        'index' => 'visibility',
                        'align' => 'left',
                        'search' => 'false',
                    ],
                ];

                if ($showCount) {
                    $columns[] = get_lang('Users');
                    $columnModel[] = [
                        'name' => 'users',
                        'index' => 'users',
                        'align' => 'left',
                        'width' => '100',
                        'search' => 'false',
                    ];

                    // ofaj
                    $columns[] = get_lang('Teachers');
                    $columnModel[] = [
                        'name' => 'teachers',
                        'index' => 'teachers',
                        'align' => 'left',
                        'search' => 'false',
                    ];
                }

                $columns[] = get_lang('Session status');
                $list = self::getStatusList();
                $listToString = '';
                foreach ($list as $statusId => $status) {
                    $listToString .= $statusId.':'.$status.';';
                }

                $columnModel[] = [
                    'name' => 'status',
                    'index' => 'status',
                    'align' => 'left',
                    'width' => '120',
                    'search' => 'true',
                    'stype' => 'select',
                    // for the bottom bar
                    'searchoptions' => [
                        'defaultValue' => '1',
                        'value' => $listToString,
                    ],
                ];

                break;
        }

        if (!empty($extraFields)) {
            foreach ($extraFields as $field) {
                $columns[] = $field['display_text'];
                $columnModel[] = [
                    'name' => $field['variable'],
                    'index' => $field['variable'],
                    'align' => 'center',
                    'search' => 'false',
                ];
            }
        }

        // Inject extra session fields
        $rules = [];
        if ($addExtraFields) {
            $sessionField = new ExtraFieldModel('session');
            $rules = $sessionField->getRules($columns, $columnModel);
        }

        if (!in_array('actions', array_column($columnModel, 'name'))) {
            $columnModel[] = [
                'name' => 'actions',
                'index' => 'actions',
                'align' => 'left',
                'formatter' => 'action_formatter',
                'sortable' => 'false',
                'search' => 'false',
            ];
            $columns[] = get_lang('Actions');
        }

        $columnName = [];
        foreach ($columnModel as $col) {
            $columnName[] = $col['name'];
        }

        $return = [
            'columns' => $columns,
            'column_model' => $columnModel,
            'rules' => $rules,
            'simple_column_name' => $columnName,
        ];

        return $return;
    }

    /**
     * Converts all dates sent through the param array (given form) to correct dates with timezones.
     *
     * @param array The dates The same array, with times converted
     * @param bool $applyFormat Whether apply the DATE_TIME_FORMAT_SHORT format for sessions
     *
     * @return array The same array, with times converted
     */
    public static function convert_dates_to_local($params, $applyFormat = false)
    {
        if (!is_array($params)) {
            return false;
        }
        $params['display_start_date'] = api_get_local_time($params['display_start_date'], null, null, true);
        $params['display_end_date'] = api_get_local_time($params['display_end_date'], null, null, true);

        $params['access_start_date'] = api_get_local_time($params['access_start_date'], null, null, true);
        $params['access_end_date'] = api_get_local_time($params['access_end_date'], null, null, true);

        $params['coach_access_start_date'] = isset($params['coach_access_start_date']) ? api_get_local_time($params['coach_access_start_date'], null, null, true) : null;
        $params['coach_access_end_date'] = isset($params['coach_access_end_date']) ? api_get_local_time($params['coach_access_end_date'], null, null, true) : null;

        if ($applyFormat) {
            if (isset($params['display_start_date'])) {
                $params['display_start_date'] = api_format_date($params['display_start_date'], DATE_TIME_FORMAT_SHORT);
            }

            if (isset($params['display_end_date'])) {
                $params['display_end_date'] = api_format_date($params['display_end_date'], DATE_TIME_FORMAT_SHORT);
            }

            if (isset($params['access_start_date'])) {
                $params['access_start_date'] = api_format_date($params['access_start_date'], DATE_TIME_FORMAT_SHORT);
            }

            if (isset($params['access_end_date'])) {
                $params['access_end_date'] = api_format_date($params['access_end_date'], DATE_TIME_FORMAT_SHORT);
            }

            if (isset($params['coach_access_start_date'])) {
                $params['coach_access_start_date'] = api_format_date($params['coach_access_start_date'], DATE_TIME_FORMAT_SHORT);
            }

            if (isset($params['coach_access_end_date'])) {
                $params['coach_access_end_date'] = api_format_date($params['coach_access_end_date'], DATE_TIME_FORMAT_SHORT);
            }
        }

        return $params;
    }

    /**
     * Compare two arrays.
     *
     * @param array $array1
     * @param array $array2
     *
     * @return array
     */
    public static function compareArraysToMerge($array1, $array2)
    {
        if (empty($array2)) {
            return $array1;
        }
        foreach ($array1 as $key => $item) {
            if (!isset($array1[$key])) {
                //My string is empty try the other one
                if (isset($array2[$key]) && !empty($array2[$key])) {
                    $array1[$key] = $array2[$key];
                }
            }
        }

        return $array1;
    }

    /**
     * Get link to the admin page for this session.
     *
     * @param int $id Session ID
     *
     * @return mixed URL to the admin page to manage the session, or false on error
     */
    public static function getAdminPath($id)
    {
        $id = (int) $id;
        $session = self::fetch($id);
        if (empty($session)) {
            return false;
        }

        return api_get_path(WEB_CODE_PATH).'session/resume_session.php?id_session='.$id;
    }

    /**
     * Get link to the user page for this session.
     * If a course is provided, build the link to the course.
     *
     * @param int $id       Session ID
     * @param int $courseId Course ID (optional) in case the link has to send straight to the course
     *
     * @return mixed URL to the page to use the session, or false on error
     */
    public static function getPath($id, $courseId = 0)
    {
        $id = (int) $id;
        $session = self::fetch($id);
        if (empty($session)) {
            return false;
        }
        if (empty($courseId)) {
            return api_get_path(WEB_CODE_PATH).'session/index.php?session_id='.$id;
        } else {
            $courseInfo = api_get_course_info_by_id($courseId);
            if ($courseInfo) {
                return $courseInfo['course_public_url'].'?id_session='.$id;
            }
        }

        return false;
    }

    /**
     * Return an associative array 'id_course' => [id_session1, id_session2...]
     * where course id_course is in sessions id_session1, id_session2.
     *
     * @param int $userId
     *
     * @return array
     */
    public static function getCoursesForCourseSessionCoach($userId)
    {
        $userId = (int) $userId;
        $listResCourseSession = [];

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(srcru.session) AS session_id', 'c.id')
            ->from(SessionRelCourseRelUser::class, 'srcru')
            ->leftJoin('srcru.course', 'c')
            ->where('IDENTITY(srcru.user) = :userId')
            ->andWhere('srcru.status = :status')
            ->setParameter('userId', $userId)
            ->setParameter('status', Session::COURSE_COACH)
            ->getQuery()
            ->getArrayResult();

        foreach ($rows as $data) {
            if (api_get_session_visibility($data['session_id'])) {
                if (!isset($listResCourseSession[$data['id']])) {
                    $listResCourseSession[$data['id']] = [];
                }
                $listResCourseSession[$data['id']][] = $data['session_id'];
            }
        }

        return $listResCourseSession;
    }

    /**
     * Return an associative array 'id_course' => [id_session1, id_session2...]
     * where course id_course is in sessions id_session1, id_session2.
     *
     * @param $userId
     *
     * @return array
     */
    public static function getCoursesForMainSessionCoach($userId)
    {
        $userId = (int) $userId;
        $user = api_get_user_entity($userId);
        $listResCourseSession = [];

        $sessions = $user->getSessionsAsGeneralCoach();

        foreach ($sessions as $session) {
            $sessionId = $session->getId();
            $listCoursesInSession = self::getCoursesInSession($sessionId);
            foreach ($listCoursesInSession as $i => $courseId) {
                if (api_get_session_visibility($sessionId)) {
                    if (!isset($listResCourseSession[$courseId])) {
                        $listResCourseSession[$courseId] = [];
                    }
                    $listResCourseSession[$courseId][] = $sessionId;
                }
            }
        }

        return $listResCourseSession;
    }

    /**
     * Removes courses from a session in bulk (course list of session/session_course_list.php): the course
     * subscriptions, the users subscribed through them and the course counter of the session. Nothing else is
     * cleaned up (see unsubscribe_course_from_session() for the complete removal of one course).
     *
     * @param int[] $courseIds
     */
    public static function removeCoursesFromSession(int $sessionId, array $courseIds): void
    {
        $em = Container::getEntityManager();
        $courseIds = array_map('intval', $courseIds);

        $affectedRows = (int) $em->createQueryBuilder()
            ->delete(SessionRelCourse::class, 'src')
            ->where('src.session = :sessionId')
            ->andWhere('src.course IN (:courseIds)')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseIds', $courseIds)
            ->getQuery()
            ->execute()
        ;

        $em->createQueryBuilder()
            ->delete(SessionRelCourseRelUser::class, 'srcu')
            ->where('srcu.session = :sessionId')
            ->andWhere('srcu.course IN (:courseIds)')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseIds', $courseIds)
            ->getQuery()
            ->execute()
        ;

        // Never below zero: DQL has no GREATEST().
        $em->createQueryBuilder()
            ->update(Session::class, 's')
            ->set('s.nbrCourses', 'CASE WHEN s.nbrCourses > :affectedRows THEN s.nbrCourses - :affectedRows ELSE 0 END')
            ->where('s.id = :sessionId')
            ->setParameter('affectedRows', $affectedRows)
            ->setParameter('sessionId', $sessionId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Sets the position of a session in the custom session list (drag and drop order of session.ajax.php).
     */
    public static function setPosition(int $sessionId, int $position): void
    {
        Database::getManager()->createQueryBuilder()
            ->update(Session::class, 's')
            ->set('s.position', ':position')
            ->where('s.id = :sessionId')
            ->setParameter('position', $position)
            ->setParameter('sessionId', $sessionId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Return an array of course_id used in session $sessionId.
     *
     * @param $sessionId
     *
     * @return array
     */
    public static function getCoursesInSession($sessionId)
    {
        if (empty($sessionId)) {
            return [];
        }

        // list of course in this session
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('c.id')
            ->from(SessionRelCourse::class, 'src')
            ->leftJoin('src.course', 'c')
            ->where('IDENTITY(src.session) = :sessionId')
            ->setParameter('sessionId', (int) $sessionId)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'id');
    }

    /**
     * @param int $userId
     * @param int $courseId
     *
     * @return array
     */
    public static function searchCourseInSessionsFromUser($userId, $courseId)
    {
        $userId = (int) $userId;
        $courseId = (int) $courseId;
        if (empty($userId) || empty($courseId)) {
            return [];
        }

        // Wide table read as is (legacy row shape): DBAL QueryBuilder.
        return Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('*')
            ->from('session_rel_course_rel_user')
            ->where('c_id = :courseId')
            ->andWhere('user_id = :userId')
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $userId)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Subscribe and redirect to session after inscription.
     */
    public static function redirectToSession()
    {
        $sessionId = (int) ChamiloSession::read('session_redirect');
        $onlyOneCourseSessionToRedirect = ChamiloSession::read('only_one_course_session_redirect');
        if ($sessionId) {
            $sessionInfo = api_get_session_info($sessionId);
            if (!empty($sessionInfo)) {
                $userId = api_get_user_id();
                $response = self::isUserSubscribedAsStudent($sessionId, $userId);
                if ($response) {
                    $urlToRedirect = api_get_path(WEB_CODE_PATH).'session/index.php?session_id='.$sessionId;
                    if (!empty($onlyOneCourseSessionToRedirect)) {
                        $urlToRedirect = api_get_path(WEB_PATH).
                            'courses/'.$onlyOneCourseSessionToRedirect.'/index.php?id_session='.$sessionId;
                    }

                    header('Location: '.$urlToRedirect);
                    exit;
                }
            }
        }
    }

    /**
     * @return int
     */
    public static function getCountUsersInCourseSession(Course $course, Session $session)
    {
        $url = api_get_url_entity(api_get_current_access_url_id());

        return Database::getManager()
            ->createQuery("
                SELECT COUNT(DISTINCT IDENTITY(scu.user))
                FROM ".SessionRelCourseRelUser::class." scu
                INNER JOIN ".SessionRelUser::class." su
                    WITH scu.user = su.user
                    AND scu.session = su.session
                INNER JOIN ".AccessUrlRelUser::class." a
                    WITH a.user = su.user
                WHERE
                    scu.course = :course AND
                    su.relationType <> :relationType AND
                    scu.session = :session AND
                    a.url = :url
            ")
            ->setParameters([
                'course' => $course->getId(),
                'relationType' => Session::DRH,
                'session' => $session->getId(),
                'url' => $url,
            ])
            ->getSingleScalarResult();
    }

    /**
     * Get course IDs where user in not subscribed in session.
     *
     * @return array
     */
    public static function getAvoidedCoursesInSession(User $user, Session $session)
    {
        $courseIds = [];

        /** @var SessionRelCourse $sessionCourse */
        foreach ($session->getCourses() as $sessionCourse) {
            /** @var Course $course */
            $course = $sessionCourse->getCourse();

            if ($session->getUserInCourse($user, $course)->count()) {
                continue;
            }

            $courseIds[] = $course->getId();
        }

        return $courseIds;
    }

    /**
     * @param int             $userId
     * @param int             $sessionId
     * @param ExtraFieldValue $extraFieldValue
     * @param string          $collapsableLink
     *
     * @return array
     */
    public static function getCollapsableData($userId, $sessionId, $extraFieldValue, $collapsableLink)
    {
        $collapsed = 0;

        // Get default collapsed value in extra field
        $value = $extraFieldValue->get_values_by_handler_and_field_variable($sessionId, 'collapsed');
        if (!empty($value) && isset($value['value'])) {
            $collapsed = $value['value'];
        }

        $userRelSession = self::getUserSession($userId, $sessionId);

        if ($userRelSession) {
            if (isset($userRelSession['collapsed']) && '' != $userRelSession['collapsed']) {
                $collapsed = $userRelSession['collapsed'];
            }
        } else {
            return ['collapsed' => $collapsed, 'collapsable_link' => '&nbsp;'];
        }

        $link = $collapsableLink.'&session_id='.$sessionId.'&value=1';
        $image = '<i class="fa fa-folder-open"></i>';
        if (1 == $collapsed) {
            $link = $collapsableLink.'&session_id='.$sessionId.'&value=0';
            $image = '<i class="fa fa-folder"></i>';
        }

        $link = Display::url(
            $image,
            $link
        );

        return ['collapsed' => $collapsed, 'collapsable_link' => $link];
    }

    /**
     * Converts "start date" and "end date" to "From start date to end date" string.
     *
     * @param string|DateTime $startDate
     * @param string|DateTime $endDate
     * @param bool   $showTime
     * @param bool   $dateHuman
     *
     * @return string
     */
    public static function convertSessionDateToString($startDate, $endDate, $showTime, $dateHuman)
    {
        // api_get_local_time returns empty if date is invalid like 0000-00-00 00:00:00
        $startDateToLocal = api_get_local_time(
            $startDate,
            null,
            null,
            true,
            $showTime,
            $dateHuman
        );
        $endDateToLocal = api_get_local_time(
            $endDate,
            null,
            null,
            true,
            $showTime,
            $dateHuman
        );

        $format = $showTime ? DATE_TIME_FORMAT_LONG_24H : DATE_FORMAT_LONG_NO_DAY;

        $result = '';
        if (!empty($startDateToLocal) && !empty($endDateToLocal)) {
            $result = sprintf(
                get_lang('From %s to %s'),
                api_format_date($startDateToLocal, $format),
                api_format_date($endDateToLocal, $format)
            );
        } else {
            if (!empty($startDateToLocal)) {
                $result = get_lang('From').' '.api_format_date($startDateToLocal, $format);
            }
            if (!empty($endDateToLocal)) {
                $result = get_lang('Until').' '.api_format_date($endDateToLocal, $format);
            }
        }
        if (empty($result)) {
            $result = get_lang('No time limits');
        }

        return $result;
    }

    /**
     * @param int $id
     */
    public static function getSessionChangeUserReason($id): string
    {
        $reasons = self::getSessionChangeUserReasons();

        return $reasons[$id] ?? '';
    }

    public static function getSessionChangeUserReasons(): array
    {
        return [
            self::SESSION_CHANGE_USER_REASON_SCHEDULE => get_lang('Schedule changed'),
            self::SESSION_CHANGE_USER_REASON_CLASSROOM => get_lang('Classroom changed'),
            self::SESSION_CHANGE_USER_REASON_LOCATION => get_lang('Location changed'),
            //self::SESSION_CHANGE_USER_REASON_ENROLLMENT_ANNULATION => get_lang('Enrollment cancelled'),
        ];
    }

    public static function getStatusList()
    {
        return [
            self::STATUS_PLANNED => get_lang('Planned'),
            self::STATUS_PROGRESS => get_lang('In progress'),
            self::STATUS_FINISHED => get_lang('Finished'),
            self::STATUS_CANCELLED => get_lang('Cancelled'),
        ];
    }

    public static function getStatusLabel($status)
    {
        $list = self::getStatusList();

        if (!isset($list[$status])) {
            return get_lang('No status');
        }

        return $list[$status];
    }

    public static function getDefaultSessionTab()
    {
        $default = 'all';
        $view = api_get_setting('session.default_session_list_view');

        if ('false' !== $view && !empty($view)) {
            $default = $view;
        }

        return $default;
    }

    /**
     * @return string
     */
    public static function getSessionListTabs($listType): string
    {
        $tabs = [
            [
                'content' => get_lang('All sessions'),
                'url' => '/admin/session-list?list_type=all',
            ],
            [
                'content' => get_lang('Active sessions'),
                'url' => '/admin/session-list?list_type=active',
            ],
            [
                'content' => get_lang('Closed sessions'),
                'url' => '/admin/session-list?list_type=close',
            ],
            [
                'content' => get_lang('Custom list'),
                'url' => '/admin/session-list?list_type=custom',
            ],
            [
                'content' => get_lang('Replication'),
                'url' => '/admin/session-list?list_type=replication',
            ],
        ];
        $default = null;
        switch ($listType) {
            case 'all':
                $default = 1;
                break;
            case 'active':
                $default = 2;
                break;
            case 'close':
                $default = 3;
                break;
            case 'custom':
                $default = 4;
                break;
            case 'replication':
                $default = 5;
                break;
        }

        return Display::tabsOnlyLink($tabs, $default);
    }

    /**
     * Check if a session is followed by human resources manager.
     *
     * @param int $sessionId
     * @param int $userId
     *
     * @return bool
     */
    public static function isSessionFollowedByDrh($sessionId, $userId)
    {
        $userId = (int) $userId;
        $sessionId = (int) $sessionId;

        $qb = Container::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('s.id')
            ->from('session', 's')
            ->innerJoin('s', 'session_rel_user', 'sru', 'sru.session_id = s.id')
            ->where('sru.user_id = :userId')
            ->andWhere('sru.session_id = :sessionId')
            ->andWhere('sru.relation_type = :relationType')
            ->setParameter('userId', $userId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('relationType', Session::DRH);

        if (api_is_multiple_url_enabled()) {
            $qb->leftJoin('s', 'access_url_rel_session', 'a', 's.id = a.session_id')
                ->andWhere('a.access_url_id = :accessUrlId')
                ->setParameter('accessUrlId', (int) api_get_current_access_url_id());
        }

        return count($qb->executeQuery()->fetchAllAssociative()) > 0;
    }

    /**
     * Add a warning message when session is read-only mode.
     */
    public static function addFlashSessionReadOnly()
    {
        if (api_get_session_id() && !api_is_allowed_to_session_edit()) {
            Display::addFlash(
                Display::return_message(get_lang('The session is read only'), 'warning')
            );
        }
    }

    public static function insertUsersInCourses(array $studentIds, array $courseIds, int $sessionId)
    {
        $session = api_get_session_entity($sessionId);

        foreach ($courseIds as $courseId) {
            self::insertUsersInCourse($studentIds, $courseId, $sessionId, [], false);
        }

        foreach ($studentIds as $studentId) {
            $user = api_get_user_entity($studentId);

            $session->addUserInSession(Session::STUDENT, $user);
        }
    }

    /**
     * @throws \Doctrine\ORM\Exception\ORMException
     */
    public static function insertUsersInCourse(
        array $studentIds,
        int $courseId,
        int $sessionId,
        array $relationInfo = [],
        bool $updateSession = true,
        bool $sendNotification = false
    ) {
        $studentIds = array_values(array_unique(array_filter(array_map('intval', $studentIds))));

        if (empty($studentIds) || empty($courseId) || empty($sessionId)) {
            return;
        }

        $em = Database::getManager();
        $course = api_get_course_entity($courseId);
        $session = api_get_session_entity($sessionId);

        if (null === $course || null === $session) {
            return;
        }

        $relationInfo = array_merge(
            [
                'visibility' => 0,
                'status' => Session::STUDENT,
            ],
            $relationInfo
        );

        $usersToInsert = [];

        foreach ($studentIds as $studentId) {
            $user = api_get_user_entity($studentId);

            if (null === $user) {
                continue;
            }

            $subscription = $session->addUserInCourse($relationInfo['status'], $user, $course);

            // Session::addUserInCourse() returns null when the user is already subscribed: nothing to insert.
            if (null === $subscription) {
                continue;
            }

            $subscription->setVisibility($relationInfo['visibility']);

            Event::logUserSubscribedInCourseSession($user, $course, $session);

            if ($updateSession && !$session->hasUserInSession($user, Session::STUDENT)) {
                $session->addUserInSession(Session::STUDENT, $user);
            }

            $usersToInsert[] = $studentId;
        }

        if (empty($usersToInsert)) {
            return;
        }

        $em->persist($session);
        $em->flush();

        self::subscribeUsersToCourseForumNotifications(
            $usersToInsert,
            $courseId,
            $sessionId
        );

        if ($sendNotification) {
            foreach ($usersToInsert as $userId) {
                $user = api_get_user_entity($userId);

                if (null === $user) {
                    continue;
                }

                $courseTitle = $course->getTitle();
                $sessionTitle = $session->getTitle();

                $subject = sprintf(
                    get_lang('You have been enrolled in the course %s for the session %s'),
                    $courseTitle,
                    $sessionTitle
                );

                $message = sprintf(
                    get_lang('Hello %s, you have been enrolled in the course %s for the session %s.'),
                    UserManager::formatUserFullName($user, true),
                    $courseTitle,
                    $sessionTitle
                );

                MessageManager::send_message_simple(
                    $userId,
                    $subject,
                    $message,
                    api_get_user_id(),
                    false,
                    true,
                    false
                );
            }
        }
    }

    private static function allowed(?Session $session = null): bool
    {
        if (api_is_platform_admin()) {
            return true;
        }

        if (null === $session) {
            return false;
        }

        $user = api_get_user_entity();

        if (api_is_session_admin() &&
            'true' !== api_get_setting('session.allow_session_admins_to_manage_all_sessions')
        ) {

            if (!$session->hasUserAsSessionAdmin($user)) {
                return false;
            }
        }

        if (api_is_teacher() &&
            'true' === api_get_setting('session.allow_teachers_to_create_sessions')
        ) {
            if (!$session->hasUserAsGeneralCoach($user))  {
                return false;
            }
        }

        return true;
    }

    /**
     * Add classes (by their names) to a session.
     *
     * @param int   $sessionId
     * @param array $classesNames
     * @param bool  $deleteClassSessions Optional. Empty the session list for the usergroup (class)
     */
    private static function addClassesByName($sessionId, $classesNames, $deleteClassSessions = true)
    {
        if (!$classesNames) {
            return;
        }

        $usergroup = new UserGroupModel();

        foreach ($classesNames as $className) {
            if (empty($className)) {
                continue;
            }

            $usergroup->subscribe_sessions_to_usergroup(
                $usergroup->getIdByName($className),
                [$sessionId],
                $deleteClassSessions
            );
        }
    }

    /**
     * @param array $listA
     * @param array $listB
     *
     * @return int
     */
    private static function compareCatSessionInfo($listA, $listB)
    {
        if ($listA['sessionName'] == $listB['sessionName']) {
            return 0;
        } elseif ($listA['sessionName'] > $listB['sessionName']) {
            return 1;
        } else {
            return -1;
        }
    }

    /**
     * @param array $listA
     * @param array $listB
     *
     * @return int
     */
    private static function compareBySessionName($listA, $listB)
    {
        if ('' == $listB['catSessionName']) {
            return -1;
        } elseif ('' == $listA['catSessionName']) {
            return 1;
        } elseif ($listA['catSessionName'] == $listB['catSessionName']) {
            return 0;
        } elseif ($listA['catSessionName'] > $listB['catSessionName']) {
            return 1;
        } else {
            return -1;
        }
    }

    /**
     * @param array $listA
     * @param array $listB
     *
     * @return int
     */
    private static function compareByUserCourseCat($listA, $listB)
    {
        if ($listA['courseInUserCategoryTitle'] == $listB['courseInUserCategoryTitle']) {
            return 0;
        } elseif ($listA['courseInUserCategoryTitle'] > $listB['courseInUserCategoryTitle']) {
            return 1;
        } else {
            return -1;
        }
    }

    /**
     * @param array $listA
     * @param array $listB
     *
     * @return int
     */
    private static function compareByCourse($listA, $listB)
    {
        if ($listA['title'] == $listB['title']) {
            return 0;
        } elseif ($listA['title'] > $listB['title']) {
            return 1;
        } else {
            return -1;
        }
    }

    public static function getGeneralCoachesIdForSession(int $sessionId): array
    {
        return api_get_session_entity($sessionId)
            ->getGeneralCoaches()
            ->map(fn(User $user) => $user->getId())
            ->getValues();
    }

    public static function getGeneralCoachesNamesForSession(int $sessionId): array
    {
        return api_get_session_entity($sessionId)
            ->getGeneralCoaches()
            ->map(fn(User $user) => $user->getFullName())
            ->getValues();
    }

    public static function sessionHasSessionAdmin(int $sessionId, int $userId): bool
    {
        $adminIds = api_get_session_entity($sessionId)
            ->getSessionAdmins()
            ->map(fn(User $user) => $user->getId())
            ->getValues();

        return in_array($userId, $adminIds);
    }

    /**
     * Whether $userId is a general coach of the given session.
     * A missing or zero session/user id is never a match: this must not grant
     * blanket tracking access across sessions.
     */
    public static function sessionHasGeneralCoach(int $sessionId, int $userId): bool
    {
        if ($sessionId <= 0 || $userId <= 0) {
            return false;
        }

        $session = api_get_session_entity($sessionId);
        if (null === $session) {
            return false;
        }

        $coachIds = $session
            ->getGeneralCoaches()
            ->map(fn (User $user) => $user->getId())
            ->getValues();

        return in_array($userId, $coachIds, true);
    }

    /**
     * Retrieves all user IDs associated with a session including coaches and students.
     *
     * @param int $sessionId The session ID.
     * @return array An array of user IDs.
     */
    public static function getAllUserIdsInSession(int $sessionId): array
    {
        $users = [];
        $session = api_get_session_entity($sessionId);
        if ($session) {
            $courses = $session->getCourses();
            if (!empty($courses)) {
                foreach ($courses as $sessionRelCourse) {
                    $course = $sessionRelCourse->getCourse();
                    $coachSubscriptions = $session->getSessionRelCourseRelUsersByStatus($course, Session::COURSE_COACH);
                    foreach ($coachSubscriptions as $coachSubscription) {
                        $users[]['user_id'] = $coachSubscription->getUser()->getId();
                    }

                    $userCourseSubscriptions = $session->getSessionRelCourseRelUsersByStatus($course, Session::STUDENT);
                    foreach ($userCourseSubscriptions as $courseSubscription) {
                        $users[]['user_id'] = $courseSubscription->getUser()->getId();
                    }

                }
            }

            $generalCoachesId = self::getGeneralCoachesIdForSession($sessionId);
            if (!empty($generalCoachesId)) {
                foreach ($generalCoachesId as $generalCoachId) {
                    $users[]['user_id'] = $generalCoachId;
                }
            }
        }

        return $users;
    }

    /**
     * Retrieves a list of parent sessions.
     */
    public static function getListOfParentSessions(): array
    {
        $sessions = [];
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('s.id AS id', 's.title AS title')
            ->from(Session::class, 's')
            ->orderBy('s.title', 'ASC')
            ->getQuery()
            ->getArrayResult();

        foreach ($rows as $row) {
            $sessions[$row['id']] = $row['title'];
        }

        return $sessions;
    }


    /**
     * Method to export sessions data as CSV
     */
    public static function exportSessionsAsCSV(array $selectedSessions): void
    {
        $csvData = [];
        $headersGenerated = false;
        $csvHeaders = [];

        foreach ($selectedSessions as $sessionId) {
            $courses = SessionManager::get_course_list_by_session_id($sessionId);

            if (!empty($courses)) {
                foreach ($courses as $course) {
                    $courseCode = $course['course_code'];
                    $courseId = $course['id'];
                    $studentList = CourseManager::get_student_list_from_course_code(
                        $courseCode,
                        true,
                        $sessionId
                    );

                    $userIds = array_keys($studentList);

                    [$generatedHeaders, $csvContent] = self::generateSessionCourseReportData($sessionId, $courseId, $userIds);

                    if (!$headersGenerated) {
                        $csvHeaders = $generatedHeaders;
                        $headersGenerated = true;
                    }

                    foreach ($csvContent as $row) {
                        $csvData[] = $row;
                    }
                }
            }
        }

        if (!empty($csvData)) {
            array_unshift($csvData, $csvHeaders);
            $filename = 'export_session_courses_reports_complete_' . date('Y-m-d_H-i-s') . '.csv';
            Export::arrayToCsvSimple($csvData, $filename);
            exit;
        }
    }

    /**
     * Exports session data as a ZIP file with CSVs and sends it for download.
     */
    public static function exportSessionsAsZip(array $sessionList): string
    {
        $archivePath = api_get_path(SYS_ARCHIVE_PATH);
        $tempZipFile = $archivePath.api_get_unique_id().'.zip';

        if (!is_dir($archivePath) || !is_writable($archivePath)) {
            throw new \RuntimeException("Archive directory is not writable: $archivePath");
        }

        $zip = new \ZipArchive();
        if (true !== $zip->open($tempZipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
            throw new \RuntimeException("Unable to open ZIP for writing: $tempZipFile");
        }

        $tempCsvFiles = [];

        foreach ($sessionList as $sessionItemId) {
            $courses = SessionManager::get_course_list_by_session_id($sessionItemId);

            if (empty($courses)) {
                continue;
            }

            $sessionInfo = api_get_session_info($sessionItemId);

            foreach ($courses as $course) {
                $courseCode = $course['course_code'];
                $courseId = $course['id'];
                $courseInfo = api_get_course_info_by_id($courseId);

                $studentList = CourseManager::get_student_list_from_course_code($courseCode, true, $sessionItemId);
                $userIds = array_keys($studentList);

                [$csvHeaders, $csvContent] = self::generateSessionCourseReportData($sessionItemId, $courseId, $userIds);
                array_unshift($csvContent, $csvHeaders);

                // Use a unique temp path to avoid collisions from special characters in names
                $tempCsvPath = $archivePath.api_get_unique_id().'.csv';
                $handle = fopen($tempCsvPath, 'w');
                if (false === $handle) {
                    continue;
                }
                foreach ($csvContent as $row) {
                    fputcsv($handle, \Chamilo\CoreBundle\Helpers\CsvFormulaEscaper::escapeRow((array) $row), ',');
                }
                fclose($handle);

                // Build a safe internal ZIP filename from the human-readable names
                $safeName = preg_replace('/[\/\\\:\*\?"<>\|]/', '_', $sessionInfo['name'].'_'.$courseInfo['name']);
                $internalName = $safeName.'.csv';

                if ($zip->addFile($tempCsvPath, $internalName)) {
                    $tempCsvFiles[] = $tempCsvPath;
                } else {
                    unlink($tempCsvPath);
                }
            }
        }

        if (!$zip->close()) {
            foreach ($tempCsvFiles as $f) {
                @unlink($f);
            }
            throw new \RuntimeException('Could not close the ZIP archive.');
        }

        foreach ($tempCsvFiles as $f) {
            @unlink($f);
        }

        if (!file_exists($tempZipFile)) {
            throw new \RuntimeException('ZIP file was not created. The selected sessions may have no courses.');
        }

        return $tempZipFile;
    }

    private static function generateSessionCourseReportData($sessionId, $courseId, $userIds): array
    {
        $em = Database::getManager();
        $sessionRepository = $em->getRepository(Session::class);
        $session = $sessionRepository->find($sessionId);

        if (!$session instanceof Session) {
            throw new \InvalidArgumentException("Invalid session object for session ID $sessionId");
        }

        $courseInfo = api_get_course_info_by_id($courseId);
        $courseCode = $courseInfo['code'];

        $csvHeaders = [
            get_lang('Session name'),
            get_lang('Session access dates'),
            get_lang('Session display dates'),
            get_lang('Course name'),
            get_lang('Official code'),
            get_lang('First name'),
            get_lang('Last name'),
            get_lang('Login'),
            get_lang('Time'),
            get_lang('Progress'),
            get_lang('Exercise progress'),
            get_lang('Exercise average'),
            get_lang('Score'),
            get_lang('Score') . ' - ' . get_lang('Best attempt'),
            get_lang('Assignments'),
            get_lang('Messages'),
            get_lang('Classes'),
            get_lang('Registration date'),
            get_lang('First access to course'),
            get_lang('Latest access in course'),
        ];

        $csvData = TrackingCourseLog::getUserData(
            null,
            count($userIds),
            null,
            null,
            [],
            true,
            true,
            $courseCode,
            $sessionId,
            true,
            $userIds
        );

        $rawCsvContent = ChamiloSession::read('csv_content');

        if (empty($rawCsvContent)) {
            return [$csvHeaders, []];
        }

        $csvContent = [];
        foreach ($rawCsvContent as $row) {
            $alignedRow = [
                $row['session_name'] ?? '',
                $row['session_startdate'] ?? '',
                $row['session_enddate'] ?? '',
                $row['course_name'] ?? '',
                $row['official_code'] ?? '',
                $row['firstname'] ?? '',
                $row['lastname'] ?? '',
                $row['username'] ?? '',
                $row['time'] ?? '',
                $row['average_progress'] ?? '',
                $row['exercise_progress'] ?? '',
                $row['exercise_average'] ?? '',
                $row['student_score'] ?? '',
                $row['student_score_best'] ?? '',
                $row['count_assignments'] ?? '',
                $row['count_messages'] ?? '',
                $row['classes'] ?? '',
                $row['registered_at'] ?? '',
                $row['first_connection'] ?? '',
                $row['last_connection'] ?? '',
            ];
            $csvContent[] = $alignedRow;
        }

        return [$csvHeaders, $csvContent];
    }

    public static function isCourseUserSubscriptionLimitedToSessionUsers(): bool
    {
        return 'true' === api_get_setting('session.session_course_users_subscription_limited_to_session_users');
    }

    /**
     * Base query of the candidate users of the "Subscribe users to this session" page, shared by its search and its
     * lists. Never HR managers (user status DRH) nor user status 6 (anonymous). Ordered by last name, first name
     * and username, preceded by the official code when requested. $accessUrlId -1 for no access URL scope,
     * $creatorId 0 for no restriction to the users created by that user.
     */
    private static function buildSubscriptionPickerQuery(
        int $accessUrlId,
        int $creatorId,
        bool $orderByOfficialCode
    ): OrmQueryBuilder {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'u.id AS id',
                'u.username AS username',
                'u.lastname AS lastname',
                'u.firstname AS firstname',
                'u.officialCode AS official_code'
            )
            ->from(User::class, 'u')
            ->where('u.status <> 6')
            ->andWhere('u.status <> :drh')
            ->andWhere('u.active <> :softDeleted')
            ->setParameter('drh', DRH)
            ->setParameter('softDeleted', User::SOFT_DELETED)
        ;

        if (-1 !== $accessUrlId) {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM '.AccessUrlRelUser::class.' aru'
                .' WHERE IDENTITY(aru.user) = u.id AND IDENTITY(aru.url) = :accessUrlId)'
            )->setParameter('accessUrlId', $accessUrlId);
        }
        if (0 !== $creatorId) {
            $qb->andWhere('u.creatorId = :creatorId')->setParameter('creatorId', $creatorId);
        }
        if ($orderByOfficialCode) {
            $qb->addOrderBy('u.officialCode', 'ASC');
        }
        $qb->addOrderBy('u.lastname', 'ASC')
            ->addOrderBy('u.firstname', 'ASC')
            ->addOrderBy('u.username', 'ASC')
            ->addOrderBy('u.id', 'ASC')
        ;

        return $qb;
    }

    /**
     * Users matching the first letters typed in the single/multiple registration of a session ("single": username,
     * last name or first name, at most 11 rows so the page can tell there are more; "multiple": last name,
     * without the users in $excludeUserIds; "any_session": users not subscribed to any session at all, in any
     * role). The wildcards typed by the user (% and _) match themselves.
     *
     * @param array<int, int> $excludeUserIds
     *
     * @return array<int, array{id: int, username: string, lastname: ?string, firstname: ?string, official_code: ?string}>
     */
    public static function searchUsersToSubscribeToSessionCourse(
        string $type,
        string $needle,
        array $excludeUserIds,
        int $accessUrlId,
        bool $orderByOfficialCode,
        int $creatorId = 0
    ): array {
        if (!in_array($type, ['single', 'multiple', 'any_session'], true)) {
            return [];
        }

        $qb = self::buildSubscriptionPickerQuery($accessUrlId, $creatorId, $orderByOfficialCode);
        $like = addcslashes($needle, '\\%_').'%';

        switch ($type) {
            case 'single':
                $qb->andWhere('(u.username LIKE :like OR u.lastname LIKE :like OR u.firstname LIKE :like)')
                    ->setParameter('like', $like)
                    ->setMaxResults(11);
                break;
            case 'multiple':
                $qb->andWhere('u.lastname LIKE :like')->setParameter('like', $like);
                break;
            case 'any_session':
                $qb->andWhere(
                    'NOT EXISTS (SELECT 1 FROM '.SessionRelUser::class.' sru WHERE IDENTITY(sru.user) = u.id)'
                );
                break;
        }

        if ('multiple' === $type && !empty($excludeUserIds)) {
            $qb->andWhere($qb->expr()->notIn('u.id', ':excluded'))
                ->setParameter('excluded', array_map('intval', $excludeUserIds), ArrayParameterType::INTEGER);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Ids of the students of a session that are subscribed to a course of it.
     *
     * @return array<int, int>
     */
    public static function getSessionStudentIdsInCourse(int $sessionId, int $courseId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(sru.user) AS user_id')
            ->from(SessionRelUser::class, 'sru')
            ->innerJoin(
                SessionRelCourseRelUser::class,
                'scu',
                'WITH',
                'scu.session = sru.session AND scu.user = sru.user'
            )
            ->where('IDENTITY(sru.session) = :sessionId')
            ->andWhere('IDENTITY(scu.course) = :courseId')
            ->andWhere('sru.relationType = :relationType')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('relationType', Session::STUDENT)
            ->orderBy('sru.user')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['user_id'], $rows);
    }

    /**
     * Ids of the users registered as students in a course of a session (session_rel_course_rel_user).
     *
     * @return array<int, int>
     */
    public static function getCourseStudentIdsOfSession(int $sessionId, int $courseId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(scu.user) AS user_id')
            ->from(SessionRelCourseRelUser::class, 'scu')
            ->where('IDENTITY(scu.session) = :sessionId')
            ->andWhere('IDENTITY(scu.course) = :courseId')
            ->andWhere('scu.status = :status')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('status', Session::STUDENT)
            ->orderBy('scu.user')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['user_id'], $rows);
    }

    /**
     * Removes the registration of users in a course of a session, and only that (the session subscription stays).
     *
     * @param array<int, int> $userIds
     */
    public static function deleteUsersFromSessionCourse(int $sessionId, int $courseId, array $userIds): void
    {
        $userIds = array_values(array_filter(array_map('intval', $userIds)));
        if (empty($userIds)) {
            return;
        }

        Container::getEntityManager()->createQueryBuilder()
            ->delete(SessionRelCourseRelUser::class, 'scu')
            ->where('IDENTITY(scu.session) = :sessionId')
            ->andWhere('IDENTITY(scu.course) = :courseId')
            ->andWhere('IDENTITY(scu.user) IN (:userIds)')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('userIds', $userIds, ArrayParameterType::INTEGER)
            ->getQuery()
            ->execute();
    }

    /**
     * Students of a session that are subscribed to a course of it, for the right-hand list of the registration
     * page.
     *
     * @return array<int, array{id: int, username: string, lastname: ?string, firstname: ?string, official_code: ?string, session_id: int}>
     */
    public static function getSessionCourseStudentsForPicker(
        int $sessionId,
        int $courseId,
        int $accessUrlId,
        bool $orderByOfficialCode,
        int $creatorId = 0
    ): array {
        $qb = self::buildSubscriptionPickerQuery($accessUrlId, $creatorId, $orderByOfficialCode);
        $qb->addSelect('IDENTITY(sru.session) AS session_id')
            ->innerJoin(
                SessionRelUser::class,
                'sru',
                'WITH',
                'sru.user = u AND IDENTITY(sru.session) = :sessionId AND sru.relationType = :student'
            )
            ->andWhere(
                'EXISTS (SELECT 1 FROM '.SessionRelCourseRelUser::class.' scu WHERE scu.session = sru.session'
                .' AND scu.user = u AND IDENTITY(scu.course) = :courseId)'
            )
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('student', Session::STUDENT);

        return array_map(
            static function (array $row): array {
                $row['session_id'] = (int) $row['session_id'];

                return $row;
            },
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * All the users (HR managers excluded) with, when they are subscribed as students to the session, its id in
     * "session_id" (null otherwise), optionally restricted to a list of user ids (extra field filter: an empty list
     * matches nobody).
     *
     * @param array<int, int>|null $onlyUserIds
     *
     * @return array<int, array{id: int, username: string, lastname: ?string, firstname: ?string, official_code: ?string, session_id: ?int}>
     */
    public static function getUsersWithSessionSubscription(
        int $sessionId,
        int $accessUrlId,
        bool $orderByOfficialCode,
        ?array $onlyUserIds,
        int $creatorId = 0
    ): array {
        if (null !== $onlyUserIds && empty($onlyUserIds)) {
            return [];
        }

        $qb = self::buildSubscriptionPickerQuery($accessUrlId, $creatorId, $orderByOfficialCode);
        $qb->addSelect('IDENTITY(sru.session) AS session_id')
            ->leftJoin(
                SessionRelUser::class,
                'sru',
                'WITH',
                'sru.user = u AND IDENTITY(sru.session) = :sessionId AND sru.relationType = :student'
            )
            ->setParameter('sessionId', $sessionId)
            ->setParameter('student', Session::STUDENT);
        if (null !== $onlyUserIds) {
            $qb->andWhere($qb->expr()->in('u.id', ':onlyUserIds'))
                ->setParameter('onlyUserIds', array_map('intval', $onlyUserIds), ArrayParameterType::INTEGER);
        }

        return array_map(
            static function (array $row): array {
                $row['session_id'] = null === $row['session_id'] ? null : (int) $row['session_id'];

                return $row;
            },
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * The sessions of the export of sessions, one row per general coach: id, title, coach username, access dates
     * ("Y-m-d H:i:s" or empty), visibility and session category id. A session without a general coach is not
     * exported. $sessionId 0 for all of them. $accessUrlId -1 for no access URL scope.
     *
     * @return array<int, array{id: int, title: string, username: string, access_start_date: string, access_end_date: string, visibility: int, session_category_id: ?int}>
     */
    public static function getSessionsForExport(int $sessionId, int $accessUrlId): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                's.id AS id',
                's.title AS title',
                'u.username AS username',
                's.accessStartDate AS access_start_date',
                's.accessEndDate AS access_end_date',
                's.visibility AS visibility',
                'IDENTITY(s.category) AS session_category_id'
            )
            ->from(Session::class, 's')
            ->innerJoin(
                SessionRelUser::class,
                'sru',
                'WITH',
                'sru.session = s AND sru.relationType = :generalCoach'
            )
            ->innerJoin('sru.user', 'u')
            ->setParameter('generalCoach', Session::GENERAL_COACH)
            ->orderBy('s.id', 'ASC')
            ->addOrderBy('u.id', 'ASC');

        if (0 !== $sessionId) {
            $qb->andWhere('s.id = :sessionId')->setParameter('sessionId', $sessionId);
        }
        if (-1 !== $accessUrlId) {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM '.AccessUrlRelSession::class.' aus'
                .' WHERE IDENTITY(aus.session) = s.id AND IDENTITY(aus.url) = :accessUrlId)'
            )->setParameter('accessUrlId', $accessUrlId);
        }

        return array_map(
            static function (array $row): array {
                foreach (['access_start_date', 'access_end_date'] as $key) {
                    $row[$key] = $row[$key] instanceof DateTimeInterface ? $row[$key]->format('Y-m-d H:i:s') : '';
                }
                $row['session_category_id'] = null === $row['session_category_id']
                    ? null
                    : (int) $row['session_category_id'];

                return $row;
            },
            $qb->getQuery()->getArrayResult()
        );
    }

    /**
     * Usernames of the students of a session (export of sessions).
     *
     * @return array<int, string>
     */
    public static function getSessionStudentUsernames(int $sessionId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('u.username AS username')
            ->from(SessionRelUser::class, 'sru')
            ->innerJoin('sru.user', 'u')
            ->where('IDENTITY(sru.session) = :sessionId')
            ->andWhere('sru.relationType = :student')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('student', Session::STUDENT)
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_values(array_unique(array_column($rows, 'username')));
    }

    /**
     * Courses of a session that have registered users, one row per course (code and course id), for the export of
     * sessions.
     *
     * @return array<int, array{code: string, c_id: int}>
     */
    public static function getSessionCoursesForExport(int $sessionId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT c.id AS c_id', 'c.code AS code')
            ->from(SessionRelCourseRelUser::class, 'scu')
            ->innerJoin('scu.course', 'c')
            ->where('IDENTITY(scu.session) = :sessionId')
            ->setParameter('sessionId', $sessionId)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => ['code' => (string) $row['code'], 'c_id' => (int) $row['c_id']],
            $rows
        );
    }

    /**
     * Usernames of the coaches of a course in a session.
     *
     * @return array<int, string>
     */
    public static function getSessionCourseCoachUsernames(int $sessionId, int $courseId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('u.username AS username')
            ->from(SessionRelCourseRelUser::class, 'scu')
            ->innerJoin('scu.user', 'u')
            ->where('IDENTITY(scu.session) = :sessionId')
            ->andWhere('IDENTITY(scu.course) = :courseId')
            ->andWhere('scu.status = :coach')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('coach', Session::COURSE_COACH)
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'username');
    }

    /**
     * Usernames of the users registered in a course of a session that are subscribed to the session as students.
     *
     * @return array<int, string>
     */
    public static function getSessionCourseStudentUsernames(int $sessionId, int $courseId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('u.username AS username')
            ->from(SessionRelCourseRelUser::class, 'scu')
            ->innerJoin('scu.user', 'u')
            ->innerJoin(
                SessionRelUser::class,
                'sru',
                'WITH',
                'sru.user = scu.user AND sru.session = scu.session AND sru.relationType = :student'
            )
            ->where('IDENTITY(scu.session) = :sessionId')
            ->andWhere('IDENTITY(scu.course) = :courseId')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('courseId', $courseId)
            ->setParameter('student', Session::STUDENT)
            ->orderBy('u.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_values(array_unique(array_column($rows, 'username')));
    }

    /**
     * Id and title of the sessions of the access URL (all of them for -1), by title.
     *
     * @return array<int, array{id: int, title: string}>
     */
    public static function getSessionTitlesForSelect(int $accessUrlId): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('s.id AS id', 's.title AS title')
            ->from(Session::class, 's')
            ->orderBy('s.title', 'ASC')
            ->addOrderBy('s.id', 'ASC');
        if (-1 !== $accessUrlId) {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM '.AccessUrlRelSession::class.' aus'
                .' WHERE IDENTITY(aus.session) = s.id AND IDENTITY(aus.url) = :accessUrlId)'
            )->setParameter('accessUrlId', $accessUrlId);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * @return array<int, int>
     */
    public static function getSessionStudentUserIds(int $sessionId): array
    {
        if (0 >= $sessionId) {
            return [];
        }

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('IDENTITY(sru.user) AS user_id')
            ->from(SessionRelUser::class, 'sru')
            ->where('IDENTITY(sru.session) = :sessionId')
            ->andWhere('sru.relationType = :relationType')
            ->setParameter('sessionId', $sessionId)
            ->setParameter('relationType', Session::STUDENT)
            ->getQuery()
            ->getArrayResult();
        $userIds = [];

        foreach ($rows as $row) {
            $userId = (int) $row['user_id'];
            $userIds[$userId] = $userId;
        }

        return $userIds;
    }

    /**
     * @param array<int|string> $userIds
     *
     * @return array<int, int>
     */
    public static function filterUsersSubscribedToSession(int $sessionId, array $userIds): array
    {
        if (0 >= $sessionId || empty($userIds)) {
            return [];
        }

        $userIds = array_values(
            array_unique(
                array_filter(
                    array_map('intval', $userIds)
                )
            )
        );

        if (empty($userIds)) {
            return [];
        }

        $sessionUserIds = self::getSessionStudentUserIds($sessionId);

        return array_values(
            array_intersect($userIds, $sessionUserIds)
        );
    }

    /**
     * Applies default coach access dates when no explicit coach dates were provided.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function applyDefaultCoachAccessDates(
        ?string $startDate,
        ?string $endDate,
        ?string $coachStartDate,
        ?string $coachEndDate
    ): array {
        if (empty($coachStartDate) && !empty($startDate)) {
            $daysBefore = self::getPositiveIntegerSetting('session.session_days_before_coach_access');

            if (0 < $daysBefore) {
                $coachStartDate = self::shiftSessionDate($startDate, -$daysBefore);
            }
        }

        if (empty($coachEndDate) && !empty($endDate)) {
            $daysAfter = self::getPositiveIntegerSetting('session.session_days_after_coach_access');

            if (0 < $daysAfter) {
                $coachEndDate = self::shiftSessionDate($endDate, $daysAfter);
            }
        }

        return [$coachStartDate, $coachEndDate];
    }

    private static function getPositiveIntegerSetting(string $setting): int
    {
        $value = (int) api_get_setting($setting);

        return max(0, $value);
    }

    private static function shiftSessionDate(string $date, int $days): ?string
    {
        $date = trim($date);

        if ('' === $date) {
            return null;
        }

        $format = str_contains($date, ':') && 19 === strlen($date)
            ? 'Y-m-d H:i:s'
            : 'Y-m-d H:i';

        $dateTime = DateTimeImmutable::createFromFormat($format, $date);

        if (!$dateTime instanceof DateTimeImmutable) {
            return null;
        }

        if (0 < $days) {
            $dateTime = $dateTime->modify('+'.$days.' days');
        } elseif (0 > $days) {
            $dateTime = $dateTime->modify($days.' days');
        }

        return $dateTime->format($format);
    }

    /**
     * A page of the session categories of the current access URL with the number of sessions of the URL in each
     * (admin/session categories list). Up to $limit + 1 rows are returned so that the caller can tell whether a
     * next page exists.
     *
     * @param string $sort  title, nbr_session, date_start or date_end (anything else sorts by title)
     * @param string $order ASC or DESC
     *
     * @return array{total: int, rows: array<int, array{id: int, title: string, date_start: string|null, date_end: string|null, nbr_session: int}>}
     */
    public static function getSessionCategoryPage(?string $keyword, string $sort, string $order, int $limit, int $from): array
    {
        $em = Container::getEntityManager();
        $urlId = (int) api_get_current_access_url_id();

        $qb = self::sessionCategoryRowsQueryBuilder(false)
            ->where('IDENTITY(sc.url) = :urlId')
            ->setParameter('urlId', $urlId);
        $keyword = trim((string) $keyword);
        if ('' !== $keyword) {
            $qb->andWhere('sc.title LIKE :keyword')
                ->setParameter('keyword', '%'.addcslashes($keyword, '%_\\').'%');
        }
        $categories = array_map([self::class, 'toLegacySessionCategoryRow'], $qb->getQuery()->getArrayResult());

        $counts = [];
        if ([] !== $categories) {
            $countRows = $em->createQueryBuilder()
                ->select('IDENTITY(s.category) AS category_id', 'COUNT(DISTINCT s.id) AS nb')
                ->from(Session::class, 's')
                ->innerJoin(AccessUrlRelSession::class, 'us', 'WITH', 'us.session = s')
                ->where('IDENTITY(us.url) = :urlId')
                ->andWhere('IDENTITY(s.category) IN (:ids)')
                ->groupBy('s.category')
                ->setParameter('urlId', $urlId)
                ->setParameter('ids', array_column($categories, 'id'))
                ->getQuery()
                ->getArrayResult();
            foreach ($countRows as $countRow) {
                $counts[(int) $countRow['category_id']] = (int) $countRow['nb'];
            }
        }
        foreach ($categories as &$category) {
            $category['id'] = (int) $category['id'];
            $category['nbr_session'] = $counts[$category['id']] ?? 0;
        }
        unset($category);

        $key = in_array($sort, ['nbr_session', 'date_start', 'date_end'], true) ? $sort : 'title';
        $sign = 'DESC' === strtoupper($order) ? -1 : 1;
        usort(
            $categories,
            static fn (array $a, array $b): int => $sign * ($a[$key] <=> $b[$key]) ?: $a['id'] <=> $b['id']
        );

        return [
            'total' => count($categories),
            'rows' => array_slice($categories, max(0, $from), $limit + 1),
        ];
    }

    /**
     * A page of the courses of a session with their room and branch (session course list). Up to $limit + 1 rows
     * are returned so that the caller can tell whether a next page exists.
     *
     * @param string $sort title or nbr_users (anything else sorts by title)
     *
     * @return array<int, array{id: int, code: string, title: string|null, nbr_users: int, room_title: string|null, branch_title: string|null}>
     */
    public static function getSessionCoursesPage(int $sessionId, string $sort, int $limit, int $from): array
    {
        return Container::getEntityManager()->createQueryBuilder()
            ->select(
                'c.id AS id',
                'c.code AS code',
                'c.title AS title',
                'src.nbrUsers AS nbr_users',
                'r.title AS room_title',
                'b.title AS branch_title'
            )
            ->from(SessionRelCourse::class, 'src')
            ->innerJoin('src.course', 'c')
            ->leftJoin('src.room', 'r')
            ->leftJoin('r.branch', 'b')
            ->where('IDENTITY(src.session) = :sessionId')
            ->orderBy('nbr_users' === $sort ? 'src.nbrUsers' : 'c.title')
            ->addOrderBy('c.id')
            ->setParameter('sessionId', $sessionId)
            ->setFirstResult(max(0, $from))
            ->setMaxResults($limit + 1)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * The id and title of the sessions of a category, by title.
     *
     * @return array<int, array{id: int, title: string}>
     */
    public static function getSessionsOfCategory(int $categoryId): array
    {
        return Container::getEntityManager()->createQueryBuilder()
            ->select('s.id AS id', 's.title AS title')
            ->from(Session::class, 's')
            ->where('IDENTITY(s.category) = :categoryId')
            ->orderBy('s.title')
            ->addOrderBy('s.id')
            ->setParameter('categoryId', $categoryId)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * The id and title of the sessions that are not in the category (all of them without a category id), limited
     * to the current access URL when several are used.
     *
     * @return array<int, array{id: int, title: string}>
     */
    public static function getSessionsOutsideCategory(?int $categoryId, ?int $accessUrlId = null): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('s.id AS id', 's.title AS title')
            ->from(Session::class, 's')
            ->orderBy('s.title')
            ->addOrderBy('s.id');
        if (null !== $categoryId) {
            $qb->andWhere('(s.category IS NULL OR IDENTITY(s.category) <> :categoryId)')
                ->setParameter('categoryId', $categoryId);
        }
        if (null !== $accessUrlId) {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM '.AccessUrlRelSession::class.' rel WHERE rel.session = s AND IDENTITY(rel.url) = :urlId)'
            )->setParameter('urlId', $accessUrlId);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Put the sessions in a category, or out of any category when $categoryId is null.
     *
     * @param int[] $sessionIds
     */
    public static function setSessionsCategory(array $sessionIds, ?int $categoryId): void
    {
        $sessionIds = array_values(array_unique(array_map('intval', $sessionIds)));
        if ([] === $sessionIds) {
            return;
        }

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->update(Session::class, 's')
            ->where('s.id IN (:ids)')
            ->setParameter('ids', $sessionIds);
        if (null === $categoryId) {
            $qb->set('s.category', 'NULL');
        } else {
            $qb->set('s.category', ':categoryId')->setParameter('categoryId', $categoryId);
        }
        $qb->getQuery()->execute();
    }
}
