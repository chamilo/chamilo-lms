<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\CourseGroup\CourseGroupWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumNotification;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Repository\CForumAttachmentRepository;
use Chamilo\CourseBundle\Repository\CGroupRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

use const PHP_URL_PATH;

/**
 * A forum post, its thread and its files are reached in many ways: with the course and the session in the URL or
 * without them, from the course of the request or from another one, and through the generic lists of resources.
 * Every way must follow the group of the forum, the approval of the post and the visibility of its containers.
 */
final class ForumAccessContextApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testTeacherOfAnotherCourseIsAnOutsider(): void
    {
        $c = $this->build(Course::OPEN_WORLD, group: true);
        $other = $this->createCourse('Other '.uniqid());
        $visitor = $this->user('visitor', 'ROLE_TEACHER');
        $other->setVisibility(Course::REGISTERED);
        $other->addUserAsTeacher($visitor);
        self::getContainer()->get(CourseRepository::class)->update($other);

        $url = '/api/forum_attachments/'.$c['attachment'];
        self::assertSame(
            ['own course' => 403, 'forum course' => 403, 'other cid' => 403, 'other cid, download' => 403],
            [
                'own course' => $this->http($visitor, $url),
                'forum course' => $this->http($visitor, $url.'?cid='.$c['course']),
                'other cid' => $this->http($visitor, $url.'?cid='.$other->getId()),
                'other cid, download' => $this->http($visitor, $c['download'].'?cid='.$other->getId()),
            ]
        );
    }

    #[DataProvider('coachCases')]
    public function testCoachOpensFilesWithoutTheCourseInTheUrl(bool $group, bool $pending): void
    {
        $c = $this->build(Course::REGISTERED, group: $group, inSession: true, pending: $pending);
        $url = '/api/forum_attachments/'.$c['attachment'];
        self::assertSame(
            ['with cid, sid' => 200, 'api' => 200, 'download' => 200],
            [
                'with cid, sid' => $this->http($c['coach'], $url.'?cid='.$c['course'].'&sid='.$c['session']),
                'api' => $this->http($c['coach'], $url),
                'download' => $this->http($c['coach'], $c['download']),
            ]
        );
    }

    public static function coachCases(): iterable
    {
        yield 'pending post' => [false, true];

        yield 'group forum' => [true, false];
    }

    #[DataProvider('openVisibilities')]
    public function testCoachReadsGroupForumsWhateverTheCourseVisibility(int $visibility): void
    {
        $c = $this->build($visibility, group: true, inSession: true);
        $query = '?cid='.$c['course'].'&sid='.$c['session'];
        $list = $this->body($c['coach'], '/api/forums'.$query.'&resourceNode_parent='.$c['courseNode']);
        self::assertSame(
            ['forum' => 200, 'listed' => true, 'outsider' => 403],
            [
                'forum' => $this->http($c['coach'], '/api/forums/'.$c['forum'].$query),
                'listed' => str_contains($list, 'ContextForum'),
                'outsider' => $this->http($c['outsider'], '/api/forums/'.$c['forum'].$query),
            ]
        );
    }

    public static function openVisibilities(): iterable
    {
        yield 'registered (control)' => [Course::REGISTERED];

        yield 'platform' => [Course::OPEN_PLATFORM];

        yield 'world' => [Course::OPEN_WORLD];
    }

    public function testFilesOfAForumHiddenInTheSessionStayClosedWithoutTheCourseInTheUrl(): void
    {
        $c = $this->build(Course::REGISTERED, inSession: true);
        $this->hideForumInSession($c);
        $url = '/api/forum_attachments/'.$c['attachment'];
        self::assertSame(
            ['with cid, sid' => 403, 'api' => 403, 'download' => 403],
            [
                'with cid, sid' => $this->http($c['outsider'], $url.'?cid='.$c['course'].'&sid='.$c['session']),
                'api' => $this->http($c['outsider'], $url),
                'download' => $this->http($c['outsider'], $c['download']),
            ]
        );
    }

    public function testEditingAGroupForumFromTheGeneralToolKeepsItsGroup(): void
    {
        $c = $this->build(Course::REGISTERED, group: true);
        $posts = '/api/forum_threads/'.$c['thread'].'/posts?cid='.$c['course'];
        $before = $this->http($c['outsider'], $posts);
        // The payload of ForumList.vue without a gid: currentGroupId is 0.
        $update = $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($c['teacher'])))->request(
            'PATCH',
            '/api/forums/'.$c['forum'].'/update?cid='.$c['course'],
            [
                'headers' => ['Content-Type' => 'application/merge-patch+json'],
                'json' => ['title' => 'ContextForum edited', 'groupForum' => 0, 'groupVisibility' => 'private', 'categoryId' => $c['category']],
            ]
        )->getStatusCode();
        $this->getEntityManager()->clear();
        self::assertSame(
            ['before' => 403, 'update' => 200, 'group kept' => (string) $c['group'], 'after' => 403],
            [
                'before' => $before,
                'update' => $update,
                'group kept' => $this->getEntityManager()->find(CForum::class, $c['forum'])->getForumOfGroup(),
                'after' => $this->http($c['outsider'], $posts),
            ]
        );
    }

    public function testPostsOfADeletedGroupStayClosed(): void
    {
        $c = $this->build(Course::REGISTERED, group: true);
        $urls = ['post' => '/api/forum_posts/'.$c['post'].'?cid='.$c['course'], 'attachment' => '/api/forum_attachments/'.$c['attachment'].'?cid='.$c['course']];
        $before = array_map(fn (string $url): int => $this->http($c['outsider'], $url), $urls);
        $em = $this->getEntityManager();
        self::getContainer()->get(CourseGroupWriter::class)->deleteGroup($em->find(CGroup::class, $c['group']));
        $em->clear();
        $after = array_map(fn (string $url): bool => 200 === $this->http($c['outsider'], $url), $urls);
        self::assertSame(
            [['post' => 403, 'attachment' => 403], ['post' => false, 'attachment' => false]],
            [$before, $after]
        );
    }

    public function testForumOfAHiddenGroupIsClosedWithoutTheGroupInTheUrl(): void
    {
        $c = $this->build(Course::REGISTERED, group: true, forumState: CGroup::TOOL_PUBLIC);
        $em = $this->getEntityManager();
        $em->find(CGroup::class, $c['group'])->setStatus(false);
        $em->flush();
        $url = '/api/forum_threads/'.$c['thread'].'/posts?cid='.$c['course'];
        self::assertSame(
            ['with gid' => 403, 'without gid' => 403, 'member, with gid' => 403, 'member, without gid' => 403],
            [
                'with gid' => $this->http($c['outsider'], $url.'&gid='.$c['group']),
                'without gid' => $this->http($c['outsider'], $url),
                'member, with gid' => $this->http($c['member'], $url.'&gid='.$c['group']),
                'member, without gid' => $this->http($c['member'], $url),
            ]
        );
    }

    public function testGenericListsKeepApprovedPosts(): void
    {
        $c = $this->build(Course::REGISTERED);
        $nodes = json_decode($this->body($c['outsider'], '/api/resource_nodes?title=ContextPost'), true);
        self::assertContains('ContextPost', array_column($nodes['hydra:member'], 'title'));
        self::assertStringContainsString('context-secret', $this->body($c['outsider'], '/api/resource_files'));
    }

    /**
     * The coach is not a teacher of the base course, so the link of the page has to carry the session.
     */
    public function testCoachOpensTheFilesOfTheBaseCourseFromTheThreadPage(): void
    {
        $c = $this->build(Course::REGISTERED, group: true, inSession: true, baseThread: true);
        self::getContainer()->get(SettingsManager::class)->updateSetting('forum.share_forums_in_sessions', 'true');
        $page = json_decode($this->body($c['coach'], '/api/forum_threads/'.$c['thread'].'/posts?cid='.$c['course'].'&sid='.$c['session']), true);
        $url = $page['posts'][0]['attachments'][0]['downloadUrl'];
        self::assertStringContainsString('sid='.$c['session'], $url);
        self::assertSame(200, $this->http($c['coach'], $url));
        self::assertSame(403, $this->http($c['outsider'], $url));
    }

    #[DataProvider('genericLists')]
    public function testGenericListsLeaveOutClosedPosts(bool $group, bool $pending): void
    {
        $c = $this->build(Course::REGISTERED, group: $group, pending: $pending);
        $nodes = json_decode($this->body($c['outsider'], '/api/resource_nodes?title=ContextPost'), true);
        $files = $this->body($c['outsider'], '/api/resource_files');
        self::assertSame(
            ['nodes' => false, 'files' => false],
            ['nodes' => \in_array('ContextPost', array_column($nodes['hydra:member'], 'title'), true), 'files' => str_contains($files, 'context-secret')]
        );
    }

    public static function genericLists(): iterable
    {
        yield 'group forum' => [true, false];

        yield 'pending post' => [false, true];
    }

    public function testSubscribersOutsideTheGroupAreNotNotified(): void
    {
        $c = $this->build(Course::REGISTERED, group: true);
        $em = $this->getEntityManager();
        $em->persist((new CForumNotification())->setCId($c['course'])->setUserId($c['outsider'])->setForumId($c['forum']));
        $em->flush();
        $status = $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($c['member'])))->request(
            'POST',
            '/api/forum_posts/reply?cid='.$c['course'],
            ['json' => ['forumId' => $c['forum'], 'threadId' => $c['thread'], 'title' => 'Reply', 'text' => 'SECRETREPLY']]
        )->getStatusCode();
        $received = $this->getEntityManager()->createQuery(
            'SELECT COUNT(m.id) FROM '.Message::class.' m JOIN m.receivers r WHERE r.receiver = :user AND m.content LIKE :text'
        )->setParameters(['user' => $c['outsider'], 'text' => '%SECRETREPLY%'])->getSingleScalarResult();
        self::assertSame(['reply' => 201, 'received' => 0], ['reply' => $status, 'received' => (int) $received]);
    }

    /**
     * The client chooses the Host header, and the link of the message is read by other people.
     */
    public function testNotificationLinkIgnoresTheHostOfTheAuthor(): void
    {
        $c = $this->build(Course::REGISTERED);
        $em = $this->getEntityManager();
        $em->getRepository(AccessUrl::class)->findOneBy([], ['id' => 'ASC'])->setUrl('https://platform.example.org/');
        $em->persist((new CForumNotification())->setCId($c['course'])->setUserId($c['outsider'])->setForumId($c['forum']));
        $em->flush();
        $status = $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($c['member'])))->request(
            'POST',
            '/api/forum_posts/reply?cid='.$c['course'],
            [
                'headers' => ['Host' => 'attacker.example'],
                'json' => ['forumId' => $c['forum'], 'threadId' => $c['thread'], 'title' => 'Reply', 'text' => 'LINKEDREPLY'],
            ]
        )->getStatusCode();
        $content = (string) $this->getEntityManager()->createQuery(
            'SELECT m.content FROM '.Message::class.' m JOIN m.receivers r WHERE r.receiver = :user AND m.content LIKE :text'
        )->setParameters(['user' => $c['outsider'], 'text' => '%LINKEDREPLY%'])->getSingleScalarResult();

        self::assertSame(201, $status);
        self::assertStringContainsString('href="https://platform.example.org/resources/forum/', $content);
        self::assertStringNotContainsString('attacker.example', $content);
    }

    public function testOnlyTeachersCreateStickyThreads(): void
    {
        $c = $this->build(Course::REGISTERED);
        $this->configureForum($c, static fn (CForum $forum) => $forum->setAllowNewThreads(1));
        $sticky = [];
        foreach (['member', 'teacher'] as $who) {
            $id = $this->createThreadAs($c, $c[$who], 201)['threadId'];
            $sticky[$who] = $this->getEntityManager()->find(CForumThread::class, $id)->getThreadSticky();
        }
        self::assertSame(['member' => false, 'teacher' => true], $sticky);
    }

    public function testLearnersCannotCreateThreadsInAHiddenCategory(): void
    {
        $c = $this->build(Course::REGISTERED);
        $this->configureForum($c, static fn (CForum $forum) => $forum->setAllowNewThreads(1));
        $this->draft(CForumCategory::class, $c['category']);
        $this->createThreadAs($c, $c['member'], 403);
        $this->createThreadAs($c, $c['teacher'], 201);
    }

    public function testLearnersCannotChangeTheirPostsOnceTheForumIsClosed(): void
    {
        $c = $this->build(Course::REGISTERED);
        $this->configureForum($c, static fn (CForum $forum) => $forum->setAllowEdit(1));
        $open = $this->editPost($c, $c['member'], 'edited while open');
        $this->configureForum($c, static fn (CForum $forum) => $forum->setEndTime(new DateTime('-1 day')));
        self::assertSame(
            ['open' => 200, 'closed' => 403, 'closed, teacher' => 200, 'file' => 403],
            [
                'open' => $open,
                'closed' => $this->editPost($c, $c['member'], 'edited once closed'),
                'closed, teacher' => $this->editPost($c, $c['teacher'], 'fixed by the teacher'),
                'file' => $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($c['member'])))
                    ->request('DELETE', '/api/forum_attachments/'.$c['attachment'].'?cid='.$c['course'])->getStatusCode(),
            ]
        );
    }

    public function testEditedPostOfAModeratedForumWaitsForApprovalAgain(): void
    {
        $c = $this->build(Course::REGISTERED);
        $this->configureForum($c, static fn (CForum $forum) => $forum->setAllowEdit(1)->setModerated(true));
        $status = fn (): ?int => $this->getEntityManager()->find(CForumPost::class, $c['post'])->getStatus();

        self::assertSame(200, $this->editPost($c, $c['teacher'], 'fixed by the teacher'));
        self::assertSame(CForumPost::STATUS_VALIDATED, $status());
        self::assertSame(200, $this->editPost($c, $c['member'], 'replaced by the learner'));
        self::assertSame(CForumPost::STATUS_WAITING_MODERATION, $status());
        self::assertSame(403, $this->http($c['outsider'], '/api/forum_posts/'.$c['post'].'?cid='.$c['course']));
    }

    public function testSubscribersWhoLeftTheCourseAreNotNotified(): void
    {
        $c = $this->build(Course::REGISTERED);
        $em = $this->getEntityManager();
        $former = $this->user('former');
        $formerId = (int) $former->getId();
        foreach ([$formerId, $c['outsider']] as $userId) {
            $em->persist((new CForumNotification())->setCId($c['course'])->setUserId($userId)->setForumId($c['forum']));
        }
        $em->flush();
        $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($c['member'])))->request(
            'POST',
            '/api/forum_posts/reply?cid='.$c['course'],
            ['json' => ['forumId' => $c['forum'], 'threadId' => $c['thread'], 'title' => 'Reply', 'text' => 'MEMBERSONLY']]
        );
        self::assertResponseStatusCodeSame(201);
        $received = fn (int $userId): int => (int) $this->getEntityManager()->createQuery(
            'SELECT COUNT(m.id) FROM '.Message::class.' m JOIN m.receivers r WHERE r.receiver = :user AND m.content LIKE :text'
        )->setParameters(['user' => $userId, 'text' => '%MEMBERSONLY%'])->getSingleScalarResult();
        self::assertSame(['enrolled' => 1, 'not enrolled' => 0], ['enrolled' => $received($c['outsider']), 'not enrolled' => $received($formerId)]);
    }

    public function testThreadPageOfAHiddenCategoryIsClosed(): void
    {
        $c = $this->build(Course::REGISTERED);
        $this->draft(CForumCategory::class, $c['category']);
        self::assertSame(
            ['post' => 403, 'thread page' => 403],
            [
                'post' => $this->http($c['outsider'], '/api/forum_posts/'.$c['post'].'?cid='.$c['course']),
                'thread page' => $this->http($c['outsider'], '/api/forum_threads/'.$c['thread'].'/posts?cid='.$c['course']),
            ]
        );
    }

    public function testThreadPageOfAForumHiddenInTheSessionIsClosed(): void
    {
        $c = $this->build(Course::REGISTERED, inSession: true);
        $this->hideForumInSession($c);
        $query = '?cid='.$c['course'].'&sid='.$c['session'];
        self::assertSame(
            ['post' => 403, 'thread page' => 403],
            [
                'post' => $this->http($c['outsider'], '/api/forum_posts/'.$c['post'].$query),
                'thread page' => $this->http($c['outsider'], '/api/forum_threads/'.$c['thread'].'/posts'.$query),
            ]
        );
    }

    public function testThreadWaitingForApprovalIsOnlyForItsAuthor(): void
    {
        $c = $this->build(Course::REGISTERED, pending: true);
        self::assertSame(
            ['author' => 200, 'teacher' => 200, 'post' => 403, 'thread' => 403],
            [
                'author' => $this->http($c['member'], '/api/forum_threads/'.$c['thread'].'?cid='.$c['course']),
                'teacher' => $this->http($c['teacher'], '/api/forum_threads/'.$c['thread'].'?cid='.$c['course']),
                'post' => $this->http($c['outsider'], '/api/forum_posts/'.$c['post'].'?cid='.$c['course']),
                'thread' => $this->http($c['outsider'], '/api/forum_threads/'.$c['thread'].'?cid='.$c['course']),
            ]
        );
    }

    public function testThreadOfAHiddenForumIsClosed(): void
    {
        $c = $this->build(Course::REGISTERED);
        $this->draft(CForum::class, $c['forum']);
        self::assertSame(
            ['forum' => 403, 'thread' => 403],
            [
                'forum' => $this->http($c['outsider'], '/api/forums/'.$c['forum'].'?cid='.$c['course']),
                'thread' => $this->http($c['outsider'], '/api/forum_threads/'.$c['thread'].'?cid='.$c['course']),
            ]
        );
    }

    private function user(string $name, string $role = ''): User
    {
        return $this->createUser('fac_'.$name.'_'.uniqid(), '', '', $role);
    }

    private function fresh(int $id): User
    {
        return $this->getEntityManager()->find(User::class, $id);
    }

    private function http(int|User $user, string $url): int
    {
        return $this->request($user, $url)->getStatusCode();
    }

    private function body(int|User $user, string $url): string
    {
        $response = $this->request($user, $url);
        self::assertSame(200, $response->getStatusCode(), $url);

        return $response->getContent(false);
    }

    private function request(int|User $user, string $url): object
    {
        $token = $this->getUserTokenFromUser(\is_int($user) ? $this->fresh($user) : $user);

        return $this->createClientWithCredentials($token)->request('GET', $url);
    }

    private function configureForum(array $c, callable $change): void
    {
        $em = $this->getEntityManager();
        $change($em->find(CForum::class, $c['forum']));
        $em->flush();
        $em->clear();
    }

    private function createThreadAs(array $c, int $userId, int $expectedStatus): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($userId)))->request(
            'POST',
            '/api/forum_threads/create?cid='.$c['course'],
            ['json' => ['forumId' => $c['forum'], 'title' => 'New', 'text' => 'New thread', 'threadSticky' => true]]
        );
        self::assertSame($expectedStatus, $response->getStatusCode());

        return 201 === $expectedStatus ? $response->toArray() : [];
    }

    private function editPost(array $c, int $userId, string $text): int
    {
        $status = $this->createClientWithCredentials($this->getUserTokenFromUser($this->fresh($userId)))->request(
            'PATCH',
            '/api/forum_posts/'.$c['post'].'/update?cid='.$c['course'],
            ['headers' => ['Content-Type' => 'application/merge-patch+json'], 'json' => ['title' => 'ContextPost', 'text' => $text]]
        )->getStatusCode();
        $this->getEntityManager()->clear();

        return $status;
    }

    private function draft(string $class, int $id): void
    {
        $em = $this->getEntityManager();
        foreach ($em->find($class, $id)->getResourceNode()->getResourceLinks() as $link) {
            $link->setVisibility(ResourceLink::VISIBILITY_DRAFT);
        }
        $em->flush();
        $em->clear();
    }

    private function hideForumInSession(array $c): void
    {
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $c['course']);
        $em->find(CForum::class, $c['forum'])->setParent($course)->addCourseLink(
            $course,
            $em->find(Session::class, $c['session']),
            null,
            ResourceLink::VISIBILITY_DRAFT,
        );
        $em->flush();
        $em->clear();
    }

    /**
     * A base-course forum; the thread and the post are of the session if any. Returns ids only.
     *
     * @return array<string, mixed>
     */
    private function build(
        int $visibility,
        bool $group = false,
        bool $inSession = false,
        bool $pending = false,
        int $forumState = CGroup::TOOL_PRIVATE,
        bool $baseThread = false,
    ): array {
        $em = $this->getEntityManager();
        $teacher = $this->user('teacher', 'ROLE_TEACHER');
        $coach = $this->user('coach', 'ROLE_TEACHER');
        $member = $this->user('member');
        $outsider = $this->user('outsider');

        $course = $this->createCourse('Context '.uniqid());
        $course->setVisibility($visibility);
        $course->addUserAsTeacher($teacher)->addUserAsStudent($member)->addUserAsStudent($outsider);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $session = null;
        if ($inSession) {
            $repo = self::getContainer()->get(SessionRepository::class);
            $session = $this->createSession('Context '.uniqid())->addCourse($course);
            $repo->update($session);
            $repo->addUserInCourse(Session::COURSE_COACH, $coach, $course, $session);
            $repo->addUserInCourse(Session::STUDENT, $member, $course, $session);
            $repo->addUserInCourse(Session::STUDENT, $outsider, $course, $session);
            $repo->update($session);
        }

        $cGroup = null;
        if ($group) {
            $cGroup = (new CGroup())->setTitle('Context group '.uniqid())->setParent($course)->setCreator($teacher)
                ->setMaxStudent(100)->setForumState($forumState)->addCourseLink($course)
            ;
            self::getContainer()->get(CGroupRepository::class)->create($cGroup);
            $em->persist(
                (new CGroupRelUser())->setStatus(1)->setUser($member)->setGroup($cGroup)->setRole('member')->setCId((int) $course->getId())
            );
            $em->flush();
        }

        $category = (new CForumCategory())->setTitle('ContextCategory')->setParent($course)->setCreator($teacher)->addCourseLink($course);
        $forum = (new CForum())->setTitle('ContextForum')->setForumCategory($category)->setParent($course)->setCreator($teacher)->addCourseLink($course);
        if (null !== $cGroup) {
            $forum->setForumOfGroup((string) $cGroup->getIid())
                ->setForumGroupPublicPrivate(CGroup::TOOL_PUBLIC === $forumState ? 'public' : 'private')
            ;
        }
        $thread = (new CForumThread())->setTitle('ContextThread')->setThreadDate(new DateTime())->setForum($forum)->setUser($member)
            ->setParent($course)->setCreator($member)->addCourseLink($course, $baseThread ? null : $session)
        ;
        $post = (new CForumPost())->setTitle('ContextPost')->setPostText('CONTEXTSECRET')->setPostDate(new DateTime())->setThread($thread)
            ->setForum($forum)->setUser($member)->setVisible(!$pending)
            ->setStatus($pending ? CForumPost::STATUS_WAITING_MODERATION : CForumPost::STATUS_VALIDATED)
            ->setParent($course)->setCreator($member)->addCourseLink($course, $baseThread ? null : $session)
        ;
        foreach ([$category, $forum, $thread, $post] as $resource) {
            $em->persist($resource);
        }
        $em->flush();

        $attachment = (new CForumAttachment())->setCId((int) $course->getId())->setComment('')->setFilename('context-secret.txt')
            ->setPath('context-secret.txt')->setSize(1)->setPost($post)->setParent($post)->setCreator($member)->addCourseLink($course, $baseThread ? null : $session)
        ;
        $em->persist($attachment);
        $em->flush();
        // The voter only takes the course from the link when the node has a real file.
        $attachments = self::getContainer()->get(CForumAttachmentRepository::class);
        $attachments->addFileFromString($attachment, 'context-secret.txt', 'text/plain', 'FILESECRET');

        $ids = [
            'course' => (int) $course->getId(),
            'courseNode' => (int) $course->getResourceNode()->getId(),
            'session' => $session?->getId(),
            'group' => $cGroup?->getIid(),
            'category' => (int) $category->getIid(),
            'forum' => (int) $forum->getIid(),
            'thread' => (int) $thread->getIid(),
            'post' => (int) $post->getIid(),
            'attachment' => (int) $attachment->getIid(),
            'download' => (string) parse_url($attachments->getResourceFileDownloadUrl($attachment), PHP_URL_PATH),
            'teacher' => (int) $teacher->getId(),
            'coach' => (int) $coach->getId(),
            'member' => (int) $member->getId(),
            'outsider' => (int) $outsider->getId(),
        ];
        $em->clear();

        return $ids;
    }
}
