<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;

/**
 * The variables of a colour theme end up in a stylesheet served to everyone.
 */
class ColorThemeApiSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    public function testVariableThatBreaksOutOfTheStylesheetIsRefused(): void
    {
        $token = $this->getUserToken([]);

        $this->createClientWithCredentials($token)->request('POST', '/api/color_themes', [
            'json' => [
                'title' => 'breakout',
                'variables' => ['--color-primary-base' => '0 0 0;} body{display:none'],
            ],
        ]);

        $this->assertResponseStatusCodeSame(400);
    }
}
