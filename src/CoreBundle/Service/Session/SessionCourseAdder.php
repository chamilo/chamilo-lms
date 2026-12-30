<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSessionDuplicator;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Service\Gradebook\SessionGradebookCopier;
use Doctrine\ORM\EntityManagerInterface;
use Event;

/**
 * Adds courses to a session, and the students of the session to them.
 *
 * It does not check who asks for it, nor the number of users allowed in a course: that is up to the caller.
 */
final readonly class SessionCourseAdder
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SessionRepository $sessionRepository,
        private CourseRepository $courseRepository,
        private CourseRelUserRepository $courseUserRepository,
        private SessionSubscriptionWriter $subscriptions,
        private AssignmentSessionDuplicator $assignmentDuplicator,
        private SessionGradebookCopier $gradebookCopier,
        private UserHelper $userHelper,
    ) {}

    /**
     * With $withTeachers it can clear the entity manager: load again the entities needed after it.
     *
     * @param array<int> $courseIds       those that do not exist, or that already are in the session, are not added
     * @param bool       $withGradebook   true to copy the gradebook of the courses that are added
     * @param bool       $withTeachers    true to make the teachers of all these courses their tutors in the session
     * @param bool       $withAssignments true to copy the assignments of the courses that are added
     *
     * @return bool false when there is no such session or no course is given
     */
    public function add(
        int $sessionId,
        array $courseIds,
        bool $withGradebook = false,
        bool $withTeachers = false,
        bool $withAssignments = false
    ): bool {
        $session = $this->sessionRepository->find($sessionId);
        if ([] === $courseIds || null === $session) {
            return false;
        }

        $courses = $this->courseRepository->findBy(['id' => $courseIds]);
        $studentIds = $this->sessionRepository->getStudentIds($sessionId);
        foreach ($courses as $course) {
            if (!$this->sessionRepository->hasCourse($sessionId, (int) $course->getId())) {
                $this->addCourse($session, $course, $studentIds, $withGradebook, $withAssignments);
            }
        }
        $total = $this->entityManager->getRepository(SessionRelCourse::class)->count(['session' => $sessionId]);
        $session->setNbrCourses($total);
        $this->entityManager->flush();

        if ($withTeachers) {
            // At the end: it clears the entity manager.
            foreach (array_map(static fn (Course $course): int => (int) $course->getId(), $courses) as $courseId) {
                foreach ($this->courseUserRepository->getTeacherIds($courseId) as $teacherId) {
                    $this->subscriptions->assignCourseCoach($teacherId, $courseId, $sessionId);
                }
            }
        }

        return true;
    }

    /**
     * @param list<int> $studentIds
     */
    private function addCourse(
        Session $session,
        Course $course,
        array $studentIds,
        bool $withGradebook,
        bool $withAssignments
    ): void {
        if ($withGradebook || $withAssignments) {
            $this->assignmentDuplicator->assertAdministrativeCourseScope($course);
        }

        // If a copy fails, the course is not in the session with half of its content.
        $gradebook = $this->entityManager->wrapInTransaction(
            function () use ($session, $course, $withGradebook, $withAssignments): array {
                $relation = (new SessionRelCourse())->setCourse($course);
                $session->addCourses($relation);
                $this->entityManager->persist($relation);
                $this->entityManager->flush();

                if ($withAssignments) {
                    $this->assignmentDuplicator->duplicateCourseAssignments($course, $session);
                }

                return $withGradebook ? $this->gradebookCopier->copy($course, $session) : [];
            }
        );

        $sessionId = (int) $session->getId();
        $courseId = (int) $course->getId();
        Event::addEvent(
            LOG_SESSION_ADD_COURSE,
            LOG_COURSE_ID,
            $courseId,
            null,
            $this->userHelper->getCurrentId(),
            $courseId,
            $sessionId
        );
        $this->subscriptions->addStudentsToCourse($studentIds, $courseId, $sessionId, $session->getVisibility());
        $this->gradebookCopier->copyCertificate($course, $session, $gradebook);
    }
}
