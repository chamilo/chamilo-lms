<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Controller\BaseController;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseCategory;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\GradebookCertificateRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Service\Security\TemporaryLoginCodeService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Repository\CCourseDescriptionRepository;
use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Security;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const COURSEMANAGER;
use const PATHINFO_FILENAME;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
#[Route('/admin/sessionadmin')]
class SessionAdminController extends BaseController
{
    public function __construct(
        private readonly CourseRepository $courseRepository,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly CCourseDescriptionRepository $courseDescriptionRepository,
        private readonly IllustrationRepository $illustrationRepository
    ) {}

    #[Route('/courses', name: 'chamilo_core_admin_sessionadmin_courses', methods: ['GET'])]
    public function listCourses(): JsonResponse
    {
        $url = $this->accessUrlHelper->getCurrent();
        $courses = $this->courseRepository->getCoursesByAccessUrl($url);

        $filterForCards = '';

        $data = array_map(function (Course $course) use ($filterForCards) {
            $illustrationUrl = $this->illustrationRepository->getIllustrationUrl(
                $course,
                $filterForCards,
                512
            );

            return [
                'id' => $course->getId(),
                'title' => $course->getTitle(),
                'code' => $course->getCode(),
                'description' => $course->getDescription(),
                'visibility' => $course->getVisibility(),
                'illustrationUrl' => $this->normalizePath($illustrationUrl),
                'categories' => array_map(
                    fn (CourseCategory $category): array => [
                        'id' => $category->getId(),
                        'title' => $category->getTitle(),
                        'ancestors' => $this->getCategoryAncestors($category),
                    ],
                    $course->getCategories()->toArray()
                ),
            ];
        }, $courses);

        return $this->json($data);
    }

    /**
     * Parents of the category, from the root down, so that filtering the dashboard by a
     * category also keeps the courses of all its sub-categories.
     *
     * @return array<int, array{id: int, title: string}>
     */
    private function getCategoryAncestors(CourseCategory $category): array
    {
        $ancestors = [];
        $seen = [$category->getId() => true];
        $parent = $category->getParent();

        // The visited list stops on a parent loop left by bad data.
        while (null !== $parent && !isset($seen[$parent->getId()])) {
            $seen[$parent->getId()] = true;
            array_unshift($ancestors, ['id' => $parent->getId(), 'title' => $parent->getTitle()]);
            $parent = $parent->getParent();
        }

        return $ancestors;
    }

    private function normalizePath(?string $path): string
    {
        if (!\is_string($path) || '' === $path) {
            return '/img/session_default.svg';
        }
        $p = trim($path);
        if (str_starts_with($p, 'http://') || str_starts_with($p, 'https://') || str_starts_with($p, '/')) {
            return $p;
        }

        return '/'.ltrim($p, '/');
    }

