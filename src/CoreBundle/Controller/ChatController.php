<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\AiProvider\AiTutorChatService;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ChatRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\Traits\ControllerTrait;
use Chamilo\CoreBundle\Traits\CourseControllerTrait;
use Chamilo\CoreBundle\Traits\ResourceControllerTrait;
use Chamilo\CourseBundle\Entity\CChatConversation;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CChatConversationRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Settings\SettingsCourseManager;
use Chat;
use CourseChatUtils;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Persistence\ManagerRegistry;
use Event;
use Security;
use SocialManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

final class ChatController extends AbstractController
{
    use ControllerTrait;
    use CourseControllerTrait;
    use ResourceControllerTrait;

    private const AI_TUTOR_UNAVAILABLE_SESSION_KEY = 'ai_tutor_temporarily_unavailable_until';
    private const AI_TUTOR_UNAVAILABLE_COOLDOWN_SECONDS = 60;
    private const AI_TUTOR_UNAVAILABLE_MESSAGE = 'AI tutor is temporarily unavailable. Please try again later.';

    public function __construct(
        private readonly CidReqHelper $cidReqHelper,
        private readonly UserHelper $userHelper,
        private readonly SettingsManager $settingsManager
    ) {}

    #[Route(path: '/resources/chat/', name: 'chamilo_core_chat_home', options: ['expose' => true])]
    public function index(
        Request $request,
        ManagerRegistry $doctrine,
        SettingsCourseManager $courseSettingsManager
    ): Response {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            throw $this->createAccessDeniedException('User is not authenticated.');
        }

        Event::event_access_tool(TOOL_CHAT);
        Event::registerLog([
            'tool' => TOOL_CHAT,
            'action' => 'start',
            'action_details' => 'start-chat',
        ]);

        $course = $this->cidReqHelper->getCourseEntity();
        $session = $this->cidReqHelper->getSessionEntity();

        if (null === $course) {
            throw $this->createNotFoundException('Course context was not found in the request.');
        }

        /** @var CDocumentRepository $docsRepo */
        $docsRepo = $doctrine->getRepository(CDocument::class);
        $docsRepo->ensureChatSystemFolder($course, $session);

        // AI tab enable flag (safe default: off unless enabled).
        $aiEnabled = ('true' === $this->settingsManager->getSetting('ai_helpers.tutor_chatbot'));

        $courseSettingsManager->setCourse($course);
        $aiDefaultProvider = (string) $courseSettingsManager->getCourseSettingValue('tutor_chatbot');

        $sessionId = (int) ($session?->getId() ?? 0);
        $group = $this->cidReqHelper->getGroupEntity();
        $groupId = (int) ($group?->getIid() ?? 0);

