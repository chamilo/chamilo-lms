<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\LearningPath;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\LearningPath\LearningPathRuntimeItemInput;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathAssignmentResolver;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathFinalItemManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProcessorInterface<LearningPathRuntimeItemInput, void> */
final readonly class LearningPathRuntimeItemProcessor implements ProcessorInterface
{
    use LearningPathStateHelperTrait;

    // A manual validation item is completed only when the learner clicks its button (MANUAL_VALIDATION_OPERATION).
    private const array EXTERNALLY_COMPLETED_TYPES = ['quiz', 'hotpotatoes', 'sco', 'au', 'survey', 'toolbox', CLpItem::TYPE_MANUAL_VALIDATION];

    private const string MANUAL_VALIDATION_OPERATION = 'validate_learning_path_runtime_manual_item';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private RequestStack $requestStack,
        private Security $security,
        private LearningPathRuntimeProvider $runtimeProvider,
        private LearningPathRuntimeProgressManager $progressManager,
        private LearningPathFinalItemManager $finalItemManager,
        private CLpRepository $lpRepository,
        private CLpItemRepository $lpItemRepository,
        private CidReqHelper $cidReqHelper,
        private LearningPathAssignmentResolver $assignmentResolver,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        if (!$data instanceof LearningPathRuntimeItemInput) {
            throw new BadRequestHttpException('Learning path runtime item data is required.');
        }

        $request = $this->requestStack->getCurrentRequest();
        if (!$request instanceof Request) {
            throw new BadRequestHttpException('Request is missing.');
        }

        $lpId = (int) ($uriVariables['lpId'] ?? 0);
        if ($lpId <= 0 || $data->itemId <= 0) {
            throw new BadRequestHttpException('Invalid learning path runtime item identifier.');
        }

        $runtime = $this->runtimeProvider->provide(
            $operation,
            ['lpId' => $lpId],
            [...$context, 'runtime_item_id' => $data->itemId],
        );
        if (!$runtime->runtimeSupported) {
            throw new BadRequestHttpException('This learning path runtime is not supported by the Vue player yet.');
        }
        if ($runtime->currentItemId !== $data->itemId) {
            throw new AccessDeniedHttpException('The learning path item is not available.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $lp = $this->lpRepository->find($lpId);
        $item = $this->lpItemRepository->find($data->itemId);
        $user = $this->security->getUser();

        if (!$lp instanceof CLp) {
            throw new NotFoundHttpException('Learning path not found.');
        }
        if (!$item instanceof CLpItem || (int) $item->getLp()->getIid() !== $lpId || 'dir' === $item->getItemType()) {
            throw new NotFoundHttpException('Learning path item not found.');
        }
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Authentication is required.');
        }

        $manualValidation = self::MANUAL_VALIDATION_OPERATION === $operation->getName();
        if ($manualValidation && CLpItem::TYPE_MANUAL_VALIDATION !== strtolower(trim($item->getItemType()))) {
            throw new BadRequestHttpException('This learning path item is not validated manually.');
        }

        $this->assignmentResolver->prepare(
            $item,
            $course,
            $session,
            $this->getContextGroup($this->entityManager, $this->cidReqHelper, $course),
            $user,
            $runtime->canEdit,
        );

        /** @var CLpView|null $view */
        $view = $this->entityManager->getRepository(CLpView::class)->findOneBy(
            [
                'lp' => $lp,
                'course' => $course,
                'session' => $session,
                'user' => $user,
            ],
            [
                'viewCount' => 'DESC',
                'iid' => 'DESC',
            ],
        );

        $newView = false;
        if (!$view instanceof CLpView) {
            $view = (new CLpView())
                ->setLp($lp)
                ->setCourse($course)
                ->setSession($session)
                ->setUser($user)
                ->setViewCount(1)
                ->setLastItem($data->itemId)
                ->setProgress(0)
            ;
            $this->entityManager->persist($view);
            $this->entityManager->flush();

            $this->progressManager->initializeItemViews($lp, $view);
            $this->entityManager->flush();
            $newView = true;
        }

        $previousItemId = $newView ? 0 : (int) $view->getLastItem();
        if ($previousItemId > 0) {
            $this->progressManager->recordElapsedTime($view, $previousItemId, false);
        }

        $itemView = $this->progressManager->findLatestItemView($view, $item);
        // Normal navigation can create a new item attempt within the same LP attempt.
        // Carry only the native video bookmark; a whole-LP restart creates fresh item views.
        $videoPosition = $runtime->videoResumeItemViewId > 0
            && $itemView instanceof CLpItemView
            && $runtime->videoResumeItemViewId === $itemView->getIid()
                ? $runtime->videoResumePosition
                : null;
        $itemStatus = $itemView instanceof CLpItemView ? strtolower(trim($itemView->getStatus())) : '';
        if ($itemView instanceof CLpItemView
            && $data->allowNewAttempt
            && !$lp->getPreventReinit()
            && !\in_array($itemStatus, ['not attempted', 'incomplete'], true)
        ) {
            $itemView = null;
        }

        if (!$itemView instanceof CLpItemView) {
            $itemView = (new CLpItemView())
                ->setItem($item)
                ->setView($view)
                ->setViewCount($this->progressManager->getNextItemAttempt($view, $item))
                ->setStartTime(time())
                ->setTotalTime(0)
                ->setScore(0.0)
                ->setStatus('not attempted')
            ;

            $maxScore = $item->getMaxScore();
            if (null !== $maxScore && (float) $maxScore > 0.0) {
                $itemView->setMaxScore((string) $maxScore);
            }

            if (null !== $videoPosition) {
                $itemView->setVideoResumePosition($videoPosition);
            }
            $this->entityManager->persist($itemView);
        } else {
            $itemView->setStartTime(time());
        }

        if ($manualValidation || $this->shouldCompleteWhenOpened($item)) {
            $itemView->setStatus('completed');
        }

        $view->setLastItem($data->itemId);
        $this->entityManager->flush();
        $this->progressManager->synchronize($lp, $view);

        if ('final_item' === strtolower(trim($item->getItemType()))) {
            $this->finalItemManager->completeForLearner(
                $item,
                $course,
                $session,
                $user,
                $runtime->canEdit,
            );
        }
    }

    private function shouldCompleteWhenOpened(CLpItem $item): bool
    {
        return !\in_array(strtolower(trim($item->getItemType())), self::EXTERNALLY_COMPLETED_TYPES, true);
    }
}
