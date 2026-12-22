<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CAssignment;
use Doctrine\ORM\QueryBuilder;

/**
 * Gradebook link to assignment item.
 *
 * @author Bert Steppé
 */
class AssignmentLink extends AbstractLink
{
    private $studpub_table;

    public function __construct()
    {
        parent::__construct();
        $this->set_type(LINK_ASSIGNMENT);
    }

    /**
     * @return string
     */
    public function get_type_name()
    {
        return get_lang('Assignments');
    }

    public function is_allowed_to_change_name()
    {
        return false;
    }

    /**
     * Generate an array of all exercises available.
     *
     * @return array 2-dimensional array - every element contains 2 subelements (id, name)
     */
    public function get_all_links()
    {
        if (empty($this->course_id)) {
            return [];
        }

        $sessionId = $this->get_session_id();
        $session = api_get_session_entity($sessionId);
        $repo = Container::getAssignmentRepository();
        $qb = $repo->findAllByCourse(api_get_course_entity($this->course_id), $session, null, 1, 'folder');
        $links = $qb->getQuery()->getResult();
        $cats = [];
        foreach ($links as $data) {
            $work_name = $data->getTitle();
            if (empty($work_name)) {
                $work_name = basename($data->getUrl());
            }
            $cats[] = [$data->getIid(), $work_name];
        }

        return $cats;
    }

    /**
     * Has anyone done this exercise yet ?
     */
    public function has_results()
    {
        $assignmentEntity = $this->getAssignment();

        if (empty($assignmentEntity)) {
            return '';
        }

        $session = api_get_session_entity($this->get_session_id());
        $course = api_get_course_entity($this->course_id);

        $qbOrResults = Container::getAssignmentRepository()
            ->getStudentAssignments($assignmentEntity, $course, $session);

        // In most cases this repository returns a QueryBuilder.
        if ($qbOrResults instanceof QueryBuilder) {
            $qbOrResults->setMaxResults(1);
            $one = $qbOrResults->getQuery()->getOneOrNullResult();

            return null !== $one;
        }

        // Fallback if it returns an array (older behavior).
        if (is_array($qbOrResults)) {
            return 0 !== count($qbOrResults);
        }

        return false;
    }

    /**
     * @param null $studentId
     *
     * @return array
     */
    public function calc_score($studentId = null, $type = null)
    {
        $studentId = (int) $studentId;
        $assignment = $this->getAssignment();

        if (empty($assignment)) {
            return [];
        }

        $session = api_get_session_entity($this->get_session_id());
        $course = api_get_course_entity($this->course_id);

        $qb = Container::getAssignmentRepository()
            ->getStudentAssignments(
                $assignment,
                $course,
                $session,
                null,
                $studentId ? api_get_user_entity($studentId) : null
            );

        // Safety net: ensure we only fetch submissions for the requested user.
        // This prevents a single student's grade from being shown for all users in gradebook.
        if (!empty($studentId) && $qb instanceof QueryBuilder) {
            $studentUser = api_get_user_entity($studentId);
            if ($studentUser) {
                $qb
                    ->andWhere('resource.user = :studentUser')
                    ->setParameter('studentUser', $studentUser);
            }
        }

        $order = api_get_setting('student_publication_to_take_in_gradebook');

        if ($qb instanceof QueryBuilder) {
            switch ($order) {
                case 'last':
                    $qb->orderBy('resource.sentDate', 'DESC');
                    break;
                case 'first':
                default:
                    $qb->orderBy('resource.iid', 'ASC');
                    break;
            }
        }

        // For 1 student
        if (!empty($studentId)) {
            if ($qb instanceof QueryBuilder) {
                $qb->setMaxResults(1);
                $data = $qb->getQuery()->getOneOrNullResult();
            } else {
                // Fallback if repository returns array
                $scores = is_array($qb) ? $qb : [];
                $data = $scores[0] ?? null;
            }

            if (empty($data)) {
                return [null, null];
            }

            // Prefer the submission qualification date; fallback to assignment date if needed.
            $date = null;
            if (method_exists($data, 'getDateOfQualification')) {
                $date = $data->getDateOfQualification();
            } elseif (method_exists($assignment, 'getDateOfQualification')) {
                $date = $assignment->getDateOfQualification();
            }

            return [
                $data->getQualification(),
                $assignment->getQualification(),
                $date ? api_get_local_time($date) : null,
                1,
            ];
        }

        // Multiple students
        $scores = ($qb instanceof QueryBuilder) ? $qb->getQuery()->getResult() : (is_array($qb) ? $qb : []);

        $students = [];
        $rescount = 0;
        $sum = 0;
        $bestResult = 0;
        $weight = 0;
        $sumResult = 0;

        foreach ($scores as $data) {
            $userId = $data->getUser()->getId();

            if (!array_key_exists($userId, $students)) {
                if (0 != $assignment->getQualification()) {
                    $students[$userId] = $data->getQualification();
                    $rescount++;
                    $sum += $data->getQualification() / $assignment->getQualification();
                    $sumResult += $data->getQualification();

                    if ($data->getQualification() > $bestResult) {
                        $bestResult = $data->getQualification();
                    }
                    $weight = $assignment->getQualification();
                }
            }
        }

        if (0 == $rescount) {
            return [null, null];
        }

        switch ($type) {
            case 'best':
                return [$bestResult, $weight];
            case 'average':
                return [$sumResult / $rescount, $weight];
            case 'ranking':
                return AbstractLink::getCurrentUserRanking($studentId, $students);
            default:
                return [$sum, $rescount];
        }
    }