    #[Route('/courses/completed', name: 'chamilo_core_admin_sessionadmin_courses_completed', methods: ['GET'])]
    public function listCompleted(
        Request $request,
        GradebookCertificateRepository $repo,
        AccessUrlHelper $accessUrlHelper,
    ): JsonResponse {
        // Extract and validate pagination parameters from the query
        $offset = max(0, (int) $request->query->get('offset', '0'));
        $limit = max(1, (int) $request->query->get('limit', '50'));

        // Determine current access URL context
        $url = $accessUrlHelper->getCurrent();

        // Retrieve certificates with associated session and course context
        $certs = $repo->findCertificatesWithContext($url->getId(), $offset, $limit);

        $user = $this->userHelper->getCurrent();

        $allowPublic = 'true' === $this->settingsManager->getSetting('certificate.allow_public_certificates', true);
        $allowSessionAdmin = 'true' === $this->settingsManager->getSetting('certificate.session_admin_can_download_all_certificates', true);
        $isSessionAdmin = $user && $user->isSessionAdmin();

        // Transform the certificate entities into a frontend-friendly structure
        $mapCertificate = function (GradebookCertificate $gc) use (
            $allowPublic,
            $allowSessionAdmin,
            $isSessionAdmin,
            $user
        ) {
            $session = $gc->getCategory()->getSession();
            $path = $gc->getPathCertificate();

            $hash = null;
            $downloadUrl = null;
            $isDownloadAllowed = false;

            if (!empty($path)) {
                $hash = pathinfo($path, PATHINFO_FILENAME);
                $downloadUrl = '/certificates/'.$hash.'.pdf';

                $isPlatformAdmin = $user && $user->isAdmin();
                $isPublic = $allowPublic && $gc->getPublish();

                $isDownloadAllowed = $isPlatformAdmin
                    || $isPublic
                    || ($isSessionAdmin && $allowSessionAdmin);
            }

            return [
                'id' => $gc->getId(),
                'issuedAt' => $gc->getCreatedAt()->format('Y-m-d H:i:s'),
                'user' => [
                    'id' => $gc->getUser()->getId(),
                    'name' => $gc->getUser()->getFullName(),
                ],
                'course' => [
                    'id' => $gc->getCategory()->getCourse()->getId(),
                    'title' => $gc->getCategory()->getCourse()->getTitle(),
                ],
                'session' => $session ? [
                    'id' => $session->getId(),
                    'title' => $session->getTitle(),
                ] : null,
                'downloadUrl' => $downloadUrl,
                'isDownloadAllowed' => $isDownloadAllowed,
            ];
        };

        $items = array_map($mapCertificate, $certs);

        // Return JSON response with pagination metadata and certificate list
        return $this->json([
            'items' => $items,
            'offset' => $offset,
            'limit' => $limit,
            'count' => \count($items),
        ]);
    }

    #[Route('/courses/incomplete', name: 'chamilo_core_admin_sessionadmin_courses_incomplete', methods: ['GET'])]
    public function listIncomplete(
        GradebookCertificateRepository $repo,
        AccessUrlHelper $accessUrlHelper
    ): JsonResponse {
        $url = $accessUrlHelper->getCurrent();
        $results = $repo->findIncompleteCertificates($url->getId());

        $items = array_map(function (SessionRelUser $sru) {
            $user = $sru->getUser();
            $session = $sru->getSession();

            $courses = $session->getCourses();
            $courseItems = [];

            foreach ($courses as $src) {
                $course = $src->getCourse();

                $courseItems[] = [
                    'user' => [
                        'id' => $user->getId(),
                        'name' => $user->getFullName(),
                    ],
                    'course' => [
                        'id' => $course->getId(),
                        'title' => $course->getTitle(),
                    ],
                    'session' => [
                        'id' => $session->getId(),
                        'title' => $session->getTitle(),
                        'startDate' => $session->getAccessStartDate()?->format('Y-m-d'),
                        'endDate' => $session->getAccessEndDate()?->format('Y-m-d'),
                    ],
                ];
            }

            return $courseItems;
        }, $results);

        $flatItems = array_merge([], ...array_values($items));

        return $this->json([
            'items' => $flatItems,
            'count' => \count($flatItems),
        ]);
    }

    #[Route('/courses/restartable', name: 'chamilo_core_admin_sessionadmin_courses_restartable', methods: ['GET'])]
    public function listRestartables(
        Request $request,
        GradebookCertificateRepository $repo,
        AccessUrlHelper $accessUrlHelper
    ): JsonResponse {
        $offset = max(0, (int) $request->query->get('offset', '0'));
        $limit = max(1, (int) $request->query->get('limit', '10'));

        $urlId = $accessUrlHelper->getCurrent()->getId();

        /** @var SessionRelCourseRelUser[] $rows */
        $rows = $repo->findRestartableSessions($urlId, $offset, $limit);

        $items = array_map(static function (SessionRelCourseRelUser $srcu) {
            $session = $srcu->getSession();
            $course = $srcu->getCourse();
            $user = $srcu->getUser();

            return [
                'user' => ['id' => $user->getId(), 'name' => $user->getFullName()],
                'course' => ['id' => $course->getId(), 'title' => $course->getTitle()],
                'session' => [
                    'id' => $session->getId(),
                    'title' => $session->getTitle(),
                    'endDate' => $session->getAccessEndDate()?->format('Y-m-d'),
                ],
            ];
        }, $rows);

        return $this->json([
            'items' => $items,
            'offset' => $offset,
            'limit' => $limit,
            'count' => \count($items),
        ]);
    }

