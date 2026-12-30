<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\CommonFile;
use Chamilo\CoreBundle\Helpers\CommonFileHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * Only the administrators manage the common files of their URL; every logged-in user may list
 * them to insert one in the editor; anyone may open one, but only on the URL it belongs to.
 */
class CommonFileControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /**
     * Storage paths of the files written by the test: the database is rolled back, the storage is not.
     *
     * @var string[]
     */
    private array $createdPaths = [];

    protected function tearDown(): void
    {
        $assets = self::getContainer()->get('oneup_flysystem.asset_filesystem');
        foreach ($this->createdPaths as $path) {
            if ($assets->fileExists($path)) {
                $assets->delete($path);
            }
        }
        $this->createdPaths = [];

        parent::tearDown();
    }

    public function testAnAdministratorAddsRenamesAndDeletesAFile(): void
    {
        $client = static::createClient();
        $client->loginUser($this->getAdmin());

        $client->request('POST', '/admin/common-files-data', [], ['files' => [$this->upload('Admin logo.png')]], $this->sameOrigin());
        $this->assertResponseStatusCodeSame(201);
        $created = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'][0];
        $this->assertMatchesRegularExpression('~^/assets/common/'.$this->getAccessUrl()->getId().'/[0-9a-f-]{36}-admin-logo\.png$~', $created['url']);
        $this->createdPaths[] = ltrim(substr($created['url'], \strlen('/assets')), '/');

        $client->request('PUT', '/admin/common-files-data/'.$created['id'], [], [], $this->sameOriginJson(), json_encode(['title' => 'Logo'], JSON_THROW_ON_ERROR));
        $this->assertResponseIsSuccessful();

        $client->request('GET', '/admin/common-files-data');
        $titles = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'], 'title');
        $this->assertContains('Logo', $titles);

        $client->request('DELETE', '/admin/common-files-data/'.$created['id'], [], [], $this->sameOrigin());
        $this->assertResponseIsSuccessful();

        // The contents that still use the address get a plain "not found".
        $client->request('GET', $created['url']);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testATeacherCannotManageTheFilesButCanPickThem(): void
    {
        $client = static::createClient();
        $file = $this->createFile($this->getAccessUrl(), 'teacher-pick.png');
        $teacher = $this->createUser('common_file_teacher', '', '', 'ROLE_TEACHER');
        $client->loginUser($teacher);

        $client->request('GET', '/admin/common-files-data');
        $this->assertResponseStatusCodeSame(403);

        $client->request('POST', '/admin/common-files-data', [], ['files' => [$this->upload('teacher.png')]], $this->sameOrigin());
        $this->assertResponseStatusCodeSame(403);

        $client->request('DELETE', '/admin/common-files-data/'.$file->getId(), [], [], $this->sameOrigin());
        $this->assertResponseStatusCodeSame(403);

        $client->request('GET', '/common-files-data?type=images');
        $this->assertResponseIsSuccessful();
        $ids = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'], 'id');
        $this->assertContains($file->getId(), $ids);
    }

    public function testTheFilesOfAnotherUrlCanBeOpenedButNotListedOrChanged(): void
    {
        $client = static::createClient();
        $otherFile = $this->createFile($this->createOtherUrl(), 'other-url.png');
        $client->loginUser($this->getAdmin());

        $client->request('GET', '/common-files-data');
        $ids = array_column(json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'], 'id');
        $this->assertNotContains($otherFile->getId(), $ids);

        $client->request('PUT', '/admin/common-files-data/'.$otherFile->getId(), [], [], $this->sameOriginJson(), json_encode(['title' => 'Taken'], JSON_THROW_ON_ERROR));
        $this->assertResponseStatusCodeSame(404);

        $client->request('DELETE', '/admin/common-files-data/'.$otherFile->getId(), [], [], $this->sameOrigin());
        $this->assertResponseStatusCodeSame(404);

        // Open from this URL too: a system template that uses it is shown on every URL.
        $client->request('GET', self::getContainer()->get(CommonFileHelper::class)->getPublicPath($otherFile));
        $this->assertResponseIsSuccessful();
    }

    public function testAnAnonymousVisitorOpensAFileButCannotListThem(): void
    {
        $client = static::createClient();
        $file = $this->createFile($this->getAccessUrl(), 'anonymous.png');

        $client->request('GET', self::getContainer()->get(CommonFileHelper::class)->getPublicPath($file));
        $this->assertResponseIsSuccessful();

        $client->request('GET', '/common-files-data');
        $this->assertFalse($client->getResponse()->isSuccessful());
    }

    private function createFile(AccessUrl $url, string $name): CommonFile
    {
        $file = self::getContainer()->get(CommonFileHelper::class)->create($this->upload($name), $url, null);
        $this->createdPaths[] = CommonFileHelper::folderOf((int) $url->getId()).'/'.$file->getFileName();

        return $file;
    }

    private function createOtherUrl(): AccessUrl
    {
        /** @var AccessUrlRepository $repository */
        $repository = self::getContainer()->get(AccessUrlRepository::class);
        $url = (new AccessUrl())
            ->setUrl('https://common-files-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        $repository->create($url);

        return $url;
    }

    private function upload(string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'common-file-');
        file_put_contents($path, base64_decode(self::PNG));

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    private function sameOrigin(): array
    {
        return ['HTTP_SEC_FETCH_SITE' => 'same-origin'];
    }

    private function sameOriginJson(): array
    {
        return ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
    }
}
