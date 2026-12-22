<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Command;

use ArrayObject;
use Chamilo\CoreBundle\Command\SlackSendRemindersCommand;
use Chamilo\CoreBundle\Entity\AccessUrlRelPlugin;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Plugin;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\State\CourseSettings\CourseSettingsPluginStore;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\CourseBundle\Entity\CStudentPublicationAssignment;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\Query\Expr\Join;
use Psr\Log\NullLogger;
use SlackPlugin;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use const PHP_URL_PATH;
use const PHP_URL_QUERY;

final class SlackSendRemindersCommandTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testDeadlineAndUnfinishedCourseRemindersAreSentOnceInTheirWindow(): void
    {
        $this->enablePlugin();

        // Due in 2 days and 1 hour: inside the 2-day window. Due in 5 days: outside it.
        $course = $this->createCourse('Slack reminder course');
        $this->createAssignment($course, 'Due soon', '+2 days +1 hour');
        $this->createAssignment($course, 'Due later', '+5 days');

        // A learner of a course with learning paths, subscribed 7.5 days ago and never back: one reminder.
        $lpCourse = $this->courseWithPublishedLearningPath();
        $learner = $this->createUser('slack_reminder_learner');
        $lpCourse->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($lpCourse);
        $this->backdateCourseSubscription($learner, $lpCourse);

        /** @var ArrayObject<int, array{path: string, query: string, body: mixed}> $requests */
        $requests = new ArrayObject();
        $http = $this->mockSlack($requests);
        $tester = new CommandTester($this->command($http));

        $tester->execute(['--dry-run' => true]);
        self::assertCount(0, $requests, 'A dry run sends nothing.');
        self::assertStringContainsString('Deadline reminders: 1. Unfinished course reminders: 1.', $tester->getDisplay());

        $tester->execute([]);
        self::assertSame(0, $tester->getStatusCode());
        $all = $requests->getArrayCopy();

        $channelPosts = array_values(array_filter($all, static fn (array $r): bool => 'C0TEST' === ($r['body']['channel'] ?? null)));
        self::assertCount(1, $channelPosts);
        self::assertSame('Assignment due soon in Slack reminder course: Due soon', $channelPosts[0]['body']['text']);

        $dm = array_values(array_filter($all, static fn (array $r): bool => 'D9' === ($r['body']['channel'] ?? null)));
        self::assertCount(1, $dm);
        self::assertStringContainsString('You have not finished', $dm[0]['body']['text']);
        self::assertStringContainsString('email=slack_reminder_learner@example.com', implode(' ', array_column($all, 'query')));
    }

    public function testDeadlineReminderGoesToTheCourseChannelWhenOneIsSet(): void
    {
        $this->enablePlugin();
        $own = $this->createCourse('Slack own channel course');
        $this->createAssignment($own, 'Own channel work', '+2 days +1 hour');
        $shared = $this->createCourse('Slack platform channel course');
        $this->createAssignment($shared, 'Platform channel work', '+2 days +1 hour');
        self::getContainer()->get(CourseSettingsPluginStore::class)->save($own, 'slack_channel', ' C0OWN ');
        $this->getEntityManager()->flush();

        /** @var ArrayObject<int, array{path: string, query: string, body: mixed}> $requests */
        $requests = new ArrayObject();
        $tester = new CommandTester($this->command($this->mockSlack($requests)));
        $tester->execute([]);

        $channelByText = [];
        foreach ($requests as $request) {
            $channelByText[(string) ($request['body']['text'] ?? '')] = $request['body']['channel'] ?? null;
        }
        self::assertSame('C0OWN', $channelByText['Assignment due soon in Slack own channel course: Own channel work'] ?? null);
        self::assertSame('C0TEST', $channelByText['Assignment due soon in Slack platform channel course: Platform channel work'] ?? null);
    }

    public function testSessionLearnerGetsAnUnfinishedCourseReminderForThatSession(): void
    {
        $this->enablePlugin();
        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $course = $this->courseWithPublishedLearningPath();

        // Subscribed directly and through a running session: one reminder per context.
        // No access dates means the session is running, the same rule as Session::isCurrentlyAccessible().
        $learner = $this->createUser('slack_session_learner');
        $course->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $this->backdateCourseSubscription($learner, $course);
        $session = $this->createSession('Slack running session');
        $session->setAccessStartDate(null);
        $session->setAccessEndDate(null);
        $session->addCourse($course);
        $sessionRepo->update($session);
        $sessionRepo->addUserInCourse(Session::STUDENT, $learner, $course, $session);
        $this->backdateSessionSubscription($learner, $course, $session);

        // The same course, but the session has already ended, so this learner is not reminded.
        $endedLearner = $this->createUser('slack_ended_session_learner');
        $ended = $this->createSession('Slack ended session');
        $ended->setAccessStartDate(new DateTime('-30 days', new DateTimeZone('UTC')));
        $ended->setAccessEndDate(new DateTime('-2 days', new DateTimeZone('UTC')));
        $ended->addCourse($course);
        $sessionRepo->update($ended);
        $sessionRepo->addUserInCourse(Session::STUDENT, $endedLearner, $course, $ended);
        $this->backdateSessionSubscription($endedLearner, $course, $ended);

        /** @var ArrayObject<int, array{path: string, query: string, body: mixed}> $requests */
        $requests = new ArrayObject();
        $tester = new CommandTester($this->command($this->mockSlack($requests)));

        $tester->execute(['--dry-run' => true, '--limit' => '1']);
        self::assertCount(0, $requests, 'A dry run sends nothing.');
        self::assertStringContainsString('Unfinished course reminders: 1.', $tester->getDisplay());
        self::assertStringContainsString('Stopped at the limit of 1 direct messages.', $tester->getDisplay());

        $tester->execute(['--dry-run' => true]);
        self::assertStringContainsString('Unfinished course reminders: 2.', $tester->getDisplay());

        $tester->execute([]);
        self::assertSame(0, $tester->getStatusCode());
        $all = $requests->getArrayCopy();
        $dm = array_values(array_filter($all, static fn (array $r): bool => 'D9' === ($r['body']['channel'] ?? null)));
        self::assertCount(2, $dm, 'A direct subscription and a session subscription are reminded separately. An ended session is not.');
        $sessionDm = array_values(array_filter(
            $dm,
            static fn (array $r): bool => str_contains((string) $r['body']['text'], 'Slack running session')
        ));
        $directDm = array_values(array_filter(
            $dm,
            static fn (array $r): bool => !str_contains((string) $r['body']['text'], 'Slack running session')
        ));
        self::assertCount(1, $sessionDm);
        self::assertCount(1, $directDm);
        self::assertStringContainsString('sid='.(int) $session->getId().'&gid=', (string) json_encode($sessionDm[0]['body']));
        self::assertStringContainsString('sid=0&gid=', (string) json_encode($directDm[0]['body']));
        self::assertStringNotContainsString('Slack ended session', (string) json_encode($all));
        self::assertStringContainsString('email=slack_session_learner@example.com', implode(' ', array_column($all, 'query')));
        self::assertStringNotContainsString('email=slack_ended_session_learner@example.com', implode(' ', array_column($all, 'query')));
    }

    private function courseWithPublishedLearningPath(): Course
    {
        $courses = $this->getEntityManager()->createQueryBuilder()
            ->select('course')
            ->from(Course::class, 'course')
            ->innerJoin(
                ResourceLink::class,
                'link',
                Join::ON,
                'link.course = course AND link.session IS NULL AND link.group IS NULL AND link.user IS NULL'
                .' AND link.userGroup IS NULL AND link.visibility = :published AND link.deletedAt IS NULL'
            )
            ->innerJoin(CLp::class, 'lp', Join::ON, 'lp.resourceNode = link.resourceNode')
            ->setParameter('published', ResourceLink::VISIBILITY_PUBLISHED)
            ->setMaxResults(1)
            ->getQuery()
            ->getResult()
        ;
        self::assertNotEmpty($courses, 'The fixtures provide a course with learning paths.');

        return $courses[0];
    }

    private function backdateCourseSubscription(User $user, Course $course): void
    {
        $em = $this->getEntityManager();
        $subscription = $em->getRepository(CourseRelUser::class)->findOneBy([
            'user' => $user,
            'course' => $course,
            'status' => CourseRelUser::STUDENT,
        ]);
        self::assertInstanceOf(CourseRelUser::class, $subscription);
        $subscription->setSubscriptionDate(new DateTimeImmutable('-7 days -12 hours', new DateTimeZone('UTC')));
        $em->flush();
    }

    private function backdateSessionSubscription(User $user, Course $course, Session $session): void
    {
        $em = $this->getEntityManager();
        $subscription = $em->getRepository(SessionRelCourseRelUser::class)->findOneBy([
            'user' => $user,
            'course' => $course,
            'session' => $session,
            'status' => Session::STUDENT,
        ]);
        self::assertInstanceOf(SessionRelCourseRelUser::class, $subscription);
        $subscription->setSubscriptionDate(new DateTimeImmutable('-7 days -12 hours', new DateTimeZone('UTC')));
        $em->flush();
    }

    /**
     * @param ArrayObject<int, array{path: string, query: string, body: mixed}> $requests
     */
    private function mockSlack(ArrayObject $requests): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use ($requests): MockResponse {
            $body = (string) ($options['body'] ?? '');
            $requests->append(['path' => (string) parse_url($url, PHP_URL_PATH), 'query' => (string) parse_url($url, PHP_URL_QUERY), 'body' => '' !== $body ? json_decode($body, true) : null]);

            return match (true) {
                str_contains($url, 'users.lookupByEmail') => new MockResponse('{"ok":true,"user":{"id":"U9"}}'),
                str_contains($url, 'conversations.open') => new MockResponse('{"ok":true,"channel":{"id":"D9"}}'),
                default => new MockResponse('{"ok":true}'),
            };
        });
    }

    private function command(MockHttpClient $http): SlackSendRemindersCommand
    {
        return new SlackSendRemindersCommand(
            $this->getEntityManager(),
            self::getContainer()->get(AccessUrlHelper::class),
            $http,
            new NullLogger(),
            self::getContainer()->get('kernel'),
            self::getContainer()->get(CourseSettingsPluginStore::class),
        );
    }

    private function createAssignment(Course $course, string $title, string $dueIn): void
    {
        $em = $this->getEntityManager();
        $publication = (new CStudentPublication())
            ->setTitle($title)
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(0)
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->addCourseLink($course)
        ;
        $em->persist($publication);
        $assignment = (new CStudentPublicationAssignment())
            ->setPublication($publication)
            ->setExpiresOn(new DateTime($dueIn, new DateTimeZone('UTC')))
        ;
        $em->persist($assignment);
        $em->flush();
    }

    private function enablePlugin(): void
    {
        $em = $this->getEntityManager();
        Container::setContainer(self::getContainer());
        Database::setManager($em);

        $plugin = $em->getRepository(Plugin::class)->findOneBy(['title' => 'Slack']) ?? (new Plugin())->setTitle('Slack')->setSource(Plugin::SOURCE_OFFICIAL);
        $plugin->setInstalled(true)->setInstalledVersion('1.0');
        $rel = (new AccessUrlRelPlugin())->setUrl($this->getAccessUrl())->setActive(true)->setConfiguration([
            'bot_token' => 'xoxb-test',
            'channel' => 'C0TEST',
            'remind_deadlines' => 'true',
            'deadline_days' => '2',
            'remind_unfinished_courses' => 'true',
            'inactivity_days' => '7',
        ]);
        $plugin->addConfigurationsInUrl($rel);
        $em->persist($plugin);
        $em->persist($rel);
        $em->flush();

        SlackPlugin::create()->get_settings(true);
    }
}