    #[Route('/courses/extend_week', name: 'chamilo_core_admin_sessionadmin_session_extend_one_week', methods: ['POST'])]
    public function extendSessionByWeek(
        Request $request,
        SessionRelCourseRelUserRepository $sessionRelCourseRelUserRepository,
        EntityManagerInterface $entityManager
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        $sessionId = (int) ($data['sessionId'] ?? 0);
        $userId = (int) ($data['userId'] ?? 0);
        $courseId = (int) ($data['courseId'] ?? 0);

        if (!$sessionId || !$userId || !$courseId) {
            return $this->json(['error' => 'Missing data'], Response::HTTP_BAD_REQUEST);
        }

        $rel = $sessionRelCourseRelUserRepository->findOneBy([
            'session' => $sessionId,
            'user' => $userId,
            'course' => $courseId,
        ]);

        if (!$rel) {
            return $this->json(['error' => 'Relation not found'], Response::HTTP_NOT_FOUND);
        }

        $session = $rel->getSession();

        $now = new DateTime('now');
        $currentEndDate = $session->getAccessEndDate();

        $baseDate = $now > $currentEndDate ? $now : $currentEndDate;

        $newEndDate = clone $baseDate;
        $newEndDate->modify('+1 week');

        $session->setAccessEndDate($newEndDate);
        $entityManager->flush();

        return $this->json([
            'success' => true,
            'message' => 'Session extended by one week.',
            'newEndDate' => $newEndDate->format('Y-m-d'),
        ]);
    }

    #[Route('/courses/{id}', name: 'chamilo_core_admin_sessionadmin_course_view', methods: ['GET'])]
    public function getCourseForSessionAdmin(int $id): JsonResponse
    {
        /** @var Course $course */
        $course = $this->courseRepository->find($id);

        if (!$course) {
            return $this->json(['error' => 'Course not found'], Response::HTTP_NOT_FOUND);
        }

        $items = $this->courseDescriptionRepository->findAllInCourse($course);

        $descriptions = array_map(static function ($d) {
            return [
                'title' => Security::remove_XSS((string) $d->getTitle(), COURSEMANAGER),
                'content' => Security::remove_XSS((string) $d->getContent(), COURSEMANAGER),
            ];
        }, $items);

        $filterForCards = '';
        $illustrationUrl = $this->illustrationRepository->getIllustrationUrl(
            $course,
            $filterForCards,
            512
        );

        return $this->json([
            'id' => $course->getId(),
            'title' => $course->getTitle(),
            'code' => $course->getCode(),
            'description' => '',
            'descriptions' => $descriptions,
            'illustrationUrl' => $this->normalizePath($illustrationUrl),
            'courseLanguage' => $course->getCourseLanguage(),
        ]);
    }

