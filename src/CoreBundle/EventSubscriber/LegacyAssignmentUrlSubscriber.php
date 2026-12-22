<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The links to the files of an assignment, and to the tool, that were saved in contents and e-mails before 3.1
 * contain the previous name of the tool: /r/student_publication/student_publications/{id}/view.
 *
 * The names are replaced right after the routing, so the access checks see the current ones.
 */
final class LegacyAssignmentUrlSubscriber implements EventSubscriberInterface
{
    private const array NAMES = [
        'student_publication' => 'assignment',
        'student_publications' => 'assignments',
        'student_publications_assignments' => 'assignments_settings',
        'student_publications_comments' => 'assignments_comments',
        'student_publications_corrections' => 'assignments_corrections',
    ];

    public static function getSubscribedEvents(): array
    {
        // After RouterListener (32), before the firewall (8)
        return [KernelEvents::REQUEST => ['onRequest', 31]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $attributes = $event->getRequest()->attributes;
        $route = (string) $attributes->get('_route');
        if (!str_starts_with($route, 'chamilo_core_resource_') && 'chamilo_core_course_redirect_tool' !== $route) {
            return;
        }

        $routeParams = (array) $attributes->get('_route_params', []);
        foreach (['tool', 'type', 'toolName'] as $attribute) {
            $name = $attributes->get($attribute);
            if (\is_string($name) && isset(self::NAMES[$name])) {
                $attributes->set($attribute, self::NAMES[$name]);
                $routeParams[$attribute] = self::NAMES[$name];
            }
        }
        $attributes->set('_route_params', $routeParams);
    }
}
