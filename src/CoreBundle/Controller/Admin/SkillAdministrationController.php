<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelGradebook;
use Chamilo\CoreBundle\Entity\SkillRelSkill;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter as Permission;
use Chamilo\CoreBundle\Service\Admin\SkillAdministrationFields;
use Chamilo\CoreBundle\Service\Admin\SkillAdministrationGraph;
use Chamilo\CoreBundle\Service\Admin\SkillAdministrationScope;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use DateTime;
use DateTimeZone;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Gedmo\Translatable\Entity\Translation;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(Permission::VIEW)]
#[Route('/admin/skill-definition-data')]
final class SkillAdministrationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AssetRepository $assets,
        private readonly LanguageRepository $languages,
        private readonly SkillAdministrationScope $scope,
        private readonly SkillAdministrationFields $fields,
    ) {}

    #[Route('', name: 'admin_skill_definition_list', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        [$skills, $parents, $children] = $this->graph();
        $tagOptions = [];
        $tagsBySkill = [];
        $field = $this->em->getRepository(ExtraField::class)->findOneBy(['itemType' => ExtraField::SKILL_FIELD_TYPE, 'variable' => 'tags', 'valueType' => ExtraField::FIELD_TYPE_TAG]);
        if (null !== $field && $field->isVisibleToSelf()) {
            foreach ($this->em->getRepository(Tag::class)->findBy(['field' => $field], ['id' => 'ASC']) as $tag) {
                $tagOptions[] = ['value' => $tag->getId(), 'label' => $tag->getTag()];
            }
            foreach ($this->em->getRepository(ExtraFieldRelTag::class)->findBy(['field' => $field]) as $relation) {
                if (null !== $relation->getTag()) {
                    $tagsBySkill[(int) $relation->getItemId()][] = $relation->getTag()->getId();
                }
            }
        }
        $items = [];
        $actor = $this->actor();
        $allowed = $this->scope->managedPortals($actor);
        $canCreate = $this->isGranted(Permission::WRITE);
        foreach ($skills as $id => $skill) {
            $canEdit = SkillAdministrationScope::includes($skill, $allowed);
            $canToggle = $canEdit;
            if ($canToggle && null !== $allowed && Skill::STATUS_DISABLED !== $skill->getStatus()) {
                foreach ($children[$id] ?? [] as $child) {
                    if (!isset($skills[$child]) || !SkillAdministrationScope::includes($skills[$child], $allowed)) {
                        $canToggle = false;

                        break;
                    }
                }
            }
            $asset = $skill->getAsset();
            $url = null === $asset ? '' : $this->assets->getAssetUrl($asset);
            if (!str_starts_with($url, '/') || str_starts_with($url, '//') || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)) {
                $url = '';
            }
            $items[] = [
                'id' => $id, 'title' => $skill->getTitle(), 'shortCode' => $skill->getShortCode(),
                'description' => $skill->getDescription(), 'status' => $skill->getStatus(), 'asset' => $url,
                'parents' => array_values(array_map(static fn (SkillRelSkill $r): string => $r->getParent()?->getTitle() ?? '', $parents[$id] ?? [])),
                'tagIds' => $tagsBySkill[$id] ?? [], 'canEdit' => $canEdit, 'canToggle' => $canToggle,
                'canAddChild' => $canCreate && ($canEdit || 1 === $id),
                'canTranslate' => $canEdit && ($actor->isAdmin() || $actor->isSuperAdmin()),
            ];
        }

        return $this->reply(['items' => $items, 'tags' => $tagOptions, 'canCreate' => $canCreate, 'vueForm' => $this->fields->supportsVue()]);
    }

    #[Route('/{id}', name: 'admin_skill_definition_detail', requirements: ['id' => '0|[1-9]\d*'], methods: ['GET'], priority: 10)]
    public function detail(int $id, Request $request): JsonResponse
    {
        $skill = $id ? $this->skill($id) : null;
        $this->denyAccessUnlessGranted(Permission::WRITE, $skill);
        if (!$this->fields->supportsVue()) {
            return $this->reply(['legacy' => true]);
        }
        $parent = $request->query->getInt('parent');
        [$skills, $parents, $children] = $this->graph();
        $parentOptions = $this->parentOptions($id, $skills, $children);
        $gradebooks = $this->gradebookOptions();
        if (!$id && $parent > 0 && !isset($parentOptions[$parent])) {
            throw $this->createAccessDeniedException();
        }
        $base = $this->formData($skill, $parents[$id] ?? [], $gradebooks, $parentOptions);
        if (!$id) {
            $base['parentIds'] = SkillAdministrationGraph::defaultParentIds(isset($parentOptions[1]), $parent);
            $base['gradebookIds'] = $parent ? array_values(array_intersect($this->gradebookIds($parent), array_keys($gradebooks))) : [];
        }

        return $this->reply([
            'item' => $base + ['canTranslate' => null !== $skill && $this->isGranted(Permission::TRANSLATE, $skill)], 'parents' => array_values($parentOptions), 'gradebooks' => array_values($gradebooks),
            'fields' => $this->fields->definitions($id), 'legacy' => false,
        ]);
    }

    #[Route('/{id}', name: 'admin_skill_definition_save', requirements: ['id' => '0|[1-9]\d*'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        $skill = $id ? $this->skill($id) : null;
        $this->denyAccessUnlessGranted(Permission::WRITE, $skill);

        try {
            $data = $request->toArray();
            if ([] !== array_diff(array_keys($data), ['title', 'shortCode', 'description', 'criteria', 'acquirable', 'parentIds', 'gradebookIds', 'extra', 'revision'])
                || !\is_bool($data['acquirable'] ?? null) || !\is_string($data['revision'] ?? null)) {
                throw new InvalidArgumentException('Invalid data');
            }
            $title = $this->text($data['title'] ?? null, 65535);
            $code = $this->text($data['shortCode'] ?? null, 255);
            $description = $this->text($data['description'] ?? null, 65535);
            $criteria = $this->text($data['criteria'] ?? null, 65535);
            if ('' === $title) {
                throw new InvalidArgumentException('Required field');
            }
            $parentIds = $this->ids($data['parentIds'] ?? null);
            $gradebookIds = $this->ids($data['gradebookIds'] ?? null);
            $this->fields->validate($data['extra'] ?? null, $id);
        } catch (InvalidArgumentException|JsonException $e) {
            return $this->reply(['error' => $e instanceof JsonException ? 'Invalid data' : $e->getMessage()], 422);
        }

        try {
            $saved = $this->em->wrapInTransaction(function () use ($id, $skill, $data, $title, $code, $description, $criteria, $parentIds, $gradebookIds): int {
                $this->lockGraph();
                $extra = $this->fields->validate($data['extra'] ?? null, $id);
                if (null !== $skill) {
                    $this->em->refresh($skill);
                    $this->denyAccessUnlessGranted(Permission::WRITE, $skill);
                }
                [$skills, $parents, $children] = $this->graph();
                $parentOptions = $this->parentOptions($id, $skills, $children);
                $gradebooks = $this->gradebookOptions();
                $existing = $parents[$id] ?? [];
                $before = $this->formData($skill, $existing, $gradebooks, $parentOptions);
                if ($before['revision'] !== $data['revision']) {
                    throw new ConflictHttpException('The configuration has changed. Please reload the page.');
                }
                $existingParentIds = array_map(static fn (SkillRelSkill $r): ?int => $r->getParent()?->getId(), $existing);
                $previousParentIds = array_values(array_filter($existingParentIds));
                // Keep inaccessible or historical links intact. They must not be silently cleared by an editor.
                $parentLinks = $existingParentIds;
                if (1 !== $id) {
                    if ([] !== array_diff($parentIds, array_keys($parentOptions))) {
                        throw new InvalidArgumentException('Invalid data');
                    }
                    $parentIds = array_values(array_unique([...$parentIds, ...array_diff($previousParentIds, array_keys($parentOptions))]));
                    $parentLinks = SkillAdministrationGraph::parentLinks($parentIds, $existingParentIds, isset($skills[1]), 0 === $id);
                    if ([] !== array_intersect(array_diff($parentLinks, $existingParentIds), [$id, ...SkillAdministrationGraph::descendants($id, $children)])) {
                        throw new InvalidArgumentException('Invalid data');
                    }
                }
                if ([] !== array_diff($gradebookIds, array_keys($gradebooks))) {
                    throw new InvalidArgumentException('Invalid data');
                }
                $oldGradebooks = $id ? $this->gradebookIds($id) : [];
                $gradebookIds = array_values(array_unique([...$gradebookIds, ...array_diff($oldGradebooks, array_keys($gradebooks))]));
                if (!$data['acquirable'] && [] !== array_diff($gradebookIds, $oldGradebooks)) {
                    throw new InvalidArgumentException('Invalid data');
                }
                if (null === $skill) {
                    $portal = $this->scope->creationPortal($this->actor());
                    if (null === $portal) {
                        throw $this->createAccessDeniedException();
                    }
                    $skill = (new Skill())->setAccessUrlId($portal);
                    $this->em->persist($skill);
                }
                $skill->setTranslatableLocale((string) $this->getParameter('locale'));
                $skill->setTitle($data['title'] === $before['title'] ? $before['title'] : $title)
                    ->setShortCode($data['shortCode'] === $before['shortCode'] ? $before['shortCode'] : $code)
                    ->setDescription($data['description'] === $before['description'] ? $before['description'] : $description)
                    ->setAcquirable($data['acquirable'])->setUpdatedAt($this->now())
                ;
                if (0 === $id || $data['criteria'] !== $before['criteria']) {
                    $skill->setCriteria($criteria);
                }
                $this->em->flush();
                if (1 !== $id) {
                    foreach ($existing as $relation) {
                        if (!\in_array($relation->getParent()?->getId(), $parentLinks, true)) {
                            $this->em->remove($relation);
                        }
                    }
                    foreach ($parentLinks as $parentId) {
                        if (!\in_array($parentId, $existingParentIds, true)) {
                            $this->em->persist((new SkillRelSkill())->setSkill($skill)->setParent(null === $parentId ? null : $skills[$parentId])->setLevel(0)->setRelationType(0));
                        }
                    }
                }
                foreach ($this->em->getRepository(SkillRelGradebook::class)->findBy(['skill' => $skill]) as $relation) {
                    if (!\in_array((int) $relation->getGradeBookCategory()->getId(), $gradebookIds, true)) {
                        $this->em->remove($relation);
                    }
                }
                foreach (array_diff($gradebookIds, $oldGradebooks) as $gradebookId) {
                    $category = $this->em->find(GradebookCategory::class, $gradebookId);
                    if (!$category instanceof GradebookCategory) {
                        throw new InvalidArgumentException('Invalid data');
                    }
                    $this->em->persist((new SkillRelGradebook())->setSkill($skill)->setGradeBookCategory($category));
                }
                $this->em->flush();
                $this->fields->save((int) $skill->getId(), $extra);

                return (int) $skill->getId();
            });
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        } catch (ConflictHttpException $e) {
            return $this->reply(['error' => $e->getMessage()], 409);
        }

        return $this->reply(['id' => $saved]);
    }

    #[Route('/{id}/status', name: 'admin_skill_definition_status', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 10)]
    public function status(int $id, Request $request): JsonResponse
    {
        $skill = $this->skill($id);
        $this->denyAccessUnlessGranted(Permission::WRITE, $skill);

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }
        if (1 !== \count($data) || !\is_bool($data['enabled'] ?? null)) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $this->em->wrapInTransaction(function () use ($id, $data): void {
            $this->lockGraph();
            [$skills, , $children] = $this->graph();
            $ids = $data['enabled'] ? [$id] : array_values(array_unique([$id, ...($children[$id] ?? [])]));
            foreach ($ids as $affected) {
                $this->denyAccessUnlessGranted(Permission::WRITE, $skills[$affected]);
            }
            foreach ($ids as $affected) {
                $skills[$affected]->setStatus($data['enabled'] ? Skill::STATUS_ENABLED : Skill::STATUS_DISABLED)->setUpdatedAt($this->now());
            }
        });

        return $this->reply(['updated' => true]);
    }

    #[Route('/{id}/translations/{field}', name: 'admin_skill_definition_translation', requirements: ['id' => '[1-9]\d*', 'field' => 'name|code'], methods: ['GET'], priority: 10)]
    public function translations(int $id, string $field): JsonResponse
    {
        $skill = $this->skill($id);
        $this->denyAccessUnlessGranted(Permission::TRANSLATE, $skill);
        $repo = $this->em->getRepository(Translation::class);
        $key = 'name' === $field ? 'title' : 'shortCode';
        $translations = $repo->findTranslations($skill);
        $skill->setTranslatableLocale((string) $this->getParameter('locale'));
        $this->em->refresh($skill);
        $items = [];
        foreach ($this->languages->getAllAvailable(true)->getQuery()->getResult() as $language) {
            $items[] = ['id' => $language->getId(), 'label' => $language->getOriginalName(), 'value' => $translations[$language->getIsocode()][$key] ?? ''];
        }

        return $this->reply(['original' => 'name' === $field ? $skill->getTitle() : $skill->getShortCode(), 'languages' => $items]);
    }

    #[Route('/{id}/translations/{field}', name: 'admin_skill_definition_translation_save', requirements: ['id' => '[1-9]\d*', 'field' => 'name|code'], methods: ['POST'], priority: 10)]
    public function saveTranslations(int $id, string $field, Request $request): JsonResponse
    {
        $skill = $this->skill($id);
        $this->denyAccessUnlessGranted(Permission::TRANSLATE, $skill);
        $key = 'name' === $field ? 'title' : 'shortCode';
        $languages = [];
        foreach ($this->languages->getAllAvailable(true)->getQuery()->getResult() as $language) {
            $languages[(int) $language->getId()] = $language;
        }

        try {
            $data = $request->toArray();
            $values = $data['values'] ?? null;
            if (1 !== \count($data) || !\is_array($values) || \count($values) > \count($languages)) {
                throw new InvalidArgumentException('Invalid data');
            }
            $normalized = [];
            foreach ($values as $languageId => $value) {
                if (!isset($languages[$languageId])) {
                    throw new InvalidArgumentException('Invalid data');
                }
                $normalized[$languageId] = $this->text($value, 'code' === $field ? 255 : 65535);
            }
        } catch (InvalidArgumentException|JsonException) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $this->em->wrapInTransaction(function () use ($skill, $key, $normalized, $languages): void {
            $this->lockGraph();
            $skill->setTranslatableLocale((string) $this->getParameter('locale'));
            $this->em->refresh($skill);
            $this->denyAccessUnlessGranted(Permission::TRANSLATE, $skill);
            $repo = $this->em->getRepository(Translation::class);
            foreach ($normalized as $languageId => $value) {
                // Preserve legacy behavior: empty values do not remove an existing translation.
                if ('' !== $value) {
                    $repo->translate($skill, $key, $languages[$languageId]->getIsocode(), $value);
                }
            }
        });

        return $this->reply(['updated' => true]);
    }

    private function skill(int $id): Skill
    {
        return $this->em->find(Skill::class, $id) ?? throw $this->createNotFoundException();
    }

    private function actor(): User
    {
        $actor = $this->getUser();
        if (!$actor instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $actor;
    }

    /**
     * @return array{array<int, Skill>, array<int, list<SkillRelSkill>>, array<int, list<int>>}
     */
    private function graph(): array
    {
        $skills = [];
        $parents = [];
        $children = [];
        foreach ($this->em->getRepository(Skill::class)->findBy([], ['title' => 'ASC', 'id' => 'ASC']) as $skill) {
            $skills[(int) $skill->getId()] = $skill;
        }
        foreach ($this->em->getRepository(SkillRelSkill::class)->findBy([], ['id' => 'ASC']) as $relation) {
            $id = (int) $relation->getSkill()->getId();
            $parents[$id][] = $relation;
            if (null !== $relation->getParent()) {
                $children[(int) $relation->getParent()->getId()][] = $id;
            }
        }

        return [$skills, $parents, $children];
    }

    private function lockGraph(): void
    {
        // All definition writers must lock the same portal row, even when the skill catalog is empty.
        // Do not use the current portal or a skill that may not exist in older installations.
        $anchor = $this->em->createQueryBuilder()
            ->select('a.id')
            ->from(AccessUrl::class, 'a')
            ->orderBy('a.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult()
        ;
        if (null === $anchor) {
            throw new ConflictHttpException('The configuration has changed. Please reload the page.');
        }
    }

    private function parentOptions(int $id, array $skills, array $children): array
    {
        $excluded = [$id, ...SkillAdministrationGraph::descendants($id, $children)];
        $options = [];
        $allowed = $this->scope->managedPortals($this->actor());
        foreach ($skills as $key => $skill) {
            if (!\in_array($key, $excluded, true) && (1 === $key || SkillAdministrationScope::includes($skill, $allowed))) {
                $options[$key] = ['value' => $key, 'label' => $skill->getTitle().' (#'.$key.')'];
            }
        }

        return $options;
    }

    private function gradebookOptions(): array
    {
        $scope = $this->scope->managedPortals($this->actor());
        $qb = $this->em->createQueryBuilder()->select('g.id AS id', 'g.title AS title', 'c.title AS course')
            ->from(GradebookCategory::class, 'g')->leftJoin('g.course', 'c')->orderBy('g.title', 'ASC')->addOrderBy('g.id', 'ASC')
        ;
        if (null !== $scope) {
            if ([] === $scope) {
                return [];
            }
            $qb->innerJoin(AccessUrlRelCourse::class, 'r', 'WITH', 'r.course = g.course')
                ->andWhere('IDENTITY(r.url) IN (:portals)')->setParameter('portals', $scope)->distinct()
            ;
        }
        $options = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $id = (int) $row['id'];
            $options[$id] = ['value' => $id, 'label' => ($row['course'] ? $row['course'].' — ' : '').$row['title'].' (#'.$id.')'];
        }

        return $options;
    }

    private function gradebookIds(int $id): array
    {
        $rows = $this->em->createQueryBuilder()->select('IDENTITY(r.gradeBookCategory) AS id')->from(SkillRelGradebook::class, 'r')
            ->where('IDENTITY(r.skill) = :id')->setParameter('id', $id)->orderBy('r.id', 'ASC')->getQuery()->getArrayResult()
        ;

        return array_values(array_unique(array_map('intval', array_column($rows, 'id'))));
    }

    private function formData(?Skill $skill, array $relations, array $gradebooks, array $parentOptions): array
    {
        $id = (int) $skill?->getId();
        if (null !== $skill) {
            $skill->setTranslatableLocale((string) $this->getParameter('locale'));
            $this->em->refresh($skill);
        }
        $parentLinks = array_map(static fn (SkillRelSkill $r): ?int => $r->getParent()?->getId(), $relations);
        $parentIds = array_values(array_unique(array_filter($parentLinks)));
        $gradebookIds = $id ? $this->gradebookIds($id) : [];
        $item = [
            'title' => $skill?->getTitle() ?? '', 'shortCode' => $skill?->getShortCode() ?? '', 'description' => $skill?->getDescription() ?? '',
            'criteria' => $skill?->getCriteria() ?? '', 'acquirable' => $skill?->isAcquirable() ?? true,
            'parentIds' => array_values(array_intersect($parentIds, array_keys($parentOptions))),
            'gradebookIds' => array_values(array_intersect($gradebookIds, array_keys($gradebooks))),
            'protectedParents' => \count(array_diff($parentIds, array_keys($parentOptions))),
            'protectedGradebooks' => \count(array_diff($gradebookIds, array_keys($gradebooks))),
        ];
        $item['revision'] = hash('sha256', serialize([$item, $parentLinks, $gradebookIds, $this->fields->definitions($id)]));

        return $item;
    }

    private function text(mixed $value, int $max): string
    {
        if (!\is_string($value) || !mb_check_encoding($value, 'UTF-8') || (255 === $max ? mb_strlen($value) : \strlen($value)) > $max) {
            throw new InvalidArgumentException('Invalid data');
        }

        return UserExtraFieldFormService::sanitizePlainText($value);
    }

    private function ids(mixed $value): array
    {
        if (!\is_array($value) || !array_is_list($value) || \count($value) > 10000) {
            throw new InvalidArgumentException('Invalid data');
        }
        foreach ($value as $id) {
            if (!\is_int($id) || $id < 1) {
                throw new InvalidArgumentException('Invalid data');
            }
        }

        return array_values(array_unique($value));
    }

    private function now(): DateTime
    {
        return new DateTime('now', new DateTimeZone('UTC'));
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
