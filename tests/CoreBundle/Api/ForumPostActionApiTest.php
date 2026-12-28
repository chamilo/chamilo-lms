<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumCategory;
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
 * The post actions of the forum: reply, edition, deletion, moderation, move, revision request and report.
 *
 * @psalm-type Context = array{course: Course, teacher: User, learner: User, other: User, forum: CForum, thread: int, first: int}
 * @psalm-type Result = array{status: int, data: array<string, mixed>}
 */
final class ForumPostActionApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testALearnerRepliesToAThread(): void
    {
        $f = $this->forumThread('reply');

        $result = $this->reply($f, $f['learner'], ['postNotification' => true]);

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertFalse($result['data']['requiresApproval']);
        $post = $this->post($result['data']['postId']);
        $this->assertSame('<p>A reply</p>', $post->getPostText());
        $this->assertSame($f['learner']->getId(), $post->getUser()->getId());
        $this->assertNull($post->getPostParent());
        $thread = $this->thread($f);
        $this->assertSame(1, $thread->getThreadReplies());
        $this->assertSame($post->getIid(), $thread->getThreadLastPost()->getIid());
        $this->assertSame(2, $thread->getForum()->getForumPosts());

        $child = $this->reply($f, $f['teacher'], ['parentPostId' => $result['data']['postId']]);
        $this->assertSame($result['data']['postId'], $this->post($child['data']['postId'])->getPostParent()->getIid());
    }

    public function testAReplyMustTargetAThreadAndParentOfTheForum(): void
    {
        $f = $this->forumThread('target');
        $foreign = $this->forumThread('target_foreign');

        $this->assertSame(404, $this->reply($f, $f['learner'], ['threadId' => $foreign['thread']])['status']);
        $this->assertSame(404, $this->reply($f, $f['learner'], ['threadId' => 999999999])['status']);
        $this->assertSame(404, $this->reply($f, $f['learner'], ['forumId' => 999999999])['status']);
        $this->assertSame(404, $this->reply($f, $f['learner'], ['parentPostId' => $foreign['first']])['status']);
        $sibling = $this->createThread($f, $f['teacher'])['data']['postId'];
        $this->assertSame(404, $this->reply($f, $f['learner'], ['parentPostId' => $sibling])['status'], 'Another thread of the forum.');
        $this->assertSame(400, $this->reply($f, $f['learner'], ['title' => ''])['status']);
        $this->assertSame(400, $this->reply($f, $f['learner'], ['text' => '<p></p>'])['status']);
        $this->assertSame(403, $this->reply($f, $foreign['learner'])['status'], 'Not a member of the course.');
        $admin = $this->reply($f, $this->getAdmin(), ['forumId' => $foreign['forum']->getIid(), 'threadId' => $foreign['thread']]);
        $this->assertSame(403, $admin['status'], 'The forum of another course.');
    }

    public function testALearnerCannotReplyWhereParticipationIsClosed(): void
    {
        $cases = [
            'locked forum' => ['locked' => 1],
            'not open yet' => ['start' => '+1 day'],
            'closed' => ['end' => '-1 day'],
            'locked category' => ['categoryLocked' => 1],
            'locked thread' => ['threadLocked' => 1],
        ];
        $i = 0;
        foreach ($cases as $label => $options) {
            $f = $this->forumThread('closed'.++$i, $options);
            $this->assertSame(403, $this->reply($f, $f['learner'])['status'], $label);
            $this->assertSame(201, $this->reply($f, $f['teacher'])['status'], 'Teacher: '.$label);
        }
    }

    public function testRepliesMustHaveTheMinimumNumberOfWords(): void
    {
        $f = $this->forumThread('words');
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('forum.first_reply_min_words', '3');
        $settings->updateSetting('forum.subsequent_reply_min_words', '2');

        $short = $this->reply($f, $f['learner'], ['text' => '<p class="a b c">two words</p>']);
        $this->assertSame(400, $short['status']);
        $this->assertStringContainsString('at least 3 words (currently 2)', json_encode($short['data']));
        $this->assertSame(201, $this->reply($f, $f['learner'], ['text' => '<p>now three words</p>'])['status']);
        $this->assertSame(400, $this->reply($f, $f['learner'], ['text' => '<p>again</p>'])['status']);
        $this->assertSame(201, $this->reply($f, $f['learner'], ['text' => "<p>l'été indien</p>"])['status']);
    }

    public function testAttachmentsFollowTheForumSettingAndTheExtensionPolicy(): void
    {
        $f = $this->forumThread('attach');
        $this->assertSame(403, $this->replyWithFile($f, 'notes.txt')['status']);
        $em = $this->getEntityManager();
        $em->find(CForum::class, $f['forum']->getIid())->setAllowAttachments(1);
        $em->flush();

        $result = $this->replyWithFile($f, 'notes.txt');

        $this->assertSame(201, $result['status'], json_encode($result['data']));
        $this->assertSame('notes.txt', $result['data']['attachments'][0]['filename']);
        $em->clear();
        $attachment = $em->find(CForumAttachment::class, $result['data']['attachments'][0]['id']);
        $this->assertSame($result['data']['postId'], $attachment->getPost()->getIid());
    }

    public function testModeratedRepliesAreCountedOnceApprovedAndUncountedWhenRejected(): void
    {
        $f = $this->forumThread('moderate', ['approval' => '1']);
        $result = $this->reply($f, $f['learner']);
        $this->assertTrue($result['data']['requiresApproval']);
        $id = $result['data']['postId'];
        $this->assertSame(0, $this->thread($f)->getThreadReplies());
        $this->assertSame(403, $this->action($f, $f['learner'], $id, 'approve')['status']);

        $approved = $this->action($f, $f['teacher'], $id, 'approve');

        $this->assertSame(200, $approved['status'], json_encode($approved['data']));
        $this->assertTrue($approved['data']['visible']);
        $this->assertSame(CForumPost::STATUS_VALIDATED, $approved['data']['status']);
        $thread = $this->thread($f);
        $this->assertSame(1, $thread->getThreadReplies());
        $this->assertSame(2, $thread->getForum()->getForumPosts());
        $this->assertSame($id, $thread->getThreadLastPost()->getIid());
        $this->action($f, $f['teacher'], $id, 'approve');
        $this->assertSame(1, $this->thread($f)->getThreadReplies(), 'Approving twice counts once.');

        $this->assertSame(403, $this->action($f, $f['learner'], $id, 'reject')['status']);
        $rejected = $this->action($f, $f['teacher'], $id, 'reject');
        $this->assertSame(CForumPost::STATUS_REJECTED, $rejected['data']['status']);
        $thread = $this->thread($f);
        $this->assertSame(0, $thread->getThreadReplies());
        $this->assertSame(1, $thread->getForum()->getForumPosts());
        $this->assertSame($f['first'], $thread->getThreadLastPost()->getIid());
        $this->assertSame($f['first'], $thread->getForum()->getForumLastPost()->getIid());
    }

    public function testOnlyTheAuthorWithTheRightOrATeacherEditsAPost(): void
    {
        $f = $this->forumThread('edit', ['allowEdit' => 1]);
        $id = $this->reply($f, $f['learner'])['data']['postId'];

        $body = ['title' => 'Edited', 'text' => '<p>Edited text</p>'];
        $this->assertSame(403, $this->action($f, $f['other'], $id, 'update', $body)['status']);
        $this->assertSame(400, $this->action($f, $f['learner'], $id, 'update', ['title' => 'x', 'text' => '<p> </p>'])['status']);
        $result = $this->action($f, $f['learner'], $id, 'update', $body);
        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertSame('<p>Edited text</p>', $this->post($id)->getPostText());
        $this->assertSame('Thread title', $this->thread($f)->getTitle(), 'Only the first post renames the thread.');

        $this->action($f, $f['teacher'], $f['first'], 'update', ['title' => 'New subject', 'text' => '<p>x</p>']);
        $this->assertSame('New subject', $this->thread($f)->getTitle());
    }

    public function testALearnerCannotEditOrDeleteWhereEditionIsOff(): void
    {
        $body = ['title' => 'Edited', 'text' => '<p>Edited text</p>'];
        $cases = [
            'editing off' => [],
            'locked forum' => ['allowEdit' => 1, 'lockAfter' => 'forum'],
            'locked thread' => ['allowEdit' => 1, 'lockAfter' => 'thread'],
            'question and answer, deletion only' => ['allowEdit' => 1, 'qaAfter' => true],
        ];
        $i = 0;
        foreach ($cases as $label => $options) {
            $f = $this->forumThread('noedit'.++$i, $options);
            $id = $this->reply($f, $f['learner'])['data']['postId'];
            $em = $this->getEntityManager();
            $em->clear();
            if ('forum' === ($options['lockAfter'] ?? '')) {
                $em->find(CForum::class, $f['forum']->getIid())->setLocked(1);
            }
            if ('thread' === ($options['lockAfter'] ?? '')) {
                $em->find(CForumThread::class, $f['thread'])->setLocked(1);
            }
            if (isset($options['qaAfter'])) {
                $em->find(CForum::class, $f['forum']->getIid())->setQuestionAnswer(true);
            }
            $em->flush();

            $this->assertSame(403, $this->delete($f, $f['learner'], $id)['status'], 'Delete: '.$label);
            if (!isset($options['qaAfter'])) {
                $this->assertSame(403, $this->action($f, $f['learner'], $id, 'update', $body)['status'], 'Update: '.$label);
            }
            $this->assertSame(200, $this->delete($f, $f['teacher'], $id)['status'], 'Teacher: '.$label);
        }
    }

    public function testDeletingAReplyKeepsItsAnswersAndTheCounters(): void
    {
        $f = $this->forumThread('delete', ['allowEdit' => 1]);
        $top = $this->reply($f, $f['teacher'])['data']['postId'];
        $middle = $this->reply($f, $f['learner'], ['parentPostId' => $top])['data']['postId'];
        $last = $this->reply($f, $f['teacher'], ['parentPostId' => $middle])['data']['postId'];

        $this->assertSame(403, $this->delete($f, $f['other'], $middle)['status']);
        $this->assertSame(403, $this->delete($f, $f['learner'], $f['first'])['status']);
        $result = $this->delete($f, $f['learner'], $middle);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertFalse($result['data']['threadDeleted']);
        $this->assertNull($this->post($middle));
        $this->assertSame($top, $this->post($last)->getPostParent()->getIid(), 'Its answers move up to its parent.');
        $thread = $this->thread($f);
        $this->assertSame(2, $thread->getThreadReplies());
        $this->assertSame(3, $thread->getForum()->getForumPosts());
        $this->assertSame($last, $thread->getThreadLastPost()->getIid());
    }

    public function testALearnerCannotDeleteTheFirstPostOfItsOwnThread(): void
    {
        $f = $this->forumThread('ownfirst', ['allowEdit' => 1]);
        $created = $this->createThread($f, $f['learner'])['data'];
        $this->reply($f, $f['teacher'], ['threadId' => $created['threadId']]);

        $this->assertSame(403, $this->delete($f, $f['learner'], $created['postId'])['status']);
        $this->assertNotNull($this->post($created['postId']));
    }

    public function testDeletingTheOnlyPostDeletesTheThread(): void
    {
        $f = $this->forumThread('last', ['allowEdit' => 1]);
        $this->assertSame(403, $this->delete($f, $f['learner'], $f['first'])['status']);

        $result = $this->delete($f, $f['teacher'], $f['first']);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertTrue($result['data']['threadDeleted']);
        $em = $this->getEntityManager();
        $em->clear();
        $this->assertNull($em->find(CForumThread::class, $f['thread']));
        $forum = $em->find(CForum::class, $f['forum']->getIid());
        $this->assertSame([0, 0], [$forum->getForumThreads(), $forum->getForumPosts()]);
        $this->assertNull($forum->getForumLastPost());
    }

    public function testATeacherHidesAndShowsAPost(): void
    {
        $f = $this->forumThread('visibility');
        $id = $this->reply($f, $f['learner'])['data']['postId'];

        $this->assertSame(403, $this->action($f, $f['learner'], $id, 'toggle-visibility')['status']);
        $this->assertFalse($this->action($f, $f['teacher'], $id, 'toggle-visibility')['data']['visible']);
        $this->assertFalse($this->post($id)->getVisible());
        $this->assertFalse($this->action($f, $f['teacher'], $id, 'toggle-visibility', ['visible' => 'false'])['data']['visible']);
        $this->assertTrue($this->action($f, $f['teacher'], $id, 'toggle-visibility', ['visible' => true])['data']['visible']);
    }

    public function testMovingAPostToANewThread(): void
    {
        $f = $this->forumThread('split');
        $moved = $this->reply($f, $f['learner'])['data']['postId'];
        $child = $this->reply($f, $f['teacher'], ['parentPostId' => $moved])['data']['postId'];

        $this->assertSame(400, $this->action($f, $f['teacher'], $f['first'], 'move')['status']);
        $this->assertSame(403, $this->action($f, $f['learner'], $moved, 'move')['status']);
        $result = $this->action($f, $f['teacher'], $moved, 'move');

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $newThread = $result['data']['targetThreadId'];
        $this->assertNotSame($f['thread'], $newThread);
        $this->assertSame($newThread, $this->post($moved)->getThread()->getIid());
        $this->assertNull($this->post($child)->getPostParent());
        $thread = $this->thread($f);
        $this->assertSame(1, $thread->getThreadReplies());
        $this->assertSame($child, $thread->getThreadLastPost()->getIid());
        $forum = $thread->getForum();
        $this->assertSame(2, $forum->getForumThreads());
        $this->assertSame(3, $forum->getForumPosts());
        $split = $this->getEntityManager()->find(CForumThread::class, $newThread);
        $this->assertSame(0, $split->getThreadReplies());
        $this->assertSame($moved, $split->getThreadLastPost()->getIid());
        // The "last post" of the forum is the one of the thread recalculated last, not the most recent of the forum.
        $this->assertSame($moved, $forum->getForumLastPost()->getIid());
    }

    public function testMovingAPostToAnotherThread(): void
    {
        $f = $this->forumThread('merge');
        $target = $this->createThread($f, $f['teacher'])['data']['threadId'];
        $moved = $this->reply($f, $f['learner'])['data']['postId'];
        $foreign = $this->forumThread('merge_foreign');

        $this->assertSame(400, $this->action($f, $f['teacher'], $moved, 'move', ['targetThreadId' => $f['thread']])['status']);
        $this->assertSame(404, $this->action($f, $f['teacher'], $moved, 'move', ['targetThreadId' => 999999999])['status']);
        $this->assertSame(404, $this->action($f, $this->getAdmin(), $moved, 'move', ['targetThreadId' => $foreign['thread']])['status']);
        $result = $this->action($f, $f['teacher'], $moved, 'move', ['targetThreadId' => $target]);

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertSame($target, $this->post($moved)->getThread()->getIid());
        $this->assertSame(0, $this->thread($f)->getThreadReplies());
        $em = $this->getEntityManager();
        $this->assertSame(1, $em->find(CForumThread::class, $target)->getThreadReplies());
        $this->assertSame(3, $em->find(CForum::class, $f['forum']->getIid())->getForumPosts());
    }

    public function testAPostCannotBeActedOnFromAnotherCourse(): void
    {
        $f = $this->forumThread('ctx');
        $other = $this->forumThread('ctx_other');
        $id = $this->reply($other, $other['learner'])['data']['postId'];
        $admin = $this->getAdmin();

        foreach (['update', 'toggle-visibility', 'approve', 'reject', 'move', 'report'] as $action) {
            $result = $this->action($f, $admin, $id, $action, ['title' => 'x', 'text' => 'y']);
            $this->assertSame(404, $result['status'], $action);
        }
        $this->assertSame(404, $this->delete($f, $admin, $id)['status']);
        $this->assertNotNull($this->post($id));
    }

    public function testALockedGradebookProtectsThePostsOfAGradedThread(): void
    {
        $f = $this->forumThread('glock', ['allowEdit' => 1]);
        $id = $this->reply($f, $f['learner'])['data']['postId'];
        $this->lockInGradebook($f);
        self::getContainer()->get(SettingsManager::class)->updateSetting('gradebook.gradebook_locking_enabled', 'true');

        foreach (['update', 'toggle-visibility', 'approve', 'reject', 'move'] as $action) {
            $result = $this->action($f, $f['teacher'], $id, $action, ['title' => 'x', 'text' => 'y']);
            $this->assertSame(403, $result['status'], $action);
        }
        $this->assertSame(403, $this->delete($f, $f['teacher'], $id)['status']);
        $this->assertSame(201, $this->reply($f, $f['learner'])['status'], 'Replying stays possible.');
    }

    public function testTheAuthorAsksForARevisionAndAReplyCanAnswerIt(): void
    {
        $f = $this->forumThread('revision');
        $id = $this->reply($f, $f['learner'])['data']['postId'];
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('forum.allow_forum_post_revisions', 'false');
        $this->assertSame(403, $this->action($f, $f['learner'], $id, 'ask-revision')['status']);
        $settings->updateSetting('forum.allow_forum_post_revisions', 'true');
        $this->extraField(ExtraField::FORUM_POST_TYPE, 'ask_for_revision');
        $this->extraField(ExtraField::FORUM_POST_TYPE, 'revision_language');

        $this->assertSame(403, $this->action($f, $f['teacher'], $id, 'ask-revision')['status'], 'Only the author.');
        $this->assertTrue($this->action($f, $f['learner'], $id, 'ask-revision')['data']['revisionRequested']);
        $this->assertSame('1', $this->extraValue('ask_for_revision', $id));
        $this->assertFalse($this->action($f, $f['learner'], $id, 'ask-revision')['data']['revisionRequested']);
        $this->assertNull($this->extraValue('ask_for_revision', $id));

        $this->action($f, $f['learner'], $id, 'ask-revision');
        $answer = $this->reply($f, $f['teacher'], ['parentPostId' => $id, 'giveRevision' => true, 'revisionLanguage' => 'es']);
        $this->assertSame('es', $this->extraValue('revision_language', $answer['data']['postId']));
        $this->assertNull($this->extraValue('ask_for_revision', $id), 'The request is answered.');
    }

    public function testAReportedPostIsSentToTheTeachersOfACourseThatAllowsIt(): void
    {
        $f = $this->forumThread('report');
        $id = $this->reply($f, $f['learner'])['data']['postId'];
        $this->assertSame(403, $this->action($f, $f['other'], $id, 'report')['status']);
        $courseId = (int) $f['course']->getId();
        $this->extraValueFor(ExtraField::COURSE_FIELD_TYPE, 'allow_forum_report_button', $courseId, '1');

        $result = $this->action($f, $f['other'], $id, 'report');

        $this->assertSame(200, $result['status'], json_encode($result['data']));
        $this->assertSame(1, $result['data']['recipients']);
        $messages = $this->getEntityManager()->getRepository(Message::class)->findBy([
            'title' => 'Post reported',
            'sender' => $f['other']->getId(),
        ]);
        $this->assertCount(1, $messages);
        $this->assertSame($f['teacher']->getId(), $messages[0]->getReceivers()->first()->getReceiver()->getId());

        $this->extraValueFor(ExtraField::COURSE_FIELD_TYPE, 'forum_report_recipients', $courseId, 'teachers;admins');
        $both = $this->action($f, $f['other'], $id, 'report');
        $this->assertGreaterThan(1, $both['data']['recipients']);
    }

    /**
     * A course with a teacher, two learners, a forum and a thread of the teacher.
     *
     * @param array<string, mixed> $options
     *
     * @return Context
     */
    private function forumThread(string $prefix, array $options = []): array
    {
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $course = $this->createCourse('Post '.$prefix);
        $teacher = $this->createUser('fp_teacher_'.$prefix);
        $learner = $this->createUser('fp_learner_'.$prefix);
        $other = $this->createUser('fp_other_'.$prefix);
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($other);
        $courseRepo->update($course);

        $category = (new CForumCategory())
            ->setTitle('Category '.$prefix)
            ->setLocked(0)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CForumCategoryRepository::class)->create($category);
        $forum = (new CForum())
            ->setTitle('Forum '.$prefix)
            ->setForumCategory($category)
            ->setLocked(0)
            ->setAllowNewThreads(1)
            ->setAllowEdit($options['allowEdit'] ?? 0)
            ->setApprovalDirectPost($options['approval'] ?? '0')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CForumRepository::class)->create($forum);

        $f = ['course' => $course, 'teacher' => $teacher, 'learner' => $learner, 'other' => $other, 'forum' => $forum];
        $created = $this->createThread($f, $teacher);
        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $f['thread'] = $created['data']['threadId'];
        $f['first'] = $created['data']['postId'];

        // Closing the forum comes after the thread exists.
        $em = $this->getEntityManager();
        $em->clear();
        $stored = $em->find(CForum::class, $forum->getIid());
        $stored->setLocked($options['locked'] ?? 0);
        if (isset($options['start'])) {
            $stored->setStartTime(new DateTime($options['start']));
        }
        if (isset($options['end'])) {
            $stored->setEndTime(new DateTime($options['end']));
        }
        $stored->getForumCategory()->setLocked($options['categoryLocked'] ?? 0);
        $em->find(CForumThread::class, $f['thread'])->setLocked($options['threadLocked'] ?? 0);
        $em->flush();

        return $f;
    }

    /**
     * @param array<string, mixed> $f
     *
     * @return Result
     */
    private function createThread(array $f, User $user): array
    {
        return $this->send('POST', '/api/forum_threads/create', $f, $user, [
            'forumId' => $f['forum']->getIid(),
            'title' => 'Thread title',
            'text' => '<p>Thread text</p>',
        ]);
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function reply(array $f, User $user, array $body = []): array
    {
        return $this->send('POST', '/api/forum_posts/reply', $f, $user, $body + [
            'forumId' => $f['forum']->getIid(),
            'threadId' => $f['thread'],
            'title' => 'Re: thread',
            'text' => '<p>A reply</p>',
        ]);
    }

    /**
     * @param Context $f
     *
     * @return Result
     */
    private function replyWithFile(array $f, string $name): array
    {
        $path = tempnam(sys_get_temp_dir(), 'post');
        file_put_contents($path, 'notes of the reply');
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($f['learner']))->request(
            'POST',
            '/api/forum_posts/reply?cid='.$f['course']->getId(),
            [
                'headers' => ['Content-Type' => 'multipart/form-data'],
                'extra' => [
                    'parameters' => [
                        'forumId' => (string) $f['forum']->getIid(),
                        'threadId' => (string) $f['thread'],
                        'title' => 'With a file',
                        'text' => '<p>See file</p>',
                    ],
                    'files' => ['attachments' => [new UploadedFile($path, $name, 'text/plain', null, true)]],
                ],
            ]
        );

        return [
            'status' => $response->getStatusCode(),
            'data' => json_decode($response->getContent(false), true) ?? [],
        ];
    }

    /**
     * @param Context              $f
     * @param array<string, mixed> $body
     *
     * @return Result
     */
    private function action(array $f, User $user, int $postId, string $action, array $body = []): array
    {
        return $this->send('PATCH', '/api/forum_posts/'.$postId.'/'.$action, $f, $user, $body);
    }

    /**
     * @param Context $f
     *
     * @return Result
     */
    private function delete(array $f, User $user, int $postId): array
    {
        return $this->send('DELETE', '/api/forum_posts/'.$postId, $f, $user, []);
    }

    /**
     * @param array<string, mixed> $f
     * @param array<string, mixed> $body
     *
     * @return Result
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

    private function post(int $id): ?CForumPost
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(CForumPost::class, $id);
    }

    /**
     * @param Context $f
     */
    private function thread(array $f): CForumThread
    {
        $this->getEntityManager()->clear();

        return $this->getEntityManager()->find(CForumThread::class, $f['thread']);
    }

    /**
     * @param Context $f
     */
    private function lockInGradebook(array $f): void
    {
        $em = $this->getEntityManager();
        $em->clear();
        $course = $em->find(Course::class, $f['course']->getId());
        $category = (new GradebookCategory())
            ->setTitle('Gradebook')
            ->setCourse($course)
            ->setWeight(100)
            ->setVisible(true)
            ->setLocked(0)
        ;
        $em->persist($category);
        $link = (new GradebookLink())
            ->setType(5)
            ->setResourceNode($em->find(CForumThread::class, $f['thread'])->getResourceNode())
            ->setCourse($course)
            ->setCategory($category)
            ->setWeight(10)
            ->setVisible(1)
            ->setLocked(1)
        ;
        $em->persist($link);
        $em->flush();
    }

    private function extraField(int $itemType, string $variable): ExtraField
    {
        $em = $this->getEntityManager();
        $field = $em->getRepository(ExtraField::class)->findOneBy(['itemType' => $itemType, 'variable' => $variable]);
        if (null === $field) {
            $field = (new ExtraField())
                ->setItemType($itemType)
                ->setValueType(ExtraField::FIELD_TYPE_TEXT)
                ->setVariable($variable)
                ->setDisplayText($variable)
            ;
            $em->persist($field);
            $em->flush();
        }

        return $field;
    }

    private function extraValueFor(int $itemType, string $variable, int $itemId, string $value): void
    {
        $field = $this->extraField($itemType, $variable);
        $this->getEntityManager()->persist(
            (new ExtraFieldValues())->setField($field)->setItemId($itemId)->setFieldValue($value)
        );
        $this->getEntityManager()->flush();
    }

    private function extraValue(string $variable, int $postId): ?string
    {
        $this->getEntityManager()->clear();
        $value = $this->getEntityManager()->getRepository(ExtraFieldValues::class)->findOneBy([
            'field' => $this->extraField(ExtraField::FORUM_POST_TYPE, $variable),
            'itemId' => $postId,
        ]);

        return $value?->getFieldValue();
    }
}
