<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Throwable;

class ReplaceDocumentFileAction extends BaseResourceFileAction
{
    public function __invoke(
        CDocument $document,
        Request $request,
        ResourceNodeRepository $resourceNodeRepository,
        EntityManagerInterface $em,
        CourseRepository $courseRepository,
        CDocumentRepository $documentRepository,
        CourseHelper $courseHelper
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

        $stream = fopen($uploadedFile->getPathname(), 'r');
        if (false === $stream) {
            throw new RuntimeException('The uploaded file could not be read.');
        }

        try {
            $resourceNodeRepository->getFileSystem()->writeStream($rel, $stream);
        } catch (FilesystemException $e) {
            throw new BadRequestHttpException(\sprintf('Failed to store the file: %s', $e->getMessage()));
        } finally {
            if (\is_resource($stream)) {
                fclose($stream);
            }
        }

        $resourceFile->setSize($newBytes);
        $newFileName = (string) $uploadedFile->getClientOriginalName();
        $document->setTitle($newFileName);
        $resourceNode->setTitle($newFileName);

        $resourceFile->setOriginalName($newFileName);
        $resourceNode->setUpdatedAt(new DateTime());

        $em->persist($document);
        $em->persist($resourceNode);
        $em->persist($resourceFile);
        $em->flush();

        return new Response('Document replaced successfully.', Response::HTTP_OK);
    }
}
