<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Plugin;

use Chamilo\CoreBundle\Entity\AccessUrlRelPlugin;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookResult;
use Chamilo\CoreBundle\Entity\Plugin;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Event\AnnouncementCreatedEvent;
use Chamilo\CoreBundle\Event\AssignmentCreatedEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\ForumPostPublishedEvent;
use Chamilo\CoreBundle\Event\GradebookResultsSavedEvent;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\State\CourseSettings\CourseSettingsPluginStore;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\PluginBundle\CourseSettings\SlackCourseSettings;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use Psr\Log\NullLogger;
use SlackEventSubscriber;
use SlackPlugin;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use const PHP_URL_PATH;

/**
 * Drives the Slack plugin with real Chamilo entities and settings stored like the admin form stores them.
 *
 * Set SLACK_MOCK_URL (e.g. http://127.0.0.1:18765) to send the requests to a local mock server instead
 * of the in-memory MockHttpClient.
 */
final class SlackNotificationsTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    /**
     * @var array<int, array{method: string, url: string, body: mixed}>
     */
    private array $requests = [];

    private Course $course;

    public function testAnnouncementToEveryoneIsPostedToTheChannel(): void
    {
        $subscriber = $this->subscriber(['notify_announcements' => 'true']);
        $announcement = (new CAnnouncement())->setTitle('Exam <moved>')->setContent('<p>The exam is on <b>Monday</b>.</p>');

        $subscriber->onAnnouncementCreated(new AnnouncementCreatedEvent($this->context(['announcement' => $announcement, 'recipients' => ['everyone']])));
        self::assertSame([], $this->requests, 'Nothing is sent before the response is finished.');
        $subscriber->flush();

        $request = $this->singleRequest('/chat.postMessage');
        self::assertSame('C0TEST', $request['body']['channel']);
        self::assertSame('New announcement in Slack course: Exam &lt;moved&gt;', $request['body']['text']);
        self::assertStringContainsString('/resources/announcement/'.$this->course->getResourceNode()->getId().'/?cid='.$this->course->getId(), $request['body']['blocks'][0]['text']['text']);
        self::assertSame('The exam is on Monday.', $request['body']['blocks'][1]['text']['text']);
        // Slack refuses relative button URLs; outside a web request the access URL provides the host.
        self::assertMatchesRegularExpression('#^https?://#', $request['body']['blocks'][2]['elements'][0]['url']);
    }

    public function testCourseChannelTakesThePlaceOfThePlatformOne(): void
    {
        $subscriber = $this->subscriber(['notify_announcements' => 'true']);
        self::getContainer()->get(CourseSettingsPluginStore::class)->save($this->course, 'slack_channel', 'C0COURSE');
        $this->getEntityManager()->flush();
        $announcement = (new CAnnouncement())->setTitle('Own channel')->setContent('x');

        $subscriber->onAnnouncementCreated(new AnnouncementCreatedEvent($this->context(['announcement' => $announcement, 'recipients' => ['everyone']])));
        $subscriber->flush();

        self::assertSame('C0COURSE', $this->singleRequest('/chat.postMessage')['body']['channel']);
    }

    // A container compiled before the upgrade builds the subscriber with two arguments, and every console
    // command, cache:clear included, instantiates it. It must not crash, and it falls back to the platform channel.
    public function testSubscriberBuiltWithoutTheCourseSettingsStoreUsesThePlatformChannel(): void
    {
        $this->subscriber(['notify_announcements' => 'true']);
        self::getContainer()->get(CourseSettingsPluginStore::class)->save($this->course, 'slack_channel', 'C0COURSE');
        $this->getEntityManager()->flush();
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => json_decode((string) ($options['body'] ?? ''), true)];

            return new MockResponse('{"ok":true}');
        });
        $subscriber = new SlackEventSubscriber($http, new NullLogger());
        $announcement = (new CAnnouncement())->setTitle('Old container')->setContent('x');

        $subscriber->onAnnouncementCreated(new AnnouncementCreatedEvent($this->context(['announcement' => $announcement, 'recipients' => ['everyone']])));
        $subscriber->flush();

        self::assertSame('C0TEST', $this->singleRequest('/chat.postMessage')['body']['channel']);
    }

    public function testCourseChannelIsEnoughWhenThePlatformHasNone(): void
    {
        $subscriber = $this->subscriber(['notify_announcements' => 'true', 'channel' => '', 'webhook_url' => '']);
        $announcement = (new CAnnouncement())->setTitle('No platform channel')->setContent('x');
        $event = static fn (self $test): AnnouncementCreatedEvent => new AnnouncementCreatedEvent($test->context(['announcement' => $announcement, 'recipients' => ['everyone']]));

        $subscriber->onAnnouncementCreated($event($this));
        $subscriber->flush();
        self::assertSame([], $this->requests, 'No platform channel and no course channel: nowhere to post.');

        self::getContainer()->get(CourseSettingsPluginStore::class)->save($this->course, 'slack_channel', 'C0COURSE');
        $this->getEntityManager()->flush();
        $subscriber->onAnnouncementCreated($event($this));
        $subscriber->flush();

        self::assertSame('C0COURSE', $this->singleRequest('/chat.postMessage')['body']['channel']);
    }

    public function testCourseChannelFieldIsOfferedOnlyWithABotToken(): void
    {
        $settings = self::getContainer()->get(SlackCourseSettings::class);

        $this->subscriber([]);
        $field = $settings->getSection($this->course, null, [])['fields'][0] ?? null;
        self::assertSame('slack_channel', $field['key'] ?? null);

        $this->subscriber(['bot_token' => '']);
        self::assertNull($settings->getSection($this->course, null, []), 'A webhook posts to its own channel: the field would do nothing.');
    }

    public function testPrivateScheduledOrDisabledAnnouncementsStayOutOfTheChannel(): void
    {
        $subscriber = $this->subscriber(['notify_announcements' => 'true']);
        $announcement = (new CAnnouncement())->setTitle('Only for you')->setContent('x');
        $subscriber->onAnnouncementCreated(new AnnouncementCreatedEvent($this->context(['announcement' => $announcement, 'recipients' => ['USER:5']])));
        $subscriber->onAnnouncementCreated(new AnnouncementCreatedEvent($this->context(['announcement' => $announcement, 'recipients' => ['everyone'], 'scheduled' => true])));
        $subscriber->flush();

        $subscriber = $this->subscriber(['notify_announcements' => 'false']);
        $subscriber->onAnnouncementCreated(new AnnouncementCreatedEvent($this->context(['announcement' => $announcement, 'recipients' => ['everyone']])));
        $subscriber->flush();

        self::assertSame([], $this->requests);
    }

    public function testNewAssignmentIsPostedWithItsDeadline(): void
    {
        $subscriber = $this->subscriber(['notify_assignments' => 'true']);
        $assignment = (new CAssignment())->setTitle('Essay')->setDescription('Write 500 words')->setParent($this->course)
            ->setFiletype('folder')->setWeight(0)->setActive(1)->setCreator($this->getAdmin())->addCourseLink($this->course)
        ;
        $this->getEntityManager()->persist($assignment);
        $this->getEntityManager()->flush();
        $assignment->setAssignment((new CAssignmentSettings())->setExpiresOn(new DateTime('2030-01-15 10:00:00')));

        $subscriber->onAssignmentCreated(new AssignmentCreatedEvent($this->context(['assignment' => $assignment])));
        $subscriber->flush();

        $request = $this->singleRequest('/chat.postMessage');
        self::assertSame('New assignment in Slack course: Essay', $request['body']['text']);
        self::assertStringContainsString('/resources/assignment/'.$this->course->getResourceNode()->getId().'/submission/', $request['body']['blocks'][0]['text']['text']);
        self::assertStringContainsString('2030', $request['body']['blocks'][2]['elements'][0]['text']);
    }

    public function testClosedCourseAndGroupAssignmentStayOutOfTheChannel(): void
    {
        $subscriber = $this->subscriber(['notify_announcements' => 'true', 'notify_assignments' => 'true']);
        $this->course->setVisibility(Course::CLOSED);
        $announcement = (new CAnnouncement())->setTitle('Teachers only')->setContent('x');
        $subscriber->onAnnouncementCreated(new AnnouncementCreatedEvent($this->context(['announcement' => $announcement, 'recipients' => ['everyone']])));

        $this->course->setVisibility(Course::OPEN_PLATFORM);
        $assignment = (new CAssignment())->setTitle('Group work')->setParent($this->course)->setFiletype('folder')
            ->setWeight(0)->setActive(1)->setCreator($this->getAdmin())->setGroupCategoryWorkId(-1)
            ->addCourseLink($this->course)
        ;
        $this->getEntityManager()->persist($assignment);
        $this->getEntityManager()->flush();
        $subscriber->onAssignmentCreated(new AssignmentCreatedEvent($this->context(['assignment' => $assignment])));
        $subscriber->flush();

        self::assertSame([], $this->requests, 'A closed course and a group assignment are not visible to the whole course.');
    }

    public function testHiddenAssignmentIsNotPosted(): void
    {
        $subscriber = $this->subscriber(['notify_assignments' => 'true']);
        $assignment = (new CAssignment())->setTitle('Draft')->setParent($this->course)->setFiletype('folder')
            ->setWeight(0)->setActive(1)->setCreator($this->getAdmin())
            ->addCourseLink($this->course, null, null, ResourceLink::VISIBILITY_DRAFT)
        ;
        $this->getEntityManager()->persist($assignment);
        $this->getEntityManager()->flush();

        $subscriber->onAssignmentCreated(new AssignmentCreatedEvent($this->context(['assignment' => $assignment])));
        $subscriber->flush();

        self::assertSame([], $this->requests);
    }

    public function testForumPostIsPostedThroughTheWebhookWhenThereIsNoBotChannel(): void
    {
        $subscriber = $this->subscriber(['notify_forum_posts' => 'true', 'bot_token' => '', 'channel' => '']);
        $author = $this->createUser('slack_forum_author');
        $forum = (new CForum())->setTitle('General')->setParent($this->course)->setCreator($this->getAdmin())->addCourseLink($this->course);
        $this->getEntityManager()->persist($forum);
        $this->getEntityManager()->flush();
        $thread = (new CForumThread())->setTitle('Welcome thread')->setForum($forum);
        $post = (new CForumPost())->setTitle('Welcome thread')->setPostText('<p>Hello all</p>')->setThread($thread)->setForum($forum)->setUser($author);

        $subscriber->onForumPostPublished(new ForumPostPublishedEvent($this->context(['post' => $post, 'new_thread' => true])));
        $subscriber->flush();

        $request = $this->singleRequest('/webhook');
        self::assertArrayNotHasKey('channel', $request['body'], 'A webhook cannot choose its channel.');
        self::assertSame('New forum thread in Slack course: Welcome thread', $request['body']['text']);
        self::assertSame('Posted by '.$author->getFullName(), $request['body']['blocks'][2]['elements'][0]['text']);
    }

    public function testPostOfAGroupForumStaysOutOfTheChannel(): void
    {
        $subscriber = $this->subscriber(['notify_forum_posts' => 'true']);
        // As CourseGroupWriter creates it: linked to the whole course, the group is only in the forum.
        $forum = (new CForum())->setTitle('Group')->setForumOfGroup('1')->setParent($this->course)->setCreator($this->getAdmin())->addCourseLink($this->course);
        $this->getEntityManager()->persist($forum);
        $this->getEntityManager()->flush();
        $thread = (new CForumThread())->setTitle('Private thread')->setForum($forum);
        $post = (new CForumPost())->setTitle('Private thread')->setPostText('Secret')->setThread($thread)->setForum($forum)->setUser($this->getAdmin());

        $subscriber->onForumPostPublished(new ForumPostPublishedEvent($this->context(['post' => $post, 'new_thread' => true])));
        $subscriber->flush();

        self::assertSame([], $this->requests);
    }

    public function testGradesGoOnlyToEachLearnerByDirectMessage(): void
    {
        $subscriber = $this->subscriber(['notify_grades' => 'true']);
        $alice = $this->createUser('slack_alice');
        $bob = $this->createUser('slack_bob', '', 'bob@not-in-slack.test');
        $evaluation = (new GradebookEvaluation())->setTitle('Midterm')->setMax(20)->setVisible(1)
            ->setCategory((new GradebookCategory())->setTitle('root')->setCourse($this->course))
        ;

        $results = [
            (new GradebookResult())->setEvaluation($evaluation)->setUser($alice)->setScore(15.5),
            (new GradebookResult())->setEvaluation($evaluation)->setUser($bob)->setScore(12),
        ];
        $subscriber->onGradebookResultsSaved(new GradebookResultsSavedEvent($this->context(['evaluation' => $evaluation, 'results' => $results])));
        $subscriber->flush();

        $paths = array_map(static fn (array $request): string => $request['method'].' '.parse_url($request['url'], PHP_URL_PATH), $this->requests);
        self::assertSame([
            'GET /api/users.lookupByEmail',
            'POST /api/conversations.open',
            'POST /api/chat.postMessage',
            'GET /api/users.lookupByEmail',
        ], $paths, 'Bob has no Slack account, so he gets nothing and nothing goes to the channel.');
        self::assertStringStartsWith('D', $this->requests[2]['body']['channel']);
        self::assertSame('New grade in Slack course: Your score for Midterm: 15.50 / 20.00', $this->requests[2]['body']['text']);
    }

    public function testGradesOfAHiddenEvaluationAreNotSent(): void
    {
        $subscriber = $this->subscriber(['notify_grades' => 'true']);
        $evaluation = (new GradebookEvaluation())->setTitle('Hidden')->setMax(20)->setVisible(0);
        $result = (new GradebookResult())->setEvaluation($evaluation)->setUser($this->createUser('slack_carol'))->setScore(10);

        $subscriber->onGradebookResultsSaved(new GradebookResultsSavedEvent($this->context(['evaluation' => $evaluation, 'results' => [$result]])));
        $subscriber->flush();

        self::assertSame([], $this->requests);
    }

    public function testDisabledPluginSendsNothing(): void
    {
        $subscriber = $this->subscriber(['notify_announcements' => 'true'], false);
        $announcement = (new CAnnouncement())->setTitle('t')->setContent('c');

        $subscriber->onAnnouncementCreated(new AnnouncementCreatedEvent($this->context(['announcement' => $announcement, 'recipients' => ['everyone']])));
        $subscriber->flush();

        self::assertSame([], $this->requests);
    }

    public function testCoreEventsReachTheSubscriber(): void
    {
        $listeners = self::getContainer()->get(EventDispatcherInterface::class)->getListeners();
        foreach ([Events::ANNOUNCEMENT_CREATED, Events::ASSIGNMENT_CREATED, Events::FORUM_POST_PUBLISHED, Events::GRADEBOOK_RESULTS_SAVED] as $eventName) {
            $classes = array_map(static fn ($listener): string => \is_array($listener) ? $listener[0]::class : '', $listeners[$eventName] ?? []);
            self::assertContains(SlackEventSubscriber::class, $classes, $eventName);
        }
    }

    /**
     * @param array<string, string> $settings
     */
    private function subscriber(array $settings, bool $active = true): SlackEventSubscriber
    {
        $this->course = $this->createCourse('Slack course');
        $mockUrl = (string) getenv('SLACK_MOCK_URL');
        $configuration = $settings + [
            'webhook_url' => '' !== $mockUrl ? $mockUrl.'/webhook' : 'https://hooks.slack.com/services/T0/B0/test',
            'bot_token' => 'xoxb-test',
            'channel' => 'C0TEST',
        ];
        if ('' !== $mockUrl) {
            $configuration['api_base_url'] = $mockUrl.'/api';
            $configuration['allow_custom_endpoints'] = 'true';
        }

        $em = $this->getEntityManager();
        Container::setContainer(self::getContainer());
        Database::setManager($em);
        $plugin = $em->getRepository(Plugin::class)->findOneBy(['title' => 'Slack']) ?? (new Plugin())->setTitle('Slack')->setSource(Plugin::SOURCE_OFFICIAL);
        $plugin->setInstalled(true)->setInstalledVersion('1.0');
        $rel = $plugin->getId() ? $em->getRepository(AccessUrlRelPlugin::class)->findOneBy(['plugin' => $plugin, 'url' => $this->getAccessUrl()]) : null;
        if (null === $rel) {
            $rel = (new AccessUrlRelPlugin())->setUrl($this->getAccessUrl());
            $plugin->addConfigurationsInUrl($rel);
        }
        $rel->setActive($active)->setConfiguration($configuration);
        $em->persist($plugin);
        $em->persist($rel);
        $em->flush();

        // The plugin keeps its settings in a static instance: start from the stored ones.
        SlackPlugin::create()->get_settings(true);

        $realClient = '' !== $mockUrl ? HttpClient::create() : null;
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($realClient): MockResponse {
            $body = (string) ($options['body'] ?? '');
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => '' !== $body ? json_decode($body, true) : null];

            if (null !== $realClient) {
                $headers = [];
                foreach ($options['normalized_headers'] ?? [] as $lines) {
                    foreach ($lines as $line) {
                        $headers[] = $line;
                    }
                }
                $response = $realClient->request($method, $url, ['headers' => $headers, 'body' => $body]);

                return new MockResponse($response->getContent(false), ['http_code' => $response->getStatusCode()]);
            }

            return match (true) {
                str_contains($url, 'users.lookupByEmail') => new MockResponse(str_contains($url, 'example.com')
                    ? '{"ok":true,"user":{"id":"U1"}}'
                    : '{"ok":false,"error":"users_not_found"}'),
                str_contains($url, 'conversations.open') => new MockResponse('{"ok":true,"channel":{"id":"D1"}}'),
                str_contains($url, '/webhook') || str_contains($url, 'hooks.slack.com') => new MockResponse('ok'),
                default => new MockResponse('{"ok":true}'),
            };
        });

        return new SlackEventSubscriber($http, new NullLogger(), self::getContainer()->get(CourseSettingsPluginStore::class));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function context(array $data): array
    {
        return $data + ['course' => $this->course, 'session' => null, 'group' => null];
    }

    /**
     * @return array{method: string, url: string, body: mixed}
     */
    private function singleRequest(string $pathEnd): array
    {
        self::assertCount(1, $this->requests);
        $url = $this->requests[0]['url'];
        self::assertTrue(str_ends_with((string) parse_url($url, PHP_URL_PATH), $pathEnd) || ('/webhook' === $pathEnd && str_contains($url, 'hooks.slack.com')), $url);

        return $this->requests[0];
    }
}
