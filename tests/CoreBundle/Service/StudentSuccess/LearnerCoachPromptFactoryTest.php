<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\StudentSuccess;

use Chamilo\CoreBundle\Service\StudentSuccess\LearnerCoachPromptFactory;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class LearnerCoachPromptFactoryTest extends TestCase
{
    public function testUnknownAgeUsesYoungLearnerVariantAndLocale(): void
    {
        $result = LearnerCoachPromptFactory::build('es_ES', 'english', null, new DateTimeImmutable('2026-12-04'));
        self::assertSame('young_learner', $result['audience']);
        self::assertSame('es', $result['language']);
        self::assertStringContainsString('Spanish', $result['systemPrompt']);
        self::assertStringContainsString('Do not compare with peers', $result['systemPrompt']);
        self::assertStringContainsString('test answers', $result['systemPrompt']);
    }

    public function testAgeBoundaryAndLanguageFallback(): void
    {
        $now = new DateTimeImmutable('2026-12-04');
        $young = LearnerCoachPromptFactory::build('', 'french', new DateTimeImmutable('2010-12-05'), $now);
        $adult = LearnerCoachPromptFactory::build('', 'french', new DateTimeImmutable('2010-12-04'), $now);
        self::assertSame('young_learner', $young['audience']);
        self::assertSame('standard', $adult['audience']);
        self::assertSame('fr', $adult['language']);
        self::assertStringNotContainsString('2010-12-04', $adult['systemPrompt']);
        self::assertSame('en', LearnerCoachPromptFactory::resolveLanguage('invalid instruction', 'invalid course language'));
    }

    public function testExplicitAudienceModes(): void
    {
        $now = new DateTimeImmutable('2026-12-04');
        self::assertSame('young_learner', LearnerCoachPromptFactory::build('en', 'english', new DateTimeImmutable('1980-01-01'), $now, 'always')['audience']);
        self::assertSame('standard', LearnerCoachPromptFactory::build('en', 'english', null, $now, 'never')['audience']);
        self::assertSame('young_learner', LearnerCoachPromptFactory::build('en', 'english', new DateTimeImmutable('2030-01-01'), $now)['audience']);
    }
}
