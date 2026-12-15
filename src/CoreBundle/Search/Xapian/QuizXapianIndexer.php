<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Search\Xapian;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\SearchEngineRef;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Doctrine\ORM\EntityManagerInterface;
use Throwable;

/**
 * Handles Xapian indexing for quizzes (exercises).
 */
final class QuizXapianIndexer
{
    public function __construct(
        private readonly XapianIndexService $xapianIndexService,
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settingsManager,
    ) {}

    /**
     * Index or reindex a quiz.
     *
     * @return int|null Xapian document id or null when indexing is skipped
     */
    public function indexQuiz(CQuiz $quiz): ?int
    {
        // Keep the disabled feature completely silent. Entity listeners also run
        // during installation/fixtures, where search is disabled by default.
        $enabled = (string) $this->settingsManager->getSetting('search.search_enabled', true);
        if ('true' !== $enabled) {
            return null;
        }

        $resourceNode = $quiz->getResourceNode();

        error_log(
            '[Xapian] indexQuiz: start for quiz id='.(string) $quiz->getIid()
            .', resource_node_id='.($resourceNode ? $resourceNode->getId() : 'null')
        );

        if (!$resourceNode instanceof ResourceNode) {
            error_log('[Xapian] indexQuiz: missing ResourceNode, skipping');

            return null;
        }

        // Resolve course and session from resource links
        [$courseId, $sessionId] = $this->resolveCourseAndSession($resourceNode);

        $title = (string) $quiz->getTitle();
        $description = (string) ($quiz->getDescription() ?? '');
        $content = trim($description);

        $fields = [
            'kind' => 'quiz',
            'tool' => 'quiz',
            'title' => $title,
            'description' => $description,
            'content' => $content,
            'resource_node_id' => (string) $resourceNode->getId(),
            'quiz_id' => (string) $quiz->getIid(),
            'course_id' => null !== $courseId ? (string) $courseId : '',
            'session_id' => null !== $sessionId ? (string) $sessionId : '',
            'xapian_data' => json_encode([
                'type' => 'exercise',
                'exercise_id' => (int) $quiz->getIid(),
                'course_id' => $courseId,
            ]),
        ];

        $terms = ['Tquiz'];
        if (null !== $courseId) {
            $terms[] = 'C'.$courseId;
        }
        if (null !== $sessionId) {
            $terms[] = 'S'.$sessionId;
        }

        $resourceNodeRef = $this->em->getReference(ResourceNode::class, (int) $resourceNode->getId());

        /** @var SearchEngineRef|null $existingRef */
        $existingRef = $this->em
            ->getRepository(SearchEngineRef::class)
            ->findOneBy(['resourceNode' => $resourceNodeRef])
        ;

        $existingDocId = $existingRef?->getSearchDid();

        try {
            $docId = $this->xapianIndexService->indexDocument(
                $fields,
                $terms,
                replaceDocumentId: $existingDocId,
            );
        } catch (Throwable $e) {
            error_log('[Xapian] indexQuiz: indexDocument() failed: '.$e->getMessage());

            return null;
        }

        if ($existingRef instanceof SearchEngineRef) {
            $existingRef->setSearchDid($docId);
        } else {
            $existingRef = new SearchEngineRef();
            $existingRef->setResourceNode($resourceNodeRef);
            $existingRef->setSearchDid($docId);
            $this->em->persist($existingRef);
        }

        $this->em->flush();

        error_log(
            '[Xapian] indexQuiz: completed with docId='.(string) $docId
            .', search_engine_ref_id='.$existingRef->getId()
        );

        return $docId;
    }

    /**
     * Delete quiz index (called on entity removal).
     */
    public function deleteQuizIndex(CQuiz $quiz): void
    {
        $resourceNode = $quiz->getResourceNode();
        if (!$resourceNode instanceof ResourceNode) {
            return;
        }

        $enabled = (string) $this->settingsManager->getSetting('search.search_enabled', true);
        if ('true' !== $enabled) {
            return;
        }

        $resourceNodeRef = $this->em->getReference(ResourceNode::class, (int) $resourceNode->getId());

        /** @var SearchEngineRef|null $ref */
        $ref = $this->em
            ->getRepository(SearchEngineRef::class)
            ->findOneBy(['resourceNode' => $resourceNodeRef])
        ;

        if (!$ref) {
            return;
        }

        try {
            $this->xapianIndexService->deleteDocument($ref->getSearchDid());
        } catch (Throwable $e) {
            error_log('[Xapian] deleteQuizIndex: deleteDocument failed: '.$e->getMessage());
        }

        $this->em->remove($ref);
        $this->em->flush();
    }

    /**
     * Resolve course and session ids from resource links.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function resolveCourseAndSession(ResourceNode $resourceNode): array
    {
        foreach ($resourceNode->getResourceLinks() as $link) {
            if (!$link instanceof ResourceLink || null !== $link->getDeletedAt()
                || null === $link->getCourse()
                || null !== $link->getGroup() || null !== $link->getUser() || null !== $link->getUserGroup()
            ) {
                continue;
            }

            $course = $link->getCourse();
            $session = $link->getSession();
            if (null !== $session && !$session->hasCourse($course)) {
                continue;
            }

            return [$course->getId(), $session?->getId()];
        }

        return [null, null];
    }
}
