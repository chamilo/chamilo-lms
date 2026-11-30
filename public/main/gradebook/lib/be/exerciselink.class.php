<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\SessionConditionHelper;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Doctrine\DBAL\ArrayParameterType;

/**
 * Class ExerciseLink
 * Defines a gradebook ExerciseLink object.
 *
 * @author Bert Steppé
 */
class ExerciseLink extends AbstractLink
{
    private const COURSE_COMPLETION_RULE_FIELD_VARIABLE = 'course_completion_rule';
    private const COURSE_COMPLETION_RULE_VERSION = 1;

    /** @var array<int, array<int, list<int>>> */
    private static array $completionTrackingIdsByCourse = [];

    public $checkBaseExercises = false;
    private $exercise_data = [];
    private $is_hp;

    /**
     * @param int $hp
     */
    public function __construct($hp = 0)
    {
        parent::__construct();
        $this->set_type(LINK_EXERCISE);
        $this->is_hp = $hp;
        if (1 == $this->is_hp) {
            $this->set_type(LINK_HOTPOTATOES);
        }
    }

    /**
     * Generate an array of all exercises available.
     *
     * @param bool $getOnlyHotPotatoes
     *
     * @return array 2-dimensional array - every element contains 2 subelements (id, name)
     */
    public function get_all_links($getOnlyHotPotatoes = false)
    {
        if (empty($this->getCourseId())) {
            return [];
        }
        $sessionId = $this->get_session_id();
        if (empty($sessionId)) {
            $session_condition = api_get_session_condition(0, true);
        } else {
            $session_condition = api_get_session_condition($sessionId, true, true);
        }

        // @todo
        $uploadPath = null;
        $repo = Container::getQuizRepository();
        $course = api_get_course_entity($this->course_id);
        $session = api_get_session_entity($sessionId);

        $qb = $repo->findAllByCourse($course, $session, null, true, false);
        /** @var CQuiz[] $exercises */
        $exercises = $qb->getQuery()->getResult();
        $cats = [];
        if (!empty($exercises)) {
            foreach ($exercises as $exercise) {
                $cats[] = [$exercise->getIid(), $exercise->getTitle()];
            }
        }

        $exerciseInLP = Container::getEntityManager()->createQueryBuilder()
            ->select('e.iid AS iid', 'e.title AS title')
            ->from(CQuiz::class, 'e')
            ->innerJoin(CLpItem::class, 'i', 'WITH', 'e.iid = i.path')
            ->where('i.itemType = :itemType')
            ->setParameter('itemType', 'quiz')
            ->getQuery()
            ->getArrayResult();

        if (!empty($exerciseInLP)) {
            foreach ($exerciseInLP as $exercise) {
                $cats[] = [
                    $exercise['iid'],
                    $exercise['title'].' ('.get_lang('Learning path').')',
                ];
            }
        }

        return $cats;
    }

    /**
     * Has anyone done this exercise yet ?
     * @throws Exception
     */
    public function has_results()
    {
        $tbl_stats = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        $sessionId = $this->get_session_id();
        $course_id = ($this->getCourseId());

        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('count(exe_id) AS number')
            ->from($tbl_stats)
            ->where('c_id = :course_id')
            ->andWhere('exe_exo_id = :exercise_id')
            ->setParameter('course_id', $course_id)
            ->setParameter('exercise_id', (int) $this->get_ref_id());
        SessionConditionHelper::applyToDbal($qb, (int) $sessionId);
        $number = Database::fetch_row($qb->executeQuery());

        return 0 != $number[0];
    }

