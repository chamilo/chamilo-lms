<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\State\Toolbox;

use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\State\Toolbox\ToolboxAccessHelperTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * A teacher who launched a draft application in the student view keeps that student view in
 * the session. The application page must not turn into an error page for that teacher, while
 * a learner (or a teacher outside the student view) must still be refused a draft.
 */
final class ToolboxStudentViewPreviewTest extends TestCase
{
    public function testTeacherInStudentViewCanPreviewDraft(): void
    {
        self::assertTrue($this->canPreview(true, ['ROLE_CURRENT_COURSE_TEACHER'], true));
        self::assertTrue($this->canPreview(true, ['ROLE_ADMIN'], true));
        self::assertTrue($this->canPreview(true, ['ROLE_CURRENT_COURSE_SESSION_TEACHER'], true));
    }

    public function testOutsideStudentViewTheRegularRulesApply(): void
    {
        self::assertFalse($this->canPreview(false, ['ROLE_CURRENT_COURSE_TEACHER'], true));
    }

    public function testLearnerCannotPreviewDraft(): void
    {
        self::assertFalse($this->canPreview(true, [], true));
        self::assertFalse($this->canPreview(true, ['ROLE_STUDENT'], true));
    }

    public function testTeacherWithoutEditRightOnTheItemCannotPreviewDraft(): void
    {
        self::assertFalse($this->canPreview(true, ['ROLE_CURRENT_COURSE_TEACHER'], false));
    }

    /**
     * @param string[] $roles
     */
    private function canPreview(bool $studentView, array $roles, bool $canEdit): bool
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(
            static fn (string $attribute): bool => 'EDIT' === $attribute ? $canEdit : \in_array($attribute, $roles, true)
        );

        $studentViewHelper = $this->createStub(StudentViewHelper::class);
        $studentViewHelper->method('isActive')->willReturn($studentView);

        $subject = new class {
            use ToolboxAccessHelperTrait;

            public function check(Security $security, StudentViewHelper $helper, ResourceNode $node): bool
            {
                return $this->canPreviewUnpublishedToolboxInStudentView($security, $helper, $node);
            }
        };

        return $subject->check($security, $studentViewHelper, new ResourceNode());
    }
}
