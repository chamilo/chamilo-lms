<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State;

use Symfony\Bundle\SecurityBundle\Security;
use Chamilo\CoreBundle\Settings\SettingsManager;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\State\CourseCreationPolicyProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class CourseCreationPolicyProcessorTest extends TestCase
{
    public function testNothingIsSavedWhenTheCreationPolicyRefuses(): void
    {
        $persist = $this->createMock(ProcessorInterface::class);
        $persist->expects(self::never())->method('process');

        $settings = $this->createStub(SettingsManager::class);
        $settings->method('getSetting')->willReturn('true');

        $security = $this->createStub(Security::class);
        $processor = new CourseCreationPolicyProcessor($persist, new UserHelper($security), $security, $settings);

        $this->expectException(AccessDeniedHttpException::class);
        $processor->process(new Course(), new Post());
    }

    public function testAllowedCreationIsSavedWithPrivateSubmissions(): void
    {
        $course = new Course();
        $persist = $this->createMock(ProcessorInterface::class);
        $persist->expects(self::once())->method('process')->willReturn($course);

        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn(true);
        $processor = new CourseCreationPolicyProcessor(
            $persist,
            new UserHelper($security),
            $security,
            $this->createStub(SettingsManager::class),
        );

        self::assertSame($course, $processor->process($course, new Post()));
        self::assertSame(1, $course->getShowScore());
    }
}
