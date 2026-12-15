<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3OperationService;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class OpenBadge3SelfServiceController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private OpenBadge3OperationService $operations
    ) {}

    #[Route('/open-badges/requests/{id}', name: 'chamilo_ob3_owner_request', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function submit(Request $request, int $id): Response
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof User || !$actor->isActive() || User::ANONYMOUS === $actor->getStatus()
            || $this->security->isGranted('IS_IMPERSONATOR') || !$request->isSecure() || '' !== $request->getBasePath()) {
            throw new NotFoundHttpException();
        }
        if (\strlen($request->getContent()) > 1024 || '1' !== $request->request->getString('confirmed')) {
            throw new BadRequestHttpException('Explicit confirmation is required.');
        }
        $origin = $request->getSchemeAndHttpHost();
        $issuer = $this->em->getRepository(OpenBadge3Issuer::class)->findOneBy(['origin' => $origin]);
        if (!$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== $origin) {
            throw new NotFoundHttpException();
        }

        try {
            $this->operations->enqueueOwnerRequest($issuer->getPortalId(), $actor, $id);
        } catch (InvalidArgumentException|RuntimeException) {
            if ('application/json' === $request->headers->get('Accept')) {
                return new JsonResponse(['error' => 'request_unavailable'], 404, self::HEADERS);
            }

            return new Response('The request is unavailable.', 404, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        if ('application/json' === $request->headers->get('Accept')) {
            return new JsonResponse(['state' => 'accepted'], 202, self::HEADERS);
        }

        return new RedirectResponse('/badge/'.$id, 303, self::HEADERS);
    }
}
