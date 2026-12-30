<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CAttendanceCalendar;
use Chamilo\CourseBundle\Entity\CAttendanceSheet;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class LearnerReportControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $learner;
    private User $boss;
    private User $peer;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $suffix = bin2hex(random_bytes(4));
        $this->learner = $this->createUser('lrclearner'.$suffix, '', '', 'ROLE_STUDENT');
        $this->boss = $this->createUser('lrcboss'.$suffix, '', '', 'ROLE_STUDENT_BOSS');
        $this->peer = $this->createUser('lrcpeer'.$suffix, '', '', 'ROLE_STUDENT');
        $em = $this->getEntityManager();
        $em->persist((new UserRelUser())->setUser($this->learner)->setFriend($this->boss)->setRelationType(UserRelUser::USER_RELATION_TYPE_BOSS));
        $em->flush();
    }

    public function testABossSeesTheAttendancesOfTheirLearnerBetweenTwoDates(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('LRC course '.bin2hex(random_bytes(4)));
        $course->addUserAsStudent($this->learner);
        $attendance = (new CAttendance())
            ->setTitle('Sheet')
            ->setAttendanceWeight(0)
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course)
        ;
        $em->persist($attendance);
        foreach (['2026-03-10 10:00:00' => CAttendanceSheet::PRESENT, '2026-03-11 10:00:00' => CAttendanceSheet::ABSENT, '2026-04-20 10:00:00' => CAttendanceSheet::PRESENT] as $date => $presence) {
            $calendar = (new CAttendanceCalendar())
                ->setAttendance($attendance)
                ->setDateTime(new DateTime($date, new DateTimeZone('UTC')))
                ->setDoneAttendance(true)
                ->setBlocked(false)
            ;
            $em->persist($calendar);
            $em->persist((new CAttendanceSheet())->setUser($this->learner)->setAttendanceCalendar($calendar)->setPresence($presence));
        }
        $em->flush();

        $url = $this->url('attendances?from=2026-03-01 00:00&to=2026-03-31 23:59');
        $this->client->loginUser($this->boss);
        $data = $this->json($url);
        $this->assertSame(['2026-03-11 10:00:00', '2026-03-10 10:00:00'], array_column($data['items'], 'date'));
        $this->assertSame([false, true], array_column($data['items'], 'present'));
        $this->assertNull($data['items'][0]['url'], 'a boss does not enter the course');

        $this->client->loginUser($this->getAdmin());
        $this->assertStringStartsWith('/resources/attendance/', $this->json($url)['items'][0]['url']);
        $this->client->request('GET', $this->url('attendances?from=01/03/2026'));
        self::assertResponseStatusCodeSame(400);
    }

    public function testOnlyThePeopleWhoFollowTheLearnerOpenTheirPages(): void
    {
        $this->setTracking('true');
        foreach ([$this->learner, $this->peer, $this->createUser('lrcteacher'.bin2hex(random_bytes(4)), '', '', 'ROLE_TEACHER')] as $user) {
            $this->client->loginUser($user);
            foreach ([['GET', 'attendances'], ['GET', 'conversations/'.$this->peer->getId()], ['POST', 'certificate']] as [$method, $page]) {
                $this->client->request($method, $this->url($page), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
                self::assertResponseStatusCodeSame(403, $user->getUsername().' '.$page);
            }
        }

        // The message tracking is for administrators and human resources managers only.
        $this->client->loginUser($this->boss);
        $this->client->request('GET', $this->url('conversations/'.$this->peer->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheConversationHasTheMessagesOfBothUsersWhenTheTrackingIsEnabled(): void
    {
        $em = $this->getEntityManager();
        foreach ([[$this->learner, $this->peer, 'First', '2026-03-10'], [$this->peer, $this->learner, 'Second', '2026-03-11'], [$this->boss, $this->learner, 'Other', '2026-03-12']] as [$sender, $receiver, $title, $date]) {
            $em->persist(
                (new Message())
                    ->setTitle($title)
                    ->setContent('<p>'.$title.'</p>')
                    ->setSender($sender)
                    ->addReceiverTo($receiver)
                    ->setMsgType(Message::MESSAGE_TYPE_INBOX)
                    ->setSendDate(new DateTime($date, new DateTimeZone('UTC')))
            );
        }
        $em->flush();
        $this->client->loginUser($this->getAdmin());
        $url = $this->url('conversations/'.$this->peer->getId());

        $this->setTracking('false');
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);

        $this->setTracking('true');
        $this->assertSame(['Second', 'First'], array_column($this->json($url)['messages'], 'title'));
        $contacts = $this->json('/api/global-reporting/report?section=learner-detail&userId='.$this->learner->getId())['meta']['messageContacts'];
        $this->assertEqualsCanonicalizing([$this->peer->getId(), $this->boss->getId()], array_column($contacts, 'id'));
    }

    public function testTheCertificateIsDownloaded(): void
    {
        $this->client->loginUser($this->getAdmin());
        $this->client->request('POST', $this->url('certificate'), server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        $this->assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());
    }

    public function testTheAttemptsOfALearningPathAreForWhoFollowsTheLearnerInTheCourse(): void
    {
        $em = $this->getEntityManager();
        $suffix = bin2hex(random_bytes(4));
        $teacher = $this->createUser('lrclpteacher'.$suffix, '', '', 'ROLE_TEACHER');
        $coach = $this->createUser('lrclpcoach'.$suffix, '', '', 'ROLE_TEACHER');
        $stranger = $this->createUser('lrclpstranger'.$suffix, '', '', 'ROLE_TEACHER');
        $course = $this->createCourse('LRC lp '.$suffix);
        $course->addUserAsTeacher($teacher);
        $session = $this->createSession('LRC lp session '.$suffix);
        $session->addCourse($course)->addGeneralCoach($coach);
        $session->addUserInSession(Session::STUDENT, $this->learner);
        $session->addUserInCourse(Session::STUDENT, $this->learner, $course);
        $lp = (new CLp())->setTitle('LRC path')->setParent($course)->setCreator($this->getAdmin())->setLpType(CLp::LP_TYPE)->addCourseLink($course);
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $item = (new CLpItem())->setTitle('Module')->setRef('ref')->setLp($lp)->setItemType('sco')->setPath('index.html')->setMaxScore(100.0);
        $view = (new CLpView())->setLp($lp)->setUser($this->learner)->setCourse($course)->setSession($session)->setViewCount(1)->setLastItem(0)->setProgress(50);
        $itemView = (new CLpItemView())->setItem($item)->setView($view)->setViewCount(1)->setStatus('incomplete')->setStartTime(1767225600)->setTotalTime(60)->setScore(50.0);
        foreach ([$item, $view, $itemView] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        foreach ([['fill-in', 'Ana%20Uno', ''], ['fill-in', 'Capitals', ''], ['choice', 'Lima__|x__|1', 'correct'], ['choice', 'Quito', 'wrong']] as $order => [$type, $response, $result]) {
            $em->getConnection()->insert('c_lp_iv_interaction', [
                'c_id' => $course->getId(),
                'order_id' => $order,
                'lp_iv_id' => $itemView->getIid(),
                'interaction_id' => 'q'.$order,
                'interaction_type' => $type,
                'weighting' => 1,
                'completion_time' => '10:00:00',
                'correct_responses' => '',
                'student_response' => $response,
                'result' => $result,
                'latency' => '00:00:01',
            ]);
        }

        $path = 'learning-paths/'.$lp->getIid();
        $query = '?courseId='.$course->getId().'&sessionId=';
        $pdf = $path.'/attempts/'.$itemView->getIid().'.pdf'.$query.$session->getId();

        // The boss sees the attempts, without the results of the tests nor the PDF file.
        $this->client->loginUser($this->boss);
        $attempt = $this->json($this->url($path.$query.$session->getId()))['detail']['items'][0]['attempts'][0];
        $this->assertSame('Lima, x', $attempt['interactions'][2]['response']);
        $this->assertSame('', $attempt['pdfUrl']);
        $this->client->request('GET', $this->url($pdf));
        self::assertResponseStatusCodeSame(403);

        foreach ([$teacher, $coach, $this->getAdmin()] as $user) {
            $this->client->loginUser($user);
            $this->assertNotSame('', $this->json($this->url($path.$query.$session->getId()))['detail']['items'][0]['attempts'][0]['pdfUrl']);
            $this->client->request('GET', $this->url($pdf));
            self::assertResponseIsSuccessful();
        }

        // A coach only sees the attempts of their session.
        $this->client->loginUser($coach);
        $this->client->request('GET', $this->url($path.$query.'0'));
        self::assertResponseStatusCodeSame(403);

        foreach ([$stranger, $this->learner, $this->peer] as $user) {
            $this->client->loginUser($user);
            foreach ([$path.$query.$session->getId(), $pdf] as $page) {
                $this->client->request('GET', $this->url($page));
                self::assertResponseStatusCodeSame(403, $user->getUsername());
            }
        }

        // An attempt is only found in its own learning path, course and session, and a learning path in its course.
        $this->client->loginUser($this->getAdmin());
        $other = $this->createCourse('LRC other '.$suffix);
        foreach ([$path.'/attempts/'.$itemView->getIid().'.pdf'.$query.'0', $path.'?courseId='.$other->getId()] as $page) {
            $this->client->request('GET', $this->url($page));
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testWhoManagesTheCourseChangesTheTimeOfAnAssignment(): void
    {
        $em = $this->getEntityManager();
        $suffix = bin2hex(random_bytes(4));
        $teacher = $this->createUser('lrcwtteacher'.$suffix, '', '', 'ROLE_TEACHER');
        $stranger = $this->createUser('lrcwtstranger'.$suffix, '', '', 'ROLE_TEACHER');
        $course = $this->createCourse('LRC work time '.$suffix);
        $course->addUserAsTeacher($teacher)->addUserAsStudent($this->learner);
        $assignments = [];
        foreach (['Essay', 'Without time'] as $title) {
            $assignments[] = $assignment = (new CAssignment())->setTitle($title)->setActive(1)->setFiletype('folder')->setUser($teacher)->setParent($course)->setCreator($teacher)->addCourseLink($course);
            $em->persist($assignment);
            // Handed in twice: the time is changed once per assignment.
            foreach (['First', 'Second'] as $result) {
                $em->persist((new CAssignment())->setTitle($result)->setActive(1)->setFiletype('file')->setUser($this->learner)->setPublicationParent($assignment)->setSentDate(new DateTime())->setParent($course)->setCreator($this->learner)->addCourseLink($course));
            }
        }
        $em->flush();
        $field = $em->getRepository(ExtraField::class)->findOneBy(['variable' => 'work_time', 'itemType' => ExtraField::WORK_FIELD_TYPE])
            ?? (new ExtraField())->setVariable('work_time')->setDisplayText('Time')->setItemType(ExtraField::WORK_FIELD_TYPE)->setValueType(ExtraField::FIELD_TYPE_INTEGER);
        $em->persist($field);
        $em->persist((new ExtraFieldValues())->setField($field)->setItemId($assignments[0]->getIid())->setFieldValue('01:30:00'));
        $em->flush();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('work.considered_working_time', 'work_time');
        $settings->updateSetting('workflows.allow_working_time_edition', 'false');

        $url = $this->url('assignments/'.$assignments[0]->getIid().'/work-time');
        $courseId = $course->getId();
        $this->client->loginUser($teacher);
        $this->assertSame(403, $this->post($url, ['action' => 'add', 'courseId' => $courseId]));

        $settings->updateSetting('workflows.allow_working_time_edition', 'true');
        $rows = $this->assignmentRows($courseId);
        $this->assertSame(['01:30:00', '01:30:00', '', ''], array_column($rows, 'workTime'));
        $this->assertSame([true, false, false, false], array_column($rows, 'canEditWorkTime'));

        $connection = $em->getConnection();
        $seconds = fn (): int => (int) $connection->fetchOne('SELECT COALESCE(SUM(TIMESTAMPDIFF(SECOND, login_course_date, logout_course_date)), 0) FROM track_e_course_access WHERE user_id = ? AND c_id = ?', [$this->learner->getId(), $courseId]);
        $this->assertSame(0, $seconds());
        $this->assertSame(200, $this->post($url, ['action' => 'add', 'courseId' => $courseId]));
        $this->assertSame(5400, $seconds());
        $this->assertSame(200, $this->post($url, ['action' => 'remove', 'courseId' => $courseId]));
        $this->assertSame(0, $seconds());

        $this->assertSame(400, $this->post($url, ['action' => 'other', 'courseId' => $courseId]));
        $this->assertSame(404, $this->post($this->url('assignments/'.$assignments[1]->getIid().'/work-time'), ['action' => 'add', 'courseId' => $courseId]));
        $otherCourse = $this->createCourse('LRC other '.$suffix);
        $this->client->loginUser($this->getAdmin());
        $this->assertSame(404, $this->post($url, ['action' => 'add', 'courseId' => $otherCourse->getId()]), 'the assignment is of another course');

        foreach ([$this->learner, $this->peer, $this->boss, $stranger] as $user) {
            $this->client->loginUser($user);
            $this->assertSame(403, $this->post($url, ['action' => 'add', 'courseId' => $courseId]), $user->getUsername());
        }
        $this->client->loginUser($this->boss);
        $this->assertSame([false, false, false, false], array_column($this->assignmentRows($courseId), 'canEditWorkTime'));
        $this->assertSame(0, $seconds());
    }

    public function testTheSettingHidesColumnsOfTheLearningPaths(): void
    {
        $course = $this->createCourse('LRC columns '.bin2hex(random_bytes(4)));
        $course->addUserAsStudent($this->learner);
        $this->getEntityManager()->flush();
        $this->client->loginUser($this->getAdmin());
        $settings = self::getContainer()->get(SettingsManager::class);
        $all = ['title', 'timeSeconds', 'bestScore', 'latestAttemptAverageScore', 'progress', 'lastAccess', 'details', 'reset'];

        $settings->updateSetting('session.tracking_columns', '');
        $this->assertSame($all, $this->learningPathColumns($course->getId()));

        $columns = ['lp' => true, 'time' => false, 'best_score' => true, 'latest_attempt_avg_score' => false, 'progress' => true, 'last_connection' => true];
        $settings->updateSetting('session.tracking_columns', json_encode(['my_students_lp' => $columns, 'my_progress_lp' => $columns], JSON_THROW_ON_ERROR));
        $this->assertSame(['title', 'bestScore', 'progress', 'lastAccess', 'details', 'reset'], $this->learningPathColumns($course->getId()));
    }

    /**
     * @return list<string>
     */
    private function learningPathColumns(int $courseId): array
    {
        return array_column($this->section($courseId, 'course-learning-paths')['columns'], 'key');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assignmentRows(int $courseId): array
    {
        $rows = $this->section($courseId, 'course-assignments')['items'];
        usort($rows, static fn (array $a, array $b): int => [$a['assignmentId'], !$a['canEditWorkTime']] <=> [$b['assignmentId'], !$b['canEditWorkTime']]);

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function section(int $courseId, string $key): array
    {
        $sections = $this->json('/api/global-reporting/report?section=learner-detail&userId='.$this->learner->getId().'&courseId='.$courseId)['sections'];

        return array_column($sections, null, 'key')[$key];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function post(string $url, array $payload): int
    {
        $this->client->request('POST', $url, server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    private function setTracking(string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('message.allow_user_message_tracking', $value);
    }

    private function url(string $page): string
    {
        return '/api/global-reporting/learners/'.$this->learner->getId().'/'.$page;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $url): array
    {
        $this->client->request('GET', $url, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
