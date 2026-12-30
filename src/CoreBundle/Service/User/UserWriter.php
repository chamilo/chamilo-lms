<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\UserCreatedEvent;
use Chamilo\CoreBundle\Event\UserUpdatedEvent;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use ExtraFieldValue;
use LogicException;
use RedirectionPlugin;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates and edits the accounts of the platform.
 *
 * It does not check who asks for it: that is up to the caller.
 */
final class UserWriter
{
    private const string LAST_RESORT_LOCALE = 'en_US';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
        private readonly LanguageRepository $languageRepository,
        private readonly UserAccountNotifier $notifier,
        private readonly TemporaryPasswordPolicy $temporaryPasswordPolicy,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * Creates the account and registers it in the current URL.
     *
     * @throws UserRefusedException when the platform does not accept the account
     */
    public function create(NewUser $data): User
    {
        $creatorId = $data->creatorId ?: $this->userHelper->getCurrentId();
        if (0 === $creatorId) {
            throw $this->refuse('A user creator is required');
        }

        // Nobody gets more than a course role by registering himself (CWE-915).
        $isAllowedStatus = !$this->userHelper->isAnonymous() || \in_array($data->status, [STUDENT, COURSEMANAGER], true);
        $status = $isAllowedStatus ? $data->status : STUDENT;
        $isAdmin = $isAllowedStatus && $data->isAdmin;

        if (!$this->userRepository->isUsernameAvailable($data->username)) {
            throw $this->refuse('This login is already taken !');
        }
        $this->eventDispatcher->dispatch(new UserCreatedEvent([], AbstractEvent::TYPE_PRE), Events::USER_CREATED);

        $url = $this->getCurrentUrl();
        $this->checkHostingLimits($url, $status);

        $authSources = $data->authSources ?: [UserAuthSource::PLATFORM];
        $hasPlatformPassword = \in_array(UserAuthSource::PLATFORM, $authSources, true);
        if ('' === $data->password && $hasPlatformPassword) {
            throw new UserRefusedException($this->translator->trans('Required field').': '.$this->translator->trans('Password'));
        }

        $user = $this->userRepository->createUser()
            ->setLastname($data->lastname)
            ->setFirstname($data->firstname)
            ->setUsername($data->username)
            ->setStatus($status)
            // The other sources check their own password: this one is only there to not be guessed.
            ->setPlainPassword('' === $data->password ? bin2hex(random_bytes(32)) : $data->password)
            ->setEmail($data->email)
            ->setOfficialCode($data->officialCode)
            ->setCreatorId($creatorId)
            ->setPhone($data->phone)
            ->setAddress($data->address)
            ->setLocale($this->resolveLocale($data->locale))
            ->setHrDeptId($data->hrDeptId)
            ->setActive($data->active)
            ->setTimezone(DateTimeHelper::resolveTimezone())
            ->setExpirationDate(DateTimeHelper::localToUtc($data->expirationDate))
            ->setCurrentUrl($url)
        ;
        foreach ($authSources as $authSource) {
            $user->addAuthSourceByAuthentication($authSource, $url);
        }
        $user->setRoleFromStatus($status);
        if ($isAdmin) {
            $user->addUserAsAdmin();
        }
        if (null !== $data->dateOfBirth) {
            $user->setDateOfBirth($data->dateOfBirth);
        }
        if ($data->isTemporary && $hasPlatformPassword) {
            $this->temporaryPasswordPolicy->issue($user);
        }
        $this->userRepository->updateUser($user);

        $userId = (int) $user->getId();
        $this->saveNewExtraFields($userId, $data->extraFields);
        if ('' !== $data->redirectUrl
            && 'true' === $this->settingsManager->getSetting('workflows.plugin_redirection_enabled', true)
        ) {
            RedirectionPlugin::insert($userId, $data->redirectUrl);
        }

        if ('' !== $data->email && $data->sendMail) {
            $this->notifier->notifyCreation($user, $data->password, $creatorId, $data->mailTemplates);
            if ($data->notifyAdmins) {
                $this->notifier->notifyAdministrators($user, $data->extraFields);
            }
        }

        $this->eventDispatcher->dispatch(
            new UserCreatedEvent(['return' => $user, 'originalPassword' => $data->password], AbstractEvent::TYPE_POST),
            Events::USER_CREATED
        );
        Event::addEvent(LOG_USER_CREATE, LOG_USER_ID, $userId, null, $creatorId);

        return $user;
    }

