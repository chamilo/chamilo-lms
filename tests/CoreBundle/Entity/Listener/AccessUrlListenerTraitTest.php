<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Entity\Listener;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Traits\AccessUrlListenerTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class AccessUrlListenerTraitTest extends TestCase
{
    public function testResolvesPortalFromCurrentEntityManagerAndRequest(): void
    {
        $listener = new class {
            use AccessUrlListenerTrait;
        };
        $first = new AccessUrl();
        $reloaded = new AccessUrl();
        $other = new AccessUrl();
        $em = $this->createMock(EntityManagerInterface::class);
        $repo = $this->createMock(EntityRepository::class);
        $repo->expects(self::once())->method('find')->with(1)->willReturn($first);
        $em->method('getRepository')->with(AccessUrl::class)->willReturn($repo);
        $next = $this->createMock(EntityManagerInterface::class);
        $nextRepo = $this->createMock(EntityRepository::class);
        $nextRepo->expects(self::exactly(2))->method('find')->willReturnCallback(
            static fn (int $id): AccessUrl => match ($id) {
                1 => $reloaded,
                2 => $other,
            }
        );
        $next->method('getRepository')->with(AccessUrl::class)->willReturn($nextRepo);
        $stack = new RequestStack();
        $request = new Request();
        $session = new Session(new MockArraySessionStorage());
        $session->set('access_url_id', 1);
        $request->setSession($session);
        $stack->push($request);

        self::assertSame($first, $listener->getAccessUrl($em, $stack));
        self::assertSame($reloaded, $listener->getAccessUrl($next, $stack));
        $session->set('access_url_id', 2);
        self::assertSame($other, $listener->getAccessUrl($next, $stack));
        $stack->pop();
        self::assertNull($listener->getAccessUrl($next, $stack));
    }
}
