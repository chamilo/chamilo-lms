<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

final class CourseCategoryAdminControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string ENDPOINT = '/admin/course-category-data';

    public function testTreeCrudOrderingAndPicture(): void
    {
        $client = self::createClient();
        $client->loginUser($this->getAdmin());
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $root = $this->create($client, 'QA02B'.$suffix.'R', 'QA root '.$suffix);
        $first = $this->create($client, 'QA02B'.$suffix.'A', 'QA child A '.$suffix, $root);
        $second = $this->create($client, 'QA02B'.$suffix.'B', 'QA child B '.$suffix, $root);
        $list = $this->read($client, '?parent='.$root);
        self::assertSame([$first, $second], array_column($list['items'], 'id'));
        self::assertSame(2, $list['parent']['childrenCount']);
        $client->request('GET', self::ENDPOINT.'/export/'.$first);
        self::assertResponseStatusCodeSame(404);
        self::assertTrue($list['canCreate']);
        self::assertFalse($list['items'][0]['canMoveUp']);
        self::assertTrue($list['items'][1]['canMoveUp']);
        $client->jsonRequest('POST', self::ENDPOINT.'/move/'.$second, ['direction' => 'up'], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseIsSuccessful();
        self::assertSame([$second, $first], array_column($this->read($client, '?parent='.$root)['items'], 'id'));

        $before = $this->read($client, '/form/'.$first)['category'];
        $updated = [...$before, 'title' => 'QA edited '.$suffix, 'authCourseChild' => 'FALSE', 'description' => '<p>QA description</p>'];
        $updated['parentId'] = (string) $updated['parentId'];
        $this->save($client, $first, $updated);
        self::assertResponseIsSuccessful();
        $actual = $this->read($client, '/form/'.$first)['category'];
        self::assertSame($updated['title'], $actual['title']);
        self::assertSame('FALSE', $actual['authCourseChild']);
        self::assertStringContainsString('QA description', $actual['description']);
        self::assertSame($root, $actual['parentId']);

        $path = tempnam(sys_get_temp_dir(), 'qa-category-');
        self::assertIsString($path);

        try {
            // Small valid PNG, not a production asset.
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=', true);
            self::assertIsString($png);
            self::assertNotFalse(file_put_contents($path, $png));
            $this->save($client, $first, $updated, ['picture' => new UploadedFile($path, 'qa-category.png', 'image/png', null, true)]);
            self::assertResponseIsSuccessful();
            self::assertNotEmpty($this->read($client, '/form/'.$first)['pictureUrl']);
            $this->save($client, $first, [...$updated, 'deletePicture' => '1']);
            self::assertResponseIsSuccessful();
            self::assertNull($this->read($client, '/form/'.$first)['pictureUrl']);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $rootState = $this->read($client, '/form/'.$root)['category'];
        $this->save($client, $root, [...$rootState, 'parentId' => (string) $first]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, $this->read($client, '/form/'.$root)['category']['parentId']);
        $this->save($client, $first, [...$updated, 'code' => 'QA02B'.$suffix.'R']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame($updated['code'], $this->read($client, '/form/'.$first)['category']['code']);

        foreach ([$first, $second] as $id) {
            $client->request('POST', self::ENDPOINT.'/delete/'.$id, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
        }
        $list = $this->read($client, '?parent='.$root);
        self::assertSame([], $list['items']);
        self::assertSame(0, $list['parent']['childrenCount']);
        $client->request('POST', self::ENDPOINT.'/delete/'.$root, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertNotContains($root, array_column($this->read($client, '')['items'], 'id'));
    }

    public function testForeignCategoryAndNonAdminAreDenied(): void
    {
        $client = self::createClient();
        $suffix = strtoupper(bin2hex(random_bytes(4)));
        $url = $this->getAccessUrl();
        self::assertNotNull($url);
        $admin = $this->getAdmin();
        $other = (new AccessUrl())->setUrl('https://qa-category-'.strtolower($suffix).'.example.org/')->setActive(1)->setCreator($admin)->setSuperior($url);
        self::getContainer()->get(AccessUrlRepository::class)->create($other);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $foreign = (new CourseCategory())->setCode('QA02B'.$suffix)->setTitle('QA foreign category')->addUrl($other);
        $em->persist($foreign);
        $em->flush();
        $id = (int) $foreign->getId();
        $student = $this->createUser('qa_category_'.strtolower($suffix), '', '', 'ROLE_STUDENT');
        self::assertNotNull($student);
        $client->loginUser($admin);
        self::assertNotContains($id, array_column($this->read($client, '')['items'], 'id'));
        $client->request('GET', self::ENDPOINT.'/form/'.$id);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', self::ENDPOINT.'/delete/'.$id, [], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', self::ENDPOINT.'/export/'.$id);
        self::assertResponseStatusCodeSame(403);
        $client->loginUser($student);
        $client->request('GET', self::ENDPOINT);
        self::assertResponseStatusCodeSame(403);
        $this->save($client, 0, ['code' => 'QADENIED'.$suffix, 'title' => 'Denied', 'description' => '', 'parentId' => '0', 'authCourseChild' => 'TRUE']);
        self::assertResponseStatusCodeSame(403);
    }

    private function create(KernelBrowser $client, string $code, string $title, int $parent = 0): int
    {
        $this->save($client, 0, ['code' => $code, 'title' => $title, 'description' => '', 'parentId' => (string) $parent, 'authCourseChild' => 'TRUE']);
        self::assertResponseStatusCodeSame(201);

        return (int) json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
    }

    private function save(KernelBrowser $client, int $id, array $payload, array $files = []): void
    {
        $client->request('POST', self::ENDPOINT.'/save/'.$id, $payload, $files, ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ACCEPT' => 'application/json']);
    }

    private function read(KernelBrowser $client, string $suffix): array
    {
        $client->request('GET', self::ENDPOINT.$suffix, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
