<?php
/* For licensing terms, see /license.txt */

use Chamilo\CourseBundle\Entity\CAttendanceCalendar;
use Chamilo\CourseBundle\Entity\CAttendanceSheet;
use Chamilo\UserBundle\Entity\User;
use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\Query\Expr\Join;
use Symfony\Component\HttpFoundation\Request as HttpRequest;

/**
 * Responses to AJAX calls.
 */
require_once __DIR__.'/../global.inc.php';

$request = HttpRequest::createFromGlobals();
$isRequestByAjax = $request->isXmlHttpRequest();

$action = $_REQUEST['a'];

$attendanceActions = [
    'comment_attendance',
    'get_attendance_comment',
    'block_attendance_calendar',
    'get_attendance_sign',
    'remove_attendance_sign',
    'sign_attendance',
];

if (in_array($action, $attendanceActions)) {
    api_block_anonymous_users(false);
}

/**
 * Returns the attendance calendar when it belongs to the given course (the current one by default).
 *
 * @return CAttendanceCalendar|null
 */
function getAttendanceCalendarInCourse($calendarId, $courseId = 0)
{
    $courseId = (int) (!empty($courseId) ? $courseId : api_get_course_int_id());
    if (empty($courseId) || empty($calendarId)) {
        return null;
    }

    /** @var CAttendanceCalendar|null $calendar */
    $calendar = Database::getManager()->find('ChamiloCourseBundle:CAttendanceCalendar', (int) $calendarId);
    if (null === $calendar || (int) $calendar->getCId() !== $courseId) {
        return null;
    }

    return $calendar;
}

