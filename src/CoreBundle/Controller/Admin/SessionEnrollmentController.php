<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UsergroupRelSession;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\SessionResubscriptionEvent;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CourseUserLimitHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\SessionUserImportUsernameHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\CourseRelUserRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Admin\SessionMembershipImportFile;
use Chamilo\CoreBundle\Service\Enrollment\CourseSubscriptionWriter;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Service\Session\SessionCourseAdder;
use Chamilo\CoreBundle\Settings\SettingsManager;
use CourseCategory;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Resubscription;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;
use UserGroupModel;

use const COURSEMANAGER;
use const SORT_STRING;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
final class SessionEnrollmentController extends AbstractController
{
    private const array USER_ROLES = ['ROLE_STUDENT', 'ROLE_TEACHER', 'ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'];
    private const int MAX_SELECTION = 200;
    private const int PAGE_SIZE = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly CourseRepository $courses,
        private readonly UserRepository $users,
        private readonly EventDispatcherInterface $events,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly CourseUserLimitHelper $courseUserLimitHelper,
        private readonly CourseRelUserRepository $courseUserRepository,
        private readonly SessionRelCourseRelUserRepository $sessionCourseUserRepository,
        private readonly SessionSubscriptionWriter $sessionSubscriptions,
        private readonly CourseSubscriptionWriter $courseSubscriptions,
        private readonly SessionRepository $sessionRepository,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly SessionCourseAdder $sessionCourseAdder,
    ) {}

    #[Route('/admin/session-enrollment-data/{id}/{kind}', name: 'admin_session_enrollment_data', requirements: ['id' => '\d+', 'kind' => 'courses|users|classes'], methods: ['GET'], priority: 10)]
    public function data(int $id, string $kind, Request $request): JsonResponse
    {
        [$actor, $url, $session] = $this->scope($id, $request);
        if ('classes' === $kind && !$this->userHelper->isPlatformAdmin()) {
            throw $this->createAccessDeniedException();
        }
        $query = trim($request->query->getString('q'));
        $page = $request->query->getInt('page', 1);
        if (mb_strlen($query) > 150 || $page < 1 || $page > 10000) {
            throw new BadRequestHttpException('Invalid search parameters.');
        }

        $qb = match ($kind) {
            'courses' => $this->courseQuery($actor, $url),
            'classes' => $this->classQuery($url),
            default => $this->userQuery($actor, $url),
        };
        if ('courses' === $kind) {
            $qb->andWhere('NOT EXISTS (SELECT existing.id FROM '.SessionRelCourse::class.' existing WHERE existing.session = :session AND existing.course = c)');
            $qb->andWhere('(LOWER(c.title) LIKE :query OR LOWER(c.code) LIKE :query)')
                ->setParameter('query', '%'.mb_strtolower($query).'%')
            ;
            $qb->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC');
        } elseif ('classes' === $kind) {
            $qb->andWhere('NOT EXISTS (SELECT existing.id FROM '.UsergroupRelSession::class.' existing WHERE existing.session = :session AND existing.usergroup = g)')
                ->andWhere('LOWER(g.title) LIKE :query')->setParameter('query', '%'.mb_strtolower($query).'%')
                ->orderBy('g.title', 'ASC')->addOrderBy('g.id', 'ASC')
            ;
        } else {
            $qb->andWhere('NOT EXISTS (SELECT existing.id FROM '.SessionRelUser::class.' existing WHERE existing.session = :session AND existing.user = u AND existing.relationType = :student)')
                ->setParameter('student', Session::STUDENT)
            ;
            $qb->andWhere('(LOWER(u.firstname) LIKE :query OR LOWER(u.lastname) LIKE :query OR LOWER(u.username) LIKE :query OR LOWER(u.email) LIKE :query OR LOWER(u.officialCode) LIKE :query OR LOWER(CONCAT(u.firstname, CONCAT(\' \', u.lastname))) LIKE :query)')
                ->setParameter('query', '%'.mb_strtolower($query).'%')
            ;
            if ('true' === $this->settingsManager->getSetting('display.order_user_list_by_official_code', true)) {
                $qb->orderBy('u.officialCode', 'ASC')->addOrderBy('u.lastname', 'ASC');
            } else {
                $qb->orderBy('u.lastname', 'ASC');
            }
            $qb->addOrderBy('u.firstname', 'ASC')->addOrderBy('u.username', 'ASC')->addOrderBy('u.id', 'ASC');
        }
        $qb->setParameter('session', $session->getId());
        $entities = $qb->setFirstResult(($page - 1) * self::PAGE_SIZE)->setMaxResults(self::PAGE_SIZE + 1)->getQuery()->getResult();
        $items = [];
        foreach (\array_slice($entities, 0, self::PAGE_SIZE) as $entity) {
            $label = match (true) {
                $entity instanceof Course => $entity->getTitleAndCode(),
                $entity instanceof Usergroup => $entity->getTitle(),
                default => $entity->getFullNameWithUsername(),
            };
            if ($entity instanceof User && 'true' === $this->settingsManager->getSetting('display.order_user_list_by_official_code', true)) {
                $label = ($entity->getOfficialCode() ?: '?').' - '.$label;
            }
            $items[] = ['id' => $entity->getId(), 'label' => $label];
        }

        $existing = match ($kind) {
            'courses' => $session->getCourses()->count(),
            'classes' => (int) $this->em->createQueryBuilder()->select('COUNT(r.id)')->from(UsergroupRelSession::class, 'r')
                ->innerJoin('r.usergroup', 'g')->innerJoin('g.urls', 'portal')->where('r.session = :session AND portal.url = :portal AND g.groupType = :type')
                ->setParameter('session', $id)->setParameter('portal', (int) $url->getId())->setParameter('type', Usergroup::NORMAL_CLASS)->getQuery()->getSingleScalarResult(),
            default => $session->getStudentSubscriptions()->count(),
        };

        return $this->response([
            'title' => $session->getTitle(),
            'items' => $items,
            'hasMore' => \count($entities) > self::PAGE_SIZE,
            'existingCount' => $existing,
            'canEnrollClasses' => $this->userHelper->isPlatformAdmin(),
            'readOnly' => 1 !== $session->getUrls()->count(),
        ]);
    }

    #[Route('/admin/session-user-import-data/{id}', name: 'admin_session_user_import_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function importData(int $id, Request $request): JsonResponse
    {
        [, $url, $session] = $this->scope($id, $request);
        $readOnly = 1 !== $session->getUrls()->count();
        foreach ($session->getCourses() as $relation) {
            $readOnly = $readOnly || !$this->courseInPortal((int) $relation->getCourse()->getId(), $url);
        }

        return $this->response(['title' => $session->getTitle(), 'readOnly' => $readOnly]);
    }

    #[Route('/admin/session-user-import-data/{id}', name: 'admin_session_user_import_save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function importUsers(int $id, Request $request): JsonResponse
    {
        [$actor, $url, $session] = $this->scope($id, $request);
        if (1 !== $session->getUrls()->count()) {
            return $this->response(['error' => 'Shared sessions cannot be modified from this form.'], 409);
        }
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->response(['error' => 'Please select a CSV file to import.'], 422);
        }

        try {
            $rows = SessionMembershipImportFile::read($file->getPathname());
        } catch (InvalidArgumentException $exception) {
            return $this->response(['error' => $exception->getMessage()], 422);
        }
        $ids = [];
        $errors = [];
        foreach ($rows as $index => $row) {
            if (!array_filter($row, static fn (string $cell): bool => '' !== trim($cell))) {
                continue;
            }
            $username = SessionUserImportUsernameHelper::fromCsvRow($row);
            $matches = null === $username ? [] : $this->userQuery($actor, $url)
                ->andWhere('u.username = :username')->setParameter('username', $username)
                ->setMaxResults(2)->getQuery()->getResult()
            ;
            if (1 !== \count($matches)) {
                $errors[] = ['line' => $index + 2, 'error' => 'Invalid user or course selection.'];

                continue;
            }
            $ids[] = (int) $matches[0]->getId();
        }
        if ([] !== $errors || [] === $ids) {
            return $this->response(['error' => 'Invalid selection.', 'errors' => $errors], 422);
        }
        $restore = $request->request->getString('restore_courses', '0');
        if (!\in_array($restore, ['0', '1'], true)) {
            throw new BadRequestHttpException('Invalid import options.');
        }

        return $this->saveSelection($id, 'users', $actor, $url, $session, ['ids' => array_values(array_unique($ids))], '1' === $restore, true);
    }

    #[Route('/admin/session-enrollment-data/{id}/{kind}', name: 'admin_session_enrollment_save', requirements: ['id' => '\d+', 'kind' => 'courses|users|classes'], methods: ['POST'], priority: 10)]
    public function save(int $id, string $kind, Request $request): JsonResponse
    {
        [$actor, $url, $session] = $this->scope($id, $request);
        if ('classes' === $kind && !$this->userHelper->isPlatformAdmin()) {
            throw $this->createAccessDeniedException();
        }
        if (1 !== $session->getUrls()->count()) {
            return $this->response(['error' => 'Shared sessions cannot be modified from this form.'], 409);
        }

        try {
            $payload = $request->toArray();
        } catch (Throwable $exception) {
            throw new BadRequestHttpException('Invalid selection.', $exception);
        }

        return $this->saveSelection($id, $kind, $actor, $url, $session, $payload);
    }

    private function saveSelection(int $id, string $kind, User $actor, AccessUrl $url, Session $session, array $payload, bool $restoreCourses = false, bool $csvImport = false): JsonResponse
    {
        $ids = $payload['ids'] ?? null;
        if (!\is_array($ids) || !array_is_list($ids) || \count($ids) > self::MAX_SELECTION) {
            throw new BadRequestHttpException('Invalid selection.');
        }
        foreach ($ids as $selectedId) {
            if (!\is_int($selectedId) || $selectedId <= 0) {
                throw new BadRequestHttpException('Invalid selection.');
            }
        }
        $ids = array_values(array_unique($ids));
        $flags = [];
        foreach (['copyEvaluation', 'copyTeachers', 'importAssignments'] as $flag) {
            $flags[$flag] = $payload[$flag] ?? false;
            if (!\is_bool($flags[$flag])) {
                throw new BadRequestHttpException('Invalid import options.');
            }
        }
        if ('courses' !== $kind && \in_array(true, $flags, true)) {
            throw new BadRequestHttpException('Invalid import options.');
        }
        if ([] === $ids) {
            return $this->response(['added' => 0]);
        }

        // Serialize the two wizard steps for this session. Other legacy entrypoints do not take this lock.
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $key = hash('sha256', 'chamilo:session-enrollment:'.($mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams())).':'.$id);
        $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
        $acquired = $mysql ? 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
        if (!$acquired) {
            return $this->response(['error' => 'Another session enrollment is in progress. Please try again later.'], 409);
        }

        try {
            if ('classes' === $kind) {
                return $this->addClasses($id, $ids, $url, $session);
            }
            $qb = 'courses' === $kind ? $this->courseQuery($actor, $url) : $this->userQuery($actor, $url);
            $alias = 'courses' === $kind ? 'c' : 'u';
            $entities = $qb->andWhere($alias.'.id IN (:ids)')->setParameter('ids', $ids, ArrayParameterType::INTEGER)->getQuery()->getResult();
            if (\count($entities) !== \count($ids)) {
                return $this->response(['error' => 'Invalid user or course selection.'], 403);
            }
            // Read the relation IDs again under the lock. Do not resend existing subscriptions or copy resources twice.
            $existing = $this->relationIds($id, $kind);
            $pending = array_values(array_diff($ids, $existing));
            $newUsers = $pending;
            if ($restoreCourses) {
                // The legacy CSV also restores missing course subscriptions of existing session learners.
                // Keep this explicit and never create a student subscription over an existing tutor relation.
                foreach ($session->getCourses() as $relation) {
                    $courseId = (int) $relation->getCourse()->getId();
                    $pending = array_values(array_unique(array_merge($pending, array_diff($ids, $this->courseStudentIds($id, $courseId)))));
                }
            }
            if ([] === $pending) {
                return $this->response($restoreCourses ? ['added' => 0, 'restored' => 0] : ['added' => 0]);
            }
            if ('courses' === $kind) {
                // Adding a course also enrolls the existing session students. Validate their portal before any write.
                $students = $this->relationIds($id, 'users');
                if (!$this->allUsersInPortal($students, $url)) {
                    return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
                }
                foreach ($entities as $course) {
                    if (!\in_array($course->getId(), $pending, true)) {
                        continue;
                    }
                    if ($flags['copyTeachers']) {
                        $teachers = $this->courseUserRepository->getTeacherIds((int) $course->getId());
                        if (!$this->allUsersInPortal($teachers, $url)) {
                            return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
                        }
                    }
                    if (!$this->userHelper->isPlatformAdmin() && $this->courseUserLimitHelper->wouldExceed((int) $course->getId(), $students)) {
                        return $this->response(['error' => $this->courseUserLimitHelper->getExceededMessage((int) $course->getId())], 409);
                    }
                }
                $success = $this->sessionCourseAdder->add($id, $pending, $flags['copyEvaluation'], $flags['copyTeachers'], $flags['importAssignments']);
            } else {
                // Session subscriptions also enroll users into every course already attached to the session.
                foreach ($session->getCourses() as $relation) {
                    $course = $relation->getCourse();
                    if (!$this->courseInPortal((int) $course->getId(), $url)) {
                        return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
                    }
                    if ($csvImport) {
                        $missing = array_diff($pending, $this->courseStudentIds($id, (int) $course->getId()));
                        foreach ($missing as $userId) {
                            if (null !== $this->em->getRepository(SessionRelCourseRelUser::class)->findOneBy(['session' => $id, 'course' => $course->getId(), 'user' => $userId])) {
                                return $this->response(['error' => 'Invalid user or course selection.'], 409);
                            }
                        }
                    }
                    if (!$this->userHelper->isPlatformAdmin() && $this->courseUserLimitHelper->wouldExceed((int) $course->getId(), $pending)) {
                        return $this->response(['error' => $this->courseUserLimitHelper->getExceededMessage((int) $course->getId())], 409);
                    }
                }
                if (null !== $denial = $this->validateResubscription($pending, $id)) {
                    return $denial;
                }
                $success = $this->sessionSubscriptions->subscribeStudents($id, $pending);
            }
            if (!$success) {
                throw new RuntimeException('The session enrollment operation did not complete.');
            }

            $registered = $this->relationIds($id, $kind);
            if (array_diff($pending, $registered)) {
                throw new RuntimeException('Some requested session relations were not created.');
            }

            if ($csvImport) {
                foreach ($session->getCourses() as $relation) {
                    if (array_diff($pending, $this->courseStudentIds($id, (int) $relation->getCourse()->getId()))) {
                        throw new RuntimeException('Some requested course subscriptions were not created.');
                    }
                }
            }

            return $this->response($restoreCourses ? ['added' => \count($newUsers), 'restored' => \count(array_diff($pending, $newUsers))] : ['added' => \count($pending)]);
        } catch (Throwable $exception) {
            $this->logger->error('Administrative session enrollment failed.', ['exception' => $exception]);

            return $this->response(['error' => 'Session enrollment may have completed partially. Check the session overview before retrying.', 'uncertain' => true], 500);
        } finally {
            if ($mysql) {
                $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
            } else {
                $lock->release();
            }
        }
    }

    #[Route('/admin/session-enrollment-copy/{id}/{kind}', name: 'admin_session_enrollment_copy_options', requirements: ['id' => '\d+', 'kind' => 'teachers|students'], methods: ['GET'], priority: 10)]
    public function copyOptions(int $id, string $kind, Request $request): JsonResponse
    {
        [$actor, $url, $session] = $this->scope($id, $request);
        $side = $request->query->getString('side', 'source');
        $query = trim($request->query->getString('q'));
        $page = $request->query->getInt('page', 1);
        if (!\in_array($side, ['source', 'destination'], true) || mb_strlen($query) > 150 || $page < 1 || $page > 10000) {
            throw new BadRequestHttpException('Invalid search parameters.');
        }

        $offset = ($page - 1) * self::PAGE_SIZE;
        $items = [];
        if ('teachers' === $kind && 'destination' === $side) {
            $entities = $this->copyCourseQuery($actor, $url, $session)
                ->andWhere('(LOWER(c.title) LIKE :query OR LOWER(c.code) LIKE :query)')
                ->setParameter('query', '%'.mb_strtolower($query).'%')
                ->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC')
                ->setFirstResult($offset)->setMaxResults(self::PAGE_SIZE + 1)->getQuery()->getResult()
            ;
            foreach ($entities as $course) {
                $items[] = ['id' => $course->getId(), 'label' => $course->getTitleAndCode()];
            }
        } else {
            $qb = $this->em->createQueryBuilder()->select('DISTINCT s.id, s.title')->from(Session::class, 's')
                ->innerJoin('s.urls', 'portal')->where('portal.url = :portal')
                ->andWhere('LOWER(s.title) LIKE :query')
                ->setParameter('portal', $url->getId())->setParameter('query', '%'.mb_strtolower($query).'%')
                ->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')
            ;
            if ('destination' === $side) {
                $qb->andWhere('SIZE(s.urls) = 1');
            }
            // Apply the legacy session management policy before paginating authorized results.
            foreach ($qb->getQuery()->getArrayResult() as $row) {
                if (!$this->sessionAccessHelper->canManageId((int) $row['id'])) {
                    continue;
                }
                if ($offset > 0) {
                    --$offset;

                    continue;
                }
                $items[] = ['id' => (int) $row['id'], 'label' => $row['title']];
                if (\count($items) > self::PAGE_SIZE) {
                    break;
                }
            }
        }

        return $this->response([
            'title' => $session->getTitle(),
            'items' => \array_slice($items, 0, self::PAGE_SIZE),
            'hasMore' => \count($items) > self::PAGE_SIZE,
            'existingCount' => $session->getStudentSubscriptions()->count(),
            'canEnrollClasses' => $this->userHelper->isPlatformAdmin(),
            'readOnly' => 1 !== $session->getUrls()->count(),
        ]);
    }

    #[Route('/admin/session-enrollment-copy/{id}/{kind}', name: 'admin_session_enrollment_copy_save', requirements: ['id' => '\d+', 'kind' => 'teachers|students'], methods: ['POST'], priority: 10)]
    public function copy(int $id, string $kind, Request $request): JsonResponse
    {
        [$actor, $url, $session] = $this->scope($id, $request);
        if (1 !== $session->getUrls()->count()) {
            return $this->response(['error' => 'Shared sessions cannot be modified from this form.'], 409);
        }

        try {
            $payload = $request->toArray();
        } catch (Throwable $exception) {
            throw new BadRequestHttpException('Invalid selection.', $exception);
        }
        $sourceIds = $this->copyIds($payload['sourceIds'] ?? null);
        $destinationIds = $this->copyIds($payload['destinationIds'] ?? null);
        if (true !== ($payload['confirmed'] ?? false)) {
            throw new BadRequestHttpException('Invalid selection.');
        }

        // Reject unauthorized identifiers before acquiring locks for any supplied record.
        foreach (array_unique(array_merge($sourceIds, 'students' === $kind ? $destinationIds : [])) as $relatedId) {
            $this->scope($relatedId, $request);
        }
        if ('teachers' === $kind) {
            $allowed = $this->copyCourseQuery($actor, $url, $session)
                ->andWhere('c.id IN (:ids)')->setParameter('ids', $destinationIds, ArrayParameterType::INTEGER)->getQuery()->getResult()
            ;
            if (\count($allowed) !== \count($destinationIds)) {
                throw $this->createAccessDeniedException();
            }
        }

        // Reuse the enrollment lock for every involved session, ordered to avoid lock inversions.
        // Base-course teacher changes use a separate lock; legacy writers do not take these locks.
        $connection = $this->em->getConnection();
        $mysql = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $database = $mysql ? (string) $connection->fetchOne('SELECT DATABASE()') : serialize($connection->getParams());
        $sessionIds = array_unique(array_merge([$id], $sourceIds, 'students' === $kind ? $destinationIds : []));
        $keys = array_map(static fn (int $sessionId): string => hash('sha256', 'chamilo:session-enrollment:'.$database.':'.$sessionId), $sessionIds);
        if ('teachers' === $kind) {
            foreach ($destinationIds as $courseId) {
                $keys[] = hash('sha256', 'chamilo:base-course-teachers:'.$database.':'.$courseId);
            }
        }
        sort($keys, SORT_STRING);
        $locks = [];
        $writeStarted = false;

        try {
            foreach ($keys as $key) {
                $lock = $mysql ? null : (new LockFactory(new FlockStore()))->createLock($key, null);
                $acquired = $mysql ? 1 === (int) $connection->fetchOne('SELECT GET_LOCK(?, 0)', [$key]) : $lock->acquire();
                if (!$acquired) {
                    return $this->response(['error' => 'Another session enrollment is in progress. Please try again later.'], 409);
                }
                $locks[$key] = $lock;
            }

            $sources = [];
            foreach ($sourceIds as $sourceId) {
                [, , $source] = $this->scope($sourceId, $request);
                foreach ($source->getCourses() as $relation) {
                    if (!$this->courseInPortal((int) $relation->getCourse()->getId(), $url)) {
                        return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
                    }
                }
                $memberIds = 'teachers' === $kind
                    ? $this->sessionCourseUserRepository->getUserIds($sourceId, null, Session::COURSE_COACH)
                    : $this->sessionRepository->getStudentIdsInUrl($sourceId, (int) $url->getId(), $this->nameConventionHelper->isSortedByFirstName());
                $memberIds = array_values(array_unique(array_map('intval', $memberIds)));
                if (!$this->allUsersInPortal($memberIds, $url) || !$this->copyUsersAllowed($actor, $memberIds)) {
                    return $this->response(['error' => 'Invalid user or course selection.'], 403);
                }
                $members = [];
                foreach ($memberIds as $memberId) {
                    $member = $this->users->find($memberId);
                    if (!$member instanceof User) {
                        return $this->response(['error' => 'Invalid user or course selection.'], 403);
                    }
                    $members[] = ['id' => $memberId, 'label' => $member->getFullNameWithUsername()];
                }
                $sources[$sourceId] = ['id' => $sourceId, 'label' => $source->getTitle(), 'members' => $members];
            }

            if ('teachers' === $kind) {
                $destinations = $this->copyCourseQuery($actor, $url, $session)
                    ->andWhere('c.id IN (:ids)')->setParameter('ids', $destinationIds, ArrayParameterType::INTEGER)->getQuery()->getResult()
                ;
                if (\count($destinations) !== \count($destinationIds)) {
                    throw $this->createAccessDeniedException();
                }
            } else {
                $destinations = [];
                foreach ($destinationIds as $destinationId) {
                    [, , $destination] = $this->scope($destinationId, $request);
                    if (1 !== $destination->getUrls()->count()) {
                        return $this->response(['error' => 'Shared sessions cannot be modified from this form.'], 409);
                    }
                    $destinations[] = $destination;
                }
            }

            // Build all destination plans before making changes, including the union for course capacity checks.
            $plans = [];
            $courseUsers = [];
            foreach ($destinations as $destination) {
                $destinationId = (int) $destination->getId();
                $memberIds = [];
                foreach ($sources as $sourceId => $source) {
                    if ('students' === $kind && $sourceId === $destinationId) {
                        continue;
                    }
                    $memberIds = array_merge($memberIds, array_column($source['members'], 'id'));
                }
                $memberIds = array_values(array_unique($memberIds));
                $pending = $memberIds;
                if ($destination instanceof Course) {
                    // A pre-existing learner relation is deliberately promoted to teacher.
                    $pending = $this->missingBaseTeachers($destinationId, $memberIds);
                } else {
                    $existing = $this->relationIds($destinationId, 'users');
                    $pending = array_values(array_diff($memberIds, $existing));
                    foreach ($destination->getCourses() as $relation) {
                        $courseId = (int) $relation->getCourse()->getId();
                        if (!$this->courseInPortal($courseId, $url)) {
                            return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
                        }
                        $courseUsers[$courseId] = array_merge($courseUsers[$courseId] ?? [], $memberIds);
                        // Preserve the legacy repair of missing course enrollments for existing session students.
                        $courseExisting = $this->courseStudentIds($destinationId, $courseId);
                        $pending = array_merge($pending, array_diff($memberIds, $courseExisting));
                    }
                    $pending = array_values(array_unique($pending));
                    if (null !== $denial = $this->validateResubscription(array_values(array_diff($pending, $existing)), $destinationId)) {
                        return $denial;
                    }
                }
                $plans[] = ['destination' => $destination, 'members' => $memberIds, 'pending' => $pending];
            }
            if (!$this->userHelper->isPlatformAdmin()) {
                foreach ($courseUsers as $courseId => $memberIds) {
                    if ($this->courseUserLimitHelper->wouldExceed($courseId, array_values(array_unique($memberIds)))) {
                        return $this->response(['error' => $this->courseUserLimitHelper->getExceededMessage($courseId)], 409);
                    }
                }
            }

            $results = [];
            foreach ($plans as $plan) {
                $destination = $plan['destination'];
                $destinationId = (int) $destination->getId();
                $pending = $plan['pending'];
                if ([] !== $pending) {
                    $writeStarted = true;
                    if ($destination instanceof Course) {
                        $this->courseSubscriptions->assignTeachers($pending, $destinationId);
                        if ([] !== $this->missingBaseTeachers($destinationId, $plan['members'])) {
                            throw new RuntimeException('Some requested base course teachers were not assigned.');
                        }
                    } else {
                        // Preserve the legacy visibility and append-only semantics, without duplicate notifications.
                        if (!$this->sessionSubscriptions->subscribeStudents($destinationId, $pending, Session::READ_ONLY)
                            || array_diff($plan['members'], $this->relationIds($destinationId, 'users'))
                        ) {
                            throw new RuntimeException('Some requested session relations were not created.');
                        }
                        foreach ($destination->getCourses() as $relation) {
                            if (array_diff($plan['members'], $this->courseStudentIds($destinationId, (int) $relation->getCourse()->getId()))) {
                                throw new RuntimeException('Some requested course relations were not created.');
                            }
                        }
                    }
                }
                $results[] = [
                    'id' => $destinationId,
                    'label' => $destination instanceof Course ? $destination->getTitleAndCode() : $destination->getTitle(),
                    'added' => \count($pending),
                    'existing' => \count($plan['members']) - \count($pending),
                    'skippedSource' => 'students' === $kind && \in_array($destinationId, $sourceIds, true),
                ];
            }

            return $this->response(['sources' => array_values($sources), 'destinations' => $results]);
        } catch (Throwable $exception) {
            if (!$writeStarted && $exception instanceof HttpExceptionInterface) {
                throw $exception;
            }
            $this->logger->error('Administrative session copy failed.', ['exception' => $exception]);

            return $this->response([
                'error' => $writeStarted
                    ? 'Copy may have completed partially. Check the destination courses or sessions before retrying.'
                    : 'The session copy operation did not complete.',
                'uncertain' => $writeStarted,
            ], 500);
        } finally {
            foreach (array_reverse($locks, true) as $key => $lock) {
                if ($mysql) {
                    $connection->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
                } else {
                    $lock->release();
                }
            }
        }
    }

    /**
     * @return list<int>
     */
    private function copyIds(mixed $ids): array
    {
        if (!\is_array($ids) || !array_is_list($ids) || [] === $ids || \count($ids) > self::MAX_SELECTION) {
            throw new BadRequestHttpException('Invalid selection.');
        }
        foreach ($ids as $id) {
            if (!\is_int($id) || $id <= 0) {
                throw new BadRequestHttpException('Invalid selection.');
            }
        }

        return array_values(array_unique($ids));
    }

    private function copyCourseQuery(User $actor, AccessUrl $url, Session $session): QueryBuilder
    {
        $qb = $this->courseQuery($actor, $url)->andWhere('SIZE(c.urls) = 1');
        if (!$this->userHelper->isPlatformAdmin()) {
            $qb->andWhere('c.id IN (:sessionCourses)')
                ->setParameter('sessionCourses', $this->relationIds((int) $session->getId(), 'courses') ?: [0], ArrayParameterType::INTEGER)
            ;
        }

        return $qb;
    }

    private function copyUsersAllowed(User $actor, array $ids): bool
    {
        if ($this->userHelper->isPlatformAdmin() || !$this->userHelper->hasRole('ROLE_SESSION_MANAGER') || 'true' !== $this->settingsManager->getSetting('session.prevent_session_admins_to_manage_all_users', true)) {
            return true;
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            $count = $this->em->createQueryBuilder()->select('COUNT(u.id)')->from(User::class, 'u')
                ->where('u.id IN (:ids) AND u.creatorId = :creator')->setParameter('ids', $chunk, ArrayParameterType::INTEGER)
                ->setParameter('creator', $actor->getId())->getQuery()->getSingleScalarResult()
            ;
            if (\count($chunk) !== (int) $count) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<int>
     */
    private function missingBaseTeachers(int $courseId, array $ids): array
    {
        $existing = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $this->em->getConnection()->createQueryBuilder()->select('user_id', 'status')->from('course_rel_user')
                ->where('c_id = :course AND user_id IN (:ids)')->setParameter('course', $courseId)
                ->setParameter('ids', $chunk, ArrayParameterType::INTEGER)->executeQuery()->fetchAllAssociative()
            ;
            foreach ($rows as $row) {
                $userId = (int) $row['user_id'];
                $existing[$userId] = ($existing[$userId] ?? true) && COURSEMANAGER === (int) $row['status'];
            }
        }

        return array_values(array_diff($ids, array_keys(array_filter($existing))));
    }

    /**
     * @return list<int>
     */
    private function courseStudentIds(int $sessionId, int $courseId): array
    {
        return array_map('intval', $this->em->createQueryBuilder()->select('IDENTITY(r.user)')->from(SessionRelCourseRelUser::class, 'r')
            ->where('r.session = :session AND r.course = :course AND r.status = :student')
            ->setParameter('session', $sessionId)->setParameter('course', $courseId)->setParameter('student', Session::STUDENT)
            ->getQuery()->getSingleColumnResult());
    }

    private function validateResubscription(array $pending, int $id): ?JsonResponse
    {
        // Preserve the plugin's direct check, including installations where its event subscriber is not loaded.
        $pluginPath = \dirname(__DIR__, 4).'/public/plugin/Resubscription/src/Resubscription.php';
        if (is_file($pluginPath)) {
            require_once $pluginPath;
        }
        $plugin = class_exists(Resubscription::class, false) ? Resubscription::create() : null;
        foreach ($pending as $userId) {
            if (null !== $plugin && $plugin->isEnabled()) {
                $message = $plugin->getRestrictionMessageForUser($userId, $id);
                if (null !== $message) {
                    return $this->response(['error' => $message], 409);
                }
            } else {
                try {
                    $this->events->dispatch(new SessionResubscriptionEvent(['session_id' => $id, 'user_id' => $userId], AbstractEvent::TYPE_PRE), Events::SESSION_RESUBSCRIPTION);
                } catch (Throwable $exception) {
                    $this->logger->warning('Session resubscription denied.', ['exception' => $exception]);

                    return $this->response(['error' => 'One or more selected users cannot be subscribed to this session.'], 409);
                }
            }
        }

        return null;
    }

    private function classQuery(AccessUrl $url): QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('DISTINCT g')->from(Usergroup::class, 'g')
            ->innerJoin('g.urls', 'portal')->where('portal.url = :portal AND g.groupType = :type')
            ->setParameter('portal', (int) $url->getId())->setParameter('type', Usergroup::NORMAL_CLASS)
        ;
    }

    private function addClasses(int $id, array $ids, AccessUrl $url, Session $session): JsonResponse
    {
        $groups = $this->classQuery($url)->andWhere('g.id IN (:ids)')->setParameter('ids', $ids, ArrayParameterType::INTEGER)->getQuery()->getResult();
        if (\count($groups) !== \count($ids)) {
            return $this->response(['error' => 'Invalid selection.'], 403);
        }
        $model = new UserGroupModel();
        $pending = [];
        $members = [];
        foreach ($groups as $group) {
            // Only add a relationship. Never synchronize (which could remove other sessions).
            $groupId = (int) $group->getId();
            if (\in_array($id, array_map('intval', $model->get_sessions_by_usergroup($groupId)), true)) {
                continue;
            }
            if (1 !== $group->getUrls()->count()) {
                return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
            }
            $pending[] = $groupId;
            $members = array_merge($members, array_map('intval', $model->get_users_by_usergroup($groupId)));
        }
        $members = array_values(array_unique($members));
        if (!$this->allUsersInPortal($members, $url)) {
            return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
        }
        foreach ($session->getCourses() as $relation) {
            if (!$this->courseInPortal((int) $relation->getCourse()->getId(), $url)) {
                return $this->response(['error' => 'A related user or course is outside the current portal.'], 409);
            }
        }
        if (null !== $denial = $this->validateResubscription(array_values(array_diff($members, $this->relationIds($id, 'users'))), $id)) {
            return $denial;
        }
        foreach ($pending as $groupId) {
            $model->subscribe_sessions_to_usergroup($groupId, [$id], false);
            if (!\in_array($id, array_map('intval', $model->get_sessions_by_usergroup($groupId)), true)) {
                throw new RuntimeException('The class assignment did not complete.');
            }
        }
        if (array_diff($members, $this->relationIds($id, 'users'))) {
            throw new RuntimeException('Some class members were not subscribed.');
        }

        return $this->response(['added' => \count($pending)]);
    }

    /**
     * @return list<int>
     */
    private function relationIds(int $id, string $kind): array
    {
        $qb = $this->em->createQueryBuilder()->where('r.session = :session')->setParameter('session', $id);
        if ('courses' === $kind) {
            $qb->select('IDENTITY(r.course)')->from(SessionRelCourse::class, 'r');
        } else {
            $qb->select('IDENTITY(r.user)')->from(SessionRelUser::class, 'r')
                ->andWhere('r.relationType = :student')->setParameter('student', Session::STUDENT)
            ;
        }

        // Scalar queries read the database even after the legacy DBAL lifecycle has changed a relation.
        return array_map('intval', $qb->getQuery()->getSingleColumnResult());
    }

    private function allUsersInPortal(array $ids, AccessUrl $url): bool
    {
        foreach (array_chunk(array_unique($ids), 500) as $chunk) {
            $count = $this->em->createQueryBuilder()->select('COUNT(DISTINCT u.id)')->from(User::class, 'u')
                ->innerJoin('u.portals', 'portal')->where('portal.url = :portal AND u.id IN (:ids)')
                ->setParameter('portal', $url->getId())->setParameter('ids', $chunk, ArrayParameterType::INTEGER)
                ->getQuery()->getSingleScalarResult()
            ;
            if (\count($chunk) !== (int) $count) {
                return false;
            }
        }

        return true;
    }

    private function courseInPortal(int $id, AccessUrl $url): bool
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(c.id)')->from(Course::class, 'c')
            ->innerJoin('c.urls', 'portal')->where('portal.url = :portal AND c.id = :course AND c.deletedAt IS NULL')
            ->setParameter('portal', $url->getId())->setParameter('course', $id)->getQuery()->getSingleScalarResult() > 0
        ;
    }

    private function scope(int $id, Request $request): array
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || api_get_user_id() !== $actor->getId() || api_get_current_access_url_id() !== $url->getId()
            || !$this->sessionAccessHelper->canManageId($id)
        ) {
            throw $this->createAccessDeniedException();
        }
        $session = $this->em->find(Session::class, $id);
        if ($session instanceof Session) {
            foreach ($session->getUrls() as $relation) {
                if ($relation->getUrl()?->getId() === $url->getId()) {
                    return [$actor, $url, $session];
                }
            }
        }

        throw $this->createAccessDeniedException();
    }

    private function courseQuery(User $actor, AccessUrl $url): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->select('DISTINCT c')->from(Course::class, 'c')
            ->innerJoin('c.urls', 'portal')->where('portal.url = :portal AND c.deletedAt IS NULL')->setParameter('portal', $url->getId())
        ;
        if (!$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_TEACHER')) {
            // Preserve the legacy teacher picker: owned base courses plus the configured model category.
            $allowed = array_map('intval', array_column($this->courses->getCoursesInfoByUser($actor, $url, COURSEMANAGER), 'id'));
            $category = $this->settingsManager->getSetting('course.course_category_code_to_use_as_model', true);
            if (\is_string($category) && '' !== $category) {
                foreach (CourseCategory::getCoursesInCategory($category) as $course) {
                    $allowed[] = (int) $course->getId();
                }
            }
            $qb->andWhere('c.id IN (:allowed)')->setParameter('allowed', array_values(array_unique($allowed ?: [0])), ArrayParameterType::INTEGER);
        }

        return $qb;
    }

    private function userQuery(User $actor, AccessUrl $url): QueryBuilder
    {
        $qb = $this->users->createQueryBuilder('u')->select('DISTINCT u');
        $this->users->addActiveAndNotAnonUserQueryBuilder($qb);
        $this->users->addAccessUrlQueryBuilder((int) $url->getId(), $qb);
        // Restore the 1.11.x session administrator restriction in both search and POST validation.
        if (!$this->userHelper->isPlatformAdmin() && $this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('session.prevent_session_admins_to_manage_all_users', true)) {
            $qb->andWhere('u.creatorId = :creator')->setParameter('creator', (int) $actor->getId());
        }
        // Match the actual serialized role, not a substring such as ROLE_STUDENT_BOSS.
        $roles = $qb->expr()->orX();
        foreach (self::USER_ROLES as $index => $role) {
            $roles->add('u.roles LIKE :role'.$index);
            $qb->setParameter('role'.$index, '%"'.$role.'"%');
        }
        $qb->andWhere($roles)->andWhere('u.status <> :fallback')->setParameter('fallback', User::ROLE_FALLBACK);

        return $qb;
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
