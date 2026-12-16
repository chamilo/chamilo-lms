<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CampusConnect;

use RuntimeException;
use SensitiveParameter;

use const FILTER_VALIDATE_URL;
use const JSON_THROW_ON_ERROR;

/** Restricted ECS authentication profile; never accept a browser-selected identity or destination. */
final class LaunchTicket
{
    public const PROFILE = 'chamilo-campusconnect-lab-v1';
    private const FIELDS = ['person_id', 'membership_id', 'catalogue_id', 'cms_id', 'lecture_id', 'sender_mid', 'receiver_mid', 'community_id', 'owner_pid', 'issuer_pid'];

    /**
     * Validate an operator-approved HTTPS origin before using it in a form or CSP header.
     */
    public static function origin(string $url): string
    {
        if (\strlen($url) > 2048 || preg_match('~[^\x21-\x7e]~', $url) || str_contains($url, '\\')
            || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Invalid federation URL.');
        }
        $parts = parse_url($url);
        if (false === $parts || 'https' !== ($parts['scheme'] ?? null) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new RuntimeException('Invalid federation HTTPS origin.');
        }
        $host = strtolower($parts['host']);
        if (!preg_match('~\A(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|\[[0-9a-f:]+\])\z~D', $host)) {
            throw new RuntimeException('Invalid federation host.');
        }
        $port = $parts['port'] ?? 443;
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid federation port.');
        }

        return 'https://'.$host.(443 === $port ? '' : ':'.$port);
    }

    public static function destination(string $url): string
    {
        $origin = self::origin($url);
        $parts = parse_url($url);
        $path = $parts['path'] ?? '';
        if (isset($parts['query']) || !preg_match('~\A/[A-Za-z0-9_./-]+\z~D', $path)
            || str_contains($path, '//') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)
            || $url !== $origin.$path) {
            throw new RuntimeException('Invalid approved federation endpoint.');
        }

        return $url;
    }

    public static function claims(array $route, int $issuer): array
    {
        $route['issuer_pid'] = $issuer;
        $claims = [];
        foreach (self::FIELDS as $field) {
            if (!isset($route[$field])) {
                throw new RuntimeException('Incomplete federation route.');
            }
            $claims[$field] = $route[$field];
        }
        foreach (['sender_mid', 'receiver_mid', 'community_id', 'owner_pid', 'issuer_pid'] as $field) {
            if (!\is_int($claims[$field]) || $claims[$field] < 1) {
                throw new RuntimeException('Invalid federation participant.');
            }
        }
        foreach (['membership_id', 'catalogue_id', 'cms_id'] as $field) {
            if (!\is_string($claims[$field]) || !preg_match('~\A[1-9][0-9]{0,19}\z~D', $claims[$field])) {
                throw new RuntimeException('Invalid federation resource.');
            }
        }
        if ($claims['issuer_pid'] === $claims['owner_pid'] || $claims['sender_mid'] === $claims['receiver_mid']
            || !\is_string($claims['person_id']) || !preg_match('~\Acc-[a-f0-9]{48}\z~D', $claims['person_id'])
            || !\is_string($claims['lecture_id']) || !preg_match('~\A[A-Za-z0-9_.:-]{1,255}\z~D', $claims['lecture_id'])) {
            throw new RuntimeException('Invalid federation identity.');
        }

        return $claims;
    }

    public static function payload(array $claims, #[SensitiveParameter] string $proof, string $destination): array
    {
        if (!preg_match('~\A[a-f0-9]{64}\z~D', $proof)) {
            throw new RuntimeException('Invalid launch proof.');
        }
        $claims = self::claims($claims, $claims['issuer_pid']);
        $destination = self::destination($destination);
        $proofHash = hash('sha256', $proof);
        $realm = hash('sha256', json_encode([self::PROFILE, $destination, $claims, $proofHash], JSON_THROW_ON_ERROR));

        return ['profile' => self::PROFILE, 'url' => $destination, 'realm' => $realm, 'claims' => $claims, 'proof_hash' => $proofHash];
    }

    public static function validHash(string $hash): bool
    {
        return 1 === preg_match('~\A(?=[a-f0-9]*[a-f])[a-f0-9]{40}\z~D', $hash);
    }

    /**
     * Single-winner reservation for the dedicated single-filesystem receiver.
     */
    public static function reserveOnce(string $directory, #[SensitiveParameter] string $hash): void
    {
        if (!self::validHash($hash) || !is_dir($directory)) {
            throw new RuntimeException('Invalid launch reservation.');
        }
        $oldMask = umask(0077);

        try {
            $marker = @fopen($directory.'/'.hash('sha256', $hash), 'x');
            if (false === $marker) {
                throw new RuntimeException('Launch already reserved or reservation unavailable.');
            }
            fclose($marker);
        } finally {
            umask($oldMask);
        }
    }

    public static function validate(#[SensitiveParameter] array $ticket, array $claims, #[SensitiveParameter] string $proof, #[SensitiveParameter] string $hash, int $now, string $destination): void
    {
        $expected = self::payload($claims, $proof, $destination);
        if (!self::validHash($hash) || ($ticket['hash'] ?? null) !== $hash || ($ticket['pid'] ?? null) !== $claims['issuer_pid']) {
            throw new RuntimeException('Invalid launch issuer or token.');
        }
        foreach ($expected as $key => $value) {
            if (!isset($ticket[$key]) || $ticket[$key] !== $value) {
                throw new RuntimeException('Launch binding mismatch.');
            }
        }
        $times = [];
        foreach (['sov', 'eov'] as $key) {
            if (!\is_string($ticket[$key] ?? null) || !preg_match('~\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})\z~D', $ticket[$key]) || false === ($time = strtotime($ticket[$key]))) {
                throw new RuntimeException('Invalid launch validity window.');
            }
            $times[$key] = $time;
        }
        if ($times['sov'] > $now || $times['eov'] <= $now || $times['eov'] <= $times['sov'] || $times['eov'] - $times['sov'] > 90) {
            throw new RuntimeException('Expired or invalid launch window.');
        }
    }
}
