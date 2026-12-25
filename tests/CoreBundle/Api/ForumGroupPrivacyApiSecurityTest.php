<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CGroupRelTutor;
use Chamilo\CourseBundle\Entity\CGroupRelUser;
use Chamilo\CourseBundle\Repository\CForumAttachmentRepository;
use Chamilo\CourseBundle\Repository\CForumPostRepository;
use Chamilo\CourseBundle\Repository\CForumRepository;
use Chamilo\CourseBundle\Repository\CForumThreadRepository;
use Chamilo\CourseBundle\Repository\CGroupRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * The forum of a group is confined by the group's own forum_state setting, and the API is the
 * only place that can enforce it: GroupVoter matches the request URI against /main/ and
 * /resources/ paths, so no /api/ call ever reaches it and an unmatched path is treated as public.
 *
 * Without the check in the forum state layer, any student of the course reads and writes the
 * private forum of a group they do not belong to, by adding gid=<group> to the request.
 */
final class ForumGroupPrivacyApiSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testGroupAreaListsThePrivateForumForAMember(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE);
        self::getContainer()->get(SettingsManager::class)->updateSetting('display.show_email_addresses', 'false');
        $data = $this->groupArea($ctx, $ctx['member']);
        self::assertArrayNotHasKey('email', $data['members'][0]);
        $expected = '/resources/forum/'.$ctx['course']->getResourceNode()->getId().'/forum/'.$ctx['forum']->getIid()
            .$this->contextQuery($ctx).'&origin=group';

        self::assertContains($expected, array_column($data['tools'], 'url'));
        self::assertContains($ctx['forum']->getTitle(), array_column($data['tools'], 'subtitle'));
        self::assertSame($ctx['member']->isActive(), $data['members'][0]['active']);
    }

    public function testPublicGroupForumAndEnabledMemberEmailAreVisible(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PUBLIC);
        self::getContainer()->get(SettingsManager::class)->updateSetting('display.show_email_addresses', 'true');
        $data = $this->groupArea($ctx, $ctx['outsider']);

        self::assertContains($ctx['forum']->getTitle(), array_column($data['tools'], 'subtitle'));
        self::assertSame((string) $ctx['member']->getEmail(), $data['members'][0]['email']);
    }

    public function testGroupAreaDoesNotExposeAPrivateForumThroughPublicDocuments(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE);
        $ctx['group']->setDocState(CGroup::TOOL_PUBLIC);
        $this->getEntityManager()->flush();

        $data = $this->groupArea($ctx, $ctx['outsider']);
        self::assertContains('Documents', array_column($data['tools'], 'label'));
        self::assertNotContains('Forum', array_column($data['tools'], 'label'));
    }

    public function testGroupAreaOmitsDisabledForumsAndShowsMemberEmailToTheTeacher(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_NOT_AVAILABLE);
        $data = $this->groupArea($ctx, $ctx['teacher']);

        self::assertNotContains('Forum', array_column($data['tools'], 'label'));
        self::assertSame((string) $ctx['member']->getEmail(), $data['members'][0]['email']);
    }

    /**
     * @param array<string, mixed> $ctx
     *
     * @return array<string, mixed>
     */
    private function groupArea(array $ctx, User $actor): array
    {
        $token = $this->getUserTokenFromUser($actor);
        $response = $this->createClientWithCredentials($token)->request(
            'GET',
            '/api/course-groups/'.$ctx['group']->getIid().'/detail'.$this->contextQuery($ctx)
        );
        $this->assertResponseStatusCodeSame(200);

        return $response->toArray();
    }

    public function testNonMemberCannotReadPrivateGroupForum(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE);

        $this->assertForumReadStatus($ctx, $ctx['outsider'], 403);
    }

    public function testMemberReadsPrivateGroupForum(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE);

        $this->assertForumReadStatus($ctx, $ctx['member'], 200);
    }

    public function testNonMemberReadsPublicGroupForum(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PUBLIC);

        $this->assertForumReadStatus($ctx, $ctx['outsider'], 200);
    }

    public function testTeacherReadsPrivateGroupForum(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE);

        $this->assertForumReadStatus($ctx, $ctx['teacher'], 200);
    }

    /**
     * A tool turned off is off for everybody, members included. WikiHelper answers the same way.
     */
    public function testMemberCannotReadUnavailableGroupForum(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_NOT_AVAILABLE);

        $this->assertForumReadStatus($ctx, $ctx['member'], 403);
    }

    public function testNonMemberCannotReplyInPrivateGroupForum(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE);

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['outsider']))->request(
            'POST',
            '/api/forum_posts/reply'.$this->contextQuery($ctx),
            [
                'json' => [
                    'forumId' => $ctx['forum']->getIid(),
                    'threadId' => $ctx['thread']->getIid(),
                    'title' => 'Intruder',
                    'text' => 'Written by a non member',
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(403);
    }

    public function testMemberRepliesInPrivateGroupForum(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE);

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['member']))->request(
            'POST',
            '/api/forum_posts/reply'.$this->contextQuery($ctx),
            [
                'json' => [
                    'forumId' => $ctx['forum']->getIid(),
                    'threadId' => $ctx['thread']->getIid(),
                    'title' => 'Member reply',
                    'text' => 'Written by a group member',
                ],
            ]
        );
        $this->assertResponseStatusCodeSame(201);
    }

    /**
     * Search reaches the same content through its own provider, which never resolves the group.
     */
    public function testNonMemberCannotFindPrivateGroupForumContent(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE);

        $this->createClientWithCredentials($this->getUserTokenFromUser($ctx['outsider']))->request(
            'GET',
            '/api/forum/search'.$this->contextQuery($ctx).'&q=CONFIDENTIAL'
        );
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * The application links a group forum to its course only, and a thread written from the general
     * forum tool has no group link either: the group is only in the forum. Leaving the gid out, or
     * sending the gid of another group, must not open the forum.
     */
    public function testNonMemberCannotReachPrivateGroupForumWithoutItsGroup(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE, false);
        $otherGroup = $this->createGroupWithMember($ctx['course'], $ctx['teacher'], $ctx['outsider'], CGroup::TOOL_PRIVATE);

        foreach (['', '&gid='.$otherGroup->getIid()] as $group) {
            $answers = $this->reachForum($ctx, $ctx['outsider'], $group);
            self::assertSame(
                array_fill_keys(array_keys($answers), 'denied'),
                $answers,
                'With the group parameter "'.$group.'"'
            );
        }
    }

    public function testTutorOfAnotherGroupCannotReachPrivateGroupForum(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE, false);
        $otherGroup = $this->createGroupWithMember($ctx['course'], $ctx['teacher'], $ctx['member'], CGroup::TOOL_PRIVATE);
        $this->addTutor($otherGroup, $ctx['course'], $ctx['outsider']);

        $answers = $this->reachForum($ctx, $ctx['outsider'], '&gid='.$otherGroup->getIid());
        self::assertSame(array_fill_keys(array_keys($answers), 'denied'), $answers);
    }

    public function testMemberTutorAndTeacherReachPrivateGroupForumWithoutItsGroup(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PRIVATE, false);
        $tutor = $this->createUser('fgp_tutor_'.uniqid());
        $ctx['course']->addUserAsStudent($tutor);
        $this->addTutor($ctx['group'], $ctx['course'], $tutor);

        foreach (['member' => $ctx['member'], 'tutor' => $tutor, 'teacher' => $ctx['teacher']] as $role => $user) {
            $answers = $this->reachForum($ctx, $user, '');
            self::assertSame(array_fill_keys(array_keys($answers), 'open'), $answers, 'As '.$role);
        }
    }

    public function testNonMemberReachesPublicGroupForumWithoutItsGroup(): void
    {
        $ctx = $this->bootstrapGroupForum(CGroup::TOOL_PUBLIC, false);

        $answers = $this->reachForum($ctx, $ctx['outsider'], '');
        self::assertSame(array_fill_keys(array_keys($answers), 'open'), $answers);
    }

    /**
     * Tries every way to read a group forum, or to receive its messages, without the group.
     *
     * @param array<string, mixed> $ctx
     *
     * @return array<string, string> 'open' or 'denied' per endpoint
     */
    private function reachForum(array $ctx, User $user, string $group): array
    {
        $token = $this->getUserTokenFromUser($user);
        $query = '?cid='.$ctx['course']->getId().$group;
        $forumId = $ctx['forum']->getIid();
        $threadId = $ctx['thread']->getIid();
        $title = $ctx['forum']->getTitle();
        $parentNodeId = $ctx['forum']->getResourceNode()?->getParent()?->getId();

        $reads = [
            'forums' => ['/api/forums'.$query.'&resourceNode_parent='.$parentNodeId, $title],
            'forum' => ['/api/forums/'.$forumId.$query, $title],
            'threads' => ['/api/forum_threads'.$query.'&forum=/api/forums/'.$forumId, 'Group thread'],
            'thread' => ['/api/forum_threads/'.$threadId.$query, 'Group thread'],
            'thread posts' => ['/api/forum_threads/'.$threadId.'/posts'.$query.'&forumId='.$forumId, 'CONFIDENTIAL'],
            'posts' => ['/api/forum_posts'.$query.'&thread=/api/forum_threads/'.$threadId, 'CONFIDENTIAL'],
            'post' => ['/api/forum_posts/'.$ctx['post']->getIid().$query, 'CONFIDENTIAL'],
            'attachments' => ['/api/forum_attachments'.$query, 'confidential.txt'],
            'attachment' => ['/api/forum_attachments/'.$ctx['attachment']->getIid().$query, 'confidential.txt'],
            'search' => ['/api/forum/search'.$query.'&q=CONFIDENTIAL', 'CONFIDENTIAL'],
        ];

        $answers = [];
        foreach ($reads as $name => [$url, $content]) {
            $response = $this->createClientWithCredentials($token)->request('GET', $url);
            $status = $response->getStatusCode();
            self::assertContains($status, [200, 403], $name.' answered '.$status.' '.$response->getContent(false));
            $body = $response->getContent(false);
            if ('search' === $name && 200 === $status) {
                $answers[$name] = 0 === $response->toArray()['totalItems'] ? 'denied' : 'open';

                continue;
            }
            $answers[$name] = 200 === $status && str_contains($body, $content) ? 'open' : 'denied';
        }

        $writes = [
            'reply' => ['POST', '/api/forum_posts/reply', ['forumId' => $forumId, 'threadId' => $threadId, 'title' => 'Reply', 'text' => 'Reply']],
            'forum subscription' => ['PATCH', '/api/forums/'.$forumId.'/toggle-subscription', ['subscribed' => true]],
            'thread subscription' => ['PATCH', '/api/forum_threads/'.$threadId.'/toggle-subscription', ['subscribed' => true]],
        ];
        foreach ($writes as $name => [$method, $url, $json]) {
            $response = $this->createClientWithCredentials($token)->request($method, $url.$query, [
                'headers' => ['Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json'],
                'json' => $json,
            ]);
            $status = $response->getStatusCode();
            self::assertContains($status, [200, 201, 403], $name.' answered '.$status.' '.$response->getContent(false));
            $answers[$name] = 403 === $status ? 'denied' : 'open';
        }

        return $answers;
    }

    private function addTutor(CGroup $group, Course $course, User $tutor): void
    {
        $relation = (new CGroupRelTutor())
            ->setUser($tutor)
            ->setGroup($group)
            ->setCId((int) $course->getId())
        ;
        $group->getTutors()->add($relation);
        $this->getEntityManager()->persist($relation);
        $this->getEntityManager()->flush();
    }

    /**
     * Reads the three endpoints the Vue client uses to render a group forum: the forum list, the
     * thread list and the posts of a thread.
     *
     * @param array<string, mixed> $ctx
     */
    private function assertForumReadStatus(array $ctx, User $user, int $expected): void
    {
        $token = $this->getUserTokenFromUser($user);
        $query = $this->contextQuery($ctx);
        $parentNodeId = $ctx['forum']->getResourceNode()?->getParent()?->getId();

        $this->createClientWithCredentials($token)->request(
            'GET',
            '/api/forums'.$query.'&resourceNode_parent='.$parentNodeId
        );
        $this->assertResponseStatusCodeSame($expected);

        $this->createClientWithCredentials($token)->request(
            'GET',
            '/api/forum_threads'.$query.'&forum=/api/forums/'.$ctx['forum']->getIid()
        );
        $this->assertResponseStatusCodeSame($expected);

        $this->createClientWithCredentials($token)->request(
            'GET',
            '/api/forum_threads/'.$ctx['thread']->getIid().'/posts'.$query.'&forumId='.$ctx['forum']->getIid()
        );
        $this->assertResponseStatusCodeSame($expected);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function contextQuery(array $ctx): string
    {
        return '?cid='.$ctx['course']->getId().'&gid='.$ctx['group']->getIid();
    }

    /**
     * Course with a group whose forum carries one thread and one post. The teacher owns the
     * content, one student belongs to the group and another one only to the course.
     *
     * @return array<string, mixed>
     */
    private function bootstrapGroupForum(int $forumState, bool $linkToGroup = true): array
    {
        $suffix = uniqid();
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $forumRepo = self::getContainer()->get(CForumRepository::class);
        $threadRepo = self::getContainer()->get(CForumThreadRepository::class);
        $postRepo = self::getContainer()->get(CForumPostRepository::class);

        $teacher = $this->createUser('fgp_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $member = $this->createUser('fgp_member_'.$suffix);
        $outsider = $this->createUser('fgp_outsider_'.$suffix);

        $course = $this->createCourse('Forum group privacy '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($member);
        $course->addUserAsStudent($outsider);
        $courseRepo->update($course);

        $group = $this->createGroupWithMember($course, $teacher, $member, $forumState);
        $linkGroup = $linkToGroup ? $group : null;

        $forum = (new CForum())
            ->setTitle('Group forum '.$suffix)
            ->setForumOfGroup((string) $group->getIid())
            ->setForumGroupPublicPrivate(CGroup::TOOL_PUBLIC === $forumState ? 'public' : 'private')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, null, $linkGroup)
        ;
        $forumRepo->create($forum);

        $thread = (new CForumThread())
            ->setTitle('Group thread '.$suffix)
            ->setForum($forum)
            ->setThreadDate(new DateTime())
            ->setUser($teacher)
            ->setParent($forum)
            ->setCreator($teacher)
            ->addCourseLink($course, null, $linkGroup)
        ;
        $threadRepo->create($thread);

        $post = (new CForumPost())
            ->setTitle('Group post '.$suffix)
            ->setPostText('CONFIDENTIAL group content')
            ->setThread($thread)
            ->setForum($forum)
            ->setUser($teacher)
            ->setPostDate(new DateTime())
            ->setVisible(true)
            ->setStatus(CForumPost::STATUS_VALIDATED)
            ->setParent($thread)
            ->setCreator($teacher)
            ->addCourseLink($course, null, $linkGroup)
        ;
        $postRepo->create($post);

        $attachment = (new CForumAttachment())
            ->setCId((int) $course->getId())
            ->setPath('confidential.txt')
            ->setFilename('confidential.txt')
            ->setSize(1)
            ->setPost($post)
            ->setParent($post)
            ->setCreator($teacher)
            ->addCourseLink($course, null, $linkGroup)
        ;
        self::getContainer()->get(CForumAttachmentRepository::class)->create($attachment);

        return [
            'course' => $course,
            'group' => $group,
            'forum' => $forum,
            'thread' => $thread,
            'post' => $post,
            'attachment' => $attachment,
            'teacher' => $teacher,
            'member' => $member,
            'outsider' => $outsider,
        ];
    }

    private function createGroupWithMember(Course $course, User $teacher, User $member, int $forumState): CGroup
    {
        $em = $this->getEntityManager();
        $group = (new CGroup())
            ->setTitle('Forum group '.uniqid())
            ->setParent($course)
            ->setCreator($teacher)
            ->setMaxStudent(100)
            ->setForumState($forumState)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CGroupRepository::class)->create($group);
        $em->persist(
            (new CGroupRelUser())
                ->setStatus(1)
                ->setUser($member)
                ->setGroup($group)
                ->setRole('member')
                ->setCId((int) $course->getId())
        );
        $em->flush();

        return $group;
    }
}
