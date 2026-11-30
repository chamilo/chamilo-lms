<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Service\Admin\AdminQuestionBankManager;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The question bank shows administrators HTML written by any course teacher,
 * so no event handler may survive, however the attributes are separated.
 */
final class AdminQuestionBankManagerTest extends KernelTestCase
{
    /**
     * @dataProvider handlerPayloads
     */
    public function testEventHandlersAreRemoved(string $payload): void
    {
        $html = $this->sanitize('Question '.$payload);

        self::assertDoesNotMatchRegularExpression('/on[a-z]+\s*=/i', $html);
        self::assertStringContainsString('Question', $html);
    }

    public static function handlerPayloads(): array
    {
        return [
            'space before the handler' => ['<img src="x" onerror="alert(1)">'],
            'no space after a quoted value' => ['<img src="x"onerror="alert(1)">'],
            'single quotes, no space' => ["<a href='#'onmouseover='alert(1)'>x</a>"],
            'slash as separator' => ['<img/src="x"/onerror="alert(1)">'],
        ];
    }

    public function testRegularFormattingIsKept(): void
    {
        $html = $this->sanitize('<p><strong>Bold</strong> <span lang="fr" class="mce-translatehtml">Bonjour</span></p>');

        self::assertStringContainsString('<strong>Bold</strong>', $html);
        self::assertStringContainsString('lang="fr"', $html);
        self::assertStringContainsString('class="mce-translatehtml"', $html);
    }

    private function sanitize(string $html): string
    {
        self::bootKernel();
        // Security::remove_XSS() reads settings through the static container.
        Container::setContainer(self::getContainer());

        $manager = self::getContainer()->get(AdminQuestionBankManager::class);

        return (string) (new ReflectionMethod($manager, 'sanitizeRichText'))->invoke($manager, $html);
    }
}
