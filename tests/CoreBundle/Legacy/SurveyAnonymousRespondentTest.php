<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use SurveyUtil;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The reports of an anonymous survey name a respondent by a key, never by their user id.
 */
final class SurveyAnonymousRespondentTest extends KernelTestCase
{
    public function testARespondentIsOnlyFoundByTheirKey(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());

        $key = SurveyUtil::getRespondentKey(5, '1234');
        $this->assertStringStartsWith('anon_', $key);
        $this->assertStringNotContainsString('1234', $key);
        $this->assertNotSame($key, SurveyUtil::getRespondentKey(6, '1234'));

        $this->assertSame('1234', SurveyUtil::findRespondent(5, $key, ['99', '1234']));
        $this->assertSame('-1', SurveyUtil::findRespondent(5, '1234', ['99', '1234']));
    }
}