    /**
     * Get the score of this exercise. Only the first attempts are taken into account.
     *
     * @param int    $studentId (default: all students who have results then the average is returned)
     * @param string $type
     *
     * @return array (score, max) if student is given
     *               array (sum of scores, number of scores) otherwise
     *               or null if no scores available
     */
    public function calc_score($studentId = null, $type = null)
    {
        $allowStats = ('true' === api_get_setting('gradebook.allow_gradebook_stats'));
        if ($allowStats) {
            $link = $this->entity;
            if (!empty($link)) {
                $weight = $link->getScoreWeight();

                switch ($type) {
                    case 'best':
                        $bestResult = $link->getBestScore();

                        return [$bestResult, $weight];

                        break;
                    case 'average':
                        $count = count($link->getUserScoreList());
                        //$count = count($this->getStudentList());
                        if (empty($count)) {
                            return [0, $weight];
                        }
                        $sumResult = array_sum($link->getUserScoreList());

                        return [$sumResult / $count, $weight];

                        break;
                    case 'ranking':
                        return [null, null];
                        break;
                    default:
                        if (!empty($studentId)) {
                            $scoreList = $link->getUserScoreList();
                            $result = [0, $weight];
                            if (isset($scoreList[$studentId])) {
                                $result = [$scoreList[$studentId], $weight];
                            }

                            return $result;
                        } else {
                            $studentCount = count($this->getStudentList());
                            $sumResult = array_sum($link->getUserScoreList());
                            $result = [$sumResult, $studentCount];
                        }

                        return $result;
                        break;
                }
            }
        }

        $tblStats = Database::get_main_table(TABLE_STATISTIC_TRACK_E_EXERCISES);
        $tblHp = Database::get_main_table(TABLE_STATISTIC_TRACK_E_HOTPOTATOES);
        $tblDoc = Database::get_course_table(TABLE_DOCUMENT);

        /* the following query should be similar (in conditions) to the one used
        in exercise/exercise.php, look for note-query-exe-results marker*/
        $sessionId = $this->get_session_id();
        $courseId = $this->getCourseId();
        $exerciseData = $this->get_exercise_data();
        $exerciseId = isset($exerciseData['iid']) ? (int) $exerciseData['iid'] : 0;
        $studentId = (int) $studentId;

        if (empty($exerciseId)) {
            return null;
        }

        $completionTrackingIds = $this->getConfiguredCompletionTrackingIds($courseId, $exerciseId);
        $completionCacheKey = empty($completionTrackingIds)
            ? 'standard'
            : 'configured:'.implode('-', $completionTrackingIds);

        $key = 'exercise_link_id:'.
            $this->get_id().
            'exerciseId:'.$exerciseId.'student:'.$studentId.'session:'.$sessionId.'courseId:'.$courseId.'type:'.$type.
            'completion:'.$completionCacheKey;

        $useCache = ('true' === api_get_setting('gradebook.gradebook_use_apcu_cache'));
        $cacheAvailable = api_get_configuration_value('apc') && $useCache;
        $cacheDriver = null;
        if ($cacheAvailable) {
            $cache = new \Symfony\Component\Cache\Adapter\ApcuAdapter();
            if ($cache->hasItem($key)) {
                return $cache->getItem($key)->get();
            }
        }

        $exercise = new Exercise($courseId);
        $exercise->read($exerciseId);

        $qb = null;
        $sql = null;
        if (!$this->is_hp) {
            $qb = Database::getManager()->getConnection()->createQueryBuilder()
                ->select('*')
                ->from($tblStats)
                ->where("status <> 'incomplete'")
                ->andWhere('c_id = :course_id')
                ->setParameter('course_id', (int) $courseId);
            if (!empty($completionTrackingIds)) {
                $qb->andWhere('exe_exo_id IN (:tracking_ids)')
                    ->setParameter('tracking_ids', array_map('intval', $completionTrackingIds), ArrayParameterType::INTEGER);
                SessionConditionHelper::applyToDbal($qb, $sessionId > 0 ? (int) $sessionId : 0);
            } elseif (false == $exercise->exercise_was_added_in_lp) {
                $qb->andWhere('exe_exo_id = :exercise_id')
                    ->andWhere('orig_lp_id = 0')
                    ->andWhere('orig_lp_item_id = 0')
                    ->setParameter('exercise_id', $exerciseId);
                SessionConditionHelper::applyToDbal($qb, (int) $sessionId);
            } else {
                $lpCondition = null;
                if (!empty($exercise->lpList)) {
                    //$lpId = $exercise->getLpBySession($sessionId);
                    $lpList = [];
                    foreach ($exercise->lpList as $lpData) {
                        if ($this->checkBaseExercises) {
                            if (0 === (int) ($lpData['session_id'] ?? 0)) {
                                $lpList[] = $lpData['lp_id'];
                            }
                        } else {
                            if (in_array('session_id', $lpData) && (int) $lpData['session_id'] == $sessionId) {
                                $lpList[] = $lpData['lp_id'];
                            }
                        }
                    }

                    if (empty($lpList) && !empty($sessionId)) {
                        // Check also if an LP was added in the base course.
                        foreach ($exercise->lpList as $lpData) {
                            if (0 === (int) ($lpData['session_id'] ?? 0)) {
                                $lpList[] = $lpData['lp_id'];
                            }
                        }
                    }

                    // Legacy compared against the quoted ids: a non numeric id is the same as 0 for the column.
                    $lpIds = array_map('intval', $lpList);
                    if (empty($lpIds)) {
                        $qb->andWhere('orig_lp_id = 0');
                    } else {
                        $qb->andWhere('(orig_lp_id = 0 OR orig_lp_id IN (:lp_ids))')
                            ->setParameter('lp_ids', $lpIds, ArrayParameterType::INTEGER);
                    }
                }

                $qb->andWhere('exe_exo_id = :exercise_id')
                    ->andWhere('session_id = :session_id')
                    ->setParameter('exercise_id', $exerciseId)
                    ->setParameter('session_id', (int) $sessionId);
            }

            if (!empty($studentId) && 'ranking' !== $type) {
                $qb->andWhere('exe_user_id = :student_id')->setParameter('student_id', $studentId);
            }
            if (!empty($completionTrackingIds)) {
                $qb->orderBy('CASE WHEN max_score > 0 THEN score / max_score ELSE 0 END', 'DESC')
                    ->addOrderBy('exe_id', 'DESC');
            } else {
                $qb->orderBy('exe_id', 'DESC');
            }
        } else {
            $sql = "SELECT * FROM $tblHp hp
                    INNER JOIN $tblDoc doc
                    ON (hp.title = doc.path)
                    WHERE doc.iid = $exerciseId";

            if (!empty($studentId)) {
                $sql .= " AND hp.exe_user_id = $studentId ";
            }
        }

        // The hotpotatoes query is run through a closure so that both branches can be executed twice.
        // TODO(db-neutral): hotpotatoes branch kept raw and DEAD, candidate for removal. It cannot work in 3.x:
        // (1) c_document has no "path" column; (2) get_exercise_data() has its hot potatoes branch commented out, so
        // for is_hp the exercise id is 0 and calc_score() returns null before reaching it; (3) nothing writes
        // track_e_hotpotatoes any more (the tool now records launches/completions in hotpotatoes_attempt, with no
        // score), so there is no score/weight to compute; (4) the link type is no longer offered in LinkForm.
        $runQuery = static fn () => null !== $qb ? $qb->executeQuery() : Database::query((string) $sql);
        $scores = $runQuery();

        if (isset($studentId) && empty($type)) {
            // for 1 student
            if ($data = Database::fetch_assoc($scores)) {
                $attempts = $runQuery();
                $counter = 0;
                while ($attempt = Database::fetch_array($attempts)) {
                    $counter++;
                }
                $result = [$data['score'], $data['max_score'], $data['exe_date'], $counter];
                if ($cacheAvailable) {
                    $cacheItem = $cache->getItem($key);
                    $cacheItem->set($result);
                    $cache->save($cacheItem);
                }

                return $result;
            } else {
                if ($cacheAvailable) {
                    $cacheItem = $cache->getItem($key);
                    $cacheItem->set(null);
                    $cache->save($cacheItem);
                }

                return null;
            }
        } else {
            // all students -> get average
            // normal way of getting the info
            $students = []; // user list, needed to make sure we only
            // take first attempts into account
            $student_count = 0;
            $sum = 0;
            $bestResult = 0;
            $weight = 0;
            $sumResult = 0;
            $studentList = $this->getStudentList();
            $studentIdList = [];
            if (!empty($studentList)) {
                $studentIdList = array_column($studentList, 'user_id');
            }

            while ($data = Database::fetch_assoc($scores)) {
                // Only take into account users in the current student list.
                if (!empty($studentIdList)) {
                    if (!in_array($data['exe_user_id'], $studentIdList)) {
                        continue;
                    }
                }

                if (!isset($students[$data['exe_user_id']])) {
                    if (0 != $data['max_score']) {
                        $students[$data['exe_user_id']] = $data['score'];
                        $student_count++;
                        if ($data['score'] > $bestResult) {
                            $bestResult = $data['score'];
                        }
                        $sum += $data['score'] / $data['max_score'];
                        $sumResult += $data['score'];
                        $weight = $data['max_score'];
                    }
                }
            }

            if (0 == $student_count) {
                if ($cacheAvailable) {
                    $cacheItem = $cache->getItem($key);
                    $cacheItem->set(null);
                    $cache->save($cacheItem);
                }

                return null;
            } else {
                switch ($type) {
                    case 'best':
                        $result = [$bestResult, $weight];
                        if ($cacheAvailable) {
                            $cacheItem = $cache->getItem($key);
                            $cacheItem->set($result);
                            $cache->save($cacheItem);
                        }

                        return $result;
                    case 'average':
                        $count = count($this->getStudentList());
                        if (empty($count)) {
                            $result = [0, $weight];
                            if ($cacheAvailable) {
                                $cacheItem = $cache->getItem($key);
                                $cacheItem->set($result);
                                $cache->save($cacheItem);
                            }

                            return $result;
                        }

                        $result = [$sumResult / $count, $weight];

                        if ($cacheAvailable) {
                            $cacheItem = $cache->getItem($key);
                            $cacheItem->set($result);
                            $cache->save($cacheItem);
                        }

                        return $result;
                    case 'ranking':
                        $ranking = AbstractLink::getCurrentUserRanking($studentId, $students);
                        if ($cacheAvailable) {
                            $cacheItem = $cache->getItem($key);
                            $cacheItem->set($ranking);
                            $cache->save($cacheItem);
                        }

                        return $ranking;
                    default:
                        $result = [$sum, $student_count];
                        if ($cacheAvailable) {
                            $cacheItem = $cache->getItem($key);
                            $cacheItem->set($result);
                            $cache->save($cacheItem);
                        }

                        return $result;
                }
            }
        }
    }

