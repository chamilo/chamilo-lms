<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\LearningPath;

use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\LearningPathEndedEvent;
use Chamilo\CoreBundle\Service\LearningPath\ArticulateRiseSuspendDataDecoder;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class LearningPathRuntimeProgressManager
{
    private const array COMPLETED_STATUSES = ['completed', 'passed', 'succeeded', 'browsed', 'failed'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private CLpItemRepository $lpItemRepository,
        private EventDispatcherInterface $eventDispatcher,
        private ArticulateRiseSuspendDataDecoder $articulateRiseSuspendDataDecoder,
    ) {}

    public function initializeItemViews(CLp $lp, CLpView $view): void
    {
        /** @var array<int, CLpItem> $items */
        $items = $this->lpItemRepository->findBy(
            ['lp' => $lp],
            ['displayOrder' => 'ASC', 'iid' => 'ASC'],
        );

        $startedAt = time();
        foreach ($items as $item) {
            if ('root' === strtolower(trim($item->getItemType()))) {
                continue;
            }

            if ($this->findLatestItemView($view, $item) instanceof CLpItemView) {
                continue;
            }

            $itemView = (new CLpItemView())
                ->setItem($item)
                ->setView($view)
                ->setViewCount(1)
                ->setStartTime($startedAt)
                ->setTotalTime(0)
                ->setScore(0.0)
                ->setStatus('not attempted')
            ;

            $maxScore = $item->getMaxScore();
            if (null !== $maxScore && (float) $maxScore > 0.0) {
                $itemView->setMaxScore((string) $maxScore);
            }

            $this->entityManager->persist($itemView);
        }
    }

    public function findLatestItemView(CLpView $view, CLpItem|int $item): ?CLpItemView
    {
        $itemEntity = $item instanceof CLpItem ? $item : $this->lpItemRepository->find($item);
        if (!$itemEntity instanceof CLpItem) {
            return null;
        }

        /** @var CLpItemView|null $itemView */
        return $this->entityManager->getRepository(CLpItemView::class)->findOneBy(
            [
                'item' => $itemEntity,
                'view' => $view,
            ],
            [
                'viewCount' => 'DESC',
                'iid' => 'DESC',
            ],
        );
    }

    public function getNextItemAttempt(CLpView $view, CLpItem|int $item): int
    {
        $latest = $this->findLatestItemView($view, $item);

        return max(1, (int) ($latest?->getViewCount() ?? 0) + 1);
    }

    public function recordElapsedTime(
        CLpView $view,
        CLpItem|int|null $item = null,
        bool $flush = true,
    ): void {
        $itemId = $item instanceof CLpItem ? (int) $item->getIid() : (int) ($item ?? $view->getLastItem());
        if ($itemId <= 0) {
            return;
        }

        $itemView = $this->findLatestItemView($view, $itemId);
        if (!$itemView instanceof CLpItemView) {
            return;
        }

        $trackedItem = $itemView->getItem();
        if (CLp::SCORM_TYPE === $trackedItem->getLp()->getLpType()
            && 'sco' === strtolower(trim($trackedItem->getItemType()))
        ) {
            return;
        }

        $startedAt = (int) $itemView->getStartTime();
        if ($startedAt <= 0) {
            $itemView->setStartTime(time());
            if ($flush) {
                $this->entityManager->flush();
            }

            return;
        }

        $elapsed = time() - $startedAt;
        if ($elapsed <= 0) {
            return;
        }

        if ($elapsed > 3600) {
            $elapsed = 300;
        }

        $itemView
            ->setTotalTime(max(0, (int) $itemView->getTotalTime()) + $elapsed)
            ->setStartTime(time())
        ;

        if ($flush) {
            $this->entityManager->flush();
        }
    }

    public function synchronize(CLp $lp, CLpView $view): int
    {
        $previousProgress = max(0, min(100, (int) $view->getProgress()));
        $items = $this->getItems($lp);
        $latestViews = $this->indexLatestItemViews($view);

        $this->synchronizeExerciseItemViews($view, $latestViews);
        $latestViews = $this->indexLatestItemViews($view);

        $this->completeParentSections($items, $latestViews, $view);
        $latestViews = $this->indexLatestItemViews($view);

        $this->promoteLegacyArticulateRiseContentMaker($lp, $items, $latestViews);
        $progress = $this->calculateProgress($lp, $items, $latestViews);
        $view->setProgress($progress);
        $this->entityManager->flush();

        if ($previousProgress < 100 && 100 === $progress && null !== $view->getIid()) {
            $this->eventDispatcher->dispatch(
                new LearningPathEndedEvent(['lp_view_id' => (int) $view->getIid()]),
                Events::LP_ENDED,
            );
        }

        return $progress;
    }

    /**
     * @param array<int, CLpItem>     $items
     * @param array<int, CLpItemView> $latestViews
     */
    public function calculateProgress(CLp $lp, array $items, array $latestViews): int
    {
        $scormProgress = $this->calculateScormProgress($lp, $items, $latestViews);
        if (null !== $scormProgress) {
            return $scormProgress;
        }

        $articulateRiseProgress = $this->calculateArticulateRiseProgress($lp, $items, $latestViews);
        if (null !== $articulateRiseProgress) {
            return $articulateRiseProgress;
        }

        $totalItems = 0;
        $completedItems = 0;
        foreach ($items as $item) {
            if (\in_array(strtolower(trim($item->getItemType())), ['root', 'dir'], true)) {
                continue;
            }

            ++$totalItems;
            $itemView = $latestViews[(int) $item->getIid()] ?? null;
            if ($itemView instanceof CLpItemView && $this->isCompletedStatus($itemView->getStatus())) {
                ++$completedItems;
            }
        }

        $progress = $totalItems > 0 ? (int) round(($completedItems * 100) / $totalItems) : 0;

        return max(0, min(100, $progress));
    }

    /**
     * @return array<int, CLpItem>
     */
    public function getItems(CLp $lp): array
    {
        /** @var array<int, CLpItem> $items */
        return $this->lpItemRepository->findBy(
            ['lp' => $lp],
            ['displayOrder' => 'ASC', 'iid' => 'ASC'],
        );
    }

    /**
     * @return array<int, CLpItemView>
     */
    public function indexLatestItemViews(CLpView $view): array
    {
        /** @var array<int, CLpItemView> $rows */
        $rows = $this->entityManager->getRepository(CLpItemView::class)->findBy(
            ['view' => $view],
            ['viewCount' => 'DESC', 'iid' => 'DESC'],
        );

        $latest = [];
        foreach ($rows as $row) {
            $itemId = (int) $row->getItem()->getIid();
            if (!isset($latest[$itemId])) {
                $latest[$itemId] = $row;
            }
        }

        return $latest;
    }

    /**
     * @param array<int, CLpItemView> $latestViews
     */
    private function synchronizeExerciseItemViews(CLpView $view, array $latestViews): void
    {
        $quizItemViews = [];
        foreach ($latestViews as $itemView) {
            if ('quiz' !== strtolower(trim($itemView->getItem()->getItemType()))) {
                continue;
            }

            $itemViewId = (int) $itemView->getIid();
            if ($itemViewId <= 0) {
                continue;
            }

            $quizItemViews[$itemViewId] = $itemView;
        }

        if ([] === $quizItemViews) {
            return;
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('exercise')
            ->from(TrackEExercise::class, 'exercise')
            ->andWhere('exercise.origLpItemViewId IN (:itemViewIds)')
            ->andWhere('exercise.origLpId = :lpId')
            ->andWhere('IDENTITY(exercise.course) = :courseId')
            ->andWhere('IDENTITY(exercise.user) = :userId')
            ->andWhere('exercise.status = :exerciseStatus')
            ->setParameter('itemViewIds', array_keys($quizItemViews), ArrayParameterType::INTEGER)
            ->setParameter('lpId', (int) $view->getLp()->getIid(), Types::INTEGER)
            ->setParameter('courseId', (int) $view->getCourse()->getId(), Types::INTEGER)
            ->setParameter('userId', (int) $view->getUser()->getId(), Types::INTEGER)
            ->setParameter('exerciseStatus', '', Types::STRING)
            // Not by exeDate: opening the result page of an old attempt updates it.
            ->orderBy('exercise.exeId', 'DESC')
        ;

        $session = $view->getSession();
        if (null === $session) {
            $qb->andWhere('exercise.session IS NULL');
        } else {
            $qb
                ->andWhere('IDENTITY(exercise.session) = :sessionId')
                ->setParameter('sessionId', (int) $session->getId(), Types::INTEGER)
            ;
        }

        /** @var array<int, TrackEExercise> $attempts */
        $attempts = $qb->getQuery()->getResult();
        $updatedItemViewIds = [];
        foreach ($attempts as $attempt) {
            $itemViewId = $attempt->getOrigLpItemViewId();
            if ($itemViewId <= 0 || isset($updatedItemViewIds[$itemViewId])) {
                continue;
            }

            $itemView = $quizItemViews[$itemViewId] ?? null;
            if (!$itemView instanceof CLpItemView) {
                continue;
            }

            $itemView
                ->setScore($attempt->getScore())
                ->setStatus($this->getExerciseItemViewStatus($attempt))
            ;

            $maxScore = $attempt->getMaxScore();
            if ($maxScore > 0.0) {
                $itemView->setMaxScore((string) $maxScore);
            }

            $updatedItemViewIds[$itemViewId] = true;
        }
    }

    private function getExerciseItemViewStatus(TrackEExercise $attempt): string
    {
        $score = $attempt->getScore();
        $maxScore = $attempt->getMaxScore();
        $passPercentage = (float) ($attempt->getQuiz()?->getPassPercentage() ?? 0);

        if ($passPercentage <= 0.0) {
            return 'passed';
        }

        if ($maxScore <= 0.0) {
            return 'completed';
        }

        $percentage = ($score / $maxScore) * 100;

        return $percentage >= $passPercentage ? 'passed' : 'failed';
    }

    /**
     * @param array<int, CLpItem>     $items
     * @param array<int, CLpItemView> $latestViews
     */
    private function completeParentSections(array $items, array $latestViews, CLpView $view): void
    {
        $itemsByParent = [];
        $sections = [];
        foreach ($items as $item) {
            $parentId = (int) ($item->getParent()?->getIid() ?? 0);
            $itemsByParent[$parentId][] = $item;

            if ('dir' === strtolower(trim($item->getItemType()))) {
                $sections[] = $item;
            }
        }

        usort(
            $sections,
            fn (CLpItem $first, CLpItem $second): int => $this->getItemDepth($second) <=> $this->getItemDepth($first),
        );

        foreach ($sections as $section) {
            $children = $itemsByParent[(int) $section->getIid()] ?? [];
            if ([] === $children) {
                continue;
            }

            $allCompleted = true;
            foreach ($children as $child) {
                $childView = $latestViews[(int) $child->getIid()] ?? null;
                if (!$childView instanceof CLpItemView || !$this->isCompletedStatus($childView->getStatus())) {
                    $allCompleted = false;

                    break;
                }
            }

            if (!$allCompleted) {
                continue;
            }

            $sectionView = $latestViews[(int) $section->getIid()] ?? null;
            if (!$sectionView instanceof CLpItemView) {
                $sectionView = (new CLpItemView())
                    ->setItem($section)
                    ->setView($view)
                    ->setViewCount(1)
                    ->setStartTime(time())
                    ->setTotalTime(0)
                    ->setScore(0.0)
                ;
                $this->entityManager->persist($sectionView);
                $latestViews[(int) $section->getIid()] = $sectionView;
            }

            $sectionView->setStatus('completed');
        }
    }

    private function getItemDepth(CLpItem $item): int
    {
        $depth = 0;
        $parent = $item->getParent();
        $visited = [];

        while ($parent instanceof CLpItem && 'root' !== strtolower(trim($parent->getItemType()))) {
            $parentId = (int) $parent->getIid();
            if ($parentId <= 0 || isset($visited[$parentId])) {
                break;
            }

            $visited[$parentId] = true;
            ++$depth;
            $parent = $parent->getParent();
        }

        return $depth;
    }

    /**
     * @param array<int, CLpItem>     $items
     * @param array<int, CLpItemView> $latestViews
     */
    private function calculateArticulateRiseProgress(CLp $lp, array $items, array $latestViews): ?int
    {
        if (CLp::SCORM_TYPE !== $lp->getLpType()) {
            return null;
        }

        $scormItems = [];
        foreach ($items as $item) {
            if ('sco' === strtolower(trim($item->getItemType()))) {
                $scormItems[] = $item;
            }
        }
        if (1 !== \count($scormItems)) {
            return null;
        }

        $item = $scormItems[0];
        $itemView = $latestViews[(int) $item->getIid()] ?? null;
        if (!$itemView instanceof CLpItemView) {
            return null;
        }

        if ($this->isCompletedStatus($itemView->getStatus())) {
            return 100;
        }

        $suspendData = trim((string) ($itemView->getSuspendData() ?? ''));
        if ('' === $suspendData) {
            return null;
        }

        $contentMaker = trim($lp->getContentMaker());
        if (ArticulateRiseSuspendDataDecoder::CONTENT_MAKER !== $contentMaker
            && !$this->isGenericScormContentMaker($contentMaker)
        ) {
            return null;
        }
        if (ArticulateRiseSuspendDataDecoder::CONTENT_MAKER !== $contentMaker
            && !$this->articulateRiseSuspendDataDecoder->isRiseSuspendData($suspendData)
        ) {
            return null;
        }

        return $this->articulateRiseSuspendDataDecoder->extractProgress($suspendData);
    }

    /**
     * @param array<int, CLpItem>     $items
     * @param array<int, CLpItemView> $latestViews
     */
    private function promoteLegacyArticulateRiseContentMaker(CLp $lp, array $items, array $latestViews): void
    {
        if (CLp::SCORM_TYPE !== $lp->getLpType() || !$this->isGenericScormContentMaker($lp->getContentMaker())) {
            return;
        }

        $scormItems = array_values(array_filter(
            $items,
            static fn (CLpItem $item): bool => 'sco' === strtolower(trim($item->getItemType())),
        ));
        if (1 !== \count($scormItems)) {
            return;
        }

        $item = $scormItems[0];
        $itemView = $latestViews[(int) $item->getIid()] ?? null;
        if (!$itemView instanceof CLpItemView) {
            return;
        }

        $suspendData = trim((string) ($itemView->getSuspendData() ?? ''));
        if ('' === $suspendData || !$this->articulateRiseSuspendDataDecoder->isRiseSuspendData($suspendData)) {
            return;
        }

        $lp->setContentMaker(ArticulateRiseSuspendDataDecoder::CONTENT_MAKER);
    }

    private function isGenericScormContentMaker(string $contentMaker): bool
    {
        return \in_array(strtolower(trim($contentMaker)), ['', 'scorm', 'chamilo'], true);
    }

    /**
     * @param array<int, CLpItem>     $items
     * @param array<int, CLpItemView> $latestViews
     */
    private function calculateScormProgress(CLp $lp, array $items, array $latestViews): ?int
    {
        if (CLp::SCORM_TYPE !== $lp->getLpType()) {
            return null;
        }

        $scormItems = [];
        $fallbackItems = [];
        foreach ($items as $item) {
            $itemType = strtolower(trim($item->getItemType()));
            if (!\in_array($itemType, ['root', 'dir'], true)) {
                $fallbackItems[] = $item;
            }
            if ('sco' === $itemType) {
                $scormItems[] = $item;
            }
        }

        $progressItems = [] !== $scormItems ? $scormItems : $fallbackItems;
        if ([] === $progressItems) {
            return null;
        }

        $hasProgressMeasure = false;
        $progressSum = 0.0;
        foreach ($progressItems as $item) {
            $itemView = $latestViews[(int) $item->getIid()] ?? null;
            if (!$itemView instanceof CLpItemView) {
                continue;
            }

            $progressMeasure = $itemView->getProgress();
            if (null !== $progressMeasure) {
                $hasProgressMeasure = true;
                $progressSum += max(0.0, min(1.0, $progressMeasure));

                continue;
            }

            if ($this->isCompletedStatus($itemView->getStatus())) {
                $progressSum += 1.0;
            }
        }

        if (!$hasProgressMeasure) {
            return null;
        }

        $progress = (int) round(($progressSum / \count($progressItems)) * 100);

        return max(0, min(100, $progress));
    }

    public function isCompletedStatus(string $status): bool
    {
        return \in_array(strtolower(trim($status)), self::COMPLETED_STATUSES, true);
    }
}
