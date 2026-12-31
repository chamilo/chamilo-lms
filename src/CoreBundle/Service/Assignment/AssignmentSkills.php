<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Assignment;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelCourse;
use Chamilo\CoreBundle\Entity\SkillRelItem;
use Chamilo\CoreBundle\Entity\SkillRelItemRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignment;
use Doctrine\ORM\EntityManagerInterface;
use SkillModel;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The skills linked to an assignment, with skill.allow_skill_rel_items, and which of them a teacher gives to a learner
 * when correcting a submission.
 */
final readonly class AssignmentSkills
{
    private const int ITEM_TYPE = 6;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SettingsManager $settingsManager,
    ) {}

    public function isEnabled(): bool
    {
        return 'true' === $this->settingsManager->getSetting('skill.allow_skill_rel_items', true);
    }

    /**
     * The skills of the course, or of the session, that can be linked, and the ones already linked to the assignment.
     *
     * @return list<array{value: int, label: string}>
     */
    public function getOptions(Course $course, ?Session $session, ?CAssignment $assignment): array
    {
        $skills = [];
        foreach ($this->findCourseSkills($course, $session) as $skill) {
            if ($skill->isAcquirable()) {
                $skills[(int) $skill->getId()] = $skill;
            }
        }
        foreach ($this->findItems($assignment) as $item) {
            $skills[(int) $item->getSkill()->getId()] = $item->getSkill();
        }
        $options = array_map(
            static fn (Skill $skill): array => ['value' => (int) $skill->getId(), 'label' => $skill->getTitle()],
            array_values($skills),
        );
        usort($options, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $options;
    }

    /**
     * @return list<int>
     */
    public function getSkillIds(?CAssignment $assignment): array
    {
        return array_map(static fn (SkillRelItem $item): int => (int) $item->getSkill()->getId(), $this->findItems($assignment));
    }

    /**
     * Links these skills to the assignment, and no other. The ones that stay keep the learners who have them.
     *
     * @param int[] $skillIds
     */
    public function save(CAssignment $assignment, array $skillIds, Course $course, ?Session $session, User $user): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $linked = [];
        foreach ($this->findItems($assignment) as $item) {
            $skillId = (int) $item->getSkill()->getId();
            if (\in_array($skillId, $skillIds, true)) {
                $linked[$skillId] = true;
            } else {
                $this->entityManager->remove($item);
            }
        }

        $available = [];
        foreach ($this->findCourseSkills($course, $session) as $skill) {
            $available[(int) $skill->getId()] = $skill;
        }
        foreach (array_unique($skillIds) as $skillId) {
            if (isset($linked[$skillId])) {
                continue;
            }
            $skill = $available[$skillId] ?? null;
            if (null === $skill || !$skill->isAcquirable()) {
                throw new BadRequestHttpException('A selected skill cannot be linked to the assignments of this course.');
            }
            $item = (new SkillRelItem())
                ->setSkill($skill)
                ->setItemType(self::ITEM_TYPE)
                ->setItemId((int) $assignment->getIid())
                ->setCourseId((int) $course->getId())
                ->setCreatedBy((int) $user->getId())
                ->setUpdatedBy((int) $user->getId())
            ;
            if (null !== $session) {
                $item->setSessionId((int) $session->getId());
            }
            $this->entityManager->persist($item);
        }
        $this->entityManager->flush();
    }

    /**
     * Unlinks the skills of an assignment that is being deleted.
     */
    public function removeAll(CAssignment $assignment): void
    {
        if (!$this->isEnabled()) {
            return;
        }
        foreach ($this->findItems($assignment) as $item) {
            $this->entityManager->remove($item);
        }
        $this->entityManager->flush();
    }

    /**
     * The skills linked to the assignment of a submission, and whether its learner has them.
     *
     * @return list<array{id: int, title: string, acquired: bool}>
     */
    public function getLearnerSkills(CAssignment $submission): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        return array_map(
            fn (SkillRelItem $item): array => [
                'id' => (int) $item->getSkill()->getId(),
                'title' => $item->getSkill()->getTitle(),
                'acquired' => null !== $this->findAcquired($item, $submission->getUser()),
            ],
            $this->findItems($submission->getPublicationParent()),
        );
    }

    /**
     * Gives the learner of a submission one of the skills linked to its assignment, or takes it back.
     */
    public function setAcquired(CAssignment $submission, int $skillId, bool $acquired, User $teacher): void
    {
        if (!$this->isEnabled()) {
            throw new AccessDeniedHttpException('The skills linked to the assignments are disabled.');
        }

        $item = null;
        foreach ($this->findItems($submission->getPublicationParent()) as $candidate) {
            if ($candidate->getSkill()->getId() === $skillId) {
                $item = $candidate;
            }
        }
        $link = $submission->getFirstResourceLink();
        $course = $link?->getCourse();
        $learner = $submission->getUser();
        if (null === $item || null === $course) {
            throw new NotFoundHttpException('This skill is not linked to the assignment.');
        }
        if (!SkillModel::canAssignCourseSkillItem($item, $learner, $course, $link->getSession())) {
            throw new AccessDeniedHttpException('This skill cannot be given to this learner.');
        }

        $relation = $this->findAcquired($item, $learner);
        if ($acquired === (null !== $relation)) {
            return;
        }
        if (null !== $relation) {
            $this->entityManager->remove($relation);
        } else {
            $this->entityManager->persist(
                (new SkillRelItemRelUser())
                    ->setUser($learner)
                    ->setSkillRelItem($item)
                    ->setResultId((int) $submission->getIid())
                    ->setCreatedBy((int) $teacher->getId())
                    ->setUpdatedBy((int) $teacher->getId())
            );
        }
        $this->entityManager->flush();
    }

    /**
     * @return list<SkillRelItem>
     */
    private function findItems(?CAssignment $assignment): array
    {
        return null === $assignment?->getIid() ? [] : array_values($this->entityManager->getRepository(SkillRelItem::class)->findBy(
            ['itemType' => self::ITEM_TYPE, 'itemId' => $assignment->getIid()],
            ['id' => 'ASC'],
        ));
    }

    private function findAcquired(SkillRelItem $item, User $learner): ?SkillRelItemRelUser
    {
        return $this->entityManager->getRepository(SkillRelItemRelUser::class)->findOneBy(['skillRelItem' => $item, 'user' => $learner]);
    }

    /**
     * @return list<Skill>
     */
    private function findCourseSkills(Course $course, ?Session $session): array
    {
        return array_values(array_map(
            static fn (SkillRelCourse $relation): Skill => $relation->getSkill(),
            $this->entityManager->getRepository(SkillRelCourse::class)->findBy(['course' => $course, 'session' => $session]),
        ));
    }
}
