<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service;

use Chamilo\CoreBundle\Service\CourseReporting\CourseReportingHeaderTranslator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\PoFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * The headers come from the .po files that Chamilo ships. A production installation
 * can leave out assets/locales/, which only the build of the front-end needs.
 */
final class CourseReportingHeaderTranslatorTest extends TestCase
{
    private CourseReportingHeaderTranslator $service;

    protected function setUp(): void
    {
        $translator = new Translator('en_US');
        $translator->addLoader('po', new PoFileLoader());
        $translator->addResource('po', \dirname(__DIR__, 3).'/translations/messages.fr_FR.po', 'fr_FR');

        $this->service = new CourseReportingHeaderTranslator($translator);
    }

    public function testTranslatesIntoTheLanguageOfTheExport(): void
    {
        self::assertSame('Nom', $this->service->translate('Last name', 'fr_FR'));
        self::assertSame('Prénom', $this->service->translate('First name', 'fr-FR'));
    }

    public function testKeepsTheLabelWithoutTranslation(): void
    {
        self::assertSame('No such header', $this->service->translate('No such header', 'fr_FR'));
    }

    public function testUsesTheCurrentLanguageWhenTheLocaleIsInvalid(): void
    {
        self::assertSame('Last name', $this->service->translate('Last name', '../../fr_FR'));
    }
}
