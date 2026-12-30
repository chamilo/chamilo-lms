<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Repository;

use Chamilo\CoreBundle\Entity\TrackEDefault;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\ValidationToken;
use Chamilo\CoreBundle\EventListener\TemporaryLoginCodeListener;
use DateTime;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Exception;
use RuntimeException;

/**
 * @extends ServiceEntityRepository<TrackEDefault>
 */
class TrackEDefaultRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TrackEDefault::class);
    }

    /**
     * Retrieves the registration date of a user in a specific course or session.
     */
    public function getUserCourseRegistrationAt(int $courseId, int $userId, ?int $sessionId = 0): ?DateTime
    {
        $serializedPattern = \sprintf('s:2:"id";i:%d;', $userId);

        $qb = $this->createQueryBuilder('te')
            ->select('te.defaultDate')
            ->where('te.cId = :courseId')
            ->andWhere('te.defaultValueType = :valueType')
            ->andWhere('te.defaultEventType = :eventType')
            ->andWhere('te.defaultValue LIKE :serializedPattern')
            ->setParameter('courseId', $courseId)
            ->setParameter('valueType', 'user_object')
            ->setParameter('eventType', 'user_subscribed')
            ->setParameter('serializedPattern', '%'.$serializedPattern.'%')
        ;

        if ($sessionId > 0) {
            $qb->andWhere('te.sessionId = :sessionId')
                ->setParameter('sessionId', $sessionId)
            ;
        } elseif (0 === $sessionId) {
            $qb->andWhere('te.sessionId = 0');
        } else {
            $qb->andWhere('te.sessionId IS NULL');
        }

        $qb->setMaxResults(1);
        $query = $qb->getQuery();

        try {
            $result = $query->getOneOrNullResult();
            if ($result && isset($result['defaultDate'])) {
                return $result['defaultDate'] instanceof DateTime
                    ? $result['defaultDate']
                    : new DateTime($result['defaultDate']);
            }
        } catch (Exception $e) {
            throw new RuntimeException('Error fetching registration date: '.$e->getMessage());
        }

        return null;
    }

    /**
     * Registers an event when a validation token is used.
     */
    public function registerTokenUsedEvent(ValidationToken $token, ?int $userId = null): void
    {
        $event = new TrackEDefault();
        $event->setDefaultUserId($userId ?? 0);
        $event->setCId(null);
        $event->setDefaultDate(new DateTime());
        $event->setDefaultEventType('VALIDATION_TOKEN_USED');
        $event->setDefaultValueType('validation_token');
        $event->setDefaultValue(json_encode(['hash' => $token->getHash()]));
        $event->setSessionId(null);

        $this->getEntityManager()->persist($event);
        $this->getEntityManager()->flush();
    }

    /**
     * Registers a specific event such as ticket unsubscribe.
     */
    public function registerTicketUnsubscribeEvent(int $ticketId, int $userId): void
    {
        $event = new TrackEDefault();
        $event->setDefaultUserId($userId);
        $event->setCId($ticketId);
        $event->setDefaultDate(new DateTime());
        $event->setDefaultEventType('ticket_unsubscribe');
        $event->setDefaultValueType('ticket_event');
        $event->setDefaultValue(json_encode(['user_id' => $userId, 'ticket_id' => $ticketId, 'action' => 'unsubscribe']));
        $event->setSessionId(null);

        $this->getEntityManager()->persist($event);
        $this->getEntityManager()->flush();
    }

    /**
     * Records that a user logged in with a temporary password instead of their own.
     */
    public function registerTemporaryLoginCodeLogin(User $user, string $ip): void
    {
        $event = new TrackEDefault();
        $event->setDefaultUserId((int) $user->getId());
        $event->setCId(null);
        $event->setDefaultDate(new DateTime());
        $event->setDefaultEventType(TemporaryLoginCodeListener::EVENT_TYPE);
        $event->setDefaultValueType('user_id');
        $event->setDefaultValue(json_encode(['username' => $user->getUsername(), 'ip' => $ip]));
        $event->setSessionId(null);

        $this->getEntityManager()->persist($event);
        $this->getEntityManager()->flush();
    }

    /**
     * The latest logins made with a temporary password, most recent first, in the same shape as
     * the failed login attempts listed next to them (the date as stored).
     *
     * @return array<int, array{login_date: string, user_ip: string|null, username: string}>
     */
    public function findTemporaryLoginCodeLogins(int $limit = 100, bool $hideIp = false): array
    {
        /** @var TrackEDefault[] $events */
        $events = $this->createQueryBuilder('e')
            ->where('e.defaultEventType = :type')
            ->setParameter('type', TemporaryLoginCodeListener::EVENT_TYPE)
            ->orderBy('e.defaultDate', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult()
        ;

        $rows = [];
        foreach ($events as $event) {
            $value = json_decode((string) $event->getDefaultValue(), true);
            $rows[] = [
                'login_date' => $event->getDefaultDate()->format('Y-m-d H:i:s'),
                'user_ip' => $hideIp ? null : (string) ($value['ip'] ?? ''),
                'username' => (string) ($value['username'] ?? ''),
            ];
        }

        return $rows;
    }
}
