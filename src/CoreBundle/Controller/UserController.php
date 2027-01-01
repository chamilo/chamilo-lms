<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UsergroupRelCourse;
use Chamilo\CoreBundle\Entity\UsergroupRelSession;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use CourseManager;
use Doctrine\ORM\EntityManagerInterface;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use UserGroupModel;

/**
 * @author Julio Montoya <gugli100@gmail.com>
 */
#[Route('/user')]
class UserController extends AbstractController
{
    #[Route(path: '/usergroup_overview', name: 'overview_class', methods: ['GET'])]
    public function overview(
        Request $request,
        EntityManagerInterface $em,
        SettingsManager $settingsManager,
        UsergroupRepository $usergroupRepository,
        AccessUrlHelper $accessUrlHelper,
    ): Response {
        $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');

        $usergroupId = $request->query->getInt('usergroup');
        $courseId = $request->query->getInt('course');

        // Resolve the target course and require access to it: the roster must not be
        // disclosed for a course the caller cannot view (cross-course IDOR).
        $course = $em->getRepository(Course::class)->find($courseId);
        if (!$course instanceof Course) {
            throw $this->createNotFoundException('Course not found');
        }
        $this->denyAccessUnlessGranted(CourseVoter::VIEW, $course);

        $session = null;
        $sessionId = $request->query->getInt('sid');
        if ($sessionId > 0) {
            $session = $em->getRepository(Session::class)->find($sessionId);
            if (!$session instanceof Session || !$session->hasCourse($course)) {
                throw $this->createNotFoundException('Session not found');
            }
        }

        if (!$this->canManageClasses($settingsManager, $course, $session)) {
            throw $this->createAccessDeniedException('You are not allowed to manage classes in this course context.');
        }

        // The class has to be available on this portal and linked to this course or session.
        $queryBuilder = $usergroupRepository->createQueryBuilder('ug')
            ->andWhere('ug.id = :usergroupId')
            ->setParameter('usergroupId', $usergroupId)
        ;
        $accessUrl = $accessUrlHelper->isMultiple() ? $accessUrlHelper->getCurrent() : null;
        if (null !== $accessUrl) {
            $queryBuilder
                ->innerJoin('ug.urls', 'urlRelation')
                ->andWhere('urlRelation.url = :accessUrlId')
                ->setParameter('accessUrlId', (int) $accessUrl->getId())
            ;
        }
        $usergroupEntity = $queryBuilder->getQuery()->getOneOrNullResult();

        $relation = null;
        if (null !== $usergroupEntity) {
            $relation = $session instanceof Session
                ? $em->getRepository(UsergroupRelSession::class)->findOneBy([
                    'usergroup' => $usergroupEntity,
                    'session' => $session,
                ])
                : $em->getRepository(UsergroupRelCourse::class)->findOneBy([
                    'usergroup' => $usergroupEntity,
                    'course' => $course,
                ]);
        }
        if (null === $relation) {
            throw $this->createNotFoundException('Class not found in this course context');
        }

        $usergroupLib = new UserGroupModel();
        $usergroup = $usergroupLib->get($usergroupId);

        if (empty($usergroup)) {
            throw $this->createNotFoundException('Class not found');
        }

        $courseLib = new CourseManager();
        $courseCode = $courseLib->get_course_code_from_course_id($courseId);
        $courseName = $courseLib->getCourseNameFromCode($courseCode);

        if (empty($courseName)) {
            throw $this->createNotFoundException('Course not found');
        }

        $data = $usergroupLib->getUsersInAndOutOfCourse($usergroupId, $courseId);

        $breadcrumb = json_encode([
            ['name' => get_lang('My courses'), 'url' => '/courses'],
            ['name' => $courseName, 'url' => '/course/'.$courseId.'/home'],
            ['name' => get_lang('Users'), 'url' => '/main/user/user.php?cid='.$courseId],
            ['name' => get_lang('Classes'), 'url' => '/main/user/class.php?cid='.$courseId],
            ['name' => $usergroup['title'], 'url' => '#'],
            ['name' => get_lang('Overview'), 'url' => ''],
        ]);

        return $this->render('@ChamiloCore/User/usergroup_overview.html.twig', [
            'legacy_breadcrumb' => $breadcrumb,
            'courseId' => $courseId,
            'courseName' => $courseName,
            'usergroupName' => $usergroup['title'],
            'usersSubscribedToCourse' => $data['usersSubscribedToCourse'],
            'usersNotSubscribedToCourse' => $data['usersNotSubscribedToCourse'],
            'error' => $data['error'],
            'warning' => $data['warning'],
        ]);
    }

    /**
     * Public profile.
     */
    #[Route(path: '/{username}', name: 'chamilo_core_user_profile', methods: ['GET'])]
    public function profile(string $username, UserRepository $userRepository, IllustrationRepository $illustrationRepository): Response
    {
        $user = $userRepository->findByUsername($username);

        if (!\is_object($user) || !$user instanceof UserInterface) {
            throw $this->createAccessDeniedException('This user does not have access to this section');
        }

        $url = $illustrationRepository->getIllustrationUrl($user);

        $sanitize = static fn (?string $v): string => '' !== ($v ?? '') ? Security::remove_XSS($v, STUDENT) : '';

        return $this->render('@ChamiloCore/User/profile.html.twig', [
            'user' => $user,
            'illustration_url' => $url,
            'competences' => $sanitize($user->getCompetences()),
            'openarea' => $sanitize($user->getOpenarea()),
            'teach' => $sanitize($user->getTeach()),
            'diplomas' => $sanitize($user->getDiplomas()),
        ]);
    }

    /**
     * Whether the current user may manage the classes of this course, or of this course in this session.
     * The rights are read on the given course and session, not on the context roles of the request.
     */
    private function canManageClasses(SettingsManager $settingsManager, Course $course, ?Session $session): bool
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            return true;
        }

        if ('false' === $settingsManager->getSetting('workflows.allow_user_course_subscription_by_course_admin', true)) {
            return false;
        }

        if ($session instanceof Session
            && 'true' === $settingsManager->getSetting('session.session_classes_tab_disable', true)
        ) {
            return false;
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return false;
        }

        if ($course->hasUserAsTeacher($user)) {
            return true;
        }

        return $session instanceof Session
            && ($session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course));
    }
}
