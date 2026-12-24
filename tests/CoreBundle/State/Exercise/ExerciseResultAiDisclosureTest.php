<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\State\Exercise;

use Chamilo\CoreBundle\Helpers\AiDisclosureHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Exercise\ExerciseRuntimeResultProvider;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class ExerciseResultAiDisclosureTest extends TestCase
{
    #[DataProvider('disclosureProvider')]
    public function testDisclosureRespectsResultVisibilityAndAttemptIdentity(bool $enabled, array $markers, array $visibility, bool $expected): void
    {
        // Use the real helper with a populated request cache, without accessing a database.
        $helper = new AiDisclosureHelper(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(SettingsManager::class)
        );
        (new ReflectionProperty(AiDisclosureHelper::class, 'enabledCache'))->setValue($helper, $enabled);
        (new ReflectionProperty(AiDisclosureHelper::class, 'aiAssistedCache'))->setValue($helper, $markers);

        $provider = (new ReflectionClass(ExerciseRuntimeResultProvider::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(ExerciseRuntimeResultProvider::class, 'aiDisclosureHelper'))->setValue($provider, $helper);

        self::assertSame($expected, (new ReflectionMethod($provider, 'shouldDiscloseAiCorrection'))->invoke($provider, 42, $visibility));
    }

    public static function disclosureProvider(): iterable
    {
        yield 'marked attempt and visible score' => [true, ['track_exercise:42' => true], ['showTotalScore' => true], true];

        yield 'marked attempt and visible question score' => [true, ['track_exercise:42' => true], ['showQuestionScore' => true], true];

        yield 'marked attempt and visible feedback' => [true, ['track_exercise:42' => true], ['showQuestionDetails' => true, 'showFeedback' => true], true];

        yield 'manual correction' => [true, ['track_exercise:42' => false], ['showTotalScore' => true], false];

        yield 'disclosure disabled' => [false, ['track_exercise:42' => true], ['showTotalScore' => true], false];

        yield 'hidden corrections' => [true, ['track_exercise:42' => true], [], false];

        yield 'hidden question details' => [true, ['track_exercise:42' => true], ['showFeedback' => true], false];

        yield 'another attempt or generated exercise is not this correction' => [true, ['track_exercise:42' => false, 'track_exercise:43' => true, 'exercise:42' => true], ['showTotalScore' => true], false];
    }
}
