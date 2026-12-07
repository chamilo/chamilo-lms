<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\PersonalFile;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Service\Storage\StorageQuotaService;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class AddVariantResourceFileAction
{
    public function __construct(
        private readonly Security $security,
        private readonly StorageQuotaService $storageQuotaService,
    ) {}

    public function __invoke(Request $request, EntityManagerInterface $em): ResourceFile
    {
        $uploadedFile = $request->files->get('file');
        if (!$uploadedFile) {
            throw new BadRequestHttpException('"file" is required');
        }

        $resourceNodeId = $request->request->get('resourceNodeId');
        if (!$resourceNodeId) {
            throw new BadRequestHttpException('"resourceNodeId" is required');
        }

        $resourceNode = $em->getRepository(ResourceNode::class)->find($resourceNodeId);
        if (!$resourceNode) {
            throw new NotFoundHttpException('ResourceNode not found');
        }

        // The operation is already restricted to administrators, which is what the documents
        // list requires to offer the action; edit permission on the target node is the
        // object-level half of that same check.
        if (!$this->security->isGranted(ResourceNodeVoter::EDIT, $resourceNode)) {
            throw new AccessDeniedException('Unauthorised access to resource');
        }

        $accessUrlId = $request->request->get('accessUrlId');
        $accessUrl = null;
        if ($accessUrlId) {
            $accessUrl = $em->getRepository(AccessUrl::class)->find($accessUrlId);
            if (!$accessUrl) {
                throw new NotFoundHttpException('AccessUrl not found');
            }
        }

        $resourceLanguage = $request->request->has('language')
            ? $this->findLanguageFromRequest($request, $em)
            : null;

        $existingResourceFile = null;
        foreach ($em->getRepository(ResourceFile::class)->findBy([
            'resourceNode' => $resourceNode,
            'accessUrl' => $accessUrl,
        ], ['id' => 'ASC']) as $candidate) {
            if (!$candidate->isDocumentAlternativeFormat()) {
                $existingResourceFile = $candidate;

                break;
            }
        }

        if ($existingResourceFile) {
            foreach ($resourceNode->getResourceFiles() as $candidate) {
                if ($candidate->getDocumentFormatSourceId() === $existingResourceFile->getId()) {
                    throw new BadRequestHttpException('Remove the alternative formats before replacing the original file.');
                }
            }

            $existingResourceFile->setTitle($uploadedFile->getClientOriginalName());
            $existingResourceFile->setFile($uploadedFile);
            $existingResourceFile->setUpdatedAt(DateTime::createFromImmutable(new DateTimeImmutable()));
            if ($request->request->has('language')) {
                $existingResourceFile->setLanguage($resourceLanguage);
            }
            $resourceFile = $existingResourceFile;
        } else {
            $resourceFile = new ResourceFile();
            $resourceFile->setTitle($uploadedFile->getClientOriginalName());
            $resourceFile->setFile($uploadedFile);
            $resourceFile->setResourceNode($resourceNode);
            if ($request->request->has('language')) {
                $resourceFile->setLanguage($resourceLanguage);
            }

            if ($accessUrl) {
                $resourceFile->setAccessUrl($accessUrl);
            }
        }

        $personalFile = $em->getRepository(PersonalFile::class)->findOneBy(['resourceNode' => $resourceNode]);

        return $em->wrapInTransaction(function () use ($em, $resourceFile, $personalFile, $resourceNode, $uploadedFile, $existingResourceFile): ResourceFile {
            $owner = $resourceNode->getCreator();
            if ($personalFile instanceof PersonalFile && null !== $owner) {
                $this->storageQuotaService->lockUser($owner);
                $oldSize = $existingResourceFile instanceof ResourceFile ? (int) ($existingResourceFile->getSize() ?? 0) : 0;
                $this->storageQuotaService->assertPersonalQuota($owner, (int) ($uploadedFile->getSize() ?: 0), $oldSize);
            }

            $em->persist($resourceFile);

            return $resourceFile;
        });
    }

    private function findLanguageFromRequest(Request $request, EntityManagerInterface $em): ?Language
    {
        $languageCode = trim((string) $request->request->get('language', ''));
        if ('' === $languageCode) {
            return null;
        }

        if (preg_match('#/api/languages/(\d+)#', $languageCode, $matches)) {
            $language = $em->getRepository(Language::class)->find((int) $matches[1]);

            if ($language instanceof Language) {
                return $language;
            }

            throw new BadRequestHttpException('Invalid resource language.');
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{1,8}$/', $languageCode)) {
            throw new BadRequestHttpException('Invalid resource language.');
        }

        $language = $em->getRepository(Language::class)->findOneBy([
            'isocode' => $languageCode,
            'available' => true,
        ]);

        if ($language instanceof Language) {
            return $language;
        }

        throw new BadRequestHttpException('Invalid resource language.');
    }
}
