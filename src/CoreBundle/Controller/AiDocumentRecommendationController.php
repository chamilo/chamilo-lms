<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AiDocumentRecommendation;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Ai\AiDocumentRecommendationPreview;
use Chamilo\CoreBundle\Service\Ai\AiDocumentRecommendationService;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

#[IsGranted('ROLE_USER')]
#[Route('/ai/document-recommendations')]
final class AiDocumentRecommendationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AiDocumentRecommendationService $recommendations,
        private readonly AiDocumentRecommendationPreview $preview,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('', name: 'chamilo_ai_document_recommendation_list', methods: ['GET'])]
    public function index(Request $request): Response
    {
        [$course, $session, $user] = $this->context($request);
        $criteria = ['course' => $course, 'session' => $session, 'author' => $user];
        $documentId = $request->query->getInt('documentId');
        if ($documentId > 0) {
            $criteria['document'] = $documentId;
        }
        $page = max(1, min(100000, $request->query->getInt('page', 1)));
        $pageSize = 30;
        $repository = $this->em->getRepository(AiDocumentRecommendation::class);
        $rows = $repository->findBy($criteria, ['id' => 'DESC'], $pageSize + 1, ($page - 1) * $pageSize);
        $hasNext = \count($rows) > $pageSize;
        $records = [];
        foreach (\array_slice($rows, 0, $pageSize) as $record) {
            try {
                $this->recommendations->assertRecordAccess($record, $course, $session, $user, false);
                $records[] = $record;
            } catch (AccessDeniedException|ConflictHttpException|InvalidArgumentException) {
                // Do not show metadata of a resource that is no longer in this user's scope.
            }
        }

        return $this->privateResponse('@ChamiloCore/Course/ai_document_recommendations.html.twig', [
            'course' => $course,
            'context' => $this->contextParameters($course, $session),
            'records' => $records,
            'document_id' => $documentId,
            'page' => $page,
            'has_next' => $hasNext,
        ]);
    }

    #[Route('/{id}', name: 'chamilo_ai_document_recommendation_review', requirements: ['id' => '[1-9]\d*'], methods: ['GET', 'POST'])]
    public function review(int $id, Request $request): Response
    {
        [$course, $session, $user] = $this->context($request);
        $record = $this->em->find(AiDocumentRecommendation::class, $id);
        if (!$record instanceof AiDocumentRecommendation || $record->getAuthor()->getId() !== $user->getId()
            || $record->getCourse()->getId() !== $course->getId()
            || ($record->getSession()?->getId() ?? 0) !== ($session?->getId() ?? 0)) {
            throw $this->createNotFoundException();
        }

        try {
            $file = $this->recommendations->assertRecordAccess($record, $course, $session, $user, false);
        } catch (InvalidArgumentException $exception) {
            throw new ConflictHttpException('The document is no longer eligible for AI editing.', $exception);
        }
        $context = $this->contextParameters($course, $session);
        $tokenId = 'ai_document_recommendation_'.$id;
        $enabled = $this->recommendations->canUseContext($course, $session, $record->getSource());
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$enabled || !$this->isCsrfTokenValid($tokenId, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $version = $request->request->getInt('version');
            $action = $request->request->getString('action');

            try {
                if (\in_array($action, ['apply', 'restore'], true) && '1' !== $request->request->getString('confirmed')) {
                    throw new InvalidArgumentException('Explicit confirmation is required.');
                }
                match ($action) {
                    'preview' => $this->recommendations->generatePreview($record, $course, $session, $user, $request->request->all('selected'), $version),
                    'apply' => $this->recommendations->apply($record, $course, $session, $user, $version),
                    'restore' => $this->recommendations->apply($record, $course, $session, $user, $version, true),
                    default => throw new InvalidArgumentException('Invalid request parameters.'),
                };

                return $this->redirectToRoute('chamilo_ai_document_recommendation_review', ['id' => $id, ...$context], Response::HTTP_SEE_OTHER);
            } catch (AccessDeniedException $exception) {
                throw $exception;
            } catch (ConflictHttpException|InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            } catch (Throwable $exception) {
                $this->logger->error('AI document recommendation operation failed.', ['recordId' => $id, 'action' => $action, 'exceptionClass' => $exception::class]);
                $error = str_contains(strtolower($exception->getMessage()), 'daily ai token limit')
                    ? 'Your AI token limit has been reached.'
                    : 'The operation could not be completed. Check the document and its history before trying again.';
            }
            // A failed ORM transaction may close the manager; use a fresh request.
            $this->addFlash('ai_document_recommendation_error', $error);

            return $this->redirectToRoute('chamilo_ai_document_recommendation_review', ['id' => $id, ...$context], Response::HTTP_SEE_OTHER);
        }

        try {
            $current = $this->recommendations->readHtml($record->getDocument(), $file);
        } catch (InvalidArgumentException $exception) {
            throw new ConflictHttpException('The document is no longer eligible for AI editing.', $exception);
        }

        try {
            [$original, $proposed] = $record->readPreview($file);
        } catch (LogicException|RuntimeException $exception) {
            throw new ConflictHttpException('The recommendation history is unavailable.', $exception);
        }
        $expected = 'applied' === $record->getStatus() && null !== $proposed
            ? hash('sha256', $proposed)
            : $record->getOriginalSha256();
        $stale = !hash_equals($expected, hash('sha256', $current));

        return $this->privateResponse('@ChamiloCore/Course/ai_document_recommendation_review.html.twig', [
            'record' => $record,
            'context' => $context,
            'csrf_token_id' => $tokenId,
            'enabled' => $enabled,
            'stale' => $stale,
            'errors' => array_unique($request->getSession()->getFlashBag()->get('ai_document_recommendation_error')),
            'originalHtml' => $original,
            'proposedHtml' => $proposed,
            'comparison' => null !== $original && null !== $proposed
                ? $this->preview->compare($original, $proposed)
                : null,
        ]);
    }

    /**
     * @return array{Course, ?Session, User}
     */
    private function context(Request $request): array
    {
        $course = $this->em->find(Course::class, $request->query->getInt('cid'));
        $sessionId = $request->query->getInt('sid');
        $session = $sessionId > 0 ? $this->em->find(Session::class, $sessionId) : null;
        $user = $this->getUser();
        if (!$course instanceof Course || !$user instanceof User || $sessionId < 0 || ($sessionId > 0 && !$session instanceof Session)
            || !$this->recommendations->canUseContext($course, $session, AiDocumentRecommendationService::CONTENT_SOURCE, false)) {
            throw $this->createAccessDeniedException();
        }

        return [$course, $session, $user];
    }

    /**
     * @return array{cid: int, sid: int, gid: int}
     */
    private function contextParameters(Course $course, ?Session $session): array
    {
        return ['cid' => (int) $course->getId(), 'sid' => (int) ($session?->getId() ?? 0), 'gid' => 0];
    }

    private function privateResponse(string $template, array $parameters): Response
    {
        $response = $this->render($template, $parameters);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
