<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Registration;

use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\CourseMembershipHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionResult;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use ChamiloSession as Session;
use Doctrine\ORM\EntityManagerInterface;
use Exercise;
use ExtraFieldValue;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * "Direct registration" links and the redirects that follow a registration. Port of the redirect handling of the
 * legacy public/main/auth/registration.php, which called header() + exit at each step: here each step returns the
 * URL instead, so the Vue form can perform the navigation.
 *
 * Session keys (kept identical to the legacy ones, other pages read them): course_redirect, exercise_redirect,
 * session_redirect, only_one_course_session_redirect, SessionIsPremium, sessionId, buy_course_redirect.
 */
class RegistrationRedirectService
{
    private const array CONTEXT_KEYS = [
        'course_redirect',
        'exercise_redirect',
        'session_redirect',
        'only_one_course_session_redirect',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settingsManager,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly UserHelper $userHelper,
        private readonly SessionRepository $sessionRepository,
        private readonly CourseMembershipHelper $courseMembershipHelper,
        private readonly SessionSubscriptionWriter $sessionSubscriptions,
        private readonly CourseSubscriptionWriter $courseSubscriptions,
        private readonly CidReqHelper $cidReqHelper,
        private readonly RequestStack $requestStack,
    ) {}

    /**
     * Direct links for an anonymous visitor: ?c=<course>&e=<exercise> and ?s=<session>&cr=<course>.
     */
    public function rememberDirectLinks(Request $request): void
    {
        $sessionRedirect = $request->query->getInt('s');
        if ($sessionRedirect > 0
            && 'true' === $this->settingsManager->getSetting('session.allow_redirect_to_session_after_inscription_about', true)
            && $this->isPubliclyListedSession($sessionRedirect)
        ) {
            Session::write('session_redirect', $sessionRedirect);
            // "cr" is the directory code of the only course to open, not a numeric id.
            $onlyOneCourse = (string) $request->query->get('cr', '');
            Session::write(
                'only_one_course_session_redirect',
                1 === preg_match('/^[A-Za-z0-9_-]{1,40}$/', $onlyOneCourse) ? $onlyOneCourse : null
            );
        }

        $courseId = $request->query->getInt('c');
        if ($courseId > 0) {
            Session::write('course_redirect', $courseId);
            Session::write('exercise_redirect', $request->query->getInt('e'));
        }
    }

    /**
     * A visitor who is already logged in has nothing to register: send him where the link pointed.
     */
    public function redirectForLoggedInVisitor(Request $request): ?string
    {
        if ($this->userHelper->isAnonymous()) {
            return null;
        }

        $courseId = $request->query->getInt('c');
        $exerciseId = $request->query->getInt('e');

        if ($courseId > 0) {
            if ($this->isOpenCourse($courseId)) {
                if ($exerciseId > 0) {
                    $this->subscribeCurrentUser($courseId);
                }

                return $this->buildDirectLinkRedirectUrl($courseId, $exerciseId);
            }

            return $this->accessUrlHelper->getRequestBaseUrl().'course/'.$courseId.'/about';
        }

        // A link followed while anonymous, then a login: honour it once.
        $courseId = (int) Session::read('course_redirect');
        if ($courseId > 0 && $this->isOpenCourse($courseId)) {
            $courseInfo = api_get_course_info_by_id($courseId);
            $this->subscribe((int) $this->userHelper->getCurrentId(), $courseId);

            $course = $this->em->find(Course::class, $courseId);

            if (!empty($courseInfo) && null !== $course && $this->courseMembershipHelper->isSubscribed($this->userHelper->getCurrentId(), $course)) {
                $url = $this->exerciseOverviewUrl($courseInfo, (int) Session::read('exercise_redirect'))
                    ?? $courseInfo['course_public_url'];
                $this->clearContext();

                return $url;
            }
        }

        return null;
    }

    /**
     * Subscribes the new account to the course/session of the direct link it came from.
     */
    public function subscribeToRememberedTargets(int $userId): void
    {
        $sessionId = (int) Session::read('session_redirect');
        // Checked again here: the value lives in the session between the link and the submission.
        if ($sessionId > 0 && !Session::read('SessionIsPremium') && $this->isPubliclyListedSession($sessionId)) {
            if (!empty(api_get_session_info($sessionId))) {
                $this->sessionSubscriptions->subscribeStudents($sessionId, [$userId], SessionEntity::READ_ONLY);
            }
        }

        $courseId = (int) Session::read('course_redirect');
        if ($courseId > 0 && $this->isOpenCourse($courseId)) {
            $this->subscribe($userId, $courseId);
        }
    }

    /**
     * Where a freshly registered (and logged in) account goes next, in the legacy order: the direct course link,
     * the premium session purchase, the session of a direct session link. Null: show the "after registration" page.
     */
    public function redirectAfterRegistration(int $userId): ?string
    {
        $url = $this->directCourseUrl();

        if (null === $url) {
            $premiumSessionId = (int) Session::read('sessionId');
            if (Session::read('SessionIsPremium') && $premiumSessionId > 0) {
                Session::erase('SessionIsPremium');
                Session::erase('sessionId');
                $url = $this->accessUrlHelper->getRequestBaseUrl().'plugin/BuyCourses/src/process.php?i='.$premiumSessionId.'&t=2';
            }
        }

        if (null === $url) {
            $url = $this->sessionUrl($userId);
        }

        $this->clearContext();

        return $url;
    }

