<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\JustificationDocument;
use Chamilo\CoreBundle\Entity\NotificationEvent;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class NotificationEventAdministrationControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const ENDPOINT = '/admin/notification-event-data';
    private const CONTEXT = '?cid=0&sid=0&gid=0';

    public function testCrudAndImmutableType(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());
        $payload = [
            'title' => 'QA08B-'.bin2hex(random_bytes(5)), 'content' => 'Account reminder',
            'link' => '/main/auth/profile.php', 'persistent' => false, 'dayDiff' => 7,
            'eventType' => '1', 'eventId' => null,
        ];
        $id = null;

        try {
            $this->post($client, '/0', array_replace($payload, ['dayDiff' => -1]));
            self::assertResponseStatusCodeSame(422);
            $this->post($client, '/0', array_replace($payload, ['link' => 'javascript:alert(1)']));
            self::assertResponseStatusCodeSame(422);
            $this->post($client, '/0', $payload);
            self::assertResponseStatusCodeSame(201);
            $id = $this->body($client)['id'];
            self::assertIsInt($id);
            $client->request('GET', self::ENDPOINT.self::CONTEXT);
            self::assertResponseIsSuccessful();
            self::assertContains($id, array_column($this->body($client)['items'], 'id'));
            $this->post($client, '/'.$id, array_replace($payload, ['eventType' => '2', 'eventId' => 1]));
            self::assertResponseStatusCodeSame(422);
            $payload['title'] .= '-edited';
            $payload['persistent'] = true;
            $this->post($client, '/'.$id, $payload);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->body($client)['persistent']);
            // The admin SPA may handle this unmatched GET, but it must not delete the record.
            $client->request('GET', self::ENDPOINT.'/'.$id.'/delete'.self::CONTEXT);
            $client->request('GET', self::ENDPOINT.'/'.$id.self::CONTEXT);
            self::assertResponseIsSuccessful();
            self::assertSame($payload['title'], $this->body($client)['item']['title']);
            self::assertSame('1', $this->body($client)['item']['eventType']);
            $this->post($client, '/'.$id.'/delete', []);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->body($client)['deleted']);
            $client->request('GET', self::ENDPOINT.'/'.$id.self::CONTEXT);
            self::assertResponseStatusCodeSame(404);
        } finally {
            if (null !== $id) {
                $event = $this->getEntityManager()->find(NotificationEvent::class, $id);
                if ($event) {
                    $this->getEntityManager()->remove($event);
                    $this->getEntityManager()->flush();
                }
            }
        }
    }

    public function testJustificationTypeMustExistAndCannotBeChanged(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());
        $document = (new JustificationDocument())->setTitle('QA08B justification')->setCode('QA08B-'.bin2hex(random_bytes(5)));
        $em = $this->getEntityManager();
        $em->persist($document);
        $em->flush();
        $documentId = $document->getId();
        $id = null;

        try {
            $payload = ['title' => 'QA08B justification reminder', 'eventType' => '2', 'eventId' => $documentId, 'dayDiff' => 3];
            $client->request('GET', self::ENDPOINT.'/0'.self::CONTEXT);
            self::assertResponseIsSuccessful();
            self::assertContains($documentId, array_column($this->body($client)['justifications'], 'value'));
            $this->post($client, '/0', array_replace($payload, ['eventId' => null]));
            self::assertResponseStatusCodeSame(422);
            $this->post($client, '/0', $payload);
            self::assertResponseStatusCodeSame(201);
            $id = $this->body($client)['id'];
            self::assertSame($documentId, $this->body($client)['eventId']);
            $this->post($client, '/'.$id, array_replace($payload, ['eventId' => null]));
            self::assertResponseStatusCodeSame(422);
        } finally {
            $em = $this->getEntityManager();
            if (null !== $id && ($event = $em->find(NotificationEvent::class, $id))) {
                $em->remove($event);
            }
            if ($current = $em->find(JustificationDocument::class, $documentId)) {
                $em->remove($current);
            }
            $em->flush();
        }
    }

    public function testStudentCannotReadOrWriteDefinitions(): void
    {
        $client = self::createClient();
        $student = $this->createUser('qa08b-student-'.bin2hex(random_bytes(4)), '', '', 'ROLE_STUDENT');
        self::assertNotNull($student);
        $client->loginUser($student);
        $client->request('GET', self::ENDPOINT.self::CONTEXT, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $this->post($client, '/0', ['title' => 'Forbidden', 'eventType' => '1']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testScopedGlobalAdminCannotManageGlobalDefinitions(): void
    {
        $client = self::createClient();
        $root = $this->getAccessUrl();
        self::assertNotNull($root);
        $admin = $this->getAdmin();
        $url = (new AccessUrl())
            ->setUrl('https://qa08b-'.bin2hex(random_bytes(4)).'.example.org/')
            ->setActive(1)
            ->setCreator($admin)
            ->setSuperior($root)
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($url);
        $name = 'qa08b-scoped-'.bin2hex(random_bytes(4));
        $repo = self::getContainer()->get(UserRepository::class);
        $user = $repo->createUser()
            ->setLastname($name)->setFirstname($name)->setUsername($name)->setStatus(1)
            ->setPlainPassword($name)->setEmail($name.'@example.org')->setCreator($admin)
            ->setCurrentUrl($url)->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
        ;
        $user->addRole('ROLE_GLOBAL_ADMIN');
        $repo->updateUser($user);
        $client->loginUser($user);
        $client->request('GET', rtrim($url->getUrl(), '/').self::ENDPOINT.self::CONTEXT, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
    }

    private function post(KernelBrowser $client, string $path, array $data): void
    {
        $client->jsonRequest('POST', self::ENDPOINT.$path.self::CONTEXT, $data, ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    private function body(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
