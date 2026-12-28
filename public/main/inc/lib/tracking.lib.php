<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\TrackECourseAccess;
use Chamilo\CoreBundle\Entity\TrackEDownloads;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\ActionIcon;
use Chamilo\CoreBundle\Enums\StateIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CTool;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilterApplier;
use Chamilo\CoreBundle\Helpers\GridReportOptionsApplier;
use Chamilo\CoreBundle\Helpers\SessionConditionHelper;
use Chamilo\CoreBundle\Service\Reporting\AccessUrlReportScope;
use Chamilo\CoreBundle\Service\Reporting\ReportSqlDialect;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use ChamiloSession as Session;
use CpChart\Cache as pCache;
use CpChart\Data as pData;
use CpChart\Image as pImage;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\ORM\QueryBuilder;

/**
 *  Class Tracking.
 *
 *  @author  Julio Montoya <gugli100@gmail.com>
 */
class Tracking
{
    /**
     * DBAL query builder for the tracking tables read as raw rows (strings for dates, same types as before).
     */
    /**
     * The row as Database::fetch_array() returned it: the columns by name and then by position.
     */
    private static function withNumericKeys(array $row): array
    {
        foreach ($row as $value) {
            $row[] = $value;
        }

        return $row;
    }

    private static function dbalQueryBuilder(): DbalQueryBuilder
    {
        return Container::getEntityManager()->getConnection()->createQueryBuilder();
    }

    /**
     * Capped duration (alias "u" = track_e_login) of a login, in seconds, for the platform of the connection.
     */
    private static function loginDurationSql(): string
    {
        $maxSeconds = SessionTimeLimit::secondsForMinutes((int) api_get_setting('tracking.max_time_spent_per_session_threshold'));

        return SessionTimeLimit::sqlForSecondsWithDialect(
            ReportSqlDialect::fromConnection(Container::getEntityManager()->getConnection()),
            'u.login_date',
            'u.logout_date',
            $maxSeconds
        );
    }

    /**
     * track_e_login (alias "u"), restricted to the current access URL on a multi-URL platform. The caller selects.
     */
    private static function loginTimeQueryBuilder(): DbalQueryBuilder
    {
        $qb = self::dbalQueryBuilder()->from(Database::get_main_table(TABLE_STATISTIC_TRACK_E_LOGIN), 'u');
        (new AccessUrlReportScope(Container::getAccessUrlUtil()))->applyToLoginQuery($qb, 'u', 'url_users');

        return $qb;
    }

    /**
     * The non incomplete exercise attempts of a user on one learning path item (the session is added by the caller).
     */
    private static function lpExerciseAttemptsQueryBuilder(
        string $statsExercisesTable,
        $quizId,
        int $userId,
        int $lpId,
        $lpItemId,
        $courseId
    ): DbalQueryBuilder {
        return self::dbalQueryBuilder()
            ->from($statsExercisesTable)
            ->where('exe_exo_id = :quizId')
            ->andWhere('exe_user_id = :userId')
            ->andWhere('orig_lp_id = :lpId')
            ->andWhere('orig_lp_item_id = :lpItemId')
            ->andWhere('c_id = :courseId')
            ->andWhere("status <> 'incomplete'")
            ->setParameter('quizId', (string) $quizId)
            ->setParameter('userId', $userId)
            ->setParameter('lpId', $lpId)
            ->setParameter('lpItemId', (string) $lpItemId)
            ->setParameter('courseId', (int) $courseId);
    }

    /**
     * The results_disabled setting of the quiz a learning path item points to (the path is compared as a string).
     */
    private static function quizResultsDisabled(string $quizTable, string $quizId): int
    {
        return (int) self::dbalQueryBuilder()
            ->select('results_disabled')
            ->from($quizTable)
            ->where('iid = :quizId')
            ->setParameter('quizId', $quizId)
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * Bound equivalent of api_get_session_condition($sessionId): the base context (0) also matches NULL.
     */
    private static function andSessionCondition(
        DbalQueryBuilder $qb,
        int $sessionId,
        string $sessionField = 'session_id'
    ): void {
        if (empty($sessionId)) {
            $qb->andWhere("($sessionField = 0 OR $sessionField IS NULL)");

            return;
        }

        $qb->andWhere("$sessionField = :sessionConditionId")
            ->setParameter('sessionConditionId', $sessionId);
    }

    /**
     * Get group reporting.
     *
     * @param int    $course_id
     * @param int    $sessionId
     * @param int    $group_id
     * @param string $type
     * @param int    $start
     * @param int    $limit
     * @param int    $sidx
     * @param string $sord
     * @param array  $where_condition
     *
     * @return array|null
     */
    public static function get_group_reporting(
        $courseId,
        $sessionId = 0,
        $group_id = 0,
        $type = 'all',
        $start = 0,
        $limit = 1000,
        $sidx = 1,
        $sord = 'desc',
        $where_condition = []
    ) {
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;

        if (empty($courseId)) {
            return null;
        }
        $course = api_get_course_entity($courseId);

        $session = api_get_session_entity($sessionId);
        if ('count' === $type) {
            return GroupManager::get_group_list(null, $course, null, $sessionId, true);
        }

        $groupList = GroupManager::get_group_list(null, $course, null, $sessionId, false, null, true);
        $parsedResult = [];
        if (!empty($groupList)) {
            foreach ($groupList as $group) {
                $users = GroupManager::get_users($group->getIid(), true, null, null, false, $courseId);
                $time = 0;
                $avg_student_score = 0;
                $avg_student_progress = 0;
                $work = 0;
                $messages = 0;
                foreach ($users as $user_data) {
                    $user = api_get_user_entity($user_data['user_id']);
                    $time += self::get_time_spent_on_the_course(
                        $user_data['user_id'],
                        $courseId,
                        $sessionId
                    );
                    $average = self::get_avg_student_score(
                        $user_data['user_id'],
                        $course,
                        [],
                        $session
                    );
                    if (is_numeric($average)) {
                        $avg_student_score += $average;
                    }
                    $avg_student_progress += self::get_avg_student_progress(
                        $user_data['user_id'],
                        $course,
                        [],
                        $session
                    );
                    $work += Container::getAssignmentRepository()->countUserPublications(
                        $user,
                        $course,
                        $session
                    );
                    $messages += Container::getForumPostRepository()->countUserForumPosts($user, $course, $session);
                }

                $countUsers = count($users);
                $averageProgress = empty($countUsers) ? 0 : round($avg_student_progress / $countUsers, 2);
                $averageScore = empty($countUsers) ? 0 : round($avg_student_score / $countUsers, 2);

                $groupItem = [
                    'id' => $group->getIid(),
                    'title' => $group->getTitle(),
                    'time' => api_time_to_hms($time),
                    'progress' => $averageProgress,
                    'score' => $averageScore,
                    'works' => $work,
                    'messages' => $messages,
                ];
                $parsedResult[] = $groupItem;
            }
        }

        return $parsedResult;
    }

    /**
     * @param int    $session_id
     * @param string $origin
     * @param bool   $export_csv
     * @param int    $lp_id
     * @param int    $lp_item_id
     * @param int    $extendId
     * @param int    $extendAttemptId
     * @param string $extendedAttempt
     * @param string $extendedAll
     * @param string $type            classic or simple
     * @param bool   $allowExtend     Optional. Allow or not extend te results
     *
     * @return string
     */
    public static function getLpStats(
        int $user_id,
        Course $course,
        ?SessionEntity $session,
        $origin,
        $export_csv,
        $lp_id,
        $lp_item_id = null,
        $extendId = null,
        $extendAttemptId = null,
        $extendedAttempt = null,
        $extendedAll = null,
        $type = 'classic',
        $allowExtend = true
    ) {
        if (empty($lp_id)) {
            return '';
        }

        $hideTime = ('true' === api_get_setting('lp.hide_lp_time'));
        $lp_id = (int) $lp_id;

        $lp_item_id = (int) $lp_item_id;
        $user_id = (int) $user_id;
        $sessionId = $session ? $session->getId() : 0;
        $origin = Security::remove_XSS($origin);
        $lp = Container::getLpRepository()->find($lp_id);
        $list = learnpath::get_flat_ordered_items_list($lp);
        $is_allowed_to_edit = api_is_allowed_to_edit(null, true);
        $courseId = $course->getId();
        // Extend all button
        $output = '';
        $extra = '<script>
        $(function() {
            $( "#dialog:ui-dialog" ).dialog( "destroy" );
            $( "#dialog-confirm" ).dialog({
                autoOpen: false,
                show: "blind",
                resizable: false,
                height:300,
                modal: true
            });

            $(".export").click(function() {
                var targetUrl = $(this).attr("href");
                $( "#dialog-confirm" ).dialog({
                    width:400,
                    height:300,
                    buttons: {
                        "'.addslashes(get_lang('Download')).'": function() {
                            var option = $("input[name=add_logo]:checked").val();
                            location.href = targetUrl+"&add_logo="+option;
                            $(this).dialog("close");
                        }
                    }
                });
                $("#dialog-confirm").dialog("open");

                return false;
            });
        });
        </script>';

        $extra .= '<div id="dialog-confirm" title="'.get_lang('Please confirm your choice').'">';
        if ('tracking' === $origin) {
            $form = new FormValidator('report', 'post', null, null, ['class' => 'form-vertical']);
            $form->addCheckBox('add_logo', '', get_lang('Add right logo'), ['id' => 'export_format_csv_label']);
            $extra .= $form->returnForm();
        }
        $extra .= '</div>';
        $output .= $extra;

        $url_suffix = '&lp_id='.$lp_id;
        if ('tracking' === $origin) {
            $url_suffix = '&sid='.$sessionId.'&cid='.$courseId.'&student_id='.$user_id.'&lp_id='.$lp_id.'&origin='.$origin;
        }

        $extend_all = 0;
        if (!empty($extendedAll)) {
            $extend_all_link = Display::url(
                Display::getMdiIcon(
                    ActionIcon::VIEW_LESS,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('Hide all attempts')
                ),
                api_get_self().'?'.api_get_cidreq().'&action=stats'.$url_suffix
            );
            $extend_all = 1;
        } else {
            $extend_all_link = Display::url(
                Display::getMdiIcon(
                    ActionIcon::VIEW_MORE,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('Show all attempts')
                ),
                api_get_self().'?'.api_get_cidreq().'&action=stats&extend_all=1'.$url_suffix
            );
        }

        if ('tracking' !== $origin) {
            $output .= '<div class="section-status">';
            $output .= Display::page_header(get_lang('My progress'));
            $output .= '</div>';
        }

        $actionColumn = null;
        if ('classic' === $type) {
            $actionColumn = ' <th>'.get_lang('Detail').'</th>';
        }

        $timeHeader = '<th class="lp_time" colspan="2">'.get_lang('Time').'</th>';
        if ($hideTime) {
            $timeHeader = '';
        }
        $output .= '<div class="table-responsive">';
        $output .= '<table id="lp_tracking" class="table tracking">
            <thead>
            <tr class="table-header">
                <th width="16">'.(true === $allowExtend ? $extend_all_link : '&nbsp;').'</th>
                <th colspan="4">
                    '.get_lang('Learning object name').'
                </th>
                <th colspan="2">
                    '.get_lang('Status').'
                </th>
                <th colspan="2">
                    '.get_lang('Score').'
                </th>
                '.$timeHeader.'
                '.$actionColumn.'
                </tr>
            </thead>
            <tbody>
        ';

        // Going through the items using the $items[] array instead of the database order ensures
        // we get them in the same order as in the imsmanifest file, which is rather random when using
        // the database table.
        $TBL_LP_ITEM = Database::get_course_table(TABLE_LP_ITEM);
        $TBL_LP_ITEM_VIEW = Database::get_course_table(TABLE_LP_ITEM_VIEW);
        $TBL_LP_VIEW = Database::get_course_table(TABLE_LP_VIEW);
        $tbl_quiz_questions = Database::get_course_table(TABLE_QUIZ_QUESTION);
        $TBL_QUIZ = Database::get_course_table(TABLE_QUIZ_TEST);
        $tbl_stats_exercices = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        $tbl_stats_attempts = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ATTEMPT);

        $viewQb = self::dbalQueryBuilder()
            ->select('max(view_count)')
            ->from($TBL_LP_VIEW)
            ->where('c_id = :courseId')
            ->andWhere('lp_id = :lpId')
            ->andWhere('user_id = :userId')
            ->setParameter('courseId', $courseId)
            ->setParameter('lpId', $lp_id)
            ->setParameter('userId', $user_id);
        self::andSessionCondition($viewQb, $sessionId);
        $view = (int) $viewQb->executeQuery()->fetchOne();

        $counter = 0;
        $total_time = 0;
        $h = get_lang('h');

        if (!empty($export_csv)) {
            $csvHeaders = [
                get_lang('Learning object name'),
                get_lang('Status'),
                get_lang('Score'),
            ];

            if (false === $hideTime) {
                $csvHeaders[] = get_lang('Time');
            }
            $csv_content[] = $csvHeaders;
        }

        $result_disabled_ext_all = true;
        $chapterTypes = learnpath::getChapterTypes();
        $accessToPdfExport = api_is_allowed_to_edit(false, false, true);

        $minimumAvailable = self::minimumTimeAvailable($sessionId, $courseId);
        $timeCourse = [];
        if ($minimumAvailable) {
            $timeCourse = self::getCalculateTime($user_id, $courseId, $sessionId);
            Session::write('trackTimeCourse', $timeCourse);
        }

        // Show lp items
        if (is_array($list) && count($list) > 0) {
            foreach ($list as $my_item_id) {
                $extend_this = 0;
                $order = 'DESC';
                if ((!empty($extendId) && $extendId == $my_item_id) || $extend_all) {
                    $extend_this = 1;
                    $order = 'ASC';
                }

                // Prepare statement to go through each attempt.
                $itemViewQb = self::dbalQueryBuilder()
                    ->select(
                        'iv.status as mystatus',
                        'v.view_count as mycount',
                        'iv.score as myscore',
                        'iv.total_time as mytime',
                        'i.iid as myid',
                        'i.lp_id as mylpid',
                        'iv.lp_view_id as mylpviewid',
                        'i.title as mytitle',
                        'i.max_score as mymaxscore',
                        'iv.max_score as myviewmaxscore',
                        'i.item_type as item_type',
                        'iv.view_count as iv_view_count',
                        'iv.iid as iv_id',
                        'path'
                    )
                    ->from($TBL_LP_ITEM, 'i')
                    ->innerJoin('i', $TBL_LP_ITEM_VIEW, 'iv', 'i.iid = iv.lp_item_id')
                    ->innerJoin('iv', $TBL_LP_VIEW, 'v', 'iv.lp_view_id = v.iid')
                    ->where('i.iid = :itemId')
                    ->andWhere('i.lp_id = :lpId')
                    ->andWhere('v.user_id = :userId')
                    ->setParameter('itemId', (int) $my_item_id)
                    ->setParameter('lpId', $lp_id)
                    ->setParameter('userId', $user_id)
                    ->orderBy('iv.view_count', $order);
                self::andSessionCondition($itemViewQb, $sessionId, 'v.session_id');
                if (!empty($view)) {
                    $itemViewQb->andWhere('v.view_count = :view')->setParameter('view', $view);
                }

                $itemViewRows = $itemViewQb->executeQuery()->fetchAllAssociative();
                $num = count($itemViewRows);
                $time_for_total = 0;
                $attemptResult = 0;

                if ($timeCourse) {
                    if (isset($timeCourse['learnpath_detailed']) &&
                        isset($timeCourse['learnpath_detailed'][$lp_id]) &&
                        isset($timeCourse['learnpath_detailed'][$lp_id][$my_item_id])
                    ) {
                        $attemptResult = $timeCourse['learnpath_detailed'][$lp_id][$my_item_id][$view];
                    }
                }

                // Extend all
                if (($extend_this || $extend_all) && $num > 0) {
                    $row = array_shift($itemViewRows);
                    $result_disabled_ext_all = false;
                    if ('quiz' === $row['item_type']) {
                        // Check results_disabled in quiz table.
                        if (1 === self::quizResultsDisabled($TBL_QUIZ, (string) $row['path'])) {
                            $result_disabled_ext_all = true;
                        }
                    }

                    // If there are several attempts, and the link to extend has been clicked, show each attempt...
                    $oddclass = 'row_even';
                    if (0 === ($counter % 2)) {
                        $oddclass = 'row_odd';
                    }
                    $extend_link = '';
                    if (!empty($inter_num)) {
                        $extend_link = Display::url(
                            Display::getMdiIcon(
                                ActionIcon::VISIBLE,
                                'ch-tool-icon',
                                null,
                                ICON_SIZE_SMALL,
                                get_lang('Hide attempt view')
                            ),
                            api_get_self().'?action=stats&fold_id='.$my_item_id.$url_suffix
                        );
                    }
                    $title = $row['mytitle'];

                    if (empty($title)) {
                        $title = learnpath::rl_get_resource_name($courseInfo['code'], $lp_id, $row['myid']);
                    }

                    if (in_array($row['item_type'], $chapterTypes)) {
                        $title = "<h4> $title </h4>";
                    }
                    $lesson_status = $row['mystatus'];
                    $title = Security::remove_XSS($title);
                    $counter++;

                    $action = null;
                    if ('classic' === $type) {
                        $action = '<td></td>';
                    }

                    if (in_array($row['item_type'], $chapterTypes)) {
                        $output .= '<tr class="'.$oddclass.'">
                                <td>'.$extend_link.'</td>
                                <td colspan="4">
                                   '.$title.'
                                </td>
                                <td colspan="2">'.learnpathItem::humanize_status($lesson_status, true, $type).'</td>
                                <td colspan="2"></td>
                                <td colspan="2"></td>
                                '.$action.'
                            </tr>';
                        continue;
                    } else {
                        $output .= '<tr class="'.$oddclass.'">
                                <td>'.$extend_link.'</td>
                                <td colspan="4">'.$title.'</td>
                                <td colspan="2"></td>
                                <td colspan="2"></td>
                                <td colspan="2"></td>
                                '.$action.'
                            </tr>';
                    }

                    $attemptCount = 1;
                    do {
                        // Check if there are interactions below.
                        $extend_attempt_link = '';
                        $extend_this_attempt = 0;

                        if ($timeCourse) {
                            //$attemptResult = 0;
                            if (isset($timeCourse['learnpath_detailed']) &&
                                isset($timeCourse['learnpath_detailed'][$lp_id]) &&
                                isset($timeCourse['learnpath_detailed'][$lp_id][$my_item_id])
                            ) {
                                $attemptResult = $timeCourse['learnpath_detailed'][$lp_id][$my_item_id][$row['iv_view_count']];
                            }
                        }
                        if ((
                                learnpath::get_interactions_count_from_db($row['iv_id'], $courseId) > 0 ||
                                learnpath::get_objectives_count_from_db($row['iv_id'], $courseId) > 0
                            ) &&
                            !$extend_all
                        ) {
                            if ($extendAttemptId == $row['iv_id']) {
                                // The extend button for this attempt has been clicked.
                                $extend_this_attempt = 1;
                                $extend_attempt_link = Display::url(
                                    Display::getMdiIcon(
                                        ActionIcon::VISIBLE,
                                        'ch-tool-icon',
                                        null,
                                        ICON_SIZE_SMALL,
                                        get_lang('Hide attempt view')
                                    ),
                                    api_get_self().'?action=stats&extend_id='.$my_item_id.'&fold_attempt_id='.$row['iv_id'].$url_suffix
                                );
                                if ($accessToPdfExport) {
                                    $extend_attempt_link .= '&nbsp;'.
                                        Display::url(
                                            Display::getMdiIcon(
                                                ActionIcon::EXPORT_PDF,
                                                'ch-tool-icon',
                                                null,
                                                ICON_SIZE_SMALL,
                                                get_lang('Export to PDF')
                                            ),
                                            api_get_self().'?action=export_stats&extend_id='.$my_item_id.'&extend_attempt_id='.$row['iv_id'].$url_suffix,
                                            ['class' => 'export']
                                        );
                                }
                            } else { // Same case if fold_attempt_id is set, so not implemented explicitly.
                                // The "extend" button for this attempt has not been clicked.
                                $extend_attempt_link = Display::url(
                                    Display::getMdiIcon(
                                        ActionIcon::INVISIBLE,
                                        'ch-tool-icon',
                                        null,
                                        ICON_SIZE_SMALL,
                                        get_lang('Extend attempt view')
                                    ),
                                    api_get_self().'?action=stats&extend_id='.$my_item_id.'&extend_attempt_id='.$row['iv_id'].$url_suffix
                                );
                                if ($accessToPdfExport) {
                                    $extend_attempt_link .= '&nbsp;'.
                                        Display::url(
                                            Display::getMdiIcon(
                                                ActionIcon::EXPORT_PDF,
                                                'ch-tool-icon',
                                                null,
                                                ICON_SIZE_SMALL,
                                                get_lang('Export to PDF')
                                            ),
                                            api_get_self().'?action=export_stats&extend_id='.$my_item_id.'&extend_attempt_id='.$row['iv_id'].$url_suffix,
                                            ['class' => 'export']
                                        );
                                }
                            }
                        }

                        $oddclass = 'row_even';
                        if (0 == ($counter % 2)) {
                            $oddclass = 'row_odd';
                        }

                        $lesson_status = $row['mystatus'];
                        $score = $row['myscore'];
                        $time_for_total += $row['mytime'];
                        $attemptTime = $row['mytime'];

                        if ($minimumAvailable) {
                            $lp_time = $timeCourse[TOOL_LEARNPATH];
                            $lpTime = null;
                            if (isset($lp_time[$lp_id])) {
                                $lpTime = (int) $lp_time[$lp_id];
                            }
                            $time_for_total = $lpTime;

                            if ($timeCourse) {
                                $time_for_total = (int) $attemptResult;
                                $attemptTime = (int) $attemptResult;
                            }
                        }

                        $time = learnpathItem::getScormTimeFromParameter('js', $attemptTime);

                        if (0 == $score) {
                            $maxscore = $row['mymaxscore'];
                        } else {
                            if ('sco' === $row['item_type']) {
                                if (!empty($row['myviewmaxscore']) && $row['myviewmaxscore'] > 0) {
                                    $maxscore = $row['myviewmaxscore'];
                                } elseif ('' === $row['myviewmaxscore']) {
                                    $maxscore = 0;
                                } else {
                                    $maxscore = $row['mymaxscore'];
                                }
                            } else {
                                $maxscore = $row['mymaxscore'];
                            }
                        }

                        // Remove "NaN" if any (@todo: locate the source of these NaN)
                        $time = str_replace('NaN', '00'.$h.'00\'00"', $time);

                        if ('dir' !== $row['item_type']) {
                            if (!$is_allowed_to_edit && $result_disabled_ext_all) {
                                $view_score = Display::getMdiIcon(
                                    ActionIcon::INVISIBLE,
                                    'ch-tool-icon',
                                    null,
                                    ICON_SIZE_SMALL,
                                    get_lang('Results hidden by the exercise setting')
                                );
                            } else {
                                switch ($row['item_type']) {
                                    case 'sco':
                                        if (0 == $maxscore) {
                                            $view_score = $score;
                                        } else {
                                            $view_score = ExerciseLib::show_score(
                                                $score,
                                                $maxscore,
                                                false
                                            );
                                        }
                                        break;
                                    case 'document':
                                        $view_score = (0 == $score ? '/' : ExerciseLib::show_score($score, $maxscore, false));
                                        break;
                                    default:
                                        $view_score = ExerciseLib::show_score(
                                            $score,
                                            $maxscore,
                                            false
                                        );
                                        break;
                                }
                            }

                            $action = null;
                            if ('classic' === $type) {
                                $action = '<td></td>';
                            }
                            $timeRow = '<td class="lp_time" colspan="2">'.$time.'</td>';
                            if ($hideTime) {
                                $timeRow = '';
                            }
                            $output .= '<tr class="'.$oddclass.'">
                                    <td></td>
                                    <td style="width:70px;float:inline-start;">'.$extend_attempt_link.'</td>
                                    <td colspan="3">'.get_lang('Attempt').' '.$attemptCount.'</td>
                                    <td colspan="2">'.learnpathItem::humanize_status($lesson_status, true, $type).'</td>
                                    <td colspan="2">'.$view_score.'</td>
                                    '.$timeRow.'
                                    '.$action.'
                                </tr>';
                            $attemptCount++;
                            if (!empty($export_csv)) {
                                $temp = [];
                                $temp[] = $title = Security::remove_XSS($title);
                                $temp[] = Security::remove_XSS(
                                    learnpathItem::humanize_status($lesson_status, false, $type)
                                );

                                if ('quiz' === $row['item_type']) {
                                    if (!$is_allowed_to_edit && $result_disabled_ext_all) {
                                        $temp[] = '/';
                                    } else {
                                        $temp[] = (0 == $score ? '0/'.$maxscore : (0 == $maxscore ? $score : $score.'/'.float_format($maxscore, 1)));
                                    }
                                } else {
                                    $temp[] = (0 == $score ? '/' : (0 == $maxscore ? $score : $score.'/'.float_format($maxscore, 1)));
                                }

                                if (false === $hideTime) {
                                    $temp[] = $time;
                                }
                                $csv_content[] = $temp;
                            }
                        }

                        $counter++;
                        $action = null;
                        if ('classic' === $type) {
                            $action = '<td></td>';
                        }

                        if ($extend_this_attempt || $extend_all) {
                            $list1 = learnpath::get_iv_interactions_array($row['iv_id'], $courseId);
                            foreach ($list1 as $id => $interaction) {
                                $oddclass = 'row_even';
                                if (0 == ($counter % 2)) {
                                    $oddclass = 'row_odd';
                                }
                                $timeRow = '<td class="lp_time">'.$interaction['time'].'</td>';
                                if ($hideTime) {
                                    $timeRow = '';
                                }

                                $output .= '<tr class="'.$oddclass.'">
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                        <td>'.$interaction['order_id'].'</td>
                                        <td>'.$interaction['id'].'</td>';

                                $output .= '
                                        <td colspan="2">'.$interaction['type'].'</td>
                                        <td>'.$interaction['student_response_formatted'].'</td>
                                        <td>'.$interaction['result'].'</td>
                                        <td>'.$interaction['latency'].'</td>
                                        '.$timeRow.'
                                        '.$action.'
                                    </tr>';
                                $counter++;
                            }
                            $list2 = learnpath::get_iv_objectives_array($row['iv_id'], $courseId);
                            foreach ($list2 as $id => $interaction) {
                                $oddclass = 'row_even';
                                if (0 === ($counter % 2)) {
                                    $oddclass = 'row_odd';
                                }
                                $output .= '<tr class="'.$oddclass.'">
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                        <td>'.$interaction['order_id'].'</td>
                                        <td colspan="2">'.$interaction['objective_id'].'</td>
                                        <td colspan="2">'.$interaction['status'].'</td>
                                        <td>'.$interaction['score_raw'].'</td>
                                        <td>'.$interaction['score_max'].'</td>
                                        <td>'.$interaction['score_min'].'</td>
                                        '.$action.'
                                     </tr>';
                                $counter++;
                            }
                        }
                    } while ($row = array_shift($itemViewRows));
                } elseif ($num > 0) {
                    // Not extended.
                    $row = array_shift($itemViewRows);
                    $my_id = $row['myid'];
                    $my_lp_id = $row['mylpid'];
                    $my_lp_view_id = $row['mylpviewid'];
                    $my_path = $row['path'];
                    $result_disabled_ext_all = false;
                    if ('quiz' === $row['item_type']) {
                        // Check results_disabled in quiz table.
                        if (1 === self::quizResultsDisabled($TBL_QUIZ, (string) $my_path)) {
                            $result_disabled_ext_all = true;
                        }
                    }

                    // Check if there are interactions below
                    $extend_this_attempt = 0;
                    $inter_num = learnpath::get_interactions_count_from_db($row['iv_id'], $courseId);
                    $objec_num = learnpath::get_objectives_count_from_db($row['iv_id'], $courseId);
                    $extend_attempt_link = '';
                    if ($inter_num > 0 || $objec_num > 0) {
                        if (!empty($extendAttemptId) && $extendAttemptId == $row['iv_id']) {
                            // The extend button for this attempt has been clicked.
                            $extend_this_attempt = 1;
                            $extend_attempt_link = Display::url(
                                Display::getMdiIcon(
                                    ActionIcon::VISIBLE,
                                    'ch-tool-icon',
                                    null,
                                    ICON_SIZE_SMALL,
                                    get_lang('Hide attempt view')
                                ),
                                api_get_self().'?action=stats&extend_id='.$my_item_id.'&fold_attempt_id='.$row['iv_id'].$url_suffix
                            );
                        } else {
                            // Same case if fold_attempt_id is set, so not implemented explicitly.
                            // The "Extend" button for this attempt has not been clicked.
                            $extend_attempt_link = Display::url(
                                Display::getMdiIcon(
                                    ActionIcon::INVISIBLE,
                                    'ch-tool-icon',
                                    null,
                                    ICON_SIZE_SMALL,
                                    get_lang('Extend attempt view')
                                ),
                                api_get_self().'?action=stats&extend_id='.$my_item_id.'&extend_attempt_id='.$row['iv_id'].$url_suffix
                            );
                        }
                    }

                    $oddclass = 'row_even';
                    if (0 == ($counter % 2)) {
                        $oddclass = 'row_odd';
                    }

                    $extend_link = '';
                    if ($inter_num > 1) {
                        $extend_link = Display::url(
                            Display::getMdiIcon(
                                ActionIcon::INVISIBLE,
                                'ch-tool-icon',
                                null,
                                ICON_SIZE_SMALL,
                                get_lang('Extend attempt view')
                            ),
                            api_get_self().'?action=stats&extend_id='.$my_item_id.'&extend_attempt_id='.$row['iv_id'].$url_suffix
                        );
                    }

                    $lesson_status = $row['mystatus'];
                    $score = $row['myscore'];
                    $subtotal_time = $row['mytime'];
                    foreach ($itemViewRows as $tmp_row) {
                        $subtotal_time += $tmp_row['mytime'];
                    }

                    $title = $row['mytitle'];
                    // Selecting the exe_id from stats attempts tables in order to look the max score value.
                    $lastAttemptQb = self::lpExerciseAttemptsQueryBuilder(
                        $tbl_stats_exercices,
                        $row['path'],
                        $user_id,
                        $lp_id,
                        $row['myid'],
                        $courseId
                    )
                        ->select('exe_id')
                        ->orderBy('exe_date', 'DESC')
                        ->setMaxResults(1);
                    self::andSessionCondition($lastAttemptQb, $sessionId);
                    $id_last_attempt = $lastAttemptQb->executeQuery()->fetchOne();
                    if (false === $id_last_attempt) {
                        $id_last_attempt = null;
                    }

                    switch ($row['item_type']) {
                        case 'sco':
                            if (!empty($row['myviewmaxscore']) && $row['myviewmaxscore'] > 0) {
                                $maxscore = $row['myviewmaxscore'];
                            } elseif ('' === $row['myviewmaxscore']) {
                                $maxscore = 0;
                            } else {
                                $maxscore = $row['mymaxscore'];
                            }
                            break;
                        case 'quiz':
                            // Get score and total time from last attempt of a exercise en lp.
                            $row_score = self::dbalQueryBuilder()
                                ->select('iid', 'score')
                                ->from($TBL_LP_ITEM_VIEW)
                                ->where('lp_item_id = :itemId')
                                ->andWhere('lp_view_id = :viewId')
                                ->setParameter('itemId', (int) $my_id)
                                ->setParameter('viewId', (int) $my_lp_view_id)
                                ->orderBy('view_count', 'DESC')
                                ->setMaxResults(1)
                                ->executeQuery()
                                ->fetchAssociative();

                            $totalTime = self::dbalQueryBuilder()
                                ->select('SUM(total_time) as total_time')
                                ->from($TBL_LP_ITEM_VIEW)
                                ->where('lp_item_id = :itemId')
                                ->andWhere('lp_view_id = :viewId')
                                ->setParameter('itemId', (int) $my_id)
                                ->setParameter('viewId', (int) $my_lp_view_id)
                                ->executeQuery()
                                ->fetchOne();

                            $score = 0;
                            $subtotal_time = 0;
                            if (false !== $row_score) {
                                $score = (float) $row_score['score'];
                                $subtotal_time = (int) $totalTime;
                            }
                            // Selecting the max score from an attempt.
                            $distinctQuestionsSql = self::dbalQueryBuilder()
                                ->select('DISTINCT question_id', 'marks', 'ponderation')
                                ->from($tbl_stats_attempts, 'at')
                                ->innerJoin('at', $tbl_quiz_questions, 'q', 'q.iid = at.question_id')
                                ->where('exe_id = :lastAttemptId')
                                ->getSQL();
                            $maxscore = self::dbalQueryBuilder()
                                ->select('SUM(t.ponderation) as maxscore')
                                ->from('('.$distinctQuestionsSql.')', 't')
                                ->setParameter('lastAttemptId', $id_last_attempt)
                                ->executeQuery()
                                ->fetchOne();

                            // Get duration time from track_e_exercises.exe_duration instead of lp_view_item.total_time
                            $durationQb = self::lpExerciseAttemptsQueryBuilder(
                                $tbl_stats_exercices,
                                $row['path'],
                                $user_id,
                                $lp_id,
                                $row['myid'],
                                $courseId
                            )
                                ->select('SUM(exe_duration) exe_duration');
                            // The base context is stored as NULL in track_e_exercises.session_id.
                            self::andSessionCondition($durationQb, (int) $sessionId);
                            $durationRow = $durationQb
                                ->executeQuery()
                                ->fetchAssociative();
                            if (!empty($durationRow['exe_duration'])) {
                                $exeDuration = $durationRow['exe_duration'];
                                if ($exeDuration != $subtotal_time &&
                                    !empty($row_score['iid']) &&
                                    !empty($exeDuration)
                                ) {
                                    $subtotal_time = $exeDuration;
                                    // Update c_lp_item_view.total_time
                                    self::dbalQueryBuilder()
                                        ->update($TBL_LP_ITEM_VIEW)
                                        ->set('total_time', ':totalTime')
                                        ->where('iid = :iid')
                                        ->setParameter('totalTime', $exeDuration)
                                        ->setParameter('iid', (int) $row_score['iid'])
                                        ->executeStatement();
                                }
                            }
                            break;
                        default:
                            $maxscore = $row['mymaxscore'];
                            break;
                    }

                    $time_for_total = $subtotal_time;
                    $time = learnpathItem::getScormTimeFromParameter('js', $subtotal_time);
                    if (empty($title)) {
                        $title = learnpath::rl_get_resource_name(
                            $courseInfo['code'],
                            $lp_id,
                            $row['myid']
                        );
                    }

                    $action = null;
                    if ('classic' === $type) {
                        $action = '<td></td>';
                    }

                    if (in_array($row['item_type'], $chapterTypes)) {
                        $title = Security::remove_XSS($title);
                        $output .= '<tr class="'.$oddclass.'">
                                <td>'.$extend_link.'</td>
                                <td colspan="10">
                                <h4>'.$title.'</h4>
                                </td>
                                '.$action.'
                            </tr>';
                    } else {
                        $correct_test_link = '-';
                        $showRowspan = false;
                        if ('quiz' === $row['item_type']) {
                            $my_url_suffix = '&cid='.$courseId.'&student_id='.$user_id.'&lp_id='.intval($row['mylpid']).'&origin='.$origin;
                            $numQb = self::lpExerciseAttemptsQueryBuilder(
                                $tbl_stats_exercices,
                                $row['path'],
                                $user_id,
                                $lp_id,
                                $row['myid'],
                                $courseId
                            )
                                ->select('COUNT(*)');
                            self::andSessionCondition($numQb, (int) $sessionId);
                            $num = (int) $numQb
                                ->executeQuery()
                                ->fetchOne();
                            $showRowspan = false;
                            if ($num > 0) {
                                $linkId = 'link_'.$my_id;
                                if (1 == $extendedAttempt &&
                                    $lp_id == $my_lp_id &&
                                    $lp_item_id == $my_id
                                ) {
                                    $showRowspan = true;
                                    $correct_test_link = Display::url(
                                        Display::getMdiIcon(
                                            ActionIcon::VIEW_LESS,
                                            'ch-tool-icon',
                                            null,
                                            ICON_SIZE_SMALL,
                                            get_lang('Hide all attempts')
                                        ),
                                        api_get_self().'?action=stats'.$my_url_suffix.'&sid='.$sessionId.'&lp_item_id='.$my_id.'#'.$linkId,
                                        ['id' => $linkId]
                                    );
                                } else {
                                    $correct_test_link = Display::url(
                                        Display::getMdiIcon(
                                            ActionIcon::VIEW_MORE,
                                            'ch-tool-icon',
                                            null,
                                            ICON_SIZE_SMALL,
                                            get_lang(
                                                'Show all attempts by exercise'
                                            )
                                        ),
                                        api_get_self().'?action=stats&extend_attempt=1'.$my_url_suffix.'&sid='.$sessionId.'&lp_item_id='.$my_id.'#'.$linkId,
                                        ['id' => $linkId]
                                    );
                                }
                            }
                        }

                        $title = Security::remove_XSS($title);
                        $action = null;
                        if ('classic' === $type) {
                            $action = '<td '.($showRowspan ? 'rowspan="2"' : '').'>'.$correct_test_link.'</td>';
                        }

                        if ($lp_id == $my_lp_id && false) {
                            $output .= '<tr class ='.$oddclass.'>
                                    <td>'.$extend_link.'</td>
                                    <td colspan="4">'.$title.'</td>
                                    <td colspan="2">&nbsp;</td>
                                    <td colspan="2">&nbsp;</td>
                                    <td colspan="2">&nbsp;</td>
                                    '.$action.'
                                </tr>';
                            $output .= '</tr>';
                        } else {
                            if ($lp_id == $my_lp_id && $lp_item_id == $my_id) {
                                $output .= "<tr class='$oddclass'>";
                            } else {
                                $output .= "<tr class='$oddclass'>";
                            }

                            $scoreItem = null;
                            if ('quiz' === $row['item_type']) {
                                if (!$is_allowed_to_edit && $result_disabled_ext_all) {
                                    $scoreItem .= Display::getMdiIcon(
                                        ActionIcon::INVISIBLE,
                                        'ch-tool-icon',
                                        null,
                                        ICON_SIZE_SMALL,
                                        get_lang('Results hidden by the exercise setting')
                                    );
                                } else {
                                    $scoreItem .= ExerciseLib::show_score($score, $maxscore, false);
                                }
                            } else {
                                $scoreItem .= 0 == $score ? '/' : (0 == $maxscore ? $score : $score.'/'.$maxscore);
                            }

                            $timeRow = '<td class="lp_time" colspan="2">'.$time.'</td>';
                            if ($hideTime) {
                                $timeRow = '';
                            }

                            $output .= '
                                <td>'.$extend_link.'</td>
                                <td colspan="4">'.$title.'</td>
                                <td colspan="2">'.learnpathitem::humanize_status($lesson_status).'</td>
                                <td colspan="2">'.$scoreItem.'</td>
                                '.$timeRow.'
                                '.$action.'
                             ';
                            $output .= '</tr>';
                        }

                        if (!empty($export_csv)) {
                            $temp = [];
                            $temp[] = api_html_entity_decode($title, ENT_QUOTES);
                            $temp[] = api_html_entity_decode($lesson_status, ENT_QUOTES);
                            if ('quiz' === $row['item_type']) {
                                if (!$is_allowed_to_edit && $result_disabled_ext_all) {
                                    $temp[] = '/';
                                } else {
                                    $temp[] = (0 == $score ? '0/'.$maxscore : (0 == $maxscore ? $score : $score.'/'.float_format($maxscore, 1)));
                                }
                            } else {
                                $temp[] = (0 == $score ? '/' : (0 == $maxscore ? $score : $score.'/'.float_format($maxscore, 1)));
                            }

                            if (false === $hideTime) {
                                $temp[] = $time;
                            }
                            $csv_content[] = $temp;
                        }
                    }

                    $counter++;
                    $action = null;
                    if ('classic' === $type) {
                        $action = '<td></td>';
                    }

                    if ($extend_this_attempt || $extend_all) {
                        $list1 = learnpath::get_iv_interactions_array($row['iv_id'], $courseId);
                        foreach ($list1 as $id => $interaction) {
                            $oddclass = 'row_even';
                            if (0 == ($counter % 2)) {
                                $oddclass = 'row_odd';
                            }
                            $timeRow = '<td class="lp_time">'.$interaction['time'].'</td>';
                            if ($hideTime) {
                                $timeRow = '';
                            }

                            $output .= '<tr class="'.$oddclass.'">
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td>'.$interaction['order_id'].'</td>
                                    <td>'.$interaction['id'].'</td>
                                    <td colspan="2">'.$interaction['type'].'</td>
                                    <td>'.(0 === $id ? $interaction['student_response'] : htmlspecialchars(urldecode($interaction['student_response']), ENT_QUOTES)).'</td>
                                    <td>'.$interaction['result'].'</td>
                                    <td>'.$interaction['latency'].'</td>
                                    '.$timeRow.'
                                    '.$action.'
                               </tr>';
                            $counter++;
                        }

                        $list2 = learnpath::get_iv_objectives_array($row['iv_id'], $courseId);
                        foreach ($list2 as $id => $interaction) {
                            $oddclass = 'row_even';
                            if (0 == ($counter % 2)) {
                                $oddclass = 'row_odd';
                            }
                            $output .= '<tr class="'.$oddclass.'">
                                    <td></td>
                                    <td></td>
                                    <td></td>
                                    <td>'.$interaction['order_id'].'</td>
                                    <td colspan="2">'.$interaction['objective_id'].'</td>
                                    <td colspan="2">'.$interaction['status'].'</td>
                                    <td>'.$interaction['score_raw'].'</td>
                                    <td>'.$interaction['score_max'].'</td>
                                    <td>'.$interaction['score_min'].'</td>
                                    '.$action.'
                               </tr>';
                            $counter++;
                        }
                    }

                    // Attempts listing by exercise.
                    if ($lp_id == $my_lp_id && $lp_item_id == $my_id && $extendedAttempt) {
                        // Get attempts of a exercise.
                        if (!empty($lp_id) &&
                            !empty($lp_item_id) &&
                            'quiz' === $row['item_type']
                        ) {
                            $row_path = self::dbalQueryBuilder()
                                ->select('path')
                                ->from($TBL_LP_ITEM)
                                ->where('iid = :itemId')
                                ->andWhere('lp_id = :lpId')
                                ->setParameter('itemId', (string) $lp_item_id)
                                ->setParameter('lpId', (string) $lp_id)
                                ->executeQuery()
                                ->fetchAssociative();

                            if (false !== $row_path) {
                                $attemptsQb = self::lpExerciseAttemptsQueryBuilder(
                                    $tbl_stats_exercices,
                                    (int) $row_path['path'],
                                    $user_id,
                                    $lp_id,
                                    $lp_item_id,
                                    $courseId
                                )
                                    ->select('*');
                                self::andSessionCondition($attemptsQb, (int) $sessionId);
                                $attemptRows = $attemptsQb
                                    ->orderBy('exe_date')
                                    ->executeQuery()
                                    ->fetchAllAssociative();
                                $num_attempts = count($attemptRows);
                                if ($num_attempts > 0) {
                                    $n = 1;
                                    foreach ($attemptRows as $row_attempts) {
                                        $my_score = $row_attempts['score'];
                                        $my_maxscore = $row_attempts['max_score'];
                                        $my_exe_id = $row_attempts['exe_id'];
                                        $mktime_start_date = api_strtotime($row_attempts['start_date'], 'UTC');
                                        $mktime_exe_date = api_strtotime($row_attempts['exe_date'], 'UTC');
                                        $time_attemp = ' - ';
                                        if ($mktime_start_date && $mktime_exe_date) {
                                            $time_attemp = api_format_time($row_attempts['exe_duration'], 'js');
                                        }
                                        if (!$is_allowed_to_edit && $result_disabled_ext_all) {
                                            $view_score = Display::getMdiIcon(
                                                ActionIcon::INVISIBLE,
                                                'ch-tool-icon',
                                                null,
                                                ICON_SIZE_SMALL,
                                                get_lang('Results hidden by the exercise setting')
                                            );
                                        } else {
                                            // Show only float when need it
                                            if (0 == $my_score) {
                                                $view_score = ExerciseLib::show_score(
                                                    0,
                                                    $my_maxscore,
                                                    false
                                                );
                                            } else {
                                                if (0 == $my_maxscore) {
                                                    $view_score = $my_score;
                                                } else {
                                                    $view_score = ExerciseLib::show_score(
                                                        $my_score,
                                                        $my_maxscore,
                                                        false
                                                    );
                                                }
                                            }
                                        }
                                        $my_lesson_status = $row_attempts['status'];
                                        if ('' === $my_lesson_status) {
                                            $my_lesson_status = learnpathitem::humanize_status('completed');
                                        } elseif ('incomplete' === $my_lesson_status) {
                                            $my_lesson_status = learnpathitem::humanize_status('incomplete');
                                        }
                                        $timeRow = '<td class="lp_time" colspan="2">'.$time_attemp.'</td>';
                                        if ($hideTime) {
                                            $timeRow = '';
                                        }

                                        $output .= '<tr class="'.$oddclass.'" >
                                        <td></td>
                                        <td>'.$extend_attempt_link.'</td>
                                        <td colspan="3">'.get_lang('Attempt').' '.$n.'</td>
                                        <td colspan="2">'.$my_lesson_status.'</td>
                                        <td colspan="2">'.$view_score.'</td>
                                        '.$timeRow;

                                        if ('classic' === $action) {
                                            if ('tracking' !== $origin) {
                                                if (!$is_allowed_to_edit && $result_disabled_ext_all) {
                                                    $output .= '<td>
                                                            <img
                                                                src="'.Display::returnIconPath('quiz_na.gif').'"
                                                                alt="'.get_lang('Show attempt').'"
                                                                title="'.get_lang('Show attempt').'" />
                                                            </td>';
                                                } else {
                                                    $output .= '<td>
                                                            <a
                                                                href="../exercise/exercise_show.php?origin='.$origin.'&id='.$my_exe_id.'&cid='.$courseId.'"
                                                                target="_parent">
                                                            <img
                                                                src="'.Display::returnIconPath('quiz.png').'"
                                                                alt="'.get_lang('Show attempt').'"
                                                                title="'.get_lang('Show attempt').'" />
                                                            </a></td>';
                                                }
                                            } else {
                                                if (!$is_allowed_to_edit && $result_disabled_ext_all) {
                                                    $output .= '<td>
                                                                <img
                                                                    src="'.Display::returnIconPath('quiz_na.gif').'"
                                                                    alt="'.get_lang('Show and grade attempt').'"
                                                                    title="'.get_lang('Show and grade attempt').'" />
                                                                </td>';
                                                } else {
                                                    $output .= '<td>
                                                                    <a
                                                                        href="../exercise/exercise_show.php?cid='.$courseId.'&origin=correct_exercise_in_lp&id='.$my_exe_id.'"
                                                                        target="_parent">
                                                                    <img
                                                                        src="'.Display::returnIconPath('quiz.gif').'"
                                                                        alt="'.get_lang('Show and grade attempt').'"
                                                                        title="'.get_lang('Show and grade attempt').'">
                                                                    </a>
                                                                    </td>';
                                                }
                                            }
                                        }
                                        $output .= '</tr>';
                                        $n++;
                                    }
                                }
                                $output .= '<tr><td colspan="12">&nbsp;</td></tr>';
                            }
                        }
                    }
                }

                $total_time += $time_for_total;
                // QUIZZ IN LP
                $a_my_id = [];
                if (!empty($my_lp_id)) {
                    $a_my_id[] = $my_lp_id;
                }
            }
        }

        // NOT Extend all "left green cross"
        if (!empty($a_my_id)) {
            if ($extendedAttempt) {
                // "Right green cross" extended
                $total_score = self::get_avg_student_score(
                    $user_id,
                    $course,
                    $a_my_id,
                    $session,
                    false,
                    false
                );
            } else {
                // "Left green cross" extended
                $total_score = self::get_avg_student_score(
                    $user_id,
                    $course,
                    $a_my_id,
                    $session,
                    false,
                    true
                );
            }
        } else {
            // Extend all "left green cross"
            $total_score = self::get_avg_student_score(
                $user_id,
                $course,
                [$lp_id],
                $session,
                false,
                false
            );
        }

        $total_time = learnpathItem::getScormTimeFromParameter('js', $total_time);
        $total_time = str_replace('NaN', '00'.$h.'00\'00"', $total_time);

        if (!$is_allowed_to_edit && $result_disabled_ext_all) {
            $final_score = Display::getMdiIcon(
                ActionIcon::INVISIBLE,
                'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                get_lang('Results hidden by the exercise setting')
            );
            $finalScoreToCsv = get_lang('Results hidden by the exercise setting');
        } else {
            if (is_numeric($total_score)) {
                $final_score = $total_score.'%';
            } else {
                $final_score = $total_score;
            }
            $finalScoreToCsv = $final_score;
        }
        $progress = learnpath::getProgress($lp_id, $user_id, $courseId, $sessionId);

        $oddclass = 'row_even';
        if (0 == ($counter % 2)) {
            $oddclass = 'row_odd';
        }

        $action = null;
        if ('classic' === $type) {
            $action = '<td></td>';
        }

        $timeTotal = '<td class="lp_time" colspan="2">'.$total_time.'</div>';
        if ($hideTime) {
            $timeTotal = '';
        }

        $output .= '<tr class="'.$oddclass.'">
                <td></td>
                <td colspan="4">
                    <i>'.get_lang('Total of completed learning objects').'</i>
                </td>
                <td colspan="2">'.$progress.'%</td>
                <td colspan="2">'.$final_score.'</td>
                '.$timeTotal.'
                '.$action.'
           </tr>';

        $output .= '
                    </tbody>
                </table>
            </div>
        ';

        if (!empty($export_csv)) {
            $temp = [
                '',
                '',
                '',
                '',
            ];
            $csv_content[] = $temp;
            $temp = [
                get_lang('Total of completed learning objects'),
                '',
                $finalScoreToCsv,
            ];

            if (false === $hideTime) {
                $temp[] = $total_time;
            }

            $csv_content[] = $temp;
            ob_end_clean();
            Export::arrayToCsv($csv_content, 'reporting_learning_path_details');
            exit;
        }

        return $output;
    }

