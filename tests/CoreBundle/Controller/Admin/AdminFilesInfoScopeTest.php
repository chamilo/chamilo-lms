<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The pages about the files and the resources cover all the access URLs: with several of them, only
 * the global administrators of the main URL can open these pages, change the files or see the links.
 */
final class AdminFilesInfoScopeTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const array PAGES = ['/admin/files_info', '/admin/resources_info'];
    private const array ACTIONS = ['/admin/files_info/attach', '/admin/files_info/detach', '/admin/files_info/delete'];

    public function testWithSeveralUrlsAnAdministratorOfOneUrlIsRefused(): void
    {
        $client = self::createClient();
        $this->createUrl();
        $client->loginUser($this->createAdmin('afi_admin_multiple'));

        foreach (self::PAGES as $page) {
            $client->request('GET', $page);
            $this->assertResponseStatusCodeSame(403, $page);
        }

        $this->assertSame([], $this->getLinks($client));
    }

    public function testWithSeveralUrlsAnAdministratorOfOneUrlChangesNoFile(): void
    {
        $client = self::createClient();
        $client->loginUser($this->createAdmin('afi_admin_actions'));

        // The tokens are valid: only the second URL makes the difference.
        $crawler = $client->request('GET', '/admin/files_info');
        $tokens = [];
        foreach (self::ACTIONS as $action) {
            $tokens[$action] = $crawler->filter('form[action="'.$action.'"] input[name="_token"]')->attr('value');
            $this->submit($client, $action, $tokens[$action]);
            $this->assertResponseRedirects(null, null, $action);
        }

        $this->createUrl();

        foreach (self::ACTIONS as $action) {
            $this->submit($client, $action, $tokens[$action]);
            $this->assertResponseStatusCodeSame(403, $action);
        }
    }

    public function testAGlobalAdministratorOfTheMainUrlOpensThePages(): void
    {
        $client = self::createClient();
        $this->createUrl();
        $this->assertPagesOpen($client, $this->getAdmin());
    }

    public function testWithASingleUrlEveryAdministratorOpensThePages(): void
    {
        $client = self::createClient();
        $this->assertPagesOpen($client, $this->createAdmin('afi_admin_single'));
    }

    private function submit(KernelBrowser $client, string $action, string $token): void
    {
        $client->request('POST', $action, ['_token' => $token], [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
    }

    private function assertPagesOpen(KernelBrowser $client, User $user): void
    {
        $client->loginUser($user);

        foreach (self::PAGES as $page) {
            $client->request('GET', $page);
            $this->assertResponseIsSuccessful($page);
        }

        $this->assertSame(self::PAGES, $this->getLinks($client));
    }

    /**
     * @return array<int, string>
     */
    private function getLinks(KernelBrowser $client): array
    {
        self::getContainer()->get('chamilo.admin_index_blocks')->clear();
        $client->request('GET', '/admin/index', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true);

        return array_values(array_intersect(array_column($data['settings']['items'], 'url'), self::PAGES));
    }

    private function createAdmin(string $username): User
    {
        $user = $this->createUser($username, '', '', 'ROLE_ADMIN');
        $this->assertNotNull($user);

        return $user;
    }

    private function createUrl(): void
    {
        $url = (new AccessUrl())
            ->setUrl('https://afi-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($this->getAccessUrl())
        ;
        self::getContainer()->get(AccessUrlRepository::class)->create($url);
    }
}