    #[Route('/users', name: 'chamilo_core_admin_sessionadmin_search_users', methods: ['GET'])]
    public function searchUsers(
        Request $request,
        UserRepository $userRepo,
        ExtraFieldRepository $extraFieldRepo,
        ExtraFieldValuesRepository $extraFieldValuesRepo,
        AccessUrlHelper $accessUrlHelper,
        SettingsManager $settingsManager,
        SessionRelCourseRelUserRepository $sessionRelCourseRelUserRepository,
        TemporaryLoginCodeService $temporaryLoginCodes,
    ): JsonResponse {
        $lastname = $request->query->get('lastname');
        $firstname = $request->query->get('firstname');
        $extraFilters = $request->query->all('extraFilters');

        $configuredExtraFieldVariable = $settingsManager->getSetting(
            'workflows.session_admin_user_subscription_search_extra_field_to_search',
            true
        );

        $allUrlsAllowed = 'true' === $settingsManager->getSetting('platform.session_admin_access_to_all_users_on_all_urls', true);

        $filters = [];
        if ($lastname) {
            $filters['lastname'] = $lastname;
        }
        if ($firstname) {
            $filters['firstname'] = $firstname;
        }
        if ($configuredExtraFieldVariable && !empty($extraFilters[$configuredExtraFieldVariable])) {
            $filters['extraFilters'] = [
                $configuredExtraFieldVariable => $extraFilters[$configuredExtraFieldVariable],
            ];
        }

        $currentUrl = $accessUrlHelper->getCurrent();
        $accessUrl = $allUrlsAllowed ? null : $currentUrl;

        $users = $userRepo->findUsersForSessionAdmin(
            $filters['lastname'] ?? null,
            $filters['firstname'] ?? null,
            $filters['extraFilters'] ?? [],
            $accessUrl
        );

        // With a course, tell which users already learn it in a session of this URL, so the
        // page offers to resend that invitation instead of creating another session.
        $courseId = $request->query->getInt('courseId');
        $existingSessionIds = $courseId > 0
            ? $this->findLatestStudentSessionIds($sessionRelCourseRelUserRepository, $users, $courseId, (int) $currentUrl->getId())
            : [];

        // With temporary passwords, show the code a learner still has instead of the button.
        $tempPasswordEnabled = $temporaryLoginCodes->isEnabled();
        $validCodes = $tempPasswordEnabled
            ? $temporaryLoginCodes->findValidTokens(array_map(static fn (User $user): int => (int) $user->getId(), $users))
            : [];

        $data = [];
        foreach ($users as $user) {
            $extra = [];
            $extraValue = $extraFieldValuesRepo->getValueByVariableAndItem(
                $configuredExtraFieldVariable,
                $user->getId(),
                ExtraField::USER_FIELD_TYPE
            );

            $extra[$configuredExtraFieldVariable] = $extraValue?->getFieldValue();

            if (!$allUrlsAllowed) {
                $localAccess = true;
            } else {
                $localAccess = $user->getPortals()->exists(
                    fn ($key, AccessUrlRelUser $rel) => $rel->getUrl() === $currentUrl
                );
            }

            $data[] = [
                'id' => $user->getId(),
                'lastname' => $user->getLastname(),
                'firstname' => $user->getFirstname(),
                'fullname' => trim($user->getFirstname().' '.$user->getLastname()),
                'username' => $user->getUsername(),
                'email' => $user->getEmail(),
                'isActive' => $user->getIsActive(),
                'hasLocalAccess' => $localAccess,
                'extra' => $extra,
                'existingSessionId' => $existingSessionIds[$user->getId()] ?? null,
            ];

            if ($tempPasswordEnabled) {
                $code = $validCodes[$user->getId()] ?? null;
                $data[array_key_last($data)] += [
                    'tempPasswordAllowed' => $temporaryLoginCodes->canHaveCode($user),
                    'tempPasswordCode' => $code?->getHash(),
                    'tempPasswordExpiresAt' => $code ? $temporaryLoginCodes->getExpiresAt($code)->format(DateTimeInterface::ATOM) : null,
                ];
            }
        }

        return $this->json([
            'items' => $data,
            'tempPasswordEnabled' => $tempPasswordEnabled,
        ]);
    }

    /**
     * Generates a temporary password (registration.user_temp_password) for a learner the caller
     * can find on the registration page, replacing the one they may still have.
     */
    #[Route('/users/{id}/temp-password', name: 'chamilo_core_admin_sessionadmin_user_temp_password', methods: ['POST'])]
    public function generateTemporaryPassword(
        int $id,
        UserRepository $userRepo,
        AccessUrlHelper $accessUrlHelper,
        SettingsManager $settingsManager,
        TemporaryLoginCodeService $temporaryLoginCodes,
    ): JsonResponse {
        if (!$temporaryLoginCodes->isEnabled()) {
            return $this->json(['error' => 'Temporary passwords are disabled.'], Response::HTTP_FORBIDDEN);
        }

        $user = $userRepo->find($id);
        if (!$user instanceof User || !$temporaryLoginCodes->canHaveCode($user)) {
            return $this->json(['error' => 'This user cannot get a temporary password.'], Response::HTTP_FORBIDDEN);
        }

        // Same scope as the search of the registration page.
        $allUrlsAllowed = 'true' === $settingsManager->getSetting('platform.session_admin_access_to_all_users_on_all_urls', true);
        $currentUrl = $accessUrlHelper->getCurrent();
        if (!$allUrlsAllowed && !$user->getPortals()->exists(
            static fn ($key, AccessUrlRelUser $rel): bool => $rel->getUrl()?->getId() === $currentUrl?->getId()
        )) {
            return $this->json(['error' => 'This user cannot get a temporary password.'], Response::HTTP_FORBIDDEN);
        }

        $token = $temporaryLoginCodes->generate($user);

        return $this->json([
            'code' => $token->getHash(),
            'expiresAt' => $temporaryLoginCodes->getExpiresAt($token)->format(DateTimeInterface::ATOM),
        ]);
    }

