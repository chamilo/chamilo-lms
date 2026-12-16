<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Security;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\ValidationToken;
use Chamilo\CoreBundle\Helpers\ValidationTokenHelper;
use Chamilo\CoreBundle\Repository\ValidationTokenRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTime;
use DateTimeInterface;

/**
 * Temporary passwords (registration.user_temp_password): a session admin generates a short code
 * for a learner, who logs in with it once instead of their usual password. The code is the hash
 * of a ValidationToken of type TYPE_USER_TEMP_PASSWORD whose resource is the user, and it expires
 * registration.user_temp_password_limit seconds after it was generated.
 */
final readonly class TemporaryLoginCodeService
{
    // Capital letters and digits, without the ones easily mistaken for another (0/O, 1/I/J/L).
    public const string ALPHABET = '23456789ABCDEFGHKMNPQRSTUVWXYZ';
    public const int LENGTH = 8;
    public const int DEFAULT_LIFETIME = 1800;

    public function __construct(
        private SettingsManager $settingsManager,
        private ValidationTokenRepository $tokenRepository,
    ) {}

    public function isEnabled(): bool
    {
        return 'true' === $this->settingsManager->getSetting('registration.user_temp_password', true);
    }

    public function getLifetime(): int
    {
        $lifetime = (int) $this->settingsManager->getSetting('registration.user_temp_password_limit', true);

        return $lifetime > 0 ? $lifetime : self::DEFAULT_LIFETIME;
    }

    /**
     * Only learners can get a code: whoever generates it can log in as that user, so it must
     * never open an account with more rights than a session admin has.
     */
    public function canHaveCode(User $user): bool
    {
        return STUDENT === $user->getStatus()
            && User::ACTIVE === $user->getActive()
            && !$user->isAdmin()
            && !$user->isSuperAdmin()
            && !$user->isSessionAdmin();
    }

    /**
     * Replaces any code the user still has with a new one.
     */
    public function generate(User $user): ValidationToken
    {
        $this->removeCodes((int) $user->getId());

        $code = '';
        $last = \strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }

        $token = new ValidationToken(ValidationTokenHelper::TYPE_USER_TEMP_PASSWORD, (int) $user->getId(), $code);
        $this->tokenRepository->save($token, true);

        return $token;
    }

    public function findValidToken(int $userId): ?ValidationToken
    {
        return $this->tokenRepository->createQueryBuilder('t')
            ->where('t.type = :type')
            ->andWhere('t.resourceId = :user')
            ->andWhere('t.createdAt > :since')
            ->setParameter('type', ValidationTokenHelper::TYPE_USER_TEMP_PASSWORD)
            ->setParameter('user', $userId)
            ->setParameter('since', $this->validSince())
            ->orderBy('t.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }

    /**
     * @param int[] $userIds
     *
     * @return array<int, ValidationToken> the valid token of each user that has one
     */
    public function findValidTokens(array $userIds): array
    {
        if ([] === $userIds) {
            return [];
        }

        /** @var ValidationToken[] $tokens */
        $tokens = $this->tokenRepository->createQueryBuilder('t')
            ->where('t.type = :type')
            ->andWhere('t.resourceId IN (:users)')
            ->andWhere('t.createdAt > :since')
            ->setParameter('type', ValidationTokenHelper::TYPE_USER_TEMP_PASSWORD)
            ->setParameter('users', array_map('intval', $userIds))
            ->setParameter('since', $this->validSince())
            ->orderBy('t.createdAt', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        $byUser = [];
        foreach ($tokens as $token) {
            $byUser[$token->getResourceId()] = $token;
        }

        return $byUser;
    }

    public function getExpiresAt(ValidationToken $token): DateTimeInterface
    {
        return (clone $token->getCreatedAt())->modify('+'.$this->getLifetime().' seconds');
    }

    /**
     * The code the user typed in the password field, if it is their valid code.
     */
    public function findMatchingToken(int $userId, string $typedPassword): ?ValidationToken
    {
        $token = $this->findValidToken($userId);
        if (null === $token) {
            return null;
        }

        $typedCode = strtoupper(trim($typedPassword));

        return hash_equals($token->getHash(), $typedCode) ? $token : null;
    }

    public function removeCodes(int $userId): void
    {
        $this->tokenRepository->createQueryBuilder('t')
            ->delete()
            ->where('t.type = :type')
            ->andWhere('t.resourceId = :user')
            ->setParameter('type', ValidationTokenHelper::TYPE_USER_TEMP_PASSWORD)
            ->setParameter('user', $userId)
            ->getQuery()
            ->execute()
        ;
    }

    private function validSince(): DateTime
    {
        return new DateTime('-'.$this->getLifetime().' seconds');
    }
}
