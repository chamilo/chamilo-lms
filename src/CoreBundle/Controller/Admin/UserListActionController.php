<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\UserAnonymizationHelper;
use Chamilo\CoreBundle\Service\User\UserAccountNotifier;
use Chamilo\CoreBundle\Service\User\UserDeleter;
use Chamilo\CoreBundle\Service\User\UserWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_QUOTES;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
class UserListActionController extends AbstractController
{
    private const string CANNOT_DELETE_MESSAGE = 'This user cannot be deleted: they are still an active member of a '
        .'course, or user deletion is disabled on this platform.';

    public function __construct(
        private readonly AccessUrlHelper $urlScopeAccessUrlHelper,
        private readonly \Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper $urlScopeChecker,
        private readonly EntityManagerInterface $em,
        private readonly UserDeleter $userDeleter,
        private readonly UserWriter $userWriter,
        private readonly UserAnonymizationHelper $userAnonymization,
        private readonly TranslatorInterface $translator,
        private readonly AccessUrlScopeHelper $accessUrlScope,
        private readonly SettingsManager $settingsManager,
        private readonly UserAccountNotifier $accountNotifier,
    ) {}

    #[Route('/admin/user-list-action', name: 'admin_user_list_action', methods: ['POST'])]
    public function handleAction(Request $request): JsonResponse
    {
        $action = (string) $request->request->get('action');

        // Enforce the same user scope when this branch is merged with the newer set_active action.
        if ('set_active' === $action) {
            $scopeActor = $this->getUser();
            $scopeUser = $this->em->find(User::class, $request->request->getInt('user_id'));
            if ($scopeActor instanceof User && null !== $scopeUser
                && $scopeActor->getId() !== $scopeUser->getId()
                && \in_array($request->request->getInt('active', -1), [User::ACTIVE, User::INACTIVE], true)
                && \in_array($scopeUser->getActive(), [User::ACTIVE, User::INACTIVE], true)
                && !$this->isInUrlScope($scopeActor, $scopeUser)
            ) {
                return $this->json(
                    ['error' => $this->translator->trans('Not allowed')],
                    Response::HTTP_FORBIDDEN
                );
            }
        }

        $bulkActions = ['delete_users', 'disable_users', 'enable_users', 'restore_users', 'destroy_users'];
        if (\in_array($action, $bulkActions, true)) {
            return $this->handleBulkAction($request, $action);
        }

        if ('set_active' === $action) {
            return $this->setActive($request);
        }

        return $this->handleSingleAction($request, $action);
    }

    /**
     * Locks or unlocks an account. The session administrators may do it too when the platform lets them.
     */
    private function setActive(Request $request): JsonResponse
    {
        $actor = $this->getUser();
        $user = $this->em->find(User::class, $request->request->getInt('user_id'));
        $active = $request->request->getInt('active', -1);
        if (!$actor instanceof User || null === $user || $actor->getId() === $user->getId()
            || !\in_array($active, [User::ACTIVE, User::INACTIVE], true)
            || !\in_array($user->getActive(), [User::ACTIVE, User::INACTIVE], true)
        ) {
            return $this->json(['error' => 'Invalid action.'], Response::HTTP_BAD_REQUEST);
        }

        $isAllowed = $this->isGranted('ROLE_ADMIN')
            || 'true' === $this->settingsManager->getSetting('session.allow_disable_user_for_session_admin', true);
        if (!$isAllowed || !$this->accessUrlScope->canManageAccount($actor, $user, true)) {
            return $this->json(
                ['error' => $this->translator->trans('Not allowed')],
                Response::HTTP_FORBIDDEN
            );
        }

        $wasActive = $user->isActive();
        $this->userWriter->setActive((int) $user->getId(), $active);
        $this->em->refresh($user);
        if (!$wasActive && $user->isActive()) {
            $this->accountNotifier->notifyApproval($user);
        }

        return $this->json(['success' => true, 'active' => $user->getActive()]);
    }

