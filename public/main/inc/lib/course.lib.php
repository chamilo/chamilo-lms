<?php

/* For licensing terms, see /license.txt*/

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\ExtraField as EntityExtraField;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ObjectIcon;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\CourseCreatedEvent;
use Chamilo\CoreBundle\Event\CourseDeletedEvent;
use Chamilo\CoreBundle\Event\CourseUserSubscriptionCheckEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilterApplier;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CoreBundle\Helpers\GridFilterApplier;
use Chamilo\CoreBundle\Repository\SequenceResourceRepository;
use Chamilo\CoreBundle\Search\Xapian\XapianIndexService;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CourseBundle\Component\CourseCopy\CourseBuilder;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CGroup;
use ChamiloSession as Session;
use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\QueryBuilder as OrmQueryBuilder;

/**
 * Class CourseManager.
 *
 * This is the course library for Chamilo.
 *
 * All main course functions should be placed here.
 *
 * There are probably some places left with the wrong code.
 */
class CourseManager
{
    public const MAX_COURSE_LENGTH_CODE = 40;
    /** This constant is used to show separate user names in the course
     * list (userportal), footer, etc */
    public const USER_SEPARATOR = ' |';

    /**
     * Creates a course.
     *
     * @param array $params      Columns in the main.course table.
     * @param int   $authorId    Optional.
     * @param int   $accessUrlId Optional.
     *
     * @return Course|null
     */
    public static function create_course($params, $authorId = 0, $accessUrlId = 0)
    {
        // Check portal limits
        $accessUrlId = !empty($accessUrlId) ? (int) $accessUrlId : api_get_current_access_url_id();
        $authorId = empty($authorId) ? api_get_user_id() : (int) $authorId;

        if (empty($params['title'])) {
            return false;
        }

        if (empty($params['wanted_code'])) {
            $params['wanted_code'] = $params['title'];
            // Check whether the requested course code has already been occupied.
            $substring = api_substr($params['title'], 0, self::MAX_COURSE_LENGTH_CODE);
            if (false === $substring || empty($substring)) {
                return false;
            } else {
                $params['wanted_code'] = self::generate_course_code($substring);
            }
        }

        // Create the course keys
        $keys = AddCourse::define_course_keys($params['wanted_code']);
        $params['exemplary_content'] = $params['exemplary_content'] ?? false;

        if (count($keys)) {
            $params['code'] = $keys['currentCourseCode'];
            $params['visual_code'] = $keys['currentCourseId'];
            $params['directory'] = $keys['currentCourseRepository'];
            $courseInfo = api_get_course_info($params['code']);

            if (empty($courseInfo)) {
                $eventDispatcher = Container::getEventDispatcher();

                $eventDispatcher->dispatch(
                    new CourseCreatedEvent([], AbstractEvent::TYPE_PRE),
                    Events::COURSE_CREATED
                );

                $course = AddCourse::register_course($params);

                $eventDispatcher->dispatch(
                    new CourseCreatedEvent(['course' => $course], AbstractEvent::TYPE_POST),
                    Events::COURSE_CREATED
                );

                if (null !== $course) {
                    self::fillCourse($course, $params, $authorId);

                    return $course;
                }
            }
        }

        return null;
    }

