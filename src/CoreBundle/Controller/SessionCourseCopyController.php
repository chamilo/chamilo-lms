<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\SessionCourseCopyHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CourseBundle\Component\CourseCopy\CourseBuilder;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * Copy of the current session course into the same course in another session, for session coaches.
 * Port of the 1.11.x coach maintenance page (coursecopy/copy_course_session_selected.php).
 */
#[IsGranted('ROLE_CURRENT_COURSE_SESSION_TEACHER')]
#[Route('/course_maintenance/{node}/session_copy', name: 'cm_session_copy_', requirements: ['node' => '\d+'])]
class SessionCourseCopyController extends AbstractController
{
    public function __construct(
        private readonly SessionCourseCopyHelper $sessionCourseCopyHelper,
        private readonly CidReqHelper $cidReqHelper,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    #[Route('/options', name: 'options', methods: ['GET'])]
    public function options(int $node): JsonResponse
    {
        [$user, $course, $origin, $url] = $this->getContext();

        $sessions = array_map(
            static fn (Session $session): array => ['id' => (int) $session->getId(), 'title' => $session->getTitle()],
            $this->sessionCourseCopyHelper->getDestinationSessions($user, $course, $origin, $url),
        );

        return $this->json([
            'origin' => [
                'session' => ['id' => (int) $origin->getId(), 'title' => $origin->getTitle()],
                'course' => ['code' => $course->getCode(), 'title' => $course->getTitle()],
            ],
            'sessions' => $sessions,
        ]);
    }

    #[Route('/execute', name: 'execute', methods: ['POST'])]
    public function execute(int $node, Request $request, EntityManagerInterface $em): JsonResponse
    {
        [$user, $course, $origin, $url] = $this->getContext();

        $payload = json_decode((string) $request->getContent(), true);
        $destinationId = \is_array($payload) ? (int) ($payload['destinationSessionId'] ?? 0) : 0;
        $destination = $destinationId > 0 ? $em->find(Session::class, $destinationId) : null;

        if (!$destination instanceof Session
            || !$this->sessionCourseCopyHelper->isValidDestination($user, $course, $origin, $destination, $url)
        ) {
            throw new AccessDeniedException('The destination session is not allowed.');
        }

        try {
            $builder = new CourseBuilder();
            $legacyCourse = $builder->build((int) $origin->getId(), $course->getCode());

            $restorer = new CourseRestorer($legacyCourse);
            $restorer->isCopy = true;
            $restorer->restore($course->getCode(), (int) $destination->getId());
        } catch (Throwable) {
            return $this->json(['error' => 'Copy failed'], 500);
        }

        return $this->json([
            'ok' => true,
            // The errors themselves are in the PHP error log (COURSE_RESTORE), not sent to the browser.
            'failedTools' => $restorer->getFailedTools(),
            'scormImportDisabled' => $restorer->isScormImportDisabled(),
            'gradebookKept' => $restorer->isGradebookKept(),
        ]);
    }

    /**
     * @return array{User, Course, Session, AccessUrl}
     */
    private function getContext(): array
    {
        $user = $this->userHelper->getCurrent();
        $course = $this->cidReqHelper->getDoctrineCourseEntity();
        $session = $this->cidReqHelper->getDoctrineSessionEntity();
        $url = $this->accessUrlHelper->getCurrent();

        if (!$user instanceof User
            || !$course instanceof Course
            || !$url instanceof AccessUrl
            || !$this->sessionCourseCopyHelper->canCopyFrom($course, $session)
        ) {
            throw new AccessDeniedException();
        }

        \assert($session instanceof Session);

        return [$user, $course, $session, $url];
    }
}
