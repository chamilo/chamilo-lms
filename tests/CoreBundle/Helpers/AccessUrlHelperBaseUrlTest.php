<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Helpers;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

final class AccessUrlHelperBaseUrlTest extends KernelTestCase
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
    }

    public function testTheLinksOfThePagesFollowTheRequest(): void
    {
        $request = Request::create('https://learn.example.com:8443/admin');
        self::getContainer()->get('request_stack')->push($request);
        Container::setRequest($request);
        $helper = self::getContainer()->get(AccessUrlHelper::class);

        self::assertSame('https://learn.example.com:8443/', $helper->getRequestBaseUrl());
        self::assertSame(api_get_path(WEB_PATH), $helper->getRequestBaseUrl());
        self::assertSame(api_get_path(WEB_CODE_PATH), $helper->getRequestBaseUrl().'main/');
        self::assertSame(api_get_path(WEB_PLUGIN_PATH), $helper->getRequestBaseUrl().'plugin/');
        self::assertSame(api_get_path(WEB_CSS_PATH), $helper->getRequestBaseUrl().'build/css/');
        self::assertSame(api_get_path(SYS_CODE_PATH), Container::getProjectDir().'public/main/');
        self::assertSame(api_get_path(SYS_PLUGIN_PATH), Container::getProjectDir().'public/plugin/');
    }

    /**
     * The client chooses the Host header: a link with a token for an e-mail cannot depend on it.
     */
    public function testTheLinksOfTheEmailsFollowThePortal(): void
    {
        $this->getAccessUrl()->setUrl('https://portal.example.com/');
        $this->getEntityManager()->flush();
        self::getContainer()->get('request_stack')->push(Request::create('https://attacker.example.com/'));

        self::assertSame(
            'https://portal.example.com/',
            self::getContainer()->get(AccessUrlHelper::class)->getCurrentBaseUrl()
        );
    }

    public function testWithoutARequestItIsAPath(): void
    {
        self::assertSame('/', self::getContainer()->get(AccessUrlHelper::class)->getRequestBaseUrl());
    }
}
