<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEAttemptQualify;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use ExerciseLib;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The attempt queries that used to be fragment-built or "GROUP BY" without saying which row wins (W5):
 * exercise_report.php, exercise_show.php, exercise.ajax.php get_live_stats and ExerciseResult.
 */
final class W5ExerciseAttemptQueriesTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function quiz(Course $course, string $title): CQuiz
    {
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $this->getEntityManager()->getRepository(CQuiz::class)->create($quiz);

        return $quiz;
    }

    private function question(Course $course, CQuiz $quiz, string $title, int $order): CQuizQuestion
    {
        $em = $this->getEntityManager();
        $question = (new CQuizQuestion())
            ->setQuestion($title)
            ->setDescription('')
            ->setType(1)
            ->setLevel(1)
            ->setPosition($order)
            ->setPonderation(10.0)
            ->setExtra('')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $em->getRepository(CQuizQuestion::class)->create($question);
        $em->persist((new CQuizRelQuestion())->setQuiz($quiz)->setQuestion($question)->setQuestionOrder($order));
        $em->flush();

        return $question;
    }

    private function attempt(
        Course $course,
        CQuiz $quiz,
        User $user,
        string $status = 'completed',
        string $start = '-30 minutes',
        float $score = 5.0,
        float $max = 10.0
    ): TrackEExercise {
        $attempt = (new TrackEExercise())
            ->setUser($user)
            ->setCourse($course)
            ->setQuiz($quiz)
            ->setStatus($status)
            ->setScore($score)
            ->setMaxScore($max)
            ->setDataTracking('')
            ->setUserIp('127.0.0.1')
            ->setStartDate(new DateTime($start))
            ->setExeDate(new DateTime($start))
            ->setExeDuration(60)
            ->setStepsCounter(1)
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
            ->setQuestionsToCheck('')
        ;
        $em = $this->getEntityManager();
        $em->persist($attempt);
        $em->flush();

        return $attempt;
    }

    private function row(TrackEExercise $attempt, User $user, CQuizQuestion $question, string $answer, float $marks): void
    {
        $em = $this->getEntityManager();
        $em->persist(
            (new TrackEAttempt())
                ->setTrackEExercise($attempt)
                ->setUser($user)
                ->setQuestionId((int) $question->getIid())
                ->setAnswer($answer)
                ->setPosition(1)
                ->setMarks($marks)
                ->setTeacherComment('')
                ->setTms(new DateTime())
                ->setSecondsSpent(1)
        );
        $em->flush();
    }

    public function testFirstStoredRowOfEachQuestionGivesTheMarks(): void
    {
        $course = $this->createCourse('W5 marks course');
        $user = $this->createUser('w5marks');
        $quiz = $this->quiz($course, 'W5 marks quiz');
        $q1 = $this->question($course, $quiz, 'Q1', 1);
        $q2 = $this->question($course, $quiz, 'Q2', 2);
        $attempt = $this->attempt($course, $quiz, $user);
        $this->row($attempt, $user, $q1, 'a', 2.0);
        $this->row($attempt, $user, $q1, 'b', 7.0);
        $this->row($attempt, $user, $q2, 'c', -1.5);
        $other = $this->attempt($course, $quiz, $user);
        $this->row($other, $user, $q1, 'z', 9.0);

        $marks = ExerciseLib::getFirstAttemptMarksPerQuestion($attempt->getExeId());

        $this->assertSame([(int) $q1->getIid() => 2.0, (int) $q2->getIid() => -1.5], $marks);
        $this->assertSame([], ExerciseLib::getFirstAttemptMarksPerQuestion($attempt->getExeId() + 9999));
    }

    public function testAnswersComeInQuizOrderOneFirstRowPerQuestionAndTheUserRestriction(): void
    {
        $course = $this->createCourse('W5 show course');
        $owner = $this->createUser('w5show-owner');
        $stranger = $this->createUser('w5show-stranger');
        $quiz = $this->quiz($course, 'W5 show quiz');
        $q1 = $this->question($course, $quiz, 'Q1', 2);
        $q2 = $this->question($course, $quiz, 'Q2', 1);
        $attempt = $this->attempt($course, $quiz, $owner);
        $this->row($attempt, $owner, $q1, 'first-q1', 1.0);
        $this->row($attempt, $owner, $q1, 'second-q1', 1.0);
        $this->row($attempt, $owner, $q2, 'only-q2', 1.0);

        $rows = ExerciseLib::getAttemptAnswersInQuizOrder($attempt->getExeId());
        $this->assertSame(
            [
                ['question_id' => (int) $q2->getIid(), 'answer' => 'only-q2'],
                ['question_id' => (int) $q1->getIid(), 'answer' => 'first-q1'],
            ],
            $rows
        );
        $this->assertCount(2, ExerciseLib::getAttemptAnswersInQuizOrder($attempt->getExeId(), (int) $owner->getId()));
        $this->assertSame([], ExerciseLib::getAttemptAnswersInQuizOrder($attempt->getExeId(), (int) $stranger->getId()));
    }

    public function testRowsOfQuestionsOutsideTheQuizAreNotListed(): void
    {
        $course = $this->createCourse('W5 show orphan course');
        $user = $this->createUser('w5orphan');
        $quiz = $this->quiz($course, 'W5 orphan quiz');
        $other = $this->quiz($course, 'W5 orphan other quiz');
        $inQuiz = $this->question($course, $quiz, 'In', 1);
        $outside = $this->question($course, $other, 'Out', 1);
        $attempt = $this->attempt($course, $quiz, $user);
        $this->row($attempt, $user, $inQuiz, 'in', 1.0);
        $this->row($attempt, $user, $outside, 'out', 1.0);

        $this->assertSame(
            [['question_id' => (int) $inQuiz->getIid(), 'answer' => 'in']],
            ExerciseLib::getAttemptAnswersInQuizOrder($attempt->getExeId())
        );
    }

    public function testLiveRowsKeepTheLatestUnfinishedAttemptPerUserWithinTheWindow(): void
    {
        $course = $this->createCourse('W5 live course');
        $quiz = $this->quiz($course, 'W5 live quiz');
        $a = $this->createUser('w5live-a');
        $b = $this->createUser('w5live-b');
        $gone = $this->createUser('w5live-gone');
        $q1 = $this->question($course, $quiz, 'Q1', 1);
        $q2 = $this->question($course, $quiz, 'Q2', 2);

        $this->attempt($course, $quiz, $a, 'incomplete', '-20 minutes');
        $aNew = $this->attempt($course, $quiz, $a, 'incomplete', '-10 minutes', 5.0, 10.0);
        $bAttempt = $this->attempt($course, $quiz, $b, 'incomplete', '-5 minutes', 3.0, 0.0);
        $this->attempt($course, $quiz, $b, 'completed', '-4 minutes');
        $this->attempt($course, $quiz, $gone, 'incomplete', '-120 minutes');
        $this->row($aNew, $a, $q1, 'x', 1.0);
        $this->row($aNew, $a, $q1, 'y', 1.0);
        $this->row($aNew, $a, $q2, 'z', 1.0);

        $rows = ExerciseLib::getLiveAttemptRows((int) $quiz->getIid(), new DateTime('-60 minutes'), 1, 'asc');

        $this->assertSame([$aNew->getExeId(), $bAttempt->getExeId()], array_column($rows, 'exe_id'));
        $this->assertSame(2, $rows[0]['count_questions']);
        $this->assertSame(0, $rows[1]['count_questions']);
        $this->assertSame(0.5, $rows[0]['score']);
        $this->assertNull($rows[1]['score'], 'a zero max score has no ratio, as score/max_score was NULL');
        $this->assertSame((int) $a->getId(), $rows[0]['exe_user_id']);
        $this->assertSame('incomplete', $rows[0]['status']);
    }

    public function testLiveRowsSortByTheAllowlistedColumnAndDirection(): void
    {
        $course = $this->createCourse('W5 live sort course');
        $quiz = $this->quiz($course, 'W5 live sort quiz');
        $a = $this->createUser('w5sort-a');
        $b = $this->createUser('w5sort-b');
        $first = $this->attempt($course, $quiz, $a, 'incomplete', '-20 minutes', 9.0, 10.0);
        $second = $this->attempt($course, $quiz, $b, 'incomplete', '-10 minutes', 1.0, 10.0);
        $since = new DateTime('-60 minutes');

        $ids = static fn (array $rows): array => array_column($rows, 'exe_id');
        $this->assertSame([$second->getExeId(), $first->getExeId()], $ids(ExerciseLib::getLiveAttemptRows((int) $quiz->getIid(), $since, 1, 'desc')));
        $this->assertSame([$first->getExeId(), $second->getExeId()], $ids(ExerciseLib::getLiveAttemptRows((int) $quiz->getIid(), $since, 1, 'asc')));
        $this->assertSame([$second->getExeId(), $first->getExeId()], $ids(ExerciseLib::getLiveAttemptRows((int) $quiz->getIid(), $since, 8, 'asc')));
        $this->assertSame([$second->getExeId(), $first->getExeId()], $ids(ExerciseLib::getLiveAttemptRows((int) $quiz->getIid(), $since, 6, 'desc')));
        $this->assertSame([$second->getExeId(), $first->getExeId()], $ids(ExerciseLib::getLiveAttemptRows((int) $quiz->getIid(), $since, 99, 'desc')), 'an unknown column sorts by attempt id');
    }

    public function testLiveRowsLeaveOutSoftDeletedUsersAndOtherTests(): void
    {
        $course = $this->createCourse('W5 live scope course');
        $quiz = $this->quiz($course, 'W5 live scope quiz');
        $otherQuiz = $this->quiz($course, 'W5 live scope other');
        $user = $this->createUser('w5scope-a');
        $deleted = $this->createUser('w5scope-del');
        $this->attempt($course, $quiz, $user, 'incomplete');
        $this->attempt($course, $quiz, $deleted, 'incomplete');
        $this->attempt($course, $otherQuiz, $user, 'incomplete');
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE user SET active = -2 WHERE id = ?', [$deleted->getId()]);

        $rows = ExerciseLib::getLiveAttemptRows((int) $quiz->getIid(), new DateTime('-60 minutes'), 1, 'asc');

        $this->assertSame([(int) $user->getId()], array_column($rows, 'exe_user_id'));
    }

    public function testReportRowsAreScopedToCourseSessionExerciseAndUser(): void
    {
        $course = $this->createCourse('W5 report course');
        $otherCourse = $this->createCourse('W5 report other course');
        $quiz = $this->quiz($course, 'W5 report quiz');
        $otherQuiz = $this->quiz($course, 'W5 report quiz 2');
        $foreignQuiz = $this->quiz($otherCourse, 'W5 foreign quiz');
        $u1 = $this->createUser('w5rep-1');
        $u2 = $this->createUser('w5rep-2');
        $a1 = $this->attempt($course, $quiz, $u1, 'completed', '-3 hours');
        $a2 = $this->attempt($course, $quiz, $u2, 'completed', '-2 hours');
        $a3 = $this->attempt($course, $otherQuiz, $u1, 'completed', '-1 hours');
        $this->attempt($otherCourse, $foreignQuiz, $u1);
        $session = $this->createSession('W5 report session');
        $inSession = $this->attempt($course, $quiz, $u1, 'completed', '-1 hours');
        $inSession->setSession($session);
        $this->getEntityManager()->flush();
        $cid = (int) $course->getId();

        $ids = static fn (array $rows): array => array_column($rows, 'exid');
        $this->assertEqualsCanonicalizing(
            [$a1->getExeId(), $a2->getExeId(), $a3->getExeId()],
            $ids(ExerciseLib::getAttemptReportRows($cid, 0, false))
        );
        $this->assertEqualsCanonicalizing(
            [$a1->getExeId(), $a2->getExeId(), $a3->getExeId(), $inSession->getExeId()],
            $ids(ExerciseLib::getAttemptReportRows($cid, 0, true)),
            'base course showing the attempts of every session'
        );
        $this->assertSame([$inSession->getExeId()], $ids(ExerciseLib::getAttemptReportRows($cid, (int) $session->getId(), false)));
        $this->assertEqualsCanonicalizing(
            [$a1->getExeId(), $a2->getExeId()],
            $ids(ExerciseLib::getAttemptReportRows($cid, 0, false, (int) $quiz->getIid()))
        );
        $this->assertEqualsCanonicalizing(
            [$a1->getExeId(), $a3->getExeId()],
            $ids(ExerciseLib::getAttemptReportRows($cid, 0, false, 0, (int) $u1->getId()))
        );

        $row = ExerciseLib::getAttemptReportRows($cid, 0, false, (int) $quiz->getIid(), (int) $u2->getId())[0];
        $this->assertSame('W5 report quiz', $row['extitle']);
        $this->assertSame('w5rep-2', $row['username']);
        $this->assertSame((int) $u2->getId(), (int) $row['excruid']);
        $this->assertSame(5.0, (float) $row['exresult']);
        $this->assertSame(10.0, (float) $row['exweight']);
        $this->assertSame('completed', $row['exstatus']);
        $this->assertSame($this->mappedNull(), $row['lp_name']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $row['exdate']);
    }

    public function testReportRowsDoNotRepeatAnAttemptForEachLinkOfTheTestAndHideRemovedTests(): void
    {
        $course = $this->createCourse('W5 report links course');
        $quiz = $this->quiz($course, 'W5 links quiz');
        $user = $this->createUser('w5links');
        $attempt = $this->attempt($course, $quiz, $user);
        $session = $this->createSession('W5 links session');
        $quiz->addCourseLink($course, $session, null, ResourceLink::VISIBILITY_PUBLISHED);
        $this->getEntityManager()->flush();

        $ids = array_column(ExerciseLib::getAttemptReportRows((int) $course->getId(), 0, false), 'exid');
        $this->assertSame([$attempt->getExeId()], $ids, 'one row per attempt, not one per resource link');

        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE resource_link SET deleted_at = NOW() WHERE resource_node_id = ?',
            [$quiz->getResourceNode()->getId()]
        );
        $this->assertSame([], ExerciseLib::getAttemptReportRows((int) $course->getId(), 0, false));
    }

    public function testOneStudentReportIsOrderedByNameThenTitleThenNewestFirst(): void
    {
        $course = $this->createCourse('W5 order course');
        $user = $this->createUser('w5order');
        $quizB = $this->quiz($course, 'B quiz');
        $quizA = $this->quiz($course, 'A quiz');
        $b = $this->attempt($course, $quizB, $user, 'completed', '-3 hours');
        $aOld = $this->attempt($course, $quizA, $user, 'completed', '-2 hours');
        $aNew = $this->attempt($course, $quizA, $user, 'completed', '-1 hours');

        $rows = ExerciseLib::getAttemptReportRows((int) $course->getId(), 0, false, 0, (int) $user->getId());

        $this->assertSame([$aNew->getExeId(), $aOld->getExeId(), $b->getExeId()], array_column($rows, 'exid'));
    }

    public function testRevisedAttemptsAreTheOnesWithAFinalQualificationByAnAuthor(): void
    {
        $course = $this->createCourse('W5 revised course');
        $quiz = $this->quiz($course, 'W5 revised quiz');
        $question = $this->question($course, $quiz, 'Q', 1);
        $user = $this->createUser('w5revised');
        $teacher = $this->createUser('w5revised-teacher');
        $revised = $this->attempt($course, $quiz, $user);
        $draft = $this->attempt($course, $quiz, $user);
        $noAuthor = $this->attempt($course, $quiz, $user);
        $none = $this->attempt($course, $quiz, $user);
        $em = $this->getEntityManager();
        foreach ([[$revised, (int) $teacher->getId(), true], [$draft, (int) $teacher->getId(), false], [$noAuthor, 0, true]] as [$attempt, $author, $final]) {
            $em->persist(
                (new TrackEAttemptQualify())
                    ->setTrackExercise($attempt)
                    ->setQuestionId((int) $question->getIid())
                    ->setMarks(1.0)
                    ->setInsertDate(new DateTime())
                    ->setAuthor($author)
                    ->setTeacherComment('')
                    ->setSessionId(0)
                    ->setFinal($final)
            );
        }
        $em->flush();

        $result = ExerciseLib::getRevisedAttemptIds([
            $revised->getExeId(),
            $draft->getExeId(),
            $noAuthor->getExeId(),
            $none->getExeId(),
        ]);

        $this->assertSame([$revised->getExeId() => true], $result);
        $this->assertSame([], ExerciseLib::getRevisedAttemptIds([]));
    }
}
