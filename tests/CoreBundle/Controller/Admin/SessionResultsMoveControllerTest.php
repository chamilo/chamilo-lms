<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SessionResultsMoveControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testComparisonAndCheckedMovePreserveTrackingRows(): void
    {
        $client = self::createClient();
        if (!self::getContainer()->get('doctrine')->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $this->markTestSkipped('Moving session results is refused on anything but MySQL/MariaDB.');
        }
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
            $student = $this->createUser('qa05move'.$suffix, '', '', 'ROLE_STUDENT');
            $outside = $this->createUser('qa05outside'.$suffix, '', '', 'ROLE_STUDENT');
            $course = $this->createCourse('QA05 move '.$suffix);
            $extra = $this->createCourse('QA05 additional '.$suffix);
            $destination = $this->createSession('QA05 move destination '.$suffix);
            $next = $this->createSession('QA05 move next '.$suffix);
            $shared = $this->createSession('QA05 move shared '.$suffix);
            $foreign = (new AccessUrl())->setUrl('https://qa05-move-'.$suffix.'.example.org/')->setActive(1)->setCreator($admin)->setSuperior($portal);
            self::getContainer()->get(AccessUrlRepository::class)->create($foreign);
            $course->addUserAsStudent($student);
            $destination->addCourse($course)->addCourse($extra)->setSendSubscriptionNotification(false)->setNotifyBoss(false);
            $next->addCourse($course)->setSendSubscriptionNotification(false)->setNotifyBoss(false);
            $shared->addCourse($course)->addAccessUrl($foreign);
            $quiz = (new CQuiz())->setTitle('QA05 move quiz '.$suffix)->setParent($course)->setCreator($admin)->addCourseLink($course);
            foreach ([$course, $destination, $next, $shared, $quiz] as $entity) {
                $em->persist($entity);
            }
            $em->flush();
            $lp = (new CLp())->setTitle('QA05 move LP '.$suffix)->setLpType(CLp::LP_TYPE)->setParent($course)->setCreator($admin)->addCourseLink($course);
            self::getContainer()->get(CLpRepository::class)->createLp($lp);
            $cid = (int) $course->getId();
            $uid = (int) $student->getId();
            $sid = (int) $destination->getId();
            $nextId = (int) $next->getId();
            $quizId = (int) $quiz->getIid();
            $db->executeStatement(
                "INSERT INTO track_e_exercises (exe_user_id, c_id, session_id, exe_exo_id, exe_date, score, max_score, user_ip, status, data_tracking, start_date, steps_counter, orig_lp_id, orig_lp_item_id, exe_duration, orig_lp_item_view_id, questions_to_check) VALUES (?, ?, NULL, ?, '2001-02-01 10:00:00', 5, 10, '127.0.0.1', '', '', '2001-02-01 10:00:00', 0, 0, 0, 12, 0, '')",
                [$uid, $cid, $quizId]
            );
            $attempt = (int) $db->lastInsertId();
            $db->executeStatement("INSERT INTO track_e_attempt_qualify (exe_id, question_id, marks, insert_date, author, teacher_comment, session_id, answer, final) VALUES (?, 1, 1, '2001-02-01 10:00:00', ?, 'QA', 0, 'QA', 0)", [$attempt, $admin->getId()]);
            $qualification = (int) $db->lastInsertId();
            $db->executeStatement('INSERT INTO track_e_exercise_confirmation (user_id, course_id, attempt_id, quiz_id, session_id, confirmed, questions_count, saved_answers_count, created_at, updated_at) VALUES (?, ?, ?, ?, 0, 1, 1, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)', [$uid, $cid, $attempt, $quizId]);
            $confirmation = (int) $db->lastInsertId();
            $db->executeStatement("INSERT INTO track_e_course_access (user_id, c_id, login_course_date, logout_course_date, counter, session_id, user_ip) VALUES (?, ?, '2001-03-01 10:00:00', '2001-03-01 11:00:00', 3, 0, '127.0.0.1')", [$uid, $cid]);
            $access = (int) $db->lastInsertId();
            $db->executeStatement("INSERT INTO track_e_lastaccess (access_user_id, access_date, c_id, access_tool, session_id) VALUES (?, '2001-03-01 10:00:00', ?, 'learnpath', NULL)", [$uid, $cid]);
            $last = (int) $db->lastInsertId();
            $db->executeStatement("INSERT INTO track_e_lastaccess (access_user_id, access_date, c_id, access_tool, session_id) VALUES (?, '2001-03-01 10:00:00', ?, 'learnpath', NULL)", [$outside->getId(), $cid]);
            $noise = (int) $db->lastInsertId();
            $db->executeStatement('INSERT INTO c_lp_view (user_id, lp_id, c_id, session_id, view_count, last_item, progress) VALUES (?, ?, ?, NULL, 2, 0, 40)', [$uid, $lp->getIid(), $cid]);
            $lpView = (int) $db->lastInsertId();
            $db->executeStatement("INSERT INTO c_dropbox_file (c_id, uploader_id, filename, title, upload_date, last_upload_date, session_id) VALUES (?, ?, ?, 'QA', '2001-01-01 00:00:00', '2001-01-01 00:00:00', 0)", [$cid, $uid, 'qa-'.$suffix.'.txt']);
            $dropbox = (int) $db->lastInsertId();
            $db->executeStatement("INSERT INTO c_dropbox_post (feedback_date, cat_id, session_id, c_id, file_id, dest_user_id) VALUES ('2001-01-01 00:00:00', 0, 0, ?, ?, ?)", [$cid, $dropbox, $uid]);
            $post = (int) $db->lastInsertId();
            $snapshot = static function () use ($db, $attempt, $qualification, $confirmation, $access, $last, $lpView, $dropbox, $post): array {
                $rows = [];
                foreach ([['track_e_exercises', 'exe_id', $attempt], ['track_e_attempt_qualify', 'id', $qualification], ['track_e_exercise_confirmation', 'id', $confirmation], ['track_e_course_access', 'course_access_id', $access], ['track_e_lastaccess', 'access_id', $last], ['c_lp_view', 'iid', $lpView], ['c_dropbox_file', 'iid', $dropbox], ['c_dropbox_post', 'iid', $post]] as [$table, $pk, $id]) {
                    $rows[$table] = $db->fetchAssociative("SELECT * FROM $table WHERE $pk = ?", [$id]);
                }

                return $rows;
            };
            $before = $snapshot();
            $noiseBefore = $db->fetchAssociative('SELECT * FROM track_e_lastaccess WHERE access_id = ?', [$noise]);
            $enrollment = static fn (int $session): int => (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = 0', [$session, $uid]);
            $client->loginUser($admin);
            $base = '/admin/session-results-move-data';
            $query = '?cid=0&sid=0&gid=0';
            $client->request('GET', $base.'/sessions/'.$cid.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertContains($sid, array_column($this->data($client)['sessions'], 'id'));
            self::assertNotContains((int) $shared->getId(), array_column($this->data($client)['sessions'], 'id'));
            $payload = ['courseId' => $cid, 'sourceSessionId' => 0, 'destinationSessionId' => $sid];
            $this->post($client, $base.'/compare'.$query, array_replace($payload, ['destinationSessionId' => (int) $shared->getId()]), $server);
            self::assertResponseStatusCodeSame(403);
            $this->post($client, $base.'/compare'.$query, $payload, $server);
            self::assertResponseIsSuccessful();
            $plan = $this->data($client);
            self::assertTrue($plan['canMove'], json_encode($plan, JSON_THROW_ON_ERROR));
            self::assertSame([$uid], array_column($plan['learners'], 'id'));
            self::assertSame(1, $plan['learners'][0]['source']['counts']['exercises']);
            self::assertSame(1, $plan['learners'][0]['source']['counts']['confirmations']);
            self::assertSame($before, $snapshot());
            self::assertSame(0, $enrollment($sid));
            $this->post($client, $base.'/execute'.$query, $payload, $server);
            self::assertResponseStatusCodeSame(422);
            $execute = $payload + ['revision' => $plan['revision'], 'confirmed' => true];
            $this->post($client, $base.'/execute'.$query, $execute, array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://untrusted.example']));
            self::assertResponseStatusCodeSame(403);
            $db->executeStatement("INSERT INTO track_e_lastaccess (access_user_id, access_date, c_id, access_tool, session_id) VALUES (?, '2001-03-01 10:00:00', ?, 'learnpath', ?)", [$uid, $cid, $sid]);
            $conflict = (int) $db->lastInsertId();
            $this->post($client, $base.'/compare'.$query, $payload, $server);
            self::assertResponseIsSuccessful();
            self::assertFalse($this->data($client)['canMove']);
            $this->post($client, $base.'/execute'.$query, $execute, $server);
            self::assertResponseStatusCodeSame(409);
            self::assertSame($before, $snapshot());
            self::assertSame(0, $enrollment($sid));
            $db->executeStatement('DELETE FROM track_e_lastaccess WHERE access_id = ?', [$conflict]);
            $this->post($client, $base.'/compare'.$query, $payload, $server);
            self::assertResponseIsSuccessful();
            $execute['revision'] = $this->data($client)['revision'];
            $this->post($client, $base.'/execute'.$query, $execute, $server);
            self::assertResponseIsSuccessful();
            self::assertSame([$uid], $this->data($client)['enrolled']);
            self::assertSame(1, $enrollment($sid));
            self::assertSame(2, (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND user_id = ? AND status = 0', [$sid, $uid]));
            self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM course_rel_user WHERE c_id = ? AND user_id = ? AND status = 5', [$cid, $uid]));
            $after = $snapshot();
            foreach ($before as $table => $row) {
                $row['session_id'] = $after[$table]['session_id'];
                self::assertSame($sid, (int) $row['session_id'], $table);
                self::assertSame($row, $after[$table], $table);
            }
            self::assertSame($noiseBefore, $db->fetchAssociative('SELECT * FROM track_e_lastaccess WHERE access_id = ?', [$noise]));
            $this->post($client, $base.'/execute'.$query, $execute, $server);
            self::assertResponseStatusCodeSame(409);
            $payload = ['courseId' => $cid, 'sourceSessionId' => $sid, 'destinationSessionId' => $nextId];
            $this->post($client, $base.'/compare'.$query, $payload, $server);
            self::assertResponseIsSuccessful();
            $plan = $this->data($client);
            self::assertTrue($plan['canMove'], json_encode($plan, JSON_THROW_ON_ERROR));
            $this->post($client, $base.'/execute'.$query, $payload + ['revision' => $plan['revision'], 'confirmed' => true], $server);
            self::assertResponseIsSuccessful();
            self::assertSame(1, $enrollment($sid));
            self::assertSame(1, $enrollment($nextId));
            foreach ($snapshot() as $row) {
                self::assertSame($nextId, (int) $row['session_id']);
            }
            $client->loginUser($student);
            $this->post($client, $base.'/compare'.$query, $payload, $server);
            self::assertResponseStatusCodeSame(403);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $em->clear();
        }
    }

    private function data(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function post(KernelBrowser $client, string $path, array $payload, array $server): void
    {
        $client->request('POST', $path, [], [], array_replace($server, ['CONTENT_TYPE' => 'application/json']), json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
