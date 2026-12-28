<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\SessionSubscriptionRequestRepository;
use Chamilo\CoreBundle\Service\SessionSubscription\SessionSubscriptionWorkflow;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestException;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestPermissions;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestSettings;
use Closure;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Data of the pages on session subscription requests. Who may do what is decided by the workflow
 * and SubscriptionRequestPermissions; every list is restricted to the current access URL.
 */
#[IsGranted('ROLE_USER')]
#[Route('/session-subscription-data')]
final class SessionSubscriptionRequestController extends AbstractController
{
    private const int PAGE_SIZE = 20;
    private const int MAX_PAGE_SIZE = 100;

    public function __construct(
        private readonly SessionSubscriptionWorkflow $workflow,
        private readonly SubscriptionRequestSettings $settings,
        private readonly SubscriptionRequestPermissions $permissions,
        private readonly SessionSubscriptionRequestRepository $requestRepository,
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly UserHelper $userHelper,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * What the catalogue shows for each session: whether it has to be requested, and the user's last request.
     */
    #[Route('/state', name: 'chamilo_core_session_subscription_state', methods: ['GET'])]
    public function state(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $ids = \array_slice(array_unique(array_map('intval', $request->query->all('sessionIds'))), 0, self::MAX_PAGE_SIZE);
        $states = [];

        if ($this->settings->isEnabled() && [] !== $ids) {
            foreach ($this->em->getRepository(Session::class)->findBy(['id' => $ids]) as $session) {
                if (!$this->settings->requiresRequest($session) || !$this->isOnCurrentAccessUrl($session)) {
                    continue;
                }

                $last = $this->requestRepository->findOneBy(
                    ['user' => $user, 'session' => $session, 'accessUrl' => $this->accessUrlHelper->getCurrent()],
                    ['id' => 'DESC'],
                );
                $states[$session->getId()] = [
                    'terms' => $this->settings->termsFor($session),
                    'full' => $this->isFull($session),
                    'requestId' => $last?->getId(),
                    'status' => $last?->getStatus(),
                ];
            }
        }

        return $this->json(['sessions' => (object) $states]);
    }

    #[Route('/requests', name: 'chamilo_core_session_subscription_request', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $payload = $request->getPayload();
        $session = $this->em->getRepository(Session::class)->find($payload->getInt('sessionId'));
        if (null === $session) {
            throw $this->createNotFoundException();
        }

        return $this->attempt(function () use ($session, $payload): array {
            $created = $this->workflow->request($this->currentUser(), $session, $payload->getBoolean('termsAccepted'));

            return ['id' => $created->getId(), 'status' => $created->getStatus()];
        }, Response::HTTP_CREATED);
    }

    #[Route('/requests/{id}/cancel', name: 'chamilo_core_session_subscription_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancel(int $id): JsonResponse
    {
        $subscriptionRequest = $this->find($id);

        return $this->attempt(function () use ($subscriptionRequest): array {
            $this->workflow->cancel($subscriptionRequest, $this->currentUser());

            return ['status' => $subscriptionRequest->getStatus()];
        });
    }

    #[Route('/requests/mine', name: 'chamilo_core_session_subscription_mine', methods: ['GET'])]
    public function mine(Request $request): JsonResponse
    {
        $query = $this->listQuery()
            ->andWhere('r.user = :user')
            ->setParameter('user', (int) $this->currentUser()->getId())
            ->orderBy('r.id', 'DESC')
        ;

        return $this->json($this->page($query, $request));
    }

    /**
     * The requests of the current user's own students waiting for their approval.
     */
    #[Route('/requests/approvals', name: 'chamilo_core_session_subscription_approvals', methods: ['GET'])]
    public function approvals(Request $request): JsonResponse
    {
        $query = $this->listQuery()
            ->innerJoin(UserRelUser::class, 'uru', Join::WITH, 'uru.user = r.user')
            ->andWhere('uru.friend = :boss')
            ->andWhere('uru.relationType = :bossRelation')
            ->andWhere('r.status = :status')
            ->setParameter('boss', (int) $this->currentUser()->getId())
            ->setParameter('bossRelation', UserRelUser::USER_RELATION_TYPE_BOSS)
            ->setParameter('status', SessionSubscriptionRequest::PENDING_BOSS)
            ->orderBy('r.id', 'ASC')
        ;

        return $this->json($this->page($query, $request));
    }

    #[Route('/requests/{id}/boss-decision', name: 'chamilo_core_session_subscription_boss_decision', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function bossDecision(int $id, Request $request): JsonResponse
    {
        return $this->decide($id, $request, $this->workflow->decideAsBoss(...));
    }

    /**
     * The queue of the sessions the current user administers, oldest request first.
     */
    #[Route('/requests/queue', name: 'chamilo_core_session_subscription_queue', methods: ['GET'])]
    public function queue(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $scope = $this->permissions->adminScope($user);
        if (SubscriptionRequestPermissions::SCOPE_NONE === $scope) {
            throw $this->createAccessDeniedException();
        }

        $query = $this->listQuery()->orderBy('r.id', 'ASC');

        if (SubscriptionRequestPermissions::SCOPE_OWN === $scope) {
            $query
                ->innerJoin('s.users', 'sa', Join::WITH, 'sa.user = :admin AND sa.relationType = :adminRelation')
                ->setParameter('admin', (int) $user->getId())
                ->setParameter('adminRelation', Session::SESSION_ADMIN)
            ;
        }

        $status = $request->query->getInt('status', SessionSubscriptionRequest::PENDING_ADMIN);
        if ($status > 0) {
            $query->andWhere('r.status = :status')->setParameter('status', $status);
        }

        $sessionId = $request->query->getInt('sessionId');
        if ($sessionId > 0) {
            $query->andWhere('s.id = :session')->setParameter('session', $sessionId);
        }

        return $this->json($this->page($query, $request));
    }