    /**
     * Get the migrated exercise or learning path URL used by the gradebook.
     * The legacy jump page remains available only as a compatibility fallback.
     */
    public function get_link()
    {
        $sessionId = (int) $this->get_session_id();
        $courseId = (int) $this->getCourseId();
        $data = $this->get_exercise_data();
        $exerciseId = (int) ($data['iid'] ?? 0);
        $path = (string) ($data['path'] ?? '');
        $course = api_get_course_entity($courseId);
        $courseNodeId = (int) ($course?->getResourceNode()?->getId() ?? 0);

        if ($courseNodeId > 0 && $exerciseId > 0) {
            $lpList = Exercise::getLpListFromExercise($exerciseId, $courseId);
            if (1 === count($lpList)) {
                $firstLp = reset($lpList);
                $lpId = (int) ($firstLp['lp_id'] ?? 0);
                $itemId = (int) ($firstLp['item_id'] ?? 0);

                if ($lpId > 0) {
                    $params = [
                        'cid' => $courseId,
                        'sid' => $sessionId,
                        'gid' => (int) api_get_group_id(),
                        'gradebook' => 1,
                        'origin' => 'gradebook',
                        'isStudentView' => 'true',
                    ];
                    if ($itemId > 0) {
                        $params['item_id'] = $itemId;
                    }

                    return rtrim(api_get_path(WEB_PATH), '/').'/resources/lp/'
                        .$courseNodeId.'/'.$lpId.'/runtime?'.http_build_query($params);
                }
            }

            $vueUrl = ExerciseLib::buildVueOverviewUrl(
                $exerciseId,
                [
                    'gradebook' => 'view',
                    'origin' => 'gradebook',
                ],
                $courseId,
                $sessionId,
                (int) api_get_group_id()
            );
            if (null !== $vueUrl) {
                return $vueUrl;
            }
        }

        return api_get_path(WEB_CODE_PATH).'gradebook/exercise_jump.php?'
            .http_build_query(
                [
                    'path' => $path,
                    'sid' => $sessionId,
                    'cid' => $courseId,
                    'gradebook' => 'view',
                    'exerciseId' => $exerciseId,
                    'type' => $this->get_type(),
                ]
            );
    }

