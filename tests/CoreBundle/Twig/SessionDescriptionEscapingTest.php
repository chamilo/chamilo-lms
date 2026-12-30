<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Twig;

use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Security;
use Twig\Environment;

/**
 * legacy-admin-01: a session description created through
 * POST /api/advanced/create-session-with-courses-and-users is stored exactly as sent by the
 * caller (a session admin), with no sanitization. The legacy session overview page
 * (resume_session.html.twig) used to print it with Twig's |raw filter alone, so a crafted
 * description ran script in the browser of any platform admin who opened that session.
 *
 * The fix sanitizes on output, at the render sinks, instead of trusting the stored value:
 * resume_session.html.twig now chains the "remove_xss" filter (Security::remove_XSS, the same
 * HTMLPurifier-based sanitizer the session EDIT path already applies on save) before |raw.
 * This pins that the exact expression used there strips script while keeping safe formatting.
 */
final class SessionDescriptionEscapingTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testSessionOverviewDescriptionExpressionStripsScriptButKeepsSafeMarkup(): void
    {
        Container::setContainer(self::getContainer());

        $session = new Session();
        $session->setDescription('<p>Welcome to the session</p><script>alert(document.cookie)</script><img src=x onerror=alert(1)>');

        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        // Same expression as public/main/template/default/session/resume_session.html.twig.
        $html = $twig->createTemplate(
            '{% if session.description %}{{ session.description|remove_xss|raw }}{% endif %}'
        )->render(['session' => $session]);

        $this->assertStringContainsString('<p>Welcome to the session</p>', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('alert(document.cookie)', $html);
        $this->assertStringNotContainsString('onerror', $html);
    }

    public function testSessionIndexDescriptionIsSanitizedBeforeBeingEchoed(): void
    {
        Container::setContainer(self::getContainer());

        $session = new Session();
        $session->setDescription('<p>Safe text</p><script>alert(1)</script>');

        // Same call as public/main/session/index.php when showing the session description.
        $html = Security::remove_XSS($session->getDescription());

        $this->assertStringContainsString('<p>Safe text</p>', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('alert(1)', $html);
    }
}
