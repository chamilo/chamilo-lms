<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use UserManager;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class UserInformationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testProfileAndExportAreScopedToTheCurrentPortal(): void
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
            $learner = $this->createUser('qa05profile'.$suffix, '', '', 'ROLE_STUDENT');
            $foreign = $this->createUser('qa05foreign'.$suffix, '', '', 'ROLE_STUDENT');
            $course = $this->createCourse('QA05 profile '.$suffix);
            $session = $this->createSession('QA05 profile '.$suffix);
            $other = $this->createCourse('QA05 profile other '.$suffix);
            $session->addCourse($course)->addCourse($other)->setNbrCourses(2);
            $session->addUserInSession(Session::STUDENT, $learner);
            $session->addUserInCourse(Session::STUDENT, $learner, $course);
            // The session collection deduplicates by user/course/session, regardless of status.
            // Persist the second relation explicitly to cover existing dual-role subscriptions.
            $em->persist(
                (new SessionRelCourseRelUser())
                    ->setSession($session)
                    ->setCourse($course)
                    ->setUser($learner)
                    ->setStatus(Session::COURSE_COACH)
            );
            $session->addUserInCourse(Session::STUDENT, $learner, $other);
            $direct = (new CourseRelUser())->setCourse($course)->setUser($learner)->setStatus(CourseRelUser::STUDENT)->setRelationType(0);
            $em->persist($direct);
            $em->persist($session);
            $em->flush();
            $directId = (int) $direct->getId();
            $id = (int) $learner->getId();
            $sid = (int) $session->getId();
            $foreignId = (int) $foreign->getId();
            $courseId = (int) $course->getId();
            $subscriptionCountSql = 'SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?';
            self::assertSame(1, (int) $db->fetchOne($subscriptionCountSql, [$sid, $courseId, $id, Session::STUDENT]), 'The fixture must contain a student subscription.');
            self::assertSame(1, (int) $db->fetchOne($subscriptionCountSql, [$sid, $courseId, $id, Session::COURSE_COACH]), 'The fixture must contain a separate coach subscription.');
            $db->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreignId]);
            $query = '?cid=0&sid=0&gid=0';
            $client->loginUser($admin);
            $settings = self::getContainer()->get(SettingsManager::class);
            $settings->updateSetting('allow_terms_conditions', 'false');
            $settings->updateSetting('security.prevent_multiple_simultaneous_login', 'false');
            $client->request('GET', '/admin/session-overview-data/'.$sid.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $overview = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $users = array_column($overview['users'], null, 'userId');
            self::assertSame('/admin/user-information/'.$id.'?id_session='.$sid, $users[$id]['profileUrl']);

            $client->request('GET', '/admin/user-information-data/'.$id.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($id, $data['id']);
            self::assertSame($learner->getUsername(), array_column($data['information'], 'value', 'label')['Username']);
            $sessions = array_column($data['sessions'], null, 'id');
            self::assertArrayHasKey($sid, $sessions);
            self::assertContains((int) $course->getId(), array_column($sessions[$sid]['courses'], 'id'));
            self::assertArrayNotHasKey('password', $data);
            self::assertStringStartsWith('/admin/user-list-login-as?user_id='.$id.'&sec_token=', $data['loginAsUrl']);
            self::assertFalse($data['canManageLegal']);
            self::assertFalse($data['canClearSession']);
            $sessionCourses = array_column($sessions[$sid]['courses'], null, 'id');
            self::assertTrue($sessionCourses[(int) $course->getId()]['canRemoveStudent']);
            $directCourses = array_column($data['courses'], null, 'subscriptionId');
            self::assertTrue($directCourses[$directId]['canRemoveStudent']);
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('cache-control'));

            $client->request('GET', '/admin/user-information-export/'.$id.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('content-disposition', 'attachment; filename="user_information_'.$id.'.csv"');

            $client->request('GET', '/admin/user-information-data/'.$foreignId.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/admin/user-information-export/'.$foreignId.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);

            $action = '/admin/user-information-data/'.$id.$query;
            $this->post($client, $action, ['action' => 'delete-legal'], $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, ['action' => 'clear-session'], $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, '/admin/user-information-data/'.$foreignId.$query, ['action' => 'clear-session'], $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, ['action' => 'unknown'], $server);
            self::assertResponseStatusCodeSame(400);

            $settings->updateSetting('allow_terms_conditions', 'true');
            $settings->updateSetting('security.prevent_multiple_simultaneous_login', 'true');
            // A recorded acceptance must not be deleted by a forged request.
            UserManager::update_extra_field_value($id, 'legal_accept', '1:1:2026-01-01 12:00:00');
            $client->request('GET', $action, [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($data['canManageLegal']);
            self::assertTrue($data['legalAccepted']);
            self::assertTrue($data['canClearSession']);
            $this->post($client, $action, ['action' => 'delete-legal'], array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, ['action' => 'send-legal'], $server);
            self::assertResponseStatusCodeSame(409);
            $this->post($client, $action, ['action' => 'delete-legal'], $server);
            self::assertResponseIsSuccessful();
            $this->post($client, $action, ['action' => 'delete-legal'], $server);
            self::assertResponseStatusCodeSame(409);
            $this->post($client, $action, ['action' => 'clear-session'], $server);
            self::assertResponseIsSuccessful();
            $settings->updateSetting('allow_terms_conditions', 'false');
            $settings->updateSetting('security.prevent_multiple_simultaneous_login', 'false');

            // A direct unsubscribe must never affect the remaining course coach or session memberships.
            $directPayload = ['action' => 'direct-course-student-remove', 'courseId' => $courseId, 'subscriptionId' => $directId];
            $this->post($client, $action, array_replace($directPayload, ['subscriptionId' => $directId + 1000000]), $server);
            self::assertResponseStatusCodeSame(409);
            $this->post($client, $action, $directPayload, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $db->insert('c_forum_notification', ['c_id' => $courseId, 'user_id' => $id, 'forum_id' => 0, 'thread_id' => 0, 'post_id' => 0]);
            $notificationId = (int) $db->lastInsertId();
            $this->post($client, $action, $directPayload, $server);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM c_forum_notification WHERE iid = ?', [$notificationId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE id = ?', [$directId]));
            $db->delete('c_forum_notification', ['iid' => $notificationId]);
            $settings->updateSetting('catalog.course_subscription_in_user_s_session', 'true');
            $this->post($client, $action, $directPayload, $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE id = ?', [$directId]));
            self::assertSame(1, (int) $db->fetchOne($subscriptionCountSql, [$sid, $courseId, $id, Session::STUDENT]));
            self::assertSame(1, (int) $db->fetchOne($subscriptionCountSql, [$sid, $courseId, $id, Session::COURSE_COACH]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$sid, $courseId]));
            $this->post($client, $action, $directPayload, $server);
            self::assertResponseStatusCodeSame(409);

            $sessionAction = '/admin/session-overview-data/'.$sid.$query;
            $payload = ['action' => 'course-student-remove', 'id' => $courseId, 'userId' => $id];
            $this->post($client, $sessionAction, array_replace($payload, ['userId' => $foreignId]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $sessionAction, $payload, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            self::assertSame(1, (int) $db->fetchOne($subscriptionCountSql, [$sid, $courseId, $id, Session::STUDENT]));
            self::assertSame(1, (int) $db->fetchOne($subscriptionCountSql, [$sid, $courseId, $id, Session::COURSE_COACH]));
            $this->post($client, $sessionAction, $payload, $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$sid, $courseId, $id, Session::STUDENT]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$sid, $courseId, $id, Session::COURSE_COACH]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$sid, (int) $other->getId(), $id, Session::STUDENT]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$sid, $id, Session::STUDENT]));
            self::assertSame(0, (int) $db->fetchOne('SELECT nbr_users FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$sid, $courseId]));
            $this->post($client, $sessionAction, $payload, $server);
            self::assertResponseStatusCodeSame(403);

            $client->loginUser($learner);
            $this->post($client, $action, $directPayload, $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, ['action' => 'clear-session'], $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $sessionAction, $payload, $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/admin/user-information-data/'.$id.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', '/admin/user-information-export/'.$id.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }

    private function post(KernelBrowser $client, string $path, array $payload, array $server): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
