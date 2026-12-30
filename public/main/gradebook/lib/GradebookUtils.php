<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\GradebookComment;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\GradebookLinkevalLog;
use Chamilo\CoreBundle\Entity\GradebookResult;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\ObjectIcon;
use Chamilo\CoreBundle\Enums\StateIcon;
use Chamilo\CoreBundle\Enums\ToolIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CForumThread;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;

/**
 * Class GradebookUtils.
 */
class GradebookUtils
{
    /**
     * Adds a resource to the unique gradebook of a given course.
     *
     * @param int
     * @param int $courseId Course ID
     * @param int     Resource type (use constants defined in linkfactory.class.php)
     * @param int     Resource ID in the corresponding tool
     * @param string  Resource name to show in the gradebook
     * @param int     Resource weight to set in the gradebook
     * @param int     Resource max
     * @param string  Resource description
     * @param int     Visibility (0 hidden, 1 shown)
     * @param int     Session ID (optional or 0 if not defined)
     * @param int
     * @param int $resource_type
     *
     * @return bool True on success, false on failure
     * @throws Exception
     */
    public static function add_resource_to_course_gradebook(
        int $category_id,
        int $courseId,
        string $resource_type,
        int $resource_id,
        ?string $resource_name = '',
        ?int $weight = 0,
        ?int $max = 0,
        ?string $resource_description = '',
        ?int $visible = 0,
        ?int $session_id = 0,
        ?int $link_id = null
    ): bool
    {
        $link = LinkFactory::create($resource_type);
        $link->set_user_id(api_get_user_id());
        $link->setCourseId($courseId);

        if (empty($category_id)) {
            return false;
        }
        $link->set_category_id($category_id);
        if ($link->needs_name_and_description()) {
            $link->set_name($resource_name);
        } else {
            $link->set_ref_id($resource_id);
        }
        $link->set_weight($weight);

        if ($link->needs_max()) {
            $link->set_max($max);
        }
        if ($link->needs_name_and_description()) {
            $link->set_description($resource_description);
        }

        $link->set_visible(empty($visible) ? 0 : 1);

        if (!empty($session_id)) {
            $link->set_session_id($session_id);
        }
        $link->add();

        return true;
    }

    /**
     * Update a resource weight.
     *
     * @param int   $link_id Link/Resource ID
     * @param int   $courseId
     * @param float $weight
     *
     * @return bool false on error, true on success
     * @throws Exception
     */
    public static function updateResourceFromCourseGradebook(
        int $link_id,
        int $courseId,
        float $weight
    ): bool
    {
        if (!empty($link_id) && !empty($courseId)) {
            Container::getEntityManager()->createQueryBuilder()
                ->update(GradebookLink::class, 'l')
                ->set('l.weight', ':weight')
                ->where('l.id = :id')
                ->andWhere('l.course = :course')
                ->setParameter('weight', $weight)
                ->setParameter('id', $link_id)
                ->setParameter('course', $courseId)
                ->getQuery()
                ->execute()
            ;
        }

        return true;
    }

    /**
     * Remove a resource from the unique gradebook of a given course.
     *
     * @param    int     Link/Resource ID
     *
     * @return bool false on error, true on success
     */
    public static function remove_resource_from_course_gradebook($link_id)
    {
        if (empty($link_id)) {
            return false;
        }

        // TODO find the corresponding category (the first one for this course, ordered by ID)
        Container::getEntityManager()->createQueryBuilder()
            ->delete(GradebookLink::class, 'l')
            ->where('l.id = :id')
            ->setParameter('id', (int) $link_id)
            ->getQuery()
            ->execute()
        ;

        return true;
    }

    /**
     * Block students.
     */
    public static function block_students()
    {
        $sessionId = api_get_session_id();
        if (empty($sessionId)) {
            if (!api_is_allowed_to_edit()) {
                api_not_allowed();
            }
        } else {
            $isCoach = api_is_coach(api_get_session_id(), api_get_course_int_id());
            if (false === $isCoach) {
                if (!api_is_allowed_to_edit()) {
                    api_not_allowed();
                }
            }
        }
    }

    /**
     * Whether the current user may act on one specific gradebook category/evaluation/link, given the
     * course, session and owner it actually belongs to.
     *
     * block_students() only checks the caller's ambient role, not a relationship to the item being acted
     * on -- and gradebook.php runs with $cidReset set, so there is no ambient course/session at all there.
     * A teacher anywhere, or (when session.session_admins_edit_courses_content is on) a session admin of
     * ANY session, passes block_students() unconditionally. Every action that loads its target purely by
     * id must also call this, scoped to that target, or it can act on a category/evaluation/link that
     * belongs to a course/session it does not actually manage.
     */
    public static function canManageGradebookItem(?int $courseId, ?int $sessionId, ?int $ownerId = null): bool
    {
        if (api_is_platform_admin()) {
            return true;
        }
        if (empty($courseId)) {
            // No course to scope to at all: a personal item, manageable only by whoever created it.
            return !empty($ownerId) && $ownerId === api_get_user_id();
        }
        if (!empty($sessionId)) {
            return SessionManager::canManageSessionId($sessionId) || api_is_coach($sessionId, $courseId);
        }

        return CourseManager::isCourseTeacher(api_get_user_id(), $courseId);
    }

