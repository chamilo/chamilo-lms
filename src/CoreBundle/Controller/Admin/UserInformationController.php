<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEOnline;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseTimeSpentHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\FormatHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\SessionLabelHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Repository\TrackELoginRepository;
use Chamilo\CoreBundle\Service\Admin\UserExportFile;
use Chamilo\CoreBundle\Service\User\UserRoleOptions;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use ExtraFieldValue;
use IntlDateFormatter;
use LegalManager;
use SkillModel;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const COURSE_RELATION_TYPE_RRHH;
use const DRH;
use const LOG_COURSE_CODE;
use const LOG_UNSUBSCRIBE_USER_FROM_COURSE;
use const LOG_USER_OBJECT;
use const PHP_SESSION_ACTIVE;
use const STUDENT;

#[IsGranted('ROLE_ADMIN')]
final class UserInformationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly CsrfTokenManagerInterface $csrfTokens,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly UserHelper $userHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly UserRepository $userRepository,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly SessionRelCourseRelUserRepository $sessionCourseUserRepository,
        private readonly SessionLabelHelper $sessionLabelHelper,
        private readonly TrackELoginRepository $trackELoginRepository,
        private readonly CourseTimeSpentHelper $courseTimeSpentHelper,
        private readonly UserRoleOptions $userRoleOptions,
    ) {}

    #[Route('/admin/user-information-data/{id}', name: 'admin_user_information_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function data(int $id, Request $request): JsonResponse
    {
        [$user, $url] = $this->scope($id, $request);

        $actor = $this->getUser();
        $loginAsUrl = null;
        if ($actor instanceof User && $this->canManageAccount($user) && $user->isActive() && Container::getLoginAsAuthorizationChecker()->canLoginAs($actor, $user)) {
            $loginAsUrl = '/admin/user-list-login-as?'.http_build_query([
                'user_id' => $id,
                'sec_token' => $this->csrfTokens->getToken('login_as')->getValue(),
            ]);
        }
        $this->releaseSession();
        $data = $this->profile($user, $url);
        $data['loginAsUrl'] = $loginAsUrl;

        return $this->json($data, 200, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/admin/user-information-export/{id}', name: 'admin_user_information_export', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function export(int $id, Request $request): StreamedResponse
    {
        [$user, $url] = $this->scope($id, $request);
        $this->releaseSession();
        $data = $this->profile($user, $url);
        $rows = [];
        foreach ($data['information'] as $item) {
            $rows[] = [$this->translator->trans($item['label']), $item['value']];
        }
        $rows[] = [$this->translator->trans('Reporting')];
        $rows[] = [$this->translator->trans('First connection'), $data['firstConnection']];
        $rows[] = [$this->translator->trans('Latest login'), $data['lastConnection']];
        if (null !== $data['legal']) {
            $rows[] = [$this->translator->trans('Legal accepted'), $data['legal'] ?: $this->translator->trans('Not Registered')];
        }
        foreach ($data['sessions'] as $session) {
            $rows[] = [];
            $rows[] = [$this->translator->trans('Course sessions'), $session['title']];
            $this->appendCourseRows($rows, $session['courses']);
        }
        $rows[] = [];
        $rows[] = [$this->translator->trans('Courses')];
        $this->appendCourseRows($rows, $data['courses']);
        foreach (['bosses' => 'Superior (n+1)', 'hrm' => 'Human Resource Managers list', 'followed' => 'List of users assigned to Human Resources manager', 'skills' => 'Achieved skills', 'careers' => 'Careers', 'portals' => 'URL list'] as $key => $label) {
            if ([] === $data[$key]) {
                continue;
            }
            $rows[] = [];
            $rows[] = [$this->translator->trans($label)];
            foreach ($data[$key] as $item) {
                $rows[] = [\is_array($item) ? $item['label'] : $item];
            }
        }

        return new StreamedResponse(static function () use ($rows): void {
            $stream = fopen('php://output', 'wb');
            if (false !== $stream) {
                UserExportFile::writeCsv($stream, [], $rows, false);
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="user_information_'.$id.'.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    #[Route('/admin/user-information-data/{id}', name: 'admin_user_information_action', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function action(int $id, Request $request): JsonResponse
    {
        [$user, $url] = $this->scope($id, $request);
        if (!$this->canManageAccount($user)) {
            throw $this->createAccessDeniedException();
        }

        $payload = $request->toArray();
        $action = $payload['action'] ?? null;

        switch ($action) {
            case 'direct-course-student-remove':
                return $this->removeDirectStudent($user, $url, $payload);

            case 'send-legal':
            case 'delete-legal':
                if ('true' !== $this->settingsManager->getSetting('allow_terms_conditions', true)) {
                    throw $this->createAccessDeniedException();
                }
                $value = (new ExtraFieldValue('user'))->get_values_by_handler_and_field_variable($id, 'legal_accept');
                $accepted = !empty($value['value']);
                if ($accepted !== ('delete-legal' === $action)) {
                    return $this->json(['error' => 'The selection has changed. Reload before saving.'], 409);
                }
                if ('send-legal' === $action) {
                    // This business method may update the current legacy session.
                    LegalManager::sendLegal($id, (int) $this->getUser()->getId());
                } else {
                    LegalManager::deleteLegal($id);
                }

                break;

            case 'clear-session':
                if ('true' !== $this->settingsManager->getSetting('security.prevent_multiple_simultaneous_login', true)) {
                    throw $this->createAccessDeniedException();
                }
                $this->releaseSession();
                // Match the existing admin clear-session operation: clear online tracking, not credentials.
                $this->em->createQueryBuilder()
                    ->delete(TrackEOnline::class, 'online')
                    ->where('online.loginUserId = :userId')
                    ->setParameter('userId', $id)
                    ->getQuery()
                    ->execute()
                ;

                break;

            default:
                return $this->json(['error' => 'Invalid selection.'], 400);
        }

        return $this->json(['success' => true], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function removeDirectStudent(User $user, AccessUrl $url, array $payload): JsonResponse
    {
        $courseId = $payload['courseId'] ?? null;
        $subscriptionId = $payload['subscriptionId'] ?? null;
        if (!\is_int($courseId) || $courseId <= 0 || !\is_int($subscriptionId) || $subscriptionId <= 0) {
            return $this->json(['error' => 'Invalid selection.'], 400);
        }
        $course = $this->em->find(Course::class, $courseId);
        if (!$course instanceof Course || !$this->canManageDirectCourse($course, $url)) {
            throw $this->createAccessDeniedException();
        }
        $userId = (int) $user->getId();
        $actorId = (int) $this->getUser()->getId();
        $connection = $this->em->getConnection();
        $this->releaseSession();

        return $connection->transactional(function () use ($connection, $course, $courseId, $userId, $subscriptionId, $actorId): JsonResponse {
            // Lock the direct memberships and reject stale selections or mixed direct roles.
            $relations = $connection->fetchAllAssociative(
                'SELECT id, status, relation_type FROM course_rel_user WHERE c_id = ? AND user_id = ?'.RowLock::forUpdate($connection),
                [$courseId, $userId]
            );
            $memberships = array_values(array_filter($relations, static fn (array $row): bool => COURSE_RELATION_TYPE_RRHH !== (int) $row['relation_type']));
            if (1 !== \count($memberships) || CourseRelUser::STUDENT !== (int) $memberships[0]['status'] || $subscriptionId !== (int) $memberships[0]['id']) {
                return $this->json(['error' => 'The selection has changed. Reload before saving.'], 409);
            }

            // Group and notification records are shared with session enrolments. Refuse ambiguous cleanup.
            $hasSessions = (bool) $connection->fetchOne('SELECT 1 FROM session_rel_course WHERE c_id = ? LIMIT 1', [$courseId]);
            $hasSessionUsers = (bool) $connection->fetchOne('SELECT 1 FROM session_rel_course_rel_user WHERE c_id = ? LIMIT 1', [$courseId]);
            $studentTables = [
                'c_group_rel_user',
                'c_forum_notification',
                'c_forum_mailcue',
            ];
            // A group tutor is not a student subscription. Never remove that role from this action.
            $tutorTable = 'c_group_rel_tutor';
            if ($connection->fetchOne('SELECT 1 FROM '.$tutorTable.' WHERE c_id = ? AND user_id = ? LIMIT 1', [$courseId, $userId])) {
                return $this->json(['error' => 'The selection has changed. Reload before saving.'], 409);
            }
            if ($hasSessions || $hasSessionUsers) {
                foreach ($studentTables as $table) {
                    if ($connection->fetchOne('SELECT 1 FROM '.$table.' WHERE c_id = ? AND user_id = ? LIMIT 1', [$courseId, $userId])) {
                        return $this->json(['error' => 'This course has session subscriptions and shared group or forum relations that cannot be safely separated.'], 409);
                    }
                }
            }

            // Never use the legacy unsubscribe helper: it can unlink courses from entire sessions.
            $removed = $connection->delete('course_rel_user', [
                'id' => $subscriptionId,
                'c_id' => $courseId,
                'user_id' => $userId,
                'status' => CourseRelUser::STUDENT,
                'relation_type' => (int) $memberships[0]['relation_type'],
            ]);
            if (1 !== (int) $removed) {
                return $this->json(['error' => 'The selection has changed. Reload before saving.'], 409);
            }
            if (!$hasSessions && !$hasSessionUsers) {
                foreach ($studentTables as $table) {
                    $connection->delete($table, ['c_id' => $courseId, 'user_id' => $userId]);
                }
            }
            Event::addEvent(LOG_UNSUBSCRIBE_USER_FROM_COURSE, LOG_COURSE_CODE, $course->getCode(), DateTimeHelper::nowUtc(), $actorId, $courseId);
            Event::addEvent(LOG_UNSUBSCRIBE_USER_FROM_COURSE, LOG_USER_OBJECT, ['id' => $userId], DateTimeHelper::nowUtc(), $actorId, $courseId);

            return $this->json(['success' => true], 200, ['Cache-Control' => 'private, no-store']);
        });
    }

    private function canManageDirectCourse(Course $course, AccessUrl $url): bool
    {
        return 1 === $course->getUrls()->count()
            && $course->getUrls()->exists(static fn (int $key, $relation): bool => $relation->getUrl()?->getId() === $url->getId());
    }

    /**
     * The modern profile is platform-admin-only. Non-admin student bosses retain the legacy read view.
     */
    private function scope(int $id, Request $request): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$this->userHelper->isPlatformAdmin()
            || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || api_get_user_id() !== $actor->getId() || api_get_current_access_url_id() !== $url->getId()
            || ($this->userHelper->hasRole('ROLE_STUDENT_BOSS') && !$this->userRepository->isUserBossOfStudent($id, (int) $actor->getId()))
        ) {
            throw $this->createAccessDeniedException();
        }
        $user = $this->em->find(User::class, $id);
        if (!$user instanceof User || !$this->inPortal($user, $url)) {
            throw $this->createAccessDeniedException();
        }

        return [$user, $url];
    }

    private function releaseSession(): void
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
    }

    private function canManageAccount(User $user): bool
    {
        $actor = $this->getUser();

        return $actor instanceof User
            && !\in_array($user->getStatus(), [User::ANONYMOUS, User::ROLE_FALLBACK], true)
            && User::SOFT_DELETED !== $user->getActive()
            && Container::getAccessUrlScopeHelper()->canManageAccount($actor, $user)
            && (1 === $user->getPortals()->count() || ($actor->isSuperAdmin() && Container::getAccessUrlScopeHelper()->isUnrestricted($actor)));
    }

    private function inPortal(User $user, AccessUrl $url): bool
    {
        return $this->urls->isUrlActiveForUser($url, $user);
    }

    private function person(User $user): array
    {
        return ['id' => (int) $user->getId(), 'label' => $this->nameConventionHelper->getCompleteName($user, true)];
    }

    private function profile(User $user, AccessUrl $url): array
    {
        $id = (int) $user->getId();
        $canManageAccount = $this->canManageAccount($user);
        $courses = [];
        $directRelations = Container::getCourseRepository()->getCoursesByUser($user, $url);
        $membershipCounts = [];
        foreach ($directRelations as $relation) {
            if (COURSE_RELATION_TYPE_RRHH !== $relation->getRelationType()) {
                $courseId = (int) $relation->getCourse()->getId();
                $membershipCounts[$courseId] = ($membershipCounts[$courseId] ?? 0) + 1;
            }
        }
        foreach ($directRelations as $relation) {
            $course = $relation->getCourse();
            $row = $this->courseRow($user, $course, null, STUDENT === $relation->getStatus() ? 'Learner' : 'Trainer');
            $row['subscriptionId'] = (int) $relation->getId();
            $row['canRemoveStudent'] = $canManageAccount && $this->canManageDirectCourse($course, $url)
                && CourseRelUser::STUDENT === $relation->getStatus()
                && COURSE_RELATION_TYPE_RRHH !== $relation->getRelationType()
                && 1 === ($membershipCounts[(int) $course->getId()] ?? 0);
            $courses[] = $row;
        }
        $sessions = [];
        foreach (Container::getSessionRepository()->getSessionsByUser($user, $url)->getQuery()->getResult() as $session) {
            $sessionCourses = [];
            $canManageSession = $canManageAccount && 1 === $session->getUrls()->count()
                && $this->sessionAccessHelper->canManageId((int) $session->getId())
                && $session->getCourses()->forAll(static fn (int $key, $item): bool => $item->getCourse()->getUrls()->exists(static fn (int $key, $urlRelation): bool => $urlRelation->getUrl()?->getId() === $url->getId()));
            foreach ($session->getCourses() as $relation) {
                $course = $relation->getCourse();
                if (!$course->getUrls()->exists(static fn (int $key, $item): bool => $item->getUrl()?->getId() === $url->getId())) {
                    continue;
                }
                $statuses = $this->sessionCourseUserRepository->getUserStatuses((int) $session->getId(), (int) $course->getId(), $id);
                $label = match ($statuses[0] ?? null) {
                    Session::COURSE_COACH => 'Course tutor',
                    Session::STUDENT, STUDENT => 'Learner',
                    default => '',
                };
                $row = $this->courseRow($user, $course, $session, $label);
                $row['canRemoveStudent'] = $canManageSession
                    && \in_array(Session::STUDENT, $statuses, true);
                $sessionCourses[] = $row;
            }
            $sid = (int) $session->getId();
            $sessions[] = [
                'id' => $sid,
                'title' => $session->getTitle(),
                'dates' => strip_tags($this->sessionLabelHelper->getDates($session)['access']),
                'certificateUrl' => '/main/my_space/session.php?'.http_build_query(['action' => 'export_to_pdf', 'type' => 'achievement', 'session_to_export' => $sid, 'student' => $id]),
                'courses' => $sessionCourses,
            ];
        }
        $bosses = [];
        foreach ($this->userRepository->getStudentBossIds($id) as $bossId) {
            $boss = $this->em->find(User::class, $bossId);
            if ($boss instanceof User && $this->inPortal($boss, $url)) {
                $bosses[] = $this->person($boss);
            }
        }
        $hrm = [];
        foreach (Container::getUserRepository()->getAssignedHrmUserList($id, (int) $url->getId()) as $person) {
            $hrm[] = $this->person($person);
        }
        $followed = [];
        if (DRH === $user->getStatus()) {
            foreach ($this->userRepository->getUsersFollowedByHrm($id, (int) $url->getId(), $this->nameConventionHelper->isFirstNameFirst()) as $person) {
                if ($this->inPortal($person, $url)) {
                    $followed[] = $this->person($person);
                }
            }
        }
        $skills = [];
        foreach ($user->getAchievedSkills() as $relation) {
            $skill = $relation->getSkill();
            if (!$relation->isAcquired() || null === $skill || $skill->getAccessUrlId() !== $url->getId()
                || (null !== $relation->getCourse() && !$relation->getCourse()->getUrls()->exists(static fn (int $key, $item): bool => $item->getUrl()?->getId() === $url->getId()))
                || (null !== $relation->getSession() && !$relation->getSession()->getUrls()->exists(static fn (int $key, $item): bool => $item->getUrl()?->getId() === $url->getId()))
            ) {
                continue;
            }
            $skills[(int) $skill->getId()] = [
                'id' => (int) $skill->getId(),
                'label' => $skill->getTitle(),
                'image' => SkillModel::getWebIconPath($skill),
                'url' => '/main/skills/issued_all.php?'.http_build_query(['skill' => $skill->getId(), 'user' => $id, 'origin' => '/admin/user-information/'.$id]),
            ];
        }
        $legal = null;
        $legalAccepted = false;
        if ('true' === $this->settingsManager->getSetting('allow_terms_conditions', true)) {
            $value = (new ExtraFieldValue('user'))->get_values_by_handler_and_field_variable($id, 'legal_accept');
            $legalAccepted = !empty($value['value']);
            $parts = explode(':', (string) ($value['value'] ?? ''), 3);
            $legal = !empty($parts[2]) ? DateTimeHelper::localTimeYmdHis($parts[2]) : '';
        }
        $actions = [
            ['label' => 'CSV export', 'icon' => 'export', 'url' => '/admin/user-information-export/'.$id],
            ['label' => 'Business card', 'icon' => 'file-text', 'url' => '/main/social/vcard_export.php?userId='.$id],
            ['label' => 'Add Human Resources Manager to user', 'icon' => 'user-add', 'url' => '/main/admin/add_drh_to_user.php?u='.$id],
        ];
        if ('true' === $this->settingsManager->getSetting('certificate.transcript_enabled', true)) {
            $actions[] = ['label' => 'Transcript', 'icon' => 'certificate-selected', 'url' => '/transcript?userId='.$id];
        }
        $actor = $this->getUser();
        $canEdit = $actor instanceof User && Container::getAccessUrlScopeHelper()->canManageAccount($actor, $user);
        if (!$canEdit) {
            $actions = array_values(array_filter($actions, static fn (array $action): bool => 'Add Human Resources Manager to user' !== $action['label']));
        }
        if ($canManageAccount && SkillModel::isAllowed($id, false)) {
            $actions[] = ['label' => 'Add skill', 'icon' => 'shield-star', 'url' => '/main/skills/assign.php?user='.$id];
        }
        $portals = [];
        if ($this->accessUrls->isMultiple()) {
            $portals = [$url->getUrl()];
            if ($actor instanceof User && $actor->isSuperAdmin() && Container::getAccessUrlScopeHelper()->isUnrestricted($actor)) {
                foreach ($user->getPortals() as $relation) {
                    if (null !== $relation->getUrl()) {
                        $portals[] = $relation->getUrl()->getUrl();
                    }
                }
                $portals = array_values(array_unique($portals));
            }
        }
        $creator = $user->getCreatorId() ? $this->em->find(User::class, $user->getCreatorId()) : null;
        $creatorName = $creator instanceof User && $this->inPortal($creator, $url) ? $creator->getUsername() : '';
        $information = [
            ['label' => 'Name', 'value' => $this->nameConventionHelper->getCompleteName($user)],
            ['label' => 'Username', 'value' => $user->getUsername()],
            ['label' => 'E-mail', 'value' => $user->getEmail()],
            ['label' => 'Phone', 'value' => (string) $user->getPhone()],
            ['label' => 'Course code', 'value' => (string) $user->getOfficialCode()],
            ['label' => 'Status', 'value' => $this->userRoleOptions->getStatusNames()[$user->getStatus()] ?? $this->translator->trans('Learner')],
        ];
        if ('' !== $creatorName) {
            $information[] = ['label' => 'Created by', 'value' => $creatorName];
        }
        if (null !== $user->getCreatedAt()) {
            $information[] = ['label' => 'Creation date', 'value' => DateTimeHelper::localTimeYmdHis($user->getCreatedAt()->format('Y-m-d H:i:s'))];
        }

        return [
            'id' => $id,
            'name' => $this->nameConventionHelper->getCompleteName($user),
            'picture' => $this->userRepository->getUserPicture($id, UserRepository::USER_IMAGE_SIZE_BIG, false),
            'information' => $information,
            'socialEnabled' => 'true' === $this->settingsManager->getSetting('allow_social_tool', true),
            'firstConnection' => $this->formatLoginDate($this->trackELoginRepository->getFirstLoginDate($id)),
            'lastConnection' => $this->formatLoginDate($this->trackELoginRepository->getLastLoginDate($id)),
            'legal' => $legal,
            'legalAccepted' => $legalAccepted,
            'canManageLegal' => $canManageAccount && null !== $legal,
            'canClearSession' => $canManageAccount && 'true' === $this->settingsManager->getSetting('security.prevent_multiple_simultaneous_login', true),
            'sessions' => $sessions,
            'courses' => $courses,
            'bosses' => $bosses,
            'hrm' => $hrm,
            'followed' => $followed,
            'skills' => array_values($skills),
            'careers' => 1 === $user->getPortals()->count() && 'true' === $this->settingsManager->getSetting('session.allow_career_users', true) ? $this->userRepository->getCareerTitles($id) : [],
            'portals' => $portals,
            'actions' => $actions,
            'canEdit' => $canEdit,
        ];
    }

    private function formatLoginDate(?string $date): string
    {
        return DateTimeHelper::formatLocal($date, IntlDateFormatter::LONG, IntlDateFormatter::NONE);
    }

    private function courseRow(User $user, Course $course, ?Session $session, string $status): array
    {
        $id = (int) $course->getId();
        $sid = (int) ($session?->getId() ?? 0);
        $userId = (int) $user->getId();
        $home = '/course/'.$id.'/home?'.http_build_query(['sid' => $sid, 'gid' => 0]);

        return [
            'id' => $id,
            'code' => $course->getCode(),
            'title' => $course->getTitle(),
            'status' => '' === $status ? '' : $this->translator->trans($status),
            'time' => FormatHelper::formatDuration($this->courseTimeSpentHelper->getRecordedSeconds($userId, $id, $sid)),
            'posts' => (int) (null === $session
                ? Container::getForumPostRepository()->countUserForumPosts($user, $course)
                : Container::getForumPostRepository()->countUserForumPosts($user, $course, $session)),
            'homeUrl' => $home,
        ];
    }

    private function appendCourseRows(array &$rows, array $courses): void
    {
        $rows[] = array_map(fn (string $label): string => $this->translator->trans($label), ['Course code', 'Title', 'Status', 'Time spent in the course', 'Total posts in all forums.']);
        foreach ($courses as $course) {
            $rows[] = [$course['code'], $course['title'], $course['status'], $course['time'], $course['posts']];
        }
    }
}
