<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Links sent by e-mail come from the portal URL: the client chooses the Host header.
 */
final class PortalUrlLinksTest extends TestCase
{
    public function testTheAccessUrlWinsOverTheHostHeader(): void
    {
        $repository = $this->createStub(AccessUrlRepository::class);
        $repository->method('count')->willReturn(1);
        $repository->method('getFirstId')->willReturn(1);
        $repository->method('find')->willReturn((new AccessUrl())->setUrl('https://portal.example.org/'));

        $stack = new RequestStack();
        $stack->push(Request::create('https://other.example.net/sessions'));

        $this->assertSame('https://portal.example.org/', (new AccessUrlHelper($repository, $stack))->getCurrentBaseUrl());
    }
}
