<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Guards the writes made through POST /api/users and PUT /api/users/{id}:
 * - an admin changing their OWN password must also send a valid currentPassword;
 * - ROLE_GLOBAL_ADMIN can only be granted to another user, by a global admin of the topmost access URL.
 *
 * @implements ProcessorInterface<User, User|void>
 */
final readonly class UserPasswordGuardProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private EntityManagerInterface $em,
        private UserHelper $userHelper,
        private UserRepository $userRepository,
        private SettingsManager $settingsManager,
        private Security $security,
        private AccessUrlScopeHelper $accessUrlScope,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof User) {
            $this->guardGlobalAdminRole($data);
            $this->guardEmailChange($data);
            $this->guardPasswordChange($data);
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    private function guardGlobalAdminRole(User $data): void
    {
        // Compare with the persisted roles: the entity already carries the requested ones.
        $originalRoles = null === $data->getId()
            ? []
            : (array) ($this->em->getUnitOfWork()->getOriginalEntityData($data)['roles'] ?? []);

        if (\in_array('ROLE_GLOBAL_ADMIN', array_map('strtoupper', $originalRoles), true)
            || !\in_array('ROLE_GLOBAL_ADMIN', $data->getRoles(), true)
        ) {
            return;
        }

        // On their own account the actor is the entity being written, so it cannot vouch for itself.
        $actor = $this->userHelper->getCurrent();
        if (null === $actor || (int) $actor->getId() === (int) $data->getId()
            || !$this->accessUrlScope->canGrantGlobalAdminRole($actor)
        ) {
            throw new AccessDeniedHttpException('You are not allowed to grant the global admin role.');
        }
    }

    /**
     * Applies profile.changeable_options to the e-mail address of a user who is not an administrator.
     */
    private function guardEmailChange(User $data): void
    {
        if (null === $data->getId() || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $emailBefore = (string) ($this->em->getUnitOfWork()->getOriginalEntityData($data)['email'] ?? '');
        if ($data->getEmail() === $emailBefore) {
            return;
        }

        $options = $this->settingsManager->getSetting('profile.changeable_options', true);
        if (!\is_array($options)) {
            $options = explode(',', (string) $options);
        }

        if (!\in_array('email', array_map('trim', $options), true)) {
            throw new AccessDeniedHttpException('You are not allowed to change your e-mail address.');
        }
    }

    private function guardPasswordChange(User $data): void
    {
        // Read the transient value once, so that the plain text does not linger on the entity.
        $currentPassword = $data->getCurrentPassword();
        $data->setCurrentPassword(null);

        if (null === $data->getId()) {
            return;
        }

        // Detect the change from the hash: setPlainPassword() blanks it even for an empty string.
        $originalHash = (string) ($this->em->getUnitOfWork()->getOriginalEntityData($data)['password'] ?? '');
        $hasNewPassword = '' !== (string) $data->getPlainPassword();
        if (!$hasNewPassword && $originalHash === (string) $data->getPassword()) {
            return;
        }

        if (!$hasNewPassword) {
            $data->setPassword($originalHash);

            return;
        }

        $actor = $this->userHelper->getCurrent();
        if (null === $actor || (int) $actor->getId() !== (int) $data->getId()) {
            return;
        }

        // Validate against a throwaway clone carrying the persisted hash instead of mutating the managed entity.
        $shadow = clone $data;
        $shadow->setPassword($originalHash);

        $isValid = null !== $currentPassword && '' !== $currentPassword
            && $this->userRepository->isPasswordValid($shadow, $currentPassword);

        if (!$isValid) {
            throw new BadRequestHttpException('The current password is missing or incorrect.');
        }
    }
}
