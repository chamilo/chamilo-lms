<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CAttendanceResult;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CForumThreadQualify;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Repository\CForumRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * A gradebook can take its grades from other tools: assignments, learning paths, forums, attendance
 * and surveys. Each one is turned into a score by its own rule, so each rule is pinned here with a
 * known learner result, through the link menu and the report.
 */
final class GradebookLinkedResourcesApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;
    use GradebookApiTestTrait;

    private const TYPE_ASSIGNMENT = 3;
    private const TYPE_LEARNING_PATH = 4;
    private const TYPE_FORUM_THREAD = 5;
    private const TYPE_ATTENDANCE = 7;
    private const TYPE_SURVEY = 8;
    private const TYPE_FORUM_PARTICIPATION = 11;

    /**
     * @return array{course: Course, teacher: User, s1: User, s2: User, client: Client, rootId: int}
     */
    private function bootstrap(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);

        $course = $this->createCourse('Gb Lnk '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('gb_lnk_teacher_'.$suffix);
        $s1 = $this->createUser('gb_lnk_s1_'.$suffix);
        $s2 = $this->createUser('gb_lnk_s2_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($s1);
        $course->addUserAsStudent($s2);
        $courseRepo->update($course);

        $client = $this->gbClient($teacher);
        $rootId = $this->gbInitialize($client, $course);

        return compact('course', 'teacher', 's1', 's2', 'client', 'rootId');
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function link(array $ctx, int $type, int $refId, array $extra = []): array
    {
        return $this->gbPost($ctx['client'], '/api/gradebook/links/action', $ctx['course'], $extra + [
            'action' => 'create',
            'categoryId' => $ctx['rootId'],
            'type' => $type,
            'refId' => $refId,
            'weight' => 100,
            'minScore' => 0,
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['linkCsrfToken'],
        ]);
    }

    /**
     * @param array<string, mixed> $ctx
     *
     * @return array<string, float|null> username => total percentage
     */
    private function totals(array $ctx): array
    {
        $totals = [];
        foreach ($this->gbGet($ctx['client'], '/api/gradebook/report', $ctx['course'])['rows'] as $row) {
            $totals[$row['user']['username']] = $row['total']['percentage'] ?? null;
        }

        return $totals;
    }

    /**
     * @param array<string, mixed> $ctx
     *
     * @return list<array<string, mixed>>
     */
    private function offered(array $ctx, int $type): array
    {
        $data = $this->gbGet($ctx['client'], '/api/gradebook/link-options', $ctx['course']);
        $this->assertResponseIsSuccessful();
        $entry = array_values(array_filter($data['types'], static fn (array $t): bool => $type === $t['type']))[0];
        $this->assertTrue($entry['available']);

        return $entry['items'];
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * @param array<string, mixed> $ctx
     */
    private function assignment(array $ctx, float $max, ?float $s1Grade): CAssignment
    {
        $em = $this->getEntityManager();
        $course = $this->getCourse($ctx['course']->getId());
        $teacher = $this->getUser($ctx['teacher']->getUsername());
        $student = $this->getUser($ctx['s1']->getUsername());

        $assignment = (new CAssignment())
            ->setTitle('Essay')
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight((int) $max)
            ->setQualification($max)
            ->setCreator($teacher)
            ->setUser($teacher)
            ->setActive(1)
            ->setAccepted(true)
            ->addCourseLink($course)
        ;
        $em->persist($assignment);
        if (null !== $s1Grade) {
            $submission = (new CAssignment())
                ->setTitle('Essay by learner')
                ->setParent($assignment)
                ->setPublicationParent($assignment)
                ->setFiletype('file')
                ->setWeight(0)
                ->setQualification($s1Grade)
                ->setSentDate(new DateTime('2026-02-01'))
                ->setDateOfQualification(new DateTime('2026-02-03'))
                ->setCreator($student)
                ->setUser($student)
                ->setActive(1)
                ->setAccepted(true)
                ->addCourseLink($course)
            ;
            $em->persist($submission);
        }
        $em->flush();

        return $assignment;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function learningPath(array $ctx, ?int $s1Progress): CLp
    {
        /** @var CLpRepository $repo */
        $repo = self::getContainer()->get(CLpRepository::class);
        $em = $this->getEntityManager();
        $course = $this->getCourse($ctx['course']->getId());
        $lp = (new CLp())
            ->setTitle('Onboarding path')
            ->setParent($course)
            ->setCreator($this->getUser($ctx['teacher']->getUsername()))
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course)
        ;
        $repo->createLp($lp);
        if (null !== $s1Progress) {
            $em->persist(
                (new CLpView())
                    ->setLp($lp)
                    ->setCourse($course)
                    ->setUser($this->getUser($ctx['s1']->getUsername()))
                    ->setViewCount(1)
                    ->setLastItem(0)
                    ->setProgress($s1Progress)
            );
            $em->flush();
        }

        return $lp;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function forumThread(array $ctx, bool $peer, float $max): CForumThread
    {
        /** @var CForumRepository $forumRepo */
        $forumRepo = self::getContainer()->get(CForumRepository::class);
        $em = $this->getEntityManager();
        $course = $this->getCourse($ctx['course']->getId());
        $teacher = $this->getUser($ctx['teacher']->getUsername());
        $forum = (new CForum())->setTitle('Debate')->setParent($course)->setCreator($teacher)->addCourseLink($course);
        $forumRepo->create($forum);
        $thread = (new CForumThread())
            ->setTitle('Is homework useful?')
            ->setForum($forum)
            ->setParent($course)
            ->setCreator($teacher)
            ->setThreadPeerQualify($peer)
            ->setThreadQualifyMax($max)
            ->setThreadReplies(0)
            ->setThreadDate(new DateTime())
            ->setThreadSticky(false)
            ->addCourseLink($course)
        ;
        $em->persist($thread);
        $em->flush();

        return $thread;
    }

    private function freshThread(CForumThread $thread): CForumThread
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->getRepository(CForumThread::class)->find($thread->getIid());
    }

    private function qualify(CForumThread $thread, User $learner, User $by, float $score, string $date): void
    {
        $em = $this->getEntityManager();
        $em->persist(
            (new CForumThreadQualify())
                ->setThread($em->getRepository(CForumThread::class)->find($thread->getIid()))
                ->setUser($this->getUser($learner->getUsername()))
                ->setQualifyUser($this->getUser($by->getUsername()))
                ->setCId((int) $thread->getFirstResourceLink()->getCourse()->getId())
                ->setQualify($score)
                ->setQualifyTime(new DateTime($date))
        );
        $em->flush();
    }

    private function post(CForumThread $thread, User $author, string $title): void
    {
        $em = $this->getEntityManager();
        $thread = $em->getRepository(CForumThread::class)->find($thread->getIid());
        $em->persist(
            (new CForumPost())
                ->setTitle($title)
                ->setPostText('Text of '.$title)
                ->setThread($thread)
                ->setForum($thread->getForum())
                ->setParent($thread)
                ->setCreator($this->getUser($author->getUsername()))
                ->setUser($this->getUser($author->getUsername()))
                ->setPostDate(new DateTime())
                ->setPostNotification(false)
                ->setVisible(true)
                ->setStatus(1)
        );
        $em->flush();
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function attendance(array $ctx, float $max): CAttendance
    {
        $em = $this->getEntityManager();
        $course = $this->getCourse($ctx['course']->getId());
        $attendance = (new CAttendance())
            ->setTitle('Weekly attendance')
            ->setActive(1)
            ->setLocked(0)
            ->setAttendanceQualifyMax((int) $max)
            ->setParent($course)
            ->setCreator($this->getUser($ctx['teacher']->getUsername()))
            ->addCourseLink($course)
        ;
        $em->persist($attendance);
        $em->flush();

        return $attendance;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function survey(array $ctx, string $code): CSurvey
    {
        $em = $this->getEntityManager();
        $course = $this->getCourse($ctx['course']->getId());
        $survey = (new CSurvey())
            ->setCode($code)
            ->setTitle('Satisfaction')
            ->setLang('en_US')
            ->setAvailFrom(new DateTime('-1 day'))
            ->setAvailTill(new DateTime('+1 day'))
            ->setSurveythanks('')
            ->setAnonymous('0')
            ->setVisibleResults(0)
            ->setIsShared('0')
            ->setTemplate('template')
            ->setSurveyType(0)
            ->setSurveyVersion('')
            ->setParent($course)
            ->setCreator($this->getUser($ctx['teacher']->getUsername()))
            ->addCourseLink($course)
        ;
        $em->persist($survey);
        $em->flush();

        return $survey;
    }

    // ------------------------------------------------------------------ tests

    public function testAnAssignmentLinkScoresTheLearnersGradeOverTheAssignmentMaximum(): void
    {
        $ctx = $this->bootstrap('assign');
        $assignment = $this->assignment($ctx, 10, 8);
        $this->assertContains('Essay', array_column($this->offered($ctx, self::TYPE_ASSIGNMENT), 'title'));

        $this->link($ctx, self::TYPE_ASSIGNMENT, (int) $assignment->getIid());
        $this->assertResponseIsSuccessful();

        $totals = $this->totals($ctx);
        $this->assertEquals(80.0, $totals[$ctx['s1']->getUsername()]);
        $this->assertEquals(0.0, $totals[$ctx['s2']->getUsername()], 'No submission, no grade.');
    }

    public function testALearningPathLinkScoresTheProgress(): void
    {
        $ctx = $this->bootstrap('lp');
        $lp = $this->learningPath($ctx, 60);
        $this->assertContains('Onboarding path', array_column($this->offered($ctx, self::TYPE_LEARNING_PATH), 'title'));

        $this->link($ctx, self::TYPE_LEARNING_PATH, (int) $lp->getIid());
        $this->assertResponseIsSuccessful();

        $totals = $this->totals($ctx);
        $this->assertEquals(60.0, $totals[$ctx['s1']->getUsername()], 'Progress is already a percentage.');
        $this->assertEquals(0.0, $totals[$ctx['s2']->getUsername()], 'A path nobody opened scores nothing.');
    }

    public function testAForumThreadLinkUsesTheLatestTeacherQualification(): void
    {
        $ctx = $this->bootstrap('thread');
        $thread = $this->forumThread($ctx, false, 10);
        $this->assertContains('Is homework useful?', array_column($this->offered($ctx, self::TYPE_FORUM_THREAD), 'title'));
        $this->qualify($thread, $ctx['s1'], $ctx['teacher'], 4, '2026-03-01 10:00:00');
        $this->qualify($thread, $ctx['s1'], $ctx['teacher'], 9, '2026-03-02 10:00:00');

        $this->link($ctx, self::TYPE_FORUM_THREAD, (int) $thread->getIid(), ['weight' => 10]);
        $this->assertResponseIsSuccessful();
        $this->assertEquals(10.0, $this->freshThread($thread)->getThreadQualifyMax(), 'Linking makes the link weight the maximum of the thread.');

        $totals = $this->totals($ctx);
        $this->assertEquals(90.0, $totals[$ctx['s1']->getUsername()], 'The newest qualification counts.');
        $this->assertEquals(0.0, $totals[$ctx['s2']->getUsername()]);
    }

    public function testAPeerQualifiedThreadAveragesTheQualificationsOnceThereAreEnough(): void
    {
        $ctx = $this->bootstrap('peer');
        $thread = $this->forumThread($ctx, true, 10);
        $this->link($ctx, self::TYPE_FORUM_THREAD, (int) $thread->getIid(), ['weight' => 10]);
        $this->qualify($thread, $ctx['s1'], $ctx['s2'], 10, '2026-03-01 10:00:00');
        $this->qualify($thread, $ctx['s1'], $ctx['teacher'], 6, '2026-03-02 10:00:00');
        $this->assertEquals(0.0, $this->totals($ctx)[$ctx['s1']->getUsername()], 'Two opinions are not enough yet.');

        $this->qualify($thread, $ctx['s1'], $ctx['s2'], 5, '2026-03-03 10:00:00');

        $this->assertEquals(70.0, $this->totals($ctx)[$ctx['s1']->getUsername()], '(10 + 6 + 5) / 3 = 7 out of 10.');
    }

    public function testForumParticipationPaysOnePointsForOnePostAndMoreForSeveral(): void
    {
        $ctx = $this->bootstrap('participation');
        $thread = $this->forumThread($ctx, false, 10);
        $this->link($ctx, self::TYPE_FORUM_PARTICIPATION, (int) $thread->getIid(), ['pointsOne' => 3, 'pointsMany' => 10]);
        $this->assertResponseIsSuccessful();
        $this->assertEquals(0.0, $this->totals($ctx)[$ctx['s1']->getUsername()], 'No post, no points.');

        $this->post($thread, $ctx['s1'], 'First');
        $this->assertEquals(30.0, $this->totals($ctx)[$ctx['s1']->getUsername()], 'One post earns the one-post points: 3 of 10.');

        $this->post($thread, $ctx['s1'], 'Second');
        $this->assertEquals(100.0, $this->totals($ctx)[$ctx['s1']->getUsername()], 'Several posts earn the full points.');
        $this->assertEquals(0.0, $this->totals($ctx)[$ctx['s2']->getUsername()], 'Posts of others do not count.');
    }

    public function testForumParticipationNeedsItsPointsAndRejectsNegativeOnes(): void
    {
        $ctx = $this->bootstrap('badpoints');
        $thread = $this->forumThread($ctx, false, 10);

        $this->link($ctx, self::TYPE_FORUM_PARTICIPATION, (int) $thread->getIid());
        $this->assertResponseStatusCodeSame(400, 'The points for one post are mandatory.');

        $this->link($ctx, self::TYPE_FORUM_PARTICIPATION, (int) $thread->getIid(), ['pointsOne' => -1, 'pointsMany' => 5]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testAnAttendanceLinkScoresTheRecordedResult(): void
    {
        $ctx = $this->bootstrap('attendance');
        $attendance = $this->attendance($ctx, 20);
        $em = $this->getEntityManager();
        $em->persist(
            (new CAttendanceResult())
                ->setAttendance($em->getRepository(CAttendance::class)->find($attendance->getIid()))
                ->setUser($this->getUser($ctx['s1']->getUsername()))
                ->setScore(15)
        );
        $em->flush();
        $this->assertContains('Weekly attendance', array_column($this->offered($ctx, self::TYPE_ATTENDANCE), 'title'));

        $this->link($ctx, self::TYPE_ATTENDANCE, (int) $attendance->getIid());
        $this->assertResponseIsSuccessful();

        $totals = $this->totals($ctx);
        $this->assertEquals(75.0, $totals[$ctx['s1']->getUsername()], '15 of 20.');
        $this->assertEquals(0.0, $totals[$ctx['s2']->getUsername()]);
    }

    public function testASurveyLinkIsOfferedAndScoresZeroUntilTheLearnerAnswers(): void
    {
        $ctx = $this->bootstrap('survey');
        $survey = $this->survey($ctx, 'gblnk_svy');
        $titles = array_column($this->offered($ctx, self::TYPE_SURVEY), 'title');
        $this->assertContains('gblnk_svy: Satisfaction', $titles, 'A survey is listed with its code.');

        $this->link($ctx, self::TYPE_SURVEY, (int) $survey->getIid());
        $this->assertResponseIsSuccessful();

        $this->assertEquals(0.0, $this->totals($ctx)[$ctx['s1']->getUsername()]);
    }

    public function testUnlinkingAForumThreadGivesItsGradingBack(): void
    {
        $ctx = $this->bootstrap('unlink');
        $thread = $this->forumThread($ctx, false, 10);
        $created = $this->link($ctx, self::TYPE_FORUM_THREAD, (int) $thread->getIid(), ['weight' => 10]);
        $this->assertResponseIsSuccessful();
        $this->assertEquals(10.0, $this->freshThread($thread)->getThreadQualifyMax());

        $this->gbPost($ctx['client'], '/api/gradebook/links/action', $ctx['course'], [
            'action' => 'delete',
            'linkId' => $created['linkId'],
            'submittedCsrfToken' => $this->gbGet($ctx['client'], '/api/gradebook/overview', $ctx['course'])['linkCsrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        $fresh = $this->freshThread($thread);
        $this->assertEquals(0.0, $fresh->getThreadQualifyMax(), 'The thread is no longer graded.');
        $this->assertSame('', (string) $fresh->getThreadTitleQualify(), 'NULL on Oracle, which has no empty string.');
    }

    public function testAResourceThatIsNotInTheCourseCannotBeLinked(): void
    {
        $ctx = $this->bootstrap('foreign');

        $this->link($ctx, self::TYPE_LEARNING_PATH, 999999);
        $this->assertResponseStatusCodeSame(403);

        $this->link($ctx, 99, 1);
        $this->assertResponseStatusCodeSame(400, 'Unknown activity type.');

        $this->link($ctx, self::TYPE_ASSIGNMENT, 0);
        $this->assertResponseStatusCodeSame(400, 'A resource id is mandatory.');
    }
}
