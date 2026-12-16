<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Career;
use Chamilo\CoreBundle\Entity\Promotion;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class CareerManagementControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCreateAndEditMetadataWithoutChangingRelationships(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = $this->getEntityManager();
        $db = $em->getConnection();
        $portal = $this->getAccessUrl();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $root = '/admin/career-management-data';
        $get = static function (string $path) use ($client, $server, $root): array {
            $client->request('GET', $root.$path, [], [], $server);
            self::assertResponseIsSuccessful();

            return json_decode($client->getInternalResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        };
        $post = static function (string $path, array $data, int $status = 200) use ($client, $server, $root): array {
            $client->request('POST', $root.$path, [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame($status);

            return json_decode($client->getInternalResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        };
        $suffix = bin2hex(random_bytes(4));
        $settings = self::getContainer()->get(SettingsManager::class);
        $readSetting = 'session.allow_session_admin_read_careers';
        $originalRead = $settings->getSetting($readSetting, true);
        $diagramSetting = 'session.allow_career_diagram';
        $externalSetting = 'platform.use_career_external_id_as_identifier_in_diagrams';
        $originalDiagram = $settings->getSetting($diagramSetting, true);
        $originalExternal = $settings->getSetting($externalSetting, true);
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $manager = $this->createUser('qa05careerform'.$suffix, '', '', 'ROLE_SESSION_MANAGER');
            $managerId = (int) $manager->getId();
            $settings->updateSetting($diagramSetting, 'true');
            $settings->updateSetting($externalSetting, 'false');
            $client->loginUser($admin);
            $careerFields = ['title' => 'QA05 career '.$suffix, 'description' => '<p>QA description</p>', 'status' => 1];
            $careerId = $post('/careers/form/0', $careerFields, 201)['id'];
            $otherId = $post('/careers/form/0', array_replace($careerFields, ['title' => 'QA05 other '.$suffix]), 201)['id'];
            self::assertGreaterThan(0, $careerId);
            $list = $get('/careers?q='.$suffix);
            self::assertSame(2, $list['total']);
            self::assertContains($careerId, array_column($list['items'], 'id'));
            $career = $get('/careers/form/'.$careerId);
            self::assertSame($careerFields['title'], $career['fields']['title']);
            $post('/careers/form/'.$careerId, [...$career['fields'], 'revision' => $career['revision'], 'title' => 'QA05 updated '.$suffix]);
            $updated = $get('/careers/form/'.$careerId);
            self::assertSame('QA05 updated '.$suffix, $updated['fields']['title']);
            $post('/careers/form/'.$careerId, [...$career['fields'], 'revision' => $career['revision']], 409);
            $post('/careers/form/'.$careerId, [...$updated['fields'], 'status' => 0, 'revision' => $updated['revision']], 409);
            $promotionFields = ['title' => 'QA05 promotion '.$suffix, 'description' => '', 'careerId' => $careerId, 'status' => 1];
            $post('/promotions/form/0', array_replace($promotionFields, ['careerId' => 2147483647]), 422);
            $promotionId = $post('/promotions/form/0', $promotionFields, 201)['id'];
            $promotion = $get('/promotions/form/'.$promotionId);
            self::assertSame($careerId, $promotion['fields']['careerId']);
            $post('/promotions/form/'.$promotionId, [...$promotion['fields'], 'revision' => $promotion['revision'], 'title' => 'QA05 edited '.$suffix]);
            $promotion = $get('/promotions/form/'.$promotionId);
            self::assertSame('QA05 edited '.$suffix, $promotion['fields']['title']);
            $post('/promotions/form/'.$promotionId, [...$promotion['fields'], 'revision' => $promotion['revision'], 'careerId' => $otherId], 409);
            self::assertSame(1, $get('/promotions?q='.$suffix)['total']);
            $em->clear();
            self::assertSame(1, $em->find(Career::class, $careerId)->getStatus());
            self::assertSame($careerId, $em->find(Promotion::class, $promotionId)->getCareer()->getId());
            $client->loginUser($manager);
            $settings->updateSetting($readSetting, 'false');
            $client->request('GET', $root.'/careers', [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $settings->updateSetting($readSetting, 'true');
            $readOnlyList = $get('/careers?q='.$suffix);
            self::assertFalse($readOnlyList['canManage']);
            self::assertFalse($readOnlyList['canReadAdminDiagram']);
            self::assertContains($careerId, array_column($readOnlyList['items'], 'id'));
            self::assertTrue($readOnlyList['canDiagram']);
            self::assertNull(array_column($readOnlyList['items'], null, 'id')[$careerId]['personalDiagramId']);
            $db->insert('user_career', ['user_id' => $managerId, 'career_id' => $careerId, 'extra_data' => null, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
            $readOnlyList = $get('/careers?q='.$suffix);
            self::assertSame((string) $careerId, array_column($readOnlyList['items'], null, 'id')[$careerId]['personalDiagramId']);
            foreach (['/promotions', '/careers/form/'.$careerId, '/careers/operations/'.$careerId, '/careers/structure/'.$careerId, '/careers/diagram/'.$careerId] as $path) {
                $client->request('GET', $root.$path, [], [], $server);
                self::assertResponseStatusCodeSame(403);
            }
            $client->request('POST', $root.'/careers/form/0', [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], json_encode($careerFields, JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(403);
            foreach (['/careers/operations/'.$careerId, '/careers/structure/'.$careerId.'/copy', '/careers/structure/'.$careerId.'/delete'] as $path) {
                $client->request('POST', $root.$path, [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], '{}');
                self::assertResponseStatusCodeSame(403);
            }
        } finally {
            $settings->updateSetting($readSetting, $originalRead);
            $settings->updateSetting($diagramSetting, $originalDiagram);
            $settings->updateSetting($externalSetting, $originalExternal);
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
