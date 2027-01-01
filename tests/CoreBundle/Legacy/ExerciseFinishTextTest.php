<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Exercise;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The text shown at the end of a test is filtered before it is displayed.
 */
final class ExerciseFinishTextTest extends KernelTestCase
{
    public function testActiveContentIsRemovedFromTheFinishText(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        $exercise = new Exercise(1);
        $exercise->setTextWhenFinished('<p>ft-text</p><img src="x.png" alt="f" onerror="alert(1)">');

        $text = $exercise->getFinishText(1, 1);

        $this->assertStringContainsString('ft-text', $text);
        $this->assertStringNotContainsString('onerror', $text);
    }
}
