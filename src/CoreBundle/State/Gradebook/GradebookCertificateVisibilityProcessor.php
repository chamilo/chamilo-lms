<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State\Gradebook;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\Gradebook\GradebookCertificateVisibility;
use Chamilo\CoreBundle\Service\Gradebook\GradebookCertificateGenerator;
use Chamilo\CoreBundle\Service\Gradebook\GradebookOwnedCertificateFinder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @implements ProcessorInterface<GradebookCertificateVisibility, GradebookCertificateVisibility>
 */
final readonly class GradebookCertificateVisibilityProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GradebookOwnedCertificateFinder $ownedCertificateFinder,
        private GradebookCertificateGenerator $certificateGenerator,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): GradebookCertificateVisibility
    {
        if (!$data instanceof GradebookCertificateVisibility || $data->certificateId <= 0) {
            throw new BadRequestHttpException('A valid certificate id is required.');
        }

        $certificate = $this->ownedCertificateFinder->find($data->certificateId);

        // The owner can always make the certificate private again, even after the settings change.
        if ($data->publish && !$this->certificateGenerator->canBePublished($certificate)) {
            throw new AccessDeniedHttpException('Public certificates are disabled.');
        }

        $certificate->setPublish($data->publish);
        $this->entityManager->flush();

        $response = new GradebookCertificateVisibility();
        $response->publish = $certificate->getPublish();

        return $response;
    }
}
