<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State\Forum;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumNotification;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * forum.share_forums_in_sessions: a learning path of the base course used in a session links to
 * threads of the base course, which a session must then show. Learners of the session read them
 * with the posts of the base course and reply to them, but their replies are the session's own:
 * the base course and the other sessions never see them, and their subscribers are not notified.
 * Those threads and posts stay managed from the base course only, so a session coach cannot edit
 * or hide what the base course wrote.
 */
final class ForumSessionSharingTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testWithoutTheSettingABaseCourseThreadStaysOutOfTheSessions(): void
    {
        $ctx = $this->bootstrapScenario('off');
        $this->setSharing('false');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['admin']));

        $this->assertSame(['Session one thread off'], $this->getThreadTitles($client, $ctx, $ctx['sessionOne']));
        $client->request('GET', $this->postsUrl($ctx, $ctx['baseThread'], $ctx['sessionOne']));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testASessionShowsTheBaseCourseThreadsWithTheirBaseCoursePosts(): void
    {
        $ctx = $this->bootstrapScenario('list');
        $this->setSharing('true');
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['admin']));

        $this->assertSame(['Base thread list', 'Session one thread list'], $this->getThreadTitles($client, $ctx, $ctx['sessionOne']));
        $this->assertSame(['Base thread list'], $this->getThreadTitles($client, $ctx, null), 'The base course still only shows its own threads.');

        $this->assertSame(['Base post list'], $this->getPostTitles($client, $ctx, $ctx['sessionOne']));
    }

    public function testAReplyFromASessionIsOnlySeenInThatSession(): void
    {
        $ctx = $this->bootstrapScenario('reply');
        $this->setSharing('true');
        $learnerClient = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['learner']));

        $learnerClient->request('POST', '/api/forum_posts/reply'.$this->context($ctx, $ctx['sessionOne']), ['json' => [
            'forumId' => $ctx['forum']->getIid(),
            'threadId' => $ctx['baseThread']->getIid(),
            'title' => 'Session one reply',
            'text' => '<p>Session one reply</p>',
        ]]);
        $this->assertResponseStatusCodeSame(201);

        $adminClient = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['admin']));
        $this->assertSame(['Base post reply', 'Session one reply'], $this->getPostTitles($adminClient, $ctx, $ctx['sessionOne']));
        $this->assertSame(['Base post reply'], $this->getPostTitles($adminClient, $ctx, null), 'The base course does not see the replies of a session.');
        $this->assertSame(['Base post reply'], $this->getPostTitles($adminClient, $ctx, $ctx['sessionTwo']), 'Another session does not see them either.');

        $threads = $this->getThreads($adminClient, $ctx, null);
        $this->assertSame(0, $threads[0]['threadReplies'], 'The base course does not count the replies of a session.');
        $this->assertSame('Base post reply', $threads[0]['lastPostTitle'], 'Nor shows one as its last post.');
    }

    public function testTheSubscribersOutsideTheSessionAreNotNotifiedOfASessionReply(): void
    {
        $ctx = $this->bootstrapScenario('notify');
        $this->setSharing('true');
        $em = $this->getEntityManager();
        foreach ([$ctx['baseSubscriber'], $ctx['sessionSubscriber']] as $subscriber) {
            $em->persist(
                (new CForumNotification())
                    ->setCId((int) $ctx['course']->getId())
                    ->setThreadId((int) $ctx['baseThread']->getIid())
                    ->setUserId((int) $subscriber->getId())
            );
        }
        $em->flush();

        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['learner']));
        $client->request('POST', '/api/forum_posts/reply'.$this->context($ctx, $ctx['sessionOne']), ['json' => [
            'forumId' => $ctx['forum']->getIid(),
            'threadId' => $ctx['baseThread']->getIid(),
            'title' => 'Session reply to notify',
            'text' => '<p>Session reply to notify</p>',
        ]]);
        $this->assertResponseStatusCodeSame(201);

        $this->assertSame(0, $this->countReceivedMessages($ctx['baseSubscriber']), 'A base course subscriber cannot read the reply.');
        $this->assertSame(1, $this->countReceivedMessages($ctx['sessionSubscriber']));
    }

    public function testTheBaseCourseThreadAndPostsAreOnlyManagedFromTheBaseCourse(): void
    {
        $ctx = $this->bootstrapScenario('manage');
        $this->setSharing('true');
        $sessionPost = $this->createPost($ctx, 'Session post manage', $ctx['sessionOne']);
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['admin']));
        $options = ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'body' => '{}'];
        $fromSession = $this->context($ctx, $ctx['sessionOne']);

        $response = $client->request('GET', $this->postsUrl($ctx, $ctx['baseThread'], $ctx['sessionOne']))->toArray();
        $this->assertFalse($response['canManageThread']);
        $canModerate = array_column($response['posts'], 'canToggleVisibility', 'title');
        $canEdit = array_column($response['posts'], 'canEdit', 'title');
        $this->assertFalse($canModerate['Base post manage']);
        $this->assertFalse($canEdit['Base post manage'], 'Not even by its author.');
        $this->assertTrue($canModerate['Session post manage']);
        $this->assertTrue($canEdit['Session post manage']);

        $client->request('PATCH', '/api/forum_threads/'.$ctx['baseThread']->getIid().'/toggle-sticky'.$fromSession, $options);
        $this->assertResponseStatusCodeSame(404);

        $client->request('PATCH', '/api/forum_posts/'.$ctx['basePost']->getIid().'/toggle-visibility'.$fromSession, $options);
        $this->assertResponseStatusCodeSame(404);

        $client->request('PATCH', '/api/forum_posts/'.$sessionPost->getIid().'/toggle-visibility'.$fromSession, $options);
        $this->assertResponseIsSuccessful();

        $client->request('PATCH', '/api/forum_threads/'.$ctx['baseThread']->getIid().'/toggle-sticky'.$this->context($ctx, null), $options);
        $this->assertResponseIsSuccessful();
    }

    /**
     * A hidden post of the base course is hidden from the session coach too: they cannot manage it.
     */
    public function testAHiddenBaseCoursePostIsNotShownInTheSession(): void
    {
        $ctx = $this->bootstrapScenario('hidden');
        $this->setSharing('true');
        $this->createPost($ctx, 'Hidden base post hidden', null, false);
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['admin']));

        $this->assertSame(['Base post hidden'], $this->getPostTitles($client, $ctx, $ctx['sessionOne']));
        $this->assertSame(['Base post hidden', 'Hidden base post hidden'], $this->getPostTitles($client, $ctx, null));
    }

    private function setSharing(string $value): void
    {
        $settingsManager = self::getContainer()->get(SettingsManager::class);
        $settingsManager->updateSetting('forum.share_forums_in_sessions', $value);
        // The replies of the tests are short, whatever minimum the platform asks for.
        $settingsManager->updateSetting('forum.first_reply_min_words', '0');
        $settingsManager->updateSetting('forum.subsequent_reply_min_words', '0');
        // Otherwise the subscribers are only notified of the opening post.
        $settingsManager->updateSetting('forum.show_thread_replies_after_participation', 'false');
    }

    private function context(array $ctx, ?Session $session): string
    {
        return '?cid='.$ctx['course']->getId().(null === $session ? '' : '&sid='.$session->getId());
    }

    private function postsUrl(array $ctx, CForumThread $thread, ?Session $session): string
    {
        return '/api/forum_threads/'.$thread->getIid().'/posts'.$this->context($ctx, $session).'&forumId='.$ctx['forum']->getIid();
    }

    /**
     * @return string[] the posts of the base thread, oldest first
     */
    private function getPostTitles(Client $client, array $ctx, ?Session $session): array
    {
        $response = $client->request('GET', $this->postsUrl($ctx, $ctx['baseThread'], $session));
        $this->assertResponseIsSuccessful();
        $titles = array_column($response->toArray()['posts'], 'title');
        sort($titles);

        return $titles;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getThreads(Client $client, array $ctx, ?Session $session): array
    {
        $url = '/api/forum_threads'.$this->context($ctx, $session).'&forum=/api/forums/'.$ctx['forum']->getIid();
        $response = $client->request('GET', $url, ['headers' => ['Accept' => 'application/ld+json']]);
        $this->assertResponseIsSuccessful();
        $data = $response->toArray();

        return $data['hydra:member'] ?? $data['member'] ?? [];
    }

    /**
     * @return string[]
     */
    private function getThreadTitles(Client $client, array $ctx, ?Session $session): array
    {
        $titles = array_map(static fn (array $thread): string => (string) $thread['title'], $this->getThreads($client, $ctx, $session));
        sort($titles);

        return $titles;
    }

    private function countReceivedMessages(User $user): int
    {
        return \count($this->getEntityManager()->getRepository(MessageRelUser::class)->findBy(['receiver' => $user->getId()]));
    }

    private function createPost(array $ctx, string $title, ?Session $session, bool $visible = true): CForumPost
    {
        $em = $this->getEntityManager();
        $admin = $em->getReference(User::class, $ctx['admin']->getId());
        $thread = $em->getReference(CForumThread::class, $ctx['baseThread']->getIid());
        $post = (new CForumPost())
            ->setTitle($title)
            ->setPostText($title)
            ->setThread($thread)
            ->setForum($em->getReference(CForum::class, $ctx['forum']->getIid()))
            ->setUser($admin)
            ->setCreator($admin)
            ->setPostDate(new DateTime())
            ->setVisible($visible)
            ->setStatus(CForumPost::STATUS_VALIDATED)
            ->setParent($thread)
            ->addCourseLink(
                $em->getReference(Course::class, $ctx['course']->getId()),
                null === $session ? null : $em->getReference(Session::class, $session->getId()),
            )
        ;
        $em->persist($post);
        $em->flush();

        return $post;
    }

    /**
     * A course with two sessions, a forum of the base course, a thread of the base course with
     * one post and a thread in each session. The learner and a subscriber are in session one; the
     * other subscriber is only in the base course.
     *
     * @return array<string, mixed>
     */
    private function bootstrapScenario(string $suffix): array
    {
        $sessionRepo = self::getContainer()->get(SessionRepository::class);
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $em = $this->getEntityManager();

        $admin = $this->createUser('forum_share_admin_'.$suffix, '', '', 'ROLE_ADMIN');
        $learner = $this->createUser('forum_share_learner_'.$suffix);
        $baseSubscriber = $this->createUser('forum_share_base_'.$suffix);
        $sessionSubscriber = $this->createUser('forum_share_session_'.$suffix);
        $course = $this->createCourse('Forum Sharing Course '.$suffix);
        $course->addUserAsStudent($baseSubscriber);
        $courseRepo->update($course);

        $sessionOne = $this->createSession('Forum Sharing Session One '.$suffix);
        $sessionTwo = $this->createSession('Forum Sharing Session Two '.$suffix);
        $sessionOne->addCourse($course);
        $sessionTwo->addCourse($course);
        $sessionRepo->update($sessionOne);
        $sessionRepo->update($sessionTwo);
        $sessionRepo->addUserInCourse(Session::STUDENT, $learner, $course, $sessionOne);
        $sessionRepo->addUserInCourse(Session::STUDENT, $sessionSubscriber, $course, $sessionOne);

        $forum = (new CForum())
            ->setTitle('Forum Sharing '.$suffix)
            ->setParent($course)
            ->setCreator($admin)
            ->addCourseLink($course)
        ;
        $em->persist($forum);
        $em->flush();

        $ctx = [
            'admin' => $admin,
            'learner' => $learner,
            'baseSubscriber' => $baseSubscriber,
            'sessionSubscriber' => $sessionSubscriber,
            'course' => $course,
            'sessionOne' => $sessionOne,
            'sessionTwo' => $sessionTwo,
            'forum' => $forum,
            'baseThread' => $this->createThread($forum, $course, null, 'Base thread '.$suffix, $admin),
        ];
        $this->createThread($forum, $course, $sessionOne, 'Session one thread '.$suffix, $admin);
        $this->createThread($forum, $course, $sessionTwo, 'Session two thread '.$suffix, $admin);
        $ctx['basePost'] = $this->createPost($ctx, 'Base post '.$suffix, null);

        return $ctx;
    }

    private function createThread(CForum $forum, Course $course, ?Session $session, string $title, User $creator): CForumThread
    {
        $em = $this->getEntityManager();

        $thread = (new CForumThread())
            ->setTitle($title)
            ->setThreadDate(new DateTime())
            ->setForum($forum)
            ->setUser($creator)
            ->setParent($course)
            ->setCreator($creator)
            ->addCourseLink($course, $session)
        ;
        $em->persist($thread);
        $em->flush();

        return $thread;
    }
}