    /**
     * The "Next" button of the after-registration page: the plugin purchase flow when one was pending.
     */
    public function consumeBuyCourseRedirect(): ?string
    {
        $redirect = Session::read('buy_course_redirect');
        if (empty($redirect)) {
            return null;
        }
        Session::erase('buy_course_redirect');

        return $this->accessUrlHelper->getRequestBaseUrl().ltrim((string) $redirect, '/');
    }

    public function buildDirectLinkRedirectUrl(int $courseId, int $exerciseId = 0): string
    {
        $courseHomeUrl = $this->accessUrlHelper->getRequestBaseUrl().'course/'.$courseId.'/home?sid=0';

        if ($exerciseId <= 0) {
            return $courseHomeUrl;
        }

        $courseInfo = api_get_course_info_by_id($courseId);
        $courseCode = $courseInfo['code'] ?? $courseInfo['course_code'] ?? $courseInfo['directory'] ?? '';
        if (empty($courseCode)) {
            return $courseHomeUrl;
        }

        return $this->accessUrlHelper->getRequestBaseUrl().'main/exercise/overview.php?'.http_build_query([
            'cid' => $courseId,
            'sid' => 0,
            'gid' => 0,
            'exerciseId' => $exerciseId,
        ]);
    }

    public function clearContext(): void
    {
        foreach (self::CONTEXT_KEYS as $key) {
            Session::erase($key);
        }
    }

    private function directCourseUrl(): ?string
    {
        $courseId = (int) Session::read('course_redirect');
        $exerciseId = (int) Session::read('exercise_redirect');
        if ($courseId <= 0) {
            return null;
        }

        Session::erase('course_redirect');
        Session::erase('exercise_redirect');

        if ($this->isOpenCourse($courseId)) {
            // Only for exercises: helps tracking, but must not gate the redirect.
            if ($exerciseId > 0) {
                $this->subscribeCurrentUser($courseId);
            }

            return $this->buildDirectLinkRedirectUrl($courseId, $exerciseId);
        }

        return $this->accessUrlHelper->getRequestBaseUrl().'course/'.$courseId.'/about';
    }

    private function subscribeCurrentUser(int $courseId): void
    {
        $this->showResult(
            $this->courseSubscriptions->subscribeCurrentUser($courseId, sessionId: (int) $this->cidReqHelper->getSessionId())
        );
    }

    private function subscribe(int $userId, int $courseId): void
    {
        $this->showResult(
            $this->courseSubscriptions->subscribe($userId, $courseId, sessionId: (int) $this->cidReqHelper->getSessionId())
        );
    }

    private function showResult(CourseSubscriptionResult $result): void
    {
        $session = $this->requestStack->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $result->addFlash($session->getFlashBag());
        }
    }

    private function sessionUrl(int $userId): ?string
    {
        $sessionId = (int) Session::read('session_redirect');
        if ($sessionId <= 0 || empty(api_get_session_info($sessionId))) {
            return null;
        }
        if (!$this->sessionRepository->isStudentInSession($sessionId, $userId)) {
            return null;
        }

        $onlyOneCourse = Session::read('only_one_course_session_redirect');
        if (!empty($onlyOneCourse)) {
            return $this->accessUrlHelper->getRequestBaseUrl().'courses/'.rawurlencode((string) $onlyOneCourse).'/index.php?id_session='.$sessionId;
        }

        return $this->accessUrlHelper->getRequestBaseUrl().'main/session/index.php?session_id='.$sessionId;
    }

    /**
     * A direct link may only enrol a new account in a session the public catalogue lists: one of the current
     * access URL, with courses, and not hidden from the catalogue. Any other session id is ignored, so a visitor
     * cannot enrol himself in a private session by guessing its number.
     */
    private function isPubliclyListedSession(int $sessionId): bool
    {
        $count = (int) $this->em->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(SessionEntity::class, 's')
            ->innerJoin(AccessUrlRelSession::class, 'rel', 'ON', 'rel.session = s')
            ->where('s.id = :id')
            ->andWhere('rel.url = :url')
            ->andWhere('s.nbrCourses > 0')
            ->setParameter('id', $sessionId)
            ->setParameter('url', $this->accessUrlHelper->getCurrentId())
            ->getQuery()
            ->getSingleScalarResult()
        ;
        if ($count < 1) {
            return false;
        }

        $hidden = (new ExtraFieldValue('session'))->get_values_by_handler_and_field_variable($sessionId, 'hide_from_catalog');

        return !(\is_array($hidden) && 1 === (int) ($hidden['value'] ?? 0));
    }

    private function isOpenCourse(int $courseId): bool
    {
        $courseInfo = api_get_course_info_by_id($courseId);

        return \in_array(
            (int) ($courseInfo['visibility'] ?? -1),
            [COURSE_VISIBILITY_OPEN_PLATFORM, COURSE_VISIBILITY_OPEN_WORLD],
            true
        );
    }

    /**
     * @param array<string, mixed> $courseInfo
     */
    private function exerciseOverviewUrl(array $courseInfo, int $exerciseId): ?string
    {
        if ($exerciseId <= 0) {
            return null;
        }

        $exercise = new Exercise((int) $courseInfo['real_id']);
        if (!$exercise->read($exerciseId)) {
            return null;
        }

        return $this->accessUrlHelper->getRequestBaseUrl().'main/exercise/overview.php?exerciseId='.$exerciseId.'&cid='.(int) $courseInfo['real_id'];
    }
}
