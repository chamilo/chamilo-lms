<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Level;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillLevelProfile;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillLevelAdministrationVoter;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(SkillLevelAdministrationVoter::MANAGE)]
#[Route('/admin/skill-level-data/{kind}', requirements: ['kind' => 'assignments|profiles|levels'])]
final class SkillLevelAdministrationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('', name: 'admin_skill_level_list', methods: ['GET'], priority: 10)]
    public function list(string $kind): JsonResponse
    {
        $items = match ($kind) {
            'assignments' => array_map($this->skillDefinition(...), $this->em->getRepository(Skill::class)->findBy([], ['title' => 'ASC', 'id' => 'ASC'])),
            'profiles' => array_map($this->profileDefinition(...), $this->profiles()),
            'levels' => array_map($this->levelDefinition(...), $this->em->getRepository(Level::class)->findBy([], ['position' => 'ASC', 'id' => 'ASC'])),
            default => throw $this->createNotFoundException(),
        };

        return $this->reply(['items' => $items]);
    }

    #[Route('/{id}', name: 'admin_skill_level_detail', requirements: ['id' => '0|[1-9]\d*'], methods: ['GET'], priority: 10)]
    public function detail(string $kind, int $id): JsonResponse
    {
        $item = match ($kind) {
            'assignments' => $this->skillDefinition($this->skill($id)),
            'profiles' => $id ? $this->profileDefinition($this->profile($id)) : ['title' => ''],
            'levels' => $id ? $this->levelDefinition($this->level($id)) : ['title' => '', 'shortTitle' => '', 'description' => '', 'profileId' => null],
            default => throw $this->createNotFoundException(),
        };

        $profiles = [];
        if ('profiles' !== $kind) {
            foreach ($this->profiles() as $profile) {
                $profiles[] = ['value' => $profile->getId(), 'label' => $profile->getTitle()];
            }
        }

        return $this->reply(['item' => $item, 'profiles' => $profiles]);
    }

    #[Route('/{id}', name: 'admin_skill_level_save', requirements: ['id' => '0|[1-9]\d*'], methods: ['POST'], priority: 10)]
    public function save(string $kind, int $id, Request $request): JsonResponse
    {
        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }

        if ('assignments' === $kind) {
            if (1 !== \count($data) || !$this->validId($data['profileId'] ?? null)) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
            $skill = $this->skill($id);
            $profile = $this->profile($data['profileId']);
            $skill->setLevelProfile($profile);
            $this->em->flush();

            return $this->reply($this->skillDefinition($skill));
        }

        $title = $this->text($data['title'] ?? null, 255);
        if (null === $title) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }

        if ('profiles' === $kind) {
            if (1 !== \count($data)) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
            $profile = $id ? $this->profile($id) : new SkillLevelProfile();
            $profile->setTitle($title);
            if (!$id) {
                $this->em->persist($profile);
            }
            $this->em->flush();

            return $this->reply($this->profileDefinition($profile), $id ? 200 : 201);
        }

        if ('levels' !== $kind) {
            throw $this->createNotFoundException();
        }
        $shortTitle = $this->text($data['shortTitle'] ?? null, 255);
        $description = $data['description'] ?? null;
        if (4 !== \count($data) || null === $shortTitle || !\is_string($description)
            || !$this->validId($data['profileId'] ?? null)) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $profile = $this->profile($data['profileId']);
        $level = $id ? $this->level($id) : new Level();
        if (!$id || $level->getProfile()?->getId() !== $profile->getId()) {
            // An acquired level must keep its original scale, even after a skill changes profile.
            if ($id && $this->levelInUse($id)) {
                return $this->reply(['error' => 'This level is in use.'], 409);
            }
            $level->setProfile($profile)->setPosition($this->nextPosition($profile));
        }
        $level->setTitle($title)->setShortTitle($shortTitle)->setDescription($description);
        if (!$id) {
            $this->em->persist($level);
        }
        $this->em->flush();

        return $this->reply($this->levelDefinition($level), $id ? 200 : 201);
    }

    #[Route('/{id}/delete', name: 'admin_skill_level_delete', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 10)]
    public function delete(string $kind, int $id): JsonResponse
    {
        if ('profiles' === $kind) {
            $profile = $this->profile($id);
            if ($this->em->getRepository(Skill::class)->count(['levelProfile' => $id]) > 0
                || $this->em->getRepository(Level::class)->count(['profile' => $id]) > 0) {
                return $this->reply(['error' => 'Profile is in use.'], 409);
            }
            $this->em->remove($profile);
        } elseif ('levels' === $kind) {
            $level = $this->level($id);
            if ($this->levelInUse($id)) {
                return $this->reply(['error' => 'This level is in use.'], 409);
            }
            $this->em->remove($level);
        } else {
            // This page manages profile assignments, not skill deletion.
            throw $this->createNotFoundException();
        }

        try {
            $this->em->flush();
        } catch (ForeignKeyConstraintViolationException) {
            return $this->reply(['error' => 'Delete error'], 409);
        }

        return $this->reply(['deleted' => true]);
    }

    #[Route('/{id}/move', name: 'admin_skill_level_move', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 10)]
    public function move(string $kind, int $id, Request $request): JsonResponse
    {
        if ('levels' !== $kind) {
            throw $this->createNotFoundException();
        }

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }
        $direction = $data['direction'] ?? null;
        if (1 !== \count($data) || !\in_array($direction, ['up', 'down'], true)) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $level = $this->level($id);
        $profile = $level->getProfile();
        if (null === $profile) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $levels = $this->em->getRepository(Level::class)->findBy(['profile' => $profile->getId()], ['position' => 'ASC', 'id' => 'ASC']);
        foreach ($levels as $index => $candidate) {
            if ($candidate->getId() !== $id) {
                continue;
            }
            $neighbor = $levels[$index + ('up' === $direction ? -1 : 1)] ?? null;
            if (null !== $neighbor) {
                if ($neighbor->getPosition() === $level->getPosition()) {
                    return $this->reply(['error' => 'The configuration has changed. Please reload the page.'], 409);
                }
                // Gedmo Sortable shifts the other levels within the same profile.
                $level->setPosition($neighbor->getPosition());
                $this->em->flush();
            }

            return $this->reply(['saved' => true]);
        }

        throw $this->createNotFoundException();
    }

    private function skill(int $id): Skill
    {
        return $this->em->find(Skill::class, $id) ?? throw $this->createNotFoundException();
    }

    private function profile(int $id): SkillLevelProfile
    {
        return $this->em->find(SkillLevelProfile::class, $id) ?? throw $this->createNotFoundException();
    }

    private function level(int $id): Level
    {
        return $this->em->find(Level::class, $id) ?? throw $this->createNotFoundException();
    }

    /**
     * @return list<SkillLevelProfile>
     */
    private function profiles(): array
    {
        return $this->em->getRepository(SkillLevelProfile::class)->findBy([], ['title' => 'ASC', 'id' => 'ASC']);
    }

    private function skillDefinition(Skill $skill): array
    {
        return [
            'id' => $skill->getId(), 'title' => $skill->getTitle(), 'shortCode' => $skill->getShortCode(),
            'profileId' => $skill->getLevelProfile()?->getId(), 'profileTitle' => $skill->getLevelProfile()?->getTitle(),
        ];
    }

    private function profileDefinition(SkillLevelProfile $profile): array
    {
        $levels = [];
        foreach ($profile->getLevels() as $level) {
            $levels[] = $this->levelDefinition($level);
        }
        usort($levels, static fn (array $a, array $b): int => [$a['position'], $a['id']] <=> [$b['position'], $b['id']]);

        return ['id' => $profile->getId(), 'title' => $profile->getTitle(), 'levels' => $levels];
    }

    private function levelDefinition(Level $level): array
    {
        return [
            'id' => $level->getId(), 'title' => $level->getTitle(), 'shortTitle' => $level->getShortTitle(),
            'description' => $level->getDescription(), 'profileId' => $level->getProfile()?->getId(),
            'profileTitle' => $level->getProfile()?->getTitle(), 'position' => $level->getPosition(),
        ];
    }

    private function nextPosition(SkillLevelProfile $profile): int
    {
        $last = $this->em->getRepository(Level::class)->findOneBy(['profile' => $profile->getId()], ['position' => 'DESC']);

        return null === $last ? 0 : $last->getPosition() + 1;
    }

    private function levelInUse(int $id): bool
    {
        return $this->em->getRepository(SkillRelUser::class)->count(['acquiredLevel' => $id]) > 0;
    }

    /**
     * @psalm-assert-if-true positive-int $id
     */
    private function validId(mixed $id): bool
    {
        return \is_int($id) && $id > 0;
    }

    private function text(mixed $value, int $max): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return '' !== $value && mb_strlen($value) <= $max ? $value : null;
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
