<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\ColorTheme;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

/**
 * Creating an access URL from the URL management page: the administrator always chooses the
 * parent (the page pre-selects URL 1), the login-only URL is never imposed as parent, and the
 * color theme picked in the dialog is the one the new URL uses.
 */
class AccessUrlManageCreateFunctionalTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testCreatingAUrlWithoutParentIsRefused(): void
    {
        $client = $this->loginAsRootAdmin('url_create_no_parent');

        $url = 'https://url-create-no-parent-'.uniqid().'.example.org/';
        $this->postJson($client, ['url' => $url]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertNull($this->findUrl($url), 'No URL may be created without a parent.');
    }

    public function testTheChosenParentWinsOverTheLoginOnlyUrl(): void
    {
        $client = $this->loginAsRootAdmin('url_create_login_only');
        $root = $this->getAccessUrl();

        // A login-only URL used to be imposed as the parent of every new URL.
        $loginOnly = $this->createUrl($root, true);

        $url = 'https://url-create-parent-'.uniqid().'.example.org/';
        $this->postJson($client, ['url' => $url, 'parentId' => $root->getId()]);

        $this->assertResponseStatusCodeSame(201);
        $created = $this->findUrl($url);
        $this->assertNotNull($created);
        $this->assertSame($root->getId(), $created->getSuperior()?->getId());
        $this->assertNotSame($loginOnly->getId(), $created->getSuperior()?->getId());
    }

    public function testTheChosenColorThemeIsTheActiveThemeOfTheNewUrl(): void
    {
        $client = $this->loginAsRootAdmin('url_create_theme');
        $root = $this->getAccessUrl();

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $theme = (new ColorTheme())->setTitle('URL creation theme '.uniqid())->setVariables([]);
        $em->persist($theme);
        $em->flush();

        $url = 'https://url-create-theme-'.uniqid().'.example.org/';
        $this->postJson($client, ['url' => $url, 'parentId' => $root->getId(), 'colorThemeId' => $theme->getId()]);

        $this->assertResponseStatusCodeSame(201);
        $created = $this->findUrl($url);
        $this->assertNotNull($created);
        $this->assertSame($theme->getId(), $created->getActiveColorTheme()?->getColorTheme()?->getId());
        $this->assertCount(1, $created->getColorThemes(), 'The parent theme must not be added next to the chosen one.');
    }

    public function testAnUnknownColorThemeIsRefused(): void
    {
        $client = $this->loginAsRootAdmin('url_create_bad_theme');

        $url = 'https://url-create-bad-theme-'.uniqid().'.example.org/';
        $this->postJson($client, ['url' => $url, 'parentId' => $this->getAccessUrl()->getId(), 'colorThemeId' => 999999999]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertNull($this->findUrl($url));
    }

    private function loginAsRootAdmin(string $username): KernelBrowser
    {
        $client = static::createClient();

        /** @var UserRepository $repo */
        $repo = self::getContainer()->get(UserRepository::class);
        $root = $this->getAccessUrl();

        $user = $repo->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(1)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($this->getAdmin())
            ->setCurrentUrl($root)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $root)
            ->addRole('ROLE_GLOBAL_ADMIN')
        ;
        $repo->updateUser($user);

        $client->loginUser($user);

        return $client;
    }

    private function createUrl(AccessUrl $parent, bool $isLoginOnly): AccessUrl
    {
        /** @var AccessUrlRepository $urlRepo */
        $urlRepo = self::getContainer()->get(AccessUrlRepository::class);

        $url = (new AccessUrl())
            ->setUrl('https://url-create-fixture-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($this->getAdmin())
            ->setSuperior($parent)
            ->setIsLoginOnly($isLoginOnly)
        ;
        $urlRepo->create($url);

        return $url;
    }

    private function findUrl(string $url): ?AccessUrl
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(AccessUrl::class)->findOneBy(['url' => $url]);
    }

    private function postJson(KernelBrowser $client, array $body): void
    {
        $client->request(
            'POST',
            '/admin/access-urls-manage-data',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_SEC_FETCH_SITE' => 'same-origin',
            ],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }
}
