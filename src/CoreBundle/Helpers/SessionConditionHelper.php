<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\ORM\QueryBuilder as OrmQueryBuilder;
use InvalidArgumentException;

/**
 * Query-builder counterpart of api_get_session_condition() (public/main/inc/lib/api.lib.php).
 *
 * Three variants, exactly like the legacy function:
 *  - with base content:   (f = :s OR f = 0 OR f IS NULL)
 *  - empty session id:    (f = :s OR f IS NULL)
 *  - otherwise:           f = :s
 *
 * The AND / WHERE prefix of the legacy string is the caller's business: the apply methods use andWhere().
 * The session id is always bound; the field name is validated (identifier, optionally alias-qualified).
 */
final class SessionConditionHelper
{
    private const FIELD_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/';

    /**
     * Returns the predicate (without any AND/WHERE prefix) using the named parameter ":$parameter".
     */
    public static function predicate(
        int $sessionId,
        bool $withBaseContent = false,
        string $field = 'session_id',
        string $parameter = 'session_id',
    ): string {
        $field = self::validateField($field);
        $param = ':'.$parameter;

        if ($withBaseContent) {
            return \sprintf('(%1$s = %2$s OR %1$s = 0 OR %1$s IS NULL)', $field, $param);
        }

        if (0 === $sessionId) {
            return \sprintf('(%1$s = %2$s OR %1$s IS NULL)', $field, $param);
        }

        return \sprintf('%1$s = %2$s', $field, $param);
    }

    public static function applyToDbal(
        DbalQueryBuilder $qb,
        int $sessionId,
        bool $withBaseContent = false,
        string $field = 'session_id',
        string $parameter = 'session_id',
    ): DbalQueryBuilder {
        $qb->andWhere(self::predicate($sessionId, $withBaseContent, $field, $parameter));
        $qb->setParameter($parameter, $sessionId);

        return $qb;
    }

    public static function applyToOrm(
        OrmQueryBuilder $qb,
        int $sessionId,
        bool $withBaseContent = false,
        string $field = 'session_id',
        string $parameter = 'session_id',
    ): OrmQueryBuilder {
        $qb->andWhere(self::predicate($sessionId, $withBaseContent, $field, $parameter));
        $qb->setParameter($parameter, $sessionId);

        return $qb;
    }

    private static function validateField(string $field): string
    {
        if ('' === $field) {
            return 'session_id'; // legacy default for an empty field
        }
        if (1 !== preg_match(self::FIELD_PATTERN, $field)) {
            throw new InvalidArgumentException('Invalid session field name.');
        }

        return $field;
    }
}
