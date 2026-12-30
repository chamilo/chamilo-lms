<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Helpers\AuthenticationConfigHelper;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

class AdminControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testIndex(): void
    {
        $client = static::createClient();
        $admin = $this->getUser('admin');
        $client->loginUser($admin);

        $client->request('GET', '/admin/index');

        $this->assertResponseIsSuccessful();
    }

    public function testAdministrationLinksRespectExistingRoles(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        self::assertNotNull($portal);
        $cache = self::getContainer()->get('chamilo.admin_index_blocks');
        $db = $this->getEntityManager()->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json'];
        $host = parse_url($portal->getUrl(), PHP_URL_HOST);
        if (\is_string($host) && '' !== $host) {
            $server['HTTP_HOST'] = $host;
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }

        $suffix = bin2hex(random_bytes(4));
        $db->beginTransaction();

        try {
            $manager = $this->createUser('qa07fmanager'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $admin = $this->createUser('qa07fadmin'.$suffix, '', '', 'ROLE_ADMIN');
            self::assertNotNull($manager);
            self::assertNotNull($admin);
            $cache->clear();

            $client->loginUser($manager);
            $client->request('GET', '/admin/index', [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertNotContains('item-user-groups', array_column($data['users']['items'], 'class'));
            $sessionItems = array_column($data['sessions']['items'], 'class');
            self::assertContains('item-session-list', $sessionItems);
            self::assertNotContains('item-session-subscription-ldap-import', $sessionItems);
            self::assertArrayNotHasKey('health_check', $data);

            foreach (['/admin/usergroups-data', '/admin/session-ldap-import-data'] as $path) {
                $client->request('GET', $path.'?cid=0&sid=0&gid=0', [], [], $server);
                self::assertResponseStatusCodeSame(403);
            }

            $client->loginUser($admin);
            $client->request('GET', '/admin/index', [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertContains('item-user-groups', array_column($data['users']['items'], 'class'));
            $sessionItems = array_column($data['sessions']['items'], 'class');
            $ldapEnabled = self::getContainer()->get(AuthenticationConfigHelper::class)->getLdapConfig($portal)['enabled'];
            self::assertSame((bool) $ldapEnabled, \in_array('item-session-subscription-ldap-import', $sessionItems, true));
            foreach ($data['health_check']['items'] as $item) {
                self::assertStringNotContainsString('item-health-check-admin-urls', $item['class']);
            }
        } finally {
            $cache->clear();
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }

    public function testAdminSettings(): void
    {
        $client = static::createClient();

        // retrieve the admin
        $admin = $this->getUser('admin');

        // simulate $testUser being logged in
        $client->loginUser($admin);

        $client->request('GET', '/admin/settings/platform');
        $this->assertResponseIsSuccessful();
    }
}
