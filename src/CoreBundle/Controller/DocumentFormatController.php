<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\IsAllowedToEditHelper;
use Chamilo\CoreBundle\Helpers\ResourceFileHelper;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\ResourceNodeVoter;
use Chamilo\CoreBundle\Service\Document\DocumentFormatPolicy;
use Chamilo\CoreBundle\Service\Storage\StorageQuotaService;
use Chamilo\CourseBundle\Entity\CDocument;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Multipart uploads and streaming URLs reuse the existing resource-file storage. */
#[Route('/r/documents/{iid}/formats', requirements: ['iid' => '\d+'])]
#[IsGranted('ROLE_USER')]
final class DocumentFormatController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CidReqHelper $context,
        private readonly IsAllowedToEditHelper $allowedToEdit,
        private readonly ResourceFileHelper $fileHelper,
        private readonly ResourceNodeRepository $nodes,
        private readonly CourseHelper $courseHelper,
        private readonly StorageQuotaService $quota,
    ) {}

    #[Route('', name: 'chamilo_core_document_formats_list', methods: ['GET'])]
    public function list(#[MapEntity(id: 'iid')] CDocument $document): JsonResponse
    {
        $node = $this->viewNode($document);
        $source = $this->source($node);
        $formats = [];
        if (null !== $source) {
            foreach ($node->getResourceFiles() as $file) {
                if ($this->fileHelper->isDocumentFormatAvailable($node, $file)) {
                    $formats[] = $this->describe($node, $file);
                }
            }
        }

        return $this->json([
            'source' => null === $source ? null : $this->describe($node, $source),
            'formats' => $formats,
            'canManage' => $this->canManage($document, $node, $source),
        ]);
    }

    #[Route('', name: 'chamilo_core_document_formats_upload', methods: ['POST'])]
    public function upload(#[MapEntity(id: 'iid')] CDocument $document, Request $request): JsonResponse
    {
        $node = $this->viewNode($document);
        $source = $this->source($node);
        if (!$this->canManage($document, $node, $source)) {
            throw $this->createAccessDeniedException('You cannot manage alternative formats of this document.');
        }

        $uploaded = $request->files->get('file');
        $label = trim($request->request->getString('label'));
        if (!$uploaded instanceof UploadedFile || !$uploaded->isValid() || $uploaded->getSize() <= 0) {
            throw new BadRequestHttpException('A valid media file is required.');
        }
        if ('' === $label || mb_strlen($label) > 80 || preg_match('/[\x00-\x1F\x7F]/u', $label)) {
            throw new BadRequestHttpException('Enter a format label of up to 80 characters.');
        }
        $mime = $uploaded->getMimeType();
        if (!DocumentFormatPolicy::accepts($source->getMimeType(), $mime, $uploaded->getClientOriginalName())) {
            throw new BadRequestHttpException('Upload a supported file of the same media type as the original.');
        }

        $course = $this->context->requireDoctrineCourseEntity();
        $format = $this->em->wrapInTransaction(function () use ($course, $node, $source, $uploaded, $label, $mime): ResourceFile {
            $this->quota->lockCourse($course);

            try {
                $this->courseHelper->assertCanStoreDocumentBytes($course, (int) $uploaded->getSize());
            } catch (RuntimeException $exception) {
                throw new BadRequestHttpException('Not enough space in the course.', $exception);
            }
            $format = (new ResourceFile())
                ->setTitle($uploaded->getClientOriginalName())
                ->setMimeType($mime)
                ->setLanguage($source->getLanguage())
                ->setFile($uploaded)
                ->markAsDocumentAlternativeFormat((int) $source->getId(), $label)
            ;
            $node->addResourceFile($format);
            $this->em->persist($format);

            return $format;
        });

        return $this->json($this->describe($node, $format), 201);
    }

    #[Route('/{formatId}', name: 'chamilo_core_document_formats_delete', requirements: ['formatId' => '\d+'], methods: ['DELETE'])]
    public function delete(#[MapEntity(id: 'iid')] CDocument $document, int $formatId): JsonResponse
    {
        $node = $this->viewNode($document);
        $source = $this->source($node);
        if (!$this->canManage($document, $node, $source)) {
            throw $this->createAccessDeniedException('You cannot manage alternative formats of this document.');
        }
        $file = $this->em->find(ResourceFile::class, $formatId);
        if (!$file instanceof ResourceFile || !$this->fileHelper->isDocumentFormatAvailable($node, $file)) {
            throw new NotFoundHttpException('Alternative format not available.');
        }
        $this->em->remove($file);
        $this->em->flush();

        return $this->json(['success' => true]);
    }

    private function viewNode(CDocument $document): ResourceNode
    {
        $course = $this->context->requireDoctrineCourseEntity();
        $node = $document->getResourceNode() ?? throw new NotFoundHttpException('Document not found.');
        $this->denyAccessUnlessGranted(ResourceNodeVoter::VIEW, $node);
        foreach ($node->getResourceLinks() as $link) {
            if (null === $link->getDeletedAt() && $link->getCourse()?->getId() === $course->getId()) {
                return $node;
            }
        }

        throw new NotFoundHttpException('Document not found in this course.');
    }

    private function source(ResourceNode $node): ?ResourceFile
    {
        $file = $this->fileHelper->resolveResourceFileByAccessUrl($node);

        return null !== $file && null !== DocumentFormatPolicy::family($file->getMimeType()) ? $file : null;
    }

    private function canManage(CDocument $document, ResourceNode $node, ?ResourceFile $source): bool
    {
        if (null === $source || null === $source->getId() || null !== $source->getAccessUrl()
            || $document->getReadonly() || !\in_array($document->getFiletype(), ['file', 'video'], true)
            || (int) $this->context->getGroupId() > 0
            || !$this->isGranted(ResourceNodeVoter::EDIT, $node) || !$this->allowedToEdit->check()
        ) {
            return false;
        }
        $defaults = 0;
        foreach ($node->getResourceFiles() as $file) {
            if (!$file->isDocumentAlternativeFormat() && null === $file->getAccessUrl()) {
                ++$defaults;
            }
        }
        if (1 !== $defaults) {
            return false;
        }
        // Formats change the shared node, not just one publication. Do not let a teacher
        // of one context change a resource published in a different course/session/group.
        $found = false;
        foreach ($node->getResourceLinks() as $link) {
            if (null !== $link->getDeletedAt()) {
                continue;
            }
            if ((int) $link->getCourse()?->getId() !== (int) $this->context->getCourseId()
                || (int) $link->getSession()?->getId() !== (int) $this->context->getSessionId()
                || null !== $link->getGroup() || null !== $link->getUser() || null !== $link->getUserGroup()
            ) {
                return false;
            }
            $found = true;
        }

        return $found;
    }

    private function describe(ResourceNode $node, ResourceFile $file): array
    {
        $params = ['cid' => (int) $this->context->getCourseId(), 'sid' => (int) $this->context->getSessionId(), 'gid' => (int) $this->context->getGroupId()];
        if ($file->isDocumentAlternativeFormat()) {
            $params['documentFormatId'] = $file->getId();
        }
        $downloadParams = $params + ['mode' => 'download'];

        return [
            'id' => $file->getId(),
            'label' => $file->getDocumentFormatLabel(),
            'name' => $file->getOriginalName(),
            'mimeType' => $file->getMimeType(),
            'size' => $file->getSize(),
            'contentUrl' => $this->nodes->getResourceFileUrl($node, $params, null, $file),
            'downloadUrl' => $this->nodes->getResourceFileUrl($node, $downloadParams, null, $file),
        ];
    }
}
