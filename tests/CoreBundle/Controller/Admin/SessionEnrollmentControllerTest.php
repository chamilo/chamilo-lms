<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionEnrollmentControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testWizardAddsCoursesAndUsersWithoutRemovingExistingRelations(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $db = $this->getEntityManager()->getConnection();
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
            $student = $this->createUser('qa05student'.$suffix, '', '', 'ROLE_STUDENT');
            $secondStudent = $this->createUser('qa05student2'.$suffix, '', '', 'ROLE_STUDENT');
            $classStudent = $this->createUser('qa05classstudent'.$suffix, '', '', 'ROLE_STUDENT');
            $teacher = $this->createUser('qa05trainer'.$suffix, '', '', 'ROLE_TEACHER');
            $manager = $this->createUser('qa05manager'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $foreign = $this->createUser('qa05foreign'.$suffix, '', '', 'ROLE_STUDENT');
            $first = $this->createCourse('QA05A'.$suffix);
            $second = $this->createCourse('QA05B'.$suffix);
            $foreignCourse = $this->createCourse('QA05F'.$suffix);
            $first->addUserAsTeacher($teacher);
            $class = (new Usergroup())->setTitle('QA05 class '.$suffix)->setDescription('QA class')->setCreator($admin)->addAccessUrl($portal)->addUser($classStudent);
            $this->getEntityManager()->persist($class);
            $session = $this->createSession('QA05 enrollment '.$suffix);
            $session->addSessionAdmin($manager)->setSendSubscriptionNotification(false)->setNotifyBoss(false);
            $destination = $this->createSession('QA05 destination '.$suffix);
            $destination->setSendSubscriptionNotification(false)->setNotifyBoss(false);
            $this->getEntityManager()->flush();
            $destinationId = (int) $destination->getId();
            $id = (int) $session->getId();
            $firstId = (int) $first->getId();
            $secondId = (int) $second->getId();
            $foreignCourseId = (int) $foreignCourse->getId();
            $studentId = (int) $student->getId();
            $foreignId = (int) $foreign->getId();
            $db->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreignId]);
            $db->executeStatement('DELETE FROM access_url_rel_course WHERE c_id = ?', [$foreignCourseId]);
            $coursesPath = '/admin/session-enrollment-data/'.$id.'/courses?cid=0&sid=0&gid=0';
            $usersPath = '/admin/session-enrollment-data/'.$id.'/users?cid=0&sid=0&gid=0';
            $classesPath = '/admin/session-enrollment-data/'.$id.'/classes?cid=0&sid=0&gid=0';
            $overviewPath = '/admin/session-overview-data/'.$id.'?cid=0&sid=0&gid=0';
            $classId = (int) $class->getId();
            $client->loginUser($admin);
            $client->request('GET', $coursesPath.'&q=QA05A'.$suffix, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertContains($firstId, array_column($this->data($client)['items'], 'id'));
            $client->request('GET', $coursesPath.'&q=QA05F'.$suffix, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([], $this->data($client)['items']);
            $client->request('GET', $usersPath.'&q=qa05foreign'.$suffix, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([], $this->data($client)['items']);

            // Reject the complete selection before any mutation when one item is outside the portal.
            $this->post($client, $coursesPath, [$firstId, $foreignCourseId], $server);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course WHERE session_id = ?', [$id]));
            $this->post($client, $coursesPath, [$firstId], $server, ['copyTeachers' => true]);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->data($client)['added']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $firstId, $teacher->getId(), Session::COURSE_COACH]));
            $this->post($client, $coursesPath, [$firstId, $secondId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->data($client)['added']);
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course WHERE session_id = ?', [$id]));
            self::assertSame(2, (int) $db->fetchOne('SELECT nbr_courses FROM session WHERE id = ?', [$id]));
            $this->post($client, $usersPath, [$studentId, $foreignId], $server);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND relation_type = ?', [$id, Session::STUDENT]));
            $this->post($client, $usersPath, [$studentId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->data($client)['added']);
            $this->post($client, $usersPath, [$studentId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, $this->data($client)['added']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $studentId, Session::STUDENT]));
            foreach ([$firstId, $secondId] as $courseId) {
                self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $courseId, $studentId, Session::STUDENT]));
            }
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $manager->getId(), Session::SESSION_ADMIN]));
            $this->post($client, $usersPath, [(int) $teacher->getId()], array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', $classesPath.'&q='.urlencode('QA05 class '.$suffix), [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertContains($classId, array_column($this->data($client)['items'], 'id'));
            $this->post($client, $classesPath, [$classId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->data($client)['added']);
            $this->post($client, $classesPath, [$classId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, $this->data($client)['added']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM usergroup_rel_session WHERE session_id = ? AND usergroup_id = ?', [$id, $classId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $classStudent->getId(), Session::STUDENT]));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND status = ?', [$id, $classStudent->getId(), Session::STUDENT]));
            $client->request('GET', $overviewPath, [], [], $server);
            self::assertResponseIsSuccessful();
            $overview = $this->data($client);
            self::assertSame('QA05 enrollment '.$suffix, $overview['title']);
            self::assertCount(2, $overview['courses']);
            self::assertContains($studentId, array_column($overview['users'], 'userId'));
            self::assertContains($classStudent->getId(), array_column($overview['users'], 'userId'));
            $this->overviewAction($client, $overviewPath, 'remove-course', $foreignCourseId, $server);
            self::assertResponseStatusCodeSame(403);
            $this->overviewAction($client, $overviewPath, 'remove-user', (int) $manager->getId(), $server);
            self::assertResponseStatusCodeSame(403);
            $this->overviewAction($client, $overviewPath, 'remove-user', $studentId, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            // Both copy modes must keep their legacy meaning and reject a forged destination before writing.
            $teacherCopyPath = '/admin/session-enrollment-copy/'.$id.'/teachers?cid=0&sid=0&gid=0';
            $studentCopyPath = '/admin/session-enrollment-copy/'.$id.'/students?cid=0&sid=0&gid=0';
            $client->request('GET', $teacherCopyPath.'&side=source&q='.urlencode('QA05 enrollment '.$suffix), [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertContains($id, array_column($this->data($client)['items'], 'id'));
            $client->request('GET', $teacherCopyPath.'&side=destination&q=QA05F'.$suffix, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame([], $this->data($client)['items']);
            $this->copyMembers($client, $teacherCopyPath, [$id], [$secondId, $foreignCourseId], $server);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE c_id = ? AND user_id = ?', [$secondId, $teacher->getId()]));
            $this->copyMembers($client, $teacherCopyPath, [$id], [$secondId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->data($client)['destinations'][0]['added']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE c_id = ? AND user_id = ? AND status = 1', [$secondId, $teacher->getId()]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $secondId, $teacher->getId(), Session::COURSE_COACH]));
            $this->copyMembers($client, $teacherCopyPath, [$id], [$secondId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, $this->data($client)['destinations'][0]['added']);

            $this->post($client, '/admin/session-enrollment-data/'.$destinationId.'/courses?cid=0&sid=0&gid=0', [$secondId], $server);
            self::assertResponseIsSuccessful();
            $client->request('GET', $studentCopyPath.'&side=destination&q='.urlencode('QA05 destination '.$suffix), [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertContains($destinationId, array_column($this->data($client)['items'], 'id'));
            $this->copyMembers($client, $studentCopyPath, [$id], [$destinationId], array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND relation_type = ?', [$destinationId, Session::STUDENT]));
            $this->copyMembers($client, $studentCopyPath, [$id], [$destinationId], $server, false);
            self::assertResponseStatusCodeSame(400);
            $this->copyMembers($client, $studentCopyPath, [$id], [$destinationId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(2, $this->data($client)['destinations'][0]['added']);
            foreach ([$studentId, (int) $classStudent->getId()] as $memberId) {
                self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$destinationId, $memberId, Session::STUDENT]));
                self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$destinationId, $secondId, $memberId, Session::STUDENT]));
            }
            $this->copyMembers($client, $studentCopyPath, [$id], [$destinationId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, $this->data($client)['destinations'][0]['added']);
            $this->copyMembers($client, $studentCopyPath, [$id], [$id], $server);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->data($client)['destinations'][0]['skippedSource']);
            self::assertSame(0, $this->data($client)['destinations'][0]['added']);

            $client->loginUser($manager);
            $client->request('GET', $classesPath, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $classesPath, [$classId], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', $coursesPath, [], [], $server);
            self::assertResponseIsSuccessful();
            $client->request('GET', $usersPath, [], [], $server);
            self::assertResponseIsSuccessful();
            $this->post($client, $usersPath, [$studentId], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, $this->data($client)['added']);
            $this->post($client, $usersPath, [(int) $secondStudent->getId()], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->data($client)['added']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $secondStudent->getId(), Session::STUDENT]));
            $client->loginUser($admin);
            $this->overviewAction($client, $overviewPath, 'remove-user', (int) $secondStudent->getId(), $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ?', [$id, $secondStudent->getId()]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ?', [$id, $secondStudent->getId()]));
            $this->overviewAction($client, $overviewPath, 'remove-course', $secondId, $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course WHERE session_id = ?', [$id]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $studentId, Session::STUDENT]));
            $client->loginUser($teacher);
            $client->request('GET', $overviewPath, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', $coursesPath, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $usersPath, [$studentId], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('GET', $teacherCopyPath, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $this->copyMembers($client, $studentCopyPath, [$id], [$destinationId], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }

    private function post(KernelBrowser $client, string $path, array $ids, array $server, array $options = []): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode(['ids' => $ids] + $options, JSON_THROW_ON_ERROR));
    }

    private function copyMembers(KernelBrowser $client, string $path, array $sources, array $destinations, array $server, bool $confirmed = true): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode([
            'sourceIds' => $sources,
            'destinationIds' => $destinations,
            'confirmed' => $confirmed,
        ], JSON_THROW_ON_ERROR));
    }

    private function overviewAction(KernelBrowser $client, string $path, string $action, int $id, array $server): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode(['action' => $action, 'id' => $id], JSON_THROW_ON_ERROR));
    }

    private function data(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
