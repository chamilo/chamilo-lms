<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CommonFile;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CommonFileHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\CommonFileRepository;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const DATE_ATOM;
use const PHP_SESSION_ACTIVE;

/**
 * Data source of the "Common files" administration page (/admin/common-files): the public files of
 * the current access URL. Only the administrators of this URL manage them; every action is limited
 * to the files of the current URL.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/common-files-data')]
class CommonFileController extends AbstractController
{
    public function __construct(
        private readonly CommonFileRepository $repository,
        private readonly CommonFileHelper $commonFileHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly UserHelper $userHelper,
        private readonly EntityManagerInterface $entityManager,
    ) {}

    #[Route('', name: 'admin_common_files_data', methods: ['GET'])]
    public function list(): JsonResponse
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        $items = array_map(
            fn (CommonFile $file): array => $this->serialize($file),
            $this->repository->findByUrl($this->getCurrentUrl())
        );

        return $this->json([
            'items' => $items,
            'allowedExtensions' => array_keys(CommonFileHelper::ALLOWED_TYPES),
        ]);
    }

    #[Route('', name: 'admin_common_files_data_upload', methods: ['POST'])]
    public function upload(Request $request): JsonResponse
    {
        $url = $this->getCurrentUrl();
        $creator = $this->userHelper->getCurrent();

        $uploads = $request->files->all('files');
        if ([] === $uploads) {
            return $this->json(['error' => 'Please select a file.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $created = [];
        $errors = [];
        foreach ($uploads as $upload) {
            if (!$upload instanceof UploadedFile) {
                continue;
            }

            try {
                $created[] = $this->serialize($this->commonFileHelper->create($upload, $url, $creator));
            } catch (FilesystemException|InvalidArgumentException $e) {
                $errors[] = ['file' => $upload->getClientOriginalName(), 'error' => $e->getMessage()];
            }
        }

        return $this->json(
            ['items' => $created, 'errors' => $errors],
            [] === $created ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_CREATED
        );
    }

    #[Route('/{id}', name: 'admin_common_files_data_rename', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function rename(int $id, Request $request): JsonResponse
    {
        $file = $this->getFileOfCurrentUrl($id);

        $data = json_decode($request->getContent(), true) ?? [];
        $title = trim((string) ($data['title'] ?? ''));
        if ('' === $title) {
            return $this->json(['error' => 'The title is required.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $file->setTitle(mb_substr($title, 0, 255));
        $this->entityManager->flush();

        return $this->json($this->serialize($file));
    }

    #[Route('/{id}/replace', name: 'admin_common_files_data_replace', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function replace(int $id, Request $request): JsonResponse
    {
        $file = $this->getFileOfCurrentUrl($id);

        $upload = $request->files->get('file');
        if (!$upload instanceof UploadedFile) {
            return $this->json(['error' => 'Please select a file.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->commonFileHelper->replace($file, $upload);
        } catch (FilesystemException|InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->serialize($file));
    }

    #[Route('/{id}', name: 'admin_common_files_data_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $file = $this->getFileOfCurrentUrl($id);

        try {
            $this->commonFileHelper->delete($file);
        } catch (FilesystemException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => true]);
    }

    private function getCurrentUrl(): AccessUrl
    {
        $url = $this->accessUrlHelper->getCurrent();
        if (null === $url) {
            throw new NotFoundHttpException();
        }

        return $url;
    }

    /**
     * A file of another URL answers as if it did not exist.
     */
    private function getFileOfCurrentUrl(int $id): CommonFile
    {
        $file = $this->repository->findOneOfUrl($id, $this->getCurrentUrl());
        if (null === $file) {
            throw new NotFoundHttpException();
        }

        return $file;
    }

    private function serialize(CommonFile $file): array
    {
        return [
            'id' => $file->getId(),
            'title' => $file->getTitle(),
            'fileName' => $file->getFileName(),
            'url' => $this->commonFileHelper->getPublicPath($file),
            'mimeType' => $file->getMimeType(),
            'size' => $file->getSize(),
            'isImage' => CommonFileHelper::isImageFileName($file->getFileName()),
            'creator' => $file->getCreator()?->getFullName(),
            'createdAt' => $file->getCreatedAt()->format(DATE_ATOM),
            'updatedAt' => $file->getUpdatedAt()->format(DATE_ATOM),
        ];
    }
}
