<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use SocialManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @author Julio Montoya <gugli100@gmail.com>.
 */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/online')]
class OnlineController extends BaseController
{
    #[Route(path: '/', name: 'users_online', methods: ['GET'], options: ['expose' => true])]
    public function index(): Response
    {
        if (!accessToWhoIsOnline()) {
            throw $this->createAccessDeniedException();
        }

        // @todo don't use legacy code
        $users = who_is_online(0, MAX_ONLINE_USERS);
        $users = SocialManager::display_user_list($users);

        return $this->render(
            '@ChamiloCore/Online/index.html.twig',
            [
                'whoisonline' => $users,
            ]
        );
    }

    #[Route(path: '/in_course/{cidReq}', name: 'online_users_in_course', methods: ['GET', 'POST'], options: ['expose' => true])]
    public function onlineUsersInCourses(string $cidReq, CourseRepository $courseRepository): Response
    {
        $course = $this->getCourseWithOnlineList($cidReq, $courseRepository);

        // @todo don't use legacy code
        $users = who_is_online_in_this_course(
            0,
            MAX_ONLINE_USERS,
            api_get_user_id(),
            api_get_setting('time_limit_whosonline'),
            $course->getCode()
        );

        $users = SocialManager::display_user_list($users);

        return $this->render(
            '@ChamiloCore/Online/index.html.twig',
            [
                'whoisonline' => $users,
                'course_code' => $course->getCode(),
            ]
        );
    }

    #[Route(path: '/in_sessions', name: 'online_users_in_session', methods: ['GET', 'POST'], options: ['expose' => true])]
    public function onlineUsersInCoursesSession(Request $request, CourseRepository $courseRepository, int $id = 0): Response
    {
        $course = $this->getCourseWithOnlineList((string) $request->query->get('cidReq', ''), $courseRepository);

        $users = who_is_online_in_this_course(
            0,
            MAX_ONLINE_USERS,
            api_get_user_id(),
            api_get_setting('time_limit_whosonline'),
            $course->getCode()
        );

        $users = SocialManager::display_user_list($users);

        return $this->render(
            '@ChamiloCore/Online/index.html.twig',
            [
                'whoisonline' => $users,
                'course_code' => $course->getCode(),
            ]
        );
    }

    /**
     * The course of the request, when the current user can enter it and may see who is online in it.
     */
    private function getCourseWithOnlineList(string $code, CourseRepository $courseRepository): Course
    {
        $course = '' === $code ? null : $courseRepository->findOneBy(['code' => $code]);
        if (null === $course) {
            throw $this->createNotFoundException('Course not found');
        }
        $this->denyAccessUnlessGranted(CourseVoter::VIEW, $course);
        if (!accessToWhoIsOnline(true)) {
            throw $this->createAccessDeniedException();
        }

        return $course;
    }
}
