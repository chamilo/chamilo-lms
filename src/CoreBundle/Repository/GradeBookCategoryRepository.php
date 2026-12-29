<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\GradebookResult;
use Chamilo\CoreBundle\Entity\Session;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GradebookCategory>
 */
class GradeBookCategoryRepository extends ServiceEntityRepository
{
    private EntityManagerInterface $entityManager;

    public function __construct(ManagerRegistry $registry, EntityManagerInterface $entityManager)
    {
        parent::__construct($registry, GradebookCategory::class);
        $this->entityManager = $entityManager;
    }

    /**
     * Retrieves gradebook categories for a specific course and optional session.
     *
     * @param int      $courseId  the ID of the course
     * @param int|null $sessionId the ID of the session (optional)
     *
     * @return GradebookCategory[] a list of gradebook categories
     */
    public function getCategoriesForCourse(int $courseId, ?int $sessionId = null): array
    {
        $qb = $this->createQueryBuilder('gc')
            ->where('gc.course = :courseId')
            ->setParameter('courseId', $courseId)
        ;

        if (null !== $sessionId) {
            $qb->andWhere('gc.session = :sessionId')
                ->setParameter('sessionId', $sessionId)
            ;
        } else {
            $qb->andWhere('gc.session IS NULL');
        }

        $qb->orderBy('gc.title', 'ASC');

        return $qb->getQuery()->getResult();
    }

    /**
     * Whether the learners have marks or certificates in the gradebook of the course, or of the course in the session.
     */
    public function hasMarksOrCertificates(Course $course, ?Session $session = null): bool
    {
        $categories = $this->findBy(['course' => $course, 'session' => $session]);
        if (!$categories) {
            return false;
        }

        $evaluations = $this->entityManager->getRepository(GradebookEvaluation::class)->findBy(['category' => $categories]);

        return null !== $this->entityManager->getRepository(GradebookCertificate::class)->findOneBy(['category' => $categories])
            || ($evaluations && null !== $this->entityManager->getRepository(GradebookResult::class)->findOneBy(['evaluation' => $evaluations]));
    }

    /**
     * Creates a default gradebook category for a course if it doesn't already exist.
     *
     * @param int      $courseId  the ID of the course
     * @param int|null $sessionId the ID of the session (optional)
     *
     * @return GradebookCategory the default category
     */
    public function createDefaultCategory(int $courseId, ?int $sessionId = null): GradebookCategory
    {
        $existingCategory = $this->findOneBy([
            'course' => $courseId,
            'session' => $sessionId,
            'parent' => null, // Root category
        ]);

        if ($existingCategory) {
            return $existingCategory; // Return existing category
        }

        $defaultCategory = new GradebookCategory();
        $defaultCategory->setTitle('Default');
        $defaultCategory->setCourse($this->entityManager->getReference(Course::class, $courseId));
        $defaultCategory->setSession($sessionId ? $this->entityManager->getReference(Session::class, $sessionId) : null);
        $defaultCategory->setWeight(1.0);
        $defaultCategory->setVisible(true);

        $this->entityManager->persist($defaultCategory);
        $this->entityManager->flush();

        return $defaultCategory;
    }
}
