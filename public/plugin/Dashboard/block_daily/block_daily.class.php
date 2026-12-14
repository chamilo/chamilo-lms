<?php
/**
 * This file is part of course block plugin for dashboard,
 * it should be required inside dashboard controller for showing it into dashboard interface from plattform.
 *
 * @author Marco Sousa original code
 * @author Julio Montoya class named was changed of name, and some minor changes
 */

/**
 * required files for getting data.
 */

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CourseBundle\Entity\CAttendance;

/**
 * This class is used like controller for this course block plugin,
 * the class name must be registered inside path.info file
 * (e.g: controller = "BlockDiario"), so dashboard controller will be instantiate it.
 */
class BlockDaily extends Block
{
    private $user_id;
    private $courses;
    private $permission = [HRM];

    /**
     * Constructor.
     */
    public function __construct($user_id)
    {
        $this->user_id = $user_id;
        $this->path = 'block_daily';
        if ($this->is_block_visible_for_user($user_id)) {
            $this->courses = CourseManager::get_courses_followed_by_hrm(
                $user_id
            );
        }
    }

    /**
     * This method check if a user is allowed to see the block inside dashboard interface.
     *
     * @param int $user_id User id
     *
     * @return bool Is block visible for user
     */
    public function is_block_visible_for_user($user_id)
    {
        $user_info = api_get_user_info($user_id);
        $user_status = $user_info['status'];
        $is_block_visible_for_user = false;
        if (UserManager::is_admin($user_id) || in_array(
                $user_status,
                $this->permission
            )
        ) {
            $is_block_visible_for_user = true;
        }

        return $is_block_visible_for_user;
    }

    /**
     * This method return content html containing information about courses and its position for showing it inside dashboard interface
     * it's important to use the name 'get_block' for beeing used from dashboard controller.
     *
     * @return array column and content html
     */
    public function get_block()
    {
        $column = 2;
        $data = [];

        $html = $this->getBlockCard(
            get_lang('Assessments and attendances'),
            $this->getContent()
        );

        $data['column'] = $column;
        $data['content_html'] = $html;

        return $data;
    }

    /**
     * This method return a content html, it's used inside get_block method for showing it inside dashboard interface.
     *
     * @return string content html
     */
    public function getContent()
    {
        $course_data = $this->get_course_information_data();
        $content = '<h4>'.get_lang('Your courses').'</h4>';
        $data_table = null;
        if (!empty($course_data)) {
            $data_table .= '<table class="data_table" width:"95%">';
            $data_table .= '<tr>
	    						<th>'.get_lang('Course title').'</th>
	    						<th width="20%">'.get_lang('Learners').'</th>
	    						<th width="20%">'.get_lang('Score').'</th>
	    						<th width="20%">'.get_lang('Attendances').'</th>
	    					</tr>';
            $i = 1;
            foreach ($course_data as $course) {
                if (0 == $i % 2) {
                    $class_tr = 'row_odd';
                } else {
                    $class_tr = 'row_even';
                }
                $data_table .= '<tr class="'.$class_tr.'">';
                if (!isset($course[3])) {
                    $course[3] = get_lang('Not available');
                }
                foreach ($course as $cell) {
                    $data_table .= '<td style="text-align:end;">'.$cell.'</td>';
                }
                $data_table .= '</tr>';
                $i++;
            }
            $data_table .= '</table>';
        } else {
            $data_table .= get_lang('There is no available information about your courses');
        }
        $content .= $data_table;
        if (!empty($course_data)) {
            $content .= '<div style="text-align:end;margin-top:10px;">
            <a href="'.api_get_path(WEB_CODE_PATH).'my_space/course.php">'.get_lang('See more').'</a></div>';
        }
        //$content .= '</div>';
        return $content;
    }

    /**
     * Get number of courses.
     *
     * @return int
     */
    public function get_number_of_courses()
    {
        return count($this->courses);
    }

