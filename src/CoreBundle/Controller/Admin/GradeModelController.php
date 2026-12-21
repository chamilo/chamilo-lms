<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradeComponents;
use Chamilo\CoreBundle\Entity\GradeModel;
use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Chamilo\CoreBundle\Helpers\GradeModelComponentLimit;
use Chamilo\CoreBundle\Helpers\SettingsManagerHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/grade-models-data')]
final class GradeModelController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settings,
        private readonly SettingsManagerHelper $settingsHelper,
    ) {}

    #[Route('', name: 'admin_grade_models_data', methods: ['GET'], priority: 10)]
    public function list(): JsonResponse
    {
        $this->checkEnabled();
        $items = [];
        foreach ($this->em->getRepository(GradeModel::class)->findBy([], ['title' => 'ASC']) as $model) {
            $items[] = [
                'id' => $model->getId(),
                'title' => $model->getTitle(),
                'description' => $this->sanitize($model->getDescription() ?? ''),
                'components' => array_map(static fn (GradeComponents $c): array => [
                    'id' => $c->getId(), 'title' => $c->getTitle(), 'acronym' => $c->getAcronym(), 'percentage' => $c->getPercentage(),
                ], $this->components($model)),
                'inUse' => $this->inUse($model),
            ];
        }

        return $this->reply(['items' => $items, 'maxComponents' => GradeModelComponentLimit::MAX_COMPONENTS]);
    }

    #[Route('', name: 'admin_grade_models_create', methods: ['POST'], priority: 10)]
    public function create(Request $request): JsonResponse
    {
        return $this->save($request, null);
    }

    #[Route('/{id}', name: 'admin_grade_models_update', requirements: ['id' => '[1-9]\d*'], methods: ['PUT'], priority: 10)]
    public function update(Request $request, int $id): JsonResponse
    {
        return $this->save($request, $id);
    }

    #[Route('/{id}', name: 'admin_grade_models_delete', requirements: ['id' => '[1-9]\d*'], methods: ['DELETE'], priority: 10)]
    public function delete(int $id): JsonResponse
    {
        $this->checkEnabled();

        return $this->em->wrapInTransaction(function () use ($id): JsonResponse {
            $model = $this->findLocked($id);
            if ($this->inUse($model)) {
                return $this->reply(['error' => 'This grading model is in use.'], 409);
            }
            $this->em->remove($model);

            return $this->reply(['id' => $id]);
        });
    }

    private function save(Request $request, ?int $id): JsonResponse
    {
        $this->checkEnabled();

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }

        return $this->em->wrapInTransaction(function () use ($data, $id): JsonResponse {
            $model = null === $id ? new GradeModel() : $this->findLocked($id);
            $existing = [];
            if (null !== $id) {
                foreach ($this->components($model) as $component) {
                    $existing[$component->getId()] = $component;
                }
            }
            $rows = $data['components'] ?? null;
            if (!\is_string($data['title'] ?? null) || '' === trim(strip_tags($data['title']))
                || !\is_string($data['description'] ?? null) || !\is_array($rows) || !array_is_list($rows)
                || [] === $rows || \count($rows) > GradeModelComponentLimit::slotCount(\count($existing))) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
            $seen = [];
            $sum = 0.0;
            foreach ($rows as $row) {
                if (!\is_array($row) || !\is_string($row['title'] ?? null) || '' === trim(strip_tags($row['title']))
                    || !\is_string($row['acronym'] ?? null) || '' === trim(strip_tags($row['acronym'])) || mb_strlen($row['acronym']) > 255
                    || !\is_string($row['percentage'] ?? null) || !preg_match('/\A\d{1,3}(?:\.\d{1,8})?\z/', $row['percentage'])
                    || (float) $row['percentage'] > 100) {
                    return $this->reply(['error' => 'Invalid data'], 422);
                }
                $componentId = $row['id'] ?? null;
                if (null !== $componentId) {
                    if (!\is_int($componentId) || !isset($existing[$componentId]) || isset($seen[$componentId])) {
                        return $this->reply(['error' => 'Invalid data'], 422);
                    }
                    $seen[$componentId] = true;
                }
                $sum += (float) $row['percentage'];
            }
            if (abs($sum - 100) > 0.00000001) {
                return $this->reply(['error' => 'The sum of all values must be 100'], 422);
            }
            $model->setTitle(trim(strip_tags($data['title'])))->setDescription($this->sanitize($data['description']));
            $this->em->persist($model);
            foreach ($rows as $row) {
                $component = isset($row['id']) ? $existing[$row['id']] : new GradeComponents();
                $component->setGradeModel($model)->setTitle(trim(strip_tags($row['title'])))
                    ->setAcronym(trim(strip_tags($row['acronym'])))->setPercentage($row['percentage'])
                ;
                $this->em->persist($component);
            }
            foreach (array_diff_key($existing, $seen) as $component) {
                $this->em->remove($component);
            }
            $this->em->flush();

            return $this->reply(['id' => $model->getId()], null === $id ? 201 : 200);
        });
    }

    private function findLocked(int $id): GradeModel
    {
        $model = $this->em->find(GradeModel::class, $id, LockMode::PESSIMISTIC_WRITE);
        if (!$model instanceof GradeModel) {
            throw $this->createNotFoundException();
        }

        return $model;
    }

    private function components(GradeModel $model): array
    {
        return $this->em->getRepository(GradeComponents::class)->findBy(['gradeModel' => $model], ['id' => 'ASC']);
    }

    private function inUse(GradeModel $model): bool
    {
        $key = 'gradebook.gradebook_default_grade_model_id';
        if ($this->em->getRepository(GradebookCategory::class)->count(['gradeModel' => $model]) > 0
            || (int) $this->settings->getSetting($key, true) === $model->getId()) {
            return true;
        }

        // Protect stored defaults across all access URLs, including currently locked settings.
        foreach ($this->em->getRepository(SettingsCurrent::class)->findBy([
            'category' => 'gradebook',
            'variable' => 'gradebook_default_grade_model_id',
        ]) as $setting) {
            if ((int) $setting->getSelectedValue() === $model->getId()) {
                return true;
            }
        }

        // Configuration overrides may define a default without a corresponding database row.
        foreach ($this->em->getRepository(AccessUrl::class)->findAll() as $url) {
            if ((int) $this->settingsHelper->getOverride($key, $url) === $model->getId()) {
                return true;
            }
        }

        return false;
    }

    private function checkEnabled(): void
    {
        if (!\in_array($this->settings->getSetting('gradebook.gradebook_enable_grade_model', true), ['true', true], true)) {
            throw $this->createAccessDeniedException();
        }
    }

    private function sanitize(string $html): string
    {
        return (new HtmlSanitizer((new HtmlSanitizerConfig())->allowSafeElements()))->sanitize($html);
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
