<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\GlobalReporting;

use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * The people a learner exchanged messages with and what they wrote each other, for administrators and human resources
 * managers (message.allow_user_message_tracking).
 */
final readonly class LearnerMessageTracking
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private GlobalReportingQueryService $queryService,
        private SettingsManager $settingsManager,
        private SessionRepository $sessionRepository,
        private NameConventionHelper $nameConventionHelper,
    ) {}

    public function canTrack(GlobalReportingContext $context, int $userId): bool
    {
        return 'true' === $this->settingsManager->getSetting('message.allow_user_message_tracking', true)
            && ($context->isAdministrator || $context->isHumanResourcesManager)
            && $context->currentUserId() !== $userId
            && $this->queryService->isUserInScope($context, $userId);
    }

    /**
     * Everyone who sent a message to the learner or received one from them.
     *
     * @return array<int, array{id: int, fullName: string}>
     */
    public function getContacts(int $userId, int $sessionId = 0): array
    {
        $senders = $this->createQueryBuilder($sessionId)
            ->select('DISTINCT IDENTITY(m.sender)')
            ->andWhere('IDENTITY(rel.receiver) = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        $receivers = $this->createQueryBuilder($sessionId)
            ->select('DISTINCT IDENTITY(rel.receiver)')
            ->andWhere('IDENTITY(m.sender) = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        $ids = array_diff(array_unique(array_map('intval', array_filter([...$senders, ...$receivers]))), [$userId]);

        $contacts = array_map(
            fn (User $user): array => [
                'id' => (int) $user->getId(),
                'fullName' => $this->nameConventionHelper->getPersonName($user),
            ],
            $this->entityManager->getRepository(User::class)->findBy(['id' => $ids]),
        );
        usort($contacts, static fn (array $a, array $b): int => strnatcasecmp($a['fullName'], $b['fullName']));

        return $contacts;
    }

    /**
     * The messages between two users, newest first. The same message sent twice is listed once.
     *
     * @return array<int, array{id: int, title: string, content: string, sendDate: string, sender: string}>
     */
    public function getConversation(int $userId, int $contactId, int $sessionId = 0): array
    {
        /** @var Message[] $messages */
        $messages = $this->createQueryBuilder($sessionId)
            ->select('DISTINCT m')
            ->andWhere('(IDENTITY(m.sender) = :userId AND IDENTITY(rel.receiver) = :contactId) OR (IDENTITY(m.sender) = :contactId AND IDENTITY(rel.receiver) = :userId)')
            ->setParameter('userId', $userId)
            ->setParameter('contactId', $contactId)
            ->orderBy('m.sendDate', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->getQuery()
            ->getResult()
        ;

        $conversation = [];
        foreach ($messages as $message) {
            $sendDate = $message->getSendDate()->format('Y-m-d H:i:s');
            $conversation[sha1($message->getTitle().$message->getContent().$sendDate)] ??= [
                'id' => (int) $message->getId(),
                'title' => $message->getTitle(),
                'content' => $message->getContent(),
                'sendDate' => $sendDate,
                'sender' => $this->nameConventionHelper->getPersonName($message->getSender()),
            ];
        }

        return array_values($conversation);
    }

    /**
     * With message.filter_interactivity_messages, the report of a session only counts the messages sent while its
     * tutors had access.
     */
    private function createQueryBuilder(int $sessionId): QueryBuilder
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->from(Message::class, 'm')
            ->innerJoin(MessageRelUser::class, 'rel', 'WITH', 'rel.message = m')
        ;
        $session = $sessionId > 0 && 'true' === $this->settingsManager->getSetting('message.filter_interactivity_messages', true)
            ? $this->sessionRepository->find($sessionId)
            : null;
        if (null !== $session?->getCoachAccessStartDate()) {
            $qb->andWhere('m.sendDate >= :startDate')->setParameter('startDate', $session->getCoachAccessStartDate());
        }
        if (null !== $session?->getCoachAccessEndDate()) {
            $qb->andWhere('m.sendDate <= :endDate')->setParameter('endDate', $session->getCoachAccessEndDate());
        }

        return $qb;
    }
}