    private function handleBulkAction(Request $request, string $action): JsonResponse
    {
        if (!$this->isGranted('ROLE_ADMIN')) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $userIds = array_map('intval', $request->request->all('user_ids'));
        if (empty($userIds)) {
            return $this->json(['error' => 'No users selected.'], Response::HTTP_BAD_REQUEST);
        }

        $currentUser = $this->getUser();
        $currentUserId = $currentUser ? $currentUser->getId() : 0;

        $userRepo = $this->em->getRepository(User::class);
        $affected = 0;
        $failedIds = [];
        $deniedIds = [];

        foreach ($userIds as $userId) {
            if ($userId <= 0 || $userId === $currentUserId) {
                continue;
            }

            $user = $userRepo->find($userId);
            if (!$user) {
                continue;
            }

            if (!$this->canManageUser($userId, (int) $currentUserId)
                || !($currentUser instanceof User)
                || !$this->isInUrlScope($currentUser, $user)
            ) {
                $deniedIds[] = $userId;

                continue;
            }

            switch ($action) {
                case 'delete_users':
                    $user->setActive(User::SOFT_DELETED);
                    ++$affected;

                    break;

                case 'disable_users':
                    if (User::ACTIVE === $user->getActive()) {
                        $user->setActive(User::INACTIVE);
                        ++$affected;
                    }

                    break;

                case 'enable_users':
                    if (User::INACTIVE === $user->getActive()) {
                        $user->setActive(User::ACTIVE);
                        ++$affected;
                    }

                    break;

                case 'restore_users':
                    if (User::SOFT_DELETED === $user->getActive()) {
                        $user->setActive(User::ACTIVE);
                        ++$affected;
                    }

                    break;

                case 'destroy_users':
                    if ($this->userDeleter->delete($userId, true)) {
                        ++$affected;
                    } else {
                        $failedIds[] = $userId;
                    }

                    break;
            }
        }

        $this->em->flush();

        $response = ['success' => true, 'affected' => $affected];
        $errors = [];

        if ([] !== $failedIds) {
            $response['failedIds'] = $failedIds;
            $errors[] = \sprintf(
                '%d user(s) could not be permanently deleted: they are still an active member of a course, '
                    .'or user deletion is disabled on this platform.',
                \count($failedIds)
            );
        }

        if ([] !== $deniedIds) {
            $response['deniedIds'] = $deniedIds;
            $errors[] = \sprintf('%d user(s) were skipped: you are not allowed to manage them.', \count($deniedIds));
        }

        if ([] !== $errors) {
            $response['error'] = implode(' ', $errors);
        }

        return $this->json($response);
    }

    private function handleSingleAction(Request $request, string $action): JsonResponse
    {
        $userId = (int) $request->request->get('user_id');

        $currentUser = $this->getUser();
        $currentUserId = $currentUser ? $currentUser->getId() : 0;

        if ($userId <= 0 || $userId === $currentUserId) {
            return $this->json(['error' => 'Invalid action.'], Response::HTTP_BAD_REQUEST);
        }

        $userRepo = $this->em->getRepository(User::class);
        $user = $userRepo->find($userId);

        if (!$user) {
            return $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->canManageUser($userId, (int) $currentUserId)
            || !($currentUser instanceof User)
            || !$this->isInUrlScope($currentUser, $user)
        ) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        switch ($action) {
            case 'delete_user':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
                }

                if (!$this->userDeleter->delete($userId)) {
                    return $this->json(['error' => self::CANNOT_DELETE_MESSAGE], Response::HTTP_CONFLICT);
                }

                break;

            case 'restore':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
                }

                $this->userWriter->setActive($userId, User::ACTIVE);

                break;

            case 'destroy':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
                }

                if (!$this->userDeleter->delete($userId, true)) {
                    return $this->json(['error' => self::CANNOT_DELETE_MESSAGE], Response::HTTP_CONFLICT);
                }

                break;

            case 'anonymize':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
                }

                $name = $user->getFullNameWithUsername();
                $isDone = $this->userAnonymization->anonymize($user);
                $message = $isDone
                    ? 'User %s\'s information anonymized.'
                    : 'We could not anonymize user %s\'s information. Please try again or check the logs.';
                // The page shows the flash messages as HTML.
                $this->addFlash(
                    $isDone ? 'success' : 'error',
                    htmlspecialchars(\sprintf($this->translator->trans($message), $name), ENT_QUOTES)
                );

                break;
        }

        return $this->json(['success' => true]);
    }

    private function isInUrlScope(User $actor, User $target): bool
    {
        return !$this->urlScopeAccessUrlHelper->isMultiple() || $this->urlScopeChecker->canEditUser($actor, $target);
    }

    /**
     * Same rule as the other admin user pages: global administrator accounts are left to
     * global administrators.
     */
    private function canManageUser(int $targetId, int $currentUserId): bool
    {
        $target = $this->em->find(User::class, $targetId);
        $actor = $this->em->find(User::class, $currentUserId);

        return null !== $target && null !== $actor && $this->accessUrlScope->canManageAccount($actor, $target);
    }
}
