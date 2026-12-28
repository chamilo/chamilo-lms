<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\State\Wiki;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\WikiHelper;
use Chamilo\CoreBundle\State\Wiki\WikiPageFormProcessor;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Regression test for xss-02's save-path half: by default (editor.htmlpurifier_wiki off),
 * sanitizeContent() used to call remove_XSS(..., COURSEMANAGERLOWSECURITY) - a no-filtering
 * pass-through - for EVERY author, including a student with edit rights on an unlocked page.
 * The author's real role (WikiHelper::canManage(), passed in as $canManage) must now gate that
 * trusted no-filtering path, never a platform-wide setting alone.
 *
 * sanitizeContent() is private and only reaches its own constructor dependency (WikiHelper), so
 * the processor is built without its constructor and only that one dependency is wired in by
 * reflection - the real service, so the real "editor.htmlpurifier_wiki" default is exercised.
 */
final class WikiPageFormProcessorSanitizeContentTest extends KernelTestCase
{
    private function sanitize(string $content, bool $canManage): string
    {
        self::bootKernel();
        $container = self::getContainer();
        Container::setContainer($container);
        Container::setLegacyServices($container);
        $session = new Session(new MockArraySessionStorage());
        Container::setSession($session);
        $request = Request::create('/main/wiki/index.php');
        $request->setSession($session);
        Container::setRequest($request);

        $wikiHelper = $container->get(WikiHelper::class);

        $processor = (new ReflectionClass(WikiPageFormProcessor::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(WikiPageFormProcessor::class, 'wikiHelper'))->setValue($processor, $wikiHelper);

        return (new ReflectionMethod($processor, 'sanitizeContent'))->invoke($processor, $content, $canManage);
    }

    public function testAStudentAuthorIsAlwaysFilteredRegardlessOfThePlatformSetting(): void
    {
        $payload = '<img src=x onerror=alert(1)>';

        self::assertStringNotContainsString('onerror', $this->sanitize($payload, false));
    }

    public function testATeacherAuthorKeepsTheTrustedLowSecurityProfile(): void
    {
        $payload = '<img src=x onerror=alert(1)>';

        // editor.htmlpurifier_wiki is off by default: a real course manager is still allowed to
        // author trusted JS/HTML (the COURSEMANAGERLOWSECURITY pass-through), unlike a student.
        self::assertStringContainsString('onerror', $this->sanitize($payload, true));
    }
}
