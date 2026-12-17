<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Controller\Admin\SkillImportController;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Routing\Attribute\Route;

final class SkillsImportCsrfPinTest extends TestCase
{
    public function testTheLegacyScriptRejectsAllWritesBeforeBootstrap(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../../public/main/skills/skills_import.php');
        self::assertMatchesRegularExpression('/if \(\x27GET\x27 !== \(\$_SERVER\[\x27REQUEST_METHOD\x27\] \?\? \x27\x27\)\) \{\s*http_response_code\(405\);\s*header\(\x27Allow: GET\x27\);\s*exit;\s*\}/', $source);
        self::assertLessThan(strpos($source, 'require_once'), strpos($source, 'http_response_code(405)'));
        self::assertStringNotContainsString('save_data(', $source);
        self::assertStringNotContainsString('$_FILES', $source);
    }

    public function testImportAndPreviewUseRoutedPostMethods(): void
    {
        foreach (['preview', 'commit'] as $method) {
            $attributes = (new ReflectionMethod(SkillImportController::class, $method))->getAttributes(Route::class);
            self::assertCount(1, $attributes);
            self::assertSame(['POST'], $attributes[0]->newInstance()->getMethods());
        }
    }
}
