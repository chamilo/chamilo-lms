<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Service\Resource\CourseResourceHistoryService;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Saved versions of the course resources. The course context comes from CidReqHelper, i.e.
 * whatever CidReqListener resolved and authorized this request for (cid, legacy cidReq or
 * id_session), never read again from the query string.
 */
#[IsGranted('ROLE_USER')]
#[Route('/api/resource-history')]
final readonly class ResourceHistoryController
{
    public function __construct(
        private CourseResourceHistoryService $history,
        private CidReqHelper $cidReqHelper,
    ) {}

    #[Route('', name: 'resource_history_resources', methods: ['GET'], priority: 20)]
    public function resources(Request $request): JsonResponse
    {
        return $this->reply($this->history->resources(
            $this->course(),
            $this->sessionId(),
            // The course maintenance covers the course and all its groups.
            $request->query->getBoolean('allGroups') ? null : $this->groupId(),
            $request->query->getString('tool'),
            ...$this->page($request),
        ));
    }

    #[Route('/resource/{nodeId}', name: 'resource_history_versions', requirements: ['nodeId' => '[1-9]\d*'], methods: ['GET'], priority: 20)]
    public function versions(int $nodeId, Request $request): JsonResponse
    {
        return $this->reply($this->history->versions($this->course(), $this->sessionId(), $nodeId, ...$this->page($request)));
    }

    #[Route('/{id}', name: 'resource_history_view', requirements: ['id' => '[1-9]\d*'], methods: ['GET'], priority: 20)]
    public function view(int $id): JsonResponse
    {
        return $this->reply($this->history->view($this->course(), $this->sessionId(), $id));
    }

    #[Route('/{id}/restore', name: 'resource_history_restore', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 20)]
    public function restore(int $id, Request $request): JsonResponse
    {
        try {
            $expected = $request->toArray()['currentSha256'] ?? null;
        } catch (JsonException) {
            $expected = null;
        }
        if (!\is_string($expected) || 1 !== preg_match('/^[a-f0-9]{64}$/', $expected)) {
            throw new BadRequestHttpException('The current version is required.');
        }

        try {
            $this->history->restore($this->course(), $this->sessionId(), $id, $expected);
        } catch (InvalidArgumentException $exception) {
            throw new ConflictHttpException('This resource cannot be restored.', $exception);
        }

        return $this->reply(['restored' => true]);
    }

    /**
     * @return array{int, int}
     */
    private function page(Request $request): array
    {
        return [max(1, $request->query->getInt('page', 1)), min(100, max(1, $request->query->getInt('itemsPerPage', 20)))];
    }

    /**
     * The course, session and group come from the context CidReqListener resolved and
     * authorized for this request (cid, legacy cidReq or id_session), never read again from
     * the query string: ROLE_CURRENT_COURSE_SESSION_TEACHER is only granted for that context,
     * so a coach of a session must not reach the base course's history through a mismatch.
     */
    private function course(): Course
    {
        return $this->cidReqHelper->requireDoctrineCourseEntity();
    }

    private function sessionId(): int
    {
        return $this->cidReqHelper->getSessionId() ?? 0;
    }

    private function groupId(): int
    {
        return $this->cidReqHelper->getGroupId() ?? 0;
    }

    private function reply(array $data): JsonResponse
    {
        return new JsonResponse($data, headers: ['Cache-Control' => 'private, no-store']);
    }
}
