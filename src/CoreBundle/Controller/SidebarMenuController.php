<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\SidebarMenuBuildEvent;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

/**
 * The entries that plugins add to the left sidebar menu, for the current user (see SidebarMenuBuildEvent).
 */
#[IsGranted('IS_AUTHENTICATED')]
class SidebarMenuController extends AbstractController
{
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly UserHelper $userHelper,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/sidebar-menu/plugin-items', name: 'chamilo_core_sidebar_menu_plugin_items', methods: ['GET'])]
    public function pluginItems(Request $request): JsonResponse
    {
        $user = $this->userHelper->getCurrent();

        if (null === $user) {
            throw $this->createAccessDeniedException();
        }

        // The sidebar loads this in parallel with the other requests of the page: release the session lock.
        $request->getSession()->save();

        $event = new SidebarMenuBuildEvent(['user' => $user]);

        try {
            $this->eventDispatcher->dispatch($event, Events::SIDEBAR_MENU_BUILD);
        } catch (Throwable $exception) {
            // A broken plugin must not take the sidebar down: keep what the plugins before it added.
            $this->logger->error('A plugin failed while adding entries to the sidebar menu: '.$exception->getMessage(), [
                'exception' => $exception,
            ]);
        }

        return new JsonResponse(['items' => $event->getItems()]);
    }
}
