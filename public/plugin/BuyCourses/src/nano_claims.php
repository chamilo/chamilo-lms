<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

/**
 * Durable replay refusal. A send block that completed one sale must never complete another, even after a
 * restart: its hash goes into a table whose block_hash is the primary key and whose sale_id is unique, before
 * the sale is completed. The claim lives in the platform database, so it survives a restart.
 */
final class BuyCoursesNanoClaims
{
    public function __construct(private readonly PDO $pdo, private readonly string $table)
    {
    }

    public static function isBlockHash(string $hash): bool
    {
        return 1 === preg_match('/^[0-9A-Fa-f]{64}$/', trim($hash));
    }

    /**
     * True when this block is newly claimed for this sale, or was already claimed by this same sale (a page
     * reload after a completed claim). False when the block or the sale is already claimed by something else.
     */
    public function claim(string $blockHash, int $saleId): bool
    {
        if (!self::isBlockHash($blockHash) || $saleId <= 0) {
            return false;
        }
        $blockHash = strtoupper(trim($blockHash));

        try {
            $insert = $this->pdo->prepare(
                "INSERT INTO {$this->table} (block_hash, sale_id, claimed_at) VALUES (:hash, :sale, :at)"
            );
            $insert->execute([':hash' => $blockHash, ':sale' => $saleId, ':at' => time()]);

            return true;
        } catch (PDOException $exception) {
            $select = $this->pdo->prepare("SELECT sale_id FROM {$this->table} WHERE block_hash = :hash");
            $select->execute([':hash' => $blockHash]);
            $owner = $select->fetchColumn();

            if (false === $owner) {
                $select = $this->pdo->prepare("SELECT block_hash FROM {$this->table} WHERE sale_id = :sale");
                $select->execute([':sale' => $saleId]);
                if (false === $select->fetchColumn()) {
                    throw $exception;
                }

                return false;
            }

            return (int) $owner === $saleId;
        }
    }
}
