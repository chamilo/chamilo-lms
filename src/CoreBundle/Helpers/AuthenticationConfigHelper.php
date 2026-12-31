<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Security\Authenticator\Cas\CasConfiguration;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

readonly class AuthenticationConfigHelper
{
    public function __construct(
        private ParameterBagInterface $parameterBag,
        private AccessUrlHelper $accessUrlHelper,
        private ?CasConfiguration $casConfiguration = null,
    ) {}

    /**
     * The configuration of the provider, or an empty array when authentication.yaml does not declare it.
     * The firewall asks for every provider on each request, so a missing one counts as disabled.
     */
    public function getOAuthProviderConfig(string $providerName, ?AccessUrl $url = null): array
    {
        return $this->getOAuthProvidersForUrl($url)[$providerName] ?? [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getOAuthProvidersForUrl(?AccessUrl $url): array
    {
        $authentication = $this->getAuthSources($url);

        if (isset($authentication['oauth2'])) {
            return $authentication['oauth2'];
        }

        return [];
    }

    private function getAuthSources(?AccessUrl $url): array
    {
        $urlId = $url ?: $this->accessUrlHelper->getCurrent();

        $authentication = $this->getAuthenticationParameter();

        if ($urlId && isset($authentication[$urlId->getId()])) {
            return $authentication[$urlId->getId()];
        }

        if (isset($authentication['default'])) {
            return $authentication['default'];
        }

        return [];
    }

    /**
     * @return array<mixed>
     */
    private function getAuthenticationParameter(): array
    {
        $authentication = $this->parameterBag->has('authentication')
            ? $this->parameterBag->get('authentication')
            : [];

        return \is_array($authentication) ? $authentication : [];
    }

    /**
     * @return array<int, string>
     */
    public function getAuthSourceAuthentications(?AccessUrl $url): array
    {
        $authentications = [UserAuthSource::PLATFORM];

        if (null !== $this->casConfiguration?->get($url)) {
            $authentications[] = UserAuthSource::CAS;
        }

        if ($this->getLdapConfig($url)['enabled']) {
            $authentications[] = UserAuthSource::LDAP;
        }

        $oauthProviders = array_map(
            static fn (string $provider) => 'generic' === $provider ? UserAuthSource::OAUTH2 : $provider,
            array_keys($this->getEnabledOAuthProviders($url))
        );

        return array_merge(
            $authentications,
            $oauthProviders
        );
    }

    /**
     * @return array{force_as_login_method: bool, force_redirect: bool, skip_force_redirect_in: array, attributes: array}
     */
    public function getCasOptions(?AccessUrl $url = null): array
    {
        $sources = $this->getAuthSources($url);
        $cas = \is_array($sources['cas'] ?? null) ? $sources['cas'] : [];

        return [
            'force_as_login_method' => true === ($cas['force_as_login_method'] ?? false),
            'force_redirect' => true === ($cas['force_redirect'] ?? false),
            'skip_force_redirect_in' => (array) ($cas['skip_force_redirect_in'] ?? []),
            'attributes' => (array) ($cas['attributes'] ?? []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getLdapConfig(?AccessUrl $url = null): array
    {
        $authentication = $this->getAuthSources($url);
        $ldapConfig = [];

        if (isset($authentication['ldap'])) {
            $ldapConfig = $authentication['ldap'];
        }

        return [
            'enabled' => $ldapConfig['enabled'] ?? false,
            'title' => $ldapConfig['title'] ?? 'LDAP',
            'force_as_login_method' => $ldapConfig['force_as_login_method'] ?? false,
            'connection_string' => $ldapConfig['connection_string'] ?? 'null://null',
            'protocol_version' => $ldapConfig['protocol_version'] ?? 3,
            'referrals' => $ldapConfig['referrals'] ?? false,
            'dn_string' => $ldapConfig['dn_string'] ?? '{user_identifier}',
            'query_string' => $ldapConfig['query_string'] ?? null,
            'base_dn' => $ldapConfig['base_dn'] ?? null,
            'search_dn' => $ldapConfig['search_dn'] ?? null,
            'search_password' => $ldapConfig['search_password'] ?? null,
            'filter' => $ldapConfig['filter'] ?? null,
            'uid_key' => $ldapConfig['uid_key'] ?? 'uid',
            'password_attribute' => $ldapConfig['password_attribute'] ?? null,
            'synch_user_role_on_update' => $ldapConfig['synch_user_role_on_update'] ?? true,
            'data_correspondence' => $this->getLdapDataCorrespondenceConfig(
                $ldapConfig['data_correspondence'] ?? []
            ),
            'object_class' => $ldapConfig['object_class'] ?? 'inetOrgPerson',
            'tls_options' => $ldapConfig['tls_options'] ?? [],
        ];
    }

    /**
     * @param array<string, mixed> $dataCorrespondence
     *
     * @return array<string, mixed>
     */
    private function getLdapDataCorrespondenceConfig(array $dataCorrespondence): array
    {
        return [
            'firstname' => $dataCorrespondence['firstname'] ?? null,
            'lastname' => $dataCorrespondence['lastname'] ?? 'sn',
            'email' => $dataCorrespondence['email'] ?? 'mail',
            'locale' => $dataCorrespondence['locale'] ?? null,
            'role' => $dataCorrespondence['role'] ?? null,
            'phone' => $dataCorrespondence['phone'] ?? null,
            'active' => $dataCorrespondence['active'] ?? null,
            'admin' => $dataCorrespondence['admin'] ?? null,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getEnabledOAuthProviders(?AccessUrl $url = null): array
    {
        $urlProviders = $this->getOAuthProvidersForUrl($url);

        return array_filter(
            $urlProviders,
            fn (array $providerParams) => $providerParams['enabled'] ?? false
        );
    }

    public function getOAuthProviderOptions(string $providerType, array $config): array
    {
        $defaults = match ($providerType) {
            'generic' => [
                'clientId' => $config['client_id'],
                'clientSecret' => $config['client_secret'],
                'urlAuthorize' => $config['urlAuthorize'],
                'urlAccessToken' => $config['urlAccessToken'],
                'urlResourceOwnerDetails' => $config['urlResourceOwnerDetails'],
                'accessTokenMethod' => $config['accessTokenMethod'] ?? null,
                'accessTokenResourceOwnerId' => $config['accessTokenResourceOwnerId'] ?? null,
                'scopeSeparator' => $config['scopeSeparator'] ?? null,
                'responseError' => $config['responseError'] ?? null,
                'responseCode' => $config['responseCode'] ?? null,
                'responseResourceOwnerId' => $config['responseResourceOwnerId'] ?? null,
                'scopes' => $config['scopes'] ?? null,
                'pkceMethod' => $config['pkceMethod'] ?? null,
            ],
            'facebook' => [
                'clientId' => $config['client_id'],
                'clientSecret' => $config['client_secret'],
                'graphApiVersion' => $config['graph_api_version'] ?? null,
            ],
            'keycloak' => [
                'clientId' => $config['client_id'],
                'clientSecret' => $config['client_secret'],
                'authServerUrl' => $config['auth_server_url'],
                'realm' => $config['realm'],
                // The library ignores a number, which is what YAML gives for "version: 25".
                'version' => '' !== (string) ($config['version'] ?? '') ? (string) $config['version'] : null,
                'encryptionAlgorithm' => $config['encryption_algorithm'] ?? null,
                'encryptionKeyPath' => $config['encryption_key_path'] ?? null,
                'encryptionKey' => $config['encryption_key'] ?? null,
            ],
            'azure' => [
                'clientId' => $config['client_id'],
                'clientSecret' => $config['client_secret'],
                'clientCertificatePrivateKey' => $config['client_certificate_private_key'] ?? null,
                'clientCertificateThumbprint' => $config['client_certificate_thumbprint'] ?? null,
                'urlLogin' => $this->normalizeUrlLogin($config['url_login'] ?? null),
                'pathAuthorize' => $config['path_authorize'] ?? null,
                'pathToken' => $config['path_token'] ?? null,
                'scope' => $config['scope'] ?? null,
                'tenant' => $config['tenant'] ?? null,
                'urlAPI' => $this->normalizeBaseUrl($config['url_api'] ?? null),
                'resource' => $config['resource'] ?? null,
                'API_VERSION' => $config['api_version'] ?? null,
                'authWithResource' => $config['auth_with_resource'] ?? null,
                'defaultEndPointVersion' => $config['default_end_point_version'] ?? null,
            ],
        };

        return array_filter($defaults, fn ($value) => null !== $value);
    }

    /**
     * The login page of each enabled authentication method that declares a "route": the home page, offering
     * only that method. Such a method no longer appears on the standard login page.
     *
     * The first method to declare a route keeps it. 'platform' is the local login form, which is always enabled.
     *
     * @return array<string, string> the method (an OAuth2 provider name, 'cas', 'ldap' or 'platform'), keyed by route
     */
    public function getLoginRoutes(?AccessUrl $url = null): array
    {
        $routes = [];
        $sources = $this->getAuthSources($url);

        $route = $this->normalizeLoginRoute(\is_array($sources['platform'] ?? null) ? ($sources['platform']['route'] ?? null) : null);
        if (null !== $route) {
            $routes[$route] = 'platform';
        }

        foreach ($this->getEnabledOAuthProviders($url) as $providerName => $providerConfig) {
            $route = $this->normalizeLoginRoute($providerConfig['route'] ?? null);
            if (null !== $route) {
                $routes[$route] ??= (string) $providerName;
            }
        }

        if ($this->getLdapConfig($url)['enabled']) {
            $route = $this->normalizeLoginRoute(\is_array($sources['ldap'] ?? null) ? ($sources['ldap']['route'] ?? null) : null);
            if (null !== $route) {
                $routes[$route] ??= 'ldap';
            }
        }

        if (null !== $this->casConfiguration?->get($url)) {
            $route = $this->normalizeLoginRoute(\is_array($sources['cas'] ?? null) ? ($sources['cas']['route'] ?? null) : null);
            if (null !== $route) {
                $routes[$route] ??= 'cas';
            }
        }

        return $routes;
    }

    public function hasLoginRoute(string $method, ?AccessUrl $url = null): bool
    {
        return \in_array($method, $this->getLoginRoutes($url), true);
    }

    /**
     * Returns the first authentication method marked as "force_as_login_method" in the authentication configuration.
     * Checks LDAP first, then enabled OAuth providers. Returns the provider name or null if none is forced.
     *
     * A method with its own login route is never forced: the standard login page does not offer it.
     */
    public function getForcedLoginMethod(?AccessUrl $url = null): ?string
    {
        $routedMethods = $this->getLoginRoutes($url);
        $ldapConfig = $this->getLdapConfig($url);

        if ($ldapConfig['enabled'] && ($ldapConfig['force_as_login_method'] ?? false) && !\in_array('ldap', $routedMethods, true)) {
            return 'ldap';
        }

        $oauthProviders = $this->getEnabledOAuthProviders($url);

        foreach ($oauthProviders as $providerName => $providerConfig) {
            if (($providerConfig['force_as_login_method'] ?? false) && !\in_array($providerName, $routedMethods, true)) {
                return $providerName;
            }
        }

        if ($this->getCasOptions($url)['force_as_login_method']
            && null !== $this->casConfiguration?->get($url)
            && !\in_array('cas', $routedMethods, true)
        ) {
            return 'cas';
        }

        return null;
    }

    /**
     * Returns the first enabled OAuth2 or CAS provider marked as "force_redirect", with the
     * URI fragments its "skip_force_redirect_in" list exempts.
     *
     * LDAP never appears here: it signs in through the local login form.
     *
     * @return array{name: string, skip: array<int, string>}|null
     */
    public function getForcedRedirectProvider(?AccessUrl $url = null): ?array
    {
        // A method with its own login route is only offered there, so it never takes over the other pages
        $routedMethods = $this->getLoginRoutes($url);

        foreach ($this->getEnabledOAuthProviders($url) as $providerName => $providerConfig) {
            if (!($providerConfig['force_redirect'] ?? false) || \in_array($providerName, $routedMethods, true)) {
                continue;
            }

            $fragments = [];

            foreach ((array) ($providerConfig['skip_force_redirect_in'] ?? []) as $fragment) {
                $fragment = trim((string) $fragment);

                if ('' !== $fragment) {
                    $fragments[] = $fragment;
                }
            }

            return ['name' => (string) $providerName, 'skip' => $fragments];
        }

        $cas = $this->getCasOptions($url);
        if ($cas['force_redirect'] && null !== $this->casConfiguration?->get($url) && !\in_array('cas', $routedMethods, true)) {
            $fragments = array_values(array_filter(array_map(
                static fn (mixed $fragment): string => \is_string($fragment) ? trim($fragment) : '',
                $cas['skip_force_redirect_in']
            ), static fn (string $fragment): bool => '' !== $fragment));

            return ['name' => 'cas', 'skip' => $fragments];
        }

        return null;
    }

    /**
     * Tells whether any access URL declares an enabled provider with force_redirect.
     *
     * A cheap guard: it reads the compiled parameter, while getForcedRedirectProvider()
     * must resolve the current access URL first, which costs a query. A multi-URL
     * installation still needs that per-URL answer.
     */
    public function hasForcedRedirectProviderDeclared(): bool
    {
        foreach ($this->getAuthenticationParameter() as $authSources) {
            if (!\is_array($authSources)) {
                continue;
            }
            if (\is_array($authSources['cas'] ?? null) && true === ($authSources['cas']['force_redirect'] ?? false)) {
                return true;
            }
            if (!\is_array($authSources['oauth2'] ?? null)) {
                continue;
            }

            foreach ($authSources['oauth2'] as $providerConfig) {
                if (!\is_array($providerConfig)) {
                    continue;
                }

                if (($providerConfig['enabled'] ?? false) && ($providerConfig['force_redirect'] ?? false)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function getScimConfig(?AccessUrl $accessUrl = null): array
    {
        $authentication = $this->getAuthSources($accessUrl);
        $config = [];

        if (isset($authentication['scim'])) {
            $config = $authentication['scim'];
        }

        return [
            'enabled' => $config['enabled'] ?? false,
            'auth_source' => $config['auth_source'] ?? UserAuthSource::PLATFORM,
        ];
    }

    /**
     * Drops the trailing slash of a configured base URL. Returns null when unset or empty,
     * letting the provider fall back to its own default.
     *
     * Used as-is for urlAPI: every Graph reference Chamilo sends already starts with a
     * slash ('/v1.0/users'), and the Azure provider concatenates it straight onto urlAPI,
     * so a trailing slash here would build a double slash Graph rejects.
     */
    private function normalizeBaseUrl(?string $url): ?string
    {
        $url = trim((string) $url);

        if ('' === $url) {
            return null;
        }

        return rtrim($url, '/');
    }

    /**
     * A login route is one path segment ('gestionnaire', '/gestionnaire/'), so it cannot shadow a deeper page.
     * Returns null when unset, empty or not a single segment of letters, digits, '-' and '_'.
     */
    private function normalizeLoginRoute(mixed $route): ?string
    {
        if (!\is_string($route)) {
            return null;
        }

        $route = trim($route, " \t\n\r\0\x0B/");

        return 1 === preg_match('/^[A-Za-z0-9_-]+$/', $route) ? $route : null;
    }

    /**
     * Unlike urlAPI, urlLogin must keep a trailing slash: the Azure provider concatenates
     * it directly with the tenant id, with no separator of its own.
     */
    private function normalizeUrlLogin(?string $urlLogin): ?string
    {
        $urlLogin = $this->normalizeBaseUrl($urlLogin);

        return null === $urlLogin ? null : $urlLogin.'/';
    }
}
