<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\State\LearningPath;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\State\LearningPath\LearningPathRuntimeProgressManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Opening the result page of an attempt updates its end date, so that date must not let a learner choose which of the
 * finished attempts sets the result of a test in a learning path.
 */
final class LearningPathRuntimeExerciseAttemptTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testOpeningAnOldResultDoesNotBringItsScoreBack(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $this->getEntityManager();
        $course = $this->createCourse('Learning path attempts');
        $learner = $this->createUser('lp_attempts_learner');

        $lp = (new CLp())
            ->setTitle('Learning path attempts')
            ->setParent($course)
            ->setCreator($this->getAdmin())
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $container->get(CLpRepository::class)->createLp($lp);
        $itemRepo = $container->get(CLpItemRepository::class);
        $root = $itemRepo->getRootItem((int) $lp->getIid());
        $item = (new CLpItem())
            ->setLp($lp)
            ->setRoot($root)
            ->setParent($root)
            ->setTitle('Exam')
            ->setItemType('quiz')
            ->setPath('1')
            ->setRef('')
            ->setDisplayOrder(1)
            ->setPrerequisite('')
        ;
        $itemRepo->create($item);

        $view = (new CLpView())
            ->setLp($lp)
            ->setCourse($course)
            ->setUser($learner)
            ->setViewCount(1)
            ->setLastItem((int) $item->getIid())
            // Already complete, so that synchronize() does not send the end event of the learning path.
            ->setProgress(100)
        ;
        $em->persist($view);
        $itemView = (new CLpItemView())
            ->setItem($item)
            ->setView($view)
            ->setViewCount(1)
            ->setStartTime(time())
            ->setTotalTime(0)
            ->setScore(0.0)
            ->setStatus('not attempted')
        ;
        $em->persist($itemView);
        $em->flush();

        $firstAttempt = $this->createFinishedAttempt($itemView, 9.0, '-2 hours');
        $this->createFinishedAttempt($itemView, 3.0, '-1 hour');

        $manager = $container->get(LearningPathRuntimeProgressManager::class);
        $manager->synchronize($lp, $view);
        self::assertSame(3.0, $itemView->getScore());

        $firstAttempt->setExeDate(new DateTime());
        $em->flush();

        $manager->synchronize($lp, $view);
        self::assertSame(3.0, $itemView->getScore());
    }

    private function createFinishedAttempt(CLpItemView $itemView, float $score, string $finishedAt): TrackEExercise
    {
        $view = $itemView->getView();
        $attempt = (new TrackEExercise())
            ->setCourse($view->getCourse())
            ->setUser($view->getUser())
            ->setUserIp('203.0.113.7')
            ->setScore($score)
            ->setMaxScore(10.0)
            ->setStatus('')
            ->setExeDate(new DateTime($finishedAt))
            ->setOrigLpId((int) $view->getLp()->getIid())
            ->setOrigLpItemId((int) $itemView->getItem()->getIid())
            ->setOrigLpItemViewId((int) $itemView->getIid())
        ;
        $em = $this->getEntityManager();
        $em->persist($attempt);
        $em->flush();

        return $attempt;
    }
}