    /**
     * @throws UserRefusedException when somebody else has the username
     */
    public function update(User $user, UserChanges $changes): void
    {
        $this->eventDispatcher->dispatch(new UserUpdatedEvent([], AbstractEvent::TYPE_PRE), Events::USER_UPDATED);

        if ($changes->username !== $user->getUsername() && !$this->userRepository->isUsernameAvailable($changes->username)) {
            throw $this->refuse('This login is already in use');
        }

        $hasNewState = User::SOFT_DELETED !== $changes->active && $user->isActive() !== (User::ACTIVE === $changes->active);
        $user
            ->removeRole(User::getRoleFromStatus($user->getStatus()))
            ->setLastname($changes->lastname)
            ->setFirstname($changes->firstname)
            ->setUsername($changes->username)
            ->setStatus($changes->status)
            ->setLocale($this->resolveLocale($changes->locale))
            ->setEmail($changes->email)
            ->setOfficialCode($changes->officialCode)
            ->setPhone($changes->phone)
            ->setAddress($changes->address)
            ->setExpirationDate(DateTimeHelper::localToUtc($changes->expirationDate))
            ->setActive($changes->active)
            ->setHrDeptId($changes->hrDeptId)
        ;
        $user->setRoleFromStatus($changes->status);
        if (null !== $changes->authSources) {
            $this->replaceAuthSources($user, $changes->authSources);
        }
        if (null !== $changes->password) {
            $user->setPlainPassword($changes->password);
            if ($changes->isTemporary) {
                $this->temporaryPasswordPolicy->issue($user);
            }
        }
        $this->userRepository->updateUser($user);

        $userId = (int) $user->getId();
        Event::addEvent(LOG_USER_UPDATE, LOG_USER_ID, $userId);
        if ($hasNewState) {
            Event::addEvent(User::ACTIVE === $changes->active ? LOG_USER_ENABLE : LOG_USER_DISABLE, LOG_USER_ID, $userId);
        }
        foreach ($changes->extraFields as $variable => $value) {
            $this->saveExtraField($userId, $variable, $value);
        }

        if ('' !== $changes->email && $changes->sendMail) {
            $this->notifier->notifyUpdate($user, (string) $changes->password, $changes->senderId, $changes->mailTemplates);
        }
        $this->eventDispatcher->dispatch(new UserUpdatedEvent(['user' => $user], AbstractEvent::TYPE_POST), Events::USER_UPDATED);
    }

    /**
     * @param int $active User::ACTIVE, INACTIVE or SOFT_DELETED
     */
    public function setActive(int $userId, int $active): void
    {
        $this->entityManager->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.confirmationToken', 'NULL')
            ->where('u.id = :user')
            ->setParameter('user', $userId)
            ->andWhere("u.confirmationToken LIKE 'emailconfirm%'")
            ->getQuery()
            ->execute()
        ;
        $this->entityManager->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.active', ':active')
            ->where('u.id = :user')
            ->setParameter('active', $active)
            ->setParameter('user', $userId)
            ->getQuery()
            ->execute()
        ;
        Event::addEvent(User::ACTIVE === $active ? LOG_USER_ENABLE : LOG_USER_DISABLE, LOG_USER_ID, $userId);
    }

