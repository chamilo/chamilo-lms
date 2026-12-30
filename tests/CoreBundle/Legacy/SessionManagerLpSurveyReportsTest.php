<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\GridFilter;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyAnswer;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use LearnpathList;
use SessionManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The learning path progress report and the survey overview of a session (jqGrid lists of model.ajax.php), and the
 * lesson list they build their columns from. Fixtures start with "lps_".
 *
 * The lessons are the learning paths PUBLISHED in the course as seen from the session (the link visibility: a hidden
 * or deleted link does not count) and are keyed by learning path iid, the value stored in c_lp_view.lp_id.
 */
final class SessionManagerLpSurveyReportsTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/inc/lib/sessionmanager.lib.php');
        $request->setSession($session);
        Container::setRequest($request);
    }

    private function conn(): Connection
    {
        return Database::getManager()->getConnection();
    }

    private function gridOptions(?array $order = null, ?array $limit = null, ?array $search = null, array $rules = []): array
    {
        $options = [
            'filters' => array_map(static fn (array $rule): GridFilter => new GridFilter(...$rule), $rules),
            'group_operator' => 'AND',
            'search_filter' => null !== $search ? new GridFilter(...$search) : null,
        ];
        if (null !== $order) {
            $options['order'] = $order;
        }
        if (null !== $limit) {
            $options['limit'] = $limit;
        }

        return $options;
    }

    private function learner(string $username, string $firstname, string $lastname): User
    {
        $user = $this->createUser($username);
        $this->conn()->executeStatement('UPDATE user SET firstname = ?, lastname = ? WHERE id = ?', [$firstname, $lastname, $user->getId()]);

        return $user;
    }

    private function enrol(SessionEntity $session, Course $course, User $user, int $status = 0): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course_rel_user (session_id, c_id, user_id, status, visibility, legal_agreement, progress)
             VALUES (?, ?, ?, ?, 1, 0, 0)',
            [$session->getId(), $course->getId(), $user->getId(), $status]
        );
    }

    /**
     * @return array{0: Course, 1: SessionEntity, 2: array<string, User>}
     */
    private function classroom(string $tag): array
    {
        $course = $this->createCourse($tag.'_course');
        $session = $this->createSession($tag.'_session');
        $this->conn()->executeStatement(
            'INSERT INTO session_rel_course (session_id, c_id, position, nbr_users) VALUES (?, ?, 0, 0)',
            [$session->getId(), $course->getId()]
        );
        $learners = [];
        foreach ([['alpha', 'Ann', 'Zed'], ['beta', 'Bob', 'Yan'], ['gamma', 'Cyd', 'Xia']] as [$name, $first, $last]) {
            $learners[$name] = $this->learner($tag.'_'.$name, $first, $last);
            $this->enrol($session, $course, $learners[$name]);
        }
        $this->enrol($session, $course, $this->learner($tag.'_coach', 'Cora', 'Wu'), 2);
        // A learner of the same course in another session: never in the reports of this session.
        $this->enrol($this->createSession($tag.'_elsewhere_session'), $course, $this->learner($tag.'_zulu', 'Zoe', 'Vee'));

        return [$course, $session, $learners];
    }

    private function lp(string $title, Course $course, ?SessionEntity $session, int $visibility = ResourceLink::VISIBILITY_PUBLISHED): CLp
    {
        $lp = (new CLp())->setTitle($title)->setLpType(CLp::LP_TYPE);
        $lp->setParent($course)->setCreator($this->getUser('admin'))->addCourseLink($course, $session, null, $visibility);
        $this->getEntityManager()->persist($lp);
        $this->getEntityManager()->flush();

        return $lp;
    }

    private function view(User $user, CLp $lp, Course $course, ?SessionEntity $session, int $progress): void
    {
        $this->conn()->executeStatement(
            'INSERT INTO c_lp_view (user_id, lp_id, c_id, session_id, view_count, last_item, progress) VALUES (?, ?, ?, ?, 1, 0, ?)',
            [$user->getId(), $lp->getIid(), $course->getId(), $session?->getId(), $progress]
        );
    }

    /**
     * Published in the session (A), published in the base course (Base), hidden (Hidden), deleted (Gone), published
     * in another session (Other) and in another course (Foreign).
     *
     * @return array<string, CLp>
     */
    private function paths(Course $course, SessionEntity $session, string $tag): array
    {
        $otherSession = $this->createSession($tag.'_other_session');
        $paths = [
            'A' => $this->lp($tag.'_lp_a', $course, $session),
            'Base' => $this->lp($tag.'_lp_base', $course, null),
            'Hidden' => $this->lp($tag.'_lp_hidden', $course, $session, ResourceLink::VISIBILITY_DRAFT),
            'Gone' => $this->lp($tag.'_lp_gone', $course, $session),
            'Other' => $this->lp($tag.'_lp_other', $course, $otherSession),
            'Foreign' => $this->lp($tag.'_lp_foreign', $this->createCourse($tag.'_foreign_course'), null),
        ];
        $em = $this->getEntityManager();
        foreach ($paths['Gone']->getResourceNode()->getResourceLinks() as $link) {
            $em->remove($link);
        }
        $em->flush();

        return $paths;
    }

    public function testLessonsAreThePublishedLearningPathsOfTheCourseAndSessionKeyedByIid(): void
    {
        [$course, $session] = $this->classroom('lps_les');
        $paths = $this->paths($course, $session, 'lps_les');

        $lessons = LearnpathList::get_course_lessons($course->getCode(), $session->getId());

        $this->assertEqualsCanonicalizing([$paths['A']->getIid(), $paths['Base']->getIid()], array_keys($lessons), 'hidden, deleted, other session and other course are out');
        $this->assertSame($paths['A']->getIid(), $lessons[$paths['A']->getIid()]['id']);
        $this->assertSame('lps_les_lp_a', $lessons[$paths['A']->getIid()]['name']);
    }

    public function testLessonsOfAllSessionsIncludeTheOtherSessionsButNotTheHiddenOrDeletedOnes(): void
    {
        [$course, $session] = $this->classroom('lps_all');
        $paths = $this->paths($course, $session, 'lps_all');

        $lessons = LearnpathList::get_course_lessons($course->getCode(), 'T');

        $this->assertEqualsCanonicalizing(
            [$paths['A']->getIid(), $paths['Base']->getIid(), $paths['Other']->getIid()],
            array_keys($lessons)
        );
    }

    public function testLessonsWithoutSessionAreTheBaseCourseOnes(): void
    {
        [$course, $session] = $this->classroom('lps_nos');
        $paths = $this->paths($course, $session, 'lps_nos');

        $this->assertSame([$paths['Base']->getIid()], array_keys(LearnpathList::get_course_lessons($course->getCode(), 0)));
    }

    public function testASessionLinkHiddenOverridesAPublishedBaseLink(): void
    {
        [$course, $session] = $this->classroom('lps_ovr');
        $lp = $this->lp('lps_ovr_lp', $course, null);
        $lp->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_DRAFT);
        $this->getEntityManager()->flush();

        $this->assertSame([$lp->getIid()], array_keys(LearnpathList::get_course_lessons($course->getCode(), 0)));
        $this->assertSame([], LearnpathList::get_course_lessons($course->getCode(), $session->getId()), 'the session link wins');
    }

    /**
     * @param array<string, int> $orders title => display order of the links of the learning path
     *
     * @return array<string, CLp>
     */
    private function orderedPaths(Course $course, ?SessionEntity $session, array $orders): array
    {
        $paths = [];
        foreach ($orders as $title => $order) {
            $paths[$title] = $this->lp($title, $course, $session);
            // Straight in the table: the sortable position of the entity would renumber the ties away.
            $this->conn()->executeStatement(
                'UPDATE resource_link SET display_order = ? WHERE resource_node_id = ?',
                [$order, $paths[$title]->getResourceNode()->getId()]
            );
        }
        $this->getEntityManager()->clear();

        return $paths;
    }

    public function testLessonsAreOrderedByDisplayOrderThenByIid(): void
    {
        [$course, $session] = $this->classroom('lps_ord');
        $paths = $this->orderedPaths($course, $session, ['lps_ord_c' => 3, 'lps_ord_a' => 1, 'lps_ord_d' => 2, 'lps_ord_b' => 2]);
        $iid = static fn (string $title): int => (int) $paths[$title]->getIid();

        $expected = [$iid('lps_ord_a'), $iid('lps_ord_d'), $iid('lps_ord_b'), $iid('lps_ord_c')];
        $this->assertSame($expected, array_keys(LearnpathList::get_course_lessons($course->getCode(), $session->getId())), 'the same display order: the oldest learning path first');
        $this->assertSame($expected, array_keys(LearnpathList::get_course_lessons($course->getCode(), 'T')));
    }

    public function testLessonsWithoutSessionAreOrderedByDisplayOrderToo(): void
    {
        [$course] = $this->classroom('lps_ordb');
        $paths = $this->orderedPaths($course, null, ['lps_ordb_x' => 2, 'lps_ordb_y' => 1]);

        $this->assertSame(
            [$paths['lps_ordb_y']->getIid(), $paths['lps_ordb_x']->getIid()],
            array_keys(LearnpathList::get_course_lessons($course->getCode(), 0))
        );
    }

    public function testUnknownCourseHasNoLessons(): void
    {
        $this->assertSame([], LearnpathList::get_course_lessons('LPS_NO_SUCH_COURSE', 0));
    }

    public function testLpProgressHasOneColumnPerLessonAndTheAverageOfThem(): void
    {
        [$course, $session, $learners] = $this->classroom('lps_prog');
        $paths = $this->paths($course, $session, 'lps_prog');
        $a = $paths['A']->getIid();
        $base = $paths['Base']->getIid();
        $this->view($learners['alpha'], $paths['A'], $course, $session, 5);
        $this->view($learners['alpha'], $paths['A'], $course, $session, 40); // the latest view of a lesson wins
        $this->view($learners['alpha'], $paths['Base'], $course, $session, 61);
        $this->view($learners['beta'], $paths['A'], $course, $session, 100);
        // Hidden and deleted paths, other session's views: no column, no effect on the total.
        $this->view($learners['beta'], $paths['Hidden'], $course, $session, 50);
        $this->view($learners['gamma'], $paths['A'], $course, null, 90);

        $rows = SessionManager::get_session_lp_progress($session->getId(), $course->getId(), '', '', $this->gridOptions(['username', 'asc']));

        $this->assertSame(['lps_prog_alpha', 'lps_prog_beta', 'lps_prog_gamma'], array_column($rows, 'username'), 'the coach is not a learner');
        $this->assertSame('Zed', $rows[0]['lastname']);
        $this->assertSame('Ann', $rows[0]['firstname']);
        $this->assertSame('40%', $rows[0][$a]);
        $this->assertSame('61%', $rows[0][$base]);
        $this->assertSame('50.5%', $rows[0]['total']);
        $this->assertSame('100%', $rows[1][$a]);
        $this->assertSame('0%', $rows[1][$base]);
        $this->assertSame('50%', $rows[1]['total']);
        $this->assertSame('0%', $rows[2][$a], 'a view of another session does not count');
        $this->assertSame('0%', $rows[2]['total']);
        $this->assertEqualsCanonicalizing(['lastname', 'firstname', 'username', $a, $base, 'total'], array_keys($rows[0]), 'the lesson columns are the iids');
    }

    public function testLpProgressOfAllSessionsCountsTheViewsOfEverySession(): void
    {
        [$course, $session, $learners] = $this->classroom('lps_t');
        $paths = $this->paths($course, $session, 'lps_t');
        $this->view($learners['gamma'], $paths['A'], $course, null, 90);

        $rows = SessionManager::get_session_lp_progress('T', $course->getId(), '', '', $this->gridOptions(['username', 'asc']));

        $this->assertSame(['lps_t_alpha', 'lps_t_beta', 'lps_t_gamma', 'lps_t_zulu'], array_column($rows, 'username'), 'all sessions: the learner of the other session too');
        $this->assertSame('90%', $rows[2][$paths['A']->getIid()]);
        $this->assertArrayHasKey($paths['Other']->getIid(), $rows[0], 'every session: the lessons of the other sessions are columns too');
    }

    public function testLpProgressOrderAndPagingAndSearchAreStructured(): void
    {
        [$course, $session] = $this->classroom('lps_grid');
        $names = static fn (array $rows): array => array_column($rows, 'username');

        $desc = SessionManager::get_session_lp_progress($session->getId(), $course->getId(), '', '', $this->gridOptions(['username', 'desc']));
        $this->assertSame(['lps_grid_gamma', 'lps_grid_beta', 'lps_grid_alpha'], $names($desc));

        $byLastname = SessionManager::get_session_lp_progress($session->getId(), $course->getId(), '', '', $this->gridOptions(['lastname', 'asc']));
        $this->assertSame(['lps_grid_gamma', 'lps_grid_beta', 'lps_grid_alpha'], $names($byLastname));

        $page = SessionManager::get_session_lp_progress($session->getId(), $course->getId(), '', '', $this->gridOptions(['username', 'asc'], [1, 1]));
        $this->assertSame(['lps_grid_beta'], $names($page));

        $search = SessionManager::get_session_lp_progress($session->getId(), $course->getId(), '', '', $this->gridOptions(['username', 'asc'], null, ['firstname', 'bw', 'Cy']));
        $this->assertSame(['lps_grid_gamma'], $names($search));

        $lessonColumnSort = SessionManager::get_session_lp_progress($session->getId(), $course->getId(), '', '', $this->gridOptions(['123456', 'desc']));
        $this->assertSame(['lps_grid_gamma', 'lps_grid_beta', 'lps_grid_alpha'], $names($lessonColumnSort), 'a column that is not a user column sorts by username, in the requested direction');
        $lessonColumnSort = SessionManager::get_session_lp_progress($session->getId(), $course->getId(), '', '', $this->gridOptions(['123456', 'asc']));
        $this->assertSame(['lps_grid_alpha', 'lps_grid_beta', 'lps_grid_gamma'], $names($lessonColumnSort));
    }

    public function testLpProgressRefusesSqlFragments(): void
    {
        [$course, $session] = $this->classroom('lps_sql');

        $this->expectException(InvalidArgumentException::class);
        SessionManager::get_session_lp_progress($session->getId(), $course->getId(), '', '', ['where' => ' 1 = 1 ']);
    }

    private function survey(Course $course, string $tag, bool $anonymous = false): CSurvey
    {
        $survey = (new CSurvey())
            ->setTitle($tag.'_survey')
            ->setCode($tag.'_survey')
            ->setAnonymous($anonymous ? '1' : '0')
            ->setParent($course)
            ->setCreator($this->getUser('admin'))
            ->addCourseLink($course)
        ;
        $this->getEntityManager()->persist($survey);
        $this->getEntityManager()->flush();

        return $survey;
    }

    private function question(CSurvey $survey, string $type, int $sort): CSurveyQuestion
    {
        $question = (new CSurveyQuestion())
            ->setSurvey($survey)
            ->setSurveyQuestion('q'.$sort)
            ->setIsMandatory(false)
            ->setDisplay('vertical')
            ->setSort($sort)
            ->setSharedQuestionId(0)
            ->setSurveyQuestionComment('')
            ->setMaxValue(0)
            ->setSurveyGroupPri(0)
            ->setSurveyGroupSec1(0)
            ->setSurveyGroupSec2(0)
            ->setType($type)
        ;
        $this->getEntityManager()->persist($question);
        $this->getEntityManager()->flush();

        return $question;
    }

    private function option(CSurveyQuestion $question, string $text, int $sort): CSurveyQuestionOption
    {
        $option = (new CSurveyQuestionOption())->setSurvey($question->getSurvey())->setQuestion($question)->setOptionText($text)->setValue($sort)->setSort($sort);
        $this->getEntityManager()->persist($option);
        $this->getEntityManager()->flush();

        return $option;
    }

    private function answer(CSurvey $survey, CSurveyQuestion $question, User $user, string $optionId, ?SessionEntity $session = null): void
    {
        $answer = (new CSurveyAnswer())->setSurvey($survey)->setQuestion($question)->setUser((string) $user->getId())->setOptionId($optionId)->setValue(0)->setSessionId($session?->getId());
        $this->getEntityManager()->persist($answer);
        $this->getEntityManager()->flush();
    }

    /**
     * @return array{0: Course, 1: SessionEntity, 2: array<string, User>, 3: CSurvey, 4: CSurveyQuestion, 5: CSurveyQuestion, 6: array<string, CSurveyQuestionOption>}
     */
    private function surveyScenario(string $tag, bool $anonymous = false): array
    {
        [$course, $session, $learners] = $this->classroom($tag);
        $survey = $this->survey($course, $tag, $anonymous);
        $open = $this->question($survey, 'open', 1);
        $choice = $this->question($survey, 'multiplechoice', 2);
        $options = ['yes' => $this->option($choice, 'Yes please', 1), 'no' => $this->option($choice, 'No thanks', 2)];
        // alpha answered both, beta only the open one, gamma none.
        $this->answer($survey, $open, $learners['alpha'], 'free text of alpha', $session);
        $this->answer($survey, $choice, $learners['alpha'], (string) $options['yes']->getIid(), $session);
        $this->answer($survey, $open, $learners['beta'], 'free text of beta', $session);

        $this->getEntityManager()->refresh($survey);

        return [$course, $session, $learners, $survey, $open, $choice, $options];
    }

    public function testSurveyOverviewHasTheOpenTextAndTheChoiceTextAndAnEmptyValueForASkippedQuestion(): void
    {
        [$course, $session, , $survey, $open, $choice] = $this->surveyScenario('lps_sv');

        $rows = SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', $this->gridOptions(['username', 'asc']));

        $this->assertSame(['lps_sv_alpha', 'lps_sv_beta', 'lps_sv_gamma'], array_column($rows, 'username'));
        $this->assertSame('Zed', $rows[0]['lastname']);
        $this->assertSame('free text of alpha', $rows[0][$open->getIid()]);
        $this->assertSame('Yes please', $rows[0][$choice->getIid()]);
        $this->assertSame('free text of beta', $rows[1][$open->getIid()]);
        $this->assertSame('', $rows[1][$choice->getIid()], 'skipped question: empty value, no undefined index');
        $this->assertSame('', $rows[2][$open->getIid()]);
        $this->assertSame('', $rows[2][$choice->getIid()]);
    }

    public function testSurveyOverviewIsNotFilteredBySessionOfTheAnswer(): void
    {
        [$course, $session, $learners, $survey, , $choice, $options] = $this->surveyScenario('lps_ses');
        $this->answer($survey, $choice, $learners['gamma'], (string) $options['no']->getIid(), null);

        $rows = SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', $this->gridOptions(['username', 'asc']));

        $this->assertSame('No thanks', $rows[2][$choice->getIid()], 'the old report did not look at the session of the answer');
    }

    public function testSurveyOverviewOnlyListsTheLearnersOfTheSessionAndHidesAnonymousNames(): void
    {
        [$course, $session, , $survey, $open] = $this->surveyScenario('lps_anon', true);
        $otherSession = $this->createSession('lps_anon_other');
        $this->enrol($otherSession, $course, $this->learner('lps_anon_elsewhere', 'El', 'Se'));

        $rows = SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', $this->gridOptions(['username', 'asc']));

        $this->assertCount(3, $rows);
        $this->assertSame(['***', '***', '***'], array_column($rows, 'username'));
        $this->assertSame(['***', '***', '***'], array_column($rows, 'lastname'));
        $this->assertSame('free text of alpha', $rows[0][$open->getIid()], 'the order is the username one even if the names are hidden');
    }

    public function testSurveyOverviewOrderPagingAndSearch(): void
    {
        [$course, $session, , $survey] = $this->surveyScenario('lps_svg');
        $names = fn (array $options): array => array_column(SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', $options), 'username');

        $this->assertSame(['lps_svg_gamma', 'lps_svg_beta', 'lps_svg_alpha'], $names($this->gridOptions(['username', 'desc'])));
        $this->assertSame(['lps_svg_beta'], $names($this->gridOptions(['username', 'asc'], [1, 1])));
        $this->assertSame(['lps_svg_gamma'], $names($this->gridOptions(['username', 'asc'], null, ['lastname', 'eq', 'Xia'])));
        $this->assertCount(3, $names($this->gridOptions()), 'no order key: no ORDER BY, the three learners');
    }

    public function testSurveyOverviewOfAMissingSurveyIsEmptyAndSqlFragmentsAreRefused(): void
    {
        [$course, $session] = $this->classroom('lps_none');

        $this->assertSame([], SessionManager::get_survey_overview($session->getId(), $course->getId(), 987654, '', '', []));

        $this->expectException(InvalidArgumentException::class);
        SessionManager::get_survey_overview($session->getId(), $course->getId(), 987654, '', '', ['order' => 'username asc']);
    }

    public function testSurveyOverviewOfASurveyOfAnotherCourseIsEmpty(): void
    {
        [$course, $session, , $survey] = $this->surveyScenario('lps_idor');
        [$otherCourse, $otherSession] = $this->classroom('lps_idor2');

        $this->assertNotSame([], SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', []), 'the normal case still works');
        $this->assertSame([], SessionManager::get_survey_overview($otherSession->getId(), $otherCourse->getId(), $survey->getIid(), '', '', []), 'a survey of another course is not readable through a course of the report');
    }

    public function testSurveyOverviewOfACourseThatIsNotInTheSessionIsEmpty(): void
    {
        [$course, $session, , $survey] = $this->surveyScenario('lps_nin');
        [, $otherSession] = $this->classroom('lps_nin2');
        $this->enrol($otherSession, $course, $this->learner('lps_nin_intruder', 'In', 'Truder'));

        $this->assertSame([], SessionManager::get_survey_overview($otherSession->getId(), $course->getId(), $survey->getIid(), '', '', []));
        $this->assertNotSame([], SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', []));
    }

    public function testSurveyOverviewAcceptsASurveyLinkedToTheSessionOnlyButNotToAnotherSession(): void
    {
        [$course, $session] = $this->classroom('lps_sl');
        $survey = $this->survey($course, 'lps_sl');
        foreach ($survey->getResourceNode()->getResourceLinks() as $link) {
            $this->getEntityManager()->remove($link);
        }
        $this->getEntityManager()->flush();
        $this->getEntityManager()->refresh($survey);
        $survey->addCourseLink($course, $session);
        $this->getEntityManager()->flush();
        $otherSession = $this->createSession('lps_sl_other');
        $this->conn()->executeStatement('INSERT INTO session_rel_course (session_id, c_id, position, nbr_users) VALUES (?, ?, 0, 0)', [$otherSession->getId(), $course->getId()]);

        $this->assertCount(3, SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', []));
        $this->assertSame([], SessionManager::get_survey_overview($otherSession->getId(), $course->getId(), $survey->getIid(), '', '', []));
    }

    public function testSurveyOverviewOfASurveyWithoutAnyLinkIsEmpty(): void
    {
        [$course, $session] = $this->classroom('lps_nol');
        $survey = $this->survey($course, 'lps_nol');
        foreach ($survey->getResourceNode()->getResourceLinks() as $link) {
            $this->getEntityManager()->remove($link);
        }
        $this->getEntityManager()->flush();

        $this->assertSame([], SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', []), 'a deleted link does not count');
    }

    public function testLpProgressOfACourseThatIsNotInTheSessionIsEmpty(): void
    {
        [$course, $session] = $this->classroom('lps_lpn');
        [, $otherSession] = $this->classroom('lps_lpn2');
        $this->enrol($otherSession, $course, $this->learner('lps_lpn_intruder', 'In', 'Truder'));

        $this->assertSame([], SessionManager::get_session_lp_progress($otherSession->getId(), $course->getId(), '', '', []));
        $this->assertCount(3, SessionManager::get_session_lp_progress($session->getId(), $course->getId(), '', '', []));
    }

    public function testAnonymousSurveyOverviewIgnoresIdentityFiltersAndOrder(): void
    {
        [$course, $session, , $survey, $open] = $this->surveyScenario('lps_ano', true);
        $overview = fn (array $options): array => SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', $options);

        $plain = $overview([]);
        $this->assertCount(3, $plain);
        $this->assertCount(3, $overview($this->gridOptions(null, null, ['username', 'eq', 'lps_ano_alpha'])), 'the search filter is ignored');
        $this->assertCount(3, $overview($this->gridOptions(null, null, null, [['lastname', 'eq', 'Zed']])), 'the rule filters are ignored');
        $this->assertCount(3, $overview($this->gridOptions(null, null, null, [['email', 'eq', 'nobody@example.com']])));
        $this->assertSame($plain, $overview($this->gridOptions(['username', 'desc'])), 'the identity order is ignored');
        $this->assertSame($plain, $overview($this->gridOptions(['lastname', 'asc'])));
        $this->assertSame('free text of alpha', $plain[0][$open->getIid()], 'the order is the one of the first answers, then the learners without answer');
        $this->assertSame('free text of beta', $plain[1][$open->getIid()]);
        $page = $overview($this->gridOptions(['username', 'asc'], [1, 1]));
        $this->assertCount(1, $page);
        $this->assertSame('free text of beta', $page[0][$open->getIid()], 'the page is cut after the stable order');
        foreach ($plain as $row) {
            $this->assertArrayNotHasKey('email', $row);
            $this->assertSame('***', $row['username']);
        }
    }

    public function testAnonymousSurveyOverviewOrderIsTheOrderOfTheFirstAnswers(): void
    {
        [$course, $session, $learners] = $this->classroom('lps_ord');
        $survey = $this->survey($course, 'lps_ord', true);
        $open = $this->question($survey, 'open', 1);
        $this->answer($survey, $open, $learners['gamma'], 'first', $session);
        $this->answer($survey, $open, $learners['alpha'], 'second', $session);
        $this->getEntityManager()->refresh($survey);

        $rows = SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', $this->gridOptions(['username', 'asc']));

        $this->assertSame(['first', 'second', ''], array_column($rows, $open->getIid()), 'first answer first, learners without answer last');
    }

    public function testSurveyOverviewDoesNotFilterOrSortOnEmail(): void
    {
        [$course, $session, , $survey] = $this->surveyScenario('lps_eml');
        $overview = fn (array $options): array => SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', $options);

        $this->assertSame(['lps_eml_gamma', 'lps_eml_beta', 'lps_eml_alpha'], array_column($overview($this->gridOptions(['email', 'desc'])), 'username'), 'an email order falls back to the username');
        foreach ($overview([]) as $row) {
            $this->assertArrayNotHasKey('email', $row);
        }
    }

    public function testSurveyOverviewRefusesAnEmailFilter(): void
    {
        [$course, $session, , $survey] = $this->surveyScenario('lps_emf');

        $this->expectException(InvalidArgumentException::class);
        SessionManager::get_survey_overview($session->getId(), $course->getId(), $survey->getIid(), '', '', $this->gridOptions(null, null, ['email', 'eq', 'x@example.com']));
    }

    private function loadScopeFunction(): void
    {
        if (\function_exists('reportScopeIsConsistent')) {
            return;
        }
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/model.ajax.php');
        $start = strpos($source, "/**\n * Whether the session, course and survey ids");
        $end = strpos($source, '//@todo move this in the display_class');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        eval(substr($source, $start, $end - $start));
    }

    public function testReportRequestScopeChecksTheCourseInTheSessionAndTheSurveyInTheCourse(): void
    {
        $this->loadScopeFunction();
        [$course, $session, , $survey] = $this->surveyScenario('lps_req');
        [$otherCourse, $otherSession] = $this->classroom('lps_req2');
        $s = $session->getId();
        $c = $course->getId();
        $sv = $survey->getIid();

        $this->assertTrue(reportScopeIsConsistent('get_survey_overview', (string) $s, (string) $c, (string) $sv));
        $this->assertFalse(reportScopeIsConsistent('get_survey_overview', (string) $s, (string) $otherCourse->getId(), (string) $sv), 'course not in the session');
        $this->assertFalse(reportScopeIsConsistent('get_survey_overview', (string) $otherSession->getId(), (string) $otherCourse->getId(), (string) $sv), 'survey of another course');
        $this->assertFalse(reportScopeIsConsistent('get_survey_overview', (string) $s, (string) $c, '987654'), 'no such survey');
        $this->assertFalse(reportScopeIsConsistent('get_survey_overview', '', '', ''), 'a survey report needs its three ids');

        foreach (['get_session_lp_progress', 'get_session_progress', 'get_exercise_progress', 'get_session_access_overview', 'get_exercise_grade'] as $action) {
            $this->assertTrue(reportScopeIsConsistent($action, (string) $s, (string) $c, 0), $action);
            $this->assertFalse(reportScopeIsConsistent($action, (string) $s, (string) $otherCourse->getId(), 0), $action.': course not in the session');
        }
        $this->assertTrue(reportScopeIsConsistent('get_session_lp_progress', 'T', (string) $c, 0), 'all the sessions');
        $this->assertTrue(reportScopeIsConsistent('get_user_list', (string) $s, (string) $otherCourse->getId(), 0), 'not a session report');
    }
}
