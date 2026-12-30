<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CourseBundle\Component\CourseCopy;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course as CoreCourse;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Document\DocumentRecycleBin;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAttendance;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Entity\CGlossaryCategory;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLinkCategory;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpCategory;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizCategory;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CThematic;
use Chamilo\CourseBundle\Entity\CToolIntro;
use Chamilo\CourseBundle\Entity\CWiki;
use Doctrine\ORM\EntityManagerInterface;

final class CourseRecycler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly string $courseCode,
        private readonly int $courseId,
        private readonly ?DocumentRecycleBin $documentRecycleBin = null,
        private readonly ?User $actor = null,
    ) {}

    /**
     * $type: 'full_backup' | 'select_items' ; $selected: [type => [id => true]].
     */
    public function recycle(string $type, array $selected): void
    {
        $isFull = ('full_backup' === $type);

        // If your EM doesn't have wrapInTransaction(), replace by $this->em->transactional(fn() => { ... })
        $this->em->wrapInTransaction(function () use ($isFull, $selected): void {
            // Links & categories
            $this->recycleGeneric($isFull, CLink::class, $selected['link'] ?? []);
            $this->recycleGeneric($isFull, CLinkCategory::class, $selected['link_category'] ?? [], autoClean: true);

            // Calendar & announcements
            $this->recycleGeneric($isFull, CCalendarEvent::class, ($selected['event'] ?? []) + ($selected['calendar_event'] ?? []));
            $this->recycleGeneric($isFull, CAnnouncement::class, $selected['announcement'] ?? []);

            // Documents stay in the course recycle bin until a teacher or the purge command removes them.
            $this->recycleDocuments($isFull, $selected['document'] ?? []);

            // Forums & forum categories
            $this->recycleGeneric($isFull, CForum::class, $selected['forum'] ?? [], cascadeHeavy: true);
            $this->recycleGeneric($isFull, CForumCategory::class, $selected['forum_category'] ?? [], autoClean: true);

            // Quizzes & categories
            $this->recycleGeneric($isFull, CQuiz::class, $selected['quiz'] ?? [], cascadeHeavy: true);
            $this->recycleGeneric($isFull, CQuizCategory::class, $selected['test_category'] ?? []);
            if ($isFull) {
                $this->recycleQuestionBank();
            }

            // Surveys
            $this->recycleGeneric($isFull, CSurvey::class, $selected['survey'] ?? [], cascadeHeavy: true);

            // Learning paths & categories
            $this->recycleGeneric($isFull, CLp::class, $selected['learnpath'] ?? [], cascadeHeavy: true, scormCleanup: true);
            $this->recycleLpCategories($isFull, $selected['learnpath_category'] ?? []);

            // Other resources
            $this->recycleToolIntros($isFull, $selected['tool_intro'] ?? []);
            $this->recycleGeneric($isFull, CCourseDescription::class, $selected['course_description'] ?? []);
            $this->recycleGeneric($isFull, CWiki::class, $selected['wiki'] ?? [], cascadeHeavy: true);
            $this->recycleGeneric($isFull, CGlossary::class, $selected['glossary'] ?? []);
            if ($isFull) {
                $this->recycleGeneric(true, CGlossaryCategory::class, []);
            }
            $this->recycleGeneric($isFull, CThematic::class, $selected['thematic'] ?? [], cascadeHeavy: true);
            $this->recycleGeneric($isFull, CAttendance::class, $selected['attendance'] ?? [], cascadeHeavy: true);
            $this->recycleGeneric($isFull, CAssignment::class, $selected['work'] ?? [], cascadeHeavy: true);

            if ($isFull) {
                // If you keep cleaning course picture:
                // CourseManager::deleteCoursePicture($this->courseCode);
            }
        });
    }

    /**
     * Generic recycler for any AbstractResource-based entity.
     * - If $isFull => deletes *all resources of that type* for the course.
     * - If partial => deletes only the provided $ids.
     * Options:
     *  - cascadeHeavy: for heavy-relations types (forums, LPs). hardDelete should traverse.
     *  - autoClean: e.g. remove empty categories after deleting links/forums.
     *  - scormCleanup: if LP SCORM → hook storage service if needed.
     */
    private function recycleGeneric(
        bool $isFull,
        string $entityClass,
        array $idsMap,
        bool $cascadeHeavy = false,
        bool $autoClean = false,
        bool $scormCleanup = false
    ): void {
        if ($isFull) {
            $resources = $this->fetchResourcesForCourse($entityClass, null);
            if ($resources) {
                $this->hardDeleteMany($entityClass, $resources);
            }

            if ($autoClean) {
                $this->autoCleanIfSupported($entityClass);
            }
            if ($scormCleanup && CLp::class === $entityClass) {
                $this->cleanupScormDirsForAllLp();
            }

            return;
        }

        $ids = $this->ids($idsMap);
        if (!$ids) {
            if ($autoClean) {
                $this->autoCleanIfSupported($entityClass);
            }

            return;
        }

        $resources = $this->fetchResourcesForCourse($entityClass, $ids);
        if ($resources) {
            $this->hardDeleteMany($entityClass, $resources);
        }

        if ($autoClean) {
            $this->autoCleanIfSupported($entityClass);
        }
        if ($scormCleanup && CLp::class === $entityClass) {
            $this->cleanupScormDirsForLpIds($ids);
        }
    }

    /**
     * LP categories: detach LPs and then delete selected/all categories.
     */
    private function recycleLpCategories(bool $isFull, array $idsMap): void
    {
        if ($isFull) {
            $this->deleteAllOfTypeForCourse(CLpCategory::class);

            return;
        }

        $ids = $this->ids($idsMap);
        if (!$ids) {
            return;
        }

        $this->deleteSelectedOfTypeForCourse(CLpCategory::class, $ids);
    }

    /**
     * A deleted folder takes everything below it with it, so a folder is kept as long as something in it is kept:
     * a document that was not selected, or one that belongs to a session or to a group.
     */
    private function recycleDocuments(bool $isFull, array $idsMap): void
    {
        $ids = $this->ids($idsMap);
        if (!$isFull && !$ids) {
            return;
        }

        $documents = [];
        foreach ($this->fetchResourcesForCourse(CDocument::class, $isFull ? null : $ids) as $document) {
            $documents[(int) $document->getIid()] = $document;
        }

        $deleted = array_filter(
            $documents,
            fn (CDocument $document): bool => 'folder' !== $document->getFiletype() || !$this->hasOtherDocuments($document, $documents)
        );
        if (!$deleted) {
            return;
        }

        foreach ($this->em->getRepository(GradebookCategory::class)->findBy(['document' => array_keys($deleted)]) as $category) {
            $category->setDocument(null);
        }
        $this->em->flush();

        if (!$this->documentRecycleBin instanceof DocumentRecycleBin || !$this->actor instanceof User) {
            $this->hardDeleteMany(CDocument::class, $deleted);

            return;
        }

        // Folders first: their content then goes into the bin with them, not as separate entries.
        uasort(
            $deleted,
            static fn (CDocument $left, CDocument $right): int => \strlen((string) $left->getResourceNode()?->getPath()) <=> \strlen((string) $right->getResourceNode()?->getPath())
        );
        foreach ($deleted as $document) {
            $this->documentRecycleBin->archiveInCourse($document, $this->courseRef(), $this->actor);
        }
    }

    /**
     * @param array<int, CDocument> $documents by iid
     */
    private function hasOtherDocuments(CDocument $folder, array $documents): bool
    {
        $repo = $this->em->getRepository(CDocument::class);
        $others = array_diff($repo->findIidsDeletedWith((int) $folder->getIid()), array_keys($documents));
        if (!$others) {
            return false;
        }

        // A document without any link left was already deleted by its owner: it does not keep the folder.
        return (int) $repo->createQueryBuilder('document')
            ->select('COUNT(document.iid)')
            ->innerJoin('document.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->where('document.iid IN (:others)')
            ->setParameter('others', $others)
            ->getQuery()
            ->getSingleScalarResult() > 0
        ;
    }

    /**
     * The introductions are selected by the name of their tool.
     */
    private function recycleToolIntros(bool $isFull, array $toolsMap): void
    {
        $tools = array_map('strval', array_keys($toolsMap));
        $intros = array_filter(
            $this->fetchResourcesForCourse(CToolIntro::class),
            static fn (CToolIntro $intro): bool => $isFull || \in_array($intro->getCourseTool()->getTitle(), $tools, true)
        );

        if ($intros) {
            $this->hardDeleteMany(CToolIntro::class, $intros);
        }
    }

    /**
     * The questions that no test uses any more (the tests of the sessions keep theirs), and their categories.
     */
    private function recycleQuestionBank(): void
    {
        $relations = $this->em->getRepository(CQuizRelQuestion::class);
        $questions = array_filter(
            $this->fetchResourcesForCourse(CQuizQuestion::class),
            static fn (CQuizQuestion $question): bool => 0 === $relations->count(['question' => $question])
        );
        if ($questions) {
            $this->hardDeleteMany(CQuizQuestion::class, $questions);
        }

        $categories = array_filter(
            $this->fetchResourcesForCourse(CQuizQuestionCategory::class),
            fn (CQuizQuestionCategory $category): bool => 0 === (int) $this->em->createQueryBuilder()
                ->select('COUNT(question.iid)')
                ->from(CQuizQuestion::class, 'question')
                ->where(':category MEMBER OF question.categories')
                ->setParameter('category', $category)
                ->getQuery()
                ->getSingleScalarResult()
        );
        if ($categories) {
            $this->hardDeleteMany(CQuizQuestionCategory::class, $categories);
        }
    }

    /**
     * Normalizes IDs from [id => true] maps into int/string scalars.
     */
    private function ids(array $map): array
    {
        return array_values(array_filter(array_map(
            static fn ($k) => is_numeric($k) ? (int) $k : (string) $k,
            array_keys($map)
        ), static fn ($v) => '' !== $v && null !== $v));
    }

    /**
     * Lightweight Course reference for query builders.
     */
    private function courseRef(): CoreCourse
    {
        /** @var CoreCourse $ref */
        return $this->em->getReference(CoreCourse::class, $this->courseId);
    }

    /**
     * Fetches resources by entity class within course, optionally filtering by resource iid.
     * If the repository doesn't extend ResourceRepository, falls back to a generic QB.
     *
     * @return array<int, AbstractResource>
     */
    private function fetchResourcesForCourse(string $entityClass, ?array $ids = null): array
    {
        $repo = $this->em->getRepository($entityClass);

        // Path A: repository exposes ResourceRepository API
        if (method_exists($repo, 'getResourcesByCourseIgnoreVisibility')) {
            $qb = $repo->getResourcesByCourseIgnoreVisibility($this->courseRef());
            if ($ids && \count($ids) > 0) {
                // Try iid first; if the entity has no iid, fall back to id
                $meta = $this->em->getClassMetadata($entityClass);
                $hasIid = $meta->hasField('iid');

                if ($hasIid) {
                    $qb->andWhere('resource.iid IN (:ids)');
                } else {
                    $qb->andWhere('resource.id IN (:ids)');
                }
                $qb->setParameter('ids', $ids);
            }

            return $qb->getQuery()->getResult();
        }

        // Path B: generic fallback (join to ResourceNode/ResourceLinks and filter by course)
        $qb = $this->em->createQueryBuilder()
            ->select('resource')
            ->from($entityClass, 'resource')
            ->innerJoin('resource.resourceNode', 'node')
            ->innerJoin('node.resourceLinks', 'links')
            ->andWhere('links.course = :course')
            ->setParameter('course', $this->courseRef())
        ;

        if ($ids && \count($ids) > 0) {
            $meta = $this->em->getClassMetadata($entityClass);
            $field = $meta->hasField('iid') ? 'resource.iid' : 'resource.id';
            $qb->andWhere("$field IN (:ids)")->setParameter('ids', $ids);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * What stays in the course (the content of a session, or what was not selected) must not point to what is deleted.
     */
    private function detachBeforeDelete(string $entityClass, array $resources): void
    {
        [$ownerClass, $property, $detach] = match ($entityClass) {
            CLinkCategory::class => [CLink::class, 'category', static fn (CLink $link) => $link->setCategory(null)],
            CForumCategory::class => [CForum::class, 'forumCategory', static fn (CForum $forum) => $forum->setForumCategory(null)],
            CLpCategory::class => [CLp::class, 'category', static fn (CLp $lp) => $lp->setCategory(null)],
            CGlossaryCategory::class => [CGlossary::class, 'category', static fn (CGlossary $term) => $term->setCategory(null)],
            CCalendarEvent::class => [CCalendarEvent::class, 'parentEvent', static fn (CCalendarEvent $event) => $event->setParentEvent(null)],
            CLp::class => [CForum::class, 'lp', static fn (CForum $forum) => $forum->setLp(null)],
            default => [null, null, null],
        };

        if (null !== $ownerClass) {
            array_map($detach, $this->em->getRepository($ownerClass)->findBy([$property => $resources]));
        }

        // Deleting a forum deletes its learning path too.
        if (CForum::class === $entityClass) {
            foreach ($resources as $forum) {
                $forum->setLp(null);
            }
        }

        $this->em->flush();
    }

    /**
     * Hard-deletes a list of resources. If repository doesn't provide hardDelete(),
     * falls back to EM->remove() and a final flush (expect proper cascade mappings).
     */
    private function hardDeleteMany(string $entityClass, array $resources): void
    {
        $repo = $this->em->getRepository($entityClass);

        $this->detachBeforeDelete($entityClass, $resources);

        $usedFallback = false;
        foreach ($resources as $res) {
            if (method_exists($repo, 'hardDelete')) {
                // Repo handles full hard delete (nodes/links/files)
                $repo->hardDelete($res);
            } else {
                // Fallback: standard remove (expect proper cascades elsewhere)
                $this->em->remove($res);
                $usedFallback = true;
            }
        }

        // Always flush once at the end of the batch to materialize changes
        $this->em->flush();

        // Optional: clear EM to reduce memory in huge batches
        // $this->em->clear();
    }

    /**
     * Deletes all resources of a type in the course.
     */
    private function deleteAllOfTypeForCourse(string $entityClass): void
    {
        $resources = $this->fetchResourcesForCourse($entityClass, null);
        if ($resources) {
            $this->hardDeleteMany($entityClass, $resources);
        }
    }

    /**
     * Deletes selected resources (by iid) of a type in the course.
     */
    private function deleteSelectedOfTypeForCourse(string $entityClass, array $ids): void
    {
        if (!$ids) {
            return;
        }
        $resources = $this->fetchResourcesForCourse($entityClass, $ids);
        if ($resources) {
            $this->hardDeleteMany($entityClass, $resources);
        }
    }

    /**
     * Optional post-clean for empty categories if repository supports it.
     */
    private function autoCleanIfSupported(string $entityClass): void
    {
        $repo = $this->em->getRepository($entityClass);
        if (method_exists($repo, 'deleteEmptyByCourse')) {
            $repo->deleteEmptyByCourse($this->courseId);
        }
    }

    /**
     * SCORM directory cleanup for ALL LPs (hook your storage service here if needed).
     */
    private function cleanupScormDirsForAllLp(): void
    {
        // If you have a storage/scorm service, invoke it here.
        // By default, nothing: hardDelete already deletes files linked to ResourceNode.
    }

    /**
     * SCORM directory cleanup for selected LPs.
     */
    private function cleanupScormDirsForLpIds(array $lpIds): void
    {
        // Same as above, but limited to provided LP ids.
    }
}
