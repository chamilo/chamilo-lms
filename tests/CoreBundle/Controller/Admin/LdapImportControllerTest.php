<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class LdapImportControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAdministrativeEndpointsProtectBothImportModesWithoutContactingLdap(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $db = $this->getEntityManager()->getConnection();
        $db->beginTransaction();

        try {
            $admin = $this->getAdmin();
            $student = $this->createUser('qa06ldap'.bin2hex(random_bytes(4)), '', '', 'ROLE_STUDENT');
            $base = '/admin/ldap-import-data';
            $query = '?cid=0&sid=0&gid=0';
            $client->loginUser($admin);
            $client->request('GET', $base.$query, [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['enabled', 'available', 'westernNameOrder'], array_keys($data));
            $enabled = $data['enabled'] && $data['available'];
            $client->request('POST', $base.'/platform/preview'.$query, [], [], $server, '{"username":[]}');
            self::assertResponseStatusCodeSame($enabled ? 400 : 403);
            $client->request('POST', $base.'/platform/execute'.$query, [], [], $server, '{"usernames":["demo"],"confirmed":false}');
            self::assertResponseStatusCodeSame($enabled ? 400 : 403);
            $client->request('POST', $base.'/course/preview'.$query, [], [], $server, '{}');
            self::assertResponseStatusCodeSame($enabled ? 400 : 403);
            $client->request('POST', $base.'/course/preview'.$query, [], [], $server, '{"courseId":2147483647,"ou":"2026"}');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $base.'/platform/execute'.$query, [], [], array_replace($server, ['HTTP_SEC_FETCH_SITE' => 'cross-site']), '{}');
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($student);
            $client->request('GET', $base.$query, [], [], $server);
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $base.'/platform/preview'.$query, [], [], $server, '{}');
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', $base.'/course/execute'.$query, [], [], $server, '{}');
            self::assertResponseStatusCodeSame(403);
        } finally {
            $db->rollBack();
        }
    }
}
