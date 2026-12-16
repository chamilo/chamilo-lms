<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\TwoFactor;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

use const OPENSSL_RAW_DATA;

/**
 * Keeps the existing v2 storage format and reads secrets created before key separation.
 */
final class TotpSecretCipher
{
    private const string PREFIX = 'v2:';
    private const string CIPHER = 'aes-256-cbc';

    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $appSecret,
    ) {}

    public function encrypt(string $secret): string
    {
        if ('' === $secret || '' === $this->appSecret) {
            return '';
        }

        $iv = random_bytes(openssl_cipher_iv_length(self::CIPHER));
        $ciphertext = openssl_encrypt($secret, self::CIPHER, $this->deriveKey(), OPENSSL_RAW_DATA, $iv);

        return false === $ciphertext ? '' : self::PREFIX.base64_encode($iv.$ciphertext);
    }

    public function decrypt(?string $storedSecret): string
    {
        if (null === $storedSecret || '' === $storedSecret || '' === $this->appSecret) {
            return '';
        }

        $ivLength = openssl_cipher_iv_length(self::CIPHER);
        if (str_starts_with($storedSecret, self::PREFIX)) {
            $payload = base64_decode(substr($storedSecret, \strlen(self::PREFIX)), true);
            if (false === $payload || \strlen($payload) <= $ivLength) {
                return '';
            }

            $iv = substr($payload, 0, $ivLength);
            $ciphertext = substr($payload, $ivLength);
            $key = $this->deriveKey();
        } else {
            // The IV is binary and may itself contain the legacy delimiter.
            $payload = base64_decode($storedSecret, true);
            if (false === $payload || '::' !== substr($payload, $ivLength, 2)) {
                return '';
            }

            $iv = substr($payload, 0, $ivLength);
            $ciphertext = base64_decode(substr($payload, $ivLength + 2), true);
            $key = $this->appSecret;
        }

        // AES-CBC ciphertext consists of complete blocks, including its padding.
        if (false === $ciphertext || '' === $ciphertext || 0 !== \strlen($ciphertext) % 16) {
            return '';
        }

        $secret = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);

        return false === $secret ? '' : $secret;
    }

    private function deriveKey(): string
    {
        return hash_hkdf('sha256', $this->appSecret, 32, 'chamilo:mfa:totp-secret:v1');
    }
}
