<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\AiProvider\AiChatCompletionClientInterface;
use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\AiFeatureAccessHelper;
use Chamilo\CoreBundle\Helpers\AiHelper;
use Chamilo\CoreBundle\Repository\StudentSuccessLearnerAnalysisRepository as History;
use Chamilo\CoreBundle\Security\Authorization\Voter\CourseVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\SessionVoter;
use Chamilo\CoreBundle\Service\Mcp\McpTextAiService;
use Chamilo\CoreBundle\Service\StudentSuccess\LearnerCoachPromptFactory;
use Chamilo\CoreBundle\Service\StudentSuccess\LearnerCoachResultNormalizer;
use Chamilo\CoreBundle\Service\StudentSuccess\LearnerSelfServiceSettings;
use Chamilo\CoreBundle\Service\StudentSuccess\PayloadProfile;
use Chamilo\CoreBundle\Service\StudentSuccess\StudentSuccessAnalysisStorage;
use Chamilo\CoreBundle\Service\StudentSuccess\StudentSuccessCoach;
use Chamilo\CoreBundle\Service\StudentSuccess\StudentSuccessPayloadBuilder;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;
use UnexpectedValueException;

use const JSON_THROW_ON_ERROR;
use const PHP_SESSION_ACTIVE;
use const PHP_URL_HOST;

