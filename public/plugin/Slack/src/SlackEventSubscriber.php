<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookResult;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Event\AnnouncementCreatedEvent;
use Chamilo\CoreBundle\Event\AssignmentCreatedEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\ForumPostPublishedEvent;
use Chamilo\CoreBundle\Event\GradebookResultsSavedEvent;
use Chamilo\CoreBundle\State\CourseSettings\CourseSettingsPluginStore;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\PluginBundle\Slack\SlackClient;
use Chamilo\PluginBundle\Slack\SlackLinks;
use Chamilo\PluginBundle\Slack\SlackMessageBuilder;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Turns Chamilo events into Slack messages.
 *
 * Messages are queued and only sent once the response has gone to the browser (kernel.terminate),
 * so Slack's latency or an outage never slows down or breaks the teacher's or learner's action.
 * Only content visible to the whole course goes to the channel; grades only go to the learner.
 */
class SlackEventSubscriber implements EventSubscriberInterface
{
    /**
     * @var array<int, Closure(SlackClient): void>
     */
    private array $queue = [];

    private bool $shutdownRegistered = false;

    private ?SlackClient $client = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        // Optional on purpose: plugin subscribers are registered by a compiler pass and the prod container is
        // not rebuilt when plugin files change. After an upgrade the old container still builds this class
        // with two arguments, in every console command, including the cache:clear that would rebuild it.
        // Without the store, courses simply use the platform channel until the cache is rebuilt.
        private readonly ?CourseSettingsPluginStore $courseSettings = null,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            Events::ANNOUNCEMENT_CREATED => 'onAnnouncementCreated',
            Events::ASSIGNMENT_CREATED => 'onAssignmentCreated',
            Events::FORUM_POST_PUBLISHED => 'onForumPostPublished',
            Events::GRADEBOOK_RESULTS_SAVED => 'onGradebookResultsSaved',
            KernelEvents::TERMINATE => 'flush',
            ConsoleEvents::TERMINATE => 'flush',
        ];
    }

    public function onAnnouncementCreated(AnnouncementCreatedEvent $event): void
    {
        $announcement = $event->getAnnouncement();
        $course = $event->getCourse();
        // Announcements for some users or a group, or scheduled for later, must not reach a shared channel now.
        if (null === $announcement
            || !$course instanceof Course
            || !$course->isActive()
            || null !== $event->getGroup()
            || $event->isScheduled()
            || ['everyone'] !== $event->getRecipients()
            || !$this->isChannelEventEnabled(SlackPlugin::SETTING_NOTIFY_ANNOUNCEMENTS, $course)
        ) {
            return;
        }

        $plugin = SlackPlugin::create();
        $message = SlackMessageBuilder::build(
            sprintf($plugin->get_lang('NewAnnouncement'), $this->courseLabel($course, $event->getSession())),
            $announcement->getTitle(),
            SlackLinks::announcements($course, $event->getSession()),
            $plugin->get_lang('Open'),
            (string) $announcement->getContent(),
        );

        $channel = $this->courseChannel($course);
        $this->enqueue(static fn (SlackClient $client) => $client->postToChannel($message, $channel));
    }

    public function onAssignmentCreated(AssignmentCreatedEvent $event): void
    {
        $assignment = $event->getAssignment();
        $course = $event->getCourse();
        if (null === $assignment
            || !$course instanceof Course
            || !$course->isActive()
            || null !== $event->getGroup()
            || 0 !== $assignment->getGroupCategoryWorkId()
            || !$this->isPublishedToWholeCourse($assignment, $course, $event->getSession())
            || !$this->isChannelEventEnabled(SlackPlugin::SETTING_NOTIFY_ASSIGNMENTS, $course)
        ) {
            return;
        }

        $plugin = SlackPlugin::create();
        $deadline = $assignment->getAssignment()?->getExpiresOn() ?? $assignment->getAssignment()?->getEndsOn();
        $message = SlackMessageBuilder::build(
            sprintf($plugin->get_lang('NewAssignment'), $this->courseLabel($course, $event->getSession())),
            $assignment->getTitle(),
            SlackLinks::assignment((int) $assignment->getIid(), $course, $event->getSession()),
            $plugin->get_lang('Open'),
            (string) $assignment->getDescription(),
            null !== $deadline
                ? sprintf($plugin->get_lang('DueOn'), $plugin->formatDate($deadline))
                : $plugin->get_lang('NoDeadline'),
        );

        $channel = $this->courseChannel($course);
        $this->enqueue(static fn (SlackClient $client) => $client->postToChannel($message, $channel));
    }

    public function onForumPostPublished(ForumPostPublishedEvent $event): void
    {
        $post = $event->getPost();
        $course = $event->getCourse();
        $forum = $post?->getForum();
        $thread = $post?->getThread();
        if (null === $post
            || null === $forum
            || null === $thread
            || !$course instanceof Course
            || !$course->isActive()
            || null !== $event->getGroup()
            // A group forum is linked to its course only: the group is in the forum itself.
            || (int) $forum->getForumOfGroup() > 0
            || !$this->isPublishedToWholeCourse($forum, $course, $event->getSession())
            || $this->postIsHiddenFromTheCourse($post, $course, $event->getSession())
            || !$this->isChannelEventEnabled(SlackPlugin::SETTING_NOTIFY_FORUM_POSTS, $course)
        ) {
            return;
        }

        $plugin = SlackPlugin::create();
        $message = SlackMessageBuilder::build(
            sprintf(
                $plugin->get_lang($event->isNewThread() ? 'NewForumThread' : 'NewForumReply'),
                $this->courseLabel($course, $event->getSession())
            ),
            $thread->getTitle(),
            SlackLinks::forumThread((int) $forum->getIid(), (int) $thread->getIid(), $course, $event->getSession()),
            $plugin->get_lang('Open'),
            (string) $post->getPostText(),
            sprintf($plugin->get_lang('PostedBy'), $post->getUser()->getFullName()),
        );

        $channel = $this->courseChannel($course);
        $this->enqueue(static fn (SlackClient $client) => $client->postToChannel($message, $channel));
    }

    public function onGradebookResultsSaved(GradebookResultsSavedEvent $event): void
    {
        $evaluation = $event->getEvaluation();
        $course = $event->getCourse();
        $plugin = SlackPlugin::create();
        // Scores are personal: only ever a direct message, and only once learners can see the evaluation.
        if (null === $evaluation
            || !$course instanceof Course
            || 1 !== (int) $evaluation->getVisible()
            || !$plugin->isEnabled()
            || !$plugin->isTrue(SlackPlugin::SETTING_NOTIFY_GRADES)
            || !$plugin->canSendDirectMessages()
        ) {
            return;
        }

        $heading = sprintf($plugin->get_lang('NewGrade'), $this->courseLabel($course, $event->getSession()));
        $url = SlackLinks::course($course, $event->getSession());
        foreach ($event->getResults() as $result) {
            if (!$result instanceof GradebookResult || null === $result->getScore()) {
                continue;
            }

            $user = $result->getUser();
            if (!$user->isActive()) {
                continue;
            }

            $score = api_number_format((string) $result->getScore(), 2).' / '.api_number_format((string) $evaluation->getMax(), 2);
            $message = SlackMessageBuilder::build(
                $heading,
                sprintf($plugin->get_lang('GradeDetails'), (string) $evaluation->getTitle(), $score),
                $url,
                $plugin->get_lang('OpenCourse'),
            );
            $email = $user->getEmail();

            $this->enqueue(static fn (SlackClient $client) => $client->postToUserByEmail($email, $message));
        }
    }

    /**
     * Sends everything queued. Runs after the response was sent; a no-op when the queue is empty.
     */
    public function flush(): void
    {
        if ([] === $this->queue) {
            return;
        }

        $queue = $this->queue;
        $this->queue = [];
        $client = $this->getClient();

        foreach ($queue as $send) {
            $send($client);
        }
    }

    private function enqueue(Closure $send): void
    {
        $this->queue[] = $send;

        // Legacy pages never fire kernel.terminate: send at the end of the script instead.
        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function([$this, 'flush']);
        }
    }

    private function isChannelEventEnabled(string $setting, Course $course): bool
    {
        $plugin = SlackPlugin::create();

        return $plugin->isEnabled()
            && $plugin->isTrue($setting)
            && $plugin->canPostToChannel($this->courseChannel($course));
    }

    /**
     * The channel set on the course, or an empty string to use the platform one.
     */
    private function courseChannel(Course $course): string
    {
        if (null === $this->courseSettings) {
            return '';
        }

        return trim((string) $this->courseSettings->get($course, SlackPlugin::COURSE_SETTING_CHANNEL));
    }

    /**
     * A resource link for this course and session that every member can open:
     * published, not a group, not a class, not one learner.
     * A session with no link of its own still sees the base course publication.
     */
    private function isPublishedToWholeCourse(AbstractResource $resource, Course $course, ?Session $session): bool
    {
        $node = $resource->getResourceNode();
        if (!$node instanceof ResourceNode) {
            return false;
        }

        $sessionId = $session?->getId();
        $hasLinkInThisSession = false;
        foreach ($node->getResourceLinks() as $link) {
            if (!$link instanceof ResourceLink || !$this->linkBelongsToCourse($link, $course)) {
                continue;
            }
            if ($link->getSession()?->getId() === $sessionId) {
                $hasLinkInThisSession = true;
                if ($this->isWholeCourseLink($link) && $link->isPublished()) {
                    return true;
                }
            }
        }

        if (null === $session || $hasLinkInThisSession) {
            return false;
        }

        foreach ($node->getResourceLinks() as $link) {
            if ($link instanceof ResourceLink
                && $this->linkBelongsToCourse($link, $course)
                && null === $link->getSession()
                && $this->isWholeCourseLink($link)
                && $link->isPublished()
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Posts created in a group carry their own link. Approving one from the course page
     * leaves the event's group empty, so the post link is what decides.
     */
    private function postIsHiddenFromTheCourse(CForumPost $post, Course $course, ?Session $session): bool
    {
        $node = $post->getResourceNode();
        if (!$node instanceof ResourceNode || 0 === $node->getResourceLinks()->count()) {
            return false;
        }

        return !$this->isPublishedToWholeCourse($post, $course, $session);
    }

    private function linkBelongsToCourse(ResourceLink $link, Course $course): bool
    {
        return null === $link->getDeletedAt()
            && (int) $link->getCourse()?->getId() === (int) $course->getId();
    }

    private function isWholeCourseLink(ResourceLink $link): bool
    {
        return null === $link->getGroup() && null === $link->getUser() && null === $link->getUserGroup();
    }

    private function courseLabel(Course $course, ?Session $session): string
    {
        return null === $session ? $course->getTitle() : $course->getTitle().' ('.$session->getTitle().')';
    }

    private function getClient(): SlackClient
    {
        return $this->client ??= SlackPlugin::create()->createClient($this->httpClient, $this->logger);
    }
}
