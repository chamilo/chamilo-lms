<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Prevents direct API Platform course creation from bypassing the same policy every other
 * creation path enforces: course.course_validation, workflows.allow_users_to_create_courses, the
 * per-user course limit and BuyCourses plan slots (CourseHelper::assertCanCreateCourse(), the
 * assertion CourseHelper::createCourse() itself calls for the legacy/legacy-API creation paths).
 *
 * The legacy creation path (CourseHelper::createCourse(), via registerCourse()) also always
 * subscribes the creator as the course's teacher, which is what makes the per-user course-count
 * limit above actually count their courses. This processor must do the same, or an API-created
 * course has no owner subscription at all and never counts against that caller's limit.
 *
 * @implements ProcessorInterface<Course, Course|void>
 */
final readonly class CourseCreationPolicyProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private CourseHelper $courseHelper,
        private UserHelper $userHelper,
        private Security $security,
        private SettingsManager $settingsManager,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$this->security->isGranted('ROLE_ADMIN')
            && 'true' === $this->settingsManager->getSetting('course.course_validation', true)
        ) {
            throw new AccessDeniedHttpException('Course creation requires administrator approval. Submit a course request instead.');
        }

        try {
            $this->courseHelper->assertCanCreateCourse();
        } catch (RuntimeException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }

        if ($operation instanceof Post && $data instanceof Course) {
            // Like CourseHelper::createCourse(). Left NULL, it is read as 0, which lets learners
            // read each other's assignment submissions.
            $data->setShowScore(1);

            $currentUser = $this->userHelper->getCurrent();
            if (null !== $currentUser && !$data->hasUserAsTeacher($currentUser)) {
                $data->addUserAsTeacher($currentUser);
            }
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }
}