    /**
     * Returns a list of courses. Should work with quickform syntax.
     *
     * @param int    $from               Offset (from the 7th = '6'). Optional.
     * @param int    $howmany            Number of results we want. Optional.
     * @param string $orderby            The column we want to order it by. Optional, defaults to first column.
     * @param string $orderdirection     The direction of the order (ASC or DESC). Optional, defaults to ASC.
     * @param int    $visibility         the visibility of the course, or all by default
     * @param string $startwith          If defined, only return results for which the course *title* begins with this
     *                                   string
     * @param string $urlId              The Access URL ID, if using multiple URLs
     * @param bool   $alsoSearchCode     An extension option to indicate that we also want to search for course codes
     *                                   (not *only* titles)
     * @param array  $conditionsLike
     * @param array  $onlyThisCourseList
     *
     * @return array
     */
    public static function get_courses_list(
        $from = 0,
        $howmany = 0,
        $orderby = 'title',
        $orderdirection = 'ASC',
        $visibility = -1,
        $startwith = '',
        $urlId = null,
        $alsoSearchCode = false,
        $conditionsLike = [],
        $onlyThisCourseList = []
    ) {
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $languageTable = Database::get_main_table(TABLE_MAIN_LANGUAGE);
        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('course.*', 'language.isocode AS course_language', 'course.id AS real_id')
            ->from($courseTable, 'course')
            ->innerJoin('course', $languageTable, 'language', 'language.id = course.language_id');

        if (!empty($urlId)) {
            $table = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
            $qb->innerJoin('course', $table, 'url', 'url.c_id = course.id');
        }

        $visibility = (int) $visibility;

        if (!empty($startwith)) {
            $startCondition = 'title LIKE :startwith';
            if ($alsoSearchCode) {
                $startCondition .= ' OR code LIKE :startwith';
            }
            $qb->where('('.$startCondition.')')
                ->setParameter('startwith', $startwith.'%');
        } else {
            $qb->where('1 = 1');
        }
        if (-1 !== $visibility) {
            $qb->andWhere('visibility = :visibility')
                ->setParameter('visibility', $visibility);
        }

        // Deleted courses keep their row (to never reuse their id), but are not listed.
        $qb->andWhere('course.deleted_at IS NULL');

        if (!empty($urlId)) {
            $qb->andWhere('access_url_id = :urlId')
                ->setParameter('urlId', (int) $urlId);
        }

        if (!empty($onlyThisCourseList)) {
            $qb->andWhere('course.id IN (:onlyThisCourseList)')
                ->setParameter('onlyThisCourseList', array_map('intval', $onlyThisCourseList), ArrayParameterType::INTEGER);
        }

        $allowedFields = [
            'title',
            'code',
        ];

        $likeIndex = 0;
        foreach ($conditionsLike as $field => $value) {
            if (!in_array($field, $allowedFields)) {
                continue;
            }
            $qb->andWhere($field.' LIKE :conditionLike'.$likeIndex)
                ->setParameter('conditionLike'.$likeIndex, '%'.$value.'%');
            $likeIndex++;
        }

        // Only "title" is a valid order column, anything else falls back to the title.
        $qb->orderBy('title', 'DESC' === strtoupper($orderdirection) ? 'DESC' : 'ASC');

        $howmany = (int) $howmany;
        $qb->setMaxResults(!empty($howmany) ? $howmany : 1000000); // virtually no limit
        $qb->setFirstResult(!empty($from) ? (int) $from : 0);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Returns the status of a user in a course, which is COURSEMANAGER or STUDENT.
     *
     * @param int $userId
     * @param int $courseId
     *
     * @return int|bool the status of the user in that course (or false if the user is not in that course)
     */
    public static function getUserInCourseStatus($userId, $courseId)
    {
        $courseId = (int) $courseId;
        $userId = (int) $userId;
        if (empty($courseId)) {
            return false;
        }

        $status = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('status')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER))
            ->where('c_id = :courseId')
            ->andWhere('user_id = :userId')
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $userId)
            ->executeQuery()
            ->fetchOne();

        if (empty($status)) {
            return false;
        }

        return $status;
    }

    /**
     * @param int $userId
     * @param int $courseId
     *
     * @return mixed
     */
    public static function getUserCourseInfo($userId, $courseId)
    {
        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('*')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER))
            ->where('c_id = :courseId')
            ->andWhere('user_id = :userId')
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('userId', (int) $userId)
            ->executeQuery();

        return Database::fetch_array($result);
    }

    /**
     * @param int  $userId
     * @param int  $courseId
     * @param bool $isTutor
     *
     * @return bool
     */
    public static function updateUserCourseTutor($userId, $courseId, $isTutor)
    {
        $affected = Database::getManager()->getConnection()->createQueryBuilder()
            ->update(Database::get_main_table(TABLE_MAIN_COURSE_USER))
            ->set('is_tutor', ':isTutor')
            ->where('user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->setParameter('isTutor', (int) $isTutor)
            ->setParameter('userId', (int) $userId)
            ->setParameter('courseId', (int) $courseId)
            ->executeStatement();

        return $affected > 0;
    }

    /**
     * @param int $userId
     * @param int $courseId
     *
     * @return mixed
     */
    public static function get_tutor_in_course_status($userId, $courseId)
    {
        $result = Database::fetch_array(
            Database::getManager()->getConnection()->createQueryBuilder()
                ->select('is_tutor')
                ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER))
                ->where('c_id = :courseId')
                ->andWhere('user_id = :userId')
                ->setParameter('courseId', (int) $courseId)
                ->setParameter('userId', (int) $userId)
                ->executeQuery()
        );

        return $result['is_tutor'];
    }

    /**
     * Unsubscribe one or more users from a course.
     *
     * @param   mixed   user_id or an array with user ids
     * @param   string  course code
     * @param   int     session id
     *
     * @return bool
     *
     * @assert ('', '') === false
     */
    public static function unsubscribe_user($user_id, $course_code, $session_id = 0)
    {
        if (empty($user_id)) {
            return false;
        }
        if (!is_array($user_id)) {
            $user_id = [$user_id];
        }

        if (0 == count($user_id)) {
            return false;
        }

        if (!empty($session_id)) {
            $session_id = (int) $session_id;
        } else {
            $session_id = api_get_session_id();
        }

        if (empty($course_code)) {
            return false;
        }

        $userList = [];
        // Cleaning the $user_id variable
        if (is_array($user_id)) {
            $new_user_id_list = [];
            foreach ($user_id as $my_user_id) {
                $new_user_id_list[] = (int) $my_user_id;
            }
            $new_user_id_list = array_filter($new_user_id_list);
            $userList = $new_user_id_list;
            $user_ids = implode(',', $new_user_id_list);
        } else {
            $user_ids = (int) $user_id;
            $userList[] = $user_id;
        }

        $course_info = api_get_course_info($course_code);
        $course_id = $course_info['real_id'];

        $unsubscribeConnection = Database::getManager()->getConnection();
        $deleteUsersOfCourse = static function (string $table) use ($unsubscribeConnection, $course_id, $userList): void {
            $unsubscribeConnection->createQueryBuilder()
                ->delete($table)
                ->where('c_id = :courseId')
                ->andWhere('user_id IN (:userIds)')
                ->setParameter('courseId', (int) $course_id)
                ->setParameter('userIds', $userList, ArrayParameterType::INTEGER)
                ->executeStatement();
        };

        // Unsubscribe user from all groups in the course.
        $deleteUsersOfCourse(Database::get_course_table(TABLE_GROUP_USER));
        $deleteUsersOfCourse(Database::get_course_table(TABLE_GROUP_TUTOR));

        // Erase user student publications (works) in the course - by André Boivin
        // @todo this should be handled by doctrine.
        /*if (!empty($userList)) {
            foreach ($userList as $userId) {
                // Getting all work from user
                $workList = getWorkPerUser($userId);
                if (!empty($workList)) {
                    foreach ($workList as $work) {
                        $work = $work['work'];
                        // Getting user results
                        if (!empty($work->user_results)) {
                            foreach ($work->user_results as $workSent) {
                                deleteWorkItem($workSent['id'], $course_info);
                            }
                        }
                    }
                }
            }
        }*/

        // Unsubscribe user from all blogs in the course.

        // Deleting users in forum_notification and mailqueue course tables
        $deleteUsersOfCourse(Database::get_course_table(TABLE_FORUM_NOTIFICATION));
        $deleteUsersOfCourse(Database::get_course_table(TABLE_FORUM_MAIL_QUEUE));

        // Unsubscribe user from the course.
        if (!empty($session_id)) {
            foreach ($userList as $uid) {
                SessionManager::unSubscribeUserFromCourseSession($uid, $course_id, $session_id);

                // check if a user is register in the session with other course
                $registeredInSession = $unsubscribeConnection->createQueryBuilder()
                    ->select('user_id')
                    ->from(Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER))
                    ->where('session_id = :sessionId')
                    ->andWhere('user_id = :userId')
                    ->setParameter('sessionId', $session_id)
                    ->setParameter('userId', (int) $uid)
                    ->executeQuery()
                    ->fetchAssociative();

                if (false === $registeredInSession) {
                    SessionManager::unsubscribe_user_from_session($session_id, $uid);
                }
            }

            $user_id = api_get_user_id();
            Event::addEvent(
                LOG_UNSUBSCRIBE_USER_FROM_COURSE,
                LOG_COURSE_CODE,
                $course_code,
                api_get_utc_datetime(),
                $user_id,
                $course_id,
                $session_id
            );
        } else {
            $unsubscribeConnection->createQueryBuilder()
                ->delete(Database::get_main_table(TABLE_MAIN_COURSE_USER))
                ->where('user_id IN (:userIds)')
                ->andWhere('relation_type <> :rrhh')
                ->andWhere('c_id = :courseId')
                ->setParameter('userIds', $userList, ArrayParameterType::INTEGER)
                ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
                ->setParameter('courseId', (int) $course_id)
                ->executeStatement();

            // add event to system log
            $user_id = api_get_user_id();

            Event::addEvent(
                LOG_UNSUBSCRIBE_USER_FROM_COURSE,
                LOG_COURSE_CODE,
                $course_code,
                api_get_utc_datetime(),
                $user_id,
                $course_id
            );

            foreach ($userList as $userId) {
                $userInfo = api_get_user_info($userId);
                Event::addEvent(
                    LOG_UNSUBSCRIBE_USER_FROM_COURSE,
                    LOG_USER_OBJECT,
                    $userInfo,
                    api_get_utc_datetime(),
                    $user_id,
                    $course_id
                );
            }
        }
        if ('true' === api_get_setting('catalog.course_subscription_in_user_s_session')) {
            // Also unlink the course from the users' currently accessible sessions
            /** @var Course $course */
            $course = Container::getCourseRepository()->findOneBy([
                'code' => $course_code,
            ]);
            if (is_null($course)) {
                return false;
            }
            /** @var Chamilo\CoreBundle\Entity\User $user */
            foreach (Container::getUserRepository()->matching(
                Criteria::create()->where(Criteria::expr()->in('id', $userList))
            ) as $user) {
                foreach ($user->getCurrentlyAccessibleSessions() as $session) {
                    $session->removeCourse($course);
                    // unsubscribe user from course within this session
                    SessionManager::unSubscribeUserFromCourseSession($user->getId(), $course->getId(), $session->getId());
                }
            }
            try {
                Database::getManager()->flush();
            } catch (\Doctrine\ORM\OptimisticLockException $exception) {
                Display::addFlash(
                    Display::return_message(
                        sprintf(get_lang('Internal database error: %s'), $exception->getMessage()),
                        'warning'
                    )
                );

                return false;
            }
        }

        return true;
    }

    /**
     * @param int $courseId
     * @param int $status
     *
     * @return bool
     */
    public static function autoSubscribeToCourse(int $courseId, int $status = STUDENT): bool
    {
        if (api_is_anonymous()) {
            return false;
        }

        $course = Container::getCourseRepository()->findOneBy(['id' => $courseId]);

        if (null === $course) {
            return false;
        }

        $visibility = (int) $course->getVisibility();

        if (in_array($visibility, [
                Course::CLOSED,
                //Course::REGISTERED,
                Course::HIDDEN,
        ])) {
            Display::addFlash(
                Display::return_message(
                    get_lang('Subscribing not allowed'),
                    'warning'
        )
            );

            return false;
        }

        // Private course can allow auto subscription
        if (Course::REGISTERED === $visibility && false === $course->getSubscribe()) {
            Display::addFlash(
                Display::return_message(
                    get_lang('Subscribing not allowed'),
                    'warning'
                )
            );

            return false;
        }

        $userId = api_get_user_id();

        if ('true' === api_get_setting('catalog.course_subscription_in_user_s_session')) {
            $user = api_get_user_entity($userId);
            $sessions = $user->getCurrentlyAccessibleSessions();
            if (empty($sessions)) {
                // user has no accessible session
                if ($user->getSessionsAsStudent()) {
                    // user has ancient or future student session(s) but not available now
                    Display::addFlash(
                        Display::return_message(
                            get_lang('You cannot subscribe to the course any more because your session has expired.'),
                            'warning'
                        )
                    );

                    return false;
                }
                // user has no session at all, create one starting now
                $numberOfDays = (int) api_get_setting('session.user_s_session_duration');
                try {
                    $duration = new DateInterval(sprintf('P%dD', $numberOfDays));
                } catch (Exception $exception) {
                    Display::addFlash(
                        Display::return_message(
                            sprintf(get_lang('Wrong number of days: %s: %s'), $numberOfDays, $exception->getMessage()),
                            'warning'
                        )
                    );

                    return false;
                }
                $endDate = new DateTime();
                $endDate->add($duration);
                $session = new SessionEntity();
                $session->setTitle(
                    sprintf(get_lang('Courses of %s %s'), $user->getFirstname(), $user->getLastname())
                );
                $session->setAccessEndDate($endDate);
                $session->setCoachAccessEndDate($endDate);
                $session->setDisplayEndDate($endDate);
                $session->setSendSubscriptionNotification(false);
                $adminId = (int) api_get_setting('session.session_automatic_creation_user_id');
                $session->addSessionAdmin(api_get_user_entity($adminId));
                $session->addUserInSession(0, $user);
                Database::getManager()->persist($session);
                try {
                    Database::getManager()->flush();
                } catch (\Doctrine\ORM\OptimisticLockException $exception) {
                    Display::addFlash(
                        Display::return_message(
                            sprintf(get_lang('Internal database error: %s'), $exception->getMessage()),
                            'warning'
                        )
                    );

                    return false;
                }
                $accessUrlRelSession = new AccessUrlRelSession();
                $accessUrlRelSession->setUrl(api_get_url_entity());
                $accessUrlRelSession->setSession($session);
                Database::getManager()->persist($accessUrlRelSession);
                try {
                    Database::getManager()->flush();
                } catch (\Doctrine\ORM\OptimisticLockException $exception) {
                    Display::addFlash(
                        Display::return_message(
                            sprintf(get_lang('Internal database error: %s'), $exception->getMessage()),
                            'warning'
                        )
                    );

                    return false;
                }
            } else {
                // user has at least one accessible session, let's use it
                $session = $sessions[0];
            }
            // add chosen course to the user session
            $session->addCourse($course);
            Database::getManager()->persist($session);
            try {
                Database::getManager()->flush();
            } catch (\Doctrine\ORM\OptimisticLockException $exception) {
                Display::addFlash(
                    Display::return_message(
                        sprintf(get_lang('Internal database error: %s'), $exception->getMessage()),
                        'warning'
                    )
                );

                return false;
            }
            // subscribe user to course within this session
            SessionManager::subscribe_users_to_session_course([$userId], $session->getId(), $course->getCode());

            return true;
        }

        return self::subscribeUser($userId, $course->getId(), $status, 0);
    }

    /**
     * Checks if the current user can subscribe to a given course.
     */
    public static function canUserSubscribeToCourse(string $courseCode): bool
    {
        if (api_is_anonymous()) {
            return false;
        }

        $course = Container::getCourseRepository()->findOneBy(['code' => $courseCode]);

        if (null === $course) {
            return false;
        }

        $visibility = (int) $course->getVisibility();

        if (in_array($visibility, [
            Course::CLOSED,
            Course::HIDDEN,
        ])) {
            return false;
        }

        if (Course::REGISTERED === $visibility && false === $course->getSubscribe()) {
            return false;
        }

        $userId = api_get_user_id();

        $alreadySubscribed = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('1')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER))
            ->where('user_id = :userId')
            ->andWhere('relation_type <> :relationType')
            ->andWhere('c_id = :courseId')
            ->setParameter('userId', (int) $userId)
            ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH)
            ->setParameter('courseId', (int) $course->getId())
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if (false !== $alreadySubscribed) {
            return false;
        }

        if (SUBSCRIBE_NOT_ALLOWED === (int) $course->getSubscribe()) {
            return false;
        }

        $extraFieldValue = new ExtraFieldValue('course');
        $value = $extraFieldValue->get_values_by_handler_and_field_variable(
            $course->getId(),
            'max_subscribed_students'
        );
        if (!empty($value) && isset($value['value']) && '' !== $value['value']) {
            $maxStudents = (int) $value['value'];
            $count = CourseManager::get_user_list_from_course_code(
                $courseCode,
                0,
                null,
                null,
                STUDENT,
                true,
                false
            );

            if ($count >= $maxStudents) {
                return false;
            }
        }

        if ('true' === api_get_setting('catalog.course_subscription_in_user_s_session')) {
            $user = api_get_user_entity($userId);
            $sessions = $user->getCurrentlyAccessibleSessions();
            if (empty($sessions) && $user->getSessionsAsStudent()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Subscribe a user to a course. No checks are performed here to see if
     * course subscription is allowed.
     *
     * @param int  $userId
     * @param int  $courseId
     * @param int  $status                 (STUDENT, COURSEMANAGER, COURSE_ADMIN, NORMAL_COURSE_MEMBER)
     * @param int  $sessionId
     * @param int  $userCourseCategoryId
     * @param bool $checkTeacherPermission
     * @param array $options
     *
     * @return bool|array True on success, false on failure, or a structured result array
     */
    public static function subscribeUser(
        $userId,
        $courseId,
        $status = STUDENT,
        $sessionId = 0,
        $userCourseCategoryId = 0,
        $checkTeacherPermission = true,
        array $options = []
    ) {
        $userId = (int) $userId;
        $courseId = (int) $courseId;
        $status = (int) $status;

        $returnStructured = !empty($options['result']);
        $showFlash = !array_key_exists('flash', $options) || (bool) $options['flash'];
        $sendEmails = !array_key_exists('emails', $options) || (bool) $options['emails'];

        $finish = static function (bool $ok, string $message = '') use ($returnStructured, $showFlash) {
            if ($showFlash && '' !== $message) {
                Display::addFlash(
                    Display::return_message(
                        $message,
                        $ok ? 'normal' : 'warning'
                    )
                );
            }

            if ($returnStructured) {
                return [
                    'ok' => $ok,
                    'message' => $message,
                ];
            }

            return $ok;
        };

        if (empty($userId) || empty($courseId)) {
            return $finish(
                false,
                get_lang('Unexpected error while subscribing the user')
            );
        }

        $course = api_get_course_entity($courseId);

        if (null === $course) {
            return $finish(
                false,
                get_lang('This course doesn\'t exist')
            );
        }

        $user = api_get_user_entity($userId);

        if (null === $user) {
            return $finish(
                false,
                get_lang('This user doesn\'t exist')
            );
        }

        $courseCode = $course->getCode();
        $userCourseCategoryId = (int) $userCourseCategoryId;
        $sessionId = empty($sessionId) ? api_get_session_id() : (int) $sessionId;
        $status = STUDENT === $status || COURSEMANAGER === $status ? $status : STUDENT;

        if (STUDENT === $status) {
            $subscriptionCheckEvent = new CourseUserSubscriptionCheckEvent(
                [
                    'course_id' => $courseId,
                    'user_ids' => [$userId],
                    'status' => $status,
                    'session_id' => $sessionId,
                ],
                AbstractEvent::TYPE_PRE
            );

            Container::getEventDispatcher()->dispatch(
                $subscriptionCheckEvent,
                Events::COURSE_USER_SUBSCRIPTION_CHECK
            );

            if (!$subscriptionCheckEvent->isAllowed()) {
                return $finish(
                    false,
                    $subscriptionCheckEvent->getMessage() ?: get_lang('Subscription not allowed')
                );
            }
        }

        if (!empty($sessionId)) {
            SessionManager::subscribe_users_to_session_course(
                [$userId],
                $sessionId,
                $courseCode
            );

            return $finish(
                true,
                sprintf(
                    get_lang('User %s has been registered to course %s'),
                    UserManager::formatUserFullName($user, true),
                    $course->getTitle()
                )
            );
        }

        $alreadySubscribed = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('*')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER))
            ->where('user_id = :userId')
            ->andWhere('relation_type <> :rrhh')
            ->andWhere('c_id = :courseId')
            ->setParameter('userId', $userId)
            ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
            ->setParameter('courseId', $courseId)
            ->executeQuery()
            ->fetchAssociative();
        if (false !== $alreadySubscribed) {
            return $finish(
                false,
                get_lang('Already registered in course')
            );
        }

        if ($checkTeacherPermission && !api_is_course_admin()) {
            if (SUBSCRIBE_NOT_ALLOWED === (int) $course->getSubscribe()) {
                return $finish(
                    false,
                    get_lang('Subscription not allowed')
                );
            }
        }

        if (STUDENT === $status) {
            if (!api_is_platform_admin() && self::wouldOperationExceedUsersPerCourseLimit($courseId, [$userId])) {
                return $finish(
                    false,
                    self::getUsersPerCourseLimitCancelMessage($courseId)
                );
            }

            $extraFieldValue = new ExtraFieldValue('course');
            $value = $extraFieldValue->get_values_by_handler_and_field_variable(
                $courseId,
                'max_subscribed_students'
            );

            if (!empty($value) && isset($value['value']) && '' !== $value['value']) {
                $maxStudents = (int) $value['value'];
                $count = self::get_user_list_from_course_code(
                    $courseCode,
                    0,
                    null,
                    null,
                    STUDENT,
                    true,
                    false
                );

                if ($count >= $maxStudents) {
                    return $finish(
                        false,
                        get_lang(
                            'The maximum number of student has already been reached, it is not possible to subscribe more student.'
                        )
                    );
                }
            }
        }

        $maxSort = api_max_sort_value(0, $userId) + 1;

        $insertId = self::insertUserInCourse(
            $user,
            $course,
            [
                'status' => $status,
                'sort' => $maxSort,
                'user_course_cat' => $userCourseCategoryId,
            ]
        );

        if (!$insertId) {
            return $finish(
                false,
                get_lang('Unexpected error while subscribing the user')
            );
        }

        $message = sprintf(
            get_lang('User %s has been registered to course %s'),
            UserManager::formatUserFullName($user, true),
            $course->getTitle()
        );

        if ($sendEmails) {
            $sendToStudent = (int) api_get_course_setting('email_alert_student_on_manual_subscription', $course);
            if (1 === $sendToStudent) {
                $subject = get_lang('You have been enrolled in the course').' '.$course->getTitle();
                $mailMessage = sprintf(
                    get_lang('Hello %s, you have been enrolled in the course %s.'),
                    UserManager::formatUserFullName($user, true),
                    $course->getTitle()
                );

                MessageManager::send_message_simple(
                    $userId,
                    $subject,
                    $mailMessage,
                    api_get_user_id(),
                    false,
                    true
                );
            }

            $send = (int) api_get_course_setting('email_alert_to_teacher_on_new_user_in_course', $course);

            if (1 === $send) {
                self::email_to_tutor(
                    $userId,
                    $courseId,
                    false
                );
            } elseif (2 === $send) {
                self::email_to_tutor(
                    $userId,
                    $courseId,
                    true
                );
            }

            $subscribe = (int) api_get_course_setting('subscribe_users_to_forum_notifications', $course);
            if (1 === $subscribe) {
                // Keep current behavior unchanged.
            }
        }

        return $finish(true, $message);
    }

    /**
     * Get the course id based on the original id and field name in the
     * extra fields. Returns 0 if course was not found.
     *
     * @param string $original_course_id_value
     * @param string $original_course_id_name
     *
     * @return int Course id
     *
     * @assert ('', '') === false
     */
    public static function get_course_code_from_original_id(
        $original_course_id_value,
        $original_course_id_name
    ) {
        $t_cfv = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $table_field = Database::get_main_table(TABLE_EXTRA_FIELD);
        $extraFieldType = EntityExtraField::COURSE_FIELD_TYPE;

        $itemId = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('cfv.item_id')
            ->from($table_field, 'cf')
            ->innerJoin('cf', $t_cfv, 'cfv', 'cfv.field_id = cf.id')
            ->where('cf.variable = :variable')
            ->andWhere('cfv.field_value = :value')
            ->andWhere('cf.item_type = :itemType')
            ->setParameter('variable', (string) $original_course_id_name)
            ->setParameter('value', (string) $original_course_id_value)
            ->setParameter('itemType', (int) $extraFieldType)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if (false !== $itemId) {
            return $itemId;
        }

        return 0;
    }

    /**
     * URL of the Vue Users tool of a course (or of one of its sub-pages: 'subscribe', 'classes', 'groups', ...).
     * Falls back to the course home when the course has no resource node.
     *
     * @param array<string, int|string> $extraQuery
     */
    public static function getCourseUsersUrl(int $courseId, int $sessionId = 0, string $subPage = '', array $extraQuery = []): string
    {
        $query = ['cid' => $courseId];
        if ($sessionId > 0) {
            $query['sid'] = $sessionId;
        }
        $query = http_build_query($query + $extraQuery);

        $course = Container::getEntityManager()->getRepository(Course::class)->find($courseId);
        if ($course instanceof Course && $course->hasResourceNode()) {
            return api_get_path(WEB_PATH).'resources/course-users/'.$course->getResourceNode()->getId().'/'.$subPage.'?'.$query;
        }

        return api_get_path(WEB_PATH).'course/'.$courseId.'/home?'.$query;
    }

    /**
     * Gets the course code from the course id. Returns null if course id was not found.
     *
     * @param int $id Course id
     *
     * @return string Course code
     * @assert ('') === false
     */
    public static function get_course_code_from_course_id($id)
    {
        $code = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('code')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE))
            ->where('id = :id')
            ->setParameter('id', (int) $id)
            ->executeQuery()
            ->fetchOne();

        // fetchOne() gives false when there is no row (a NULL code also reads as "not found", as before)
        if (false !== $code && null !== $code) {
            return $code;
        }

        return null;
    }

    /**
     * Add the user $userId visibility to the course $courseCode in the catalogue.
     *
     * @author David Nos (https://github.com/dnos)
     *
     * @param int    $userId     the id of the user
     * @param string $courseCode the course code
     * @param int    $visible    (optional) The course visibility in the catalogue to the user (1=visible, 0=invisible)
     *
     * @return bool true if added successfully, false otherwise
     */
    public static function addUserVisibilityToCourseInCatalogue(
        $userId,
        $courseCode,
        $visible = 1
    ) {
        $debug = false;
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $courseUserTable = Database::get_main_table(TABLE_MAIN_COURSE_CATALOGUE_USER);
        $visible = (int) $visible;
        if (empty($userId) || empty($courseCode) || ($userId != strval(intval($userId)))) {
            return false;
        }

        $courseCode = Database::escape_string($courseCode);
        $courseInfo = api_get_course_info($courseCode);
        $courseId = $courseInfo['real_id'];

        $connection = Database::getManager()->getConnection();

        // Check in advance whether the user has already been registered on the platform.
        $userExists = $connection->createQueryBuilder()
            ->select('status')
            ->from($userTable)
            ->where('id = :userId')
            ->setParameter('userId', (int) $userId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if (false === $userExists) {
            return false; // The user has not been registered to the platform.
        }

        // Check whether the user has already been registered to the course visibility in the catalogue.
        $alreadyVisible = $connection->createQueryBuilder()
            ->select('1')
            ->from($courseUserTable)
            ->where('user_id = :userId')
            ->andWhere('visible = :visible')
            ->andWhere('c_id = :courseId')
            ->setParameter('userId', (int) $userId)
            ->setParameter('visible', $visible)
            ->setParameter('courseId', (int) $courseId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if (false !== $alreadyVisible) {
            return true; // The visibility of the user to the course in the catalogue does already exist.
        }

        // Register the user visibility to course in catalogue.
        $params = [
            'user_id' => $userId,
            'c_id' => $courseId,
            'visible' => $visible,
        ];

        // Database::insert() returns the new id: honour the documented bool contract.
        return false !== Database::insert($courseUserTable, $params);
    }

    /**
     * Remove the user $userId visibility to the course $courseCode in the catalogue.
     *
     * @author David Nos (https://github.com/dnos)
     *
     * @param int    $userId     the id of the user
     * @param string $courseCode the course code
     * @param int    $visible    (optional) The course visibility in the catalogue to the user (1=visible, 0=invisible)
     *
     * @return bool true if removed successfully or register not found, false otherwise
     */
    public static function removeUserVisibilityToCourseInCatalogue(
        $userId,
        $courseCode,
        $visible = 1
    ) {
        $courseUserTable = Database::get_main_table(TABLE_MAIN_COURSE_CATALOGUE_USER);

        if (empty($userId) || empty($courseCode) || ($userId != strval(intval($userId)))) {
            return false;
        }

        $courseCode = Database::escape_string($courseCode);
        $courseInfo = api_get_course_info($courseCode);
        $courseId = $courseInfo['real_id'];

        // Check whether the user has already been registered to the course visibility in the catalogue.
        $registered = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('1')
            ->from($courseUserTable)
            ->where('user_id = :userId')
            ->andWhere('visible = :visible')
            ->andWhere('c_id = :courseId')
            ->setParameter('userId', (int) $userId)
            ->setParameter('visible', (int) $visible)
            ->setParameter('courseId', (int) $courseId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if (false !== $registered) {
            $cond = [
                'user_id = ? AND c_id = ? AND visible = ? ' => [
                    $userId,
                    $courseId,
                    $visible,
                ],
            ];

            Database::delete($courseUserTable, $cond);

            return true;
        } else {
            return true; // Register does not exist
        }
    }

    /**
     * @param string $code
     *
     * @return bool if there already are one or more courses
     *              with the same code OR visual_code (visualcode), false otherwise
     */
    public static function course_code_exists($code)
    {
        $qb = Database::getManager()->getConnection()->createQueryBuilder();
        $result = Database::fetch_array(
            $qb->select('COUNT(*) AS number')
                ->from(Database::get_main_table(TABLE_MAIN_COURSE))
                ->where($qb->expr()->or('code = :code', 'visual_code = :code'))
                ->setParameter('code', (string) $code)
                ->executeQuery()
        );

        return $result['number'] > 0;
    }

    /**
     * The users subscribed to a course, human resources managers left out (admin course information page), by id.
     *
     * @param int|null $accessUrlId null: no access URL restriction
     *
     * @return array<int, array{officialCode: string|null, firstname: string, lastname: string, email: string, course_status: int, user_id: int}>
     */
    public static function getUsersForCourseInformation(int $courseId, ?int $accessUrlId = null): array
    {
        $qb = Database::getManager()->createQueryBuilder()
            ->select('u.officialCode', 'u.firstname', 'u.lastname', 'u.email', 'cu.status AS course_status', 'u.id AS user_id')
            ->from(CourseRelUser::class, 'cu')
            ->innerJoin('cu.user', 'u')
            ->where('IDENTITY(cu.course) = :courseId')
            ->andWhere('cu.relationType <> :rrhh')
            ->orderBy('u.id')
            ->setParameter('courseId', $courseId)
            ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH);
        if (null !== $accessUrlId) {
            $qb->andWhere(
                'EXISTS (SELECT 1 FROM '.AccessUrlRelUser::class.' rel WHERE rel.user = u AND IDENTITY(rel.url) = :urlId)'
            )->setParameter('urlId', $accessUrlId);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * The courses offered by the admin "add users to courses" picker: the ones whose visual code starts with the
     * letter (an empty letter lists everybody) that are not deleted, optionally limited to the current access
     * URL, with the already selected ones (by code) first.
     *
     * @param string[] $selectedCodes listed first, in the base order
     * @param int      $accessUrlId   -1 for no access URL scope
     *
     * @return array<int, array{code: string, visual_code: string|null, title: string|null}>
     */
    public static function getSubscribePickerCourses(string $firstLetter, array $selectedCodes, int $accessUrlId = -1): array
    {
        $qb = Database::getManager()->createQueryBuilder()
            ->select('c.code', 'c.visualCode AS visual_code', 'c.title')
            ->from(Course::class, 'c')
            ->where('c.deletedAt IS NULL')
            ->andWhere('c.visualCode LIKE :letter')
            ->setParameter('letter', addcslashes($firstLetter, '%_\\').'%')
            ->orderBy('c.visualCode')
            ->addOrderBy('c.id');

        if (-1 !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelCourse::class, 'rel', 'WITH', 'rel.course = c')
                ->andWhere('IDENTITY(rel.url) = :urlId')
                ->setParameter('urlId', $accessUrlId);
        }

        $rows = $qb->getQuery()->getArrayResult();
        if ([] === $selectedCodes) {
            return $rows;
        }
        $selected = array_flip(array_map('strval', $selectedCodes));
        $first = [];
        $others = [];
        foreach ($rows as $row) {
            if (isset($selected[$row['code']])) {
                $first[] = $row;
            } else {
                $others[] = $row;
            }
        }

        return array_merge($first, $others);
    }

    /**
     * @param int    $userId
     * @param string $keyword
     *
     * @return array an array with the course info of all the courses (real and virtual)
     *               of which the current user is course admin
     */
    public static function get_course_list_of_user_as_course_admin($userId, $keyword = ''): array
    {
        $user = api_get_user_entity($userId);

        if (null === $user) {
            return [];
        }

        $url = api_get_url_entity();
        $repo = Container::getCourseRepository();

        return $repo->getCoursesInfoByUser($user, $url, COURSEMANAGER, $keyword);
    }

    /**
     * @param int   $userId
     * @param array $courseInfo
     *
     * @return bool|null
     */
    public static function isUserSubscribedInCourseAsHrm($userId, $courseInfo)
    {
        $userId = intval($userId);

        if (!api_is_drh()) {
            return false;
        }

        if (empty($courseInfo) || empty($userId)) {
            return false;
        }

        $courseId = intval($courseInfo['real_id']);
        $table = Database::get_main_table(TABLE_MAIN_COURSE_USER);

        $result = Database::fetch_array(
            Database::getManager()->getConnection()->createQueryBuilder()
                ->select('*')
                ->from($table)
                ->where('user_id = :userId')
                ->andWhere('relation_type = :relationType')
                ->andWhere('c_id = :courseId')
                ->setParameter('userId', $userId)
                ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH)
                ->setParameter('courseId', $courseId)
                ->executeQuery()
        );

        if (!empty($result)) {
            // The user has been registered in this course.
            return true;
        }
    }

    /**
     * Ids of the courses a user is subscribed to, any relation but HRM (my_space/myStudents.php).
     *
     * @return int[]
     */
    public static function getCourseIdsOfUserExceptHrm(int $userId): array
    {
        $rows = Database::getManager()->createQueryBuilder()
            ->select('IDENTITY(cru.course) AS courseId')
            ->from(CourseRelUser::class, 'cru')
            ->where('cru.relationType <> :hrm')
            ->andWhere('IDENTITY(cru.user) = :userId')
            ->orderBy('cru.id', 'ASC')
            ->setParameter('hrm', COURSE_RELATION_TYPE_RRHH)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['courseId'], $rows);
    }

    /**
     * @deprecated Use isUserSubscribedInCourseAsHrm().
     */
    public static function isUserSubscribedInCourseAsDrh($userId, $courseInfo)
    {
        return self::isUserSubscribedInCourseAsHrm($userId, $courseInfo);
    }

    /**
     * Check if user is subscribed inside a course.
     *
     * @param int    $userId
     * @param string $course_code  , if this parameter is null, it'll check for all courses
     * @param bool   $in_a_session True for checking inside sessions too, by default is not checked
     * @param int    $session_id
     *
     * @return bool $session_id true if the user is registered in the course, false otherwise
     */
    public static function is_user_subscribed_in_course(
        $userId,
        $course_code = null,
        $in_a_session = false,
        $session_id = 0
    ) {
        $userId = (int) $userId;
        $session_id = (int) $session_id;

        if ('true' === api_get_setting('catalog.course_subscription_in_user_s_session')) {
            // with this option activated, only check whether the course is in one of the users' sessions
            $course = Container::getCourseRepository()->findOneBy([
                'code' => $course_code,
            ]);
            if (is_null($course)) {
                return false;
            }

            $user = api_get_user_entity($userId);
            if (is_null($user)) {
                return false;
            }
            foreach ($user->getSessionsAsStudent() as $session) {
                if ($session->hasCourse($course)) {
                    return true;
                }
            }

            return false;
        }

        if (empty($session_id)) {
            $session_id = api_get_session_id();
        }

        $courseId = null;
        if (isset($course_code)) {
            $courseInfo = api_get_course_info($course_code);
            if (empty($courseInfo)) {
                return false;
            }
            $courseId = (int) $courseInfo['real_id'];
        }

        $connection = Database::getManager()->getConnection();
        $qb = $connection->createQueryBuilder()
            ->select('*')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER))
            ->where('user_id = :userId')
            ->andWhere('relation_type <> :relationType')
            ->setParameter('userId', $userId)
            ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH);
        if (null !== $courseId) {
            $qb->andWhere('c_id = :courseId')->setParameter('courseId', $courseId);
        }

        $result = Database::fetch_array($qb->executeQuery());

        if (!empty($result)) {
            // The user has been registered in this course.
            return true;
        }

        if (!$in_a_session) {
            // The user has not been registered in this course.
            return false;
        }

        $tableSessionCourseUser = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $sessionCourseUserQb = static function () use ($connection, $tableSessionCourseUser, $userId, $session_id, $courseId) {
            $qb = $connection->createQueryBuilder()
                ->select('1')
                ->from($tableSessionCourseUser)
                ->where('user_id = :userId')
                ->andWhere('session_id = :sessionId')
                ->setParameter('userId', $userId)
                ->setParameter('sessionId', $session_id)
                ->setMaxResults(1);
            if (null !== $courseId) {
                $qb->andWhere('c_id = :courseId')->setParameter('courseId', $courseId);
            }

            return $qb;
        };

        if (false !== $sessionCourseUserQb()->executeQuery()->fetchOne()) {
            return true;
        }

        $coachQb = $sessionCourseUserQb()
            ->andWhere('status = :courseCoach')
            ->setParameter('courseCoach', SessionEntity::COURSE_COACH);
        if (false !== $coachQb->executeQuery()->fetchOne()) {
            return true;
        }

        $generalCoach = $connection->createQueryBuilder()
            ->select('s.id')
            ->from(Database::get_main_table(TABLE_MAIN_SESSION), 's')
            ->innerJoin(
                's',
                Database::get_main_table(TABLE_MAIN_SESSION_USER),
                'sru',
                'sru.session_id = s.id AND sru.relation_type = :generalCoach'
            )
            ->where('sru.user_id = :userId')
            ->andWhere('s.id = :sessionId')
            ->setParameter('generalCoach', SessionEntity::GENERAL_COACH)
            ->setParameter('userId', $userId)
            ->setParameter('sessionId', $session_id)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();

        return false !== $generalCoach;
    }

    /**
     * Is the user a teacher in the given course?
     *
     * @param int $userId
     * @param int $courseId
     *
     * @return bool if the user is a teacher in the course, false otherwise
     */
    public static function isCourseTeacher($userId, $courseId)
    {
        $userId = (int) $userId;
        $courseId = (int) $courseId;

        if (empty($courseId) || empty($userId)) {
            return false;
        }

        $status = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('status')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER))
            ->where('c_id = :courseId')
            ->andWhere('user_id = :userId')
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $userId)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();

        return false !== $status && 1 == $status;
    }

    /**
     * Get user info array of all users registered in a course, by course code.
     * Wrapper: This method calls getUserListFromCourseId() in the background.
     * @param string|null $courseCode Cours code is allowed to be null if we want all users
     * @param int         $sessionId
     * @param array|null  $limit [offset, number of rows] of the page (see getUserListFromCourseId())
     * @param string|array|null $order_by the field to order the users by.
     *                                    Valid values are 'lastname', 'firstname', 'username', 'email',
     *                                    'official_code', 'title' OR an array of column => ASC|DESC
     * @param int|null    $filter_by_status if using the session_id: 0 or 2 (student, coach),
     *                                    if using session_id = 0 STUDENT or COURSEMANAGER
     * @param bool|null   $return_count
     * @param bool        $add_reports
     * @param bool        $resumed_report
     * @param array       $extra_field
     * @param array       $courseCodeList
     * @param array       $userIdList
     * @param bool        $filterByActive
     * @param array       $sessionIdList
     * @param string      $searchByKeyword
     * @param array       $options the rules of the reports grid, see getUserListFromCourseId()
     *
     * @return array|int
     * @throws Exception
     */
    public static function get_user_list_from_course_code(
        $courseCode,
        $sessionId = 0,
        $limit = null,
        $order_by = null,
        $filter_by_status = null,
        $return_count = null,
        $add_reports = false,
        $resumed_report = false,
        $extra_field = [],
        $courseCodeList = [],
        $userIdList = [],
        $filterByActive = null,
        $sessionIdList = [],
        $searchByKeyword = '',
        $options = []
    )
    {
        $courseId = api_get_course_int_id($courseCode);
        return self::getUserListFromCourseId(
            $courseId,
            $sessionId,
            $limit,
            $order_by,
            $filter_by_status,
            $return_count,
            $add_reports,
            $resumed_report,
            $extra_field,
            $courseCodeList,
            $userIdList,
            $filterByActive,
            $sessionIdList,
            $searchByKeyword,
            $options
        );
    }

    /**
     * Allowlist of the sort columns of getUserListFromCourseId(): logical name => SQL column.
     */
    private const USER_LIST_ORDER_COLUMNS = [
        'lastname' => 'user.lastname',
        'firstname' => 'user.firstname',
        'username' => 'user.username',
        'email' => 'user.email',
        'official_code' => 'user.official_code',
        'title' => 'course.title',
    ];

    /**
     * Allowlist of the columns a grid rule of getUserListFromCourseId() may filter on: logical name => SQL column.
     */
    private const USER_LIST_FILTER_COLUMNS = [
        'lastname' => 'user.lastname',
        'firstname' => 'user.firstname',
        'username' => 'user.username',
        'email' => 'user.email',
        'official_code' => 'user.official_code',
    ];

    /**
     * Return user info array of all users registered in a course (by course ID and session ID).
     * This only returns the users that are registered in this actual course, not linked courses.
     *
     * @param ?int    $courseCode Course ID is allowed to be null if we want all users
     * @param ?int    $sessionId
     * @param array|string|null $limit [offset, number of rows] of the page (no SQL: a string other than '' throws an InvalidArgumentException)
     * @param string|array|null $order_by the sort: a column name of lastname, firstname, username, email,
     *                                    official_code, title, or an array of column => ASC|DESC (no SQL: any
     *                                    other column throws an InvalidArgumentException)
     * @param ?int    $filter_by_status if using the session_id: 0 or 2 (student, coach),
     *                                    if using session_id = 0 STUDENT or COURSEMANAGER
     * @param ?bool   $return_count
     * @param ?bool   $add_reports
     * @param ?bool   $resumed_report
     * @param ?array  $extra_field
     * @param ?array  $courseCodeList
     * @param ?array  $userIdList
     * @param ?bool   $filterByActive
     * @param ?array  $sessionIdList
     * @param ?string $searchByKeyword
     * @param ?array  $options the rules of the reports grid, no SQL: extra_filters (ExtraFieldFilter[] on the
     *                         user extra fields), filters (GridFilter[] on lastname, firstname, username, email or
     *                         official_code), group_operator (AND|OR, between the filters and the extra filters) and
     *                         search_filter (GridFilter, AND-ed). A non-empty where, extra, order or limit throws an
     *                         InvalidArgumentException.
     *
     * @return array|int
     *
     * @throws Exception
     */
    public static function getUserListFromCourseId(
        ?int $courseId = null,
        ?int $sessionId = 0,
        array|string|null $limit = null,
        array|string|null $order_by = null,
        ?int $filter_by_status = null,
        ?bool $return_count = null,
        ?bool $add_reports = false,
        ?bool $resumed_report = false,
        ?array $extra_field = [],
        ?array $courseIdsList = [],
        ?array $userIdList = [],
        ?bool $filterByActive = null,
        ?array $sessionIdList = [],
        ?string $searchByKeyword = '',
        ?array $options = []
    ) {
        $sessionId = (int) $sessionId;
        $session = null;
        if (!empty($sessionId)) {
            $session = api_get_session_entity($sessionId);
        }

        if (is_string($limit) && '' !== trim($limit)) {
            throw new InvalidArgumentException('The limit is [offset, rows], not an SQL string.');
        }
        $sortColumns = [];
        if (is_string($order_by) && '' !== trim($order_by)) {
            $column = 0 === strpos($order_by, 'user.') ? substr($order_by, 5) : $order_by;
            if (!isset(self::USER_LIST_ORDER_COLUMNS[$column])) {
                throw new InvalidArgumentException('The order is a column name or an array of column => direction, not SQL.');
            }
            $sortColumns[$column] = 'ASC';
        } elseif (is_array($order_by)) {
            foreach ($order_by as $column => $direction) {
                if (!is_string($column) || !isset(self::USER_LIST_ORDER_COLUMNS[$column])) {
                    throw new InvalidArgumentException('The column "'.$column.'" can not be sorted on.');
                }
                $sortColumns[$column] = 'DESC' === strtoupper((string) $direction) ? 'DESC' : 'ASC';
            }
        }
        if ([] === $sortColumns) {
            $sortColumns = api_is_western_name_order()
                ? ['firstname' => 'ASC', 'lastname' => 'ASC']
                : ['lastname' => 'ASC', 'firstname' => 'ASC'];
        }

        $options = (array) $options;
        foreach (['where', 'extra', 'order', 'limit'] as $key) {
            if (!empty($options[$key])) {
                throw new InvalidArgumentException('The option "'.$key.'" is not supported: use extra_filters, filters, group_operator and search_filter.');
            }
        }
        $extraFilters = array_values((array) ($options['extra_filters'] ?? []));
        foreach ($extraFilters as $filter) {
            if (!$filter instanceof ExtraFieldFilter) {
                throw new InvalidArgumentException('extra_filters must be a list of ExtraFieldFilter.');
            }
        }
        $gridFilters = array_values((array) ($options['filters'] ?? []));
        foreach ($gridFilters as $filter) {
            if (!$filter instanceof GridFilter) {
                throw new InvalidArgumentException('filters must be a list of GridFilter.');
            }
        }
        $searchFilter = $options['search_filter'] ?? null;
        if (null !== $searchFilter && !$searchFilter instanceof GridFilter) {
            throw new InvalidArgumentException('search_filter must be a GridFilter.');
        }
        $groupOperator = 'OR' === strtoupper((string) ($options['group_operator'] ?? 'AND')) ? 'OR' : 'AND';

        $inSessions = !empty($sessionId) || !empty($sessionIdList);
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $qb = Database::getManager()->getConnection()->createQueryBuilder();
        $qb->from(Database::get_main_table(TABLE_MAIN_USER), 'user');

        if ($inSessions) {
            // The users of the courses of the sessions, as a student or a coach of the session
            $qb->innerJoin(
                'user',
                Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER),
                'session_course_user',
                'user.id = session_course_user.user_id'
            )
                ->innerJoin('session_course_user', $courseTable, 'course', 'session_course_user.c_id = course.id')
                ->innerJoin('course', Database::get_main_table(TABLE_MAIN_LANGUAGE), 'course_language', 'course_language.id = course.language_id')
                ->innerJoin('session_course_user', Database::get_main_table(TABLE_MAIN_SESSION), 'session', 'session_course_user.session_id = session.id');
            if (!empty($sessionIdList)) {
                $qb->andWhere('session_course_user.session_id IN (:sessionIds)')
                    ->setParameter('sessionIds', array_map('intval', $sessionIdList), ArrayParameterType::INTEGER);
            } else {
                $qb->andWhere('session_course_user.session_id = :sessionId')->setParameter('sessionId', $sessionId);
            }
            if (!empty($courseId)) {
                $qb->andWhere('course.id = :courseId')->setParameter('courseId', (int) $courseId);
            }
            if (isset($filter_by_status)) {
                // 2 = coach, 0 = student
                $qb->andWhere('session_course_user.status = :status')->setParameter('status', (int) $filter_by_status);
            }
        } else {
            $qb->innerJoin(
                'user',
                Database::get_main_table(TABLE_MAIN_COURSE_USER),
                'course_rel_user',
                'user.id = course_rel_user.user_id AND course_rel_user.relation_type <> :relationType'
            )
                ->innerJoin('course_rel_user', $courseTable, 'course', 'course_rel_user.c_id = course.id')
                ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH);
            if (!empty($courseId)) {
                $qb->andWhere('course_rel_user.c_id = :courseId')->setParameter('courseId', (int) $courseId);
            }
            if (isset($filter_by_status)) {
                $qb->andWhere('course_rel_user.status = :status')->setParameter('status', (int) $filter_by_status);
            }
        }

        $qb->andWhere('user.active <> :softDeleted')->setParameter('softDeleted', USER_SOFT_DELETED);

        if (api_get_multiple_access_url()) {
            $qb->innerJoin(
                'user',
                Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_USER),
                'au',
                'au.user_id = user.id AND au.access_url_id = :accessUrlId'
            )->setParameter('accessUrlId', (int) api_get_current_access_url_id());
        }

        // The extra field of a resumed report count: one group per value (as many groups as companies)
        $groupColumns = [];
        if ($return_count && $resumed_report) {
            foreach ((array) $extra_field as $index => $extraField) {
                $extraFieldInfo = UserManager::get_extra_field_information_by_name($extraField);
                if (!empty($extraFieldInfo)) {
                    $alias = 'ufv'.$index;
                    $qb->innerJoin(
                        'user',
                        Database::get_main_table(TABLE_EXTRA_FIELD_VALUES),
                        $alias,
                        $alias.'.item_id = user.id AND '.$alias.'.field_id = :resumedField'.$index
                    )->setParameter('resumedField'.$index, (int) $extraFieldInfo['id']);
                    $groupColumns[] = $alias.'.field_value';
                }
            }
        }

        if (!empty($courseIdsList) && empty($sessionIdList)) {
            $qb->andWhere('course.id IN (:courseIds)')
                ->setParameter('courseIds', array_map('intval', $courseIdsList), ArrayParameterType::INTEGER);
        }

        if (!empty($userIdList)) {
            $qb->andWhere('user.id IN (:userIds)')
                ->setParameter('userIds', array_map('intval', $userIdList), ArrayParameterType::INTEGER);
        }

        if (isset($filterByActive)) {
            $qb->andWhere('user.active = :active')->setParameter('active', (int) $filterByActive);
        }

        if (!empty($searchByKeyword)) {
            $qb->andWhere('(user.firstname LIKE :keyword OR user.username LIKE :keyword OR user.lastname LIKE :keyword)')
                ->setParameter('keyword', $searchByKeyword);
        }

        // The rules of the grid: the columns and the extra fields of the users are one group (AND or OR) and the
        // single search of the grid is AND-ed. The extra fields are INNER JOINs on the values, so a user is repeated
        // once per value row: the rows are DISTINCT.
        if ($searchFilter instanceof GridFilter) {
            GridFilterApplier::apply($qb, $searchFilter, self::USER_LIST_FILTER_COLUMNS, 'gridSearch');
        }
        $conditions = [];
        foreach ($gridFilters as $index => $filter) {
            $predicate = GridFilterApplier::predicate($qb, $filter, self::USER_LIST_FILTER_COLUMNS, 'gridRule'.$index);
            if (null !== $predicate) {
                $conditions[] = '('.$predicate.')';
            }
        }
        foreach ($extraFilters as $index => $filter) {
            $conditions[] = '('.ExtraFieldFilterApplier::join($qb, 'user', $filter, 'cux'.$index).')';
        }
        if ([] !== $conditions) {
            $qb->andWhere('('.implode(' '.$groupOperator.' ', $conditions).')');
        }

        if ($return_count) {
            if ($resumed_report) {
                if ([] === $groupColumns) {
                    // PINNED: without a company field the count query is one aggregate row, so the count is 1
                    return 1;
                }
                $qb->select('COUNT(*) AS count');
                foreach ($groupColumns as $groupColumn) {
                    $qb->addGroupBy($groupColumn);
                }

                return count($qb->executeQuery()->fetchAllAssociative());
            }

            // One per user and course (and session): the joined value rows do not count
            $qb->select('DISTINCT user.id AS user_id', 'course.id AS c_id');
            if ($inSessions) {
                $qb->addSelect('session_course_user.session_id AS session_id');
            }
            $connection = Database::getManager()->getConnection();

            return (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM ('.$qb->getSQL().') counted_rows',
                $qb->getParameters(),
                $qb->getParameterTypes()
            );
        }

        // The columns are the ones of the legacy query ("user.*" then "course.*": a column of the course with the
        // name of one of the user wins). Without a session the course columns are title, code and the id of the course.
        if ($inSessions) {
            $qb->select(
                'DISTINCT user.id AS user_id',
                'user.email',
                'session_course_user.status AS status_session',
                'session_course_user.session_id',
                'user.*',
                'course.*',
                'course_language.isocode AS course_language',
                'course.id AS c_id',
                'session.title AS session_name'
            );
        } else {
            $qb->select(
                'DISTINCT course.title',
                'course.code',
                'course.id AS c_id',
                'course_rel_user.status AS status_rel',
                'user.id AS user_id',
                'user.email',
                'course_rel_user.is_tutor',
                'user.*'
            );
        }
        foreach ($sortColumns as $column => $direction) {
            $qb->addOrderBy(self::USER_LIST_ORDER_COLUMNS[$column], $direction);
        }
        $qb->addOrderBy('user.id', 'ASC')->addOrderBy('course.id', 'ASC');
        if ($inSessions) {
            $qb->addOrderBy('session_course_user.session_id', 'ASC');
        }
        if (is_array($limit)) {
            $qb->setFirstResult(max(0, (int) ($limit[0] ?? 0)))->setMaxResults(max(0, (int) ($limit[1] ?? 0)));
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();

        $users = [];

        $extra_fields = [];
        if ($add_reports) {
            $extra_fields = UserManager::get_extra_fields(
                0,
                100,
                null,
                'ASC',
                true,
                true
            );
        }

        $counter = 1;
        $table_user_field_value = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        $tableExtraField = Database::get_main_table(TABLE_EXTRA_FIELD);
        if ($rows) {
            foreach ($rows as $user) {

                $report_info = [];
                $user_info = $user;
                $user_info['status'] = $user['status'];
                if (isset($user['is_tutor'])) {
                    $user_info['is_tutor'] = $user['is_tutor'];
                }
                if (!empty($sessionId)) {
                    $user_info['status_session'] = $user['status_session'];
                }

                $sessionId = $user['session_id'] ?? 0;
                $sessionName = isset($user['session_name']) ? ' ('.$user['session_name'].') ' : '';

                if ($add_reports) {
                    if ($resumed_report) {
                        $extra = [];
                        if (!empty($extra_fields)) {
                            foreach ($extra_fields as $extra) {
                                if (in_array($extra['1'], $extra_field)) {
                                    $user_data = UserManager::get_extra_user_data_by_field(
                                        $user['user_id'],
                                        $extra['1']
                                    );
                                    break;
                                }
                            }
                        }

                        $row_key = '-1';
                        $name = '-';
                        if (!empty($extra)) {
                            if (!empty($user_data[$extra['1']])) {
                                $row_key = $user_data[$extra['1']];
                                $name = $user_data[$extra['1']];
                                $users[$row_key]['extra_'.$extra['1']] = $name;
                            }
                        }

                        if (empty($users[$row_key])) {
                            $users[$row_key] = [];
                        }

                        if (!array_key_exists('training_hours', $users[$row_key])) {
                            $users[$row_key]['training_hours'] = 0;
                        }

                        $users[$row_key]['training_hours'] += Tracking::get_time_spent_on_the_course(
                            $user['user_id'],
                            $user['c_id'],
                            $sessionId
                        );

                        if (!array_key_exists('count_users', $users[$row_key])) {
                            $users[$row_key]['count_users'] = 0;
                        }

                        $users[$row_key]['count_users'] += $counter;

                        $registered_users_with_extra_field = self::getCountRegisteredUsersWithCourseExtraField(
                            $name,
                            $tableExtraField,
                            $table_user_field_value
                        );

                        $users[$row_key]['count_users_registered'] = $registered_users_with_extra_field;
                        $users[$row_key]['average_hours_per_user'] = $users[$row_key]['training_hours'] / $users[$row_key]['count_users'];

                        $category = Category::load(
                            null,
                            null,
                            $user['c_id'],
                            null,
                            null,
                            $sessionId
                        );

                        if (!isset($users[$row_key]['count_certificates'])) {
                            $users[$row_key]['count_certificates'] = 0;
                        }

                        if (isset($category[0]) && $category[0]->is_certificate_available($user['user_id'])) {
                            $users[$row_key]['count_certificates']++;
                        }

                        foreach ($extra_fields as $extra) {
                            if ('ruc' === $extra['1']) {
                                continue;
                            }

                            if (!isset($users[$row_key][$extra['1']])) {
                                $user_data = UserManager::get_extra_user_data_by_field($user['user_id'], $extra['1']);
                                if (!empty($user_data[$extra['1']])) {
                                    $users[$row_key][$extra['1']] = $user_data[$extra['1']];
                                }
                            }
                        }
                    } else {
                        $report_info['course'] = $user['title'].$sessionName;
                        $report_info['user'] = api_get_person_name($user['firstname'], $user['lastname']);
                        $report_info['email'] = $user['email'];
                        $report_info['time'] = api_time_to_hms(
                            Tracking::get_time_spent_on_the_course(
                                $user['user_id'],
                                $user['c_id'],
                                $sessionId
                            )
                        );

                        $category = Category:: load(
                            null,
                            null,
                            $user['c_id'],
                            null,
                            null,
                            $sessionId
                        );

                        $report_info['certificate'] = Display::label(get_lang('No'));
                        if (isset($category[0]) && $category[0]->is_certificate_available($user['user_id'])) {
                            $report_info['certificate'] = Display::label(get_lang('Yes'), 'success');
                        }
                        $course = api_get_course_entity($user['c_id']);
                        $progress = (int) Tracking::get_avg_student_progress(
                            $user['user_id'],
                            $course,
                            [],
                            $session
                        );

                        $report_info['progress_100'] = 100 == $progress ? Display::label(get_lang('Yes'), 'success') : Display::label(get_lang('No'));
                        $report_info['progress'] = $progress."%";
                        foreach ($extra_fields as $extra) {
                            $user_data = UserManager::get_extra_user_data_by_field($user['user_id'], $extra['1']);
                            $report_info[$extra['1']] = $user_data[$extra['1']];
                        }
                        $report_info['user_id'] = $user['user_id'];
                        $users[] = $report_info;
                    }
                } else {
                    $users[$user['user_id']] = $user_info;
                }
            }
        }

        return $users;
    }

    /**
     * @param bool  $resumed_report
     * @param array $extra_field
     * @param array $courseCodeList
     * @param array $userIdList
     * @param array $sessionIdList
     * @param array $options the rules of the reports grid, see getUserListFromCourseId()
     *
     * @return array|int
     */
    public static function get_count_user_list_from_course_code(
        $resumed_report = false,
        $extra_field = [],
        $courseCodeList = [],
        $userIdList = [],
        $sessionIdList = [],
        $options = []
    ) {
        return self::get_user_list_from_course_code(
            null,
            0,
            null,
            null,
            null,
            true,
            false,
            $resumed_report,
            $extra_field,
            $courseCodeList,
            $userIdList,
            null,
            $sessionIdList,
            null,
            $options
        );
    }

    /**
     * Gets subscribed users in a course or in a course/session.
     *
     * @param string $course_code
     * @param int    $session_id
     * @param int    $status     Optional. Only count users with this status (course_rel_user or session relation)
     *
     * @return int
     */
    public static function get_users_count_in_course(
        $course_code,
        $session_id = 0,
        $status = null
    ) {
        // variable initialisation
        $session_id = (int) $session_id;
        $course_code = Database::escape_string($course_code);
        $tblUser = Database::get_main_table(TABLE_MAIN_USER);
        $tblSessionCourseUser = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $tblCourseUser = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $tblUrlUser = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_USER);

        $courseInfo = api_get_course_info($course_code);
        $courseId = $courseInfo['real_id'];

        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('DISTINCT count(user.id) as count')
            ->from($tblUser, 'user');
        $where = '';
        $statusCondition = '';
        if (!empty($session_id)) {
            $qb->leftJoin(
                'user',
                $tblSessionCourseUser,
                'session_course_user',
                'user.id = session_course_user.user_id'
                    .' AND session_course_user.c_id = :courseId'
                    .' AND session_course_user.session_id = :sessionId'
            )
                ->setParameter('courseId', (int) $courseId)
                ->setParameter('sessionId', $session_id);

            $where = 'session_course_user.c_id IS NOT NULL';
            if (null !== $status) {
                $statusCondition = 'session_course_user.status = :status';
            }
        } else {
            $qb->leftJoin(
                'user',
                $tblCourseUser,
                'course_rel_user',
                'user.id = course_rel_user.user_id'
                    .' AND course_rel_user.relation_type <> :relationType'
                    .' AND course_rel_user.c_id = :courseId'
            )
                ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH)
                ->setParameter('courseId', (int) $courseId);
            $where = 'course_rel_user.c_id IS NOT NULL';
            if (null !== $status) {
                $statusCondition = 'course_rel_user.status = :status';
            }
        }
        if (null !== $status) {
            $qb->setParameter('status', (int) $status);
        }

        $multiple_access_url = api_get_multiple_access_url();
        if ($multiple_access_url) {
            $qb->leftJoin('user', $tblUrlUser, 'au', 'au.user_id = user.id');
        }

        $qb->where('user.active <> :softDeleted')
            ->andWhere($where)
            ->setParameter('softDeleted', USER_SOFT_DELETED);
        if ('' !== $statusCondition) {
            $qb->andWhere($statusCondition);
        }

        if ($multiple_access_url) {
            $qb->andWhere('access_url_id = :accessUrlId')
                ->setParameter('accessUrlId', (int) api_get_current_access_url_id());
        }
        $rs = $qb->executeQuery();
        $count = 0;
        if (Database::num_rows($rs)) {
            $user = Database::fetch_array($rs);
            $count = $user['count'];
        }

        return $count;
    }

    /**
     * Get a list of coaches of a course and a session.
     *
     * @param string $course_code
     * @param int    $session_id
     * @param bool   $addGeneralCoach
     *
     * @return array List of users
     */
    public static function get_coach_list_from_course_code(
        $course_code,
        $session_id,
        $addGeneralCoach = true
    ) {
        if (empty($course_code) || empty($session_id)) {
            return [];
        }

        $course_code = Database::escape_string($course_code);
        $courseInfo = api_get_course_info($course_code);
        $courseId = $courseInfo['real_id'];
        $session_id = (int) $session_id;
        $users = [];

        // We get the coach for the given course in a given session.
        $rs = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('user_id')
            ->from(Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER))
            ->where('session_id = :sessionId')
            ->andWhere('c_id = :courseId')
            ->andWhere('status = :status')
            ->setParameter('sessionId', $session_id)
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('status', SessionEntity::COURSE_COACH)
            ->executeQuery();
        while ($user = Database::fetch_array($rs)) {
            $userInfo = api_get_user_info($user['user_id']);
            if ($userInfo) {
                $users[$user['user_id']] = $userInfo;
            }
        }

        if ($addGeneralCoach) {
            $generalCoachesId = SessionManager::getGeneralCoachesIdForSession($session_id);

            foreach ($generalCoachesId as $session_id_coach) {
                $userInfo = api_get_user_info($session_id_coach);
                if ($userInfo) {
                    $users[$session_id_coach] = $userInfo;
                }
            }
        }

        return $users;
    }

    /**
     *  Return user info array of all users registered in a course
     *  This only returns the users that are registered in this actual course, not linked courses.
     *
     * @param string $course_code
     * @param bool   $with_session
     * @param int    $sessionId
     * @param string $date_from
     * @param string $date_to
     * @param bool   $includeInvitedUsers Whether include the invited users
     * @param int    $groupId
     * @param bool   $getCount
     * @param int    $start
     * @param int    $limit
     *
     * @return array with user id
     */
    public static function get_student_list_from_course_code(
        $course_code,
        $with_session = false,
        $sessionId = 0,
        $date_from = null,
        $date_to = null,
        $includeInvitedUsers = true,
        $groupId = 0,
        $getCount = false,
        $start = 0,
        $limit = 0
    ) {
        $userTable = Database::get_main_table(TABLE_MAIN_USER);
        $sessionId = (int) $sessionId;
        $courseInfo = api_get_course_info($course_code);
        if (empty($courseInfo)) {
            return [];
        }
        $courseId = $courseInfo['real_id'];
        $students = [];

        $applyLimit = false;
        if (isset($start) && isset($limit) && !empty($limit)) {
            $start = (int) $start;
            $limit = (int) $limit;
            $applyLimit = true;
        }

        $select = '*';
        if ($getCount) {
            $select = 'count(u.id) as count';
        }

        if (empty($sessionId)) {
            if (empty($groupId)) {
                // students directly subscribed to the course
                $qb = Database::getManager()->getConnection()->createQueryBuilder()
                    ->select($select)
                    ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER), 'cu')
                    ->innerJoin('cu', $userTable, 'u', 'cu.user_id = u.id')
                    ->where('u.active <> :softDeleted')
                    ->andWhere('c_id = :courseId')
                    ->andWhere('cu.status = :status')
                    ->setParameter('softDeleted', USER_SOFT_DELETED)
                    ->setParameter('courseId', (int) $courseId)
                    ->setParameter('status', STUDENT);

                if (!$includeInvitedUsers) {
                    $qb->andWhere('u.status != :invitee')
                        ->setParameter('invitee', INVITEE);
                }
                if ($applyLimit) {
                    $qb->setFirstResult($start)->setMaxResults($limit);
                }
                $rs = $qb->executeQuery();

                if ($getCount) {
                    $row = Database::fetch_array($rs);

                    return (int) $row['count'];
                }

                while ($student = Database::fetch_array($rs)) {
                    $students[$student['user_id']] = $student;
                }
            } else {
                $students = GroupManager::get_users(
                    $groupId,
                    false,
                    $start,
                    $limit,
                    $getCount,
                    $courseInfo['real_id']
                );
                $students = array_flip($students);
            }
        }

        // students subscribed to the course through a session
        if ($with_session) {
            $qb = Database::getManager()->getConnection()->createQueryBuilder()
                ->select($select)
                ->from(Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER), 'scu');
            if (!empty($date_from) && !empty($date_to)) {
                // Session creation date
                $qb->innerJoin('scu', Database::get_main_table(TABLE_MAIN_SESSION), 's', '1 = 1');
            }
            $qb->innerJoin('scu', $userTable, 'u', 'scu.user_id = u.id')
                ->where('u.active <> :softDeleted')
                ->andWhere('scu.c_id = :courseId')
                ->andWhere('scu.status = :status')
                ->setParameter('softDeleted', USER_SOFT_DELETED)
                ->setParameter('courseId', (int) $courseId)
                ->setParameter('status', SessionEntity::STUDENT);

            if (!empty($date_from) && !empty($date_to)) {
                $qb->andWhere('s.access_start_date >= :dateFrom')
                    ->andWhere('s.access_end_date <= :dateTo')
                    ->setParameter('dateFrom', $date_from)
                    ->setParameter('dateTo', $date_to);
            }

            if (0 != $sessionId) {
                $qb->andWhere('scu.session_id = :sessionId')
                    ->setParameter('sessionId', $sessionId);
            }

            if (!$includeInvitedUsers) {
                $qb->andWhere('u.status != :invitee')
                    ->setParameter('invitee', INVITEE);
            }
            if ($applyLimit) {
                $qb->setFirstResult($start)->setMaxResults($limit);
            }

            $rs = $qb->executeQuery();

            if ($getCount) {
                $row = Database::fetch_array($rs);

                return (int) $row['count'];
            }

            while ($student = Database::fetch_array($rs)) {
                $students[$student['user_id']] = $student;
            }
        }

        return $students;
    }

    /**
     * Return user info array of all teacher-users registered in a course
     * This only returns the users that are registered in this actual course, not linked courses.
     *
     * @param string $course_code
     *
     * @return array with user id
     */
    public static function get_teacher_list_from_course_code($course_code)
    {
        $courseInfo = api_get_course_info($course_code);
        $courseId = $courseInfo['real_id'];
        if (empty($courseId)) {
            return false;
        }

        $rs = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('DISTINCT u.id as user_id', 'u.lastname', 'u.firstname', 'u.email', 'u.username', 'u.status')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER), 'cu')
            ->innerJoin('cu', Database::get_main_table(TABLE_MAIN_USER), 'u', 'cu.user_id = u.id')
            ->where('cu.c_id = :courseId')
            ->andWhere('cu.status = 1')
            ->setParameter('courseId', (int) $courseId)
            ->executeQuery();
        $teachers = [];
        while ($teacher = Database::fetch_array($rs)) {
            $teachers[$teacher['user_id']] = $teacher;
        }

        return $teachers;
    }

    /**
     * Return user info array of all teacher-users registered in a course
     * This only returns the users that are registered in this actual course, not linked courses.
     *
     * @param int  $courseId
     * @param bool $loadAvatars
     *
     * @return array with user id
     */
    public static function getTeachersFromCourse($courseId, $loadAvatars = true)
    {
        $courseId = (int) $courseId;

        if (empty($courseId)) {
            return false;
        }

        $rs = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('DISTINCT u.id as user_id', 'u.lastname', 'u.firstname', 'u.email', 'u.username', 'u.status')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER), 'cu')
            ->innerJoin('cu', Database::get_main_table(TABLE_MAIN_USER), 'u', 'cu.user_id = u.id')
            ->where('cu.c_id = :courseId')
            ->andWhere('cu.status = 1')
            ->setParameter('courseId', (int) $courseId)
            ->executeQuery();
        $listTeachers = [];
        $teachers = [];
        $url = api_get_path(WEB_AJAX_PATH).'user_manager.ajax.php?a=get_user_popup&course_id='.$courseId;
        while ($teacher = Database::fetch_array($rs)) {
            $teachers['id'] = $teacher['user_id'];
            $teachers['lastname'] = $teacher['lastname'];
            $teachers['firstname'] = $teacher['firstname'];
            $teachers['email'] = $teacher['email'];
            $teachers['username'] = $teacher['username'];
            $teachers['status'] = $teacher['status'];
            $teachers['fullname'] = api_get_person_name($teacher['firstname'], $teacher['lastname']);
            $teachers['avatar'] = '';
            /*if ($loadAvatars) {
                $userPicture = UserManager::getUserPicture($teacher['user_id'], USER_IMAGE_SIZE_SMALL);
                $teachers['avatar'] = $userPicture;
            }*/
            $teachers['url'] = $url.'&user_id='.$teacher['user_id'];
            $listTeachers[] = $teachers;
        }

        return $listTeachers;
    }

    /**
     * Returns a string list of teachers assigned to the given course.
     *
     * @param string $course_code
     * @param string $separator           between teachers names
     * @param bool   $add_link_to_profile Whether to add a link to the teacher's profile
     * @param bool   $orderList
     *
     * @return string List of teachers teaching the course
     */
    public static function getTeacherListFromCourseCodeToString(
        $course_code,
        $separator = self::USER_SEPARATOR,
        $add_link_to_profile = false,
        $orderList = false
    ) {
        $teacher_list = self::get_teacher_list_from_course_code($course_code);
        $html = '';
        $list = [];
        if (!empty($teacher_list)) {
            foreach ($teacher_list as $teacher) {
                $teacher_name = api_get_person_name(
                    $teacher['firstname'],
                    $teacher['lastname']
                );
                if ($add_link_to_profile) {
                    $url = api_get_path(WEB_AJAX_PATH).'user_manager.ajax.php?a=get_user_popup&user_id='.$teacher['user_id'];
                    $teacher_name = Display::url(
                        $teacher_name,
                        $url,
                        [
                            'class' => 'ajax',
                            'data-title' => $teacher_name,
                        ]
                    );
                }
                $list[] = $teacher_name;
            }

            if (!empty($list)) {
                if (true === $orderList) {
                    $html .= '<ul class="user-teacher">';
                    foreach ($list as $teacher) {
                        $html .= '<li>';
                        $html .= Display::getMdiIcon(ObjectIcon::TEACHER, 'ch-tool-icon', null, ICON_SIZE_TINY);
                        $html .= ' '.$teacher;
                        $html .= '</li>';
                    }
                    $html .= '</ul>';
                } else {
                    $html .= array_to_string($list, $separator);
                }
            }
        }

        return $html;
    }

    /**
     * This function returns information about coachs from a course in session.
     *
     * @param int $session_id
     * @param int $courseId
     *
     * @return array containing user_id, lastname, firstname, username
     */
    public static function get_coachs_from_course($session_id = 0, $courseId = 0)
    {
        if (!empty($session_id)) {
            $session_id = intval($session_id);
        } else {
            $session_id = api_get_session_id();
        }

        if (!empty($courseId)) {
            $courseId = intval($courseId);
        } else {
            $courseId = api_get_course_int_id();
        }

        $tbl_user = Database::get_main_table(TABLE_MAIN_USER);
        $tbl_session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);

        $rs = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('DISTINCT u.id as user_id', 'u.lastname', 'u.firstname', 'u.username')
            ->from($tbl_user, 'u')
            ->innerJoin('u', $tbl_session_course_user, 'scu', 'u.id = scu.user_id')
            ->where('scu.session_id = :sessionId')
            ->andWhere('scu.c_id = :courseId')
            ->andWhere('scu.status = :status')
            ->setParameter('sessionId', (int) $session_id)
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('status', SessionEntity::COURSE_COACH)
            ->executeQuery();

        $coaches = [];
        if (Database::num_rows($rs) > 0) {
            while ($row = Database::fetch_array($rs)) {
                $completeName = api_get_person_name($row['firstname'], $row['lastname']);
                $coaches[] = $row + ['full_name' => $completeName];
            }
        }

        return $coaches;
    }

    /**
     * @param int    $session_id
     * @param int    $courseId
     * @param string $separator
     * @param bool   $add_link_to_profile
     * @param bool   $orderList
     *
     * @return string
     */
    public static function get_coachs_from_course_to_string(
        $session_id = 0,
        $courseId = 0,
        $separator = self::USER_SEPARATOR,
        $add_link_to_profile = false,
        $orderList = false
    ) {
        $coachList = self::get_coachs_from_course($session_id, $courseId);
        $course_coachs = [];
        if (!empty($coachList)) {
            foreach ($coachList as $coach_course) {
                $coach_name = $coach_course['full_name'];
                if ($add_link_to_profile) {
                    $url = api_get_path(WEB_AJAX_PATH).'user_manager.ajax.php?a=get_user_popup&user_id='.$coach_course['user_id'].'&course_id='.$courseId.'&session_id='.$session_id;
                    $coach_name = Display::url(
                        $coach_name,
                        $url,
                        [
                            'class' => 'ajax',
                            'data-title' => $coach_name,
                        ]
                    );
                }
                $course_coachs[] = $coach_name;
            }
        }

        $html = '';
        if (!empty($course_coachs)) {
            if (true === $orderList) {
                $html .= '<ul class="user-coachs">';
                foreach ($course_coachs as $coachs) {
                    $html .= Display::tag(
                        'li',
                        Display::getMdiIcon(
                            ObjectIcon::TEACHER,
                            'ch-tool-icon',
                            null,
                            ICON_SIZE_TINY,
                            get_lang('Tutor')
                        ).' '.$coachs
                    );
                }
                $html .= '</ul>';
            } else {
                $html = array_to_string($course_coachs, $separator);
            }
        }

        return $html;
    }

    /**
     * Get the list of groups from the course.
     *
     * @param string $course_code
     * @param int    $session_id     Session ID (optional)
     * @param int    $getEmptyGroups get empty groups (optional)
     *
     * @return CGroup[]
     */
    public static function get_group_list_of_course(
        $course_code,
        $session_id = 0,
        $getEmptyGroups = 0,
        $asArray = false
    ) {
        $course_info = api_get_course_info($course_code);

        if (empty($course_info)) {
            return [];
        }
        $course_id = $course_info['real_id'];

        if (empty($course_id)) {
            return [];
        }

        $repo = Container::getGroupRepository();

        $course = api_get_course_entity($course_info['real_id']);
        $session = api_get_session_entity($session_id);
        $qb = $repo->getResourcesByCourse($course, $session);
        $groups = $qb->getQuery()->getResult();
        $groupList = [];
        /** @var CGroup $group */
        foreach ($groups as $group) {
            if (0 === $getEmptyGroups) {
                if (!$group->hasMembers()) {
                    continue;
                }
            }
            if ($asArray) {
                $groupList[$group->getIid()] = ['id' => $group->getIid(), 'name' => $group->getTitle()];
            } else {
                $groupList[$group->getIid()] = $group;
            }
        }


        return $groupList;
    }

    /**
     * Delete a course and all its related data.
     *
     * Optionally, also delete ResourceFile entries (and their physical files)
     * that are only used in this course and become unused after deletion.
     *
     * @param string $code                    Course code
     * @param bool   $deleteExclusiveDocuments If true, delete documents that are
     *                                         only used in this course.
     *
     * @return bool
     *
     * @deprecated use CourseHelper::deleteCourse() instead
     */
    public static function delete_course($code, bool $deleteExclusiveDocuments = false)
    {
        $table_course_user = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $table_session_course = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
        $table_session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);

        $table_stats_hotpots = Database::get_main_table(TABLE_STATISTIC_TRACK_E_HOTPOTATOES);
        $table_stats_attempt = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ATTEMPT);
        $table_stats_exercises = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        $table_stats_access = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ACCESS);
        $table_stats_lastaccess = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LASTACCESS);
        $table_stats_course_access = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $table_stats_online = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ONLINE);
        $table_stats_downloads = Database::get_main_table(TABLE_STATISTIC_TRACK_E_DOWNLOADS);
        $table_stats_links = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LINKS);
        $table_stats_uploads = Database::get_main_table(TABLE_STATISTIC_TRACK_E_UPLOADS);

        if (empty($code)) {
            return false;
        }

        $courseRepo = Container::getCourseRepository();
        /** @var Course $course */
        $course = $courseRepo->findOneBy(['code' => $code]);

        if (null === $course) {
            return false;
        }

        $courseId = $course->getId();

        /** @var SequenceResourceRepository $repo */
        $repo = Database::getManager()->getRepository(SequenceResource::class);
        $sequenceResource = $repo->findRequirementForResource(
            $courseId,
            SequenceResource::COURSE_TYPE
        );

        if ($sequenceResource) {
            Display::addFlash(
                Display::return_message(
                    get_lang('There is a sequence resource linked to this course. You must delete this link first.'),
                    'error'
                )
            );

            return false;
        }

        // Collect exclusive documents before removing the course, so we still
        // have access to the course links when evaluating exclusivity.
        $exclusiveFiles = [];
        if ($deleteExclusiveDocuments) {
            $exclusiveFiles = self::getExclusiveResourceFilesForCourse($course);
        }

        $count = 0;
        if (api_is_multiple_url_enabled()) {
            $url_id = 1;
            if (-1 != api_get_current_access_url_id()) {
                $url_id = api_get_current_access_url_id();
            }
            UrlManager::delete_url_rel_course($courseId, $url_id);
            $count = UrlManager::getCountUrlRelCourse($courseId);
        }

        if (0 === $count) {
            // Cleaning group categories
            $groupCategories = GroupManager::get_categories($course);
            if (!empty($groupCategories)) {
                foreach ($groupCategories as $category) {
                    GroupManager::delete_category($category['iid'], $course->getCode());
                }
            }

            $course_tables = AddCourse::get_course_tables();
            // Cleaning c_x tables
            if (!empty($courseId)) {
                foreach ($course_tables as $table) {
                    if ('document' === $table) {
                        // Table document will be deleted by Doctrine.
                        continue;
                    }
                    $table = Database::get_course_table($table);
                }
            }

            $resourceLink = $course->getFirstResourceLink();
            $resourceLinkId = $resourceLink?->getId();

            $deleteConnection = Database::getManager()->getConnection();
            $deleteRowsOfCourse = static function (string $table, string $column = 'c_id') use ($deleteConnection, $courseId): void {
                $deleteConnection->createQueryBuilder()
                    ->delete($table)
                    ->where($column.' = :courseId')
                    ->setParameter('courseId', (int) $courseId)
                    ->executeStatement();
            };

            // Unsubscribe all users from the course
            $deleteRowsOfCourse($table_course_user);
            // Delete the course from the sessions tables
            $deleteRowsOfCourse($table_session_course);
            $deleteRowsOfCourse($table_session_course_user);

            // Delete from Course - URL
            // Already deleted because of entities.
            //$sql = "DELETE FROM $table_course_rel_url WHERE c_id = $courseId";
            //Database::query($sql);

            // Delete the course from the stats tables
            $deleteRowsOfCourse($table_stats_hotpots);
            $deleteRowsOfCourse($table_stats_access);
            $deleteRowsOfCourse($table_stats_lastaccess);
            $deleteRowsOfCourse($table_stats_course_access);
            $deleteRowsOfCourse($table_stats_online);
            // Do not delete rows from track_e_default as these include course
            // creation and other important things that do not take much space
            // but give information on the course history
            //$sql = "DELETE FROM $table_stats_default WHERE c_id = $courseId";
            //Database::query($sql);
            if ($resourceLinkId) {
                $deleteConnection->createQueryBuilder()
                    ->delete($table_stats_downloads)
                    ->where('resource_link_id = :resourceLinkId')
                    ->setParameter('resourceLinkId', (int) $resourceLinkId)
                    ->executeStatement();
            }
            $deleteRowsOfCourse($table_stats_links);
            $deleteRowsOfCourse($table_stats_uploads);

            // Update ticket
            $deleteConnection->createQueryBuilder()
                ->update(Database::get_main_table(TABLE_TICKET_TICKET))
                ->set('course_id', 'NULL')
                ->where('course_id = :courseId')
                ->setParameter('courseId', (int) $courseId)
                ->executeStatement();

            $repo->deleteSequenceResource(
                $courseId,
                SequenceResource::COURSE_TYPE
            );

            // Class
            $deleteRowsOfCourse(Database::get_main_table(TABLE_USERGROUP_REL_COURSE), 'course_id');

            // Skills
            $argumentation = sprintf(
                get_lang('This skill was obtained through course %s which has been removed since then.'),
                $course->getCode()
            );
            $deleteConnection->createQueryBuilder()
                ->update(Database::get_main_table(TABLE_MAIN_SKILL_REL_USER))
                ->set('course_id', 'NULL')
                ->set('session_id', 'NULL')
                ->set('argumentation', ':argumentation')
                ->where('course_id = :courseId')
                ->setParameter('argumentation', $argumentation)
                ->setParameter('courseId', (int) $courseId)
                ->executeStatement();

            // Should be deleted by doctrine
            //$sql = "DELETE FROM skill_rel_course WHERE c_id = $courseId";
            //Database::query($sql);

            // Deletes all groups, group-users, group-tutors information
            // To prevent FK mix up on some tables
            //GroupManager::deleteAllGroupsFromCourse($courseId);

            Container::getEventDispatcher()->dispatch(
                new CourseDeletedEvent(['course' => $course], AbstractEvent::TYPE_PRE),
                Events::COURSE_DELETED
            );

            //$repo = Container::getQuizRepository();
            //$repo->deleteAllByCourse($courseEntity);

            // Purge Xapian index BEFORE deleting the course entity (resource links still exist)
            try {
                /** @var XapianIndexService $xapian */
                $xapian = Container::$container->get(XapianIndexService::class);
                $xapian->purgeCourseIndex($courseId);
            } catch (\Throwable $e) {
                error_log('[Xapian] purgeCourseIndex: failed for courseId='.$courseId.': '.$e->getMessage());
            }

            // Delete the course from the database
            $courseRepo->deleteCourse($course);

            // Delete documents that were exclusively used by this course,
            // if the administrator explicitly requested it.
            if ($deleteExclusiveDocuments && !empty($exclusiveFiles)) {
                self::deleteExclusiveResourceFiles($exclusiveFiles);
            }

            // delete extra course fields
            $extraFieldValues = new ExtraFieldValue('course');
            $extraFieldValues->deleteValuesByItem($courseId);

            // Add event to system log
            Event::addEvent(
                LOG_COURSE_DELETE,
                LOG_COURSE_CODE,
                $code,
                api_get_utc_datetime(),
                api_get_user_id(),
                $courseId
            );

            return true;
        }

        return false;
    }

    /**
     * Return ResourceFile entities that are only used in the given course.
     *
     * A "course-exclusive" file is defined as:
     *  - At least one ResourceLink exists for this course.
     *  - No ResourceLink exists for any other course (or other context)
     *    for the same ResourceNode.
     *
     * These are the files that will become completely unused once the course
     * is deleted, and are candidates for physical deletion.
     *
     * @param Course $course
     *
     * @return ResourceFile[]
     */
    private static function getExclusiveResourceFilesForCourse(Course $course): array
    {
        $em = Database::getManager();

        $dql = '
        SELECT DISTINCT rf
          FROM Chamilo\CoreBundle\Entity\ResourceFile rf
          JOIN rf.resourceNode rn
          JOIN rn.resourceLinks rl
         WHERE rl.course = :course
           AND NOT EXISTS (
                SELECT 1
                  FROM Chamilo\CoreBundle\Entity\ResourceLink rl2
                 WHERE rl2.resourceNode = rn
                   AND rl2.course != :course
           )
    ';

        return $em->createQuery($dql)
            ->setParameter('course', $course)
            ->getResult();
    }

    /**
     * Delete the given ResourceFile entries and their physical files
     * under var/upload/resource.
     *
     * @param ResourceFile[] $files
     */
    private static function deleteExclusiveResourceFiles(array $files): void
    {
        if (empty($files)) {
            return;
        }

        $em = Database::getManager();
        $nodeRepo = Container::getResourceNodeRepository();

        // Base directory for stored resources; we rely on getFilename($file)
        // returning a path relative to this root (usually starting with "/").
        $basePath = api_get_path(SYS_PATH).'var/upload/resource';

        foreach ($files as $file) {
            if (!$file instanceof ResourceFile) {
                continue;
            }

            // Compute physical path before manipulating Doctrine state
            $relativePath = $nodeRepo->getFilename($file);
            $absolutePath = $basePath.$relativePath;

            if (is_file($absolutePath) && is_writable($absolutePath)) {
                @unlink($absolutePath);
            }

            // Ensure ResourceFile is managed before removal
            if (!$em->contains($file)) {
                $file = $em->getReference(ResourceFile::class, $file->getId());
            }

            $resourceNode = $file->getResourceNode();
            if ($resourceNode instanceof ResourceNode) {
                // Ensure ResourceNode is managed before removal
                if (!$em->contains($resourceNode)) {
                    $resourceNode = $em->getReference(ResourceNode::class, $resourceNode->getId());
                }

                $em->remove($resourceNode);
            }

            $em->remove($file);
        }

        $em->flush();
    }

    /**
     * Sort courses for a specific user ??
     *
     * @param int    $user_id     User ID
     * @param string $course_code Course code
     *
     * @return int Minimum course order
     *
     * @todo Review documentation
     */
    public static function userCourseSort($user_id, $course_code)
    {
        $user_id = (int) $user_id;

        if (empty($user_id) || empty($course_code)) {
            return 0;
        }

        $TABLECOURSE = Database::get_main_table(TABLE_MAIN_COURSE);
        $TABLECOURSUSER = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $connection = Database::getManager()->getConnection();

        $course_title = Database::result(
            $connection->createQueryBuilder()
                ->select('title')
                ->from($TABLECOURSE)
                ->where('code = :code')
                ->setParameter('code', (string) $course_code)
                ->executeQuery(),
            0,
            0
        );
        if (false === $course_title) {
            $course_title = '';
        }

        $result = $connection->createQueryBuilder()
            ->select('course.code AS code', 'course.title AS title', 'cu.sort AS sort')
            ->from($TABLECOURSUSER, 'cu')
            ->innerJoin('cu', $TABLECOURSE, 'course', 'course.id = cu.c_id')
            ->where('cu.user_id = :userId')
            ->andWhere('cu.relation_type <> :rrhh')
            ->andWhere('cu.user_course_cat = 0')
            ->orderBy('cu.sort')
            ->setParameter('userId', $user_id)
            ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
            ->executeQuery();

        $course_title_precedent = '';
        $course_found = false;
        $course_sort = 1;

        if (Database::num_rows($result) > 0) {
            while ($courses = Database::fetch_array($result)) {
                if ('' == $course_title_precedent) {
                    $course_title_precedent = $courses['title'];
                }
                if (api_strcasecmp($course_title_precedent, $course_title) < 0) {
                    $course_found = true;
                    if (!empty($courses['sort'])) {
                        $course_sort = $courses['sort'];
                    }
                    $connection->createQueryBuilder()
                        ->update($TABLECOURSUSER)
                        ->set('sort', 'sort + 1')
                        ->where('user_id = :userId')
                        ->andWhere('relation_type <> :rrhh')
                        ->andWhere('user_course_cat = 0')
                        ->andWhere('sort > :sort')
                        ->setParameter('userId', $user_id)
                        ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
                        ->setParameter('sort', (int) $course_sort)
                        ->executeStatement();
                    $course_sort++;
                    break;
                } else {
                    $course_title_precedent = $courses['title'];
                }
            }

            // We must register the course in the beginning of the list
            if (!$course_found) {
                $course_sort = Database::result(
                    $connection->createQueryBuilder()
                        ->select('MIN(sort) AS min_sort')
                        ->from($TABLECOURSUSER)
                        ->where('user_id = :userId')
                        ->andWhere('user_course_cat = 0')
                        ->setParameter('userId', $user_id)
                        ->executeQuery(),
                    0,
                    0
                );
                $connection->createQueryBuilder()
                    ->update($TABLECOURSUSER)
                    ->set('sort', 'sort + 1')
                    ->where('user_id = :userId')
                    ->andWhere('user_course_cat = 0')
                    ->setParameter('userId', $user_id)
                    ->executeStatement();
            }
        }

        return (int) $course_sort;
    }

    /**
     * check if course exists.
     *
     * @param string $courseCode
     *
     * @return int if exists, false else
     */
    public static function course_exists($courseCode)
    {
        return Database::num_rows(
            Database::getManager()->getConnection()->createQueryBuilder()
                ->select('1')
                ->from(Database::get_main_table(TABLE_MAIN_COURSE))
                ->where('code = :code')
                ->andWhere('deleted_at IS NULL')
                ->setParameter('code', (string) $courseCode)
                ->executeQuery()
        );
    }

    /**
     * Send an email to tutor after the auth-suscription of a student in your course.
     *
     * @author Carlos Vargas <carlos.vargas@dokeos.com>, Dokeos Latino
     *
     * @param int    $user_id            the id of the user
     * @param string $courseId           the course code
     * @param bool   $send_to_tutor_also
     *
     * @return false|null we return the message that is displayed when the action is successful
     */
    public static function email_to_tutor($user_id, $courseId, $send_to_tutor_also = false)
    {
        $user_id = (int) $user_id;
        $courseId = (int) $courseId;
        $information = api_get_course_info_by_id($courseId);
        $course_code = $information['code'];
        $student = api_get_user_info($user_id);

        $name_course = $information['title'];
        $tutorsQuery = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('*')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE_USER))
            ->where('c_id = :courseId')
            ->setParameter('courseId', $courseId);

        // TODO: Ivan: This is a mistake, please, have a look at it. Intention here is diffcult to be guessed.
        //if ($send_to_tutor_also = true)
        // Proposed change:
        if ($send_to_tutor_also) {
            $tutorsQuery->andWhere('is_tutor = 1');
        } else {
            $tutorsQuery->andWhere('status = 1');
        }

        $result = $tutorsQuery->executeQuery();
        while ($row = $result->fetchAssociative()) {
            $tutor = api_get_user_info($row['user_id']);
            $emailto = $tutor['email'];
            $emailsubject = get_lang('New user in the course').': '.$name_course;
            $emailbody = get_lang('Dear').': '.api_get_person_name($tutor['firstname'], $tutor['lastname'])."\n";
            $emailbody .= get_lang('There is a new user in the course').': '.$name_course."\n";
            $emailbody .= get_lang('Username').': '.$student['username']."\n";
            if (api_is_western_name_order()) {
                $emailbody .= get_lang('First name').': '.$student['firstname']."\n";
                $emailbody .= get_lang('Last name').': '.$student['lastname']."\n";
            } else {
                $emailbody .= get_lang('Last name').': '.$student['lastname']."\n";
                $emailbody .= get_lang('First name').': '.$student['firstname']."\n";
            }
            $emailbody .= get_lang('E-mail').': <a href="mailto:'.$student['email'].'">'.$student['email']."</a>\n\n";
            $recipient_name = api_get_person_name(
                $tutor['firstname'],
                $tutor['lastname'],
                null,
                PERSON_NAME_EMAIL_ADDRESS
            );
            api_mail_html(
                $recipient_name,
                $emailto,
                $emailsubject,
                $emailbody
            );
        }
    }

    /**
     * @return array
     */
    public static function get_special_course_list()
    {
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $tbl_url_course = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);

        $courseList = [];

        // Get list of special courses (appear to all)
        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('id')
            ->from($courseTable)
            ->where('sticky = 1')
            ->andWhere('deleted_at IS NULL')
            ->executeQuery();
        while ($row = Database::fetch_assoc($result)) {
            $courseList[] = $row['id'];
        }

        if (count($courseList) < 1) {
            return $courseList;
        }

        if (api_get_multiple_access_url()) {
            // We filter the courses by the active URL
            $access_url_id = api_get_current_access_url_id();
            if (-1 != $access_url_id) {
                $result = Database::getManager()->getConnection()->createQueryBuilder()
                    ->select('c_id')
                    ->from($tbl_url_course)
                    ->where('access_url_id = :accessUrlId')
                    ->andWhere('c_id IN (:courseIds)')
                    ->setParameter('accessUrlId', (int) $access_url_id)
                    ->setParameter('courseIds', array_map('intval', $courseList), ArrayParameterType::INTEGER)
                    ->executeQuery();
                while ($row = Database::fetch_assoc($result)) {
                    $courseList[] = $row['c_id'];
                }
            }
        }

        return $courseList;
    }

    /**
     * Get the course codes that have been restricted in the catalogue, and if byUserId is set
     * then the courses that the user is allowed or not to see in catalogue.
     *
     * @param bool $allowed  Either if the courses have some users that are or are not allowed to see in catalogue
     * @param int  $byUserId if the courses are or are not allowed to see to the user
     *
     * @return array Course codes allowed or not to see in catalogue by some user or the user
     */
    public static function getCatalogCourseList($allowed = true, $byUserId = -1)
    {
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $tblCourseRelUserCatalogue = Database::get_main_table(TABLE_MAIN_COURSE_CATALOGUE_USER);
        $visibility = $allowed ? 1 : 0;

        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('DISTINCT(c.code)')
            ->from($tblCourseRelUserCatalogue, 'tcruc')
            ->innerJoin('tcruc', $courseTable, 'c', 'c.id = tcruc.c_id')
            ->where('tcruc.visible = :visibility')
            ->setParameter('visibility', $visibility);

        // Restriction by user id
        $byUserId = (int) $byUserId;
        if ($byUserId > 0) {
            $qb->andWhere('tcruc.user_id = :byUserId')
                ->setParameter('byUserId', $byUserId);
        }

        //we filter the courses from the URL
        if (api_get_multiple_access_url()) {
            $accessUrlId = api_get_current_access_url_id();
            if (-1 != $accessUrlId) {
                $tblUrlCourse = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
                $qb->leftJoin('c', $tblUrlCourse, 'url_rel_course', 'url_rel_course.c_id = c.id')
                    ->andWhere('access_url_id = :accessUrlId')
                    ->setParameter('accessUrlId', (int) $accessUrlId);
            }
        }

        // get course list auto-register
        $result = $qb->executeQuery();
        $courseList = [];

        if (Database::num_rows($result) > 0) {
            while ($resultRow = Database::fetch_array($result)) {
                $courseList[] = $resultRow['code'];
            }
        }

        return $courseList;
    }

    /**
     * Get list of courses for a given user.
     *
     * @param int   $user_id
     * @param bool  $include_sessions                   Whether to include courses from session or not
     * @param bool  $adminGetsAllCourses                If the user is platform admin,
     *                                                  whether he gets all the courses or just his. Note: This does
     *                                                  *not* include all sessions
     * @param bool  $loadSpecialCourses
     * @param array $skipCourseList                     List of course ids to skip
     * @param bool  $useUserLanguageFilterIfAvailable
     * @param bool  $showCoursesSessionWithDifferentKey
     *
     * @return array List of codes and db name
     *
     * @author isaac flores paz
     */
    public static function get_courses_list_by_user_id(
        $user_id,
        $include_sessions = false,
        $adminGetsAllCourses = false,
        $loadSpecialCourses = true,
        $skipCourseList = [],
        $useUserLanguageFilterIfAvailable = true,
        $showCoursesSessionWithDifferentKey = false
    ) {
        $user_id = intval($user_id);
        $urlId = api_get_current_access_url_id();
        $course_list = [];
        $codes = [];

        $tbl_course = Database::get_main_table(TABLE_MAIN_COURSE);
        $tbl_course_user = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $tableCourseUrl = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
        $tblCourseCategory = Database::get_main_table(TABLE_MAIN_CATEGORY);

        // null: no language filter; 0: nothing matches; otherwise the language id the courses must have.
        $languageFilter = null;
        $onlyInUserLanguage = ('true' === api_get_setting('course.my_courses_show_courses_in_user_language_only'));
        if ($useUserLanguageFilterIfAvailable && $onlyInUserLanguage) {
            $userInfo = api_get_user_info(api_get_user_id());
            if (!empty($userInfo['language'])) {
                $languageId = (int) api_get_language_id($userInfo['language']);
                $languageFilter = $languageId > 0 ? $languageId : 0;
            }
        }
        $applyLanguageFilter = static function ($query) use ($languageFilter): void {
            if (null === $languageFilter) {
                return;
            }
            if ($languageFilter > 0) {
                $query->andWhere('course.language_id = :languageId')->setParameter('languageId', $languageFilter);
            } else {
                $query->andWhere('1 = 0');
            }
        };
        $connection = Database::getManager()->getConnection();

        if ($adminGetsAllCourses && UserManager::is_admin($user_id)) {
            // get the whole courses list
            $coursesQuery = $connection->createQueryBuilder()
                ->select('DISTINCT course.code', 'course.id AS real_id', 'course.title')
                ->from($tbl_course, 'course')
                ->innerJoin('course', $tableCourseUrl, 'url', 'course.id = url.c_id')
                ->where('url.access_url_id = :urlId')
                ->setParameter('urlId', (int) $urlId);
            $applyLanguageFilter($coursesQuery);
        } else {
            $specialCourseIds = [];

            if ($loadSpecialCourses) {
                $specialCourseIds = array_map('intval', self::get_special_course_list());

                if (!empty($specialCourseIds)) {
                    // One row per course: grouped by every selected column (PostgreSQL), sorted by the smallest sort value.
                    $specialQuery = $connection->createQueryBuilder()
                        ->select('course.code', 'course.id AS real_id', 'course.title')
                        ->from($tbl_course_user, 'course_rel_user')
                        ->leftJoin('course_rel_user', $tbl_course, 'course', 'course.id = course_rel_user.c_id')
                        ->innerJoin('course', $tableCourseUrl, 'url', 'course.id = url.c_id')
                        ->where('url.access_url_id = :urlId')
                        ->andWhere('course.id IN (:specialIds)')
                        ->groupBy('course.code', 'course.id', 'course.title')
                        ->orderBy('course.title')
                        ->addOrderBy('MIN(course_rel_user.sort)', 'ASC')
                        ->setParameter('urlId', (int) $urlId)
                        ->setParameter('specialIds', $specialCourseIds, ArrayParameterType::INTEGER);
                    $applyLanguageFilter($specialQuery);
                    $specialResult = $specialQuery->executeQuery();
                    while ($result_row = Database::fetch_assoc($specialResult)) {
                        $result_row['special_course'] = 1;
                        $course_list[] = $result_row;
                        $codes[] = $result_row['real_id'];
                    }
                }
            }

            // get course list not auto-register. Use Distinct to avoid multiple
            // entries when a course is assigned to a HRD (DRH) as watcher
            $coursesQuery = $connection->createQueryBuilder()
                ->select('DISTINCT course.code', 'course.id AS real_id', 'course.title')
                ->from($tbl_course, 'course')
                ->innerJoin('course', $tbl_course_user, 'cru', 'course.id = cru.c_id')
                ->innerJoin('course', $tableCourseUrl, 'url', 'course.id = url.c_id')
                ->where('url.access_url_id = :urlId')
                ->andWhere('cru.user_id = :userId')
                ->setParameter('urlId', (int) $urlId)
                ->setParameter('userId', $user_id);
            if (!empty($specialCourseIds)) {
                $coursesQuery->andWhere('course.id NOT IN (:specialIds)')
                    ->setParameter('specialIds', $specialCourseIds, ArrayParameterType::INTEGER);
            }
            $applyLanguageFilter($coursesQuery);
            $coursesQuery->orderBy('course.title');
        }
        $result = $coursesQuery->executeQuery();

        while ($row = Database::fetch_assoc($result)) {
            if (!empty($skipCourseList)) {
                if (in_array($row['real_id'], $skipCourseList)) {
                    continue;
                }
            }
            $course_list[] = $row;
            $codes[] = $row['real_id'];
        }

        if (true === $include_sessions) {
            $r = $connection->createQueryBuilder()
                ->select('DISTINCT c.code', 'c.id AS real_id', 's.id AS session_id', 's.title AS session_name')
                ->from(Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER), 'scu')
                ->innerJoin('scu', $tbl_course, 'c', 'scu.c_id = c.id')
                ->innerJoin('scu', Database::get_main_table(TABLE_MAIN_SESSION), 's', 's.id = scu.session_id')
                ->where('user_id = :userId')
                ->setParameter('userId', $user_id)
                ->executeQuery();
            while ($row = Database::fetch_assoc($r)) {
                if (!empty($skipCourseList)) {
                    if (in_array($row['real_id'], $skipCourseList)) {
                        continue;
                    }
                }

                if ($showCoursesSessionWithDifferentKey) {
                    $course_list[] = $row;
                } else {
                    if (!in_array($row['real_id'], $codes)) {
                        $course_list[] = $row;
                    }
                }
            }
        }

        return $course_list;
    }

    /**
     * Get course ID from a given course directory name.
     *
     * @param string $path Course directory (without any slash)
     *
     * @return string Course code, or false if not found
     */
    public static function getCourseCodeFromDirectory($path)
    {
        $path = str_replace('.', '', str_replace('/', '', (string) $path));
        // The database collation decides whether "=" is case sensitive: the exact comparison is done here.
        $rows = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('code', 'directory')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE))
            ->where('directory = :path')
            ->andWhere('deleted_at IS NULL')
            ->setParameter('path', $path)
            ->executeQuery()
            ->fetchAllAssociative();
        $codes = [];
        foreach ($rows as $row) {
            if ($path === $row['directory']) {
                $codes[] = $row['code'];
            }
        }
        if (1 !== count($codes)) {
            return false;
        }

        return $codes[0];
    }

    /**
     * Get course code(s) from visual code.
     *
     * @param   string  Visual code
     *
     * @return array List of codes for the given visual code
     */
    public static function get_courses_info_from_visual_code($code)
    {
        $result = [];
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $languageTable = Database::get_main_table(TABLE_MAIN_LANGUAGE);
        $sql_result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('course.*', 'language.isocode AS course_language')
            ->from($courseTable, 'course')
            ->innerJoin('course', $languageTable, 'language', 'language.id = course.language_id')
            ->where('course.visual_code = :code')
            ->andWhere('course.deleted_at IS NULL')
            ->setParameter('code', (string) $code)
            ->executeQuery();
        while ($virtual_course = Database::fetch_array($sql_result)) {
            $result[] = $virtual_course;
        }

        return $result;
    }

    /**
     * Creates a new extra field for a given course.
     *
     * @param string $variable    Field's internal variable name
     * @param int    $fieldType   Field's type
     * @param string $displayText Field's language var name
     * @param string $default     Optional. The default value
     *
     * @return int New extra field ID
     */
    public static function create_course_extra_field($variable, $fieldType, $displayText, $default = '')
    {
        $extraField = new ExtraField('course');
        $params = [
            'variable' => $variable,
            'value_type' => $fieldType,
            'display_text' => $displayText,
            'default_value' => $default,
        ];

        return $extraField->save($params);
    }

    /**
     * Update course attributes. Will only update attributes with a non-empty value.
     * Note that you NEED to check that your attributes are valid before using this function.
     *
     * @param int Course id
     * @param array Associative array with field names as keys and field values as values
     *
     * @return Doctrine\DBAL\Driver\Statement|null True if update was successful, false otherwise
     */
    public static function update_attributes($id, $attributes)
    {
        $id = (int) $id;
        $allowedFields = [
            'language_id', 'room_id', 'title', 'code', 'visual_code', 'directory', 'description', 'introduction',
            'visibility', 'show_score', 'tutor_name', 'department_name', 'department_url', 'video_url', 'sticky',
            'disk_quota', 'last_visit', 'last_edit', 'creation_date', 'expiration_date', 'subscribe', 'unsubscribe',
            'registration_code', 'legal', 'activate_legal', 'add_teachers_to_sessions_courses', 'course_type_id',
            'popularity', 'duration',
        ];
        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->update(Database::get_main_table(TABLE_MAIN_COURSE))
            ->where('id = :id')
            ->setParameter('id', $id);
        $i = 0;
        foreach ($attributes as $name => $value) {
            if ('' != $value && in_array($name, $allowedFields, true)) {
                $qb->set($name, ':attr'.$i)->setParameter('attr'.$i, (string) $value);
                $i++;
            }
        }
        if (0 === $i) {
            return null;
        }

        return $qb->executeStatement();
    }

    /**
     * Make the course belong to the course category with the given code, replacing its current categories
     * (the course/category relation is the course_rel_category join table). Nothing changes when the code
     * is empty or matches no category.
     *
     * @param int    $courseId     Course id
     * @param string $categoryCode Code of the course category
     *
     * @return bool True when the course now belongs to that category
     */
    public static function setCategoryByCode(int $courseId, string $categoryCode): bool
    {
        if ('' === $categoryCode) {
            return false;
        }

        $em = Database::getManager();
        $course = $em->getRepository(Course::class)->find($courseId);
        $category = $em->getRepository(CourseCategory::class)->findOneBy(['code' => $categoryCode]);
        if (null === $course || null === $category) {
            return false;
        }

        foreach ($course->getCategories()->toArray() as $current) {
            $course->removeCategory($current);
        }
        $course->addCategory($category);
        $em->flush();

        return true;
    }

    /**
     * Update an extra field value for a given course.
     *
     * @param string $course_code Course code
     * @param string $variable    Field variable name
     * @param string $value       Optional. Default field value
     *
     * @return bool|int An integer when register a new extra field. And boolean when update the extrafield
     */
    public static function update_course_extra_field_value($course_code, $variable, $value = '')
    {
        $courseInfo = api_get_course_info($course_code);
        $courseId = $courseInfo['real_id'];

        $extraFieldValues = new ExtraFieldValue('course');
        $params = [
            'item_id' => $courseId,
            'variable' => $variable,
            'field_value' => $value,
        ];

        return $extraFieldValues->save($params);
    }

    /**
     * @param int $sessionId
     *
     * @return mixed
     */
    public static function get_session_category_id_by_session_id($sessionId)
    {
        if (empty($sessionId)) {
            return [];
        }
        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('sc.id AS session_category')
            ->from(Database::get_main_table(TABLE_MAIN_SESSION_CATEGORY), 'sc')
            ->innerJoin('sc', Database::get_main_table(TABLE_MAIN_SESSION), 's', 'sc.id = s.session_category_id')
            ->where('s.id = :sessionId')
            ->setParameter('sessionId', (int) $sessionId)
            ->executeQuery();

        return Database::result($result, 0, 'session_category');
    }

    /**
     * Gets the value of a course extra field. Returns null if it was not found.
     *
     * @param string $variable Name of the extra field
     * @param string $code     Course code
     *
     * @return string Value
     */
    public static function get_course_extra_field_value($variable, $code)
    {
        $courseInfo = api_get_course_info($code);
        $courseId = $courseInfo['real_id'];

        $extraFieldValues = new ExtraFieldValue('course');
        $result = $extraFieldValues->get_values_by_handler_and_field_variable($courseId, $variable);
        if (!empty($result['value'])) {
            return $result['value'];
        }

        return null;
    }

    /**
     * Gets extra field value data and formatted values of a course
     * for extra fields listed in configuration.php in my_course_course_extrafields_to_be_presented
     * (array of variables as value of key 'fields').
     *
     * @param $courseId  int The numeric identifier of the course
     *
     * @return array of data and formatted values as returned by ExtraField::getDataAndFormattedValues
     */
    public static function getExtraFieldsToBePresented($courseId)
    {
        $extraFields = [];
        $fields = api_get_configuration_sub_value('my_course_course_extrafields_to_be_presented/fields');
        if (!empty($fields) && is_array($fields)) {
            $extraFieldManager = new ExtraField('course');
            $dataAndFormattedValues = $extraFieldManager->getDataAndFormattedValues($courseId);
            foreach ($fields as $variable) {
                foreach ($dataAndFormattedValues as $value) {
                    if ($value['variable'] === $variable && !empty($value['value'])) {
                        $extraFields[] = $value;
                    }
                }
            }
        }

        return $extraFields;
    }

    /**
     * Published descriptions of the base course shown in the catalogue popup (inc/ajax/course_home.ajax.php), in display order,
     * keyed by id, as objects with id, title and content as get_details_course_description_html() expects.
     *
     * @return array<int, object>
     */
    public static function getCatalogueCourseDescriptions(int $courseId): array
    {
        $course = Container::getEntityManager()->getRepository(Course::class)->find($courseId);
        // A closed or hidden course is not in the catalogue: do not disclose its descriptions.
        if (!$course instanceof Course
            || \in_array($course->getVisibility(), [COURSE_VISIBILITY_CLOSED, COURSE_VISIBILITY_HIDDEN], true)
        ) {
            return [];
        }

        $descriptions = [];
        foreach (Container::getCourseDescriptionRepository()->findAllInCourseForCatalogue($course) as $description) {
            // The repository ignores the visibility: the popup is public, so only published descriptions are shown.
            $published = false;
            foreach ($description->getResourceNode()->getResourceLinks() as $link) {
                if (
                    $link->getCourse()?->getId() === $course->getId()
                    && null === $link->getSession()
                    && ResourceLink::VISIBILITY_PUBLISHED === $link->getVisibility()
                ) {
                    $published = true;

                    break;
                }
            }
            if (!$published) {
                continue;
            }

            $id = (int) $description->getIid();
            $descriptions[$id] = (object) [
                'id' => $id,
                'title' => (string) $description->getTitle(),
                'content' => (string) $description->getContent(),
            ];
        }

        return $descriptions;
    }

    /**
     * Lists details of the course description.
     *
     * @param array        The course description
     * @param string    The encoding
     * @param bool        If true is displayed if false is hidden
     *
     * @return string The course description in html
     */
    public static function get_details_course_description_html(
        $descriptions,
        $charset,
        $action_show = true
    ) {
        $data = null;
        if (isset($descriptions) && count($descriptions) > 0) {
            foreach ($descriptions as $description) {
                $data .= '<div class="sectiontitle">';
                if (api_is_allowed_to_edit() && $action_show) {
                    //delete
                    $data .= '<a href="'.api_get_self().'?'.api_get_cidreq().'&action=delete&description_id='.$description->id.'" onclick="javascript:if(!confirm(\''.addslashes(api_htmlentities(
                        get_lang('Please confirm your choice'),
                                ENT_QUOTES,
                        $charset
                    )).'\')) return false;">';
                    $data .= Display::getMdiIcon(
                        ActionIcon::DELETE,
                        'ch-tool-icon',
                        'vertical-align:middle;float:inline-end;',
                        ICON_SIZE_SMALL,
                        get_lang('Delete')
                    );
                    $data .= '</a> ';
                    //edit
                    $data .= '<a href="'.api_get_self().'?'.api_get_cidreq().'&description_id='.$description->id.'">';
                    $data .= Display::getMdiIcon(
                        ActionIcon::EDIT,
                        'ch-tool-icon',
                        'vertical-align:middle;float:inline-end; padding-inline-end:4px;',
                        ICON_SIZE_SMALL,
                        get_lang('Edit')
                    );
                    $data .= '</a> ';
                }
                $data .= $description->title;
                $data .= '</div>';
                $data .= '<div class="sectioncomment">';
                $data .= Security::remove_XSS($description->content);
                $data .= '</div>';
            }
        } else {
            $data .= '<em>'.get_lang('There is no course description so far.').'</em>';
        }

        return $data;
    }

    /**
     * Returns the details of a course category.
     *
     * @param string $code Category code
     *
     * @return array Course category
     */
    public static function get_course_category($code)
    {
        $table = Database::get_main_table(TABLE_MAIN_CATEGORY);

        return Database::fetch_array(
            Database::getManager()->getConnection()->createQueryBuilder()
                ->select('*')
                ->from($table)
                ->where('code = :code')
                ->setParameter('code', (string) $code)
                ->executeQuery()
        );
    }

    /**
     * Subscribes courses to human resource manager (Dashboard feature).
     *
     * @param int   $hr_manager_id Human Resource Manager id
     * @param array $courses_list  Courses code
     *
     * @return int
     */
    public static function subscribeCoursesToHrmManager($hr_manager_id, $courses_list)
    {
        $tbl_course_rel_user = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $tbl_course_rel_access_url = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);

        $hr_manager_id = intval($hr_manager_id);
        $affected_rows = 0;

        //Deleting assigned courses to hrm_id
        $connection = Database::getManager()->getConnection();
        $qb = $connection->createQueryBuilder();
        if (api_is_multiple_url_enabled()) {
            $qb->select('s.c_id')
                ->from($tbl_course_rel_user, 's')
                ->innerJoin('s', $tbl_course_rel_access_url, 'a', 'a.c_id = s.c_id')
                ->where('user_id = :hrManagerId')
                ->andWhere('relation_type = :relationType')
                ->andWhere('access_url_id = :accessUrlId')
                ->setParameter('accessUrlId', (int) api_get_current_access_url_id());
        } else {
            $qb->select('c_id')
                ->from($tbl_course_rel_user)
                ->where('user_id = :hrManagerId')
                ->andWhere('relation_type = :relationType');
        }
        $result = $qb
            ->setParameter('hrManagerId', $hr_manager_id)
            ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH)
            ->executeQuery();
        if (Database::num_rows($result) > 0) {
            while ($row = Database::fetch_array($result)) {
                $connection->createQueryBuilder()
                    ->delete($tbl_course_rel_user)
                    ->where('c_id = :courseId')
                    ->andWhere('user_id = :hrManagerId')
                    ->andWhere('relation_type = :relationType')
                    ->setParameter('courseId', (int) $row['c_id'])
                    ->setParameter('hrManagerId', $hr_manager_id)
                    ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH)
                    ->executeStatement();
            }
        }

        // inserting new courses list
        if (is_array($courses_list)) {
            foreach ($courses_list as $course_code) {
                $courseInfo = api_get_course_info($course_code);
                $courseId = $courseInfo['real_id'];
                // course_rel_user has no unique index, so the existence check is what keeps a repeated course out.
                if (Database::insertIfAbsent(
                    'course_rel_user',
                    [
                        'c_id' => (int) $courseId,
                        'user_id' => (int) $hr_manager_id,
                        'status' => DRH,
                        'relation_type' => COURSE_RELATION_TYPE_RRHH,
                        'progress' => 0,
                    ],
                    ['c_id', 'user_id', 'relation_type']
                )) {
                    $affected_rows++;
                }
            }
        }

        return $affected_rows;
    }

    /**
     * get courses followed by human resources manager.
     *
     * @param int    $user_id
     * @param int    $status
     * @param int    $from
     * @param int    $limit
     * @param string $column
     * @param string $direction
     * @param bool   $getCount
     *
     * @return array courses
     */
    public static function get_courses_followed_by_hrm(
        $user_id,
        $status = DRH,
        $from = null,
        $limit = null,
        $column = null,
        $direction = null,
        $getCount = false
    ) {
        return self::getCoursesFollowedByUser(
            $user_id,
            $status,
            $from,
            $limit,
            $column,
            $direction,
            $getCount
        );
    }

    /**
     * Courses (code, title) whose code starts like $codeLike, left out the ones with the given codes.
     * Used by the lists of dashboard_add_courses_to_user.php to assign courses to a HR manager.
     *
     * @param string   $codeLike      LIKE pattern for the course code (the caller adds the trailing %)
     * @param string[] $excludedCodes codes of the courses to leave out
     * @param int|null $accessUrlId   restrict to the courses of this URL (multiple URLs), null on a single URL
     * @param bool     $orderByTitle
     *
     * @return array<int, array{code: string, title: string}>
     */
    public static function getCoursesByCodeLikeExcluding(
        string $codeLike,
        array $excludedCodes,
        ?int $accessUrlId,
        bool $orderByTitle
    ): array {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('c.code AS code', 'c.title AS title')
            ->from(Course::class, 'c')
            ->where('c.code LIKE :needle')
            ->setParameter('needle', $codeLike)
        ;
        if (count($excludedCodes) > 0) {
            $qb->andWhere('c.code NOT IN (:excluded)')
                ->setParameter('excluded', array_map('strval', array_values($excludedCodes)));
        }
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelCourse::class, 'a', 'WITH', 'a.course = c')
                ->andWhere('IDENTITY(a.url) = :urlId')
                ->setParameter('urlId', $accessUrlId);
        } else {
            $qb->andWhere('c.deletedAt IS NULL');
        }
        if ($orderByTitle) {
            $qb->orderBy('c.title', 'ASC');
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * @deprecated Use get_courses_followed_by_hrm().
     */
    public static function get_courses_followed_by_drh(
        $user_id,
        $status = DRH,
        $from = null,
        $limit = null,
        $column = null,
        $direction = null,
        $getCount = false
    ) {
        return self::get_courses_followed_by_hrm(
            $user_id,
            $status,
            $from,
            $limit,
            $column,
            $direction,
            $getCount
        );
    }

    /**
     * get courses followed by user.
     *
     * @param int    $user_id
     * @param int    $status
     * @param int    $from
     * @param int    $limit
     * @param string $column
     * @param string $direction
     * @param bool   $getCount
     * @param string $keyword
     * @param int    $sessionId
     * @param bool   $showAllAssignedCourses
     *
     * @return array courses
     */
    public static function getCoursesFollowedByUser(
        $user_id,
        $status = null,
        $from = null,
        $limit = null,
        $column = null,
        $direction = null,
        $getCount = false,
        $keyword = null,
        $sessionId = 0,
        $showAllAssignedCourses = false
    ) {
        // Database Table Definitions
        $tbl_course = Database::get_main_table(TABLE_MAIN_COURSE);
        $tbl_course_rel_user = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $tbl_course_rel_access_url = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
        $sessionId = (int) $sessionId;
        $user_id = (int) $user_id;
        $languageTable = Database::get_main_table(TABLE_MAIN_LANGUAGE);
        $qb = Database::getManager()->getConnection()->createQueryBuilder();
        if ($getCount) {
            $qb->select('COUNT(DISTINCT c.id) as count');
        } else {
            $qb->select('DISTINCT c.*', 'language.isocode AS course_language', 'c.id as real_id');
        }
        $qb->from($tbl_course, 'c')
            ->innerJoin('c', $languageTable, 'language', 'language.id = c.language_id');

        $whereConditions = [];
        switch ($status) {
            case COURSEMANAGER:
                $whereConditions[] = 'cru.user_id = :userId';
                if (!$showAllAssignedCourses) {
                    $whereConditions[] = 'cru.status = :courseManager';
                    $qb->setParameter('courseManager', COURSEMANAGER);
                } else {
                    $whereConditions[] = 'relation_type = :relationTypeManager';
                    $qb->setParameter('relationTypeManager', COURSE_RELATION_TYPE_COURSE_MANAGER);
                }
                break;
            case DRH:
                $whereConditions[] = 'cru.user_id = :userId';
                $whereConditions[] = 'cru.status = :drh';
                $whereConditions[] = 'relation_type = :relationTypeRrhh';
                $qb->setParameter('drh', DRH)
                    ->setParameter('relationTypeRrhh', COURSE_RELATION_TYPE_RRHH);
                break;
            default:
                // Without a known status, still restrict to the courses the user is related to.
                $whereConditions[] = 'cru.user_id = :userId';
                break;
        }
        $qb->setParameter('userId', $user_id);

        $courseUserJoinType = 'innerJoin';
        $courseUserJoinCondition = 'cru.c_id = c.id';
        $extraJoins = [];

        if (!empty($sessionId)) {
            if (COURSEMANAGER == $status) {
                // A course coached in the session needs no base-course subscription row of this user.
                $courseUserJoinType = 'leftJoin';
                $courseUserJoinCondition = 'cru.c_id = c.id AND cru.user_id = :userId';
                // Teacher of course or teacher inside session
                $whereConditions = [
                    '((cru.user_id = :userId AND cru.status = :courseManager) OR srcru.status = :courseCoach)',
                ];
                $qb->setParameter('courseManager', COURSEMANAGER)
                    ->setParameter('courseCoach', SessionEntity::COURSE_COACH);
            }
            $courseList = SessionManager::get_course_list_by_session_id($sessionId);
            if (!empty($courseList)) {
                $whereConditions[] = 'c.id IN (:sessionCourseIds)';
                $qb->setParameter('sessionCourseIds', array_map('intval', array_keys($courseList)), ArrayParameterType::INTEGER);
            }
            $tableSessionRelCourse = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
            $tableSessionRelCourseRelUser = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
            if (Database::getManager()->getConnection()->getDatabasePlatform() instanceof MySQLPlatform) {
                $qb->orderBy('position');
            } elseif (!$getCount) {
                // SELECT DISTINCT only sorts on selected columns (PostgreSQL), and a count has nothing to sort.
                $qb->addSelect('src.position AS position')->orderBy('position');
            }
            $sessionUserJoinType = 'innerJoin';
            $sessionUserJoinCondition = 'src.session_id = srcru.session_id AND srcru.c_id = src.c_id';
            if (COURSEMANAGER == $status) {
                // Only the session rows of this user count; LEFT so that base-course teachers need no session row.
                $sessionUserJoinType = 'leftJoin';
                $sessionUserJoinCondition .= ' AND srcru.user_id = :userId';
            }
            $extraJoins[] = ['innerJoin', $tableSessionRelCourse, 'src', 'c.id = src.c_id AND src.session_id = :sessionId'];
            $extraJoins[] = [$sessionUserJoinType, $tableSessionRelCourseRelUser, 'srcru', $sessionUserJoinCondition];
            $qb->setParameter('sessionId', $sessionId);
        }

        $qb->{$courseUserJoinType}('c', $tbl_course_rel_user, 'cru', $courseUserJoinCondition)
            ->innerJoin('c', $tbl_course_rel_access_url, 'a', 'a.c_id = c.id');
        foreach ($extraJoins as [$joinType, $joinTable, $joinAlias, $joinCondition]) {
            $qb->{$joinType}('c', $joinTable, $joinAlias, $joinCondition);
        }

        if (!empty($keyword)) {
            $whereConditions[] = '(c.code LIKE :keyword OR c.title LIKE :keyword)';
            $qb->setParameter('keyword', '%'.$keyword.'%');
        }

        $qb->where('access_url_id = :accessUrlId')
            ->setParameter('accessUrlId', (int) api_get_current_access_url_id());
        foreach ($whereConditions as $whereCondition) {
            $qb->andWhere($whereCondition);
        }
        if (isset($from) && isset($limit)) {
            $qb->setFirstResult((int) $from)->setMaxResults((int) $limit);
        }

        $result = $qb->executeQuery();

        if ($getCount) {
            $row = Database::fetch_array($result);

            return $row['count'];
        }

        $courses = [];
        if (Database::num_rows($result) > 0) {
            while ($row = Database::fetch_array($result)) {
                $courses[$row['code']] = $row;
            }
        }

        return $courses;
    }

    /**
     * check if a course is special (autoregister).
     *
     * @param int $courseId
     *
     * @return bool
     */
    public static function isSpecialCourse($courseId)
    {
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);

        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('sticky')
            ->from($courseTable)
            ->where('id = :courseId')
            ->setParameter('courseId', (int) $courseId)
            ->executeQuery();
        $row = Database::fetch_assoc($result);

        if (!empty($row) &&  1 === (int) $row['sticky']) {
            return true;
        }

        return false;
    }

    /**
     * Display special courses (and only these) as several HTML divs of class userportal-course-item.
     *
     * Special courses are courses that stick on top of the list and are "auto-registerable"
     * in the sense that any user clicking them is registered as a student
     *
     * @param int  $user_id                          User id
     * @param bool $load_dirs                        Whether to show the document quick-loader or not
     * @param bool $useUserLanguageFilterIfAvailable
     *
     * @return array
     */
    public static function returnSpecialCourses(
        $user_id,
        $load_dirs = false,
        $useUserLanguageFilterIfAvailable = true
    ) {
        $user_id = (int) $user_id;
        $table = Database::get_main_table(TABLE_MAIN_COURSE);
        $specialCourseList = self::get_special_course_list();

        if (empty($specialCourseList)) {
            return [];
        }

        $specialCoursesQuery = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('id', 'code', 'subscribe AS subscr', 'unsubscribe AS unsubscr')
            ->from($table)
            ->where('id IN (:specialIds)')
            ->groupBy('id', 'code')
            ->setParameter('specialIds', array_map('intval', $specialCourseList), ArrayParameterType::INTEGER);

        // Filter by language
        $onlyInUserLanguage = ('true' === api_get_setting('course.my_courses_show_courses_in_user_language_only'));
        if ($useUserLanguageFilterIfAvailable && $onlyInUserLanguage) {
            $userInfo = api_get_user_info(api_get_user_id());
            if (!empty($userInfo['language'])) {
                $languageId = (int) api_get_language_id($userInfo['language']);
                if ($languageId > 0) {
                    $specialCoursesQuery->andWhere('language_id = :languageId')->setParameter('languageId', $languageId);
                } else {
                    $specialCoursesQuery->andWhere('1 = 0');
                }
            }
        }

        $rs_special_course = $specialCoursesQuery->executeQuery();
        $number_of_courses = Database::num_rows($rs_special_course);
        $showCustomIcon = api_get_setting('course_images_in_courses_list');

        $courseList = [];
        if ($number_of_courses > 0) {
            while ($course = Database::fetch_array($rs_special_course)) {
                $course_info = api_get_course_info($course['code']);
                $courseId = $course['id'];
                if (Course::HIDDEN == $course_info['visibility']) {
                    continue;
                }

                $params = [];
                $params['c_id'] = $courseId;
                //Param (course_code) needed to get the student info in page "My courses"
                $params['course_code'] = $course['code'];
                $params['code'] = $course['code'];
                // Get notifications.
                $course_info['id_session'] = null;
                $courseUserInfo = self::getUserCourseInfo($user_id, $courseId);

                if (empty($courseUserInfo)) {
                    $course_info['status'] = STUDENT;
                } else {
                    $course_info['status'] = $courseUserInfo['status'];
                }

                $params['edit_actions'] = '';
                $params['document'] = '';
                if (api_is_platform_admin()) {
                    $params['edit_actions'] .= api_get_path(WEB_PATH).'course-settings/'.$courseId;
                    if ($load_dirs) {
                        $params['document'] = '<a id="document_preview_'.$courseId.'_0" class="document_preview btn btn--secondary-outline btn-sm" href="javascript:void(0);">'
                           .Display::getMdiIcon('folder-open-outline').'</a>';
                        $params['document'] .= Display::div('', ['id' => 'document_result_'.$courseId.'_0', 'class' => 'document_preview_container']);
                    }
                } else {
                    if (Course::CLOSED != $course_info['visibility'] && $load_dirs) {
                        $params['document'] = '<a id="document_preview_'.$courseId.'_0" class="document_preview btn btn--secondary-outline btn-sm" href="javascript:void(0);">'
                           .Display::getMdiIcon('folder-open-outline').'</a>';
                        $params['document'] .= Display::div('', ['id' => 'document_result_'.$courseId.'_0', 'class' => 'document_preview_container']);
                    }
                }

                $params['visibility'] = $course_info['visibility'];
                $params['status'] = $course_info['status'];
                $params['category'] = $course_info['categoryName'] ?? '';
                $params['category_code'] = $course_info['categoryCode'] ?? '';
                $params['icon'] = Display::getMdiIcon(
                    ObjectIcon::PIN,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_LARGE
                );

                if ('true' == api_get_setting('display_coursecode_in_courselist')) {
                    $params['code_course'] = '('.$course_info['visual_code'].')';
                }

                $params['title'] = $course_info['title'];
                $params['title_cut'] = $course_info['title'];
                $params['link'] = $course_info['course_public_url'].'?sid=0&autoreg=1';
                if ('true' === api_get_setting('display_teacher_in_courselist')) {
                    $params['teachers'] = self::getTeachersFromCourse(
                        $courseId,
                        true
                    );
                }

                $params['extrafields'] = CourseManager::getExtraFieldsToBePresented($course_info['real_id']);

                if ('true' === $showCustomIcon) {
                    $params['thumbnails'] = $course_info['course_image'];
                    $params['image'] = $course_info['course_image_large'];
                }

                $params['is_special_course'] = true;
                $courseList[] = $params;
            }
        }

        return $courseList;
    }

    /**
     * Get the course id based on the original id and field name in the extra fields.
     * Returns 0 if course was not found.
     *
     * @param string $value    Original course code
     * @param string $variable Original field name
     *
     * @return array
     */
    public static function getCourseInfoFromOriginalId($value, $variable)
    {
        $extraFieldValue = new ExtraFieldValue('course');
        $result = $extraFieldValue->get_item_id_from_field_variable_and_field_value(
            $variable,
            $value
        );

        if (!empty($result)) {
            return api_get_course_info_by_id($result['item_id']);
        }

        return [];
    }

    /**
     * Display code for one specific course a logged in user is subscribed to.
     * Shows a link to the course, what's new icons...
     *
     * $my_course['d'] - course directory
     * $my_course['i'] - course title
     * $my_course['c'] - visual course code
     * $my_course['k']  - system course code
     *
     * @param   array       Course details
     * @param   int     Session ID
     * @param   string      CSS class to apply to course entry
     * @param   bool     Whether the session is supposedly accessible now
     * (not in the case it has passed and is in invisible/unaccessible mode)
     * @param bool      Whether to show the document quick-loader or not
     *
     * @return string The HTML to be printed for the course entry
     *
     * @version 1.0.3
     *
     * @todo refactor into different functions for database calls | logic | display
     * @todo replace single-character $my_course['d'] indices
     * @todo move code for what's new icons to a separate function to clear things up
     * @todo add a parameter user_id so that it is possible to show the
     * courselist of other users (=generalisation).
     * This will prevent having to write a new function for this.
     */
    public static function get_logged_user_course_html(
        $course,
        $session_id = 0,
        $class = 'courses',
        $session_accessible = true,
        $load_dirs = false
    ) {
        $now = date('Y-m-d h:i:s');
        $user_id = api_get_user_id();
        $course_info = api_get_course_info_by_id($course['real_id']);
        $course_visibility = (int) $course_info['visibility'];
        $allowUnsubscribe = ('true' === api_get_setting('course.enable_unsubscribe_button_on_my_course_page'));

        if (Course::HIDDEN === $course_visibility) {
            return '';
        }

        $sessionInfo = [];
        if (!empty($session_id)) {
            $sessionInfo = api_get_session_info($session_id);
        }
        $userInCourseStatus = self::getUserInCourseStatus($user_id, $course_info['real_id']);
        $course_info['status'] = empty($session_id) ? $userInCourseStatus : STUDENT;
        $course_info['id_session'] = $session_id;

        $is_coach = api_is_coach($session_id, $course_info['real_id']);
        $isAdmin = api_is_platform_admin();

        // Display course entry.
        // Show a hyperlink to the course, unless the course is closed and user is not course admin.
        $session_url = '';
        $params = [];
        $params['icon'] = Display::getMdiIcon(
            ObjectIcon::SESSION,
            'ch-tool-icon',
            null,
            ICON_SIZE_LARGE
        );
        $params['real_id'] = $course_info['real_id'];
        $params['visibility'] = $course_info['visibility'];

        $sessionCourseAvailable = false;
        if ($session_accessible) {
            if (Course::CLOSED != $course_visibility ||
                COURSEMANAGER == $userInCourseStatus
            ) {
                if (empty($course_info['id_session'])) {
                    $course_info['id_session'] = 0;
                }

                $sessionCourseStatus = api_get_session_visibility($session_id, $course_info['real_id']);

                if (in_array(
                    $sessionCourseStatus,
                    [SESSION_VISIBLE_READ_ONLY, SESSION_VISIBLE, SESSION_AVAILABLE]
                )) {
                    $sessionCourseAvailable = true;
                }

                if (COURSEMANAGER === $userInCourseStatus || $sessionCourseAvailable) {
                    $session_url = $course_info['course_public_url'].'?sid='.$course_info['id_session'];
                    $session_title = '<a title="'.$course_info['name'].'" href="'.$session_url.'">'.
                        $course_info['name'].'</a>';
                } else {
                    $session_title = $course_info['name'];
                }
            } else {
                $session_title =
                    $course_info['name'].' '.
                    Display::tag('span', get_lang('(the course is currently closed)'), ['class' => 'item_closed']);
            }
        } else {
            $session_title = $course_info['name'];
        }

        $thumbnails = null;
        $image = null;
        $showCustomIcon = api_get_setting('course_images_in_courses_list');
        $iconName = basename($course_info['course_image']);

        if ('true' === $showCustomIcon && 'course.png' != $iconName) {
            $thumbnails = $course_info['course_image'];
            $image = $course_info['course_image_large'];
        } else {
            $image = Display::return_icon(
                'session_default.png',
                null,
                null,
                null,
                null,
                true
            );
        }
        $params['thumbnails'] = $thumbnails;
        $params['image'] = $image;
        $params['html_image'] = '';
        if (!empty($thumbnails)) {
            $params['html_image'] = Display::img($thumbnails, $course_info['name'], ['class' => 'img-responsive']);
        } else {
            $params['html_image'] = Display::getMdiIcon(
                ObjectIcon::SESSION,
                'ch-tool-icon img-responsive',
                null,
                ICON_SIZE_LARGE,
                $course_info['name']
            );
        }
        $params['link'] = $session_url;
        $entityManager = Database::getManager();
        /** @var SequenceResourceRepository $repo */
        $repo = $entityManager->getRepository(SequenceResource::class);

        $sequences = $repo->getRequirements($course_info['real_id'], SequenceResource::COURSE_TYPE);
        $sequenceList = $repo->checkRequirementsForUser(
            $sequences,
            SequenceResource::COURSE_TYPE,
            $user_id,
            $session_id
        );
        $completed = $repo->checkSequenceAreCompleted($sequenceList);
        //var_dump($course_info['real_id'], $completed);
        $params['completed'] = $completed;
        $params['requirements'] = '';

        if ($isAdmin ||
            COURSEMANAGER === $userInCourseStatus ||
            $is_coach ||
            (!empty($session_id) && SessionManager::sessionHasSessionAdmin((int) $session_id, (int) $user_id))
        ) {
            $params['completed'] = true;
            $params['requirements'] = '';
        } else {
            if ($sequences && false === $completed) {
                $hasRequirements = false;
                foreach ($sequences as $sequence) {
                    if (!empty($sequence['requirements'])) {
                        $hasRequirements = true;
                        break;
                    }
                }
                if ($hasRequirements) {
                    $params['requirements'] = CoursesAndSessionsCatalog::getRequirements(
                    $course_info['real_id'],
                    SequenceResource::COURSE_TYPE,
                    false,
                        false,
                        $session_id
                );
                }
            }
        }

        $params['title'] = $session_title;
        $params['name'] = $course_info['name'];
        $params['edit_actions'] = '';
        $params['document'] = '';
        $params['category'] = $course_info['categoryName'] ?? '';
        if (Course::CLOSED != $course_visibility &&
            false === $is_coach && $allowUnsubscribe && $course_info['unsubscribe']) {
            $params['unregister_button'] =
                CoursesAndSessionsCatalog::return_unregister_button(
                    ['code' => $course_info['code']],
                    Security::get_existing_token(),
                    '',
                    '',
                    $session_id
                );
        }

        if (Course::CLOSED != $course_visibility &&
            Course::HIDDEN != $course_visibility
        ) {
            if ($isAdmin) {
                $params['edit_actions'] .= api_get_path(WEB_PATH).'course-settings/'.$course_info['real_id'];
                if ($load_dirs) {
                    $params['document'] .= '<a
                        id="document_preview_'.$course_info['real_id'].'_'.$session_id.'"
                        class="document_preview btn btn--plain btn-sm"
                        href="javascript:void(0);">'.
                        Display::getMdiIcon('folder-open-outline').'</a>';
                    $params['document'] .= Display::div('', [
                        'id' => 'document_result_'.$course_info['real_id'].'_'.$session_id,
                        'class' => 'document_preview_container',
                    ]);
                }
            }
        }
        if ('true' === api_get_setting('display_teacher_in_courselist')) {
            $teacher_list = self::getTeachersFromCourse($course_info['real_id'], true);
            $course_coachs = self::get_coachs_from_course(
                $session_id,
                $course_info['real_id'],
                true
            );
            $params['teachers'] = $teacher_list;

            if ((STUDENT == $course_info['status'] && !empty($session_id)) ||
                ($is_coach && COURSEMANAGER != $course_info['status'])
            ) {
                $params['coaches'] = $course_coachs;
            }
        }
        $special = isset($course['special_course']) ? true : false;
        $params['title'] = $session_title;
        $params['special'] = $special;
        if ('true' === api_get_setting('display_coursecode_in_courselist')) {
            $params['visual_code'] = '('.$course_info['visual_code'].')';
        }
        $params['extra'] = '';
        $html = $params;

        $session_category_id = null;
        $active = false;
        if (!empty($session_id)) {
            $sessionCoachName = implode(
                ' - ',
                SessionManager::getGeneralCoachesNamesForSession($session_id)
            );

            $session_category_id = self::get_session_category_id_by_session_id($course_info['id_session']);

            if (
                '0000-00-00 00:00:00' === $sessionInfo['access_start_date'] ||
                empty($sessionInfo['access_start_date']) ||
                '0000-00-00' === $sessionInfo['access_start_date']
                ) {
                $sessionInfo['dates'] = '';
                if ('true' === api_get_setting('show_session_coach')) {
                    $sessionInfo['coach'] = get_lang('General tutor').': '.$sessionCoachName;
                }
                $active = true;
            } else {
                $sessionInfo['dates'] = ' - '.
                    get_lang('From').' '.$sessionInfo['access_start_date'].' '.
                    get_lang('To').' '.$sessionInfo['access_end_date'];
                if ('true' === api_get_setting('show_session_coach')) {
                    $sessionInfo['coach'] = get_lang('General tutor').': '.$sessionCoachName;
                }
                $date_start = $sessionInfo['access_start_date'];
                $date_end = $sessionInfo['access_end_date'];
                $active = !$date_end ? ($date_start <= $now) : ($date_start <= $now && $date_end >= $now);
            }
        }
        $user_course_category = '';
        if (isset($course_info['user_course_cat'])) {
            $user_course_category = $course_info['user_course_cat'];
        }
        $output = [
                $user_course_category,
                $html,
                $course_info['id_session'],
                $sessionInfo,
                'active' => $active,
                'session_category_id' => $session_category_id,
            ];

        if (SkillModel::isAllowed($user_id, false)) {
            $em = Database::getManager();
            $objUser = api_get_user_entity($user_id);
            $objCourse = api_get_course_entity($course['real_id']);
            $objSession = api_get_session_entity($session_id);
            $skill = $em->getRepository(\Chamilo\CoreBundle\Entity\Skill::class)->getLastByUser($objUser, $objCourse, $objSession);

            $output['skill'] = null;
            if ($skill) {
                $output['skill']['name'] = $skill->getTitle();
                $output['skill']['icon'] = $skill->getIcon();
            }
        }

        return $output;
    }

    /**
     * @param string $source_course_code
     * @param int    $source_session_id
     * @param string $destination_course_code
     * @param int    $destination_session_id
     * @param array  $params
     *
     * @return bool
     */
    public static function copy_course(
        $source_course_code,
        $source_session_id,
        $destination_course_code,
        $destination_session_id,
        $params = [],
        bool $withBaseContent = true,
        bool $copySessionContent = false
    ) {
        $courseInfo = api_get_course_info($source_course_code);

        if (empty($courseInfo)) {
            return false;
        }

        $source_session_id = (int) $source_session_id;
        $destination_session_id = (int) $destination_session_id;

        if (!is_array($params)) {
            $params = [];
        }

        // If there is no valid session on source or destination, session content copy does not make sense.
        if ($source_session_id <= 0 || $destination_session_id <= 0) {
            $copySessionContent = false;
        }

        try {
            // Copy base content (course-wide) into destination course base (session 0).
            if ($withBaseContent) {
                $cb = new CourseBuilder('', $courseInfo);

                // Build only base content snapshot (session 0).
                $baseCourse = $cb->build(0, $source_course_code, true);

                $baseRestorer = new CourseRestorer($baseCourse);
                $baseRestorer->copySessionContent = false;
                $baseRestorer->skip_content = $params;

                // Restore into destination base (session 0).
                $baseRestorer->restore(
                    $destination_course_code,
                    0,
                    true,
                    true
                );
            }

            // Copy session-specific content into destination session.
            if ($copySessionContent) {
                $cb = new CourseBuilder('', $courseInfo);

                // Build only session content snapshot (no base to avoid duplicates).
                $sessionCourse = $cb->build($source_session_id, $source_course_code, false);

                $sessionRestorer = new CourseRestorer($sessionCourse);
                $sessionRestorer->copySessionContent = true;
                $sessionRestorer->skip_content = $params;

                // Restore into destination session (no base).
                $sessionRestorer->restore(
                    $destination_course_code,
                    $destination_session_id,
                    true,
                    false
                );
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * A simpler version of the copy_course, the function creates an empty course with an autogenerated course code.
     *
     * @param string $new_title new course title
     * @param string source course code
     * @param int source session id
     * @param int destination session id
     * @param array $params
     * @param bool  $copySessionContent
     *
     * @return Course|null
     */
    public static function copy_course_simple(
        $new_title,
        $source_course_code,
        $source_session_id = 0,
        $destination_session_id = 0,
        $params = [],
        bool $copySessionContent = false
    ) {
        $source_course_info = api_get_course_info($source_course_code);
        if (!empty($source_course_info)) {
            $new_course_code = self::generate_nice_next_course_code($source_course_code);
            if ($new_course_code) {
                $newCourse = self::create_course(
                    $new_title,
                    $new_course_code,
                    false
                );
                if (null !== $newCourse) {
                    $result = self::copy_course(
                        $source_course_code,
                        $source_session_id,
                        $newCourse->getCode(),
                        $destination_session_id,
                        $params,
                        true,
                        $copySessionContent
                    );
                    if ($result) {
                        return $newCourse;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Creates a new course code based in a given code.
     *
     * @param string    wanted code
     * <code>    $wanted_code = 'curse' if there are in the DB codes like curse1 curse2 the function will return:
     * course3</code> if the course code doest not exist in the DB the same course code will be returned
     *
     * @return string wanted unused code
     */
    public static function generate_nice_next_course_code($wanted_code)
    {
        $course_code_ok = !self::course_code_exists($wanted_code);
        if (!$course_code_ok) {
            $wanted_code = self::generate_course_code($wanted_code);
            $table = Database::get_main_table(TABLE_MAIN_COURSE);
            $result = Database::getManager()->getConnection()->createQueryBuilder()
                ->select('count(id) as count')
                ->from($table)
                ->where('code LIKE :code')
                ->setParameter('code', $wanted_code.'%')
                ->executeQuery();
            if (Database::num_rows($result) > 0) {
                $row = Database::fetch_array($result);
                $count = $row['count'] + 1;
                $wanted_code = $wanted_code.'_'.$count;
                if (!self::course_code_exists($wanted_code)) {
                    return $wanted_code;
                }
            }

            return false;
        }

        return $wanted_code;
    }

    /**
     * Gets the status of the users agreement in a course course-session.
     *
     * @param int    $user_id
     * @param string $course_code
     * @param int    $session_id
     *
     * @return bool
     */
    public static function is_user_accepted_legal($user_id, $course_code, $session_id = 0)
    {
        $user_id = (int) $user_id;
        $session_id = (int) $session_id;
        $course_code = Database::escape_string($course_code);

        $courseInfo = api_get_course_info($course_code);
        $courseId = $courseInfo['real_id'];

        // Course legal
        $courseLegalConfigPath = api_get_path(SYS_PLUGIN_PATH).'CourseLegal/config.php';
        if (is_file($courseLegalConfigPath)) {
            require_once $courseLegalConfigPath;
        }

        $plugin = class_exists('CourseLegalPlugin') ? CourseLegalPlugin::create() : null;
        if ($plugin && $plugin->isEnabled()) {
            return $plugin->isUserAcceptedLegal($user_id, $course_code, $session_id);
        }

        if (empty($session_id)) {
            $table = Database::get_main_table(TABLE_MAIN_COURSE_USER);
            $result = Database::getManager()->getConnection()->createQueryBuilder()
                ->select('legal_agreement')
                ->from($table)
                ->where('user_id = :userId')
                ->andWhere('c_id = :courseId')
                ->setParameter('userId', $user_id)
                ->setParameter('courseId', (int) $courseId)
                ->executeQuery();
            if (Database::num_rows($result) > 0) {
                $result = Database::fetch_array($result);
                if (1 == $result['legal_agreement']) {
                    return true;
                }
            }

            return false;
        } else {
            $table = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
            $result = Database::getManager()->getConnection()->createQueryBuilder()
                ->select('legal_agreement')
                ->from($table)
                ->where('user_id = :userId')
                ->andWhere('c_id = :courseId')
                ->andWhere('session_id = :sessionId')
                ->setParameter('userId', $user_id)
                ->setParameter('courseId', (int) $courseId)
                ->setParameter('sessionId', $session_id)
                ->executeQuery();
            if (Database::num_rows($result) > 0) {
                $result = Database::fetch_array($result);
                if (1 == $result['legal_agreement']) {
                    return true;
                }
            }

            return false;
        }
    }

    /**
     * Saves the user-course legal agreement.
     *
     * @param   int user id
     * @param   string course code
     * @param   int session id
     *
     * @return bool
     */
    public static function save_user_legal($user_id, $courseInfo, $session_id = 0)
    {
        if (empty($courseInfo)) {
            return false;
        }
        $course_code = $courseInfo['code'];

        // Course plugin legal
        $courseLegalConfigPath = api_get_path(SYS_PLUGIN_PATH).'CourseLegal/config.php';
        if (is_file($courseLegalConfigPath)) {
            require_once $courseLegalConfigPath;
        }

        $plugin = class_exists('CourseLegalPlugin') ? CourseLegalPlugin::create() : null;
        if ($plugin && $plugin->isEnabled()) {
            return $plugin->saveUserLegal($user_id, $course_code, $session_id);
        }

        $user_id = (int) $user_id;
        $session_id = (int) $session_id;
        $courseId = $courseInfo['real_id'];

        if (empty($session_id)) {
            $table = Database::get_main_table(TABLE_MAIN_COURSE_USER);
            Database::getManager()->getConnection()->createQueryBuilder()
                ->update($table)
                ->set('legal_agreement', '1')
                ->where('user_id = :userId')
                ->andWhere('c_id = :courseId')
                ->setParameter('userId', $user_id)
                ->setParameter('courseId', (int) $courseId)
                ->executeStatement();
        } else {
            $table = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
            Database::getManager()->getConnection()->createQueryBuilder()
                ->update($table)
                ->set('legal_agreement', '1')
                ->where('user_id = :userId')
                ->andWhere('c_id = :courseId')
                ->andWhere('session_id = :sessionId')
                ->setParameter('userId', $user_id)
                ->setParameter('courseId', (int) $courseId)
                ->setParameter('sessionId', $session_id)
                ->executeStatement();
        }

        return true;
    }

    /**
     * @param int $user_id
     * @param int $course_id
     * @param int $session_id
     * @param int $url_id
     *
     * @return bool
     */
    public static function get_user_course_vote($user_id, $course_id, $session_id = 0, $url_id = 0)
    {
        $table_user_course_vote = Database::get_main_table(TABLE_MAIN_USER_REL_COURSE_VOTE);
        $session_id = !isset($session_id) ? api_get_session_id() : intval($session_id);
        $url_id = empty($url_id) ? api_get_current_access_url_id() : intval($url_id);
        $user_id = intval($user_id);

        if (empty($user_id)) {
            return false;
        }

        // Votes outside a session are stored with a NULL session_id (see add_course_vote()).
        if (empty($session_id)) {
            $where = ['user_id = ? AND c_id = ? AND session_id IS NULL AND url_id = ?' => [$user_id, $course_id, $url_id]];
        } else {
            $where = ['user_id = ? AND c_id = ? AND session_id = ? AND url_id = ?' => [$user_id, $course_id, $session_id, $url_id]];
        }

        $result = Database::select(
            'vote',
            $table_user_course_vote,
            ['where' => $where],
            'first'
        );
        if (!empty($result)) {
            return $result['vote'];
        }

        return false;
    }

    /**
     * Gets the course ranking based on user votes.
     */
    public static function get_course_ranking(
        int $courseId,
        int $sessionId = 0,
        int $urlId = 0
    ): array
    {
        $tableUserCourseVote = Database::get_main_table(TABLE_MAIN_USER_REL_COURSE_VOTE);

        if (empty($courseId)) {
            return [];
        }

        $sessionId = empty($sessionId) ? api_get_session_id() : $sessionId;
        $urlId = empty($urlId) ? api_get_current_access_url_id() : $urlId;

        $result = Database::select(
            'COUNT(DISTINCT user_id) AS users, SUM(vote) AS totalScore',
            $tableUserCourseVote,
            ['where' => ['c_id = ?' => $courseId]],
            'first'
        );

        $usersWhoVoted = $result ? (int) $result['users'] : 0;
        $totalScore = $result ? (int) $result['totalScore'] : 0;

        $pointAverageInPercentage = $usersWhoVoted > 0 ? round(($totalScore / $usersWhoVoted) * 100 / 5, 2) : 0;
        $pointAverageInStar = $usersWhoVoted > 0 ? round($totalScore / $usersWhoVoted, 1) : 0;

        $userVote = !api_is_anonymous() && self::get_user_course_vote(api_get_user_id(), $courseId, $sessionId, $urlId);

        return [
            'c_id' => $courseId,
            'users' => $usersWhoVoted,
            'total_score' => $totalScore,
            'point_average' => $pointAverageInPercentage,
            'point_average_star' => $pointAverageInStar,
            'user_vote' => $userVote,
        ];
    }

    /**
     * Updates the course ranking (popularity) based on unique user votes.
     */
    public static function update_course_ranking($courseId = 0): void
    {
        $tableUserCourseVote = Database::get_main_table(TABLE_MAIN_USER_REL_COURSE_VOTE);
        $tableCourse = Database::get_main_table(TABLE_MAIN_COURSE);

        $courseId = intval($courseId);
        if (empty($courseId)) {
            return;
        }

        $result = Database::select(
            'COUNT(DISTINCT user_id) AS popularity',
            $tableUserCourseVote,
            ['where' => ['c_id = ?' => $courseId]],
            'first'
        );

        $popularity = $result ? (int) $result['popularity'] : 0;

        Database::update(
            $tableCourse,
            ['popularity' => $popularity],
            ['id = ?' => $courseId]
        );
    }

    /**
     * Add or update user vote for a course and update course ranking.
     */
    public static function add_course_vote(
        int $userId,
        int $vote,
        int $courseId,
        int $sessionId = 0,
        int $urlId = 0
    ): false|string
    {
        $tableUserCourseVote = Database::get_main_table(TABLE_MAIN_USER_REL_COURSE_VOTE);

        if (empty($courseId) || empty($userId) || !in_array($vote, [1, 2, 3, 4, 5])) {
            return false;
        }

        $sessionId = empty($sessionId) ? api_get_session_id() : $sessionId;
        $urlId = empty($urlId) ? api_get_current_access_url_id() : $urlId;

        // The session foreign key rejects 0: no session is stored as NULL.
        $sessionId = empty($sessionId) ? null : $sessionId;

        $params = [
            'user_id' => $userId,
            'c_id' => $courseId,
            'session_id' => $sessionId,
            'url_id' => $urlId,
            'vote' => $vote,
        ];

        $actionDone = 'nothing';

        $existingVote = Database::select(
            'id',
            $tableUserCourseVote,
            ['where' => ['user_id = ? AND c_id = ?' => [$userId, $courseId]]],
            'first'
        );

        if (empty($existingVote)) {
            Database::insert($tableUserCourseVote, $params);
            $actionDone = 'added';
        } else {
            Database::update(
                $tableUserCourseVote,
                ['vote' => $vote, 'session_id' => $sessionId, 'url_id' => $urlId],
                ['id = ?' => $existingVote['id']]
            );
            $actionDone = 'updated';
        }

        self::update_course_ranking($courseId);

        return $actionDone;
    }

    /**
     * Remove all votes for a course and update ranking.
     */
    public static function remove_course_ranking(int $courseId): void
    {
        $tableUserCourseVote = Database::get_main_table(TABLE_MAIN_USER_REL_COURSE_VOTE);

        if (empty($courseId)) {
            return;
        }

        Database::delete($tableUserCourseVote, ['c_id = ?' => $courseId]);

        self::update_course_ranking($courseId);
    }

    /**
     * Returns an array with the hottest courses.
     *
     * @param int $days  number of days
     * @param int $limit number of hottest courses
     *
     * @return array
     */
    public static function return_hot_courses($days = 30, $limit = 6)
    {
        if (api_is_invitee()) {
            return [];
        }

        $limit = (int) $limit;
        $userId = api_get_user_id();

        // Getting my courses
        $my_course_list = self::get_courses_list_by_user_id($userId);

        $codeList = [];
        foreach ($my_course_list as $course) {
            $codeList[$course['real_id']] = $course['real_id'];
        }

        if (api_is_drh()) {
            $courses = self::get_courses_followed_by_drh($userId);
            foreach ($courses as $course) {
                $codeList[$course['real_id']] = $course['real_id'];
            }
        }

        $table_course_access = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $table_course = Database::get_main_table(TABLE_MAIN_COURSE);
        $table_course_url = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
        $urlId = api_get_current_access_url_id();
        //$table_course_access table uses the now() and interval ...
        $now = api_get_utc_datetime();
        // The start of the window is computed here (UTC, like $now) instead of with the MySQL-only DATE_SUB().
        $since = (new DateTime($now, new DateTimeZone('UTC')))
            ->modify('-'.(int) $days.' days')
            ->format('Y-m-d H:i:s');
        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('COUNT(course_access_id) AS course_count', 'a.c_id', 'visibility')
            ->from($table_course, 'c')
            ->innerJoin('c', $table_course_access, 'a', 'c.id = a.c_id')
            ->innerJoin('c', $table_course_url, 'u', 'u.c_id = c.id')
            ->where('u.access_url_id = :urlId')
            ->andWhere('login_course_date <= :now')
            ->andWhere('login_course_date > :since')
            ->andWhere('visibility <> :closed')
            ->andWhere('visibility <> :hidden')
            ->groupBy('a.c_id')
            ->addGroupBy('visibility')
            ->orderBy('COUNT(course_access_id)', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('urlId', (int) $urlId)
            ->setParameter('now', (string) $now)
            ->setParameter('since', $since)
            ->setParameter('closed', Course::CLOSED)
            ->setParameter('hidden', Course::HIDDEN)
            ->executeQuery();
        $courses = [];
        if (Database::num_rows($result)) {
            $courses = Database::store_result($result, 'ASSOC');
            $courses = self::processHotCourseItem($courses, $codeList);
        }

        return $courses;
    }

    /**
     * @param array $courses
     * @param array $codeList
     *
     * @return mixed
     */
    public static function processHotCourseItem($courses, $codeList = [])
    {
        $hotCourses = [];
        $ajax_url = api_get_path(WEB_AJAX_PATH).'course.ajax.php?a=add_course_vote';
        $stok = Security::get_existing_token();
        $user_id = api_get_user_id();

        foreach ($courses as $courseId) {
            $course_info = api_get_course_info_by_id($courseId['c_id']);
            $courseCode = $course_info['code'];
            $categoryCode = !empty($course_info['categoryCode']) ? $course_info['categoryCode'] : "";
            $my_course = $course_info;
            $my_course['go_to_course_button'] = '';
            $my_course['register_button'] = '';

            $access_link = self::get_access_link_by_user(
                $user_id,
                $course_info,
                $codeList
            );

            $userRegisteredInCourse = self::is_user_subscribed_in_course($user_id, $course_info['code']);
            $userRegisteredInCourseAsTeacher = self::isCourseTeacher($user_id, $courseId['c_id']);
            $userRegistered = $userRegisteredInCourse && $userRegisteredInCourseAsTeacher;
            $my_course['is_course_student'] = $userRegisteredInCourse;
            $my_course['is_course_teacher'] = $userRegisteredInCourseAsTeacher;
            $my_course['is_registered'] = $userRegistered;
            $my_course['title_cut'] = cut($course_info['title'], 45);

            // Course visibility
            if ($access_link && in_array('register', $access_link)) {
                $my_course['register_button'] = Display::url(
                    get_lang('Subscribe').' '.
                    Display::getMdiIcon('login'),
                    api_get_path(WEB_COURSE_PATH).$course_info['path'].
                     '/index.php?action=subscribe&sec_token='.$stok,
                    [
                        'class' => 'btn btn--success btn-sm',
                        'title' => get_lang('Subscribe'),
                        'aria-label' => get_lang('Subscribe'),
                    ]
                );
            }

            if ($access_link && in_array('enter', $access_link) ||
                Course::OPEN_WORLD == $course_info['visibility']
            ) {
                $my_course['go_to_course_button'] = Display::url(
                    get_lang('Go to the course').' '.
                    Display::getMdiIcon('share'),
                    api_get_path(WEB_COURSE_PATH).$course_info['path'].'/index.php',
                    [
                        'class' => 'btn btn--plain btn-sm',
                        'title' => get_lang('Go to the course'),
                        'aria-label' => get_lang('Go to the course'),
                    ]
                );
            }

            if ($access_link && in_array('unsubscribe', $access_link)) {
                $my_course['unsubscribe_button'] = Display::url(
                    get_lang('Unsubscribe').' '.
                    Display::getMdiIcon('logout'),
                    api_get_path(WEB_CODE_PATH).'auth/courses.php?action=unsubscribe&unsubscribe='.$courseCode
                    .'&sec_token='.$stok.'&category_code='.$categoryCode,
                    [
                        'class' => 'btn btn--danger btn-sm',
                        'title' => get_lang('Unsubscribe'),
                        'aria-label' => get_lang('Unsubscribe'),
                    ]
                );
            }

            // start buycourse validation
            // display the course price and buy button if the BuyCourses plugin is enabled and this course is configured
            $plugin = BuyCoursesPlugin::create();
            $isThisCourseInSale = $plugin->buyCoursesForGridCatalogValidator(
                $course_info['real_id'],
                BuyCoursesPlugin::PRODUCT_TYPE_COURSE
            );
            if ($isThisCourseInSale) {
                // set the price label
                $my_course['price'] = $isThisCourseInSale['html'];
                // set the Buy button instead register.
                if ($isThisCourseInSale['verificator'] && !empty($my_course['register_button'])) {
                    $my_course['register_button'] = $plugin->returnBuyCourseButton(
                        $course_info['real_id'],
                        BuyCoursesPlugin::PRODUCT_TYPE_COURSE
                    );
                }
            }
            // end buycourse validation

            // Description
            $my_course['description_button'] = self::returnDescriptionButton($course_info);
            $my_course['teachers'] = self::getTeachersFromCourse($course_info['real_id'], true);
            $point_info = self::get_course_ranking($course_info['real_id'], 0);
            $my_course['rating_html'] = '';
            if (('false' === api_get_setting('course.hide_course_rating'))) {
                $my_course['rating_html'] = Display::return_rating_system(
                    'star_'.$course_info['real_id'],
                    $ajax_url.'&course_id='.$course_info['real_id'],
                    $point_info
                );
            }
            $hotCourses[] = $my_course;
        }

        return $hotCourses;
    }

    /**
     * Get courses count.
     *
     * @param int $access_url_id Access URL ID (optional)
     * @param int $visibility
     *
     * @return int Number of courses
     */
    public static function count_courses($access_url_id = null, $visibility = null)
    {
        $table_course = Database::get_main_table(TABLE_MAIN_COURSE);
        $table_course_rel_access_url = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from($table_course, 'c');
        if (!empty($access_url_id) && $access_url_id == intval($access_url_id)) {
            $qb->innerJoin('c', $table_course_rel_access_url, 'u', 'c.id = u.c_id')
                ->where('u.access_url_id = :urlId')
                ->setParameter('urlId', (int) $access_url_id);
            if (null !== $visibility && '' !== $visibility) {
                $qb->andWhere('c.visibility = :visibility')->setParameter('visibility', (int) $visibility);
            }
        } else {
            $qb->where('c.deleted_at IS NULL');
            if (null !== $visibility && '' !== $visibility) {
                $qb->andWhere('c.visibility = :visibility')->setParameter('visibility', (int) $visibility);
            }
        }

        return $qb->executeQuery()->fetchOne();
    }

    /**
     * Get active courses count.
     * Active = all courses except the ones with hidden visibility.
     *
     * @param int $urlId Access URL ID (optional)
     *
     * @return int Number of courses
     */
    public static function countActiveCourses($urlId = null)
    {
        $table_course = Database::get_main_table(TABLE_MAIN_COURSE);
        $table_course_rel_access_url = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from($table_course, 'c')
            ->where('c.visibility <> :hidden')
            ->setParameter('hidden', Course::HIDDEN);
        if (!empty($urlId)) {
            $qb->innerJoin('c', $table_course_rel_access_url, 'u', 'c.id = u.c_id')
                ->andWhere('u.access_url_id = :urlId')
                ->setParameter('urlId', (int) $urlId);
        } else {
            $qb->andWhere('c.deleted_at IS NULL');
        }

        return $qb->executeQuery()->fetchOne();
    }

    /**
     * Returns the SQL conditions to filter course only visible by the user in the catalogue.
     * SQL text version, kept only for the raw queries of CoursesAndSessionsCatalog that still concatenate SQL;
     * use applyCourseVisibilityCondition() otherwise.
     *
     * @param string $courseTableAlias Alias of the course table
     * @param bool   $hideClosed       Whether to hide closed and hidden courses
     * @param bool   $checkHidePrivate
     *
     * @return string SQL conditions
     */
    public static function getCourseVisibilitySQLCondition($courseTableAlias, $hideClosed = false, $checkHidePrivate = true)
    {
        $visibilityCondition = '';
        if ($checkHidePrivate) {
            $hidePrivateSetting = api_get_setting('catalog.course_catalog_hide_private');
            if ('true' === $hidePrivateSetting) {
                $visibilityCondition .= " AND $courseTableAlias.visibility <> ".Course::REGISTERED;
            }
        }
        if ($hideClosed) {
            $visibilityCondition .= " AND $courseTableAlias.visibility NOT IN (".Course::CLOSED.','.Course::HIDDEN.')';
        }

        // Check if course have users allowed to see it in the catalogue, then show only if current user is allowed to see it
        $currentUserId = api_get_user_id();
        $restrictedCourses = self::getCatalogCourseList(true);
        $allowedCoursesToCurrentUser = self::getCatalogCourseList(true, $currentUserId);
        if (!empty($restrictedCourses)) {
            $visibilityCondition .= ' AND ('.$courseTableAlias.'.code NOT IN ("'.implode('","', $restrictedCourses).'")';
            $visibilityCondition .= ' OR '.$courseTableAlias.'.code IN ("'.implode('","', $allowedCoursesToCurrentUser).'"))';
        }

        // Check if course have users denied to see it in the catalogue, then show only if current user is not denied to see it
        $restrictedCourses = self::getCatalogCourseList(false);
        $notAllowedCoursesToCurrentUser = self::getCatalogCourseList(false, $currentUserId);
        if (!empty($restrictedCourses)) {
            $visibilityCondition .= ' AND ('.$courseTableAlias.'.code NOT IN ("'.implode('","', $restrictedCourses).'")';
            $visibilityCondition .= ' OR '.$courseTableAlias.'.code NOT IN ("'.implode('","', $notAllowedCoursesToCurrentUser).'"))';
        }

        return $visibilityCondition;
    }

    /**
     * Applies to a DBAL query builder the conditions that keep only the courses visible to the current user in the
     * catalogue (see getCourseVisibilitySQLCondition()), with bound parameters.
     *
     * @param string $courseTableAlias Alias of the course table in the query
     */
    public static function applyCourseVisibilityCondition(
        QueryBuilder $qb,
        string $courseTableAlias,
        bool $hideClosed = false,
        bool $checkHidePrivate = true
    ): void {
        if ($checkHidePrivate && 'true' === api_get_setting('catalog.course_catalog_hide_private')) {
            $qb->andWhere($courseTableAlias.'.visibility <> :catalogRegistered')
                ->setParameter('catalogRegistered', Course::REGISTERED);
        }
        if ($hideClosed) {
            $qb->andWhere($courseTableAlias.'.visibility NOT IN (:catalogClosedOrHidden)')
                ->setParameter('catalogClosedOrHidden', [Course::CLOSED, Course::HIDDEN], ArrayParameterType::INTEGER);
        }

        // Courses with users allowed to see them: only those users see them. An empty list is bound as [''] (no
        // course has an empty code), which is what the former string condition produced.
        $currentUserId = api_get_user_id();
        $restrictedCourses = self::getCatalogCourseList(true);
        if (!empty($restrictedCourses)) {
            $allowedCoursesToCurrentUser = self::getCatalogCourseList(true, $currentUserId);
            $qb->andWhere('('.$courseTableAlias.'.code NOT IN (:catalogRestricted) OR '.$courseTableAlias.'.code IN (:catalogAllowed))')
                ->setParameter('catalogRestricted', $restrictedCourses, ArrayParameterType::STRING)
                ->setParameter('catalogAllowed', $allowedCoursesToCurrentUser ?: [''], ArrayParameterType::STRING);
        }

        // Courses with users denied to see them: hidden for those users only
        $deniedCourses = self::getCatalogCourseList(false);
        if (!empty($deniedCourses)) {
            $notAllowedCoursesToCurrentUser = self::getCatalogCourseList(false, $currentUserId);
            $qb->andWhere('('.$courseTableAlias.'.code NOT IN (:catalogDenied) OR '.$courseTableAlias.'.code NOT IN (:catalogDeniedToUser))')
                ->setParameter('catalogDenied', $deniedCourses, ArrayParameterType::STRING)
                ->setParameter('catalogDeniedToUser', $notAllowedCoursesToCurrentUser ?: [''], ArrayParameterType::STRING);
        }
    }

    /**
     * Validates a submitted course registration password.
     *
     * Current Chamilo 2 course settings persist the value as entered, while
     * upgraded courses can still contain the historical SHA-1 representation.
     */
    public static function verifyRegistrationCode(string $submittedCode, ?string $storedCode): bool
    {
        $storedCode = (string) $storedCode;

        if ('' === $submittedCode || '' === $storedCode) {
            return false;
        }

        if (hash_equals($storedCode, $submittedCode)) {
            return true;
        }

        return 1 === preg_match('/^[a-f0-9]{40}$/i', $storedCode)
            && hash_equals(strtolower($storedCode), sha1($submittedCode));
    }

    /**
     * Return a link to go to the course, validating the visibility of the
     * course and the user status.
     *
     * @param int $uid User ID
     * @param array Course details array
     * @param array  List of courses to which the user is subscribed (if not provided, will be generated)
     *
     * @return mixed 'enter' for a link to go to the course or 'register' for a link to subscribe, or false if no access
     */
    public static function get_access_link_by_user($uid, $course, $user_courses = [])
    {
        if (empty($uid) || empty($course)) {
            return false;
        }

        if (empty($user_courses)) {
            // get the array of courses to which the user is subscribed
            $user_courses = self::get_courses_list_by_user_id($uid);
            foreach ($user_courses as $k => $v) {
                $user_courses[$k] = $v['real_id'];
            }
        }

        if (!isset($course['real_id']) && empty($course['real_id'])) {
            $course = api_get_course_info($course['code']);
        }

        if (Course::HIDDEN == $course['visibility']) {
            return [];
        }

        $is_admin = api_is_platform_admin_by_id($uid);
        $options = [];
        // Register button
        if (!api_is_anonymous($uid) &&
            (
            (Course::OPEN_WORLD == $course['visibility'] || Course::OPEN_PLATFORM == $course['visibility'])
                //$course['visibility'] == Course::REGISTERED && $course['subscribe'] == SUBSCRIBE_ALLOWED
            ) &&
            SUBSCRIBE_ALLOWED == $course['subscribe'] &&
            (!in_array($course['real_id'], $user_courses) || empty($user_courses))
        ) {
            $options[] = 'register';
        }

        $isLogin = !api_is_anonymous();

        // Go To Course button (only if admin, if course public or if student already subscribed)
        if ($is_admin ||
            Course::OPEN_WORLD == $course['visibility'] && empty($course['registration_code']) ||
            ($isLogin && Course::OPEN_PLATFORM == $course['visibility'] && empty($course['registration_code'])) ||
            (in_array($course['real_id'], $user_courses) && Course::CLOSED != $course['visibility'])
        ) {
            $options[] = 'enter';
        }

        if ($is_admin ||
            Course::OPEN_WORLD == $course['visibility'] && empty($course['registration_code']) ||
            ($isLogin && Course::OPEN_PLATFORM == $course['visibility'] && empty($course['registration_code'])) ||
            (in_array($course['real_id'], $user_courses) && Course::CLOSED != $course['visibility'])
        ) {
            $options[] = 'enter';
        }

        if (Course::HIDDEN != $course['visibility'] &&
            empty($course['registration_code']) &&
            UNSUBSCRIBE_ALLOWED == $course['unsubscribe'] &&
            $isLogin &&
            in_array($course['real_id'], $user_courses)
        ) {
            $options[] = 'unsubscribe';
        }

        return $options;
    }

    /**
     * @param array          $courseInfo
     * @param array          $teachers
     * @param bool           $deleteTeachersNotInList
     * @param bool           $editTeacherInSessions
     * @param bool           $deleteSessionTeacherNotInList
     * @param array          $teacherBackup
     * @param Monolog\Logger $logger
     *
     * @return false|null
     */
    public static function updateTeachers(
        $courseInfo,
        $teachers,
        $deleteTeachersNotInList = true,
        $editTeacherInSessions = false,
        $deleteSessionTeacherNotInList = false,
        $teacherBackup = [],
        $logger = null
    ) {
        if (!is_array($teachers)) {
            $teachers = [$teachers];
        }

        if (empty($courseInfo) || !isset($courseInfo['real_id'])) {
            return false;
        }

        $teachers = array_filter($teachers);
        $courseId = $courseInfo['real_id'];
        $course_code = $courseInfo['code'];

        $course_user_table = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $alreadyAddedTeachers = self::get_teacher_list_from_course_code($course_code);

        $connection = Database::getManager()->getConnection();
        $courseId = (int) $courseId;

        if ($deleteTeachersNotInList) {
            // Delete only teacher relations that doesn't match the selected teachers
            $restrictToTeachersNotInList = static function (QueryBuilder $query) use ($courseId, $teachers): QueryBuilder {
                $query->where('c_id = :courseId')
                    ->andWhere('status = 1')
                    ->andWhere('relation_type = 0')
                    ->setParameter('courseId', $courseId);
                if (count($teachers) > 0) {
                    $query->andWhere('user_id NOT IN (:keptUserIds)')
                        ->setParameter('keptUserIds', array_map('intval', array_values($teachers)), ArrayParameterType::INTEGER);
                }

                return $query;
            };

            // Recover user categories
            $teachersToDelete = $restrictToTeachersNotInList(
                $connection->createQueryBuilder()->select('*')->from($course_user_table)
            )->executeQuery()->fetchAllAssociative();
            foreach ($teachersToDelete as $data) {
                $userId = $data['user_id'];
                $teacherBackup[$userId][$course_code] = $data;
            }

            $restrictToTeachersNotInList(
                $connection->createQueryBuilder()->delete($course_user_table)
            )->executeStatement();
        }

        if (count($teachers) > 0) {
            foreach ($teachers as $userId) {
                $userId = intval($userId);
                // We check if the teacher is already subscribed in this course
                $alreadySubscribed = $connection->createQueryBuilder()
                    ->select('1')
                    ->from($course_user_table)
                    ->where('user_id = :userId')
                    ->andWhere('c_id = :courseId')
                    ->setParameter('userId', $userId)
                    ->setParameter('courseId', $courseId)
                    ->executeQuery()
                    ->fetchOne();
                if (false !== $alreadySubscribed) {
                    $connection->createQueryBuilder()
                        ->update($course_user_table)
                        ->set('status', '1')
                        ->where('c_id = :courseId')
                        ->andWhere('user_id = :userId')
                        ->setParameter('courseId', $courseId)
                        ->setParameter('userId', $userId)
                        ->executeStatement();
                } else {
                    $userCourseCategory = 0;
                    if (isset($teacherBackup[$userId]) &&
                        isset($teacherBackup[$userId][$course_code])
                    ) {
                        $courseUserData = $teacherBackup[$userId][$course_code];
                        $userCourseCategory = (int) $courseUserData['user_course_cat'];
                        if ($logger) {
                            $logger->debug("Recovering user_course_cat: $userCourseCategory");
                        }
                    }

                    $connection->createQueryBuilder()
                        ->insert($course_user_table)
                        ->values([
                            'c_id' => ':courseId',
                            'user_id' => ':userId',
                            'status' => '1',
                            'is_tutor' => '0',
                            'sort' => '0',
                            'relation_type' => '0',
                            'user_course_cat' => ':userCourseCategory',
                            'progress' => '0',
                        ])
                        ->setParameter('courseId', $courseId)
                        ->setParameter('userId', $userId)
                        ->setParameter('userCourseCategory', $userCourseCategory)
                        ->executeStatement();
                }
            }
        }

        if ($editTeacherInSessions) {
            $sessions = SessionManager::get_session_by_course($courseId);
            if (!empty($sessions)) {
                if ($logger) {
                    $logger->debug("Edit teachers in sessions");
                }
                foreach ($sessions as $session) {
                    $sessionId = $session['id'];
                    // Remove old and add new
                    if ($deleteSessionTeacherNotInList) {
                        foreach ($teachers as $userId) {
                            if ($logger) {
                                $logger->debug("Set tutor #$userId in session #$sessionId of course #$courseId ");
                            }
                            SessionManager::set_coach_to_course_session(
                                $userId,
                                $sessionId,
                                $courseId
                            );
                        }

                        $teachersToDelete = [];
                        if (!empty($alreadyAddedTeachers)) {
                            $teachersToDelete = array_diff(array_keys($alreadyAddedTeachers), $teachers);
                        }

                        if (!empty($teachersToDelete)) {
                            foreach ($teachersToDelete as $userId) {
                                if ($logger) {
                                    $logger->debug("Delete tutor #$userId in session #$sessionId of course #$courseId ");
                                }
                                SessionManager::set_coach_to_course_session(
                                    $userId,
                                    $sessionId,
                                    $courseId,
                                    true
                                );
                            }
                        }
                    } else {
                        // Add new teachers only
                        foreach ($teachers as $userId) {
                            if ($logger) {
                                $logger->debug("Add tutor #$userId in session #$sessionId of course #$courseId ");
                            }
                            SessionManager::set_coach_to_course_session(
                                $userId,
                                $sessionId,
                                $courseId
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * Course available settings variables see c_course_setting table.
     *
     * @return array
     */
    public static function getCourseSettingVariables(AppPlugin $appPlugin = null)
    {
        $pluginCourseSettings = [];
        if ($appPlugin) {
            $pluginCourseSettings = $appPlugin->getAllPluginCourseSettings();
        }
        $courseSettings = [
            // Get allow_learning_path_theme from table
            'allow_learning_path_theme',
            // Get allow_open_chat_window from table
            'allow_open_chat_window',
            'allow_public_certificates',
            // Get allow_user_edit_agenda from table
            'allow_user_edit_agenda',
            // Get allow_user_edit_announcement from table
            'allow_user_edit_announcement',
            // Get allow_user_image_forum from table
            'allow_user_image_forum',
            //Get allow show user list
            'allow_user_view_user_list',
            // Get course_theme from table
            'course_theme',
            //Get allow show user list
            'display_info_advance_inside_homecourse',
            'introduction_position',
            'document_default_visibility_on_creation',
            'exercise_default_visibility_on_creation',
            'lp_default_visibility_on_creation',
            // Get send_mail_setting (work)from table
            'email_alert_manager_on_new_doc',
            // Get send_mail_setting (work)from table
            'email_alert_manager_on_new_quiz',
            // Get send_mail_setting (dropbox) from table
            'email_alert_on_new_doc_dropbox',
            'email_alert_students_on_new_homework',
            // Get send_mail_setting (auth)from table
            'email_alert_to_teacher_on_new_user_in_course',
            'email_alert_student_on_manual_subscription',
            'enable_lp_auto_launch',
            'enable_exercise_auto_launch',
            'enable_document_auto_launch',
            'pdf_export_watermark_text',
            'show_system_folders',
            'exercise_invisible_in_session',
            'enable_forum_auto_launch',
            'show_course_in_user_language',
            'email_to_teachers_on_new_work_feedback',
            'student_delete_own_publication',
            'student_validate_own_attendance',
            'hide_forum_notifications',
            'quiz_question_limit_per_day',
            'subscribe_users_to_forum_notifications',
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
        ];

        $courseModels = ExerciseLib::getScoreModels();
        if (!empty($courseModels)) {
            $courseSettings[] = 'score_model_id';
        }

        $allowLPReturnLink = api_get_setting('lp.allow_lp_return_link');
        if ('true' === $allowLPReturnLink) {
            $courseSettings[] = 'lp_return_link';
        }

        if (!empty($pluginCourseSettings)) {
            $courseSettings = array_merge(
                $courseSettings,
                $pluginCourseSettings
            );
        }

        return $courseSettings;
    }

    /**
     * @param string       $variable
     * @param string|array $value
     * @param int          $courseId
     *
     * @return bool
     */
    public static function saveCourseConfigurationSetting($variable, $value, $courseId, AppPlugin $appPlugin = null)
    {
        $settingList = self::getCourseSettingVariables($appPlugin);

        $policyManager = \Chamilo\CoreBundle\Framework\Container::$container->get(
            \Chamilo\CoreBundle\Settings\CourseSettingPolicyManager::class
        );
        if (!$policyManager->isEditable((string) $variable)) {
            return false;
        }

        if (!in_array($variable, $settingList)) {
            return false;
        }

        $courseSettingTable = Database::get_course_table(TABLE_COURSE_SETTING);

        if (is_array($value)) {
            $value = implode(',', $value);
        }

        $settingFromDatabase = self::getCourseSetting($variable, $courseId);

        if (!empty($settingFromDatabase)) {
            // Update
            Database::update(
                $courseSettingTable,
                ['value' => $value],
                ['variable = ? AND c_id = ?' => [$variable, $courseId]]
            );

            /*if ($settingFromDatabase['value'] != $value) {
                Event::addEvent(
                    LOG_COURSE_SETTINGS_CHANGED,
                    $variable,
                    $settingFromDatabase['value']." -> $value"
                );
            }*/
        } else {
            // Create
            Database::insert(
                $courseSettingTable,
                [
                    'title' => $variable,
                    'value' => $value,
                    'c_id' => $courseId,
                    'variable' => $variable,
                ]
            );

            /*Event::addEvent(
                LOG_COURSE_SETTINGS_CHANGED,
                $variable,
                $value
            );*/
        }

        return true;
    }

    /**
     * Get course setting.
     *
     * @param string $variable
     * @param int    $courseId
     *
     * @return array
     */
    public static function getCourseSetting($variable, $courseId)
    {
        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('variable', 'value')
            ->from(Database::get_course_table(TABLE_COURSE_SETTING))
            ->where('c_id = :courseId')
            ->andWhere('variable = :variable')
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('variable', (string) $variable)
            ->executeQuery();

        return Database::fetch_array($result);
    }

    /**
     * Id and title of the given courses, ordered by title (course list of a session in session.ajax.php).
     *
     * @param int[] $courseIds
     *
     * @return array<int, array{id: string, title: string}>
     */
    public static function getIdAndTitleListByIds(array $courseIds): array
    {
        $ids = array_map('intval', $courseIds);
        if (empty($ids)) {
            return [];
        }

        return Database::getManager()->createQueryBuilder()
            ->select('c.id AS id', 'c.title AS title')
            ->from(Course::class, 'c')
            ->where('c.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('c.title', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * Status of a user in each course he is subscribed to, human resources manager subscriptions excluded.
     *
     * @return array<int, int> course id => status
     */
    public static function getUserCourseStatuses(int $userId): array
    {
        $rows = Database::getManager()->createQueryBuilder()
            ->select('IDENTITY(cu.course) AS courseId', 'cu.status AS status')
            ->from(CourseRelUser::class, 'cu')
            ->where('cu.user = :userId')
            ->andWhere('cu.relationType <> :rrhh')
            ->setParameter('userId', $userId)
            ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
            ->getQuery()
            ->getArrayResult()
        ;

        $statuses = [];
        foreach ($rows as $row) {
            $statuses[(int) $row['courseId']] = (int) $row['status'];
        }

        return $statuses;
    }

    /**
     * Set the value of a course setting: update it when the course already has a row for that variable, create the
     * row (titled with the variable) otherwise.
     */
    public static function setCourseSettingValue(int $courseId, string $variable, string $value): void
    {
        $em = Database::getManager();

        $existing = (int) $em->createQueryBuilder()
            ->select('COUNT(s.iid)')
            ->from(CCourseSetting::class, 's')
            ->where('s.cId = :courseId')
            ->andWhere('s.variable = :variable')
            ->setParameter('courseId', $courseId)
            ->setParameter('variable', $variable)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        if ($existing > 0) {
            $em->createQueryBuilder()
                ->update(CCourseSetting::class, 's')
                ->set('s.value', ':value')
                ->where('s.cId = :courseId')
                ->andWhere('s.variable = :variable')
                ->setParameter('value', $value)
                ->setParameter('courseId', $courseId)
                ->setParameter('variable', $variable)
                ->getQuery()
                ->execute()
            ;

            return;
        }

        $setting = (new CCourseSetting())
            ->setCId($courseId)
            ->setVariable($variable)
            ->setValue($value)
            ->setTitle($variable)
        ;
        $em->persist($setting);
        $em->flush();
    }

    public static function saveSettingChanges($courseInfo, $params)
    {
        if (empty($courseInfo) || empty($params)) {
            return false;
        }

        $userId = api_get_user_id();
        $now = api_get_utc_datetime();

        foreach ($params as $name => $value) {
            $emptyValue = ' - ';
            if (isset($courseInfo[$name]) && $courseInfo[$name] != $value) {
                if ('' !== $courseInfo[$name]) {
                    $emptyValue = $courseInfo[$name];
                }

                $changedTo = $emptyValue.' -> '.$value;

                Event::addEvent(
                    LOG_COURSE_SETTINGS_CHANGED,
                    $name,
                    $changedTo,
                    $now,
                    $userId,
                    $courseInfo['real_id']
                );
            }
        }

        return true;
    }

    /**
     * Get information from the track_e_course_access table.
     *
     * @param int    $courseId
     * @param int    $sessionId
     * @param string $startDate
     * @param string $endDate
     *
     * @return array
     */
    public static function getCourseAccessPerCourseAndSession(
        $courseId,
        $sessionId,
        $startDate,
        $endDate
    ) {
        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;

        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('*')
            ->from($table)
            ->where('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->andWhere('login_course_date BETWEEN :startDate AND :endDate')
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('startDate', (string) $startDate)
            ->setParameter('endDate', (string) $endDate)
            ->executeQuery();

        return Database::store_result($result);
    }

    /**
     * Get login information from the track_e_course_access table, for any
     * course in the given session.
     *
     * @param int $sessionId
     * @param int $userId
     *
     * @return array
     */
    public static function getFirstCourseAccessPerSessionAndUser($sessionId, $userId)
    {
        $sessionId = (int) $sessionId;
        $userId = (int) $userId;

        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('*')
            ->from($table)
            ->where('session_id = :sessionId')
            ->andWhere('user_id = :userId')
            ->orderBy('login_course_date', 'ASC')
            ->setMaxResults(1)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('userId', $userId)
            ->executeQuery();
        $courseAccess = [];
        if (Database::num_rows($result)) {
            $courseAccess = Database::fetch_assoc($result);
        }

        return $courseAccess;
    }

    /**
     * @param int  $courseId
     * @param int  $sessionId
     * @param bool $getAllSessions
     *
     * @return mixed
     */
    public static function getCountForum(
        $courseId,
        $sessionId = 0,
        $getAllSessions = false
    ) {
        $queryBuilder = Database::getManager()->createQueryBuilder()
            ->select('COUNT(DISTINCT f.iid)')
            ->from(CForum::class, 'f')
            ->innerJoin('f.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->where('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->setParameter('courseId', (int) $courseId);
        self::restrictLinksToSession($queryBuilder, (int) $sessionId, $getAllSessions);

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * @param int $userId
     * @param int $courseId
     * @param int $sessionId
     *
     * @return mixed
     */
    public static function getCountForumPerUser(
        $userId,
        $courseId,
        $sessionId = 0
    ) {
        $queryBuilder = Database::getManager()->createQueryBuilder()
            ->select('COUNT(DISTINCT f.iid)')
            ->from(CForumPost::class, 'p')
            ->innerJoin('p.forum', 'f')
            ->innerJoin('f.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->where('IDENTITY(p.user) = :userId')
            ->andWhere('IDENTITY(links.course) = :courseId')
            ->andWhere('links.deletedAt IS NULL')
            ->setParameter('userId', (int) $userId)
            ->setParameter('courseId', (int) $courseId);
        self::restrictLinksToSession($queryBuilder, (int) $sessionId, false);

        return (int) $queryBuilder->getQuery()->getSingleScalarResult();
    }

    /**
     * Limits the "links" alias of a resource query to the base course (session 0), to one session, or to none
     * of those restrictions when every session is wanted.
     */
    private static function restrictLinksToSession(OrmQueryBuilder $queryBuilder, int $sessionId, bool $getAllSessions): void
    {
        if ($getAllSessions) {
            return;
        }

        if ($sessionId > 0) {
            $queryBuilder->andWhere('IDENTITY(links.session) = :sessionId')->setParameter('sessionId', $sessionId);

            return;
        }

        $queryBuilder->andWhere('links.session IS NULL');
    }

    /**
     * Returns the course name from a given code.
     *
     * @param string $code
     *
     * @return string
     */
    public static function getCourseNameFromCode($code)
    {
        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('title')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE))
            ->where('code = :code')
            ->setParameter('code', (string) $code)
            ->executeQuery();
        if ($col = Database::fetch_array($result)) {
            return $col['title'];
        }
    }

    /**
     * Generates a course code from a course title.
     *
     * @todo Such a function might be useful in other places too. It might be moved in the CourseManager class.
     * @todo the function might be upgraded for avoiding code duplications (currently,
     * it might suggest a code that is already in use)
     *
     * @param string $title A course title
     *
     * @return string A proposed course code
     *                +
     * @assert (null,null) === false
     * @assert ('ABC_DEF', null) === 'ABCDEF'
     * @assert ('ABC09*^[%A', null) === 'ABC09A'
     */
    public static function generate_course_code($title)
    {
        return substr(
            preg_replace('/[^A-Z0-9]/', '', strtoupper(api_replace_dangerous_char($title))),
            0,
            self::MAX_COURSE_LENGTH_CODE
        );
    }

    /**
     * this function gets all the users of the course,
     * including users from linked courses.
     *
     * @param $filterByActive
     *
     * @return array
     */
    public static function getCourseUsers($filterByActive = null)
    {
        // This would return only the users from real courses:
        return self::get_user_list_from_course_code(
            api_get_course_id(),
            api_get_session_id(),
            null,
            null,
            null,
            null,
            false,
            false,
            [],
            [],
            [],
            $filterByActive
        );
    }

    /**
     * this function gets all the groups of the course,
     * not including linked courses.
     *
     * @return CGroup[]
     */
    public static function getCourseGroups()
    {
        $sessionId = api_get_session_id();
        $courseCode = api_get_course_id();
        if (0 != $sessionId) {
            $groupList = self::get_group_list_of_course(
                $courseCode,
                $sessionId,
                1
            );
        } else {
            $groupList = self::get_group_list_of_course(
                $courseCode,
                0,
                1
            );
        }

        return $groupList;
    }

    /**
     * @param FormValidator $form
     * @param array         $alreadySelected
     *
     * @return HTML_QuickForm_element
     */
    public static function addUserGroupMultiSelect(&$form, $alreadySelected, $addShortCut = false)
    {
        $userList = self::getCourseUsers(true);
        $groupList = self::getCourseGroups();

        $array = self::buildSelectOptions(
            $groupList,
            $userList,
            $alreadySelected
        );

        $result = [];
        foreach ($array as $content) {
            $result[$content['value']] = $content['content'];
        }

        $multiple = $form->addMultiSelect(
            'users',
            get_lang('Users'),
            $result,
            ['select_all_checkbox' => true, 'id' => 'users']
        );

        $sessionId = api_get_session_id();
        if ($addShortCut && empty($sessionId)) {
            $addStudents = [];
            foreach ($userList as $user) {
                if (STUDENT == $user['status_rel']) {
                    $addStudents[] = $user['user_id'];
                }
            }
            if (!empty($addStudents)) {
                $form->addHtml(
                    '<script>
                    $(function() {
                        $("#add_students").on("click", function() {
                            var addStudents = '.json_encode($addStudents).';
                            $.each(addStudents, function( index, value ) {
                                var option = $("#users option[value=\'USER:"+value+"\']");
                                if (option.val()) {
                                    $("#users_to").append(new Option(option.text(), option.val()))
                                    option.remove();
                                }
                            });

                            return false;
                        });
                    });
                    </script>'
                );

                $form->addLabel(
                    '',
                    Display::url(get_lang('Add learners'), '#', ['id' => 'add_students', 'class' => 'btn btn--primary'])
                );
            }
        }

        return $multiple;
    }

    /**
     * This function separates the users from the groups
     * users have a value USER:XXX (with XXX the groups id have a value
     *  GROUP:YYY (with YYY the group id).
     *
     * @param array $to Array of strings that define the type and id of each destination
     *
     * @return array Array of groups and users (each an array of IDs)
     */
    public static function separateUsersGroups($to)
    {
        $groupList = [];
        $userList = [];

        foreach ($to as $to_item) {
            if (!empty($to_item)) {
                $parts = explode(':', $to_item);
                $type = isset($parts[0]) ? $parts[0] : '';
                $id = isset($parts[1]) ? $parts[1] : '';

                switch ($type) {
                    case 'GROUP':
                        $groupList[] = (int) $id;
                        break;
                    case 'USER':
                        $userList[] = (int) $id;
                        break;
                }
            }
        }

        $send_to['groups'] = $groupList;
        $send_to['users'] = $userList;

        return $send_to;
    }

    /**
     * Shows the form for sending a message to a specific group or user.
     *
     * @return HTML_QuickForm_element
     */
    public static function addGroupMultiSelect(FormValidator $form, CGroup $group, $to = [])
    {
        $groupUsers = GroupManager::get_subscribed_users($group);
        $array = self::buildSelectOptions([$group], $groupUsers, $to);

        $result = [];
        foreach ($array as $content) {
            $result[$content['value']] = $content['content'];
        }

        return $form->addMultiSelect('users', get_lang('Users'), $result);
    }

    /**
     * this function shows the form for sending a message to a specific group or user.
     *
     * @param CGroup[] $groupList
     * @param array    $userList
     * @param array    $alreadySelected
     *
     * @return array
     */
    public static function buildSelectOptions($groupList = [], $userList = [], $alreadySelected = [])
    {
        if (empty($alreadySelected)) {
            $alreadySelected = [];
        }

        $result = [];
        // adding the groups to the select form
        if ($groupList) {
            foreach ($groupList as $thisGroup) {
                $groupId = $thisGroup->getIid();
                if (is_array($alreadySelected)) {
                    if (!in_array(
                        "GROUP:".$groupId,
                        $alreadySelected
                    )
                    ) {
                        $userCount = $thisGroup->getMembers()->count();

                        // $alreadySelected is the array containing the groups (and users) that are already selected
                        $userLabel = ($userCount > 0) ? get_lang('Users') : get_lang('user');
                        $userDisabled = ($userCount > 0) ? "" : "disabled=disabled";
                        $result[] = [
                            'disabled' => $userDisabled,
                            'value' => "GROUP:".$groupId,
                            // The space before "G" is needed in order to advmultiselect.php js puts groups first
                            'content' => " G: ".$thisGroup->getTitle()." - ".$userCount." ".$userLabel,
                        ];
                    }
                }
            }
        }

        // adding the individual users to the select form
        if ($userList) {
            foreach ($userList as $user) {
                if (is_array($alreadySelected)) {
                    if (!in_array(
                        "USER:".$user['user_id'],
                        $alreadySelected
                    )
                    ) {
                        // $alreadySelected is the array containing the users (and groups) that are already selected
                        $result[] = [
                            'value' => "USER:".$user['user_id'],
                            'content' => api_get_person_name($user['firstname'], $user['lastname']),
                        ];
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @return array a list (array) of all courses
     */
    public static function get_course_list()
    {
        $table = Database::get_main_table(TABLE_MAIN_COURSE);
        $languageTable = Database::get_main_table(TABLE_MAIN_LANGUAGE);

        return Database::getManager()->getConnection()->createQueryBuilder()
            ->select('course.*', 'language.isocode AS course_language', 'course.id as real_id')
            ->from($table, 'course')
            ->innerJoin('course', $languageTable, 'language', 'language.id = course.language_id')
            ->where('course.deleted_at IS NULL')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Returns course code from a given gradebook category's id.
     *
     * @param int $category_id Category ID
     *
     * @return ?int Course ID
     * @throws Exception
     */
    public static function get_course_by_category(int $category_id): ?int
    {
        $category_id = (int) $category_id;
        $info = Database::fetch_array(
            Database::getManager()->getConnection()->createQueryBuilder()
                ->select('c_id')
                ->from(Database::get_main_table(TABLE_MAIN_GRADEBOOK_CATEGORY))
                ->where('id = :categoryId')
                ->setParameter('categoryId', $category_id)
                ->executeQuery()
        );

        return $info ? $info['c_id'] : null;
    }

    /**
     * This function gets all the courses that are not in a session.
     *
     * @param date Start date
     * @param date End date
     * @param bool $includeClosed Whether to include closed and hidden courses
     *
     * @return array Not-in-session courses
     */
    public static function getCoursesWithoutSession(
        $startDate = null,
        $endDate = null,
        $includeClosed = false
    ) {
        $connection = Database::getManager()->getConnection();
        $sessionCourses = $connection->createQueryBuilder()
            ->select('DISTINCT c_id')
            ->from(Database::get_main_table(TABLE_MAIN_SESSION_COURSE));
        if ($startDate && $endDate) {
            $sessionsInPeriod = $connection->createQueryBuilder()
                ->select('id')
                ->from(Database::get_main_table(TABLE_MAIN_SESSION))
                ->where('access_start_date = :startDate')
                ->andWhere('access_end_date = :endDate');
            $sessionCourses->where('session_id IN ('.$sessionsInPeriod->getSQL().')');
        }

        $qb = $connection->createQueryBuilder()
            ->select('id', 'code', 'title')
            ->from(Database::get_main_table(TABLE_MAIN_COURSE))
            ->where('deleted_at IS NULL');
        if (!$includeClosed) {
            $qb->andWhere('visibility NOT IN (0, 4)');
        }
        $qb->andWhere('id NOT IN ('.$sessionCourses->getSQL().')')
            ->orderBy('id');
        if ($startDate && $endDate) {
            $qb->setParameter('startDate', $startDate)
                ->setParameter('endDate', $endDate);
        }

        $result = $qb->executeQuery();
        $courses = [];
        while ($row = Database::fetch_array($result)) {
            $courses[] = $row;
        }

        return $courses;
    }

    /**
     * Get list of courses based on users of a group for a group admin.
     *
     * @param int $userId The user id
     *
     * @return array
     */
    public static function getCoursesFollowedByGroupAdmin($userId)
    {
        $coursesList = [];
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);
        $courseUserTable = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $userGroup = new UserGroupModel();
        $userIdList = $userGroup->getGroupUsersByUser($userId);

        if (empty($userIdList)) {
            return [];
        }

        $queryBuilder = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('DISTINCT(c.id)', 'c.title')
            ->from($courseTable, 'c')
            ->innerJoin('c', $courseUserTable, 'cru', 'c.id = cru.c_id')
            ->where('cru.user_id IN (:userIds)')
            ->andWhere('cru.relation_type = 0')
            ->setParameter('userIds', array_map('intval', $userIdList), ArrayParameterType::INTEGER);

        if (api_is_multiple_url_enabled()) {
            $accessUrlId = api_get_current_access_url_id();

            if (-1 != $accessUrlId) {
                $queryBuilder
                    ->innerJoin('c', Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE), 'crau', 'c.id = crau.c_id')
                    ->andWhere('crau.access_url_id = :accessUrlId')
                    ->setParameter('accessUrlId', (int) $accessUrlId);
            }
        }

        $result = $queryBuilder->executeQuery();
        while ($row = Database::fetch_assoc($result)) {
            $coursesList[] = $row;
        }

        return $coursesList;
    }

    /**
     * Direct course link see #5299.
     *
     * You can send to your students an URL like this
     * http://chamilodev.beeznest.com/main/auth/inscription.php?c=ABC&e=3
     * Where "c" is the course code and "e" is the exercise Id, after a successful
     * registration the user will be sent to the course or exercise
     *
     * @param array $form_data
     *
     * @return array
     */
    public static function redirectToCourse($form_data)
    {
        $courseIdRedirect = Session::read('course_redirect');
        $_user = api_get_user_info();
        $userId = (int) ($_user['id'] ?? ($_user['user_id'] ?? 0));

        if (!empty($courseIdRedirect)) {
            $course_info = api_get_course_info_by_id($courseIdRedirect);
            if (!empty($course_info)) {
                if (in_array(
                    $course_info['visibility'],
                    [Course::OPEN_PLATFORM, Course::OPEN_WORLD]
                )
                ) {
                    if (self::is_user_subscribed_in_course($userId, $course_info['code'])) {
                        $form_data['action'] = $course_info['course_public_url'];
                        $form_data['message'] = sprintf(get_lang('You have been registered to course %s'), $course_info['title']);
                        $form_data['button'] = Display::button(
                            'next',
                            get_lang('Go to the course', $_user['language']),
                            ['class' => 'btn btn--primary btn-large']
                        );

                        $exercise_redirect = (int) Session::read('exercise_redirect');
                        // Specify the course id as the current context does not
                        // hold a global $_course array
                        $objExercise = new Exercise($course_info['real_id']);
                        $result = $objExercise->read($exercise_redirect);

                        if (!empty($exercise_redirect) && !empty($result)) {
                            $form_data['action'] = api_get_path(WEB_CODE_PATH).
                                'exercise/overview.php?exerciseId='.$exercise_redirect.'&cid='.$course_info['real_id'];
                            $form_data['message'] .= '<br />'.get_lang('Go to the test');
                            $form_data['button'] = Display::button(
                                'next',
                                get_lang('Go', $_user['language']),
                                ['class' => 'btn btn--primary btn-large']
                            );
                        }

                        if (!empty($form_data['action'])) {
                            header('Location: '.$form_data['action']);
                            exit;
                        }
                    }
                }
            }
        }

        return $form_data;
    }

    /**
     * Return tab of params to display a course title in the My Courses tab
     * Check visibility, right, and notification icons, and load_dirs option
     * get html course params.
     *
     * @param $courseId
     * @param bool $loadDirs
     *
     * @return array with keys ['right_actions'] ['teachers'] ['notifications']
     */
    public static function getCourseParamsForDisplay($courseId, $loadDirs = false)
    {
        $userId = api_get_user_id();
        $courseId = intval($courseId);
        // Table definitions
        $TABLECOURS = Database::get_main_table(TABLE_MAIN_COURSE);
        $TABLECOURSUSER = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $TABLE_ACCESS_URL_REL_COURSE = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
        $current_url_id = api_get_current_access_url_id();

        // Get course list auto-register
        $special_course_list = self::get_special_course_list();

        //AND course_rel_user.relation_type<>".COURSE_RELATION_TYPE_RRHH."
        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select(
                'course.id',
                'course.title',
                'course.code',
                'course.subscribe subscr',
                'course.unsubscribe unsubscr',
                'course_rel_user.status status',
                'course_rel_user.sort sort',
                'course_rel_user.user_course_cat user_course_cat'
            )
            ->from($TABLECOURS, 'course')
            ->innerJoin('course', $TABLECOURSUSER, 'course_rel_user', 'course.id = course_rel_user.c_id')
            ->innerJoin('course', $TABLE_ACCESS_URL_REL_COURSE, 'url', 'url.c_id = course.id')
            ->where('course.id = :courseId')
            ->andWhere('course_rel_user.user_id = :userId')
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', (int) $userId);
        if (!empty($special_course_list)) {
            $qb->andWhere('course.id NOT IN (:specialCourseIds)')
                ->setParameter('specialCourseIds', array_map('intval', $special_course_list), ArrayParameterType::INTEGER);
        }

        // If multiple URL access mode is enabled, only fetch courses
        // corresponding to the current URL.
        if (api_get_multiple_access_url() && -1 != $current_url_id) {
            $qb->andWhere('url.c_id = course.id')
                ->andWhere('access_url_id = :accessUrlId')
                ->setParameter('accessUrlId', (int) $current_url_id);
        }
        // Use user's classification for courses (if any).
        $qb->orderBy('course_rel_user.user_course_cat')
            ->addOrderBy('course_rel_user.sort', 'ASC');

        $result = $qb->executeQuery();

        // Browse through all courses. We can only have one course because
        // of the  course.id=".intval($courseId) in sql query
        $course = Database::fetch_array($result);
        $course_info = api_get_course_info_by_id($courseId);
        if (empty($course_info)) {
            return '';
        }

        //$course['id_session'] = null;
        $course_info['id_session'] = null;
        $course_info['status'] = $course['status'];

        // New code displaying the user's status in respect to this course.
        $status_icon = Display::getMdiIcon(
            'account-key',
            'ch-tool-icon',
            null,
            ICON_SIZE_LARGE,
            $course_info['title']
        );

        $params = [];
        $params['right_actions'] = '';

        if (api_is_platform_admin()) {
            if ($loadDirs) {
                $params['right_actions'] .= '<a id="document_preview_'.$course_info['real_id'].'_0" class="document_preview" href="javascript:void(0);">'.Display::getMdiIcon(ObjectIcon::FOLDER, 'ch-tool-icon', 'align: absmiddle;', ICON_SIZE_SMALL, get_lang('Documents')).'</a>';
                $params['right_actions'] .= '<a href="'.api_get_path(WEB_PATH).'course-settings/'.$course_info['real_id'].'">'.
                    Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', 'align: absmiddle;', ICON_SIZE_SMALL, get_lang('Edit')).
                    '</a>';
                $params['right_actions'] .= Display::div(
                    '',
                    [
                        'id' => 'document_result_'.$course_info['real_id'].'_0',
                        'class' => 'document_preview_container',
                    ]
                );
            } else {
                $params['right_actions'] .=
                    '<a class="btn btn--plain btn-sm" title="'.get_lang('Edit').'" href="'.api_get_path(WEB_PATH).'course-settings/'.$course_info['real_id'].'">'.
                    Display::getMdiIcon('pencil').'</a>';
            }
        } else {
            if (Course::CLOSED != $course_info['visibility']) {
                if ($loadDirs) {
                    $params['right_actions'] .= '<a id="document_preview_'.$course_info['real_id'].'_0" class="document_preview" href="javascript:void(0);">'.
                        Display::getMdiIcon(ObjectIcon::FOLDER, 'ch-tool-icon', 'align: absmiddle;', ICON_SIZE_SMALL, get_lang('Documents')).'</a>';
                    $params['right_actions'] .= Display::div(
                        '',
                        [
                            'id' => 'document_result_'.$course_info['real_id'].'_0',
                            'class' => 'document_preview_container',
                        ]
                    );
                } else {
                    if (COURSEMANAGER == $course_info['status']) {
                        $params['right_actions'] .= '<a
                            class="btn btn--plain btn-sm" title="'.get_lang('Edit').'" href="'.api_get_path(WEB_PATH).'course-settings/'.$course_info['real_id'].'">'.
                            Display::getMdiIcon('pencil').'</a>';
                    }
                }
            }
        }

        $course_title_url = '';
        if (Course::CLOSED != $course_info['visibility'] || COURSEMANAGER == $course['status']) {
            $course_title_url = $course_info['course_public_url'].'?sid=0';
            $course_title = Display::url($course_info['title'], $course_title_url);
        } else {
            $course_title = $course_info['title'].' '.Display::tag(
                'span',
                get_lang('(the course is currently closed)'),
                ['class' => 'item_closed']
            );
        }

        // Start displaying the course block itself
        if ('true' === api_get_setting('display_coursecode_in_courselist')) {
            $course_title .= ' ('.$course_info['visual_code'].') ';
        }
        $teachers = '';
        if ('true' === api_get_setting('display_teacher_in_courselist')) {
            $teachers = self::getTeacherListFromCourseCodeToString(
                $course['code'],
                self::USER_SEPARATOR,
                true
            );
        }
        $params['link'] = $course_title_url;
        $params['icon'] = $status_icon;
        $params['title'] = $course_title;
        $params['teachers'] = $teachers;

        return $params;
    }

    /**
     * Get the course id based on the original id and field name in the extra fields.
     * Returns 0 if course was not found.
     *
     * @param string $original_course_id_value Original course id
     * @param string $original_course_id_name  Original field name
     *
     * @return int Course id
     */
    public static function get_course_id_from_original_id($original_course_id_value, $original_course_id_name)
    {
        $extraFieldValue = new ExtraFieldValue('course');
        $value = $extraFieldValue->get_item_id_from_field_variable_and_field_value(
            $original_course_id_name,
            $original_course_id_value
        );

        if ($value) {
            return $value['item_id'];
        }

        return 0;
    }

    /**
     * Helper function to create a default gradebook (if necessary) upon course creation.
     *
     * @param int $modelId  The gradebook model ID
     * @param int $courseId Course ID
     * @return void
     * @throws Exception
     */
    public static function createDefaultGradebook(int $modelId, int $courseId): void
    {
        if ('true' === api_get_setting('gradebook_enable_grade_model')) {
            //Create gradebook_category for the new course and add
            // a gradebook model for the course
            if ('-1' != $modelId) {
                GradebookUtils::create_default_course_gradebook(
                    $courseId,
                    $modelId
                );
            }
        }
    }

    /**
     * Helper function to check if there is a course template and, if so, to
     * copy the template as basis for the new course.
     */
    public static function useTemplateAsBasisIfRequired(string $courseCode, int $courseTemplate): void
    {
        $courseCode = trim($courseCode);
        if ('' === $courseCode) {
            return;
        }

        $globalTemplateSetting = api_get_setting('course.course_creation_use_template');
        $globalTemplateId = is_numeric($globalTemplateSetting) ? (int) $globalTemplateSetting : 0;

        $teacherCanSelectCourseTemplate = 'true' === api_get_setting('workflows.teacher_can_select_course_template');
        $selectedTemplateId = $courseTemplate > 0 ? (int) $courseTemplate : 0;

        $originTemplateId = 0;

        if ($teacherCanSelectCourseTemplate && $selectedTemplateId > 0) {
            // The selected course is copied whole into the new one: the user must be allowed to copy it.
            $selectedCourse = api_get_course_entity($selectedTemplateId);
            if ($selectedTemplateId !== $globalTemplateId
                && (null === $selectedCourse
                    || !Container::getAuthorizationChecker()->isGranted(CourseVoter::USE_AS_TEMPLATE, $selectedCourse))
            ) {
                error_log('COURSE_TEMPLATE: template not allowed for the current user (template_id='.$selectedTemplateId.')');

                return;
            }
            $originTemplateId = $selectedTemplateId;
        } elseif ($globalTemplateId > 0) {
            $originTemplateId = $globalTemplateId;
        }

        if ($originTemplateId <= 0) {
            return;
        }

        $originCourse = api_get_course_info_by_id($originTemplateId);
        if (empty($originCourse) || empty($originCourse['code'])) {
            error_log('COURSE_TEMPLATE: origin course not found or missing code (template_id='.$originTemplateId.')');
            return;
        }

        if ((string) $originCourse['code'] === $courseCode) {
            error_log('COURSE_TEMPLATE: origin and destination course code are the same, skipping (code='.$courseCode.')');
            return;
        }

        try {
            $originCourse['official_code'] = $originCourse['code'];
            $cb = new CourseBuilder('complete', $originCourse);

            // Call build() WITHOUT passing $courseCode, so CourseBuilder can use its own course info
            // and avoid calling api_get_course_info($originCourseCode) (which can pollute globals).
            $course = $cb->build();

            $cr = new CourseRestorer($course);
            $cr->set_file_option();
            $cr->restore($courseCode);
        } catch (\Throwable $e) {
            // Never block course creation if template copy fails
            error_log('COURSE_TEMPLATE: template copy failed for new_course='.$courseCode
                .' from_template_course='.$originCourse['code']
                .' error='.$e->getMessage()
            );
            return;
        }
    }

    /**
     * Helper method to get the number of users defined with a specific course extra field.
     *
     * @param string $name                 Field title
     * @param string $tableExtraFields     The extra fields table name
     * @param string $tableUserFieldValues The user extra field value table name
     *
     * @return int The number of users with this extra field with a specific value
     */
    public static function getCountRegisteredUsersWithCourseExtraField(
        $name,
        $tableExtraFields = '',
        $tableUserFieldValues = ''
    ) {
        if (empty($tableExtraFields)) {
            $tableExtraFields = Database::get_main_table(TABLE_EXTRA_FIELD);
        }
        if (empty($tableUserFieldValues)) {
            $tableUserFieldValues = Database::get_main_table(TABLE_EXTRA_FIELD_VALUES);
        }

        $registered_users_with_extra_field = 0;
        if (!empty($name) && '-' != $name) {
            $extraFieldType = EntityExtraField::COURSE_FIELD_TYPE;
            $result_count = Database::getManager()->getConnection()->createQueryBuilder()
                ->select('count(v.item_id) as count')
                ->from($tableUserFieldValues, 'v')
                ->innerJoin('v', $tableExtraFields, 'f', 'f.id = v.field_id')
                ->where('v.field_value = :name')
                ->andWhere('item_type = :itemType')
                ->setParameter('name', (string) $name)
                ->setParameter('itemType', (int) $extraFieldType)
                ->executeQuery();
            if (Database::num_rows($result_count)) {
                $row_count = Database::fetch_array($result_count);
                $registered_users_with_extra_field = $row_count['count'];
            }
        }

        return $registered_users_with_extra_field;
    }

    /**
     * Get the course categories form a course list.
     *
     * @return array
     */
    public static function getCourseCategoriesFromCourseList(array $courseList)
    {
        $allCategories = array_column($courseList, 'category');
        $categories = array_unique($allCategories);

        sort($categories);

        return $categories;
    }

    /**
     * Display the description button of a course in the course catalog.
     *
     * @param array  $course
     * @param string $url
     *
     * @return string HTML string
     */
    public static function returnDescriptionButton($course, $url = '')
    {
        if (empty($course)) {
            return '';
        }

        $class = '';
        if ('true' === api_get_setting('catalog.show_courses_descriptions_in_catalog')) {
            $title = $course['title'];
            if (empty($url)) {
                $class = 'ajax';
                $url = api_get_path(WEB_CODE_PATH).
                    'inc/ajax/course_home.ajax.php?a=show_course_information&code='.$course['code'];
            } else {
                if (false !== strpos($url, 'ajax')) {
                    $class = 'ajax';
                }
            }

            return Display::url(
                Display::getMdiIcon('information'),
                $url,
                [
                    'class' => "$class btn btn--plain btn-sm",
                    'data-title' => $title,
                    'title' => get_lang('Description'),
                    'aria-label' => get_lang('Description'),
                    'data-size' => 'lg',
                ]
            );
        }

        return '';
    }

    /**
     * @return int
     */
    public static function getCountOpenCourses()
    {
        $visibility = [
            Course::REGISTERED,
            Course::OPEN_PLATFORM,
            Course::OPEN_WORLD,
        ];

        $table = Database::get_main_table(TABLE_MAIN_COURSE);
        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('count(id) count')
            ->from($table)
            ->where('deleted_at IS NULL')
            ->andWhere('visibility IN (:visibility)')
            ->setParameter('visibility', $visibility, ArrayParameterType::INTEGER)
            ->executeQuery();
        $row = Database::fetch_array($result);

        return (int) $row['count'];
    }

    /**
     * @return int
     */
    public static function getCountExercisesFromOpenCourse()
    {
        $visibility = [
            Course::REGISTERED,
            Course::OPEN_PLATFORM,
            Course::OPEN_WORLD,
        ];

        $table = Database::get_main_table(TABLE_MAIN_COURSE);
        $tableExercise = Database::get_course_table(TABLE_QUIZ_TEST);
        $tableLink = Database::get_main_table('resource_link');
        // Quizzes no longer carry c_id/active: they reach their course through resource_link (soft-deleted links are skipped).
        $result = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('count(DISTINCT e.iid) count')
            ->from($table, 'c')
            ->innerJoin('c', $tableLink, 'l', 'l.c_id = c.id AND l.deleted_at IS NULL')
            ->innerJoin('l', $tableExercise, 'e', 'e.resource_node_id = l.resource_node_id')
            ->where('c.visibility IN (:visibility)')
            ->setParameter('visibility', $visibility, ArrayParameterType::INTEGER)
            ->executeQuery();
        $row = Database::fetch_array($result);

        return (int) $row['count'];
    }

    /**
     * retrieves all the courses that the user has already subscribed to.
     *
     * @param int $user_id
     *
     * @return array an array containing all the information of the courses of the given user
     */
    public static function getCoursesByUserCourseCategory($user_id)
    {
        $connection = Database::getManager()->getConnection();

        // Secondly we select the courses that are in a category (user_course_cat<>0) and
        // sort these according to the sort of the category
        $qb = $connection->createQueryBuilder()
            ->select(
                'course.id AS course_id',
                'course.code AS k',
                'course.visual_code AS vc',
                'course.subscribe AS subscr',
                'course.unsubscribe AS unsubscr',
                'course.title AS i',
                'course.tutor_name AS t',
                'course.directory AS dir',
                'course_rel_user.status AS status',
                'course_rel_user.sort AS sort',
                'course_rel_user.user_course_cat AS user_course_cat'
            )
            ->from(Database::get_main_table(TABLE_MAIN_COURSE), 'course')
            ->innerJoin(
                'course',
                Database::get_main_table(TABLE_MAIN_COURSE_USER),
                'course_rel_user',
                'course.id = course_rel_user.c_id'
            )
            ->where('course_rel_user.relation_type <> :rrhh')
            ->andWhere('course_rel_user.user_id = :userId')
            ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
            ->setParameter('userId', (int) $user_id)
            ->orderBy('course_rel_user.sort', 'ASC');
        CoursesAndSessionsCatalog::applyAvoidCourseCondition($qb);
        self::applyCourseVisibilityCondition($qb, 'course', true);
        if (filter_var(api_get_setting('workflows.teacher_defined_student_access_to_course'), FILTER_VALIDATE_BOOLEAN)) {
            $qb->andWhere('(course_rel_user.status <> :student OR course_rel_user.visibility = 1)')
                ->setParameter('student', CourseRelUser::STUDENT);
        }
        $rows = $qb->executeQuery()->fetchAllAssociative();

        // Code of the first category (lowest id) of each course
        $firstCategory = [];
        if (!empty($rows)) {
            $categoryRows = $connection->createQueryBuilder()
                ->select('crc.course_id AS course_id', 'cc.code AS code')
                ->from(Database::get_main_table('course_rel_category'), 'crc')
                ->innerJoin('crc', Database::get_main_table('course_category'), 'cc', 'cc.id = crc.course_category_id')
                ->where('crc.course_id IN (:courseIds)')
                ->orderBy('cc.id', 'ASC')
                ->setParameter('courseIds', array_map('intval', array_column($rows, 'course_id')), ArrayParameterType::INTEGER)
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($categoryRows as $categoryRow) {
                $firstCategory[(int) $categoryRow['course_id']] ??= $categoryRow['code'];
            }
        }

        $courses = [];
        foreach ($rows as $row) {
            $courses[] = [
                'code' => $row['k'],
                'visual_code' => $row['vc'],
                'title' => $row['i'],
                'directory' => $row['dir'],
                'status' => $row['status'],
                'tutor' => $row['t'],
                'subscribe' => $row['subscr'],
                'category' => $firstCategory[(int) $row['course_id']] ?? null,
                'unsubscribe' => $row['unsubscr'],
                'sort' => $row['sort'],
                'user_course_category' => $row['user_course_cat'],
            ];
        }

        return $courses;
    }

    /**
     * @param string $listType
     *
     * @return string
     */
    public static function getCourseListTabs($listType)
    {
        $tabs = [
            'simple' => [
                'content' => get_lang('Standard List'),
                'url' => '/admin/course-list',
            ],
            'admin' => [
                'content' => get_lang('Management List'),
                'url' => '/admin/course-list',
            ],
        ];

        return Display::tabsOnlyLink($tabs, $listType, 'course-list');
    }

    public static function getUrlMarker($courseId)
    {
        if (UrlManager::getCountAccessUrlFromCourse($courseId) > 1) {
            return '&nbsp;'.Display::getMdiIcon(
                'link',
                null,
                null,
                null,
                get_lang('This course is used in at least one other portal')
            );
        }

        return '';
    }

    /**
     * @throws \Doctrine\ORM\ORMException
     * @throws \Doctrine\ORM\OptimisticLockException
     */
    public static function insertUserInCourse(User $user, Course $course, array $relationInfo = []): ?int
    {
        $relationInfo = array_merge(
            ['relation_type' => 0, 'status' => STUDENT, 'sort' => 0, 'user_course_cat' => 0],
            $relationInfo
        );

        $courseRelUser = (new CourseRelUser())
            ->setCourse($course)
            ->setUser($user)
            ->setStatus($relationInfo['status'])
            ->setSort($relationInfo['sort'])
            ->setUserCourseCat($relationInfo['user_course_cat']);

        $course->addSubscription($courseRelUser);

        $em = Database::getManager();
        $em->persist($course);
        $em->flush();

        $insertId = $courseRelUser->getId();

        Event::logSubscribedUserInCourse($user, $course);

        return $insertId;
    }

    public static function addVisibilityOptions(FormValidator $form): void
    {
        $group = [];
        $group[] = $form->createElement(
            'radio',
            'visibility',
            get_lang('Course access'),
            get_lang('Public - access allowed for the whole world'),
            Course::OPEN_WORLD
        );
        $group[] = $form->createElement(
            'radio',
            'visibility',
            null,
            get_lang('Open - access allowed for users registered on the platform'),
            Course::OPEN_PLATFORM
        );
        $group[] = $form->createElement(
            'radio',
            'visibility',
            null,
            get_lang('Private access (access authorized to group members only)'),
            Course::REGISTERED
        );
        $group[] = $form->createElement(
            'radio',
            'visibility',
            null,
            get_lang('Closed - the course is only accessible to the teachers'),
            Course::CLOSED
        );
        // The "hidden" visibility is only available to portal admins
        if (api_is_platform_admin()) {
            $group[] = $form->createElement(
                'radio',
                'visibility',
                null,
                get_lang('Hidden - Completely hidden to all users except the administrators'),
                Course::HIDDEN
            );
        }
        $form->addGroup($group, null, get_lang('Course access'));
    }

    /**
     * Check if a specific access-url-related setting is a problem or not.
     *
     * @param array  $_configuration The $_configuration array
     * @param int    $accessUrlId    The access URL ID
     * @param string $param
     * @param string $msgLabel
     *
     * @return bool|string
     */
    private static function checkCreateCourseAccessUrlParam($accessUrlId, $param, $msgLabel)
    {
        $hostingLimit = get_hosting_limit($accessUrlId, $param);

        if ($hostingLimit !== null && $hostingLimit > 0) {
            $num = null;
            switch ($param) {
                case 'hosting_limit_courses':
                    $num = self::count_courses($accessUrlId);
                    break;
                case 'hosting_limit_active_courses':
                    $num = self::countActiveCourses($accessUrlId);
                    break;
            }

            if ($num && $num >= $hostingLimit) {
                api_warn_hosting_contact($param);

                Display::addFlash(
                    Display::return_message($msgLabel)
                );

                return true;
            }
        }

        return false;
    }

    /**
     * Fill course with all necessary items.
     *
     * @param Course $course
     * @param array $params Parameters from the course creation form
     * @param ?int  $authorId
     *
     * @throws Exception
     */
    private static function fillCourse(Course $course, array $params, ?int $authorId = 0)
    {
        $authorId = empty($authorId) ? api_get_user_id() : $authorId;

        AddCourse::fillCourse(
            $course,
            $params['exemplary_content'],
            $authorId
        );

        if (isset($params['gradebook_model_id'])) {
            self::createDefaultGradebook(
                $params['gradebook_model_id'],
                $course->getId()
            );
        }

        /**
         * Template copy:
         * - Always evaluate template logic (selected template or global default).
         * - This avoids relying on whether the form exported the "course_template" key.
         */
        $selectedTemplateId = isset($params['course_template']) ? (int) $params['course_template'] : 0;
        self::useTemplateAsBasisIfRequired(
            $course->getCode(),
            $selectedTemplateId
        );

        $params['course_code'] = $course->getCode();
        $params['item_id'] = $course->getId();

        $courseFieldValue = new ExtraFieldValue('course');
        // $courseFieldValue->saveFieldValues($params);
    }

    /**
     * Global hosting limit for users per course.
     * Returns 0 when the limit is disabled.
     */
    public static function getGlobalUsersPerCourseLimit(): int
    {
        return (int) api_get_setting('platform.hosting_limit_users_per_course');
    }

    /**
     * Count current users in course for the global limit.
     * Excludes HR relation type (keeps legacy behaviour).
     */
    public static function countUsersForGlobalLimit(int $courseId): int
    {
        $courseId = (int) $courseId;
        if ($courseId <= 0) {
            return 0;
        }

        $table = Database::get_main_table(TABLE_MAIN_COURSE_USER);

        $res = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('COUNT(*) AS total')
            ->from($table)
            ->where('c_id = :courseId')
            ->andWhere('relation_type <> :relationType')
            ->setParameter('courseId', $courseId)
            ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH)
            ->executeQuery();
        $row = Database::fetch_array($res, 'ASSOC') ?: [];

        return (int) ($row['total'] ?? 0);
    }

    /**
     * Returns access to courses based on course id, user, and a start and end date range.
     * If withSession is 0, only the courses will be taken.
     * If withSession is 1, only the sessions will be taken.
     * If withSession is different from 0 and 1, the whole set will be taken.
     */
    public static function getAccessCourse(
        int $courseId = 0,
        int $withSession = 0,
        int $userId = 0,
        ?string $startDate = null,
        ?string $endDate = null
    ): array {
        $datePattern = '/^\d{4}-\d{2}-\d{2}$/';
        if (!empty($startDate) && !preg_match($datePattern, $startDate)) {
            return [];
        }
        if (!empty($endDate) && !preg_match($datePattern, $endDate)) {
            return [];
        }

        $tblTrackECourse = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select(
                'DISTINCT CAST(course_access.login_course_date AS DATE) AS login_course_date',
                'user_id',
                'c_id',
                'session_id'
            )
            ->from($tblTrackECourse, 'course_access');

        if (0 !== $courseId) {
            $qb->andWhere('course_access.c_id = :courseId')
                ->setParameter('courseId', $courseId);
        }
        if (0 !== $userId) {
            $qb->andWhere('course_access.user_id = :userId')
                ->setParameter('userId', $userId);
        }
        if (!empty($startDate)) {
            $startDateObj = api_get_utc_datetime($startDate, false, true);
            if ($startDateObj) {
                $qb->andWhere('course_access.login_course_date >= :startDate')
                    ->setParameter('startDate', $startDateObj->format('Y-m-d'));
            }
        }
        if (!empty($endDate)) {
            $endDateObj = api_get_utc_datetime($endDate, false, true);
            if ($endDateObj) {
                $qb->andWhere('course_access.login_course_date <= :endDate')
                    ->setParameter('endDate', $endDateObj->format('Y-m-d'));
            }
        }
        if (0 === $withSession) {
            $qb->andWhere('course_access.session_id = 0');
        } elseif (1 === $withSession) {
            $qb->andWhere('course_access.session_id != 0');
        }

        $qb->groupBy('c_id', 'session_id', 'CAST(course_access.login_course_date AS DATE)', 'user_id')
            ->orderBy('c_id')
            ->addOrderBy('login_course_date')
            ->addOrderBy('session_id');

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Return the BuyCourses plugin instance when available.
     */
    private static function getBuyCoursesPlugin()
    {
        if (!class_exists('BuyCoursesPlugin')) {
            return null;
        }

        return BuyCoursesPlugin::create();
    }

    /**
     * Count enrolled students for the users-per-course limit.
     * Teachers are not counted.
     */
    public static function countStudentsForUsersPerCourseLimit(int $courseId): int
    {
        $courseId = (int) $courseId;

        if ($courseId <= 0) {
            return 0;
        }

        $courseUserTable = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $sessionCourseUserTable = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);

        // No UNION in DBAL/DQL: the two sets are merged and deduplicated here.
        $connection = Database::getManager()->getConnection();
        $directStudents = $connection->createQueryBuilder()
            ->select('user_id')
            ->from($courseUserTable)
            ->where('c_id = :courseId')
            ->andWhere('status = :status')
            ->andWhere('relation_type <> :relationType')
            ->setParameter('courseId', $courseId)
            ->setParameter('status', STUDENT)
            ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH)
            ->executeQuery()
            ->fetchFirstColumn();
        $sessionStudents = $connection->createQueryBuilder()
            ->select('user_id')
            ->from($sessionCourseUserTable)
            ->where('c_id = :courseId')
            ->andWhere('status = :status')
            ->setParameter('courseId', $courseId)
            ->setParameter('status', SessionEntity::STUDENT)
            ->executeQuery()
            ->fetchFirstColumn();

        return count(array_unique(array_map('intval', array_merge($directStudents, $sessionStudents))));
    }

    /**
     * Return the effective users-per-course limit for a course.
     * BuyCourses service limit wins over the global fallback.
     * Zero means unlimited.
     */
    public static function getEffectiveUsersPerCourseLimit(int $courseId): int
    {
        $courseId = (int) $courseId;

        if ($courseId <= 0) {
            return max(0, (int) api_get_setting('platform.hosting_limit_users_per_course'));
        }

        $plugin = self::getBuyCoursesPlugin();

        if (null !== $plugin && method_exists($plugin, 'getEffectiveUsersPerCourseLimitForCourse')) {
            return max(0, (int) $plugin->getEffectiveUsersPerCourseLimitForCourse($courseId));
        }

        return max(0, (int) api_get_setting('platform.hosting_limit_users_per_course'));
    }

    /**
     * Check if subscribing the given users would exceed the effective users-per-course limit.
     *
     * @param int   $courseId
     * @param int[] $userIds
     */
    public static function wouldOperationExceedUsersPerCourseLimit(int $courseId, array $userIds): bool
    {
        $limit = self::getEffectiveUsersPerCourseLimit($courseId);
        if ($limit <= 0) {
            return false;
        }

        $courseId = (int) $courseId;
        if ($courseId <= 0 || empty($userIds)) {
            return false;
        }

        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $userIds = array_filter(
            $userIds,
            static function (int $id): bool {
                return $id > 0;
            }
        );

        if (empty($userIds)) {
            return false;
        }

        $courseUserTable = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $sessionCourseUserTable = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        // No UNION in DBAL/DQL: the two sets are merged and deduplicated here.
        $connection = Database::getManager()->getConnection();
        $inCourse = $connection->createQueryBuilder()
            ->select('user_id')
            ->from($courseUserTable)
            ->where('c_id = :courseId')
            ->andWhere('relation_type <> :relationType')
            ->andWhere('user_id IN (:userIds)')
            ->setParameter('courseId', $courseId)
            ->setParameter('relationType', COURSE_RELATION_TYPE_RRHH)
            ->setParameter('userIds', $userIds, ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchFirstColumn();
        $inSession = $connection->createQueryBuilder()
            ->select('user_id')
            ->from($sessionCourseUserTable)
            ->where('c_id = :courseId')
            ->andWhere('user_id IN (:userIds)')
            ->setParameter('courseId', $courseId)
            ->setParameter('userIds', $userIds, ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchFirstColumn();
        $already = count(array_unique(array_map('intval', array_merge($inCourse, $inSession))));

        $newCount = count($userIds) - $already;
        if ($newCount <= 0) {
            return false;
        }

        $current = self::countStudentsForUsersPerCourseLimit($courseId);

        return ($current + $newCount) > $limit;
    }

    /**
     * Build the user-facing cancel message for users-per-course limit.
     */
    public static function getUsersPerCourseLimitCancelMessage(int $courseId = 0): string
    {
        $courseId = (int) $courseId;
        $plugin = self::getBuyCoursesPlugin();

        if ($courseId > 0 && null !== $plugin && method_exists($plugin, 'getUsersPerCourseLimitMessage')) {
            return (string) $plugin->getUsersPerCourseLimitMessage($courseId);
        }

        $limit = self::getEffectiveUsersPerCourseLimit($courseId);

        if ($limit > 0) {
            return sprintf(
                get_lang('This operation would exceed the limit of %d users allowed for this course.'),
                $limit
            );
        }

        return get_lang(
            'This operation would exceed the allowed user limit for the selected course.'
        );
    }

    /**
     * Build message for batch imports when some subscriptions hit the effective users-per-course limit.
     *
     * @param string[] $pairs
     */
    public static function getUsersPerCourseLimitPartialImportMessage(array $pairs): string
    {
        $safePairs = array_map(
            static function (string $pair): string {
                return Security::remove_XSS($pair);
            },
            $pairs
        );

        $list = implode(', ', $safePairs);

        return sprintf(
            get_lang(
                'Some subscriptions could not be executed because they reached the allowed user limit for the affected course. Users/Courses affected: %s'
            ),
            $list
        );
    }

    /**
     * Backward-compatible wrapper.
     *
     * @param int   $courseId
     * @param int[] $userIds
     */
    public static function wouldOperationExceedGlobalLimit(int $courseId, array $userIds): bool
    {
        return self::wouldOperationExceedUsersPerCourseLimit($courseId, $userIds);
    }

    /**
     * Backward-compatible wrapper.
     */
    public static function getGlobalLimitCancelMessage(): string
    {
        return self::getUsersPerCourseLimitCancelMessage((int) api_get_course_int_id());
    }

    /**
     * Backward-compatible wrapper.
     *
     * @param string[] $pairs
     */
    public static function getGlobalLimitPartialImportMessage(array $pairs): string
    {
        return self::getUsersPerCourseLimitPartialImportMessage($pairs);
    }
}