    /**
     * @param int  $userId
     * @param bool $getCount
     *
     * @return array
     */
    public static function getStats($userId, $getCount = false)
    {
        $courses = [];
        $assignedCourses = [];
        $drhCount = 0;
        $teachersCount = 0;
        $studentsCount = 0;
        $studentBossCount = 0;
        $courseCount = 0;
        $sessionCount = 0;
        $assignedCourseCount = 0;

        if (api_is_hrm() && api_hrm_can_access_all_session_content()) {
            $studentList = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
                'drh_all',
                $userId,
                false,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                [],
                [],
                STUDENT
            );

            $students = [];
            if (is_array($studentList)) {
                foreach ($studentList as $studentData) {
                    $students[] = $studentData['user_id'];
                }
            }

            $studentBossesList = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
                'drh_all',
                $userId,
                $getCount,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                [],
                [],
                STUDENT_BOSS
            );

            if ($getCount) {
                $studentBossCount = $studentBossesList;
            } else {
                $studentBosses = [];
                if (is_array($studentBossesList)) {
                    foreach ($studentBossesList as $studentBossData) {
                        $studentBosses[] = $studentBossData['user_id'];
                    }
                }
            }

            $teacherList = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
                'drh_all',
                $userId,
                $getCount,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                [],
                [],
                COURSEMANAGER
            );

            if ($getCount) {
                $teachersCount = $teacherList;
            } else {
                $teachers = [];
                foreach ($teacherList as $teacherData) {
                    $teachers[] = $teacherData['user_id'];
                }
            }

            $humanResources = SessionManager::getAllUsersFromCoursesFromAllSessionFromStatus(
                'drh_all',
                $userId,
                $getCount,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                [],
                [],
                DRH
            );

            if ($getCount) {
                $drhCount = $humanResources;
            } else {
                $humanResourcesList = [];
                if (is_array($humanResources)) {
                    foreach ($humanResources as $item) {
                        $humanResourcesList[] = $item['user_id'];
                    }
                }
            }

            $platformCourses = SessionManager::getAllCoursesFollowedByUser(
                $userId,
                null,
                null,
                null,
                null,
                null,
                $getCount
            );

            if ($getCount) {
                $courseCount = $platformCourses;
            } else {
                foreach ($platformCourses as $course) {
                    $courses[$course['code']] = $course['code'];
                }
            }

            $sessions = SessionManager::get_sessions_followed_by_hrm(
                $userId,
                null,
                null,
                false
            );
        } else {
            $studentList = UserManager::getUsersFollowedByUser(
                $userId,
                STUDENT,
                false,
                false,
                false,
                null,
                null,
                null,
                null,
                null,
                null,
                COURSEMANAGER
            );

            $students = [];
            if (is_array($studentList)) {
                foreach ($studentList as $studentData) {
                    $students[] = $studentData['user_id'];
                }
            }

            $studentBossesList = UserManager::getUsersFollowedByUser(
                $userId,
                STUDENT_BOSS,
                false,
                false,
                $getCount,
                null,
                null,
                null,
                null,
                null,
                null,
                COURSEMANAGER
            );

            if ($getCount) {
                $studentBossCount = $studentBossesList;
            } else {
                $studentBosses = [];
                if (is_array($studentBossesList)) {
                    foreach ($studentBossesList as $studentBossData) {
                        $studentBosses[] = $studentBossData['user_id'];
                    }
                }
            }

            $teacherList = UserManager::getUsersFollowedByUser(
                $userId,
                COURSEMANAGER,
                false,
                false,
                $getCount,
                null,
                null,
                null,
                null,
                null,
                null,
                COURSEMANAGER
            );

            if ($getCount) {
                $teachersCount = $teacherList;
            } else {
                $teachers = [];
                foreach ($teacherList as $teacherData) {
                    $teachers[] = $teacherData['user_id'];
                }
            }

            $humanResources = UserManager::getUsersFollowedByUser(
                $userId,
                DRH,
                false,
                false,
                $getCount,
                null,
                null,
                null,
                null,
                null,
                null,
                COURSEMANAGER
            );

            if ($getCount) {
                $drhCount = $humanResources;
            } else {
                $humanResourcesList = [];
                foreach ($humanResources as $item) {
                    $humanResourcesList[] = $item['user_id'];
                }
            }

            $platformCourses = CourseManager::getCoursesFollowedByUser(
                $userId,
                COURSEMANAGER,
                null,
                null,
                null,
                null,
                $getCount,
                null,
                null,
                true
            );

            if ($getCount) {
                $assignedCourseCount = $platformCourses;
            } else {
                foreach ($platformCourses as $course) {
                    $assignedCourses[$course['code']] = $course['code'];
                }
            }

            $platformCourses = CourseManager::getCoursesFollowedByUser(
                $userId,
                COURSEMANAGER,
                null,
                null,
                null,
                null,
                $getCount
            );

            if ($getCount) {
                $courseCount = $platformCourses;
            } else {
                foreach ($platformCourses as $course) {
                    $courses[$course['code']] = $course['code'];
                }
            }

            $sessions = SessionManager::getSessionsFollowedByUser(
                $userId,
                COURSEMANAGER,
                null,
                null,
                false
            );
        }

        if ($getCount) {
            return [
                'drh' => $drhCount,
                'teachers' => $teachersCount,
                'student_count' => count($students),
                'student_list' => $students,
                'student_bosses' => $studentBossCount,
                'courses' => $courseCount,
                'session_count' => count($sessions),
                'session_list' => $sessions,
                'assigned_courses' => $assignedCourseCount,
            ];
        }

        return [
            'drh' => $humanResourcesList,
            'teachers' => $teachers,
            'student_list' => $students,
            'student_bosses' => $studentBosses,
            'courses' => $courses,
            'sessions' => $sessions,
            'assigned_courses' => $assignedCourses,
        ];
    }

    /**
     * The upper bound of an inclusive "until" date: the same date one day later (what DATE_ADD(until, INTERVAL 1 DAY)
     * gave), so that a record ending any time on the "until" day is still counted when it is compared with "<=".
     * A date without a time stays a date ("Y-m-d", compared as midnight); a date with a time keeps its time.
     *
     * @return string|null null when $until is not a date (the comparison then matches nothing, like with NULL in SQL)
     */
    public static function getInclusiveUntilBound(string $until): ?string
    {
        $until = trim($until);
        if (1 === preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $until, $m)) {
            if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }

            return (new DateTimeImmutable($until, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
        }
        if (1 === preg_match('/^(\d{4})-(\d{2})-(\d{2}) \d{2}:\d{2}:\d{2}$/D', $until, $m)) {
            if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }

            return (new DateTimeImmutable($until, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
        }

        // Any other notation that PHP understands (the database was lenient too).
        $timestamp = '' === $until ? false : strtotime($until.' UTC');

        return false === $timestamp ? null : gmdate('Y-m-d H:i:s', $timestamp + 86400);
    }

    /**
     * SQL condition that keeps the track_e_login rows of the current access URL, on a platform
     * with several URLs. Rows recorded before access_url_id existed are NULL and stay visible.
     *
     * @param string $alias alias of track_e_login in the query, empty when it has none
     */
    public static function getLoginAccessUrlCondition(string $alias = ''): string
    {
        $accessUrlUtil = Container::getAccessUrlUtil();
        if (!$accessUrlUtil->isMultiple()) {
            return '1 = 1';
        }

        $column = ('' === $alias ? '' : $alias.'.').'access_url_id';
        $urlId = (int) $accessUrlUtil->getCurrent()->getId();

        return "($column = $urlId OR $column IS NULL)";
    }

    /**
     * Calculates the time spent on the platform by a user.
     *
     * @param int|array $userId
     * @param string    $timeFilter       type of time filter: 'last_week' or 'custom'
     * @param string    $start_date       start date date('Y-m-d H:i:s')
     * @param string    $end_date         end date date('Y-m-d H:i:s')
     * @param bool      $returnAllRecords
     *
     * @return int|array
     */
    public static function get_time_spent_on_the_platform(
        $userId,
        $timeFilter = 'last_7_days',
        $start_date = null,
        $end_date = null,
        $returnAllRecords = false
    ) {
        $qb = self::loginTimeQueryBuilder();

        if (is_array($userId)) {
            $qb->andWhere('u.login_user_id IN (:userIds)')
                ->setParameter('userIds', array_map('intval', $userId), ArrayParameterType::INTEGER);
        } else {
            $qb->andWhere('u.login_user_id = :userId')
                ->setParameter('userId', (int) $userId);
        }

        if (empty($timeFilter)) {
            $timeFilter = 'last_week';
        }

        $today = new DateTime('now', new DateTimeZone('UTC'));

        switch ($timeFilter) {
            case 'last_7_days':
                $newDate = new DateTime('-7 day', new DateTimeZone('UTC'));
                $qb->andWhere('(u.login_date >= :timeStart AND u.logout_date <= :timeEnd)')
                    ->setParameter('timeStart', $newDate->format('Y-m-d H:i:s'))
                    ->setParameter('timeEnd', $today->format('Y-m-d H:i:s'));
                break;
            case 'last_30_days':
                $newDate = new DateTime('-30 days', new DateTimeZone('UTC'));
                $qb->andWhere('(u.login_date >= :timeStart AND u.logout_date <= :timeEnd)')
                    ->setParameter('timeStart', $newDate->format('Y-m-d H:i:s'))
                    ->setParameter('timeEnd', $today->format('Y-m-d H:i:s'));
                break;
            case 'wide':
                if (!empty($start_date) && !empty($end_date)) {
                    $qb->andWhere('(
                        (u.login_date >= :timeStart AND u.login_date <= :timeEnd) OR
                        (u.logout_date >= :timeStart AND u.logout_date <= :timeEnd) OR
                        (u.login_date <= :timeStart AND u.logout_date >= :timeEnd)
                    )')
                        ->setParameter('timeStart', (string) $start_date)
                        ->setParameter('timeEnd', (string) $end_date);
                }
                break;
            case 'custom':
                if (!empty($start_date) && !empty($end_date)) {
                    $qb->andWhere('(u.login_date >= :timeStart AND u.logout_date <= :timeEnd)')
                        ->setParameter('timeStart', (string) $start_date)
                        ->setParameter('timeEnd', (string) $end_date);
                }
                break;
        }

        if ($returnAllRecords) {
            $qb->select('u.login_date', 'u.logout_date', self::loginDurationSql().' AS diff')
                ->orderBy('u.login_date');

            // The difference of two dates is a bigint, which some drivers (SQL Server) hand over as a string.
            return array_map(
                static function (array $row): array {
                    $row['diff'] = null === $row['diff'] ? null : (int) $row['diff'];

                    return $row;
                },
                $qb->executeQuery()->fetchAllAssociative()
            );
        }

        $qb->select('SUM('.self::loginDurationSql().') AS diff');
        $diff = $qb->executeQuery()->fetchAssociative()['diff'];

        // SUM() is NULL when no row matches: no time spent, not "unknown" (-1).
        if (null === $diff) {
            return 0;
        }

        if ($diff >= 0) {
            return $diff;
        }

        return -1;
    }

    /**
     * @param string $startDate
     * @param string $endDate
     *
     * @return int
     */
    public static function getTotalTimeSpentOnThePlatform(
        $startDate = '',
        $endDate = ''
    ) {
        $qb = self::loginTimeQueryBuilder();
        if (!empty($startDate) && !empty($endDate)) {
            $qb->andWhere('(u.login_date >= :startDate AND u.logout_date <= :endDate)')
                ->setParameter('startDate', (string) $startDate)
                ->setParameter('endDate', (string) $endDate);
        }
        $qb->select('SUM('.self::loginDurationSql().') AS diff');
        $diff = $qb->executeQuery()->fetchAssociative()['diff'];

        // SUM() is NULL when no row matches: no time spent, not "unknown" (-1).
        if (null === $diff) {
            return 0;
        }

        if ($diff >= 0) {
            return $diff;
        }

        return -1;
    }

    /**
     * Checks if the "lp_minimum_time" feature is available for the course.
     *
     * @param int $sessionId
     * @param int $courseId
     *
     * @return bool
     */
    public static function minimumTimeAvailable($sessionId, $courseId)
    {
        if ('true' !== api_get_setting('lp.lp_minimum_time')) {
            return false;
        }

        if (!empty($sessionId)) {
            $extraFieldValue = new ExtraFieldValue('session');
            $value = $extraFieldValue->get_values_by_handler_and_field_variable($sessionId, 'new_tracking_system');

            if ($value && isset($value['value']) && 1 == $value['value']) {
                return true;
            }
        } else {
            if ($courseId) {
                $extraFieldValue = new ExtraFieldValue('course');
                $value = $extraFieldValue->get_values_by_handler_and_field_variable($courseId, 'new_tracking_system');
                if ($value && isset($value['value']) && 1 == $value['value']) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Calculates the time spent on the course.
     *
     * @param array|int $userId
     * @param int       $courseId
     * @param int       $sessionId
     *
     * @return int Time in seconds
     */
    public static function get_time_spent_on_the_course(
        $userId,
        $courseId,
        $sessionId = 0
    ) {
        $courseId = (int) $courseId;

        if (empty($courseId) || empty($userId)) {
            return 0;
        }

        if (self::minimumTimeAvailable($sessionId, $courseId)) {
            $courseTime = self::getCalculateTime($userId, $courseId, $sessionId);

            return isset($courseTime['total_time']) ? $courseTime['total_time'] : 0;
        }

        $sessionId = (int) $sessionId;
        $maxSeconds = SessionTimeLimit::secondsForMinutes((int) api_get_setting('tracking.max_time_spent_per_session_threshold'));
        $durationSql = SessionTimeLimit::sqlForSecondsWithDialect(
            ReportSqlDialect::fromConnection(Container::getEntityManager()->getConnection()),
            'login_course_date',
            'logout_course_date',
            $maxSeconds
        );
        $qb = self::dbalQueryBuilder()
            ->select('SUM('.$durationSql.') AS nb_seconds')
            ->from(Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS))
            ->where('logout_course_date > login_course_date')
            ->andWhere('c_id = :courseId')
            ->setParameter('courseId', $courseId);

        if (-1 != $sessionId) {
            $qb->andWhere('session_id = :sessionId')
                ->setParameter('sessionId', $sessionId);
        }

        if (is_array($userId)) {
            $qb->andWhere('user_id IN (:userIds)')
                ->setParameter('userIds', array_map('intval', $userId), ArrayParameterType::INTEGER);
        } else {
            $qb->andWhere('user_id = :userId')
                ->setParameter('userId', (int) $userId);
        }

        $row = $qb->executeQuery()->fetchAssociative();

        return (int) $row['nb_seconds'];
    }

    /**
     * Get first connection date for a student.
     *
     * @param int $student_id
     *
     * @return string|bool Date format long without day or false if there are no connections
     */
    public static function get_first_connection_date($student_id)
    {
        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LOGIN);
        $first_login_date = self::dbalQueryBuilder()
            ->select('login_date')
            ->from($table)
            ->where('login_user_id = :userId')
            ->andWhere(self::getLoginAccessUrlCondition())
            ->setParameter('userId', (int) $student_id)
            ->orderBy('login_date', 'ASC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if ($first_login_date) {
            return api_convert_and_format_date(
                $first_login_date,
                DATE_FORMAT_SHORT
            );
        }

        return false;
    }

    /**
     * Get las connection date for a student.
     *
     * @param int  $student_id
     * @param bool $warning_message  Show a warning message (optional)
     * @param bool $return_timestamp True for returning results in timestamp (optional)
     *
     * @return string|int|bool Date format long without day, false if there are no connections or
     *                         timestamp if parameter $return_timestamp is true
     */
    public static function get_last_connection_date(
        $student_id,
        $warning_message = false,
        $return_timestamp = false
    ) {
        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LOGIN);
        $last_login_date = self::dbalQueryBuilder()
            ->select('login_date')
            ->from($table)
            ->where('login_user_id = :userId')
            ->andWhere(self::getLoginAccessUrlCondition())
            ->setParameter('userId', (int) $student_id)
            ->orderBy('login_date', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if ($last_login_date) {
            $last_login_date = api_get_local_time($last_login_date);
            if ($return_timestamp) {
                return api_strtotime($last_login_date, 'UTC');
            } else {
                if (!$warning_message) {
                    return api_format_date($last_login_date, DATE_FORMAT_SHORT);
                } else {
                    $timestamp = api_strtotime($last_login_date, 'UTC');
                    $currentTimestamp = time();

                    //If the last connection is > than 7 days, the text is red
                    //345600 = 7 days in seconds
                    if ($currentTimestamp - $timestamp > 604800) {
                        return '<em style="color: #F00;">'.api_format_date($last_login_date, DATE_FORMAT_SHORT).'</em>';
                    } else {
                        return api_format_date($last_login_date, DATE_FORMAT_SHORT);
                    }
                }
            }
        }

        return false;
    }

    /**
     * Get first user's connection date on the course.
     *
     * @param int User id
     * @param int $courseId
     * @param int Session id (optional, default=0)
     * @param bool $convert_date
     *
     * @return string|bool Date with format long without day or false if there is no date
     */
    public static function get_first_connection_date_on_the_course(
        $student_id,
        $courseId,
        $sessionId = 0,
        $convert_date = true
    ) {
        $student_id = (int) $student_id;
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;

        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $first_login_date = self::dbalQueryBuilder()
            ->select('login_course_date')
            ->from($table)
            ->where('user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->setParameter('userId', $student_id)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->orderBy('login_course_date', 'ASC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if ($first_login_date) {
            if ($convert_date) {
                return api_convert_and_format_date(
                    $first_login_date,
                    DATE_FORMAT_SHORT
                );
            }

            return $first_login_date;
        }

        return false;
    }

    /**
     * Get last user's connection date on the course.
     *
     * @param     int         User id
     * @param array $courseInfo real_id and code are used
     * @param    int            Session id (optional, default=0)
     * @param bool $convert_date
     *
     * @return string|bool Date with format long without day or false if there is no date
     */
    public static function get_last_connection_date_on_the_course(
        $student_id,
        $courseInfo,
        $sessionId = 0,
        $convert_date = true
    ) {
        // protect data
        $student_id = (int) $student_id;
        $sessionId = (int) $sessionId;

        if (empty($courseInfo) || empty($student_id)) {
            return false;
        }

        $courseId = (int) $courseInfo['real_id'];

        if (empty($courseId)) {
            return false;
        }

        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);

        if (self::minimumTimeAvailable($sessionId, $courseId)) {
            // Show the last date on which the user acceed the session when it was active
            $last_access = null;
            $userInfo = api_get_user_info($student_id);
            if (STUDENT == $userInfo['status'] && !empty($sessionId)) {
                // fin de acceso a la sesión
                $sessionInfo = SessionManager::fetch($sessionId);
                $last_access = $sessionInfo['access_end_date'];
                if (empty($last_access)) {
                    $last_access = null;
                }
            }
            $qb = self::dbalQueryBuilder()
                ->select('logout_course_date')
                ->from($table)
                ->where('user_id = :userId')
                ->andWhere('c_id = :courseId')
                ->andWhere('session_id = :sessionId')
                ->setParameter('userId', $student_id)
                ->setParameter('courseId', $courseId)
                ->setParameter('sessionId', $sessionId)
                ->orderBy('logout_course_date', 'DESC')
                ->setMaxResults(1);
            if (null !== $last_access) {
                $qb->andWhere('logout_course_date < :lastAccess')
                    ->setParameter('lastAccess', $last_access);
            }

            $last_login_date = $qb->executeQuery()->fetchOne();
            if ($last_login_date) {
                if ($convert_date) {
                    return api_convert_and_format_date($last_login_date, DATE_FORMAT_SHORT);
                }

                return $last_login_date;
            }
        } else {
            $last_login_date = self::dbalQueryBuilder()
                ->select('logout_course_date')
                ->from($table)
                ->where('user_id = :userId')
                ->andWhere('c_id = :courseId')
                ->andWhere('session_id = :sessionId')
                ->setParameter('userId', $student_id)
                ->setParameter('courseId', $courseId)
                ->setParameter('sessionId', $sessionId)
                ->orderBy('logout_course_date', 'DESC')
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchOne();
            if ($last_login_date) {
                //see #5736
                $last_login_date_timestamp = api_strtotime($last_login_date);
                $now = time();
                //If the last connection is > than 7 days, the text is red
                //345600 = 7 days in seconds
                if ($now - $last_login_date_timestamp > 604800) {
                    if ($convert_date) {
                        $last_login_date = api_convert_and_format_date($last_login_date, DATE_FORMAT_SHORT);
                        $icon = null;
                        if (api_is_allowed_to_edit()) {
                            $courseEntity = api_get_course_entity((int) $courseInfo['real_id']);
                            $courseResourceNodeId = (int) ($courseEntity?->getResourceNode()?->getId() ?? 0);
                            if ($courseResourceNodeId > 0) {
                                $url = api_get_path(WEB_PATH).'resources/announcement/'.$courseResourceNodeId.'/add?'.http_build_query([
                                    'cid' => (int) $courseInfo['real_id'],
                                    'sid' => (int) $sessionId,
                                    'remind_inactive' => (int) $student_id,
                                ]);
                            } else {
                                $url = api_get_path(WEB_CODE_PATH).
                                    'announcements/announcements.php?action=add&remind_inactive='.$student_id.'&cid='.$courseInfo['real_id'];
                            }
                            $icon = '<a href="'.$url.'" title="'.get_lang('Remind inactive user').'">
                              '.Display::getMdiIcon(
                                    StateIcon::WARNING,
                                    'ch-tool-icon',
                                    null,
                                    ICON_SIZE_SMALL
                                ).'
                             </a>';
                        }

                        return $icon.Display::label($last_login_date, 'warning');
                    }

                    return $last_login_date;
                } else {
                    if ($convert_date) {
                        return api_convert_and_format_date($last_login_date, DATE_FORMAT_SHORT);
                    }

                    return $last_login_date;
                }
            }
        }

        return false;
    }

    public static function getLastConnectionInAnyCourse($studentId)
    {
        $studentId = (int) $studentId;

        if (empty($studentId)) {
            return false;
        }

        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $row = self::dbalQueryBuilder()
            ->select('logout_course_date')
            ->from($table)
            ->where('user_id = :userId')
            ->setParameter('userId', $studentId)
            ->orderBy('logout_course_date', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        if (false !== $row) {
            return $row['logout_course_date'];
        }

        return false;
    }

    /**
     * Get last course access by course/session.
     *
     * @return string|false Last logout date, or false if there is no connection
     */
    public static function getLastConnectionDateByCourse($courseId, $sessionId = 0)
    {
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);

        $row = self::dbalQueryBuilder()
            ->select('logout_course_date')
            ->from($table)
            ->where('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->orderBy('logout_course_date', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();
        if (false !== $row) {
            return $row['logout_course_date'];
        }

        return false;
    }

    /**
     * Get count of the connections to the course during a specified period.
     *
     * @param int $courseId
     * @param   int     Session id (optional)
     * @param   int     Datetime from which to collect data (defaults to 0)
     * @param   int     Datetime to which to collect data (defaults to now)
     *
     * @return int count connections
     */
    public static function get_course_connections_count(
        $courseId,
        $sessionId = 0,
        $start = 0,
        $stop = null
    ) {
        if ($start < 0) {
            $start = 0;
        }
        if (!isset($stop) || $stop < 0) {
            $stop = api_get_utc_datetime();
        }

        // Given we're storing in cache, round the start and end times
        // to the lower minute
        $roundedStart = substr($start, 0, -2).'00';
        $roundedStop = substr($stop, 0, -2).'00';
        $courseId = (int) $courseId;
        $sessionId = (int) $sessionId;
        $count = 0;
        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $countConnections = static fn () => self::dbalQueryBuilder()
            ->select('COUNT(*) AS count_connections')
            ->from($table)
            ->where('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->andWhere('login_course_date > :roundedStart')
            ->andWhere('login_course_date < :roundedStop')
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('roundedStart', $roundedStart)
            ->setParameter('roundedStop', $roundedStop)
            ->executeQuery()
            ->fetchOne();

        //This query can be very slow (several seconds on an indexed table
        // with 14M rows). As such, we'll try to use APCu if it is
        // available to store the resulting value for a few seconds
        $cacheAvailable = api_get_configuration_value('apc');
        if (true === $cacheAvailable) {
            $apc = apcu_cache_info(true);
            $apc_end = $apc['start_time'] + $apc['ttl'];
            $apc_var = api_get_configuration_value('apc_prefix').'course_access_'.$courseId.'_'.$sessionId.'_'.strtotime($roundedStart).'_'.strtotime($roundedStop);
            if (apcu_exists($apc_var) && (time() < $apc_end) &&
                apcu_fetch($apc_var) > 0
            ) {
                $count = apcu_fetch($apc_var);
            } else {
                $count = $countConnections();
                apcu_clear_cache();
                apcu_store($apc_var, $count, 60);
            }
        } else {
            $count = $countConnections();
        }

        return $count;
    }

    /**
     * Get count courses per student.
     *
     * @param int  $user_id          Student id
     * @param bool $include_sessions Include sessions (optional)
     *
     * @return int count courses
     */
    public static function count_course_per_student($user_id, $include_sessions = true)
    {
        $user_id = (int) $user_id;
        $tbl_course_rel_user = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $tbl_session_course_rel_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);

        $nb_courses = (int) self::dbalQueryBuilder()
            ->select('COUNT(DISTINCT c_id)')
            ->from($tbl_course_rel_user)
            ->where('user_id = :userId')
            ->andWhere('relation_type <> :rrhh')
            ->setParameter('userId', $user_id)
            ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
            ->executeQuery()
            ->fetchOne();

        if ($include_sessions) {
            $nb_courses += (int) self::dbalQueryBuilder()
                ->select('COUNT(DISTINCT c_id)')
                ->from($tbl_session_course_rel_user)
                ->where('user_id = :userId')
                ->setParameter('userId', $user_id)
                ->executeQuery()
                ->fetchOne();
        }

        return $nb_courses;
    }

    /**
     * Gets the score average from all tests in a course by student.
     *
     * @param $student_id
     * @param $course_code
     * @param int  $exercise_id
     * @param null $sessionId
     * @param int  $active_filter 2 for consider all tests
     *                            1 for active <> -1
     *                            0 for active <> 0
     * @param int  $into_lp       1 for all exercises
     *                            0 for without LP
     * @param mixed id
     * @param string code
     * @param int id (optional), filtered by exercise
     * @param int id (optional), if param $sessionId is null
     *                                               it'll return results including sessions, 0 = session is not
     *                                               filtered
     *
     * @return string value (number %) Which represents a round integer about the score average
     */
    public static function get_avg_student_exercise_score(
        $student_id,
        $course_code,
        $exercise_id = 0,
        $sessionId = null,
        $active_filter = 1,
        $into_lp = 0
    ) {
        $course_code = Database::escape_string($course_code);
        $course_info = api_get_course_info($course_code);
        if (!empty($course_info)) {
            // table definition
            $tbl_course_quiz = Database::get_course_table(TABLE_QUIZ_TEST);
            $tbl_stats_exercise = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);

            // Compose a filter based on optional exercise given
            $condition_quiz = '';
            if (!empty($exercise_id)) {
                $exercise_id = (int) $exercise_id;
                $condition_quiz = " AND iid = $exercise_id ";
            }

            // Compose a filter based on optional session id given
            $session = null;
            if ($sessionId !== null) {
                $session = api_get_session_entity($sessionId);
            }

            $condition_active = '';
            if (1 == $active_filter) {
                $condition_active = 'AND active <> -1';
            } elseif (0 == $active_filter) {
                $condition_active = 'AND active <> 0';
            }

            $quizRepo = Container::getQuizRepository();
            $course = api_get_course_entity($course_info['real_id']);
            $qb = $quizRepo->getResourcesByCourse($course, $session, null, null, false);
            $qb
                ->select('count(resource)')
                ->setMaxResults(1);
            $count_quiz = $qb->getQuery()->getSingleScalarResult();

            if (!empty($count_quiz) && !empty($student_id)) {
                if (is_array($student_id)) {
                    $student_id = array_map('intval', $student_id);
                } else {
                    $student_id = (int) $student_id;
                }

                if (empty($exercise_id)) {
                    // c_quiz has neither c_id nor active any more: the quizzes of the course come from resource_link.
                    $qbIds = $quizRepo->getResourcesByCourse($course, $session, null, null, false);
                    $qbIds->select('resource.iid');
                    $exercise_list = array_unique(array_map('intval', array_column($qbIds->getQuery()->getScalarResult(), 'iid')));
                    $exercise_id = null;
                    if (!empty($exercise_list)) {
                        $exercise_id = $exercise_list;
                    }
                }

                $qbScore = self::dbalQueryBuilder()
                    ->select('SUM(score/max_score*100) AS avg_score', 'COUNT(*) AS num_attempts')
                    ->from($tbl_stats_exercise)
                    // No quiz at all used to be IN ('') which matches the exercise id 0.
                    ->where('exe_exo_id IN (:exerciseIds)')
                    ->setParameter(
                        'exerciseIds',
                        null === $exercise_id ? [0] : array_map('intval', (array) $exercise_id),
                        ArrayParameterType::INTEGER
                    )
                    ->andWhere("status IN ('', 'completed')")
                    ->andWhere('c_id = :courseId')
                    ->setParameter('courseId', (int) $course_info['real_id']);
                if (is_array($student_id)) {
                    $qbScore->andWhere('exe_user_id IN (:studentIds)')
                        ->setParameter('studentIds', $student_id, ArrayParameterType::INTEGER);
                } else {
                    $qbScore->andWhere('exe_user_id = :studentId')
                        ->setParameter('studentId', $student_id);
                }
                if (null !== $sessionId) {
                    self::andSessionCondition($qbScore, (int) $sessionId);
                }
                if (0 == $into_lp) {
                    $qbScore->andWhere('orig_lp_id = 0')->andWhere('orig_lp_item_id = 0');
                } else {
                    $qbScore->addSelect('MIN(orig_lp_id) AS lp_id');
                }

                $row = $qbScore->executeQuery()->fetchAssociative();
                $quiz_avg_score = null;

                if (!empty($row['avg_score'])) {
                    $quiz_avg_score = round($row['avg_score'], 2);
                }

                if (!empty($row['num_attempts'])) {
                    $quiz_avg_score = round($quiz_avg_score / $row['num_attempts'], 2);
                }
                if (is_array($student_id)) {
                    $quiz_avg_score = round($quiz_avg_score / count($student_id), 2);
                }
                if (0 == $into_lp) {
                    return $quiz_avg_score;
                } else {
                    if (!empty($row['lp_id'])) {
                        $tbl_lp = Database::get_course_table(TABLE_LP_MAIN);
                        $lp_name = self::dbalQueryBuilder()
                            ->select('title')
                            ->from($tbl_lp)
                            ->where('iid = :lpId')
                            ->setParameter('lpId', (int) $row['lp_id'])
                            ->executeQuery()
                            ->fetchOne();
                        if (false === $lp_name) {
                            $lp_name = null;
                        }

                        return [$quiz_avg_score, $lp_name];
                    }

                    return [$quiz_avg_score, null];
                }
            }
        }

        return null;
    }

    /**
     * Get count student's exercise COMPLETED attempts.
     *
     * @param int $student_id
     * @param int $courseId
     * @param int $exercise_id
     * @param int $lp_id
     * @param int $lp_item_id
     * @param int $sessionId
     * @param int $find_all_lp 0 = just LP specified
     *                         1 = LP specified or whitout LP,
     *                         2 = all rows
     *
     * @internal param \Student $int id
     * @internal param \Course $string code
     * @internal param \Exercise $int id
     * @internal param \Learning $int path id (optional),
     * for showing attempts inside a learning path $lp_id and $lp_item_id params are required
     * @internal param \Learning $int path item id (optional),
     * for showing attempts inside a learning path $lp_id and $lp_item_id params are required
     *
     * @return int count of attempts
     */
    public static function count_student_exercise_attempts(
        $student_id,
        $courseId,
        $exercise_id,
        $lp_id = 0,
        $lp_item_id = 0,
        $sessionId = 0,
        $find_all_lp = 0
    ) {
        $courseId = intval($courseId);
        $student_id = intval($student_id);
        $exercise_id = intval($exercise_id);
        $sessionId = intval($sessionId);

        $lp_id = intval($lp_id);
        $lp_item_id = intval($lp_item_id);
        $tbl_stats_exercises = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        $qb = self::dbalQueryBuilder()
            ->select('COUNT(exe_id) AS essais')
            ->from($tbl_stats_exercises)
            ->where('c_id = :courseId')
            ->andWhere('exe_exo_id = :exerciseId')
            ->andWhere("status IN ('', 'completed')")
            ->andWhere('exe_user_id = :studentId')
            ->setParameter('courseId', $courseId)
            ->setParameter('exerciseId', $exercise_id)
            ->setParameter('studentId', $student_id);
        self::andSessionCondition($qb, $sessionId);

        if (1 == $find_all_lp) {
            $qb->andWhere('(orig_lp_id = :lpId OR orig_lp_id = 0)')
                ->andWhere('(orig_lp_item_id = :lpItemId OR orig_lp_item_id = 0)')
                ->setParameter('lpId', $lp_id)
                ->setParameter('lpItemId', $lp_item_id);
        } elseif (0 == $find_all_lp) {
            $qb->andWhere('orig_lp_id = :lpId')
                ->andWhere('orig_lp_item_id = :lpItemId')
                ->setParameter('lpId', $lp_id)
                ->setParameter('lpItemId', $lp_item_id);
        }

        $count_attempts = $qb->executeQuery()->fetchOne();

        return $count_attempts;
    }

    /**
     * Get count student's exercise progress.
     *
     * @param CQuiz[] $exerciseList
     * @param int     $user_id
     * @param int     $courseId
     * @param int     $sessionId
     *
     * @return string
     */
    public static function get_exercise_student_progress(
        $exerciseList,
        $user_id,
        $courseId,
        $sessionId
    ) {
        $courseId = (int) $courseId;
        $user_id = (int) $user_id;
        $sessionId = (int) $sessionId;

        if (empty($exerciseList)) {
            return '0%';
        }
        $tbl_stats_exercises = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        $exerciseIdList = [];
        foreach ($exerciseList as $exercise) {
            $exerciseIdList[] = (int) $exercise->getIid();
        }
        $qb = self::dbalQueryBuilder()
            ->select('COUNT(DISTINCT exe_exo_id)')
            ->from($tbl_stats_exercises)
            ->where('c_id = :courseId')
            ->andWhere('exe_user_id = :userId')
            ->andWhere("status IN ('', 'completed')")
            ->andWhere('exe_exo_id IN (:exerciseIds)')
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $user_id)
            ->setParameter('exerciseIds', $exerciseIdList, ArrayParameterType::INTEGER);
        self::andSessionCondition($qb, $sessionId);

        $count = (int) $qb->executeQuery()->fetchOne();
        $count = (0 != $count) ? 100 * round($count / count($exerciseList), 2).'%' : '0%';

        return $count;
    }

    /**
     * @param CQuiz $exercise_list
     * @param int   $user_id
     * @param int   $courseId
     * @param int   $sessionId
     *
     * @return string
     */
    public static function get_exercise_student_average_best_attempt(
        $exercise_list,
        $user_id,
        $courseId,
        $sessionId
    ) {
        $result = 0;
        if (!empty($exercise_list) && (is_array($exercise_list) || $exercise_list instanceof \Countable)) {
            foreach ($exercise_list as $exercise_data) {
                $exercise_id = $exercise_data->getIid();
                $best_attempt = Event::get_best_attempt_exercise_results_per_user(
                    $user_id,
                    $exercise_id,
                    $courseId,
                    $sessionId,
                    false
                );

                if (!empty($best_attempt) && !empty($best_attempt['max_score'])) {
                    $result += $best_attempt['score'] / $best_attempt['max_score'];
                }
            }

            if (count($exercise_list) > 0) {
                $result = $result / count($exercise_list);
                $result = round($result, 2) * 100;
            }
        }

        return $result.'%';
    }

    /**
     * Returns the average student progress in the learning paths of the given
     * course, it will take into account the progress that were not started.
     *
     * @param int|array     $studentId
     * @param Course        $course          The course object
     * @param array         $lpIdList        Limit average to listed lp ids
     * @param SessionEntity $session         Session id (optional),
     *                                       if parameter $sessionId is null(default) it'll return results including
     *                                       sessions, 0 = session is not filtered
     * @param bool          $returnArray     Will return an array of the type:
     *                                       [sum_of_progresses, number] if it is set to true
     * @param bool          $onlySeriousGame Optional. Limit average to lp on seriousgame mode
     *
     * @return float Average progress of the user in this course from 0 to 100
     */
    public static function get_avg_student_progress(
        $studentId,
        Course $course = null,
        $lpIdList = [],
        SessionEntity $session = null,
        $returnArray = false,
        $onlySeriousGame = false
    ) {
        // If there is at least one learning path and one student.
        if (empty($studentId)) {
            return false;
        }
        if (empty($course)) {
            return false;
        }

        $repo = Container::getLpRepository();
        $qb = $repo->findAllByCourse($course, $session);
        $lps = $qb->getQuery()->getResult();
        $filteredLP = [];

        $sessionId = null !== $session ? $session->getId() : 0;

        /** @var CLp $lp */
        foreach ($lps as $lp) {
            $filteredLP[] = $lp->getIid();
        }

        if (empty($filteredLP)) {
            return false;
        }

        $lpViewTable = Database::get_course_table(TABLE_LP_VIEW);

        $qbProgress = self::dbalQueryBuilder()
            ->select('lp_id', 'user_id', 'view_count', 'progress')
            ->from($lpViewTable, 'lp_view')
            ->where('lp_view.lp_id IN (:lpIds)')
            ->setParameter('lpIds', array_map('intval', $filteredLP), ArrayParameterType::INTEGER);

        if (is_array($studentId)) {
            $studentId = array_map('intval', $studentId);
            $qbProgress->andWhere('lp_view.user_id IN (:studentIds)')
                ->setParameter('studentIds', $studentId, ArrayParameterType::INTEGER);
        } else {
            $studentId = (int) $studentId;
            $qbProgress->andWhere('lp_view.user_id = :studentId')
                ->setParameter('studentId', $studentId);

            if (empty($lpIdList)) {
                $includeNotSubscribed =
                    'true' === api_get_setting('lp.student_follow_page_include_not_subscribed_lp_students');

                if ($includeNotSubscribed) {
                    foreach ($filteredLP as $lpId) {
                        $lpIdList[] = $lpId;
                    }
                } else {
                    $lpList = new LearnpathList(
                        $studentId,
                        ['real_id' => $course->getId()],
                        $sessionId,
                        null,
                        false,
                        null,
                        true
                    );

                    $lpList = $lpList->get_flat_list();

                    if (!empty($lpList)) {
                        /** @var $lp */
                        foreach ($lpList as $lpId => $lp) {
                            $lpIdList[] = $lp['lp_old_id'];
                        }
                    }
                }
            }
        }

        self::andSessionCondition($qbProgress, (int) $sessionId);
        $qbProgress->orderBy('view_count', 'DESC')->addOrderBy('iid', 'ASC');

        // Latest view of each (learning path, student): the first row of the ordered list.
        $progress = [];
        $seen = [];
        foreach ($qbProgress->executeQuery()->fetchAllAssociative() as $row) {
            $key = $row['lp_id'].'_'.$row['user_id'];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $progress[$row['lp_id']][] = $row['progress'];
            }
        }

        // Fill with lp ids. With several students the progresses of all of them are summed (the caller divides
        // by the number of students), the divisor stays the number of learning paths.
        $newProgress = [];
        if (!empty($lpIdList)) {
            foreach ($lpIdList as $lpId) {
                if (isset($progress[$lpId])) {
                    foreach ($progress[$lpId] as $lpProgress) {
                        $newProgress[] = $lpProgress;
                    }
                }
            }
            $total = count($lpIdList);
        } else {
            foreach ($progress as $lpProgressList) {
                foreach ($lpProgressList as $lpProgress) {
                    $newProgress[] = $lpProgress;
                }
            }
            $total = count($progress);
        }

        $average = 0;
        $sum = 0;
        if (!empty($newProgress)) {
            $sum = array_sum($newProgress);
            $average = $sum / $total;
        }

        if ($returnArray) {
            return [
                $sum,
                $total,
            ];
        }

        return round($average, 1);
    }

    /**
     * This function gets:
     * 1. The score average from all SCORM Test items in all LP in a course-> All the answers / All the max scores.
     * 2. The score average from all Tests (quiz) in all LP in a course-> All the answers / All the max scores.
     * 3. And finally it will return the average between 1. and 2.
     *
     * @param mixed         $student_id                      Array of user ids or an user id
     * @param array         $lp_ids                          List of LP ids
     * @param SessionEntity $session
     *                                                       if param $sessionId is null(default) it'll return results
     *                                                       including sessions, 0 = session is not filtered
     * @param bool          $return_array                    Returns an array of the
     *                                                       type [sum_score, num_score] if set to true
     * @param bool          $get_only_latest_attempt_results get only the latest attempts or ALL attempts
     * @param bool          $getOnlyBestAttempt
     *
     * @return string value (number %) Which represents a round integer explain in got in 3
     *
     * @todo improve performance, when loading 1500 users with 20 lps the script dies
     * This function does not take the results of a Test out of a LP
     */
    public static function get_avg_student_score(
        $student_id,
        Course $course,
        $lp_ids = [],
        SessionEntity $session = null,
        $return_array = false,
        $get_only_latest_attempt_results = false,
        $getOnlyBestAttempt = false
    ) {
        if (empty($student_id)) {
            return null;
        }

        $debug = false;
        $tbl_stats_exercices = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        $tbl_stats_attempts = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ATTEMPT);

        // Get course tables names
        $tbl_quiz_questions = Database::get_course_table(TABLE_QUIZ_QUESTION);
        $lp_table = Database::get_course_table(TABLE_LP_MAIN);
        $lp_item_table = Database::get_course_table(TABLE_LP_ITEM);
        $lp_view_table = Database::get_course_table(TABLE_LP_VIEW);
        $lp_item_view_table = Database::get_course_table(TABLE_LP_ITEM_VIEW);
        $courseId = $course->getId();

        // Compose a filter based on optional learning paths list given
        $condition_lp = '';
        if (count($lp_ids) > 0) {
            $condition_lp = true;
        }

        // Compose a filter based on optional session id
        $sessionId = null;
        if (null !== $session) {
            $sessionId = $session->getId();
        }

        $lp_list = $use_max_score = [];
        if (empty($condition_lp)) {
            $repo = Container::getLpRepository();
            $qb = $repo->findAllByCourse($course, $session);
            $lps = $qb->getQuery()->getResult();
            /** @var CLp $lp */
            foreach ($lps as $lp) {
                $lpId = $lp->getIid();
                $lp_list[] = $lpId;
                $use_max_score[$lpId] = $lp->getUseMaxScore();
            }
        } else {
            $qbLp = self::dbalQueryBuilder()
                ->select('DISTINCT(iid) AS iid', 'use_max_score')
                ->from($lp_table)
                ->where('iid IN (:lpIds)')
                ->setParameter('lpIds', array_map('intval', $lp_ids), ArrayParameterType::INTEGER);
            foreach ($qbLp->executeQuery()->fetchAllAssociative() as $row_lp) {
                $lp_list[] = $row_lp['iid'];
                $use_max_score[$row_lp['iid']] = $row_lp['use_max_score'];
            }
        }

        if (empty($lp_list)) {
            return null;
        }

        // prepare filter on users
        // Getting latest LP result for a student
        //@todo problem when a  course have more than 1500 users
        $qbLastView = self::dbalQueryBuilder()
            ->select('view_count AS vc', 'iid', 'progress', 'lp_id', 'user_id')
            ->from($lp_view_table)
            ->where('lp_id IN (:lpList)')
            ->setParameter('lpList', array_map('intval', $lp_list), ArrayParameterType::INTEGER);
        if (is_array($student_id)) {
            $student_id = array_map('intval', $student_id);
            $qbLastView->andWhere('user_id IN (:studentIds)')
                ->setParameter('studentIds', $student_id, ArrayParameterType::INTEGER);
        } else {
            $qbLastView->andWhere('user_id = :studentId')
                ->setParameter('studentId', (int) $student_id);
        }
        self::andSessionCondition($qbLastView, (int) $sessionId);
        // The latest view of each (learning path, user): the row with the highest view_count. It is reduced here
        // rather than with MAX() + GROUP BY, which selects iid and progress that are not in the GROUP BY (PostgreSQL refuses it).
        $latestViews = [];
        foreach ($qbLastView->orderBy('iid', 'ASC')->executeQuery()->fetchAllAssociative() as $viewRow) {
            $viewKey = $viewRow['lp_id'].'-'.$viewRow['user_id'];
            if (!isset($latestViews[$viewKey]) || (int) $viewRow['vc'] > (int) $latestViews[$viewKey]['vc']) {
                $latestViews[$viewKey] = $viewRow;
            }
        }
        $rowsLastLpView = array_values($latestViews);
        $global_result = 0;
        if (count($rowsLastLpView) > 0) {
            // Cycle through each line of the results (grouped by lp_id, user_id)
            foreach ($rowsLastLpView as $row_lp_view) {
                $count_items = 0;
                $lpPartialTotal = 0;
                $list = [];
                $lp_view_id = $row_lp_view['iid'];
                $lp_id = $row_lp_view['lp_id'];
                $user_id = $row_lp_view['user_id'];

                if ($debug) {
                    echo '<h2>LP id '.$lp_id.'</h2>';
                    echo "get_only_latest_attempt_results: $get_only_latest_attempt_results <br />";
                    echo "getOnlyBestAttempt: $getOnlyBestAttempt <br />";
                }

                // One attempt per item: the latest one when asked for, otherwise the BEST one (highest
                // score/max_score ratio, ties go to the latest). Attempts are never averaged.
                $getOnlyBestAttempt = !$get_only_latest_attempt_results;

                // Getting lp_items done by the user
                $rowsLpItem = self::dbalQueryBuilder()
                    ->select('DISTINCT lp_item_id')
                    ->from($lp_item_view_table)
                    ->where('lp_view_id = :lpViewId')
                    ->setParameter('lpViewId', (int) $lp_view_id)
                    ->orderBy('lp_item_id')
                    ->executeQuery()
                    ->fetchAllAssociative();

                foreach ($rowsLpItem as $row_lp_item) {
                    $my_lp_item_id = (int) $row_lp_item['lp_item_id'];

                    // All the attempts of the item, the most recent first
                    $rowsAttempt = self::dbalQueryBuilder()
                        ->select(
                            'lp_iv.iid AS lp_item_view_id',
                            'lp_iv.score AS score',
                            'lp_i.max_score',
                            'lp_iv.max_score AS max_score_item_view',
                            'lp_i.path',
                            'lp_i.item_type',
                            'lp_i.iid'
                        )
                        ->from($lp_item_view_table, 'lp_iv')
                        ->innerJoin('lp_iv', $lp_item_table, 'lp_i', 'lp_i.iid = lp_iv.lp_item_id')
                        ->where('lp_item_id = :lpItemId')
                        ->andWhere('lp_view_id = :lpViewId')
                        ->andWhere("(lp_i.item_type = 'sco' OR lp_i.item_type = :quizType)")
                        ->setParameter('lpItemId', $my_lp_item_id)
                        ->setParameter('lpViewId', (int) $lp_view_id)
                        ->setParameter('quizType', TOOL_QUIZ)
                        ->orderBy('lp_iv.view_count', 'DESC')
                        ->addOrderBy('lp_iv.iid', 'DESC')
                        ->executeQuery()
                        ->fetchAllAssociative();
                    $bestRow = null;
                    $bestRatio = null;
                    foreach ($rowsAttempt as $row_attempt) {
                        if (!$getOnlyBestAttempt) {
                            $bestRow = $row_attempt;
                            break;
                        }
                        $attemptMax = (float) $row_attempt['max_score'];
                        if ($attemptMax <= 0) {
                            $attemptMax = !empty($use_max_score[$lp_id]) && 'sco' === $row_attempt['item_type']
                                ? 100.0
                                : (float) $row_attempt['max_score_item_view'];
                        }
                        $ratio = $attemptMax > 0 ? (float) $row_attempt['score'] / $attemptMax : 0.0;
                        // Strictly greater: on a tie the first row, i.e. the latest attempt, is kept.
                        if (null === $bestRatio || $ratio > $bestRatio) {
                            $bestRatio = $ratio;
                            $bestRow = $row_attempt;
                        }
                    }
                    if (null !== $bestRow) {
                        $list[] = $bestRow;
                    }
                }

                // Go through each scorable element of this view
                $score_of_scorm_calculate = 0;
                foreach ($list as $row_max_score) {
                    // Came from the original lp_item
                    $max_score = $row_max_score['max_score'];
                    // Came from the lp_item_view
                    $max_score_item_view = $row_max_score['max_score_item_view'];
                    $score = $row_max_score['score'];
                    if ($debug) {
                        echo '<h3>Item Type: '.$row_max_score['item_type'].'</h3>';
                    }

                    if ('sco' === $row_max_score['item_type']) {
                        /* Check if it is sco (easier to get max_score)
                           when there's no max score, we assume 100 as the max score,
                           as the SCORM 1.2 says that the value should always be between 0 and 100.
                        */
                        if (0 == $max_score || is_null($max_score) || '' == $max_score) {
                            // Chamilo style
                            if ($use_max_score[$lp_id]) {
                                $max_score = 100;
                            } else {
                                // Overwrites max score = 100 to use the one that came in the lp_item_view see BT#1613
                                $max_score = $max_score_item_view;
                            }
                        }
                        // Avoid division by zero errors
                        if (!empty($max_score)) {
                            $lpPartialTotal += $score / $max_score;
                        }
                        if ($debug) {
                            var_dump("lpPartialTotal: $lpPartialTotal");
                            var_dump("score: $score");
                            var_dump("max_score: $max_score");
                        }
                    } else {
                        // Case of a TOOL_QUIZ element
                        $item_id = $row_max_score['iid'];
                        $item_path = $row_max_score['path'];
                        $lp_item_view_id = (int) $row_max_score['lp_item_view_id'];

                        // Get last attempt to this exercise through
                        // the current lp for the current user
                        $qbLastAttempt = self::dbalQueryBuilder()
                            ->select('exe_id', 'score')
                            ->from($tbl_stats_exercices)
                            ->where('exe_exo_id = :exerciseId')
                            ->andWhere('exe_user_id = :userId')
                            ->andWhere('orig_lp_item_id = :itemId')
                            ->andWhere('c_id = :courseId')
                            ->andWhere("status IN ('', 'completed')")
                            ->setParameter('exerciseId', (string) $item_path)
                            ->setParameter('userId', (int) $user_id)
                            ->setParameter('itemId', (int) $item_id)
                            ->setParameter('courseId', (int) $courseId)
                            ->orderBy('exe_date', 'DESC');
                        if (empty($lp_item_view_id)) {
                            $qbLastAttempt->andWhere('(orig_lp_item_view_id = 0 OR orig_lp_item_view_id IS NULL)');
                        } else {
                            $qbLastAttempt->andWhere('orig_lp_item_view_id = :lpItemViewId')
                                ->setParameter('lpItemViewId', $lp_item_view_id);
                        }
                        self::andSessionCondition($qbLastAttempt, (int) $sessionId);
                        if ($getOnlyBestAttempt) {
                            // The best attempt is chosen below, by ratio: the latest ones come first for the ties.
                            $qbLastAttempt->addOrderBy('exe_id', 'DESC');
                        } else {
                            $qbLastAttempt->setMaxResults(1);
                        }

                        $rowsLastAttempt = $qbLastAttempt->executeQuery()->fetchAllAssociative();
                        $num = count($rowsLastAttempt);
                        if ($num > 0) {
                            // Within an attempt, the sum of the max_scores of all questions that it was made of
                            // (this has to be dynamic because of random questions selection)
                            $attemptMaxScore = static function ($exeId) use ($tbl_stats_attempts, $tbl_quiz_questions) {
                                // The derived table is the DISTINCT (question, marks, ponderation) of the attempt.
                                $inner = self::dbalQueryBuilder()
                                    ->select('DISTINCT question_id', 'marks', 'ponderation')
                                    ->from($tbl_stats_attempts, 'at')
                                    ->innerJoin('at', $tbl_quiz_questions, 'q', 'q.iid = at.question_id')
                                    ->where('exe_id = :exeId')
                                    ->getSQL();
                                $row = self::dbalQueryBuilder()
                                    ->select('SUM(t.ponderation) AS maxscore')
                                    ->from('('.$inner.')', 't')
                                    ->setParameter('exeId', (string) $exeId)
                                    ->executeQuery()
                                    ->fetchAssociative();

                                return $row['maxscore'] ?? null;
                            };

                            $attemptResult = null;
                            $bestAttemptRatio = null;
                            foreach ($rowsLastAttempt as $candidate) {
                                if (!$getOnlyBestAttempt) {
                                    $attemptResult = $candidate;
                                    break;
                                }
                                $candidateMax = $attemptMaxScore($candidate['exe_id']);
                                if (empty($candidateMax)) {
                                    $candidateMax = $max_score;
                                }
                                $candidateRatio = !empty($candidateMax) && (float) $candidateMax > 0
                                    ? (float) $candidate['score'] / (float) $candidateMax
                                    : 0.0;
                                // Strictly greater: the candidates come latest first, so a tie keeps the latest.
                                if (null === $bestAttemptRatio || $candidateRatio > $bestAttemptRatio) {
                                    $bestAttemptRatio = $candidateRatio;
                                    $attemptResult = $candidate;
                                }
                            }
                            $id_last_attempt = $attemptResult['exe_id'];
                            // We overwrite the score with the one of the chosen attempt, not the one saved in the LP
                            if ($getOnlyBestAttempt) {
                                if ($debug) {
                                    echo "Following score comes from the track_exercise table not in the LP because the score is the best<br />";
                                }
                                $score = $attemptResult['score'];
                            }

                            if ($debug) {
                                echo "Attempt id: $id_last_attempt with score $score<br />";
                            }

                            $attemptMax = $attemptMaxScore($id_last_attempt);
                            if (!empty($attemptMax)) {
                                $max_score = $attemptMax;
                            }
                            if (!empty($max_score) && floatval($max_score) > 0) {
                                $lpPartialTotal += $score / $max_score;
                            }
                            if ($debug) {
                                var_dump("score: $score");
                                var_dump("max_score: $max_score");
                                var_dump("lpPartialTotal: $lpPartialTotal");
                            }
                        }
                    }

                    if (in_array($row_max_score['item_type'], ['quiz', 'sco'])) {
                        // Normal way
                        if ($use_max_score[$lp_id]) {
                            $count_items++;
                        } else {
                            if ('' != $max_score) {
                                $count_items++;
                            }
                        }
                        if ($debug) {
                            echo '$count_items: '.$count_items;
                        }
                    }
                }

                $score_of_scorm_calculate += $count_items ? (($lpPartialTotal / $count_items) * 100) : 0;
                $global_result += $score_of_scorm_calculate;

                if ($debug) {
                    var_dump("count_items: $count_items");
                    var_dump("score_of_scorm_calculate: $score_of_scorm_calculate");
                    var_dump("global_result: $global_result");
                }
            }
        }

        $lp_with_quiz = 0;
        foreach ($lp_list as $lp_id) {
            // Check if LP have a score we assume that all SCO have an score
            $row = self::dbalQueryBuilder()
                ->select('COUNT(iid) AS count')
                ->from($lp_item_table)
                ->where("(item_type = 'quiz' OR item_type = 'sco')")
                ->andWhere('lp_id = :lpId')
                ->setParameter('lpId', (int) $lp_id)
                ->executeQuery()
                ->fetchAssociative();
            if (is_numeric($row['count']) && 0 != $row['count']) {
                $lp_with_quiz++;
            }
        }

        if ($debug) {
            echo '<h3>$lp_with_quiz '.$lp_with_quiz.' </h3>';
            echo '<h3>Final return</h3>';
        }

        if (0 != $lp_with_quiz) {
            if (!$return_array) {
                $score_of_scorm_calculate = round(($global_result / $lp_with_quiz), 2);
                if ($debug) {
                    var_dump($score_of_scorm_calculate);
                }
                if (empty($lp_ids)) {
                    if ($debug) {
                        echo '<h2>All lps fix: '.$score_of_scorm_calculate.'</h2>';
                    }
                }

                return $score_of_scorm_calculate;
            }

            if ($debug) {
                var_dump($global_result, $lp_with_quiz);
            }

            return [$global_result, $lp_with_quiz];
        }

        return '-';
    }

    /**
     * This function gets:
     * 1. The score average from all SCORM Test items in all LP in a course-> All the answers / All the max scores.
     * 2. The score average from all Tests (quiz) in all LP in a course-> All the answers / All the max scores.
     * 3. And finally it will return the average between 1. and 2.
     * This function does not take the results of a Test out of a LP.
     *
     * @param int|array $student_id  Array of user ids or an user id
     * @param string    $course_code Course code
     * @param array     $lp_ids      List of LP ids
     * @param int       $sessionId   Session id (optional), if param $sessionId is 0(default)
     *                               it'll return results including sessions, 0 = session is not filtered
     *
     * @return string value (number %) Which represents a round integer explain in got in 3
     */
    public static function getAverageStudentScore(
        $student_id,
        $course_code = '',
        $lp_ids = [],
        $sessionId = 0
    ) {
        if (empty($student_id)) {
            return 0;
        }

        if (!empty($course_code)) {
            $course = api_get_course_info($course_code);
            $courseId = $course['real_id'];
        }

        // Get course tables names
        $lp_table = Database::get_course_table(TABLE_LP_MAIN);
        $lp_item_table = Database::get_course_table(TABLE_LP_ITEM);
        $lp_view_table = Database::get_course_table(TABLE_LP_VIEW);
        $lp_item_view_table = Database::get_course_table(TABLE_LP_ITEM_VIEW);

        // Only the BEST attempt of each item per learner and session is counted, never every attempt.
        $bestAttemptSql = self::dbalQueryBuilder()
            ->select('best_iv.iid')
            ->from($lp_item_view_table, 'best_iv')
            ->innerJoin('best_iv', $lp_view_table, 'best_view', 'best_view.iid = best_iv.lp_view_id')
            ->where('best_iv.lp_item_id = lp_i.iid')
            ->andWhere('best_view.user_id = lp_view.user_id')
            ->andWhere('(best_view.session_id = lp_view.session_id OR (best_view.session_id IS NULL AND lp_view.session_id IS NULL))')
            ->orderBy('best_iv.score', 'DESC')
            ->addOrderBy('best_iv.view_count', 'DESC')
            ->addOrderBy('best_iv.iid', 'DESC')
            ->setMaxResults(1)
            ->getSQL();

        $qb = self::dbalQueryBuilder()
            ->select('SUM(lp_iv.score) AS sum_score', 'SUM(lp_i.max_score) AS sum_max_score')
            ->from($lp_table, 'lp')
            ->innerJoin('lp', $lp_item_table, 'lp_i', 'lp.iid = lp_i.lp_id')
            ->innerJoin('lp', $lp_view_table, 'lp_view', 'lp_view.lp_id = lp_i.lp_id')
            ->innerJoin('lp_i', $lp_item_view_table, 'lp_iv', 'lp_i.iid = lp_iv.lp_item_id AND lp_iv.lp_view_id = lp_view.iid')
            ->where("(lp_i.item_type = 'sco' OR lp_i.item_type = :quizType)")
            ->setParameter('quizType', TOOL_QUIZ)
            ->andWhere('lp_iv.iid = ('.$bestAttemptSql.')');

        // Compose a filter based on optional learning paths list given
        if (!empty($lp_ids) && count($lp_ids) > 0) {
            $qb->andWhere('lp.iid IN (:lpIds)')
                ->setParameter('lpIds', array_map('intval', $lp_ids), ArrayParameterType::INTEGER);
        }

        // Compose a filter based on optional session id
        $sessionId = (int) $sessionId;
        if (!empty($sessionId)) {
            $qb->andWhere('lp_view.session_id = :sessionId')
                ->setParameter('sessionId', $sessionId);
        }

        if (is_array($student_id)) {
            $qb->andWhere('lp_view.user_id IN (:studentIds)')
                ->setParameter('studentIds', array_map('intval', $student_id), ArrayParameterType::INTEGER);
        } else {
            $qb->andWhere('lp_view.user_id = :studentId')
                ->setParameter('studentId', (int) $student_id);
        }

        $row = $qb->executeQuery()->fetchAssociative();

        if (empty($row['sum_max_score'])) {
            return 0;
        }

        return ($row['sum_score'] / $row['sum_max_score']) * 100;
    }

    /**
     * Gets the average learning path progress for a list of learners.
     *
     * Learners without learning path tracking are counted as zero, so the
     * returned value represents the full learner list shown in the dashboard.
     */
    public static function getAverageLearningPathProgressForStudentList(array $studentIdList): float
    {
        $studentIdList = self::cleanUserIdList($studentIdList);

        if (empty($studentIdList)) {
            return 0.0;
        }

        $lpViewTable = Database::get_course_table(TABLE_LP_VIEW);

        $inner = self::dbalQueryBuilder()
            ->select('user_id', 'c_id', 'session_id', 'lp_id', 'MAX(progress) AS progress')
            ->from($lpViewTable)
            ->where('user_id IN (:studentIds)')
            ->andWhere('progress IS NOT NULL')
            ->groupBy('user_id', 'c_id', 'session_id', 'lp_id')
            ->getSQL();
        $rows = self::dbalQueryBuilder()
            ->select('user_progress.user_id', 'AVG(user_progress.progress) AS average_progress')
            ->from('('.$inner.')', 'user_progress')
            ->groupBy('user_progress.user_id')
            ->setParameter('studentIds', array_map('intval', $studentIdList), ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchAllAssociative();
        $progressSum = 0.0;

        foreach ($rows as $row) {
            $progressSum += (float) $row['average_progress'];
        }

        return $progressSum / count($studentIdList);
    }

    /**
     * Counts visible forum posts created by a list of learners.
     */
    public static function countForumPostsForStudentList(array $studentIdList): int
    {
        $studentIdList = self::cleanUserIdList($studentIdList);

        if (empty($studentIdList)) {
            return 0;
        }

        $forumPostTable = Database::get_course_table(TABLE_FORUM_POST);

        $row = self::dbalQueryBuilder()
            ->select('COUNT(iid) AS total')
            ->from($forumPostTable)
            ->where('poster_id IN (:studentIds)')
            ->andWhere('visible = 1')
            ->setParameter('studentIds', array_map('intval', $studentIdList), ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchAssociative();

        return (int) ($row['total'] ?? 0);
    }

    /**
     * Counts assignment submissions created by a list of learners.
     */
    public static function countAssignmentsForStudentList(array $studentIdList): int
    {
        $studentIdList = self::cleanUserIdList($studentIdList);

        if (empty($studentIdList)) {
            return 0;
        }

        $publicationTable = Database::get_course_table(TABLE_ASSIGNMENT);

        $row = self::dbalQueryBuilder()
            ->select('COUNT(iid) AS total')
            ->from($publicationTable)
            ->where('user_id IN (:studentIds)')
            ->andWhere('parent_id IS NOT NULL')
            ->andWhere('active IN (0, 1)')
            ->setParameter('studentIds', array_map('intval', $studentIdList), ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchAssociative();

        return (int) ($row['total'] ?? 0);
    }


    /**
     * This function gets time spent in learning path for a student inside a course.
     *
     * @param int|array $student_id Student id(s)
     * @param Course    $course     Course code
     * @param array     $lp_ids     Limit average to listed lp ids
     * @param int       $sessionId  Session id (optional), if param $sessionId is null(default)
     *                              it'll return results including sessions, 0 = session is not filtered
     *
     * @return int Total time in seconds
     */
    public static function get_time_spent_in_lp(
        $student_id,
        Course $course,
        $lp_ids = [],
        $sessionId = 0
    ) {
        $student_id = (int) $student_id;
        $sessionId = (int) $sessionId;
        $total_time = 0;

        if (!empty($course)) {
            $lpTable = Database::get_course_table(TABLE_LP_MAIN);
            $lpItemTable = Database::get_course_table(TABLE_LP_ITEM);
            $lpViewTable = Database::get_course_table(TABLE_LP_VIEW);
            $lpItemViewTable = Database::get_course_table(TABLE_LP_ITEM_VIEW);
            $trackExercises = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
            $courseId = $course->getId();

            if (!empty($lp_ids) && is_array($lp_ids)) {
                if (is_array(reset($lp_ids))) {
                    $lp_ids = array_filter(array_map(static function ($x) {
                        if (isset($x['iid'])) {
                            return (int) $x['iid'];
                        }
                        if (isset($x['id'])) {
                            return (int) $x['id'];
                        }
                        return null;
                    }, $lp_ids), static fn($v) => !is_null($v));
                } else {
                    $lp_ids = array_map('intval', $lp_ids);
                }
            }

            // Compose a filter based on optional learning paths list given
            // Check the real number of LPs corresponding to the filter in the
            // database (and if no list was given, get them all)
            $qbLpIds = self::dbalQueryBuilder()
                ->select('DISTINCT(iid) AS iid')
                ->from($lpTable);
            if (!empty($lp_ids)) {
                $qbLpIds->where('iid IN (:lpIds)')
                    ->setParameter('lpIds', array_map('intval', $lp_ids), ArrayParameterType::INTEGER);
            }
            $lpRows = $qbLpIds->executeQuery()->fetchAllAssociative();

            // calculates time
            if (count($lpRows) > 0) {
                foreach ($lpRows as $row) {
                    $lp_id = (int) $row['iid'];
                    $lp = Container::getLpRepository()->find($lp_id);
                    // Start Exercise in LP total_time
                    // Get duration time from track_e_exercises.exe_duration instead of lp_view_item.total_time
                    $list = learnpath::get_flat_ordered_items_list($lp, 0);
                    foreach ($list as $item) {
                        $itemId = is_array($item) ? (int) ($item['iid'] ?? $item['id'] ?? 0) : (int) $item;
                        if ($itemId <= 0) {
                            continue;
                        }

                        $qbView = self::dbalQueryBuilder()
                            ->select('MAX(view_count)')
                            ->from($lpViewTable)
                            ->where('c_id = :courseId')
                            ->andWhere('lp_id = :lpId')
                            ->andWhere('user_id = :studentId')
                            ->setParameter('courseId', (int) $courseId)
                            ->setParameter('lpId', $lp_id)
                            ->setParameter('studentId', $student_id);
                        self::andSessionCondition($qbView, $sessionId);
                        $view = $qbView->executeQuery()->fetchOne();
                        if (false === $view) {
                            $view = '';
                        }
                        $qbQuizView = self::dbalQueryBuilder()
                            ->select(
                                'iv.iid',
                                'iv.total_time AS mytime',
                                'i.iid AS myid',
                                'iv.view_count AS iv_view_count',
                                'path'
                            )
                            ->from($lpItemTable, 'i')
                            ->innerJoin('i', $lpItemViewTable, 'iv', 'i.iid = iv.lp_item_id')
                            ->innerJoin('iv', $lpViewTable, 'v', 'iv.lp_view_id = v.iid')
                            ->where('v.c_id = :courseId')
                            ->andWhere('i.iid = :itemId')
                            ->andWhere('i.lp_id = :lpId')
                            ->andWhere('v.user_id = :studentId')
                            ->andWhere("item_type = 'quiz'")
                            ->andWhere("path <> ''")
                            ->setParameter('courseId', (int) $courseId)
                            ->setParameter('itemId', $itemId)
                            ->setParameter('lpId', $lp_id)
                            ->setParameter('studentId', $student_id);
                        self::andSessionCondition($qbQuizView, $sessionId, 'v.session_id');
                        if (!empty($view)) {
                            $qbQuizView->andWhere('v.view_count = :viewCount')
                                ->setParameter('viewCount', (int) $view);
                        }
                        $qbQuizView->orderBy('iv.view_count', 'DESC');

                        $row = $qbQuizView->executeQuery()->fetchAssociative();
                        if (false !== $row) {
                            $totalTimeInLpItemView = $row['mytime'];
                            $lpItemViewId = $row['iid'];
                            $qbDuration = self::dbalQueryBuilder()
                                ->select('SUM(exe_duration) AS exe_duration')
                                ->from($trackExercises)
                                ->where('exe_exo_id = :quizId')
                                ->andWhere('exe_user_id = :studentId')
                                ->andWhere('orig_lp_id = :lpId')
                                ->andWhere('orig_lp_item_id = :itemId')
                                ->andWhere('c_id = :courseId')
                                ->andWhere("status <> 'incomplete'")
                                ->setParameter('quizId', (string) $row['path'])
                                ->setParameter('studentId', $student_id)
                                ->setParameter('lpId', $lp_id)
                                ->setParameter('itemId', (int) $row['myid'])
                                ->setParameter('courseId', (int) $courseId);
                            self::andSessionCondition($qbDuration, $sessionId);
                            $durationRow = $qbDuration->executeQuery()->fetchAssociative();
                            if (!empty($durationRow['exe_duration'])) {
                                $exeDuration = $durationRow['exe_duration'];
                                if (
                                    $exeDuration != $totalTimeInLpItemView &&
                                    !empty($lpItemViewId) &&
                                    !empty($exeDuration)
                                ) {
                                    // Update c_lp_item_view.total_time
                                    self::dbalQueryBuilder()
                                        ->update($lpItemViewTable)
                                        ->set('total_time', ':exeDuration')
                                        ->where('iid = :lpItemViewId')
                                        ->setParameter('exeDuration', (string) $exeDuration)
                                        ->setParameter('lpItemViewId', (int) $lpItemViewId)
                                        ->executeStatement();
                                }
                            }
                        }
                    }

                    // End total_time fix

                    // Calculate total time
                    // The session condition is unqualified: it applies to the view table (session_id of the item
                    // view table does not exist).
                    $qbTotal = self::dbalQueryBuilder()
                        ->select('SUM(total_time)')
                        ->from($lpItemViewTable, 'item_view')
                        ->innerJoin('item_view', $lpViewTable, 'view', 'item_view.lp_view_id = view.iid')
                        ->where('view.c_id = :courseId')
                        ->andWhere('view.lp_id = :lpId')
                        ->andWhere('view.user_id = :studentId')
                        ->setParameter('courseId', (int) $courseId)
                        ->setParameter('lpId', $lp_id)
                        ->setParameter('studentId', $student_id);
                    self::andSessionCondition($qbTotal, $sessionId);
                    $total_time += (int) $qbTotal->executeQuery()->fetchOne();
                }
            }
        }

        return $total_time;
    }

    /**
     * This function gets last connection time to one learning path.
     *
     * @param int|array $student_id  Student id(s)
     * @param string    $course_code Course code
     * @param int       $lp_id       Learning path id
     * @param int       $sessionId
     *
     * @return int last connection timestamp
     */
    public static function get_last_connection_time_in_lp(
        $student_id,
        $course_code,
        $lp_id,
        $sessionId = 0
    ) {
        $course = api_get_course_info($course_code);
        if (empty($course)) {
            return 0;
        }

        $courseId = $course['real_id'];
        $student_id = (int) $student_id;
        $lp_id = (int) $lp_id;
        $sessionId = (int) $sessionId;
        $lastTime = 0;

        if (self::minimumTimeAvailable($sessionId, $courseId)) {
            $value = self::dbalQueryBuilder()
                ->select('MAX(date_reg) AS max')
                ->from('track_e_access_complete')
                ->where('user_id = :studentId')
                ->andWhere('c_id = :courseId')
                ->andWhere('session_id = :sessionId')
                ->andWhere("tool = 'learnpath'")
                ->andWhere('tool_id = :lpId')
                ->andWhere("action = 'view'")
                ->andWhere('login_as = 0')
                ->setParameter('studentId', $student_id)
                ->setParameter('courseId', (int) $courseId)
                ->setParameter('sessionId', $sessionId)
                ->setParameter('lpId', $lp_id)
                ->executeQuery()
                ->fetchAssociative();

            $lastConnection = 0;
            if (false !== $value) {
                if (isset($value['max']) && !empty($value['max'])) {
                    $lastConnection = api_strtotime($value['max'], 'UTC');
                }
            }

            if (!empty($lastConnection)) {
                return $lastConnection;
            }
        }
        if (!empty($course)) {
            $lp_table = Database::get_course_table(TABLE_LP_MAIN);
            $t_lpv = Database::get_course_table(TABLE_LP_VIEW);
            $t_lpiv = Database::get_course_table(TABLE_LP_ITEM_VIEW);

            // Check the real number of LPs corresponding to the filter in the
            // database (and if no list was given, get them all)
            $lpExists = self::dbalQueryBuilder()
                ->select('iid')
                ->from($lp_table)
                ->where('iid = :lpId')
                ->setParameter('lpId', $lp_id)
                ->executeQuery()
                ->fetchOne();

            // calculates last connection time
            if (false !== $lpExists) {
                $qbTime = self::dbalQueryBuilder()
                    ->select('MAX(start_time)')
                    ->from($t_lpiv, 'item_view')
                    ->innerJoin('item_view', $t_lpv, 'view', 'item_view.lp_view_id = view.iid')
                    ->where("status != 'not attempted'")
                    ->andWhere('view.c_id = :courseId')
                    ->andWhere('view.lp_id = :lpId')
                    ->andWhere('view.user_id = :studentId')
                    ->setParameter('courseId', (int) $courseId)
                    ->setParameter('lpId', $lp_id)
                    ->setParameter('studentId', $student_id);
                self::andSessionCondition($qbTime, $sessionId, 'view.session_id');
                $lastTime = $qbTime->executeQuery()->fetchOne();
            }
        }

        return $lastTime;
    }

    public static function getFirstConnectionTimeInLp(
        $student_id,
        $course_code,
        $lp_id,
        $sessionId = 0
    ) {
        $course = api_get_course_info($course_code);
        $student_id = (int) $student_id;
        $lp_id = (int) $lp_id;
        $sessionId = (int) $sessionId;
        $time = 0;

        if (!empty($course)) {
            $courseId = $course['real_id'];
            $lp_table = Database::get_course_table(TABLE_LP_MAIN);
            $t_lpv = Database::get_course_table(TABLE_LP_VIEW);
            $t_lpiv = Database::get_course_table(TABLE_LP_ITEM_VIEW);

            // Check the real number of LPs corresponding to the filter in the
            // database (and if no list was given, get them all)
            $lpExists = self::dbalQueryBuilder()
                ->select('iid')
                ->from($lp_table)
                ->where('iid = :lpId')
                ->setParameter('lpId', $lp_id)
                ->executeQuery()
                ->fetchOne();

            // calculates first connection time
            if (false !== $lpExists) {
                $qbTime = self::dbalQueryBuilder()
                    ->select('MIN(start_time)')
                    ->from($t_lpiv, 'item_view')
                    ->innerJoin('item_view', $t_lpv, 'view', 'item_view.lp_view_id = view.iid')
                    ->where("status != 'not attempted'")
                    ->andWhere('view.c_id = :courseId')
                    ->andWhere('view.lp_id = :lpId')
                    ->andWhere('view.user_id = :studentId')
                    ->setParameter('courseId', (int) $courseId)
                    ->setParameter('lpId', $lp_id)
                    ->setParameter('studentId', $student_id);
                self::andSessionCondition($qbTime, $sessionId, 'view.session_id');
                $time = $qbTime->executeQuery()->fetchOne();
            }
        }

        return $time;
    }

    /**
     * gets the list of students followed by coach.
     *
     * @param int $coach_id Coach id
     *
     * @return array List of students
     */
    public static function get_student_followed_by_coach($coach_id)
    {
        $coach_id = (int) $coach_id;
        $tbl_session_rel_access_url = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_SESSION);
        $tbl_session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $tbl_session_course = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
        $tbl_session_user = Database::get_main_table(TABLE_MAIN_SESSION_USER);
        $tbl_session = Database::get_main_table(TABLE_MAIN_SESSION);

        $accessUrlUtil = Container::getAccessUrlUtil();
        $access_url_id = -1;
        if ($accessUrlUtil->isMultiple()) {
            $access_url_id = $accessUrlUtil->getCurrent()->getId();
        }
        $students = [];
        // At first, courses where $coach_id is coach of the course //
        $qbCoachCourses = self::dbalQueryBuilder()
            ->select('scu.session_id', 'scu.c_id')
            ->from($tbl_session_course_user, 'scu')
            ->where('scu.user_id = :coachId')
            ->andWhere('scu.status = :courseCoach')
            ->setParameter('coachId', $coach_id)
            ->setParameter('courseCoach', SessionEntity::COURSE_COACH);

        if (-1 != $access_url_id) {
            $qbCoachCourses
                ->innerJoin('scu', $tbl_session_rel_access_url, 'sru', 'scu.session_id = sru.session_id')
                ->andWhere('sru.access_url_id = :accessUrlId')
                ->setParameter('accessUrlId', (int) $access_url_id);
        }

        foreach ($qbCoachCourses->executeQuery()->fetchAllAssociative() as $a_courses) {
            $courseId = $a_courses['c_id'];
            $sessionId = $a_courses['session_id'];

            $rows = self::dbalQueryBuilder()
                ->select('DISTINCT srcru.user_id')
                ->from($tbl_session_course_user, 'srcru')
                ->innerJoin(
                    'srcru',
                    $tbl_session_user,
                    'sru',
                    'srcru.user_id = sru.user_id AND srcru.session_id = sru.session_id'
                )
                ->where('sru.relation_type = :student')
                ->andWhere('srcru.c_id = :courseId')
                ->andWhere('srcru.session_id = :sessionId')
                ->setParameter('student', SessionEntity::STUDENT)
                ->setParameter('courseId', (int) $courseId)
                ->setParameter('sessionId', (int) $sessionId)
                ->executeQuery()
                ->fetchAllAssociative();
            foreach ($rows as $row) {
                $students[$row['user_id']] = $row['user_id'];
            }
        }

        // Then, courses where $coach_id is coach of the session
        $qbCoachSessions = self::dbalQueryBuilder()
            ->select('srcru.user_id')
            ->from($tbl_session_course_user, 'srcru')
            ->innerJoin(
                'srcru',
                $tbl_session_course,
                'src',
                'srcru.c_id = src.c_id AND srcru.session_id = src.session_id'
            )
            ->innerJoin('srcru', $tbl_session, 's', 'srcru.session_id = s.id AND src.session_id = s.id')
            ->innerJoin('s', $tbl_session_user, 'sru', 's.id = sru.session_id')
            ->where('srcru.status = :student')
            ->andWhere('sru.relation_type = :generalCoach')
            ->andWhere('sru.user_id = :coachId')
            ->setParameter('student', SessionEntity::STUDENT)
            ->setParameter('generalCoach', SessionEntity::GENERAL_COACH)
            ->setParameter('coachId', $coach_id);

        if (-1 != $access_url_id) {
            $qbCoachSessions
                ->innerJoin('s', $tbl_session_rel_access_url, 'aurs', 's.id = aurs.session_id')
                ->andWhere('aurs.access_url_id = :accessUrlId')
                ->setParameter('accessUrlId', (int) $access_url_id);
        }

        foreach ($qbCoachSessions->executeQuery()->fetchAllAssociative() as $row) {
            $students[$row['user_id']] = $row['user_id'];
        }

        return $students;
    }

    /**
     * Check if a coach is allowed to follow a student.
     *
     * @param    int        Coach id
     * @param    int        Student id
     *
     * @return bool
     */
    public static function is_allowed_to_coach_student($coach_id, $student_id)
    {
        $coach_id = intval($coach_id);
        $student_id = intval($student_id);

        $tbl_session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $tbl_session_course = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
        $tblSessionRelUser = Database::get_main_table(TABLE_MAIN_SESSION_USER);
        $tbl_session = Database::get_main_table(TABLE_MAIN_SESSION);

        // At first, courses where $coach_id is coach of the course: the student must be a student of the
        // same course in the same session (the same rule as get_student_followed_by_coach()).
        $isCourseCoach = self::dbalQueryBuilder()
            ->select('1')
            ->from($tbl_session_course_user, 'coach')
            ->innerJoin(
                'coach',
                $tbl_session_course_user,
                'student',
                'student.session_id = coach.session_id AND student.c_id = coach.c_id'
            )
            ->innerJoin(
                'student',
                $tblSessionRelUser,
                'sru',
                'sru.session_id = student.session_id AND sru.user_id = student.user_id'
            )
            ->where('coach.user_id = :coachId')
            ->andWhere('coach.status = :courseCoach')
            ->andWhere('student.user_id = :studentId')
            ->andWhere('sru.relation_type = :student')
            ->setParameter('coachId', $coach_id)
            ->setParameter('courseCoach', SessionEntity::COURSE_COACH)
            ->setParameter('studentId', $student_id)
            ->setParameter('student', SessionEntity::STUDENT)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if (false !== $isCourseCoach) {
            return true;
        }

        // Then, courses where $coach_id is coach of the session
        $isSessionCoach = self::dbalQueryBuilder()
            ->select('srcru.user_id')
            ->from($tbl_session_course_user, 'srcru')
            ->innerJoin(
                'srcru',
                $tbl_session_course,
                'src',
                'srcru.c_id = src.c_id AND srcru.session_id = src.session_id'
            )
            ->innerJoin('srcru', $tbl_session, 's', 'srcru.session_id = s.id AND src.session_id = s.id')
            ->innerJoin('s', $tblSessionRelUser, 'sru', 's.id = sru.session_id')
            ->where('srcru.status = :student')
            ->andWhere('srcru.user_id = :studentId')
            ->andWhere('sru.relation_type = :generalCoach')
            ->andWhere('sru.user_id = :coachId')
            ->setParameter('student', SessionEntity::STUDENT)
            ->setParameter('studentId', $student_id)
            ->setParameter('generalCoach', SessionEntity::GENERAL_COACH)
            ->setParameter('coachId', $coach_id)
            ->executeQuery()
            ->fetchOne();
        if (false !== $isSessionCoach) {
            return true;
        }

        return false;
    }

    /**
     * Get courses followed by coach.
     *
     * @param     int        Coach id
     * @param    int        Session id (optional)
     *
     * @return array Courses list
     */
    public static function get_courses_followed_by_coach($coach_id, $sessionId = 0)
    {
        $coach_id = intval($coach_id);
        if (!empty($sessionId)) {
            $sessionId = intval($sessionId);
        }

        $tbl_session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $tbl_session_course = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
        $tbl_session = Database::get_main_table(TABLE_MAIN_SESSION);
        $tbl_course = Database::get_main_table(TABLE_MAIN_COURSE);
        $tbl_course_rel_access_url = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
        $tblSessionRelUser = Database::get_main_table(TABLE_MAIN_SESSION_USER);

        // At first, courses where $coach_id is coach of the course.
        $qbCoachCourses = self::dbalQueryBuilder()
            ->select('DISTINCT c.code')
            ->from($tbl_session_course_user, 'sc')
            ->innerJoin('sc', $tbl_course, 'c', 'c.id = sc.c_id')
            ->where('sc.user_id = :coachId')
            ->andWhere('sc.status = :courseCoach')
            ->setParameter('coachId', $coach_id)
            ->setParameter('courseCoach', SessionEntity::COURSE_COACH);

        $accessUrlUtil = Container::getAccessUrlUtil();
        if ($accessUrlUtil->isMultiple()) {
            $access_url_id = $accessUrlUtil->getCurrent()->getId();
            if (-1 != $access_url_id) {
                $qbCoachCourses
                    ->innerJoin('c', $tbl_course_rel_access_url, 'cru', 'c.id = cru.c_id')
                    ->andWhere('cru.access_url_id = :accessUrlId')
                    ->setParameter('accessUrlId', (int) $access_url_id);
            }
        }

        if (!empty($sessionId)) {
            $qbCoachCourses->andWhere('session_id = :sessionId')
                ->setParameter('sessionId', (int) $sessionId);
        }

        $courseList = [];
        foreach ($qbCoachCourses->executeQuery()->fetchAllAssociative() as $row) {
            $courseList[$row['code']] = $row['code'];
        }

        // Then, courses where $coach_id is coach of the session
        $qbSessionCourses = self::dbalQueryBuilder()
            ->select('DISTINCT course.code')
            ->from($tbl_session_course, 'session_course')
            ->innerJoin('session_course', $tbl_session, 'session', 'session.id = session_course.session_id')
            ->innerJoin(
                'session',
                $tblSessionRelUser,
                'session_general_coach',
                'session.id = session_general_coach.session_id'
                .' AND session_general_coach.user_id = :coachId'
                .' AND session_general_coach.relation_type = :generalCoach'
            )
            ->innerJoin('session_course', $tbl_course, 'course', 'course.id = session_course.c_id')
            ->setParameter('coachId', $coach_id)
            ->setParameter('generalCoach', SessionEntity::GENERAL_COACH);

        if ($accessUrlUtil->isMultiple()) {
            $tbl_course_rel_access_url = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
            $access_url_id = $accessUrlUtil->getCurrent()->getId();
            if (-1 != $access_url_id) {
                // The original query joined the course table twice (c and course) and selected c.code.
                $qbSessionCourses
                    ->select('DISTINCT c.code')
                    ->innerJoin('session_course', $tbl_course, 'c', 'c.id = session_course.c_id')
                    ->innerJoin('c', $tbl_course_rel_access_url, 'course_rel_url', 'course_rel_url.c_id = c.id');
            }
        }

        if (!empty($sessionId)) {
            $qbSessionCourses->where('session_course.session_id = :sessionId')
                ->setParameter('sessionId', (int) $sessionId);
            if ($accessUrlUtil->isMultiple()) {
                $qbSessionCourses->andWhere('access_url_id = :accessUrlId')
                    ->setParameter('accessUrlId', (int) $access_url_id);
            }
        } else {
            if ($accessUrlUtil->isMultiple()) {
                $qbSessionCourses->where('access_url_id = :accessUrlId')
                    ->setParameter('accessUrlId', (int) $access_url_id);
            }
        }

        foreach ($qbSessionCourses->executeQuery()->fetchAllAssociative() as $row) {
            $courseList[$row['code']] = $row['code'];
        }

        return $courseList;
    }

    /**
     * Allowlist of the sort columns of get_sessions_coached_by_user(): logical name => SQL column.
     */
    private const COACHED_SESSIONS_ORDER_COLUMNS = [
        'title' => 's.title',
        'access_start_date' => 's.access_start_date',
    ];

    /**
     * Get sessions coached by user, as general coach or as course coach, on the current access URL.
     *
     * @param int    $coach_id
     * @param int    $start            Offset of the page; used with $limit and ignored by a count
     * @param int    $limit            Page size (0: no page)
     * @param bool   $getCount
     * @param string $keyword
     * @param string $description
     * @param string $orderByName      title or access_start_date (anything else is ignored)
     * @param string $orderByDirection asc or desc (asc by default)
     * @param array  $options          extra_filters (ExtraFieldFilter[]) and group_operator (AND|OR); no SQL
     *                                 (where, extra, order or limit throw an InvalidArgumentException)
     *
     * @return array|int sessions keyed by id (id, title, access dates, status), or the count
     */
    public static function get_sessions_coached_by_user(
        $coach_id,
        $start = 0,
        $limit = 0,
        $getCount = false,
        $keyword = '',
        $description = '',
        $orderByName = '',
        $orderByDirection = '',
        $options = []
    ) {
        $coach_id = (int) $coach_id;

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
        $groupOperator = 'OR' === strtoupper((string) ($options['group_operator'] ?? 'AND')) ? 'OR' : 'AND';

        // The sessions of the coach, as general coach and as course coach: two queries merged here.
        $generalCoachIds = self::dbalQueryBuilder()
            ->select('DISTINCT sru.session_id')
            ->from(Database::get_main_table(TABLE_MAIN_SESSION_USER), 'sru')
            ->where('sru.user_id = :coachId')
            ->andWhere('sru.relation_type = :generalCoach')
            ->setParameter('coachId', $coach_id)
            ->setParameter('generalCoach', SessionEntity::GENERAL_COACH)
            ->executeQuery()
            ->fetchFirstColumn();
        $courseCoachIds = self::dbalQueryBuilder()
            ->select('DISTINCT scu.session_id')
            ->from(Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER), 'scu')
            ->where('scu.user_id = :coachId')
            ->andWhere('scu.status = :courseCoach')
            ->setParameter('coachId', $coach_id)
            ->setParameter('courseCoach', SessionEntity::COURSE_COACH)
            ->executeQuery()
            ->fetchFirstColumn();
        $coachedIds = array_values(array_unique(array_map('intval', array_merge($generalCoachIds, $courseCoachIds))));
        if ([] === $coachedIds) {
            return $getCount ? 0 : [];
        }

        $qb = self::dbalQueryBuilder()
            ->from(Database::get_main_table(TABLE_MAIN_SESSION), 's')
            ->innerJoin('s', Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_SESSION), 'session_rel_url', 's.id = session_rel_url.session_id')
            ->where('session_rel_url.access_url_id = :accessUrlId')
            ->andWhere('s.id IN (:coachedIds)')
            ->setParameter('accessUrlId', (int) api_get_current_access_url_id())
            ->setParameter('coachedIds', $coachedIds, ArrayParameterType::INTEGER);

        if (!empty($keyword)) {
            $qb->setParameter('keyword', '%'.$keyword.'%');
            if (!empty($description)) {
                $qb->setParameter('description', '%'.$description.'%');
                $qb->andWhere('(s.title LIKE :keyword OR s.description LIKE :description)');
            } else {
                $qb->andWhere('s.title LIKE :keyword');
            }
        }

        // The rules of the extra fields: INNER JOINs on the values, so the session is repeated once per value row
        // (the GROUP BY and the COUNT DISTINCT below make them one).
        ExtraFieldFilterApplier::applyJoins($qb, 's', $filters, $groupOperator, 'csx');

        if ($getCount) {
            return (int) $qb->select('COUNT(DISTINCT s.id)')->executeQuery()->fetchOne();
        }

        $qb->select('s.id', 's.title', 's.access_start_date', 's.access_end_date')->groupBy('s.id');
        if (isset(self::COACHED_SESSIONS_ORDER_COLUMNS[$orderByName])) {
            $direction = 'DESC' === strtoupper((string) $orderByDirection) ? 'DESC' : 'ASC';
            $qb->orderBy(self::COACHED_SESSIONS_ORDER_COLUMNS[$orderByName], $direction)->addOrderBy('s.id', 'ASC');
        } else {
            $qb->orderBy('s.id', 'ASC');
        }
        if ((int) $limit > 0) {
            $qb->setFirstResult(max(0, (int) $start))->setMaxResults((int) $limit);
        }

        $sessions = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            if ('0000-00-00 00:00:00' === $row['access_start_date']) {
                $row['access_start_date'] = null;
            }

            $sessions[$row['id']] = $row;
        }

        if (!empty($sessions)) {
            foreach ($sessions as &$session) {
                if (empty($session['access_start_date'])) {
                    $session['status'] = get_lang('active');
                } else {
                    $time_start = api_strtotime($session['access_start_date'], 'UTC');
                    $time_end = api_strtotime($session['access_end_date'], 'UTC');
                    if ($time_start < time() && time() < $time_end) {
                        $session['status'] = get_lang('active');
                    } else {
                        if (time() < $time_start) {
                            $session['status'] = get_lang('Not yet begun');
                        } else {
                            if (time() > $time_end) {
                                $session['status'] = get_lang('Past');
                            }
                        }
                    }
                }
            }
        }

        return $sessions;
    }

    /**
     * Get courses list from a session.
     *
     * @param    int        Session id
     *
     * @return array Courses list
     */
    public static function get_courses_list_from_session($sessionId)
    {
        $sessionId = (int) $sessionId;

        // table definition
        $tbl_session_course = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
        $courseTable = Database::get_main_table(TABLE_MAIN_COURSE);

        $rows = self::dbalQueryBuilder()
            ->select('DISTINCT code', 'c_id')
            ->from($tbl_session_course, 'sc')
            ->innerJoin('sc', $courseTable, 'c', 'sc.c_id = c.id')
            ->where('session_id = :sessionId')
            ->setParameter('sessionId', $sessionId)
            ->executeQuery()
            ->fetchAllAssociative();

        $courses = [];
        foreach ($rows as $row) {
            $courses[$row['code']] = $row;
        }

        return $courses;
    }

    /**
     * Count the number of documents that an user has uploaded to a course.
     *
     * @param    int|array   Student id(s)
     * @param    string      Course code
     * @param    int         Session id (optional),
     * if param $sessionId is null(default)
     * return count of assignments including sessions, 0 = session is not filtered
     *
     * @return int Number of documents
     */
    public static function count_student_uploaded_documents(
        $student_id,
        $course_code,
        $sessionId = null
    ) {
        $a_course = api_get_course_info($course_code);
        $repo = Container::getDocumentRepository();

        $user = api_get_user_entity($student_id);
        $course = api_get_course_entity($a_course['real_id']);
        $session = api_get_session_entity($sessionId);
        //$group = api_get_group_entity(api_get_group_id());

        $qb = $repo->getResourcesByCourseCreatedByUser($user, $course, $session);

        $qb->select('count(resource)');
        $count = $qb->getQuery()->getSingleScalarResult();

        return $count;
    }

    /**
     * This function counts the number of post by course.
     *
     * @param string $courseId
     * @param int    $sessionId (optional), if is null(default) it'll return results including sessions,
     *                          0 = session is not filtered
     * @param int    $groupId
     *
     * @return int The number of post by course
     */
    public static function count_number_of_posts_by_course($courseId, $sessionId = null, $groupId = 0)
    {
        $repo = Container::getForumPostRepository();
        $course = api_get_course_entity($courseId);
        $session = api_get_session_entity($sessionId);
        $group = api_get_group_entity($groupId);
        $qb = $repo->getResourcesByCourse($course, $session, $group);

        $qb->select('count(resource)');
        $count = $qb->getQuery()->getSingleScalarResult();

        return $count;
    }

    /**
     * This function counts the number of threads by course.
     *
     * @param int Course id
     * @param int Session id (optional),
     * if param $sessionId is null(default) it'll return results including
     * sessions, 0 = session is not filtered
     * @param int $groupId
     *
     * @return int The number of threads by course
     */
    public static function count_number_of_threads_by_course(
        $courseId,
        $sessionId = null,
        $groupId = 0
    ) {
        $repo = Container::getForumThreadRepository();
        $course = api_get_course_entity($courseId);
        $session = api_get_session_entity($sessionId);
        $group = api_get_group_entity($groupId);
        $qb = $repo->getResourcesByCourse($course, $session, $group);

        $qb->select('count(resource)');
        $count = $qb->getQuery()->getSingleScalarResult();

        return $count;
    }

    /**
     * This function counts the number of forums by course.
     *
     * @param int     Course id
     * @param int     Session id (optional),
     * if param $sessionId is null(default) it'll return results
     * including sessions, 0 = session is not filtered
     * @param int $groupId
     *
     * @return int The number of forums by course
     */
    public static function count_number_of_forums_by_course(
        $courseId,
        $sessionId = null,
        $groupId = 0
    ) {
        $repo = Container::getForumRepository();
        $course = api_get_course_entity($courseId);
        $session = api_get_session_entity($sessionId);
        $group = api_get_group_entity($groupId);

        $qb = $repo->getResourcesByCourse($course, $session, $group);
        $qb->select('count(resource)');
        $count = $qb->getQuery()->getSingleScalarResult();

        return $count;
    }

    /**
     * This function counts the chat last connections by course in x days.
     *
     * @param      string     Course code
     * @param      int     Last x days
     * @param    int        Session id (optional)
     *
     * @return int Chat last connections by course in x days
     */
    public static function chat_connections_during_last_x_days_by_course(
        $course_code,
        $last_days,
        $session_id = 0
    ) {
        $course_info = api_get_course_info($course_code);
        if (empty($course_info)) {
            return null;
        }
        $courseId = $course_info['real_id'];

        // Protect data
        $last_days = (int) $last_days;
        $session_id = (int) $session_id;

        $tbl_stats_access = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ACCESS);
        $now = api_get_utc_datetime();

        // DATE_SUB($now, INTERVAL $last_days DAY) computed on the UTC date, bound as a parameter.
        $since = (new DateTimeImmutable($now, new DateTimeZone('UTC')))
            ->modify('-'.$last_days.' days')
            ->format('Y-m-d H:i:s');

        return self::dbalQueryBuilder()
            ->select('COUNT(*)')
            ->from($tbl_stats_access)
            ->where('access_date >= :since')
            ->andWhere('c_id = :courseId')
            ->andWhere('access_tool = :chatTool')
            ->andWhere('session_id = :sessionId')
            ->setParameter('since', $since)
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('chatTool', TOOL_CHAT)
            ->setParameter('sessionId', $session_id)
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * This function gets the last student's connection in chat.
     *
     * @param      int     Student id
     * @param      string     Course code
     * @param    int        Session id (optional)
     *
     * @return string datetime formatted without day (e.g: February 23, 2010 10:20:50 )
     */
    public static function chat_last_connection(
        $student_id,
        $courseId,
        $session_id = 0
    ) {
        $student_id = (int) $student_id;
        $courseId = (int) $courseId;
        $session_id = (int) $session_id;
        $date_time = '';

        // table definition
        $tbl_stats_access = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LASTACCESS);
        $accessDate = self::dbalQueryBuilder()
            ->select('access_date')
            ->from($tbl_stats_access)
            ->where('access_tool = :chatTool')
            ->andWhere('access_user_id = :studentId')
            ->andWhere('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->setParameter('chatTool', TOOL_CHAT)
            ->setParameter('studentId', $student_id)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $session_id)
            ->orderBy('access_date', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();
        if (false !== $accessDate) {
            // access_date is stored in UTC, the default source timezone.
            $date_time = api_convert_and_format_date($accessDate);
        }

        return $date_time;
    }

    /**
     * Get count student's visited links.
     *
     * @param int $student_id Student id
     * @param int $courseId
     * @param int $session_id Session id (optional)
     *
     * @return int count of visited links
     */
    public static function count_student_visited_links($student_id, $courseId, $session_id = 0)
    {
        $student_id = (int) $student_id;
        $courseId = (int) $courseId;
        $session_id = (int) $session_id;

        // table definition
        $table = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LINKS);

        return (int) self::dbalQueryBuilder()
            ->select('COUNT(*)')
            ->from($table)
            ->where('links_user_id = :studentId')
            ->andWhere('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->setParameter('studentId', $student_id)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $session_id)
            ->executeQuery()
            ->fetchOne();
    }

    public static function countStudentDownloadedDocuments(int $studentId, int $courseId, int $sessionId = 0): int
    {
        $em = Database::getManager();
        $qb = $em->createQueryBuilder();

        $qb->select('COUNT(td.downId)')
            ->from(TrackEDownloads::class, 'td')
            ->leftJoin('td.resourceLink', 'rl')
            ->where('td.downUserId = :studentId')
            ->andWhere('rl.course = :courseId')
            ->setParameter('studentId', $studentId)
            ->setParameter('courseId', $courseId);

        if ($sessionId > 0) {
            $qb->andWhere('rl.session = :sessionId')
                ->setParameter('sessionId', $sessionId);
        }

        $query = $qb->getQuery();

        return (int) $query->getSingleScalarResult();
    }

    /**
     * Visibility (ResourceLink::VISIBILITY_*) of the quiz tool of a course for the exams report
     * (tracking/exams.php), or null when the course has no quiz tool. With $global only the tool of the base
     * course counts; otherwise, in a session, the tool of that session comes first. A tool without a
     * visibility link counts as published.
     */
    public static function getQuizToolVisibility(int $courseId, int $sessionId, bool $global): ?int
    {
        $qb = Database::getManager()->createQueryBuilder()
            ->select('COALESCE(rl.visibility, '.ResourceLink::VISIBILITY_PUBLISHED.') AS visibility')
            ->from(CTool::class, 'ct')
            ->leftJoin(
                ResourceLink::class,
                'rl',
                'WITH',
                'rl.resourceNode = ct.resourceNode'
                .' AND rl.course = ct.course'
                .' AND (((rl.session IS NULL OR IDENTITY(rl.session) = 0) AND (ct.session IS NULL OR IDENTITY(ct.session) = 0))'
                .' OR rl.session = ct.session)'
                .' AND rl.user IS NULL AND rl.userGroup IS NULL AND rl.group IS NULL AND rl.deletedAt IS NULL'
            )
            ->where('IDENTITY(ct.course) = :courseId')
            ->andWhere('ct.title = :title')
            ->setParameter('courseId', $courseId)
            ->setParameter('title', 'quiz')
            ->setMaxResults(1);

        if ($global) {
            $qb->andWhere('(ct.session IS NULL OR IDENTITY(ct.session) = 0)');
        } elseif ($sessionId > 0) {
            $qb->addSelect('CASE WHEN IDENTITY(ct.session) = :sessionId THEN 1 ELSE 0 END AS HIDDEN sessionRank')
                ->setParameter('sessionId', $sessionId)
                ->addOrderBy('sessionRank', 'DESC');
        }
        $qb->addOrderBy('ct.iid', 'ASC');

        $rows = $qb->getQuery()->getArrayResult();

        return empty($rows) ? null : (int) $rows[0]['visibility'];
    }

    /**
     * Number of attempts of a user at an exercise (tracking/exams.php). Like api_get_session_condition(), session 0
     * also counts the attempts without session.
     */
    public static function countExerciseAttempts(int $courseId, int $exerciseId, int $userId, int $sessionId): int
    {
        $qb = Database::getManager()->createQueryBuilder()
            ->select('COUNT(te.exeId)')
            ->from(TrackEExercise::class, 'te')
            ->where('IDENTITY(te.course) = :courseId')
            ->andWhere('IDENTITY(te.quiz) = :exerciseId')
            ->andWhere('IDENTITY(te.user) = :userId')
            ->setParameter('courseId', $courseId)
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('userId', $userId);
        SessionConditionHelper::applyToOrm($qb, $sessionId, false, 'te.session');

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Score and maximum score of the best attempt of a user at an exercise in a session (tracking/exams.php), or
     * null without attempt. Session 0 means the attempts made outside any session, stored without session, exactly
     * as countExerciseAttempts() counts them.
     *
     * @return array{score: float, max_score: float}|null
     */
    public static function getBestExerciseAttempt(int $courseId, int $exerciseId, int $userId, int $sessionId): ?array
    {
        $qb = Database::getManager()->createQueryBuilder()
            ->select('te.score AS score', 'te.maxScore AS max_score')
            ->from(TrackEExercise::class, 'te')
            ->where('IDENTITY(te.course) = :courseId')
            ->andWhere('IDENTITY(te.quiz) = :exerciseId')
            ->andWhere('IDENTITY(te.user) = :userId')
            ->orderBy('te.score', 'DESC')
            ->addOrderBy('te.exeId', 'ASC')
            ->setParameter('courseId', $courseId)
            ->setParameter('exerciseId', $exerciseId)
            ->setParameter('userId', $userId)
            ->setMaxResults(1);
        SessionConditionHelper::applyToOrm($qb, $sessionId, false, 'te.session');
        $rows = $qb->getQuery()->getArrayResult();

        if (empty($rows)) {
            return null;
        }

        return ['score' => (float) $rows[0]['score'], 'max_score' => (float) $rows[0]['max_score']];
    }

    /**
     * Number of course accesses (visits) of a user in a course and session (my_space/myStudents.php PDF export).
     */
    public static function countCourseAccesses(int $userId, int $courseId, int $sessionId): int
    {
        return (int) Database::getManager()->createQueryBuilder()
            ->select('COUNT(ca.courseAccessId)')
            ->from(TrackECourseAccess::class, 'ca')
            ->where('ca.cId = :courseId')
            ->andWhere('ca.sessionId = :sessionId')
            ->andWhere('IDENTITY(ca.user) = :userId')
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Get course list inside a session from a student.
     *
     * @param int $user_id   Student id
     * @param int $sessionId Session id (optional)
     *
     * @return array Courses list
     */
    public static function get_course_list_in_session_from_student($user_id, $sessionId = 0)
    {
        $user_id = (int) $user_id;
        $sessionId = (int) $sessionId;
        $rows = Database::getManager()->createQueryBuilder()
            ->select('c.code AS code')
            ->from(SessionRelCourseRelUser::class, 'sc')
            ->innerJoin('sc.course', 'c')
            ->where('sc.user = :userId')
            ->andWhere('sc.session = :sessionId')
            ->orderBy('sc.id', 'ASC')
            ->setParameter('userId', $user_id)
            ->setParameter('sessionId', $sessionId)
            ->getQuery()
            ->getArrayResult();
        $courses = [];
        foreach ($rows as $row) {
            $courses[$row['code']] = $row['code'];
        }

        return $courses;
    }

    /**
     * Get inactive students in course.
     *
     * @param int        $courseId
     * @param string|int $since      Since login course date (optional, default = 'never')
     * @param int        $session_id (optional)
     *
     * @return array Inactive users
     */
    public static function getInactiveStudentsInCourse(
        $courseId,
        $since = 'never',
        $session_id = 0
    ) {
        $tbl_track_login = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $tbl_session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $table_course_rel_user = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $tableCourse = Database::get_main_table(TABLE_MAIN_COURSE);
        $now = api_get_utc_datetime();
        $courseId = (int) $courseId;
        $session_id = (int) $session_id;

        if (empty($courseId)) {
            return false;
        }

        $qb = self::dbalQueryBuilder();
        if ('never' === $since) {
            if (empty($session_id)) {
                $qb->select('course_user.user_id')
                    ->from($table_course_rel_user, 'course_user')
                    ->leftJoin(
                        'course_user',
                        $tbl_track_login,
                        'stats_login',
                        'course_user.user_id = stats_login.user_id AND'
                        .' stats_login.c_id = course_user.c_id AND'
                        .' relation_type <> :rrhh'
                    )
                    ->innerJoin('course_user', $tableCourse, 'c', 'c.id = course_user.c_id')
                    ->where('course_user.c_id = :courseId')
                    ->andWhere('stats_login.login_course_date IS NULL')
                    ->groupBy('course_user.user_id')
                    ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
                    ->setParameter('courseId', $courseId);
            } else {
                $qb->select('session_course_user.user_id')
                    ->from($tbl_session_course_user, 'session_course_user')
                    ->leftJoin(
                        'session_course_user',
                        $tbl_track_login,
                        'stats_login',
                        'session_course_user.user_id = stats_login.user_id AND'
                        .' stats_login.c_id = session_course_user.c_id'
                    )
                    ->innerJoin('session_course_user', $tableCourse, 'c', 'c.id = session_course_user.c_id')
                    ->where('session_course_user.c_id = :courseId')
                    ->andWhere('session_course_user.session_id = :sessionId')
                    ->andWhere('stats_login.login_course_date IS NULL')
                    ->groupBy('session_course_user.user_id')
                    ->setParameter('courseId', $courseId)
                    ->setParameter('sessionId', $session_id);
            }
        } else {
            $since = (int) $since;
            $qb->select('stats_login.user_id', 'MAX(login_course_date) AS max_date')
                ->from($tbl_track_login, 'stats_login')
                ->innerJoin('stats_login', $tableCourse, 'c', 'c.id = stats_login.c_id');
            if (empty($session_id)) {
                $qb->innerJoin(
                    'stats_login',
                    $table_course_rel_user,
                    'course_user',
                    'course_user.user_id = stats_login.user_id AND course_user.c_id = c.id'
                );
            } else {
                $qb->innerJoin(
                    'stats_login',
                    $tbl_session_course_user,
                    'session_course_user',
                    'c.id = session_course_user.c_id AND'
                    .' session_course_user.session_id = :sessionId AND'
                    .' session_course_user.user_id = stats_login.user_id'
                )->setParameter('sessionId', $session_id);
            }
            // DATE_SUB($now, INTERVAL $since DAY) computed on the UTC date.
            $limitDate = (new DateTimeImmutable($now, new DateTimeZone('UTC')))
                ->modify('-'.$since.' days')
                ->format('Y-m-d H:i:s');
            $qb->where('c.id = :courseId')
                ->groupBy('stats_login.user_id')
                ->having(':limitDate > MAX(login_course_date)')
                ->setParameter('courseId', $courseId)
                ->setParameter('limitDate', $limitDate);
        }

        $rows = $qb->executeQuery()->fetchAllAssociative();

        $allow = PauseTraining::create()->isEnabled();
        $allowPauseFormation = 'true' === api_get_plugin_setting('PauseTraining', 'allow_users_to_edit_pause_formation');

        $extraFieldValue = new ExtraFieldValue('user');
        $users = [];
        foreach ($rows as $user) {
            $userId = $user['user_id'];

            if ($allow && $allowPauseFormation) {
                $pause = $extraFieldValue->get_values_by_handler_and_field_variable($userId, 'pause_formation');
                if (!empty($pause) && isset($pause['value']) && 1 == $pause['value']) {
                    // Skip user because he paused his formation.
                    continue;
                }
            }

            $users[] = $userId;
        }

        return $users;
    }

    /**
     * get count clicks about tools most used by course.
     *
     * @param int $courseId
     * @param    int        Session id (optional),
     * if param $session_id is null(default) it'll return results
     * including sessions, 0 = session is not filtered
     *
     * @return array tools data
     */
    public static function get_tools_most_used_by_course($courseId, $session_id = null)
    {
        $courseId = (int) $courseId;
        $data = [];
        $TABLETRACK_ACCESS = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LASTACCESS);
        $qb = self::dbalQueryBuilder()
            ->select('access_tool', 'COUNT(DISTINCT access_user_id)', 'COUNT(access_tool) AS count_access_tool')
            ->from($TABLETRACK_ACCESS)
            ->where('access_tool IS NOT NULL')
            ->andWhere("access_tool != ''")
            ->andWhere('c_id = :courseId')
            ->setParameter('courseId', $courseId);
        if (isset($session_id)) {
            $qb->andWhere('session_id = :sessionId')
                ->setParameter('sessionId', (int) $session_id);
        }
        $qb->groupBy('access_tool')
            ->orderBy('count_access_tool', 'DESC')
            ->setMaxResults(3);
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $data[] = self::withNumericKeys($row);
        }

        return $data;
    }

    /**
     * get documents most downloaded by course.
     *
     * @param      string     Course code
     * @param    int        Session id (optional),
     * if param $session_id is null(default) it'll return results including
     * sessions, 0 = session is not filtered
     * @param    int        Limit (optional, default = 0, 0 = without limit)
     *
     * @return array documents downloaded
     */
    public static function get_documents_most_downloaded_by_course(
        $course_code,
        $session_id = 0,
        $limit = 0
    ) {
        $courseId = api_get_course_int_id($course_code);
        $data = [];

        $TABLETRACK_DOWNLOADS = Database::get_main_table(TABLE_STATISTIC_TRACK_E_DOWNLOADS);
        $tableResourceLink = Database::get_main_table('resource_link');
        $tableResourceNode = Database::get_main_table('resource_node');
        $session_id = intval($session_id);
        $qb = self::dbalQueryBuilder()
            ->select(
                'MIN(t.resource_link_id) AS lid',
                'n.path AS npath',
                'n.title AS ntitle',
                'n.uuid AS uuid',
                'n.id AS nid',
                'COUNT(t.down_id) AS count_down'
            )
            ->from($TABLETRACK_DOWNLOADS, 't')
            ->innerJoin('t', $tableResourceLink, 'l', 't.resource_link_id = l.id')
            ->innerJoin('l', $tableResourceNode, 'n', 'l.resource_node_id = n.id')
            ->where('l.c_id = :courseId')
            ->setParameter('courseId', (int) $courseId);
        if (!empty($session_id)) {
            $qb->andWhere('l.session_id = :sessionId')
                ->setParameter('sessionId', $session_id);
        }
        // Documents downloaded as often come in the order of their first link: the database does not decide it.
        $qb->groupBy('n.id')->orderBy('count_down', 'DESC')->addOrderBy('MIN(t.resource_link_id)', 'ASC');
        // A limit of 0 (the default) means "without limit".
        if ((int) $limit > 0) {
            $qb->setMaxResults((int) $limit);
        }
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $data[] = self::withNumericKeys($row);
        }

        return $data;
    }

    /**
     * get links most visited by course.
     *
     * @param      string     Course code
     * @param    int        Session id (optional),
     * if param $session_id is null(default) it'll
     * return results including sessions, 0 = session is not filtered
     *
     * @return array links most visited
     */
    public static function get_links_most_visited_by_course($course_code, $session_id = null)
    {
        $course_code = Database::escape_string($course_code);
        $course_info = api_get_course_info($course_code);

        // Safety check: if course info is not available, return empty result.
        if (empty($course_info) || empty($course_info['real_id'])) {
            return [];
        }

        $courseId = (int) $course_info['real_id'];
        $data = [];
        $TABLETRACK_LINKS = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LINKS);
        $TABLECOURSE_LINKS = Database::get_course_table(TABLE_LINK);

        $qb = self::dbalQueryBuilder()
            ->select(
                'cl.title',
                'cl.url',
                'COUNT(DISTINCT sl.links_user_id)',
                'COUNT(cl.title) AS count_visits'
            )
            ->from($TABLETRACK_LINKS, 'sl')
            ->innerJoin('sl', $TABLECOURSE_LINKS, 'cl', 'sl.links_link_id = cl.iid')
            ->where('sl.c_id = :courseId')
            ->setParameter('courseId', $courseId);
        if (isset($session_id)) {
            $qb->andWhere('sl.session_id = :sessionId')
                ->setParameter('sessionId', (int) $session_id);
        }
        $qb->groupBy('cl.title', 'cl.url')
            ->orderBy('count_visits', 'DESC')
            ->setMaxResults(3);
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $data[] = self::withNumericKeys($row);
        }

        return $data;
    }

    /**
     * Shows the user progress (when clicking in the Progress tab).
     *
     * @param int    $user_id
     * @param int    $session_id
     * @param string $extra_params
     * @param bool   $show_courses
     * @param bool   $showAllSessions
     * @param bool   $returnArray
     *
     * @return string|array
     * @throws \Doctrine\DBAL\Exception
     * @throws Exception
     */
    public static function show_user_progress(
        $user_id,
        $session_id = 0,
        $extra_params = '',
        $show_courses = true,
        $showAllSessions = true,
        $returnArray = false,
        $showGraph = true
    ) {
        $tbl_course = Database::get_main_table(TABLE_MAIN_COURSE);
        $tbl_session = Database::get_main_table(TABLE_MAIN_SESSION);
        $tbl_course_user = Database::get_main_table(TABLE_MAIN_COURSE_USER);
        $tbl_access_rel_course = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_COURSE);
        $tbl_session_course_user = Database::get_main_table(TABLE_MAIN_SESSION_COURSE_USER);
        $tbl_access_rel_session = Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_SESSION);

        // Default tracking columns for session course list
        $trackingColumns = [
            'course_session' => [
                'course_title' => true,
                'published_exercises' => true,
                'new_exercises' => true,
                'my_average' => true,
                'average_exercise_result' => true,
                'time_spent' => true,
                'lp_progress' => true,
                'score' => true,
                'best_score' => true,
                'last_connection' => true,
                'details' => true,
            ],
        ];

        // Optional config from platform setting (must be an array)
        $trackingColumnsConfig = api_get_setting('session.tracking_columns', true);
        if (is_array($trackingColumnsConfig) && !empty($trackingColumnsConfig)) {
            $trackingColumns = $trackingColumnsConfig;
        }

        // Safe shortcut for course_session columns
        $courseSessionColumns = [];
        if (isset($trackingColumns['course_session']) && is_array($trackingColumns['course_session'])) {
            $courseSessionColumns = $trackingColumns['course_session'];
        }

        $showDeletedExercises = 'true' === api_get_setting('exercise.tracking_my_progress_show_deleted_exercises');
        $user_id = (int) $user_id;
        $session_id = (int) $session_id;
        $urlId = -1;

        $accessUrlUtil = Container::getAccessUrlUtil();
        $isMultipleUrl = $accessUrlUtil->isMultiple();
        if ($isMultipleUrl) {
            $urlId = $accessUrlUtil->getCurrent()->getId();
        }

        $courseQb = self::dbalQueryBuilder()
            ->select('c.id', 'c.code', 'title')
            ->from($tbl_course_user, 'cu')
            ->innerJoin('cu', $tbl_course, 'c', 'cu.c_id = c.id')
            ->where('cu.user_id = :userId')
            ->andWhere('relation_type <> :hrRelation')
            ->setParameter('userId', $user_id)
            ->setParameter('hrRelation', COURSE_RELATION_TYPE_RRHH)
            ->orderBy('title');
        if ($isMultipleUrl) {
            $courseQb->innerJoin('c', $tbl_access_rel_course, 'a', 'a.c_id = c.id')
                ->andWhere('access_url_id = :urlId')
                ->setParameter('urlId', $urlId);
        }

        $courses = $course_in_session = $temp_course_in_session = [];
        $courseIdList = [];
        foreach ($courseQb->executeQuery()->fetchAllAssociative() as $row) {
            $courses[$row['id']] = $row['title'];
            $courseIdList[] = $row['id'];
        }

        // Get the list of sessions where the user is subscribed as student
        $sessionQb = self::dbalQueryBuilder()
            ->select('DISTINCT c.code', 's.id as session_id', 's.title')
            ->from($tbl_session_course_user, 'cu');
        if ($isMultipleUrl) {
            $sessionQb->innerJoin('cu', $tbl_access_rel_session, 'a', 'a.session_id = cu.session_id')
                ->innerJoin('a', $tbl_session, 's', 's.id = a.session_id');
        } else {
            $sessionQb->innerJoin('cu', $tbl_session, 's', 's.id = cu.session_id');
        }
        $sessionQb->innerJoin('cu', $tbl_course, 'c', 'c.id = cu.c_id');

        if (SessionManager::orderCourseIsEnabled() && !empty($session_id)) {
            $tableSessionRelCourse = Database::get_main_table(TABLE_MAIN_SESSION_COURSE);
            $sessionQb->innerJoin(
                'cu',
                $tableSessionRelCourse,
                'src',
                'cu.c_id = src.c_id AND src.session_id = :orderSessionId'
            )
                ->setParameter('orderSessionId', $session_id)
                ->orderBy('s.id')
                ->addOrderBy('src.position');
        } else {
            $sessionQb->orderBy('title');
        }

        $sessionQb->where('cu.user_id = :userId')->setParameter('userId', $user_id);
        if ($isMultipleUrl) {
            $sessionQb->andWhere('access_url_id = :urlId')->setParameter('urlId', $urlId);
        }
        if (!empty($session_id)) {
            $sessionQb->andWhere('s.id = :sessionId')->setParameter('sessionId', $session_id);
        }

        $simple_session_array = [];
        foreach ($sessionQb->executeQuery()->fetchAllAssociative() as $row) {
            $course_info = api_get_course_info($row['code']);
            $temp_course_in_session[$row['session_id']]['course_list'][$course_info['real_id']] = $course_info;
            $temp_course_in_session[$row['session_id']]['title'] = $row['title'];
            $simple_session_array[$row['session_id']] = $row['title'];
        }

        foreach ($simple_session_array as $my_session_id => $session_title) {
            $course_list = $temp_course_in_session[$my_session_id]['course_list'];
            $my_course_data = [];
            foreach ($course_list as $courseId => $course_data) {
                $my_course_data[$courseId] = $course_data['title'];
            }

            if (empty($session_id)) {
                $my_course_data = utf8_sort($my_course_data);
            }

            $final_course_data = [];
            foreach ($my_course_data as $course_id => $value) {
                if (isset($course_list[$course_id])) {
                    $final_course_data[$course_id] = $course_list[$course_id];
                }
            }
            $course_in_session[$my_session_id]['course_list'] = $final_course_data;
            $course_in_session[$my_session_id]['title'] = $session_title;
        }

        if ($returnArray) {
            $course_in_session[0] = $courseIdList;

            return $course_in_session;
        }

        $html = '';

        // ---------------------------------------------------------------------
        // Course list ("My courses")
        // ---------------------------------------------------------------------
        if ($show_courses) {
            if (!empty($courses)) {
                $html .= Display::page_subheader(
                    Display::getMdiIcon(
                        'book-open-page-variant',
                        'ch-tool-icon',
                        null,
                        ICON_SIZE_SMALL,
                        get_lang('My courses')
                    ).' '.get_lang('My courses')
                );

                $columns = [
                    'course_title' => get_lang('Course'),
                    'time_spent' => get_lang('Time spent in the course'),
                    'progress' => get_lang('Progress'),
                    'best_score_in_lp' => get_lang('Best score in learning path'),
                    'best_score_not_in_lp' => get_lang('Best score not in learning path'),
                    'latest_login' => get_lang('Latest login'),
                    'details' => get_lang('Details'),
                ];

                // Optional per-column visibility config for "My courses"
                $availableColumns = [];
                if (isset($trackingColumns['my_progress_courses']) && is_array($trackingColumns['my_progress_courses'])) {
                    $availableColumns = $trackingColumns['my_progress_courses'];
                }

                $html .= '<div class="table-responsive">';
                $html .= '<table class="table table-striped table-hover">';
                $html .= '<thead><tr>';
                foreach ($columns as $columnKey => $name) {
                    if (!empty($availableColumns)) {
                        if (isset($availableColumns[$columnKey]) && false == $availableColumns[$columnKey]) {
                            continue;
                        }
                    }
                    $html .= Display::tag('th', $name);
                }
                $html .= '</tr></thead><tbody>';

                foreach ($courses as $courseId => $course_title) {
                    $course = api_get_course_entity($courseId);
                    if (null === $course) {
                        continue;
                    }

                    $courseCode = $course->getCode();

                    $total_time_login = self::get_time_spent_on_the_course(
                        $user_id,
                        $courseId
                    );
                    $time = api_time_to_hms($total_time_login);
                    $progress = self::get_avg_student_progress(
                        $user_id,
                        $course
                    );
                    $bestScore = self::get_avg_student_score(
                        $user_id,
                        $course,
                        [],
                        null,
                        false,
                        false,
                        true
                    );

                    $qb = Container::getQuizRepository()->findAllByCourse(
                        $course,
                        null,
                        null,
                        1,
                        false,
                        null,
                        $showDeletedExercises
                    );
                    /** @var CQuiz[] $exercises */
                    $exercises = $qb->getQuery()->getResult();

                    $bestScoreAverageNotInLP = 0;
                    if (!empty($exercises)) {
                        foreach ($exercises as $exerciseData) {
                            $results = Event::get_best_exercise_results_by_user(
                                $exerciseData->getIid(),
                                $courseId,
                                0,
                                $user_id
                            );
                            $best = 0;
                            if (!empty($results)) {
                                foreach ($results as $result) {
                                    if (!empty($result['max_score'])) {
                                        $score = $result['score'] / $result['max_score'];
                                        if ($score > $best) {
                                            $best = $score;
                                        }
                                    }
                                }
                            }
                            $bestScoreAverageNotInLP += $best;
                        }
                        $bestScoreAverageNotInLP = round($bestScoreAverageNotInLP / count($exercises) * 100, 2);
                    }

                    $last_connection = self::get_last_connection_date_on_the_course(
                        $user_id,
                        ['real_id' => $courseId]
                    );

                    if (is_null($progress) || empty($progress)) {
                        $progress = '0%';
                    } else {
                        $progress = $progress.'%';
                    }

                    if (isset($_GET['course']) &&
                        $courseCode == $_GET['course'] &&
                        empty($_GET['session_id'])
                    ) {
                        $html .= '<tr class="row_odd" style="background-color:#FBF09D">';
                    } else {
                        $html .= '<tr class="row_even">';
                    }

                    $url = api_get_course_url($courseId, $session_id);
                    $course_url = Display::url($course_title, $url, ['target' => SESSION_LINK_TARGET]);

                    if (empty($bestScore)) {
                        $bestScoreResult = '-';
                    } else {
                        $bestScoreResult = $bestScore.'%';
                    }
                    if (empty($bestScoreAverageNotInLP)) {
                        $bestScoreNotInLP = '-';
                    } else {
                        $bestScoreNotInLP = $bestScoreAverageNotInLP.'%';
                    }

                    $detailsLink = '';
                    if (isset($_GET['course']) &&
                        $courseCode == $_GET['course'] &&
                        empty($_GET['session_id'])
                    ) {
                        $detailsLink .= '<a href="#course_session_header">';
                        $detailsLink .= Display::getMdiIcon(
                            'fast-forward-outline',
                            'ch-tool-icon',
                            null,
                            ICON_SIZE_SMALL,
                            get_lang('Details')
                        );
                        $detailsLink .= '</a>';
                    } else {
                        $detailsLink .= '<a href="'.api_get_self().'?course='.$courseCode.$extra_params.'#course_session_header">';
                        $detailsLink .= Display::getMdiIcon(
                            'fast-forward-outline',
                            'ch-tool-icon',
                            null,
                            ICON_SIZE_SMALL,
                            get_lang('Details')
                        );
                        $detailsLink .= '</a>';
                    }

                    $result = [
                        'course_title' => $course_url,
                        'time_spent' => $time,
                        'progress' => $progress,
                        'best_score_in_lp' => $bestScoreResult,
                        'best_score_not_in_lp' => $bestScoreNotInLP,
                        'latest_login' => $last_connection,
                        'details' => $detailsLink,
                    ];

                    foreach ($result as $columnKey => $data) {
                        if (!empty($availableColumns)) {
                            if (isset($availableColumns[$columnKey]) && false == $availableColumns[$columnKey]) {
                                continue;
                            }
                        }
                        $html .= '<td>'.$data.'</td>';
                    }

                    $html .= '</tr>';
                }
                $html .= '</tbody></table>';
                $html .= '</div>';
            }
        }

        // ---------------------------------------------------------------------
        // Session list
        // ---------------------------------------------------------------------
        if (!empty($course_in_session)) {
            $main_session_graph = '';
            // Load graphics only when calling to a specific session
            $all_exercise_graph_name_list = [];
            $my_results = [];
            $all_exercise_graph_list = [];
            $all_exercise_start_time = [];

            foreach ($course_in_session as $my_session_id => $session_data) {
                $course_list = $session_data['course_list'];
                $user_count = count(SessionManager::get_users_by_session($my_session_id));
                $exercise_graph_name_list = [];
                $exercise_graph_list = [];

                foreach ($course_list as $course_data) {
                    $course = api_get_course_entity($course_data['real_id']);
                    if (null === $course) {
                        continue;
                    }

                    $courseId = $course->getId();

                    $qb = Container::getQuizRepository()->findAllByCourse($course, null, null, 1, false);
                    /** @var CQuiz[] $exercises */
                    $exercises = $qb->getQuery()->getResult();
                    $countExercises = count($exercises);

                    foreach ($exercises as $exercise_data) {
                        $disabled = $exercise_data->getResultsDisabled();
                        $exerciseId = $exercise_data->getIid();
                        if (0 == $disabled || 2 == $disabled) {
                            $best_average = (int)
                            ExerciseLib::get_best_average_score_by_exercise(
                                $exerciseId,
                                $courseId,
                                $my_session_id,
                                $user_count
                            )
                            ;

                            $exercise_graph_list[] = $best_average;
                            $all_exercise_graph_list[] = $best_average;

                            $user_result_data = ExerciseLib::get_best_attempt_by_user(
                                api_get_user_id(),
                                $exerciseId,
                                $courseId,
                                $my_session_id
                            );

                            $score = 0;
                            if (!empty($user_result_data['max_score']) && 0 != intval($user_result_data['max_score'])) {
                                $score = intval($user_result_data['score'] / $user_result_data['max_score'] * 100);
                            }

                            $start = $exercise_data->getStartTime() ? $exercise_data->getStartTime()->getTimestamp() : null;
                            $time = null !== $start ? $start : 0;
                            $all_exercise_start_time[] = $time;
                            $my_results[] = $score;
                            $exerciseTitle = $exercise_data->getTitle();
                            if ($countExercises <= 10) {
                                $title = cut($course_data['title'], 30)." \n ".cut($exerciseTitle, 30);
                                $exercise_graph_name_list[] = $title;
                                $all_exercise_graph_name_list[] = $title;
                            } else {
                                // If there are more than 10 results, space becomes limited, so only show exercise title
                                $title = cut($exerciseTitle, 30);
                                $exercise_graph_name_list[] = $title;
                                $all_exercise_graph_name_list[] = $title;
                            }
                        }
                    }
                }
            }

            // Complete graph
            if (!empty($my_results) && !empty($all_exercise_graph_list)) {
                asort($all_exercise_start_time);

                // Fix exams order
                $final_all_exercise_graph_name_list = [];
                $my_results_final = [];
                $final_all_exercise_graph_list = [];

                foreach ($all_exercise_start_time as $key => $time) {
                    $label_time = '';
                    if (!empty($time)) {
                        $label_time = date('d-m-y', $time);
                    }
                    $final_all_exercise_graph_name_list[] = $all_exercise_graph_name_list[$key].' '.$label_time;
                    $my_results_final[] = $my_results[$key];
                    $final_all_exercise_graph_list[] = $all_exercise_graph_list[$key];
                }

                if ($showGraph) {
                    $main_session_graph = self::generate_session_exercise_graph(
                        $final_all_exercise_graph_name_list,
                        $my_results_final,
                        $final_all_exercise_graph_list
                    );
                }
            }

            $sessionIcon = Display::getMdiIcon(
                'google-classroom',
                'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                get_lang('Course sessions')
            );

            $anchor = Display::url('', '', ['name' => 'course_session_header']);
            $html .= $anchor.Display::page_subheader(
                    $sessionIcon.' '.get_lang('Course sessions')
                );

            $html .= '<div class="table-responsive">';
            $html .= '<table class="table table-striped table-hover">';
            $html .= '<thead>';
            $html .= '<tr>
              '.Display::tag('th', get_lang('Session'), ['width' => '300px']).'
              '.Display::tag('th', get_lang('Tests available'), ['width' => '300px']).'
              '.Display::tag('th', get_lang('New tests')).'
              '.Display::tag('th', get_lang('Average test result')).'
              '.Display::tag('th', get_lang('Details')).'
              </tr>';
            $html .= '</thead>';
            $html .= '<tbody>';

            // Session entity reused for statistics
            $session = api_get_session_entity($my_session_id);

            foreach ($course_in_session as $my_session_id => $session_data) {
                $course_list = $session_data['course_list'];
                $session_title = $session_data['title'];

                if (false == $showAllSessions) {
                    if (!empty($session_id) && $session_id != $my_session_id) {
                        continue;
                    }
                }

                $all_exercises = 0;
                $all_unanswered_exercises_by_user = 0;
                $all_average = 0;
                $stats_array = [];

                foreach ($course_list as $course_data) {
                    $courseId = $course_data['real_id'];
                    $course = api_get_course_entity($courseId);
                    if (null === $course) {
                        continue;
                    }

                    $sessionEntity = api_get_session_entity($my_session_id);

                    $qb = Container::getQuizRepository()->findAllByCourse(
                        $course,
                        $sessionEntity,
                        null,
                        2,
                        true,
                        null,
                        $showDeletedExercises
                    );
                    /** @var CQuiz[] $exercises */
                    $exercises = $qb->getQuery()->getResult();
                    $count_exercises = count($exercises);

                    // Count of user results
                    $done_exercises = null;
                    $answered_exercises = 0;
                    if (!empty($exercises)) {
                        foreach ($exercises as $exercise_item) {
                            $attempts = Event::count_exercise_attempts_by_user(
                                api_get_user_id(),
                                $exercise_item->getIid(),
                                $courseId,
                                $my_session_id
                            );
                            if ($attempts > 1) {
                                $answered_exercises++;
                            }
                        }
                    }

                    // Average
                    $average = ExerciseLib::get_average_score_by_course(
                        $courseId,
                        $my_session_id
                    );
                    $all_exercises += $count_exercises;
                    $all_unanswered_exercises_by_user += $count_exercises - $answered_exercises;
                    $all_average += $average;
                }

                if (!empty($course_list)) {
                    $all_average = $all_average / count($course_list);
                }

                if (isset($_GET['session_id']) && $my_session_id == (int) $_GET['session_id']) {
                    $html .= '<tr style="background-color:#FBF09D">';
                } else {
                    $html .= '<tr>';
                }

                $url = api_get_path(WEB_CODE_PATH)."session/index.php?session_id={$my_session_id}";

                $html .= Display::tag('td', Display::url($session_title, $url, ['target' => SESSION_LINK_TARGET]));
                $html .= Display::tag('td', $all_exercises);
                $html .= Display::tag('td', $all_unanswered_exercises_by_user);
                $html .= Display::tag('td', ExerciseLib::convert_to_percentage($all_average));

                $icon = Display::url(
                    Display::getMdiIcon(
                        'fast-forward-outline',
                        'ch-tool-icon',
                        null,
                        ICON_SIZE_SMALL,
                        get_lang('Details')
                    ),
                    api_get_self().'?session_id='.$my_session_id.'#course_session_list'
                );

                $html .= Display::tag('td', $icon);
                $html .= '</tr>';
            }
            $html .= '</tbody>';
            $html .= '</table></div><br />';
            if ($showGraph) {
                $html .= Display::div(
                    $main_session_graph,
                    [
                        'id' => 'session_graph',
                        'class' => 'chart-session',
                        'style' => 'position:relative; text-align: center;',
                    ]
                );
            }

            // -----------------------------------------------------------------
            // Checking selected session: course list inside a session
            // -----------------------------------------------------------------
            if (isset($_GET['session_id'])) {
                $session_id_from_get = (int) $_GET['session_id'];
                if (isset($course_in_session[$session_id_from_get])) {
                    $session_data = $course_in_session[$session_id_from_get];
                    $course_list = $session_data['course_list'];

                    $html .= '<a name= "course_session_list"></a>';
                    $html .= Display::tag('h3', $session_data['title'].' - '.get_lang('Course list'));

                    $html .= '<div class="table-responsive">';
                    $html .= '<table class="table table-hover table-striped">';

                    $columnHeaders = [
                        'course_title' => [
                            get_lang('Course'),
                            ['width' => '300px'],
                        ],
                        'published_exercises' => [
                            get_lang('Tests available'),
                        ],
                        'new_exercises' => [
                            get_lang('New tests'),
                        ],
                        'my_average' => [
                            get_lang('My average'),
                        ],
                        'average_exercise_result' => [
                            get_lang('Average test result'),
                        ],
                        'time_spent' => [
                            get_lang('Time spent in the course'),
                        ],
                        'lp_progress' => [
                            get_lang('Learning path progress'),
                        ],
                        'score' => [
                            get_lang('Score').
                            Display::getMdiIcon(
                                ActionIcon::INFORMATION,
                                'ch-tool-icon',
                                null,
                                ICON_SIZE_SMALL,
                                get_lang('Average of tests in Learning Paths')
                            ),
                        ],
                        'best_score' => [
                            get_lang('Best score'),
                        ],
                        'last_connection' => [
                            get_lang('Latest login'),
                        ],
                        'details' => [
                            get_lang('Details'),
                        ],
                    ];

                    $html .= '<thead><tr>';
                    foreach ($columnHeaders as $key => $columnSetting) {
                        // Apply visibility config for course_session columns
                        if (!empty($courseSessionColumns)) {
                            if (!array_key_exists($key, $courseSessionColumns)
                                || !$courseSessionColumns[$key]
                            ) {
                                continue;
                            }
                        }

                        $settings = isset($columnSetting[1]) ? $columnSetting[1] : [];
                        $html .= Display::tag(
                            'th',
                            $columnSetting[0],
                            $settings
                        );
                    }

                    $html .= '</tr>
                    </thead>
                    <tbody>';

                    foreach ($course_list as $course_data) {
                        $course_code = $course_data['code'];
                        $course_title = $course_data['title'];
                        $courseId = $course_data['real_id'];
                        $course = api_get_course_entity($courseId);
                        if (null === $course) {
                            continue;
                        }

                        $sessionEntity = api_get_session_entity($session_id_from_get);

                        $qb = Container::getQuizRepository()->findAllByCourse($course, $sessionEntity, null, 2);
                        /** @var CQuiz[] $exercises */
                        $exercises = $qb->getQuery()->getResult();

                        $count_exercises = 0;
                        if (!empty($exercises)) {
                            $count_exercises = count($exercises);
                        }

                        $answered_exercises = 0;
                        foreach ($exercises as $exercise_item) {
                            $attempts = Event::count_exercise_attempts_by_user(
                                api_get_user_id(),
                                $exercise_item->getIid(),
                                $courseId,
                                $session_id_from_get
                            );
                            if ($attempts > 1) {
                                $answered_exercises++;
                            }
                        }

                        $unanswered_exercises = $count_exercises - $answered_exercises;

                        // Average
                        $average = ExerciseLib::get_average_score_by_course(
                            $courseId,
                            $session_id_from_get
                        );
                        $my_average = ExerciseLib::get_average_score_by_course_by_user(
                            api_get_user_id(),
                            $courseId,
                            $session_id_from_get
                        );

                        $bestScore = self::get_avg_student_score(
                            $user_id,
                            $course,
                            [],
                            $sessionEntity,
                            false,
                            false,
                            true
                        );

                        $stats_array[$course_code] = [
                            'exercises' => $count_exercises,
                            'unanswered_exercises_by_user' => $unanswered_exercises,
                            'done_exercises' => $done_exercises,
                            'average' => $average,
                            'my_average' => $my_average,
                            'best_score' => $bestScore,
                        ];

                        $last_connection = self::get_last_connection_date_on_the_course(
                            $user_id,
                            $course_data,
                            $session_id_from_get
                        );

                        $progress = self::get_avg_student_progress(
                            $user_id,
                            $course,
                            [],
                            $sessionEntity
                        );

                        $total_time_login = self::get_time_spent_on_the_course(
                            $user_id,
                            $courseId,
                            $session_id_from_get
                        );
                        $time = api_time_to_hms($total_time_login);

                        $percentage_score = self::get_avg_student_score(
                            $user_id,
                            $course,
                            [],
                            $sessionEntity
                        );
                        $courseCodeFromGet = isset($_GET['course']) ? $_GET['course'] : null;

                        if ($course_code == $courseCodeFromGet && isset($_GET['session_id']) &&
                            (int) $_GET['session_id'] == $session_id_from_get
                        ) {
                            $html .= '<tr class="row_odd" style="background-color:#FBF09D">';
                        } else {
                            $html .= '<tr class="row_even">';
                        }

                        $url = api_get_course_url($courseId, $session_id_from_get);
                        $course_url = Display::url(
                            $course_title,
                            $url,
                            ['target' => SESSION_LINK_TARGET]
                        );

                        if (is_numeric($progress)) {
                            $progress = $progress.'%';
                        } else {
                            $progress = '0%';
                        }
                        if (is_numeric($percentage_score)) {
                            $percentage_score = $percentage_score.'%';
                        } else {
                            $percentage_score = '0%';
                        }

                        if (is_numeric($stats_array[$course_code]['best_score'])) {
                            $bestScore = $stats_array[$course_code]['best_score'].'%';
                        } else {
                            $bestScore = '-';
                        }

                        if (empty($last_connection) || is_bool($last_connection)) {
                            $last_connection = '';
                        }

                        if ($course_code == $courseCodeFromGet &&
                            isset($_GET['session_id']) &&
                            (int) $_GET['session_id'] == $session_id_from_get
                        ) {
                            $details = Display::url(
                                Display::getMdiIcon(
                                    'fast-forward-outline',
                                    'ch-tool-icon',
                                    null,
                                    ICON_SIZE_SMALL,
                                    get_lang('Details')
                                ),
                                '#course_session_data'
                            );
                        } else {
                            $detailsUrl = api_get_self().
                                '?course='.$course_code.'&session_id='.$session_id_from_get.$extra_params.'#course_session_data';
                            $details = Display::url(
                                Display::getMdiIcon(
                                    'fast-forward-outline',
                                    'ch-tool-icon',
                                    null,
                                    ICON_SIZE_SMALL,
                                    get_lang('Details')
                                ),
                                $detailsUrl
                            );
                        }

                        $data = [
                            'course_title' => $course_url,
                            'published_exercises' => $stats_array[$course_code]['exercises'],
                            'new_exercises' => $stats_array[$course_code]['unanswered_exercises_by_user'],
                            'my_average' => ExerciseLib::convert_to_percentage($stats_array[$course_code]['my_average']),
                            'average_exercise_result' => 0 == $stats_array[$course_code]['average']
                                ? '-'
                                : '('.ExerciseLib::convert_to_percentage($stats_array[$course_code]['average']).')',
                            'time_spent' => $time,
                            'lp_progress' => $progress,
                            'score' => $percentage_score,
                            'best_score' => $bestScore,
                            'last_connection' => $last_connection,
                            'details' => $details,
                        ];

                        foreach ($data as $key => $value) {
                            // Apply course_session visibility config if available
                            if (!empty($courseSessionColumns)) {
                                if (!array_key_exists($key, $courseSessionColumns)
                                    || !$courseSessionColumns[$key]
                                ) {
                                    continue;
                                }
                            }

                            $html .= Display::tag('td', $value);
                        }

                        $html .= '</tr>';
                    }

                    $html .= '</tbody></table></div>';
                }
            }
        }

        $pluginCalendar = 'true' === api_get_plugin_setting('learning_calendar', 'enabled');
        if ($pluginCalendar) {
            $course_in_session[0] = $courseIdList;
            $plugin = LearningCalendarPlugin::create();
            $html .= $plugin->getUserStatsPanel($user_id, $course_in_session);
        }

        return $html;
    }

    private static function getQuizResultsForMyProgress(QueryBuilder $qb, bool $includeDeleted): array
    {
        if (false === $includeDeleted) {
            return $qb->getQuery()->getResult();
        }

        $entityManager = Database::getManager();
        $filters = $entityManager->getFilters();
        $wasSoftDeleteableEnabled = $filters->isEnabled('softdeleteable');

        if ($wasSoftDeleteableEnabled) {
            $filters->disable('softdeleteable');
        }

        try {
            return $qb->getQuery()->getResult();
        } finally {
            if ($wasSoftDeleteableEnabled) {
                $filters->enable('softdeleteable');
            }
        }
    }

    private static function isDeletedQuizForMyProgress(CQuiz $exercise, int $courseId, int $sessionId): bool
    {
        $resourceNode = $exercise->getResourceNode();

        if (null === $resourceNode) {
            return false;
        }

        foreach ($resourceNode->getResourceLinks() as $resourceLink) {
            $linkCourse = $resourceLink->getCourse();

            if (null === $linkCourse || $courseId !== (int) $linkCourse->getId()) {
                continue;
            }

            $linkSession = $resourceLink->getSession();
            $linkSessionId = null === $linkSession ? 0 : (int) $linkSession->getId();

            if ($sessionId !== $linkSessionId) {
                continue;
            }

            return null !== $resourceLink->getDeletedAt()
                || null !== $resourceLink->getEndVisibilityAt();
        }

        return false;
    }

    /**
     * Shows the user detail progress (when clicking in the details link).
     *
     * @param int  $userId
     * @param int  $courseId
     * @param int  $sessionId
     * @param bool $showDiagram
     *
     * @return string html code
     */
    public static function show_course_detail($userId, $courseId, $sessionId = 0, $showDiagram = false)
    {
        $html = '';
        $courseId = (int) $courseId;

        if (empty($courseId)) {
            return '';
        }

        $userId = (int) $userId;
        $sessionId = (int) $sessionId;
        $course = api_get_course_entity($courseId);
        if (null === $course) {
            return '';
        }

        $showDeletedExercises = 'true' === api_get_setting('exercise.tracking_my_progress_show_deleted_exercises');
        $courseCode = $course->getCode();

        $html .= '<a name="course_session_data"></a>';
        $html .= Display::page_subheader($course->getTitle());

        if ($showDiagram && !empty($sessionId)) {
            $visibility = api_get_session_visibility($sessionId);
            if (SESSION_AVAILABLE === $visibility) {
                $html .= Display::page_subheader2($course->getTitle());
            }
        }

        $html .= '<div class="table-responsive">';
        $html .= '<table class="table table-striped table-hover">';

        // Course details (per exercise)
        $html .= '
        <thead>
        <tr>
        <th>'.get_lang('Tests').'</th>
        <th>'.get_lang('Attempts').'</th>
        <th>'.get_lang('Best attempt').'</th>
        <th>'.get_lang('Ranking').'</th>
        <th>'.get_lang('Best result in course').'</th>
        <th>'.get_lang('Statistics').' '
            .Display::getMdiIcon(
                ActionIcon::INFORMATION,
                'ch-tool-icon',
                null,
                ICON_SIZE_SMALL,
                get_lang('In case of multiple attempts, only shows the best result of each learner')
            ).
            '</th>
        </tr>
        </thead>
        <tbody>';

        $session = null;
        if (empty($sessionId)) {
            $user_list = CourseManager::get_user_list_from_course_code(
                $courseCode,
                $sessionId,
                null,
                null,
                STUDENT
            );
        } else {
            $session = api_get_session_entity($sessionId);
            $user_list = CourseManager::get_user_list_from_course_code(
                $courseCode,
                $sessionId,
                null,
                null,
                0
            );
        }

        $qb = Container::getQuizRepository()->findAllByCourse(
            $course,
            $session,
            null,
            2,
            false,
            null,
            $showDeletedExercises
        );

        /** @var CQuiz[] $exercises */
        $exercises = self::getQuizResultsForMyProgress($qb, $showDeletedExercises);

        $to_graph_exercise_result = [];
        if (!empty($exercises)) {
            $weighting = $exe_id = 0;
            foreach ($exercises as $exercise) {
                $exerciseId = $exercise->getIid();

                // Load exercise instance for visibility check
                $exercise_obj = new Exercise($courseId);
                $exercise_obj->read($exerciseId);
                $visible_return = $exercise_obj->is_visible();

                $score = $weighting = $attempts = 0;

                // Getting count of attempts by user
                $attempts = Event::count_exercise_attempts_by_user(
                    api_get_user_id(),
                    $exerciseId,
                    $courseId,
                    $sessionId
                );

                $html .= '<tr class="row_even">';
                $url = api_get_path(WEB_CODE_PATH).
                    'exercise/overview.php?cid='.$courseId.'&sid='.$sessionId.'&exerciseId='.$exerciseId;

                $isDeletedExercise = self::isDeletedQuizForMyProgress($exercise, $courseId, $sessionId);

                if ($showDeletedExercises && $isDeletedExercise) {
                    $exerciseTitle = sprintf(get_lang('%s (deleted)'), $exercise->getTitle());
                } elseif (true == $visible_return['value']) {
                    $exerciseTitle = Display::url(
                        $exercise->getTitle(),
                        $url,
                        ['target' => SESSION_LINK_TARGET]
                    );
                } else {
                    $exerciseTitle = $exercise->getTitle();
                }

                $html .= Display::tag('td', $exerciseTitle);
                $resultsDisabled = $exercise->getResultsDisabled();

                // Exercise configuration: show results or show only score
                if (0 == $resultsDisabled || 2 == $resultsDisabled) {
                    // For graphics
                    $best_exercise_stats = Event::get_best_exercise_results_by_user(
                        $exerciseId,
                        $courseId,
                        $sessionId
                    );

                    $to_graph_exercise_result[$exerciseId] = [
                        'title' => $exerciseTitle,
                        'data' => $best_exercise_stats,
                    ];

                    $latest_attempt_url = '';
                    $best_score = $position = $percentage_score_result = '-';
                    $graph = $normal_graph = null;

                    // Getting best results for the course
                    $best_score_data = ExerciseLib::get_best_attempt_in_course(
                        $exerciseId,
                        $courseId,
                        $sessionId
                    );

                    $best_score = '';
                    if (!empty($best_score_data)) {
                        $best_score = ExerciseLib::show_score(
                            $best_score_data['score'],
                            $best_score_data['max_score']
                        );
                    }

                    if ($attempts > 0) {
                        $exercise_stat = ExerciseLib::get_best_attempt_by_user(
                            api_get_user_id(),
                            $exerciseId,
                            $courseId,
                            $sessionId
                        );

                        if (!empty($exercise_stat)) {
                            // Always getting the BEST attempt for current user
                            $score = $exercise_stat['score'];
                            $weighting = $exercise_stat['max_score'];
                            $exe_id = $exercise_stat['exe_id'];

                            $latest_attempt_url .= api_get_path(WEB_CODE_PATH).
                                'exercise/result.php?id='.$exe_id.'&cid='.$courseId.'&show_headers=1&sid='.$sessionId;

                            $percentage_score_result = Display::url(
                                ExerciseLib::show_score($score, $weighting),
                                $latest_attempt_url
                            );

                            $my_score = 0;
                            if (!empty($weighting) && 0 != intval($weighting)) {
                                $my_score = $score / $weighting;
                            }

                            // Ranking among all users
                            if (is_int($user_list)) {
                                // Backwards-compatibility: convert single user id into array
                                $user_list = [$user_list];
                            }

                            $position = ExerciseLib::get_exercise_result_ranking(
                                $my_score,
                                $exe_id,
                                $exerciseId,
                                $courseId,      // IMPORTANT: pass courseId (int), not course code
                                $sessionId,
                                $user_list
                            );

                            $graph = self::generate_exercise_result_thumbnail_graph(
                                $to_graph_exercise_result[$exerciseId]
                            );
                            $normal_graph = self::generate_exercise_result_graph(
                                $to_graph_exercise_result[$exerciseId]
                            );
                        }
                    }

                    $html .= Display::div(
                        $normal_graph,
                        [
                            'id' => 'main_graph_'.$exerciseId,
                            'class' => 'dialog',
                            'style' => 'display:none',
                        ]
                    );

                    if (empty($graph)) {
                        $graph = '-';
                    } else {
                        $graph = Display::url(
                            '<img src="'.$graph.'" >',
                            $normal_graph,
                            [
                                'id' => $exerciseId,
                                'class' => 'expand-image',
                            ]
                        );
                    }

                    $html .= Display::tag('td', $attempts);
                    $html .= Display::tag('td', $percentage_score_result);
                    $html .= Display::tag('td', $position);
                    $html .= Display::tag('td', $best_score);
                    $html .= Display::tag('td', $graph);
                } else {
                    // Exercise configuration: NO results
                    $html .= Display::tag('td', $attempts);
                    $html .= Display::tag('td', '-');
                    $html .= Display::tag('td', '-');
                    $html .= Display::tag('td', '-');
                    $html .= Display::tag('td', '-');
                }

                $html .= '</tr>';
            }
        } else {
            $html .= '<tr><td colspan="5">'.get_lang('There is no test for the moment').'</td></tr>';
        }
        $html .= '</tbody></table></div>';

        // ---------------------------------------------------------------------
        // Learning paths section
        // ---------------------------------------------------------------------
        $columnHeaders = [
            'lp' => get_lang('Learning paths'),
            'time' => get_lang('Time spent'),
            'progress' => get_lang('Progress'),
            'score' => get_lang('Score'),
            'best_score' => get_lang('Best score'),
            'last_connection' => get_lang('Latest login'),
        ];

        $headers = '';
        $trackingColumns = api_get_setting('session.tracking_columns', true);

        if (is_array($trackingColumns)
            && isset($trackingColumns['my_progress_lp'])
            && is_array($trackingColumns['my_progress_lp'])
        ) {
            foreach ($columnHeaders as $key => $value) {
                if (!isset($trackingColumns['my_progress_lp'][$key]) ||
                    false == $trackingColumns['my_progress_lp'][$key]
                ) {
                    unset($columnHeaders[$key]);
                }
            }
        }

        $columnHeadersKeys = array_keys($columnHeaders);
        foreach ($columnHeaders as $columnName) {
            $headers .= Display::tag('th', $columnName);
        }

        // LP table results
        $html .= '<div class="table-responsive">';
        $html .= '<table class="table table-striped table-hover">';
        $html .= '<thead><tr>';
        $html .= $headers;
        $html .= '</tr></thead><tbody>';

        $list = new LearnpathList(
            api_get_user_id(),
            ['real_id' => $courseId],
            $sessionId,
            'resource.publishedOn',
            true,
            null,
            true
        );

        $lp_list = $list->get_flat_list();

        if (!empty($lp_list)) {
            foreach ($lp_list as $lp_id => $learnpath) {
                if (!$learnpath['lp_visibility']) {
                    continue;
                }

                $progress = self::get_avg_student_progress(
                    $userId,
                    $course,
                    [$lp_id],
                    $session
                );
                $last_connection_in_lp = self::get_last_connection_time_in_lp(
                    $userId,
                    $course->getCode(),
                    $lp_id,
                    $sessionId
                );

                $time_spent_in_lp = self::get_time_spent_in_lp(
                    $userId,
                    $course,
                    [$lp_id],
                    $sessionId
                );
                $percentage_score = self::get_avg_student_score(
                    $userId,
                    $course,
                    [$lp_id],
                    $session
                );

                $bestScore = self::get_avg_student_score(
                    $userId,
                    $course,
                    [$lp_id],
                    $session,
                    false,
                    false,
                    true
                );

                if (is_numeric($progress)) {
                    $progress = $progress.'%';
                }
                if (is_numeric($percentage_score)) {
                    $percentage_score = $percentage_score.'%';
                } else {
                    $percentage_score = '0%';
                }

                if (is_numeric($bestScore)) {
                    $bestScore = $bestScore.'%';
                } else {
                    $bestScore = '-';
                }

                $time_spent_in_lp = api_time_to_hms($time_spent_in_lp);
                $last_connection = '-';
                if (!empty($last_connection_in_lp)) {
                    $last_connection = api_convert_and_format_date(
                        $last_connection_in_lp,
                        DATE_TIME_FORMAT_LONG
                    );
                }

                $url = api_get_path(WEB_CODE_PATH).
                    'exercise/overview.php?cid='.$courseId.'&sid='.$sessionId.'&exerciseId='.$exerciseId;

                $html .= '<tr class="row_even">';

                if (in_array('lp', $columnHeadersKeys)) {
                    if (0 == $learnpath['lp_visibility']) {
                        $html .= Display::tag('td', $learnpath['lp_name']);
                    } else {
                        $html .= Display::tag(
                            'td',
                            Display::url(
                                $learnpath['lp_name'],
                                $url,
                                ['target' => SESSION_LINK_TARGET]
                            )
                        );
                    }
                }

                if (in_array('time', $columnHeadersKeys)) {
                    $html .= Display::tag('td', $time_spent_in_lp);
                }

                if (in_array('progress', $columnHeadersKeys)) {
                    $html .= Display::tag('td', $progress);
                }

                if (in_array('score', $columnHeadersKeys)) {
                    $html .= Display::tag('td', $percentage_score);
                }

                if (in_array('best_score', $columnHeadersKeys)) {
                    $html .= Display::tag('td', $bestScore);
                }

                if (in_array('last_connection', $columnHeadersKeys)) {
                    $html .= Display::tag('td', $last_connection, ['width' => '180px']);
                }

                $html .= '</tr>';
            }
        } else {
            $html .= '<tr>
                <td colspan="4" align="center">
                    '.get_lang('No learning path').'
                </td>
              </tr>';
        }

        $html .= '</tbody></table></div>';

        // User skills section for this course
        $html .= self::displayUserSkills($userId, $courseId, $sessionId);

        return $html;
    }

    /**
     * Generates an histogram.
     *
     * @param array $names      list of exercise names
     * @param array $my_results my results 0 to 100
     * @param array $average    average scores 0-100
     *
     * @return string
     */
    public static function generate_session_exercise_graph($names, $my_results, $average)
    {
        //$html = api_get_js('chartjs/Chart.js');
        $canvas = Display::tag('canvas', '', ['id' => 'session_graph_chart']);
        $html = Display::tag('div', $canvas, ['style' => 'width:100%']);
        $jsStr = " var data = {
                       labels:".json_encode($names).",
                       datasets: [
                       {
                         label: '".get_lang('My results')."',
                         backgroundColor: 'rgb(255, 99, 132)',
                         stack: 'Stack1',
                         data: ".json_encode($my_results).",
                        },
                        {
                         label: '".get_lang('Average score')."',
                         backgroundColor: 'rgb(75, 192, 192)',
                         stack: 'Stack2',
                         data: ".json_encode($average).",
                        },
                        ],
                    };
                    var ctx = document.getElementById('session_graph_chart').getContext('2d');
                    var myBarChart = new Chart(ctx, {
                    type: 'bar',
                    data: data,
                    options: {
                            title: {
                                    display: true,
                                    text: '".get_lang('Progress of own exercises results over time, against learners average')."'
                            },
                            tooltips: {
                                    mode: 'index',
                                    intersect: false
                            },
                            responsive: true,
                            scales: {
                                yAxes: [{
                                    ticks: {
                                        // Include a dollar sign in the ticks
                                        callback: function(value, index, values) {
                                            return value + '%';
                                        }
                                    }
                                }]
                            }
                    }
                });";
        $html .= Display::tag('script', $jsStr);

        return $html;
    }

    /**
     * Returns a thumbnail of the function generate_exercise_result_graph.
     *
     * @param array $attempts
     */
    public static function generate_exercise_result_thumbnail_graph($attempts)
    {
        //$exercise_title = $attempts['title'];
        $attempts = $attempts['data'];
        $my_exercise_result_array = $exercise_result = [];
        if (empty($attempts)) {
            return null;
        }

        foreach ($attempts as $attempt) {
            if (api_get_user_id() == $attempt['exe_user_id']) {
                if (0 != $attempt['max_score']) {
                    $my_exercise_result_array[] = $attempt['score'] / $attempt['max_score'];
                }
            } else {
                if (0 != $attempt['max_score']) {
                    $exercise_result[] = $attempt['score'] / $attempt['max_score'];
                }
            }
        }

        // Getting best result
        rsort($my_exercise_result_array);
        $my_exercise_result = 0;
        if (isset($my_exercise_result_array[0])) {
            $my_exercise_result = $my_exercise_result_array[0] * 100;
        }

        $max = 100;
        $pieces = 5;
        $part = round($max / $pieces);
        $x_axis = [];
        $final_array = [];
        $my_final_array = [];

        for ($i = 1; $i <= $pieces; $i++) {
            $sum = 1;
            if (1 == $i) {
                $sum = 0;
            }
            $min = ($i - 1) * $part + $sum;
            $max = ($i) * $part;
            $x_axis[] = $min." - ".$max;
            $count = 0;
            foreach ($exercise_result as $result) {
                $percentage = $result * 100;
                if ($percentage >= $min && $percentage <= $max) {
                    //echo ' is > ';
                    $count++;
                }
            }
            //echo '<br />';
            $final_array[] = $count;

            if ($my_exercise_result >= $min && $my_exercise_result <= $max) {
                $my_final_array[] = 1;
            } else {
                $my_final_array[] = 0;
            }
        }

        // Fix to remove the data of the user with my data
        for ($i = 0; $i <= count($my_final_array); $i++) {
            if (!empty($my_final_array[$i])) {
                $my_final_array[$i] = $final_array[$i] + 1; //Add my result
                $final_array[$i] = 0;
            }
        }

        // Dataset definition
        $dataSet = new pData();
        $dataSet->addPoints($final_array, 'Serie1');
        $dataSet->addPoints($my_final_array, 'Serie2');
        $dataSet->normalize(100, "%");
        if (!Container::getThemeHelper()->applyPchartPalette($dataSet)) {
            $dataSet->loadPalette(api_get_path(SYS_CODE_PATH).'palettes/pchart/default.color', true);
        }

        // Cache definition
        $cachePath = api_get_path(SYS_ARCHIVE_PATH);
        $myCache = new pCache(['CacheFolder' => substr($cachePath, 0, strlen($cachePath) - 1)]);
        $chartHash = $myCache->getHash($dataSet);
        if ($myCache->isInCache($chartHash)) {
            $imgPath = api_get_path(SYS_ARCHIVE_PATH).$chartHash;
            $myCache->saveFromCache($chartHash, $imgPath);
            $imgPath = api_get_path(WEB_ARCHIVE_PATH).$chartHash;
        } else {
            /* Create the pChart object */
            $widthSize = 80;
            $heightSize = 35;
            $fontSize = 2;

            $myPicture = new pImage($widthSize, $heightSize, $dataSet);

            /* Turn of Antialiasing */
            $myPicture->Antialias = false;

            /* Add a border to the picture */
            $myPicture->drawRectangle(
                0,
                0,
                $widthSize - 1,
                $heightSize - 1,
                ['R' => 0, 'G' => 0, 'B' => 0]
            );

            /* Set the default font */
            $myPicture->setFontProperties(
                [
                    'FontName' => api_get_path(
                            SYS_FONTS_PATH
                        ).'opensans/OpenSans-Regular.ttf',
                    'FontSize' => $fontSize,
                ]
            );

            /* Do not write the chart title */
            /* Define the chart area */
            $myPicture->setGraphArea(5, 5, $widthSize - 5, $heightSize - 5);

            /* Draw the scale */
            $scaleSettings = [
                'GridR' => 200,
                'GridG' => 200,
                'GridB' => 200,
                'DrawSubTicks' => true,
                'CycleBackground' => true,
                'Mode' => SCALE_MODE_MANUAL,
                'ManualScale' => [
                    '0' => [
                        'Min' => 0,
                        'Max' => 100,
                    ],
                ],
            ];
            $myPicture->drawScale($scaleSettings);

            /* Turn on shadow computing */
            $myPicture->setShadow(
                true,
                [
                    'X' => 1,
                    'Y' => 1,
                    'R' => 0,
                    'G' => 0,
                    'B' => 0,
                    'Alpha' => 10,
                ]
            );

            /* Draw the chart */
            $myPicture->setShadow(
                true,
                [
                    'X' => 1,
                    'Y' => 1,
                    'R' => 0,
                    'G' => 0,
                    'B' => 0,
                    'Alpha' => 10,
                ]
            );
            $settings = [
                'DisplayValues' => true,
                'DisplaySize' => $fontSize,
                'DisplayR' => 0,
                'DisplayG' => 0,
                'DisplayB' => 0,
                'DisplayOrientation' => ORIENTATION_HORIZONTAL,
                'Gradient' => false,
                'Surrounding' => 5,
                'InnerSurrounding' => 5,
            ];
            $myPicture->drawStackedBarChart($settings);

            /* Save and write in cache */
            $myCache->writeToCache($chartHash, $myPicture);
            $imgPath = api_get_path(SYS_ARCHIVE_PATH).$chartHash;
            $myCache->saveFromCache($chartHash, $imgPath);
            $imgPath = api_get_path(WEB_ARCHIVE_PATH).$chartHash;
        }

        return $imgPath;
    }

    /**
     * Generates a big graph with the number of best results.
     *
     * @param	array
     */
    public static function generate_exercise_result_graph($attempts)
    {
        $exercise_title = strip_tags($attempts['title']);
        $attempts = $attempts['data'];
        $my_exercise_result_array = $exercise_result = [];
        if (empty($attempts)) {
            return null;
        }
        foreach ($attempts as $attempt) {
            if (api_get_user_id() == $attempt['exe_user_id']) {
                if (0 != $attempt['max_score']) {
                    $my_exercise_result_array[] = $attempt['score'] / $attempt['max_score'];
                }
            } else {
                if (0 != $attempt['max_score']) {
                    $exercise_result[] = $attempt['score'] / $attempt['max_score'];
                }
            }
        }

        //Getting best result
        rsort($my_exercise_result_array);
        $my_exercise_result = 0;
        if (isset($my_exercise_result_array[0])) {
            $my_exercise_result = $my_exercise_result_array[0] * 100;
        }

        $max = 100;
        $pieces = 5;
        $part = round($max / $pieces);
        $x_axis = [];
        $final_array = [];
        $my_final_array = [];

        for ($i = 1; $i <= $pieces; $i++) {
            $sum = 1;
            if (1 == $i) {
                $sum = 0;
            }
            $min = ($i - 1) * $part + $sum;
            $max = ($i) * $part;
            $x_axis[] = $min." - ".$max;
            $count = 0;
            foreach ($exercise_result as $result) {
                $percentage = $result * 100;
                if ($percentage >= $min && $percentage <= $max) {
                    $count++;
                }
            }
            $final_array[] = $count;

            if ($my_exercise_result >= $min && $my_exercise_result <= $max) {
                $my_final_array[] = 1;
            } else {
                $my_final_array[] = 0;
            }
        }

        //Fix to remove the data of the user with my data

        for ($i = 0; $i <= count($my_final_array); $i++) {
            if (!empty($my_final_array[$i])) {
                $my_final_array[$i] = $final_array[$i] + 1; //Add my result
                $final_array[$i] = 0;
            }
        }

        // Dataset definition
        $dataSet = new pData();
        $dataSet->addPoints($final_array, 'Serie1');
        $dataSet->addPoints($my_final_array, 'Serie2');
        $dataSet->addPoints($x_axis, 'Serie3');

        $dataSet->setSerieDescription('Serie1', get_lang('Score'));
        $dataSet->setSerieDescription('Serie2', get_lang('My results'));
        $dataSet->setAbscissa('Serie3');

        $dataSet->setXAxisName(get_lang('Score'));
        $dataSet->normalize(100, "%");

        if (!Container::getThemeHelper()->applyPchartPalette($dataSet)) {
            $dataSet->loadPalette(api_get_path(SYS_CODE_PATH).'palettes/pchart/default.color', true);
        }

        // Cache definition
        $cachePath = api_get_path(SYS_ARCHIVE_PATH);
        $myCache = new pCache(['CacheFolder' => substr($cachePath, 0, strlen($cachePath) - 1)]);
        $chartHash = $myCache->getHash($dataSet);

        if ($myCache->isInCache($chartHash)) {
            $imgPath = api_get_path(SYS_ARCHIVE_PATH).$chartHash;
            $myCache->saveFromCache($chartHash, $imgPath);
            $imgPath = api_get_path(WEB_ARCHIVE_PATH).$chartHash;
        } else {
            /* Create the pChart object */
            $widthSize = 480;
            $heightSize = 250;
            $fontSize = 8;
            $myPicture = new pImage($widthSize, $heightSize, $dataSet);

            /* Turn of Antialiasing */
            $myPicture->Antialias = false;

            /* Add a border to the picture */
            $myPicture->drawRectangle(0, 0, $widthSize - 1, $heightSize - 1, ['R' => 0, 'G' => 0, 'B' => 0]);

            /* Set the default font */
            $myPicture->setFontProperties(
                [
                    'FontName' => api_get_path(
                            SYS_FONTS_PATH
                        ).'opensans/OpenSans-Regular.ttf',
                    'FontSize' => 10,
                ]
            );

            /* Write the chart title */
            $myPicture->drawText(
                250,
                20,
                $exercise_title,
                [
                    'FontSize' => 12,
                    'Align' => TEXT_ALIGN_BOTTOMMIDDLE,
                ]
            );

            /* Define the chart area */
            $myPicture->setGraphArea(50, 50, $widthSize - 20, $heightSize - 30);

            /* Draw the scale */
            $scaleSettings = [
                'GridR' => 200,
                'GridG' => 200,
                'GridB' => 200,
                'DrawSubTicks' => true,
                'CycleBackground' => true,
                'Mode' => SCALE_MODE_MANUAL,
                'ManualScale' => [
                    '0' => [
                        'Min' => 0,
                        'Max' => 100,
                    ],
                ],
            ];
            $myPicture->drawScale($scaleSettings);

            /* Turn on shadow computing */
            $myPicture->setShadow(true, ['X' => 1, 'Y' => 1, 'R' => 0, 'G' => 0, 'B' => 0, 'Alpha' => 10]);

            /* Draw the chart */
            $myPicture->setShadow(true, ['X' => 1, 'Y' => 1, 'R' => 0, 'G' => 0, 'B' => 0, 'Alpha' => 10]);
            $settings = [
                'DisplayValues' => true,
                'DisplaySize' => $fontSize,
                'DisplayR' => 0,
                'DisplayG' => 0,
                'DisplayB' => 0,
                'DisplayOrientation' => ORIENTATION_HORIZONTAL,
                'Gradient' => false,
                'Surrounding' => 30,
                'InnerSurrounding' => 25,
            ];
            $myPicture->drawStackedBarChart($settings);

            $legendSettings = [
                'Mode' => LEGEND_HORIZONTAL,
                'Style' => LEGEND_NOBORDER,
            ];
            $myPicture->drawLegend($widthSize / 2, 30, $legendSettings);

            /* Write and save into cache */
            $myCache->writeToCache($chartHash, $myPicture);
            $imgPath = api_get_path(SYS_ARCHIVE_PATH).$chartHash;
            $myCache->saveFromCache($chartHash, $imgPath);
            $imgPath = api_get_path(WEB_ARCHIVE_PATH).$chartHash;
        }

        return $imgPath;
    }

    /**
     * @param FormValidator $form
     *
     * @return mixed
     */
    public static function setUserSearchForm($form)
    {
        $form->addElement('text', 'keyword', get_lang('Keyword'));
        $form->addSelect(
            'active',
            get_lang('Status'),
            [1 => get_lang('active'), 0 => get_lang('inactive')]
        );

        $form->addSelect(
            'sleeping_days',
            get_lang('Inactive days'),
            [
                '',
                1 => 1,
                5 => 5,
                15 => 15,
                30 => 30,
                60 => 60,
                90 => 90,
                120 => 120,
            ]
        );

        $form->addButtonSearch(get_lang('Search'));

        return $form;
    }

    /**
     * Columns of the exercise progress grid that a grid rule can filter on (grid column => SQL column).
     */
    private const EXERCISE_PROGRESS_FILTER_COLUMNS = [
        'session' => 's.title',
        'quiz_title' => 'q.title',
        'username' => 'u.username',
        'lastname' => 'u.lastname',
        'firstname' => 'u.firstname',
        'time' => 'ta.tms',
        'question_id' => 'ta.question_id',
        'question' => 'qq.question',
        'description' => 'qq.description',
        'answer' => 'ta.answer',
    ];

    /**
     * Columns of the exercise progress grid that can be sorted: the filter ones, plus the exercise id.
     */
    private const EXERCISE_PROGRESS_ORDER_COLUMNS = self::EXERCISE_PROGRESS_FILTER_COLUMNS + [
        'exercise_id' => 'q.iid',
    ];

    /**
     * Get the progress of a exercise.
     *
     * @param int    $sessionId  The session ID (session.id)
     * @param int    $courseId   The course ID (course.id)
     * @param int    $exerciseId The quiz ID (c_quiz.iid)
     * @param string $date_from
     * @param string $date_to
     * @param array  $options    Structured grid options, no SQL: filters (GridFilter[]), group_operator (AND/OR),
     *                           search_filter (GridFilter), order ([column, direction]) and limit ([start, count]):
     *                           the rules and the order apply to each course (see GridReportOptionsApplier), the
     *                           courses are merged in that order and the limit cuts the merged rows. A non-empty string in
     *                           where, order or limit throws InvalidArgumentException, so does a rule on a column
     *                           that is not one of the grid.
     *
     * @return array An array with the data of exercise(s) progress
     */
    public static function get_exercise_progress(
        $sessionId = 0,
        $courseId = 0,
        $exerciseId = 0,
        $date_from = null,
        $date_to = null,
        $options = []
    ) {
        $sessionId = (int) $sessionId;
        $courseId = (int) $courseId;
        $exerciseId = (int) $exerciseId;
        $date_from = (string) $date_from;
        $date_to = (string) $date_to;

        $sessions = [];
        $courses = [];
        // if session ID is defined but course ID is empty, get all the courses
        // from that session
        if (!empty($sessionId) && empty($courseId)) {
            foreach (array_keys(SessionManager::get_course_list_by_session_id($sessionId)) as $sessionCourseId) {
                $courses[] = (int) $sessionCourseId;
            }
            $sessions[$sessionId] = api_get_session_info($sessionId);
        } elseif (empty($sessionId) && !empty($courseId)) {
            // if, to the contrary, course is defined but not sessions, get the sessions that include this course
            $courses[] = $courseId;
            foreach (SessionManager::get_session_by_course($courseId) as $sessionItem) {
                $sessions[(int) $sessionItem['id']] = $sessionItem;
            }
        } elseif (!empty($courseId) && !empty($sessionId)) {
            $courses[] = $courseId;
            $sessions[$sessionId] = api_get_session_info($sessionId);
        } else {
            //both are empty, not enough data, return an empty array
            return [];
        }
        // If no course could be found, we shouldn't return anything.
        // Course sessions can be empty (then we only return the pure-course-context results)
        if ([] === $courses) {
            return [];
        }

        $connection = Database::getManager()->getConnection();
        $sessionIds = array_map('intval', array_keys($sessions));
        $quizzes = [];
        $data = [];
        foreach ($courses as $courseIdx) {
            $qb = $connection->createQueryBuilder()
                ->select(
                    'te.session_id',
                    'ta.id AS attempt_id',
                    'te.exe_user_id AS user_id',
                    'te.exe_id AS exercise_attempt_id',
                    'ta.question_id',
                    'ta.answer AS answer_id',
                    'ta.tms AS time',
                    'te.exe_exo_id AS quiz_id',
                    'q.title AS quiz_title',
                    'qq.question',
                    'qq.description',
                    's.title AS session',
                    'u.username',
                    'u.lastname',
                    'u.firstname'
                )
                ->from(Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES), 'te')
                ->innerJoin('te', Database::get_main_table(TABLE_STATISTIC_TRACK_E_ATTEMPT), 'ta', 'ta.exe_id = te.exe_id')
                ->innerJoin('te', Database::get_course_table(TABLE_QUIZ_TEST), 'q', 'q.iid = te.exe_exo_id')
                ->innerJoin('q', Database::get_course_table(TABLE_QUIZ_TEST_QUESTION), 'rq', 'rq.quiz_id = q.iid AND rq.question_id = ta.question_id')
                ->innerJoin('rq', Database::get_course_table(TABLE_QUIZ_QUESTION), 'qq', 'qq.iid = rq.question_id')
                ->leftJoin('te', Database::get_main_table(TABLE_MAIN_SESSION), 's', 's.id = te.session_id')
                ->leftJoin('te', Database::get_main_table(TABLE_MAIN_USER), 'u', 'u.id = te.exe_user_id AND u.active <> :softDeleted')
                ->where('te.c_id = :courseId')
                ->setParameter('courseId', $courseIdx)
                ->setParameter('softDeleted', USER_SOFT_DELETED);
            if ([] !== $sessionIds) {
                $qb->andWhere('te.session_id IN (:sessionIds)')
                    ->setParameter('sessionIds', $sessionIds, ArrayParameterType::INTEGER);
            }
            if (!empty($exerciseId)) {
                $qb->andWhere('q.iid = :exerciseId')->setParameter('exerciseId', $exerciseId);
            }
            if ('' !== $date_from && '' !== $date_to) {
                $qb->andWhere('te.start_date BETWEEN :dateFrom AND :dateTo')
                    ->setParameter('dateFrom', $date_from.' 00:00:00')
                    ->setParameter('dateTo', $date_to.' 23:59:59');
            }
            // The page is cut once the courses are merged, not in each course
            $courseOptions = (array) $options;
            if (\is_array($courseOptions['limit'] ?? null)) {
                unset($courseOptions['limit']);
            }
            GridReportOptionsApplier::apply(
                $qb,
                $courseOptions,
                self::EXERCISE_PROGRESS_FILTER_COLUMNS,
                self::EXERCISE_PROGRESS_ORDER_COLUMNS,
                'quiz_title'
            );

            $courseEntity = api_get_course_entity($courseIdx);
            $rows = [];
            $answerIds = [];
            foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
                // Only show if the exercise is visible in the context of the attempt
                $quizKey = $row['quiz_id'].'_'.$row['session_id'];
                if (!isset($quizzes[$quizKey])) {
                    $quiz = null !== $courseEntity ? Container::getQuizRepository()->find((int) $row['quiz_id']) : null;
                    $sessionEntity = (int) $row['session_id'] > 0 ? api_get_session_entity((int) $row['session_id']) : null;
                    $quizzes[$quizKey] = null !== $quiz && $quiz->isVisible($courseEntity, $sessionEntity);
                }
                if (!$quizzes[$quizKey]) {
                    continue;
                }
                $row['exercise_id'] = 'c'.$courseIdx.'_e'.$row['quiz_id'];
                $rows[] = $row;
                if (ctype_digit((string) $row['answer_id'])) {
                    $answerIds[(int) $row['answer_id']] = (int) $row['answer_id'];
                }
            }

            // The answer chosen (the attempt stores the id of the answer) and whether it is the right one
            $answers = [];
            if ([] !== $answerIds) {
                $answerRows = $connection->createQueryBuilder()
                    ->select('qa.iid', 'qa.question_id', 'qa.answer', 'qa.correct')
                    ->from(Database::get_course_table(TABLE_QUIZ_ANSWER), 'qa')
                    ->where('qa.iid IN (:answerIds)')
                    ->setParameter('answerIds', array_values($answerIds), ArrayParameterType::INTEGER)
                    ->executeQuery()
                    ->fetchAllAssociative();
                foreach ($answerRows as $answerRow) {
                    $answers[$answerRow['question_id']][$answerRow['iid']] = $answerRow;
                }
            }

            foreach ($rows as $row) {
                $answerRow = $answers[$row['question_id']][$row['answer_id']] ?? null;
                $row['answer'] = $answerRow['answer'] ?? null;
                $row['correct'] = (empty($answerRow['correct']) ? get_lang('No') : get_lang('Yes'));
                $row['session'] = $row['session'] ?? '';
                $data[] = $row;
            }
        }

        $options = (array) $options;
        if (\is_array($options['order'] ?? null) && \count($courses) > 1) {
            // Each course came sorted by the database: merge them in the requested order (the sort is stable)
            $column = (string) ($options['order'][0] ?? '');
            $column = isset(self::EXERCISE_PROGRESS_ORDER_COLUMNS[$column]) ? $column : 'quiz_title';
            $key = ['exercise_id' => 'quiz_id', 'answer' => 'answer_id'][$column] ?? $column;
            $sign = 'DESC' === strtoupper((string) ($options['order'][1] ?? '')) ? -1 : 1;
            usort($data, static function (array $a, array $b) use ($key, $sign): int {
                $left = (string) ($a[$key] ?? '');
                $right = (string) ($b[$key] ?? '');
                $result = is_numeric($left) && is_numeric($right)
                    ? (float) $left <=> (float) $right
                    : strcmp(mb_strtolower($left), mb_strtolower($right));

                return $sign * $result;
            });
        }
        if (\is_array($options['limit'] ?? null)) {
            $data = \array_slice($data, max(0, (int) ($options['limit'][0] ?? 0)), max(0, (int) ($options['limit'][1] ?? 0)));
        }

        return $data;
    }

    /**
     * @param string              $tool
     * @param SessionEntity |null $session
     *
     * @return CAssignment|null
     */
    public static function getLastAssignment(
        User $user,
             $tool,
        Course $course,
        SessionEntity $session = null
    ) {
        // @todo
        return null;

        return Database::getManager()
            ->createQuery("
                SELECT csp
                FROM Chamilo\CourseBundle\Entity\CAssignment csp
                INNER JOIN Chamilo\CourseBundle\Entity\CItemProperty cip
                    ON (
                        csp.iid = cip.ref AND
                        csp.session = cip.session AND
                        csp.cId = cip.course AND
                        csp.userId = cip.lasteditUserId
                    )
                WHERE
                    cip.session = :session AND cip.course = :course AND cip.lasteditUserId = :user AND cip.tool = :tool
                ORDER BY csp.iid DESC
            ")
            ->setMaxResults(1)
            ->setParameters([
                'tool' => $tool,
                'session' => $session,
                'course' => $course,
                'user' => $user,
            ])
            ->getOneOrNullResult();
    }

    /**
     * Get the HTML code for show a block with the achieved user skill on course/session.
     *
     * @param int  $userId
     * @param ?int  $courseId
     * @param ?int  $sessionId
     * @param ?bool $forceView forces the view of the skills, not checking for deeper access
     *
     * @return string
     */
    public static function displayUserSkills(int $userId, ?int $courseId = 0, ?int $sessionId = 0, ?bool $forceView = false): string
    {
        if (false === SkillModel::isAllowed($userId, false) && !$forceView) {
            return '';
        }
        $skillManager = new SkillModel();

        return $skillManager->getUserSkillsTable($userId, $courseId, $sessionId)['table'];
    }

    /**
     * Return time spent by the given user in the given course/session, from the track_e_access_complete table, and
     * breakdown time items in different array elements
     * @param int $userId
     * @param int $courseId
     * @param int $sessionId
     *
     * @return array
     * @throws \Doctrine\DBAL\Exception
     */
    public static function getCalculateTime(int $userId, int $courseId, int $sessionId): array
    {
        if (empty($userId) || empty($courseId)) {
            return [];
        }

        $value = self::dbalQueryBuilder()
            ->select('MIN(date_reg) AS min', 'MAX(date_reg) AS max')
            ->from('track_e_access_complete')
            ->where('user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->andWhere('login_as = 0')
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->executeQuery()
            ->fetchAssociative();

        $firstConnection = '';
        $lastConnection = '';
        if (false !== $value) {
            // MIN/MAX of no rows is a row of NULLs: keep the empty-string default.
            $firstConnection = $value['min'] ?? '';
            $lastConnection = $value['max'] ?? '';
        }

        $rowsAccess = self::dbalQueryBuilder()
            ->select('id', 'current_id', 'date_reg', 'tool', 'tool_id', 'tool_id_detail', 'action', 'action_details', 'url')
            ->from('track_e_access_complete')
            ->where('user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->andWhere('login_as = 0')
            ->andWhere('current_id <> 0')
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->orderBy('current_id', 'ASC')
            ->addOrderBy('date_reg', 'ASC')
            ->addOrderBy('id', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();

        $sessions = [];
        foreach ($rowsAccess as $row) {
            $row['date_reg'] = strtotime($row['date_reg'].' UTC');
            if (false === $row['date_reg']) {
                continue;
            }
            $sessions[$row['current_id']][] = $row;
        }

        $quizTime = 0;
        $result = [];
        $totalTime = 0;
        $lpTime = [];
        $lpDetailTime = [];
        foreach ($sessions as $events) {
            $totalTime += max(0, $events[\count($events) - 1]['date_reg'] - $events[0]['date_reg']);
            $previous = null;
            $previousByTool = [];
            foreach ($events as $item) {
                $tool = $item['tool'];
                // LP and quiz intervals must not cross an intervening event in another tool.
                // Preserve the existing per-tool aggregation for the other reports.
                $beforeItem = \in_array($tool, [TOOL_LEARNPATH, TOOL_QUIZ], true)
                    ? $previous
                    : ($previousByTool[$tool] ?? null);
                $previous = $item;
                $previousByTool[$tool] = $item;

                if (null === $beforeItem || $tool !== $beforeItem['tool']) {
                    continue;
                }
                $partialTime = $item['date_reg'] - $beforeItem['date_reg'];
                if ($partialTime < 0) {
                    continue;
                }

                switch ($tool) {
                    case TOOL_AGENDA:
                    case TOOL_FORUM:
                    case TOOL_ANNOUNCEMENT:
                    case TOOL_COURSE_DESCRIPTION:
                    case TOOL_SURVEY:
                    case TOOL_NOTEBOOK:
                    case TOOL_GRADEBOOK:
                    case TOOL_DROPBOX:
                    case 'Reports':
                    case 'Videoconference':
                    case TOOL_LINK:
                    case TOOL_CHAT:
                    case 'course-main':
                        $result[$tool] = ($result[$tool] ?? 0) + $partialTime;
                        break;
                    case TOOL_LEARNPATH:
                        $lpId = (int) $item['tool_id'];
                        if ($lpId <= 0 || $lpId !== (int) $beforeItem['tool_id']) {
                            break;
                        }
                        if (!empty($item['tool_id_detail'])) {
                            $itemId = (int) $item['tool_id_detail'];
                            $attempt = $item['action_details'];
                            $lpDetailTime[$lpId][$itemId][$attempt] = ($lpDetailTime[$lpId][$itemId][$attempt] ?? 0) + $partialTime;
                        }
                        $lpTime[$lpId] = ($lpTime[$lpId] ?? 0) + $partialTime;
                        break;
                    case TOOL_QUIZ:
                        $quizId = (int) $item['tool_id'];
                        $lpId = (int) $item['action_details'];
                        // A new introduction starts a new interval, including standalone quizzes.
                        $script = basename((string) parse_url($item['url'], PHP_URL_PATH));
                        if (
                            $partialTime <= 0 || $quizId <= 0 || $quizId !== (int) $beforeItem['tool_id']
                            || $lpId !== (int) $beforeItem['action_details']
                            || 'learnpath_id' === $item['action']
                            || \in_array($script, ['exercise.php', 'overview.php'], true)
                        ) {
                            break;
                        }
                        $quizTime += $partialTime;
                        if ($lpId > 0) {
                            $lpTime[$lpId] = ($lpTime[$lpId] ?? 0) + $partialTime;
                        }
                        break;
                }
            }
        }

        $totalLp = 0;
        foreach ($lpTime as $value) {
            $totalLp += $value;
        }

        $result['learnpath_detailed'] = $lpDetailTime;
        $result[TOOL_LEARNPATH] = $lpTime;
        $result[TOOL_QUIZ] = $quizTime;
        $result['total_learnpath'] = $totalLp;
        $result['total_time'] = $totalTime;
        $result['number_connections'] = count($sessions);
        $result['first'] = $firstConnection;
        $result['last'] = $lastConnection;

        return $result;
    }

    /**
     * Gets the IP of a given user, using the last login before the given date.
     *
     * @param int User ID
     * @param string Datetime
     * @param ?bool Whether to return the IP as a link or just as an IP
     * @param ?string If defined and return_as_link if true, will be used as the text to be shown as the link
     *
     * @return string IP address (or false on error)
     * @assert (0,0) === false
     * @throws \Doctrine\DBAL\Exception
     */
    public static function get_ip_from_user_event(
        int $user_id,
        string $event_date,
        ?bool $return_as_link = false,
        ?string $body_replace = null
    ): mixed {
        if (empty($user_id) || empty($event_date)) {
            return false;
        }
        $user_id = intval($user_id);
        $table_login = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LOGIN);
        $ip = '';
        $row_ip = self::dbalQueryBuilder()
            ->select('login_date', 'user_ip')
            ->from($table_login)
            ->where('login_user_id = :userId')
            ->andWhere('login_date < :eventDate')
            ->andWhere(self::getLoginAccessUrlCondition())
            ->setParameter('userId', $user_id)
            ->setParameter('eventDate', $event_date)
            ->orderBy('login_date', 'DESC')
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchNumeric();
        if (false !== $row_ip) {
            if ($return_as_link) {
                $ip = Display::url(
                    (empty($body_replace) ? $row_ip[1] : $body_replace),
                    'http://www.whatsmyip.org/ip-geo-location/?ip='.$row_ip[1],
                    ['title' => get_lang('Trace IP'), 'target' => '_blank']
                );
            } else {
                $ip = $row_ip[1];
            }
        }

        return $ip;
    }

    /**
     * @param int   $userId
     * @param array $courseInfo
     * @param ?int   $sessionId
     *
     * @return array
     */
    public static function getToolInformation(
        int $userId,
        array $courseInfo,
        ?int $sessionId = 0
    ): array {
        $csvContent = [];
        $courseToolInformation = '';
        $headerTool = [
            [get_lang('Title')],
            [get_lang('Created at')],
            [get_lang('Updated at')],
        ];

        $headerListForCSV = [];
        foreach ($headerTool as $item) {
            $headerListForCSV[] = $item[0];
        }

        $courseForumInformationArray = getForumCreatedByUser(
            $userId,
            $courseInfo,
            $sessionId
        );

        if (!empty($courseForumInformationArray)) {
            $csvContent[] = [];
            $csvContent[] = [get_lang('Forums')];
            $csvContent[] = $headerListForCSV;
            foreach ($courseForumInformationArray as $row) {
                $csvContent[] = $row;
            }

            $courseToolInformation .= Display::page_subheader2(
                get_lang('Forums')
            );
            $courseToolInformation .= Display::return_sortable_table(
                $headerTool,
                $courseForumInformationArray
            );
        }

        $courseWorkInformationArray = getWorkCreatedByUser(
            $userId,
            $courseInfo['real_id'],
            $sessionId
        );

        if (!empty($courseWorkInformationArray)) {
            $csvContent[] = null;
            $csvContent[] = [get_lang('Assignments')];
            $csvContent[] = $headerListForCSV;

            foreach ($courseWorkInformationArray as $row) {
                $csvContent[] = $row;
            }
            $csvContent[] = null;

            $courseToolInformation .= Display::page_subheader2(
                get_lang('Assignments')
            );
            $courseToolInformation .= Display::return_sortable_table(
                $headerTool,
                $courseWorkInformationArray
            );
        }

        $courseToolInformationTotal = null;
        if (!empty($courseToolInformation)) {
            $sessionTitle = null;
            if (!empty($sessionId)) {
                $sessionTitle = ' ('.api_get_session_name($sessionId).')';
            }

            $courseToolInformationTotal .= Display::page_subheader(
                $courseInfo['title'].$sessionTitle
            );
            $courseToolInformationTotal .= $courseToolInformation;
        }

        return [
            'array' => $csvContent,
            'html' => $courseToolInformationTotal,
        ];
    }

    /**
     * @param int $sessionId
     *
     * @return bool
     */
    public static function isAllowToTrack($sessionId)
    {
        $actor = api_get_user_entity();
        if (!$actor instanceof User) {
            return false;
        }

        $sessionId = (int) $sessionId;
        $session = $sessionId ? api_get_session_entity($sessionId) : null;

        return
            api_is_platform_admin() ||
            // Without a course nor a session, the calling page narrows the data to what the HR manager follows.
            (api_is_hrm() && ((0 === $sessionId && 0 === (int) api_get_course_int_id())
                || api_is_hrm_of_course(null, $sessionId))) ||
            (api_is_session_admin() && self::isSessionAdminAllowedForSession($session, $actor)) ||
            (null !== $session && $session->hasUserAsGeneralCoach($actor)) ||
            api_is_course_tutor() ||
            api_is_course_admin();
    }

    /**
     * By default (allow_session_admins_to_manage_all_sessions = 'false') a session admin may only
     * track a session they actually manage, and that belongs to their own access URL when Multi
     * URL is enabled. The platform setting can widen that to every session, consistent with the
     * admin session list (SessionManager::getSessionsForAdmin()'s own use of the same setting).
     *
     * isAllowToTrack() used to also bypass through api_is_allowed_to_create_course(), a
     * platform-wide "can create courses" permission unrelated to the course/session being
     * viewed, letting any such teacher track a course/session they had no relation to.
     */
    private static function isSessionAdminAllowedForSession(?SessionEntity $session, User $actor): bool
    {
        if ('false' !== api_get_setting('allow_session_admins_to_manage_all_sessions')) {
            return true;
        }

        if (null === $session || !$session->hasUserAsSessionAdmin($actor)) {
            return false;
        }

        if (!api_is_multiple_url_enabled()) {
            return true;
        }

        $currentUrlId = (int) api_get_current_access_url_id();
        foreach ($session->getUrls() as $url) {
            if ($currentUrlId === (int) $url->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param int $userId
     * @param int $courseId
     * @param int $sessionId
     *
     * @return int
     */
    public static function getNumberOfCourseAccessDates($userId, $courseId, $sessionId)
    {
        $tblTrackCourseAccess = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $qb = self::dbalQueryBuilder()
            ->select('COUNT(DISTINCT ('.ReportSqlDialect::fromConnection(Container::getEntityManager()->getConnection())->dateFormat('login_course_date', '%Y-%m-%d').')) AS c')
            ->from($tblTrackCourseAccess)
            ->where('c_id = :courseId')
            ->andWhere('user_id = :userId')
            ->setParameter('courseId', (int) $courseId)
            ->setParameter('userId', (int) $userId);
        self::andSessionCondition($qb, (int) $sessionId);

        return (int) $qb->executeQuery()->fetchOne();
    }

    public static function processUserDataMove(
        $user_id,
        $course_info,
        $origin_session_id,
        $new_session_id,
        $update_database,
        $debug = false
    ) {
        // Begin with the import process
        $origin_course_code = $course_info['code'];
        $course_id = (int) $course_info['real_id'];
        $user_id = (int) $user_id;
        $origin_session_id = (int) $origin_session_id;
        $new_session_id = (int) $new_session_id;
        // "No session" is NULL in the nullable session columns (they are foreign keys to session.id) and 0 in the
        // NOT NULL ones.
        $newSessionNullable = empty($new_session_id) ? null : $new_session_id;
        $courseEntity = api_get_course_entity((int) $course_id);
        $originSessionEntity = empty($origin_session_id) ? null : api_get_session_entity($origin_session_id);
        $newSessionEntity = empty($new_session_id) ? null : api_get_session_entity($new_session_id);

        $TABLETRACK_EXERCICES = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        $TBL_TRACK_ATTEMPT = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ATTEMPT);
        $TBL_TRACK_ATTEMPT_QUALIFY = Database::get_main_table(TABLE_STATISTIC_TRACK_E_ATTEMPT_QUALIFY);
        $TBL_TRACK_E_COURSE_ACCESS = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $TBL_TRACK_E_LAST_ACCESS = Database::get_main_table(TABLE_STATISTIC_TRACK_E_LASTACCESS);
        $TBL_LP_VIEW = Database::get_course_table(TABLE_LP_VIEW);
        $TBL_NOTEBOOK = Database::get_course_table(TABLE_NOTEBOOK);
        $TBL_ASSIGNMENT = Database::get_course_table(TABLE_ASSIGNMENT);
        $TBL_ASSIGNMENT_SETTINGS = Database::get_course_table(TABLE_ASSIGNMENT_SETTINGS);
        $TBL_RESOURCE_LINK = Database::get_main_table('resource_link');
        $TBL_RESOURCE_NODE = Database::get_main_table('resource_node');

        $TBL_DROPBOX_FILE = Database::get_course_table(TABLE_DROPBOX_FILE);
        $TBL_DROPBOX_POST = Database::get_course_table(TABLE_DROPBOX_POST);
        $TBL_AGENDA = Database::get_course_table(TABLE_AGENDA);

        //1. track_e_exercises
        //ORIGINAL COURSE
        $qb = self::dbalQueryBuilder()
            ->select('*')
            ->from($TABLETRACK_EXERCICES)
            ->where('c_id = :courseId')
            ->andWhere('exe_user_id = :userId')
            ->setParameter('courseId', $course_id)
            ->setParameter('userId', $user_id);
        self::andSessionCondition($qb, $origin_session_id);
        $list = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $list[$row['exe_id']] = $row;
        }

        $result_message = [];
        $result_message_compare = [];
        if (!empty($list)) {
            foreach ($list as $exe_id => $data) {
                if ($update_database) {
                    self::updateSessionOfRow($TABLETRACK_EXERCICES, 'exe_id', (int) $exe_id, $newSessionNullable);

                    //$sql = "UPDATE $TBL_TRACK_ATTEMPT SET session_id = '$new_session_id' WHERE exe_id = $exe_id";
                    //Database::query($sql);

                    self::updateSessionOfRow($TBL_TRACK_ATTEMPT_QUALIFY, 'exe_id', (int) $exe_id, $new_session_id);

                    if (!isset($result_message[$TABLETRACK_EXERCICES])) {
                        $result_message[$TABLETRACK_EXERCICES] = 0;
                    }
                    $result_message[$TABLETRACK_EXERCICES]++;
                } else {
                    if (!empty($data['orig_lp_id']) && !empty($data['orig_lp_item_id'])) {
                        $result_message['TRACK_E_EXERCISES'][$exe_id] = $data;
                    } else {
                        $result_message['TRACK_E_EXERCISES_IN_LP'][$exe_id] = $data;
                    }
                }
            }
        }

        // DESTINY COURSE
        if (!$update_database) {
            $qb = self::dbalQueryBuilder()
                ->select('*')
                ->from($TABLETRACK_EXERCICES)
                ->where('c_id = :courseId')
                ->andWhere('exe_user_id = :userId')
                ->setParameter('courseId', $course_id)
                ->setParameter('userId', $user_id);
            self::andSessionCondition($qb, $new_session_id);
            $list = [];
            foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
                $list[$row['exe_id']] = $row;
            }

            if (!empty($list)) {
                foreach ($list as $exe_id => $data) {
                    if ($update_database) {
                        self::updateSessionOfRow($TABLETRACK_EXERCICES, 'exe_id', (int) $exe_id, $newSessionNullable);
                        $result_message[$TABLETRACK_EXERCICES]++;
                    } else {
                        if (!empty($data['orig_lp_id']) && !empty($data['orig_lp_item_id'])) {
                            $result_message_compare['TRACK_E_EXERCISES'][$exe_id] = $data;
                        } else {
                            $result_message_compare['TRACK_E_EXERCISES_IN_LP'][$exe_id] = $data;
                        }
                    }
                }
            }
        }

        // 2.track_e_attempt, track_e_attempt_recording, track_e_downloads
        // Nothing to do because there are not relationship with a session
        // 3. track_e_course_access
        $list = [];
        $rows = self::dbalQueryBuilder()
            ->select('*')
            ->from($TBL_TRACK_E_COURSE_ACCESS)
            ->where('c_id = :courseId')
            ->andWhere('session_id = :sessionId')
            ->andWhere('user_id = :userId')
            ->setParameter('courseId', $course_id)
            ->setParameter('sessionId', $origin_session_id)
            ->setParameter('userId', $user_id)
            ->executeQuery()
            ->fetchAllAssociative();
        foreach ($rows as $row) {
            $list[$row['course_access_id']] = $row;
        }

        if (!empty($list)) {
            foreach ($list as $id => $data) {
                if ($update_database) {
                    self::updateSessionOfRow($TBL_TRACK_E_COURSE_ACCESS, 'course_access_id', (int) $id, $new_session_id, null, $debug);
                    if (!isset($result_message[$TBL_TRACK_E_COURSE_ACCESS])) {
                        $result_message[$TBL_TRACK_E_COURSE_ACCESS] = 0;
                    }
                    $result_message[$TBL_TRACK_E_COURSE_ACCESS]++;
                }
            }
        }

        // 4. track_e_lastaccess
        $qb = self::dbalQueryBuilder()
            ->select('access_id')
            ->from($TBL_TRACK_E_LAST_ACCESS)
            ->where('c_id = :courseId')
            ->andWhere('access_user_id = :userId')
            ->setParameter('courseId', $course_id)
            ->setParameter('userId', $user_id);
        self::andSessionCondition($qb, $origin_session_id);
        $list = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $list[] = $row['access_id'];
        }

        if (!empty($list)) {
            foreach ($list as $id) {
                if ($update_database) {
                    self::updateSessionOfRow($TBL_TRACK_E_LAST_ACCESS, 'access_id', (int) $id, $newSessionNullable, null, $debug);
                    if (!isset($result_message[$TBL_TRACK_E_LAST_ACCESS])) {
                        $result_message[$TBL_TRACK_E_LAST_ACCESS] = 0;
                    }
                    $result_message[$TBL_TRACK_E_LAST_ACCESS]++;
                }
            }
        }

        // 5. lp_item_view
        // CHECK ORIGIN
        $qb = self::dbalQueryBuilder()
            ->select('*')
            ->from($TBL_LP_VIEW)
            ->where('user_id = :userId')
            ->andWhere('c_id = :courseId')
            ->setParameter('userId', $user_id)
            ->setParameter('courseId', $course_id);
        self::andSessionCondition($qb, $origin_session_id);
        $rows = $qb->executeQuery()->fetchAllAssociative();

        // Getting the list of LPs in the new session
        $lp_list = new LearnpathList($user_id, $course_info, $new_session_id);
        $flat_list = $lp_list->get_flat_list();
        $list = [];
        foreach ($rows as $row) {
            // Checking if the LP exist in the new session
            //if (in_array($row['lp_id'], array_keys($flat_list))) {
            $list[$row['iid']] = $row;
            //}
        }

        if (!empty($list)) {
            foreach ($list as $id => $data) {
                if ($update_database) {
                    self::updateSessionOfRow($TBL_LP_VIEW, 'iid', (int) $id, $newSessionNullable, $course_id, $debug);
                    if (!isset($result_message[$TBL_LP_VIEW])) {
                        $result_message[$TBL_LP_VIEW] = 0;
                    }
                    $result_message[$TBL_LP_VIEW]++;
                } else {
                    // Getting all information of that lp_item_id
                    $score = self::get_avg_student_score(
                        $user_id,
                        $courseEntity,
                        [$data['lp_id']],
                        $originSessionEntity
                    );
                    $progress = self::get_avg_student_progress(
                        $user_id,
                        $courseEntity,
                        [$data['lp_id']],
                        $originSessionEntity
                    );
                    $result_message['LP_VIEW'][$data['lp_id']] = [
                        'score' => $score,
                        'progress' => $progress,
                    ];
                }
            }
        }

        // Check destination.
        if (!$update_database) {
            $qb = self::dbalQueryBuilder()
                ->select('*')
                ->from($TBL_LP_VIEW)
                ->where('user_id = :userId')
                ->andWhere('c_id = :courseId')
                ->setParameter('userId', $user_id)
                ->setParameter('courseId', $course_id);
            self::andSessionCondition($qb, $new_session_id);
            $rows = $qb->executeQuery()->fetchAllAssociative();

            // Getting the list of LPs in the new session
            $lp_list = new LearnpathList($user_id, $course_info, $new_session_id);
            $flat_list = $lp_list->get_flat_list();

            $list = [];
            foreach ($rows as $row) {
                //Checking if the LP exist in the new session
                //if (in_array($row['lp_id'], array_keys($flat_list))) {
                $list[$row['iid']] = $row;
                //}
            }

            if (!empty($list)) {
                foreach ($list as $id => $data) {
                    // Getting all information of that lp_item_id
                    $score = self::get_avg_student_score(
                        $user_id,
                        $courseEntity,
                        [$data['lp_id']],
                        $newSessionEntity
                    );
                    $progress = self::get_avg_student_progress(
                        $user_id,
                        $courseEntity,
                        [$data['lp_id']],
                        $newSessionEntity
                    );
                    $result_message_compare['LP_VIEW'][$data['lp_id']] = [
                        'score' => $score,
                        'progress' => $progress,
                    ];
                }
            }
        }

        // 6. Agenda.
        // Chamilo 2 stores the course/session context in resource_link, not in item_property.
        $originAgendaRows = self::getSessionResourceRows(
            $TBL_AGENDA,
            $TBL_RESOURCE_LINK,
            $TBL_RESOURCE_NODE,
            $course_id,
            $user_id,
            $origin_session_id,
            'creator'
        );

        if (!empty($originAgendaRows)) {
            if ($update_database) {
                $updatedRows = self::moveResourceLinksToSession(
                    $originAgendaRows,
                    $new_session_id,
                    $debug
                );

                if ($updatedRows > 0) {
                    $result_message['agenda'] = $updatedRows;
                }
            } else {
                $result_message['AGENDA'] = $originAgendaRows;
            }
        }

        if (!$update_database) {
            $destinationAgendaRows = self::getSessionResourceRows(
                $TBL_AGENDA,
                $TBL_RESOURCE_LINK,
                $TBL_RESOURCE_NODE,
                $course_id,
                $user_id,
                $new_session_id,
                'creator'
            );

            if (!empty($destinationAgendaRows)) {
                $result_message_compare['AGENDA'] = $destinationAgendaRows;
            }
        }

        // 7. Forum. Not moved here.

        // 8. Assignments.
        // Chamilo 2 assignments use resource_link for course/session visibility.
        $originPublicationRows = self::getSessionResourceRows(
            $TBL_ASSIGNMENT,
            $TBL_RESOURCE_LINK,
            $TBL_RESOURCE_NODE,
            $course_id,
            $user_id,
            $origin_session_id,
            'user'
        );

        if (!empty($originPublicationRows)) {
            if ($update_database) {
                $updatedRows = self::moveResourceLinksToSession(
                    $originPublicationRows,
                    $new_session_id,
                    $debug
                );

                if ($updatedRows > 0) {
                    $result_message[$TBL_ASSIGNMENT] = $updatedRows;
                }
            } else {
                $result_message['ASSIGNMENT'] = $originPublicationRows;
            }
        }

        if (!$update_database) {
            $destinationPublicationRows = self::getSessionResourceRows(
                $TBL_ASSIGNMENT,
                $TBL_RESOURCE_LINK,
                $TBL_RESOURCE_NODE,
                $course_id,
                $user_id,
                $new_session_id,
                'user'
            );

            if (!empty($destinationPublicationRows)) {
                $result_message_compare['ASSIGNMENT'] = $destinationPublicationRows;
            }
        }

        //9. Survey   Pending
        //10. Dropbox - not neccesary to move categories (no presence of session_id)
        $qb = self::dbalQueryBuilder()
            ->select('iid')
            ->from($TBL_DROPBOX_FILE)
            ->where('uploader_id = :userId')
            ->andWhere('session_id = :sessionId')
            ->andWhere('c_id = :courseId')
            ->setParameter('userId', $user_id)
            ->setParameter('sessionId', $origin_session_id)
            ->setParameter('courseId', $course_id);
        if ($debug) {
            var_dump($qb->getSQL());
        }
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $id = (int) $row['iid'];
            if ($update_database) {
                self::updateSessionOfRow($TBL_DROPBOX_FILE, 'iid', $id, $new_session_id, $course_id, $debug);
                self::updateSessionOfRow($TBL_DROPBOX_POST, 'file_id', $id, $new_session_id, null, $debug);
                if (!isset($result_message[$TBL_DROPBOX_FILE])) {
                    $result_message[$TBL_DROPBOX_FILE] = 0;
                }
                $result_message[$TBL_DROPBOX_FILE]++;
            }
        }

        // 11. Notebook

        if ($update_database) {
            echo Display::return_message(get_lang('Stats moved.'));
            if (is_array($result_message)) {
                foreach ($result_message as $table => $times) {
                    echo 'Table '.$table.' - '.$times.' records updated <br />';
                }
            }
        } else {
            echo '<h4>'.get_lang('User information for this course').'</h4>';
            echo '<br />';
            echo '<table class="table" width="100%">';
            echo '<tr>';
            echo '<td width="50%" valign="top">';

            if (0 == $origin_session_id) {
                echo '<h5>'.get_lang('Original course').'</h5>';
            } else {
                echo '<h5>'.get_lang('Original session').' #'.$origin_session_id.'</h5>';
            }
            self::compareUserData($result_message);
            echo '</td>';
            echo '<td width="50%" valign="top">';
            if (0 == $new_session_id) {
                echo '<h5>'.get_lang('Destination course').'</h5>';
            } else {
                echo '<h5>'.get_lang('Destination session').' #'.$new_session_id.'</h5>';
            }
            self::compareUserData($result_message_compare);
            echo '</td>';
            echo '</tr>';
            echo '</table>';
        }
    }


    private static function getSessionResourceRows(
        string $resourceTable,
        string $resourceLinkTable,
        string $resourceNodeTable,
        int $courseId,
        int $userId,
        int $sessionId,
        string $ownerField
    ): array {
        $courseId = (int) $courseId;
        $userId = (int) $userId;
        $sessionId = (int) $sessionId;
        $ownerField = 'user' === $ownerField ? 'r.user_id' : 'rn.creator_id';

        $qb = self::dbalQueryBuilder()
            ->select('rl.id AS resource_link_id', 'r.iid AS item_id', 'rn.title AS title')
            ->from($resourceTable, 'r')
            ->innerJoin('r', $resourceNodeTable, 'rn', 'rn.id = r.resource_node_id')
            ->innerJoin('rn', $resourceLinkTable, 'rl', 'rl.resource_node_id = rn.id')
            ->where('rl.c_id = :courseId')
            ->andWhere("$ownerField = :userId")
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $userId);
        self::andSessionCondition($qb, $sessionId, 'rl.session_id');
        $rows = [];

        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $rows[(int) $row['resource_link_id']] = [
                'resource_link_id' => (int) $row['resource_link_id'],
                'item_id' => (int) $row['item_id'],
                'title' => $row['title'],
            ];
        }

        return $rows;
    }

    private static function moveResourceLinksToSession(array $rows, int $newSessionId, bool $debug = false): int
    {
        if (empty($rows)) {
            return 0;
        }

        $table = Database::get_main_table('resource_link');
        $sessionValue = empty($newSessionId) ? null : (int) $newSessionId;
        $updatedRows = 0;

        foreach ($rows as $row) {
            $resourceLinkId = (int) ($row['resource_link_id'] ?? 0);

            if (empty($resourceLinkId)) {
                continue;
            }

            self::updateSessionOfRow($table, 'id', $resourceLinkId, $sessionValue, null, $debug);
            $updatedRows++;
        }

        return $updatedRows;
    }

    /**
     * Sets the session of one row of a tracking/resource table (NULL for the base context where the column allows it).
     */
    private static function updateSessionOfRow(
        string $table,
        string $keyField,
        int $keyValue,
        ?int $sessionId,
        ?int $courseId = null,
        bool $debug = false
    ): void {
        $qb = self::dbalQueryBuilder()
            ->update($table)
            ->set('session_id', ':sessionId')
            ->where("$keyField = :keyValue")
            ->setParameter('sessionId', $sessionId)
            ->setParameter('keyValue', $keyValue);
        if (null !== $courseId) {
            $qb->andWhere('c_id = :courseId')->setParameter('courseId', $courseId);
        }
        if ($debug) {
            var_dump($qb->getSQL());
        }
        $qb->executeStatement();
    }

    public static function compareUserData($result_message)
    {
        foreach ($result_message as $table => $data) {
            $title = $table;
            if ('TRACK_E_EXERCISES' === $table) {
                $title = get_lang('Tests');
            } elseif ('TRACK_E_EXERCISES_IN_LP' === $table) {
                $title = get_lang('Tests in learning paths');
            } elseif ('LP_VIEW' === $table) {
                $title = get_lang('Learning paths');
            }
            echo '<br / ><h3>'.get_lang($title).' </h3><hr />';

            if (is_array($data)) {
                foreach ($data as $id => $item) {
                    if ('TRACK_E_EXERCISES' === $table || 'TRACK_E_EXERCISES_IN_LP' === $table) {
                        echo "<br /><h3>".get_lang('Attempt')." #$id</h3>";
                        echo '<h3>';
                        echo get_lang('Test').' #'.$item['exe_exo_id'];
                        echo '</h3>';
                        if (!empty($item['orig_lp_id'])) {
                            echo '<h3>';
                            echo get_lang('Learning path').' #'.$item['orig_lp_id'];
                            echo '</h3>';
                        }
                        // Process data.
                        $array = [
                            'exe_date' => get_lang('Date'),
                            'score' => get_lang('Score'),
                            'max_score' => get_lang('Score'),
                        ];
                        foreach ($item as $key => $value) {
                            if (in_array($key, array_keys($array))) {
                                $key = $array[$key];
                                echo "$key =  $value <br />";
                            }
                        }
                    } else {
                        echo "<br /><h3>".get_lang('Id')." #$id</h3>";
                        // process data
                        foreach ($item as $key => $value) {
                            echo "$key =  $value <br />";
                        }
                    }
                }
            } else {
                echo get_lang('No results found');
            }
        }
    }

    private static function generateQuizzesTable(array $courseInfo, int $sessionId = 0): string
    {
        if (empty($sessionId)) {
            $userList = CourseManager::get_user_list_from_course_code(
                $courseInfo['code'],
                $sessionId,
                null,
                null,
                STUDENT
            );
        } else {
            $userList = CourseManager::get_user_list_from_course_code($courseInfo['code'], $sessionId, null, null, 0);
        }

        $exerciseList = ExerciseLib::get_all_exercises($courseInfo, $sessionId, false, null);

        if (empty($exerciseList)) {
            return Display::return_message(get_lang('There is no test for the moment'));
        }

        $toGraphExerciseResult = [];

        $quizzesTable = new SortableTableFromArray([], 0, 0, 'quizzes');
        $quizzesTable->setHeaders(
            [
                get_lang('Tests'),
                get_lang('Attempts'),
                get_lang('Best attempt'),
                get_lang('Ranking'),
                get_lang('Best result in course'),
                get_lang('Statistics').Display::getMdiIcon(
                    ActionIcon::INFORMATION,
                    'ch-tool-icon',
                    null,
                    ICON_SIZE_SMALL,
                    get_lang('In case of multiple attempts, only shows the best result of each learner')
                ),
            ]
        );

        $webCodePath = api_get_path(WEB_CODE_PATH);

        foreach ($exerciseList as $exercices) {
            $objExercise = new Exercise($courseInfo['real_id']);
            $objExercise->read($exercices['id']);
            $visibleReturn = $objExercise->is_visible();

            // Getting count of attempts by user
            $attempts = Event::count_exercise_attempts_by_user(
                api_get_user_id(),
                $exercices['id'],
                $courseInfo['real_id'],
                $sessionId
            );

            $url = $webCodePath.'exercise/overview.php?'
                .http_build_query(
                    ['cidReq' => $courseInfo['code'], 'id_session' => $sessionId, 'exerciseId' => $exercices['id']]
                );

            if (true == $visibleReturn['value']) {
                $exercices['title'] = Display::url(
                    $exercices['title'],
                    $url,
                    ['target' => SESSION_LINK_TARGET]
                );
            } elseif (-1 == $exercices['active']) {
                $exercices['title'] = sprintf(get_lang('%s (deleted)'), $exercices['title']);
            }

            $quizData = [
                $exercices['title'],
                $attempts,
                '-',
                '-',
                '-',
                '-',
            ];

            // Exercise configuration show results or show only score
            if (!in_array($exercices['results_disabled'], [0, 2])
                || empty($attempts)
            ) {
                $quizzesTable->addRow($quizData);

                continue;
            }

            //For graphics
            $bestExerciseAttempts = Event::get_best_exercise_results_by_user(
                $exercices['id'],
                $courseInfo['real_id'],
                $sessionId
            );

            $toGraphExerciseResult[$exercices['id']] = [
                'title' => $exercices['title'],
                'data' => $bestExerciseAttempts,
            ];

            // Getting best results
            $bestScoreData = ExerciseLib::get_best_attempt_in_course(
                $exercices['id'],
                $courseInfo['real_id'],
                $sessionId
            );

            if (!empty($bestScoreData)) {
                $quizData[5] = ExerciseLib::show_score(
                    $bestScoreData['score'],
                    $bestScoreData['max_score']
                );
            }

            $exerciseAttempt = ExerciseLib::get_best_attempt_by_user(
                api_get_user_id(),
                $exercices['id'],
                $courseInfo['real_id'],
                $sessionId
            );

            if (!empty($exerciseAttempt)) {
                // Always getting the BEST attempt
                $score = $exerciseAttempt['score'];
                $weighting = $exerciseAttempt['max_score'];
                $exeId = $exerciseAttempt['exe_id'];

                $latestAttemptUrl = $webCodePath.'exercise/result.php?'
                    .http_build_query(
                        [
                            'id' => $exeId,
                            'cidReq' => $courseInfo['code'],
                            'show_headers' => 1,
                            'id_session' => $sessionId,
                        ]
                    );

                $quizData[3] = Display::url(
                    ExerciseLib::show_score($score, $weighting),
                    $latestAttemptUrl
                );

                $myScore = !empty($weighting) && 0 != intval($weighting) ? $score / $weighting : 0;

                //@todo this function slows the page
                if (is_int($userList)) {
                    $userList = [$userList];
                }

                $quizData[4] = ExerciseLib::get_exercise_result_ranking(
                    $myScore,
                    $exeId,
                    $exercices['id'],
                    $courseInfo['code'],
                    $sessionId,
                    $userList
                );
                $graph = self::generate_exercise_result_thumbnail_graph($toGraphExerciseResult[$exercices['id']]);
                $normalGraph = self::generate_exercise_result_graph($toGraphExerciseResult[$exercices['id']]);

                $quizData[6] = Display::url(
                    Display::img($graph, '', [], false),
                    $normalGraph,
                    ['id' => $exercices['id'], 'class' => 'expand-image']
                );
            }

            $quizzesTable->addRow($quizData);
        }

        return Display::div(
            $quizzesTable->toHtml(),
            ['class' => 'table-responsive']
        );
    }

    private static function generateLearningPathsTable(int $userId, array $courseInfo, int $sessionId = 0): string
    {
        $columnHeaders = [
            'lp' => get_lang('Learning paths'),
            'time' => get_lang('Time spent'),
            'progress' => get_lang('Progress'),
            'score' => get_lang('Score'),
            'best_score' => get_lang('Best score'),
            'last_connection' => get_lang('Latest login'),
        ];

        $trackingColumns = api_get_setting('session.tracking_columns', true);

        if (isset($trackingColumns['my_progress_lp'])) {
            $columnHeaders = array_filter(
                $columnHeaders,
                function ($columHeader, $key) use ($trackingColumns) {
                    if (!isset($trackingColumns['my_progress_lp'][$key])
                        || false == $trackingColumns['my_progress_lp'][$key]
                    ) {
                        return false;
                    }

                    return true;
                },
                ARRAY_FILTER_USE_BOTH
            );
        }

        if (true === api_get_configuration_value('student_follow_page_add_LP_subscription_info')) {
            $columnHeaders['student_follow_page_add_LP_subscription_info'] = get_lang('Unlock');
        }

        if ('true' === api_get_setting('lp.student_follow_page_add_lp_acquisition_info')) {
            $columnHeaders['student_follow_page_add_lp_acquisition_info'] = get_lang('Acquisition');
        }

        $addLpInvisibleCheckbox = api_get_setting('lp.student_follow_page_add_lp_invisible_checkbox');

        $columnHeadersKeys = array_keys($columnHeaders);

        $learningpathsTable = new SortableTableFromArray([], 0, 0, 'learningpaths');
        $learningpathsTable->setHeaders($columnHeaders);

        // LP table results
        $list = new LearnpathList(
            api_get_user_id(),
            $courseInfo,
            $sessionId,
            'resource.publishedOn',
            true,
            null,
            true
        );

        $lpList = $list->get_flat_list();

        if (empty($lpList)) {
            return Display::return_message(get_lang('No learning path'));
        }

        $webCodePath = api_get_path(WEB_CODE_PATH);

        foreach ($lpList as $lpId => $learnpath) {
            $learningpathData = [];

            if (!$learnpath['lp_visibility']) {
                continue;
            }

            if ($addLpInvisibleCheckbox) {
                if (!StudentFollowPage::isViewVisible($lpId, $userId, $courseInfo['real_id'], $sessionId)) {
                    continue;
                }
            }

            $url = $webCodePath.'lp/lp_controller.php?'
                .http_build_query(
                    ['cidReq' => $courseInfo['code'], 'id_session' => $sessionId, 'lp_id' => $lpId, 'action' => 'view']
                );

            if (in_array('lp', $columnHeadersKeys)) {
                if (0 == $learnpath['lp_visibility']) {
                    $learningpathData[] = $learnpath['lp_name'];
                } else {
                    $learningpathData[] = Display::url(
                        $learnpath['lp_name'],
                        $url,
                        ['target' => SESSION_LINK_TARGET]
                    );
                }
            }

            if (in_array('time', $columnHeadersKeys)) {
                $time_spent_in_lp = self::get_time_spent_in_lp(
                    $userId,
                    $courseInfo['code'],
                    [$lpId],
                    $sessionId
                );

                $learningpathData[] = api_time_to_hms($time_spent_in_lp);
            }

            if (in_array('progress', $columnHeadersKeys)) {
                $progress = self::get_avg_student_progress(
                    $userId,
                    $courseInfo['code'],
                    [$lpId],
                    $sessionId
                );

                if (is_numeric($progress)) {
                    $progress = sprintf(get_lang('%s %%'), $progress);
                }

                $learningpathData[] = $progress;
            }

            if (in_array('score', $columnHeadersKeys)) {
                $percentage_score = self::get_avg_student_score(
                    $userId,
                    $courseInfo['code'],
                    [$lpId],
                    $sessionId
                );

                if (is_numeric($percentage_score)) {
                    $percentage_score = sprintf(get_lang('%s %%'), $percentage_score);
                } else {
                    $percentage_score = sprintf(get_lang('%s %%'), 0);
                }

                $learningpathData[] = $percentage_score;
            }

            if (in_array('best_score', $columnHeadersKeys)) {
                $bestScore = self::get_avg_student_score(
                    $userId,
                    $courseInfo['code'],
                    [$lpId],
                    $sessionId,
                    false,
                    false,
                    true
                );

                if (is_numeric($bestScore)) {
                    $bestScore = sprintf(get_lang('%s %%'), $bestScore);
                } else {
                    $bestScore = '-';
                }

                $learningpathData[] = $bestScore;
            }

            if (in_array('last_connection', $columnHeadersKeys)) {
                $lastConnectionInLp = self::get_last_connection_time_in_lp(
                    $userId,
                    $courseInfo['code'],
                    $lpId,
                    $sessionId
                );

                $lastConnection = '-';

                if (!empty($lastConnectionInLp)) {
                    $lastConnection = api_convert_and_format_date($lastConnectionInLp, DATE_TIME_FORMAT_LONG);
                }

                $learningpathData[] = $lastConnection;
            }

            if (in_array('student_follow_page_add_LP_subscription_info', $columnHeadersKeys)) {
                $learningpathData[] = StudentFollowPage::getLpSubscription(
                    $learnpath,
                    $userId,
                    $courseInfo['real_id'],
                    $sessionId
                );
            }

            if (in_array('student_follow_page_add_lp_acquisition_info', $columnHeadersKeys)) {
                $learningpathData[] = StudentFollowPage::getLpAcquisition(
                    $learnpath,
                    $userId,
                    $courseInfo['real_id'],
                    $sessionId
                );
            }

            $learningpathsTable->addRow($learningpathData);
        }

        return Display::div(
            $learningpathsTable->toHtml(),
            ['class' => 'table-responsive']
        );
    }

    /**
     * Counts the number of assignments for a given course, session, and group.
     *
     * @param int $courseId
     * @param int|null $sessionId
     * @param int|null $groupId
     *
     * @return int The number of assignments.
     */
    public static function countAssignments(int $courseId, ?int $sessionId = null, ?int $groupId = null): int
    {
        $repo = Container::getAssignmentRepository();

        $course = api_get_course_entity($courseId);
        $session = api_get_session_entity($sessionId);
        $group = api_get_group_entity($groupId);

        $qb = $repo->getResourcesByCourse($course, $session, $group);
        $qb->select('COUNT(resource.iid)');

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Counts the number of forum posts for a given course, session, and group.
     *
     * @param int $courseId
     * @param int|null $sessionId
     * @param int|null $groupId
     *
     * @return int The number of forum posts.
     */
    public static function countStudentMessages(int $courseId, ?int $sessionId = null, ?int $groupId = null): int
    {
        $repo = Container::getForumPostRepository();

        $course = api_get_course_entity($courseId);
        $session = api_get_session_entity($sessionId);
        $group = api_get_group_entity($groupId);

        $qb = $repo->getResourcesByCourse($course, $session, $group);
        $qb->select('COUNT(resource.iid)');

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * It gets the last finalization date of learnpaths in a course.
     *
     * @return string finalization date formatted or false if it is empty.
     */
    public static function getCourseLpFinalizationDate(
        int $userId,
        int $courseId,
        int $sessionId,
        bool $convertDate = true
    ) {
        $tblLpView = Database::get_course_table(TABLE_LP_VIEW);
        $tblLpItem = Database::get_course_table(TABLE_LP_ITEM);
        $tblLpItemView = Database::get_course_table(TABLE_LP_ITEM_VIEW);
        $qb = self::dbalQueryBuilder()
            ->select('liv.start_time')
            ->from($tblLpItemView, 'liv')
            ->innerJoin('liv', $tblLpView, 'lv', 'lv.iid = liv.lp_view_id')
            ->innerJoin('liv', $tblLpItem, 'li', 'li.iid = liv.lp_item_id')
            ->where('lv.user_id = :userId')
            ->andWhere('lv.c_id = :courseId')
            ->andWhere('li.item_type = :finalType')
            ->andWhere("liv.status = 'completed'")
            ->setParameter('userId', $userId)
            ->setParameter('courseId', $courseId)
            ->setParameter('finalType', TOOL_LP_FINAL_ITEM)
            ->orderBy('liv.start_time', 'DESC')
            ->setMaxResults(1);
        // Outside a session the column is NULL (nullable FK), legacy rows may hold 0.
        SessionConditionHelper::applyToDbal($qb, $sessionId, false, 'lv.session_id');

        $startTime = $qb->executeQuery()->fetchOne();
        // The Unix time is rendered in UTC here: FROM_UNIXTIME used the time zone of the database session.
        $lpFinalDate = false === $startTime || null === $startTime ? null : gmdate('Y-m-d H:i:s', (int) $startTime);

        if (empty($lpFinalDate)) {
            return false;
        }

        if ($convertDate) {
            return api_convert_and_format_date($lpFinalDate, DATE_FORMAT_SHORT);
        }

        return $lpFinalDate;
    }

    /**
     * It gets the last finalization date of exercises in a course.
     *
     * @return string finalization date formatted or false if it is empty.
     */
    public static function getCourseQuizLastFinalizationDate(
        int $userId,
        int $courseId,
        int $sessionId,
        bool $convertDate = true
    ) {
        $tblTrackExercise = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        // Outside a session the column is NULL (nullable FK), legacy rows may hold 0.
        $qb = self::dbalQueryBuilder()
            ->select('ex.exe_date')
            ->from($tblTrackExercise, 'ex')
            ->where('ex.c_id = :courseId')
            ->andWhere('ex.exe_user_id = :userId')
            ->andWhere("ex.status IN ('', 'completed')")
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $userId)
            ->orderBy('ex.exe_date', 'DESC')
            ->setMaxResults(1);
        self::andSessionCondition($qb, $sessionId, 'ex.session_id');
        $exeDate = $qb->executeQuery()->fetchOne();

        if (empty($exeDate)) {
            return false;
        }

        if ($convertDate) {
            return api_convert_and_format_date($exeDate, DATE_FORMAT_SHORT);
        }

        return $exeDate;
    }

    /**
     * Return the total time spent in courses (no the total in platform), in whole hours.
     *
     * @param int|null $maxTimeSpent cap of each access in hours; null uses tracking.max_time_spent_per_session_threshold
     *
     * @return int
     * @throws \Doctrine\DBAL\Exception
     * @throws Exception
     */
    public static function getTotalTimeSpentInCourses(
        string $dateFrom = '',
        string $dateUntil = '',
        ?int $maxTimeSpent = null
    ): int {
        $maxSeconds = null !== $maxTimeSpent
            ? max(0, $maxTimeSpent) * 3600
            : SessionTimeLimit::secondsForMinutes((int) api_get_setting('tracking.max_time_spent_per_session_threshold'));
        $durationSql = SessionTimeLimit::sqlForSecondsWithDialect(
            ReportSqlDialect::fromConnection(Container::getEntityManager()->getConnection()),
            'u.login_course_date',
            'u.logout_course_date',
            $maxSeconds
        );
        $qb = self::dbalQueryBuilder()
            ->select('SUM('.$durationSql.') AS diff')
            ->from(Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS), 'u');
        $urlId = (new AccessUrlReportScope(Container::getAccessUrlUtil()))->getScopeUrlId();
        if (null !== $urlId) {
            $qb->innerJoin('u', Database::get_main_table(TABLE_MAIN_ACCESS_URL_REL_USER), 'url_users', 'u.user_id = url_users.user_id')
                ->andWhere('url_users.access_url_id = :urlId')
                ->setParameter('urlId', $urlId);
        }
        if (!empty($dateFrom) && !empty($dateUntil)) {
            $qb->andWhere('(u.login_course_date >= :dateFrom AND u.logout_course_date <= :dateUntil)')
                ->setParameter('dateFrom', $dateFrom)
                ->setParameter('dateUntil', $dateUntil);
        }
        $row = $qb->executeQuery()->fetchAssociative();
        $seconds = (int) ($row['diff'] ?? 0);

        return intdiv(max(0, $seconds), 3600);
    }

    public static function countSessionsPerStudent(int $userId): int
    {
        $tblSessionUser = Database::get_main_table(TABLE_MAIN_SESSION_USER);

        return (int) self::dbalQueryBuilder()
            ->select('COUNT(DISTINCT id)')
            ->from($tblSessionUser)
            ->where('relation_type = :student')
            ->andWhere('user_id = :userId')
            ->setParameter('student', SessionEntity::STUDENT)
            ->setParameter('userId', $userId)
            ->executeQuery()
            ->fetchOne();
    }

    private static function cleanUserIdList(array $userIdList): array
    {
        $userIdList = array_map('intval', $userIdList);
        $userIdList = array_filter($userIdList, static fn (int $userId): bool => $userId > 0);

        return array_values(array_unique($userIdList));
    }

    /**
     * The learning paths listed by the "current courses" report of a course: the ones published in the base course
     * (or in the session), and, when there are none, the ones that have tracking views of the context.
     *
     * @return array<int, array{iid: int, title: string}>
     */
    public static function getReportLearningPaths(int $courseId, int $sessionId = 0): array
    {
        $em = Container::getEntityManager();
        $qb = $em->createQueryBuilder()
            ->select('lp.iid AS iid', 'lp.title AS title')
            ->from(CLp::class, 'lp')
            ->where(
                'EXISTS (SELECT 1 FROM '.ResourceLink::class.' rl WHERE rl.resourceNode = lp.resourceNode'
                .' AND rl.deletedAt IS NULL AND IDENTITY(rl.course) = :courseId AND '
                .(0 === $sessionId ? 'rl.session IS NULL' : 'IDENTITY(rl.session) = :sessionId').')'
            )
            ->orderBy('lp.iid')
            ->setParameter('courseId', $courseId);
        if (0 !== $sessionId) {
            $qb->setParameter('sessionId', $sessionId);
        }
        $rows = $qb->getQuery()->getArrayResult();
        if ([] !== $rows) {
            return $rows;
        }

        return $em->createQueryBuilder()
            ->select('DISTINCT lp.iid AS iid', 'lp.title AS title')
            ->from(CLpView::class, 'v')
            ->innerJoin('v.lp', 'lp')
            ->where('IDENTITY(v.course) = :courseId')
            ->andWhere('(IDENTITY(v.session) = :sessionId OR v.session IS NULL)')
            ->orderBy('lp.iid')
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Per (learning path, user): the best progress of the views and the time spent in all their items.
     *
     * @param int[] $lpIds
     * @param int[] $userIds
     *
     * @return array<int, array{lp_id: int, user_id: int, progress: int, total_time: int}>
     */
    public static function getReportLearningPathUserStats(int $courseId, int $sessionId, array $lpIds, array $userIds): array
    {
        if ([] === $lpIds || [] === $userIds) {
            return [];
        }

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'IDENTITY(v.lp) AS lp_id',
                'IDENTITY(v.user) AS user_id',
                'COALESCE(MAX(v.progress), 0) AS progress',
                'COALESCE(SUM(iv.totalTime), 0) AS total_time'
            )
            ->from(CLpView::class, 'v')
            ->leftJoin(CLpItemView::class, 'iv', 'WITH', 'iv.view = v')
            ->where('IDENTITY(v.course) = :courseId')
            ->andWhere('(IDENTITY(v.session) = :sessionId OR v.session IS NULL)')
            ->andWhere('IDENTITY(v.lp) IN (:lpIds)')
            ->andWhere('IDENTITY(v.user) IN (:userIds)')
            ->groupBy('v.lp')
            ->addGroupBy('v.user')
            ->orderBy('v.lp')
            ->addOrderBy('v.user')
            ->setParameter('courseId', $courseId)
            ->setParameter('sessionId', $sessionId)
            ->setParameter('lpIds', array_map('intval', $lpIds))
            ->setParameter('userIds', array_map('intval', $userIds))
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => [
                'lp_id' => (int) $row['lp_id'],
                'user_id' => (int) $row['user_id'],
                'progress' => (int) $row['progress'],
                'total_time' => (int) $row['total_time'],
            ],
            $rows
        );
    }

    /**
     * How many items of each type a learning path has.
     *
     * @return array<string, int>
     */
    public static function getLearningPathItemTypeCounts(int $lpId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('i.itemType AS item_type', 'COUNT(i.iid) AS nb')
            ->from(CLpItem::class, 'i')
            ->where('IDENTITY(i.lp) = :lpId')
            ->groupBy('i.itemType')
            ->orderBy('i.itemType')
            ->setParameter('lpId', $lpId)
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['item_type']] = (int) $row['nb'];
        }

        return $counts;
    }
}