    public function needs_name_and_description()
    {
        return false;
    }

    public function get_name()
    {
        $assignmentEntity = $this->getAssignment();
        $title = $assignmentEntity->getTitle();

        return empty($title) ? get_lang('Untitled') : $title;
    }

    public function get_description()
    {
        $assignmentEntity = $this->getAssignment();

        return $assignmentEntity->getDescription();
    }

    public function get_link()
    {
        $assignmentEntity = $this->getAssignment();

        if (
            !$assignmentEntity ||
            !method_exists($assignmentEntity, 'getResourceNode') ||
            null === $assignmentEntity->getResourceNode()
        ) {
            return '';
        }

        $nodeId = (int) $assignmentEntity->getResourceNode()->getId();

        $query = [
            'cid' => (int) $this->getCourseId(),
            'sid' => (int) $this->get_session_id(),
            'gid' => 0,
            'gradebook' => 'view',
        ];

        return api_get_path(WEB_PATH).'resources/assignment/'.$nodeId.'/?'.http_build_query($query);
    }

    public function needs_max()
    {
        return false;
    }

    public function needs_results()
    {
        return false;
    }

    public function is_valid_link()
    {
        $assignmentEntity = $this->getAssignment();

        return null !== $assignmentEntity;
    }

    public function get_icon_name()
    {
        return 'assignment';
    }

    public function save_linked_data()
    {
        $assignmentEntity = $this->getAssignment();

        if (empty($assignmentEntity)) {
            return '';
        }

        $weight = api_float_val($this->get_weight());
        $assignmentEntity->setWeight($weight);

        $repo = Container::getAssignmentRepository();
        $repo->update($assignmentEntity);
    }

    /**
     * @return string
     */
    public function delete_linked_data()
    {
        /*$data = $this->get_exercise_data();
        if (empty($data)) {
            return '';
        }*/

    }

    /**
     * Lazy load function to get the database table of the assignments.
     */
    private function get_studpub_table()
    {
        return $this->studpub_table = Database::get_course_table(TABLE_ASSIGNMENT);
    }

    private function getAssignment(): ?CAssignment
    {
        $repo = Container::getAssignmentRepository();
        if (!empty($this->get_ref_id())) {
            return $repo->find($this->get_ref_id());
        }

        return null;
    }
}
