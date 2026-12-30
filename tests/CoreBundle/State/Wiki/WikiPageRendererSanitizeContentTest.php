<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\State\Wiki;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\State\Wiki\WikiPageRenderer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * sanitizeContent() delegates to the legacy Security::remove_XSS(), which reads platform settings
 * through api_get_setting() - that needs a booted container, unlike WikiPageRendererTest's plain
 * unit tests, hence the separate KernelTestCase here.
 *
 * Regression test for xss-02: "strict filtering" used to call remove_XSS(..., COURSEMANAGERLOWSECURITY),
 * a no-filtering pass-through when security.teacher_use_js is on (the default) - the opposite of what an
 * admin turning on "strict filtering" would expect. It must now use the STUDENT (actually restrictive)
 * status instead.
 */
final class WikiPageRendererSanitizeContentTest extends KernelTestCase
{
    private WikiPageRenderer $renderer;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/wiki/index.php');
        $request->setSession($session);
        Container::setRequest($request);

        $this->renderer = new WikiPageRenderer(new IdentityTranslator());
    }

    public function testStrictFilteringActuallyFiltersInlineEventHandlers(): void
    {
        $payload = '<img src=x onerror=alert(1)>';

        $strict = $this->renderer->sanitizeContent($payload, true);

        self::assertStringNotContainsString('onerror', $strict);
    }

    public function testNonStrictFilteringStillFilters(): void
    {
        $payload = '<img src=x onerror=alert(1)>';

        $nonStrict = $this->renderer->sanitizeContent($payload, false);

        self::assertStringNotContainsString('onerror', $nonStrict);
    }
}
