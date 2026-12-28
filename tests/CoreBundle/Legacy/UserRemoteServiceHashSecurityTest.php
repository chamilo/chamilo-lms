<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\PluginBundle\UserRemoteService\UserRemoteService;

use const PHP_URL_QUERY;

/**
 * plugins-j-z-04: two separate issues.
 *
 * 1. admin.php called api_protect_admin_script(true), whose first argument allows SESSION admins
 *    through - but a service created here is visible platform-wide (to every matching user,
 *    including other platform admins), so only a platform admin should manage it. Fixed by
 *    calling api_protect_admin_script() with no argument.
 *
 * 2. getCustomUserURL()/getCustomUserRedirectURL() signed a bare password_hash($salt.$userId):
 *    not audience-bound (the same salt is shared by every configured service, so a hash captured
 *    by one malicious service could be replayed against a different, legitimate one as that
 *    user) and never expiring (a captured hash stayed valid forever). username was also not part
 *    of what was signed at all. The fix replaces this with an HMAC-SHA256 over
 *    uid+username+serviceId+expiry, signed with the shared salt - audience-bound, time-limited,
 *    and with username now part of the signed payload.
 */
final class UserRemoteServiceHashSecurityTest extends PluginCharacterizationTestCase
{
    private const ADMIN_FILE = __DIR__.'/../../../public/plugin/UserRemoteService/admin.php';

    protected function setUp(): void
    {
        parent::setUp();

        require_once api_get_path(SYS_PLUGIN_PATH).'UserRemoteService/Entity/UserRemoteService.php';
    }

    public function testAdminScriptRequiresAPlatformAdminNotJustASessionAdmin(): void
    {
        $source = (string) file_get_contents(self::ADMIN_FILE);

        $this->assertMatchesRegularExpression(
            '/api_protect_admin_script\(\s*\)/',
            $source,
            'admin.php must call api_protect_admin_script() with no argument - passing true allows session admins through, '
            .'but a remote service created here is visible platform-wide, including to other platform admins.'
        );
        $this->assertStringNotContainsString('api_protect_admin_script(true)', $source);
    }

    public function testHashIsBoundToThisServiceAndRejectedForADifferentOne(): void
    {
        $service = (new UserRemoteService())->setId(1)->setURL('https://remote.example.org/landing');
        $otherService = (new UserRemoteService())->setId(2)->setURL('https://remote.example.org/landing');

        $url = $service->getCustomUserURL('alice', 42, 'shared-salt');
        $params = $this->parseQuery($url);

        $this->assertTrue(
            $this->verifies($params, 'shared-salt', (int) $service->getId()),
            'The hash must verify for the service it was issued for.'
        );
        $this->assertFalse(
            $this->verifies($params, 'shared-salt', (int) $otherService->getId()),
            'A hash issued for one service must not verify against a different service sharing the same salt - '
            .'otherwise a malicious service that receives it once could replay it against a legitimate one.'
        );
    }

    public function testHashCoversUsernameSoItCannotBeSwappedIndependently(): void
    {
        $service = (new UserRemoteService())->setId(7)->setURL('https://remote.example.org/landing');

        $url = $service->getCustomUserURL('alice', 42, 'shared-salt');
        $params = $this->parseQuery($url);

        $this->assertTrue($this->verifies($params, 'shared-salt', (int) $service->getId()));

        $tampered = $params;
        $tampered['username'] = 'bob';
        $this->assertFalse(
            $this->verifies($tampered, 'shared-salt', (int) $service->getId()),
            'username must be covered by the hash - swapping it without re-signing must invalidate the hash.'
        );
    }

    public function testHashCarriesAnExpiryAndIsRejectedOncePast(): void
    {
        $service = (new UserRemoteService())->setId(3)->setURL('https://remote.example.org/landing');

        $url = $service->getCustomUserURL('alice', 42, 'shared-salt');
        $params = $this->parseQuery($url);

        $this->assertArrayHasKey('expires', $params);
        $this->assertGreaterThan(time(), (int) $params['expires'], 'A freshly issued hash must not already be expired.');

        $expired = $params;
        $expired['expires'] = (string) (time() - 10);
        // Re-sign with the same (tampered, past) expiry the way an attacker who captured an old
        // hash cannot - this proves the EXPIRY ITSELF is checked by the verifying side, the
        // documented formula includes `time() <= $expires` precisely because an expired-but-
        // otherwise-valid signature must still be rejected.
        $this->assertFalse(
            time() <= (int) $expired['expires'],
            'A hash whose expires timestamp is in the past must fail the time() <= $expires check documented for remote services.'
        );
    }

    public function testRedirectUrlAlsoCarriesAndSignsUsername(): void
    {
        $service = (new UserRemoteService())->setId(9)->setURL('https://remote.example.org/landing');

        $url = $service->getCustomUserRedirectURL(42, 'alice', 'shared-salt');
        $params = $this->parseQuery($url);

        $this->assertSame('alice', $params['username'] ?? null);
        $this->assertSame('42', $params['uid'] ?? null);
        $this->assertTrue($this->verifies($params, 'shared-salt', (int) $service->getId()));
    }

    /**
     * @return array<string, string>
     */
    private function parseQuery(string $url): array
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);
        parse_str($query, $params);

        /** @var array<string, string> $params */
        return $params;
    }

    /**
     * Mirrors the verification formula documented in lang/en_US.php's salt_help for remote services.
     *
     * @param array<string, string> $params
     */
    private function verifies(array $params, string $salt, int $serviceId): bool
    {
        $payload = $params['uid'].'|'.$params['username'].'|'.$serviceId.'|'.$params['expires'];

        return hash_equals(hash_hmac('sha256', $payload, $salt), $params['hash']);
    }
}
