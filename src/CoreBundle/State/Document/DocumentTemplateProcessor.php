<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State\Document;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Service\Document\DocumentTemplateManager;

/** @implements ProcessorInterface<mixed, void> */
final readonly class DocumentTemplateProcessor implements ProcessorInterface
{
    public function __construct(
        private DocumentTemplateManager $manager
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): void
    {
        if ($operation instanceof Delete) {
            $this->manager->deleteTemplate((int) ($uriVariables['documentId'] ?? 0));

            return;
        }

        $this->manager->createTemplate();
    }
}
