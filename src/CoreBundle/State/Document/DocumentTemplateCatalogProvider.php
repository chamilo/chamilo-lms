<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State\Document;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Document\DocumentTemplateCatalog;
use Chamilo\CoreBundle\Service\Document\DocumentTemplateManager;

/** @implements ProviderInterface<DocumentTemplateCatalog> */
final readonly class DocumentTemplateCatalogProvider implements ProviderInterface
{
    public function __construct(
        private DocumentTemplateManager $manager
    ) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): DocumentTemplateCatalog
    {
        $result = new DocumentTemplateCatalog();
        $result->templates = $this->manager->getTemplates();

        return $result;
    }
}
