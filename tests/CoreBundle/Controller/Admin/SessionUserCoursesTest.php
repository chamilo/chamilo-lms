<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Service\Admin\UserExportService;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionUserCoursesTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testUserCourseAccessPreservesMembershipAndTutorRelationships(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $learner = $this->createUser('qa05access'.$suffix, '', '', 'ROLE_TEACHER');
            $outsider = $this->createUser('qa05outside'.$suffix, '', '', 'ROLE_STUDENT');
            $noCourse = $this->createUser('qa05nocourse'.$suffix, '', '', 'ROLE_STUDENT');
            $foreign = $this->createUser('qa05foreign'.$suffix, '', '', 'ROLE_STUDENT');
            $course = $this->createCourse('QA05 access A '.$suffix);
            $other = $this->createCourse('QA05 access B '.$suffix);
            $coached = $this->createCourse('QA05 access C '.$suffix);
            $unrelated = $this->createCourse('QA05 access D '.$suffix);
            $session = $this->createSession('QA05 access '.$suffix);
            $session->addCourse($course)->addCourse($other)->addCourse($coached)->setNbrCourses(3);
            $session->addUserInSession(Session::STUDENT, $learner)->addUserInSession(Session::STUDENT, $noCourse)->addUserInSession(Session::STUDENT, $foreign);
            $session->addUserInCourse(Session::STUDENT, $learner, $course);
            $session->addUserInCourse(Session::COURSE_COACH, $learner, $coached);
            $em->persist($session);
            $em->flush();
            $id = (int) $session->getId();
            $userId = (int) $learner->getId();
            $a = (int) $course->getId();
            $b = (int) $other->getId();
            $c = (int) $coached->getId();
            $query = '?cid=0&sid=0&gid=0';
            $path = '/admin/session-user-courses-data/'.$id.'/'.$userId.$query;
            $action = '/admin/session-overview-data/'.$id.$query;
            $db->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [(int) $foreign->getId()]);
            $client->loginUser($admin);
            $client->request('GET', $action, [], [], $server);
            self::assertResponseIsSuccessful();
            $overviewUsers = array_column($this->data($client)['users'], null, 'userId');
            self::assertSame('/reporting/learners/'.$userId.'?returnTo=admin-session-overview&returnOverviewSessionId='.$id, $overviewUsers[$userId]['reportingUrl']);
            self::assertArrayNotHasKey((int) $foreign->getId(), $overviewUsers);
            self::assertArrayNotHasKey((int) $outsider->getId(), $overviewUsers);
            $client->request('GET', '/admin/session-user-courses-data/'.$id.'/'.$outsider->getId().$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/admin/session-user-courses-data/'.$id.'/'.$foreign->getId().$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', $path, [], [], $server);
            self::assertResponseIsSuccessful();
            $snapshot = $this->data($client);
            $courses = array_column($snapshot['courses'], null, 'id');
            self::assertFalse($courses[$a]['blocked']);
            self::assertTrue($courses[$b]['blocked']);
            self::assertTrue($courses[$c]['protected']);
            $payload = ['action' => 'user-courses', 'id' => $userId, 'revision' => $snapshot['revision'], 'ids' => [$a]];
            $this->post($client, $action, array_replace($payload, ['ids' => [$a, $b, $c]]), $server);
            self::assertResponseStatusCodeSame(422);
            $this->post($client, $action, array_replace($payload, ['ids' => [$c]]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, array_replace($payload, ['ids' => [(int) $unrelated->getId()]]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, $payload, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, $payload, $server);
            self::assertResponseIsSuccessful();
            $this->post($client, $action, $payload, $server);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ?', [$id, $a, $userId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $b, $userId, Session::STUDENT]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $c, $userId, Session::COURSE_COACH]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $userId, Session::STUDENT]));
            self::assertSame(0, (int) $db->fetchOne('SELECT nbr_users FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$id, $a]));
            self::assertSame(1, (int) $db->fetchOne('SELECT nbr_users FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$id, $b]));
            $export = self::getContainer()->get(UserExportService::class);
            $rows = iterator_to_array($export->rows($portal, (int) $portal->getId(), 0, $id, []));
            self::assertContains($userId, array_column($rows, 0));
            self::assertContains((int) $noCourse->getId(), array_column($rows, 0));
            self::assertNotContains((int) $foreign->getId(), array_column($rows, 0));
            self::assertNotContains((int) $outsider->getId(), array_column($rows, 0));
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }

    public function testTheAdministratorAddsDaysToTheSessionOfOneLearner(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = bin2hex(random_bytes(4));
        $admin = $this->getAdmin();
        $learner = $this->createUser('lot109a'.$suffix, '', '', 'ROLE_STUDENT');
        $other = $this->createUser('lot109b'.$suffix, '', '', 'ROLE_STUDENT');
        $outsider = $this->createUser('lot109c'.$suffix, '', '', 'ROLE_STUDENT');
        $manager = $this->createUser('lot109d'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
        $course = $this->createCourse('Lot109 '.$suffix);
        $session = $this->createSession('Lot109 '.$suffix);
        $session->setDuration(30)->addCourse($course);
        $session->addUserInSession(Session::STUDENT, $learner)->addUserInSession(Session::STUDENT, $other);
        $em->persist($session);
        $em->flush();
        $id = (int) $session->getId();
        $userId = (int) $learner->getId();
        $query = '?cid=0&sid=0&gid=0';
        $path = '/admin/session-user-duration-data/'.$id.'/'.$userId.$query;
        $action = '/admin/session-overview-data/'.$id.$query;
        $days = static fn (int $user): int => (int) $db->fetchOne('SELECT duration FROM session_rel_user WHERE session_id = ? AND user_id = ?', [$id, $user]);

        $client->loginUser($admin);
        $client->request('GET', $action, [], [], $server);
        self::assertTrue(array_column($this->data($client)['users'], null, 'userId')[$userId]['canEditDuration']);
        $client->request('GET', $path, [], [], $server);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->data($client)['days']);
        self::assertStringContainsString('30', $this->data($client)['message']);
        self::assertStringContainsString('never accessed', $this->data($client)['message']);

        $this->post($client, $action, ['action' => 'user-duration', 'id' => $userId, 'days' => 5], $server);
        self::assertResponseIsSuccessful();
        self::assertSame(5, $days($userId));
        self::assertSame(0, $days((int) $other->getId()));

        // The first access was 40 days ago: the 35 days are over, and 15 more days open it again.
        $db->insert('track_e_course_access', [
            'c_id' => $course->getId(), 'user_id' => $userId, 'session_id' => $id, 'counter' => 1, 'user_ip' => '',
            'login_course_date' => gmdate('Y-m-d H:i:s', time() - 40 * 86400),
        ]);
        $client->request('GET', $path, [], [], $server);
        self::assertSame(5, $this->data($client)['days']);
        self::assertStringContainsString('already expired', $this->data($client)['message']);
        $this->post($client, $action, ['action' => 'user-duration', 'id' => $userId, 'days' => 15], $server);
        $client->request('GET', $path, [], [], $server);
        self::assertStringContainsString('in 5 days', $this->data($client)['message']);

        foreach (['7', 1.5, null, 40000] as $wrong) {
            $this->post($client, $action, ['action' => 'user-duration', 'id' => $userId, 'days' => $wrong], $server);
            self::assertResponseStatusCodeSame(422);
        }
        $this->post($client, $action, ['action' => 'user-duration', 'id' => (int) $outsider->getId(), 'days' => 5], $server);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(15, $days($userId));

        // Neither the learner nor a session administrator of other sessions.
        foreach ([$learner, $manager] as $actor) {
            $client->loginUser($actor);
            $client->request('GET', $path, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, ['action' => 'user-duration', 'id' => $userId, 'days' => 5], $server);
            self::assertResponseStatusCodeSame(403);
        }

        // A session with dates has no duration to extend.
        $client->loginUser($admin);
        $db->executeStatement('UPDATE session SET duration = 0 WHERE id = ?', [$id]);
        $em->clear();
        $client->request('GET', $path, [], [], $server);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', $action, [], [], $server);
        self::assertFalse(array_column($this->data($client)['users'], null, 'userId')[$userId]['canEditDuration']);
    }

    private function post(KernelBrowser $client, string $path, array $payload, array $server): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function data(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
