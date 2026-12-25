<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The generic routes of the forum posts and attachments must hide from a learner what the thread page hides:
 * the posts that wait for approval or were rejected, and everything in a hidden category, forum or thread.
 */
class ForumPostVisibilityApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    #[DataProvider('unapprovedStatuses')]
    public function testOnlyTheAuthorAndTheTeacherReadAnUnapprovedPost(int $status): void
    {
        $ctx = $this->bootstrapForum();
        $this->getEntityManager()->find(CForumPost::class, $ctx['postId'])->setStatus($status)->setVisible(false);
        $this->getEntityManager()->flush();

        $this->assertReaders($ctx, ['learner' => false, 'author' => true, 'teacher' => true]);
    }

    public static function unapprovedStatuses(): iterable
    {
        yield 'waiting for approval' => [CForumPost::STATUS_WAITING_MODERATION];

        yield 'rejected' => [CForumPost::STATUS_REJECTED];
    }

    #[DataProvider('containers')]
    public function testLearnersDoNotReadThePostsOfAHiddenContainer(string $class): void
    {
        $ctx = $this->bootstrapForum();
        $this->setVisibility($class, $ctx[$class], ResourceLink::VISIBILITY_DRAFT);

        $this->assertReaders($ctx, ['learner' => false, 'author' => false, 'teacher' => true]);
    }

    public static function containers(): iterable
    {
        yield 'category' => [CForumCategory::class];

        yield 'forum' => [CForum::class];

        yield 'thread' => [CForumThread::class];
    }

    public function testEverybodyReadsAnApprovedPost(): void
    {
        $this->assertReaders($this->bootstrapForum(), ['learner' => true, 'author' => true, 'teacher' => true]);
    }

    public function testLearnersReadTheSessionPostsOfABaseCourseForum(): void
    {
        $ctx = $this->bootstrapForum(true);
        $this->assertReaders($ctx, ['learner' => true, 'author' => true, 'teacher' => true]);

        // The session has its own link to the forum, and it hides the forum there.
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $ctx['courseId']);
        $em->find(CForum::class, $ctx[CForum::class])->setParent($course)->addCourseLink(
            $course,
            $em->find(Session::class, $ctx['sessionId']),
            null,
            ResourceLink::VISIBILITY_DRAFT,
        );
        $em->flush();

        $this->assertReaders($ctx, ['learner' => false, 'author' => false, 'teacher' => true]);
    }

    /**
     * @param array<string, mixed> $ctx
     * @param array<string, bool>  $readers
     */
    private function assertReaders(array $ctx, array $readers): void
    {
        $query = '?cid='.$ctx['courseId'].(null === $ctx['sessionId'] ? '' : '&sid='.$ctx['sessionId']);

        foreach ($readers as $reader => $canRead) {
            $token = $this->getUserTokenFromUser($this->getEntityManager()->find(User::class, $ctx[$reader]));
            $lists = [
                '/api/forum_posts'.$query => 'POSTSECRET',
                '/api/forum_attachments'.$query => 'attachment-secret.txt',
            ];
            foreach ($lists as $uri => $marker) {
                $content = $this->createClientWithCredentials($token)->request('GET', $uri)->getContent();
                $this->assertResponseIsSuccessful();
                $this->assertSame($canRead, str_contains($content, $marker), $reader.' '.$uri);
            }

            foreach (['/api/forum_posts/'.$ctx['postId'], '/api/forum_attachments/'.$ctx['attachmentId']] as $uri) {
                $this->createClientWithCredentials($token)->request('GET', $uri.$query);
                $this->assertResponseStatusCodeSame($canRead ? 200 : 403, $reader.' '.$uri);
            }
        }
    }

    /**
     * @param class-string<AbstractResource> $class
     */
    private function setVisibility(string $class, int $id, int $visibility): void
    {
        $em = $this->getEntityManager();
        foreach ($em->find($class, $id)->getResourceNode()->getResourceLinks() as $link) {
            $link->setVisibility($visibility);
        }
        $em->flush();
    }

    /**
     * A forum of the base course with a post and its attachment. The thread and the post are of the session if any.
     *
     * @return array<string, mixed>
     */
    private function bootstrapForum(bool $inSession = false): array
    {
        $em = $this->getEntityManager();
        $suffix = uniqid();
        $teacher = $this->createUser('fpv_teacher_'.$suffix, '', '', 'ROLE_TEACHER');
        $author = $this->createUser('fpv_author_'.$suffix);
        $learner = $this->createUser('fpv_learner_'.$suffix);

        $course = $this->createCourse('FPV '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher)->addUserAsStudent($author)->addUserAsStudent($learner);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $session = null;
        if ($inSession) {
            $sessionRepo = self::getContainer()->get(SessionRepository::class);
            $session = $this->createSession('FPV '.$suffix)->addCourse($course);
            $sessionRepo->update($session);
            $sessionRepo->addUserInCourse(Session::COURSE_COACH, $teacher, $course, $session);
            $sessionRepo->addUserInCourse(Session::STUDENT, $author, $course, $session);
            $sessionRepo->addUserInCourse(Session::STUDENT, $learner, $course, $session);
            $sessionRepo->update($session);
        }

        $category = (new CForumCategory())
            ->setTitle('Category')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $forum = (new CForum())
            ->setTitle('Forum')
            ->setForumCategory($category)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $thread = (new CForumThread())
            ->setTitle('Thread')
            ->setThreadDate(new DateTime())
            ->setForum($forum)
            ->setUser($teacher)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course, $session)
        ;
        $post = (new CForumPost())
            ->setTitle('Post')
            ->setPostText('POSTSECRET')
            ->setPostDate(new DateTime())
            ->setThread($thread)
            ->setForum($forum)
            ->setUser($author)
            ->setVisible(true)
            ->setStatus(CForumPost::STATUS_VALIDATED)
            ->setParent($course)
            ->setCreator($author)
            ->addCourseLink($course, $session)
        ;
        foreach ([$category, $forum, $thread, $post] as $resource) {
            $em->persist($resource);
        }
        $em->flush();

        $attachment = (new CForumAttachment())
            ->setCId((int) $course->getId())
            ->setComment('')
            ->setFilename('attachment-secret.txt')
            ->setPath('attachment-secret.txt')
            ->setSize(1)
            ->setPost($post)
            ->setParent($post)
            ->setCreator($author)
            ->addCourseLink($course, $session)
        ;
        $em->persist($attachment);
        $em->flush();

        return [
            'courseId' => $course->getId(),
            'sessionId' => $session?->getId(),
            'teacher' => $teacher->getId(),
            'author' => $author->getId(),
            'learner' => $learner->getId(),
            CForumCategory::class => $category->getIid(),
            CForum::class => $forum->getIid(),
            CForumThread::class => $thread->getIid(),
            'postId' => $post->getIid(),
            'attachmentId' => $attachment->getIid(),
        ];
    }
}
