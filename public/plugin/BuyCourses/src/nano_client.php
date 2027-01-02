<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

require_once __DIR__.'/nano_address.php';
require_once __DIR__.'/nano_amount.php';
require_once __DIR__.'/nano_binding.php';
require_once __DIR__.'/nano_claims.php';
require_once __DIR__.'/nano_verifier.php';

/**
 * Nano (XNO) payments for BuyCourses.
 *
 * The buyer sends XNO from their own wallet to the account the administrator configured, then pastes the hash
 * of that send block. The plugin reads the block from a Nano node the administrator configured and completes
 * the sale only when the block is a confirmed send of at least the sale price in raw to that account, bound to
 * this sale, and not already claimed by another sale. No key or seed is ever held: the plugin only reads.
 *
 * The BuyCoursesNano* classes (this file and the nano_*.php files it requires) use nothing but the PHP standard
 * library (no Chamilo, no Composer package), so they are unit tested on their own (tests/CoreBundle/Legacy/BuyCoursesNanoPaymentTest.php). The plugin class only
 * reads its settings and calls them.
 */

/**
 * Settings and node access. A configuration is complete only with a valid account, a node URL (HTTPS, or HTTP
 * to the loopback interface for a node on the same host) and a positive rate.
 */
final class BuyCoursesNanoClient
{
    private const MAX_RESPONSE_BYTES = 65536;

    public function __construct(
        public readonly string $account,
        public readonly string $nodeUrl,
        public readonly string $xnoPerUnit,
    ) {
    }

    public static function fromParams(array $params): self
    {
        if (!self::isConfiguredParams($params)) {
            throw new InvalidArgumentException('The Nano payment settings are incomplete or invalid.');
        }

        return new self(
            trim((string) $params['account']),
            trim((string) $params['node_url']),
            trim((string) $params['xno_per_unit'])
        );
    }

    public static function isConfiguredParams(array $params): bool
    {
        return BuyCoursesNanoAddress::isValid((string) ($params['account'] ?? ''))
            && self::isValidNodeUrl((string) ($params['node_url'] ?? ''))
            && BuyCoursesNanoAmount::isValidRate((string) ($params['xno_per_unit'] ?? ''));
    }

    public static function isConfigured(BuyCoursesPlugin $plugin): bool
    {
        return self::isConfiguredParams($plugin->getNanoParams());
    }

    public static function isValidNodeUrl(string $url): bool
    {
        $url = trim($url);
        if ('' === $url || false === filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return 'https' === $scheme
            || ('http' === $scheme && in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true));
    }

    public function rawFor(array $sale): string
    {
        // The same cents as BuyCoursesPlugin::priceToCents(), which every other gateway of this plugin compares with.
        return BuyCoursesNanoAmount::rawForCents((int) round((float) ($sale['price'] ?? 0) * 100), $this->xnoPerUnit);
    }

    public function representativeFor(array $sale): string
    {
        return BuyCoursesNanoBinding::representativeAccount(
            BuyCoursesNanoBinding::saleKey($sale),
            $this->account,
            $this->rawFor($sale)
        );
    }

    /**
     * '' when the block pays this sale, otherwise the reason.
     */
    public function refusalFor(array $sale, array $blockInfo): string
    {
        return BuyCoursesNanoVerifier::refusal($blockInfo, $this->account, $this->rawFor($sale), $this->representativeFor($sale));
    }

    /**
     * Reads a block from the configured node (RPC action block_info). Null when the node cannot be read.
     */
    public function blockInfo(string $hash): ?array
    {
        if (!BuyCoursesNanoClaims::isBlockHash($hash)) {
            return null;
        }

        $body = json_encode(['action' => 'block_info', 'json_block' => 'true', 'hash' => strtoupper(trim($hash))]);
        $received = '';
        $curl = curl_init($this->nodeUrl);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received): int {
                if (strlen($received) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $received .= $chunk;

                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if (false === $ok || 200 !== $status) {
            return null;
        }

        $decoded = json_decode($received, true);

        return is_array($decoded) && !isset($decoded['error']) ? $decoded : null;
    }
}
