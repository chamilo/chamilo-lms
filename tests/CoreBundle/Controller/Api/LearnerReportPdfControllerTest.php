<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session as CoreSession;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\GlobalReporting\LearnerActivityReport;
use Chamilo\CoreBundle\Service\GlobalReporting\SessionLearnerReport;
use Chamilo\CoreBundle\Service\GlobalReporting\SessionLearningPathResults;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class LearnerReportPdfControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $coach;
    private User $learner;
    private User $outsider;
    private int $courseId;
    private int $sessionId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $suffix = bin2hex(random_bytes(4));
        $this->coach = $this->createUser('lrpcoach'.$suffix, '', '', 'ROLE_TEACHER');
        $this->learner = $this->createUser('lrplearner'.$suffix, '', '', 'ROLE_STUDENT');
        $this->outsider = $this->createUser('lrpoutsider'.$suffix, '', '', 'ROLE_STUDENT');
        $course = $this->createCourse('LRP course '.$suffix);
        $session = $this->createSession('LRP session '.$suffix);
        $session
            ->setAccessStartDate(new DateTime('-1 year'))
            ->setAccessEndDate(new DateTime('+1 year'))
        ;
        $session->addCourse($course)->addGeneralCoach($this->coach);
        $session->addUserInSession(0, $this->learner);
        $session->addUserInCourse(0, $this->learner, $course);
        $this->getEntityManager()->flush();
        $this->courseId = (int) $course->getId();
        $this->sessionId = (int) $session->getId();
    }

    public function testACoachOnlyExportsTheLearnersOfTheSession(): void
    {
        $this->client->loginUser($this->coach);
        $url = '/api/global-reporting/sessions/'.$this->sessionId.'/learner-report.pdf?type=achievement&userId=';

        $this->assertStringStartsWith('%PDF', $this->download($url.$this->learner->getId()));
        $this->assertStringStartsWith('PK', $this->download('/api/global-reporting/sessions/'.$this->sessionId.'/learner-reports.zip'));

        foreach (['learning-path-results', 'learning-path-certificate', 'learning-path-tests'] as $type) {
            $this->assertStringStartsWith('%PDF', $this->download(str_replace('achievement', $type, $url).$this->learner->getId()));
        }

        $this->client->request('GET', $url.$this->outsider->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', str_replace('achievement', 'learning-path-results', $url).$this->outsider->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheLearningPathResultsHaveTheAttemptsAndTheirQuestionCategories(): void
    {
        $this->bootLegacyHelpers();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $course = $em->find(Course::class, $this->courseId);
        $session = $em->find(CoreSession::class, $this->sessionId);
        $lp = (new CLp())->setTitle('LRP path')->setParent($course)->setCreator($this->getAdmin())->setLpType(CLp::LP_TYPE)->addCourseLink($course);
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $quiz = (new CQuiz())->setTitle('LRP quiz')->setParent($course)->setCreator($this->getAdmin())->addCourseLink($course);
        $em->persist($quiz);
        $category = (new CQuizQuestionCategory())->setTitle('Geography')->setParent($course)->setCreator($this->getAdmin())->addCourseLink($course);
        $em->persist($category);
        $questionIds = [];
        foreach ([2.0, 3.0, 5.0] as $index => $weighting) {
            $question = (new CQuizQuestion())->setQuestion('Question '.$index)->setPonderation($weighting)->setType(1)->setPosition($index)->setLevel(1)->setParent($course)->setCreator($this->getAdmin())->addCourseLink($course);
            if ($index < 2) {
                $question->addCategory($category);
            }
            $em->persist($question);
            $em->flush();
            $questionIds[] = (int) $question->getIid();
        }
        $item = (new CLpItem())->setTitle('Quiz')->setRef('ref')->setLp($lp)->setItemType('quiz')->setPath((string) $quiz->getIid())->setMaxScore(10.0);
        $view = (new CLpView())->setLp($lp)->setUser($this->learner)->setCourse($course)->setSession($session)->setViewCount(1)->setLastItem(0)->setProgress(100);
        $em->persist($item);
        $em->persist($view);
        $itemViews = [];
        foreach ([1, 2] as $attempt) {
            $itemViews[$attempt] = (new CLpItemView())->setItem($item)->setView($view)->setViewCount($attempt)->setStatus('completed')->setStartTime(1767225600 + $attempt)->setTotalTime(60)->setScore(2.0);
            $em->persist($itemViews[$attempt]);
        }
        $em->flush();
        foreach ([1 => 2.0, 2 => 8.0] as $attempt => $score) {
            $db->insert('track_e_exercises', [
                'exe_user_id' => $this->learner->getId(),
                'c_id' => $this->courseId,
                'session_id' => $this->sessionId,
                'exe_exo_id' => $quiz->getIid(),
                'exe_date' => '2026-03-1'.$attempt.' 10:00:00',
                'start_date' => '2026-03-1'.$attempt.' 09:00:00',
                'score' => $score,
                'max_score' => 10,
                'user_ip' => '127.0.0.1',
                'status' => '',
                'data_tracking' => implode(',', $questionIds),
                'steps_counter' => 0,
                'orig_lp_id' => $lp->getIid(),
                'orig_lp_item_id' => $item->getIid(),
                'orig_lp_item_view_id' => $itemViews[$attempt]->getIid(),
                'exe_duration' => 60,
                'questions_to_check' => '',
            ]);
        }
        $attemptId = (int) $db->fetchOne('SELECT MAX(exe_id) FROM track_e_exercises WHERE exe_user_id = ?', [$this->learner->getId()]);
        // The second question has two rows, as an answer with several options, and only the last one counts.
        foreach ([[$questionIds[0], 2], [$questionIds[1], 0], [$questionIds[1], 1], [$questionIds[2], 5]] as [$questionId, $marks]) {
            $db->insert('track_e_attempt', [
                'exe_id' => $attemptId,
                'user_id' => $this->learner->getId(),
                'question_id' => $questionId,
                'answer' => '1',
                'teacher_comment' => '',
                'marks' => $marks,
                'tms' => '2026-03-12 10:00:00',
                'seconds_spent' => 1,
            ]);
        }

        $courses = self::getContainer()->get(SessionLearningPathResults::class)->getCourses($session, $this->learner, false);
        $this->assertCount(1, $courses);
        $this->assertSame(['LRP path'], array_column($courses[0]['learningPaths'], 'title'));
        $learningPath = $courses[0]['learningPaths'][0];
        $this->assertSame(120, $learningPath['seconds']);
        $this->assertSame(8.0, $learningPath['items'][0]['score'], 'the last attempt counts');
        $this->assertTrue($learningPath['items'][0]['done']);
        $attempts = $learningPath['items'][0]['attempts'];
        $this->assertSame([2.0, 8.0], array_column($attempts, 'score'));
        $this->assertSame([['title' => 'Geography', 'score' => 3.0, 'maxScore' => 5.0]], $attempts[1]['categories']);
    }

    public function testATeacherOutsideTheSessionAndALearnerExportNothing(): void
    {
        $teacher = $this->createUser('lrpteacher'.bin2hex(random_bytes(4)), '', '', 'ROLE_TEACHER');
        foreach ([$teacher, $this->learner] as $user) {
            $this->client->loginUser($user);
            foreach ([
                '/api/global-reporting/sessions/'.$this->sessionId.'/learner-report.pdf?userId='.$this->learner->getId(),
                '/api/global-reporting/sessions/'.$this->sessionId.'/learner-reports.zip',
                '/api/global-reporting/learners/'.$this->learner->getId().'/activity-report',
                '/api/global-reporting/learners/'.$this->learner->getId().'/activity-report.pdf?from=2026-01-01&to=2026-01-31',
            ] as $url) {
                $this->client->request('GET', $url);
                self::assertResponseStatusCodeSame(403, $url);
            }
        }
    }

    public function testTheActivityReportNeedsTwoOrderedDates(): void
    {
        $this->client->loginUser($this->getAdmin());
        $url = '/api/global-reporting/learners/'.$this->learner->getId().'/activity-report.pdf';
        foreach (['', '?from=2026-01-01', '?from=01/01/2026&to=31/01/2026', '?from=2026-02-30&to=2026-03-01', '?from=2026-02-01&to=2026-01-01'] as $query) {
            $this->client->request('GET', $url.$query);
            self::assertResponseStatusCodeSame(400, $query);
        }
        foreach (['', '&mode=day', '&mode=day&reduced=1'] as $mode) {
            $this->assertStringStartsWith('%PDF', $this->download($url.'?from=2026-01-01&to=2026-01-31'.$mode));
        }
    }

    public function testTheReportIncludesTheLastDayAndSplitsTheConnectionsByLocalDay(): void
    {
        $this->bootLegacyHelpers();
        $userId = (int) $this->learner->getId();
        // Local times: a course connection on each day, and a platform connection that goes past midnight.
        $this->insertConnection('2026-03-10 09:00:00', '2026-03-10 09:10:00');
        $this->insertConnection('2026-03-11 22:30:00', '2026-03-11 22:50:00');
        $this->insertConnection('2026-03-12 08:00:00', '2026-03-12 08:05:00');
        $this->getEntityManager()->getConnection()->insert('track_e_login', [
            'login_user_id' => $userId,
            'login_date' => $this->utc('2026-03-10 20:00:00'),
            'logout_date' => $this->utc('2026-03-11 23:00:00'),
            'user_ip' => '127.0.0.1',
        ]);

        $report = self::getContainer()->get(LearnerActivityReport::class);
        $summary = $report->getSummary($userId, '2026-03-10', '2026-03-11');
        $this->assertSame(1800, $summary['seconds']);
        $this->assertCount(1, $summary['courses']);
        $this->assertCount(2, $summary['courses'][0]['connections']);
        $this->assertSame('2026-03-11 22:50', $summary['last']->format('Y-m-d H:i'));

        $days = $report->getDays($userId, '2026-03-10', '2026-03-11');
        $this->assertSame(['2026-03-10', '2026-03-11'], array_column($days, 'date'));
        $this->assertSame('23:59:59', $days[0]['logout']->format('H:i:s'));
        $this->assertSame('00:00:00', $days[1]['login']->format('H:i:s'));
        $this->assertSame(23 * 3600, $days[1]['seconds']);
        $this->assertSame(1200, $days[1]['courseSeconds']);
        $this->assertSame(23 * 3600 - 1200, $days[1]['outsideSeconds']);
    }

    public function testASessionWithoutCoursesHasAnEmptyReport(): void
    {
        $this->bootLegacyHelpers();
        $session = $this->createSession('LRP empty '.bin2hex(random_bytes(4)));
        $report = self::getContainer()->get(SessionLearnerReport::class)->build($session, $this->learner);

        $this->assertSame([], $report['courses']);
        $this->assertSame(0.0, $report['progress']);
    }

    /**
     * The legacy helpers read the current user and the session of the request.
     */
    private function bootLegacyHelpers(): void
    {
        $container = self::getContainer();
        Container::setContainer($container);
        Database::setManager($this->getEntityManager());
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);
        $admin = $this->getAdmin();
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
    }

    private function insertConnection(string $login, string $logout): void
    {
        $this->getEntityManager()->getConnection()->insert('track_e_course_access', [
            'user_id' => (int) $this->learner->getId(),
            'c_id' => $this->courseId,
            'session_id' => $this->sessionId,
            'login_course_date' => $this->utc($login),
            'logout_course_date' => $this->utc($logout),
            'counter' => 1,
            'user_ip' => '127.0.0.1',
        ]);
    }

    private function utc(string $localDate): string
    {
        return (new DateTimeImmutable($localDate, new DateTimeZone(api_get_timezone())))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s')
        ;
    }

    private function download(string $url): string
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $this->assertInstanceOf(BinaryFileResponse::class, $this->client->getResponse());

        return $this->client->getInternalResponse()->getContent();
    }
}
