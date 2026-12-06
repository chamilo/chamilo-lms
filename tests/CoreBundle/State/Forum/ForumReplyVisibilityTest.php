<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State\Forum;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Repository\CForumAttachmentRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

use const JSON_THROW_ON_ERROR;

/**
 * The existing participation restriction must also apply to generic resource endpoints.
 */
final class ForumReplyVisibilityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('forum.show_thread_replies_after_participation', 'true');
        $settings->updateSetting('forum.forum_participation_can_be_modified_in_course', 'false');
        $settings->updateSetting('forum.show_category_description_in_thread', 'false');
        $settings->updateSetting('forum.thread_participation_progress_posts', '0');
        $settings->updateSetting('forum.thread_max_posts_for_non_admins', '0');
    }

    public function testBaselineThreadViewAndImmediateUnlock(): void
    {
        $ctx = $this->bootstrapScenario('baseline');
        $uri = '/api/forum_threads/'.$ctx['thread']->getIid().'/posts?forumId='.$ctx['forum']->getIid().'&cid='.$ctx['course']->getId();
        $before = $this->requestAs($ctx['learner'], $uri);
        self::assertSame(200, $before->getStatusCode());
        self::assertTrue($before->toArray()['thread']['repliesHiddenUntilParticipation']);
        self::assertStringContainsString('openingsecret', $before->getContent());
        self::assertStringNotContainsString('qa-peer-body-baseline', $before->getContent());

        // This is the current contract, not the desired 30-minute Q&A behavior.
        $this->createPost($ctx, $ctx['learner'], 'My answer', CForumPost::STATUS_VALIDATED, 'My independent answer');
        $after = $this->requestAs($ctx['learner'], $uri);
        self::assertSame(200, $after->getStatusCode());
        self::assertFalse($after->toArray()['thread']['repliesHiddenUntilParticipation']);
        self::assertStringContainsString('qa-peer-body-baseline', $after->getContent());
    }

    public function testBaselineEditFlagDoesNotExpireAfterThirtyMinutes(): void
    {
        $ctx = $this->bootstrapScenario('editwindow');
        $own = $this->createPost($ctx, $ctx['learner'], 'My answer', CForumPost::STATUS_VALIDATED, 'Independent answer', '-31 minutes');
        $ownId = $own->getIid();
        $uri = '/api/forum_threads/'.$ctx['thread']->getIid().'/posts?forumId='.$ctx['forum']->getIid().'&cid='.$ctx['course']->getId();
        $response = $this->requestAs($ctx['learner'], $uri);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->toArray()['thread']['repliesHiddenUntilParticipation']);
        $byId = array_column($response->toArray()['posts'], null, 'iid');
        self::assertArrayHasKey($ownId, $byId);
        // Existing setting has no clock-based edit restriction. Do not silently change its contract.
        self::assertTrue($byId[$ownId]['canEdit']);
    }

    public function testAuditDirectPostItem(): void
    {
        $ctx = $this->bootstrapScenario('postitem');
        $this->assertProtectedItem($ctx, '/api/forum_posts/'.$ctx['peerPost']->getIid().'?cid='.$ctx['course']->getId(), 'qa-peer-body-postitem');
    }

    public function testAuditPostCollection(): void
    {
        $ctx = $this->bootstrapScenario('postlist');
        $uri = '/api/forum_posts?cid='.$ctx['course']->getId().'&thread='.rawurlencode('/api/forum_threads/'.$ctx['thread']->getIid());
        $this->assertProtectedCollection($ctx, $uri, 'qa-peer-body-postlist');
    }

    public function testAuditPostResourceNodeItem(): void
    {
        $ctx = $this->bootstrapScenario('nodeitem');
        $node = $ctx['peerPost']->getResourceNode();
        self::assertNotNull($node);
        $this->assertProtectedItem($ctx, '/api/resource_nodes/'.$node->getId().'?cid='.$ctx['course']->getId(), 'qa-peer-answer-nodeitem');
    }

    public function testAuditPostResourceNodeCollection(): void
    {
        $ctx = $this->bootstrapScenario('nodelist');
        $this->assertProtectedCollection($ctx, '/api/resource_nodes?cid='.$ctx['course']->getId().'&title=qa-peer-answer-nodelist', 'qa-peer-answer-nodelist');
    }

    public function testAuditAttachmentItem(): void
    {
        $ctx = $this->bootstrapScenario('attachmentitem');
        $file = $this->createAttachment($ctx, 'attachmentitem');
        $this->assertProtectedItem($ctx, '/api/forum_attachments/'.$file['attachmentId'].'?cid='.$ctx['course']->getId(), $file['filename']);
    }

    public function testAuditAttachmentCollection(): void
    {
        $ctx = $this->bootstrapScenario('attachmentlist');
        $file = $this->createAttachment($ctx, 'attachmentlist');
        $uri = '/api/forum_attachments?cid='.$ctx['course']->getId().'&post='.rawurlencode('/api/forum_posts/'.$ctx['peerPost']->getIid());
        $this->assertProtectedCollection($ctx, $uri, $file['filename']);
    }

    public function testAuditResourceFileItem(): void
    {
        $ctx = $this->bootstrapScenario('fileitem');
        $file = $this->createAttachment($ctx, 'fileitem');
        $this->assertProtectedItem($ctx, '/api/resource_files/'.$file['fileId'].'?cid='.$ctx['course']->getId(), $file['filename']);
    }

    public function testAuditResourceFileCollection(): void
    {
        $ctx = $this->bootstrapScenario('filelist');
        $file = $this->createAttachment($ctx, 'filelist');
        // The synthetic file is the newest one; no dependence on an unverified name filter.
        $uri = '/api/resource_files?cid='.$ctx['course']->getId().'&order[id]=desc';
        $this->assertProtectedCollection($ctx, $uri, $file['filename']);
    }

    public function testAuditAttachmentDownload(): void
    {
        $ctx = $this->bootstrapScenario('download');
        $file = $this->createAttachment($ctx, 'download');

        // The download is a browser route, not an API JWT route. Use the repository's GUI login helper.
        $teacherName = $ctx['teacher']->getUsername();
        $learnerName = $ctx['learner']->getUsername();
        $teacher = $this->getClientWithGuiCredentials($teacherName, $teacherName);
        $positive = $teacher->request('GET', $file['downloadUrl']);
        self::assertSame(200, $positive->getStatusCode(), 'Positive control: the teacher must be able to download the fixture.');
        self::assertStringContainsString('qa-private-file-download', $positive->getContent());

        $learner = $this->getClientWithGuiCredentials($learnerName, $learnerName);
        $response = $learner->request('GET', $file['downloadUrl']);
        self::assertContains($response->getStatusCode(), [403, 404], 'An unanswered learner must not download another learner\'s attachment.');
    }

    public function testOpeningQuestionRemainsReadableBeforeParticipation(): void
    {
        $ctx = $this->bootstrapScenario('opening');
        $response = $this->requestAs($ctx['learner'], '/api/forum_posts/'.$ctx['opening']->getIid().'?cid='.$ctx['course']->getId());
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('openingsecret', $response->getContent());
    }

    public function testOrdinaryForumRemainsReadable(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('forum.show_thread_replies_after_participation', 'false');
        $ctx = $this->bootstrapScenario('ordinary');
        $response = $this->requestAs($ctx['learner'], '/api/forum_posts/'.$ctx['peerPost']->getIid().'?cid='.$ctx['course']->getId());
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('qa-peer-body-ordinary', $response->getContent());
    }

    public function testCourseOverrideEnablesRestriction(): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('forum.show_thread_replies_after_participation', 'false');
        $settings->updateSetting('forum.forum_participation_can_be_modified_in_course', 'true');
        $ctx = $this->bootstrapScenario('overrideon');
        $this->setCourseChoice($ctx, 'true');
        $this->assertProtectedItem($ctx, '/api/resource_nodes/'.$ctx['peerPost']->getResourceNode()->getId().'?cid='.$ctx['course']->getId(), 'qa-peer-answer-overrideon');
    }

    public function testCourseOverrideDisablesRestriction(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('forum.forum_participation_can_be_modified_in_course', 'true');
        $ctx = $this->bootstrapScenario('overrideoff');
        $this->setCourseChoice($ctx, 'false');
        $response = $this->requestAs($ctx['learner'], '/api/resource_nodes/'.$ctx['peerPost']->getResourceNode()->getId().'?cid='.$ctx['course']->getId());
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('qa-peer-answer-overrideoff', $response->getContent());
    }

    public function testTeachingAnotherCourseDoesNotUnlockReplies(): void
    {
        $ctx = $this->bootstrapScenario('othercourse');
        $course = $this->createCourse('Q&A moderator context');
        $course->setVisibility(Course::REGISTERED);
        $course->addUserAsTeacher($ctx['learner']);
        self::getContainer()->get(CourseRepository::class)->update($course);
        $response = $this->requestAs($ctx['learner'], '/api/resource_nodes?cid='.$course->getId().'&title=qa-peer-answer-othercourse');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('qa-peer-answer-othercourse', $this->collectionMembers($response));
    }

    public function testQuestionAnswerModeCanBeSavedByTeacher(): void
    {
        $ctx = $this->bootstrapScenario('qa48bmode');
        $cid = $ctx['course']->getId();
        $forum = $ctx['forum'];
        $uri = '/api/forums/'.$forum->getIid().'/update?cid='.$cid;
        $payload = [
            'title' => $forum->getTitle(),
            'comment' => '',
            'categoryId' => $forum->getForumCategory()->getIid(),
            'questionAnswer' => true,
            'studentsCanEdit' => true,
            'allowAttachments' => true,
            'allowNewThreads' => true,
            'defaultView' => 'flat',
        ];
        self::assertSame(200, $this->writeAs($ctx['teacher'], 'PATCH', $uri, $payload)->getStatusCode());
        $em = $this->getEntityManager();
        $saved = $em->find(CForum::class, $forum->getIid());
        self::assertTrue($saved->isQuestionAnswer());
        self::assertSame(0, $saved->getAllowNewThreads());
        $payload['questionAnswer'] = false;
        self::assertSame(403, $this->writeAs($ctx['learner'], 'PATCH', $uri, $payload)->getStatusCode());
        self::assertSame(200, $this->writeAs($ctx['teacher'], 'PATCH', $uri, $payload)->getStatusCode());
        self::assertFalse($this->getEntityManager()->find(CForum::class, $forum->getIid())->isQuestionAnswer());
    }

    public function testQuestionAnswerWaitsAndLocksEditsIndependentlyOfCourseSetting(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('forum.show_thread_replies_after_participation', 'false');
        $ctx = $this->bootstrapScenario('qa48bwindow');
        $this->enableQuestionAnswer($ctx);
        $cid = $ctx['course']->getId();
        $threadId = $ctx['thread']->getIid();
        $uri = '/api/forum_threads/'.$threadId.'/posts?forumId='.$ctx['forum']->getIid().'&cid='.$cid;
        $peerUri = '/api/forum_posts/'.$ctx['peerPost']->getIid().'?cid='.$cid;
        $before = $this->requestAs($ctx['learner'], $uri)->toArray();
        self::assertTrue($before['thread']['questionAnswer']);
        self::assertTrue($before['thread']['repliesHiddenUntilParticipation']);
        self::assertNull($before['thread']['questionAnswerUnlockAt']);
        self::assertCount(1, $before['posts']);
        self::assertSame(403, $this->requestAs($ctx['learner'], $peerUri)->getStatusCode());

        $own = $this->createPost($ctx, $ctx['learner'], 'QA independent answer', CForumPost::STATUS_VALIDATED, 'My own answer', '-5 minutes');
        $ownId = $own->getIid();
        $waiting = $this->requestAs($ctx['learner'], $uri)->toArray();
        self::assertTrue($waiting['thread']['repliesHiddenUntilParticipation']);
        self::assertNotNull($waiting['thread']['questionAnswerUnlockAt']);
        $byId = array_column($waiting['posts'], null, 'iid');
        self::assertArrayHasKey($ownId, $byId);
        self::assertTrue($byId[$ownId]['canEdit']);
        self::assertFalse($byId[$ownId]['canDelete']);
        self::assertArrayNotHasKey($ctx['peerPost']->getIid(), $byId);
        self::assertSame(200, $this->requestAs($ctx['learner'], '/api/forum_posts/'.$ownId.'?cid='.$cid)->getStatusCode());
        self::assertSame(403, $this->requestAs($ctx['learner'], $peerUri)->getStatusCode());
        self::assertSame(200, $this->requestAs($ctx['teacher'], $peerUri)->getStatusCode());

        $editUri = '/api/forum_posts/'.$ownId.'/update?cid='.$cid;
        $payload = ['title' => 'QA corrected answer', 'text' => '<p>My corrected independent answer.</p>'];
        self::assertSame(200, $this->writeAs($ctx['learner'], 'PATCH', $editUri, $payload)->getStatusCode());
        self::assertSame(403, $this->writeAs($ctx['learner'], 'DELETE', '/api/forum_posts/'.$ownId.'?cid='.$cid, [])->getStatusCode());
        $this->ageAnswer($ownId);
        $after = $this->requestAs($ctx['learner'], $uri)->toArray();
        self::assertFalse($after['thread']['repliesHiddenUntilParticipation']);
        $byId = array_column($after['posts'], null, 'iid');
        self::assertArrayHasKey($ctx['peerPost']->getIid(), $byId);
        self::assertFalse($byId[$ownId]['canEdit']);
        self::assertSame(200, $this->requestAs($ctx['learner'], $peerUri)->getStatusCode());
        self::assertSame(403, $this->writeAs($ctx['learner'], 'PATCH', $editUri, $payload)->getStatusCode());
        self::assertSame(403, $this->writeAs($ctx['learner'], 'DELETE', '/api/forum_posts/'.$ownId.'?cid='.$cid, [])->getStatusCode());
        self::assertSame(200, $this->writeAs($ctx['teacher'], 'PATCH', $editUri, $payload)->getStatusCode());
    }

    public function testQuestionAnswerProtectsCollectionsAttachmentsAndSearchWhileWaiting(): void
    {
        $ctx = $this->bootstrapScenario('qa48bresources');
        $this->enableQuestionAnswer($ctx);
        $attachment = $this->createAttachment($ctx, 'qa48bresources');
        $own = $this->createPost($ctx, $ctx['learner'], 'My answer', CForumPost::STATUS_VALIDATED, 'My own answer', '-5 minutes');
        $ownId = $own->getIid();
        $cid = $ctx['course']->getId();
        $itemUris = [
            '/api/forum_posts/'.$ctx['peerPost']->getIid().'?cid='.$cid,
            '/api/resource_nodes/'.$ctx['peerPost']->getResourceNode()->getId().'?cid='.$cid,
            '/api/forum_attachments/'.$attachment['attachmentId'].'?cid='.$cid,
            '/api/resource_files/'.$attachment['fileId'].'?cid='.$cid,
        ];
        foreach ($itemUris as $uri) {
            self::assertContains($this->requestAs($ctx['learner'], $uri)->getStatusCode(), [403, 404]);
            self::assertSame(200, $this->requestAs($ctx['teacher'], $uri)->getStatusCode());
        }
        $collections = [
            ['/api/forum_posts?cid='.$cid.'&thread='.rawurlencode('/api/forum_threads/'.$ctx['thread']->getIid()), 'qa-peer-body-qa48bresources'],
            ['/api/resource_nodes?cid='.$cid.'&title=qa-peer-answer-qa48bresources', 'qa-peer-answer-qa48bresources'],
            ['/api/forum_attachments?cid='.$cid.'&post='.rawurlencode('/api/forum_posts/'.$ctx['peerPost']->getIid()), $attachment['filename']],
            ['/api/resource_files?cid='.$cid.'&order%5Bid%5D=desc', $attachment['filename']],
        ];
        foreach ($collections as [$uri, $marker]) {
            $response = $this->requestAs($ctx['learner'], $uri);
            self::assertSame(200, $response->getStatusCode());
            self::assertStringNotContainsString($marker, $this->collectionMembers($response));
        }
        $searchUri = '/api/forum/search?cid='.$cid.'&q=qa-peer-answer-qa48bresources';
        $search = $this->requestAs($ctx['learner'], $searchUri);
        self::assertSame(200, $search->getStatusCode());
        self::assertStringNotContainsString('qa-peer-answer-qa48bresources', json_encode($search->toArray()['items'], JSON_THROW_ON_ERROR));
        $this->ageAnswer($ownId);
        foreach ($itemUris as $uri) {
            self::assertSame(200, $this->requestAs($ctx['learner'], $uri)->getStatusCode());
        }
        foreach ($collections as [$uri, $marker]) {
            $response = $this->requestAs($ctx['learner'], $uri);
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString($marker, $this->collectionMembers($response));
        }
        $search = $this->requestAs($ctx['learner'], $searchUri);
        self::assertSame(200, $search->getStatusCode());
        self::assertStringContainsString('qa-peer-answer-qa48bresources', json_encode($search->toArray()['items'], JSON_THROW_ON_ERROR));
    }

    public function testQuestionAnswerClosesParticipationAndDisallowsLearnerQuestions(): void
    {
        $ctx = $this->bootstrapScenario('qa48bdeadline');
        $this->enableQuestionAnswer($ctx);
        $cid = $ctx['course']->getId();
        $forumId = $ctx['forum']->getIid();
        $threadId = $ctx['thread']->getIid();
        $threadPayload = ['forumId' => $forumId, 'title' => 'Learner question', 'text' => '<p>Only teachers can ask questions.</p>'];
        self::assertSame(403, $this->writeAs($ctx['learner'], 'POST', '/api/forum_threads/create?cid='.$cid, $threadPayload)->getStatusCode());
        $em = $this->getEntityManager();
        $em->find(CForum::class, $forumId)->setEndTime(new DateTime('-1 minute'));
        $em->flush();
        $replyPayload = ['forumId' => $forumId, 'threadId' => $threadId, 'title' => 'Late answer', 'text' => '<p>This answer is past the deadline.</p>'];
        self::assertSame(403, $this->writeAs($ctx['learner'], 'POST', '/api/forum_posts/reply?cid='.$cid, $replyPayload)->getStatusCode());
        $data = $this->requestAs($ctx['learner'], '/api/forum_threads/'.$threadId.'/posts?forumId='.$forumId.'&cid='.$cid)->toArray();
        self::assertFalse($data['canReply']);
    }

    public function testQuestionAnswerFirstReplyControlsWindowEvenWithNewerReplies(): void
    {
        $ctx = $this->bootstrapScenario('qa48bfirst');
        $this->enableQuestionAnswer($ctx);
        $this->createPost($ctx, $ctx['learner'], 'First answer', CForumPost::STATUS_VALIDATED, 'First answer', '-31 minutes');
        $newer = $this->createPost($ctx, $ctx['learner'], 'Second answer', CForumPost::STATUS_VALIDATED, 'Second answer');
        $uri = '/api/forum_threads/'.$ctx['thread']->getIid().'/posts?forumId='.$ctx['forum']->getIid().'&cid='.$ctx['course']->getId();
        $data = $this->requestAs($ctx['learner'], $uri)->toArray();
        self::assertFalse($data['thread']['repliesHiddenUntilParticipation']);
        $byId = array_column($data['posts'], null, 'iid');
        self::assertFalse($byId[$newer->getIid()]['canEdit']);
        self::assertArrayHasKey($ctx['peerPost']->getIid(), $byId);
    }

    private function enableQuestionAnswer(array $ctx): void
    {
        $em = $this->getEntityManager();
        // Leave the legacy setting unchanged; Q&A is independent of it.
        $em->find(CForum::class, $ctx['forum']->getIid())->setQuestionAnswer(true)->setAllowNewThreads(0);
        $em->flush();
    }

    private function ageAnswer(int $postId): void
    {
        $em = $this->getEntityManager();
        $em->find(CForumPost::class, $postId)->setPostDate(new DateTime('-31 minutes'));
        $em->flush();
    }

    private function writeAs(User $user, string $method, string $uri, ?array $payload = null): mixed
    {
        $options = ['headers' => ['Accept' => 'application/ld+json']];
        if (null !== $payload) {
            $options['json'] = $payload;
        }

        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request($method, $uri, $options);
    }

    private function setCourseChoice(array $ctx, string $value): void
    {
        $em = $this->getEntityManager();
        $em->persist(
            (new CCourseSetting())
                ->setCId((int) $ctx['course']->getId())
                ->setVariable('show_thread_replies_after_participation')
                ->setTitle('show_thread_replies_after_participation')
                ->setCategory('forum')
                ->setValue($value)
        );
        $em->flush();
    }

    private function collectionMembers(mixed $response): string
    {
        $data = $response->toArray();
        self::assertArrayHasKey('hydra:member', $data);

        return json_encode($data['hydra:member'], JSON_THROW_ON_ERROR);
    }

    private function requestAs(User $user, string $uri): mixed
    {
        return $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('GET', $uri, [
            'headers' => ['Accept' => 'application/ld+json'],
        ]);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function assertProtectedItem(array $ctx, string $uri, string $marker): void
    {
        $positive = $this->requestAs($ctx['teacher'], $uri);
        self::assertSame(200, $positive->getStatusCode(), 'Positive control failed; this is not evidence of a privacy leak.');
        self::assertStringContainsString($marker, $positive->getContent(), 'The fixture was not returned to the teacher.');
        $response = $this->requestAs($ctx['learner'], $uri);
        self::assertContains($response->getStatusCode(), [403, 404], 'The unanswered learner obtained a direct response instead of a denial.');
        $this->createPost($ctx, $ctx['learner'], 'My answer', CForumPost::STATUS_VALIDATED);
        $after = $this->requestAs($ctx['learner'], $uri);
        self::assertSame(200, $after->getStatusCode());
        self::assertStringContainsString($marker, $after->getContent());
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function assertProtectedCollection(array $ctx, string $uri, string $marker): void
    {
        $positive = $this->requestAs($ctx['teacher'], $uri);
        self::assertSame(200, $positive->getStatusCode());
        self::assertStringContainsString($marker, $this->collectionMembers($positive));
        $response = $this->requestAs($ctx['learner'], $uri);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString($marker, $this->collectionMembers($response));
        $this->createPost($ctx, $ctx['learner'], 'My answer', CForumPost::STATUS_VALIDATED);
        $after = $this->requestAs($ctx['learner'], $uri);
        self::assertSame(200, $after->getStatusCode());
        self::assertStringContainsString($marker, $this->collectionMembers($after));
    }

    /**
     * @param array<string, mixed> $ctx
     *
     * @return array{attachmentId: int, fileId: int, filename: string, downloadUrl: string}
     */
    private function createAttachment(array $ctx, string $suffix): array
    {
        $repo = self::getContainer()->get(CForumAttachmentRepository::class);
        $filename = 'qa-peer-attachment-'.$suffix.'.txt';
        $content = 'qa-private-file-'.$suffix;
        $attachment = (new CForumAttachment())
            ->setCId((int) $ctx['course']->getId())
            ->setComment('')
            ->setFilename($filename)
            ->setPath($filename)
            ->setSize(\strlen($content))
            ->setPost($ctx['peerPost'])
            ->setParent($ctx['peerPost'])
            ->setCreator($ctx['classmate'])
            ->addCourseLink($ctx['course'])
        ;
        $repo->create($attachment);
        $file = $repo->addFileFromString($attachment, $filename, 'text/plain', $content, true);
        self::assertNotNull($file);
        $url = $repo->getResourceFileDownloadUrl($attachment, ['cid' => $ctx['course']->getId()]);
        self::assertNotSame('', $url);

        return [
            'attachmentId' => (int) $attachment->getIid(),
            'fileId' => (int) $file->getId(),
            'filename' => $filename,
            'downloadUrl' => $url,
        ];
    }

    /**
     * A course with a teacher and two learners, and a forum thread opened by the teacher that a
     * classmate already answered.
     *
     * @return array<string, mixed>
     */
    private function bootstrapScenario(string $suffix): array
    {
        /** @var CourseRepository $courseRepo */
        $courseRepo = self::getContainer()->get(CourseRepository::class);
        $em = $this->getEntityManager();

        $course = $this->createCourse('Q&A audit course '.$suffix);
        $course->setVisibility(Course::REGISTERED);
        $teacher = $this->createUser('forum_qa_audit_teacher_'.$suffix);
        $learner = $this->createUser('forum_qa_audit_learner_'.$suffix);
        $classmate = $this->createUser('forum_qa_audit_peer_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($classmate);
        $courseRepo->update($course);

        $category = (new CForumCategory())
            ->setTitle('Category '.$suffix)
            ->setCatComment('<p>Read the case study before answering.</p>')
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $em->persist($category);

        $forum = (new CForum())
            ->setTitle('Q&A audit forum '.$suffix)
            ->setAllowEdit(1)
            ->setAllowAttachments(1)
            ->setForumCategory($category)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $em->persist($forum);

        $thread = (new CForumThread())
            ->setTitle('Thread '.$suffix)
            ->setThreadDate(new DateTime())
            ->setForum($forum)
            ->setUser($teacher)
            ->setParent($course)
            ->setCreator($teacher)
            ->addCourseLink($course)
        ;
        $em->persist($thread);
        $em->flush();

        $ctx = [
            'course' => $course,
            'teacher' => $teacher,
            'learner' => $learner,
            'classmate' => $classmate,
            'forum' => $forum,
            'thread' => $thread,
        ];

        $ctx['opening'] = $this->createPost($ctx, $teacher, 'Opening question '.$suffix, CForumPost::STATUS_VALIDATED, 'openingsecret', '-2 hours');
        $reply = $this->createPost($ctx, $classmate, 'qa-peer-answer-'.$suffix, CForumPost::STATUS_VALIDATED, 'qa-peer-body-'.$suffix, '-1 hour');
        $thread->setThreadLastPost($reply);
        $ctx['peerPost'] = $reply;
        $em->flush();

        return $ctx;
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function createPost(
        array $ctx,
        User $author,
        string $title,
        int $status,
        string $text = 'Answer',
        string $date = 'now',
        ?CForumPost $parent = null,
    ): CForumPost {
        $em = $this->getEntityManager();

        // Creating an API client reboots the kernel, so the scenario entities are re-attached.
        $author = $em->getReference(User::class, $author->getId());
        $thread = $em->getReference(CForumThread::class, $ctx['thread']->getIid());
        $post = (new CForumPost())
            ->setTitle($title)
            ->setPostText('<p>'.$text.'</p>')
            ->setThread($thread)
            ->setForum($em->getReference(CForum::class, $ctx['forum']->getIid()))
            ->setUser($author)
            ->setCreator($author)
            ->setPostDate(new DateTime($date))
            ->setVisible(CForumPost::STATUS_VALIDATED === $status)
            ->setStatus($status)
            ->setParent($thread)
            ->setPostParent(null === $parent ? null : $em->getReference(CForumPost::class, $parent->getIid()))
            ->addCourseLink($em->getReference(Course::class, $ctx['course']->getId()))
        ;
        $em->persist($post);
        $em->flush();

        return $post;
    }
}
