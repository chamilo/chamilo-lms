<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionSubscriptionRequestRepository;
use Chamilo\CoreBundle\Service\SessionSubscription\SessionSubscriptionWorkflow;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestException;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestLink;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The page behind the link sent to a student boss. It needs no login: the signature of the link is the
 * authorization, for that boss and that request only. Following the link changes nothing (mail scanners
 * follow links); only the POST decides.
 */
#[Route('/session-subscription-link-data/{id}', requirements: ['id' => '\d+'])]
final class SessionSubscriptionLinkController extends AbstractController
{
    public function __construct(
        private readonly SubscriptionRequestLink $link,
        private readonly SessionSubscriptionWorkflow $workflow,
        private readonly SessionSubscriptionRequestRepository $requestRepository,
        private readonly UserRepository $userRepository,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route('', name: 'chamilo_core_session_subscription_link', methods: ['GET'])]
    public function show(int $id, Request $request): JsonResponse
    {
        [$subscriptionRequest] = $this->resolve($id, $request);

        return $this->json([
            'status' => $subscriptionRequest->getStatus(),
            'learner' => $subscriptionRequest->getUser()->getFullName(),
            'session' => $subscriptionRequest->getSession()->getTitle(),
        ]);
    }

    #[Route('', name: 'chamilo_core_session_subscription_link_decision', methods: ['POST'])]
    public function decide(int $id, Request $request): JsonResponse
    {
        [$subscriptionRequest, $boss] = $this->resolve($id, $request);
        $payload = $request->getPayload();
        if (!$payload->has('approve')) {
            return $this->json(['errors' => ['approve']], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->workflow->decideAsBoss(
                $subscriptionRequest,
                $boss,
                $payload->getBoolean('approve'),
                $payload->getString('reason'),
            );
        } catch (SubscriptionRequestException $exception) {
            $errors = array_map(
                fn (array $violation): string => vsprintf($this->translator->trans($violation[0]), $violation[1]),
                $exception->getViolations(),
            );

            return $this->json(['errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['status' => $subscriptionRequest->getStatus()]);
    }

    /**
     * Every failure answers the same, so the link says nothing about which requests exist.
     *
     * @return array{SessionSubscriptionRequest, User}
     */
    private function resolve(int $id, Request $request): array
    {
        $bossId = $request->query->getInt('boss');
        $valid = $this->link->isValid(
            $id,
            $bossId,
            $request->query->getInt('expires'),
            $request->query->getString('signature'),
        );
        $subscriptionRequest = $valid ? $this->requestRepository->find($id) : null;
        $boss = $valid ? $this->userRepository->find($bossId) : null;

        if (!$subscriptionRequest instanceof SessionSubscriptionRequest
            || !$boss instanceof User
            || !$boss->isActive()
            || !$this->userRepository->isUserBossOfStudent((int) $subscriptionRequest->getUser()->getId(), $bossId)
            || $subscriptionRequest->getAccessUrl()->getId() !== $this->accessUrlHelper->getCurrent()?->getId()
        ) {
            throw $this->createNotFoundException();
        }

        return [$subscriptionRequest, $boss];
    }
}
