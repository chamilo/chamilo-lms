<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\User\OwnEmailChangePolicy;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Guards ROLE_GLOBAL_ADMIN grants on User create/update: only an unrestricted global admin
 * (registered in the topmost URL of a tree — AccessUrlScopeHelper::canGrantGlobalAdminRole())
 * may add the role, to themselves or to anyone else. Every other write passes through
 * unaffected; this only blocks the specific transition of newly gaining the role.
 *
 * Also guards the account status (active): only an admin may block or unblock an account,
 * never their own, and only to ACTIVE or INACTIVE.
 *
 * Also enforces profile.changeable_options for the e-mail address: a user who is not an admin may not change their
 * own when the platform does not allow it, or when it asks for a password confirmation, which only the profile page has.
 *
 * Also guards a password change made through this generic endpoint (plainPassword, writable
 * here only by an admin, via user:admin:write): when the admin is changing their OWN password,
 * the request must also carry a valid currentPassword, matching UpdateUserPasswordAction's rule
 * for its dedicated /password endpoint. An admin changing someone else's password is unaffected.
 *
 * Access-URL scoping of *who* may edit a given user at all (including their password) is
 * enforced upstream by UserVoter::EDIT (AccessUrlScopeHelper::canEditUser()) before this
 * processor ever runs, so it is not duplicated here.
 *
 * @implements ProcessorInterface<User, User>
 */
