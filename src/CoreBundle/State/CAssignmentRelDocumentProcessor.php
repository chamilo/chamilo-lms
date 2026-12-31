<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CAssignmentRelDocument;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Adds a document to an assignment, unless work.block_assignment_add_documents forbids it.
 *
 * @implements ProcessorInterface<CAssignmentRelDocument, CAssignmentRelDocument>
 */
final readonly class CAssignmentRelDocumentProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private SettingsManager $settingsManager,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CAssignmentRelDocument
    {
        if ('true' === $this->settingsManager->getSetting('work.block_assignment_add_documents', true)) {
            throw new AccessDeniedHttpException('Documents cannot be added to the assignments.');
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
