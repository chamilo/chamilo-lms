<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

class PluginControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testIndex(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getAdmin());
        $client->request('GET', '/plugins/');
        self::assertResponseRedirects('/admin/manage-plugins');
    }

    public function testAdd(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getAdmin());
        $client->request('GET', '/plugins/add');
        self::assertResponseRedirects('/admin/manage-plugins?plugin_tab=all&show_all_plugins=1');
    }

    public function testCatalogDoesNotExposePluginConfiguration(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getAdmin());
        $client->request('GET', '/admin/plugin-administration-data?cid=0&sid=0&gid=0');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('canManageLifecycle', $data);
        self::assertContains('HelloWorld', array_column($data['items'], 'name'));
        foreach ($data['items'] as $item) {
            self::assertSame(['name', 'title', 'version', 'comment', 'source', 'commercialModel', 'stable', 'installed', 'enabled', 'hasNoRegions', 'adminPlugin', 'coursePlugin', 'regions', 'regionOptions', 'configureUrl', 'openUrl', 'hasReadme'], array_keys($item));
        }
    }

    public function testInvalidRegionBatchIsRejected(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getAdmin());
        $client->jsonRequest('POST', '/admin/plugin-administration-data/regions?cid=0&sid=0&gid=0', ['changes' => [['name' => '../invalid', 'regions' => [], 'originalRegions' => []]]], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(422);
    }
}