switch ($action) {
    case 'comment_attendance':
        $selected = $_REQUEST['selected'];
        $comment = $_REQUEST['comment'];
        if (!empty($selected) && api_is_allowed_to_edit(null, true)) {
            list($prefix, $userId, $attendanceCalendarId) = explode('-', $selected);
            $calendar = getAttendanceCalendarInCourse($attendanceCalendarId);
            if (null !== $calendar) {
                $attendance = new Attendance();
                $attendance->saveComment(
                    (int) $userId,
                    (int) $attendanceCalendarId,
                    $comment,
                    (int) $calendar->getAttendanceId()
                );
                echo 1;
                exit;
            }
        }
        echo 0;
        break;
    case 'get_attendance_comment':
        $selected = $_REQUEST['selected'];
        if (!empty($selected) && api_is_allowed_to_edit(null, true)) {
            list($prefix, $userId, $attendanceCalendarId) = explode('-', $selected);
            if (null === getAttendanceCalendarInCourse($attendanceCalendarId)) {
                exit;
            }
            $attendance = new Attendance();
            $commentInfo = $attendance->getComment(
                (int) $userId,
                (int) $attendanceCalendarId
            );
            echo json_encode(
              [
                  'comment' => $commentInfo['comment'],
                  'author' => !empty($commentInfo['author']) ? get_lang('Author').': '.$commentInfo['author'] : '',
              ]
            );
        }
        break;
    case 'block_attendance_calendar':
        $calendarId = (int) $_REQUEST['calendar_id'];
        if (!api_is_allowed_to_edit(null, true) || null === getAttendanceCalendarInCourse($calendarId)) {
            exit;
        }
        $attendance = new Attendance();
        $attendance->updateCalendarBlocked($calendarId);
        echo (int) $attendance->isCalendarBlocked($calendarId);
        break;
    case 'get_attendance_sign':
        $selected = $_REQUEST['selected'];
        if (!empty($selected)) {
            list($prefix, $userId, $attendanceCalendarId) = explode('-', $selected);
            $userId = (int) $userId;
            // Teachers see any signature of their course, other users only their own.
            if ((!api_is_allowed_to_edit(null, true) && $userId !== api_get_user_id())
                || null === getAttendanceCalendarInCourse($attendanceCalendarId)
            ) {
                exit;
            }
            $attendance = new Attendance();
            $signature = $attendance->getSignature($userId, (int) $attendanceCalendarId);
            echo $signature;
        }
        break;
    case 'remove_attendance_sign':
        $selected = $_REQUEST['selected'];
        if (!empty($selected)) {
            list($prefix, $userId, $attendanceCalendarId) = explode('-', $selected);
            $userId = (int) $userId;
            if (!api_is_allowed_to_edit(null, true) && $userId !== api_get_user_id()) {
                exit;
            }
            $calendar = getAttendanceCalendarInCourse($attendanceCalendarId);
            if (null === $calendar) {
                exit;
            }
            $attendance = new Attendance();
            $attendance->deleteSignature($userId, (int) $attendanceCalendarId, (int) $calendar->getAttendanceId());
        }
        break;
    case 'sign_attendance':
        $selected = $_REQUEST['selected'];
        $file = isset($_REQUEST['file']) ? $_REQUEST['file'] : '';
        $file = str_replace(' ', '+', $file);
        if (!empty($selected)) {
            list($prefix, $userId, $attendanceCalendarId, $courseId) = explode('-', $selected);
            $userId = (int) $userId;
            $attendanceCalendarId = (int) $attendanceCalendarId;
            // A teacher signs for any user of the current course.
            $calendar = api_is_allowed_to_edit(null, true) ? getAttendanceCalendarInCourse($attendanceCalendarId) : null;
            if (null !== $calendar) {
                $courseId = api_get_course_int_id();
            } elseif ($userId === api_get_user_id()) {
                // Other users only sign their own sheet, once marked present, while the date is open to signatures.
                $courseId = !empty($courseId) ? (int) $courseId : api_get_course_int_id();
                $calendar = getAttendanceCalendarInCourse($attendanceCalendarId, $courseId);
                /** @var CAttendanceSheet|null $sheet */
                $sheet = Database::getManager()
                    ->getRepository('ChamiloCourseBundle:CAttendanceSheet')
                    ->findOneBy(
                        [
                            'userId' => $userId,
                            'attendanceCalendarId' => $attendanceCalendarId,
                            'cId' => $courseId,
                        ]
                    );
                if (null === $calendar || $calendar->getBlocked() || null === $sheet || 1 !== (int) $sheet->getPresence()) {
                    $calendar = null;
                }
            }
            if (null !== $calendar) {
                $attendance = new Attendance();
                $attendance->saveSignature(
                    $userId,
                    $attendanceCalendarId,
                    $file,
                    (int) $calendar->getAttendanceId(),
                    $courseId
                );
                echo 1;
                exit;
            }
        }
        echo 0;
        break;
    case 'set_expiration_date':
        $status = (int) $_REQUEST['status'];
        $dates = UserManager::getExpirationDateByRole($status);
        echo json_encode($dates);
        break;
    case 'get_user_like':
        if (api_is_platform_admin() || api_is_drh() || api_is_session_admin()) {
            $query = $_REQUEST['q'];
            $conditions = [
                'username' => $query,
                'firstname' => $query,
                'lastname' => $query,
            ];
            $users = UserManager::getUserListLike($conditions, [], false, 'OR');
            $result = [];
            if (!empty($users)) {
                foreach ($users as $user) {
                    $result[] = ['id' => $user['id'], 'text' => $user['complete_name'].' ('.$user['username'].')'];
                }
                $result['items'] = $result;
            }
            echo json_encode($result);
        }
        break;
    case 'get_user_popup':
        if (!$isRequestByAjax) {
            break;
        }

        $courseId = (int) $request->get('course_id');
        $sessionId = (int) $request->get('session_id');
        $hash = (string) $request->get('hash');
        $userId = (int) UserManager::decryptUserHash($hash);

        $user_info = api_get_user_info($userId);

        if (empty($user_info)) {
            break;
        }

        if ($courseId) {
            $courseInfo = api_get_course_info_by_id($courseId);

            if (empty($courseInfo)) {
                break;
            }
        }

        if ($sessionId) {
            $sessionInfo = api_get_session_info($sessionId);

            if (empty($sessionInfo)) {
                break;
            }
        }

        $isAnonymous = api_is_anonymous();

        if ($isAnonymous && empty($courseId)) {
            break;
        }

        if ($isAnonymous && $courseId) {
            if ('false' === api_get_setting('course_catalog_published')) {
                break;
            }

            $coursesNotInCatalog = CoursesAndSessionsCatalog::getCoursesToAvoid();

            if (in_array($courseId, $coursesNotInCatalog)) {
                break;
            }
        }

        echo '<div class="row">';
        echo '<div class="col-sm-5">';
        echo '<div class="thumbnail">';
        echo Display::img($user_info['avatar'], $user_info['complete_name']);
        echo '</div>';
        echo '</div>';

        echo '<div class="col-sm-7">';

        if ($isAnonymous || api_get_setting('show_email_addresses') == 'false') {
            $user_info['mail'] = '';
        }

        $userData = '<h3>'.$user_info['complete_name'].'</h3>'
            .PHP_EOL
            .$user_info['mail']
            .PHP_EOL
            .$user_info['official_code'];

        if ($isAnonymous) {
            // Only allow anonymous users to see user popup if the popup user
            // is a teacher (which might be necessary to illustrate a course)
            if ((int) $user_info['status'] === COURSEMANAGER) {
                echo $userData;
            }
        } else {
            echo Display::url(
                $userData,
                api_get_path(WEB_CODE_PATH).'social/profile.php?u='.$user_info['user_id']
            );
        }
        echo '</div>';
        echo '</div>';

        $url = api_get_path(WEB_AJAX_PATH).'message.ajax.php?'
            .http_build_query(
                [
                    'a' => 'send_message',
                    'user_id' => $user_info['user_id'],
                    'course_id' => $courseId,
                    'session_id' => $sessionId,
                ]
            );

        if ($isAnonymous === false &&
            api_get_setting('allow_message_tool') == 'true'
        ) {
            echo '<script>';
            echo '
                $("#send_message_link").on("click", function() {
                    var url = "'.$url.'";
                    var params = $("#send_message").serialize();
                    $.ajax({
                        type: "POST",
                        url: url,
                        data: params,
                        success:function(data) {
                            $("#subject_id").val("");
                            $("#content_id").val("");
                            $("#send_message").html(data);
                            $("#send_message_link").hide();
                        }
                    });
                });';

            echo '</script>';
            echo MessageManager::generate_message_form();
            echo '
                <div class="row">
                    <div class="col-sm-10 col-sm-offset-2">
                        <a class="btn btn-primary" id="send_message_link">
                            <em class="fa fa-envelope"></em> '.get_lang('Send').'
                        </a>
                    </div>
                </div>
            ';
        }
        break;
    case 'user_id_exists':
        if (api_is_anonymous()) {
            echo '';
        } else {
            if (UserManager::is_user_id_valid($_GET['user_id'])) {
                echo 1;
            } else {
                echo 0;
            }
        }
        break;
    case 'search_tags':
        header('Content-Type: application/json');

        $result = ['items' => []];

        if (api_is_anonymous()) {
            echo json_encode($result);
            break;
        }

        if (!isset($_GET['q'], $_GET['field_id'])) {
            echo json_encode($result);
            break;
        }

        $result['items'] = UserManager::get_tags($_GET['q'], $_GET['field_id'], null, '10');
        echo json_encode($result);
        break;
    case 'generate_api_key':
        if (api_is_anonymous()) {
            echo '';
        } else {
            $array_list_key = [];
            $user_id = api_get_user_id();
            $api_service = 'dokeos';
            $num = UserManager::update_api_key($user_id, $api_service);
            $array_list_key = UserManager::get_api_keys($user_id, $api_service); ?>
            <div class="form-group">
                <label class="col-sm-2 control-label"><?php echo get_lang('MyApiKey'); ?></label>
                <div class="col-sm-8">
                    <input type="text" name="api_key_generate" id="id_api_key_generate" class="form-control" value="<?php echo $array_list_key[$num]; ?>"/>
                </div>
            </div>
            <?php
        }
        break;
    case 'active_user':
        $allow = api_get_configuration_value('allow_disable_user_for_session_admin');
        if ((api_is_platform_admin() && api_global_admin_can_edit_admin($_GET['user_id'])) ||
            (
                $allow &&
                api_is_session_admin() &&
                api_global_admin_can_edit_admin($_GET['user_id'], null, true)
            )
        ) {
            $user_id = intval($_GET['user_id']);
            $status = intval($_GET['status']);

            if (!empty($user_id)) {
                $user_table = Database::get_main_table(TABLE_MAIN_USER);
                $sql = "UPDATE $user_table
                        SET active = '".$status."', confirmation_token = CASE WHEN confirmation_token LIKE 'emailconfirm%' THEN NULL ELSE confirmation_token END
                        WHERE user_id = '".$user_id."'";
                $result = Database::query($sql);

                // Send and email if account is active
                if ($status == 1) {
                    $user_info = api_get_user_info($user_id);
                    $recipientName = api_get_person_name(
                        $user_info['firstname'],
                        $user_info['lastname'],
                        null,
                        PERSON_NAME_EMAIL_ADDRESS
                    );

                    $subject = '['.api_get_setting('siteName').'] '.get_lang('YourReg').' '.api_get_setting('siteName');
                    $emailAdmin = api_get_setting('emailAdministrator');
                    $sender_name = api_get_person_name(
                        api_get_setting('administratorName'),
                        api_get_setting('administratorSurname'),
                        null,
                        PERSON_NAME_EMAIL_ADDRESS
                    );
                    $body = get_lang('Dear')." ".stripslashes($recipientName).",\n\n";
                    $body .= sprintf(
                        get_lang('YourAccountOnXHasJustBeenApprovedByOneOfOurAdministrators'),
                        api_get_setting('siteName')
                    )."\n";
                    $body .= sprintf(
                        get_lang('YouCanNowLoginAtXUsingTheLoginAndThePasswordYouHaveProvided'),
                        api_get_path(WEB_PATH)
                    ).",\n\n";
                    $body .= get_lang('HaveFun')."\n\n";
                    //$body.=get_lang('Problem'). "\n\n". get_lang('SignatureFormula');
                    $body .= api_get_person_name(
                        api_get_setting('administratorName'),
                        api_get_setting('administratorSurname')
                    )."\n".
                    get_lang('Manager')." ".
                    api_get_setting('siteName')."\nT. ".api_get_setting('administratorTelephone')."\n".
                    get_lang('Email')." : ".api_get_setting('emailAdministrator');

                    $additionalParameters = [
                        'smsType' => SmsPlugin::ACCOUNT_APPROVED_CONNECT,
                        'userId' => $user_id,
                    ];

                    MessageManager::send_message_simple(
                        $user_id,
                        $subject,
                        $body,
                        null,
                        false,
                        false,
                        $additionalParameters
                    );
                    Event::addEvent(LOG_USER_ENABLE, LOG_USER_ID, $user_id);
                } else {
                    Event::addEvent(LOG_USER_DISABLE, LOG_USER_ID, $user_id);
                }
                echo $status;
            }
        } else {
            echo '-1';
        }
        break;
    case 'user_by_role':
        if (!api_is_platform_admin()) {
            api_not_allowed(false, null, 403);
        }

        $status = isset($_REQUEST['status']) ? (int) $_REQUEST['status'] : DRH;
        $active = isset($_REQUEST['active']) ? (int) $_REQUEST['active'] : null;

        $criteria = new Criteria();
        $criteria
            ->where(
                Criteria::expr()->orX(
                    Criteria::expr()->contains('username', $_REQUEST['q']),
                    Criteria::expr()->contains('firstname', $_REQUEST['q']),
                    Criteria::expr()->contains('lastname', $_REQUEST['q'])
                )
            )
            ->andWhere(
                Criteria::expr()->eq('status', $status)
            );

        if (null !== $active) {
            $criteria->andWhere(Criteria::expr()->eq('active', $active));
        }
        $users = UserManager::getRepository()->matching($criteria);

        if (!$users->count()) {
            echo json_encode([]);
            break;
        }

        $items = [];

        /** @var User $user */
        foreach ($users as $user) {
            $items[] = [
                'id' => $user->getId(),
                'text' => UserManager::formatUserFullName($user, true),
            ];
        }

        header('Content-Type: application/json');
        echo json_encode(['items' => $items]);
        break;
    case 'teacher_to_basis_course':
        api_block_anonymous_users(false);

        $sortByFirstName = api_sort_by_first_name();
        $urlId = api_get_current_access_url_id();

        $qb = UserManager::getRepository()->createQueryBuilder('u');
        $qb->where(
            $qb->expr()->orX(
                $qb->expr()->like('u.username', ':q'),
                $qb->expr()->like('u.firstname', ':q'),
                $qb->expr()->like('u.lastname', ':q')
            )
        );

        if (api_is_multiple_url_enabled()) {
            $qb
                ->innerJoin('ChamiloCoreBundle:AccessUrlRelUser', 'uru', Join::WITH, 'u.userId = uru.userId')
                ->andWhere('uru.accessUrlId = '.$urlId);
        }

        $qb
            ->andWhere(
                $qb->expr()->in('u.status', UserManager::getAllowedRolesAsTeacher())
            )
            ->orderBy(
                $sortByFirstName
                    ? 'u.firstname, u.lastname'
                    : 'u.lastname, u.firstname'
            )
            ->setParameter('q', '%'.$_REQUEST['q'].'%');

        $users = $qb->getQuery()->getResult();

        if (!$users) {
            echo json_encode([]);
            break;
        }

        $items = [];

        /** @var User $user */
        foreach ($users as $user) {
            $items[] = [
                'id' => $user->getId(),
                'text' => UserManager::formatUserFullName($user, true),
            ];
        }

        header('Content-Type: application/json');
        echo json_encode(['items' => $items]);
        break;
    case 'update_users':
        api_protect_admin_script(true);

        $usersData = json_decode($_POST['users'], true);
        $updatedCount = 0;

        foreach ($usersData as $userData) {
            if (empty($userData['user_id'])) {
                continue;
            }

            $userId = (int) $userData['user_id'];
            $currentUserData = api_get_user_info($userId);

            // Skip accounts the current user is not allowed to edit (e.g. a global admin).
            if (!$currentUserData || !api_global_admin_can_edit_admin($userId, null, true)) {
                continue;
            }

            if (!api_can_manage_credentials($userId)) {
                unset($userData['email'], $userData['status'], $userData['password']);
            }

            $updatedData = [
                'firstname' => attr_on_filter(html_filter($userData['firstname'] ?? $currentUserData['firstname'])),
                'lastname' => attr_on_filter(html_filter($userData['lastname'] ?? $currentUserData['lastname'])),
                'email' => attr_on_filter(html_filter($userData['email'] ?? $currentUserData['email'])),
                'phone' => attr_on_filter(html_filter($userData['phone'] ?? $currentUserData['phone'])),
                'official_code' => attr_on_filter(html_filter($userData['official_code'] ?? $currentUserData['official_code'])),
                'status' => isset($userData['status']) ? (int) $userData['status'] : $currentUserData['status'],
                'active' => isset($userData['active']) ? (int) $userData['active'] : $currentUserData['active'],
            ];

            if (!empty($userData['password'])) {
                $updatedData['password'] = $userData['password'];
            }

            $extraFieldHandler = new ExtraField('user');
            $extraFieldValue = new ExtraFieldValue('user');
            $extraFields = [];
            foreach ($userData as $key => &$value) {
                if (strpos($key, 'extra_') === 0) {
                    $fieldName = str_replace('extra_', '', $key);
                    $fieldInfo = $extraFieldHandler->get_handler_field_info_by_field_variable($fieldName);
                    if ($fieldInfo) {
                        if ($fieldInfo['field_type'] == 10 && is_string($value) && strpos($value, ',') !== false) {
                            $value = explode(',', $value);
                        }
                    }
                }
            }

            UserManager::update_user(
                $userId,
                $updatedData['firstname'],
                $updatedData['lastname'],
                $currentUserData['username'],
                $updatedData['password'] ?? null,
                $currentUserData['auth_source'],
                $updatedData['email'],
                $updatedData['status'],
                $updatedData['official_code'],
                $updatedData['phone'],
                $currentUserData['picture_uri'],
                null,
                $updatedData['active'],
                null,
                null,
                null,
                $currentUserData['language']
            );

            $userData['item_id'] = $userId;
            $extraFieldValue->saveFieldValues(
                $userData,
                false,
                false,
                [],
                [],
                true
            );

            $updatedCount++;
        }

        echo json_encode(['message' => get_lang('Saved').' '.$updatedCount]);
        break;
    default:
        echo '';
}
exit;
