<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Gradebook;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradeComponents;
use Chamilo\CoreBundle\Entity\GradeModel;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\GradebookCalculationMode;
use Doctrine\ORM\EntityManagerInterface;

/** Callers authorize the model and own the flush. */
final readonly class GradeModelApplier
{
    public function __construct(
        private EntityManagerInterface $entityManager
    ) {}

    public function apply(GradebookCategory $rootCategory, GradeModel $gradeModel, Course $course, ?Session $session, User $user): void
    {
        $rootCategory->setGradeModel($gradeModel);
        $components = $this->entityManager->getRepository(GradeComponents::class)->findBy(
            ['gradeModel' => $gradeModel],
            ['id' => 'ASC'],
        );

        foreach ($components as $component) {
            if (!$component instanceof GradeComponents) {
                continue;
            }

            $title = trim(strip_tags((string) $component->getAcronym()));
            if ('' === $title) {
                $title = trim(strip_tags((string) $component->getTitle()));
            }
            if ('' === $title) {
                continue;
            }

            $child = new GradebookCategory();
            $child
                ->setTitle($title)
                ->setDescription(trim(strip_tags((string) $component->getTitle())))
                ->setUser($user)
                ->setCourse($course)
                ->setSession($session)
                ->setParent($rootCategory)
                ->setWeight((float) $component->getPercentage() / 100 * (float) $rootCategory->getWeight())
                ->setCalculationMode(GradebookCalculationMode::WEIGHTED_AVERAGE)
                ->setVisible(false)
                ->setCertifMinScore(0)
                ->setLocked(0)
                ->setGenerateCertificates(false)
                ->setIsRequirement(false)
                ->setAllowSkillsBySubcategory(1)
            ;
            $this->entityManager->persist($child);
        }
    }
}
