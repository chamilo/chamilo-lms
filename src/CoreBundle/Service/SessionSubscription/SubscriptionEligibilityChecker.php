<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\SessionSubscription;

use Category;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\SessionSubscriptionRequest;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\SessionSubscriptionRequestRepository;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The optional rules a learner must pass to request a session, checked again at approval.
 * Every rule that is set applies.
 */
final class SubscriptionEligibilityChecker
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SubscriptionRequestSettings $settings,
        private readonly SessionSubscriptionRequestRepository $requestRepository,
    ) {}

    /**
     * @param SessionSubscriptionRequest|null $current the request being approved, so it is not counted twice
     *
     * @return list<array{string, list<int|float|string>}>
     */
    public function getViolations(User $user, Session $session, ?SessionSubscriptionRequest $current = null): array
    {
        $violations = [];
        $maxSessions = $this->settings->maxSessions();
        $maxHours = $this->settings->maxHours();
        $maxCost = $this->settings->maxCost();

        if ($maxSessions > 0 || $maxHours > 0 || $maxCost > 0) {
            // The sessions of the year in which the requested one starts, the requested one included.
            $sessions = $this->getSessionsOfTheYear($user, $session, $current);

            if ($maxSessions > 0 && \count($sessions) > $maxSessions) {
                $violations[] = ['You cannot take more than %s sessions per year.', [$maxSessions]];
            }

            $hours = array_sum(array_map(static fn (Session $s): int => (int) $s->getTeachingHours(), $sessions));
            if ($maxHours > 0 && $hours > $maxHours) {
                $violations[] = ['You cannot take more than %s teaching hours per year.', [$maxHours]];
            }

            $cost = array_sum(array_map(static fn (Session $s): float => (float) $s->getCost(), $sessions));
            if ($maxCost > 0 && round($cost, 2) > $maxCost) {
                $violations[] = ['The cost of your sessions cannot be more than %s per year.', [$maxCost]];
            }
        }

        $induction = $session->getInductionSession();
        if (null !== $induction && $this->settings->requiresInduction() && !$this->hasPassed($user, $induction)) {
            $violations[] = ['You have to complete the session "%s" first.', [$induction->getTitle()]];
        }

        return $violations;
    }

    /**
     * @return array<int, Session> the learner's sessions, the pending ones and the requested one
     */
    private function getSessionsOfTheYear(User $user, Session $requested, ?SessionSubscriptionRequest $current): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $reference = $requested->getAccessStartDate() ?? $now;
        [$month, $day] = $this->settings->yearStart();
        $start = DateTimeImmutable::createFromInterface($reference)->setDate((int) $reference->format('Y'), $month, $day)->setTime(0, 0);
        if ($start > $reference) {
            $start = $start->modify('-1 year');
        }
        $end = $start->modify('+1 year');
        $inYear = static fn (DateTimeInterface $date): bool => $date >= $start && $date < $end;

        $sessions = [(int) $requested->getId() => $requested];

        $subscriptions = $this->em->getRepository(SessionRelUser::class)->findBy([
            'user' => $user,
            'relationType' => Session::STUDENT,
        ]);
        foreach ($subscriptions as $subscription) {
            $session = $subscription->getSession();
            if ($inYear($session->getAccessStartDate() ?? $subscription->getRegisteredAt())) {
                $sessions[(int) $session->getId()] = $session;
            }
        }

        $pending = $this->requestRepository->findBy(['user' => $user, 'status' => SessionSubscriptionRequest::PENDING]);
        foreach ($pending as $request) {
            $session = $request->getSession();
            if ($request !== $current && $inYear($session->getAccessStartDate() ?? $request->getRequestedAt())) {
                $sessions[(int) $session->getId()] = $session;
            }
        }

        return $sessions;
    }

    /**
     * Passed means: subscribed as learner, and the gradebook of every course of the session passed.
     */
    private function hasPassed(User $user, Session $session): bool
    {
        if (!$session->hasUserInSession($user, Session::STUDENT) || $session->getCourses()->isEmpty()) {
            return false;
        }

        foreach ($session->getCourses() as $relation) {
            $category = $this->em->getRepository(GradebookCategory::class)->findOneBy([
                'course' => $relation->getCourse(),
                'session' => $session,
                'parent' => null,
            ]);

            if (null === $category || !Category::userFinishedCourse(
                (int) $user->getId(),
                $category,
                true,
                (int) $relation->getCourse()->getId(),
                (int) $session->getId(),
            )) {
                return false;
            }
        }

        return true;
    }
}
