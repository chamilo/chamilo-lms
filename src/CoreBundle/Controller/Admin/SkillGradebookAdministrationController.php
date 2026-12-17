<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter as Permission;
use Chamilo\CoreBundle\Service\Admin\SkillGradebookAdministration;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(Permission::VIEW)]
#[Route('/admin/skill-gradebook-data')]
final class SkillGradebookAdministrationController extends AbstractController
{
    public function __construct(
        private readonly SkillGradebookAdministration $administration
    ) {}

    #[Route('', name: 'admin_skill_gradebook_list', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        return $this->reply(['items' => $this->administration->list($this->actor()), 'canEdit' => $this->isGranted(Permission::WRITE)]);
    }

    #[Route('/{id}', name: 'admin_skill_gradebook_detail', requirements: ['id' => '[1-9]\d*'], methods: ['GET'], priority: 10)]
    #[IsGranted(Permission::WRITE)]
    public function detail(int $id): JsonResponse
    {
        return $this->reply($this->administration->detail($this->actor(), $id));
    }

    #[Route('/{id}', name: 'admin_skill_gradebook_save', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 10)]
    #[IsGranted(Permission::WRITE)]
    public function save(int $id, Request $request): JsonResponse
    {
        try {
            $data = $request->toArray();
            $selected = $data['skillIds'] ?? null;
            $revision = $data['revision'] ?? null;
            if ([] !== array_diff(array_keys($data), ['skillIds', 'revision']) || !\is_array($selected) || !array_is_list($selected)
                || !\is_string($revision) || !preg_match('/\A[a-f0-9]{64}\z/', $revision)) {
                throw new InvalidArgumentException('Invalid data');
            }
            foreach ($selected as $skillId) {
                if (!\is_int($skillId) || $skillId <= 0) {
                    throw new InvalidArgumentException('Invalid data');
                }
            }
            $this->administration->save($this->actor(), $id, array_values(array_unique($selected)), $revision);
        } catch (InvalidArgumentException|JsonException $e) {
            return $this->reply(['error' => 'Invalid data'], 422);
        } catch (ConflictHttpException $e) {
            return $this->reply(['error' => $e->getMessage()], 409);
        }

        return $this->reply(['id' => $id]);
    }

    private function actor(): User
    {
        $actor = $this->getUser();
        if (!$actor instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $actor;
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
