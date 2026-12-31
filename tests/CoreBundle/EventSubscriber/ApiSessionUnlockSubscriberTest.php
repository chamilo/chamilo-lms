<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\EventSubscriber\ApiSessionUnlockSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The course home sends its requests together, and the PHP session lock made the server answer them one after the
 * other. The read-only ones release the lock once the kernel.request listeners have written the session. A write
 * after that point is lost, so a request that writes the session must never be released.
 */
final class ApiSessionUnlockSubscriberTest extends TestCase
{
    public function testReadOnlyCourseHomeRequestReleasesTheLock(): void
    {
        $subscriber = $this->subscriber();

        $subscriber->releaseReadOnlyRequest($this->event('/api/c_tools', '_api_/c_tools{._format}_get_collection'));

        self::assertSame(1, $subscriber->closed, 'The tools list must not hold the lock while it is built and serialized.');
    }

    /**
     * Each of these writes the session after kernel.request: released, its write would be lost (a learner sent back
     * to the legal terms, the course entry forgotten, the session never kept alive, a plugin token lost).
     */
    public function testRequestsThatWriteTheSessionKeepTheLock(): void
    {
        foreach (['chamilo_core_course_check_legal_json', 'chamilo_core_course_home_json', 'session_expiration_status', 'chamilo_core_plugin_regions'] as $route) {
            self::assertNotContains($route, ApiSessionUnlockSubscriber::RELEASED_ROUTES);

            $subscriber = $this->subscriber();
            $subscriber->releaseReadOnlyRequest($this->event('/any', $route));

            self::assertSame(0, $subscriber->closed, $route.' writes the session, it must keep the lock.');
        }
    }

    public function testOnlyGetRequestsAreReleased(): void
    {
        $subscriber = $this->subscriber();

        $subscriber->releaseReadOnlyRequest($this->event('/permissions/is_allowed_to_edit', 'is_allowed_to_edit', 'POST'));

        self::assertSame(0, $subscriber->closed);
    }

    /**
     * A Symfony save() at the start of the request would make the first session read of the provider or of the
     * serializer restart the session, and wait for the lock again.
     */
    public function testReleasedApiRouteIsNotSavedEarly(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        $this->subscriber()->unlockSession($this->event('/api/courses/36', '_api_/courses/{id}{._format}_get', 'GET', $session));

        self::assertTrue($session->isStarted());
    }

    public function testOtherApiGetIsStillSaved(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        $this->subscriber()->unlockSession($this->event('/api/messages', '_api_/messages{._format}_get_collection', 'GET', $session));

        self::assertFalse($session->isStarted());
    }

    private function subscriber(): object
    {
        return new class extends ApiSessionUnlockSubscriber {
            public int $closed = 0;

            protected function closeNativeSession(): void
            {
                ++$this->closed;
            }
        };
    }

    private function event(string $path, string $route, string $method = 'GET', ?Session $session = null): RequestEvent
    {
        $request = Request::create($path, $method);
        $request->attributes->set('_route', $route);
        if (null !== $session) {
            $request->setSession($session);
        }

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
