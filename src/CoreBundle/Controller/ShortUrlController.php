<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Service\ShortUrlService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final readonly class ShortUrlController
{
    public function __construct(
        private ShortUrlService $service
    ) {}

    #[Route('/s/{code}', name: 'chamilo_short_url_redirect', requirements: ['code' => '[a-f0-9]{32}'], methods: ['GET', 'HEAD'])]
    public function __invoke(string $code, Request $request): Response
    {
        $target = $this->service->resolve($code, $request);
        $headers = [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];

        if (null === $target) {
            return new Response('', Response::HTTP_NOT_FOUND, $headers);
        }

        return new RedirectResponse($target, Response::HTTP_FOUND, $headers);
    }
}
