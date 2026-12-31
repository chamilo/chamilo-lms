<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A page asks for all its plugin regions in one request, because each request of the same browser waits for the
 * previous one on the server. The answer must hold every requested region, and only the known ones are accepted.
 */
final class PluginRegionControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testSeveralRegionsAreAnsweredInOneRequest(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getUser('admin'));

        $client->request('GET', '/plugin-regions', [
            'regions' => ['footer_left', 'pre_footer', 'footer_left'],
            '_route' => '/home',
        ]);

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertSame(['footer_left', 'pre_footer'], array_keys($data['regions']));
        self::assertIsArray($data['regions']['footer_left']);
        self::assertIsArray($data['regions']['pre_footer']);
    }

    public function testAnUnknownRegionIsRefused(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getUser('admin'));

        $client->request('GET', '/plugin-regions', ['regions' => ['footer_left', 'not_a_region']]);
        $this->assertResponseStatusCodeSame(404);

        $client->request('GET', '/plugin-regions');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testTheSingleRegionRouteStillAnswers(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getUser('admin'));

        $client->request('GET', '/plugin-regions/footer_left');

        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);
        self::assertArrayHasKey('blocks', $data);
        self::assertIsArray($data['blocks']);
    }
}
