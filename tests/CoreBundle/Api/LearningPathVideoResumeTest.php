<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class LearningPathVideoResumeTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testVideoBookmarkSurvivesNavigationButNotALearningPathRestart(): void
    {
        [$url, $videoId, $documentId, $learnerToken, $otherToken, $sessionUrl, $teacherToken] = $this->prepare();
        $this->openItem($learnerToken, $url, $videoId);
        $initial = $this->runtime($learnerToken, $url, $videoId);
        self::assertNotEmpty($initial['contentUrl']);
        self::assertGreaterThan(0, $initial['videoResumeItemViewId']);
        self::assertSame(0, $initial['videoResumePosition']);

        $viewId = $initial['videoResumeItemViewId'];
        $em = $this->getEntityManager();
        $view = $em->find(CLpItemView::class, $viewId);
        self::assertInstanceOf(CLpItemView::class, $view);
        $view->setStartTime(0)->setTotalTime(12)->setSuspendData('untouched');
        $em->flush();

        $this->savePosition($learnerToken, $url, $videoId, $viewId, 47);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(47, $this->runtime($learnerToken, $url, $videoId)['videoResumePosition']);
        $em = $this->getEntityManager();
        $em->clear();
        $view = $em->find(CLpItemView::class, $viewId);
        self::assertSame(12, $view->getTotalTime(), 'A playback bookmark must not be counted as study time.');
        self::assertSame('untouched', $view->getSuspendData());

        $this->openItem($learnerToken, $url, $documentId);
        $this->savePosition($learnerToken, $url, $videoId, $viewId, 99);
        self::assertResponseStatusCodeSame(409);
        $this->openItem($learnerToken, $url, $videoId);
        $reopened = $this->runtime($learnerToken, $url, $videoId);
        self::assertSame(47, $reopened['videoResumePosition']);
        self::assertNotSame($viewId, $reopened['videoResumeItemViewId']);
        $this->savePosition($learnerToken, $url, $videoId, $viewId, 99);
        self::assertResponseStatusCodeSame(409);

        // Another learner and the same learner in a session have independent views.
        $this->openItem($otherToken, $url, $videoId);
        $other = $this->runtime($otherToken, $url, $videoId);
        self::assertSame(0, $other['videoResumePosition']);
        $this->savePosition($otherToken, $url, $videoId, $reopened['videoResumeItemViewId'], 75);
        self::assertResponseStatusCodeSame(409);
        $this->openItem($learnerToken, $sessionUrl, $videoId);
        $session = $this->runtime($learnerToken, $sessionUrl, $videoId);
        self::assertSame(0, $session['videoResumePosition']);
        $this->savePosition($learnerToken, $sessionUrl, $videoId, $session['videoResumeItemViewId'], 22);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(47, $this->runtime($learnerToken, $url, $videoId)['videoResumePosition']);
        self::assertSame(22, $this->runtime($learnerToken, $sessionUrl, $videoId)['videoResumePosition']);

        $this->savePosition($learnerToken, $url, $videoId, $reopened['videoResumeItemViewId'], -1);
        self::assertResponseStatusCodeSame(400);
        $this->savePosition($learnerToken, $url, $videoId, $reopened['videoResumeItemViewId'], 604801);
        self::assertResponseStatusCodeSame(400);
        $this->savePosition($learnerToken, $url, $videoId, $reopened['videoResumeItemViewId'], 0);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->runtime($learnerToken, $url, $videoId)['videoResumePosition']);
        $this->savePosition($learnerToken, $url, $videoId, $reopened['videoResumeItemViewId'], 18);
        self::assertResponseStatusCodeSame(204);
        $this->createClientWithCredentials($learnerToken)->request('POST', str_replace('/runtime?', '/runtime/restart?', $url), ['json' => []]);
        self::assertResponseStatusCodeSame(204);
        $this->openItem($learnerToken, $url, $videoId);
        $restart = $this->runtime($learnerToken, $url, $videoId);
        self::assertSame(0, $restart['videoResumePosition']);
        self::assertNotSame($reopened['videoResumeItemViewId'], $restart['videoResumeItemViewId']);
        $this->savePosition($learnerToken, $url, $videoId, $reopened['videoResumeItemViewId'], 18);
        self::assertResponseStatusCodeSame(409);

        $this->openItem($learnerToken, $url, $documentId);
        self::assertSame(0, $this->runtime($learnerToken, $url, $documentId)['videoResumeItemViewId']);
        $this->savePosition($learnerToken, $url, $documentId, $restart['videoResumeItemViewId'], 20);
        self::assertResponseStatusCodeSame(403);
        $this->savePosition($teacherToken, $url, $videoId, $restart['videoResumeItemViewId'], 20);
        self::assertResponseStatusCodeSame(403);
    }

    public function testVideoBookmarkDoesNotReplaceAnUnrecognizedLocation(): void
    {
        $view = (new CLpItemView())->setLessonLocation('original-location')->setSuspendData('original-suspend');
        self::assertNull($view->getVideoResumePosition());

        try {
            $view->setVideoResumePosition(15);
            self::fail('An unrelated location must not be overwritten.');
        } catch (InvalidArgumentException) {
            self::assertSame('original-location', $view->getLessonLocation());
            self::assertSame('original-suspend', $view->getSuspendData());
        }
    }

    /**
     * @return array{string, int, int, string, string, string, string}
     */
    private function prepare(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $container = self::getContainer();
        $course = $this->createCourse('Video resume '.$suffix);
        $teacher = $this->createUser('video_teacher_'.$suffix);
        $learner = $this->createUser('video_learner_'.$suffix);
        $other = $this->createUser('video_other_'.$suffix);
        $course->addUserAsTeacher($teacher);
        $course->addUserAsStudent($learner);
        $course->addUserAsStudent($other);
        $container->get(CourseRepository::class)->update($course);
        $session = (new Session())
            ->setTitle('Video resume '.$suffix)
            ->addAccessUrl($this->getAccessUrl())
            ->addGeneralCoach($this->getAdmin())
            ->addCourse($course)
        ;
        $session->addUserInCourse(Session::STUDENT, $learner, $course);
        $container->get(SessionRepository::class)->update($session);
        $lp = (new CLp())
            ->setTitle('Video resume')
            ->setParent($course)
            ->setCreator($teacher)
            ->setLpType(CLp::LP_TYPE)
            ->setPreventReinit(false)
            ->setMaxAttempts(0)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $container->get(CLpRepository::class)->createLp($lp);
        $itemRepo = $container->get(CLpItemRepository::class);
        $root = $itemRepo->getRootItem((int) $lp->getIid());
        $file = tempnam(sys_get_temp_dir(), 'lp-video-');
        self::assertNotFalse($file);

        try {
            self::assertTrue(copy(\dirname(__DIR__, 2).'/playwright/fixtures/lp-video-resume.mp4', $file));
            $document = (new CDocument())
                ->setTitle('lp-video-resume.mp4')
                ->setFiletype('video')
                ->setParent($course)
                ->setCreator($teacher)
                ->setUploadFile(new UploadedFile($file, 'lp-video-resume.mp4', 'video/mp4', null, true))
                ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
            ;
            $container->get(CDocumentRepository::class)->create($document);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $ids = [];
        foreach ([['video', (string) $document->getIid()], ['document', '0']] as $index => [$type, $path]) {
            $item = (new CLpItem())
                ->setLp($lp)
                ->setRoot($root)
                ->setParent($root)
                ->setTitle('Item '.($index + 1))
                ->setItemType($type)
                ->setPath($path)
                ->setRef('')
                ->setDisplayOrder($index + 1)
                ->setPrerequisite('')
            ;
            $itemRepo->create($item);
            $ids[] = (int) $item->getIid();
        }
        $prefix = '/api/learning_paths/'.$lp->getIid().'/runtime?cid='.$course->getId().'&gid=0&sid=';
        $sessionId = (int) $session->getId();

        return [$prefix.'0', $ids[0], $ids[1], $this->getUserTokenFromUser($learner), $this->getUserTokenFromUser($other), $prefix.$sessionId, $this->getUserTokenFromUser($teacher)];
    }

    private function openItem(string $token, string $url, int $itemId): void
    {
        $this->createClientWithCredentials($token)->request('POST', str_replace('/runtime?', '/runtime/item?', $url), ['json' => ['itemId' => $itemId, 'allowNewAttempt' => true]]);
        self::assertResponseStatusCodeSame(204);
    }

    /**
     * @return array<string, mixed>
     */
    private function runtime(string $token, string $url, int $itemId): array
    {
        $result = $this->createClientWithCredentials($token)->request('GET', $url.'&itemId='.$itemId)->toArray();
        self::assertResponseStatusCodeSame(200);

        return $result;
    }

    private function savePosition(string $token, string $url, int $itemId, int $viewId, int $position): void
    {
        $this->createClientWithCredentials($token)->request('POST', str_replace('/runtime?', '/runtime/sync?', $url), [
            'json' => ['itemId' => $itemId, 'videoResumeItemViewId' => $viewId, 'videoResumePosition' => $position],
        ]);
    }
}
