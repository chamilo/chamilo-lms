<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Ai;

use Chamilo\CoreBundle\AiProvider\AbstractAudioProvider;
use Chamilo\CoreBundle\AiProvider\AiAudioProviderInterface;
use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Mcp\CourseDocumentCreator;
use Chamilo\CoreBundle\Mcp\Dto\CourseDocumentInput;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Throwable;

use const ENT_HTML5;
use const ENT_QUOTES;

/** Adds narration to the existing per-item audio track, without changing LP content or quizzes. */
final readonly class LearningPathNarrationService
{
    public const int MAX_PAGES = 5;

    public function __construct(
        private AiProviderFactory $providerFactory,
        private AiRequestQuotaGuard $quotaGuard,
        private CourseDocumentCreator $documentCreator,
        private EntityManagerInterface $entityManager,
        private Security $security,
    ) {}

    /**
     * Reject unsupported providers and oversized input before creating a learning path.
     *
     * @param array<int, array{title: string, content: string}> $items
     *
     * @return array{provider: AiAudioProviderInterface, texts: array<int, string>}
     */
    public function prepare(string $providerName, array $items): array
    {
        if (!\in_array($providerName, $this->providerFactory->getProvidersForType('audio'), true)) {
            throw new BadRequestHttpException('The selected audio provider is not configured.');
        }
        $provider = $this->providerFactory->getProvider($providerName, 'audio');
        if (!$provider instanceof AiAudioProviderInterface) {
            throw new BadRequestHttpException('The selected provider does not support audio generation.');
        }

        return ['provider' => $provider, 'texts' => self::prepareTexts($items)];
    }

    /**
     * @param array<int, array{title: string, content: string}> $items
     *
     * @return array<int, string>
     */
    public static function prepareTexts(array $items): array
    {
        if ([] === $items || \count($items) > self::MAX_PAGES) {
            throw new BadRequestHttpException('Audio narration supports a maximum of five pages per learning path.');
        }
        $texts = [];
        foreach ($items as $index => $item) {
            // Remove metadata and executable/non-reading content, retaining word boundaries
            // at block-level elements. The resulting text is never rendered as HTML.
            $html = preg_replace('~<(head|script|style|noscript|template)\b[^>]*>.*?</\1\s*>~is', ' ', $item['content']) ?? '';
            $html = preg_replace('~</?(?:p|div|br|h[1-6]|li|ul|ol|td|th|tr|section|article|blockquote|pre)\b[^>]*>~i', ' ', $html) ?? '';
            $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
            if ('' === $text || mb_strlen($text) > AbstractAudioProvider::MAX_CHARACTERS) {
                throw new BadRequestHttpException('Each narrated page must contain between 1 and 4096 characters of text.');
            }
            $texts[$index] = $text;
        }

        return $texts;
    }

    /**
     * The text LP has already been saved. Stop after a failed audio request and
     * report the incomplete narration instead of losing the text or retrying paid calls.
     *
     * @param array{provider: AiAudioProviderInterface, texts: array<int, string>} $narration
     * @param array<int, int>                                                      $chapterItemIds
     *
     * @return array{0: int, 1: int} generated and missing tracks
     */
    public function attach(
        CLp $lp,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        string $providerName,
        array $narration,
        array $chapterItemIds,
    ): array {
        $generated = 0;
        $total = \count($narration['texts']);
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return [0, $total];
        }

        foreach ($narration['texts'] as $index => $text) {
            try {
                $itemId = (int) ($chapterItemIds[$index] ?? 0);
                $item = $this->entityManager->find(CLpItem::class, $itemId);
                if (!$item instanceof CLpItem || $item->getLp()->getIid() !== $lp->getIid() || 'document' !== $item->getItemType()) {
                    throw new RuntimeException('The generated chapter could not be resolved.');
                }
                $this->quotaGuard->assertCanRequest($user, $providerName, 'audio');
                $audio = $narration['provider']->synthesizeSpeech($text);
                $this->storeTrack($item, $course, $session, $group, $audio);
                ++$generated;
            } catch (Throwable $exception) {
                // Provider exceptions may contain confidential configuration or response bodies.
                error_log(\sprintf('[AI][learnpath_audio] Narration stopped for LP %d, page %d (%s).', $lp->getIid(), $index + 1, $exception::class));

                break;
            }
        }

        return [$generated, $total - $generated];
    }

    /**
     * @param array{binary: string, mimeType: string, extension: string} $audio
     */
    private function storeTrack(CLpItem $item, Course $course, ?Session $session, ?CGroup $group, array $audio): void
    {
        $parentId = (int) $course->getResourceNode()?->getId();
        if ($parentId <= 0) {
            throw new RuntimeException('The course resource node is missing.');
        }
        $filename = \sprintf('ai-narration-lp-%d-item-%d-%s.%s', $item->getLp()->getIid(), $item->getIid(), bin2hex(random_bytes(4)), $audio['extension']);
        $temporaryPath = tempnam(sys_get_temp_dir(), 'chamilo_lp_audio_');
        if (false === $temporaryPath) {
            throw new RuntimeException('Cannot create a temporary audio file.');
        }

        try {
            if (\strlen($audio['binary']) !== file_put_contents($temporaryPath, $audio['binary'])) {
                throw new RuntimeException('Cannot write the generated audio file.');
            }
            $upload = new UploadedFile($temporaryPath, $filename, $audio['mimeType'], null, true);
            $this->entityManager->wrapInTransaction(function () use ($item, $course, $session, $group, $parentId, $upload): void {
                $document = $this->documentCreator->create(
                    new CourseDocumentInput(
                        parentResourceNodeId: $parentId,
                        visibility: ResourceLink::VISIBILITY_PUBLISHED,
                        uploadFile: $upload,
                        fileExistsOption: 'nothing',
                        aiAssisted: true,
                    ),
                    $course,
                    $session,
                    $group,
                );
                $path = trim((string) $document->getResourceNode()?->getPath());
                if ('' === $path || \strlen($path) > 250) {
                    throw new RuntimeException('The audio resource path is missing or too long.');
                }
                $item->setAudio($path);
                $this->entityManager->persist($item);
            });
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }
}
