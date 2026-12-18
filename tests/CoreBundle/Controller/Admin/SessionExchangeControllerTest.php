<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionExchangeControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testExchangePreservesExplicitCourseAccessAndPortalScope(): void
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
            $teacher = $this->createUser('qa05fgteacher'.$suffix, '', '', 'ROLE_TEACHER');
            $student = $this->createUser('qa05fgstudent'.$suffix, '', '', 'ROLE_STUDENT');
            $other = $this->createUser('qa05fgother'.$suffix, '', '', 'ROLE_STUDENT');
            $foreign = $this->createUser('qa05fgforeign'.$suffix, '', '', 'ROLE_STUDENT');
            $classStudent = $this->createUser('qa05fgclass'.$suffix, '', '', 'ROLE_STUDENT');
            $class = (new Usergroup())->setTitle('QA05 FG class '.$suffix)->setDescription('QA class')->setCreator($admin)->addAccessUrl($portal)->addUser($classStudent);
            $em->persist($class);
            $course = $this->createCourse('QA05 FG A '.$suffix);
            $empty = $this->createCourse('QA05 FG B '.$suffix);
            $foreignSession = $this->createSession('QA05 FG foreign '.$suffix);
            $em->flush();
            $foreignSessionId = (int) $foreignSession->getId();
            $studentId = (int) $student->getId();
            $otherId = (int) $other->getId();
            $teacherId = (int) $teacher->getId();
            $classStudentId = (int) $classStudent->getId();
            $classId = (int) $class->getId();
            $courseId = (int) $course->getId();
            $emptyId = (int) $empty->getId();
            $title = 'QA05 FG session '.$suffix;
            $db->executeStatement('DELETE FROM access_url_rel_user WHERE user_id = ?', [$foreign->getId()]);
            $db->executeStatement('DELETE FROM access_url_rel_session WHERE session_id = ?', [$foreignSessionId]);
            $client->loginUser($admin);
            $query = '?cid=0&sid=0&gid=0';
            $path = '/admin/session-import-data'.$query;
            $header = ['SessionName', 'Tutor', 'DateStart', 'DateEnd', 'Users', 'Courses'];
            $row = [$title, $teacher->getUsername(), '2099-01-01', '2099-02-01', $student->getUsername().'|'.$other->getUsername(), $course->getCode().'['.$teacher->getUsername().']['.$student->getUsername().']|'.$empty->getCode().'[][]'];
            $invalid = $row;
            $invalid[0] .= ' invalid';
            $invalid[4] = $foreign->getUsername();
            $this->upload($client, $path, [$header, $row, $invalid], [], $server);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE title = ?', [$title]));
            $this->upload($client, $path, [$header, $row], [], array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']));
            self::assertResponseStatusCodeSame(403);
            $this->upload($client, $path, [$header, $row], [], $server);
            self::assertResponseIsSuccessful();
            $result = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(1, $result['created']);
            self::assertSame(0, $result['updated']);
            $id = $result['ids'][0];
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND relation_type = ?', [$id, Session::STUDENT]));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course WHERE session_id = ?', [$id]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ?', [$id, $emptyId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $courseId, $teacherId, Session::COURSE_COACH]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $courseId, $studentId, Session::STUDENT]));
            $date = $db->fetchOne('SELECT access_start_date FROM session WHERE id = ?', [$id]);
            $row[2] = '2098-01-01';
            $row[5] = $empty->getCode().'[]['.$other->getUsername().']';
            $this->upload($client, $path, [$header, $row], [], $server);
            self::assertResponseStatusCodeSame(422);
            $this->upload($client, $path, [$header, $row], ['add_to_existing' => '1', 'delete_users_not_in_list' => '1'], $server);
            self::assertResponseStatusCodeSame(422);
            $this->upload($client, $path, [$header, $row], ['add_to_existing' => '1'], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['updated']);
            self::assertSame($date, $db->fetchOne('SELECT access_start_date FROM session WHERE id = ?', [$id]));
            self::assertSame(1, (int) $db->fetchOne('SELECT nbr_users FROM session_rel_course WHERE session_id = ? AND c_id = ?', [$id, $emptyId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $emptyId, $otherId, Session::STUDENT]));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ?', [$id, $courseId]));
            // Replacement is explicit. The earlier additive import must remain safe.
            $row[4] = $other->getUsername();
            $row[5] = $empty->getCode().'[]['.$other->getUsername().']';
            $this->upload($client, $path, [$header, $row], ['overwrite' => '1', 'delete_users_not_in_list' => '1', 'update_course_coaches' => '1', 'add_me_as_coach' => '1'], $server);
            self::assertResponseIsSuccessful();
            self::assertNotSame($date, $db->fetchOne('SELECT access_start_date FROM session WHERE id = ?', [$id]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $studentId, Session::STUDENT]));
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND status = ?', [$id, $studentId, Session::STUDENT]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$id, $courseId, $teacherId, Session::COURSE_COACH]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $admin->getId(), Session::GENERAL_COACH]));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course WHERE session_id = ?', [$id]));
            $row[5] = $course->getCode().'[][]';
            $this->upload($client, $path, [$header, $row], ['overwrite' => '1', 'update_course_coaches' => '1'], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND status = ?', [$id, $courseId, Session::COURSE_COACH]));
            $classHeader = [...$header, 'Classes'];
            $classRow = [...$row, $class->getTitle()];
            $this->upload($client, $path, [$classHeader, $classRow], ['add_to_existing' => '1'], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM usergroup_rel_session WHERE session_id = ? AND usergroup_id = ?', [$id, $classId]));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND status = ?', [$id, $classStudentId, Session::STUDENT]));
            $this->upload($client, $path, [$header, $row], ['overwrite' => '1', 'delete_users_not_in_list' => '1'], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$id, $classStudentId, Session::STUDENT]));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND status = ?', [$id, $classStudentId, Session::STUDENT]));
            $client->request('GET', '/admin/session-import-data'.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $defaults = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['defaults'];
            self::assertIsBool($defaults['overwrite']);
            self::assertIsBool($defaults['sendMail']);
            $client->request('GET', '/admin/session-export-data'.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $options = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['sessions'];
            self::assertContains($id, array_column($options, 'id'));
            self::assertNotContains($foreignSessionId, array_column($options, 'id'));
            $client->request('GET', '/admin/session-export-file'.$query.'&session_id='.$id.'&format=csv', [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('.csv', (string) $client->getResponse()->headers->get('Content-Disposition'));
            $client->request('GET', '/admin/session-export-file'.$query.'&session_id='.$foreignSessionId.'&format=xml', [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $password = $db->fetchOne('SELECT password FROM user WHERE id = ?', [$teacherId]);
            $xmlTitle = $title.' XML';
            $xml = '<Sessions><Users><User><Username>'.$teacher->getUsername().'</Username><Lastname>Changed</Lastname><Firstname>Changed</Firstname><Password>MustNotReplaceExistingPassword</Password><Status>teacher</Status></User></Users><Session><SessionName>'.$xmlTitle.'</SessionName><Tutor>'.$teacher->getUsername().'</Tutor><DateStart>2099-01-01</DateStart><DateEnd>2099-02-01</DateEnd><User>'.$other->getUsername().'</User></Session></Sessions>';
            $this->uploadXml($client, $path, $xml, [], $server);
            self::assertResponseStatusCodeSame(422);
            $this->uploadXml($client, $path, $xml, ['create_resources' => '1'], $server);
            self::assertResponseIsSuccessful();
            self::assertSame($password, $db->fetchOne('SELECT password FROM user WHERE id = ?', [$teacherId]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM session WHERE title = ?', [$xmlTitle]));
            $client->loginUser($student);
            $client->request('GET', '/admin/session-export-data'.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            $db->rollBack();
            $em->clear();
        }
    }

    private function uploadXml(KernelBrowser $client, string $path, string $xml, array $options, array $server): void
    {
        $file = tempnam(sys_get_temp_dir(), 'chamilo-exchange-xml-test-');

        try {
            file_put_contents($file, $xml);
            $client->request('POST', $path, [...$options, 'file_type' => 'xml'], ['import_file' => new UploadedFile($file, 'sessions.xml', 'application/xml', null, true)], $server);
        } finally {
            unlink($file);
        }
    }

    private function upload(KernelBrowser $client, string $path, array $rows, array $options, array $server): void
    {
        $file = tempnam(sys_get_temp_dir(), 'chamilo-exchange-test-');

        try {
            $stream = fopen($file, 'wb');
            foreach ($rows as $row) {
                fputcsv($stream, $row, ',', '"', '');
            }
            fclose($stream);
            $client->request('POST', $path, $options, ['import_file' => new UploadedFile($file, 'sessions.csv', 'text/csv', null, true)], $server);
        } finally {
            unlink($file);
        }
    }
}
