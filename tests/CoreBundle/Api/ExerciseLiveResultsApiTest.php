<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateInterval;
use DateTime;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The live results page lets a teacher watch an exam while it runs: every ongoing attempt must be there however old, a
 * finished one only while it is recent, and nothing from another exercise, another session, or for anybody but the
 * teachers of the course.
 */
final class ExerciseLiveResultsApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheLivePageListsOngoingAttemptsFirstAndRecentFinishedOnesWithTheirProgress(): void
    {
        $f = $this->createExam('live_main');
        $this->showIpAddresses();

        $data = $this->live($f['teacher'], $f['quiz'], $f['course'])->toArray();

        $this->assertSame((int) $f['quiz']->getIid(), $data['exerciseId']);
        $this->assertSame('Live exam', $data['title']);
        $this->assertTrue($data['canManage']);
        $this->assertSame(2, $data['totalItems'], 'The old finished attempt, the other exercise and the session attempt are not listed.');
        $this->assertSame(['ongoing', 'completed'], array_map(static fn (array $row): string => 'incomplete' === $row['status'] ? 'ongoing' : 'completed', $data['attempts']), 'Ongoing attempts come first.');
        [$ongoing, $finished] = $data['attempts'];

        $this->assertSame($f['learners'][0]->getUsername(), $ongoing['username']);
        $this->assertSame($f['learners'][0]->getFullName(), $ongoing['fullName']);
        $this->assertSame('Ongoing', $ongoing['statusLabel'], 'An ongoing attempt is listed even though it started hours ago.');
        $this->assertNull($ongoing['completedAt'], 'An ongoing attempt has no completion date.');
        $this->assertSame(2, $ongoing['answeredQuestions'], 'Two answer rows of one question count once.');
        $this->assertEquals(0, $ongoing['score']);
        $this->assertEquals(0, $ongoing['percentage']);
        $this->assertSame('127.0.0.1', $ongoing['ip']);

        $this->assertSame($f['learners'][1]->getUsername(), $finished['username']);
        $this->assertSame('completed', $finished['status']);
        $this->assertSame('Completed', $finished['statusLabel']);
        $this->assertNotNull($finished['completedAt']);
        $this->assertSame(1, $finished['answeredQuestions']);
        $this->assertEquals(7.5, $finished['score']);
        $this->assertEquals(10, $finished['maxScore']);
        $this->assertEquals(75, $finished['percentage']);
        $this->assertSame(
            $finished['completedAt'],
            $finished['lastActivityAt'],
            'The last activity of a finished attempt is its completion.'
        );
        $this->assertGreaterThan(strtotime($ongoing['startedAt']), strtotime($ongoing['lastActivityAt']), 'The last activity of an ongoing attempt is its latest answer, not its start.');
        $this->assertSame(['totalAttempts' => 2, 'ongoingAttempts' => 1, 'completedAttempts' => 1, 'answeredQuestions' => 3, 'minutes' => 60], $data['summary']);
        $this->assertSame(['minutes' => 60, 'status' => 'all'], $data['filters']);
    }

    public function testTheTimeLeftIsShownForTheOngoingAttemptsOfATestWithATimeLimit(): void
    {
        $f = $this->createExam('live_left');
        $limit = function (int $minutes) use ($f): void {
            $this->getEntityManager()->getConnection()->executeStatement('UPDATE c_quiz SET expired_time = ? WHERE iid = ?', [$minutes, $f['quiz']->getIid()]);
            $this->getEntityManager()->clear();
        };
        $this->assertSame([null, null], array_column($this->live($f['teacher'], $f['quiz'], $f['course'])->toArray()['attempts'], 'remainingSeconds'), 'Without a limit there is nothing to count.');

        $limit(310);
        [$ongoing, $finished] = array_column($this->live($f['teacher'], $f['quiz'], $f['course'])->toArray()['attempts'], 'remainingSeconds');
        $this->assertEqualsWithDelta(600, $ongoing, 60, 'It started 300 minutes ago, out of 310.');
        $this->assertNull($finished);

        $limit(30);
        $this->assertSame(0, $this->live($f['teacher'], $f['quiz'], $f['course'])->toArray()['attempts'][0]['remainingSeconds'], 'Never below zero.');
    }

    public function testTheTimeWindowAndTheStatusFilterNarrowTheList(): void
    {
        $f = $this->createExam('live_filters');
        $usernames = static fn (array $data): array => array_column($data['attempts'], 'username');
        $ongoing = $f['learners'][0]->getUsername();
        $recent = $f['learners'][1]->getUsername();
        $old = $f['learners'][2]->getUsername();

        $wide = $this->live($f['teacher'], $f['quiz'], $f['course'], '&minutes=240')->toArray();
        $this->assertSame([$ongoing, $recent, $old], $usernames($wide), 'A longer window brings back the attempt finished three hours ago.');
        $this->assertSame(240, $wide['filters']['minutes']);

        $onlyOngoing = $this->live($f['teacher'], $f['quiz'], $f['course'], '&status=incomplete')->toArray();
        $this->assertSame([$ongoing], $usernames($onlyOngoing));
        $this->assertSame('incomplete', $onlyOngoing['filters']['status']);
        $this->assertSame(['totalAttempts' => 1, 'ongoingAttempts' => 1, 'completedAttempts' => 0, 'answeredQuestions' => 2, 'minutes' => 60], $onlyOngoing['summary']);

        $onlyFinished = $this->live($f['teacher'], $f['quiz'], $f['course'], '&status=completed&minutes=240')->toArray();
        $this->assertSame([$recent, $old], $usernames($onlyFinished));

        $this->assertSame(1, $this->live($f['teacher'], $f['quiz'], $f['course'], '&minutes=0')->toArray()['filters']['minutes'], 'A window below one minute is raised to one minute.');
        $this->assertSame(1440, $this->live($f['teacher'], $f['quiz'], $f['course'], '&minutes=99999')->toArray()['filters']['minutes'], 'A window beyond a day is cut to a day.');
        $unknown = $this->live($f['teacher'], $f['quiz'], $f['course'], '&status=everything')->toArray();
        $this->assertSame('all', $unknown['filters']['status'], 'An unknown status falls back to all.');
        $this->assertCount(2, $unknown['attempts']);
    }

    public function testTheLearnersIpAddressIsHiddenWhenThePlatformAsksForIt(): void
    {
        $f = $this->createExam('live_ip');
        $settings = self::getContainer()->get(SettingsManager::class);

        $this->assertSame('', $this->live($f['teacher'], $f['quiz'], $f['course'])->toArray()['attempts'][0]['ip'], 'A platform keeps the addresses private by default.');

        $this->showIpAddresses();
        $this->assertSame('127.0.0.1', $this->live($f['teacher'], $f['quiz'], $f['course'])->toArray()['attempts'][0]['ip']);

        $settings->updateSetting('exercise.exercise_hide_ip', 'true');
        $this->assertSame('', $this->live($f['teacher'], $f['quiz'], $f['course'])->toArray()['attempts'][0]['ip'], 'The exercise setting hides the address.');

        $settings->updateSetting('exercise.exercise_hide_ip', 'false');
        $settings->updateSetting('tracking.hide_ip_address', 'true');
        $this->assertSame('', $this->live($f['teacher'], $f['quiz'], $f['course'])->toArray()['attempts'][0]['ip'], 'The platform-wide tracking setting hides it as well.');
    }

    public function testTheSessionPageListsTheAttemptsOfThatSessionOnly(): void
    {
        $f = $this->createExam('live_session');
        $session = $this->createSession('Live session '.bin2hex(random_bytes(3)));
        $session->addCourse($f['course'])->addGeneralCoach($f['teacher']);
        self::getContainer()->get(SessionRepository::class)->update($session);
        $this->createAttempt($f['learners'][2], $f['quiz'], $f['course'], 'incomplete', 5, 5, 0.0, [], $session);

        $inSession = $this->live($f['teacher'], $f['quiz'], $f['course'], '', (int) $session->getId())->toArray();
        $inCourse = $this->live($f['teacher'], $f['quiz'], $f['course'])->toArray();

        $this->assertSame([$f['learners'][2]->getUsername()], array_column($inSession['attempts'], 'username'));
        $this->assertNotContains($f['learners'][2]->getUsername(), array_column($inCourse['attempts'], 'username'));
    }

    public function testOnlyTheTeachersOfTheCourseCanWatchItsLiveResults(): void
    {
        $f = $this->createExam('live_access');
        $outsider = $this->createUser('live_access_outsider');
        $foreignCourse = $this->createCourse('Foreign live course');
        $foreignTeacher = $this->createUser('live_access_foreign_teacher', '', '', 'ROLE_TEACHER');
        $foreignCourse->addUserAsTeacher($foreignTeacher);
        $f['course']->setVisibility(Course::CLOSED);
        $courseRepository = self::getContainer()->get(CourseRepository::class);
        $courseRepository->update($f['course']);
        $courseRepository->update($foreignCourse);

        foreach ([$f['learners'][0], $outsider] as $user) {
            $response = $this->live($user, $f['quiz'], $f['course']);
            $this->assertSame(403, $response->getStatusCode());
            $this->assertStringNotContainsString($f['learners'][1]->getUsername(), $response->getContent(false), 'No learner name may leak.');
        }
        $this->assertSame(403, $this->live($foreignTeacher, $f['quiz'], $foreignCourse)->getStatusCode(), 'A teacher cannot watch the exam of another course through their own course id.');
        $this->assertSame(404, $this->live($f['teacher'], null, $f['course'], '', 0, 987654)->getStatusCode());
        $this->assertSame(400, $this->live($f['teacher'], null, $f['course'], '', 0, 0)->getStatusCode());
        $this->assertSame(200, $this->live($f['teacher'], $f['quiz'], $f['course'])->getStatusCode());
    }

    public function testATeacherInStudentViewCannotWatchTheLiveResults(): void
    {
        $f = $this->createExam('live_student_view');
        self::getContainer()->get(SettingsManager::class)->updateSetting('course.student_view_enabled', 'true');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($f['teacher']));
        $url = '/api/exercise/runtime/'.$f['quiz']->getIid().'/live-results?cid='.$f['course']->getId().'&sid=0';
        $toggle = '/toggle_student_view?cid='.$f['course']->getId().'&sid=0';

        $this->assertSame(200, $client->request('GET', $url)->getStatusCode());
        $client->request('GET', $toggle)->getStatusCode();
        $this->assertSame(403, $client->request('GET', $url)->getStatusCode(), 'In the student view the teacher sees what a learner sees: no live results.');
        $client->request('GET', $toggle)->getStatusCode();
        $this->assertSame(200, $client->request('GET', $url)->getStatusCode(), 'Leaving the student view brings the page back.');
    }

    /**
     * Learner 1 has an ongoing attempt started five hours ago, learner 2 finished ten minutes ago, learner 3 finished
     * three hours ago. Noise: an attempt of another exercise and one in a session.
     *
     * @return array{course: Course, teacher: User, learners: list<User>, quiz: CQuiz}
     */
    private function createExam(string $prefix): array
    {
        $course = $this->createCourse('Live results '.$prefix);
        $teacher = $this->createUser($prefix.'_teacher', '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        $learners = [];
        foreach ([1, 2, 3] as $number) {
            $learner = $this->createUser($prefix.'_learner_'.$number);
            $course->addUserAsStudent($learner);
            $learners[] = $learner;
        }
        self::getContainer()->get(CourseRepository::class)->update($course);

        $quiz = $this->createQuiz($course, 'Live exam');
        $other = $this->createQuiz($course, 'Another exam');
        $first = $this->createQuestion($course, 'First question');
        $second = $this->createQuestion($course, 'Second question');

        $this->createAttempt($learners[0], $quiz, $course, 'incomplete', 300, 300, 0.0, [[$first, 120], [$first, 110], [$second, 100]]);
        $this->createAttempt($learners[1], $quiz, $course, '', 20, 10, 7.5, [[$first, 15]]);
        $this->createAttempt($learners[2], $quiz, $course, '', 200, 180, 3.0, [[$second, 185]]);
        $this->createAttempt($learners[2], $other, $course, '', 20, 10, 1.0, []);
        $session = $this->createSession('Noise session '.bin2hex(random_bytes(3)));
        $session->addCourse($course);
        self::getContainer()->get(SessionRepository::class)->update($session);
        $this->createAttempt($learners[1], $quiz, $course, '', 20, 10, 2.0, [], $session);

        return ['course' => $course, 'teacher' => $teacher, 'learners' => $learners, 'quiz' => $quiz];
    }

    private function createQuiz(Course $course, string $title): CQuiz
    {
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->setMaxAttempt(0)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $this->getEntityManager()->getRepository(CQuiz::class)->create($quiz);

        return $quiz;
    }

    private function createQuestion(Course $course, string $title): CQuizQuestion
    {
        $question = (new CQuizQuestion())
            ->setQuestion($title)
            ->setDescription('')
            ->setType(1)
            ->setLevel(1)
            ->setPosition(1)
            ->setPonderation(5.0)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $this->getEntityManager()->getRepository(CQuizQuestion::class)->create($question);

        return $question;
    }

    /**
     * @param list<array{0: CQuizQuestion, 1: int}> $answers question and how many minutes ago it was answered
     */
    private function createAttempt(User $user, CQuiz $quiz, Course $course, string $status, int $startedMinutesAgo, int $endedMinutesAgo, float $score, array $answers, ?Session $session = null): TrackEExercise
    {
        $em = $this->getEntityManager();
        $attempt = (new TrackEExercise())
            ->setUser($user)
            ->setCourse($course)
            ->setSession($session)
            ->setQuiz($quiz)
            ->setStatus($status)
            ->setScore($score)
            ->setMaxScore(10.0)
            ->setDataTracking('')
            ->setUserIp('127.0.0.1')
            ->setStartDate($this->minutesAgo($startedMinutesAgo))
            ->setExeDate($this->minutesAgo($endedMinutesAgo))
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0)
        ;
        $em->persist($attempt);
        foreach ($answers as $position => [$question, $minutesAgo]) {
            $em->persist(
                (new TrackEAttempt())
                    ->setTrackEExercise($attempt)
                    ->setUser($user)
                    ->setQuestionId((int) $question->getIid())
                    ->setAnswer('1')
                    ->setPosition($position + 1)
                    ->setMarks(0.0)
                    ->setTeacherComment('')
                    ->setTms($this->minutesAgo($minutesAgo))
                    ->setSecondsSpent(5)
            );
        }
        $em->flush();

        return $attempt;
    }

    private function showIpAddresses(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('tracking.hide_ip_address', 'false');
        $settings->updateSetting('exercise.exercise_hide_ip', 'false');
    }

    private function minutesAgo(int $minutes): DateTime
    {
        return (new DateTime())->sub(new DateInterval('PT'.$minutes.'M'));
    }

    private function live(User $user, ?CQuiz $quiz, Course $course, string $query = '', int $sessionId = 0, ?int $exerciseId = null): ResponseInterface
    {
        $id = $exerciseId ?? (int) $quiz?->getIid();
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request('GET', '/api/exercise/runtime/'.$id.'/live-results?cid='.$course->getId().'&sid='.$sessionId.$query);
        $response->getStatusCode();

        return $response;
    }
}