    /**
     * Gives another language to all the users who have this one.
     */
    public function replaceLocale(string $from, string $to): void
    {
        if ('' === $from || '' === $to || $from === $to) {
            return;
        }

        $this->entityManager->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.locale', ':to')
            ->where('u.locale = :from')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * @return bool false when the value was not saved, for instance when there is no such field
     */
    public function saveExtraField(int $userId, string $variable, mixed $value): bool
    {
        return false !== (new ExtraFieldValue('user'))->save([
            'item_id' => $userId,
            'variable' => $variable,
            'field_value' => $value,
        ]);
    }

    private function refuse(string $message): UserRefusedException
    {
        return new UserRefusedException($this->translator->trans($message));
    }

    private function getCurrentUrl(): AccessUrl
    {
        return $this->accessUrlHelper->getCurrent() ?? throw new LogicException('The platform has no access URL.');
    }

    /**
     * @throws UserRefusedException when the URL already has the users, or the teachers, that its hosting allows
     */
    private function checkHostingLimits(AccessUrl $url, int $status): void
    {
        $urlId = (int) $url->getId();
        $maxUsers = (int) get_hosting_limit($urlId, 'users');
        if ($maxUsers > 0 && $this->countUsers($url) >= $maxUsers) {
            api_warn_hosting_contact('users');

            throw $this->refuse('Sorry, this installation has a users limit, which has now been reached. To increase the number of users allowed on this Chamilo installation, please contact your hosting provider or, if available, upgrade to a superior hosting plan.');
        }

        $maxTeachers = COURSEMANAGER === $status ? (int) get_hosting_limit($urlId, 'teachers') : 0;
        if ($maxTeachers > 0 && $this->countUsers($url, COURSEMANAGER) >= $maxTeachers) {
            api_warn_hosting_contact('hosting_limit_teachers');

            throw $this->refuse('Sorry, this installation has a teachers limit, which has now been reached. To increase the number of teachers allowed on this Chamilo installation, please contact your hosting provider or, if available, upgrade to a superior hosting plan.');
        }
    }

    private function countUsers(AccessUrl $url, ?int $status = null): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(u.id)')
            ->from(User::class, 'u')
        ;
        if ($this->accessUrlHelper->isMultiple()) {
            $qb->innerJoin(AccessUrlRelUser::class, 'a', 'WITH', 'a.user = u AND a.url = :url')->setParameter('url', (int) $url->getId());
        }
        if (null !== $status) {
            $qb->andWhere('u.status = :status')->setParameter('status', $status);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    private function resolveLocale(string $locale): string
    {
        foreach ([$locale, (string) $this->languageRepository->getPlatformDefaultIso()] as $candidate) {
            if ('' !== $candidate
                && $this->languageRepository->count(['isocode' => $candidate, 'available' => true]) > 0
            ) {
                return $candidate;
            }
        }

        return self::LAST_RESORT_LOCALE;
    }

    /**
     * Those of the other URLs stay.
     *
     * @param array<int, string> $authSources
     */
    private function replaceAuthSources(User $user, array $authSources): void
    {
        $url = $this->getCurrentUrl();
        foreach ($user->getAuthSourcesByUrl($url) as $current) {
            if (!\in_array($current->getAuthentication(), $authSources, true)) {
                $user->removeAuthSource($current);
            }
        }
        foreach ($authSources as $authSource) {
            $user->addAuthSourceByAuthentication($authSource, $url);
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private function saveNewExtraFields(int $userId, array $values): void
    {
        if ([] !== $values) {
            // The fields that the user does not see are saved too.
            (new ExtraFieldValue('user'))->saveFieldValues(['item_id' => $userId] + $values, true, false, [], [], true);
        } else {
            foreach (['mail_notify_invitation', 'mail_notify_message', 'mail_notify_group_message'] as $variable) {
                $this->saveExtraField($userId, $variable, '1');
            }
        }
        $this->saveExtraField($userId, 'already_logged_in', 'false');
    }
}
