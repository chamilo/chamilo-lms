<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Service\Badge\OpenBadge3ManagedKeyStore;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

use const OPENSSL_KEYTYPE_RSA;

final class OpenBadge3ManagedKeyStoreTest extends TestCase
{
    private string $root;
    private false|string $previousHome;
    private OpenBadge3ManagedKeyStore $store;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/chamilo-ob3-'.bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        mkdir($this->root.'/home', 0700);
        mkdir($this->root.'/project', 0700);
        $this->previousHome = getenv('HOME');
        putenv('HOME='.$this->root.'/home');
        $this->store = new OpenBadge3ManagedKeyStore($this->root.'/project');
    }

    protected function tearDown(): void
    {
        putenv(false === $this->previousHome ? 'HOME' : 'HOME='.$this->previousHome);
        (new Filesystem())->remove($this->root);
    }

    public function testGeneratedKeyIsPrivateAndStableAndCannotBeReplaced(): void
    {
        $path = $this->store->generate(1);
        $key = openssl_pkey_get_private(file_get_contents($path));
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $fingerprint = OpenBadge3ManagedKeyStore::fingerprint($key);
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(0700, fileperms(\dirname($path)) & 0777);
        self::assertSame($path, $this->store->matchingPath(1, $fingerprint));
        self::assertNull($this->store->matchingPath(3, $fingerprint));
        $before = hash_file('sha256', $path);

        try {
            $this->store->generate(1);
            self::fail('An existing or orphaned key must not be replaced.');
        } catch (RuntimeException) {
            self::assertSame($before, hash_file('sha256', $path));
        }
    }

    public function testAdoptionPreservesThePublishedKeyAndRejectsAnotherKey(): void
    {
        $key = $this->key();
        $fingerprint = OpenBadge3ManagedKeyStore::fingerprint($key);
        $path = $this->store->adopt(1, $key, $fingerprint);
        $before = hash_file('sha256', $path);
        self::assertSame($path, $this->store->adopt(1, $key, $fingerprint));
        self::assertSame($before, hash_file('sha256', $path));
        $this->expectException(RuntimeException::class);
        $this->store->adopt(1, $this->key(), $fingerprint);
    }

    public function testLockPreventsOverlappingWorkers(): void
    {
        self::assertSame(7, $this->store->synchronized(function (): int {
            self::assertNull($this->store->synchronized(static function (): never {
                self::fail('A second managed worker must not enter.');
            }));

            return 7;
        }));
        self::assertSame(8, $this->store->synchronized(static fn (): int => 8));
    }

    public function testSymlinkedKeyDirectoryIsRejected(): void
    {
        symlink($this->root.'/project', $this->root.'/home/.chamilo-open-badges3');
        $this->expectException(RuntimeException::class);
        $this->store->directory();
    }

    public function testInsecureKeyPermissionsAreRejected(): void
    {
        $key = $this->key();
        $fingerprint = OpenBadge3ManagedKeyStore::fingerprint($key);
        $path = $this->store->adopt(1, $key, $fingerprint);
        chmod($path, 0644);
        clearstatcache(true, $path);
        $this->expectException(RuntimeException::class);
        $this->store->matchingPath(1, $fingerprint);
    }

    public function testHomeInsideProjectIsRejected(): void
    {
        putenv('HOME='.$this->root.'/project');
        $this->expectException(RuntimeException::class);
        $this->store->directory();
    }

    private function key(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);

        return $key;
    }
}