final readonly class UserRolesProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private EntityManagerInterface $em,
        private UserHelper $userHelper,
        private AccessUrlScopeHelper $accessUrlScope,
        private AuthorizationCheckerInterface $authorizationChecker,
        private UserRepository $userRepository,
        private RateLimiterFactory $userPasswordChangeLimiter,
        private LoggerInterface $logger,
        private SettingsManager $settingsManager,
        private OwnEmailChangePolicy $ownEmailChangePolicy,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        \assert($data instanceof User);

        $hadRoleBefore = false;
        if (null !== $data->getId()) {
            // Compare against the persisted (pre-request) roles column, not the in-memory
            // entity — denormalization has already mutated it by the time this runs — so an
            // unrelated edit to an existing global admin is never blocked; only newly ADDING
            // the role is. This intentionally ignores group-inherited grants (no default group
            // carries ROLE_GLOBAL_ADMIN, and nothing in this codebase assigns users to one), so
            // it stays a simple raw-column comparison rather than re-deriving getRoles()'s full
            // persisted+temporary+group computation for a path that cannot occur today.
            $originalRoles = $this->em->getUnitOfWork()->getOriginalEntityData($data)['roles'] ?? [];
            $hadRoleBefore = \in_array('ROLE_GLOBAL_ADMIN', array_map('strtoupper', (array) $originalRoles), true);
        }

        $hasRoleNow = \in_array('ROLE_GLOBAL_ADMIN', $data->getRoles(), true);

        if ($hasRoleNow && !$hadRoleBefore) {
            // Never null in practice: every operation wired to this processor already requires an
            // authenticated user (UserVoter::EDIT on Put/Patch, ROLE_ADMIN on Post). Kept only to
            // narrow the type for the calls below.
            $actor = $this->userHelper->getCurrent()
                ?? throw new AccessDeniedHttpException('Only a global admin registered in the topmost access URL may grant the global admin role.');

            // Editing your own account hands the actor and the target the same managed entity,
            // whose roles denormalization has already mutated. Asking it whether the actor holds
            // ROLE_GLOBAL_ADMIN would answer with the role the request is trying to obtain, so the
            // payload would authorize itself. Reaching this branch already proves the persisted
            // roles lacked it ($hadRoleBefore is false), which settles the self-grant case here.
            if ((int) $actor->getId() === (int) $data->getId()) {
                throw new AccessDeniedHttpException('You cannot grant yourself the global admin role.');
            }

            if (!$this->accessUrlScope->canGrantGlobalAdminRole($actor)) {
                throw new AccessDeniedHttpException('Only a global admin registered in the topmost access URL may grant the global admin role.');
            }
        }

        $this->guardActiveChange($data);
        $this->guardEmailChange($data);
        $this->guardPasswordChange($data);

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    /**
     * UserVoter::EDIT also lets users edit their own account, so the status needs its own check:
     * otherwise any user could block their own account, or an admin lock themselves out.
     */
    private function guardActiveChange(User $data): void
    {
        $activeBefore = User::ACTIVE;
        if (null !== $data->getId()) {
            $activeBefore = (int) ($this->em->getUnitOfWork()->getOriginalEntityData($data)['active'] ?? User::ACTIVE);
        }

        if ($data->getActive() === $activeBefore) {
            return;
        }

        if (!\in_array($data->getActive(), [User::ACTIVE, User::INACTIVE], true)) {
            throw new BadRequestHttpException('The account status can only be set to 1 (active) or 0 (inactive).');
        }

        if (!$this->authorizationChecker->isGranted('ROLE_ADMIN')) {
            throw new AccessDeniedHttpException('Only an administrator may change the account status.');
        }

        $actor = $this->userHelper->getCurrent();
        if (null !== $actor && (int) $actor->getId() === (int) $data->getId()) {
            throw new AccessDeniedHttpException('You cannot change the status of your own account.');
        }
    }

    private function guardEmailChange(User $data): void
    {
        if (null === $data->getId() || $this->authorizationChecker->isGranted('ROLE_ADMIN')) {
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

        if ($this->ownEmailChangePolicy->requiresPassword($data)) {
            throw new AccessDeniedHttpException('Change your e-mail address on your profile page, which asks for your password.');
        }
    }

    /**
     * plainPassword is only writable through user:admin:write, so this only ever runs for an
     * admin. When they are changing their OWN password (object === currentUser, same rule as
     * UpdateUserPasswordAction), the generic PUT/PATCH must not bypass the current-password
     * requirement, or the rate limit, that the dedicated /password endpoint enforces for that
     * same case.
     */
    private function guardPasswordChange(User $data): void
    {
        if (null === $data->getId()) {
            return;
        }

        // setPlainPassword() always blanks $data's own hash to force Doctrine's dirty tracking,
        // even when called with null/''. A blanked hash alone does not prove plainPassword was
        // ever written (the stored hash could coincidentally already be '', e.g. a corrupted or
        // imported row), so a real change requires BOTH signals: the hash no longer matches what
        // was loaded, AND a replacement plaintext was actually supplied.
        $originalHash = (string) ($this->em->getUnitOfWork()->getOriginalEntityData($data)['password'] ?? '');
        $newPassword = $data->getPlainPassword();
        $hasNewPassword = null !== $newPassword && '' !== $newPassword;

        if (!$hasNewPassword && $data->getPassword() === $originalHash) {
            return;
        }

        if (!$hasNewPassword) {
            throw new BadRequestHttpException('A new password is required to change the password.');
        }

        $actor = $this->userHelper->getCurrent();
        if (null === $actor || (int) $actor->getId() !== (int) $data->getId()) {
            return;
        }

        // Validate against a throwaway clone carrying the persisted (pre-request) hash instead
        // of mutating the managed entity back and forth.
        $shadow = clone $data;
        $shadow->setPassword($originalHash);

        // Reserve the token up front, before the password check runs, so two concurrent
        // requests cannot both pass a "peek" and only pay for it afterwards.
        $limiter = $this->userPasswordChangeLimiter->create('user-'.(string) $data->getId());
        if (!$limiter->consume(1)->isAccepted()) {
            $this->logger->warning('Self-service password change blocked by rate limit.', ['user_id' => $data->getId()]);

            throw new TooManyRequestsHttpException(null, 'Too many attempts. Please try again later.');
        }

        $currentPassword = $data->getCurrentPassword();
        // Not persisted, but read it out of the managed entity as soon as it has been used: it
        // must not linger in memory as a plaintext property of an object that outlives this call
        // (e.g. if ever placed in a session or logged by unrelated code further down the stack).
        $data->setCurrentPassword(null);
        $isValid = null !== $currentPassword && '' !== $currentPassword
            && $this->userRepository->isPasswordValid($shadow, $currentPassword);

        if (!$isValid) {
            $this->logger->warning('Self-service password change rejected: current password incorrect.', ['user_id' => $data->getId()]);

            throw new BadRequestHttpException('The current password is missing or incorrect.');
        }

        $limiter->reset();
    }
}
