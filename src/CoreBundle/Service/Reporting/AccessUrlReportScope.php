<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\ORM\QueryBuilder as OrmQueryBuilder;
use InvalidArgumentException;

/**
 * Restricts the legacy reports to the users (and logins) of the current access URL.
 *
 * Nothing is applied when the platform has a single access URL. This replaces the SQL text that
 * Statistics::getAccessUrlJoinAndWhere() and Tracking::getLoginAccessUrlCondition() used to splice into queries.
 */
final readonly class AccessUrlReportScope
{
    public const PARAMETER = 'access_url_scope_id';

    private const IDENTIFIER = '~\A[a-zA-Z_][a-zA-Z0-9_]*\z~D';

    public function __construct(
        private AccessUrlHelper $accessUrlHelper,
    ) {}

    /**
     * The id of the current access URL, or null when the platform is not multi-URL (no scoping).
     */
    public function getScopeUrlId(): ?int
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return null;
        }

        return (int) $this->accessUrlHelper->getCurrent()?->getId();
    }

    /**
     * Keeps only the users registered in the current access URL (DBAL query on the user table).
     *
     * @param string $userAlias alias of the user table in the query ("FROM user u" or a join)
     */
    public function applyToUserQuery(DbalQueryBuilder $qb, string $userAlias, string $relAlias = 'url_rel'): void
    {
        $urlId = $this->getScopeUrlId();
        if (null === $urlId) {
            return;
        }
        $this->assertIdentifier($userAlias);
        $this->assertIdentifier($relAlias);

        $qb
            ->innerJoin($userAlias, 'access_url_rel_user', $relAlias, $relAlias.'.user_id = '.$userAlias.'.id')
            ->andWhere($relAlias.'.access_url_id = :'.self::PARAMETER)
            ->setParameter(self::PARAMETER, $urlId)
        ;
    }

    /**
     * Same restriction for a DQL query whose root (or joined) alias is the User entity.
     */
    public function applyToUserDql(OrmQueryBuilder $qb, string $userAlias, string $relAlias = 'url_rel'): void
    {
        $urlId = $this->getScopeUrlId();
        if (null === $urlId) {
            return;
        }
        $this->assertIdentifier($userAlias);
        $this->assertIdentifier($relAlias);

        $qb
            ->innerJoin(
                AccessUrlRelUser::class,
                $relAlias,
                'WITH',
                $relAlias.'.user = '.$userAlias.' AND IDENTITY('.$relAlias.'.url) = :'.self::PARAMETER
            )
            ->setParameter(self::PARAMETER, $urlId)
        ;
    }

    /**
     * Keeps only the track_e_login rows of the current access URL: a row whose user is registered in the URL and
     * whose own access_url_id is the URL or NULL (rows written before the column existed).
     * Use it on a query that selects from track_e_login only; the user is reached through the join.
     */
    public function applyToLoginQuery(DbalQueryBuilder $qb, string $loginAlias, string $relAlias = 'url_rel'): void
    {
        $urlId = $this->getScopeUrlId();
        if (null === $urlId) {
            return;
        }
        $this->assertIdentifier($loginAlias);
        $this->assertIdentifier($relAlias);

        $qb->innerJoin(
            $loginAlias,
            'access_url_rel_user',
            $relAlias,
            $relAlias.'.user_id = '.$loginAlias.'.login_user_id'
        );
        $qb->andWhere($relAlias.'.access_url_id = :'.self::PARAMETER);
        $this->applyLoginAccessUrlCondition($qb, $loginAlias);
    }

    /**
     * Only the track_e_login.access_url_id condition (for a query that already restricts its users, see
     * applyToUserQuery()). Equivalent of Tracking::getLoginAccessUrlCondition(), which is "1 = 1" when not multi-URL.
     */
    public function applyLoginAccessUrlCondition(DbalQueryBuilder $qb, string $loginAlias): void
    {
        $urlId = $this->getScopeUrlId();
        if (null === $urlId) {
            return;
        }
        $this->assertIdentifier($loginAlias);

        $column = $loginAlias.'.access_url_id';
        $qb
            ->andWhere('('.$column.' = :'.self::PARAMETER.' OR '.$column.' IS NULL)')
            ->setParameter(self::PARAMETER, $urlId)
        ;
    }

    private function assertIdentifier(string $identifier): void
    {
        if (1 !== preg_match(self::IDENTIFIER, $identifier)) {
            throw new InvalidArgumentException('Unexpected SQL alias.');
        }
    }
}
