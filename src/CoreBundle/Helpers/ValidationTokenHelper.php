<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ValidationToken;
use Chamilo\CoreBundle\Repository\ValidationTokenRepository;
use InvalidArgumentException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class ValidationTokenHelper
{
    // Define constants for the types
    public const int TYPE_TICKET = 1;
    public const int TYPE_USER = 2;
    public const int TYPE_REMEMBER_ME = 3;
    public const int TYPE_COURSE_INVITATION = 4;
    // A temporary password: the hash is the code itself. It is not listed in getTypeId() and
    // getTypeString() on purpose, so the public validation link can never use one.
    public const int TYPE_USER_TEMP_PASSWORD = 5;

    public function __construct(
        private readonly ValidationTokenRepository $tokenRepository,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {}

    public function generateLink(int $type, int $resourceId): string
    {
        $token = new ValidationToken($type, $resourceId);
        $this->tokenRepository->save($token, true);

        // Generate a validation link with the token's hash
        return $this->urlGenerator->generate('validate_token', [
            'type' => $this->getTypeString($type),
            'hash' => $token->getHash(),
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * Hash stored for a token that only works for one user: the link carries the secret and the
     * user id, so changing the user id in the link no longer matches any token.
     */
    public static function bindHashToUser(string $secret, int $userId): string
    {
        return hash('sha256', $secret.':'.$userId);
    }

    public function getTypeId(string $type): int
    {
        return match ($type) {
            'ticket' => self::TYPE_TICKET,
            'user' => self::TYPE_USER,
            'remember_me' => self::TYPE_REMEMBER_ME,
            'course_invitation' => self::TYPE_COURSE_INVITATION,
            default => throw new InvalidArgumentException('Unrecognized validation type'),
        };
    }

    public function getTypeString(int $type): string
    {
        return match ($type) {
            self::TYPE_TICKET => 'ticket',
            self::TYPE_USER => 'user',
            self::TYPE_REMEMBER_ME => 'remember_me',
            self::TYPE_COURSE_INVITATION => 'course_invitation',
            default => throw new InvalidArgumentException('Unrecognized validation type'),
        };
    }
}
