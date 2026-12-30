<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Message\OutgoingMessage;
use Database;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Sets the superiors of a student.
 */
final class StudentBossAssigner
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly TranslatorInterface $translator,
        private readonly MessageHelper $messageHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    /**
     * Replaces the superiors of the student.
     *
     * @param array<int> $bossIds
     * @param bool       $notify  true to send a message to all of them, unless the list does not change
     *
     * @return int|null number of superiors assigned; null when the student does not exist or already has these ones
     */
    public function assign(int $studentId, array $bossIds, bool $notify = false): ?int
    {
        $bossIds = array_values(array_filter(array_map('intval', $bossIds)));
        if ([] === $bossIds) {
            $this->removeAll($studentId);

            return 0;
        }

        $student = $this->userRepository->find($studentId);
        $currentIds = $this->userRepository->getStudentBossIds($studentId);
        sort($bossIds);
        sort($currentIds);
        if (null === $student || $bossIds === $currentIds) {
            return null;
        }

        $this->removeAll($studentId);
        $assigned = 0;
        foreach ($bossIds as $bossId) {
            $boss = $this->userRepository->find($bossId);
            if (null === $boss) {
                continue;
            }

            $now = gmdate('Y-m-d H:i:s');
            Database::insertIfAbsent(
                'user_rel_user',
                [
                    'user_id' => $studentId,
                    'friend_user_id' => $bossId,
                    'relation_type' => UserRelUser::USER_RELATION_TYPE_BOSS,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                ['user_id', 'friend_user_id', 'relation_type']
            );
            if ($notify) {
                $this->notify($boss, $student);
            }
            ++$assigned;
        }

        return $assigned;
    }

    public function removeAll(int $studentId): void
    {
        $this->entityManager->createQueryBuilder()
            ->delete(UserRelUser::class, 'r')
            ->where('r.user = :user')
            ->andWhere('r.relationType = :relationType')
            ->setParameter('user', $studentId)
            ->setParameter('relationType', UserRelUser::USER_RELATION_TYPE_BOSS)
            ->getQuery()
            ->execute()
        ;
    }

    private function notify(User $boss, User $student): void
    {
        $locale = $boss->getLocale();
        $name = $this->nameConventionHelper->getCompleteName($student);
        // Absolute: the message is also sent by e-mail.
        $url = $this->accessUrlHelper->getCurrentBaseUrl().'reporting/learners/'.$student->getId();

        $this->messageHelper->send(new OutgoingMessage(
            (int) $boss->getId(),
            \sprintf($this->translator->trans('You have been assigned the learner %s', [], 'messages', $locale), $name),
            \sprintf(
                $this->translator->trans('You have been assigned the learner %s with url %s', [], 'messages', $locale),
                $name,
                '<a href="'.$url.'">'.$url.'</a>'
            )
        ));
    }
}
