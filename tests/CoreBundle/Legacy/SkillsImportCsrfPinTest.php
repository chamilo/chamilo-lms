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
    public function testImportAndPreviewUseRoutedPostMethods(): void
    {
        foreach (['preview', 'commit'] as $method) {
            $attributes = (new ReflectionMethod(SkillImportController::class, $method))->getAttributes(Route::class);
            self::assertCount(1, $attributes);
            self::assertSame(['POST'], $attributes[0]->newInstance()->getMethods());
        }
    }
}
