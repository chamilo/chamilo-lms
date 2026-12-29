<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Entity\SettingsCurrent;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AuditTrailHelper;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/**
 * Writes role grants and platform setting changes to the activities audit, whichever screen or API
 * made them. Changes made without a signed in user (installer, migrations, commands) are not recorded.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class AuditTrailListener
{
    private const array ORDINARY_ROLES = ['ROLE_USER', 'ROLE_STUDENT', 'ROLE_TEACHER', 'ROLE_INVITEE'];

    /**
     * @var list<array{0: User|SettingsCurrent, 1: array<int, string>, 2: int}>
     */
    private array $pending = [];

    public function __construct(
        private readonly Security $security,
        private readonly AuditTrailHelper $auditTrail,
    ) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $actorId = $this->getActorId();
        if (null === $actorId) {
            return;
        }

        $em = $args->getObjectManager();
        $unitOfWork = $em->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $changes = $unitOfWork->getEntityChangeSet($entity);

            if ($entity instanceof User && isset($changes['roles'])) {
                $before = $this->normalizeRoles((array) $changes['roles'][0]);
                $after = $this->normalizeRoles((array) $changes['roles'][1]);
                if ($before !== $after) {
                    $this->pending[] = [$entity, $before, $actorId];
                }
            }

            if ($entity instanceof SettingsCurrent && isset($changes['selectedValue'])
                && (string) $changes['selectedValue'][0] !== (string) $changes['selectedValue'][1]
            ) {
                $this->pending[] = [$entity, [], $actorId];
            }
        }

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof User
                && [] !== array_diff($this->normalizeRoles($entity->getRoles()), self::ORDINARY_ROLES)
            ) {
                $this->pending[] = [$entity, [], $actorId];
            }

            if ($entity instanceof SettingsCurrent && $this->overridesMainValue($em, $entity)) {
                $this->pending[] = [$entity, [], $actorId];
            }
        }
    }

    public function postFlush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as [$entity, $rolesBefore, $actorId]) {
            if ($entity instanceof User) {
                $type = AuditTrailHelper::USER_ROLES_UPDATE;
                $valueType = 'user_roles';
                $value = serialize([
                    'user_id' => $entity->getId(),
                    'roles_before' => $rolesBefore,
                    'roles_after' => $this->normalizeRoles($entity->getRoles()),
                ]);
            } else {
                // The value itself is left out: settings may hold passwords and keys.
                $type = LOG_CONFIGURATION_SETTINGS_CHANGE;
                $valueType = LOG_CONFIGURATION_SETTINGS_VARIABLE;
                $value = $entity->getCategory().'.'.$entity->getVariable();
            }

            $this->auditTrail->record($type, $valueType, $value, $actorId);
        }
    }

    private function getActorId(): ?int
    {
        $token = $this->security->getToken();
        // While impersonating, the person acting is the administrator.
        if ($token instanceof SwitchUserToken) {
            $token = $token->getOriginalToken();
        }

        $user = $token?->getUser();

        return $user instanceof User ? $user->getId() : null;
    }

    /**
     * @param array<mixed> $roles
     *
     * @return list<string>
     */
    private function normalizeRoles(array $roles): array
    {
        $roles = array_values(array_unique(array_diff(array_map('strtoupper', $roles), ['ROLE_USER'])));
        sort($roles);

        return $roles;
    }

    /**
     * A first override on a secondary access URL is a new row, so it counts when it differs from the main one.
     */
    private function overridesMainValue(EntityManagerInterface $em, SettingsCurrent $setting): bool
    {
        if (1 === $setting->getUrl()->getId()) {
            return false;
        }

        $main = $em->getRepository(SettingsCurrent::class)->findOneBy([
            'variable' => $setting->getVariable(),
            'category' => $setting->getCategory(),
            'url' => 1,
        ]);

        return (string) $main?->getSelectedValue() !== (string) $setting->getSelectedValue();
    }
}
