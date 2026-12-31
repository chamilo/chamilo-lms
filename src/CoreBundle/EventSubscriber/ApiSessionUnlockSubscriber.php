<?php

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

use const PHP_SESSION_ACTIVE;

/**
 * This subscriber unlocks the session after an API call to reduce the
 * likeliness of a session lock that would slow down or block other API calls.
 * See GH#6858.
 */
class ApiSessionUnlockSubscriber implements EventSubscriberInterface
{
    /**
     * Read-only requests that the course home sends together, released once every kernel.request listener has
     * written the session (CidReqListener, CourseAccessListener and its course activity, ...).
     *
     * The PHP session is closed without telling Symfony: the rest of the request still reads the session from
     * memory, without waiting for the lock again (a Symfony save() restarts the session, and takes the lock, on
     * the next read). A write after that point is lost, so a route belongs here only when neither its controller
     * or provider nor its serialization writes the session. Not here because they write it: the legal check
     * (chamilo_core_course_check_legal_json), the course home (chamilo_core_course_home_json), the session
     * expiration (session_expiration_status), and the plugin regions (a plugin may keep a token in the session).
     */
    public const array RELEASED_ROUTES = [
        'is_allowed_to_edit',
        'course_context_roles',
        'check_session',
        'course_settings_list',
        '_api_/c_tools{._format}_get_collection',
        '_api_/courses/{id}{._format}_get',
    ];

    public static function getSubscribedEvents(): array
    {
        return [
            // We listen on KernelEvents::REQUEST
            // Priority 4 is usually after Security but before API Platform
            // starts its logic
            KernelEvents::REQUEST => [['unlockSession', 4], ['releaseReadOnlyRequest', -255]],
        ];
    }

    public function unlockSession(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        // Target only API calls
        if (!str_starts_with($request->getPathInfo(), '/api/')) {
            return;
        }

        // Released later by releaseReadOnlyRequest(): saving here would only make their next session read take
        // the lock again.
        if (\in_array($request->attributes->get('_route'), self::RELEASED_ROUTES, true)) {
            return;
        }

        // Target only GET requests (safe to read-only)
        if ($request->isMethod('GET')) {
            if ($request->hasSession() && $request->getSession()->isStarted()) {
                // This writes and closes the session file handle
                $request->getSession()->save();
            }
        }
    }

    public function releaseReadOnlyRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->isMethod('GET') || !\in_array($request->attributes->get('_route'), self::RELEASED_ROUTES, true)) {
            return;
        }

        $this->closeNativeSession();
    }

    protected function closeNativeSession(): void
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
    }
}
