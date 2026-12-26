<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

require_once __DIR__.'/nano_address.php';
require_once __DIR__.'/nano_amount.php';

/**
 * Binds a send block to one sale (option C of the xno-binding v1 draft): the buyer sets the representative of
 * the send block to an account derived from the sale, the pay-to account and the raw amount.
 *
 *   commitment = SHA256("xno-binding/v1/rep|" + saleKey + "|" + payTo + "|" + raw)
 *
 * A Nano send carries no memo, so a bare block hash only proves that an amount reached an account; the
 * representative makes the block belong to exactly one sale at exactly one price.
 */
final class BuyCoursesNanoBinding
{
    private const DOMAIN = 'xno-binding/v1/rep|';

    /**
     * The key of a sale in the commitment: its id and its reference, both stored on the sale row.
     */
    public static function saleKey(array $sale): string
    {
        return 'buycourses-sale:'.(int) ($sale['id'] ?? 0).':'.(string) ($sale['reference'] ?? '');
    }

    public static function representativeAccount(string $saleKey, string $payTo, string $raw): string
    {
        $commitment = hash('sha256', self::DOMAIN.$saleKey.'|'.$payTo.'|'.BuyCoursesNanoAmount::normalizeRaw($raw));

        return BuyCoursesNanoAddress::fromPublicKey($commitment);
    }
}
