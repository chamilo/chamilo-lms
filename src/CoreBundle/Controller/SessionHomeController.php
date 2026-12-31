<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\SessionLabelHelper;
use Chamilo\CoreBundle\Security\Authorization\Voter\SessionVoter;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingContextResolver;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingSectionQueryService;
use Chamilo\CoreBundle\Service\Session\SessionHome;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Security as LegacySecurity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The page of a session for its users.
 */
#[IsGranted('ROLE_USER')]
final class SessionHomeController extends AbstractController
{
    public function __construct(
        private readonly SessionHome $sessionHome,
        private readonly SessionLabelHelper $sessionLabel,
        private readonly SettingsManager $settingsManager,
        private readonly GlobalReportingContextResolver $reportingContext,
        private readonly GlobalReportingSectionQueryService $reportingSections,
    ) {}

    #[Route('/session-home-data/{id}', name: 'session_home_data', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted(SessionVoter::VIEW, subject: 'session')]
    public function data(Session $session, #[CurrentUser] User $user): JsonResponse
    {
        $isAdmin = $this->isGranted('ROLE_ADMIN');
        $courses = $this->sessionHome->getCourses($session, $user, $isAdmin);
        if ([] === $courses) {
            throw $this->createAccessDeniedException();
        }

        // The platform can send the users to the only course of a session.
        if ('2' === (string) $this->settingsManager->getSetting('session.courses_list_session_title_link', true)
            && 1 === $session->getCourses()->count()
        ) {
            return $this->response(['redirectUrl' => $this->sessionHome->getCourseUrl($courses[0], $session)]);
        }

        $showDescription = $session->getShowDescription()
            && 'true' === $this->settingsManager->getSetting('session.show_session_description', true);

        return $this->response([
            'id' => $session->getId(),
            'title' => $session->getTitle(),
            'duration' => (int) $session->getDuration(),
            'dates' => $this->sessionLabel->getDates($session)['access'],
            'description' => $showDescription ? LegacySecurity::remove_XSS((string) $session->getDescription()) : '',
            'editUrl' => $isAdmin ? '/admin/session-edit?id_session='.$session->getId() : null,
            'sessions' => $this->sessionHome->getTutoredSessions($user),
            'hiddenTabs' => $this->sessionHome->getHiddenTabs(),
            'hiddenColumns' => $this->sessionHome->getHiddenStatisticsColumns(),
            ...$this->sessionHome->getContent($session, $user, $courses),
        ]);
    }

    /**
     * The tests, learning paths and skills of the current user in one course of the session.
     */
    #[Route('/session-home-data/{id}/course/{courseId}', name: 'session_home_course_data', requirements: ['id' => '\d+', 'courseId' => '\d+'], methods: ['GET'])]
    #[IsGranted(SessionVoter::VIEW, subject: 'session')]
    public function course(Session $session, int $courseId, #[CurrentUser] User $user): JsonResponse
    {
        if (!\in_array($courseId, $this->sessionHome->getSubscribedCourseIds($session, $user), true)) {
            throw $this->createAccessDeniedException();
        }

        return $this->response([
            'sections' => $this->reportingSections->getOwnCourseDetail($this->reportingContext->resolve(), $courseId, (int) $session->getId()),
        ]);
    }

    private function response(array $data): JsonResponse
    {
        return $this->json($data, 200, ['Cache-Control' => 'private, no-store']);
    }
}
