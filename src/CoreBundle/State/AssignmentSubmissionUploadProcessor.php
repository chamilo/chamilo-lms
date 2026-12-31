<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSubmissionLimit;
use Chamilo\CoreBundle\Service\Assignment\AssignmentWorkTime;
use Chamilo\CourseBundle\Entity\CAssignment;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @implements ProcessorInterface<CAssignment, CAssignment>
 */
final readonly class AssignmentSubmissionUploadProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private AssignmentSubmissionLimit $submissionLimit,
        private AssignmentWorkTime $workTime,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): CAssignment
    {
        if (!$data instanceof CAssignment || !$data->getPublicationParent() instanceof CAssignment) {
            throw new AccessDeniedHttpException('Invalid assignment submission.');
        }

        $submission = $this->submissionLimit->save(
            $data->getPublicationParent(),
            (int) $data->getUser()->getId(),
            fn (): CAssignment => $this->persistProcessor->process($data, $operation, $uriVariables, $context),
        );
        $this->workTime->addWithSubmission($submission);

        return $submission;
    }
}
