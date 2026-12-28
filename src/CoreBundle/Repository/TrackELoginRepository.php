<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\TrackELogin;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit;
use DateTime;
use DateTimeZone;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TrackELogin>
 */
class TrackELoginRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly SessionTimeLimit $sessionTimeLimit,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {
        parent::__construct($registry, TrackELogin::class);
    }

    public function createLoginRecord(User $user, DateTime $loginDate, string $userIp): TrackELogin
    {
        $loginRecord = new TrackELogin();
        $loginRecord->setUser($user);
        $loginRecord->setLoginDate($loginDate);
        // As in 1.11.x, a connection starts with a zero duration and is extended by
        // touchLastConnection(), so it never stays open-ended (NULL) and uncounted.
        $loginRecord->setLogoutDate(clone $loginDate);
        $loginRecord->setUserIp($userIp);
        $loginRecord->setAccessUrlId($this->accessUrlHelper->getCurrent()?->getId());

        $this->getEntityManager()->persist($loginRecord);
        $this->getEntityManager()->flush();

        return $loginRecord;
    }

    public function updateLastLoginLogoutDate(int $userId, DateTime $logoutDate): void
    {
        // Connections no longer stay with a NULL logout date (see createLoginRecord()),
        // so close the latest one, as the 1.11.x online_logout() did.
        $lastLoginRecord = $this->findLastOnCurrentUrl($userId);

        if (null !== $lastLoginRecord) {
            $lastLoginRecord->setLogoutDate($logoutDate);
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Port of 1.11.x Tracking::updateUserLastLogin(): extends the user's latest connection up to
     * now, or opens a new one when the user has been inactive for longer than $inactivityLimit
     * seconds (e.g. back the next day through "remember me", which is not a new login).
     */
    public function touchLastConnection(User $user, string $userIp, int $inactivityLimit): void
    {
        $now = new DateTime('now', new DateTimeZone('UTC'));
        $lastLoginRecord = $this->findLastOnCurrentUrl((int) $user->getId());

        $lastActivity = $lastLoginRecord?->getLogoutDate() ?? $lastLoginRecord?->getLoginDate();
        if (null === $lastActivity || $lastActivity->getTimestamp() < $now->getTimestamp() - $inactivityLimit) {
            $this->createLoginRecord($user, $now, $userIp);

            return;
        }

        $lastLoginRecord->setLogoutDate($now);
        $this->getEntityManager()->flush();
    }

    /**
     * Seconds the user spent connected, summed over their connections. Like the legacy
     * Tracking::get_time_spent_on_the_platform() 'custom' filter, a connection counts when it
     * started at or after $from and ended at or before $to; either bound may be omitted.
     * Dates are compared as stored, in UTC.
     */
    public function getTotalConnectionTime(int $userId, ?DateTime $from = null, ?DateTime $to = null): int
    {
        $sql = 'SELECT COALESCE(SUM('.$this->sessionTimeLimit->sql('login_date', 'logout_date').'), 0)
                FROM track_e_login
                WHERE login_user_id = :userId';
        $params = ['userId' => $userId];
        $types = ['userId' => Types::INTEGER];

        // Connections recorded before access_url_id existed are NULL and still count.
        if ($this->accessUrlHelper->isMultiple()) {
            $sql .= ' AND (access_url_id = :urlId OR access_url_id IS NULL)';
            $params['urlId'] = (int) $this->accessUrlHelper->getCurrent()?->getId();
            $types['urlId'] = Types::INTEGER;
        }

        if (null !== $from) {
            $sql .= ' AND login_date >= :from';
            $params['from'] = $from;
            $types['from'] = Types::DATETIME_MUTABLE;
        }

        if (null !== $to) {
            $sql .= ' AND logout_date <= :to';
            $params['to'] = $to;
            $types['to'] = Types::DATETIME_MUTABLE;
        }

        return (int) $this->getEntityManager()->getConnection()->fetchOne($sql, $params, $types);
    }

    /**
     * @return string|null date and time in UTC
     */
    public function getFirstLoginDate(int $userId): ?string
    {
        return $this->getLoginDate($userId, 'MIN');
    }

    /**
     * @return string|null date and time in UTC
     */
    public function getLastLoginDate(int $userId): ?string
    {
        return $this->getLoginDate($userId, 'MAX');
    }

    private function getLoginDate(int $userId, string $function): ?string
    {
        $sql = 'SELECT '.$function.'(login_date) FROM track_e_login WHERE login_user_id = :userId';
        $parameters = ['userId' => $userId];
        // Connections recorded before access_url_id existed are NULL and still count.
        if ($this->accessUrlHelper->isMultiple()) {
            $sql .= ' AND (access_url_id = :urlId OR access_url_id IS NULL)';
            $parameters['urlId'] = (int) $this->accessUrlHelper->getCurrent()?->getId();
        }

        return $this->getEntityManager()->getConnection()->fetchOne($sql, $parameters) ?: null;
    }

    /**
     * Activity and logout on one access URL must not extend a connection opened on another one.
     */
    private function findLastOnCurrentUrl(int $userId): ?TrackELogin
    {
        return $this->findOneBy(
            ['user' => $userId, 'accessUrlId' => $this->accessUrlHelper->getCurrent()?->getId()],
            ['loginDate' => 'DESC']
        );
    }
}