#[IsGranted('ROLE_USER')]
#[Route('/ai/course/{courseId}/student-success')]
final class StudentSuccessLearnerController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $db,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly SettingsManager $platformSettings,
        private readonly AiFeatureAccessHelper $features,
        private readonly AiHelper $exam,
        private readonly LearnerSelfServiceSettings $settings,
        private readonly History $history,
        private readonly StudentSuccessAnalysisStorage $storage,
        private readonly StudentSuccessPayloadBuilder $builder,
        private readonly StudentSuccessCoach $teacherCoach,
        private readonly AiProviderFactory $providers,
        private readonly McpTextAiService $ai,
        private readonly AiChatCompletionClientInterface $client,
    ) {}

    #[Route('/entry-status', name: 'chamilo_core_learner_coach_entry_status', methods: ['GET'])]
    public function entryStatus(Request $request, int $courseId): JsonResponse
    {
        [$course, $session, $user] = $this->courseContext($request, $courseId);
        $teacher = !$request->query->getBoolean('studentView') && $this->canTeach($user, $course, $session);

        if ((!$teacher && !$this->student($user, $course, $session)) || !$this->enabled($courseId)) {
            return $this->privateJson(['enabled' => false]);
        }

        return $this->privateJson([
            'enabled' => true,
            'teacher' => $teacher,
            'courseAnalysisAvailable' => $this->storage->hasCourseAnalysis($course, $session),
        ]);
    }

    #[Route('/me/status', name: 'chamilo_core_learner_coach_status', methods: ['GET'])]
    public function status(Request $request, int $courseId): JsonResponse
    {
        [$course, $session, $user, $context] = $this->context($request, $courseId);
        if (!$this->enabled($courseId)) {
            return $this->error('feature_disabled', 403);
        }
        $s = $this->settings->resolve();
        $now = $this->now();
        $quota = $this->history->quota($context, $s, $now);
        $prepared = $this->storage->hasCourseAnalysis($course, $session);
        $notice = LearnerSelfServiceSettings::noticeVersion($s);
        $reason = !$prepared ? 'course_analysis_unavailable' : ($this->examActive() ? 'exam_in_progress' : $quota['blockedReason']);

        return $this->privateJson(['enabled' => true, 'blockedReason' => $reason, 'quota' => $quota, 'courseAnalysisAvailable' => $prepared, 'noticeVersion' => $notice, 'noticeAccepted' => $this->history->noticeAccepted($context, $notice), 'shareWithTeachers' => $s['share'], 'retentionDays' => $s['retention'], 'audience' => $this->prompt($user, $course, $s, $now)['audience']]);
    }

    #[Route('/me/notice', name: 'chamilo_core_learner_coach_notice', methods: ['POST'])]
    public function notice(Request $request, int $courseId): JsonResponse
    {
        [, , , $context] = $this->context($request, $courseId);
        $this->assertWritable();
        if (!$this->enabled($courseId)) {
            return $this->error('feature_disabled', 403);
        }
        $version = LearnerSelfServiceSettings::noticeVersion($this->settings->resolve());
        if ($request->getPayload()->all() !== ['noticeVersion' => $version]) {
            return $this->error('notice_changed', 409);
        }
        $this->history->acceptNotice($context, $version, $this->now());

        return $this->privateJson(['noticeAccepted' => true]);
    }

    #[Route('/me/analyses', name: 'chamilo_core_learner_coach_analyse', methods: ['POST'])]
    public function analyse(Request $request, int $courseId): JsonResponse
    {
        [$course, $session, $user, $context] = $this->context($request, $courseId);
        $this->assertWritable();
        if ([] !== $request->getPayload()->all()) {
            return $this->error('invalid_request', 400);
        }
        if (!$this->enabled($courseId)) {
            return $this->error('feature_disabled', 403);
        }
        $s = $this->settings->resolve();
        $now = $this->now();
        $prompt = $this->prompt($user, $course, $s, $now);
        $reason = null;
        $http = 409;
        if (!$this->storage->hasCourseAnalysis($course, $session)) {
            $reason = 'course_analysis_unavailable';
        } elseif ($this->examActive()) {
            $reason = 'exam_in_progress';
            $http = 423;
        } elseif (!$this->history->noticeAccepted($context, LearnerSelfServiceSettings::noticeVersion($s))) {
            $reason = 'notice_required';
        }
        if (null !== $reason) {
            $this->history->insert($context, $prompt, $now, 'rejected', $reason);

            return $this->error($reason, $http);
        }
        $reservation = $this->history->reserve($context, $s, $prompt, $now);
        $id = $reservation['id'];
        $quota = $reservation['quota'];
        if (null !== $quota['blockedReason']) {
            return $this->error($quota['blockedReason'], \in_array($quota['blockedReason'], ['request_in_progress', 'notice_required'], true) ? 409 : 429, $quota['nextAllowedAt']);
        }
        $provider = null;
        $digest = '';
        $payload = '';
        $marker = 'ssla-'.bin2hex(random_bytes(16));
        $usage = ['total_tokens' => 0, 'usage_estimated' => 0];
        $called = false;

        try {
            $stored = $this->storage->getCourseAnalysis($course, $session);
            $preferred = (string) ($stored['metadata']['provider'] ?? '');
            $available = $this->providers->getProvidersForType('text');

            try {
                $provider = $this->ai->resolveProvider($user, \in_array($preferred, $available, true) ? $preferred : null);
            } catch (Throwable) {
                $this->history->finish($id, ['status' => 'rejected', 'error_code' => 'provider_quota', 'total_tokens' => 0, 'usage_estimated' => 0]);

                return $this->error('provider_quota', 429);
            }
            $payload = json_encode($this->builder->build($course, $session, $user, '', PayloadProfile::Learner), JSON_THROW_ON_ERROR);
            if (\strlen($payload) > 24000) {
                throw new RuntimeException('Payload exceeds the learner profile limit.');
            }
            $digest = hash('sha256', $payload);
            if ($request->hasSession()) {
                $request->getSession()->save();
            }
            if (PHP_SESSION_ACTIVE === session_status()) {
                session_write_close();
            }
            $called = true;
            $raw = $this->client->chat($provider, [['role' => 'system', 'content' => $marker."\n".$prompt['systemPrompt']], ['role' => 'user', 'content' => $payload]], ['temperature' => 0.1, 'max_tokens' => 3000, 'max_output_tokens' => 3000, 'response_mime_type' => 'application/json', 'throw_on_error' => true]);
            $usage = $this->history->linkUsage($id, $context['user'], $provider, $marker, $digest, \strlen($payload));
            if (\strlen($raw) > 120000) {
                throw new UnexpectedValueException('unsafe_or_empty_output');
            }
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (!\is_array($decoded)) {
                throw new UnexpectedValueException('unsafe_or_empty_output');
            }
            $result = LearnerCoachResultNormalizer::normalize($decoded, 'young_learner' === $prompt['audience']);
            $this->history->finish($id, $usage + ['status' => 'completed', 'ai_provider' => $provider, 'payload_sha256' => $digest, 'payload_stats' => json_encode(['bytes' => \strlen($payload)], JSON_THROW_ON_ERROR), 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'completed_at' => History::date($this->now())]);
            $saved = $this->history->get($context, $id);

            return null === $saved ? $this->error('provider_error', 502) : $this->privateJson($saved, 201);
        } catch (Throwable $exception) {
            if ($called && null !== $provider) {
                try {
                    $linked = $this->history->linkUsage($id, $context['user'], $provider, $marker, $digest, \strlen($payload));
                    if (isset($linked['ai_request_id']) || !isset($usage['ai_request_id'])) {
                        $usage = $linked;
                    }
                } catch (Throwable) {
                    $usage = ['total_tokens' => History::RESERVATION_TOKENS, 'usage_estimated' => 1];
                }
            }
            $code = $exception instanceof UnexpectedValueException || $exception instanceof JsonException ? 'unsafe_or_empty_output' : 'provider_error';
            $this->history->finish($id, $usage + ['status' => 'failed', 'error_code' => $code, 'ai_provider' => $provider, 'payload_sha256' => $digest ?: null]);

            return $this->error($code, 502);
        }
    }

    #[Route('/me/analyses', name: 'chamilo_core_learner_coach_history', methods: ['GET'])]
    public function history(Request $request, int $courseId): JsonResponse
    {
        [, , , $context] = $this->context($request, $courseId);
        if (!$this->enabled($courseId)) {
            return $this->error('feature_disabled', 403);
        }

        return $this->privateJson($this->history->history($context, $request->query->getInt('page', 1)));
    }

    #[Route('/me/analyses/{id}', name: 'chamilo_core_learner_coach_get', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function getAnalysis(Request $request, int $courseId, int $id): JsonResponse
    {
        [, , , $context] = $this->context($request, $courseId);
        if (!$this->enabled($courseId)) {
            return $this->error('feature_disabled', 403);
        }
        $row = $this->history->get($context, $id);

        return null === $row ? $this->error('not_found', 404) : $this->privateJson($row);
    }

    #[Route('/me/analyses', name: 'chamilo_core_learner_coach_delete_all', methods: ['DELETE'])]
    #[Route('/me/analyses/{id}', name: 'chamilo_core_learner_coach_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(Request $request, int $courseId, ?int $id = null): JsonResponse
    {
        [, , , $context] = $this->context($request, $courseId);
        $this->assertWritable();
        if (!$this->enabled($courseId)) {
            return $this->error('feature_disabled', 403);
        }
        $count = $this->history->delete($context, $id, $this->now());

        return null !== $id && 0 === $count ? $this->error('not_found', 404) : $this->privateJson(['deleted' => $count]);
    }

    #[Route('/teacher-status', name: 'chamilo_core_learner_coach_teacher_status', methods: ['GET'])]
    public function teacherStatus(Request $request, int $courseId): JsonResponse
    {
        [$course, $session] = $this->context($request, $courseId, true);
        if (!$this->enabled($courseId)) {
            return $this->error('feature_disabled', 403);
        }

        return $this->privateJson(['enabled' => true, 'courseAnalysisAvailable' => $this->storage->hasCourseAnalysis($course, $session), 'shareWithTeachers' => $this->settings->resolve()['share']]);
    }

    #[Route('/prepare-course', name: 'chamilo_core_learner_coach_prepare', methods: ['POST'])]
    public function prepare(Request $request, int $courseId): JsonResponse
    {
        [$course, $session, $user] = $this->context($request, $courseId, true);
        $this->assertWritable();
        if (!$this->enabled($courseId)) {
            return $this->error('feature_disabled', 403);
        }

        try {
            if ($request->hasSession()) {
                $request->getSession()->save();
            }
            if (PHP_SESSION_ACTIVE === session_status()) {
                session_write_close();
            }
            $this->teacherCoach->ensureCourseAnalysis($course, $session, $user);

            return $this->privateJson(['courseAnalysisAvailable' => $this->storage->hasCourseAnalysis($course, $session)]);
        } catch (Throwable) {
            return $this->error('provider_error', 502);
        }
    }

    #[Route('/learner-analyses', name: 'chamilo_core_learner_coach_teacher_history', methods: ['GET'])]
    public function teacherHistory(Request $request, int $courseId): JsonResponse
    {
        [$course, $session, , $context] = $this->context($request, $courseId, true);
        if (!$this->enabled($courseId) || !$this->settings->resolve()['share']) {
            return $this->error('feature_disabled', 403);
        }
        $target = $this->em->find(User::class, $request->query->getInt('userId'));
        if (!$target instanceof User || !$this->student($target, $course, $session) || !$this->db->fetchOne('SELECT 1 FROM access_url_rel_user WHERE access_url_id = ? AND user_id = ?', [$context['url'], $target->getId()])) {
            return $this->error('not_found', 404);
        }
        $context['user'] = (int) $target->getId();

        return $this->privateJson($this->history->history($context, $request->query->getInt('page', 1), true));
    }

    private function context(Request $request, int $courseId, bool $teacher = false): array
    {
        [$course, $session, $user, $context] = $this->courseContext($request, $courseId, $teacher);
        if ($teacher) {
            if (!$this->canTeach($user, $course, $session)) {
                throw new AccessDeniedHttpException('Teacher access is required.');
            }
        } elseif (!$this->student($user, $course, $session)) {
            throw new AccessDeniedHttpException('Learner access is required.');
        }

        return [$course, $session, $user, $context];
    }

    /**
     * Shared portal, course and session authorization for discovery and protected operations.
     *
     * @return array{Course, ?Session, User, array{user: int, course: int, session: int, url: int}}
     */
    private function courseContext(Request $request, int $courseId, bool $teacher = false): array
    {
        if ((!$teacher && ($request->query->has('userId') || $request->getPayload()->has('userId'))) || $request->query->has('id_session') || $request->query->has('session_id') || ($request->query->has('cid') && $request->query->getInt('cid') !== $courseId)) {
            throw new BadRequestHttpException('Invalid learner context.');
        }
        $user = $this->getUser();
        $course = $this->em->find(Course::class, $courseId);
        $sid = $request->query->getInt('sid', 0);
        $session = $sid > 0 ? $this->em->find(Session::class, $sid) : null;
        $portal = $this->accessUrlHelper->getCurrent();
        $url = (int) $portal?->getId();
        if (!$portal instanceof AccessUrl || ($this->accessUrlHelper->isMultiple() && strtolower((string) parse_url($portal->getUrl(), PHP_URL_HOST)) !== strtolower($request->getHost()))) {
            throw new AccessDeniedHttpException('Invalid portal context.');
        }
        $this->platformSettings->getSetting('ai_helpers.enable_ai_helpers', true);
        $resolvedUrl = $this->platformSettings->getUrl();
        if (null !== $resolvedUrl && $resolvedUrl->getId() !== $url) {
            throw new AccessDeniedHttpException('Invalid portal settings context.');
        }
        if (!$user instanceof User || User::ANONYMOUS === $user->getStatus() || !$course instanceof Course || $url <= 0 || $sid < 0 || ($sid > 0 && (!$session instanceof Session || !$session->hasCourse($course)))) {
            throw new AccessDeniedHttpException('Invalid course access.');
        }
        if (!$this->db->fetchOne('SELECT 1 FROM access_url_rel_user WHERE access_url_id = ? AND user_id = ?', [$url, $user->getId()]) || !$this->db->fetchOne('SELECT 1 FROM access_url_rel_course WHERE access_url_id = ? AND c_id = ?', [$url, $courseId]) || ($sid > 0 && !$this->db->fetchOne('SELECT 1 FROM access_url_rel_session WHERE access_url_id = ? AND session_id = ?', [$url, $sid]))) {
            throw new AccessDeniedHttpException('Invalid portal context.');
        }
        if (null !== $session) {
            $this->denyAccessUnlessGranted(SessionVoter::VIEW, $session);
        }
        $this->denyAccessUnlessGranted(CourseVoter::VIEW, $course);

        return [$course, $session, $user, ['user' => (int) $user->getId(), 'course' => $courseId, 'session' => $sid, 'url' => $url]];
    }

    private function canTeach(User $user, Course $course, ?Session $session): bool
    {
        return $this->isGranted('ROLE_ADMIN') || (null === $session
            ? $this->isGranted(CourseVoter::EDIT, $course)
            : $session->hasUserAsGeneralCoach($user) || $session->hasCourseCoachInCourse($user, $course));
    }

    private function student(User $user, Course $course, ?Session $session): bool
    {
        return null === $session ? $course->hasUserAsStudent($user) : $session->hasUserInCourse($user, $course, Session::STUDENT);
    }

    private function assertWritable(): void
    {
        if ($this->isGranted('IS_IMPERSONATOR') || !empty($_SESSION['login_as'])) {
            throw new AccessDeniedHttpException('This action is unavailable during impersonation.');
        }
    }

    private function enabled(int $courseId): bool
    {
        return $this->features->isFeatureEnabledForCourse('course_analyser', $courseId) && $this->features->isFeatureEnabledForCourse('student_success_self_service', $courseId);
    }

    private function examActive(): bool
    {
        return !empty($_SESSION['is_in_a_test']) || $this->exam->isUserInTest();
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private function prompt(User $user, Course $course, array $s, DateTimeImmutable $now): array
    {
        return LearnerCoachPromptFactory::build($user->getLocale(), $course->getCourseLanguage(), $user->getDateOfBirth(), $now, $s['mode'], $s['age']);
    }

    private function privateJson(mixed $data, int $status = 200, array $headers = []): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store'] + $headers);
    }

    private function error(string $code, int $status, ?string $next = null): JsonResponse
    {
        $headers = null === $next ? [] : ['Retry-After' => (string) max(1, (new DateTimeImmutable($next))->getTimestamp() - time())];

        return $this->privateJson(['code' => $code, 'nextAllowedAt' => $next], $status, $headers);
    }
}
