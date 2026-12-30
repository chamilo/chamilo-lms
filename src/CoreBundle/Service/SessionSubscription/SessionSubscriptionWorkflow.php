<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\SessionSubscription;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\SessionCatalogueSubscriptionHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionSubscriptionRequestRepository;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Closure;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Every change of a subscription request goes through here.
 */
final class SessionSubscriptionWorkflow
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SubscriptionRequestSettings $settings,
        private readonly SubscriptionRequestPermissions $permissions,
        private readonly SubscriptionEligibilityChecker $eligibility,
        private readonly SessionSubscriptionRequestRepository $requestRepository,
        private readonly SessionCatalogueSubscriptionHelper $catalogueHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly UserRepository $userRepository,
        private readonly SubscriptionRequestNotifier $notifier,
        private readonly SessionSubscriptionWriter $sessionSubscriptions,
    ) {}

    /**
     * Whether the user can be offered to request this session. Eligibility rules are only checked on the request.
     */
    public function isRequestable(User $user, Session $session): bool
    {
        return $this->isOffered($user, $session) && !$this->isOver($session);
    }

    public function request(User $user, Session $session, bool $termsAccepted = false): SessionSubscriptionRequest
    {
        $accessUrl = $this->accessUrlHelper->getCurrent();

        if (null === $accessUrl || !$this->isOffered($user, $session)) {
            throw SubscriptionRequestException::because('This session cannot be requested.');
        }

        if ($this->isOver($session)) {
            throw SubscriptionRequestException::because('This session is over.');
        }

        $terms = $this->settings->termsFor($session);
        if ('' !== $terms && !$termsAccepted) {
            throw SubscriptionRequestException::because('You have to accept the terms first.');
        }

        $created = $this->transactional(function () use ($user, $session, $accessUrl, $terms): SessionSubscriptionRequest {
            // One request at a time per learner, so two of them cannot both pass the rules.
            $this->em->lock($user, LockMode::PESSIMISTIC_WRITE);

            if ($this->isSubscribed($user, $session)) {
                throw SubscriptionRequestException::because('You are already subscribed to this session.');
            }

            if (null !== $this->requestRepository->findPending($user, $session, $accessUrl)) {
                throw SubscriptionRequestException::because('You already have a pending request for this session.');
            }

            $violations = $this->eligibility->getViolations($user, $session);
            if ([] !== $violations) {
                throw new SubscriptionRequestException($violations);
            }

            $request = new SessionSubscriptionRequest($user, $session, $accessUrl, $this->firstStatus($user, $session));
            if ('' !== $terms) {
                $request->acceptTerms($terms);
            }
            $this->em->persist($request);
            $this->em->flush();

            return $request;
        });
        $this->notifier->requested($created);

        return $created;
    }

    public function cancel(SessionSubscriptionRequest $request, User $user): void
    {
        if ($request->getUser()->getId() !== $user->getId() || !$request->isPending()) {
            throw SubscriptionRequestException::because('This request cannot be cancelled.');
        }

        $request->cancel();
        $this->em->flush();
    }

    public function decideAsBoss(SessionSubscriptionRequest $request, User $boss, bool $approve, ?string $reason = null): void
    {
        $this->transactional(function () use ($request, $boss, $approve, $reason): void {
            $this->lockAndReload($request);

            if (!$this->settings->isEnabled()
                || SessionSubscriptionRequest::PENDING_BOSS !== $request->getStatus()
                || !$this->permissions->canDecideAsBoss($boss, $request)
            ) {
                throw SubscriptionRequestException::because('You cannot decide on this request.');
            }

            $request->decideAsBoss($boss, $approve, $this->cleanReason($reason));
            $this->em->flush();
        });

        if ($approve) {
            $this->notifier->bossApproved($request);

            return;
        }
        $this->notifier->decided($request);
    }

    public function decideAsAdmin(SessionSubscriptionRequest $request, User $admin, bool $approve, ?string $reason = null): void
    {
        $this->transactional(function () use ($request, $admin, $approve, $reason): void {
            $this->lockAndReload($request);

            if (!$this->settings->isEnabled()
                || SessionSubscriptionRequest::PENDING_ADMIN !== $request->getStatus()
                || !$this->permissions->canDecideAsAdmin($admin, $request)
            ) {
                throw SubscriptionRequestException::because('You cannot decide on this request.');
            }

            if ($approve) {
                $this->subscribe($request);
            }

            $request->decideAsAdmin($admin, $approve, $this->cleanReason($reason));
            $this->em->flush();
        });
        $this->notifier->decided($request);
    }

    public function countTakenSeats(Session $session): int
    {
        return $this->em->getRepository(SessionRelUser::class)->count([
            'session' => $session,
            'relationType' => Session::STUDENT,
        ]);
    }

    /**
     * Not EntityManager::wrapInTransaction(): that one closes the entity manager on any exception,
     * and refusing a request is an ordinary outcome here.
     *
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     */
    private function transactional(Closure $operation): mixed
    {
        return $this->em->getConnection()->transactional(static fn () => $operation());
    }

    private function subscribe(SessionSubscriptionRequest $request): void
    {
        $user = $request->getUser();
        $session = $request->getSession();

        if ($this->isSubscribed($user, $session)) {
            return;
        }

        $seats = $session->getSeats();
        if (null !== $seats && $this->countTakenSeats($session) >= $seats) {
            throw SubscriptionRequestException::because('There is no free seat in this session.');
        }

        $violations = $this->eligibility->getViolations($user, $session, $request);
        if ([] !== $violations) {
            throw new SubscriptionRequestException($violations);
        }

        if (!$this->sessionSubscriptions->subscribeStudents((int) $session->getId(), [(int) $user->getId()])) {
            throw SubscriptionRequestException::because('The user could not be subscribed to the session.');
        }
    }

    /**
     * Locks the session, so that two approvals cannot take the same seat, then reads the request again.
     */
    private function lockAndReload(SessionSubscriptionRequest $request): void
    {
        $this->em->lock($request->getSession(), LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($request, LockMode::PESSIMISTIC_WRITE);
    }

    private function isOffered(User $user, Session $session): bool
    {
        $accessUrl = $this->accessUrlHelper->getCurrent();

        return null !== $accessUrl && $this->settings->requiresRequest($session)
            && $this->isOnAccessUrl($session, $accessUrl)
            && $this->catalogueHelper->isOpenToUser($session, $user);
    }

    private function isOver(Session $session): bool
    {
        $endDate = $session->getAccessEndDate();

        return null !== $endDate && $endDate < new DateTime('now', new DateTimeZone('UTC'));
    }

    private function isOnAccessUrl(Session $session, AccessUrl $accessUrl): bool
    {
        foreach ($session->getUrls() as $relation) {
            if ($relation->getUrl()?->getId() === $accessUrl->getId()) {
                return true;
            }
        }

        return false;
    }

    private function firstStatus(User $user, Session $session): int
    {
        if (Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN !== $session->getSubscriptionRequestMode()) {
            return SessionSubscriptionRequest::PENDING_ADMIN;
        }

        if ([] !== $this->userRepository->getStudentBosses($user)) {
            return SessionSubscriptionRequest::PENDING_BOSS;
        }

        if ($this->settings->blocksLearnersWithoutBoss()) {
            throw SubscriptionRequestException::because('You have no student boss to approve your request.');
        }

        return SessionSubscriptionRequest::PENDING_ADMIN;
    }

    private function isSubscribed(User $user, Session $session): bool
    {
        return $this->em->getRepository(SessionRelUser::class)->count([
            'session' => $session,
            'user' => $user,
            'relationType' => Session::STUDENT,
        ]) > 0;
    }

    private function cleanReason(?string $reason): ?string
    {
        $reason = trim((string) $reason);

        return '' === $reason ? null : mb_substr($reason, 0, 1000);
    }
}
