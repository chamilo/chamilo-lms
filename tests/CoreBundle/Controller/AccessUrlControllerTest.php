<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * AccessUrlController's CSV import/remove actions previously required only plain ROLE_ADMIN, with
 * no check that the caller manages the target access_url at all -- a plain admin of one portal
 * could move users into any other portal in the install. Now: ROLE_GLOBAL_ADMIN is required, and
 * every target URL is checked against AccessUrlScopeHelper (unrestricted admins unaffected,
 * subtree admins confined to their own subtree).
 *
 * The auth-sources/* actions stay plain ROLE_ADMIN (an auth source identifies an authentication
 * mechanism, not a URL/portal identity), but they now carry their own scope check: a plain admin
 * is confined to the access URL currently serving the request, a ROLE_GLOBAL_ADMIN goes through
 * AccessUrlScopeHelper (unrestricted/subtree), and every target user must actually belong to the
 * requested URL. Without this, any ROLE_ADMIN of one portal could wipe another portal's user's
 * auth sources -- including the global admin's -- locking that account out of password login.
 */
class AccessUrlControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    /**
     * @var string[]
     */
    private array $uploadedCsvPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->uploadedCsvPaths as $path) {
            @unlink($path);
        }
        $this->uploadedCsvPaths = [];

        parent::tearDown();
    }

    private function createUserOnUrl(string $username, AccessUrl $url, string $role = ''): User
    {
        /** @var UserRepository $repo */
        $repo = self::getContainer()->get(UserRepository::class);
        $admin = $this->getAdmin();

        $user = $repo->createUser()
            ->setLastname($username)
            ->setFirstname($username)
            ->setUsername($username)
            ->setStatus(1)
            ->setPlainPassword($username)
            ->setEmail($username.'@example.com')
            ->setCreator($admin)
            ->setCurrentUrl($url)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $url)
        ;

        if ('' !== $role) {
            $user->addRole($role);
        }

        $repo->updateUser($user);

        // setCurrentUrl() only updates the user's side of the relation in memory; refresh $url so
        // its own users collection (AccessUrl::hasUser()) reflects the row just flushed -- needed
        // because the very first request in a test reuses this same, already-booted container
        // (KernelBrowser only reboots from the second request on).
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->refresh($url);

        return $user;
    }

    private function createChildUrl(): AccessUrl
    {
        /** @var AccessUrlRepository $urlRepo */
        $urlRepo = self::getContainer()->get(AccessUrlRepository::class);
        $admin = $this->getAdmin();
        $root = $this->getAccessUrl();

        $child = (new AccessUrl())
            ->setUrl('https://access-url-controller-'.uniqid().'.example.org/')
            ->setActive(1)
            ->setCreator($admin)
            ->setSuperior($root)
        ;
        $urlRepo->create($child);

        return $child;
    }

    /**
     * Like createChildUrl(), but stored as a plain http:// URL at a given host, so a test request
     * sent with that same HTTP_HOST resolves AccessUrlHelper::getCurrent() to it -- needed to
     * reproduce the real attack, where the request physically arrives through the attacker's own
     * sub-portal host.
     */
    private function createChildUrlAtHost(string $host): AccessUrl
    {
        /** @var AccessUrlRepository $urlRepo */
        $urlRepo = self::getContainer()->get(AccessUrlRepository::class);
        $admin = $this->getAdmin();
        $root = $this->getAccessUrl();

        $child = (new AccessUrl())
            ->setUrl('http://'.$host.'/')
            ->setActive(1)
            ->setCreator($admin)
            ->setSuperior($root)
        ;
        $urlRepo->create($child);

        return $child;
    }

    private function csvUploadFile(string $username, string $url): UploadedFile
    {
        // The temp path itself needs no .csv suffix -- UploadedFile's 2nd ctor argument is what
        // the app sees as the original filename, independent of where the tmp data actually sits.
        $path = tempnam(sys_get_temp_dir(), 'access_url_import_test_');
        self::assertIsString($path);
        file_put_contents($path, "username,url\n{$username},{$url}\n");
        $this->uploadedCsvPaths[] = $path;

        return new UploadedFile($path, 'import.csv', 'text/csv', null, true);
    }

    private function isUserOnUrl(User $user, AccessUrl $url): bool
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $count = (int) $em->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(AccessUrlRelUser::class, 'r')
            ->where('r.user = :user')
            ->andWhere('r.url = :url')
            ->setParameter('user', $user->getId())
            ->setParameter('url', $url->getId())
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return $count > 0;
    }

    private function hasAuthSource(User $user, AccessUrl $url, string $authentication): bool
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $count = (int) $em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(UserAuthSource::class, 'a')
            ->where('a.user = :user')
            ->andWhere('a.url = :url')
            ->andWhere('a.authentication = :auth')
            ->setParameter('user', $user->getId())
            ->setParameter('url', $url->getId())
            ->setParameter('auth', $authentication)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return $count > 0;
    }

    public function testPlainAdminIsRefusedEntirely(): void
    {
        $client = static::createClient();
        $plainAdmin = $this->createUserOnUrl('auc_plain_admin', $this->getAccessUrl(), 'ROLE_ADMIN');

        $client->loginUser($plainAdmin);
        $client->request('GET', '/access-url/users/import');

        $this->assertResponseStatusCodeSame(403);
    }

    public function testScopedAdminCannotImportAUserIntoAUrlOutsideTheirSubtree(): void
    {
        $client = static::createClient();
        $child = $this->createChildUrl();
        $scopedAdmin = $this->createUserOnUrl('auc_scoped_import_admin', $child, 'ROLE_GLOBAL_ADMIN');
        $targetUser = $this->createUserOnUrl('auc_import_target', $child);
        $root = $this->getAccessUrl();

        $client->loginUser($scopedAdmin);
        $client->request(
            'POST',
            '/access-url/users/import',
            [],
            ['csv_file' => $this->csvUploadFile($targetUser->getUsername(), $root->getUrl())],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('not found', (string) $client->getResponse()->getContent());
        $this->assertFalse($this->isUserOnUrl($targetUser, $root));
    }

    public function testUnrestrictedAdminCanImportAUserIntoAnyUrl(): void
    {
        $client = static::createClient();
        $child = $this->createChildUrl();
        $rootAdmin = $this->createUserOnUrl('auc_root_import_admin', $this->getAccessUrl(), 'ROLE_GLOBAL_ADMIN');
        $targetUser = $this->createUserOnUrl('auc_import_target_2', $this->getAccessUrl());

        $client->loginUser($rootAdmin);
        $client->request(
            'POST',
            '/access-url/users/import',
            [],
            ['csv_file' => $this->csvUploadFile($targetUser->getUsername(), $child->getUrl())],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('successfully assigned', (string) $client->getResponse()->getContent());
        $this->assertTrue($this->isUserOnUrl($targetUser, $child));
    }

    public function testPlainAdminCanListAuthSourcesForOwnCurrentUrl(): void
    {
        $client = static::createClient();
        $root = $this->getAccessUrl();
        $plainAdmin = $this->createUserOnUrl('auc_plain_auth_admin_own', $root, 'ROLE_ADMIN');

        $client->loginUser($plainAdmin);
        // The test client's Host matches AccessUrl::DEFAULT_ACCESS_URL ($root), so $root is the
        // "current" access URL -- a plain admin must still be able to manage it.
        $client->request('GET', '/access-url/auth-sources/list', ['access_url' => '/api/access_urls/'.$root->getId()]);

        $this->assertResponseIsSuccessful();
    }

    public function testPlainAdminCannotListAuthSourcesForAnotherUrl(): void
    {
        $client = static::createClient();
        $child = $this->createChildUrl();
        // A plain admin registered only in the root URL -- not ROLE_GLOBAL_ADMIN, not registered
        // in $child at all -- must no longer be able to read auth sources for $child:
        // AccessUrlScopeHelper's unrestricted/subtree logic is reserved for ROLE_GLOBAL_ADMIN, and
        // a plain admin is confined to the URL currently serving the request.
        $plainAdmin = $this->createUserOnUrl('auc_plain_auth_admin', $this->getAccessUrl(), 'ROLE_ADMIN');

        $client->loginUser($plainAdmin);
        $client->request('GET', '/access-url/auth-sources/list', ['access_url' => '/api/access_urls/'.$child->getId()]);

        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * The "current" URL the plain-admin branch confines a request to is resolved from the
     * client-controlled Host header, not from anything proving the actor belongs there: matching
     * the target URL against it is not by itself an authorization check. An admin registered only
     * on a child URL, never on root, must still be refused even when the Host and the access_url
     * both happen to be root's.
     */
    public function testPlainAdminNotRegisteredOnTheCurrentUrlIsStillRefused(): void
    {
        $client = static::createClient();
        $root = $this->getAccessUrl();
        $child = $this->createChildUrl();
        // Not registered on $root at all -- only on $child.
        $plainAdmin = $this->createUserOnUrl('auc_plain_admin_unregistered_root', $child, 'ROLE_ADMIN');

        $client->loginUser($plainAdmin);
        // No HTTP_HOST override: the test client's default Host matches $root, so $root is the
        // "current" URL, and the request targets $root too -- the only thing missing is that
        // the actor is actually registered there.
        $client->request('GET', '/access-url/auth-sources/list', ['access_url' => '/api/access_urls/'.$root->getId()]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testPlainAdminCannotReadAnotherUrlsUserCurrentAuthSources(): void
    {
        $client = static::createClient();
        $child = $this->createChildUrl();
        $plainAdmin = $this->createUserOnUrl('auc_plain_auth_admin2', $this->getAccessUrl(), 'ROLE_ADMIN');
        $target = $this->createUserOnUrl('auc_auth_target_read', $child);

        $client->loginUser($plainAdmin);
        $client->request('GET', '/access-url/auth-sources/users-current', [
            'access_url' => '/api/access_urls/'.$child->getId(),
            'users' => ['/api/users/'.$target->getId()],
        ]);

        // $child is out of the plain admin's scope (not the current URL, not ROLE_GLOBAL_ADMIN):
        // the whole request is refused before any per-user data is read.
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * Reproduces the confirmed attack: a plain ROLE_ADMIN of one portal must not be able to wipe
     * a user's auth sources on a completely different portal -- doing so would lock that user
     * (including another admin, or the global admin) out of password login entirely.
     */
    public function testPlainAdminCannotWipeAuthSourcesOfUserOnAnotherUrl(): void
    {
        $client = static::createClient();
        $host = 'auc-subportal-'.uniqid().'.example.org';
        $otherUrl = $this->createChildUrlAtHost($host);
        $subAdmin = $this->createUserOnUrl('auc_sub_admin', $otherUrl, 'ROLE_ADMIN');
        $root = $this->getAccessUrl();
        $victim = $this->createUserOnUrl('auc_victim_admin', $root, 'ROLE_ADMIN');

        self::assertTrue($this->hasAuthSource($victim, $root, UserAuthSource::PLATFORM));

        $client->loginUser($subAdmin);
        // The request physically arrives through the attacker's own sub-portal host, targeting
        // the unrelated root URL's user -- exactly the confirmed attack path.
        $client->jsonRequest(
            'POST',
            '/access-url/auth-sources/assign',
            [
                'access_url' => '/api/access_urls/'.$root->getId(),
                'users' => ['/api/users/'.$victim->getId()],
                'auth_sources' => [],
            ],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_HOST' => $host]
        );

        $this->assertResponseStatusCodeSame(403);
        self::assertTrue(
            $this->hasAuthSource($victim, $root, UserAuthSource::PLATFORM),
            'The victim must keep their platform auth source -- they must not be locked out.'
        );
    }

    public function testAdminCannotAssignAuthSourcesForUserNotOnTargetUrl(): void
    {
        $client = static::createClient();
        $root = $this->getAccessUrl();
        $child = $this->createChildUrl();
        $plainAdmin = $this->createUserOnUrl('auc_plain_auth_admin3', $root, 'ROLE_ADMIN');
        // Registered on $child, not on $root: even though the admin manages $root (it is the
        // current URL), the target user does not belong to it.
        $outsideUser = $this->createUserOnUrl('auc_outside_user', $child);

        $client->loginUser($plainAdmin);
        $client->jsonRequest(
            'POST',
            '/access-url/auth-sources/assign',
            [
                'access_url' => '/api/access_urls/'.$root->getId(),
                'users' => ['/api/users/'.$outsideUser->getId()],
                'auth_sources' => [],
            ],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(403);
        self::assertTrue($this->hasAuthSource($outsideUser, $child, UserAuthSource::PLATFORM));
    }

    public function testScopedGlobalAdminCanAssignAuthSourcesWithinSubtree(): void
    {
        $client = static::createClient();
        $child = $this->createChildUrl();
        $scopedAdmin = $this->createUserOnUrl('auc_scoped_auth_admin', $child, 'ROLE_GLOBAL_ADMIN');
        $target = $this->createUserOnUrl('auc_auth_target_ok', $child);

        $client->loginUser($scopedAdmin);
        $client->jsonRequest(
            'POST',
            '/access-url/auth-sources/assign',
            [
                'access_url' => '/api/access_urls/'.$child->getId(),
                'users' => ['/api/users/'.$target->getId()],
                'auth_sources' => [UserAuthSource::PLATFORM],
            ],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );

        $this->assertResponseStatusCodeSame(204);
        self::assertTrue($this->hasAuthSource($target, $child, UserAuthSource::PLATFORM));
    }
}
