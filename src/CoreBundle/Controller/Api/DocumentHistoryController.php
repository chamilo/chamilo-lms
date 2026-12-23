<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Service\Document\DocumentHistoryService;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Saved versions of the course documents. The course context comes from cid, sid and gid.
 */
#[IsGranted('ROLE_USER')]
#[Route('/api/document-history')]
final readonly class DocumentHistoryController
{
    public function __construct(
        private DocumentHistoryService $history,
        private EntityManagerInterface $em,
    ) {}

    #[Route('', name: 'document_history_documents', methods: ['GET'], priority: 20)]
    public function documents(Request $request): JsonResponse
    {
        return $this->reply($this->history->documents(
            $this->course($request),
            $request->query->getInt('sid'),
            $request->query->getInt('gid'),
            max(1, $request->query->getInt('page', 1)),
            min(100, max(1, $request->query->getInt('itemsPerPage', 20))),
        ));
    }

    #[Route('/document/{documentId}', name: 'document_history_versions', requirements: ['documentId' => '[1-9]\d*'], methods: ['GET'], priority: 20)]
    public function versions(int $documentId, Request $request): JsonResponse
    {
        return $this->reply($this->history->versions(
            $this->course($request),
            $request->query->getInt('sid'),
            $request->query->getInt('gid'),
            $documentId,
            max(1, $request->query->getInt('page', 1)),
            min(100, max(1, $request->query->getInt('itemsPerPage', 20))),
        ));
    }

    #[Route('/{id}', name: 'document_history_view', requirements: ['id' => '[1-9]\d*'], methods: ['GET'], priority: 20)]
    public function view(int $id, Request $request): JsonResponse
    {
        return $this->reply($this->history->view($this->course($request), $request->query->getInt('sid'), $request->query->getInt('gid'), $id));
    }

    #[Route('/{id}/restore', name: 'document_history_restore', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 20)]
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
            $this->history->restore($this->course($request), $request->query->getInt('sid'), $request->query->getInt('gid'), $id, $expected);
        } catch (InvalidArgumentException $exception) {
            throw new ConflictHttpException('This document cannot be restored.', $exception);
        }

        return $this->reply(['restored' => true]);
    }

    private function course(Request $request): Course
    {
        $course = $this->em->find(Course::class, $request->query->getInt('cid'));
        if (!$course instanceof Course) {
            throw new AccessDeniedHttpException();
        }

        return $course;
    }

    private function reply(array $data): JsonResponse
    {
        return new JsonResponse($data, headers: ['Cache-Control' => 'private, no-store']);
    }
}
