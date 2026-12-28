<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The lists behind the multi-portal administration pages, and what an administrator of one portal sees of them.
 */
final class AccessUrlListDataTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string BASE = '/admin/urls-data';

    private KernelBrowser $client;
    private AccessUrl $child;
    private User $rootAdmin;
    private User $childAdmin;
    private int $course;
    private int $otherCourse;
    private int $session;
    private int $learner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $admin = $this->getAdmin();
        $root = $this->getAccessUrl();

        $this->child = (new AccessUrl())
            ->setUrl('https://lists-'.uniqid().'.example.org/')
            ->setDescription('Child portal')
            ->setActive(1)
            ->setCreator($admin)
            ->setSuperior($root)
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($this->child);

        $this->rootAdmin = $this->userOn('aul_root', $root, 'ROLE_GLOBAL_ADMIN');
        $this->childAdmin = $this->userOn('aul_child_admin', $this->child, 'ROLE_GLOBAL_ADMIN');
        $this->learner = (int) $this->userOn('aul_learner', $this->child)->getId();
        $this->course = (int) $this->createCourse('aul_course_child')->getId();
        $this->otherCourse = (int) $this->createCourse('aul_course_root')->getId();
        $this->session = (int) $this->createSession('aul_session')->getId();

        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $child = (int) $this->child->getId();
        $db->insert('access_url_rel_course', ['access_url_id' => $child, 'c_id' => $this->course]);
        $db->insert('access_url_rel_session', ['access_url_id' => $child, 'session_id' => $this->session]);

        $em->clear();
        $session = $em->find(Session::class, $this->session);
        $course = $em->find(Course::class, $this->course);
        $session->addCourse($course);
        $session->addUserInCourse(Session::STUDENT, $em->find(User::class, $this->learner), $course);
        $em->flush();
        $em->clear();
        $db->insert('course_rel_user', ['c_id' => $this->course, 'user_id' => $this->learner, 'status' => 5, 'relation_type' => 0, 'sort' => 0, 'user_course_cat' => 0, 'legal_agreement' => 0, 'progress' => 0, 'is_tutor' => 0]);
        $db->insert('track_e_course_access', [
            'c_id' => $this->course, 'user_id' => $this->learner, 'session_id' => $this->session,
            'login_course_date' => (new DateTime('-2 hours'))->format('Y-m-d H:i:s'),
            'logout_course_date' => (new DateTime('-1 hour'))->format('Y-m-d H:i:s'),
            'counter' => 1, 'user_ip' => '127.0.0.1',
        ]);
    }

    public function testOnlyGlobalAdministratorsReadThem(): void
    {
        $this->client->loginUser($this->userOn('aul_plain_admin', $this->getAccessUrl(), 'ROLE_ADMIN'));

        foreach (['', '/users', '/courses', '/users/'.$this->learner.'/urls', '/courses/'.$this->course.'/detail', '/logins'] as $path) {
            $this->client->request('GET', self::BASE.$path);
            $this->assertSame(403, $this->client->getResponse()->getStatusCode(), $path);
        }
    }

    public function testThePortalListCountsAndNamesTheAdministrators(): void
    {
        $all = $this->data('', $this->rootAdmin);
        $byId = array_column($all['items'], null, 'id');
        $child = $byId[$this->child->getId()];
        $this->assertSame([2, 1, 1, 1], [$child['userCount'], $child['courseCount'], $child['sessionCount'], $child['depth']]);
        $this->assertSame(['aul_child_admin'], array_column($child['admins'], 'username'));
        $this->assertArrayHasKey($this->getAccessUrl()->getId(), $byId);
        $this->assertGreaterThan($child['userCount'], $all['system']['totalUsers']);

        $mine = $this->data('', $this->childAdmin);
        $this->assertSame([$this->child->getId()], array_column($mine['items'], 'id'), 'Only their own portal.');
        $this->assertSame([2, 1, 1], [$mine['system']['totalUsers'], $mine['system']['totalCourses'], $mine['system']['totalSessions']]);
    }

    public function testUsersAndCoursesAreSearchedWithinWhatTheAdministratorManages(): void
    {
        $usernames = fn (string $query, User $as): array => array_column($this->data('/users'.$query, $as)['items'], 'username');
        $this->assertSame(['aul_child_admin', 'aul_learner'], $usernames('', $this->childAdmin));
        $this->assertSame(['aul_learner'], $usernames('?search=aul_learner', $this->childAdmin));
        $this->assertSame([], $usernames('?search=aul_root', $this->childAdmin), 'Outside their portal.');
        $this->assertSame(['aul_root'], $usernames('?search=aul_root', $this->rootAdmin));
        $paged = $this->data('/users?limit=1&page=2', $this->childAdmin);
        $this->assertSame([2, 'aul_learner'], [$paged['totalItems'], $paged['items'][0]['username']]);
        $this->assertSame([$this->child->getId()], array_column($paged['items'][0]['urls'], 'id'));

        $titles = fn (User $as): array => array_column($this->data('/courses?search=aul_course', $as)['items'], 'title');
        $this->assertSame(['aul_course_child'], $titles($this->childAdmin));
        $this->assertSame(['aul_course_child', 'aul_course_root'], $titles($this->rootAdmin));
        $course = $this->data('/courses?search=aul_course_child', $this->childAdmin)['items'][0];
        $this->assertSame([$this->child->getId()], array_column($course['urls'], 'id'));
    }

    public function testAUsersPortalsShowWhereEachCourseIs(): void
    {
        $pairs = '?pairs='.$this->course.':0,'.$this->course.':'.$this->session.',junk,';
        $urls = $this->data('/users/'.$this->learner.'/urls'.$pairs, $this->childAdmin)['urls'];

        $this->assertSame([$this->child->getId()], array_column($urls, 'id'));
        $this->assertSame([[0, null], [$this->session, 'aul_session']], array_map(static fn (array $r): array => [$r['sessionId'], $r['sessionTitle']], $urls[0]['rows']));

        $this->client->loginUser($this->childAdmin);
        $this->client->request('GET', self::BASE.'/users/'.$this->rootAdmin->getId().'/urls');
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testACourseIsDetailedByPortalAndSession(): void
    {
        $detail = $this->data('/courses/'.$this->course.'/detail', $this->childAdmin);

        $this->assertSame([1, 3600, 1, 1], [$detail['metrics']['learners'], $detail['metrics']['totalTimeSeconds'], $detail['metrics']['sessionsCount'], $detail['metrics']['urlsCount']]);
        $url = $detail['urls'][0];
        $this->assertSame($this->child->getId(), $url['id']);
        $this->assertSame([1, 0], [$url['direct']['learners'], $url['direct']['totalTimeSeconds']]);
        $this->assertSame([['aul_session', 1, 3600]], array_map(static fn (array $s): array => [$s['title'], $s['learners'], $s['totalTimeSeconds']], $url['sessions']));

        $this->client->loginUser($this->childAdmin);
        foreach ([$this->otherCourse, 999999999] as $course) {
            $this->client->request('GET', self::BASE.'/courses/'.$course.'/detail');
            $this->assertSame(404, $this->client->getResponse()->getStatusCode(), (string) $course);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function data(string $path, User $as): array
    {
        $this->client->loginUser($as);
        $this->client->request('GET', self::BASE.$path);
        $response = $this->client->getResponse();
        $this->assertSame(200, $response->getStatusCode(), $path.' '.substr((string) $response->getContent(), 0, 500));

        return json_decode((string) $response->getContent(), true);
    }

    private function userOn(string $username, AccessUrl $url, string $role = ''): User
    {
        $repository = self::getContainer()->get(UserRepository::class);
        $user = $repository->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(1)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($this->getAdmin())
            ->setCurrentUrl($url)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
        ;
        if ('' !== $role) {
            $user->addRole($role);
        }
        $repository->updateUser($user);
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        if (false === $db->fetchOne('SELECT id FROM access_url_rel_user WHERE user_id = ? AND access_url_id = ?', [$user->getId(), $url->getId()])) {
            $db->insert('access_url_rel_user', ['access_url_id' => $url->getId(), 'user_id' => $user->getId()]);
        }

        return $user;
    }
}
