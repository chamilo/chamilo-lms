<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CAttendanceCalendar;
use Chamilo\CourseBundle\Entity\CAttendanceSheet;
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
