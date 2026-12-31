<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ExtraField as ExtraFieldEntity;
use Chamilo\CoreBundle\Entity\Room;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelCourse;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Helpers\CourseUsersUrlHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\SessionDurationHelper;
use Chamilo\CoreBundle\Helpers\SessionLabelHelper;
use Chamilo\CoreBundle\Helpers\UserExtraFieldFilterHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SequenceResourceRepository;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Admin\UserExportFile;
use Chamilo\CoreBundle\Service\Admin\UserExportService;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Service\Session\SessionWriter;
use Chamilo\CoreBundle\Service\SessionSubscription\SessionSubscriptionWorkflow;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestSettings;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use ExtraField;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const DATE_FORMAT_SHORT;
use const DRH;
use const JSON_THROW_ON_ERROR;
use const PHP_SESSION_ACTIVE;
use const SORT_NUMERIC;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class SessionOverviewController extends AbstractController
{
    // A century: more days would leave the range of the dates.
    private const int MAX_EXTRA_DAYS = 36500;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly SessionRepository $sessions,
        private readonly SequenceResourceRepository $sequences,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly UserRepository $userRepository,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly SessionLabelHelper $sessionLabelHelper,
        private readonly CourseUserLimitHelper $courseUserLimitHelper,
        private readonly SessionRelCourseRelUserRepository $sessionCourseUserRepository,
        private readonly SessionSubscriptionWriter $sessionSubscriptions,
        private readonly SessionWriter $sessionWriter,
        private readonly SubscriptionRequestSettings $subscriptionSettings,
        private readonly SessionSubscriptionWorkflow $subscriptionWorkflow,
        private readonly CourseUsersUrlHelper $courseUsersUrlHelper,
        private readonly ExtraFieldValuesRepository $extraFieldValuesRepository,
        private readonly UserExtraFieldFilterHelper $userExtraFieldFilter,
        private readonly SessionDurationHelper $sessionDuration,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route('/admin/session-overview-data/{id}', name: 'admin_session_overview_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function data(int $id, Request $request): JsonResponse
    {
        [$url, $session] = $this->scope($id, $request);
        $orderEnabled = 'true' === $this->settingsManager->getSetting('session.session_course_ordering', true);
        $theoreticalEnabled = 'true' === $this->settingsManager->getSetting('tracking.display_theoretical_time', true);
        $allowSkills = 'true' === $this->settingsManager->getSetting('skill.allow_skill_rel_items', true);
        $readOnly = 1 !== $session->getUrls()->count();
        $courses = [];
        $totalMinutes = 0;
        foreach ($session->getCourses() as $relation) {
            $course = $relation->getCourse();
            if (!$this->courseInPortal($course, $url)) {
                $readOnly = true;

                continue;
            }
            $courseId = (int) $course->getId();
            $coaches = [];
            foreach ($session->getSessionRelCourseRelUsersByStatus($course, Session::COURSE_COACH) as $subscription) {
                if ($this->userInPortal($subscription->getUser(), $url)) {
                    $coaches[] = $this->nameConventionHelper->getCompleteName($subscription->getUser(), true);
                }
            }
            $room = $relation->getRoom();
            $roomLabel = null === $room || $room->getBranch()?->getUrl()?->getId() !== $url->getId() ? '' : trim(($room->getBranch()?->getTitle() ? $room->getBranch()->getTitle().' — ' : '').$room->getTitle());
            $minutes = 0;
            if ($theoreticalEnabled) {
                $value = $this->extraFieldValuesRepository
                    ->getValueByVariableAndItem('theoretical_time', $courseId, ExtraFieldEntity::COURSE_FIELD_TYPE)
                    ?->getFieldValue()
                ;
                $minutes = is_numeric($value) ? (int) $value : 0;
                $totalMinutes += $minutes;
            }
            $courseQuery = http_build_query(['id_session' => $id, 'course_id' => $courseId]);
            $courses[] = [
                'id' => $courseId,
                'title' => $course->getTitle().' ('.$course->getVisualCode().')',
                'position' => $relation->getPosition(),
                'room' => $roomLabel,
                'coaches' => $coaches,
                'nbrUsers' => $this->sessionCourseUserRepository->countUsersInUrl($id, $courseId, (int) $url->getId()),
                'theoreticalTime' => $this->formatMinutes($minutes),
                'homeUrl' => '/course/'.$courseId.'/home?sid='.$id.'&gid=0',
                'skillsUrl' => $allowSkills ? '/admin/session-course-skills?'.$courseQuery : null,
                'addUsersUrl' => '/admin/session-course-enroll?'.$courseQuery,
                'usersUrl' => '/admin/session-course-users?'.$courseQuery,
                'importUrl' => $this->courseUsersUrlHelper->getUrl($course, $id, 'import'),
                'exportUrl' => '/admin/session-course-export/'.$id.'/'.$courseId,
                'reportingUrl' => '/resources/course-reporting/?'.http_build_query(['cid' => $courseId, 'sid' => $id, 'gid' => 0, 'returnTo' => 'admin-session-overview']),
                'editUrl' => '/admin/session-course-edit?'.http_build_query(['id_session' => $id, 'course_id' => $courseId]),
            ];
        }
        if ($orderEnabled) {
            usort($courses, static fn (array $left, array $right): int => [$left['position'], $left['id']] <=> [$right['position'], $right['id']]);
        }

        $actor = $this->getUser();
        $canEditUserCourses = $actor instanceof User && ($this->userHelper->isPlatformAdmin() || $session->hasUserAsSessionAdmin($actor));
        $users = [];
        foreach ($this->sessions->getUsersByAccessUrl($session, $url, [Session::STUDENT, Session::DRH]) as $relation) {
            $user = $relation->getUser();
            $userId = (int) $user->getId();
            $drh = Session::DRH === $relation->getRelationType();
            $otherRole = $session->getUsers()->exists(static fn (int $key, SessionRelUser $item): bool => $item->getUser()->getId() === $userId && Session::STUDENT !== $item->getRelationType());
            $otherCourseRole = $session->getSessionRelCourseRelUsers()->exists(static fn (int $key, SessionRelCourseRelUser $item): bool => $item->getUser()->getId() === $userId && Session::STUDENT !== $item->getStatus());
            $users[] = [
                'id' => (int) $relation->getId(),
                'userId' => $userId,
                'label' => $this->nameConventionHelper->getCompleteName($user, true),
                'status' => $drh ? 'Human Resources Manager' : 'Learner',
                'registeredAt' => DateTimeHelper::localTimeYmdHis($relation->getRegisteredAt()->format('Y-m-d H:i:s')),
                'profileUrl' => $this->profileUrl($user, $url, $id),
                'reportingUrl' => '/reporting/learners/'.$userId.'?'.http_build_query(['returnTo' => 'admin-session-overview', 'returnOverviewSessionId' => $id]),
                'coursesUrl' => !$drh && $this->canManageCourseUser($user, $url) && $canEditUserCourses && User::SOFT_DELETED !== $user->getActive()
                    ? '/admin/session-user-courses?'.http_build_query(['id_session' => $id, 'id_user' => $userId]) : null,
                'canEditDuration' => !$drh && $session->getDuration() > 0 && $this->canManageCourseUser($user, $url) && User::SOFT_DELETED !== $user->getActive(),
                'isDrh' => $drh,
                'drhUrl' => $drh && $user->isActive() && ($user->isHRM() || $user->isSessionAdmin() || $user->isAdmin() || $user->isSuperAdmin())
                    && ($this->userHelper->isPlatformAdmin() || (!$user->isAdmin() && !$user->isSuperAdmin() && $this->canManageCourseUser($user, $url)))
                    ? '/admin/session-hrm/'.$userId.'?'.http_build_query(['id_session' => $id]) : null,
                // The legacy unsubscribe method removes all roles of a user. Never remove a tutor/admin by accident.
                'canRemove' => !$drh && !$otherRole && !$otherCourseRole,
            ];
        }
        $fields = [];
        foreach ((new ExtraField('session'))->getDataAndFormattedValues($id) ?: [] as $field) {
            $value = $field['value'] ?? '';
            if (\is_array($value)) {
                $value = $value['value'] ?? '';
            }
            $fields[] = ['label' => (string) ($field['text'] ?? ''), 'html' => \is_scalar($value) ? (string) $value : ''];
        }
        $requirements = $this->sequences->getRequirementAndDependencies($id, SequenceResource::SESSION_TYPE);
        $promotion = $session->getPromotion();
        $career = $promotion?->getCareer();

        return $this->response([
            'id' => $id,
            'title' => $session->getTitle(),
            'admins' => $this->names($session->getSessionAdmins(), $url, $id),
            'coaches' => $this->names($session->getGeneralCoaches(), $url, $id),
            'canManageCareers' => $this->isGranted('ROLE_ADMIN'),
            'category' => $session->getCategory()?->getTitle(),
            'duration' => $session->getDuration(),
            'dates' => $this->sessionLabelHelper->getDates($session, true),
            'visibility' => $this->sessionLabelHelper->getVisibility($session),
            'description' => $session->getDescription(),
            'career' => null === $career ? null : ['id' => $career->getId(), 'label' => $career->getTitle()],
            'promotion' => null === $promotion ? null : ['id' => $promotion->getId(), 'label' => $promotion->getTitle()],
            'urls' => $this->accessUrls->isMultiple() ? [$url->getUrl()] : [],
            'fields' => $fields,
            'requirements' => $this->relatedSessions($requirements['requirements'] ?? [], $url),
            'dependencies' => $this->relatedSessions($requirements['dependencies'] ?? [], $url),
            'scheduledAnnouncements' => 'true' === $this->settingsManager->getSetting('announcement.allow_scheduled_announcements', true),
            'courses' => $courses,
            'users' => $users,
            'readOnly' => $readOnly,
            'orderEnabled' => $orderEnabled,
            'theoreticalEnabled' => $theoreticalEnabled,
            'totalTheoreticalTime' => $this->formatMinutes($totalMinutes),
            'subscriptionRequests' => $this->subscriptionProperties($session),
        ]);
    }

    #[Route('/admin/session-courses-data/{id}', name: 'admin_session_courses_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function courseList(int $id, Request $request): JsonResponse
    {
        [$url, $session] = $this->scope($id, $request);
        $offset = max(0, $request->query->getInt('offset'));
        $limit = max(1, min(200, $request->query->getInt('limit', 20)));
        $sort = 'nbrUsers' === $request->query->getString('sort') ? 'src.nbrUsers' : 'c.title';
        $direction = 'desc' === $request->query->getString('direction') ? 'DESC' : 'ASC';
        $qb = $this->em->createQueryBuilder()
            ->from(SessionRelCourse::class, 'src')
            ->innerJoin('src.course', 'c')
            ->innerJoin('c.urls', 'cu')
            ->where('IDENTITY(src.session) = :session')
            ->andWhere('IDENTITY(cu.url) = :portal')
            ->setParameter('session', $id)
            ->setParameter('portal', (int) $url->getId())
        ;
        $total = (int) (clone $qb)->select('COUNT(src.id)')->getQuery()->getSingleScalarResult();
        $rows = $qb->select('c.id AS id', 'c.code AS code', 'c.title AS title', 'src.nbrUsers AS nbrUsers', 'room.title AS roomTitle', 'branch.title AS branchTitle', 'IDENTITY(branch.url) AS roomPortal')
            ->leftJoin('src.room', 'room')
            ->leftJoin('room.branch', 'branch')
            ->orderBy($sort, $direction)
            ->addOrderBy('c.id', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()->getArrayResult()
        ;
        $items = [];
        foreach ($rows as $row) {
            $courseId = (int) $row['id'];
            $items[] = [
                'id' => $courseId,
                'title' => $row['title'],
                'nbrUsers' => (int) $row['nbrUsers'],
                'room' => (int) $row['roomPortal'] === $url->getId() && $row['roomTitle'] ? trim(($row['branchTitle'] ? $row['branchTitle'].' — ' : '').$row['roomTitle']) : '',
                'homeUrl' => '/course/'.$courseId.'/home?sid='.$id.'&gid=0',
                'usersUrl' => '/admin/session-course-users?'.http_build_query(['id_session' => $id, 'course_id' => $courseId, 'from' => 'course-list']),
            ];
        }

        return $this->response([
            'title' => $session->getTitle(),
            'items' => $items,
            'total' => $total,
            'readOnly' => 1 !== $session->getUrls()->count() || $total !== $this->em->getRepository(SessionRelCourse::class)->count(['session' => $id]),
        ]);
    }

    #[Route('/admin/session-course-edit-data/{id}/{courseId}', name: 'admin_session_course_edit_data', requirements: ['id' => '\d+', 'courseId' => '\d+'], methods: ['GET'], priority: 10)]
    public function courseEditData(int $id, int $courseId, Request $request): JsonResponse
    {
        [$url, $session] = $this->scope($id, $request);
        $relation = $this->courseRelation($id, $courseId, $url);
        $settings = $this->courseSettings($relation, $url);
        $rooms = [['id' => 0, 'label' => 'No room']];
        foreach ($this->em->createQueryBuilder()->select('room', 'branch')->from(Room::class, 'room')
            ->innerJoin('room.branch', 'branch')->where('IDENTITY(branch.url) = :portal')
            ->setParameter('portal', (int) $url->getId())->orderBy('branch.title', 'ASC')->addOrderBy('room.title', 'ASC')->getQuery()->getResult() as $room) {
            $rooms[] = ['id' => (int) $room->getId(), 'label' => $room->getBranch()->getTitle().' — '.$room->getTitle()];
        }
        $options = [];
        $restricted = !$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_TEACHER');
        $teachers = $this->userRepository->findActiveTeachers((int) $url->getId(), $this->nameConventionHelper->isSortedByFirstName());
        foreach ($teachers as $teacher) {
            $userId = (int) $teacher->getId();
            // The legacy selector uses status 1, but tutor assignment also requires ROLE_TEACHER.
            if ($teacher->isTeacher() && (!$restricted || $userId === $this->userHelper->getCurrentId())) {
                $options[$userId] = ['id' => $userId, 'label' => $this->nameConventionHelper->getCompleteName($teacher).' ('.$teacher->getUsername().')'];
            }
        }
        foreach ($settings['protected'] as $user) {
            unset($options[$user['id']]);
        }
        // Existing inactive tutors can be retained or removed; non-teachers and other protected tutors stay assigned.
        foreach ($settings['editable'] as $user) {
            $options[$user['id']] ??= $user;
        }

        return $this->response([
            'sessionTitle' => $session->getTitle(),
            'courseTitle' => $relation->getCourse()->getTitle(),
            'homeUrl' => '/course/'.$courseId.'/home?sid='.$id.'&gid=0',
            'rooms' => $rooms,
            'tutors' => array_values($options),
            'roomId' => $settings['foreignRoom'] ? 0 : $settings['roomId'],
            'tutorIds' => array_column($settings['editable'], 'id'),
            'protectedTutors' => $settings['protected'],
            'revision' => $settings['revision'],
            'readOnly' => $settings['foreign'] || 1 !== $session->getUrls()->count() || !$this->allCoursesInPortal($id, $url),
        ]);
    }

    #[Route('/admin/session-overview-data/{id}', name: 'admin_session_overview_action', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function action(int $id, Request $request): JsonResponse
    {
        [$url, $session] = $this->scope($id, $request);
        if (1 !== $session->getUrls()->count()) {
            return $this->response(['error' => 'Shared sessions cannot be modified from this form.'], 409);
        }

        try {
            $payload = $request->toArray();
        } catch (Throwable $exception) {
            throw new BadRequestHttpException('Invalid selection.', $exception);
        }
        $action = $payload['action'] ?? null;
        $target = $payload['id'] ?? null;
        if (!\in_array($action, ['remove-course', 'remove-user', 'move-up', 'move-down', 'remove-courses', 'edit-course', 'course-enrollment', 'course-users-remove', 'course-student-remove', 'course-skills', 'user-courses', 'user-duration'], true)
            || ('remove-courses' !== $action && (!\is_int($target) || $target <= 0))
        ) {
            throw new BadRequestHttpException('Invalid selection.');
        }
        // Use the same lock as the two enrollment steps. Legacy entrypoints do not take this lock.
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $key = hash('sha256', 'chamilo:session-enrollment:'.($mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams())).':'.$id);
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $acquired = $mysql ? 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
        if (!$acquired) {
            return $this->response(['error' => 'Another session enrollment is in progress. Please try again later.'], 409);
        }

        try {
            // Removing a course or a student affects additional course-level subscriptions. Fail closed
            // if any linked course or affected person is outside the current portal.
            foreach ($this->em->getRepository(SessionRelCourse::class)->findBy(['session' => $id]) as $relation) {
                if (!$this->courseInPortal($relation->getCourse(), $url)) {
                    return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
                }
            }
            if ('remove-courses' === $action) {
                $ids = $this->positiveIds($payload['ids'] ?? null, 200);
                if ([] === $ids) {
                    throw new BadRequestHttpException('Invalid selection.');
                }
                foreach ($ids as $courseId) {
                    $this->courseRelation($id, $courseId, $url);
                    foreach ($this->em->getRepository(SessionRelCourseRelUser::class)->findBy(['session' => $id, 'course' => $courseId]) as $subscription) {
                        if (!$this->userInPortal($subscription->getUser(), $url)) {
                            throw $this->createAccessDeniedException();
                        }
                    }
                }
                $connection->transactional(function () use ($id, $ids): void {
                    $this->sessionSubscriptions->removeCourses($id, $ids);
                });

                return $this->response(['success' => true]);
            }
            if (\in_array($action, ['course-enrollment', 'course-users-remove', 'course-student-remove', 'course-skills'], true)) {
                $relation = $this->courseRelation($id, $target, $url);

                return $this->saveCourseAction($action, $relation, $session, $url, $payload);
            }
            if ('edit-course' === $action) {
                return $this->saveCourseSettings($id, $target, $url, $payload);
            }
            if ('user-courses' === $action) {
                return $this->saveUserCourses($session, $url, $target, $payload);
            }
            if ('user-duration' === $action) {
                return $this->saveUserDuration($session, $url, $target, $payload);
            }
            if ('remove-user' === $action) {
                $relations = $this->em->getRepository(SessionRelUser::class)->findBy(['session' => $id, 'user' => $target]);
                if (1 !== \count($relations) || Session::STUDENT !== $relations[0]->getRelationType() || !$this->userInPortal($relations[0]->getUser(), $url)) {
                    throw $this->createAccessDeniedException();
                }
                foreach ($this->em->getRepository(SessionRelCourseRelUser::class)->findBy(['session' => $id, 'user' => $target]) as $relation) {
                    if (Session::STUDENT !== $relation->getStatus() || !$this->courseInPortal($relation->getCourse(), $url)) {
                        throw $this->createAccessDeniedException();
                    }
                }
                $this->sessionSubscriptions->unsubscribeUser($id, $target);
                $success = true;
            } else {
                $relation = $this->em->getRepository(SessionRelCourse::class)->findOneBy(['session' => $id, 'course' => $target]);
                if (!$relation instanceof SessionRelCourse || !$this->courseInPortal($relation->getCourse(), $url)) {
                    throw $this->createAccessDeniedException();
                }
                if ('remove-course' === $action) {
                    foreach ($this->em->getRepository(SessionRelCourseRelUser::class)->findBy(['session' => $id, 'course' => $target]) as $subscription) {
                        if (!$this->userInPortal($subscription->getUser(), $url)) {
                            return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
                        }
                    }
                    $success = $this->sessionSubscriptions->removeCourse($id, $target);
                } else {
                    if ('true' !== $this->settingsManager->getSetting('session.session_course_ordering', true)) {
                        return $this->response(['error' => 'Invalid selection.'], 409);
                    }
                    $success = $this->sessionWriter->moveCourse($id, $target, 'move-up' === $action);
                }
            }
            if (!$success) {
                return $this->response(['error' => 'The session operation did not complete.'], 409);
            }

            return $this->response(['success' => true]);
        } catch (AccessDeniedException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $this->logger->error('Administrative session overview action failed.', ['exception' => $exception]);

            return $this->response(['error' => 'Session enrollment may have completed partially. Check the session overview before retrying.', 'uncertain' => true], 500);
        } finally {
            if ($mysql) {
                $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock->release();
            }
        }
    }

    #[Route('/admin/session-user-courses-data/{id}/{userId}', name: 'admin_session_user_courses_data', requirements: ['id' => '\d+', 'userId' => '\d+'], methods: ['GET'], priority: 10)]
    public function userCoursesData(int $id, int $userId, Request $request): JsonResponse
    {
        [$url, $session] = $this->scope($id, $request);
        $user = $this->sessionLearner($session, $url, $userId);

        return $this->response($this->userCourseSnapshot($session, $url, $user));
    }

    #[Route('/admin/session-user-duration-data/{id}/{userId}', name: 'admin_session_user_duration_data', requirements: ['id' => '\d+', 'userId' => '\d+'], methods: ['GET'], priority: 10)]
    public function userDurationData(int $id, int $userId, Request $request): JsonResponse
    {
        [$url, $session] = $this->scope($id, $request);
        $this->durationSubscriptions($session, $url, $userId);

        $duration = (int) $session->getDuration();
        $firstAccess = $this->sessionDuration->getFirstAccess($id, $userId);
        if (null === $firstAccess) {
            $message = \sprintf($this->translator->trans('This user never accessed this session before. The duration is currently set to %s days (from the first access date)'), $duration);
        } else {
            $days = $this->sessionDuration->getDaysLeft($id, $duration, $userId);
            $duration += $this->sessionDuration->getExtraDays($id, $userId);
            $message = \sprintf(
                $this->translator->trans($days > 0
                    ? 'This user\'s first access to the session was on %s. With a session duration of %s days, the end date is scheduled in %s days'
                    : 'This user\'s first access to the session was on %s. With a session duration of %s days, the access to this session already expired on %s'),
                api_convert_and_format_date($firstAccess, DATE_FORMAT_SHORT),
                $duration,
                $days > 0 ? $days : api_convert_and_format_date($firstAccess + $duration * 86400, DATE_FORMAT_SHORT)
            );
        }

        return $this->response(['message' => $message, 'days' => $this->sessionDuration->getExtraDays($id, $userId)]);
    }

    private function saveUserDuration(Session $session, AccessUrl $url, int $userId, array $payload): JsonResponse
    {
        $subscriptions = $this->durationSubscriptions($session, $url, $userId);
        $days = $payload['days'] ?? null;
        if (!\is_int($days) || abs($days) > self::MAX_EXTRA_DAYS) {
            return $this->response(['error' => 'Invalid format'], 422);
        }
        foreach ($subscriptions as $subscription) {
            $subscription->setDuration($days);
        }
        $this->em->flush();

        return $this->response(['success' => true]);
    }

    /**
     * The subscriptions of a learner to a session that lasts a number of days from the first access of each one.
     *
     * @return SessionRelUser[]
     */
    private function durationSubscriptions(Session $session, AccessUrl $url, int $userId): array
    {
        $user = $this->em->find(User::class, $userId);
        if ($session->getDuration() <= 0 || !$user instanceof User || !$this->canManageCourseUser($user, $url)
            || User::SOFT_DELETED === $user->getActive() || !$session->hasUserInSession($user, Session::STUDENT)
        ) {
            throw $this->createAccessDeniedException();
        }

        return $this->em->getRepository(SessionRelUser::class)->findBy(['session' => $session->getId(), 'user' => $userId]);
    }

    /**
     * Null when the platform does not use subscription requests.
     *
     * @return array<string, mixed>|null
     */
    private function subscriptionProperties(Session $session): ?array
    {
        if (!$this->subscriptionSettings->isEnabled()) {
            return null;
        }

        $induction = $session->getInductionSession();

        return [
            'mode' => $session->getSubscriptionRequestMode(),
            'seats' => $session->getSeats(),
            'takenSeats' => $this->subscriptionWorkflow->countTakenSeats($session),
            'teachingHours' => $session->getTeachingHours(),
            'cost' => $session->getCost(),
            'requireInduction' => $this->subscriptionSettings->requiresInduction(),
            'inductionSession' => null === $induction ? null : [
                'id' => $induction->getId(),
                'label' => $induction->getTitle(),
            ],
            'terms' => $this->subscriptionSettings->termsFor($session),
            // Yearly limits of each learner, set for the whole platform. Zero means no limit.
            'maxSessions' => $this->subscriptionSettings->maxSessions(),
            'maxHours' => $this->subscriptionSettings->maxHours(),
            'maxCost' => $this->subscriptionSettings->maxCost(),
        ];
    }

    private function sessionLearner(Session $session, AccessUrl $url, int $userId): User
    {
        $actor = $this->getUser();
        $user = $this->em->find(User::class, $userId);
        if (!$actor instanceof User || (!$this->userHelper->isPlatformAdmin() && !$session->hasUserAsSessionAdmin($actor))
            || !$user instanceof User || !$this->canManageCourseUser($user, $url)
            || User::SOFT_DELETED === $user->getActive()
            || !$session->hasUserInSession($user, Session::STUDENT)) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function userCourseSnapshot(Session $session, AccessUrl $url, User $user): array
    {
        $statuses = [];
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(r.course) AS courseId', 'r.status AS status')
            ->from(SessionRelCourseRelUser::class, 'r')
            ->where('r.session = :session AND r.user = :user')
            ->setParameter('session', (int) $session->getId())
            ->setParameter('user', (int) $user->getId())
            ->getQuery()->getArrayResult()
        ;
        foreach ($rows as $row) {
            $statuses[(int) $row['courseId']][] = (int) $row['status'];
        }
        $courses = [];
        $revision = [];
        $readOnly = 1 !== $session->getUrls()->count();
        foreach ($session->getCourses() as $relation) {
            $course = $relation->getCourse();
            $courseId = (int) $course->getId();
            if (!$this->courseInPortal($course, $url)) {
                $readOnly = true;

                continue;
            }
            $roles = $statuses[$courseId] ?? [];
            sort($roles, SORT_NUMERIC);
            $revision[$courseId] = $roles;
            $courses[] = [
                'id' => $courseId,
                'label' => $course->getTitle().' ('.$course->getVisualCode().')',
                'blocked' => [] === $roles,
                // A tutor or other non-learner relation must never be removed by the learner access form.
                'protected' => [] !== array_diff($roles, [Session::STUDENT]),
            ];
        }
        ksort($revision, SORT_NUMERIC);
        usort($courses, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return [
            'sessionTitle' => $session->getTitle(),
            'userLabel' => $this->nameConventionHelper->getCompleteName($user, true),
            'courses' => $courses,
            'readOnly' => $readOnly,
            'revision' => hash('sha256', json_encode($revision, JSON_THROW_ON_ERROR)),
        ];
    }

    private function saveUserCourses(Session $session, AccessUrl $url, int $userId, array $payload): JsonResponse
    {
        $user = $this->sessionLearner($session, $url, $userId);
        $snapshot = $this->userCourseSnapshot($session, $url, $user);
        if ($snapshot['readOnly'] || ($payload['revision'] ?? null) !== $snapshot['revision']) {
            return $this->response(['error' => 'The selection has changed. Reload before saving.'], 409);
        }
        $courses = array_column($snapshot['courses'], null, 'id');
        $blocked = $this->positiveIds($payload['ids'] ?? null, \count($courses));
        if (array_diff($blocked, array_keys($courses))) {
            throw $this->createAccessDeniedException();
        }
        if (\count($blocked) === \count($courses)) {
            return $this->response(['error' => 'Maybe you want to delete the user, instead of unsubscribing him from all courses...?'], 422);
        }
        $remove = [];
        $add = [];
        foreach ($courses as $courseId => $course) {
            $desired = \in_array($courseId, $blocked, true);
            if ($desired === $course['blocked']) {
                continue;
            }
            if ($course['protected']) {
                throw $this->createAccessDeniedException();
            }
            $relation = $this->courseRelation((int) $session->getId(), $courseId, $url);
            if ($desired) {
                $remove[] = $relation->getCourse();
            } else {
                $add[] = $relation->getCourse();
            }
        }
        $this->em->getConnection()->transactional(function () use ($session, $user, $add, $remove): void {
            foreach ($add as $course) {
                $session->addUserInCourse(Session::STUDENT, $user, $course);
            }
            $this->em->flush();
            // Remove only learner subscriptions, even if a non-participating legacy request assigns a tutor concurrently.
            foreach ($remove as $course) {
                $this->sessionSubscriptions->removeUsersFromCourse([(int) $user->getId()], (int) $course->getId(), (int) $session->getId(), Session::STUDENT);
            }
        });

        return $this->response(['success' => true]);
    }

    #[Route('/admin/session-course-actions-data/{id}/{courseId}/{kind}', name: 'admin_session_course_actions_data', requirements: ['id' => '\d+', 'courseId' => '\d+', 'kind' => 'users|enroll|skills'], methods: ['GET'], priority: 10)]
    public function courseActionsData(int $id, int $courseId, string $kind, Request $request): JsonResponse
    {
        [$url, $session] = $this->scope($id, $request);
        $relation = $this->courseRelation($id, $courseId, $url);
        $base = [
            'sessionTitle' => $session->getTitle(),
            'courseTitle' => $relation->getCourse()->getTitle(),
            'homeUrl' => '/course/'.$courseId.'/home?sid='.$id.'&gid=0',
            'readOnly' => 1 !== $session->getUrls()->count() || !$this->allCoursesInPortal($id, $url),
        ];
        $offset = max(0, min(500000, $request->query->getInt('offset', 0)));
        $limit = max(1, min(100, $request->query->getInt('limit', 20)));
        $query = trim($request->query->getString('q'));
        if (mb_strlen($query) > 150) {
            throw new BadRequestHttpException('Invalid search parameters.');
        }
        if ('skills' === $kind) {
            $this->assertSkillsEnabled();
            $assigned = [];
            foreach ($this->em->getRepository(SkillRelCourse::class)->findBy(['course' => $courseId, 'session' => $id]) as $item) {
                $skill = $item->getSkill();
                if ($skill->getAccessUrlId() !== $url->getId()) {
                    $base['readOnly'] = true;

                    continue;
                }
                $assigned[(int) $skill->getId()] = ['id' => (int) $skill->getId(), 'label' => $skill->getTitle()];
            }
            $qb = $this->em->createQueryBuilder()->from(Skill::class, 's')
                ->where('s.accessUrlId = :portal AND s.acquirable = true')
                ->andWhere('LOWER(s.title) LIKE :query')
                ->setParameter('portal', $url->getId())->setParameter('query', '%'.mb_strtolower($query).'%')
            ;
            $total = (int) (clone $qb)->select('COUNT(s.id)')->getQuery()->getSingleScalarResult();
            $items = $qb->select('s.id AS id', 's.title AS label')->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')
                ->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getArrayResult()
            ;

            return $this->response($base + ['items' => $items, 'total' => $total, 'assigned' => array_values($assigned), 'revision' => $this->revision(array_keys($assigned))]);
        }
        if ('users' === $kind) {
            $sort = $request->query->getString('sort') ?: ($this->nameConventionHelper->isSortedByFirstName() ? 'firstname' : 'lastname');
            $sort = \in_array($sort, ['firstname', 'lastname', 'username', 'status'], true) ? $sort : 'lastname';
            $qb = $this->em->createQueryBuilder()->select('COUNT(DISTINCT u.id)')->from(SessionRelCourseRelUser::class, 'r')
                ->innerJoin('r.user', 'u')->innerJoin('u.portals', 'p')
                ->where('r.session = :session AND r.course = :course AND p.url = :portal AND r.status IN (:statuses)')
                ->setParameter('session', $id)->setParameter('course', $courseId)->setParameter('portal', $url->getId())
                ->setParameter('statuses', [Session::STUDENT, Session::COURSE_COACH])
            ;
            $total = (int) $qb->getQuery()->getSingleScalarResult();
            $items = $this->sessionCourseUserRepository->getPageByUrl($id, $courseId, (int) $url->getId(), $sort, 'desc' === $request->query->getString('direction'), $limit, $offset);
            foreach ($items as &$item) {
                $user = $this->em->find(User::class, $item['user_id']);
                $item['id'] = $item['user_id'];
                $item['canRemove'] = $user instanceof User && $this->canManageCourseUser($user, $url)
                    && (Session::COURSE_COACH !== $item['course_status'] || $user->isTeacher());
            }
            unset($item);

            return $this->response($base + ['items' => $items, 'total' => $total, 'firstNameFirst' => $this->nameConventionHelper->isFirstNameFirst(), 'defaultSort' => $this->nameConventionHelper->isSortedByFirstName() ? 'firstname' : 'lastname']);
        }
        $current = $this->sessionCourseUserRepository->getUserIds($id, $courseId, Session::STUDENT);
        $assigned = [];
        $official = 'true' === $this->settingsManager->getSetting('display.order_user_list_by_official_code', true);
        foreach ($current as $userId) {
            $user = $this->em->find(User::class, $userId);
            if (!$user instanceof User || !$this->userInPortal($user, $url)) {
                continue;
            }
            $assigned[] = ['id' => $userId, 'label' => $this->pickerLabel($user, $official), 'protected' => !$this->canManageCourseUser($user, $url)];
        }
        $limited = 'true' === $this->settingsManager->getSetting('session.session_course_users_subscription_limited_to_session_users', true);
        $qb = $this->em->createQueryBuilder()->from(User::class, 'u')
            ->innerJoin('u.portals', 'p')->where('p.url = :portal AND u.status NOT IN (:excludedStatuses) AND u.active <> :deleted')
            ->setParameter('portal', $url->getId())->setParameter('excludedStatuses', [User::ANONYMOUS, User::ROLE_FALLBACK, DRH])
            ->setParameter('deleted', User::SOFT_DELETED)
        ;
        if ($this->restrictCourseUsers()) {
            $qb->andWhere('u.creatorId = :creator')->setParameter('creator', $this->userHelper->getCurrentId());
        }
        if ($limited) {
            $qb->andWhere('EXISTS (SELECT sr.id FROM '.SessionRelUser::class.' sr WHERE sr.user = u AND sr.session = :session AND sr.relationType = :student)')
                ->setParameter('session', $id)->setParameter('student', Session::STUDENT)
            ;
        }
        if ([] !== $current) {
            $qb->andWhere('u.id NOT IN (:current)')->setParameter('current', $current);
        }
        $qb->andWhere('(LOWER(u.firstname) LIKE :query OR LOWER(u.lastname) LIKE :query OR LOWER(u.username) LIKE :query OR LOWER(u.officialCode) LIKE :query)')
            ->setParameter('query', '%'.mb_strtolower($query).'%')
        ;
        $letter = $request->query->getString('letter');
        if ('' !== $letter) {
            if (!preg_match('/^\p{L}$/u', $letter)) {
                throw new BadRequestHttpException('Invalid search parameters.');
            }
            $qb->andWhere('LOWER(u.lastname) LIKE :letter')->setParameter('letter', mb_strtolower($letter).'%');
        }
        if ($request->query->getBoolean('withoutSession')) {
            $qb->andWhere('NOT EXISTS (SELECT ns.id FROM '.SessionRelUser::class.' ns WHERE ns.user = u)');
        }
        $filtered = $this->userExtraFieldFilter->getUserIds($request->query->all());
        if (null !== $filtered) {
            $qb->andWhere('u.id IN (:filtered)')->setParameter('filtered', $filtered ?: [0]);
        }
        $total = (int) (clone $qb)->select('COUNT(DISTINCT u.id)')->getQuery()->getSingleScalarResult();
        if ($official) {
            $qb->addOrderBy('u.officialCode', 'ASC');
        }
        $items = [];
        foreach ($qb->select('u')->addOrderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC')->addOrderBy('u.id', 'ASC')
            ->setFirstResult($offset)->setMaxResults($limit)->getQuery()->getResult() as $user) {
            $items[] = ['id' => (int) $user->getId(), 'label' => $this->pickerLabel($user, $official)];
        }

        return $this->response($base + ['items' => $items, 'total' => $total, 'assigned' => $assigned, 'revision' => $this->revision($current), 'limited' => $limited, 'filters' => $this->courseUserFilters((int) $url->getId())]);
    }

    #[Route('/admin/session-course-export/{id}/{courseId}', name: 'admin_session_course_export', requirements: ['id' => '\d+', 'courseId' => '\d+'], methods: ['GET'], priority: 10)]
    public function exportCourseUsers(int $id, int $courseId, Request $request, UserExportService $export): StreamedResponse
    {
        [$url] = $this->scope($id, $request);
        $this->courseRelation($id, $courseId, $url);

        return $this->exportUsers($url, $id, $courseId, $export);
    }

    #[Route('/admin/session-users-export/{id}', name: 'admin_session_users_export', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function exportSessionUsers(int $id, Request $request, UserExportService $export): StreamedResponse
    {
        [$url] = $this->scope($id, $request);

        return $this->exportUsers($url, $id, 0, $export);
    }

    private function exportUsers(AccessUrl $url, int $id, int $courseId, UserExportService $export): StreamedResponse
    {
        $portal = (int) $url->getId();
        $export->assertScope($portal, $courseId, $id);
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $fields = $export->fields();
        $stream = tmpfile();
        if (false === $stream) {
            throw new RuntimeException('Unable to open a private temporary export file.');
        }

        try {
            UserExportFile::writeCsv($stream, $export->columns($fields), $export->rows($url, $portal, $courseId, $id, $fields), true);
            if (!fflush($stream) || !rewind($stream)) {
                throw new RuntimeException('Unable to prepare export for download.');
            }
        } catch (Throwable $exception) {
            fclose($stream);

            throw $exception;
        }
        $response = new StreamedResponse(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="export_users_session_'.$id.($courseId > 0 ? '_course_'.$courseId : '').'.csv"');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function restrictCourseUsers(): bool
    {
        return !$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_SESSION_MANAGER')
            && 'true' === $this->settingsManager->getSetting('session.prevent_session_admins_to_manage_all_users', true);
    }

    private function canManageCourseUser(User $user, AccessUrl $url): bool
    {
        return $this->userInPortal($user, $url) && (!$this->restrictCourseUsers() || $user->getCreatorId() === $this->userHelper->getCurrentId());
    }

    private function pickerLabel(User $user, bool $official): string
    {
        return ($official ? ($user->getOfficialCode() ?: '?').' - ' : '').$user->getLastname().' '.$user->getFirstname().' ('.$user->getUsername().')';
    }

    /**
     * @return list<array{name: string, label: string, options: list<array{value: string, label: string}>}>
     */
    private function courseUserFilters(int $accessUrlId): array
    {
        return array_map(
            fn (array $field): array => [
                'name' => 'field_'.$field['variable'],
                'label' => $field['label'],
                'options' => $this->userExtraFieldFilter->getOptions($field, $accessUrlId),
            ],
            $this->userExtraFieldFilter->getFields()
        );
    }

    private function revision(array $ids): string
    {
        $ids = array_map('intval', $ids);
        sort($ids, SORT_NUMERIC);

        return hash('sha256', implode(',', $ids));
    }

    private function assertSkillsEnabled(): void
    {
        if ('true' !== $this->settingsManager->getSetting('skill.allow_skill_rel_items', true)) {
            throw $this->createAccessDeniedException();
        }
    }

    private function saveCourseAction(string $action, SessionRelCourse $relation, Session $session, AccessUrl $url, array $payload): JsonResponse
    {
        $id = (int) $session->getId();
        $course = $relation->getCourse();
        $courseId = (int) $course->getId();
        if ('course-skills' === $action) {
            $this->assertSkillsEnabled();
            $existing = [];
            foreach ($this->em->getRepository(SkillRelCourse::class)->findBy(['session' => $id, 'course' => $courseId]) as $item) {
                $skill = $item->getSkill();
                if ($skill->getAccessUrlId() !== $url->getId()) {
                    throw $this->createAccessDeniedException();
                }
                $existing[(int) $skill->getId()][] = $item;
            }
            if (($payload['revision'] ?? null) !== $this->revision(array_keys($existing))) {
                return $this->response(['error' => 'The selection has changed. Reload before saving.'], 409);
            }
            $ids = $this->positiveIds($payload['ids'] ?? null, 10000);
            $new = [];
            foreach (array_diff($ids, array_keys($existing)) as $skillId) {
                $skill = $this->em->find(Skill::class, $skillId);
                if (!$skill instanceof Skill || !$skill->isAcquirable() || $skill->getAccessUrlId() !== $url->getId()) {
                    throw $this->createAccessDeniedException();
                }
                $new[] = $skill;
            }
            foreach (array_diff(array_keys($existing), $ids) as $skillId) {
                foreach ($existing[$skillId] as $item) {
                    $this->em->remove($item);
                }
            }
            foreach ($new as $skill) {
                $this->em->persist((new SkillRelCourse())->setCourse($course)->setSession($session)->setSkill($skill));
            }
            $this->em->flush();

            return $this->response(['success' => true]);
        }
        if ('course-student-remove' === $action) {
            $userId = $payload['userId'] ?? null;
            if (!\is_int($userId) || $userId <= 0 || !$this->userHelper->isPlatformAdmin()) {
                throw $this->createAccessDeniedException();
            }
            $user = $this->em->find(User::class, $userId);
            $actor = $this->getUser();
            if (!$user instanceof User || !$actor instanceof User || !$this->canManageCourseUser($user, $url)
                || \in_array($user->getStatus(), [User::ANONYMOUS, User::ROLE_FALLBACK], true)
                || User::SOFT_DELETED === $user->getActive()
                || !Container::getAccessUrlScopeHelper()->canManageAccount($actor, $user)
                || ($this->userHelper->hasRole('ROLE_STUDENT_BOSS') && !$this->userRepository->isUserBossOfStudent($userId, $this->userHelper->getCurrentId()))
                || (1 !== $user->getPortals()->count() && !($actor instanceof User && $actor->isSuperAdmin() && Container::getAccessUrlScopeHelper()->isUnrestricted($actor)))
                || !\in_array(Session::STUDENT, $this->sessionCourseUserRepository->getUserStatuses($id, $courseId, $userId), true)
            ) {
                throw $this->createAccessDeniedException();
            }
            $this->em->getConnection()->transactional(function () use ($id, $courseId, $userId): void {
                $this->sessionSubscriptions->removeUsersFromCourse([$userId], $courseId, $id, Session::STUDENT);
            });

            return $this->response(['success' => true]);
        }
        if ('course-users-remove' === $action) {
            $ids = $this->positiveIds($payload['ids'] ?? null, 200);
            $statuses = [];
            foreach ($ids as $userId) {
                $user = $this->em->find(User::class, $userId);
                $roles = $this->sessionCourseUserRepository->getUserStatuses($id, $courseId, $userId);
                if (!$user instanceof User || !$this->canManageCourseUser($user, $url) || [] === $roles
                    || array_diff($roles, [Session::STUDENT, Session::COURSE_COACH])
                    || (\in_array(Session::COURSE_COACH, $roles, true) && !$user->isTeacher())) {
                    throw $this->createAccessDeniedException();
                }
                $statuses[$userId] = $roles;
            }
            $this->em->getConnection()->transactional(function () use ($statuses, $id, $courseId): void {
                foreach ($statuses as $userId => $roles) {
                    if (\in_array(Session::COURSE_COACH, $roles, true) && !$this->sessionSubscriptions->removeCourseCoach($userId, $courseId, $id)) {
                        throw new RuntimeException('Unable to remove the course tutor.');
                    }
                    if (\in_array(Session::STUDENT, $roles, true)) {
                        $this->sessionSubscriptions->removeUsersFromCourse([$userId], $courseId, $id, Session::STUDENT);
                    }
                }
            });

            return $this->response(['success' => true]);
        }
        $current = $this->sessionCourseUserRepository->getUserIds($id, $courseId, Session::STUDENT);
        if (($payload['revision'] ?? null) !== $this->revision($current)) {
            return $this->response(['error' => 'The selection has changed. Reload before saving.'], 409);
        }
        $added = $this->positiveIds($payload['added'] ?? null, 200);
        $removed = $this->positiveIds($payload['removed'] ?? null, 200);
        if (array_intersect($added, $removed) || array_diff($removed, $current) || array_intersect($added, $current)) {
            throw new BadRequestHttpException('Invalid selection.');
        }
        $limited = 'true' === $this->settingsManager->getSetting('session.session_course_users_subscription_limited_to_session_users', true);
        $sessionStudents = array_fill_keys($this->sessions->getStudentIds($id), true);
        foreach (array_merge($added, $removed) as $userId) {
            $user = $this->em->find(User::class, $userId);
            if (!$user instanceof User || !$this->canManageCourseUser($user, $url)) {
                throw $this->createAccessDeniedException();
            }
            if (\in_array($userId, $added, true) && (\in_array($user->getStatus(), [User::ANONYMOUS, User::ROLE_FALLBACK, DRH], true)
                || User::SOFT_DELETED === $user->getActive() || ($limited && !isset($sessionStudents[$userId])))) {
                throw $this->createAccessDeniedException();
            }
        }
        if ([] !== $added && !$this->userHelper->isPlatformAdmin() && $this->courseUserLimitHelper->wouldExceed($courseId, $added)) {
            return $this->response(['error' => $this->courseUserLimitHelper->getExceededMessage($courseId)], 409);
        }
        // Do not replace the students with a delta: it would remove unrelated students.
        // Only new session students need the legacy session registration/notification process.
        $this->em->getConnection()->transactional(function () use ($added, $removed, $sessionStudents, $limited, $id, $courseId): void {
            if ([] !== $added) {
                $newSessionStudents = array_values(array_diff($added, array_keys($sessionStudents)));
                if (!$limited && [] !== $newSessionStudents && !$this->sessionSubscriptions->subscribeStudents($id, $newSessionStudents, inAllCourses: false)) {
                    throw new RuntimeException('Session subscription failed.');
                }
                // The legacy session registration writes through DBAL. Reload the identity map before ORM enrollment.
                if (!$limited && [] !== $newSessionStudents) {
                    $this->em->clear();
                }
                if (null !== $this->sessionSubscriptions->subscribeStudentsToCourse($added, $courseId, $id)) {
                    throw new RuntimeException('Course subscription failed.');
                }
            }
            if ([] !== $removed) {
                $this->sessionSubscriptions->removeUsersFromCourse($removed, $courseId, $id, Session::STUDENT);
            }
            $actual = $this->sessionCourseUserRepository->getUserIds($id, $courseId, Session::STUDENT);
            if (array_diff($added, $actual) || array_intersect($removed, $actual)) {
                throw new RuntimeException('The requested course subscriptions were not saved.');
            }
        });

        return $this->response(['success' => true]);
    }

    private function courseRelation(int $id, int $courseId, AccessUrl $url): SessionRelCourse
    {
        $relation = $this->em->getRepository(SessionRelCourse::class)->findOneBy(['session' => $id, 'course' => $courseId]);
        if (!$relation instanceof SessionRelCourse || !$this->courseInPortal($relation->getCourse(), $url)) {
            throw $this->createAccessDeniedException();
        }

        return $relation;
    }

    private function allCoursesInPortal(int $id, AccessUrl $url): bool
    {
        foreach ($this->em->getRepository(SessionRelCourse::class)->findBy(['session' => $id]) as $relation) {
            if (!$this->courseInPortal($relation->getCourse(), $url)) {
                return false;
            }
        }

        return true;
    }

    private function courseSettings(SessionRelCourse $relation, AccessUrl $url): array
    {
        $room = $relation->getRoom();
        $roomId = (int) ($room?->getId() ?? 0);
        $foreignRoom = null !== $room && $room->getBranch()?->getUrl()?->getId() !== $url->getId();
        $foreign = $foreignRoom;
        $ids = $this->sessionCourseUserRepository->getUserIds((int) $relation->getSession()->getId(), (int) $relation->getCourse()->getId(), Session::COURSE_COACH);
        sort($ids, SORT_NUMERIC);
        $editable = [];
        $protected = [];
        $restricted = !$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_TEACHER');
        foreach ($ids as $userId) {
            $user = $this->em->find(User::class, $userId);
            if (!$user instanceof User || !$this->userInPortal($user, $url)) {
                $foreign = true;

                continue;
            }
            $entry = ['id' => $userId, 'label' => $this->nameConventionHelper->getCompleteName($user, true)];
            if (!$user->isTeacher() || ($restricted && $userId !== $this->userHelper->getCurrentId())) {
                $protected[] = $entry;
            } else {
                $editable[] = $entry;
            }
        }

        return [
            'roomId' => $roomId,
            'editable' => $editable,
            'protected' => $protected,
            'foreign' => $foreign,
            'foreignRoom' => $foreignRoom,
            'revision' => hash('sha256', json_encode([$roomId, $ids], JSON_THROW_ON_ERROR)),
        ];
    }

    private function positiveIds(mixed $values, int $max): array
    {
        if (!\is_array($values) || !array_is_list($values) || \count($values) > $max) {
            throw new BadRequestHttpException('Invalid selection.');
        }
        foreach ($values as $value) {
            if (!\is_int($value) || $value <= 0) {
                throw new BadRequestHttpException('Invalid selection.');
            }
        }

        return array_values(array_unique($values));
    }

    private function saveCourseSettings(int $id, int $courseId, AccessUrl $url, array $payload): JsonResponse
    {
        $relation = $this->courseRelation($id, $courseId, $url);
        $settings = $this->courseSettings($relation, $url);
        if ($settings['foreign']) {
            throw $this->createAccessDeniedException();
        }
        $roomId = $payload['roomId'] ?? null;
        $revision = $payload['revision'] ?? null;
        $ids = $this->positiveIds($payload['tutorIds'] ?? null, 2000);
        if (!\is_int($roomId) || $roomId < 0 || !\is_string($revision)) {
            throw new BadRequestHttpException('Invalid selection.');
        }
        if (!hash_equals($settings['revision'], $revision)) {
            return $this->response(['error' => 'The course was modified. Reload the page before saving.'], 409);
        }
        $room = $roomId ? $this->em->find(Room::class, $roomId) : null;
        if ($roomId && (!$room instanceof Room || $room->getBranch()?->getUrl()?->getId() !== $url->getId())) {
            throw $this->createAccessDeniedException();
        }
        $current = array_column($settings['editable'], 'id');
        $protected = array_column($settings['protected'], 'id');
        // Protected tutors are never removed by a selection in the editable list.
        $ids = array_values(array_diff($ids, $protected));
        $added = array_diff($ids, $current);
        $removed = array_diff($current, $ids);
        $restricted = !$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_TEACHER');
        foreach ($added as $userId) {
            $user = $this->em->find(User::class, $userId);
            if (!$user instanceof User || !$user->isActive() || 1 !== $user->getStatus() || !$user->isTeacher()
                || !$this->userInPortal($user, $url) || ($restricted && $userId !== $this->userHelper->getCurrentId())
            ) {
                throw $this->createAccessDeniedException();
            }
            foreach ($this->em->getRepository(SessionRelCourseRelUser::class)->findBy(['session' => $id, 'course' => $courseId, 'user' => $userId]) as $subscription) {
                if (!\in_array($subscription->getStatus(), [Session::STUDENT, Session::COURSE_COACH], true)) {
                    throw $this->createAccessDeniedException();
                }
            }
        }
        $portalId = (int) $url->getId();
        $this->em->getConnection()->transactional(function () use ($id, $courseId, $roomId, $portalId, $added, $removed): void {
            foreach ($added as $userId) {
                if (!$this->sessionSubscriptions->assignCourseCoach($userId, $courseId, $id)) {
                    throw new RuntimeException('Course tutor assignment failed.');
                }
            }
            foreach ($removed as $userId) {
                if (!$this->sessionSubscriptions->removeCourseCoach($userId, $courseId, $id)) {
                    throw new RuntimeException('Course tutor removal failed.');
                }
            }
            // The legacy assignment method may clear the EntityManager. Resolve the relation again before saving the room.
            $portal = $this->em->find(AccessUrl::class, $portalId);
            if (!$portal instanceof AccessUrl) {
                throw new RuntimeException('Portal no longer exists.');
            }
            $relation = $this->courseRelation($id, $courseId, $portal);
            $room = $roomId ? $this->em->find(Room::class, $roomId) : null;
            if ($roomId && (!$room instanceof Room || $room->getBranch()?->getUrl()?->getId() !== $portalId)) {
                throw $this->createAccessDeniedException();
            }
            $relation->setRoom($room);
            $this->em->flush();
        });

        return $this->response(['success' => true]);
    }

    private function scope(int $id, Request $request): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->sessionAccessHelper->canManageId($id)
        ) {
            throw $this->createAccessDeniedException();
        }
        $session = $this->em->find(Session::class, $id);
        if ($session instanceof Session && $session->getUrls()->exists(static fn (int $key, $relation): bool => $relation->getUrl()?->getId() === $url->getId())) {
            return [$url, $session];
        }

        throw $this->createAccessDeniedException();
    }

    private function userInPortal(User $user, AccessUrl $url): bool
    {
        return $user->getPortals()->exists(static fn (int $key, $relation): bool => $relation->getUrl()?->getId() === $url->getId());
    }

    private function courseInPortal(Course $course, AccessUrl $url): bool
    {
        return $course->getUrls()->exists(static fn (int $key, $relation): bool => $relation->getUrl()?->getId() === $url->getId());
    }

    private function profileUrl(User $user, AccessUrl $url, int $sessionId): ?string
    {
        $userId = (int) $user->getId();
        $isBoss = $this->userHelper->hasRole('ROLE_STUDENT_BOSS');
        if ($isBoss && !$this->userRepository->isUserBossOfStudent($userId, $this->userHelper->getCurrentId())) {
            return null;
        }
        if ($this->userHelper->isPlatformAdmin() && $this->userInPortal($user, $url)) {
            return '/admin/user-information/'.$userId.'?'.http_build_query(['id_session' => $sessionId]);
        }

        return $isBoss ? '/main/admin/user_information.php?user_id='.$userId : null;
    }

    private function names(iterable $people, AccessUrl $url, int $sessionId): array
    {
        $result = [];
        foreach ($people as $user) {
            if ($this->userInPortal($user, $url)) {
                $result[] = ['id' => (int) $user->getId(), 'label' => $this->nameConventionHelper->getCompleteName($user, true), 'profileUrl' => $this->profileUrl($user, $url, $sessionId)];
            }
        }

        return $result;
    }

    private function relatedSessions(array $items, AccessUrl $url): array
    {
        $result = [];
        foreach ($items as $item) {
            $id = (int) ($item['id'] ?? 0);
            if ($id <= 0 || !$this->sessionAccessHelper->canManageId($id)) {
                continue;
            }
            $session = $this->em->find(Session::class, $id);
            if ($session instanceof Session && $session->getUrls()->exists(static fn (int $key, $relation): bool => $relation->getUrl()?->getId() === $url->getId())) {
                $result[] = ['id' => $id, 'label' => $session->getTitle()];
            }
        }

        return $result;
    }

    private function formatMinutes(int $minutes): string
    {
        return \sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