    /**
     * Get name to display: same as exercise title.
     */
    public function get_name()
    {
        $data = $this->get_exercise_data();

        return $data['title'];
    }

    public function getLpListToString()
    {
        $data = $this->get_exercise_data();
        $lpList = Exercise::getLpListFromExercise($data['iid'], $this->getCourseId());
        $lpListToString = '';
        if (!empty($lpList)) {
            foreach ($lpList as &$list) {
                $list['name'] = Display::label($list['name'], 'warning');
            }
            $lpListToString = implode('&nbsp;', array_column($lpList, 'name'));
        }

        return $lpListToString;
    }

    /**
     * Get description to display: same as exercise description.
     */
    public function get_description()
    {
        $data = $this->get_exercise_data();

        return isset($data['description']) ? $data['description'] : null;
    }

    /**
     * Check if this still links to an exercise.
     */
    public function is_valid_link()
    {
        $exerciseData = $this->get_exercise_data();

        return !empty($exerciseData);
    }

    /**
     * @return string
     */
    public function get_type_name()
    {
        if (1 == $this->is_hp) {
            return 'HotPotatoes';
        }

        return get_lang('Tests');
    }

    public function needs_name_and_description()
    {
        return false;
    }

    public function needs_max()
    {
        return false;
    }

    public function needs_results()
    {
        return false;
    }

