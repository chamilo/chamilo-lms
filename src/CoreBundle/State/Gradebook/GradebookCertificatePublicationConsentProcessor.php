<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State\Gradebook;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\Gradebook\GradebookCertificatePublicationConsent;
use Chamilo\CoreBundle\Entity\GradebookCertificateCredential;
use Chamilo\CoreBundle\Service\Gradebook\GradebookCertificatePublicationConsentService;
use Chamilo\CoreBundle\Service\Gradebook\GradebookOwnedCertificateFinder;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

use const DATE_ATOM;

/**
 * @implements ProcessorInterface<GradebookCertificatePublicationConsent, GradebookCertificatePublicationConsent>
 */
final readonly class GradebookCertificatePublicationConsentProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GradebookOwnedCertificateFinder $ownedCertificateFinder,
        private GradebookCertificatePublicationConsentService $consentService,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): GradebookCertificatePublicationConsent
    {
        if (!$data instanceof GradebookCertificatePublicationConsent || $data->certificateId <= 0) {
            throw new BadRequestHttpException('A valid certificate id is required.');
        }

        $certificate = $this->ownedCertificateFinder->find($data->certificateId);

        $this->consentService->update($certificate, $data->approve, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        if (!$data->approve) {
            // Withdrawal cannot delete an on-chain transaction, but it must
            // permanently revoke any already-issued public credential.
            $proofs = $this->entityManager->getRepository(GradebookCertificateCredential::class)
                ->findBy(['certificate' => $certificate])
            ;
            foreach ($proofs as $proof) {
                if ($proof instanceof GradebookCertificateCredential) {
                    $proof->revoke();
                }
            }
        }
        $this->entityManager->flush();

        $response = new GradebookCertificatePublicationConsent();
        $response->certificateId = (int) $certificate->getId();
        $response->success = true;
        $response->approvedAt = $certificate->getUserPublicationApprovalDate()?->format(DATE_ATOM);
        $response->revokedAt = $certificate->getUserPublicationRevocationDate()?->format(DATE_ATOM);

        return $response;
    }
}
