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
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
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
        private AccessUrlHelper $accessUrlHelper,
        private Security $security,
        private AccessUrlScopeHelper $accessUrlScopeHelper,
    ) {}

    public function __invoke(CreateSessionWithUsersAndCoursesInput $data): Session
    {
        $this->validator->validate($data);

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

        // Nobody may pull the courses or users of another portal into a session: a session manager is held to the
        // current access URL, an admin to what AccessUrlScopeHelper lets them manage (their own URLs; also the URLs
        // below for a global admin).
        $restrict = $this->accessUrlHelper->isMultiple();

        $relCourses = [];
        $courses = [];
        foreach ($data->getCourseIds() as $courseId) {
            if ($restrict && !$this->isAllowedForActor('access_url_rel_course', 'c_id', (int) $courseId)) {
                continue;
            }

            $course = $this->courseRepo->find($courseId);
            if (!$course) {
                continue;
            }

            $courses[$courseId] = $course;

            $relCourse = new SessionRelCourse();
            $relCourse->setSession($session);
            $relCourse->setCourse($course);
            $relCourse->setNbrUsers(0);
            $this->em->persist($relCourse);

            $relCourses[$courseId] = $relCourse;
        }

        foreach ($data->getStudentIds() as $userId) {
            if ($restrict && !$this->isAllowedForActor('access_url_rel_user', 'user_id', (int) $userId)) {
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
            if ($restrict && !$this->isAllowedForActor('access_url_rel_user', 'user_id', (int) $userId)) {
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

        return $session;
    }

    private function isAllowedForActor(string $table, string $column, int $id): bool
    {
        $actor = $this->security->getUser();
        if ($actor instanceof User && $this->security->isGranted('ROLE_ADMIN')) {
            return 'c_id' === $column
                ? $this->accessUrlScopeHelper->isCourseManaged($actor, $id)
                : $this->accessUrlScopeHelper->isUserManaged($actor, $id);
        }

        return $this->isOnCurrentUrl($table, $column, $id);
    }

    private function isOnCurrentUrl(string $table, string $column, int $id): bool
    {
        return false !== $this->em->getConnection()->fetchOne(
            "SELECT 1 FROM $table WHERE access_url_id = :urlId AND $column = :id LIMIT 1",
            ['urlId' => (int) $this->accessUrlHelper->getCurrent()?->getId(), 'id' => $id]
        );
    }
}