    /**
     * Get course information data: one row per followed course with its title, its number of learners, the links
     * to the evaluations of its gradebook and the link to the printable sheet of its first attendance.
     *
     * @return array
     */
    public function get_course_information_data()
    {
        $course_data = [];

        foreach ((array) $this->courses as $row_course) {
            $courseId = (int) ($row_course['real_id'] ?? $row_course['id'] ?? 0);
            $course_info = api_get_course_info_by_id($courseId);
            if (empty($course_info)) {
                continue;
            }

            $attendance = $this->getFirstAttendance($courseId);
            if (null !== $attendance && 0 !== $attendance['qualifyMax']) {
                $attendanceCell = '<a href="'.api_get_path(WEB_PATH).'main/attendance/index.php?'.http_build_query([
                    'cidReq' => $course_info['code'],
                    'action' => 'attendance_sheet_print',
                    'attendance_id' => $attendance['id'],
                ]).'">'.Display::getMdiIcon(ActionIcon::PRINT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Print')).'</a>';
            } else {
                $attendanceCell = get_lang('Not available');
            }

            $links = [];
            foreach ($this->getGradebookEvaluations($courseId) as $evaluation) {
                $links[] = '<a href="'.api_get_path(WEB_PATH).'gradebook/redirect?'.http_build_query([
                    'view' => 'evaluation-results',
                    'cid' => $courseId,
                    'sid' => 0,
                    'gid' => 0,
                    'categoryId' => $evaluation['categoryId'],
                    'evaluationId' => $evaluation['id'],
                ]).'">'.htmlspecialchars($evaluation['title']).'</a>';
            }

            $course_data[] = [
                htmlspecialchars((string) $row_course['title']),
                $this->getStudentCount($courseId),
                [] !== $links ? implode(', ', $links) : get_lang('Not available'),
                $attendanceCell,
            ];
        }

        return $course_data;
    }

    /**
     * Number of learners subscribed to the course.
     */
    public function getStudentCount(int $courseId): int
    {
        return (int) Database::getManager()
            ->createQuery(
                'SELECT COUNT(cru.id) FROM '.CourseRelUser::class.' cru
                 WHERE IDENTITY(cru.course) = :courseId AND cru.status = :status'
            )
            ->setParameter('courseId', $courseId)
            ->setParameter('status', STUDENT)
            ->getSingleScalarResult();
    }

    /**
     * The first active attendance of the course (base context, live link), or null when there is none.
     *
     * @return array{id: int, qualifyMax: int}|null
     */
    public function getFirstAttendance(int $courseId): ?array
    {
        $row = Database::getManager()
            ->createQuery(
                'SELECT a.iid AS id, a.attendanceQualifyMax AS qualifyMax
                 FROM '.CAttendance::class.' a
                 INNER JOIN a.resourceNode rn
                 INNER JOIN rn.resourceLinks rl
                 WHERE a.active = 1 AND IDENTITY(rl.course) = :courseId AND rl.session IS NULL AND rl.deletedAt IS NULL
                 ORDER BY a.iid ASC'
            )
            ->setParameter('courseId', $courseId)
            ->setMaxResults(1)
            ->getOneOrNullResult();

        return null === $row ? null : ['id' => (int) $row['id'], 'qualifyMax' => (int) $row['qualifyMax']];
    }

    /**
     * The evaluations of the gradebook of the course: the last root category of the base context.
     *
     * @return list<array{id: int, title: string, categoryId: int}>
     */
    public function getGradebookEvaluations(int $courseId): array
    {
        $em = Database::getManager();
        $categoryId = $em
            ->createQuery(
                'SELECT c.id FROM '.GradebookCategory::class.' c
                 WHERE IDENTITY(c.course) = :courseId AND c.parent IS NULL AND c.session IS NULL
                 ORDER BY c.id DESC'
            )
            ->setParameter('courseId', $courseId)
            ->setMaxResults(1)
            ->getOneOrNullResult();
        if (null === $categoryId) {
            return [];
        }

        $rows = $em
            ->createQuery(
                'SELECT e.id, e.title FROM '.GradebookEvaluation::class.' e
                 WHERE IDENTITY(e.category) = :categoryId ORDER BY e.id ASC'
            )
            ->setParameter('categoryId', (int) $categoryId['id'])
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'title' => (string) $row['title'], 'categoryId' => (int) $categoryId['id']],
            $rows
        );
    }
}
