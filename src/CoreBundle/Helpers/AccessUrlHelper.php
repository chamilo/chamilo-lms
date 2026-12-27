<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Pdp\Rules;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Throwable;

use const PHP_SAPI;
use const PHP_URL_HOST;

readonly class AccessUrlHelper
{
    public function __construct(
        private AccessUrlRepository $accessUrlRepository,
        private RequestStack $requestStack,
        private ?UrlGeneratorInterface $urlGenerator = null,
    ) {}

    public function isMultiple(): bool
    {
        try {
            return $this->accessUrlRepository->count([]) > 1;
        } catch (Throwable $e) {
            // During a fresh install, DB/tables may not exist yet.
            // Treat as single URL and do not crash.
            error_log('AccessUrlHelper::isMultiple(): DB not ready, treating as single URL. '.$e->getMessage());

            return false;
        }
    }

    public function getFirstAccessUrl(): ?AccessUrl
    {
        try {
            $urlId = $this->accessUrlRepository->getFirstId();
            if (empty($urlId)) {
                return null;
            }

            return $this->accessUrlRepository->find($urlId) ?: null;
        } catch (Throwable $e) {
            // During installation, the access_url table may not exist yet.
            error_log('AccessUrlHelper::getFirstAccessUrl(): DB not ready, returning null. '.$e->getMessage());

            return null;
        }
    }

    public function getCurrent(): ?AccessUrl
    {
        // Safe fallback (may be null during install)
        $accessUrl = $this->getFirstAccessUrl();

        if ('cli' === PHP_SAPI) {
            return $accessUrl;
        }

        // If multi-URL is enabled, try to match the current host.
        // All DB errors are caught to avoid breaking the install bootstrap.
        if ($this->isMultiple()) {
            $request = $this->requestStack->getMainRequest();
            if (null === $request) {
                return $accessUrl;
            }

            try {
                $url = $request->getSchemeAndHttpHost().'/';
                $matched = $this->accessUrlRepository->findOneBy(['url' => $url]);

                if ($matched instanceof AccessUrl) {
                    return $matched;
                }
            } catch (Throwable $e) {
                error_log('AccessUrlHelper::getCurrent(): failed to resolve current URL, using fallback. '.$e->getMessage());
            }
        }

        return $accessUrl;
    }

    /**
     * Id of the current access URL, or of the main one when none matches.
     */
    public function getCurrentId(): int
    {
        return $this->getCurrent()?->getId() ?? 1;
    }

    /**
     * Whether the legacy code would work for this user and this URL too.
     *
     * The pages that still call legacy writers check it first: those take the user from the session, where
     * LegacyListener leaves him, and not from the security token.
     */
    public function isLegacyContextOf(User $user, AccessUrl $url): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        $legacyUser = true === $request?->hasSession() ? $request->getSession()->get('_user') : null;

        return null !== $user->getId()
            && $user->getId() === (int) ($legacyUser['id'] ?? 0)
            && $url->getId() === $this->getCurrentId();
    }

    /**
     * Base URL of the current request, with a trailing slash, for the links and redirections of a page. It is a path when
     * there is no request. See getCurrentBaseUrl() for the links of an e-mail.
     */
    public function getRequestBaseUrl(): string
    {
        $request = $this->requestStack->getMainRequest();
        $path = null !== $this->urlGenerator ? $this->urlGenerator->generate('index') : ($request?->getBasePath() ?? '').'/';

        return $request?->getSchemeAndHttpHost().$path;
    }

    /**
     * Base URL, with a trailing slash, for absolute links read outside the request (e-mails).
     * It comes from the access URL, because the client chooses the Host header. The request is
     * only used while the main URL still holds the placeholder written at installation.
     */
    public function getCurrentBaseUrl(): string
    {
        $url = (string) $this->getCurrent()?->getUrl();

        if ('' !== $url && AccessUrl::DEFAULT_ACCESS_URL !== $url) {
            return rtrim($url, '/').'/';
        }

        $request = $this->requestStack->getMainRequest();
        if (null === $request) {
            return '/';
        }

        // A legacy script under public/main/ is run by the web server, so the request's base path is
        // the script's directory (/main/auth). The router's context is reset to the platform root for
        // these scripts (global.inc.php, LegacyListener), as api_get_path(WEB_PATH) relies on.
        $rootPath = null !== $this->urlGenerator ? $this->urlGenerator->generate('index') : $request->getBasePath().'/';

        return $request->getSchemeAndHttpHost().rtrim($rootPath, '/').'/';
    }

    public function isSameBaseDomain(array $urls): bool
    {
        if (empty($urls)) {
            return false;
        }

        $projectDir = Container::$container->getParameter('kernel.project_dir');

        $rules = Rules::fromPath($projectDir.'/config/public_suffix_list.dat');

        $firstHost = parse_url($urls[0], PHP_URL_HOST);

        if (!$firstHost) {
            return false;
        }

        $firstDomain = $rules->resolve($firstHost)->registrableDomain()->toString();

        if (!$firstDomain) {
            return false;
        }

        // Comparar con el resto
        foreach ($urls as $url) {
            $host = parse_url($url, PHP_URL_HOST);

            if (!$host) {
                return false;
            }

            $domain = $rules->resolve($host)->registrableDomain();

            if ($domain->toString() !== $firstDomain) {
                return false;
            }
        }

        return true;
    }
}
