<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingContextResolver;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingQueryService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Subscribes a learner to, or unsubscribes them from, courses of one of their sessions, from the learner report
 * (tracking.display_session_subscription_column). Only a user who manages the session may do it.
 */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class GlobalReportingLearnerSessionCourseController extends BaseController
{
    public function __construct(
        private readonly GlobalReportingContextResolver $contextResolver,
        private readonly GlobalReportingQueryService $queryService,
        private readonly SettingsManager $settingsManager,
        private readonly UserRepository $userRepository,
        private readonly SessionRepository $sessionRepository,
        private readonly CourseRepository $courseRepository,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly SessionSubscriptionWriter $sessionSubscriptions,
    ) {}

    #[Route('/global-reporting/learners/{userId}/session-courses', name: 'global_reporting_learner_session_courses', requirements: ['userId' => '\d+'], methods: ['POST'])]
    public function __invoke(int $userId, Request $request): JsonResponse
    {
        if ('true' !== $this->settingsManager->getSetting('tracking.display_session_subscription_column', true)) {
            throw new AccessDeniedHttpException('The session subscription column is disabled.');
        }

        $context = $this->contextResolver->resolve();
        if (
            !($context->canViewGlobalReports || $context->isStudentBoss)
            || !$this->queryService->isUserInScope($context, $userId)
        ) {
            throw new AccessDeniedHttpException('The requested learner is outside your reporting scope.');
        }

        $learner = $this->userRepository->find($userId);
        if (!$learner instanceof User) {
            throw new NotFoundHttpException('User not found.');
        }

        $payload = json_decode($request->getContent(), true);
        $payload = \is_array($payload) ? $payload : [];
        $action = (string) ($payload['action'] ?? '');
        if (!\in_array($action, ['subscribe', 'unsubscribe'], true)) {
            throw new BadRequestHttpException('Unknown action.');
        }

        $sessionId = (int) ($payload['sessionId'] ?? 0);
        $session = $sessionId > 0 ? $this->sessionRepository->find($sessionId) : null;
        if (
            !$session instanceof Session
            || !$session->hasUserInSession($learner, Session::STUDENT)
            || !$this->sessionAccessHelper->canManageId($sessionId)
        ) {
            throw new AccessDeniedHttpException('You cannot manage the subscriptions of this session.');
        }

        // Only the courses of this session are kept from the posted ids.
        $courses = [];
        foreach (array_unique(array_map('intval', (array) ($payload['courseIds'] ?? []))) as $courseId) {
            $course = $courseId > 0 ? $this->courseRepository->find($courseId) : null;
            if ($course instanceof Course && $session->hasCourse($course)) {
                $courses[] = $course;
            }
        }
        if ([] === $courses) {
            throw new BadRequestHttpException('No items selected.');
        }

        foreach ($courses as $course) {
            if ('subscribe' === $action) {
                $denial = $this->sessionSubscriptions->subscribeStudentsToCourse([$userId], (int) $course->getId(), $sessionId);
                if (null !== $denial) {
                    throw new BadRequestHttpException($denial);
                }

                continue;
            }

            $this->sessionSubscriptions->removeUsersFromCourse([$userId], (int) $course->getId(), $sessionId, Session::STUDENT);
        }

        return $this->json(['updated' => \count($courses)]);
    }
}
