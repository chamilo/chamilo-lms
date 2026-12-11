<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\LearningPath;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AiDisclosureHelper;
use Chamilo\CoreBundle\Service\Ai\GeneratedMediaStorageService;
use Chamilo\CoreBundle\Service\Document\CourseDocumentContentService;
use Chamilo\CoreBundle\Service\Mcp\McpAiImageGenerator;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Mcp\Server\ClientGateway;
use RuntimeException;

/**
 * The picture of a learning path: the resource file stored on the learning path's own node, which the
 * learning paths list shows in a square box. It comes either from an image of the course Documents tool or
 * from the AI image provider, and is always cropped to a square and re-encoded here, because the learning
 * path form only accepts PNG, JPG and GIF and the server does not resize what it stores.
 *
 * Preparing the cover and attaching it are separate steps so that a tool creating a learning path can fail
 * on a bad image before creating anything.
 *
 * @phpstan-type Cover array{
 *     mime: string,
 *     extension: string,
 *     content: string,
 *     source: array<string, mixed>,
 *     audit: array<string, mixed>|null
 * }
 */
final readonly class LearningPathIllustrationService
{
    private const int COVER_SIZE = 600;
    private const int MAX_SOURCE_BYTES = 10_485_760;
    private const int MAX_SOURCE_PIXELS = 40_000_000;

    public function __construct(
        private CourseDocumentContentService $documentContentService,
        private CDocumentRepository $documentRepository,
        private McpAiImageGenerator $imageGenerator,
        private GeneratedMediaStorageService $mediaStorage,
        private CLpRepository $lpRepository,
        private EntityManagerInterface $entityManager,
        private AiDisclosureHelper $aiDisclosureHelper,
    ) {}

    /**
     * Give either an existing course image (documentId or documentTitle) or a topic to generate one with AI.
     *
     * @return Cover
     */
    public function prepare(
        Course $course,
        User $user,
        string $operation,
        ?int $documentId = null,
        ?string $documentTitle = null,
        ?string $topic = null,
        ?string $prompt = null,
        ?string $language = null,
        ?string $provider = null,
        ?ClientGateway $client = null,
    ): array {
        $hasDocument = (null !== $documentId && $documentId > 0) || '' !== trim((string) $documentTitle);
        $hasTopic = '' !== trim((string) $topic);

        if ($hasDocument === $hasTopic) {
            throw new InvalidArgumentException('Provide either an existing course image (documentId or documentTitle) or a topic to generate one with AI, not both.');
        }

        $audit = null;
        if ($hasDocument) {
            $document = $this->documentContentService->resolveDocument($course, $documentId, $documentTitle);
            $sourceFile = $document->getResourceNode()?->getFirstResourceFile();
            if (!$sourceFile instanceof ResourceFile || !str_starts_with((string) $sourceFile->getMimeType(), 'image/')) {
                throw new InvalidArgumentException('The selected document is not an image.');
            }
            if ((int) $sourceFile->getSize() > self::MAX_SOURCE_BYTES) {
                throw new InvalidArgumentException('The selected image is larger than 10 MB.');
            }

            $binary = $this->documentRepository->getResourceFileContent($document);
            $source = ['type' => 'document', 'document_id' => (int) $document->getIid()];
        } else {
            $generated = $this->imageGenerator->generate($course, $user, $operation, (string) $topic, $prompt, $language, $provider, $client);
            $binary = $this->mediaStorage->extractImageBinary($generated['result']);
            $source = [
                'type' => 'generated',
                'provider_used' => $generated['provider'],
                'prompt' => $generated['prompt'],
                'course_features_enabled' => $generated['features_enabled'],
            ];
            $audit = [
                'feature' => 'image_generator',
                'mode' => 'generated_as_learning_path_picture',
                'provider' => $generated['provider'],
                'tool' => 'document_image_generate',
                'prompt_hash' => sha1($generated['prompt']),
            ];
        }

        [$mime, $extension, $content] = $this->buildSquareCover($binary);

        return ['mime' => $mime, 'extension' => $extension, 'content' => $content, 'source' => $source, 'audit' => $audit];
    }

    /**
     * Replace the picture of the learning path with the prepared cover.
     *
     * @param Cover $cover
     */
    public function attach(CLp $learningPath, array $cover, User $user, int $courseId): void
    {
        $this->removeFiles($learningPath);
        $this->lpRepository->addFileFromString(
            $learningPath,
            'lp-'.(int) $learningPath->getIid().'.'.$cover['extension'],
            $cover['mime'],
            $cover['content'],
        );

        if (null !== $cover['audit']) {
            $this->aiDisclosureHelper->logAudit(
                targetKey: 'course:'.$courseId.':lp_picture:'.(int) $learningPath->getIid(),
                userId: (int) $user->getId(),
                meta: $cover['audit'],
                courseId: $courseId,
            );
        }

        $this->assertPicture($learningPath, true);
    }

    public function remove(CLp $learningPath): void
    {
        $this->removeFiles($learningPath);
        $this->assertPicture($learningPath, false);
    }

    /**
     * @return array{has_illustration: bool, url: string|null}
     */
    public function describe(CLp $learningPath): array
    {
        $resourceNode = $learningPath->getResourceNode();
        if (null !== $resourceNode) {
            $this->entityManager->refresh($resourceNode);
        }
        $hasPicture = (bool) $resourceNode?->hasResourceFile();

        return [
            'has_illustration' => $hasPicture,
            'url' => $hasPicture ? $this->lpRepository->getResourceFileUrl($learningPath) : null,
        ];
    }

    private function removeFiles(CLp $learningPath): void
    {
        foreach ($learningPath->getResourceNode()?->getResourceFiles() ?? [] as $resourceFile) {
            $this->entityManager->remove($resourceFile);
        }
        $this->entityManager->flush();
    }

    private function assertPicture(CLp $learningPath, bool $expected): void
    {
        if ($this->describe($learningPath)['has_illustration'] !== $expected) {
            throw new RuntimeException('The learning path picture was not persisted as expected.');
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string} MIME type, extension and binary content
     */
    private function buildSquareCover(string $binary): array
    {
        // Read the declared size first: decoding a small file that claims huge dimensions would exhaust the memory.
        $size = @getimagesizefromstring($binary);
        if (false === $size) {
            throw new InvalidArgumentException('The selected image could not be read (supported: JPG, PNG, GIF, WebP).');
        }
        if ($size[0] * $size[1] > self::MAX_SOURCE_PIXELS) {
            throw new InvalidArgumentException('The selected image has too many pixels. Use an image of at most 40 megapixels.');
        }

        $source = @imagecreatefromstring($binary);
        if (false === $source) {
            throw new InvalidArgumentException('The selected image could not be read (supported: JPG, PNG, GIF, WebP).');
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);
        $target = min($side, self::COVER_SIZE);

        $cover = imagecreatetruecolor($target, $target);
        imagealphablending($cover, false);
        imagesavealpha($cover, true);
        imagefill($cover, 0, 0, (int) imagecolorallocatealpha($cover, 255, 255, 255, 127));
        imagecopyresampled($cover, $source, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $target, $target, $side, $side);

        $hasAlpha = false;
        foreach ([[0, 0], [$target - 1, 0], [0, $target - 1], [$target - 1, $target - 1]] as [$x, $y]) {
            if (((imagecolorat($cover, $x, $y) >> 24) & 0x7F) > 0) {
                $hasAlpha = true;

                break;
            }
        }

        ob_start();
        if ($hasAlpha) {
            imagepng($cover);
            $result = ['image/png', 'png'];
        } else {
            imagejpeg($cover, null, 85);
            $result = ['image/jpeg', 'jpg'];
        }
        $content = (string) ob_get_clean();

        if ('' === $content) {
            throw new RuntimeException('The picture could not be encoded.');
        }

        return [...$result, $content];
    }
}
