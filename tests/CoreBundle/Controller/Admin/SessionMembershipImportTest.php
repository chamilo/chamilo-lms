<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionMembershipImportTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testImportAndHrmAssignmentsRespectSessionAndPortalScope(): void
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
            $student = $this->createUser('qa05import'.$suffix, '', '', 'ROLE_STUDENT');
            $existing = $this->createUser('qa05existing'.$suffix, '', '', 'ROLE_STUDENT');
            $foreign = $this->createUser('qa05foreign'.$suffix, '', '', 'ROLE_STUDENT');
            $hrm = $this->createUser('qa05hrm'.$suffix, '', '', 'ROLE_HR');
            $course = $this->createCourse('QA05 import course '.$suffix);
            $session = $this->createSession('QA05 import A '.$suffix);
            $other = $this->createSession('QA05 import B '.$suffix);
            $foreignSession = $this->createSession('QA05 import foreign '.$suffix);
            $session->setSendSubscriptionNotification(false)->setNotifyBoss(false)->addCourse($course)->setNbrCourses(1);
            $session->addUserInSession(Session::STUDENT, $existing);
            $session->addUserInSession(Session::STUDENT, $hrm);
            $session->addUserInSession(Session::DRH, $hrm);
            $foreignSession->addUserInSession(Session::DRH, $hrm);
            $em->persist($session);
            $em->persist($foreignSession);
            $em->flush();
            $id = (int) $session->getId();
            $otherId = (int) $other->getId();
            $foreignSessionId = (int) $foreignSession->getId();
            $studentId = (int) $student->getId();
            $existingId = (int) $existing->getId();
            $hrmId = (int) $hrm->getId();
            $studentName = $student->getUsername();
            $existingName = $existing->getUsername();
            $foreignName = $foreign->getUsername();
            $hrmName = $hrm->getUsername();
            $otherName = $other->getTitle();
            $db->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreign->getId()]);
            $db->executeStatement('DELETE FROM access_url_rel_session WHERE session_id = ?', [$foreignSessionId]);
            $client->loginUser($admin);
            $query = '?cid=0&sid=0&gid=0';
            $path = '/admin/session-user-import-data/'.$id.$query;
            $client->request('GET', $path, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertFalse($this->data($client)['readOnly']);
            $this->upload($client, $path, "email\nfoo@example.test\n", [], $server);
            self::assertResponseStatusCodeSame(422);
            $this->upload($client, $path, "username\n".$studentName."\n".$foreignName."\n", [], $server);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ?', [$id, $studentId]));
            $csv = "\xEF\xBB\xBFUserName,Email\n".$studentName.",a@example.test\n".$studentName.",a@example.test\n".$existingName.",b@example.test\n";
            $this->upload($client, $path, $csv, [], array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->upload($client, $path, $csv, [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->data($client)['added']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND status = ?', [$id, $studentId, Session::STUDENT]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND status = ?', [$id, $existingId, Session::STUDENT]));
            $this->upload($client, $path, $csv, ['restore_courses' => '1'], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, $this->data($client)['added']);
            self::assertSame(1, $this->data($client)['restored']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND status = ?', [$id, $existingId, Session::STUDENT]));
            $this->upload($client, $path, $csv, ['restore_courses' => '1'], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, $this->data($client)['restored']);

            $assignmentPath = '/admin/session-hrm-data/'.$hrmId.$query;
            $client->request('GET', $assignmentPath.'&q='.urlencode($otherName), [], [], $server);
            self::assertResponseIsSuccessful();
            $snapshot = $this->data($client);
            self::assertSame([$id], array_column($snapshot['assigned'], 'id'));
            self::assertContains($otherId, array_column($snapshot['items'], 'id'));
            $payload = ['added' => [$otherId], 'removed' => [$id], 'revision' => $snapshot['revision']];
            $this->post($client, $assignmentPath, array_replace($payload, ['added' => [$foreignSessionId]]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $assignmentPath, $payload, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $assignmentPath, $payload, $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->data($client)['added']);
            self::assertSame(1, $this->data($client)['removed']);
            $this->post($client, $assignmentPath, $payload, $server);
            self::assertResponseStatusCodeSame(409);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $hrmId, Session::STUDENT]));
            $bulkPath = '/admin/session-hrm-import-data'.$query;
            $this->upload($client, $bulkPath, "Username,SessionId\n".$hrmName.','.$id."\n".$hrmName.','.$foreignSessionId."\n", ['remove_old_relationships' => '1'], $server);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$otherId, $hrmId, Session::DRH]));
            $this->upload($client, $bulkPath, "Username,SessionId\n".$hrmName.','.$id."\n", ['remove_old_relationships' => '1'], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $this->data($client)['added']);
            self::assertSame(1, $this->data($client)['removed']);
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$foreignSessionId, $hrmId, Session::DRH]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $hrmId, Session::STUDENT]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $hrmId, Session::DRH]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$otherId, $hrmId, Session::DRH]));
            foreach ([$id, $otherId] as $sessionId) {
                self::assertSame((int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ?', [$sessionId]), (int) $db->fetchOne('SELECT nbr_users FROM session WHERE id = ?', [$sessionId]));
            }
            $client->loginUser($student);
            $client->request('GET', $assignmentPath, [], [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            $db->rollBack();
            $em->clear();
        }
    }

    private function data(KernelBrowser $client): array
    {
        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function post(KernelBrowser $client, string $path, array $payload, array $server): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function upload(KernelBrowser $client, string $path, string $csv, array $options, array $server): void
    {
        $file = tempnam(sys_get_temp_dir(), 'chamilo-session-import-');
        file_put_contents($file, $csv);

        try {
            $client->request('POST', $path, $options, ['import_file' => new UploadedFile($file, 'users.csv', 'text/csv', null, true)], $server);
        } finally {
            unlink($file);
        }
    }
}
