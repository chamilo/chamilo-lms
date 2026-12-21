<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelGradebook;
use Chamilo\CoreBundle\Entity\SkillRelSkill;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

/** The custom-field fallback uses the existing form, but must not trust its posted relation IDs. */
final readonly class SkillAdministrationLegacyGuard
{
    public function __construct(
        private EntityManagerInterface $em,
        private SkillAdministrationScope $scope,
    ) {}

    public function prepare(User $actor, int $id, array $values): array
    {
        $scope = $this->scope->managedPortals($actor);
        $existingParents = [];
        $relationCount = 0;
        $children = [];
        foreach ($this->em->getRepository(SkillRelSkill::class)->findBy([], ['id' => 'ASC']) as $relation) {
            $child = (int) $relation->getSkill()->getId();
            $parent = $relation->getParent()?->getId();
            if ($child === $id) {
                ++$relationCount;
            }
            if (null !== $parent) {
                $children[$parent][] = $child;
                if ($child === $id) {
                    $existingParents[] = $parent;
                }
            }
        }
        if (1 !== $id) {
            $rawParent = $values['parent_id'] ?? 0;
            if (!\is_int($rawParent) && (!\is_string($rawParent) || !ctype_digit($rawParent))) {
                throw new InvalidArgumentException('Invalid data');
            }
            $parentId = (int) $rawParent ?: 1;
            $parent = $this->em->find(Skill::class, $parentId);
            if (!$parent instanceof Skill || $parentId === $id || \in_array($parentId, SkillAdministrationGraph::descendants($id, $children), true)) {
                throw new InvalidArgumentException('Invalid data');
            }
            if (!\in_array($parentId, $existingParents, true)) {
                // The original editor has one parent select and its update changes every relation row.
                // Do not let it collapse multiple existing parent links or move a protected link.
                if ($relationCount > 1) {
                    throw new InvalidArgumentException('This skill has multiple parents. The legacy form cannot safely change them.');
                }
                foreach ($existingParents as $oldParentId) {
                    $oldParent = $this->em->find(Skill::class, $oldParentId);
                    if (1 !== $oldParentId && (!$oldParent instanceof Skill || !$this->scope->canWrite($actor, $oldParent))) {
                        throw new InvalidArgumentException('Access denied');
                    }
                }
                if (1 !== $parentId && !$this->scope->canWrite($actor, $parent)) {
                    throw new InvalidArgumentException('Access denied');
                }
            }
            $values['parent_id'] = $parentId;
        }

        $gradebookIds = $values['gradebook_id'] ?? [];
        if (!\is_array($gradebookIds) || \count($gradebookIds) > 10000) {
            throw new InvalidArgumentException('Invalid data');
        }
        $oldIds = [];
        if ($id > 0) {
            foreach ($this->em->getRepository(SkillRelGradebook::class)->findBy(['skill' => $id]) as $relation) {
                $oldIds[] = (int) $relation->getGradeBookCategory()->getId();
            }
        }
        $valid = [];
        foreach ($gradebookIds as $rawId) {
            if (!\is_int($rawId) && (!\is_string($rawId) || !ctype_digit($rawId))) {
                throw new InvalidArgumentException('Invalid data');
            }
            $gradebookId = (int) $rawId;
            if (!$this->em->find(GradebookCategory::class, $gradebookId) instanceof GradebookCategory
                || (!\in_array($gradebookId, $oldIds, true) && !$this->canUseGradebook($gradebookId, $scope))) {
                throw new InvalidArgumentException('Access denied');
            }
            $valid[] = $gradebookId;
        }
        foreach ($oldIds as $oldId) {
            if (!$this->canUseGradebook($oldId, $scope)) {
                $valid[] = $oldId;
            }
        }
        $values['gradebook_id'] = array_values(array_unique($valid));
        if ($id > 0) {
            $values['id'] = $id;
            $values['item_id'] = $id;
        } else {
            unset($values['id'], $values['item_id']);
        }

        return $values;
    }

    private function canUseGradebook(int $id, ?array $scope): bool
    {
        if (null === $scope) {
            return true;
        }
        if ([] === $scope) {
            return false;
        }

        return (int) $this->em->createQueryBuilder()->select('COUNT(g.id)')->from(GradebookCategory::class, 'g')
            ->innerJoin(AccessUrlRelCourse::class, 'r', 'WITH', 'r.course = g.course')
            ->where('g.id = :id')->andWhere('IDENTITY(r.url) IN (:portals)')
            ->setParameter('id', $id)->setParameter('portals', $scope)->getQuery()->getSingleScalarResult() > 0
        ;
    }
}
