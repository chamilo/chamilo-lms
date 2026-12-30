<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\CourseUserSubscriptionCheckEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\SessionResubscriptionEvent;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\SessionAccessHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Admin\SessionResultsMove;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Resubscription;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

use const SORT_STRING;

/** Relocate learner data, without allowing legacy GET requests to perform writes. */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/session-results-move-data', name: 'admin_session_results_move_')]
final class SessionResultsMoveController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly SessionResultsMove $mover,
        private readonly EventDispatcherInterface $events,
        private readonly LoggerInterface $logger,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly SessionAccessHelper $sessionAccessHelper,
        private readonly SessionRepository $sessionRepository,
        private readonly SessionSubscriptionWriter $sessionSubscriptions,
        private readonly CidReqHelper $cidReqHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('/courses', name: 'courses', methods: ['GET'], priority: 10)]
    public function courses(Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $query = trim($request->query->getString('q'));
        if (mb_strlen($query) < 2 || mb_strlen($query) > 150) {
            return $this->reply(['items' => []]);
        }
        $courses = $this->em->createQueryBuilder()->select('DISTINCT c')->from(Course::class, 'c')
            ->innerJoin('c.urls', 'portal')->where('portal.url = :portal')
            ->andWhere('(LOWER(c.title) LIKE :query OR LOWER(c.code) LIKE :query OR LOWER(c.visualCode) LIKE :query)')
            ->setParameter('portal', $portal->getId())->setParameter('query', '%'.mb_strtolower($query).'%')
            ->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC')->setMaxResults(50)->getQuery()->getResult()
        ;
        $items = [];
        foreach ($courses as $course) {
            if ($this->exclusive($course->getUrls(), $portal)) {
                $items[] = ['id' => (int) $course->getId(), 'label' => $course->getTitleAndCode()];
            }
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('/sessions/{id}', name: 'sessions', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function sessions(int $id, Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $course = $this->course($id, $portal);
        $sessions = [];
        foreach ($this->sessionRepository->getIdsByCourseInUrl($id, (int) $portal->getId()) as $sessionId) {
            $session = $this->em->find(Session::class, $sessionId);
            if ($session instanceof Session && $this->exclusive($session->getUrls(), $portal) && $this->sessionAccessHelper->canManageId((int) $session->getId())) {
                $sessions[] = ['id' => (int) $session->getId(), 'title' => $session->getTitle()];
            }
        }
        usort($sessions, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']) ?: $a['id'] <=> $b['id']);

        return $this->reply(['course' => ['id' => $id, 'label' => $course->getTitleAndCode()], 'sessions' => $sessions]);
    }

    #[Route('/compare', name: 'compare', methods: ['POST'], priority: 10)]
    public function compare(Request $request): JsonResponse
    {
        $portal = $this->scope($request);

        try {
            $payload = $this->payload($request);
            [$course, $source, $destination] = $this->pair($payload, $portal);
            $plan = $this->mover->plan($course, $source, $destination, $portal);

            return $this->reply($this->publicPlan($plan));
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        } catch (AccessDeniedException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->logger->error('Unable to compare session results.', ['exception' => $e]);

            return $this->reply(['error' => 'Unable to compare session results.'], 500);
        }
    }

    #[Route('/execute', name: 'execute', methods: ['POST'], priority: 10)]
    public function execute(Request $request): JsonResponse
    {
        $portal = $this->scope($request);
        $payload = $this->payload($request);
        if (!\is_string($payload['revision'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $payload['revision']) || true !== ($payload['confirmed'] ?? null)) {
            return $this->reply(['error' => 'Compare the results and confirm the move first.'], 422);
        }
        [$course, $source, $destination] = $this->pair($payload, $portal);
        $db = $this->em->getConnection();
        // Named locks of the database on MySQL and MariaDB, lock files elsewhere, as in the other session tools.
        $mysql = $db->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $database = $mysql ? (string) $db->fetchOne('SELECT DATABASE()') : serialize($db->getParams());
        $locks = $mysql ? null : new LockFactory(new FlockStore());
        $keys = [hash('sha256', 'chamilo:session-results-move:'.$database.':'.$course->getId())];
        foreach (array_filter([$source, $destination]) as $session) {
            // Same lock as session enrollment and the other administrative session tools.
            $keys[] = hash('sha256', 'chamilo:session-enrollment:'.$database.':'.$session->getId());
        }
        sort($keys, SORT_STRING);
        $locked = [];
        $transaction = false;

        try {
            foreach ($keys as $key) {
                $lock = $locks?->createLock($key, null);
                if (!($lock ? $lock->acquire() : 1 === (int) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$key]))) {
                    return $this->reply(['error' => 'Another session operation is in progress. Please try again later.'], 409);
                }
                $locked[$key] = $lock;
            }
            $db->beginTransaction();
            $transaction = true;
            foreach (array_filter([$course, $source, $destination]) as $entity) {
                $this->em->refresh($entity);
            }
            [$course, $source, $destination] = $this->pair($payload, $portal);
            $plan = $this->mover->plan($course, $source, $destination, $portal, true);
            if (!hash_equals($plan['revision'], $payload['revision']) || !$plan['canMove']) {
                $db->rollBack();
                $transaction = false;

                return $this->reply(['error' => 'The results or enrollments have changed or contain conflicts. Compare again before moving.'], 409);
            }
            if ([] !== $plan['enroll']) {
                $this->validateEnrollment($plan, $destination, $portal);
                // Preserve legacy enrollment in all destination courses, only for new session learners.
                // Notification-enabled destinations are blocked by the plan before any write.
                if (!$this->sessionSubscriptions->subscribeStudents((int) $destination->getId(), $plan['enroll'])) {
                    throw new RuntimeException('Session enrollment failed.');
                }
                $this->verifyEnrollment($plan, (int) $destination->getId());
            }
            $moved = $this->mover->move($plan, (int) $source?->getId(), (int) $destination->getId());
            $db->commit();
            $transaction = false;

            $this->logger->info('Administrative session results move completed.', [
                'actor' => $this->getUser()->getId(), 'course' => $course->getId(), 'source' => (int) $source?->getId(),
                'destination' => $destination->getId(), 'learners' => \count($moved), 'enrolled' => \count($plan['enroll']),
            ]);

            return $this->reply(['ok' => true, 'moved' => $moved, 'enrolled' => $plan['enroll']]);
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 409);
        } catch (AccessDeniedException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->logger->error('Administrative session results move failed.', ['exception' => $e]);

            return $this->reply(['error' => 'The move failed. Compare the results before retrying.'], 500);
        } finally {
            if ($transaction && $db->isTransactionActive()) {
                $db->rollBack();
            }
            foreach (array_reverse($locked, true) as $key => $lock) {
                if ($lock) {
                    $lock->release();
                } else {
                    $db->fetchOne('SELECT RELEASE_LOCK(?)', [$key]);
                }
            }
        }
    }

    private function validateEnrollment(array $plan, Session $destination, AccessUrl $portal): void
    {
        $id = (int) $destination->getId();
        $pluginPath = \dirname(__DIR__, 4).'/public/plugin/Resubscription/src/Resubscription.php';
        if (is_file($pluginPath)) {
            require_once $pluginPath;
        }
        $plugin = class_exists(Resubscription::class, false) ? Resubscription::create() : null;
        foreach ($plan['enroll'] as $userId) {
            if (null !== $plugin && $plugin->isEnabled()) {
                if (null !== $plugin->getRestrictionMessageForUser($userId, $id)) {
                    throw new InvalidArgumentException('One or more selected users cannot be subscribed to this session.');
                }
            } else {
                $this->events->dispatch(new SessionResubscriptionEvent(['session_id' => $id, 'user_id' => $userId], AbstractEvent::TYPE_PRE), Events::SESSION_RESUBSCRIPTION);
            }
        }
        foreach ($plan['destinationCourses'] as $courseId) {
            $course = $this->em->find(Course::class, $courseId);
            if (!$course instanceof Course || !$this->exclusive($course->getUrls(), $portal)) {
                throw new AccessDeniedException();
            }
            $event = new CourseUserSubscriptionCheckEvent([
                'course_id' => $courseId, 'user_ids' => $plan['enroll'], 'status' => Session::STUDENT, 'session_id' => $id,
            ], AbstractEvent::TYPE_PRE);
            $this->events->dispatch($event, Events::COURSE_USER_SUBSCRIPTION_CHECK);
            if (!$event->isAllowed()) {
                throw new InvalidArgumentException('One or more selected users cannot be subscribed to this session.');
            }
        }
    }

    private function verifyEnrollment(array $plan, int $session): void
    {
        $db = $this->em->getConnection();
        foreach ($plan['enroll'] as $user) {
            if (1 !== (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_user WHERE session_id = ? AND user_id = ? AND relation_type = ?', [$session, $user, Session::STUDENT])) {
                throw new RuntimeException('Session enrollment was not persisted.');
            }
            foreach ($plan['destinationCourses'] as $course) {
                if (1 !== (int) $db->fetchOne('SELECT COUNT(*) FROM session_rel_course_rel_user WHERE session_id = ? AND c_id = ? AND user_id = ? AND status = ?', [$session, $course, $user, Session::STUDENT])) {
                    throw new RuntimeException('Course enrollment was not persisted.');
                }
            }
        }
    }

    private function scope(Request $request): AccessUrl
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->userHelper->isPlatformAdmin() || $this->studentView->isActive()
            || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true))
            || $this->cidReqHelper->hasContext()
        ) {
            throw $this->createAccessDeniedException();
        }

        return $url;
    }

    private function exclusive(iterable $relations, AccessUrl $portal): bool
    {
        $ids = [];
        foreach ($relations as $relation) {
            $ids[] = $relation->getUrl()?->getId();
        }

        return [$portal->getId()] === $ids;
    }

    private function course(int $id, AccessUrl $portal): Course
    {
        $course = $this->em->find(Course::class, $id);
        if (!$course instanceof Course || !$this->exclusive($course->getUrls(), $portal)) {
            throw $this->createAccessDeniedException();
        }

        return $course;
    }

    private function session(int $id, Course $course, AccessUrl $portal): Session
    {
        $session = $this->em->find(Session::class, $id);
        if (!$session instanceof Session || !$session->hasCourse($course) || !$this->exclusive($session->getUrls(), $portal) || !$this->sessionAccessHelper->canManageId($id)) {
            throw $this->createAccessDeniedException();
        }

        return $session;
    }

    private function pair(array $payload, AccessUrl $portal): array
    {
        $course = $this->course($payload['courseId'], $portal);
        $source = 0 === $payload['sourceSessionId'] ? null : $this->session($payload['sourceSessionId'], $course, $portal);
        $destination = $this->session($payload['destinationSessionId'], $course, $portal);
        // New session enrollments also touch the other destination courses.
        foreach ($destination->getCourses() as $relation) {
            if (!$this->exclusive($relation->getCourse()->getUrls(), $portal)) {
                throw $this->createAccessDeniedException();
            }
        }

        return [$course, $source, $destination];
    }

    private function payload(Request $request): array
    {
        try {
            $payload = $request->toArray();
        } catch (Throwable $e) {
            throw new BadRequestHttpException('Invalid selection.', $e);
        }
        foreach (['courseId' => 1, 'sourceSessionId' => 0, 'destinationSessionId' => 1] as $key => $min) {
            if (!\is_int($payload[$key] ?? null) || $payload[$key] < $min) {
                throw new BadRequestHttpException('Invalid selection.');
            }
        }
        if ($payload['sourceSessionId'] === $payload['destinationSessionId']) {
            throw new BadRequestHttpException('Cannot move this to the same session.');
        }

        return $payload;
    }

    private function publicPlan(array $plan): array
    {
        // Never expose raw tracking rows, IPs, free-text answers or internal file names.
        return ['revision' => $plan['revision'], 'learners' => $plan['learners'], 'canMove' => $plan['canMove']];
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
