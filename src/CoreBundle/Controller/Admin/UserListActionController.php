<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Display;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use UserManager;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
class UserListActionController extends AbstractController
{
    private const string CANNOT_DELETE_MESSAGE = 'This user cannot be deleted: they are still an active member of a '
        .'course, or user deletion is disabled on this platform.';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScope,
    ) {}

    #[Route('/admin/user-list-action', name: 'admin_user_list_action', methods: ['POST'])]
    public function handleAction(Request $request): JsonResponse
    {
        $action = (string) $request->request->get('action');

        $bulkActions = ['delete_users', 'disable_users', 'enable_users', 'restore_users', 'destroy_users'];
        if (\in_array($action, $bulkActions, true)) {
            return $this->handleBulkAction($request, $action);
        }

        return $this->handleSingleAction($request, $action);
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

        foreach ($userIds as $userId) {
            if ($userId <= 0 || $userId === $currentUserId) {
                continue;
            }

            $user = $userRepo->find($userId);
            if (!$user) {
                continue;
            }

            if (!$this->canManageUser($user)) {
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
                    if (UserManager::delete_user($userId, true)) {
                        ++$affected;
                    } else {
                        $failedIds[] = $userId;
                    }

                    break;
            }
        }

        $this->em->flush();

        $response = ['success' => true, 'affected' => $affected];

        if ([] !== $failedIds) {
            $response['failedIds'] = $failedIds;
            $response['error'] = \sprintf(
                '%d user(s) could not be permanently deleted: they are still an active member of a course, '
                    .'or user deletion is disabled on this platform.',
                \count($failedIds)
            );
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

        if (!$this->canManageUser($user)) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        switch ($action) {
            case 'delete_user':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
                }

                if (!UserManager::delete_user($userId)) {
                    return $this->json(['error' => self::CANNOT_DELETE_MESSAGE], Response::HTTP_CONFLICT);
                }

                break;

            case 'restore':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
                }

                UserManager::change_active_state($userId, User::ACTIVE);

                break;

            case 'destroy':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
                }

                if (!UserManager::delete_user($userId, true)) {
                    return $this->json(['error' => self::CANNOT_DELETE_MESSAGE], Response::HTTP_CONFLICT);
                }

                break;

            case 'anonymize':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
                }

                $message = UserManager::anonymizeUserWithVerification($userId);

                Display::addFlash($message);

                break;
        }

        return $this->json(['success' => true]);
    }

    /**
     * With several access URLs, an administrator only acts on the users they may edit.
     */
    private function canManageUser(User $target): bool
    {
        $actor = $this->getUser();
        if (!$actor instanceof User) {
            return false;
        }

        // Global administrator accounts are left to global administrators.
        if ($target->isSuperAdmin() && !$actor->isSuperAdmin()) {
            return false;
        }

        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        return $this->accessUrlScope->canEditUser($actor, $target);
    }
}