    /**
     * Sends a learner's invitation to a course again, as if it were sent now: the session
     * opens now for one week (the length the register page gives a new invitation), and the
     * page then sends the notification again with send-course-notification.
     */
    #[Route('/sessions/{id}/resend-invitation', name: 'chamilo_core_admin_sessionadmin_session_resend_invitation', methods: ['POST'])]
    public function resendInvitation(
        int $id,
        Request $request,
        SessionRelCourseRelUserRepository $sessionRelCourseRelUserRepository,
        AccessUrlHelper $accessUrlHelper,
        EntityManagerInterface $entityManager
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        $userId = (int) ($data['userId'] ?? 0);
        $courseId = (int) ($data['courseId'] ?? 0);

        if (!$userId || !$courseId) {
            return $this->json(['error' => 'Missing data'], Response::HTTP_BAD_REQUEST);
        }

        // Only a session of the current URL in which this user learns this course.
        $rel = $sessionRelCourseRelUserRepository->createQueryBuilder('srcu')
            ->innerJoin('srcu.session', 's')
            ->innerJoin('s.urls', 'au')
            ->where('s.id = :session')
            ->andWhere('srcu.user = :user')
            ->andWhere('srcu.course = :course')
            ->andWhere('srcu.status = :student')
            ->andWhere('au.url = :url')
            ->setParameter('session', $id)
            ->setParameter('user', $userId)
            ->setParameter('course', $courseId)
            ->setParameter('student', Session::STUDENT)
            ->setParameter('url', (int) $accessUrlHelper->getCurrent()->getId())
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;

        if (!$rel instanceof SessionRelCourseRelUser) {
            return $this->json(['error' => 'Relation not found'], Response::HTTP_NOT_FOUND);
        }

        $session = $rel->getSession();
        $start = new DateTime();
        $end = (clone $start)->modify('+7 days');

        $session
            ->setAccessStartDate(clone $start)
            ->setAccessEndDate(clone $end)
            ->setDisplayStartDate(clone $start)
            ->setDisplayEndDate(clone $end)
            ->setCoachAccessStartDate(clone $start)
            ->setCoachAccessEndDate(clone $end)
        ;
        $entityManager->flush();

        return $this->json([
            'success' => true,
            'accessStartDate' => $start->format(DateTime::ATOM),
            'accessEndDate' => $end->format(DateTime::ATOM),
        ]);
    }

    /**
     * @param iterable<User> $users
     *
     * @return array<int, int> the latest session id per user id
     */
    private function findLatestStudentSessionIds(
        SessionRelCourseRelUserRepository $repository,
        iterable $users,
        int $courseId,
        int $urlId
    ): array {
        $userIds = [];
        foreach ($users as $user) {
            $userIds[] = (int) $user->getId();
        }

        if (!$userIds) {
            return [];
        }

        $rows = $repository->createQueryBuilder('srcu')
            ->select('IDENTITY(srcu.user) AS userId', 'MAX(s.id) AS sessionId')
            ->innerJoin('srcu.session', 's')
            ->innerJoin('s.urls', 'au')
            ->where('srcu.course = :course')
            ->andWhere('srcu.status = :student')
            ->andWhere('srcu.user IN (:users)')
            ->andWhere('au.url = :url')
            ->setParameter('course', $courseId)
            ->setParameter('student', Session::STUDENT)
            ->setParameter('users', $userIds)
            ->setParameter('url', $urlId)
            ->groupBy('srcu.user')
            ->getQuery()
            ->getArrayResult()
        ;

        $ids = [];
        foreach ($rows as $row) {
            $ids[(int) $row['userId']] = (int) $row['sessionId'];
        }

        return $ids;
    }
}
