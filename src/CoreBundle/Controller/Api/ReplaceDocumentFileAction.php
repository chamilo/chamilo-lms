<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Service\Resource\ResourceHistoryService;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use DateTime;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\Exception\CannotWriteFileException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Throwable;

use const PATHINFO_EXTENSION;

class ReplaceDocumentFileAction extends BaseResourceFileAction
{
    public function __invoke(
        CDocument $document,
        Request $request,
        ResourceNodeRepository $resourceNodeRepository,
        EntityManagerInterface $em,
        CourseRepository $courseRepository,
        CDocumentRepository $documentRepository,
        CourseHelper $courseHelper,
        ResourceHistoryService $history,
    ): Response {
        $uploadedFile = $request->files->get('file');
        if (!$uploadedFile) {
            throw new BadRequestHttpException('"file" is required.');
        }

        $resourceNode = $document->getResourceNode();
        if (!$resourceNode) {
            throw new BadRequestHttpException('ResourceNode not found.');
        }

        if ($resourceNode->hasDocumentAlternativeFormats()) {
            throw new BadRequestHttpException('Remove the alternative formats before replacing the original file.');
        }

        $resourceFile = $resourceNode->getFirstResourceFile();
        if (!$resourceFile) {
            throw new BadRequestHttpException('No file found in the resource node.');
        }

        // Quota check BEFORE moving the file
        $oldBytes = (int) ($resourceFile->getSize() ?? 0);
        $newBytes = (int) ($uploadedFile->getSize() ?? 0);
        $deltaBytes = $newBytes - $oldBytes;

        if ($deltaBytes > 0) {
            $courses = [];
            foreach ($resourceNode->getResourceLinks() as $rl) {
                if ($rl instanceof ResourceLink && null !== $rl->getCourse()) {
                    $course = $rl->getCourse();
                    $courses[(int) $course->getId()] = $course;
                }
            }

            foreach ($courses as $course) {
                try {
                    $courseHelper->assertCanStoreDocumentBytes($course, $deltaBytes);
                } catch (Throwable $e) {
                    throw new BadRequestHttpException(\sprintf('Not enough space in course #%d.', (int) $course->getId()));
                }
            }
        }

        $rel = (string) $resourceNodeRepository->getFilename($resourceFile);
        if ('' === $rel) {
            throw new BadRequestHttpException('File path could not be resolved.');
        }

        // Only HTML documents keep versions, as in the editor.
        $isHtml = static fn (string $name): bool => \in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['html', 'htm'], true);
        $before = 'file' === $document->getFiletype()
            && $isHtml((string) $uploadedFile->getClientOriginalName())
            && ('text/html' === $resourceFile->getMimeType() || $isHtml((string) $resourceFile->getOriginalName()))
            && $resourceNodeRepository->getFileSystem()->fileExists($rel) ? $resourceNodeRepository->getFileSystem()->read($rel) : false;

        $newFileName = (string) $uploadedFile->getClientOriginalName();
        $document->setTitle($newFileName);
        $resourceNode->setTitle($newFileName);

        // VichUploader stores the new file, under a new name, when Doctrine saves this change.
        $resourceFile->setFile($uploadedFile);
        $resourceNode->setUpdatedAt(new DateTime());

        try {
            $em->wrapInTransaction(static function () use ($em, $resourceNode, $resourceFile, $uploadedFile, $before, $history): void {
                if (false !== $before) {
                    $em->lock($resourceNode, LockMode::PESSIMISTIC_WRITE);
                    $history->record($resourceNode, $resourceFile, $before, $uploadedFile->getContent(), 'replace');
                    // VichUploader detects the type while it saves, and an HTML fragment looks like plain text.
                    $em->flush();
                    $resourceFile->setMimeType('text/html');
                }
            });
        } catch (CannotWriteFileException $e) {
            throw new BadRequestHttpException(\sprintf('Failed to store the file: %s', $e->getMessage()));
        }

        return new Response('Document replaced successfully.', Response::HTTP_OK);
    }
}
