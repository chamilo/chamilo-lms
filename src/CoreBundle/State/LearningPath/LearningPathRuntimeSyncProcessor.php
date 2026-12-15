<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\LearningPath;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\LearningPath\LearningPathRuntimeSyncInput;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Chamilo\CourseBundle\Entity\CLpView;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProcessorInterface<LearningPathRuntimeSyncInput, void> */
final readonly class LearningPathRuntimeSyncProcessor implements ProcessorInterface
{
    use LearningPathStateHelperTrait;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private RequestStack $requestStack,
        private Security $security,
        private LearningPathRuntimeProvider $runtimeProvider,
        private LearningPathRuntimeProgressManager $progressManager,
        private CLpRepository $lpRepository,
        private CidReqHelper $cidReqHelper,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        if (!$data instanceof LearningPathRuntimeSyncInput) {
            throw new BadRequestHttpException('Learning path runtime sync data is required.');
        }

        $request = $this->requestStack->getCurrentRequest();
        if (!$request instanceof Request) {
            throw new BadRequestHttpException('Request is missing.');
        }

        $lpId = (int) ($uriVariables['lpId'] ?? 0);
        if ($lpId <= 0) {
            throw new BadRequestHttpException('Invalid learning path identifier.');
        }

        $hasVideoBookmark = null !== $data->videoResumeItemViewId || null !== $data->videoResumePosition;
        if ($hasVideoBookmark && (
            $data->itemId <= 0
            || null === $data->videoResumeItemViewId || $data->videoResumeItemViewId <= 0
            || null === $data->videoResumePosition || $data->videoResumePosition < 0
            || $data->videoResumePosition > 604800
        )) {
            throw new BadRequestHttpException('Invalid native video bookmark.');
        }

        $runtime = $this->runtimeProvider->provide(
            $operation,
            ['lpId' => $lpId],
            $data->itemId > 0 ? [...$context, 'runtime_item_id' => $data->itemId] : $context,
        );
        if ($data->itemId > 0 && $runtime->currentItemId !== $data->itemId) {
            throw new AccessDeniedHttpException('The learning path item is not available.');
        }

        $course = $this->cidReqHelper->requireDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $lp = $this->lpRepository->find($lpId);
        $user = $this->security->getUser();

        if (!$lp instanceof CLp) {
            throw new NotFoundHttpException('Learning path not found.');
        }
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Authentication is required.');
        }

        if ($hasVideoBookmark && ($runtime->canEdit || CLp::LP_TYPE !== $runtime->lpType)) {
            throw new AccessDeniedHttpException('Video bookmarks are not available for this item.');
        }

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

        if (!$view instanceof CLpView) {
            if ($hasVideoBookmark) {
                throw new ConflictHttpException('The learning path attempt is no longer active.');
            }

            return;
        }

        if ($hasVideoBookmark) {
            if (0 === $runtime->videoResumeItemViewId) {
                throw new AccessDeniedHttpException('Video bookmarks are not available for this item.');
            }
            $itemView = $this->progressManager->findLatestItemView($view, $data->itemId);
            if ($data->itemId !== (int) $view->getLastItem()
                || $data->videoResumeItemViewId !== $runtime->videoResumeItemViewId
                || !$itemView instanceof CLpItemView
                || $data->videoResumeItemViewId !== $itemView->getIid()
            ) {
                throw new ConflictHttpException('The video item attempt is no longer active.');
            }
            $itemView->setVideoResumePosition($data->videoResumePosition);
        }

        $activeItemId = $data->itemId > 0 ? $data->itemId : (int) $view->getLastItem();
        $this->progressManager->recordElapsedTime($view, $activeItemId, false);
        $this->progressManager->synchronize($lp, $view);
    }
}
