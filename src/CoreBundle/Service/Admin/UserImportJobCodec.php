<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use const JSON_THROW_ON_ERROR;
use const SODIUM_CRYPTO_SECRETBOX_MACBYTES;
use const SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;

/** Keep pending upload data (including supplied passwords) out of plaintext session storage. */
final readonly class UserImportJobCodec
{
    private string $key;

    public function __construct(#[Autowire('%kernel.secret%')] #[SensitiveParameter] string $secret)
    {
        if ('' === $secret) {
            throw new RuntimeException('A non-empty application secret is required.');
        }
        $this->key = hash_hmac('sha256', 'chamilo.admin.user-import.v1', $secret, true);
    }

    /**
     * @param array<string, mixed> $job
     */
    public function encode(#[SensitiveParameter] array $job): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = json_encode($job, JSON_THROW_ON_ERROR);

        return base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    /**
     * @return array<string, mixed>
     */
    public function decode(#[SensitiveParameter] string $value): array
    {
        $bytes = base64_decode($value, true);
        if (false === $bytes || \strlen($bytes) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new InvalidArgumentException('Invalid import state.');
        }
        $plain = sodium_crypto_secretbox_open(substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);
        if (false === $plain) {
            throw new InvalidArgumentException('Invalid import state.');
        }

        try {
            $job = json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid import state.', 0, $exception);
        }
        if (!\is_array($job)) {
            throw new InvalidArgumentException('Invalid import state.');
        }

        return $job;
    }
}
