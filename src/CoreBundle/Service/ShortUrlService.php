<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\ShortUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class ShortUrlService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AccessUrlRepository $accessUrlRepository,
        private RequestStack $requestStack,
        private Security $security,
        private UserHelper $userHelper,
    ) {}

    /**
     * @return array{link: ShortUrl, url: string}
     */
    public function create(string $url, ?int $expiresInSeconds = null): array
    {
        $actor = $this->userHelper->getCurrent();
        $context = $this->resolvePortal($this->requestStack->getMainRequest());
        if (!$this->security->isGranted('ROLE_ADMIN') || !$actor instanceof User || !$actor->isActive()
            || null === $context || !$this->accessUrlRepository->isUrlActiveForUser($context['portal'], $actor)
        ) {
            throw new AccessDeniedHttpException('A platform administrator on the current portal is required.');
        }

        if (null !== $expiresInSeconds && ($expiresInSeconds < 1 || $expiresInSeconds > 31536000)) {
            throw new InvalidArgumentException('The link lifetime must be between 1 and 31536000 seconds.');
        }

        $target = ShortUrlTarget::normalize($url, $context['base']);
        $now = (new DateTimeImmutable())->setTimestamp(time());
        $expiresAt = null === $expiresInSeconds ? null : $now->setTimestamp($now->getTimestamp() + $expiresInSeconds);
        $link = new ShortUrl($context['portal'], $target, $now, $expiresAt);
        $this->entityManager->persist($link);
        $this->entityManager->flush();

        return ['link' => $link, 'url' => $context['base'].'s/'.$link->getCode()];
    }

    public function resolve(string $code, Request $request): ?string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $code)) {
            return null;
        }

        $context = $this->resolvePortal($request);
        if (null === $context) {
            return null;
        }

        $link = $this->entityManager->getRepository(ShortUrl::class)->findOneBy([
            'code' => $code,
            'accessUrl' => $context['portal'],
        ]);
        $now = new DateTimeImmutable();
        if (!$link instanceof ShortUrl || $link->isExpired($now)) {
            return null;
        }

        try {
            $target = ShortUrlTarget::normalize($link->getOriginalLink(), $context['base']);
        } catch (InvalidArgumentException) {
            return null;
        }

        // A GET records only access metadata; HEAD does not record a visit.
        // The destination still performs its own authentication/token checks.
        if ($request->isMethod(Request::METHOD_GET)) {
            $link->markAccessed($now);
            $this->entityManager->flush();
        }

        return rtrim($request->getBasePath(), '/').$target;
    }

    /**
     * @return array{portal: AccessUrl, base: string}|null
     */
    private function resolvePortal(?Request $request): ?array
    {
        if (null === $request) {
            return null;
        }

        // Also validate the mount path before using it in a relative Location header.
        $basePath = rtrim($request->getBasePath(), '/').'/';
        if (str_contains($basePath, '?') || str_contains($basePath, '#')) {
            return null;
        }

        try {
            ShortUrlTarget::normalize($basePath, '');
        } catch (InvalidArgumentException) {
            return null;
        }

        $base = $request->getSchemeAndHttpHost().$basePath;
        $portal = $this->accessUrlRepository->findOneBy(['url' => $base]);
        if ($portal instanceof AccessUrl && $portal->getUrl() !== $base) {
            $portal = null;
        }
        if (!$portal instanceof AccessUrl && 1 === $this->accessUrlRepository->count([])) {
            // The installer uses localhost until the first portal is configured.
            // Never fall back to another configured portal in a multi-URL install.
            $portal = $this->accessUrlRepository->findOneBy(['url' => AccessUrl::DEFAULT_ACCESS_URL]);
        }

        if (!$portal instanceof AccessUrl || 1 !== $portal->getActive() || $portal->isLoginOnly()) {
            return null;
        }

        return ['portal' => $portal, 'base' => $base];
    }
}
