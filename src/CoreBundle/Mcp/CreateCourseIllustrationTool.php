<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Mcp;

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AiDisclosureHelper;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Service\Ai\GeneratedMediaStorageService;
use Chamilo\CoreBundle\Service\Mcp\McpAiImageGenerator;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use InvalidArgumentException;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Server\RequestContext;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Throwable;

final readonly class CreateCourseIllustrationTool
{
    public function __construct(
        private Security $security,
        private AccessUrlHelper $accessUrlHelper,
        private CourseRelUserRepository $courseRelUserRepository,
        private McpAiImageGenerator $imageGenerator,
        private GeneratedMediaStorageService $mediaStorage,
        private CDocumentRepository $documentRepository,
        private AiDisclosureHelper $aiDisclosureHelper,
    ) {}

    /**
     * @return array{
     *     created: true,
     *     course_features_enabled: list<string>,
     *     illustration: array{
     *         document_id: int,
     *         resource_node_id: int,
     *         parent_resource_node_id: int,
     *         title: string,
     *         file_name: string|null,
     *         topic: string,
     *         prompt: string,
     *         provider_used: string,
     *         revised_prompt: string|null,
     *         published: bool,
     *         ai_assisted: true,
     *         content_type: string|null,
     *         size: int|null,
     *         content_url: string
     *     }
     * }
     */
    #[McpTool(
        name: 'create_course_illustration',
        description: 'Create, generate, draw or illustrate an image with AI for a course managed by the authenticated teacher, and save it as a real file in the course Documents tool. Use this whenever the user asks for an AI image, picture, drawing, diagram or illustration. To place the new image inside a document section, call illustrate_document_paragraph afterwards with the returned document_id.',
    )]
    public function createCourseIllustration(
        int $courseId,
        string $title,
        string $topic,
        ?string $prompt = null,
        ?string $language = null,
        ?string $provider = null,
        bool $publish = true,
        ?RequestContext $context = null,
    ): array {
        try {
            return $this->doCreateCourseIllustration(
                $courseId,
                $title,
                $topic,
                $prompt,
                $language,
                $provider,
                $publish,
                $context,
            );
        } catch (ToolCallException $exception) {
            throw $exception;
        } catch (
            AccessDeniedException|InvalidArgumentException|RuntimeException $exception
        ) {
            throw new ToolCallException($exception->getMessage());
        } catch (Throwable) {
            throw new ToolCallException('The illustration could not be created because of an unexpected server error. Check the Chamilo log for technical details.');
        }
    }

    /**
     * @return array{
     *     created: true,
     *     course_features_enabled: list<string>,
     *     illustration: array{
     *         document_id: int,
     *         resource_node_id: int,
     *         parent_resource_node_id: int,
     *         title: string,
     *         file_name: string|null,
     *         topic: string,
     *         prompt: string,
     *         provider_used: string,
     *         revised_prompt: string|null,
     *         published: bool,
     *         ai_assisted: true,
     *         content_type: string|null,
     *         size: int|null,
     *         content_url: string
     *     }
     * }
     */
    private function doCreateCourseIllustration(
        int $courseId,
        string $title,
        string $topic,
        ?string $prompt,
        ?string $language,
        ?string $provider,
        bool $publish,
        ?RequestContext $context,
    ): array {
        $client = $context?->getClientGateway();

        if ($courseId <= 0) {
            throw new InvalidArgumentException('The course ID must be a positive integer.');
        }

        $user = $this->security->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            throw new AccessDeniedException('An authenticated Chamilo user is required.');
        }

        $accessUrl = $this->accessUrlHelper->getCurrent();
        if (null === $accessUrl) {
            throw new RuntimeException('The current Chamilo access URL could not be resolved.');
        }

        $course = $this->courseRelUserRepository
            ->findTeacherCourseForUserAndAccessUrl(
                $user,
                $accessUrl,
                $courseId,
            )
        ;

        if (null === $course) {
            throw new AccessDeniedException('The course was not found or is not managed by the authenticated teacher.');
        }

        if ($course->isHidden() && !$this->security->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedException('The course was not found or is not managed by the authenticated teacher.');
        }

        $title = trim(strip_tags($title));
        if ('' === $title) {
            throw new InvalidArgumentException('The illustration title is required.');
        }

        if (mb_strlen($title) > 180) {
            throw new InvalidArgumentException('The illustration title cannot be longer than 180 characters.');
        }

        $generated = $this->imageGenerator->generate(
            $course,
            $user,
            'create_course_illustration',
            $topic,
            $prompt,
            $language,
            $provider,
            $client,
        );
        $enabledFeatures = $generated['features_enabled'];
        $generatedResult = $generated['result'];
        $topic = $generated['topic'];
        $prompt = $generated['prompt'];
        $language = $generated['language'];
        $provider = $generated['provider'];

        $client?->progress(0.8, 1.0, 'Saving the generated illustration...');

        $document = $this->mediaStorage->storeGeneratedImage(
            $course,
            $courseId,
            $title,
            $topic,
            $generatedResult,
            $language,
            $publish,
        );

        $documentId = (int) ($document->getIid() ?? 0);
        $resourceNode = $document->getResourceNode();
        $resourceNodeId = (int) ($resourceNode?->getId() ?? 0);

        if ($documentId <= 0 || $resourceNodeId <= 0) {
            throw new RuntimeException('Chamilo created an incomplete illustration resource.');
        }

        $resourceFile = $resourceNode?->getFirstResourceFile();
        $fileName = $resourceFile instanceof ResourceFile
            ? ($resourceFile->getOriginalName() ?: $resourceFile->getTitle())
            : null;
        $revisedPrompt = \is_array($generatedResult)
            && isset($generatedResult['revised_prompt'])
            && \is_string($generatedResult['revised_prompt'])
                ? trim($generatedResult['revised_prompt'])
                : null;

        $this->aiDisclosureHelper->logAudit(
            targetKey: 'course:'.$courseId.':document_image:'.$documentId,
            userId: (int) $user->getId(),
            meta: [
                'feature' => 'image_generator',
                'mode' => 'generated_and_saved',
                'provider' => $provider,
                'tool' => 'document_image_generate',
                'prompt_hash' => sha1($prompt),
                'document_id' => $documentId,
            ],
            courseId: $courseId,
        );

        return [
            'created' => true,
            'course_features_enabled' => $enabledFeatures,
            'illustration' => [
                'document_id' => $documentId,
                'resource_node_id' => $resourceNodeId,
                'parent_resource_node_id' => (int) ($resourceNode?->getParent()?->getId() ?? 0),
                'title' => $document->getTitle(),
                'file_name' => $fileName,
                'topic' => $topic,
                'prompt' => $prompt,
                'provider_used' => $provider,
                'revised_prompt' => '' !== (string) $revisedPrompt
                    ? $revisedPrompt
                    : null,
                'published' => $publish,
                'ai_assisted' => true,
                'content_type' => $resourceFile instanceof ResourceFile
                    ? $resourceFile->getMimeType()
                    : null,
                'size' => $resourceFile instanceof ResourceFile
                    ? $resourceFile->getSize()
                    : null,
                'content_url' => $this->documentRepository->getResourceFileUrl(
                    $document,
                    ['cid' => $courseId],
                ),
            ],
        ];
    }
}
