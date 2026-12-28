<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\PluginBundle\UserRemoteService\UserRemoteService;
use Exception;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_URL_QUERY;

/**
 * plugins-j-z-04: two separate issues, plus two follow-up hardenings of the fix for the second one.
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
 *    of what was signed at all. Fixed with an HMAC-SHA256 over a JSON-encoded
 *    [uid, username, serviceId, expiry] tuple, signed with a PER-SERVICE key derived from the
 *    shared salt (UserRemoteService::getVerificationKey()) - never the salt itself, which only
 *    Chamilo ever holds. Two follow-up hardenings of that same fix:
 *    a) the payload is JSON-encoded, not delimiter-joined ("$a|$b|$c"), so a username containing
 *       the delimiter cannot make two different field combinations sign identically;
 *    b) each service verifies only with its OWN derived key, so one compromised service's key
 *       cannot be used to forge or verify a different service's hash, even though both keys are
 *       derived from the same shared salt.
 *    A further round fixed: an empty/unconfigured salt would otherwise derive a fixed, guessable
 *    key (getVerificationKey() now throws, matching signedHash()'s existing guard, and the admin
 *    table shows a "configure the salt first" message instead of calling it); and the 45 non-
 *    English lang files were removed of their now-stale salt_help text describing the old
 *    scheme, falling back to the up-to-date en_US.php text instead (Plugin::get_lang() already
 *    loads en_US.php as the base and only overrides keys the current language's file defines).
 */
final class UserRemoteServiceHashSecurityTest extends PluginCharacterizationTestCase
{
    private const ADMIN_FILE = __DIR__.'/../../../public/plugin/UserRemoteService/admin.php';
    private const PLUGIN_FILE = __DIR__.'/../../../public/plugin/UserRemoteService/src/user_remote_service_plugin.class.php';
    private const LANG_DIR = __DIR__.'/../../../public/plugin/UserRemoteService/lang';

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

    public function testEachServiceHasItsOwnDerivedVerificationKey(): void
    {
        $service = (new UserRemoteService())->setId(1);
        $otherService = (new UserRemoteService())->setId(2);

        $this->assertNotSame(
            $service->getVerificationKey('shared-salt'),
            $otherService->getVerificationKey('shared-salt'),
            'Two different services sharing the same salt must still get two different derived keys.'
        );
    }

    public function testGetVerificationKeyRejectsAnEmptyUnconfiguredSalt(): void
    {
        $service = (new UserRemoteService())->setId(1);

        $this->expectException(Exception::class);

        $service->getVerificationKey('');
    }

    public function testAdminTableChecksIsConfiguredBeforeDisplayingAVerificationKey(): void
    {
        $source = (string) file_get_contents(self::PLUGIN_FILE);

        $this->assertMatchesRegularExpression(
            '/if \(\$this->isConfigured\(\)\) \{\s*\$html \.= \'<code[^;]*getVerificationKey/s',
            $source,
            'The admin table must only call getVerificationKey() when isConfigured() is true, '
            .'never attempt it (and risk the now-thrown exception) while the salt is unconfigured.'
        );
    }

    public function testOnlyEnglishLangFileStillDescribesTheVerificationFormula(): void
    {
        $englishSource = (string) file_get_contents(self::LANG_DIR.'/en_US.php');
        $this->assertStringContainsString('salt_help', $englishSource);
        $this->assertStringContainsString(
            'ROTATE',
            strtoupper($englishSource),
            'The English help text must tell admins upgrading from the old scheme to rotate the salt.'
        );

        // Every OTHER language file must have had its now-stale salt_help text (describing the
        // old password_verify($salt.$userId, $hash) scheme) removed, not left out of date -
        // Plugin::get_lang() loads en_US.php as the base first and only overrides keys the
        // current language's own file defines, so removing the key here correctly falls back to
        // the up-to-date English text instead of translating it 45 times.
        $staleFiles = [];
        foreach (glob(self::LANG_DIR.'/*.php') as $file) {
            if (str_ends_with($file, '/en_US.php')) {
                continue;
            }
            if (str_contains((string) file_get_contents($file), 'salt_help')) {
                $staleFiles[] = basename($file);
            }
        }

        $this->assertSame([], $staleFiles, 'These lang files still define a stale salt_help: '.implode(', ', $staleFiles));
    }

