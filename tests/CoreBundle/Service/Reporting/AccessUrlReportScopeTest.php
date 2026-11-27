<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Reporting;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Service\Reporting\AccessUrlReportScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Query\QueryBuilder;
use InvalidArgumentException;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class AccessUrlReportScopeTest extends KernelTestCase
{
    private int $seq = 0;

    private function conn(): Connection
    {
        return static::getContainer()->get('doctrine')->getManager()->getConnection();
    }

    private function scope(): AccessUrlReportScope
    {
        static::getContainer()->get('doctrine')->getManager()->clear();

        return new AccessUrlReportScope(static::getContainer()->get(AccessUrlHelper::class));
    }

    private function secondUrl(): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO access_url (url, active, description, created_by, lft, rgt, lvl) VALUES (?, 1, \'\', 1, 1, 2, 0)',
            ['http://scope-second-url.invalid/']
        );

        return (int) $this->conn()->lastInsertId();
    }

    private function user(int $url): int
    {
        $name = 'scope_'.getmypid().'_'.(++$this->seq);
        $this->conn()->executeStatement(
            'INSERT INTO user (username, username_canonical, email, email_canonical, firstname, lastname, locale,
                password, timezone, locked, expired, credentials_expired, salt, roles, status, active, uuid,
                mfa_enabled, created_at, updated_at, official_code)
             VALUES (?, ?, ?, ?, \'F\', \'L\', \'en_US\', \'x\', \'UTC\', 0, 0, 0, \'x\', \'[]\', 5, 1,
                UNHEX(REPLACE(UUID(), \'-\', \'\')), 0, \'2020-01-01 00:00:00\', \'2020-01-01 00:00:00\', \'\')',
            [$name, $name, $name.'@example.com', $name.'@example.com']
        );
        $id = (int) $this->conn()->lastInsertId();
        $this->conn()->executeStatement('INSERT INTO access_url_rel_user (access_url_id, user_id) VALUES (?, ?)', [$url, $id]);

        return $id;
    }

    private function login(int $user, ?int $urlId): int
    {
        $this->conn()->executeStatement(
            'INSERT INTO track_e_login (login_user_id, login_date, user_ip, logout_date, access_url_id)
             VALUES (?, \'2001-01-01 10:00:00\', \'10.1.2.3\', NULL, ?)',
            [$user, $urlId]
        );

        return (int) $this->conn()->lastInsertId();
    }

    /**
     * @return int[]
     */
    private function ids(QueryBuilder $qb, string $column): array
    {
        $ids = array_map('intval', $qb->executeQuery()->fetchFirstColumn());
        sort($ids);

        return $ids;
    }

    public function testNothingIsAppliedWhenThePlatformHasASingleUrl(): void
    {
        self::bootKernel();
        $scope = $this->scope();
        $this->assertNull($scope->getScopeUrlId());
        $u = $this->user(1);
        $l = $this->login($u, 999);

        $qb = $this->conn()->createQueryBuilder()->select('l.login_id')->from('track_e_login', 'l')->where('l.login_id = :id')->setParameter('id', $l);
        $scope->applyToLoginQuery($qb, 'l');
        $this->assertSame([$l], $this->ids($qb, 'login_id'), 'single URL: neither the user nor the login url filter apply');

        $qb = $this->conn()->createQueryBuilder()->select('u.id')->from('user', 'u')->where('u.id = :id')->setParameter('id', $u);
        $scope->applyToUserQuery($qb, 'u');
        $this->assertSame([$u], $this->ids($qb, 'id'));
    }

    public function testUserQueryKeepsOnlyTheUsersOfTheCurrentUrl(): void
    {
        self::bootKernel();
        $second = $this->secondUrl();
        $mine = $this->user(1);
        $theirs = $this->user($second);

        $scope = $this->scope();
        $this->assertSame(1, $scope->getScopeUrlId());
        $qb = $this->conn()->createQueryBuilder()->select('u.id')->from('user', 'u')->where('u.id IN (:ids)')
            ->setParameter('ids', [$mine, $theirs], Connection::PARAM_INT_ARRAY)
        ;
        $scope->applyToUserQuery($qb, 'u');
        $this->assertSame([$mine], $this->ids($qb, 'id'));
    }

    public function testLoginQueryKeepsLoginsOfTheUrlOrWithoutUrlOfUsersOfTheUrl(): void
    {
        self::bootKernel();
        $second = $this->secondUrl();
        $mine = $this->user(1);
        $theirs = $this->user($second);
        $own = $this->login($mine, 1);
        $legacy = $this->login($mine, null);
        $otherUrlRow = $this->login($mine, $second);
        $foreignUser = $this->login($theirs, $second);
        $foreignUserNoUrl = $this->login($theirs, null);

        $scope = $this->scope();
        $qb = $this->conn()->createQueryBuilder()->select('l.login_id')->from('track_e_login', 'l')
            ->where('l.login_id IN (:ids)')
            ->setParameter('ids', [$own, $legacy, $otherUrlRow, $foreignUser, $foreignUserNoUrl], Connection::PARAM_INT_ARRAY)
        ;
        $scope->applyToLoginQuery($qb, 'l');
        $this->assertSame([$own, $legacy], $this->ids($qb, 'login_id'));
    }

    public function testLoginConditionAloneDoesNotRestrictTheUsers(): void
    {
        self::bootKernel();
        $second = $this->secondUrl();
        $theirs = $this->user($second);
        $a = $this->login($theirs, 1);
        $b = $this->login($theirs, $second);
        $c = $this->login($theirs, null);

        $scope = $this->scope();
        $qb = $this->conn()->createQueryBuilder()->select('l.login_id')->from('track_e_login', 'l')
            ->where('l.login_id IN (:ids)')->setParameter('ids', [$a, $b, $c], Connection::PARAM_INT_ARRAY)
        ;
        $scope->applyLoginAccessUrlCondition($qb, 'l');
        $this->assertSame([$a, $c], $this->ids($qb, 'login_id'));
    }

    public function testDqlUserQueryKeepsOnlyTheUsersOfTheCurrentUrl(): void
    {
        self::bootKernel();
        $second = $this->secondUrl();
        $mine = $this->user(1);
        $theirs = $this->user($second);

        $scope = $this->scope();
        $em = static::getContainer()->get('doctrine')->getManager();
        $qb = $em->createQueryBuilder()->select('u.id')->from(User::class, 'u')
            ->where('u.id IN (:ids)')->setParameter('ids', [$mine, $theirs])
        ;
        $scope->applyToUserDql($qb, 'u');
        $ids = array_map('intval', array_column($qb->getQuery()->getArrayResult(), 'id'));
        $this->assertSame([$mine], $ids);
    }

    public function testAliasesAreValidated(): void
    {
        self::bootKernel();
        $this->secondUrl();
        $scope = $this->scope();
        $qb = $this->conn()->createQueryBuilder()->select('1')->from('user', 'u');
        $this->expectException(InvalidArgumentException::class);
        $scope->applyToUserQuery($qb, 'u; DROP');
    }
}
