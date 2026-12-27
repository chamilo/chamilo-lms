<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Api;

use ApiPlatform\Validator\ValidatorInterface;
use Chamilo\CoreBundle\Dto\CreateSessionWithUsersAndCoursesInput;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\SessionManagerApiScope;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSessionDuplicator;
use Chamilo\CoreBundle\Service\Gradebook\SessionGradebookCopier;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Attribute\AsController;

#[AsController]
class CreateSessionWithUsersAndCoursesAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private ValidatorInterface $validator,
        private UserRepository $userRepo,
        private CourseRepository $courseRepo,
        private AssignmentSessionDuplicator $assignmentDuplicator,
        private SessionGradebookCopier $gradebookCopier,
        private SessionManagerApiScope $sessionManagerApiScope,
        private AccessUrlScopeHelper $accessUrlScopeHelper,
        private Security $security,
    ) {}

    public function __invoke(CreateSessionWithUsersAndCoursesInput $data): Session
    {
        $this->validator->validate($data);

        [$session, $courses, $copiedGradebooks] = $this->em->wrapInTransaction(
            fn (): array => $this->persistSession($data)
        );

        foreach ($copiedGradebooks as $courseId => $categories) {
            $this->gradebookCopier->copyCertificate($courses[$courseId], $session, $categories);
        }

        return $session;
    }

    /**
     * Persist the session and its gradebook copies atomically, before generating certificate files.
     */
    private function persistSession(CreateSessionWithUsersAndCoursesInput $data): array
    {
        // Ensure the session title is unique
        $originalTitle = $data->getTitle();
        $title = $originalTitle;
        $counter = 1;

        while (
            $this->em->getRepository(Session::class)->findOneBy(['title' => $title])
        ) {
            $title = $originalTitle.' #'.$counter++;
        }

        $session = new Session();
        $session
            ->setTitle($title)
            ->setDescription($data->getDescription() ?? '')
            ->setVisibility($data->getVisibility() ?? 1)
            ->setNbrCourses(\count($data->getCourseIds()))
            ->setNbrUsers(\count($data->getStudentIds()) + \count($data->getTutorIds()))
            ->setShowDescription($data->getShowDescription() ?? false)
            ->setDuration($data->getDuration() ?? 0)
            ->setDisplayStartDate($data->getDisplayStartDate() ?? new DateTime())
            ->setDisplayEndDate($data->getDisplayEndDate() ?? new DateTime())
            ->setAccessStartDate($data->getAccessStartDate() ?? new DateTime())
            ->setAccessEndDate($data->getAccessEndDate() ?? new DateTime())
            ->setCoachAccessStartDate($data->getCoachAccessStartDate() ?? new DateTime())
            ->setCoachAccessEndDate($data->getCoachAccessEndDate() ?? new DateTime())
            ->setValidityInDays($data->getValidityInDays() ?? 0)
        ;

        if ($data->getCategory()) {
            $category = $this->em->getRepository(SessionCategory::class)->find($data->getCategory());
            if (!$category) {
                throw new RuntimeException('Invalid category ID: '.$data->getCategory());
            }
            $session->setCategory($category);
        }

        $this->em->persist($session);

        // A session manager, or a plain ROLE_ADMIN (not ROLE_GLOBAL_ADMIN — this platform grants
        // them separately, see UserRoleOptions), may only enroll courses and users of their own
        // access URL, so that one portal cannot pull another portal's courses/users into a
        // session it creates. A ROLE_GLOBAL_ADMIN is scoped through AccessUrlScopeHelper instead,
        // which already returns every id unfiltered for an unrestricted (root-URL) admin, so this
        // never narrows that admin's existing privileges — only a subtree-scoped one is actually
        // restricted here. AccessUrlScopeHelper's own root-registration check is role-agnostic, so
        // using it for a plain ROLE_ADMIN too would wrongly treat one merely registered in the
        // root URL as unrestricted, even though that role was never meant to span URLs at all.
        $actor = $this->security->getUser();
        $isGlobalAdmin = $this->security->isGranted('ROLE_GLOBAL_ADMIN');

        $relCourses = [];
        $courses = [];
        $copiedGradebooks = [];
        foreach ($data->getCourseIds() as $courseId) {
            if ($actor instanceof User && !$this->isCourseAllowedForActor($actor, $courseId, $isGlobalAdmin)) {
                continue;
            }

            $course = $this->courseRepo->find($courseId);
            if (!$course) {
                continue;
            }

            if ($data->getCopyEvaluation()) {
                $this->assignmentDuplicator->assertAdministrativeCourseScope($course);
            }

            $courses[$courseId] = $course;

            $relCourse = new SessionRelCourse();
            $relCourse->setCourse($course);
            $session->addCourses($relCourse);
            $relCourse->setNbrUsers(0);
            $this->em->persist($relCourse);

            $relCourses[$courseId] = $relCourse;
        }

        foreach ($data->getStudentIds() as $userId) {
            if ($actor instanceof User && !$this->isUserAllowedForActor($actor, $userId, $isGlobalAdmin)) {
                continue;
            }

            $user = $this->userRepo->find($userId);
            if (!$user) {
                continue;
            }

            $rel = new SessionRelUser();
            $rel
                ->setSession($session)
                ->setUser($user)
                ->setRelationType(Session::STUDENT)
            ;

            $this->em->persist($rel);

            foreach ($courses as $courseId => $course) {
                $relCourseUser = new SessionRelCourseRelUser();
                $relCourseUser
                    ->setSession($session)
                    ->setUser($user)
                    ->setCourse($course)
                    ->setStatus(Session::STUDENT)
                    ->setVisibility(1)
                    ->setProgress(0)
                    ->setLegalAgreement(0)
                ;

                $this->em->persist($relCourseUser);

                if (isset($relCourses[$courseId])) {
                    $relCourses[$courseId]->setNbrUsers(
                        $relCourses[$courseId]->getNbrUsers() + 1
                    );
                }
            }
        }

        foreach ($data->getTutorIds() as $userId) {
            if ($actor instanceof User && !$this->isUserAllowedForActor($actor, $userId, $isGlobalAdmin)) {
                continue;
            }

            $user = $this->userRepo->find($userId);
            if (!$user) {
                continue;
            }

            $rel = new SessionRelUser();
            $rel
                ->setSession($session)
                ->setUser($user)
                ->setRelationType(Session::SESSION_ADMIN)
            ;

            $this->em->persist($rel);
        }

        $this->em->flush();

        if ($data->getCopyEvaluation()) {
            foreach ($courses as $courseId => $course) {
                $copiedGradebooks[$courseId] = $this->gradebookCopier->copy($course, $session);
            }
        }

        $this->em->flush();

        return [$session, $courses, $copiedGradebooks];
    }

    private function isCourseAllowedForActor(User $actor, int $courseId, bool $isGlobalAdmin): bool
    {
        return $isGlobalAdmin
            ? $this->accessUrlScopeHelper->isCourseManaged($actor, $courseId)
            : $this->sessionManagerApiScope->isCourseOnCurrentUrl($actor, $courseId);
    }

    private function isUserAllowedForActor(User $actor, int $userId, bool $isGlobalAdmin): bool
    {
        return $isGlobalAdmin
            ? $this->accessUrlScopeHelper->isUserManaged($actor, $userId)
            : $this->sessionManagerApiScope->isUserOnCurrentUrl($actor, $userId);
    }
}
