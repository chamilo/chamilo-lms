<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Helpers\ResourceHelper;
use Chamilo\CoreBundle\Service\Document\CourseDocumentContentService;
use Chamilo\CourseBundle\Entity\CDocument;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * @implements ProcessorInterface<CDocument, CDocument>
 */
final readonly class DocumentUpdateProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private RequestStack $requests,
        private ResourceHelper $tracking,
        private CourseDocumentContentService $documents,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CDocument
    {
        $pending = $this->requests->getCurrentRequest()?->attributes->get('_chamilo_document_html');
        $persist = fn (): CDocument => $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        if (null === $pending) {
            return $persist();
        }
        [$documentId, $fileId, $content] = $pending;
        if (!$data instanceof CDocument || $data->getIid() !== $documentId
            || null === $fileId || $data->getResourceNode()?->getFirstResourceFile()?->getId() !== $fileId) {
            throw new ConflictHttpException('The stored document file has changed.');
        }

        $this->documents->writeEditorContent($data, $content, function () use ($data, $persist): void {
            $persist();
            $this->tracking->createAndSaveResourceEvent($data->getResourceNode(), 'edition');
        });

        return $data;
    }
}
