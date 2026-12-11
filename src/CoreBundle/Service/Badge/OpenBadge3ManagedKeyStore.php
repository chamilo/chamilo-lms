<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Badge;

use Chamilo\CoreBundle\Component\Badge\OpenBadge3Jwt;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use OpenSSLAsymmetricKey;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use const LOCK_EX;
use const LOCK_NB;
use const OPENSSL_KEYTYPE_RSA;
use const PHP_SAPI;

/**
 * Private, installation-specific key storage owned by the signing operator.
 */
final readonly class OpenBadge3ManagedKeyStore
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {}

    public function directory(): string
    {
        if ('cli' !== PHP_SAPI) {
            throw new RuntimeException('Managed signing keys are restricted to the command line.');
        }
        $home = getenv('HOME');
        $home = \is_string($home) && str_starts_with($home, '/') ? realpath($home) : false;
        $project = realpath($this->projectDir);
        if (false === $home || '/' === $home || false === $project || !is_dir($home)
            || false === fileperms($home) || 0 !== (fileperms($home) & 0022)
            || (\function_exists('posix_geteuid') && fileowner($home) !== posix_geteuid())) {
            throw new RuntimeException('A trusted, non-shared operator home directory is required.');
        }
        $base = $home.'/.chamilo-open-badges3';
        if ($base === $project || str_starts_with($base, $project.'/')) {
            throw new RuntimeException('Managed signing keys must be outside the project.');
        }
        $this->ensurePrivateDirectory($base);
        $directory = $base.'/'.hash('sha256', $project);
        $this->ensurePrivateDirectory($directory);

        return $directory;
    }

    /**
     * Serialize managed runs for this installation, without blocking another cron invocation.
     * Returns null if a managed worker is already running.
     */
    public function synchronized(callable $work): ?int
    {
        $path = $this->directory().'/worker.lock';
        if (is_link($path) || (file_exists($path) && (!is_file($path) || false === fileperms($path) || 0 !== (fileperms($path) & 0077)))) {
            throw new RuntimeException('Invalid managed worker lock.');
        }
        $oldMask = umask(0077);

        try {
            $handle = @fopen($path, 'c+b');
        } finally {
            umask($oldMask);
        }
        if (false === $handle) {
            throw new RuntimeException('Cannot open the managed worker lock.');
        }

        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                return null;
            }

            return $work();
        } finally {
            fclose($handle);
        }
    }

    public function matchingPath(int $portalId, string $fingerprint): ?string
    {
        $path = $this->path($portalId, $fingerprint);
        if (is_link($path) || (file_exists($path) && (!is_file($path) || false === fileperms($path) || 0 !== (fileperms($path) & 0077)))) {
            throw new RuntimeException('Invalid managed issuer key file.');
        }

        return is_file($path) ? $path : null;
    }

    /**
     * Generate only for a new issuer, never after loss of a previously stored key or issuer record.
     * The caller must hold the managed worker lock and check that no issuer exists in the database.
     */
    public function generate(int $portalId): string
    {
        if ($portalId < 1) {
            throw new RuntimeException('Invalid portal identifier.');
        }
        $files = scandir($this->directory());
        if (false === $files) {
            throw new RuntimeException('Cannot inspect the managed key directory.');
        }
        foreach ($files as $file) {
            if (str_starts_with($file, 'portal-'.$portalId.'-') && str_ends_with($file, '.pem')) {
                throw new RuntimeException('Existing or orphaned issuer key files require operator review.');
            }
        }
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
        if (!$key instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('Cannot generate the issuer private key.');
        }

        return $this->store($portalId, $key);
    }

    public function adopt(int $portalId, #[SensitiveParameter] OpenSSLAsymmetricKey $key, string $expectedFingerprint): string
    {
        if (!hash_equals($expectedFingerprint, self::fingerprint($key))) {
            throw new RuntimeException('The supplied key does not match the published issuer key.');
        }
        $existing = $this->matchingPath($portalId, $expectedFingerprint);
        if (null !== $existing) {
            // Never overwrite even a damaged file. The caller validates the existing file before use.
            return $existing;
        }

        return $this->store($portalId, $key);
    }

    public static function fingerprint(#[SensitiveParameter] OpenSSLAsymmetricKey $key): string
    {
        return OpenBadge3Issuer::fingerprint(OpenBadge3Jwt::publicJwk($key, 'https://example.invalid/key'));
    }

    private function path(int $portalId, string $fingerprint): string
    {
        if ($portalId < 1 || !preg_match('/\A[a-f0-9]{64}\z/D', $fingerprint)) {
            throw new RuntimeException('Invalid managed issuer key identifier.');
        }

        return $this->directory().'/portal-'.$portalId.'-'.$fingerprint.'.pem';
    }

    private function ensurePrivateDirectory(string $directory): void
    {
        if (is_link($directory)) {
            throw new RuntimeException('Managed key directories must not be symbolic links.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create a managed key directory.');
        }
        if (realpath($directory) !== $directory || false === fileperms($directory) || 0 !== (fileperms($directory) & 0077)
            || (\function_exists('posix_geteuid') && fileowner($directory) !== posix_geteuid())) {
            throw new RuntimeException('Managed key directories must be private regular directories.');
        }
    }

    private function store(int $portalId, #[SensitiveParameter] OpenSSLAsymmetricKey $key): string
    {
        $path = $this->path($portalId, self::fingerprint($key));
        if (!openssl_pkey_export($key, $pem)) {
            throw new RuntimeException('Cannot export the managed private key.');
        }
        $oldMask = umask(0077);

        try {
            $handle = @fopen($path, 'xb');
        } finally {
            umask($oldMask);
        }
        if (false === $handle) {
            throw new RuntimeException('Refusing to overwrite a managed issuer key.');
        }

        try {
            if (\strlen($pem) !== fwrite($handle, $pem) || !fflush($handle) || !fsync($handle)) {
                throw new RuntimeException('Cannot save the managed private key. Restore or review it before retrying.');
            }
        } finally {
            fclose($handle);
        }

        return $path;
    }
}