    /**
     * Dependencies of a gradebook category on other courses, as shown in the category edit form of
     * admin/gradebook_list.php.
     *
     * @return array{depends: ?string, minimum_to_validate: ?string, gradebooks_to_validate_in_dependence: ?string}|false
     */
    public static function getCategoryDependencyData(int $categoryId): array|false
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'c.depends AS depends',
                'c.minimumToValidate AS minimum_to_validate',
                'c.gradeBooksToValidateInDependence AS gradebooks_to_validate_in_dependence'
            )
            ->from(GradebookCategory::class, 'c')
            ->where('c.id = :id')
            ->setParameter('id', $categoryId)
            ->getQuery()
            ->getArrayResult();

        return $rows[0] ?? false;
    }

    /**
     * Evaluations of a gradebook category ordered by title, as listed by gradebook_edit_all.php.
     *
     * @return array<int, array{id: int, title: string, weight: float}>
     */
    public static function getEvaluationRowsOfCategory(int $categoryId): array
    {
        return Container::getEntityManager()->createQueryBuilder()
            ->select('e.id AS id', 'e.title AS title', 'e.weight AS weight')
            ->from(GradebookEvaluation::class, 'e')
            ->where('IDENTITY(e.category) = :categoryId')
            ->setParameter('categoryId', $categoryId)
            ->orderBy('e.title', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * The links (id, type, weight) of a gradebook category, in creation order.
     *
     * @return array<int, array{id: int, type: int, weight: float}>
     */
    public static function getCategoryLinkRows(int $categoryId): array
    {
        return Database::getManager()->createQueryBuilder()
            ->select('l.id AS id', 'l.type AS type', 'l.weight AS weight')
            ->from(GradebookLink::class, 'l')
            ->where('IDENTITY(l.category) = :categoryId')
            ->orderBy('l.id')
            ->setParameter('categoryId', $categoryId)
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * Saves the weights posted by the "Weight in report" form of gradebook_edit_all.php: only the links and the
     * evaluations of the given category are touched, whatever ids the request carries. The form is a hand-built one
     * (legacy page, no route for CsrfProtectionListener): nothing is written unless the POST carries the session token.
     *
     * @param array $post The posted values: "link" and "evaluation", weights by id
     *
     * @return bool false when the token is missing or wrong (nothing was written)
     */
    public static function saveSubmittedWeights(int $categoryId, array $post): bool
    {
        if (!Security::check_token('post')) {
            return false;
        }

        $postedLinks = isset($post['link']) && is_array($post['link']) ? $post['link'] : [];
        $postedEvaluations = isset($post['evaluation']) && is_array($post['evaluation']) ? $post['evaluation'] : [];

        $linkIds = Container::getEntityManager()->createQueryBuilder()
            ->select('l.id')
            ->from(GradebookLink::class, 'l')
            ->where('IDENTITY(l.category) = :categoryId')
            ->setParameter('categoryId', $categoryId)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        foreach ($linkIds as $linkId) {
            $linkId = (int) $linkId;
            if (isset($postedLinks[$linkId]) && is_scalar($postedLinks[$linkId])) {
                self::updateLinkWeight($linkId, self::getLinkResourceName($linkId), trim((string) $postedLinks[$linkId]));
            }
        }

        foreach (self::getEvaluationRowsOfCategory($categoryId) as $evaluation) {
            $evaluationId = (int) $evaluation['id'];
            if (isset($postedEvaluations[$evaluationId]) && is_scalar($postedEvaluations[$evaluationId])) {
                self::updateEvaluationWeight($evaluationId, api_float_val(trim((string) $postedEvaluations[$evaluationId])));
            }
        }

        return true;
    }

    /**
     * Sets the weight kept in an attendance sheet when its gradebook link is edited (gradebook_edit_link.php).
     */
    public static function setAttendanceWeight(int $attendanceId, float $weight): void
    {
        Container::getEntityManager()->createQueryBuilder()
            ->update(CAttendance::class, 'a')
            ->set('a.attendanceWeight', ':weight')
            ->where('a.iid = :attendanceId')
            ->setParameter('weight', $weight)
            ->setParameter('attendanceId', $attendanceId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Sets the weight kept in a forum thread when its gradebook link is edited (gradebook_edit_link.php).
     */
    public static function setForumThreadWeight(int $threadId, float $weight): void
    {
        Container::getEntityManager()->createQueryBuilder()
            ->update(CForumThread::class, 't')
            ->set('t.threadWeight', ':weight')
            ->where('t.iid = :threadId')
            ->setParameter('weight', $weight)
            ->setParameter('threadId', $threadId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Name of the resource (test, assignment, lesson, forum thread, attendance, survey) a gradebook link points to,
     * as listed by gradebook_edit_all.php. Empty when the link does not exist.
     */
    public static function getLinkResourceName(int $linkId): string
    {
        $links = LinkFactory::load($linkId);
        if (empty($links)) {
            return '';
        }

        return (string) $links[0]->get_name();
    }

    /**
     * Clears the qualification kept in a forum thread when its gradebook link is deleted (gradebook/index.php).
     */
    public static function resetForumThreadQualification(int $threadId): void
    {
        Container::getEntityManager()->createQueryBuilder()
            ->update(CForumThread::class, 't')
            ->set('t.threadQualifyMax', 0)
            ->set('t.threadWeight', 0)
            ->set('t.threadTitleQualify', ':title')
            ->where('t.iid = :threadId')
            ->setParameter('title', '')
            ->setParameter('threadId', $threadId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Number of gradebook links of the course (all gradebooks) pointing to a forum thread resource node
     * (gradebook/gradebook_add_link.php).
     */
    public static function countForumThreadLinks(int $resourceNodeId, int $courseId): int
    {
        return (int) Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(l.id)')
            ->from(GradebookLink::class, 'l')
            ->where('IDENTITY(l.resourceNode) = :nodeId')
            ->andWhere('IDENTITY(l.course) = :courseId')
            ->andWhere('l.type = 5')
            ->setParameter('nodeId', $resourceNodeId)
            ->setParameter('courseId', $courseId)
            ->getQuery()
            ->getSingleScalarResult()
        ;
    }

    /**
     * Stores in a forum thread the weight and the title it is graded with (gradebook/gradebook_add_link.php).
     */
    public static function setForumThreadQualification(int $threadId, float $weight, string $title): void
    {
        Container::getEntityManager()->createQueryBuilder()
            ->update(CForumThread::class, 't')
            ->set('t.threadQualifyMax', ':weight')
            ->set('t.threadWeight', ':weight')
            ->set('t.threadTitleQualify', ':title')
            ->where('t.iid = :threadId')
            ->setParameter('weight', $weight)
            ->setParameter('title', $title)
            ->setParameter('threadId', $threadId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Rows of the history of an evaluation or of a link: title, description, weight, visible, type, created_at,
     * then the id of the user who changed it ($type 'evaluation') or his username ($type 'link').
     * Rows without author are not listed.
     *
     * @return array<int, array<int, mixed>>
     */
    public static function getLinkEvalLogRows(int $linkEvalId, string $type): array
    {
        $type = 'link' === $type ? 'link' : 'evaluation';
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('le.title', 'le.description', 'le.weight', 'le.visible', 'le.type', 'le.createdAt')
            ->addSelect('link' === $type ? 'us.username AS author' : 'us.id AS author')
            ->from(GradebookLinkevalLog::class, 'le')
            ->innerJoin('le.user', 'us')
            ->where('le.idLinkevalLog = :id')
            ->andWhere('le.type = :type')
            ->setParameter('id', $linkEvalId)
            ->setParameter('type', $type)
            ->orderBy('le.id', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_map(
            static fn (array $row): array => [
                $row['title'],
                $row['description'],
                $row['weight'],
                null === $row['visible'] ? null : (int) $row['visible'],
                $row['type'],
                $row['createdAt']->format('Y-m-d H:i:s'),
                $row['author'],
            ],
            $rows
        );
    }

    /**
     * Clears the qualification kept in an attendance sheet when its gradebook link is deleted (gradebook/index.php).
     */
    public static function resetAttendanceQualification(int $attendanceId): void
    {
        Container::getEntityManager()->createQueryBuilder()
            ->update(CAttendance::class, 'a')
            ->set('a.attendanceWeight', 0)
            ->set('a.attendanceQualifyTitle', ':title')
            ->where('a.iid = :attendanceId')
            ->setParameter('title', '')
            ->setParameter('attendanceId', $attendanceId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Tells whether a gradebook category (root or sub-category) belongs to the given course and session
     * (0 for the base course), the rule of the API (GradebookContextResolver). Every page that takes a
     * category id from the request must check this before reading or writing through
     * Category::load()/save()/delete_all()/move_to_cat()...
     */
    public static function categoryBelongsToCourse(int $categoryId, int $courseId, int $sessionId): bool
    {
        return self::rowBelongsToCourse('gradebook_category', $categoryId, $courseId, $sessionId);
    }

    /**
     * Tells whether a gradebook evaluation belongs to the given course and to a category of the given session.
     */
    public static function evaluationBelongsToCourse(int $evaluationId, int $courseId, int $sessionId): bool
    {
        return self::rowBelongsToCourse('gradebook_evaluation', $evaluationId, $courseId, $sessionId);
    }

    /**
     * Tells whether a gradebook link belongs to the given course and to a category of the given session.
     */
    public static function linkBelongsToCourse(int $linkId, int $courseId, int $sessionId): bool
    {
        return self::rowBelongsToCourse('gradebook_link', $linkId, $courseId, $sessionId);
    }

    /**
     * Tells whether a gradebook result (a score of one user in one evaluation) belongs to the given course
     * and session.
     */
    public static function resultBelongsToCourse(int $resultId, int $courseId, int $sessionId): bool
    {
        if ($resultId <= 0 || $courseId <= 0) {
            return false;
        }

        $found = Database::getManager()->getConnection()->fetchOne(
            'SELECT r.id
             FROM gradebook_result r
             INNER JOIN gradebook_evaluation e ON e.id = r.evaluation_id
             INNER JOIN gradebook_category c ON c.id = e.category_id
             WHERE r.id = :id AND e.c_id = :cid AND COALESCE(c.session_id, 0) = :sid
             LIMIT 1',
            ['id' => $resultId, 'cid' => $courseId, 'sid' => $sessionId]
        );

        return false !== $found;
    }

    /**
     * Restricts the query builder (a DBAL one, on gradebook_evaluation/gradebook_link or an alias of them) to the
     * rows of the courses the user teaches, or coaches inside a session. It replaces the old creator filter
     * (user_id column), which the tables no longer have. A user without such course matches nothing.
     * The user id is bound; the column must be a plain (alias-qualified) identifier, c_id otherwise.
     */
    public static function applyTaughtCourses(DbalQueryBuilder $qb, int $userId, string $column = 'c_id'): DbalQueryBuilder
    {
        if (!preg_match('/^[a-z_.]+$/', $column)) {
            $column = 'c_id';
        }

        $connection = $qb->getConnection();
        $taught = $connection->createQueryBuilder()
            ->select('cu.c_id')
            ->from('course_rel_user', 'cu')
            ->where('cu.user_id = :taught_user_id')
            ->andWhere('cu.status = :taught_manager_status')
            ->getSQL();
        $coached = $connection->createQueryBuilder()
            ->select('sc.c_id')
            ->from('session_rel_course_rel_user', 'sc')
            ->where('sc.user_id = :taught_user_id')
            ->andWhere('sc.status = :taught_coach_status')
            ->getSQL();

        return $qb
            ->andWhere($qb->expr()->or($column.' IN ('.$taught.')', $column.' IN ('.$coached.')'))
            ->setParameter('taught_user_id', $userId)
            ->setParameter('taught_manager_status', COURSEMANAGER)
            ->setParameter('taught_coach_status', 2)
        ;
    }

    /**
     * Tells whether a certificate was issued for a category of the given course.
     */
    public static function certificateBelongsToCourse(int $certificateId, int $courseId, int $sessionId): bool
    {
        if ($certificateId <= 0 || $courseId <= 0) {
            return false;
        }

        $found = Database::getManager()->getConnection()->fetchOne(
            'SELECT gc.id
             FROM gradebook_certificate gc
             INNER JOIN gradebook_category c ON c.id = gc.cat_id
             WHERE gc.id = :id AND c.c_id = :cid AND COALESCE(c.session_id, 0) = :sid
             LIMIT 1',
            ['id' => $certificateId, 'cid' => $courseId, 'sid' => $sessionId]
        );

        return false !== $found;
    }

    /**
     * Page guard: stops the request (api_not_allowed) unless the gradebook element of the given kind
     * (CATE, EVAL, LINK) belongs to the current course and session. Platform admins are not restricted. Category 0 is the
     * virtual root of the course and holds no data, so it is accepted.
     */
    public static function protectElementInCurrentCourse(string $kind, $id): void
    {
        $id = (int) $id;
        if (api_is_platform_admin()) {
            return;
        }
        if ('CATE' === $kind && 0 === $id) {
            return;
        }
        $courseId = (int) api_get_course_int_id();
        $sessionId = (int) api_get_session_id();
        $allowed = match ($kind) {
            'CATE' => self::categoryBelongsToCourse($id, $courseId, $sessionId),
            'EVAL' => self::evaluationBelongsToCourse($id, $courseId, $sessionId),
            'LINK' => self::linkBelongsToCourse($id, $courseId, $sessionId),
            default => false,
        };
        if (!$allowed) {
            api_not_allowed(true);
        }
    }

    private static function rowBelongsToCourse(string $table, int $id, int $courseId, int $sessionId): bool
    {
        if ($id <= 0 || $courseId <= 0) {
            return false;
        }
        if (!in_array($table, ['gradebook_category', 'gradebook_evaluation', 'gradebook_link'], true)) {
            return false;
        }

        // The session is the one of the category: evaluations and links hold no session of their own.
        $sql = 'gradebook_category' === $table
            ? 'SELECT t.id FROM gradebook_category t
               WHERE t.id = :id AND t.c_id = :cid AND COALESCE(t.session_id, 0) = :sid LIMIT 1'
            : 'SELECT t.id FROM '.$table.' t
               INNER JOIN gradebook_category c ON c.id = t.category_id
               WHERE t.id = :id AND t.c_id = :cid AND COALESCE(c.session_id, 0) = :sid LIMIT 1';

        $found = Database::getManager()->getConnection()->fetchOne(
            $sql,
            ['id' => $id, 'cid' => $courseId, 'sid' => $sessionId]
        );

        return false !== $found;
    }

    /**
     * Builds an img tag for a gradebook item.
     */
    public static function build_type_icon_tag($kind, $style = null)
    {
        return Display::getMdiIcon(
            self::get_icon_file_name($kind),
            'ch-tool-icon',
            $style,
            ICON_SIZE_SMALL
        );
    }

    /**
     * Returns the icon filename for a gradebook item.
     *
     * @param string $type value returned by a gradebookitem's get_icon_name()
     *
     * @return string
     */
    public static function get_icon_file_name($type)
    {
        switch ($type) {
            case 'cat':
                $icon = ToolIcon::GRADEBOOK;
                break;
            case 'evalempty':
                $icon = 'table';
                break;
            case 'evalnotempty':
                $icon = 'table-check';
                break;
            case 'exercise':
            case LINK_EXERCISE:
                $icon = ObjectIcon::TEST;
                break;
            case 'learnpath':
            case LINK_LEARNPATH:
                $icon = ObjectIcon::LP;
                break;
            case 'assignment':
            case LINK_ASSIGNMENT:
                $icon = ObjectIcon::ASSIGNMENT;
                break;
            case 'link':
                $icon = ObjectIcon::LINK;
                break;
            case 'forum':
            case LINK_FORUM_THREAD:
                $icon = ObjectIcon::FORUM_THREAD;
                break;
            case 'attendance':
            case LINK_ATTENDANCE:
                $icon = ObjectIcon::ATTENDANCE;
                break;
            case 'survey':
            case LINK_SURVEY:
                $icon = ObjectIcon::SURVEY;
                break;
            case 'dropbox':
            case LINK_DROPBOX:
                $icon = ToolIcon::DROPBOX;
                break;
            default:
                $icon = ObjectIcon::LINK;
                break;
        }

        return $icon;
    }

    /**
     * Builds the course or platform admin icons to edit a category.
     *
     * @param Category $cat       category
     * @param Category $selectcat id of selected category
     *
     * @return string
     */
    public static function build_edit_icons_cat($cat, $selectcat)
    {
        $show_message = Category::show_message_resource_delete($cat->getCourseId());
        $grade_model_id = $selectcat->get_grade_model_id();
        $selectcat = $selectcat->get_id();
        $modify_icons = null;

        if ('' === $show_message) {
            $modify_icons .= '<a class="view_children" data-cat-id="'.$cat->get_id().'" href="javascript:void(0);">'.
                Display::getMdiIcon(
                    ActionIcon::VIEW_MORE,
                    'ch-tool-icon',
                    '',
                    ICON_SIZE_SMALL,
                    get_lang('Show')
                ).
                '</a>';

            if (!api_is_allowed_to_edit(null, true)) {
                $modify_icons .= Display::url(
                    Display::getMdiIcon(
                        StateIcon::LIST_VIEW,
                        'ch-tool-icon',
                        null,
                        ICON_SIZE_SMALL,
                        get_lang('List View')
                    ),
                    'personal_stats.php?'.http_build_query([
                        'selectcat' => $cat->get_id(),
                    ]).'&'.api_get_cidreq(),
                    [
                        'class' => 'ajax',
                        'data-title' => get_lang('List View'),
                    ]
                );
            }

            $courseParams = api_get_cidreq_params(
                $cat->getCourseId(),
                $cat->get_session_id()
            );

            if (api_is_allowed_to_edit(null, true)) {
                // Shared CSRF token for the destructive GET links below.
                $token = Security::get_existing_token();
                // Locking button
                if ('true' == api_get_setting('gradebook_locking_enabled')) {
                    if ($cat->is_locked()) {
                        if (api_is_platform_admin()) {
                            $modify_icons .= '&nbsp;<a onclick="javascript:if (!confirm(\''.addslashes(get_lang('Are you sure you want to unlock this element?')).'\')) return false;" href="'.api_get_self().'?'.api_get_cidreq().'&category_id='.$cat->get_id().'&action=unlock&sec_token='.$token.'">'.
                                Display::getMdiIcon(ActionIcon::LOCK, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Unlock evaluation.')).'</a>';
                        } else {
                            $modify_icons .= '&nbsp;<a href="#">'.
                                Display::getMdiIcon(ActionIcon::LOCK, 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('This assessment has been locked. You cannot unlock it. If you really need to unlock it, please contact the platform administrator, explaining the reason why you would need to do that (it might otherwise be considered as fraud attempt).')).'</a>';
                        }
                        $modify_icons .= '&nbsp;<a href="gradebook_flatview.php?export_pdf=category&selectcat='.$cat->get_id().'" >'.Display::getMdiIcon(ActionIcon::EXPORT_PDF, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Export to PDF')).'</a>';
                    } else {
                        $modify_icons .= '&nbsp;<a onclick="javascript:if (!confirm(\''.addslashes(get_lang('Are you sure you want to lock this item? After locking this item you can\'t edit the user results. To unlock it, you need to contact the platform administrator.')).'\')) return false;" href="'.api_get_self().'?'.api_get_cidreq().'&category_id='.$cat->get_id().'&action=lock&sec_token='.$token.'">'.
                            Display::getMdiIcon(ActionIcon::UNLOCK, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Lock evaluation')).'</a>';
                        $modify_icons .= '&nbsp;<a href="#" >'.
                            Display::getMdiIcon(ActionIcon::EXPORT_PDF, 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('Export to PDF')).'</a>';
                    }
                }

                if (empty($grade_model_id) || -1 == $grade_model_id) {
                    if ($cat->is_locked() && !api_is_platform_admin()) {
                        $modify_icons .= Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('Edit'));
                    } else {
                        $modify_icons .= '<a href="/gradebook/redirect?view=overview&editcat='.$cat->get_id().'&'.$courseParams.'">'.
                            Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Edit')).'</a>';
                    }
                }

                $modify_icons .= '<a href="/gradebook/redirect?view=weights&selectcat='.$cat->get_id().'&'.$courseParams.'">'.
                    Display::getMdiIcon('percent-box', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Weight in Report')).'</a>';

                $modify_icons .= '<a href="gradebook_flatview.php?selectcat='.$cat->get_id().'&'.$courseParams.'">'.
                    Display::getMdiIcon('format-list-text', 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('List View')).'</a>';

                if ($cat->is_locked() && !api_is_platform_admin()) {
                    $modify_icons .= Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('Delete all'));
                } else {
                    $modify_icons .= '&nbsp;<a href="'.api_get_self().'?deletecat='.$cat->get_id().'&selectcat='.$selectcat.'&sec_token='.$token.'&'.$courseParams.'" onclick="return confirmation();">'.
                        Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Delete all')).
                        '</a>';
                }
            }

            return $modify_icons;
        }
    }

    /**
     * Builds the course or platform admin icons to edit an evaluation.
     *
     * @param Evaluation $eval      evaluation object
     * @param int        $selectcat id of selected category
     *
     * @return string
     */
    public static function build_edit_icons_eval($eval, $selectcat)
    {
        $is_locked = $eval->is_locked();
        $message_eval = Category::show_message_resource_delete($eval->getCourseId());
        $courseParams = api_get_cidreq_params($eval->getCourseId(), $eval->getSessionId());

        if ('' === $message_eval && api_is_allowed_to_edit(null, true)) {
            if ($is_locked && !api_is_platform_admin()) {
                $modify_icons = Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('Edit'));
            } else {
                $modify_icons = '<a href="/gradebook/redirect?view=overview&editeval='.$eval->get_id().'&'.$courseParams.'">'.
                    Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Edit weight')).
                    '</a>';
            }

            if (api_is_allowed_to_edit(null, true)) {
                $modify_icons .= '&nbsp;<a href="/gradebook/redirect?view=history&kind=evaluation&visiblelog='.$eval->get_id().'&selectcat='.$selectcat.' &'.$courseParams.'">'.
                    Display::getMdiIcon(ActionIcon::VIEW_DETAILS, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Assessment history')).
                    '</a>';

                $allowStats = ('true' === api_get_setting('gradebook.allow_gradebook_stats'));
                if ($allowStats) {
                    $modify_icons .= Display::url(
                        Display::getMdiIcon(ActionIcon::REFRESH, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Generate statistics')),
                        api_get_self().'?itemId='.$eval->get_id().'&action=generate_eval_stats&selectcat='.$selectcat.'&'.$courseParams
                    );
                }
            }

            if ($is_locked && !api_is_platform_admin()) {
                $modify_icons .= '&nbsp;'.
                    Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('Delete'));
            } else {
                $modify_icons .= '&nbsp;<a href="'.api_get_self().'?deleteeval='.$eval->get_id().'&selectcat='.$selectcat.'&sec_token='.Security::get_existing_token().'&'.$courseParams.'" onclick="return confirmation();">'.
                    Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Delete')).
                    '</a>';
            }

            return $modify_icons;
        }
    }

    /**
     * Builds the course or platform admin icons to edit a link.
     *
     * @param AbstractLink $link
     * @param int          $selectcat id of selected category
     *
     * @return string
     */
    public static function build_edit_icons_link($link, $selectcat)
    {
        $message_link = Category::show_message_resource_delete($link->getCourseId());
        $is_locked = $link->is_locked();
        $modify_icons = null;

        if (!api_is_allowed_to_edit(null, true)) {
            return null;
        }

        $courseParams = api_get_cidreq_params($link->getCourseId(), $link->get_session_id());

        if ('' === $message_link) {
            if ($is_locked && !api_is_platform_admin()) {
                $modify_icons = Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('Edit'));
            } else {
                $modify_icons = '<a href="/gradebook/redirect?view=overview&editlink='.$link->get_id().'&'.$courseParams.'">'.
                    Display::getMdiIcon(ActionIcon::EDIT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Edit weight')).
                    '</a>';
            }

            $modify_icons .= '&nbsp;<a href="/gradebook/redirect?view=history&kind=link&visiblelink='.$link->get_id().'&selectcat='.$selectcat.'&'.$courseParams.'">'.
                Display::getMdiIcon(
                    ActionIcon::VIEW_DETAILS,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('Assessment history')
                ).
                '</a>';

            $allowStats = ('true' === api_get_setting('gradebook.allow_gradebook_stats'));
            if ($allowStats && LINK_EXERCISE == $link->get_type()) {
                $modify_icons .= Display::url(
                    Display::getMdiIcon(ActionIcon::REFRESH, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Generate statistics')),
                    api_get_self().'?itemId='.$link->get_id().'&action=generate_link_stats&selectcat='.$selectcat.'&'.$courseParams
                );
            }

            //If a work is added in a gradebook you can only delete the link in the work tool
            if ($is_locked && !api_is_platform_admin()) {
                $modify_icons .= '&nbsp;'.
                    Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon-disabled', null, ICON_SIZE_SMALL, get_lang('Delete'));
            } else {
                $modify_icons .= '&nbsp;
                <a
                    href="'.api_get_self().'?deletelink='.$link->get_id().'&selectcat='.$selectcat.'&sec_token='.Security::get_existing_token().'&'.$courseParams.'"
                    onclick="return confirmation();">'.
                    Display::getMdiIcon(ActionIcon::DELETE, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Delete')).
                    '</a>';
            }

            return $modify_icons;
        }
    }

    /**
     * Checks if a resource is in the unique gradebook of a given course.
     *
     * @param int    $courseId Course ID
     * @param int    $resource_type Resource type (use constants defined in linkfactory.class.php)
     * @param int    $resource_id Resource ID in the corresponding tool
     * @param ?int    $session_id Session ID (optional -  0 if not defined) (WARNING: not yet implemented)
     *
     * @return array false on error or array of resource
     * @throws Exception
     */
    public static function isResourceInCourseGradebook(
        int $courseId,
        int $resource_type,
        int $resource_id,
        ?int $session_id
    ): array
    {
        if (empty($courseId) or empty($resource_type) or empty($resource_id)) {
            return [];
        }

        $resourceNodeId = AbstractLink::getResourceNodeIdForLegacyRef($resource_type, $resource_id);
        if ($resourceNodeId <= 0) {
            return [];
        }

        $row = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'l.id AS id',
                'IDENTITY(l.resourceNode) AS ref_id',
                'IDENTITY(l.course) AS c_id',
                'IDENTITY(l.category) AS category_id',
                'l.type AS type',
                'l.createdAt AS created_at',
                'l.weight AS weight',
                'l.visible AS visible',
                'l.locked AS locked',
                'l.bestScore AS best_score',
                'l.averageScore AS average_score',
                'l.scoreWeight AS score_weight',
                'l.userScoreList AS user_score_list',
                'l.minScore AS min_score',
                'l.pointsOne AS points_one',
                'l.pointsMany AS points_many'
            )
            ->from(GradebookLink::class, 'l')
            ->where('l.course = :course')
            ->andWhere('l.type = :type')
            ->andWhere('l.resourceNode = :node')
            ->setParameter('course', (int) $courseId)
            ->setParameter('type', (int) $resource_type)
            ->setParameter('node', $resourceNodeId)
            ->getQuery()
            ->getArrayResult()[0] ?? null;

        if (null === $row) {
            return [];
        }

        // The raw table row came back with these columns as they are stored: dates as strings, the JSON as text.
        $row['created_at'] = $row['created_at'] instanceof DateTimeInterface ? $row['created_at']->format('Y-m-d H:i:s') : $row['created_at'];
        $row['user_score_list'] = null === $row['user_score_list'] ? null : json_encode($row['user_score_list']);
        foreach (['ref_id', 'c_id', 'category_id'] as $key) {
            $row[$key] = null === $row[$key] ? null : (int) $row[$key];
        }

        return $row;
    }

    /**
     * Return the course id.
     *
     * @param    int
     *
     * @return string
     */
    public static function get_course_id_by_link_id($id_link)
    {
        $id_link = (int) $id_link;

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('c.id AS id')
            ->from(GradebookLink::class, 'l')
            ->innerJoin('l.course', 'c')
            ->where('l.id = :id OR l.category = :id')
            ->setParameter('id', $id_link)
            ->getQuery()
            ->getArrayResult()
        ;

        return $rows[0]['id'] ?? null;
    }

    /**
     * @param $type
     *
     * @return string
     */
    public static function get_table_type_course($type)
    {
        global $table_evaluated;

        if (!isset($table_evaluated[$type][0])) {
            throw new \InvalidArgumentException('Unknown evaluated type: '.$type);
        }

        return Database::get_course_table($table_evaluated[$type][0]);
    }

    /**
     * @param Category $cat
     * @param $users
     * @param $alleval
     * @param $alllinks
     * @param $params
     * @param null $mainCourseCategory
     *
     * @return array
     */
    public static function get_printable_data(
        $cat,
        $users,
        $alleval,
        $alllinks,
        $params,
        $mainCourseCategory = null
    ) {
        $datagen = new FlatViewDataGenerator(
            $users,
            $alleval,
            $alllinks,
            $params,
            $mainCourseCategory
        );

        $offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;

        // step 2: generate rows: students
        $datagen->category = $cat;

        $count = (($offset + 10) > $datagen->get_total_items_count()) ? ($datagen->get_total_items_count() - $offset) : GRADEBOOK_ITEM_LIMIT;
        $header_names = $datagen->get_header_names($offset, $count, true);
        $data_array = $datagen->get_data(
            FlatViewDataGenerator::FVDG_SORT_LASTNAME,
            0,
            null,
            $offset,
            $count,
            true,
            true
        );

        $result = [];
        foreach ($data_array as $data) {
            $result[] = array_slice($data, 1);
        }
        $return = [$header_names, $result];

        return $return;
    }

    public static function overwritescore($resid, $importscore, $eval_max)
    {
        $result = Result::load($resid);
        if ($importscore > $eval_max) {
            header('Location: gradebook_view_result.php?selecteval='.Security::remove_XSS($_GET['selecteval']).'&overwritemax=');
            exit;
        }
        $result[0]->set_score($importscore);
        $result[0]->save();
        unset($result);
    }

    /**
     * register user info about certificate.
     *
     * @param int                                     $cat_id            The category id
     * @param int                                     $user_id           The user id
     * @param float                                   $score_certificate The score obtained for certified
     * @param string                                  $date_certificate  The date when you obtained the certificate
     * @param \Chamilo\CoreBundle\Entity\User|null $creator Explicit resource creator (console commands run with no
     *                                                       Security token to fall back on; pass the acting admin)
     */
    public static function registerUserInfoAboutCertificate(
        $cat_id,
        $user_id,
        $score_certificate,
        $date_certificate,
        $creator = null
    ) {
        $repository = Container::getGradeBookCertificateRepository();

        $repository->registerUserInfoAboutCertificate(
            (int) $cat_id,
            (int) $user_id,
            (float) api_float_val($score_certificate),
            '',
            $creator
        );
    }

    /**
     * Get date of user certificate.
     *
     * @param int $cat_id  The category id
     * @param int $user_id The user id
     *
     * @return array
     */
    public static function get_certificate_by_user_id($cat_id, $user_id)
    {
        $repository = Container::getGradeBookCertificateRepository();
        $certificate = $repository->getCertificateByUserId($cat_id, $user_id, true);

        return $certificate;
    }

    /**
     * Get list of users certificates.
     *
     * @param int   $cat_id   The category id
     * @param array $userList Only users in this list
     *
     * @return array
     */
    public static function get_list_users_certificates($cat_id = null, $userList = [])
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'u.id AS user_id',
                'u.lastname AS lastname',
                'u.firstname AS firstname',
                'u.username AS username',
                'gc.createdAt AS created_at'
            )
            ->distinct()
            ->from(GradebookCertificate::class, 'gc')
            ->innerJoin('gc.user', 'u')
        ;

        if (!is_null($cat_id) && $cat_id > 0) {
            $qb->andWhere('gc.category = :cat')->setParameter('cat', (int) $cat_id);
        }
        if (!empty($userList)) {
            $qb->andWhere('u.id IN (:users)')->setParameter('users', array_map('intval', $userList));
        }

        $qb->orderBy(api_sort_by_first_name() ? 'u.firstname' : 'u.lastname');

        $list_users = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $row['created_at'] = self::formatDatabaseDate($row['created_at']);
            $list_users[] = self::withNumericKeys($row);
        }

        return $list_users;
    }

    /**
     * Gets the certificate list by user id.
     *
     * @param int $user_id The user id
     * @param int $cat_id  The category id
     *
     * @return array
     */
    public static function get_list_gradebook_certificates_by_user_id(
        $user_id,
        $cat_id = null
    ) {
        $user_id = (int) $user_id;
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'gc.scoreCertificate AS score_certificate',
                'gc.createdAt AS created_at',
                'gc.pathCertificate AS path_certificate',
                'IDENTITY(gc.category) AS cat_id',
                'IDENTITY(gc.user) AS user_id',
                'gc.id AS id',
                'gc.publish AS publish'
            )
            ->from(GradebookCertificate::class, 'gc')
            ->where('gc.user = :user')
            ->setParameter('user', $user_id)
        ;
        if (!is_null($cat_id) && $cat_id > 0) {
            $qb->andWhere('gc.category = :cat')->setParameter('cat', (int) $cat_id);
        }

        $list = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $row['created_at'] = self::formatDatabaseDate($row['created_at']);
            foreach (['cat_id', 'user_id'] as $key) {
                $row[$key] = null === $row[$key] ? null : (int) $row[$key];
            }
            $row['publish'] = (int) $row['publish'];
            $list[] = self::withNumericKeys($row);
        }

        return $list;
    }

    /**
     * Gets the content of an HTML document with placeholders replaced
     * @param int    $user_id
     * @param int    $courseId
     * @param int    $sessionId
     * @param bool   $is_preview
     * @param bool   $hide_print_button
     *
     * @return array
     */
    public static function get_user_certificate_content(
        int $user_id,
        int $courseId,
        int $sessionId,
        ?bool $is_preview = false,
        ?bool $hide_print_button = false
    ): array
    {
        // Generate document HTML
        $content_html = DocumentManager::replace_user_info_into_html(
            $user_id,
            api_get_course_info_by_id($courseId),
            $sessionId,
            $is_preview
        );

        $new_content_html = isset($content_html['content']) ? $content_html['content'] : null;
        $variables = isset($content_html['variables']) ? $content_html['variables'] : null;
        $path_image = api_get_path(WEB_PUBLIC_PATH).'/img/gallery';
        $new_content_html = str_replace('../images/gallery', $path_image, $new_content_html);

        $path_image_in_default_course = api_get_path(WEB_CODE_PATH).'default_course_document';
        $new_content_html = str_replace('/main/default_course_document', $path_image_in_default_course, $new_content_html);
        $new_content_html = str_replace(SYS_CODE_PATH.'img/', api_get_path(WEB_IMG_PATH), $new_content_html);

        //add print header
        if (!$hide_print_button) {
            $print = '<style>#print_div {
                padding:4px;border: 0 none;position: absolute;top: 0px;inset-inline-end: 0px;
            }
            @media print {
                #print_div  {
                    display: none !important;
                }
            }
            </style>';

            $print .= Display::div(
                Display::url(
                    Display::getMdiIcon(ActionIcon::PRINT, 'ch-tool-icon', null, ICON_SIZE_SMALL, get_lang('Print')),
                    'javascript:void()',
                    ['onclick' => 'window.print();']
                ),
                ['id' => 'print_div']
            );
            $print .= '</html>';
            $new_content_html = str_replace('</html>', $print, $new_content_html);
        }

        return [
            'content' => $new_content_html,
            'variables' => $variables,
        ];
    }

    /**
     * Create a gradebook in the given course if no gradebook exists yet
     * @param ?int $courseId
     * @param ?int $gradebook_model_id
     *
     * @return int 0 on failure, gradebook ID otherwise
     * @throws Exception
     */
    public static function create_default_course_gradebook(
        ?int $courseId = null,
        ?int $gradebook_model_id = 0
    ): int
    {
        if (api_is_allowed_to_edit(true, true)) {
            if (empty($courseId)) {
                $courseId = api_get_course_int_id();
            }
            $session_id = api_get_session_id();

            $qb = Container::getEntityManager()->createQueryBuilder()
                ->select('c.id AS id')
                ->from(GradebookCategory::class, 'c')
                ->where('c.course = :course')
                ->orderBy('c.id')
                ->setParameter('course', (int) $courseId)
            ;
            if (!empty($session_id)) {
                $qb->andWhere('c.session = :session')->setParameter('session', (int) $session_id);
            } else {
                $qb->andWhere('c.session IS NULL OR IDENTITY(c.session) = 0');
            }
            $existing = $qb->getQuery()->getArrayResult();
            if (empty($existing)) {
                //there is no unique category for this course+session combination,
                $cat = new Category();
                if (!empty($session_id)) {
                    $my_session_id = api_get_session_id();
                    $s_name = api_get_session_name($my_session_id);
                    $cat->set_name($courseId.' - '.get_lang('Session').' '.$s_name);
                    $cat->set_session_id($session_id);
                } else {
                    $cat->set_name(strval($courseId));
                }
                $cat->setCourseId($courseId);
                $cat->set_description('');
                $cat->set_user_id(api_get_user_id());
                $cat->set_parent_id(0);
                $default_weight_setting = api_get_setting('gradebook_default_weight');
                $default_weight = !empty($default_weight_setting) ? $default_weight_setting : 100;
                $cat->set_weight($default_weight);
                $cat->set_grade_model_id($gradebook_model_id);
                $cat->set_certificate_min_score(75);
                $cat->set_visible(0);
                $cat->add();
                $category_id = $cat->get_id();
                unset($cat);
            } else {
                $category_id = $existing[0]['id'];
            }

            return $category_id;
        }

        return 0;
    }

    /**
     * @param FormValidator $form
     */
    public static function load_gradebook_select_in_tool($form)
    {
        $session_id = api_get_session_id();

        self::create_default_course_gradebook();

        // Cat list
        $all_categories = Category::load(
            null,
            null,
            api_get_course_int_id(),
            null,
            null,
            $session_id,
            null
        );
        $select_gradebook = $form->addSelect(
            'category_id',
            get_lang('Select assessment')
        );

        if (!empty($all_categories)) {
            foreach ($all_categories as $my_cat) {
                if ($my_cat->getCourseId() == api_get_course_int_id()) {
                    $grade_model_id = $my_cat->get_grade_model_id();
                    if (empty($grade_model_id)) {
                        if (0 == $my_cat->get_parent_id()) {
                            $select_gradebook->addOption(get_lang('Default'), $my_cat->get_id());
                            $cats_added[] = $my_cat->get_id();
                        } else {
                            $select_gradebook->addOption($my_cat->get_name(), $my_cat->get_id());
                            $cats_added[] = $my_cat->get_id();
                        }
                    } else {
                        $select_gradebook->addOption(get_lang('Select'), 0);
                    }
                }
            }
        }
    }

    /**
     * @param FlatViewTable $flatviewtable
     * @param array         $cat
     * @param               $users
     * @param               $alleval
     * @param               $alllinks
     * @param array         $params
     * @param null          $mainCourseCategory
     */
    public static function export_pdf_flatview(
        $flatviewtable,
        $cat,
        $users,
        $alleval,
        $alllinks,
        $params = [],
        $mainCourseCategory = null
    ) {
        $cat = $cat[0] ?? null;

        if (!$cat instanceof Category) {
            return;
        }

        // Getting data
        $printable_data = self::get_printable_data(
            $cat,
            $users,
            $alleval,
            $alllinks,
            $params,
            $mainCourseCategory
        );

        // HTML report creation first

        $displayscore = ScoreDisplay::instance();
        $customDisplays = $displayscore->get_custom_score_display_settings();

        $total = [];
        if (is_array($customDisplays) && count(($customDisplays))) {
            foreach ($customDisplays as $custom) {
                $total[$custom['display']] = 0;
            }
            $user_results = $flatviewtable->datagen->get_data_to_graph2(false);
            foreach ($user_results as $user_result) {
                $item = $user_result[count($user_result) - 1];
                $customTag = isset($item[1]) ? strip_tags($item[1]) : '';
                $total[$customTag]++;
            }
        }

        $parent_id = $cat->get_parent_id();
        if (isset($cat) && isset($parent_id)) {
            if (0 == $parent_id) {
                $grade_model_id = $cat->get_grade_model_id();
            } else {
                $parent_cat = Category::load($parent_id);
                $grade_model_id = $parent_cat[0]->get_grade_model_id();
            }
        }

        $use_grade_model = true;
        if (empty($grade_model_id) || -1 == $grade_model_id) {
            $use_grade_model = false;
        }

        if ($use_grade_model) {
            if (0 == $parent_id) {
                $title = api_strtoupper(get_lang('Average')).'<br />'.get_lang('Detailed');
            } else {
                $title = api_strtoupper(get_lang('Average')).'<br />'.$cat[0]->get_description().' - ('.$cat[0]->get_name().')';
            }
        } else {
            if (0 == $parent_id) {
                $title = api_strtoupper(get_lang('Average')).'<br />'.get_lang('Detailed');
            } else {
                $title = api_strtoupper(get_lang('Average'));
            }
        }

        $columns = count($printable_data[0]);
        $has_data = is_array($printable_data[1]) && count($printable_data[1]) > 0;

        $table = new HTML_Table(['class' => 'table table-hover table-striped data_table']);
        $row = 0;
        $column = 0;
        $table->setHeaderContents($row, $column, get_lang('N°'));
        $column++;
        foreach ($printable_data[0] as $printable_data_cell) {
            if (!is_array($printable_data_cell)) {
                $printable_data_cell = strip_tags($printable_data_cell);
            }
            $table->setHeaderContents($row, $column, $printable_data_cell);
            $column++;
        }
        $row++;

        if ($has_data) {
            $counter = 1;
            foreach ($printable_data[1] as &$printable_data_row) {
                $column = 0;
                $table->setCellContents($row, $column, $counter);
                $table->updateCellAttributes($row, $column, 'align="center"');
                $column++;
                $counter++;

                foreach ($printable_data_row as $key => &$printable_data_cell) {
                    $attributes = [];
                    $attributes['align'] = 'center';
                    $attributes['style'] = null;

                    if ('name' === $key) {
                        $attributes['align'] = 'left';
                    }
                    if ('total' === $key) {
                        $attributes['style'] = 'font-weight:bold';
                    }
                    $table->setCellContents($row, $column, $printable_data_cell);
                    $table->updateCellAttributes($row, $column, $attributes);
                    $column++;
                }
                $table->updateRowAttributes($row, $row % 2 ? 'class="row_even"' : 'class="row_odd"', true);
                $row++;
            }
        } else {
            $column = 0;
            $table->setCellContents($row, $column, get_lang('No results found'));
            $table->updateCellAttributes($row, $column, 'colspan="'.$columns.'" align="center" class="row_odd"');
        }

        $course_code = trim($cat->get_course_code());
        $pdfParams = [
            'filename' => get_lang('List View').'_'.api_get_local_time(),
            'pdf_title' => $title,
            'course_code' => $course_code,
            'add_signatures' => ['Drh', 'Teacher', 'Date'],
        ];

        $page_format = 'landscape' === $params['orientation'] ? 'A4-L' : 'A4';
        ob_start();
        $pdf = new PDF($page_format, $page_format, $pdfParams);
        $pdf->html_to_pdf_with_template($flatviewtable->return_table(), false, false, true);
        $content = ob_get_contents();
        ob_end_clean();
        echo $content;
        exit;
    }

    /**
     * @param string[] $listValues
     *
     * @return string
     */
    public static function scoreBadges($listValues)
    {
        $counter = 1;
        $badges = [];
        foreach ($listValues as $value) {
            $class = 'warning';
            if (1 == $counter) {
                $class = 'success';
            }
            $counter++;
            $badges[] = Display::label($value, $class);
        }

        return Display::badgeGroup($badges);
    }

    /**
     * returns users within a course given by param.
     *
     * @param ?int $courseId
     *
     * @return array
     * @throws Exception
     * @todo use CourseManager
     *
     */
    public static function get_users_in_course(?int $courseId = 0)
    {
        $current_session = api_get_session_id();

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'u.id AS user_id',
                'u.username AS username',
                'u.lastname AS lastname',
                'u.firstname AS firstname',
                'u.officialCode AS official_code'
            )
        ;

        if (!empty($current_session)) {
            $qb
                ->from(SessionRelCourseRelUser::class, 'scru')
                ->innerJoin('scru.user', 'u')
                ->where('scru.status = :status')
                ->andWhere('scru.course = :course')
                ->andWhere('scru.session = :session')
                ->setParameter('status', Session::STUDENT)
                ->setParameter('course', (int) $courseId)
                ->setParameter('session', (int) $current_session)
            ;
        } else {
            $qb
                ->from(CourseRelUser::class, 'cru')
                ->innerJoin('cru.user', 'u')
                ->where('cru.status = :status')
                ->andWhere('cru.course = :course')
                ->setParameter('status', STUDENT)
                ->setParameter('course', (int) $courseId)
            ;
        }

        if (api_sort_by_first_name()) {
            $qb->orderBy('u.firstname')->addOrderBy('u.lastname', 'ASC');
        } else {
            $qb->orderBy('u.lastname')->addOrderBy('u.firstname', 'ASC');
        }

        return self::getUserArrayFromRows($qb->getQuery()->getArrayResult());
    }

    /**
     * @param Doctrine\DBAL\Driver\Statement|null $result
     *
     * @return array
     */
    public static function get_user_array_from_sql_result($result)
    {
        $rows = [];
        while ($user = Database::fetch_array($result)) {
            $rows[] = $user;
        }

        return self::getUserArrayFromRows($rows);
    }

    /**
     * Same as get_user_array_from_sql_result() for rows that are already fetched.
     */
    private static function getUserArrayFromRows(array $rows): array
    {
        $a_students = [];
        foreach ($rows as $user) {
            if (!array_key_exists($user['user_id'], $a_students)) {
                $a_current_student = [];
                $a_current_student[] = $user['user_id'];
                $a_current_student[] = $user['username'];
                $a_current_student[] = $user['lastname'];
                $a_current_student[] = $user['firstname'];
                $a_current_student[] = $user['official_code'];
                $a_students['STUD'.$user['user_id']] = $a_current_student;
            }
        }

        return $a_students;
    }

    /**
     * @param array $evals
     * @param array $links
     *
     * @return array
     * @throws Exception
     */
    public static function get_all_users($evals = [], $links = []): array
    {
        $courseId = api_get_course_int_id();
        // By default, add all user in course
        $courseIds[$courseId] = '1';
        $users = self::get_users_in_course($courseId);

        foreach ($evals as $eval) {
            /* @var Evaluation $eval */
            $loopCourseId = $eval->getCourseId();
            // evaluation in course
            if (!empty($loopCourseId)) {
                if (!array_key_exists($loopCourseId, $courseIds)) {
                    $courseIds[$loopCourseId] = '1';
                    $users = array_merge($users, self::get_users_in_course($loopCourseId));
                }
            } else {
                // course independent evaluation
                $qb = Container::getEntityManager()->createQueryBuilder()
                    ->select(
                        'u.id AS user_id',
                        'u.username AS username',
                        'u.lastname AS lastname',
                        'u.firstname AS firstname',
                        'u.officialCode AS official_code'
                    )
                    ->from(GradebookResult::class, 'res')
                    ->innerJoin('res.user', 'u')
                    ->where('res.evaluation = :evaluation')
                    ->setParameter('evaluation', (int) $eval->get_id())
                ;
                if (api_is_western_name_order()) {
                    $qb->orderBy('u.firstname')->addOrderBy('u.lastname');
                } else {
                    $qb->orderBy('u.lastname')->addOrderBy('u.firstname');
                }

                $users = array_merge(
                    $users,
                    self::getUserArrayFromRows($qb->getQuery()->getArrayResult())
                );
            }
        }

        foreach ($links as $link) {
            // links are always in a course
            /** @var EvalLink $link */
            $loopCourseId = $link->getCourseId();
            if (!array_key_exists($loopCourseId, $courseIds)) {
                $courseIds[$loopCourseId] = '1';
                $users = array_merge(
                    $users,
                    self::get_users_in_course($loopCourseId)
                );
            }
        }

        return $users;
    }

    /**
     * @param int   $linkId
     * @param float $weight
     */
    public static function updateLinkWeight($linkId, $name, $weight)
    {
        $linkId = (int) $linkId;
        $weight = api_float_val($weight);
        $course_id = api_get_course_int_id();

        AbstractLink::add_link_log($linkId, $name);

        $em = Database::getManager();

        $em->createQueryBuilder()
            ->update(GradebookLink::class, 'l')
            ->set('l.weight', ':weight')
            ->where('l.id = :id')
            ->setParameter('weight', $weight)
            ->setParameter('id', $linkId)
            ->getQuery()
            ->execute()
        ;

        $links = LinkFactory::load($linkId);
        $legacyLink = $links[0] ?? null;
        if (!$legacyLink instanceof AbstractLink) {
            return;
        }

        $resourceId = $legacyLink->get_ref_id();
        $linkType = (int) $legacyLink->get_type();

        if (LINK_ATTENDANCE === $linkType) {
            $em->createQueryBuilder()
                ->update(CAttendance::class, 'a')
                ->set('a.attendanceWeight', ':weight')
                ->where('a.iid = :id')
                ->setParameter('weight', api_float_val($weight))
                ->setParameter('id', (int) $resourceId)
                ->getQuery()
                ->execute()
            ;
        }

        if (LINK_FORUM_THREAD === $linkType) {
            $em->createQueryBuilder()
                ->update(CForumThread::class, 't')
                ->set('t.threadWeight', ':weight')
                ->where('t.iid = :id')
                ->setParameter('weight', api_float_val($weight))
                ->setParameter('id', (int) $resourceId)
                ->getQuery()
                ->execute()
            ;
        }

        if (LINK_ASSIGNMENT === $linkType) {
            $em
                ->createQuery('
                    UPDATE Chamilo\CourseBundle\Entity\CAssignment w
                    SET w.weight = :final_weight
                    WHERE w.iid = :resource_id
                ')
                ->execute([
                    'final_weight' => $weight,
                    'resource_id' => $resourceId,
                ]);
        }
    }

    /**
     * @param int   $id
     * @param float $weight
     */
    public static function updateEvaluationWeight($id, $weight)
    {
        $id = (int) $id;
        $evaluation = new Evaluation();
        $evaluation->addEvaluationLog($id);
        Container::getEntityManager()->createQueryBuilder()
            ->update(GradebookEvaluation::class, 'e')
            ->set('e.weight', ':weight')
            ->where('e.id = :id')
            ->setParameter('weight', $weight)
            ->setParameter('id', $id)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Get the achieved certificates for a user in courses.
     *
     * @param int  $userId                       The user id
     * @param bool $includeNonPublicCertificates Whether include the non-plublic certificates
     *
     * @return array
     */
    public static function getUserCertificatesInCourses(
        $userId,
        $includeNonPublicCertificates = true
    ) {
        $userId = (int) $userId;
        $courseList = [];
        $courses = CourseManager::get_courses_list_by_user_id($userId);

        foreach ($courses as $course) {
            if (!$includeNonPublicCertificates) {
                $allowPublicCertificates = api_get_course_setting('allow_public_certificates', $course);

                if (empty($allowPublicCertificates)) {
                    continue;
                }
            }

            $category = Category::load(null, null, $course['real_id']);

            if (empty($category)) {
                continue;
            }

            if (!isset($category[0])) {
                continue;
            }
            /** @var Category $category */
            $category = $category[0];

            if (empty($category->getGenerateCertificates())) {
                continue;
            }

            $categoryId = $category->get_id();
            $certificateInfo = self::get_certificate_by_user_id($categoryId, $userId);

            if (empty($certificateInfo)) {
                continue;
            }

            $courseInfo = api_get_course_info_by_id($course['real_id']);
            if (empty($courseInfo)) {
                continue;
            }

            $path = (string) ($certificateInfo['pathCertificate'] ?? $certificateInfo['path_certificate'] ?? '');
            $publish = (bool) ($certificateInfo['publish'] ?? false);
            $hash = pathinfo($path, PATHINFO_FILENAME);
            $createdAt = $certificateInfo['createdAt'] ?? $certificateInfo['created_at'] ?? null;

            if ($createdAt instanceof \DateTimeInterface) {
                $createdAt = $createdAt->format('Y-m-d H:i:s');
            }

            $canAccessCertificate = $includeNonPublicCertificates || $publish || api_is_platform_admin();
            $link = '';
            $pdf = '';
            if ('' !== $hash && $canAccessCertificate) {
                $link = api_get_path(WEB_PATH)."certificates/{$hash}.html";
                $pdf = api_get_path(WEB_PATH)."certificates/{$hash}.pdf";
            }

            $courseList[] = [
                'course' => $courseInfo['title'],
                'score' => $certificateInfo['scoreCertificate'] ?? $certificateInfo['score_certificate'] ?? '',
                'date' => $createdAt ? api_format_date($createdAt, DATE_FORMAT_SHORT) : '',
                'link' => $link,
                'pdf' => $pdf,
            ];
        }

        return $courseList;
    }

    /**
     * Get the achieved certificates for a user in course sessions.
     *
     * @param int  $userId                       The user id
     * @param bool $includeNonPublicCertificates Whether include the non-public certificates
     *
     * @return array
     */
    public static function getUserCertificatesInSessions($userId, $includeNonPublicCertificates = true)
    {
        $userId = (int) $userId;
        $sessionList = [];
        $sessions = SessionManager::get_sessions_by_user($userId, true, true);

        foreach ($sessions as $session) {
            if (empty($session['courses'])) {
                continue;
            }
            $sessionCourses = SessionManager::get_course_list_by_session_id($session['session_id']);

            if (empty($sessionCourses)) {
                continue;
            }

            foreach ($sessionCourses as $course) {
                if (!$includeNonPublicCertificates) {
                    $allowPublicCertificates = api_get_course_setting('allow_public_certificates');

                    if (empty($allowPublicCertificates)) {
                        continue;
                    }
                }

                $category = Category::load(
                    null,
                    null,
                    $course['real_id'],
                    null,
                    null,
                    $session['session_id']
                );

                if (empty($category)) {
                    continue;
                }

                if (!isset($category[0])) {
                    continue;
                }

                /** @var Category $category */
                $category = $category[0];

                // Don't allow generate of certifications
                if (empty($category->getGenerateCertificates())) {
                    continue;
                }

                $categoryId = $category->get_id();
                $certificateInfo = self::get_certificate_by_user_id(
                    $categoryId,
                    $userId
                );

                if (empty($certificateInfo)) {
                    continue;
                }
                $path = (string) ($certificateInfo['pathCertificate'] ?? $certificateInfo['path_certificate'] ?? '');
                $publish = (bool) ($certificateInfo['publish'] ?? false);
                $hash = pathinfo($path, PATHINFO_FILENAME);
                $createdAt = $certificateInfo['createdAt'] ?? $certificateInfo['created_at'] ?? null;

                if ($createdAt instanceof \DateTimeInterface) {
                    $createdAt = $createdAt->format('Y-m-d H:i:s');
                }

                $canAccessCertificate = $includeNonPublicCertificates || $publish || api_is_platform_admin();
                $link = '';
                if ('' !== $hash && $canAccessCertificate) {
                    $link = api_get_path(WEB_PATH)."certificates/{$hash}.html";
                }

                $sessionList[] = [
                    'session' => $session['session_name'],
                    'course' => $course['title'],
                    'score' => $certificateInfo['scoreCertificate'] ?? $certificateInfo['score_certificate'] ?? '',
                    'date' => $createdAt ? api_format_date($createdAt, DATE_FORMAT_SHORT) : '',
                    'link' => $link,
                ];
            }
        }

        return $sessionList;
    }

    /**
     * @param array $courseInfo
     * @param int   $userId
     * @param array $cats
     * @param bool  $saveToFile
     * @param bool  $saveToHtmlFile
     * @param array $studentList
     * @param PDF   $pdf
     *
     * @return string
     */
    public static function generateTable(
        $courseInfo,
        $userId,
        $cats,
        $saveToFile = false,
        $saveToHtmlFile = false,
        $studentList = [],
        $pdf = null
    ) {
        $userInfo = api_get_user_info($userId);
        $model = ExerciseLib::getCourseScoreModel();
        /** @var Category $cat */
        $cat = $cats[0];
        $allcat = $cats[0]->get_subcategories(
            $userId,
            api_get_course_int_id(),
            api_get_session_id()
        );
        $alleval = $cats[0]->get_evaluations($userId);
        $alllink = $cats[0]->get_links($userId);

        $loadStats = [];
        if ('true' === api_get_setting('gradebook_detailed_admin_view')) {
            $loadStats = [1, 2, 3];
        }

        $gradebooktable = new GradebookTable(
            $cat,
            $allcat,
            $alleval,
            $alllink,
            [],
            true,
            false,
            $userId,
            $studentList,
            $loadStats
        );
        $gradebooktable->hideNavigation = true;
        $gradebooktable->userId = $userId;

        if (api_is_allowed_to_edit(null, true)) {
        } else {
            if (empty($model)) {
                $gradebooktable->td_attributes = [
                    3 => 'class=centered',
                    4 => 'class=centered',
                    5 => 'class=centered',
                    6 => 'class=centered',
                    7 => 'class=centered',
                ];
            }
        }
        $table = $gradebooktable->return_table();

        $graph = '';
        if (empty($model)) {
            $graph = $gradebooktable->getGraph();
        }
        $params = [
            'pdf_title' => sprintf(get_lang('Grades from course: %s'), $courseInfo['name']),
            'session_info' => '',
            'course_info' => '',
            'pdf_date' => '',
            'course_code' => api_get_course_id(),
            'student_info' => $userInfo,
            'show_grade_generated_date' => true,
            'show_real_course_teachers' => false,
            'show_teacher_as_myself' => false,
            'orientation' => 'P',
        ];

        if (empty($pdf)) {
            $pdf = new PDF('A4', $params['orientation'], $params);
        }

        $pdf->params['student_info'] = $userInfo;
        $extraRows = [];
        if ('true' === api_get_setting('gradebook.allow_gradebook_comments')) {
            $commentInfo = self::getComment($cat->get_id(), $userId);
            if ($commentInfo) {
                $extraRows[] = [
                    'label' => get_lang('Comment'),
                    'content' => $commentInfo['comment'],
                ];
            }
        }

        $file = api_get_path(SYS_ARCHIVE_PATH).uniqid().'.html';

        $settings = api_get_setting('gradebook.gradebook_pdf_export_settings', true);
        $showFeedBack = true;
        if (isset($settings['hide_feedback_textarea']) && $settings['hide_feedback_textarea']) {
            $showFeedBack = false;
        }

        $feedback = '';
        if ($showFeedBack) {
            $feedback = '<br />'.get_lang('Feedback').'<br />
            <textarea class="form-control" rows="5" cols="100">&nbsp;</textarea>';
        }
        $content = $table.$graph.$feedback;
        $result = $pdf->html_to_pdf_with_template(
            $content,
            $saveToFile,
            $saveToHtmlFile,
            true,
            $extraRows
        );

        if ($saveToHtmlFile) {
            return $result;
        }

        return $file;
    }

    public static function getComment($gradeBookId, $userId)
    {
        $gradeBookId = (int) $gradeBookId;
        $userId = (int) $userId;

        $row = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'c.id AS id',
                'IDENTITY(c.user) AS user_id',
                'IDENTITY(c.gradeBook) AS gradebook_id',
                'c.comment AS comment',
                'c.createdAt AS created_at',
                'c.updatedAt AS updated_at'
            )
            ->from(GradebookComment::class, 'c')
            ->where('c.user = :user')
            ->andWhere('c.gradeBook = :gradebook')
            ->setParameter('user', $userId)
            ->setParameter('gradebook', $gradeBookId)
            ->getQuery()
            ->getArrayResult()[0] ?? null;

        if (null === $row) {
            return [];
        }

        $row['user_id'] = (int) $row['user_id'];
        $row['gradebook_id'] = (int) $row['gradebook_id'];
        $row['created_at'] = self::formatDatabaseDate($row['created_at']);
        $row['updated_at'] = self::formatDatabaseDate($row['updated_at']);

        return self::withNumericKeys($row);
    }

    /**
     * The raw table rows came back like Database::fetch_array(): every value under its column name, then again
     * under its position.
     */
    private static function withNumericKeys(array $row): array
    {
        foreach ($row as $value) {
            $row[] = $value;
        }

        return $row;
    }

    /**
     * Dates of the raw table rows were strings in the database format.
     */
    private static function formatDatabaseDate(mixed $date): mixed
    {
        return $date instanceof DateTimeInterface ? $date->format('Y-m-d H:i:s') : $date;
    }

    public static function saveComment($gradeBookId, $userId, $comment)
    {
        $commentInfo = self::getComment($gradeBookId, $userId);
        $table = Database::get_main_table(TABLE_MAIN_GRADEBOOK_COMMENT);
        if (empty($commentInfo)) {
            $params = [
                'gradebook_id' => $gradeBookId,
                'user_id' => $userId,
                'comment' => $comment,
                'created_at' => api_get_utc_datetime(),
                'updated_at' => api_get_utc_datetime(),
            ];
            Database::insert($table, $params);
        } else {
            $params = [
                'comment' => $comment,
                'updated_at' => api_get_utc_datetime(),
            ];
            Database::update($table, $params, ['id = ?' => $commentInfo['id']]);
        }
    }
}