    #[Route('/requests/{id}/decision', name: 'chamilo_core_session_subscription_decision', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function decision(int $id, Request $request): JsonResponse
    {
        return $this->decide($id, $request, $this->workflow->decideAsAdmin(...));
    }

    /**
     * @param Closure(SessionSubscriptionRequest, User, bool, ?string): void $decision
     */
    private function decide(int $id, Request $request, Closure $decision): JsonResponse
    {
        $subscriptionRequest = $this->find($id);
        $payload = $request->getPayload();
        if (!$payload->has('approve')) {
            return $this->json(['errors' => ['approve']], Response::HTTP_BAD_REQUEST);
        }

        return $this->attempt(function () use ($subscriptionRequest, $payload, $decision): array {
            $decision(
                $subscriptionRequest,
                $this->currentUser(),
                $payload->getBoolean('approve'),
                $payload->getString('reason'),
            );

            return ['status' => $subscriptionRequest->getStatus()];
        });
    }

    /**
     * @param Closure(): array<string, mixed> $action
     */
    private function attempt(Closure $action, int $successStatus = Response::HTTP_OK): JsonResponse
    {
        try {
            return $this->json($action(), $successStatus);
        } catch (SubscriptionRequestException $exception) {
            $errors = array_map(
                fn (array $violation): string => vsprintf($this->translator->trans($violation[0]), $violation[1]),
                $exception->getViolations(),
            );

            return $this->json(['errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    private function find(int $id): SessionSubscriptionRequest
    {
        $subscriptionRequest = $this->requestRepository->find($id);
        if (null === $subscriptionRequest
            || $subscriptionRequest->getAccessUrl()->getId() !== $this->accessUrlHelper->getCurrent()?->getId()
        ) {
            throw $this->createNotFoundException();
        }

        return $subscriptionRequest;
    }

    private function listQuery(): QueryBuilder
    {
        return $this->requestRepository->createQueryBuilder('r')
            ->innerJoin('r.session', 's')
            ->andWhere('r.accessUrl = :accessUrl')
            ->setParameter('accessUrl', (int) $this->accessUrlHelper->getCurrent()?->getId())
        ;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    private function page(QueryBuilder $query, Request $request): array
    {
        $size = max(1, min(self::MAX_PAGE_SIZE, $request->query->getInt('itemsPerPage', self::PAGE_SIZE)));
        $total = (int) (clone $query)->select('COUNT(r.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        $query
            ->setFirstResult((max(1, $request->query->getInt('page', 1)) - 1) * $size)
            ->setMaxResults($size)
        ;

        return [
            'items' => array_map($this->normalize(...), $query->getQuery()->getResult()),
            'total' => $total,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function normalize(SessionSubscriptionRequest $request): array
    {
        $session = $request->getSession();
        $user = $request->getUser();

        return [
            'id' => $request->getId(),
            'status' => $request->getStatus(),
            'requestedAt' => $this->date($request->getRequestedAt()),
            'reason' => $request->getReason(),
            'termsAcceptedAt' => $this->date($request->getTermsAcceptedAt()),
            'user' => [
                'id' => $user->getId(),
                'fullName' => $user->getFullName(),
                'username' => $user->getUsername(),
            ],
            'session' => [
                'id' => $session->getId(),
                'title' => $session->getTitle(),
                'startDate' => $this->date($session->getAccessStartDate()),
                'endDate' => $this->date($session->getAccessEndDate()),
                'teachingHours' => $session->getTeachingHours(),
                'cost' => $session->getCost(),
                'seats' => $session->getSeats(),
                'takenSeats' => $this->workflow->countTakenSeats($session),
            ],
            'bossDecidedBy' => $request->getBossDecidedBy()?->getFullName(),
            'bossDecidedAt' => $this->date($request->getBossDecidedAt()),
            'adminDecidedBy' => $request->getAdminDecidedBy()?->getFullName(),
            'adminDecidedAt' => $this->date($request->getAdminDecidedAt()),
        ];
    }

    private function isOnCurrentAccessUrl(Session $session): bool
    {
        $accessUrlId = $this->accessUrlHelper->getCurrent()?->getId();

        return $session->getUrls()->exists(
            static fn (int $key, AccessUrlRelSession $relation): bool => $relation->getUrl()?->getId() === $accessUrlId,
        );
    }

    private function isFull(Session $session): bool
    {
        return null !== $session->getSeats() && $this->workflow->countTakenSeats($session) >= $session->getSeats();
    }

    private function date(?DateTimeInterface $date): ?string
    {
        return $date?->format(DateTimeInterface::ATOM);
    }

    private function currentUser(): User
    {
        $user = $this->userHelper->getCurrent();
        if (null === $user || User::ANONYMOUS === $user->getStatus()) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
