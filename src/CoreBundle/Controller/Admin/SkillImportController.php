<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter as Permission;
use Chamilo\CoreBundle\Service\Admin\SkillCsvImportFile;
use Chamilo\CoreBundle\Service\Admin\SkillCsvImportService;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

#[IsGranted(Permission::WRITE)]
#[Route('/admin/skill-import-data')]
final class SkillImportController extends AbstractController
{
    public function __construct(
        private readonly SkillCsvImportService $import,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('', name: 'admin_skill_import_access', methods: ['GET'], priority: 10)]
    public function access(): JsonResponse
    {
        $this->import->portal($this->actor());

        return $this->reply(['allowed' => true]);
    }

    #[Route('/preview', name: 'admin_skill_import_preview', methods: ['POST'], priority: 10)]
    public function preview(Request $request): JsonResponse
    {
        return $this->process($request, false);
    }

    #[Route('/commit', name: 'admin_skill_import_commit', methods: ['POST'], priority: 10)]
    public function commit(Request $request): JsonResponse
    {
        return $this->process($request, true);
    }

    private function process(Request $request, bool $commit): JsonResponse
    {
        $actor = $this->actor();
        $portal = $this->import->portal($actor);
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid() || 'csv' !== strtolower($file->getClientOriginalExtension())) {
            return $this->reply(['error' => 'You must import a file corresponding to the selected format'], 400);
        }

        try {
            $parsed = SkillCsvImportFile::read($file->getPathname());
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage(), 'record' => $e->getCode()], 422);
        } catch (Throwable $e) {
            $this->logger->error('Skill CSV file could not be read.', ['exception' => $e]);

            return $this->reply(['error' => 'Unable to read import file.'], 500);
        }

        try {
            $fingerprint = $this->import->fingerprint($portal, $parsed['fingerprint']);
            if ($commit) {
                $provided = $request->request->all()['fingerprint'] ?? null;
                if (!\is_string($provided) || !hash_equals($fingerprint, $provided)) {
                    return $this->reply(['error' => 'The file or portal has changed. Validate the file again.'], 409);
                }
                $result = $this->import->import($parsed['rows'], $actor, $portal);

                return $this->reply(['created' => \count($result), 'items' => $result], 201);
            }
            $titles = array_column($parsed['rows'], 'title', 'id');
            $items = [];
            foreach ($parsed['rows'] as $row) {
                $items[] = ['id' => $row['id'], 'title' => $row['title'], 'parentId' => $row['parentId'], 'parentTitle' => null === $row['parentId'] ? null : $titles[$row['parentId']], 'record' => $row['record']];
            }

            return $this->reply(['fingerprint' => $fingerprint, 'items' => $items]);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->logger->error('Skill CSV import failed.', ['exception' => $e]);

            return $this->reply(['error' => 'Skill import failed. Check the skill list before retrying.'], 500);
        }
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
