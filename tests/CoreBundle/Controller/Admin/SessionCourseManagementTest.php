<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Branch;
use Chamilo\CoreBundle\Entity\Room;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionCourseManagementTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCourseListAndSettingsPreserveSessionScopeAndRelationships(): void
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
            $manager = $this->createUser('qa05coursemanager'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $tutor = $this->createUser('qa05coursetutor'.$suffix, '', '', 'ROLE_TEACHER');
            $adminOnly = $this->createUser('qa05admintutor'.$suffix, '', '', 'ROLE_ADMIN');
            $adminOnly->setRoles(['ROLE_ADMIN'])->setStatus(1)->setActive(1);
            $foreignTutor = $this->createUser('qa05foreigntutor'.$suffix, '', '', 'ROLE_TEACHER');
            $first = $this->createCourse('QA05 course A '.$suffix);
            $second = $this->createCourse('QA05 course B '.$suffix);
            $unrelated = $this->createCourse('QA05 unrelated '.$suffix);
            $session = $this->createSession('QA05 course management '.$suffix);
            $session->addCourse($first)->addCourse($second)->addSessionAdmin($manager)->setNbrCourses(2);
            $branch = (new Branch())->setTitle('QA05 branch '.$suffix)->setUrl($portal);
            $otherBranch = (new Branch())->setTitle('QA05 unlinked branch '.$suffix);
            $room = (new Room())->setTitle('QA05 room '.$suffix)->setBranch($branch);
            $otherRoom = (new Room())->setTitle('QA05 unlinked room '.$suffix)->setBranch($otherBranch);
            foreach ([$branch, $otherBranch, $room, $otherRoom] as $entity) {
                $em->persist($entity);
            }
            $em->flush();
            $id = (int) $session->getId();
            $firstId = (int) $first->getId();
            $secondId = (int) $second->getId();
            $unrelatedId = (int) $unrelated->getId();
            $tutorId = (int) $tutor->getId();
            $adminOnlyId = (int) $adminOnly->getId();
            self::assertSame(1, $adminOnly->getStatus());
            self::assertTrue($adminOnly->isActive());
            self::assertFalse($adminOnly->isTeacher());
            $foreignTutorId = (int) $foreignTutor->getId();
            $roomId = (int) $room->getId();
            $otherRoomId = (int) $otherRoom->getId();
            $db->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreignTutorId]);
            $query = '?cid=0&sid=0&gid=0';
            $list = '/admin/session-courses-data/'.$id.$query;
            $edit = '/admin/session-course-edit-data/'.$id.'/';
            $action = '/admin/session-overview-data/'.$id.$query;
            $client->loginUser($admin);
            $client->request('GET', $action, [], [], $server);
            self::assertResponseIsSuccessful();
            $overview = $this->data($client);
            self::assertTrue($overview['canManageCareers']);
            self::assertSame('/admin/user-information/'.$manager->getId().'?id_session='.$id, array_column($overview['admins'], null, 'id')[$manager->getId()]['profileUrl']);
            $client->request('GET', $list.'&limit=1&sort=title', [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(2, $this->data($client)['total']);
            self::assertSame([$firstId], array_column($this->data($client)['items'], 'id'));
            $client->request('GET', $list.'&limit=1&offset=1&sort=title', [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([$secondId], array_column($this->data($client)['items'], 'id'));
            $client->request('GET', $edit.$unrelatedId.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', $edit.$firstId.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $snapshot = $this->data($client);
            self::assertFalse($snapshot['readOnly']);
            self::assertSame(0, $snapshot['roomId']);
            self::assertSame([], $snapshot['tutorIds']);
            self::assertContains($roomId, array_column($snapshot['rooms'], 'id'));
            self::assertNotContains($otherRoomId, array_column($snapshot['rooms'], 'id'));
            self::assertContains($tutorId, array_column($snapshot['tutors'], 'id'));
            self::assertNotContains($adminOnlyId, array_column($snapshot['tutors'], 'id'));
            self::assertNotContains($foreignTutorId, array_column($snapshot['tutors'], 'id'));
            $payload = ['action' => 'edit-course', 'id' => $firstId, 'roomId' => $roomId, 'tutorIds' => [$tutorId], 'revision' => $snapshot['revision']];
            $this->post($client, $action, array_replace($payload, ['tutorIds' => [$tutorId, $adminOnlyId]]), $server);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id IN (?, ?)', [$id, $firstId, $tutorId, $adminOnlyId]));
            $this->post($client, $action, array_replace($payload, ['tutorIds' => [$tutorId, $foreignTutorId]]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, array_replace($payload, ['roomId' => $otherRoomId]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $action, $payload, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            self::assertNull($db->fetchOne('SELECT room_id FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$id, $firstId]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ?', [$id, $firstId, $tutorId]));
            // Assign a new tutor and a room together: the legacy tutor method clears Doctrine's identity map.
            $this->post($client, $action, $payload, $server);
            self::assertResponseIsSuccessful();
            self::assertSame($roomId, (int) $db->fetchOne('SELECT room_id FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$id, $firstId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $firstId, $tutorId, Session::COURSE_COACH]));
            $this->post($client, $action, array_replace($payload, ['roomId' => 0]), $server);
            self::assertResponseStatusCodeSame(409);
            self::assertSame($roomId, (int) $db->fetchOne('SELECT room_id FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$id, $firstId]));
            // Adding the same tutor to another course must not remove their first assignment.
            $client->request('GET', $edit.$secondId.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $this->post($client, $action, array_replace($payload, ['id' => $secondId, 'roomId' => 0, 'revision' => $this->data($client)['revision']]), $server);
            self::assertResponseIsSuccessful();
            $client->request('GET', $edit.$firstId.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([$tutorId], $this->data($client)['tutorIds']);
            $this->post($client, $action, array_replace($payload, ['roomId' => 0, 'tutorIds' => [], 'revision' => $this->data($client)['revision']]), $server);
            self::assertResponseIsSuccessful();
            self::assertNull($db->fetchOne('SELECT room_id FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$id, $firstId]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ?', [$id, $firstId, $tutorId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $secondId, $tutorId, Session::COURSE_COACH]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $tutorId, Session::COURSE_COACH]));
            $client->loginUser($manager);
            $client->request('GET', $action, [], [], $server);
            self::assertResponseIsSuccessful();
            $overview = $this->data($client);
            self::assertFalse($overview['canManageCareers']);
            self::assertNull(array_column($overview['admins'], null, 'id')[$manager->getId()]['profileUrl']);
            $client->request('GET', $list, [], [], $server);
            self::assertResponseIsSuccessful();
            $client->request('GET', $edit.$firstId.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $client->loginUser($tutor);
            $client->request('GET', $list, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', $edit.$firstId.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($admin);
            $this->post($client, $action, ['action' => 'remove-courses', 'ids' => [$firstId, $unrelatedId]], $server);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course WHERE session_id = ?', [$id]));
            $this->post($client, $action, ['action' => 'remove-courses', 'ids' => [$firstId, $secondId]], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course WHERE session_id = ?', [$id]));
            self::assertSame(0, (int) $db->fetchOne('SELECT nbr_courses FROM session WHERE id = ?', [$id]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ?', [$id]));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM course WHERE id IN (?, ?)', [$firstId, $secondId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, (int) $manager->getId(), Session::SESSION_ADMIN]));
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
