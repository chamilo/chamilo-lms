<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State;

use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\State\CourseCreationPolicyProcessor;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class CourseCreationPolicyProcessorTest extends TestCase
{
    public function testNothingIsSavedWhenTheCreationPolicyRefuses(): void
    {
        $persist = $this->createMock(ProcessorInterface::class);
        $persist->expects(self::never())->method('process');

        $courseHelper = $this->createMock(CourseHelper::class);
        $courseHelper->expects(self::once())
            ->method('assertCanCreateCourse')
            ->willThrowException(new RuntimeException('Not allowed'))
        ;

        $processor = new CourseCreationPolicyProcessor($persist, $courseHelper, $this->createStub(UserHelper::class));

        $this->expectException(AccessDeniedHttpException::class);
        $processor->process(new Course(), new Post());
    }

    public function testAllowedCreationIsSavedWithPrivateSubmissions(): void
    {
        $course = new Course();
        $persist = $this->createMock(ProcessorInterface::class);
        $persist->expects(self::once())->method('process')->willReturn($course);

        $processor = new CourseCreationPolicyProcessor(
            $persist,
            $this->createStub(CourseHelper::class),
            $this->createStub(UserHelper::class),
        );

        self::assertSame($course, $processor->process($course, new Post()));
        self::assertSame(1, $course->getShowScore());
    }
}
