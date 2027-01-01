<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Service\Document\DocumentRecycleBin;
use Chamilo\CourseBundle\Entity\CDocument;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Deleting a course document moves it into the recycle bin instead of dropping its file.
 *
 * @implements ProcessorInterface<CDocument, null>
 */
final readonly class DocumentRecycleProcessor implements ProcessorInterface
{
    public function __construct(
        private DocumentRecycleBin $recycleBin,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof CDocument) {
            throw new BadRequestHttpException('Document not found.');
        }

        $this->recycleBin->archiveFromRequest($data);

        return null;
    }
}
