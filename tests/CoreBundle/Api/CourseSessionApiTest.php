<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

use const JSON_THROW_ON_ERROR;

/**
 * Managing who attends a session: administrators, its coaches and its session administrator.
 *
 * @psalm-type Result = array{status: int, data: array<string, mixed>}
 */
final class CourseSessionApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTheFeatureIsSwitchedOffByDefault(): void
    {
        [$session] = $this->session('cs_off');
        $this->enable(false);

        $this->assertSame(403, $this->get('/api/course-sessions/list')['status']);
        $this->assertSame(403, $this->get($this->url($session, 'overview'))['status']);
        $this->assertSame(403, $this->action('subscribe-users', ['sessionId' => $session, 'userIds' => [1]])['status']);
    }

    public function testOnlyThoseInChargeOfASessionReachIt(): void
    {
        $this->enable();
        [$session, $course] = $this->session('cs_access');
        [$other] = $this->session('cs_elsewhere');
        $general = $this->createUser('cs_general');
        $courseCoach = $this->createUser('cs_coach');
        $sessionAdmin = $this->createUser('cs_sadmin');
        $student = $this->createUser('cs_student');
        $this->change($session, function (Session $s) use ($general, $courseCoach, $sessionAdmin, $student, $course): void {
            $s->addGeneralCoach($this->user($general));
            $s->addUserInCourse(Session::COURSE_COACH, $this->user($courseCoach), $this->course($course));
            $s->addSessionAdmin($this->user($sessionAdmin));
            $s->addUserInSession(Session::STUDENT, $this->user($student));
        });

        foreach ([$general, $courseCoach, $sessionAdmin] as $manager) {
            $list = $this->get('/api/course-sessions/list', $manager);
            $this->assertSame(200, $list['status'], $manager->getUsername().' '.json_encode($list['data']));
            $this->assertSame(['cs_access'], array_column($list['data']['items'], 'title'), $manager->getUsername());
            $this->assertFalse($list['data']['canCreate']);
            $this->assertSame(200, $this->get($this->url($session, 'overview'), $manager)['status'], $manager->getUsername());
            $this->assertSame(403, $this->get($this->url($other, 'overview'), $manager)['status'], $manager->getUsername());
        }
        $this->assertSame([], $this->get('/api/course-sessions/list', $student)['data']['items'], 'Attending is not managing.');
        foreach (['overview', 'users', 'users/'.$student->getId().'/courses'] as $path) {
            $this->assertSame(403, $this->get($this->url($session, $path), $student)['status'], $path);
        }
        $this->assertSame(403, $this->action('unsubscribe-users', ['sessionId' => $session, 'userIds' => [$student->getId()]], $student)['status']);

        // Which courses a student follows is for the session administrator, not for coaches.
        $courses = 'users/'.$student->getId().'/courses';
        $this->assertSame(403, $this->get($this->url($session, $courses), $general)['status']);
        $this->assertSame(200, $this->get($this->url($session, $courses), $sessionAdmin)['status']);
        $this->assertSame(403, $this->action('update-user-courses', ['sessionId' => $session, 'userId' => $student->getId()], $courseCoach)['status']);
        $this->assertSame(403, $this->action('update-user-courses', ['sessionId' => $session, 'userId' => $student->getId()], $general)['status']);
        $this->assertFalse($this->get($this->url($session, 'overview'), $general)['data']['canManageUserCourses']);

        $this->assertSame(400, $this->get($this->url(999999999, 'overview'))['status']);
    }

    public function testTheListIsFilteredSortedAndPaged(): void
    {
        $this->enable();
        [$first] = $this->session('cs_alpha');
        [$second] = $this->session('cs_beta');
        $this->change($second, static function (Session $s): void {
            $s->setAccessStartDate(new DateTime('2000-01-01'))->setAccessEndDate(new DateTime('2001-01-01'));
        });
        $titles = fn (string $query): array => array_column($this->get('/api/course-sessions/list'.$query)['data']['items'], 'title');

        $this->assertSame(['cs_alpha'], $titles('?name=cs_'), 'Only current sessions by default.');
        $this->assertSame(['cs_beta'], $titles('?name=cs_&active=0'));
        $this->assertSame(['cs_alpha', 'cs_beta'], $titles('?name=cs_&active=-1&sort=title'));
        $this->assertSame(['cs_beta', 'cs_alpha'], $titles('?name=cs_&active=-1&sort=title&order=desc'));
        $this->assertSame(['cs_alpha'], $titles('?name=cs_&courses=1'));
        $this->assertSame([], $titles('?name=cs_&courses=2'));
        $this->assertSame([], $titles('?name=cs_&users=9'));
        $this->assertSame([], $titles('?name=cs_&category=nothing'));
        $this->assertSame([], $titles('?name=cs_&startDate=1999'));
        $page = $this->get('/api/course-sessions/list?name=cs_&active=-1&sort=title&itemsPerPage=5&page=2')['data'];
        $this->assertSame([2, []], [$page['totalItems'], $page['items']]);
        $this->assertGreaterThan(0, $first);
    }

    public function testStudentsAreSubscribedListedAndRemoved(): void
    {
        $this->enable();
        [$session] = $this->session('cs_members');
        $anna = $this->createUser('cs_anna');
        $bert = $this->createUser('cs_bert');
        $url = $this->url($session, 'users');
        $names = fn (string $query): array => array_column($this->get($url.$query)['data']['items'] ?? [], 'username');

        $this->assertSame([], $names(''));
        $this->assertSame(['cs_anna', 'cs_bert'], $names('?view=available&search=cs_&sort=username'));
        $this->assertSame(['cs_bert', 'cs_anna'], $names('?view=available&search=cs_&sort=username&order=desc'));
        $this->assertSame(['cs_anna', 'cs_bert'], $names('?view=available&search=cs_&scope=no_session&sort=username'));
        $this->assertSame([], $names('?view=available&search=cs_&firstLetter=Q'));

        $gone = $this->createUser('cs_gone');
        $this->getEntityManager()->getConnection()->executeStatement('UPDATE user SET active = ? WHERE id = ?', [User::SOFT_DELETED, $gone->getId()]);
        $this->assertSame(['cs_anna', 'cs_bert'], $names('?view=available&search=cs_&sort=username'), 'Deleted accounts are not offered.');
        $this->assertSame(403, $this->action('subscribe-users', ['sessionId' => $session, 'userIds' => [$gone->getId()]])['status']);

        $this->assertSame(400, $this->action('subscribe-users', ['sessionId' => $session, 'userIds' => [0]])['status']);
        $this->assertSame(403, $this->action('subscribe-users', ['sessionId' => $session, 'userIds' => [999999999]])['status']);
        $added = $this->action('subscribe-users', ['sessionId' => $session, 'userIds' => [$anna->getId()]]);
        $this->assertSame(201, $added['status'], json_encode($added['data']));
        $this->assertSame(['cs_anna'], $names(''));
        $this->assertSame(['cs_bert'], $names('?view=available&search=cs_'), 'Not offered twice.');
        $overview = $this->get($this->url($session, 'overview'))['data'];
        $this->assertSame(['cs_anna'], array_column($overview['users'], 'username'));
        $this->assertSame('cs_members', $overview['session']['title']);
        $this->assertCount(1, $overview['courses']);

        // Removing someone who is not there is refused.
        $this->assertSame(403, $this->action('unsubscribe-users', ['sessionId' => $session, 'userIds' => [$bert->getId()]])['status']);
        $this->assertSame(400, $this->action('unsubscribe-users', ['sessionId' => $session, 'userIds' => []])['status']);
        $removed = $this->action('unsubscribe-users', ['sessionId' => $session, 'userIds' => [$anna->getId()]]);
        $this->assertSame(201, $removed['status'], json_encode($removed['data']));
        $this->assertSame([], $names(''));
    }

    public function testAStudentIsKeptOutOfSomeCourses(): void
    {
        $this->enable();
        [$session, $first] = $this->session('cs_courses');
        $second = (int) $this->createCourse('cs_courses_2')->getId();
        $student = $this->createUser('cs_partial');
        $this->change($session, function (Session $s) use ($second): void {
            $s->addCourse($this->course($second));
        });
        $this->action('subscribe-users', ['sessionId' => $session, 'userIds' => [$student->getId()]]);
        $avoid = fn (array $ids): array => $this->action('update-user-courses', ['sessionId' => $session, 'userId' => $student->getId(), 'avoidedCourseIds' => $ids]);
        $avoided = fn (): array => array_column($this->get($this->url($session, 'users/'.$student->getId().'/courses'))['data']['courses'], 'avoided', 'id');

        $this->assertSame([$first => false, $second => false], $avoided());
        $this->assertSame(403, $avoid([999999999])['status'], 'A course of another session.');
        $this->assertSame(422, $avoid([$first, $second])['status'], 'Not every course at once.');
        $this->assertSame(201, $avoid([$second])['status']);
        $this->assertSame([$first => false, $second => true], $avoided());
        $this->assertSame(201, $avoid([$first])['status']);
        $this->assertSame([$first => true, $second => false], $avoided());
    }

    public function testAStudentOfAnotherPortalCanBeAddedToThisOne(): void
    {
        $this->enable();
        [$session] = $this->session('cs_portal');
        $student = $this->createUser('cs_abroad');
        $this->action('subscribe-users', ['sessionId' => $session, 'userIds' => [$student->getId()]]);
        $body = ['sessionId' => $session, 'userId' => $student->getId()];
        $this->assertSame(400, $this->action('add-user-to-url', $body)['status'], 'There is only one portal.');

        $em = $this->getEntityManager();
        $em->persist((new AccessUrl())->setUrl('http://second.example.org/')->setDescription('')->setActive(1)->setCreatedBy((int) $this->getAdmin()->getId())->setTms(new DateTime()));
        $em->flush();
        $em->getConnection()->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$student->getId()]);
        $em->clear();

        // Access to a portal is given by its administrators, not by the tutors of the session.
        $tutor = $this->createUser('cs_portal_tutor');
        $this->change($session, fn (Session $s) => $s->addGeneralCoach($this->user($tutor)));
        $this->assertFalse($this->get($this->url($session, 'overview'), $tutor)['data']['users'][0]['canAddToCurrentUrl']);
        $this->assertSame(403, $this->action('add-user-to-url', $body, $tutor)['status']);
        $this->assertTrue($this->get($this->url($session, 'overview'))['data']['users'][0]['canAddToCurrentUrl']);
        $result = $this->action('add-user-to-url', $body);
        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertTrue($this->get($this->url($session, 'overview'))['data']['users'][0]['inCurrentUrl']);
    }

    /**
     * @return array{0: int, 1: int} the session and its only course
     */
    private function session(string $title): array
    {
        $course = (int) $this->createCourse($title.'_course')->getId();
        $session = (int) $this->createSession($title)->getId();
        $this->change($session, function (Session $s) use ($course): void {
            $s->addCourse($this->course($course));
            $s->setNbrCourses(1);
            // A new session ends the moment it is made: keep this one running.
            $s->setAccessEndDate(new DateTime('+1 year'));
        });

        return [$session, $course];
    }

    private function change(int $sessionId, callable $change): void
    {
        $em = $this->getEntityManager();
        $em->clear();
        $change($em->find(Session::class, $sessionId));
        $em->flush();
        $em->clear();
    }

    private function user(User $user): User
    {
        return $this->getEntityManager()->find(User::class, $user->getId());
    }

    private function course(int $id): Course
    {
        return $this->getEntityManager()->find(Course::class, $id);
    }

    private function enable(bool $on = true): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('session.allow_tutors_to_assign_students_to_session', $on ? 'true' : 'false')
        ;
    }

    private function url(int $session, string $path): string
    {
        return '/api/course-sessions/'.$session.'/'.$path;
    }

    /**
     * @return Result
     */
    private function get(string $url, ?User $user = null): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user ?? $this->getAdmin()))->request('GET', $url);

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true) ?? []];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function action(string $name, array $body, ?User $user = null): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user ?? $this->getAdmin()))->request(
            'POST',
            '/api/course-sessions/actions/'.$name,
            ['headers' => ['Content-Type' => 'application/ld+json'], 'body' => json_encode((object) $body, JSON_THROW_ON_ERROR)],
        );
        $status = $response->getStatusCode();

        return ['status' => $status, 'data' => json_decode($response->getContent(false), true) ?? []];
    }
}