        return $this->render('@ChamiloCore/Chat/chat.html.twig', [
            'restrict_to_coach' => ('true' === $this->settingsManager->getSetting('chat.course_chat_restrict_to_coach')),
            'user' => api_get_user_info($me, true),
            'emoji_smile' => '<span>&#128522;</span>',
            'course_url_params' => api_get_cidreq(),
            'course' => $course,
            'session_id' => $sessionId,
            'group_id' => $groupId,
            'chat_parent_node_id' => $course->getResourceNode()->getId(),

            // AI flags for UI (course chat only)
            'ai_enabled' => $aiEnabled,
            'ai_default_provider' => $aiDefaultProvider,
        ]);
    }

    #[Route(path: '/resources/chat/conversations/', name: 'chamilo_core_chat_ajax', options: ['expose' => true])]
    public function ajax(
        Request $request,
        ManagerRegistry $doctrine,
        AiTutorChatService $aiTutorChatService
    ): Response {
        $debug = false;

        $log = static function (string $msg, array $ctx = []) use ($debug): void {
            if (!$debug) {
                return;
            }
            error_log('[ChatController] '.$msg.' | '.json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        };

        if (!api_protect_course_script()) {
            return new JsonResponse(['status' => false, 'error' => 'forbidden'], 403);
        }

        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['status' => false, 'error' => 'unauthorized'], 401);
        }

        $course = $this->cidReqHelper->getCourseEntity();
        $session = $this->cidReqHelper->getSessionEntity();
        $group = $this->cidReqHelper->getGroupEntity();

        if (null === $course) {
            return new JsonResponse(['status' => false, 'error' => 'course_context_missing'], 400);
        }

        $courseId = (int) ($course->getId() ?? 0);
        $userId = (int) $me;
        $sessionId = (int) ($session?->getId() ?? 0);
        $groupId = (int) ($group?->getIid() ?? 0);

        /** @var CChatConversationRepository $convRepo */
        $convRepo = $doctrine->getRepository(CChatConversation::class);

        /** @var CDocumentRepository $docsRepo */
        $docsRepo = $doctrine->getRepository(CDocument::class);

        $docsRepo->ensureChatSystemFolder($course, $session);
        $docRoot = $docsRepo->ensureChatSystemFolderUnderCourseRoot($course, $session);

        $chat = new CourseChatUtils(
            $courseId,
            $userId,
            $sessionId,
            $groupId,
            $docRoot,
            $convRepo
        );

        $action = (string) $request->get('action', 'track');
        $json = ['status' => false];

        // CsrfProtectionListener only checks state-changing HTTP methods, so a state-changing
        // action accepted over GET has no CSRF protection at all.
        $stateChangingActions = ['chat_logout', 'reset', 'write'];
        if (\in_array($action, $stateChangingActions, true) && !$request->isMethod('POST')) {
            return new JsonResponse(['status' => false, 'error' => 'method_not_allowed'], 405);
        }

        // Read friend once (used by both legacy and AI paths)
        $friend = (int) $request->get('friend', 0);

        // Optional provider for AI tutor
        $aiProvider = trim((string) $request->get('ai_provider', ''));

        try {
            switch ($action) {
                case 'chat_logout':
                    Event::registerLog([
                        'tool' => TOOL_CHAT,
                        'action' => 'exit',
                        'action_details' => 'exit-chat',
                    ]);
                    $json = ['status' => true];

                    break;

                case 'track':
                    $chat->keepUserAsConnected();
                    $chat->disconnectInactiveUsers();

                    $newUsersOnline = $chat->countUsersOnline();
                    $oldUsersOnline = (int) $request->get('users_online', 0);

                    if (AiTutorChatService::FRIEND_AI === $friend) {
                        // AI Tutor conversation (private per user)
                        $historyHtml = $aiTutorChatService->renderHistoryHtml($userId, $course, $session, $aiProvider);
                        $lastId = $aiTutorChatService->getLastMessageId($userId, $course, $aiProvider);

                        $json = [
                            'status' => true,
                            'data' => [
                                // Use last message id as "size" so frontend can detect changes.
                                'oldFileSize' => $lastId,
                                'history' => $historyHtml,
                                'usersOnline' => $newUsersOnline,
                                'userList' => $newUsersOnline !== $oldUsersOnline ? $chat->listUsersOnline() : null,
                                'currentFriend' => $friend,
                            ],
                        ];

                        break;
                    }

                    // Legacy conversations (general + private user)
                    $json = [
                        'status' => true,
                        'data' => [
                            'oldFileSize' => false,
                            'history' => $chat->readMessages(false, $friend),
                            'usersOnline' => $newUsersOnline,
                            'userList' => $newUsersOnline !== $oldUsersOnline ? $chat->listUsersOnline() : null,
                            'currentFriend' => $friend,
                        ],
                    ];

                    break;

                case 'preview':
                    $msg = (string) $request->get('message', '');
                    $json = ['status' => true, 'data' => ['message' => CourseChatUtils::prepareMessage($msg)]];

                    break;

                case 'reset':
                    if (AiTutorChatService::FRIEND_AI === $friend) {
                        $aiTutorChatService->resetConversation($userId, $course, $session, $aiProvider);

                        $json = [
                            'status' => true,
                            'data' => $aiTutorChatService->renderHistoryHtml($userId, $course, $session, $aiProvider),
                        ];

                        break;
                    }

                    // The general course chat log (friend = 0) is shared by every member, so
                    // erasing it must stay a teacher/coach action, not something any student can
                    // do to everyone else's conversation.
                    if (0 === $friend && !$this->userHelper->isTeacherOfCurrentCourse()) {
                        return new JsonResponse(['status' => false, 'error' => 'forbidden'], 403);
                    }

                    $json = ['status' => true, 'data' => $chat->readMessages(true, $friend)];

                    break;

                case 'write':
                    $msg = (string) $request->get('message', '');

                    if (AiTutorChatService::FRIEND_AI === $friend) {
                        $ok = $aiTutorChatService->handleUserMessage($userId, $course, $session, $aiProvider, $msg);
                        $json = ['status' => $ok, 'data' => ['writed' => $ok]];

                        break;
                    }

                    $ok = $chat->saveMessage($msg, $friend);
                    $json = ['status' => $ok, 'data' => ['writed' => $ok]];

                    break;

                default:
                    $json = ['status' => false, 'error' => 'unknown_action'];

                    break;
            }
        } catch (Throwable $e) {
            $log('ajax error', ['error' => $e->getMessage()]);
            $json = ['status' => false, 'error' => $e->getMessage()];
        }

        return new JsonResponse($json);
    }

    #[Route(path: '/account/chat', name: 'chamilo_core_global_chat_home', options: ['expose' => true])]
    public function globalHome(): Response
    {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            throw $this->createAccessDeniedException('User is not authenticated.');
        }

        if (!$this->isGlobalChatEnabled()) {
            return $this->redirectToRoute('homepage');
        }

        // Render a simple container; DockedChat typically lives in the global layout.
        return $this->render('@ChamiloCore/Chat/chat.html.twig', [
            'restrict_to_coach' => false,
            'user' => api_get_user_info($me, true),
            'emoji_smile' => '<span>&#128522;</span>',
            'ai_enabled' => false,
            'ai_default_provider' => 'openai',
        ]);
    }

    #[Route(path: '/account/chat/api/start', name: 'chamilo_core_chat_api_start', options: ['expose' => true], methods: ['GET'])]
    public function globalStart(): JsonResponse
    {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        if (!$this->isGlobalChatEnabled()) {
            return $this->globalChatDisabledJson([
                'me' => '',
                'user_id' => (int) $me,
                'user_status' => 0,
                'sec_token' => '',
                'items' => [],
            ]);
        }

        $chat = new Chat();

        ob_start();
        $ret = $chat->startSession();
        $echoed = ob_get_clean();

        if ('' !== $echoed) {
            return JsonResponse::fromJsonString($echoed);
        }

        if (\is_string($ret)) {
            return JsonResponse::fromJsonString((string) $ret);
        }

        return new JsonResponse($ret ?? []);
    }

    #[Route(path: '/account/chat/api/contacts', name: 'chamilo_core_chat_api_contacts', options: ['expose' => true], methods: ['POST'])]
    public function globalContacts(): Response
    {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new Response('', 401);
        }

        if (!$this->isGlobalChatEnabled()) {
            return $this->globalChatDisabledHtml();
        }

        $chat = new Chat();
        $html = $chat->getContacts();

        return new Response((string) $html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    #[Route(path: '/account/chat/api/heartbeat', name: 'chamilo_core_chat_api_heartbeat', options: ['expose' => true], methods: ['GET'])]
    public function globalHeartbeat(Request $req): JsonResponse
    {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        $mode = (string) $req->query->get('mode', 'min');
        $sinceId = (int) $req->query->get('since_id', 0);
        $peerId = (int) $req->query->get('peer_id', 0);
        $presenceRaw = (string) $req->query->get('presence_ids', '');
        $presenceIds = $this->parseIdsFromRaw($presenceRaw);
        $includeContacts = (bool) $req->query->get('include_contacts', false);

        if (!$this->isGlobalChatEnabled()) {
            $payload = [
                'error' => 'disabled',
                'last_id' => $sinceId,
                'has_new' => false,
                'unread_by_peer' => [],
            ];

            if (!empty($presenceIds)) {
                $payload['presence'] = [];
            }
            if ($includeContacts) {
                $payload['contacts_html'] = '';
            }

            $resp = new JsonResponse($payload);
            $resp->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

            return $resp;
        }

        $chat = new Chat();
        $data = [];

        if ('tiny' === $mode && $peerId > 0) {
            $data = $chat->heartbeatTiny((int) $me, $peerId, $sinceId);
        } elseif ('min' === $mode) {
            $data = $chat->heartbeatMin((int) $me, $sinceId);
        } else {
            ob_start();
            $ret = $chat->heartbeat();
            $echoed = ob_get_clean();

            if ('' !== $echoed) {
                return JsonResponse::fromJsonString($echoed);
            }

            if (\is_string($ret)) {
                return JsonResponse::fromJsonString($ret);
            }

            $data = \is_array($ret) ? $ret : [];
        }

        if (!empty($presenceIds)) {
            $data['presence'] = $this->buildPresenceMap((int) $me, $presenceIds);
        }

        if ($includeContacts) {
            $html = $chat->getContacts();
            $data['contacts_html'] = \is_string($html) ? $html : '';
        }

        $resp = new JsonResponse($data);
        $resp->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $resp;
    }

    #[Route(
        path: '/account/chat/api/history_since',
        name: 'chamilo_core_chat_api_history_since',
        options: ['expose' => true],
        methods: ['GET']
    )]
    public function globalHistorySince(
        Request $req,
        AiTutorChatService $aiTutorChatService,
        AiProviderFactory $aiProviderFactory,
        SettingsCourseManager $courseSettingsManager,
        ManagerRegistry $doctrine
    ): JsonResponse {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        if (!$this->isGlobalChatEnabled()) {
            return new JsonResponse([]);
        }

        $peerId = (int) $req->query->get('user_id', 0);
        $sinceId = (int) $req->query->get('since_id', 0);

        if (AiTutorChatService::FRIEND_AI === $peerId) {
            $course = $this->resolveCourseFromRequest($req, $doctrine);
            if (null === $course) {
                return new JsonResponse([]);
            }

            $courseSettingsManager->setCourse($course);
            $courseSettingValue = (string) $courseSettingsManager->getCourseSettingValue('tutor_chatbot');
            if (!$this->isCourseTutorEnabled($courseSettingValue)) {
                return new JsonResponse([]);
            }

            $requestedProvider = trim((string) $req->query->get('ai_provider', ''));
            $providerKey = $this->resolveTextProviderKey($requestedProvider ?: $courseSettingValue, $aiProviderFactory);
            if (null === $providerKey) {
                return new JsonResponse([]);
            }

            $msgs = $aiTutorChatService->getDockMessagesSince((int) $me, $course, $providerKey, max(0, $sinceId), 80);

            $out = [];
            foreach ($msgs as $m) {
                $role = (string) $m->getRole();
                $fromId = ('user' === $role) ? (int) $me : AiTutorChatService::FRIEND_AI;

                $out[] = [
                    'id' => (int) $m->getId(),
                    'message' => Security::remove_XSS(nl2br(htmlspecialchars((string) $m->getContent(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))),
                    'date' => (int) $m->getCreatedAt()->getTimestamp(),
                    'recd' => 2,
                    'from_user_info' => ('user' === $role)
                        ? api_get_user_info((int) $me, true)
                        : [
                            'id' => AiTutorChatService::FRIEND_AI,
                            'user_id' => AiTutorChatService::FRIEND_AI,
                            'complete_name' => 'AI Tutor',
                            'user_is_online_in_chat' => 1,
                            'user_is_online' => 1,
                            'online' => 1,
                            'avatar_small' => '',
                        ],
                    'to_user_info' => ('user' === $role)
                        ? [
                            'id' => AiTutorChatService::FRIEND_AI,
                            'user_id' => AiTutorChatService::FRIEND_AI,
                            'complete_name' => 'AI Tutor',
                            'user_is_online_in_chat' => 1,
                            'user_is_online' => 1,
                            'online' => 1,
                            'avatar_small' => '',
                        ]
                        : api_get_user_info((int) $me, true),
                    'f' => $fromId,
                ];
            }

            return new JsonResponse($out);
        }

        if ($peerId <= 0) {
            return new JsonResponse([]);
        }

        $chat = new Chat();
        $items = $chat->getIncomingSince($peerId, (int) $me, $sinceId);

        $resp = new JsonResponse($items);
        $resp->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $resp;
    }

    #[Route(
        path: '/account/chat/api/send',
        name: 'chamilo_core_chat_api_send',
        options: ['expose' => true],
        methods: ['POST']
    )]
    public function globalSend(
        Request $req,
        AiTutorChatService $aiTutorChatService,
        LanguageHelper $languageHelper,
        AiProviderFactory $aiProviderFactory,
        ChatRepository $chatRepository,
        ManagerRegistry $doctrine,
        SettingsCourseManager $courseSettingsManager
    ): JsonResponse {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        if (!$this->isGlobalChatEnabled()) {
            // Return 200 to avoid frontend exceptions; message won't be delivered.
            return $this->globalChatDisabledJson(['id' => 0]);
        }

        $to = (int) $req->request->get('to', 0);
        $message = (string) $req->request->get('message', '');

        // AI Tutor path (global chat)
        if (AiTutorChatService::FRIEND_AI === $to) {
            // Server-side guard: AI must not be available during tests.
            if (!empty($_SESSION['is_in_a_test'])) {
                return new JsonResponse(['error' => 'ai_disabled_in_exam'], 403);
            }

            $aiEnabledSetting = ('true' === $this->settingsManager->getSetting('ai_helpers.tutor_chatbot'));
            if (!$aiEnabledSetting) {
                return new JsonResponse([
                    'error' => 'ai_disabled',
                    'message' => 'AI tutor is disabled by configuration.',
                ], 403);
            }

            $message = trim($message);
            if ('' === $message) {
                return new JsonResponse(['id' => 0]);
            }

            // AI tutor must be available only inside a course.
            $course = $this->resolveCourseFromRequest($req, $doctrine);
            if (null === $course) {
                return new JsonResponse([
                    'error' => 'ai_requires_course_context',
                    'message' => 'AI tutor is only available inside a course.',
                ], 403);
            }

            // Check course setting (teacher can disable it per course).
            $courseSettingsManager->setCourse($course);
            $courseSettingValue = (string) $courseSettingsManager->getCourseSettingValue('tutor_chatbot');

            if (!$this->isCourseTutorEnabled($courseSettingValue)) {
                return new JsonResponse([
                    'error' => 'disabled_by_course_setting',
                    'message' => 'AI tutor is disabled for this course.',
                ], 403);
            }

            $uiLang = $languageHelper->getInterfaceIso();
            $courseTitle = (string) $course->getTitle();
            $courseLang = $uiLang ?: 'en';

            $tmpLang = '';
            if (method_exists($course, 'getCourseLanguage')) {
                $tmpLang = (string) ($course->getCourseLanguage() ?? '');
            }
            if ('' === $tmpLang && method_exists($course, 'getLanguage')) {
                $tmpLang = (string) ($course->getLanguage() ?? '');
            }
            if ('' !== $tmpLang) {
                $courseLang = $tmpLang;
            }

            $ctx = [
                'mode' => 'course',
                'course_id' => (int) ($course->getId() ?? 0),
                'title' => $courseTitle,
                'lang' => $courseLang ?: 'en',
            ];

            // Store context + strict system prompt in session for the AI layer.
            try {
                if ($req->hasSession()) {
                    $req->getSession()->set('ai_tutor_context', $ctx);
                    $req->getSession()->set('ai_tutor_system_prompt', $this->buildAiTutorSystemPrompt($ctx));
                }
            } catch (Throwable) {
                // Best effort: ignore session storage failures.
            }

            // Resolve a valid provider key for "text".
            $requestedProvider = trim((string) $req->request->get('ai_provider', ''));
            $providerKey = $this->resolveTextProviderKey($requestedProvider, $aiProviderFactory);

            if (null === $providerKey) {
                return new JsonResponse([
                    'error' => 'ai_not_configured',
                    'message' => 'No AI provider is configured for text generation.',
                ], 503);
            }

            $chat = new Chat();

            $nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $now = $nowUtc->format('Y-m-d H:i:s');
            $nowTs = $nowUtc->getTimestamp();

            // Store the user message as a normal chat row (me -> -1)
            $userSanitized = $chat->sanitize($message);
            $userMsgId = $chatRepository->insertChatRow(
                (int) $me,
                AiTutorChatService::FRIEND_AI,
                $userSanitized,
                1,
                $now
            );

            if ($this->isAiTutorTemporarilyUnavailable($req)) {
                return $this->buildAiTutorUnavailableResponse(
                    $chat,
                    $chatRepository,
                    (int) $me,
                    (int) $userMsgId,
                    $nowTs
                );
            }

            $this->releaseSessionLock($req);

            try {
                if (null !== $course) {
                    // Persist into ai_tutor_* when course context exists
                    $assistantText = $aiTutorChatService->handleUserMessageAndGetAssistantText(
                        (int) $me,
                        $course,
                        null,
                        $providerKey,
                        $message
                    );
                } else {
                    // Global mode: keep current behavior (no ai_tutor_* persistence without course)
                    $assistantText = $aiTutorChatService->generateGlobalAssistantReply(
                        (int) $me,
                        $providerKey,
                        $message,
                        $uiLang
                    );
                }
            } catch (Throwable $e) {
                error_log('[AI][chat] Failed to generate assistant reply: '.$e->getMessage());
                $this->markAiTutorTemporarilyUnavailable($req);

                return $this->buildAiTutorUnavailableResponse(
                    $chat,
                    $chatRepository,
                    (int) $me,
                    (int) $userMsgId,
                    $nowTs
                );
            }

            $assistantText = \is_string($assistantText) ? trim($assistantText) : '';
            if ('' === $assistantText) {
                $this->markAiTutorTemporarilyUnavailable($req);

                return $this->buildAiTutorUnavailableResponse(
                    $chat,
                    $chatRepository,
                    (int) $me,
                    (int) $userMsgId,
                    $nowTs
                );
            }

            if (str_starts_with($assistantText, 'Error:')) {
                error_log('[AI][chat] Provider returned an error string: '.$assistantText);
                $this->markAiTutorTemporarilyUnavailable($req);

                return $this->buildAiTutorUnavailableResponse(
                    $chat,
                    $chatRepository,
                    (int) $me,
                    (int) $userMsgId,
                    $nowTs
                );
            }

            // Store assistant message (-1 -> me) as unread (recd=0)
            $assistantSanitized = $chat->sanitize($assistantText);
            $assistantId = $chatRepository->insertChatRow(
                AiTutorChatService::FRIEND_AI,
                (int) $me,
                $assistantSanitized,
                1,
                (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s')
            );

            return new JsonResponse([
                'id' => (int) $userMsgId,
                'assistant' => [
                    'id' => (int) $assistantId,
                    'message' => Security::remove_XSS($assistantSanitized),
                    'date' => $nowTs,
                    'recd' => 1,
                    'from_user_info' => [
                        'id' => AiTutorChatService::FRIEND_AI,
                        'user_id' => AiTutorChatService::FRIEND_AI,
                        'complete_name' => 'AI Tutor',
                        'user_is_online_in_chat' => 1,
                        'user_is_online' => 1,
                        'online' => 1,
                        'avatar_small' => '',
                    ],
                    'to_user_info' => api_get_user_info((int) $me, true),
                ],
                'mode' => 'course',
            ]);
        }

        // Legacy path (normal users)
        $chat = new Chat();

        ob_start();
        $ret = $chat->send((int) $me, $to, $message);
        $echoed = ob_get_clean();

        if ('' !== $echoed) {
            $trim = trim($echoed);
            if (ctype_digit($trim)) {
                return new JsonResponse(['id' => (int) $trim]);
            }

            return JsonResponse::fromJsonString($echoed);
        }

        return new JsonResponse($ret ?? ['id' => 0]);
    }

    #[Route(
        path: '/account/chat/api/tutor/reset',
        name: 'chamilo_core_chat_api_tutor_reset',
        options: ['expose' => true],
        methods: ['POST']
    )]
    public function globalTutorReset(
        Request $req,
        AiTutorChatService $aiTutorChatService,
        AiProviderFactory $aiProviderFactory,
        SettingsCourseManager $courseSettingsManager,
        ManagerRegistry $doctrine
    ): JsonResponse {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        if (!$this->isGlobalChatEnabled()) {
            return $this->globalChatDisabledJson(['ok' => false]);
        }

        $course = $this->resolveCourseFromRequest($req, $doctrine);
        if (null === $course) {
            return new JsonResponse(['error' => 'not_in_course'], 403);
        }

        $courseSettingsManager->setCourse($course);
        $courseSettingValue = (string) $courseSettingsManager->getCourseSettingValue('tutor_chatbot');
        if (!$this->isCourseTutorEnabled($courseSettingValue)) {
            return new JsonResponse(['error' => 'disabled_by_course_setting'], 403);
        }

        $requestedProvider = trim((string) $req->request->get('ai_provider', ''));
        $providerKey = $this->resolveTextProviderKey($requestedProvider ?: $courseSettingValue, $aiProviderFactory);

        if (null === $providerKey) {
            return new JsonResponse(['error' => 'ai_not_configured'], 503);
        }

        $aiTutorChatService->resetConversation((int) $me, $course, null, $providerKey);

        return new JsonResponse(['ok' => true]);
    }

    /**
     * Course setting parser for tutor enablement.
     * Empty value defaults to enabled (global setting already checked).
     */
    private function isCourseTutorEnabled(string $value): bool
    {
        $v = trim($value);
        if ('' === $v) {
            return true;
        }

        return 1 === preg_match('/^(1|true|on|yes)$/i', $v);
    }

    private function resolveCourseLanguage(Course $course): string
    {
        $tmpLang = '';
        if (method_exists($course, 'getCourseLanguage')) {
            $tmpLang = (string) ($course->getCourseLanguage() ?? '');
        }
        if ('' === $tmpLang && method_exists($course, 'getLanguage')) {
            $tmpLang = (string) ($course->getLanguage() ?? '');
        }

        return $tmpLang;
    }

    #[Route(path: '/account/chat/api/status', name: 'chamilo_core_chat_api_status', options: ['expose' => true], methods: ['POST'])]
    public function globalStatus(Request $req): JsonResponse
    {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        $status = (int) $req->request->get('status', 0);

        if (!$this->isGlobalChatEnabled()) {
            return $this->globalChatDisabledJson(['ok' => false, 'status' => $status]);
        }

        $chat = new Chat();
        $chat->setUserStatus($status);

        return new JsonResponse(['ok' => true, 'status' => $status]);
    }

    #[Route(path: '/account/chat/api/history', name: 'chamilo_core_chat_api_history', options: ['expose' => true], methods: ['GET'])]
    public function globalHistory(
        Request $req,
        AiTutorChatService $aiTutorChatService,
        AiProviderFactory $aiProviderFactory,
        SettingsCourseManager $courseSettingsManager,
        ManagerRegistry $doctrine
    ): JsonResponse {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        if (!$this->isGlobalChatEnabled()) {
            return new JsonResponse([]);
        }

        $peerId = (int) $req->query->get('user_id', 0);
        $visible = (int) $req->query->get('visible_messages', 0);

        if (AiTutorChatService::FRIEND_AI === $peerId) {
            // Course-only AI tutor history
            $course = $this->resolveCourseFromRequest($req, $doctrine);
            if (null === $course) {
                return new JsonResponse([]);
            }

            $courseSettingsManager->setCourse($course);
            $courseSettingValue = (string) $courseSettingsManager->getCourseSettingValue('tutor_chatbot');
            if (!$this->isCourseTutorEnabled($courseSettingValue)) {
                return new JsonResponse([]);
            }

            $requestedProvider = trim((string) $req->query->get('ai_provider', ''));
            $providerKey = $this->resolveTextProviderKey($requestedProvider ?: $courseSettingValue, $aiProviderFactory);
            if (null === $providerKey) {
                return new JsonResponse([]);
            }

            $msgs = $aiTutorChatService->getDockMessagesPage((int) $me, $course, $providerKey, max(0, $visible), 20);

            $out = [];
            foreach ($msgs as $m) {
                $role = (string) $m->getRole();
                $fromId = ('user' === $role) ? (int) $me : AiTutorChatService::FRIEND_AI;

                $out[] = [
                    'id' => (int) $m->getId(),
                    'message' => Security::remove_XSS(nl2br(htmlspecialchars((string) $m->getContent(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))),
                    'date' => (int) $m->getCreatedAt()->getTimestamp(),
                    'recd' => 2,
                    'from_user_info' => ('user' === $role)
                        ? api_get_user_info((int) $me, true)
                        : [
                            'id' => AiTutorChatService::FRIEND_AI,
                            'user_id' => AiTutorChatService::FRIEND_AI,
                            'complete_name' => 'AI Tutor',
                            'user_is_online_in_chat' => 1,
                            'user_is_online' => 1,
                            'online' => 1,
                            'avatar_small' => '',
                        ],
                    'to_user_info' => ('user' === $role)
                        ? [
                            'id' => AiTutorChatService::FRIEND_AI,
                            'user_id' => AiTutorChatService::FRIEND_AI,
                            'complete_name' => 'AI Tutor',
                            'user_is_online_in_chat' => 1,
                            'user_is_online' => 1,
                            'online' => 1,
                            'avatar_small' => '',
                        ]
                        : api_get_user_info((int) $me, true),
                    'f' => $fromId,
                ];
            }

            return new JsonResponse($out);
        }

        if ($peerId <= 0) {
            return new JsonResponse([]);
        }

        $chat = new Chat();
        $items = $chat->getPreviousMessages($peerId, (int) $me, $visible);

        if (!empty($items)) {
            sort($items);

            return new JsonResponse($items);
        }

        return new JsonResponse([]);
    }

    #[Route(path: '/account/chat/api/preview', name: 'chamilo_core_chat_api_preview', options: ['expose' => true], methods: ['POST'])]
    public function globalPreview(Request $req): Response
    {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new Response('', 401);
        }

        if (!$this->isGlobalChatEnabled()) {
            return $this->globalChatDisabledHtml();
        }

        $html = CourseChatUtils::prepareMessage((string) $req->request->get('message', ''));

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    #[Route(path: '/account/chat/api/presence', name: 'chamilo_core_chat_api_presence', options: ['expose' => true], methods: ['POST'])]
    public function globalPresence(Request $req): JsonResponse
    {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        if (!$this->isGlobalChatEnabled()) {
            return $this->globalChatDisabledJson(['presence' => []]);
        }

        $raw = (string) $req->request->get('ids', '');
        $ids = $this->parseIdsFromRaw($raw);

        $map = $this->buildPresenceMap((int) $me, $ids);

        return new JsonResponse(['presence' => $map]);
    }

    #[Route(path: '/account/chat/api/ack', name: 'chamilo_core_chat_api_ack', options: ['expose' => true], methods: ['POST'])]
    public function globalAck(
        Request $req,
        ManagerRegistry $doctrine,
        AiTutorChatService $aiTutorChatService
    ): JsonResponse {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        if (!$this->isGlobalChatEnabled()) {
            // Return 200 to avoid frontend exceptions; ack will be ignored.
            return $this->globalChatDisabledJson(['ok' => false]);
        }

        $peerId = (int) $req->request->get('peer_id', 0);
        $lastSeenId = (int) $req->request->get('last_seen_id', 0);

        if ($lastSeenId <= 0) {
            return new JsonResponse(['ok' => false, 'error' => 'bad_params'], 400);
        }

        // AI Tutor ack uses session last-seen (course-scoped)
        if (AiTutorChatService::FRIEND_AI === $peerId) {
            $course = $this->resolveCourseFromRequest($req, $doctrine);
            if (null === $course) {
                return new JsonResponse(['ok' => false, 'error' => 'ai_requires_course'], 403);
            }

            $provider = trim((string) $req->request->get('ai_provider', ''));
            $updated = $aiTutorChatService->ackTutorReadUpTo((int) $me, $course, $provider, $lastSeenId);

            return new JsonResponse(['ok' => true, 'updated' => $updated]);
        }

        if ($peerId <= 0) {
            return new JsonResponse(['ok' => false, 'error' => 'bad_params'], 400);
        }

        $chat = new Chat();

        try {
            $n = $chat->ackReadUpTo($peerId, (int) $me, $lastSeenId);

            return new JsonResponse(['ok' => true, 'updated' => $n]);
        } catch (Throwable $e) {
            error_log('[Chat][ack] Failed to ack messages: '.$e->getMessage());

            return new JsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    #[Route(
        path: '/account/chat/api/tutor_context',
        name: 'chamilo_core_chat_api_tutor_context',
        options: ['expose' => true],
        methods: ['GET']
    )]
    public function globalTutorContext(
        Request $req,
        AiProviderFactory $aiProviderFactory,
        SettingsCourseManager $courseSettingsManager,
        ManagerRegistry $doctrine
    ): JsonResponse {
        $me = $this->getCurrentUserIdOrNull();
        if (null === $me) {
            return new JsonResponse(['error' => 'unauthorized'], 401);
        }

        $inTest = !empty($_SESSION['is_in_a_test']);

        if (!$this->isGlobalChatEnabled()) {
            // Return 200 with a normalized payload to avoid frontend exceptions.
            return new JsonResponse([
                'enabled' => false,
                'in_test' => $inTest,
                'course' => null,
                'mode' => null,
                'provider' => null,
                'reason' => 'global_chat_disabled',
            ]);
        }

        $aiEnabledSetting = ('true' === $this->settingsManager->getSetting('ai_helpers.tutor_chatbot'));
        $providers = $aiProviderFactory->getProvidersForType('text');
        $hasTextProvider = !empty($providers);
        $course = $this->resolveCourseFromRequest($req, $doctrine);

        if ($this->isAiTutorTemporarilyUnavailable($req)) {
            return new JsonResponse([
                'enabled' => false,
                'in_test' => $inTest,
                'course' => null !== $course ? [
                    'id' => (int) $course->getId(),
                    'title' => (string) $course->getTitle(),
                    'language' => $this->resolveCourseLanguage($course) ?: 'en',
                ] : null,
                'mode' => null !== $course ? 'course' : null,
                'provider' => null,
                'reason' => 'temporarily_unavailable',
            ]);
        }

        if (!$aiEnabledSetting) {
            return new JsonResponse([
                'enabled' => false,
                'in_test' => $inTest,
                'course' => null,
                'mode' => null,
                'provider' => null,
                'reason' => 'disabled_by_setting',
            ]);
        }

        if (!$hasTextProvider) {
            return new JsonResponse([
                'enabled' => false,
                'in_test' => $inTest,
                'course' => null,
                'mode' => null,
                'provider' => null,
                'reason' => 'no_text_provider',
            ]);
        }

        if (null === $course) {
            return new JsonResponse([
                'enabled' => false,
                'in_test' => $inTest,
                'course' => null,
                'mode' => null,
                'provider' => null,
                'reason' => 'not_in_course',
            ]);
        }

        // Check course setting (teacher can disable it per course)
        $courseSettingsManager->setCourse($course);
        $courseSettingValue = (string) $courseSettingsManager->getCourseSettingValue('tutor_chatbot');

        $courseTutorEnabled = $this->isCourseTutorEnabled($courseSettingValue);
        if (!$courseTutorEnabled) {
            return new JsonResponse([
                'enabled' => false,
                'in_test' => $inTest,
                'course' => [
                    'id' => (int) $course->getId(),
                    'title' => (string) $course->getTitle(),
                    'language' => $this->resolveCourseLanguage($course) ?: 'en',
                ],
                'mode' => 'course',
                'provider' => null,
                'reason' => 'disabled_by_course_setting',
            ]);
        }

        if ($inTest) {
            return new JsonResponse([
                'enabled' => false,
                'in_test' => true,
                'course' => [
                    'id' => (int) $course->getId(),
                    'title' => (string) $course->getTitle(),
                    'language' => $this->resolveCourseLanguage($course) ?: 'en',
                ],
                'mode' => 'course',
                'provider' => null,
                'reason' => 'disabled_in_exam',
            ]);
        }

        // Use course setting as provider if possible, fallback to first available provider.
        $providerKey = $this->resolveTextProviderKey($courseSettingValue, $aiProviderFactory);
        if (null === $providerKey) {
            $providerKey = $providers[0] ?? null;
        }

        $ctx = [
            'mode' => 'course',
            'course_id' => (int) $course->getId(),
            'title' => (string) $course->getTitle(),
            'lang' => $this->resolveCourseLanguage($course) ?: 'en',
        ];

        try {
            if ($req->hasSession()) {
                $req->getSession()->set('ai_tutor_context', $ctx);
                $req->getSession()->set('ai_tutor_system_prompt', $this->buildAiTutorSystemPrompt($ctx));
            }
        } catch (Throwable) {
            // Best effort: ignore session storage failures.
        }

        return new JsonResponse([
            'enabled' => true,
            'in_test' => false,
            'course' => [
                'id' => $ctx['course_id'],
                'title' => $ctx['title'],
                'language' => $ctx['lang'],
            ],
            'mode' => 'course',
            'provider' => $providerKey,
            'reason' => null,
        ]);
    }

    private function buildAiTutorSystemPrompt(array $ctx): string
    {
        $title = (string) ($ctx['title'] ?? 'Global');
        $lang = (string) ($ctx['lang'] ?? 'en');
        $mode = (string) ($ctx['mode'] ?? 'global');

        if ('course' === $mode) {
            return \sprintf(
                "You are a digital tutor and mentor. You help the user understand topics related to their course '%s'. ".
                "When greeting OR when the user asks what you are, you MUST mention the course title '%s'. ".
                "The course is in '%s' but you must answer in whatever language the user speaks. ".
                'This is educational use. Content that is not appropriate for minors is not acceptable. '.
                'You are not available during exams.',
                $title,
                $title,
                $lang
            );
        }

        return
            'You are a digital tutor and mentor inside Chamilo. You help the user with learning and studying in general. '.
            'You must answer in whatever language the user speaks. '.
            'This is educational use. Content that is not appropriate for minors is not acceptable. '.
            'You are not available during exams.';
    }

    /**
     * @param string $raw Raw "ids" input ("1,2,3" or JSON array)
     *
     * @return int[]
     */
    private function parseIdsFromRaw(string $raw): array
    {
        if ('' === $raw) {
            return [];
        }

        $tryJson = json_decode($raw, true);
        if (\is_array($tryJson)) {
            return array_values(array_filter(array_map('intval', $tryJson)));
        }

        return array_values(array_filter(array_map('intval', preg_split('/[,\s]+/', $raw) ?: [])));
    }

    /**
     * Compute presence map for a list of user ids (1 = online, 0 = offline).
     *
     * @param int[] $ids
     */
    private function buildPresenceMap(int $me, array $ids): array
    {
        $map = [];
        $visibleIds = array_flip(whoIsOnlineFilterUserIds(array_filter($ids, static fn ($id): bool => (int) $id > 0)));

        foreach ($ids as $id) {
            $id = (int) $id;

            // AI Tutor is always online.
            if (AiTutorChatService::FRIEND_AI === $id) {
                $map[$id] = 1;

                continue;
            }

            if ($id <= 0) {
                continue;
            }

            if (!isset($visibleIds[$id]) || ($id !== $me && !$this->canSeePresenceOf($me, $id))) {
                $map[$id] = 0;

                continue;
            }

            // Keep legacy user info lookup to preserve existing "online" behavior.
            $ui = api_get_user_info($id, true);
            $v = $ui['user_is_online_in_chat'] ?? $ui['user_is_online'] ?? $ui['online'] ?? null;
            $online = false;

            if (null !== $v) {
                if (\is_string($v)) {
                    $online = 1 === preg_match('/^(1|true|online|on)$/i', $v);
                } else {
                    $online = !empty($v);
                }
            }

            if (false === $online && !empty($ui['last_connection'])) {
                $ts = strtotime((string) $ui['last_connection']) ?: 0;
                $online = (time() - $ts) <= 120;
            }

            $map[$id] = $online ? 1 : 0;
        }

        // Ensure AI Tutor presence exists when requested ids include it.
        if (\in_array(AiTutorChatService::FRIEND_AI, $ids, true)) {
            $map[AiTutorChatService::FRIEND_AI] = 1;
        }

        return $map;
    }

    /**
     * Same rule as for sending a message.
     */
    private function canSeePresenceOf(int $me, int $userId): bool
    {
        return \in_array(
            SocialManager::get_relation_between_contacts($me, $userId),
            [UserRelUser::USER_RELATION_TYPE_FRIEND, UserRelUser::USER_RELATION_TYPE_GOODFRIEND],
            true
        );
    }

    /**
     * Pick a valid provider key for the "text" service.
     * - If requested provider is valid for "text", use it.
     * - Otherwise fallback to the first available "text" provider (config order).
     */
    private function resolveTextProviderKey(
        string $requestedProvider,
        AiProviderFactory $aiProviderFactory,
        ?string $defaultProvider = null
    ): ?string {
        $available = $aiProviderFactory->getProvidersForType('text');

        if (empty($available)) {
            return null;
        }

        if ('' !== $requestedProvider && \in_array($requestedProvider, $available, true)) {
            return $requestedProvider;
        }

        if (null !== $defaultProvider && '' !== trim($defaultProvider) && \in_array($defaultProvider, $available, true)) {
            return $defaultProvider;
        }

        return $available[0] ?? null;
    }

    /**
     * Returns the authenticated user id using UserHelper.
     */
    private function getCurrentUserIdOrNull(): ?int
    {
        $user = $this->userHelper->getCurrent();

        if (null === $user) {
            return null;
        }

        $id = $user->getId();
        if (null === $id) {
            return null;
        }

        return (int) $id;
    }

    private function resolveCourseFromRequest(Request $req, ManagerRegistry $doctrine): ?Course
    {
        $course = $this->cidReqHelper->getDoctrineCourseEntity();
        if (null !== $course) {
            return $course;
        }

        $cid = (int) (
            $req->query->get('cidReq')
            ?? $req->query->get('cidreq')
            ?? $req->query->get('cid')
            ?? $req->request->get('cidReq')
            ?? $req->request->get('cidreq')
            ?? $req->request->get('cid')
            ?? 0
        );

        if ($cid <= 0) {
            $ref = (string) $req->headers->get('referer', '');
            if ('' !== $ref && preg_match('~/course/(\d+)(/|$)~', $ref, $m)) {
                $cid = (int) ($m[1] ?? 0);
            }
        }

        if ($cid <= 0) {
            return null;
        }

        return $doctrine->getRepository(Course::class)->find($cid);
    }

    /**
     * Global chat enable switch.
     */
    private function isGlobalChatEnabled(): bool
    {
        return 'true' === (string) $this->settingsManager->getSetting('chat.allow_global_chat', true);
    }

    /**
     * Return a normalized JSON response when global chat is disabled.
     * This MUST be 200 to avoid frontend fetch wrappers throwing on non-2xx.
     */
    private function globalChatDisabledJson(array $payload = []): JsonResponse
    {
        return new JsonResponse(array_merge(['error' => 'disabled'], $payload));
    }

    /**
     * Return an empty HTML response when global chat is disabled.
     * This MUST be 200 to avoid frontend fetch wrappers throwing on non-2xx.
     */
    private function globalChatDisabledHtml(): Response
    {
        return new Response('', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function isAiTutorTemporarilyUnavailable(Request $request): bool
    {
        try {
            if (!$request->hasSession()) {
                return false;
            }

            $until = (int) $request->getSession()->get(self::AI_TUTOR_UNAVAILABLE_SESSION_KEY, 0);

            return $until > time();
        } catch (Throwable) {
            return false;
        }
    }

    private function markAiTutorTemporarilyUnavailable(Request $request): void
    {
        try {
            if (!$request->hasSession()) {
                return;
            }

            $request->getSession()->set(
                self::AI_TUTOR_UNAVAILABLE_SESSION_KEY,
                time() + self::AI_TUTOR_UNAVAILABLE_COOLDOWN_SECONDS
            );
        } catch (Throwable) {
            // Ignore session failures.
        }
    }

    private function releaseSessionLock(Request $request): void
    {
        try {
            if (!$request->hasSession()) {
                return;
            }

            $request->getSession()->save();
        } catch (Throwable) {
            // Ignore session failures.
        }
    }

    private function buildAiTutorUnavailableResponse(
        Chat $chat,
        ChatRepository $chatRepository,
        int $userId,
        int $userMessageId,
        int $timestamp
    ): JsonResponse {
        $assistantSanitized = $chat->sanitize(self::AI_TUTOR_UNAVAILABLE_MESSAGE);
        $assistantId = $chatRepository->insertChatRow(
            AiTutorChatService::FRIEND_AI,
            $userId,
            $assistantSanitized,
            1,
            (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s')
        );

        return new JsonResponse([
            'id' => $userMessageId,
            'assistant' => [
                'id' => (int) $assistantId,
                'message' => Security::remove_XSS($assistantSanitized),
                'date' => $timestamp,
                'recd' => 1,
                'from_user_info' => [
                    'id' => AiTutorChatService::FRIEND_AI,
                    'user_id' => AiTutorChatService::FRIEND_AI,
                    'complete_name' => 'AI Tutor',
                    'user_is_online_in_chat' => 1,
                    'user_is_online' => 1,
                    'online' => 1,
                    'avatar_small' => '',
                ],
                'to_user_info' => api_get_user_info($userId, true),
            ],
            'mode' => 'course',
            'degraded' => true,
            'temporarily_unavailable' => true,
        ]);
    }
}
