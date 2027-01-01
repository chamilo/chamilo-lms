<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Display;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use UserManager;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
class UserListActionController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlScopeHelper $accessUrlScope,
    ) {}

    #[Route('/admin/user-list-action', name: 'admin_user_list_action', methods: ['POST'])]
    public function handleAction(Request $request): JsonResponse|RedirectResponse
    {
        $action = (string) $request->request->get('action');
        $token = (string) $request->request->get('_token');

        if (!$this->isCsrfTokenValid('user_list_action', $token)) {
            if (\in_array($action, ['delete_users', 'disable_users', 'enable_users'], true)) {
                return $this->json(['error' => 'Invalid CSRF token.'], Response::HTTP_FORBIDDEN);
            }
            $this->addFlash('error', 'Invalid CSRF token.');

            return $this->redirect('/admin/user-list');
        }

        if (\in_array($action, ['delete_users', 'disable_users', 'enable_users'], true)) {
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
            }
        }

        $this->em->flush();

        return $this->json(['success' => true, 'affected' => $affected]);
    }

    private function handleSingleAction(Request $request, string $action): RedirectResponse
    {
        $userId = (int) $request->request->get('user_id');
        $view = (string) $request->request->get('view', 'all');

        $currentUser = $this->getUser();
        $currentUserId = $currentUser ? $currentUser->getId() : 0;

        if ($userId <= 0 || $userId === $currentUserId) {
            $this->addFlash('error', 'Invalid action.');

            return $this->redirect('/admin/user-list');
        }

        $userRepo = $this->em->getRepository(User::class);
        $user = $userRepo->find($userId);

        if (!$user) {
            $this->addFlash('error', 'User not found.');

            return $this->redirect('/admin/user-list');
        }

        if (!$this->canManageUser($user)) {
            $this->addFlash('error', 'Access denied.');

            return $this->redirect('/admin/user-list');
        }

        switch ($action) {
            case 'delete_user':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    break;
                }

                UserManager::delete_user($userId);

                $this->addFlash('success', 'User has been removed.');

                break;

            case 'restore':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    break;
                }

                UserManager::change_active_state($userId, User::ACTIVE);

                $this->addFlash('success', 'The user has been restored.');

                break;

            case 'destroy':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    break;
                }

                UserManager::delete_user($userId, true);

                $this->addFlash('success', 'The user has been deleted permanently.');
                $view = 'deleted';

                break;

            case 'anonymize':
                if (!$this->isGranted('ROLE_ADMIN')) {
                    break;
                }

                $message = UserManager::anonymizeUserWithVerification($userId);

                Display::addFlash($message);

                break;
        }

        $redirectUrl = '/admin/user-list';
        if ('deleted' === $view) {
            $redirectUrl .= '?view=deleted';
        }

        return $this->redirect($redirectUrl);
    }

    /**
     * With several access URLs, an administrator only acts on the users they may edit, and only an
     * administrator of the main URL acts on its administrators.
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

        if (!$this->isMainUrlAdmin($actor) && $this->isMainUrlAdmin($target)) {
            return false;
        }

        return $this->accessUrlScope->canEditUser($actor, $target);
    }

    private function isMainUrlAdmin(User $user): bool
    {
        return $user->isSuperAdmin() || ($user->isAdmin() && \in_array(1, $this->getUrlIds($user), true));
    }

    /**
     * @return int[]
     */
    private function getUrlIds(User $user): array
    {
        $ids = [];
        foreach ($user->getPortals() as $portal) {
            if ($portal instanceof AccessUrlRelUser && null !== $portal->getUrl()) {
                $ids[] = (int) $portal->getUrl()->getId();
            }
        }

        return $ids;
    }
}
