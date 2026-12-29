<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

use const JSON_THROW_ON_ERROR;

/**
 * A session coach may copy the current session course only into the same course in another
 * session they coach, and only when session.allow_session_course_copy_for_teachers is on.
 * The destination comes from the request, so the server must reject any other course or session:
 * otherwise a coach writes content into courses and sessions where they have no role.
 */
class SessionCourseCopyControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testOptionsOnlyListOtherSessionsWhereTheUserCoachesTheCourse(): void
    {
        $ctx = $this->setUpContext();

        $ctx['client']->loginUser($ctx['coach']);
        $this->request($ctx['client'], 'GET', $ctx['course'], $ctx['origin'], '/options');

        $this->assertResponseIsSuccessful();
        $ids = array_column($this->json($ctx['client'])['sessions'], 'id');
        $this->assertSame([(int) $ctx['coached']->getId()], $ids);
    }

    public function testCopyToASessionTheUserCoachesIsAllowed(): void
    {
        $ctx = $this->setUpContext();

        $ctx['client']->loginUser($ctx['coach']);
        $this->request($ctx['client'], 'POST', $ctx['course'], $ctx['origin'], '/execute', [
            'destinationSessionId' => $ctx['coached']->getId(),
        ]);

        $this->assertResponseIsSuccessful();
    }

    public function testTheMarksOfTheDestinationSessionAreNotLost(): void
    {
        $ctx = $this->setUpContext();
        $em = $this->getEntityManager();
        foreach (['origin', 'coached'] as $name) {
            $category = (new GradebookCategory())->setTitle($name)->setCourse($ctx['course'])->setSession($ctx[$name])->setUser($ctx['coach'])->setWeight(100)->setVisible(true);
            $evaluation = (new GradebookEvaluation())->setTitle($name.' exam')->setCourse($ctx['course'])->setCategory($category)->setCreatedAt(new DateTime())->setWeight(100)->setMax(20)->setVisible(1)->setType('evaluation')->setLocked(0);
            $em->persist($category);
            $em->persist($evaluation);
        }
        $em->flush();
        $exam = $evaluation->getId();
        $learner = $this->createUser('session_copy_marks')->getId();
        $connection = $em->getConnection();
        $connection->insert('gradebook_result', ['evaluation_id' => $exam, 'user_id' => $learner, 'score' => 17, 'created_at' => '2026-05-05 10:00:00']);

        $ctx['client']->loginUser($ctx['coach']);
        $this->request($ctx['client'], 'POST', $ctx['course'], $ctx['origin'], '/execute', ['destinationSessionId' => $ctx['coached']->getId()]);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($this->json($ctx['client'])['gradebookKept']);
        $this->assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM gradebook_result WHERE evaluation_id = ?', [$exam]));
    }

    public function testCopyToASessionTheUserDoesNotCoachIsDenied(): void
    {
        $ctx = $this->setUpContext();

        $ctx['client']->loginUser($ctx['coach']);
        $this->request($ctx['client'], 'POST', $ctx['course'], $ctx['origin'], '/execute', [
            'destinationSessionId' => $ctx['foreign']->getId(),
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testCopyToASessionWhereTheUserOnlyCoachesAnotherCourseIsDenied(): void
    {
        $ctx = $this->setUpContext();

        // Coach of another course of that session, not of this one.
        $other = $this->createCourse('Session copy other course');
        $ctx['foreign']->addCourse($other);
        $repo = self::getContainer()->get(SessionRepository::class);
        $repo->update($ctx['foreign']);
        $repo->addUserInCourse(Session::COURSE_COACH, $ctx['coach'], $other, $ctx['foreign']);

        $ctx['client']->loginUser($ctx['coach']);
        $this->request($ctx['client'], 'POST', $ctx['course'], $ctx['origin'], '/execute', [
            'destinationSessionId' => $ctx['foreign']->getId(),
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testCopyIsDeniedWhenTheSettingIsOff(): void
    {
        $ctx = $this->setUpContext(false);

        $ctx['client']->loginUser($ctx['coach']);
        $this->request($ctx['client'], 'GET', $ctx['course'], $ctx['origin'], '/options');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->request($ctx['client'], 'POST', $ctx['course'], $ctx['origin'], '/execute', [
            'destinationSessionId' => $ctx['coached']->getId(),
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testCopyIsDeniedFromAnEndedSession(): void
    {
        $ctx = $this->setUpContext();
        $ctx['origin']->setAccessEndDate(new DateTime('-1 day'))->setCoachAccessEndDate(new DateTime('-1 day'));
        $this->getEntityManager()->flush();

        $ctx['client']->loginUser($ctx['coach']);
        $this->request($ctx['client'], 'POST', $ctx['course'], $ctx['origin'], '/execute', [
            'destinationSessionId' => $ctx['coached']->getId(),
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testCopyIsDeniedOutsideASession(): void
    {
        $ctx = $this->setUpContext();
        $ctx['course']->addUserAsTeacher($ctx['coach']);
        $this->getEntityManager()->flush();

        $ctx['client']->loginUser($ctx['coach']);
        $ctx['client']->request('GET', $this->url($ctx['course'], 0, '/options'));

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testCopyIsDeniedToALearnerOfTheSession(): void
    {
        $ctx = $this->setUpContext();
        $learner = $this->createUser('session_copy_learner');
        self::getContainer()->get(SessionRepository::class)
            ->addUserInCourse(Session::STUDENT, $learner, $ctx['course'], $ctx['origin'])
        ;

        $ctx['client']->loginUser($learner);
        $this->request($ctx['client'], 'GET', $ctx['course'], $ctx['origin'], '/options');

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testCourseHomeShowsTheMaintenanceToolToTheCoachOnlyWhenTheSettingIsOn(): void
    {
        $ctx = $this->setUpContext();
        $ctx['client']->loginUser($ctx['coach']);

        $this->assertContains('course_maintenance', $this->courseToolTitles($ctx['client'], $ctx['course'], $ctx['origin']));

        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('session.allow_session_course_copy_for_teachers', 'false')
        ;

        $this->assertNotContains('course_maintenance', $this->courseToolTitles($ctx['client'], $ctx['course'], $ctx['origin']));
    }

    /**
     * A course in three sessions: the origin and another one coached by the same course coach,
     * and a third one the coach has no role in.
     *
     * @return array{client: KernelBrowser, coach: User, course: Course, origin: Session, coached: Session, foreign: Session}
     */
    private function setUpContext(bool $enabled = true): array
    {
        $client = static::createClient();
        Container::setContainer(self::getContainer());

        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('session.allow_session_course_copy_for_teachers', $enabled ? 'true' : 'false')
        ;

        /** @var SessionRepository $repo */
        $repo = self::getContainer()->get(SessionRepository::class);

        // CourseAccessResolver grants the session roles only in a course that is not open.
        $course = $this->createCourse('Session copy course');
        $course->setVisibility(Course::REGISTERED);
        $this->getEntityManager()->flush();

        $coach = $this->createUser('session_copy_coach', '', '', 'ROLE_TEACHER');

        $sessions = [];
        foreach (['origin', 'coached', 'foreign'] as $name) {
            $session = $this->createSession('Session copy '.$name);
            // A new session ends at once by default, which makes it read-only for its coaches.
            $session->setAccessEndDate(new DateTime('+1 day'))->setCoachAccessEndDate(new DateTime('+1 day'));
            $session->addCourse($course);
            $repo->update($session);
            $sessions[$name] = $session;
        }

        $repo->addUserInCourse(Session::COURSE_COACH, $coach, $course, $sessions['origin']);
        $repo->addUserInCourse(Session::COURSE_COACH, $coach, $course, $sessions['coached']);

        return ['client' => $client, 'coach' => $coach, 'course' => $course] + $sessions;
    }

    private function request(KernelBrowser $client, string $method, Course $course, Session $session, string $path, array $payload = []): void
    {
        $client->request(
            $method,
            $this->url($course, (int) $session->getId(), $path),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            'GET' === $method ? null : json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    private function url(Course $course, int $sessionId, string $path): string
    {
        return '/course_maintenance/'.$course->getResourceNode()->getId().'/session_copy'.$path
            .'?cid='.$course->getId().'&sid='.$sessionId.'&gid=0';
    }

    /**
     * @return list<string>
     */
    private function courseToolTitles(KernelBrowser $client, Course $course, Session $session): array
    {
        $client->request(
            'GET',
            '/api/c_tools?cid='.$course->getId().'&sid='.$session->getId(),
            [],
            [],
            ['HTTP_ACCEPT' => 'application/json']
        );
        $this->assertResponseIsSuccessful();

        return array_column(array_column($this->json($client), 'tool'), 'title');
    }

    private function json(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
