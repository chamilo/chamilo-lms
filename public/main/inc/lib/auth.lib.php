<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\CourseRelUser;

/**
 * Class Auth
 * Auth can be used to instantiate objects or as a library to manage courses
 * This file contains a class used like library provides functions for auth tool.
 * It's also used like model to courses_controller (MVC pattern).
 *
 * @author Christian Fasanando <christian1827@gmail.com>
 */
class Auth
{
    /**
     * Constructor.
     */
    public function __construct()
    {
    }

    /**
     * This function get all the courses in the particular user category.
     *
     * @param bool $hidePrivate
     *
     * @return array
     */
    public function getCoursesInCategory($hidePrivate = true)
    {
        $user_id = api_get_user_id();

        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select(
                'course.id AS real_id',
                'course.code',
                'course.visual_code',
                'course.subscribe AS subscr',
                'course.unsubscribe AS unsubscr',
                'course.title AS title',
                'course.tutor_name AS tutor',
                'course.directory',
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
            ->where('course_rel_user.user_id = :userId')
            ->andWhere('course_rel_user.relation_type <> :rrhh')
            ->setParameter('userId', (int) $user_id)
            ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
            ->orderBy('course_rel_user.user_course_cat')
            ->addOrderBy('course_rel_user.sort', 'ASC');
        CoursesAndSessionsCatalog::applyAvoidCourseCondition($qb);
        CourseManager::applyCourseVisibilityCondition($qb, 'course', true, $hidePrivate);
        $result = $qb->executeQuery();
        $data = [];
        while ($course = Database::fetch_array($result)) {
            $data[$course['user_course_cat']][] = $course;
        }

        return $data;
    }

    /**
     * unsubscribe the user from a given course.
     *
     * @param string $course_code
     *
     * @return bool True if it success
     */
    public function remove_user_from_course($course_code, $sessionId = 0)
    {
        // protect variables
        $current_user_id = api_get_user_id();
        $course_code = Database::escape_string($course_code);
        $result = true;

        $courseInfo = api_get_course_info($course_code);
        // Check if course can be unsubscribe
        if (!$courseInfo['unsubscribe']) {
            return false;
        }
        $courseId = $courseInfo['real_id'];

        // we check (once again) if the user is not course administrator
        // because the course administrator cannot unsubscribe himself
        // (s)he can only delete the course
        $number_of_rows = (int) Database::getManager()->createQueryBuilder()
            ->select('COUNT(cru.id)')
            ->from(CourseRelUser::class, 'cru')
            ->where('cru.user = :userId')
            ->andWhere('cru.course = :courseId')
            ->andWhere('cru.status = :status')
            ->setParameter('userId', (int) $current_user_id)
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('status', COURSEMANAGER)
            ->getQuery()
            ->getSingleScalarResult()
        ;
        if ($number_of_rows > 0) {
            $result = false;
        }

        if ($result) {
            CourseManager::unsubscribe_user($current_user_id, $course_code, $sessionId);
        }

        return $result;
    }
}
