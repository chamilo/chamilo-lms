<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelCourse;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionCourseActionsTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testEnrollmentAndSkillsPreserveOtherCourseRelationships(): void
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
            $learner = $this->createUser('qa05old'.$suffix, '', '', 'ROLE_STUDENT');
            $replacement = $this->createUser('qa05new'.$suffix, '', '', 'ROLE_STUDENT');
            $outsider = $this->createUser('qa05outside'.$suffix, '', '', 'ROLE_STUDENT');
            $foreign = $this->createUser('qa05foreign'.$suffix, '', '', 'ROLE_STUDENT');
            $tutor = $this->createUser('qa05tutor'.$suffix, '', '', 'ROLE_TEACHER');
            $course = $this->createCourse('QA05 actions A '.$suffix);
            $other = $this->createCourse('QA05 actions B '.$suffix);
            $unrelated = $this->createCourse('QA05 actions C '.$suffix);
            $session = $this->createSession('QA05 actions '.$suffix);
            $session->addCourse($course)->addCourse($other)->setNbrCourses(2);
            $session->addUserInSession(Session::STUDENT, $learner)->addUserInSession(Session::STUDENT, $replacement);
            $session->addUserInSession(Session::COURSE_COACH, $tutor);
            $session->addUserInCourse(Session::STUDENT, $learner, $course);
            $session->addUserInCourse(Session::STUDENT, $learner, $other);
            $session->addUserInCourse(Session::COURSE_COACH, $tutor, $course);
            $skill = (new Skill())->setTitle('QA05 skill '.$suffix)->setShortCode('qa05'.$suffix)->setAccessUrlId((int) $portal->getId())->setAcquirable(true);
            $em->persist($skill);
            $em->flush();
            $em->persist((new SkillRelCourse())->setSkill($skill)->setCourse($other)->setSession($session));
            $em->flush();
            $id = (int) $session->getId();
            $courseId = (int) $course->getId();
            $otherId = (int) $other->getId();
            $oldId = (int) $learner->getId();
            $newId = (int) $replacement->getId();
            $outsideId = (int) $outsider->getId();
            $foreignId = (int) $foreign->getId();
            $tutorId = (int) $tutor->getId();
            $skillId = (int) $skill->getId();
            $db->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreignId]);
            $settings = self::getContainer()->get(SettingsManager::class);
            $settings->updateSetting('session.session_course_users_subscription_limited_to_session_users', 'true');
            $settings->updateSetting('skill.allow_skill_rel_items', 'true');
            $query = '?cid=0&sid=0&gid=0';
            $path = '/admin/session-course-actions-data/'.$id.'/'.$courseId.'/';
            $action = '/admin/session-overview-data/'.$id.$query;
            $client->loginUser($admin);
            $client->request('GET', '/admin/session-course-actions-data/'.$id.'/'.$unrelated->getId().'/users'.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', $path.'enroll'.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $snapshot = $this->data($client);
            self::assertTrue($snapshot['limited']);
            self::assertSame([$oldId], array_column($snapshot['assigned'], 'id'));
            self::assertContains($newId, array_column($snapshot['items'], 'id'));
            self::assertNotContains($tutorId, array_column($snapshot['assigned'], 'id'));
            $payload = ['action' => 'course-enrollment', 'id' => $courseId, 'revision' => $snapshot['revision'], 'added' => [$newId], 'removed' => [$oldId]];
            $this->post($client, $action, array_replace($payload, ['added' => [$outsideId]]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, array_replace($payload, ['added' => [$foreignId]]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, $payload, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, $payload, $server);
            self::assertResponseIsSuccessful();
            $this->post($client, $action, $payload, $server);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $oldId, Session::STUDENT]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $otherId, $oldId, Session::STUDENT]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $courseId, $oldId, Session::STUDENT]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $courseId, $tutorId, Session::COURSE_COACH]));
            $client->request('GET', $path.'users'.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(2, $this->data($client)['total']);
            $this->post($client, $action, ['action' => 'course-users-remove', 'id' => $courseId, 'ids' => [$newId]], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $newId, Session::STUDENT]));
            $client->request('GET', $path.'skills'.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $snapshot = $this->data($client);
            self::assertSame([], $snapshot['assigned']);
            $skillPayload = ['action' => 'course-skills', 'id' => $courseId, 'revision' => $snapshot['revision'], 'ids' => [$skillId]];
            $this->post($client, $action, $skillPayload, $server);
            self::assertResponseIsSuccessful();
            $client->request('GET', $path.'skills'.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([$skillId], array_column($this->data($client)['assigned'], 'id'));
            $this->post($client, $action, array_replace($skillPayload, ['revision' => $this->data($client)['revision'], 'ids' => []]), $server);
            self::assertResponseIsSuccessful();
            $client->request('GET', '/admin/session-course-actions-data/'.$id.'/'.$otherId.'/skills'.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([$skillId], array_column($this->data($client)['assigned'], 'id'));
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

    private function data(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