    public function is_allowed_to_change_name()
    {
        return false;
    }

    /**
     * @return string
     */
    public function get_icon_name()
    {
        return 'exercise';
    }

    /**
     * @param bool $hp
     */
    public function setHp($hp)
    {
        $this->hp = $hp;
    }

    public function getBestScore()
    {
        return $this->getStats('best');
    }

    public function getStats($type)
    {
        switch ($type) {
            case 'best':
                break;
        }
    }


    /**
     * Check whether this exercise link uses completion-rule tracking IDs.
     */
    public function hasConfiguredCompletionTrackingIds(): bool
    {
        $courseId = (int) $this->getCourseId();
        $exerciseData = $this->get_exercise_data();
        $exerciseId = isset($exerciseData['iid']) ? (int) $exerciseData['iid'] : 0;

        return [] !== $this->getConfiguredCompletionTrackingIds($courseId, $exerciseId);
    }

    /**
     * Return all tracking exercise IDs configured for the current gradebook
     * exercise. The current and legacy IDs can coexist after a normalized
     * migration, so configured completion rules define the accepted set.
     *
     * @return list<int>
     */
    private function getConfiguredCompletionTrackingIds(int $courseId, int $exerciseId): array
    {
        if ($courseId <= 0 || $exerciseId <= 0) {
            return [];
        }

        if (!array_key_exists($courseId, self::$completionTrackingIdsByCourse)) {
            self::$completionTrackingIdsByCourse[$courseId] = $this->loadCompletionTrackingIds($courseId);
        }

        return self::$completionTrackingIdsByCourse[$courseId][$exerciseId] ?? [];
    }

