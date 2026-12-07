<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Security\TwoFactor;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ValidationTokenRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use const JSON_THROW_ON_ERROR;

final class TwoFactorCredentials
{
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entities,
        private readonly TotpSecretCipher $cipher,
        private readonly TotpVerifier $verifier,
        private readonly ClockInterface $clock,
        private readonly ValidationTokenRepository $tokens,
        private readonly TwoFactorAudit $audit,
        #[Autowire('%kernel.secret%')]
        private readonly string $key,
    ) {}

    /**
     * Verify and consume a TOTP time step or a recovery code atomically.
     */
    public function verify(User $user, mixed $code, bool $allowRecovery = true): bool
    {
        if (\is_int($code)) {
            $code = (string) $code;
        }
        if (!$user->getMfaEnabled() || !$user->getId() || '' === (string) $user->getMfaSecret() || !\is_string($code)) {
            return false;
        }
        $step = $this->verifier->matchingStep($this->cipher->decrypt($user->getMfaSecret()), $code);
        if (null !== $step) {
            $used = gmdate('Y-m-d H:i:s', $step);
            $changed = $this->connection->executeStatement('UPDATE user SET mfa_last_used = ? WHERE id = ? AND mfa_enabled = 1 AND mfa_secret = ? AND (mfa_last_used IS NULL OR mfa_last_used < ?)', [$used, $user->getId(), $user->getMfaSecret(), $used]);
            if (1 === $changed) {
                $this->entities->refresh($user);

                return true;
            }
        } elseif ($allowRecovery && 1 === preg_match('/^[A-F0-9]{4}(?:-[A-F0-9]{4}){3}$/D', strtoupper(trim($code)))) {
            $raw = $user->getMfaBackupCodes();
            $codes = json_decode($raw ?? '', true);
            $digest = $this->digest($code);
            if (\is_array($codes) && false !== ($index = array_search($digest, $codes, true))) {
                unset($codes[$index]);
                $changed = $this->connection->transactional(function (Connection $db) use ($user, $raw, $codes): int {
                    $changed = $db->executeStatement('UPDATE user SET mfa_backup_codes = ? WHERE id = ? AND mfa_enabled = 1 AND mfa_secret = ? AND mfa_backup_codes = ?', [json_encode(array_values($codes), JSON_THROW_ON_ERROR), $user->getId(), $user->getMfaSecret(), $raw]);
                    if (1 === $changed && [] === $codes) {
                        $db->executeStatement('UPDATE user SET mfa_enabled = 0, mfa_secret = NULL, mfa_service = NULL, mfa_last_used = NULL, mfa_backup_codes = NULL WHERE id = ?', [$user->getId()]);
                        $db->executeStatement('DELETE FROM user_two_factor_requirement WHERE user_id = ?', [$user->getId()]);
                        $db->executeStatement('INSERT INTO user_two_factor_requirement (user_id, access_url_id, required_since) VALUES (?, 0, ?)', [$user->getId(), $this->clock->now()->getTimestamp()]);
                        $this->tokens->deleteRememberMeTokensForUser((int) $user->getId());
                    }

                    return $changed;
                });
                if (1 === $changed) {
                    $this->entities->refresh($user);
                    $this->audit->record('user_2fa_backup_code_used', (int) $user->getId());

                    return true;
                }
            }
        }
        $this->audit->record('user_2fa_verification_failed', (int) $user->getId());

        return false;
    }

    /**
     * @return list<string>
     */
    public function generateCodes(User $user): array
    {
        $codes = $this->newCodes();
        $hashes = array_map($this->digest(...), $codes);
        $changed = $this->connection->executeStatement('UPDATE user SET mfa_backup_codes = ? WHERE id = ? AND mfa_enabled = 1 AND mfa_secret = ?', [json_encode($hashes, JSON_THROW_ON_ERROR), $user->getId(), $user->getMfaSecret()]);
        if (1 !== $changed) {
            throw new RuntimeException('Two-factor credentials changed during recovery code generation.');
        }
        $this->entities->refresh($user);
        $this->audit->record('user_2fa_backup_codes_generated', (int) $user->getId());

        return $codes;
    }

    private function newCodes(): array
    {
        $codes = [];
        while (\count($codes) < 10) {
            $code = implode('-', str_split(strtoupper(bin2hex(random_bytes(8))), 4));
            $codes[$code] = $code;
        }

        return array_values($codes);
    }

    private function digest(string $code): string
    {
        return hash_hmac('sha256', strtoupper(trim($code)), hash_hkdf('sha256', $this->key, 32, 'chamilo:mfa:recovery:v1'));
    }

    /**
     * @return list<string>|null plaintext recovery codes are returned only once
     */
    public function enrol(User $user, string $secret, string $code): ?array
    {
        $step = $this->verifier->matchingStep($secret, $code);
        $encrypted = $this->cipher->encrypt($secret);
        if (null === $step || '' === $encrypted) {
            $this->audit->record('user_2fa_verification_failed', (int) $user->getId());

            return null;
        }
        $id = (int) $user->getId();
        $codes = $this->newCodes();
        $hashes = json_encode(array_map($this->digest(...), $codes), JSON_THROW_ON_ERROR);
        $changed = $this->connection->transactional(function (Connection $db) use ($id, $encrypted, $step, $hashes): int {
            $changed = $db->executeStatement("UPDATE user SET mfa_enabled = 1, mfa_service = 'TOTP', mfa_secret = ?, mfa_last_used = ?, mfa_backup_codes = ? WHERE id = ? AND mfa_enabled = 0", [$encrypted, gmdate('Y-m-d H:i:s', $step), $hashes, $id]);
            if (1 === $changed) {
                $db->executeStatement('DELETE FROM user_two_factor_requirement WHERE user_id = ?', [$id]);
                $this->tokens->deleteRememberMeTokensForUser($id);
            }

            return $changed;
        });
        if (1 !== $changed) {
            return null;
        }
        $this->entities->refresh($user);
        $this->audit->record('user_2fa_enabled', $id);
        $this->audit->record('user_2fa_backup_codes_generated', $id);

        return $codes;
    }

    public function reset(User $user, bool $force, ?int $actor = null): void
    {
        $id = (int) $user->getId();
        $this->connection->transactional(function (Connection $db) use ($id, $force): void {
            $db->executeStatement('UPDATE user SET mfa_enabled = 0, mfa_secret = NULL, mfa_service = NULL, mfa_last_used = NULL, mfa_backup_codes = NULL WHERE id = ?', [$id]);
            $db->executeStatement('DELETE FROM user_two_factor_requirement WHERE user_id = ?', [$id]);
            if ($force) {
                $db->executeStatement('INSERT INTO user_two_factor_requirement (user_id, access_url_id, required_since) VALUES (?, 0, ?)', [$id, $this->clock->now()->getTimestamp()]);
            }
            $this->tokens->deleteRememberMeTokensForUser($id);
        });
        $this->entities->refresh($user);
        $this->audit->record('user_2fa_reset_by_admin', $id, $actor, ['force_reenrolment' => $force]);
    }
}
