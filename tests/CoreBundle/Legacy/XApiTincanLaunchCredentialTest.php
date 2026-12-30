<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\XApiLrsAuth;
use RuntimeException;
use XApiPlugin;

use const PHP_URL_QUERY;

/**
 * plugins-j-z-05: generateLaunchUrl('tincan', ...) only issued a per-launch SCOPED credential
 * (createLaunchAuthorization(), verified by Chamilo's own LRS implementation) when the LRS was
 * this Chamilo instance, or a credential already existed in XApiLrsAuth for it. For any OTHER
 * external LRS, it instead put 'auth=Basic base64(admin_user:admin_password)' - the
 * ADMINISTRATOR'S OWN LRS credentials - directly in the launch URL's query string, which the
 * LEARNER's browser receives in a redirect Location header. With those credentials, the learner
 * could read and forge statements/state documents for every user on that LRS.
 *
 * Fixed by failing closed: when neither condition holds, generateLaunchUrl() now throws instead
 * of ever putting the admin credentials in the URL, and tincan/launch.php catches it the same way
 * it already catches other setup failures (flash error + redirect back to the course).
 */
final class XApiTincanLaunchCredentialTest extends PluginCharacterizationTestCase
{
    private const LAUNCH_FILE = __DIR__.'/../../../public/plugin/XApi/tincan/launch.php';

    protected function setUp(): void
    {
        parent::setUp();

        require_once api_get_path(SYS_PLUGIN_PATH).'XApi/src/XApiPlugin.php';
    }

    private function actor(): array
    {
        return ['objectType' => 'Agent', 'mbox' => 'mailto:learner@example.com'];
    }

    public function testExternalLrsWithNoScopedCredentialRefusesTheLaunchInsteadOfLeakingAdminCredentials(): void
    {
        $this->expectException(RuntimeException::class);

        XApiPlugin::create()->generateLaunchUrl(
            'tincan',
            'https://content.example.org/launch',
            'https://content.example.org/activities/1',
            $this->actor(),
            'attempt-1',
            'https://external-lrs.example.org/xapi',
            'admin-lrs-user',
            'admin-lrs-password'
        );
    }

    public function testExternalLrsWithAConfiguredScopedCredentialLaunchesWithAPerLaunchTokenNotTheRawCredential(): void
    {
        $scopedUsername = 'scoped_user_'.getmypid();
        $scopedPassword = 'scoped_password_'.getmypid();

        $auth = (new XApiLrsAuth())->setUsername($scopedUsername)->setPassword($scopedPassword)->setEnabled(true);
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->persist($auth);
        $em->flush();

        $url = XApiPlugin::create()->generateLaunchUrl(
            'tincan',
            'https://content.example.org/launch',
            'https://content.example.org/activities/1',
            $this->actor(),
            'attempt-2',
            'https://external-lrs.example.org/xapi',
            $scopedUsername,
            $scopedPassword
        );

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertArrayHasKey('auth', $query);
        $this->assertStringNotContainsString(
            base64_encode($scopedUsername.':'.$scopedPassword),
            (string) $query['auth'],
            'A configured scoped credential must still issue a per-launch token, never the raw credential itself.'
        );
    }

    public function testLocalChamiloLrsAlwaysLaunchesWithAPerLaunchTokenNeverRawCredentials(): void
    {
        $localLrsUrl = rtrim((string) api_get_path(WEB_PATH), '/').'/plugin/XApi/lrs.php';

        $url = XApiPlugin::create()->generateLaunchUrl(
            'tincan',
            'https://content.example.org/launch',
            'https://content.example.org/activities/1',
            $this->actor(),
            'attempt-3',
            $localLrsUrl,
            'whatever-admin-user',
            'whatever-admin-password'
        );

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertArrayHasKey('auth', $query);
        $this->assertStringNotContainsString(
            base64_encode('whatever-admin-user:whatever-admin-password'),
            (string) $query['auth']
        );
    }

    public function testLaunchPhpCatchesTheRefusalAndRedirectsInsteadOfLettingTheExceptionPropagate(): void
    {
        $source = (string) file_get_contents(self::LAUNCH_FILE);

        $this->assertMatchesRegularExpression(
            '/try\s*\{.*generateLaunchUrl\(/s',
            $source,
            'generateLaunchUrl() must be called inside the existing try block, so its refusal is handled '
            .'the same way as the other setup failures already caught there (flash error + redirect).'
        );
    }
}
