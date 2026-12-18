<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

final class SpecificSearchFieldControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAdministrationPreservesCodeAndProtectsWrites(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        self::assertNotNull($portal);
        $db = $this->getEntityManager()->getConnection();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $path = '/admin/specific-search-field-data';
        $request = static function (string $method, string $suffix = '', ?array $payload = null, array $headers = []) use ($client, $server, $path): array {
            $client->request($method, $path.$suffix.'?cid=0&sid=0&gid=0', [], [], array_replace($server, $headers), null === $payload ? null : json_encode($payload, JSON_THROW_ON_ERROR));

            return json_decode((string) $client->getResponse()->getContent(), true) ?? [];
        };
        $db->beginTransaction();

        try {
            $suffix = bin2hex(random_bytes(4));
            $client->loginUser($this->getAdmin());
            $request('GET');
            self::assertResponseIsSuccessful();
            $request('POST', '/0', ['title' => '<script>']);
            self::assertResponseStatusCodeSame(422);
            $request('POST', '/0', ['title' => str_repeat('a', 21)]);
            self::assertResponseStatusCodeSame(422);
            $created = $request('POST', '/0', ['title' => 'QA'.$suffix]);
            self::assertResponseStatusCodeSame(201);
            $id = (int) $created['id'];
            $code = $created['code'];
            $updated = $request('POST', '/'.$id, ['title' => 'Updated'.$suffix, 'code' => 'Z']);
            self::assertResponseIsSuccessful();
            self::assertSame($code, $updated['code']);
            self::assertSame('Updated'.$suffix, $request('GET', '/'.$id)['title']);
            $request('POST', '/'.$id.'/delete', [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);
            self::assertResponseStatusCodeSame(403);
            $student = $this->createUser('qa07c'.$suffix, '', '', 'ROLE_STUDENT');
            self::assertNotNull($student);
            $client->loginUser($student);
            $request('GET');
            self::assertResponseStatusCodeSame(403);
            $request('POST', '/'.$id.'/delete', []);
            self::assertResponseStatusCodeSame(403);
            $client->loginUser($this->getAdmin());
            $request('POST', '/'.$id.'/delete', []);
            self::assertResponseIsSuccessful();
            $request('GET', '/'.$id);
            self::assertResponseStatusCodeSame(404);
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
        }
    }
}
