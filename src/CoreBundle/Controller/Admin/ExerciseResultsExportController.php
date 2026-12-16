<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\SessionManagerApiScope;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\Exercise\ExerciseRuntimeAttemptPdfService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;
use ZipArchive;

use const ENT_HTML5;
use const ENT_QUOTES;
use const PATHINFO_FILENAME;

#[IsGranted('ROLE_SESSION_MANAGER')]
#[Route('/admin/exercise-results-export-data', name: 'admin_exercise_results_export_')]
final class ExerciseResultsExportController extends AbstractController
{
    private const MAX_ATTEMPTS = 5000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urlRepository,
        private readonly SessionManagerApiScope $sessionScope,
        private readonly StudentViewHelper $studentView,
        private readonly SettingsManager $settings,
        private readonly CQuizRepository $quizzes,
        private readonly ExerciseRuntimeAttemptPdfService $pdf,
    ) {}

    #[Route('/sessions', name: 'sessions', methods: ['GET'], priority: 10)]
    public function sessions(Request $request): JsonResponse
    {
        [$actor, $portal] = $this->scope($request);
        $qb = $this->em->createQueryBuilder()->select('DISTINCT s')->from(Session::class, 's')
            ->innerJoin('s.urls', 'portal')->where('portal.url = :url')
            ->setParameter('url', (int) $portal->getId())->orderBy('s.title', 'ASC')->addOrderBy('s.id', 'ASC')
        ;
        $allowed = $this->isGranted('ROLE_ADMIN') ? null : $this->sessionScope->getSessionIds($actor);
        $items = [];
        foreach ($qb->getQuery()->getResult() as $session) {
            if (null === $allowed || \in_array((int) $session->getId(), $allowed, true)) {
                $items[] = $this->option((int) $session->getId(), $session->getTitle());
            }
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('/courses', name: 'courses', methods: ['GET'], priority: 10)]
    public function courses(Request $request): JsonResponse
    {
        [$actor, $portal] = $this->scope($request);
        $session = $this->session($this->queryId($request, 'sessionId', 0), $actor, $portal);
        $items = [];
        if (null !== $session) {
            foreach ($session->getCourses() as $relation) {
                $course = $relation->getCourse();
                if ($this->courseAllowed($course, $session, $actor, $portal)) {
                    $items[] = $this->option((int) $course->getId(), $course->getTitleAndCode());
                }
            }
        } else {
            $qb = $this->em->createQueryBuilder()->select('DISTINCT c')->from(Course::class, 'c')
                ->innerJoin('c.urls', 'portal')->where('portal.url = :url')
                ->andWhere('c.deletedAt IS NULL')->setParameter('url', (int) $portal->getId())
            ;
            if (!$this->isGranted('ROLE_ADMIN')) {
                $qb->innerJoin('c.users', 'subscription')->andWhere('subscription.user = :actor')
                    ->andWhere('subscription.status = :teacher')->setParameter('actor', (int) $actor->getId())
                    ->setParameter('teacher', CourseRelUser::TEACHER)
                ;
            }
            foreach ($qb->getQuery()->getResult() as $course) {
                $items[] = $this->option((int) $course->getId(), $course->getTitleAndCode());
            }
        }
        usort($items, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']) ?: $a['value'] <=> $b['value']);

        return $this->reply(['items' => $items]);
    }

    #[Route('/exercises', name: 'exercises', methods: ['GET'], priority: 10)]
    public function exercises(Request $request): JsonResponse
    {
        [$actor, $portal] = $this->scope($request);
        $session = $this->session($this->queryId($request, 'sessionId', 0), $actor, $portal);
        $course = $this->course($this->queryId($request, 'courseId', 1), $session, $actor, $portal);
        $items = [];
        foreach ($this->exerciseOptions($course, $session) as $quiz) {
            $items[] = $this->option((int) $quiz->getIid(), $quiz->getTitle());
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('/download', name: 'download', methods: ['POST'], priority: 10)]
    public function download(Request $request): BinaryFileResponse|JsonResponse
    {
        [$actor, $portal] = $this->scope($request);

        try {
            $payload = $request->toArray();
        } catch (Throwable $e) {
            throw new BadRequestHttpException('Invalid selection.', $e);
        }
        foreach (['sessionId' => 0, 'courseId' => 1, 'exerciseId' => 1] as $key => $minimum) {
            if (!\is_int($payload[$key] ?? null) || $payload[$key] < $minimum) {
                throw new BadRequestHttpException('Invalid selection.');
            }
        }
        $session = $this->session($payload['sessionId'], $actor, $portal);
        $course = $this->course($payload['courseId'], $session, $actor, $portal);
        $quiz = null;
        foreach ($this->exerciseOptions($course, $session) as $candidate) {
            if ($candidate->getIid() === $payload['exerciseId']) {
                $quiz = $candidate;

                break;
            }
        }
        if (!$quiz instanceof CQuiz) {
            throw $this->createAccessDeniedException();
        }

        try {
            $start = $this->date($payload['startDate'] ?? null);
            $end = $this->date($payload['endDate'] ?? null);
        } catch (BadRequestHttpException) {
            return $this->reply(['error' => 'Invalid date'], 422);
        }
        if (null !== $start && null !== $end && $start > $end) {
            return $this->reply(['error' => 'Start date must be before the end date'], 422);
        }
        $qb = $this->em->createQueryBuilder()->select('DISTINCT a', 'learner')->from(TrackEExercise::class, 'a')
            ->innerJoin('a.user', 'learner')->innerJoin('learner.portals', 'learnerPortal')
            ->where('a.course = :course')->andWhere('a.quiz = :quiz')->andWhere('learnerPortal.url = :portal')
            ->setParameter('course', (int) $course->getId())->setParameter('quiz', (int) $quiz->getIid())
            ->setParameter('portal', (int) $portal->getId())
        ;
        if (null === $session) {
            $qb->andWhere('(a.session IS NULL OR IDENTITY(a.session) = 0)');
        } else {
            $qb->andWhere('a.session = :session')->setParameter('session', (int) $session->getId());
        }
        if (null !== $start) {
            $qb->andWhere('a.exeDate >= :start')->setParameter('start', $start, Types::DATETIME_IMMUTABLE);
        }
        if (null !== $end) {
            $qb->andWhere('a.exeDate <= :end')->setParameter('end', $end, Types::DATETIME_IMMUTABLE);
        }
        $attempts = $qb->orderBy('a.exeDate', 'DESC')->addOrderBy('a.exeId', 'DESC')
            ->setMaxResults(self::MAX_ATTEMPTS + 1)->getQuery()->getResult()
        ;
        if ([] === $attempts) {
            return $this->reply(['error' => 'No result found for export in this test.'], 422);
        }
        if (\count($attempts) > self::MAX_ATTEMPTS) {
            return $this->reply(['error' => 'Too many attempts. Narrow the date range.'], 422);
        }

        return $this->archive($quiz, $attempts, $payload['sessionId'], $payload['courseId']);
    }

    /**
     * @return array{User, AccessUrl}
     */
    private function scope(Request $request): array
    {
        $actor = $this->getUser();
        $portal = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$portal instanceof AccessUrl
            || !$this->urlRepository->isUrlActiveForUser($portal, $actor)
            || ($this->accessUrls->isMultiple() && $portal->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || $this->studentView->isActive()
            || (!$this->isGranted('ROLE_ADMIN') && 'true' !== $this->settings->getSetting('session.allow_session_admin_read_careers', true))
        ) {
            throw $this->createAccessDeniedException();
        }

        return [$actor, $portal];
    }

    private function session(int $id, User $actor, AccessUrl $portal): ?Session
    {
        if (0 === $id) {
            return null;
        }
        $session = $this->em->find(Session::class, $id);
        if (!$session instanceof Session || !$this->belongsToPortal($session->getUrls(), $portal)
            || (!$this->isGranted('ROLE_ADMIN') && !$this->sessionScope->canReadSession($actor, $session))) {
            throw $this->createAccessDeniedException();
        }

        return $session;
    }

    private function course(int $id, ?Session $session, User $actor, AccessUrl $portal): Course
    {
        $course = $this->em->find(Course::class, $id);
        if (!$course instanceof Course || !$this->courseAllowed($course, $session, $actor, $portal)) {
            throw $this->createAccessDeniedException();
        }

        return $course;
    }

    private function courseAllowed(Course $course, ?Session $session, User $actor, AccessUrl $portal): bool
    {
        if ($course->isDeleted() || !$this->belongsToPortal($course->getUrls(), $portal)) {
            return false;
        }
        if (null !== $session) {
            return $session->hasCourse($course);
        }

        return $this->isGranted('ROLE_ADMIN') || CourseRelUser::TEACHER === $course->getSubscriptionByUser($actor)?->getStatus();
    }

    private function belongsToPortal(iterable $relations, AccessUrl $portal): bool
    {
        foreach ($relations as $relation) {
            if ($relation->getUrl()?->getId() === $portal->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return CQuiz[]
     */
    private function exerciseOptions(Course $course, ?Session $session): array
    {
        // The same published/date/group selection as the administrative legacy form.
        return $this->quizzes->findAllByCourse($course, $session)->orderBy('resource.title', 'ASC')
            ->getQuery()->getResult()
        ;
    }

    private function queryId(Request $request, string $key, int $minimum): int
    {
        $raw = $request->query->getString($key, '0');
        if (!ctype_digit($raw) || (int) $raw < $minimum) {
            throw new BadRequestHttpException('Invalid selection.');
        }

        return (int) $raw;
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!\is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/D', $value)) {
            throw new BadRequestHttpException('Invalid date');
        }
        $format = 16 === \strlen($value) ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
        $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('UTC'));
        if (false === $date || $date->format($format) !== $value) {
            throw new BadRequestHttpException('Invalid date');
        }

        return $date;
    }

    /**
     * @param TrackEExercise[] $attempts
     */
    private function archive(CQuiz $quiz, array $attempts, int $sessionId, int $courseId): BinaryFileResponse
    {
        $zipPath = tempnam(sys_get_temp_dir(), 'chamilo-exercise-export-');
        if (false === $zipPath) {
            throw new RuntimeException('Unable to prepare the export archive.');
        }
        $folder = $zipPath.'-pdfs';
        $zip = new ZipArchive();
        $files = [];
        $opened = false;
        $complete = false;

        try {
            if (!mkdir($folder, 0700) || true !== $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
                throw new RuntimeException('Unable to prepare the export archive.');
            }
            $opened = true;
            foreach ($attempts as $attempt) {
                $pdf = $this->pdf->buildAdministrativeAttemptPdfFile($quiz, $attempt);
                $file = $folder.'/'.(int) $attempt->getExeId().'.pdf';
                $files[] = $file;
                if (false === file_put_contents($file, $pdf['content'])) {
                    throw new RuntimeException('Unable to write an attempt PDF.');
                }
                // Keep the attempt id even when the official-code naming setting is enabled.
                $learner = $attempt->getUser();
                $learnerName = trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', $learner->getFirstname().'-'.$learner->getLastname()) ?? '', '-');
                $name = 'attempt-'.(int) $attempt->getExeId().'-'.substr($learnerName, 0, 60).'-'.substr(pathinfo($pdf['fileName'], PATHINFO_FILENAME), 0, 120).'.pdf';
                if (!$zip->addFile($file, $name)) {
                    throw new RuntimeException('Unable to add an attempt PDF.');
                }
            }
            $opened = false;
            if (!$zip->close()) {
                throw new RuntimeException('Unable to finalize the export archive.');
            }
            clearstatcache(true, $zipPath);
            $response = new BinaryFileResponse($zipPath);
            $response->headers->set('Content-Type', 'application/zip');
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'pdfexport-S'.$sessionId.'-C'.$courseId.'-T'.$quiz->getIid().'.zip');
            $response->deleteFileAfterSend(true);
            $complete = true;

            return $response;
        } finally {
            if ($opened) {
                $zip->close();
            }
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (is_dir($folder)) {
                rmdir($folder);
            }
            if (!$complete && is_file($zipPath)) {
                unlink($zipPath);
            }
        }
    }

    private function option(int $id, string $title): array
    {
        $label = trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?? '');

        return ['value' => $id, 'label' => $label.' (#'.$id.')'];
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
