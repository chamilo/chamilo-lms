<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSubmissionLimit;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @implements ProcessorInterface<CStudentPublication, CStudentPublication>
 */
final readonly class AssignmentSubmissionUploadProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private AssignmentSubmissionLimit $submissionLimit,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CStudentPublication
    {
        if (!$data instanceof CStudentPublication || !$data->getPublicationParent() instanceof CStudentPublication) {
            throw new AccessDeniedHttpException('Invalid assignment submission.');
        }

        return $this->submissionLimit->save(
            $data->getPublicationParent(),
            (int) $data->getUser()->getId(),
            fn (): CStudentPublication => $this->persistProcessor->process($data, $operation, $uriVariables, $context),
        );
    }
}
