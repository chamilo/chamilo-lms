<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumNotification;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Repository\CForumCategoryRepository;
use Chamilo\CourseBundle\Repository\CForumRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * The thread actions of the forum: creation, edition, lock, sticky, visibility, move, subscription and deletion.
 *
 * @psalm-type Context = array{course: Course, teacher: User, learner: User, forum: CForum, other: CForum}
 */
final class ForumThreadActionApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testALearnerCreatesAThreadAndItsFirstPost(): void
    {
        $f = $this->forumCourse('create');

        $result = $this->createThread($f, $f['learner'], ['title' => 'First thread', 'text' => '<p>Hello</p>', 'threadSticky' => true]);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertFalse($result['data']['requiresApproval']);
        $this->assertSame('Thread created.', $result['data']['message']);
        $thread = $this->thread($result['data']['threadId']);
        $this->assertSame('First thread', $thread->getTitle());
        // Only teachers can pin a thread.
        $this->assertFalse($thread->getThreadSticky());
        $this->assertSame($f['learner']->getId(), $thread->getUser()->getId());
        $post = $this->getEntityManager()->find(CForumPost::class, $result['data']['postId']);
        $this->assertSame('<p>Hello</p>', $post->getPostText());
        $this->assertTrue($post->getVisible());
        $this->assertSame($post->getIid(), $thread->getThreadLastPost()->getIid());
        $forum = $this->forum($f['forum']);
        $this->assertSame(1, $forum->getForumThreads());
        $this->assertSame(1, $forum->getForumPosts());
        $this->assertSame($post->getIid(), $forum->getForumLastPost()->getIid());
    }

    public function testATeacherCreatesAStickyThread(): void
    {
        $f = $this->forumCourse('sticky');

        $result = $this->createThread($f, $f['teacher'], ['threadSticky' => true]);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertTrue($this->thread($result['data']['threadId'])->getThreadSticky());
    }

    public function testALearnerPostIsHeldInAModeratedForumButNotATeachers(): void
    {
        $f = $this->forumCourse('moderated', ['approval' => '1']);

        $learner = $this->createThread($f, $f['learner']);
        $teacher = $this->createThread($f, $f['teacher']);

        $this->assertTrue($learner['data']['requiresApproval']);
        $post = $this->getEntityManager()->find(CForumPost::class, $learner['data']['postId']);
        $this->assertFalse($post->getVisible());
        $this->assertSame(CForumPost::STATUS_WAITING_MODERATION, $post->getStatus());
        $this->assertFalse($teacher['data']['requiresApproval']);
    }

    public function testALearnerCannotOpenAThreadWhereTheForumForbidsItButATeacherCan(): void
    {
        $cases = [
            'locked forum' => ['locked' => 1],
            'no new threads' => ['newThreads' => 0],
            'question and answer' => ['qa' => true],
            'not open yet' => ['start' => '+1 day'],
            'closed' => ['end' => '-1 day'],
            'locked category' => ['categoryLocked' => 1],
        ];
        $i = 0;
        foreach ($cases as $label => $options) {
            $f = $this->forumCourse('deny'.++$i, $options);
            $this->assertSame(403, $this->createThread($f, $f['learner'])['status'], $label);
            $this->assertSame(201, $this->createThread($f, $f['teacher'])['status'], 'Teacher: '.$label);
        }
    }

    public function testThreadCreationRefusesIncompleteOrForeignRequests(): void
    {
        $f = $this->forumCourse('bad');
        $other = $this->forumCourse('bad_foreign');

        $this->assertSame(400, $this->createThread($f, $f['learner'], ['title' => ' '])['status']);
        $this->assertSame(400, $this->createThread($f, $f['learner'], ['text' => '<p> </p>'])['status']);
        $this->assertSame(400, $this->createThread($f, $f['learner'], ['forumId' => 0])['status']);
        $this->assertSame(404, $this->createThread($f, $f['learner'], ['forumId' => 999999999])['status']);
        $this->assertSame(403, $this->createThread($f, $f['teacher'], ['forumId' => $other['forum']->getIid()])['status']);
        $this->assertSame(403, $this->createThread($f, $other['learner'])['status'], 'Not a member of the course.');
        $admin = $this->createThread($f, $this->getAdmin(), ['forumId' => $other['forum']->getIid()]);
        $this->assertSame(403, $admin['status'], 'The forum of another course, even for an administrator.');
    }

    public function testALearnerCannotOpenAThreadInAHiddenForum(): void
    {
        $f = $this->forumCourse('hiddenforum');
        $repository = self::getContainer()->get(CForumRepository::class);
        $course = $this->getEntityManager()->find(Course::class, $f['course']->getId());
        $repository->setVisibilityDraft($this->forum($f['forum']), $this->getEntityManager()->find(Course::class, $course->getId()));
        $this->getEntityManager()->flush();

        $this->assertSame(403, $this->createThread($f, $f['learner'])['status']);
        $this->assertSame(201, $this->createThread($f, $f['teacher'])['status']);
    }

    public function testAttachmentsAreOnlyAcceptedWhereTheForumAllowsThem(): void
    {
        $f = $this->forumCourse('attach');
        $path = tempnam(sys_get_temp_dir(), 'thread');
        file_put_contents($path, 'notes of the thread');
        $upload = fn (): array => [
            'extra' => [
                'parameters' => ['forumId' => (string) $f['forum']->getIid(), 'title' => 'With a file', 'text' => '<p>See file</p>'],
                'files' => ['attachments' => [new UploadedFile($path, 'notes.txt', 'text/plain', null, true)]],
            ],
        ];
        $url = '/api/forum_threads/create?cid='.$f['course']->getId();
        $post = function () use ($f, $upload, $url): array {
            $response = $this->createClientWithCredentials($this->getUserTokenFromUser($f['teacher']))->request(
                'POST',
                $url,
                ['headers' => ['Content-Type' => 'multipart/form-data']] + $upload()
            );

            return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true) ?? []];
        };

        $this->assertSame(403, $post()['status']);
        $forum = $this->forum($f['forum']);
        $forum->setAllowAttachments(1);
        $this->getEntityManager()->flush();

        $result = $post();
        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertCount(1, $result['data']['attachments']);
        unlink($path);
    }

    public function testNotificationsAreSubscribedUnlessTheCourseHidesThem(): void
    {
        $f = $this->forumCourse('notify');
        $result = $this->createThread($f, $f['learner'], ['postNotification' => true]);
        $this->assertSame(1, $this->subscriptions($f['learner'], $result['data']['threadId']));

        $this->setCourseSetting($f, 'hide_forum_notifications', '1');
        $hidden = $this->createThread($f, $f['learner'], ['postNotification' => true]);
        $this->assertSame(201, $hidden['status']);
        $this->assertSame(0, $this->subscriptions($f['learner'], $hidden['data']['threadId']));
        $this->assertSame(403, $this->action($f, $f['learner'], $result['data']['threadId'], 'toggle-subscription')['status']);
    }

    public function testALearnerTogglesItsSubscription(): void
    {
        $f = $this->forumCourse('subscribe');
        $id = $this->createThread($f, $f['teacher'])['data']['threadId'];

        $on = $this->action($f, $f['learner'], $id, 'toggle-subscription');
        $this->assertSame(200, $on['status'], json_encode($on['data']));
        $this->assertTrue($on['data']['subscribed']);
        $this->assertSame(1, $this->subscriptions($f['learner'], $id));
        $still = $this->action($f, $f['learner'], $id, 'toggle-subscription', ['subscribed' => true]);
        $this->assertTrue($still['data']['subscribed']);
        $this->assertSame(1, $this->subscriptions($f['learner'], $id));
        $off = $this->action($f, $f['learner'], $id, 'toggle-subscription');
        $this->assertFalse($off['data']['subscribed']);
        $this->assertSame(0, $this->subscriptions($f['learner'], $id));
    }

    public function testATeacherRenamesAThread(): void
    {
        $f = $this->forumCourse('rename');
        $id = $this->createThread($f, $f['learner'])['data']['threadId'];

        $this->assertSame(403, $this->action($f, $f['learner'], $id, 'update', ['title' => 'Mine'])['status']);
        $this->assertSame(400, $this->action($f, $f['teacher'], $id, 'update', ['title' => ''])['status']);
        $result = $this->action($f, $f['teacher'], $id, 'update', ['title' => 'Renamed']);
        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertSame('Renamed', $this->thread($id)->getTitle());
    }

    public function testATeacherLocksPinsAndHidesAThread(): void
    {
        $f = $this->forumCourse('toggles');
        $id = $this->createThread($f, $f['learner'])['data']['threadId'];

        $this->assertSame(1, $this->action($f, $f['teacher'], $id, 'toggle-lock')['data']['locked']);
        $this->assertSame(1, $this->thread($id)->getLocked());
        $this->assertSame(0, $this->action($f, $f['teacher'], $id, 'toggle-lock')['data']['locked']);
        $this->assertTrue($this->action($f, $f['teacher'], $id, 'toggle-sticky')['data']['threadSticky']);
        $this->assertTrue($this->thread($id)->getThreadSticky());
        $this->assertFalse($this->action($f, $f['teacher'], $id, 'toggle-sticky')['data']['threadSticky']);
        $this->assertFalse($this->action($f, $f['teacher'], $id, 'toggle-visibility')['data']['visible']);
        $this->assertTrue($this->action($f, $f['teacher'], $id, 'toggle-visibility')['data']['visible']);
        $this->assertTrue($this->action($f, $f['teacher'], $id, 'toggle-visibility', ['visible' => true])['data']['visible']);
        $this->assertFalse($this->action($f, $f['teacher'], $id, 'toggle-visibility', ['visible' => 'false'])['data']['visible']);
    }

    public function testALearnerCannotModerateAThread(): void
    {
        $f = $this->forumCourse('nomod');
        $id = $this->createThread($f, $f['learner'])['data']['threadId'];

        foreach (['toggle-lock', 'toggle-sticky', 'toggle-visibility', 'move'] as $action) {
            $result = $this->action($f, $f['learner'], $id, $action, ['targetForumId' => $f['other']->getIid()]);
            $this->assertSame(403, $result['status'], $action);
        }
        $this->assertSame(403, $this->delete($f, $f['learner'], $id)['status']);
        $thread = $this->thread($id);
        $this->assertSame(0, $thread->getLocked());
        $this->assertSame($f['forum']->getIid(), $thread->getForum()->getIid());
    }

    public function testAThreadOfAnotherCourseCannotBeManagedFromThisOne(): void
    {
        $f = $this->forumCourse('here');
        $other = $this->forumCourse('there');
        $id = $this->createThread($other, $other['learner'])['data']['threadId'];
        $admin = $this->getAdmin();

        foreach (['update', 'toggle-lock', 'toggle-sticky', 'toggle-visibility', 'move', 'toggle-subscription'] as $action) {
            $result = $this->action($f, $admin, $id, $action, ['title' => 'x', 'targetForumId' => $f['other']->getIid()]);
            $this->assertSame(404, $result['status'], $action);
        }
        $this->assertSame(404, $this->delete($f, $admin, $id)['status']);
        $this->assertSame(0, $this->thread($id)->getLocked());
    }

    public function testMovingAThreadTakesItsPostsAndCounters(): void
    {
        $f = $this->forumCourse('move');
        $id = $this->createThread($f, $f['learner'])['data']['threadId'];

        $result = $this->action($f, $f['teacher'], $id, 'move', ['targetForumId' => $f['other']->getIid()]);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertSame($f['other']->getIid(), $result['data']['targetForumId']);
        $thread = $this->thread($id);
        $this->assertSame($f['other']->getIid(), $thread->getForum()->getIid());
        $source = $this->forum($f['forum']);
        $this->assertSame([0, 0], [$source->getForumThreads(), $source->getForumPosts()]);
        $this->assertNull($source->getForumLastPost());
        $target = $this->forum($f['other']);
        $this->assertSame([1, 1], [$target->getForumThreads(), $target->getForumPosts()]);
        $this->assertSame($thread->getThreadLastPost()->getIid(), $target->getForumLastPost()->getIid());
        foreach ($thread->getPosts() as $post) {
            $this->assertSame($f['other']->getIid(), $post->getForum()->getIid());
        }
    }

    public function testAThreadIsOnlyMovedToAnotherForumOfTheSameCourse(): void
    {
        $f = $this->forumCourse('movebad');
        $foreign = $this->forumCourse('movebad_foreign');
        $id = $this->createThread($f, $f['learner'])['data']['threadId'];

        $this->assertSame(400, $this->action($f, $f['teacher'], $id, 'move', ['targetForumId' => $f['forum']->getIid()])['status']);
        $this->assertSame(400, $this->action($f, $f['teacher'], $id, 'move')['status']);
        $this->assertSame(404, $this->action($f, $f['teacher'], $id, 'move', ['targetForumId' => 999999999])['status']);
        $this->assertSame(403, $this->action($f, $this->getAdmin(), $id, 'move', ['targetForumId' => $foreign['forum']->getIid()])['status']);
        $this->assertSame($f['forum']->getIid(), $this->thread($id)->getForum()->getIid());
    }

    public function testDeletingAThreadUpdatesTheForum(): void
    {
        $f = $this->forumCourse('delete');
        $kept = $this->createThread($f, $f['learner'])['data']['threadId'];
        $id = $this->createThread($f, $f['learner'])['data']['threadId'];

        $result = $this->delete($f, $f['teacher'], $id);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertTrue($result['data']['deleted']);
        $this->getEntityManager()->clear();
        $this->assertNull($this->getEntityManager()->find(CForumThread::class, $id));
        $this->assertNotNull($this->getEntityManager()->find(CForumThread::class, $kept));
        $forum = $this->forum($f['forum']);
        $this->assertSame([1, 1], [$forum->getForumThreads(), $forum->getForumPosts()]);
        $this->assertNull($forum->getForumLastPost());
    }

    public function testAGradedThreadIsLinkedToTheGradebookAndProtectedByItsLock(): void
    {
        $f = $this->forumCourse('graded');
        $category = $this->gradebookCategory($f);
        $graded = [
            'gradebookEnabled' => true,
            'gradebookCategoryId' => $category->getId(),
            'threadQualifyMax' => 20,
            'threadWeight' => 15,
        ];

        $this->assertSame(400, $this->createThread($f, $f['teacher'], ['threadWeight' => 0] + $graded)['status']);
        $this->assertSame(400, $this->createThread($f, $f['teacher'], ['threadQualifyMax' => -1] + $graded)['status']);
        $ignored = $this->createThread($f, $f['learner'], $graded);
        $this->assertSame([], $this->links($f), 'A learner cannot grade its own thread.');
        $this->assertSame(0.0, $this->thread($ignored['data']['threadId'])->getThreadQualifyMax());

        $created = $this->createThread($f, $f['teacher'], $graded);
        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $id = $created['data']['threadId'];
        $thread = $this->thread($id);
        $this->assertSame(20.0, $thread->getThreadQualifyMax());
        $this->assertSame('Thread title', $thread->getThreadTitleQualify(), 'The title of the thread by default.');
        $links = $this->links($f);
        $this->assertCount(1, $links);
        $this->assertSame(15.0, $links[0]->getWeight());

        $this->action($f, $f['teacher'], $id, 'update', ['title' => 'Still graded']);
        $this->assertCount(1, $this->links($f), 'Renaming alone keeps the grading.');
        $links = $this->links($f);
        $links[0]->setLocked(1);
        $this->getEntityManager()->flush();
        self::getContainer()->get(SettingsManager::class)->updateSetting('gradebook.gradebook_locking_enabled', 'true');
        foreach (['update', 'toggle-lock', 'toggle-sticky', 'toggle-visibility', 'move'] as $action) {
            $result = $this->action($f, $f['teacher'], $id, $action, ['title' => 'x', 'targetForumId' => $f['other']->getIid()]);
            $this->assertSame(403, $result['status'], $action);
        }
        $this->assertSame(403, $this->delete($f, $f['teacher'], $id)['status']);

        $this->getEntityManager()->clear();
        $links = $this->links($f);
        $links[0]->setLocked(0);
        $this->getEntityManager()->flush();
        $off = $this->action($f, $f['teacher'], $id, 'update', ['title' => 'Ungraded', 'gradebookEnabled' => false]);
        $this->assertSame(200, $off['status'], json_encode($off['data']));
        $this->assertSame([], $this->links($f));
        $this->assertSame(0.0, $this->thread($id)->getThreadQualifyMax());
    }

    public function testDeletingAGradedThreadRemovesItsGradebookLink(): void
    {
        $f = $this->forumCourse('gradeddel');
        $category = $this->gradebookCategory($f);
        $id = $this->createThread($f, $f['teacher'], [
            'gradebookEnabled' => true,
            'gradebookCategoryId' => $category->getId(),
            'threadQualifyMax' => 10,
            'threadWeight' => 10,
        ])['data']['threadId'];
        $this->assertCount(1, $this->links($f));

        $this->assertSame(200, $this->delete($f, $f['teacher'], $id)['status']);

        $this->assertSame([], $this->links($f));
    }

    /**
     * A course with a teacher, a learner and two forums. The options apply to the first forum.
     *
     * @param array<string, mixed> $options
     *
     * @return Context
     */
    private function forumCourse(string $prefix, array $options = []): array
    {
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('Thread '.$prefix);
        $teacher = $this->createUser('ft_teacher_'.$prefix);
        $learner = $this->createUser('ft_learner_'.$prefix);
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $courseRepo->update($course);

        $category = (new CForumCategory())
            ->setTitle('Category '.$prefix)
            ->setLocked($options['categoryLocked'] ?? 0)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CForumCategoryRepository::class)->create($category);

        $forums = [];
        foreach (['forum' => $options, 'other' => []] as $name => $o) {
            $forum = (new CForum())
                ->setTitle($name.' '.$prefix)
                ->setForumCategory('forum' === $name ? $category : null)
                ->setLocked($o['locked'] ?? 0)
                ->setAllowNewThreads($o['newThreads'] ?? 1)
                ->setApprovalDirectPost($o['approval'] ?? '0')
                ->setQuestionAnswer($o['qa'] ?? false)
                ->setParent($course)
                ->setCreator($teacher)
                ->addCourseLink($course)
            ;
            if (isset($o['start'])) {
                $forum->setStartTime(new DateTime($o['start']));
            }
            if (isset($o['end'])) {
                $forum->setEndTime(new DateTime($o['end']));
            }
            self::getContainer()->get(CForumRepository::class)->create($forum);
            $forums[$name] = $forum;
        }

        return ['course' => $course, 'teacher' => $teacher, 'learner' => $learner] + $forums;
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function createThread(array $f, User $user, array $body = []): array
    {
        return $this->send('POST', '/api/forum_threads/create', $f, $user, $body + [
            'forumId' => $f['forum']->getIid(),
            'title' => 'Thread title',
            'text' => '<p>Thread text</p>',
        ]);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function action(array $f, User $user, int $threadId, string $action, array $body = []): array
    {
        return $this->send('PATCH', '/api/forum_threads/'.$threadId.'/'.$action, $f, $user, $body);
    }

    /**
     * @param Context $f
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function delete(array $f, User $user, int $threadId): array
    {
        return $this->send('DELETE', '/api/forum_threads/'.$threadId, $f, $user, []);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function send(string $method, string $url, array $f, User $user, array $body): array
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $response = $client->request($method, $url.'?cid='.$f['course']->getId(), [
            'headers' => ['Content-Type' => 'PATCH' === $method ? 'application/merge-patch+json' : 'application/json'],
            'body' => [] === $body ? '{}' : json_encode($body, JSON_THROW_ON_ERROR),
        ]);

        return [
            'status' => $response->getStatusCode(),
            'data' => json_decode($response->getContent(false), true) ?? [],
        ];
    }

    private function thread(int $id): CForumThread
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(CForumThread::class, $id);
    }

    private function forum(CForum $forum): CForum
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(CForum::class, $forum->getIid());
    }

    private function subscriptions(User $user, int $threadId): int
    {
        return $this->getEntityManager()->getRepository(CForumNotification::class)->count([
            'userId' => $user->getId(),
            'threadId' => $threadId,
        ]);
    }

    /**
     * @param Context $f
     */
    private function setCourseSetting(array $f, string $variable, string $value): void
    {
        $setting = (new CCourseSetting())
            ->setCId((int) $f['course']->getId())
            ->setVariable($variable)
            ->setTitle($variable)
            ->setCategory('forum')
            ->setValue($value)
        ;
        $this->getEntityManager()->persist($setting);
        $this->getEntityManager()->flush();
    }

    /**
     * @param Context $f
     */
    private function gradebookCategory(array $f): GradebookCategory
    {
        $em = $this->getEntityManager();
        $category = (new GradebookCategory())
            ->setTitle('Gradebook')
            ->setCourse($em->find(Course::class, $f['course']->getId()))
            ->setWeight(100)
            ->setVisible(true)
            ->setLocked(0)
        ;
        $em->persist($category);
        $em->flush();

        return $category;
    }

    /**
     * @param Context $f
     *
     * @return GradebookLink[]
     */
    private function links(array $f): array
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->getRepository(GradebookLink::class)->findBy([
            'course' => $f['course']->getId(),
        ]);
    }
}
