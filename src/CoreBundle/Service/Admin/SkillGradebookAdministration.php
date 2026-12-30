<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelGradebook;
use Chamilo\CoreBundle\Entity\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class SkillGradebookAdministration
{
    public function __construct(
        private EntityManagerInterface $em,
        private SkillAdministrationScope $scope,
    ) {}

    public function list(User $actor): array
    {
        return array_values($this->items($this->scope->managedPortals($actor)));
    }

    public function detail(User $actor, int $id): array
    {
        $portals = $this->scope->managedPortals($actor);
        $item = $this->items($portals, $id)[$id] ?? throw new NotFoundHttpException('Not found');
        $options = $this->skillOptions($portals, $item['skillIds']);
        $item['skillIds'] = array_values(array_intersect($item['skillIds'], array_keys($options)));
        $item['revision'] = hash('sha256', serialize([$item, array_keys($options)]));

        return ['item' => $item, 'skills' => array_values($options)];
    }

    /**
     * Update only the editable relationships. Preserve historical rows and their type values.
     *
     * @param list<int> $selected
     */
    public function save(User $actor, int $id, array $selected, string $revision): void
    {
        $this->em->wrapInTransaction(function () use ($actor, $id, $selected, $revision): void {
            SkillAdministrationGraph::lock($this->em);
            // Lock the actual category as well: certificate configuration may change in the course tool.
            $category = $this->em->find(GradebookCategory::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (!$category instanceof GradebookCategory) {
                throw new NotFoundHttpException('Not found');
            }
            $snapshot = $this->detail($actor, $id);
            $item = $snapshot['item'];
            if (!$item['hasCertificate']) {
                throw new ConflictHttpException('Your gradebook first needs a certificate in order to be linked to a skill');
            }
            if (!hash_equals($item['revision'], $revision)) {
                throw new ConflictHttpException('The configuration has changed. Please reload the page.');
            }
            $allowed = array_column($snapshot['skills'], 'value');
            $relations = $this->em->getRepository(SkillRelGradebook::class)->findBy(['gradeBookCategory' => $category], ['id' => 'ASC']);
            $existing = array_map(static fn (SkillRelGradebook $relation): int => (int) $relation->getSkill()->getId(), $relations);
            $plan = self::plan($selected, $allowed, $existing);
            foreach ($relations as $relation) {
                if (\in_array($relation->getSkill()->getId(), $plan['remove'], true)) {
                    $this->em->remove($relation);
                }
            }
            foreach ($plan['add'] as $skillId) {
                $skill = $this->em->find(Skill::class, $skillId);
                if (1 === $skillId || !$skill instanceof Skill || !$skill->isAcquirable() || !$this->scope->canWrite($actor, $skill)) {
                    throw new InvalidArgumentException('Invalid data');
                }
                $this->em->persist((new SkillRelGradebook())->setSkill($skill)->setGradeBookCategory($category));
            }
        });
    }

    public static function hasCertificate(?int $minimum, ?int $document): bool
    {
        // Same eligibility as the legacy Skills and assessments screen, not certificate issuance.
        return !empty($minimum) && !empty($document);
    }

    /**
     * @param list<int> $selected
     * @param list<int> $allowed
     * @param list<int> $existing
     *
     * @return array{add: list<int>, remove: list<int>}
     */
    public static function plan(array $selected, array $allowed, array $existing): array
    {
        if ([] !== array_diff($selected, $allowed)) {
            throw new InvalidArgumentException('Invalid data');
        }

        return [
            'add' => array_values(array_unique(array_diff($selected, $existing))),
            'remove' => array_values(array_unique(array_diff(array_intersect($existing, $allowed), $selected))),
        ];
    }

    /**
     * Both course and session must belong to the same managed portal. A session-less category
     * belongs to the course alone. Null scope denotes an unrestricted shared installation.
     *
     * @param list<int>|null $portals
     */
    private function categoryQuery(?array $portals): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()
            ->from(GradebookCategory::class, 'g')
            ->innerJoin('g.course', 'c')
            ->leftJoin('g.session', 'sess')
            ->where('(g.parent IS NULL OR IDENTITY(g.parent) = 0)')
        ;
        SkillAdministrationScope::restrictGradebooks($qb, $portals);

        return $qb;
    }

    /**
     * @param list<int>|null $portals
     */
    private function items(?array $portals, ?int $id = null): array
    {
        // One scalar query for the categories and their links, without per-row lookups.
        $qb = $this->categoryQuery($portals)
            ->select('g.id AS id', 'g.title AS title', 'c.id AS courseId', 'c.title AS courseTitle', 'c.code AS courseCode', 'sess.id AS sessionId', 'sess.title AS sessionTitle', 'g.certifMinScore AS minimum', 'IDENTITY(g.document) AS documentId', 'r.id AS relationId', 'r.type AS relationType', 's.id AS skillId', 's.title AS skillTitle', 's.accessUrlId AS skillPortal')
            ->leftJoin('g.skills', 'r')
            ->leftJoin('r.skill', 's')
            ->orderBy('g.title', 'ASC')->addOrderBy('g.id', 'ASC')->addOrderBy('r.id', 'ASC')
        ;
        if (null !== $id) {
            $qb->andWhere('g.id = :id')->setParameter('id', $id);
        }
        $items = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $key = (int) $row['id'];
            $items[$key] ??= [
                'id' => $key, 'title' => '' !== trim((string) $row['title']) ? $row['title'] : $row['courseCode'],
                'courseId' => (int) $row['courseId'], 'courseTitle' => $row['courseTitle'],
                'sessionId' => (int) $row['sessionId'], 'sessionTitle' => $row['sessionTitle'],
                'hasCertificate' => self::hasCertificate(null === $row['minimum'] ? null : (int) $row['minimum'], null === $row['documentId'] ? null : (int) $row['documentId']),
                'skillIds' => [], 'skillNames' => [], 'protectedSkills' => 0, 'links' => [],
            ];
            if (null === $row['relationId']) {
                continue;
            }
            $skillId = (int) $row['skillId'];
            // Store the link signature for concurrency checks without revealing protected IDs.
            $items[$key]['links'][] = [(int) $row['relationId'], $skillId, $row['relationType']];
            if ($skillId > 0 && (null === $portals || (1 !== $skillId && \in_array((int) $row['skillPortal'], $portals, true)))) {
                $items[$key]['skillIds'][$skillId] = $skillId;
                $items[$key]['skillNames'][$skillId] = $row['skillTitle'];
            } else {
                ++$items[$key]['protectedSkills'];
            }
        }
        foreach ($items as &$item) {
            $item['skillIds'] = array_values($item['skillIds']);
            $item['skillNames'] = array_values($item['skillNames']);
            // Opaque signature detects changed row IDs/types even for relationships outside scope.
            $item['linkRevision'] = hash('sha256', serialize($item['links']));
            unset($item['links']);
        }
        unset($item);

        return $items;
    }

    /**
     * @param list<int>|null $portals
     * @param list<int>      $existing
     */
    private function skillOptions(?array $portals, array $existing): array
    {
        $qb = $this->em->createQueryBuilder()->select('s.id AS id', 's.title AS title', 's.acquirable AS acquirable')
            ->from(Skill::class, 's')->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')
        ;
        if (null !== $portals) {
            if ([] === $portals) {
                return [];
            }
            $qb->andWhere('s.id <> 1 AND s.accessUrlId IN (:portals)')->setParameter('portals', $portals);
        }
        $options = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $id = (int) $row['id'];
            // Non-acquirable skills may retain or remove an existing link, but cannot acquire a new one.
            if (!\in_array($id, $existing, true) && (1 === $id || !$row['acquirable'])) {
                continue;
            }
            $options[$id] = ['value' => $id, 'label' => $row['title'].' (#'.$id.')'];
        }

        return $options;
    }
}