    /** @return array<int, list<int>> */
    private function loadCompletionTrackingIds(int $courseId): array
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('v.fieldValue AS field_value')
            ->from(ExtraFieldValues::class, 'v')
            ->innerJoin('v.field', 'f')
            ->where('f.itemType = :itemType')
            ->andWhere('f.variable = :variable')
            ->andWhere('v.itemId = :courseId')
            ->orderBy('v.id', 'ASC')
            ->setParameter('itemType', ExtraField::COURSE_FIELD_TYPE)
            ->setParameter('variable', self::COURSE_COMPLETION_RULE_FIELD_VARIABLE)
            ->setParameter('courseId', $courseId)
            ->getQuery()
            ->getArrayResult();

        if (1 !== count($rows)) {
            return [];
        }

        $row = $rows[0];
        $rule = json_decode((string) ($row['field_value'] ?? ''), true);

        if (!is_array($rule)
            || self::COURSE_COMPLETION_RULE_VERSION !== (int) ($rule['version'] ?? 0)
            || true !== ($rule['migration_complete'] ?? false)
            || !isset($rule['components'])
            || !is_array($rule['components'])
        ) {
            return [];
        }

        $trackingIdsByExercise = [];
        foreach ($rule['components'] as $component) {
            if (!is_array($component) || 'exercise' !== ($component['type'] ?? null)) {
                continue;
            }

            $resourceId = (int) ($component['resource_id'] ?? 0);
            if ($resourceId <= 0) {
                continue;
            }

            $trackingIds = [$resourceId];
            if (isset($component['tracking_resource_ids']) && is_array($component['tracking_resource_ids'])) {
                foreach ($component['tracking_resource_ids'] as $trackingId) {
                    $trackingId = (int) $trackingId;
                    if ($trackingId > 0) {
                        $trackingIds[] = $trackingId;
                    }
                }
            }

            $trackingIdsByExercise[$resourceId] = array_values(array_unique($trackingIds));
        }

        return $trackingIdsByExercise;
    }

    /**
     * Lazy load function to get the database contents of this exercise.
     */
    public function get_exercise_data()
    {
        $exerciseId = $this->get_ref_id();

        if (empty($this->exercise_data)) {
            if (1 == $this->is_hp) {
                /*$sql = "SELECT * FROM $table ex
                    INNER JOIN $tableItemProperty ip
                    ON (ip.ref = ex.id AND ip.c_id = ex.c_id)
                    WHERE
                        ip.c_id = $this->course_id AND
                        ex.c_id = $this->course_id AND
                        ip.ref = $exerciseId AND
                        ip.tool = '".TOOL_DOCUMENT."' AND
                        ex.path LIKE '%htm%' AND
                        ex.path LIKE '%HotPotatoes_files%' AND
                        ip.visibility = 1";
                $result = Database::query($sql);
                $this->exercise_data = Database::fetch_array($result);*/
            } else {
                // The legacy "try with iid, then with id" fallback ran the same iid query twice.
                $row = Container::getEntityManager()->createQueryBuilder()
                    ->select('q.iid AS iid', 'q.title AS title', 'q.description AS description')
                    ->from(CQuiz::class, 'q')
                    ->where('q.iid = :exerciseId')
                    ->setParameter('exerciseId', (int) $exerciseId)
                    ->getQuery()
                    ->getOneOrNullResult();
                $this->exercise_data = $row ?? false;
            }
        }

        if (empty($this->exercise_data)) {
            return false;
        }

        return $this->exercise_data;
    }
}