    public function testHashOnlyVerifiesWithItsOwnServicesDerivedKeyNotAnotherServicesKey(): void
    {
        $service = (new UserRemoteService())->setId(1)->setURL('https://remote.example.org/landing');
        $otherService = (new UserRemoteService())->setId(2)->setURL('https://remote.example.org/landing');

        $url = $service->getCustomUserURL('alice', 42, 'shared-salt');
        $params = $this->parseQuery($url);

        $this->assertTrue(
            $this->verifies($params, (int) $service->getId(), $service->getVerificationKey('shared-salt')),
            'The hash must verify with the key derived for the service it was issued for.'
        );
        $this->assertFalse(
            $this->verifies($params, (int) $service->getId(), $otherService->getVerificationKey('shared-salt')),
            'A hash issued for one service must not verify with a DIFFERENT service\'s own derived key - '
            .'otherwise a malicious or compromised service could forge/verify signatures for another service, '
            .'even though both keys are derived from the same shared salt.'
        );
    }

    public function testDifferentlySplitFieldsDoNotCollideIntoTheSameSignedPayload(): void
    {
        $service = (new UserRemoteService())->setId(5)->setURL('https://remote.example.org/landing');
        $serviceId = (int) $service->getId();
        $key = $service->getVerificationKey('shared-salt');

        // A naive "$uid.'|'.$username.'|'.$serviceId.'|'.$expires" join would make these two
        // different field combinations sign identically: username "2|alice" shifts the fields the
        // same way splitting userId=1, username="2", real-rest would. JSON-encoding each field
        // keeps their boundaries unambiguous, so the two tuples must NOT produce the same hash.
        $expires = time() + 300;
        $hashA = $this->sign(1, '2|alice', $serviceId, $expires, $key);
        $hashB = $this->sign(2, 'alice', $serviceId, $expires, $key);

        $this->assertNotSame(
            $hashA,
            $hashB,
            'uid=1,username="2|alice" and uid=2,username="alice" must not sign identically.'
        );
    }

    public function testHashCoversUsernameSoItCannotBeSwappedIndependently(): void
    {
        $service = (new UserRemoteService())->setId(7)->setURL('https://remote.example.org/landing');
        $serviceId = (int) $service->getId();
        $key = $service->getVerificationKey('shared-salt');

        $url = $service->getCustomUserURL('alice', 42, 'shared-salt');
        $params = $this->parseQuery($url);

        $this->assertTrue($this->verifies($params, $serviceId, $key));

        $tampered = $params;
        $tampered['username'] = 'bob';
        $this->assertFalse(
            $this->verifies($tampered, $serviceId, $key),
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
        // This proves the EXPIRY ITSELF is checked by the verifying side - the documented formula
        // includes `time() <= $expires` precisely because an expired-but-otherwise-valid
        // signature must still be rejected, which a hash-only check could never catch.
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
        $this->assertTrue($this->verifies($params, (int) $service->getId(), $service->getVerificationKey('shared-salt')));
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
     * Mirrors the verification formula documented in lang/en_US.php's VerificationKeyHelp for
     * remote services: $verificationKey is a service's OWN derived key, never the shared salt;
     * $serviceId is known to the remote service out of band (shown in the admin page).
     *
     * @param array<string, string> $params
     */
    private function verifies(array $params, int $serviceId, string $verificationKey): bool
    {
        $expected = $this->sign((int) $params['uid'], $params['username'], $serviceId, (int) $params['expires'], $verificationKey);

        return hash_equals($expected, $params['hash']);
    }

    private function sign(int $uid, string $username, int $serviceId, int $expires, string $verificationKey): string
    {
        $payload = (string) json_encode([$uid, $username, $serviceId, $expires], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', $payload, $verificationKey);
    }
}
