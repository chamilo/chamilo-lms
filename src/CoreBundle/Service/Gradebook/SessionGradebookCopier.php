<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSessionDuplicator;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Copies the gradebook of a course, without its results, to one of its sessions.
 */
final readonly class SessionGradebookCopier
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AssignmentSessionDuplicator $assignmentDuplicator,
        private GradebookCertificateGenerator $certificateGenerator,
        private UserHelper $userHelper,
        private LoggerInterface $logger,
    ) {}

    /**
     * Copies the categories, links and evaluations. The assignments get their own copy in the session.
     *
     * When the session already has a gradebook for the course, only what it does not have is added to it.
     *
     * @return list<array{base: GradebookCategory, copy: GradebookCategory}> the main category is the first one
     */
    public function copy(Course $course, Session $session): array
    {
        $repository = $this->entityManager->getRepository(GradebookCategory::class);
        $categories = $repository->findBy(['course' => $course, 'session' => null], ['id' => 'ASC']);
        // The main one first.
        usort($categories, static fn (GradebookCategory $a, GradebookCategory $b): int => (null !== $a->getParent()) <=> (null !== $b->getParent()));

        $existing = $repository->findBy(['course' => $course, 'session' => $session], ['id' => 'ASC']);
        $root = null;
        $linkedNodes = [];
        $evaluationTitles = [];
        foreach ($existing as $category) {
            if (null === $category->getParent()) {
                $root ??= $category;
            }
            foreach ($category->getLinks() as $link) {
                $linkedNodes[$link->getResourceNode()->getId()] = true;
            }
            foreach ($category->getEvaluations() as $evaluation) {
                $evaluationTitles[$evaluation->getTitle()] = true;
            }
        }

        $copies = [];
        foreach ($categories as $index => $category) {
            $copy = 0 === $index && null !== $root ? $root : $this->copyCategory($category, $course, $session);
            $copies[$category->getId()] = $copy;

            foreach ($category->getLinks() as $link) {
                $node = $link->getResourceNode();
                if (GradebookLinkResourceResolver::LINK_ASSIGNMENT === $link->getType()) {
                    $node = $this->assignmentDuplicator->duplicateGradebookAssignment($node, $course, $session)->getResourceNode();
                }
                if (isset($linkedNodes[$node->getId()])) {
                    continue;
                }
                $this->entityManager->persist(
                    (new GradebookLink())
                        ->setType($link->getType())
                        ->setCourse($course)
                        ->setCategory($copy)
                        ->setResourceNode($node)
                        ->setWeight($link->getWeight())
                        ->setVisible($link->getVisible())
                        ->setLocked($link->getLocked())
                        ->setMinScore($link->getMinScore())
                        ->setPointsOne($link->getPointsOne())
                        ->setPointsMany($link->getPointsMany())
                );
            }

            foreach ($category->getEvaluations() as $evaluation) {
                if (isset($evaluationTitles[$evaluation->getTitle()])) {
                    continue;
                }
                $this->entityManager->persist(
                    (new GradebookEvaluation())
                        ->setTitle($evaluation->getTitle())
                        ->setDescription($evaluation->getDescription())
                        ->setCourse($course)
                        ->setCategory($copy)
                        ->setWeight($evaluation->getWeight())
                        ->setMax($evaluation->getMax())
                        ->setVisible($evaluation->getVisible())
                        ->setType($evaluation->getType())
                        ->setLocked($evaluation->getLocked())
                        ->setMinScore($evaluation->getMinScore())
                );
            }
        }

        // Each copy goes in the copy of its parent, not in the category of the course.
        $result = [];
        foreach ($categories as $category) {
            $copy = $copies[$category->getId()];
            $parentId = $category->getParent()?->getId();
            if (null !== $parentId && isset($copies[$parentId])) {
                $copy->setParent($copies[$parentId]);
            }
            $result[] = ['base' => $category, 'copy' => $copy];
        }
        $this->entityManager->flush();

        return $result;
    }

    /**
     * The session gets its own copy of the certificate of the course, for all the categories.
     *
     * Call it once the copy of the gradebook is saved: an error here is only logged.
     *
     * @param list<array{base: GradebookCategory, copy: GradebookCategory}> $categories what copy() returned
     */
    public function copyCertificate(Course $course, Session $session, array $categories): void
    {
        $creator = $this->getCurrentUser();
        if ([] === $categories || null === $creator) {
            return;
        }

        try {
            $document = $this->certificateGenerator->createDefaultCertificateDocument(
                $categories[0]['copy'],
                $course,
                $session,
                $creator,
                $categories[0]['base']->getDocument(),
            );
            foreach ($categories as $category) {
                $category['copy']->setDocument($document);
            }
            $this->entityManager->flush();
        } catch (Throwable $exception) {
            $this->logger->error('Unable to copy the certificate of the course into the session.', [
                'sessionId' => $session->getId(),
                'courseId' => $course->getId(),
                'exception' => $exception,
            ]);
        }
    }

    private function copyCategory(GradebookCategory $category, Course $course, Session $session): GradebookCategory
    {
        $copy = (new GradebookCategory())
            ->setTitle($category->getTitle())
            ->setDescription($category->getDescription())
            ->setWeight($category->getWeight())
            ->setVisible($category->getVisible())
            ->setCertifMinScore($category->getCertifMinScore())
            ->setGenerateCertificates($category->getGenerateCertificates())
            ->setCertificateValidityPeriod($category->getCertificateValidityPeriod())
            ->setIsRequirement($category->getIsRequirement())
            ->setCalculationMode($category->getCalculationMode())
            ->setGradeModel($category->getGradeModel())
            ->setCourse($course)
            ->setSession($session)
        ;
        $user = $this->getCurrentUser();
        if (null !== $user) {
            $copy->setUser($user);
        }
        $this->entityManager->persist($copy);

        return $copy;
    }

    /**
     * Loaded again: the one of the security token can be detached from the entity manager.
     */
    private function getCurrentUser(): ?User
    {
        $userId = (int) $this->userHelper->getCurrentId();

        return $userId > 0 ? $this->entityManager->find(User::class, $userId) : null;
    }
}
