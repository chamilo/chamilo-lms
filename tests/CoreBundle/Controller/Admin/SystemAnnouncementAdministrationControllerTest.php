<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SystemAnnouncementAdministrationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCrudValidatesTheAudienceAndDateRangeWithoutSendingMail(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        self::assertNotNull($portal);
        $client->loginUser($this->getAdmin());
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $db = $this->getEntityManager()->getConnection();
        $endpoint = '/admin/system-announcement-data';
        $context = '?cid=0&sid=0&gid=0';
        $db->beginTransaction();

        try {
            $client->request('GET', $endpoint.'/0'.$context, [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $title = 'QA08A '.bin2hex(random_bytes(6));
            $payload = [
                'title' => $title,
                'content' => '<p>Announcement test</p>',
                'start' => $data['start'],
                'end' => $data['end'],
                'roles' => ['ROLE_ANONYMOUS'],
                'language' => '',
                'groupIds' => [],
                'careerId' => 0,
                'promotionId' => 0,
                'sendMail' => false,
                'sendTest' => false,
            ];
            $client->jsonRequest('POST', $endpoint.'/0'.$context, array_replace($payload, ['roles' => []]), $server);
            self::assertResponseStatusCodeSame(422);
            $client->jsonRequest('POST', $endpoint.'/0'.$context, array_replace($payload, ['end' => $payload['start']]), $server);
            self::assertResponseStatusCodeSame(422);
            $client->jsonRequest('POST', $endpoint.'/0'.$context, array_replace($payload, ['groupIds' => [-1]]), $server);
            self::assertResponseStatusCodeSame(422);
            $client->jsonRequest('POST', $endpoint.'/0'.$context, $payload, $server);
            self::assertResponseIsSuccessful();
            $id = (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
            $client->request('GET', $endpoint.'/'.$id.$context, [], [], $server);
            self::assertResponseIsSuccessful();
            self::assertSame($title, json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['title']);
            $client->jsonRequest('POST', $endpoint.'/'.$id.$context, array_replace($payload, ['title' => $title.' updated']), $server);
            self::assertResponseIsSuccessful();
            self::assertSame($title.' updated', $db->fetchOne('SELECT title FROM sys_announcement WHERE id = ?', [$id]));
            $client->jsonRequest('POST', $endpoint.'/delete'.$context, ['ids' => [$id, -1]], $server);
            self::assertResponseStatusCodeSame(422);
            self::assertNotFalse($db->fetchOne('SELECT id FROM sys_announcement WHERE id = ?', [$id]));
            $client->jsonRequest('POST', $endpoint.'/delete'.$context, ['ids' => [$id]], $server);
            self::assertResponseIsSuccessful();
            self::assertFalse($db->fetchOne('SELECT id FROM sys_announcement WHERE id = ?', [$id]));
        } finally {
            $db->rollBack();
        }
    }
}
