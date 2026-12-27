<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Guards a password change made through PUT /api/users/{id} (plainPassword, writable only by an admin): an admin
 * changing their OWN password must also send a valid currentPassword. Changing someone else's password is
 * unaffected.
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
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof User) {
            $this->guardPasswordChange($data);
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    private function guardPasswordChange(User $data): void
    {
        $newPassword = $data->getPlainPassword();
        if (null === $newPassword || '' === $newPassword || null === $data->getId()) {
            return;
        }

        $actor = $this->userHelper->getCurrent();
        if (null === $actor || (int) $actor->getId() !== (int) $data->getId()) {
            return;
        }

        // setPlainPassword() already cleared $data's own hash to force Doctrine's dirty
        // tracking. Validate against a throwaway clone carrying the persisted (pre-request)
        // hash instead of mutating the managed entity back and forth.
        $originalHash = (string) ($this->em->getUnitOfWork()->getOriginalEntityData($data)['password'] ?? '');
        $shadow = clone $data;
        $shadow->setPassword($originalHash);

        $currentPassword = $data->getCurrentPassword();
        $isValid = null !== $currentPassword && '' !== $currentPassword
            && $this->userRepository->isPasswordValid($shadow, $currentPassword);

        if (!$isValid) {
            throw new BadRequestHttpException('The current password is missing or incorrect.');
        }
    }
}
