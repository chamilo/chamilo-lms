<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

require_once __DIR__.'/nano_address.php';
require_once __DIR__.'/nano_amount.php';

/**
 * Decides whether a node's block_info reply (json_block=true) pays one sale. No network and no key: the caller
 * reads the block from the configured node and passes the reply here.
 */
final class BuyCoursesNanoVerifier
{
    /**
     * @return string '' when the block pays the sale, otherwise the reason it does not
     */
    public static function refusal(array $blockInfo, string $payTo, string $raw, string $representative): string
    {
        $contents = is_array($blockInfo['contents'] ?? null) ? $blockInfo['contents'] : [];
        $amount = is_string($blockInfo['amount'] ?? null) ? $blockInfo['amount'] : '';
        $subtype = $blockInfo['subtype'] ?? ($contents['subtype'] ?? null);

        return match (true) {
            !in_array($blockInfo['confirmed'] ?? null, [true, 'true'], true) => 'The send block is not confirmed yet.',
            'send' !== $subtype || !is_string($blockInfo['block_account'] ?? null) => 'The block is not a send.',
            !BuyCoursesNanoAmount::isRaw($amount) => 'The block amount is not a raw integer.',
            !BuyCoursesNanoAddress::matches($contents['link_as_account'] ?? null, $payTo) => 'The send does not pay the configured account.',
            !BuyCoursesNanoAmount::atLeast($amount, $raw) => 'The send is less than the sale price in raw.',
            !BuyCoursesNanoAddress::matches($contents['representative'] ?? null, $representative) => 'The send is not bound to this sale.',
            default => '',
        };
    }
}
