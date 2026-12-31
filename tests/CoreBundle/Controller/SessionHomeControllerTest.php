<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * The page of a session shows each user his courses, with the learning paths, the tests and his results in them.
 */
class SessionHomeControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private Session $session;
    private Course $course;
    private Course $otherCourse;
    private User $learner;
    private User $mate;
    private User $tutor;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $em = $this->getEntityManager();

        $this->learner = $this->createUser('session_home_learner');
        $this->mate = $this->createUser('session_home_mate');
        $this->tutor = $this->createUser('session_home_tutor', '', '', 'ROLE_TEACHER');
        $this->course = $this->createCourse('Session home course');
        $this->otherCourse = $this->createCourse('Session home other course');

        $this->session = $this->createSession('Session home');
        $this->session
            ->addGeneralCoach($this->tutor)
            ->addCourse($this->course)
            ->addCourse($this->otherCourse)
            ->setDescription('<p>Welcome</p><script>alert(1)</script>')
            ->setShowDescription(true)
        ;
        foreach ([$this->learner, $this->mate] as $user) {
            $this->session->addUserInSession(Session::STUDENT, $user);
            $this->session->addUserInCourse(Session::STUDENT, $user, $this->course);
        }
        $this->session->addUserInCourse(Session::STUDENT, $this->mate, $this->otherCourse);
        $em->persist($this->session);
        $em->flush();
    }

    public function testALearnerSeesOnlyHisCourses(): void
    {
        $data = $this->open($this->learner);

        self::assertSame('Session home', $data['title']);
        self::assertSame(['Session home course'], array_column($data['courses'], 'title'));
        self::assertSame(['Session home course'], array_column($data['statistics'], 'title'));
        self::assertNull($data['editUrl']);
        self::assertSame([], $data['sessions']);
        self::assertStringNotContainsString('script', $data['description']);
    }

    public function testATutorAndAnAdministratorSeeAllTheCourses(): void
    {
        $data = $this->open($this->tutor);
        self::assertCount(2, $data['courses']);
        self::assertSame([], $data['statistics']);
        self::assertSame(['Session home'], array_column($data['sessions'], 'title'));
        self::assertNull($data['editUrl']);

        $data = $this->open($this->getAdmin());
        self::assertCount(2, $data['courses']);
        self::assertSame('/admin/session-edit?id_session='.$this->session->getId(), $data['editUrl']);
    }

    public function testOthersCannotSeeTheSession(): void
    {
        $this->open($this->createUser('session_home_outsider'), 403);

        $hr = $this->createUser('session_home_hr', '', '', 'ROLE_HR');
        $this->session->addUserInSession(Session::DRH, $hr);
        $this->getEntityManager()->flush();
        $this->open($hr, 403);
    }

    public function testALearnerCannotSeeAFinishedSessionThatIsHidden(): void
    {
        $this->session
            ->setVisibility(Session::INVISIBLE)
            ->setAccessStartDate(new DateTime('-2 months'))
            ->setAccessEndDate(new DateTime('-1 month'))
        ;
        $this->getEntityManager()->flush();

        $this->open($this->learner, 403);
    }

    public function testTheNewTestsGoFirstAndEachAttemptHasItsRanking(): void
    {
        $done = $this->addQuiz('A done');
        $this->addQuiz('B new');
        $this->addQuiz('C hidden', ResourceLink::VISIBILITY_DRAFT);
        $this->addQuiz('D future')->setStartTime(new DateTime('+1 week'));
        $secret = $this->addQuiz('E secret')->setResultsDisabled(1);
        $this->addAttempt($done, $this->learner, 4);
        $this->addAttempt($done, $this->mate, 9);
        $this->addAttempt($done, $this->learner, 7);
        $this->addAttempt($secret, $this->learner, 3);

        $data = $this->open($this->learner);

        self::assertSame(['B new', 'A done', 'A done', 'E secret'], array_column($data['exercises'], 'title'));
        self::assertSame([false, true, true, true], array_column($data['exercises'], 'attempted'));
        self::assertSame([null, 1, 2, 1], array_column($data['exercises'], 'attempt'));
        self::assertEquals(7, $data['exercises'][2]['result']['score']);
        self::assertEquals(9, $data['exercises'][2]['best']['score']);
        self::assertSame('2/', substr($data['exercises'][2]['position'], 0, 2));
        // The learner must not know the score of the last test.
        self::assertNull($data['exercises'][3]['result']);
        self::assertNull($data['exercises'][3]['best']);

        $statistics = $data['statistics'][0];
        self::assertSame(3, $statistics['tests']);
        self::assertSame(1, $statistics['newTests']);
        self::assertNotContains('Session home course - E secret', array_column($data['chart'], 'label'));
        self::assertEquals(70, $data['chart'][array_search('Session home course - A done', array_column($data['chart'], 'label'), true)]['mine']);
    }

    public function testOnlyThePublishedLearningPathsAreListed(): void
    {
        $this->addLearningPath('Visible path');
        $this->addLearningPath('Hidden path', ResourceLink::VISIBILITY_DRAFT);
        $this->addLearningPath('Expired path')->setExpiredOn(new DateTime('-1 day'));
        $this->getEntityManager()->flush();

        $data = $this->open($this->learner);

        self::assertSame(['Visible path'], array_column($data['learningPaths'], 'title'));
        self::assertEquals(0, $data['learningPaths'][0]['progress']);
        self::assertFalse($data['learningPaths'][0]['news']['updated']);
        self::assertSame(1, $data['courses'][0]['learningPaths']);
    }

    public function testTheDetailOfACourseIsOnlyForItsLearnersAndWithoutTheHiddenTests(): void
    {
        $this->addQuiz('Published test');
        $this->addQuiz('Hidden test', ResourceLink::VISIBILITY_DRAFT);

        $this->client->loginUser($this->learner);
        $content = $this->request('/session-home-data/'.$this->session->getId().'/course/'.$this->course->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Published test', $content);
        self::assertStringNotContainsString('Hidden test', $content);

        $this->request('/session-home-data/'.$this->session->getId().'/course/'.$this->otherCourse->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheOnlyCourseOfASessionCanOpenDirectly(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('session.courses_list_session_title_link', '2');
        self::assertArrayNotHasKey('redirectUrl', $this->open($this->learner));

        $session = $this->createSession('Session home of one course')->addCourse($this->course);
        $session->addUserInSession(Session::STUDENT, $this->learner);
        $session->addUserInCourse(Session::STUDENT, $this->learner, $this->course);
        $this->getEntityManager()->flush();
        $this->session = $session;

        self::assertStringStartsWith('/course/'.$this->course->getId().'/home?sid='.$session->getId(), $this->open($this->learner)['redirectUrl']);
    }

    #[DataProvider('hiddenTabs')]
    public function testThePlatformHidesTabs(string $setting, array $expected): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('session.hide_tab_list', $setting);

        self::assertSame($expected, $this->open($this->learner)['hiddenTabs']);
    }

    public static function hiddenTabs(): iterable
    {
        yield 'none' => ['', []];

        yield 'JSON' => ['[0, 3]', [0, 3]];

        yield 'numbers' => ['1,4', [1, 4]];
    }

    private function open(User $user, int $status = 200): array
    {
        $this->client->loginUser($user);
        $content = $this->request('/session-home-data/'.$this->session->getId());
        self::assertResponseStatusCodeSame($status);

        return 200 === $status ? json_decode($content, true, 512, JSON_THROW_ON_ERROR) : [];
    }

    private function request(string $url): string
    {
        $this->client->request('GET', $url, server: ['HTTP_ACCEPT' => 'application/json']);

        return (string) $this->client->getResponse()->getContent();
    }

    private function addQuiz(string $title, int $visibility = ResourceLink::VISIBILITY_PUBLISHED): CQuiz
    {
        $quiz = (new CQuiz())->setTitle($title)->setParent($this->course)->setCreator($this->getAdmin());
        $quiz->addCourseLink($this->course, $this->session, null, $visibility);
        $this->getEntityManager()->persist($quiz);
        $this->getEntityManager()->flush();

        return $quiz;
    }

    private function addLearningPath(string $title, int $visibility = ResourceLink::VISIBILITY_PUBLISHED): CLp
    {
        $learningPath = (new CLp())->setTitle($title)->setLpType(CLp::LP_TYPE)->setParent($this->course)->setCreator($this->getAdmin());
        $learningPath->addCourseLink($this->course, $this->session, null, $visibility);
        self::getContainer()->get(CLpRepository::class)->createLp($learningPath);

        return $learningPath;
    }

    private function addAttempt(CQuiz $quiz, User $user, float $score): void
    {
        $this->getEntityManager()->persist((new TrackEExercise())
            ->setUser($user)
            ->setCourse($this->course)
            ->setSession($this->session)
            ->setQuiz($quiz)
            ->setStatus('')
            ->setScore($score)
            ->setMaxScore(10.0)
            ->setDataTracking('')
            ->setUserIp('127.0.0.1')
            ->setStartDate(new DateTime('-1 hour'))
            ->setExeDate(new DateTime())
            ->setExeDuration(60)
            ->setStepsCounter(1)
            ->setOrigLpId(0)
            ->setOrigLpItemId(0)
            ->setOrigLpItemViewId(0));
        $this->getEntityManager()->flush();
    }
}
