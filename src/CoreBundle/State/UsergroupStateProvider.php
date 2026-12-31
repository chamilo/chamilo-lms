<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\UsergroupVoter;
use Exception;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * @template-implements ProviderInterface<Usergroup>
 */
final class UsergroupStateProvider implements ProviderInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly UsergroupRepository $usergroupRepository,
        private readonly IllustrationRepository $illustrationRepository
    ) {}

    /**
     * @return list<Usergroup>|Usergroup
     *
     * @throws Exception
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): array|Usergroup
    {
        $operationName = $operation->getName();
        if ('get_usergroup' === $operationName) {
            $groupId = $uriVariables['id'] ?? null;

            if (!$groupId) {
                throw new Exception("Group ID is required for 'get_usergroup' operation");
            }

            $group = $this->usergroupRepository->findGroupById($groupId);

            if (!$group) {
                throw new NotFoundHttpException('Group not found.');
            }

            // A closed group is readable by its members and admins only, as
            // main/social/group_topics.php did in 1.11.x. An open one stays readable.
            if (Usergroup::GROUP_PERMISSION_CLOSED === (int) $group->getVisibility()
                && !$this->security->isGranted(UsergroupVoter::VIEW, $group)
            ) {
                throw new AccessDeniedException('You are not allowed to view this group.');
            }

            $this->setDetails([$group]);

            return $group;
        }

        if ('search_usergroups' === $operationName) {
            $searchTerm = $context['filters']['search'] ?? '';
            $groups = $this->usergroupRepository->searchGroups($searchTerm);
            $this->setDetails($groups);

            return $groups;
        }

        switch ($operationName) {
            case 'get_my_usergroups':
                // "my" groups are always the current user's. Ignore any client-supplied
                // userId so an authenticated user cannot disclose another user's group
                // memberships (IDOR).
                /** @var User|null $user */
                $user = $this->security->getUser();
                $userId = $user?->getId();
                if (!$userId) {
                    throw new Exception('User ID is required');
                }
                $groups = $this->usergroupRepository->getGroupsByUser($userId, 0);

                break;

            case 'get_newest_usergroups':
                $groups = $this->usergroupRepository->getNewestGroups();

                break;

            case 'get_popular_usergroups':
                $groups = $this->usergroupRepository->getPopularGroups();

                break;

            default:
                $groups = [];

                break;
        }

        if (\in_array($operationName, ['get_my_usergroups', 'get_newest_usergroups', 'get_popular_usergroups'])) {
            $this->setDetails($groups);
        }

        return $groups;
    }

    public function supports(Operation $operation, array $uriVariables = [], array $context = []): bool
    {
        return Usergroup::class === $operation->getClass();
    }

    /**
     * @param Usergroup[] $groups
     */
    private function setDetails(array $groups): void
    {
        $user = $this->security->getUser();
        $roles = $user instanceof User ? $this->usergroupRepository->getUserRoles((int) $user->getId()) : [];

        foreach ($groups as $group) {
            $group->setCurrentUserRole($roles[(int) $group->getId()] ?? null);
            $this->setGroupDetails($group);
        }
    }

    private function setGroupDetails(Usergroup $group): void
    {
        // The pending invitations and requests are not members yet.
        $group->setMemberCount($this->usergroupRepository->countUsersByGroup((int) $group->getId()));

        if ($this->illustrationRepository->hasIllustration($group)) {
            $picture = $this->illustrationRepository->getIllustrationUrl($group);
            $group->setPictureUrl($picture);
        }
    }
}
