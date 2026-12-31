<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use BuyCoursesPlugin;
use Chamilo\CoreBundle\Component\Essence\SafeEssenceHttpClient;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Helpers\SequenceGraphHelper;
use Chamilo\CoreBundle\Helpers\SessionDurationHelper;
use Chamilo\CoreBundle\Helpers\SessionLabelHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SequenceRepository;
use Chamilo\CoreBundle\Repository\SequenceResourceRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Repository\SessionSubscriptionRequestRepository;
use Chamilo\CoreBundle\Repository\TagRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\SessionVoter;
use Chamilo\CoreBundle\Service\SessionSubscription\SessionSubscriptionWorkflow;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestException;
use Chamilo\CoreBundle\Service\SessionSubscription\SubscriptionRequestSettings;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use CourseDescription;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Essence\Essence;
use ExtraFieldValue;
use Security as LegacySecurity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ANONYMOUS;
use const STUDENT;

#[Route('/sessions')]
class SessionController extends AbstractController
{
    public function __construct(
        private readonly UserHelper $userHelper,
        private readonly TranslatorInterface $translator,
        private readonly RequestStack $requestStack,
        private readonly SettingsManager $settingsManager,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly SessionRepository $sessionRepository,
        private readonly SessionLabelHelper $sessionLabelHelper,
        private readonly SessionDurationHelper $sessionDurationHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    #[Route(path: '/{session}/about', name: 'chamilo_core_session_about')]
    public function about(
        Request $request,
        Session $session,
        IllustrationRepository $illustrationRepo,
        UserRepository $userRepo,
        EntityManagerInterface $em,
        AccessUrlHelper $accessUrlHelper,
        SessionSubscriptionWorkflow $subscriptionWorkflow,
        SubscriptionRequestSettings $subscriptionSettings,
        SessionSubscriptionRequestRepository $subscriptionRequests
    ): Response {
        // This page is public (anonymous visitors included): with several access URLs, it must
        // never disclose a session that belongs to another tenant.
        if ($accessUrlHelper->isMultiple()) {
            $currentUrl = $accessUrlHelper->getCurrent();
            $sessionOnThisUrl = null !== $currentUrl && $session->getUrls()->exists(
                fn ($k, $rel) => $rel->getUrl()?->getId() === $currentUrl->getId()
            );
            if (!$sessionOnThisUrl) {
                throw $this->createNotFoundException('Session not found');
            }
        }

        $requestSession = $request->getSession();

        $sessionId = $session->getId();
        $courses = [];
        $sessionCourses = $session->getCourses();

        /** @var EntityRepository $fieldsRepo */
        $fieldsRepo = $em->getRepository(ExtraField::class);

        /** @var TagRepository $tagRepo */
        $tagRepo = $em->getRepository(Tag::class);

        /** @var SequenceRepository $sequenceResourceRepo */
        $sequenceResourceRepo = $em->getRepository(SequenceResource::class);

        /** @var ExtraField $tagField */
        $tagField = $fieldsRepo->findOneBy([
            'itemType' => ExtraField::COURSE_FIELD_TYPE,
            'variable' => 'tags',
        ]);

        $courseValues = new ExtraFieldValue('course');
        $userValues = new ExtraFieldValue('user');
        $sessionValues = new ExtraFieldValue('session');

        $readerHtmlProfile = $this->isGranted('IS_AUTHENTICATED') ? STUDENT : ANONYMOUS;

        /** @var SessionRelCourse $sessionRelCourse */
        foreach ($sessionCourses as $sessionRelCourse) {
            $sessionCourse = $sessionRelCourse->getCourse();
            $courseTags = [];

            if (null !== $tagField) {
                $courseTags = $tagRepo->getTagsByItem($tagField, $sessionCourse->getId());
            }

            $courseCoaches = $userRepo->getCoachesForSessionCourse($session, $sessionCourse);
            $coachesData = [];

            /** @var User $courseCoach */
            foreach ($courseCoaches as $courseCoach) {
                $coachData = [
                    'complete_name' => $this->nameConventionHelper->getCompleteName($courseCoach),
                    'image' => $illustrationRepo->getIllustrationUrl($courseCoach),
                    'diploma' => LegacySecurity::remove_XSS((string) $courseCoach->getDiplomas(), $readerHtmlProfile),
                    'openarea' => LegacySecurity::remove_XSS((string) $courseCoach->getOpenarea(), $readerHtmlProfile),
                    'extra_fields' => $userValues->getAllValuesForAnItem(
                        $courseCoach->getId(),
                        null,
                        true
                    ),
                ];

                $coachesData[] = $coachData;
            }

            $cd = new CourseDescription();
            $cd->set_course_id($sessionCourse->getId());
            $cd->set_session_id($session->getId());
            $descriptionsData = $cd->get_description_data();

            $courseDescription = [];
            $courseObjectives = [];
            $courseTopics = [];
            $courseMethodology = [];
            $courseMaterial = [];
            $courseResources = [];
            $courseAssessment = [];
            $courseCustom = [];

            if (!empty($descriptionsData)) {
                foreach ($descriptionsData as $description) {
                    $type = $description->getDescriptionType();
                    // The page is public: filter the teacher's HTML with the reader's profile.
                    $descriptionInfo = [
                        'title' => LegacySecurity::remove_XSS((string) $description->getTitle(), $readerHtmlProfile),
                        'content' => LegacySecurity::remove_XSS((string) $description->getContent(), $readerHtmlProfile),
                    ];

                    switch ($type) {
                        case CCourseDescription::TYPE_DESCRIPTION:
                            $courseDescription[] = $descriptionInfo;

                            break;

                        case CCourseDescription::TYPE_OBJECTIVES:
                            $courseObjectives[] = $descriptionInfo;

                            break;

                        case CCourseDescription::TYPE_TOPICS:
                            $courseTopics[] = $descriptionInfo;

                            break;

                        case CCourseDescription::TYPE_METHODOLOGY:
                            $courseMethodology[] = $descriptionInfo;

                            break;

                        case CCourseDescription::TYPE_COURSE_MATERIAL:
                            $courseMaterial[] = $descriptionInfo;

                            break;

                        case CCourseDescription::TYPE_RESOURCES:
                            $courseResources[] = $descriptionInfo;

                            break;

                        case CCourseDescription::TYPE_ASSESSMENT:
                            $courseAssessment[] = $descriptionInfo;

                            break;

                        case CCourseDescription::TYPE_CUSTOM:
                            $courseCustom[] = $descriptionInfo;

                            break;
                    }
                }
            }

            $courses[] = [
                'course' => $sessionCourse,
                'description' => $courseDescription,
                'image' => Container::getIllustrationRepository()->getIllustrationUrl($sessionCourse),
                'tags' => $courseTags,
                'objectives' => $courseObjectives,
                'topics' => $courseTopics,
                'methodology' => $courseMethodology,
                'material' => $courseMaterial,
                'resources' => $courseResources,
                'assessment' => $courseAssessment,
                'custom' => array_reverse($courseCustom),
                'coaches' => $coachesData,
                'extra_fields' => $courseValues->getAllValuesForAnItem(
                    $sessionCourse->getId(),
                    null,
                    true
                ),
            ];
        }

        $sessionDates = $this->sessionLabelHelper->getDates($session, true);

        $hasRequirements = false;

        /*$sessionRequirements = $sequenceResourceRepo->getRequirements(
         * $session->getId(),
         * SequenceResource::SESSION_TYPE
         * );
         * foreach ($sessionRequirements as $sequence) {
         * if (!empty($sequence['requirements'])) {
         * $hasRequirements = true;
         * break;
         * }
         * }*/
        $plugin = BuyCoursesPlugin::create();
        $checker = $plugin->isEnabled();
        $sessionIsPremium = null;
        if ($checker) {
            $sessionIsPremium = $plugin->getItemByProduct(
                $sessionId,
                BuyCoursesPlugin::PRODUCT_TYPE_SESSION
            );
            if ([] !== $sessionIsPremium) {
                $requestSession->set('SessionIsPremium', true);
                $requestSession->set('sessionId', $sessionId);
            }
        }

        $redirectToSession = ('true' === Container::getSettingsManager()->getSetting('session.allow_redirect_to_session_after_inscription_about'));
        $redirectToSession = $redirectToSession ? '?s='.$sessionId : false;

        $onlyCourse = 1 === $sessionCourses->count() ? $sessionCourses->first() : false;
        $redirectToSession = false !== $onlyCourse && $redirectToSession
            ? ($redirectToSession.'&cr='.$onlyCourse->getCourse()->getDirectory())
            : $redirectToSession;

        // SSRF protection: route Essence's server-side OEmbed/OpenGraph fetches
        // of the teacher-set course video URL through an IP-filtered HTTP client.
        $essence = new Essence(['Http' => new SafeEssenceHttpClient()]);

        // Only for a logged-in user who can still ask for this session.
        $subscriptionRequest = null;
        $user = $this->userHelper->getCurrent();
        if (null !== $user && User::ANONYMOUS !== $user->getStatus()
            && $subscriptionWorkflow->isRequestable($user, $session)
        ) {
            $last = $subscriptionRequests->findOneBy(
                ['user' => $user, 'session' => $session, 'accessUrl' => $this->accessUrlHelper->getCurrent()],
                ['id' => 'DESC'],
            );
            $subscriptionRequest = [
                'status' => $last?->getStatus(),
                'terms' => $subscriptionSettings->termsFor($session),
                'full' => null !== $session->getSeats()
                    && $subscriptionWorkflow->countTakenSeats($session) >= $session->getSeats(),
            ];
        }

        $params = [
            'subscription_request' => $subscriptionRequest,
            'session' => $session,
            // The page is public: filter the session manager's HTML with the reader's profile.
            'session_description' => LegacySecurity::remove_XSS((string) $session->getDescription(), $readerHtmlProfile),
            'redirect_to_session' => $redirectToSession,
            'courses' => $courses,
            'essence' => $essence,
            'session_extra_fields' => $sessionValues->getAllValuesForAnItem($session->getId(), null, true),
            'has_requirements' => $hasRequirements,
            // 'sequences' => $sessionRequirements,
            'is_premium' => $sessionIsPremium,
            'show_tutor' => 'true' === $this->settingsManager->getSetting('show_session_coach', true),
            'page_url' => $this->accessUrlHelper->getRequestBaseUrl().\sprintf('sessions/%s/about/', $session->getId()),
            'session_date' => $sessionDates,
            'is_subscribed' => $this->sessionRepository->isStudentInSession(
                $session->getId(),
                $this->userHelper->getCurrentId()
            ),
            'user_session_time' => $this->sessionDurationHelper->getDaysLeft(
                (int) $session->getId(),
                (int) $session->getDuration(),
                (int) $this->userHelper->getCurrentId()
            ),
            'base_url' => $request->getSchemeAndHttpHost(),
        ];

        return $this->render('@ChamiloCore/Session/about.html.twig', $params);
    }

    #[Route('/{session}/request-subscription', name: 'chamilo_core_session_request_subscription', requirements: ['session' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function requestSubscription(
        Request $request,
        Session $session,
        SessionSubscriptionWorkflow $subscriptionWorkflow
    ): Response {
        $user = $this->userHelper->getCurrent();
        if (null === $user || User::ANONYMOUS === $user->getStatus()) {
            throw $this->createAccessDeniedException();
        }

        try {
            $subscriptionWorkflow->request($user, $session, $request->request->getBoolean('terms_accepted'));
        } catch (SubscriptionRequestException $exception) {
            foreach ($exception->getViolations() as $violation) {
                $this->addFlash('error', vsprintf($this->translator->trans($violation[0]), $violation[1]));
            }
        }

        return $this->redirectToRoute('chamilo_core_session_about', ['session' => $session->getId()]);
    }

    #[Route('/{id}/send-course-notification', name: 'chamilo_core_session_send_course_notification', methods: ['POST'])]
    #[IsGranted(new Expression("is_granted('ROLE_ADMIN') or is_granted('ROLE_SESSION_MANAGER')"))]
    public function sendCourseNotification(
        int $id,
        Request $request,
        UserRepository $userRepo,
        EntityManagerInterface $em,
        MessageHelper $messageHelper,
        AccessUrlHelper $accessUrlHelper
    ): Response {
        $session = $em->getRepository(Session::class)->find($id);
        $currentUser = $this->userHelper->getCurrent();

        if (!$session) {
            return $this->json(['error' => 'Session not found'], Response::HTTP_NOT_FOUND);
        }

        // The route-level role check only proves the caller is *a* session manager, not that they
        // manage *this* session (or that it is on their access URL). Reactivating accounts and
        // granting portal access below must stay confined to sessions the caller actually manages.
        $this->denyAccessUnlessGranted(SessionVoter::EDIT, $session);

        $studentId = $request->request->get('studentId');
        if (!$studentId) {
            return $this->json(['error' => 'Missing studentId'], Response::HTTP_BAD_REQUEST);
        }

        $user = $userRepo->find($studentId);
        if (!$user) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }

        // The notification is for a student of this session: activating an account and adding it
        // to the portal below must never reach a user picked freely by id.
        if (!$session->hasUserInSession($user, Session::STUDENT)) {
            return $this->json(['error' => 'User is not a student of this session'], Response::HTTP_FORBIDDEN);
        }

        $email = $user->getEmail();
        if (empty($email)) {
            return $this->json(['error' => 'User has no email address.'], Response::HTTP_BAD_REQUEST);
        }

        if (!$user->isActive()) {
            $user->setActive(User::ACTIVE);
            $em->persist($user);
        }

        $accessUrl = $accessUrlHelper->getCurrent();

        if ($accessUrl) {
            $hasAccess = $user->getPortals()->exists(
                fn ($k, $rel) => $rel->getUrl()?->getId() === $accessUrl->getId()
            );

            if (!$hasAccess) {
                $rel = new AccessUrlRelUser();
                $rel->setUser($user);
                $rel->setUrl($accessUrl);

                $em->persist($rel);

                // Copy the user's first auth source to the new URL so they can log in on it,
                // mirroring the behaviour of access_url_edit_users_to_url.php.
                $alreadyHasAuthSource = $user->getAuthSourcesByUrl($accessUrl)->count() > 0;
                if (!$alreadyHasAuthSource) {
                    $firstAuthSource = $user->getAuthSources()->first();
                    $authentication = $firstAuthSource
                        ? $firstAuthSource->getAuthentication()
                        : UserAuthSource::PLATFORM;

                    $userAuthSource = new UserAuthSource();
                    $userAuthSource->setUser($user);
                    $userAuthSource->setUrl($accessUrl);
                    $userAuthSource->setAuthentication($authentication);

                    $em->persist($userAuthSource);
                }
            }
        }

        $em->flush();

        $now = new DateTime();
        $relSessions = $em->getRepository(SessionRelUser::class)->findBy([
            'user' => $user,
            'relationType' => Session::STUDENT,
        ]);

        $activeSessions = array_filter($relSessions, function (SessionRelUser $rel) use ($now) {
            $s = $rel->getSession();

            return $s->getAccessStartDate() <= $now && $s->getAccessEndDate() >= $now;
        });

        $sessionListHtml = '';
        foreach ($activeSessions as $rel) {
            $s = $rel->getSession();
            $sessionListHtml .= '<li>'.htmlspecialchars($s->getTitle()).'</li>';
        }

        $sessionUrl = $this->accessUrlHelper->getCurrentBaseUrl().'sessions';

        $subject = $this->translator->trans('You have been enrolled in a new course');

        $bodyTemplate = $this->translator->trans(
            'Hello %s,<br><br>'.
            'You have been enrolled in a new session: <strong>%s</strong>.<br>'.
            'You can access your courses from <a href="%s">here</a>.<br><br>'.
            'Your current active sessions are:<br><ul>%s</ul><br>'.
            'Best regards,<br>'.
            'Chamilo'
        );

        $body = \sprintf(
            $bodyTemplate,
            $user->getFullName(),
            $session->getTitle(),
            $sessionUrl,
            $sessionListHtml
        );

        $messageHelper->sendMessage(
            $user->getId(),
            $subject,
            $body,
            [],
            [],
            0,
            0,
            0,
            $currentUser->getId(),
            0,
            false,
            true
        );

        return $this->json(['success' => true]);
    }

    #[Route('/{sessionId}/next-session', name: 'chamilo_session_next_session')]
    public function getNextSession(
        int $sessionId,
        Request $request,
        SequenceResourceRepository $repo,
        Security $security,
        SequenceGraphHelper $graphHelper
    ): JsonResponse {
        $user = $security->getUser();
        if (!$user) {
            return new JsonResponse(['error' => 'Unauthorized'], 401);
        }

        $requirementAndDependencies = $repo->getRequirementAndDependencies(
            $sessionId,
            SequenceResource::SESSION_TYPE
        );

        $sequences = $repo->getRequirements($sessionId, SequenceResource::SESSION_TYPE);
        $requirementsStatus = $repo->checkRequirementsForUser(
            $sequences,
            SequenceResource::SESSION_TYPE,
            $user->getId()
        );
        $isUnlocked = $repo->checkSequenceAreCompleted($requirementsStatus);

        $requirements = [];
        foreach ($requirementAndDependencies['requirements'] ?? [] as $requirement) {
            $requirements[] = [
                'id' => $requirement['id'],
                'name' => $requirement['name'],
                'admin_link' => $requirement['admin_link'],
            ];
        }

        $dependents = $repo->getDependents($sessionId, SequenceResource::SESSION_TYPE);
        $dependentsStatus = $repo->checkDependentsForUser(
            $dependents,
            SequenceResource::SESSION_TYPE,
            $user->getId(),
            $sessionId
        );

        $dependencies = [];
        foreach ($dependentsStatus as $sequence) {
            foreach ($sequence['dependents'] as $id => $item) {
                $dependencies[] = [
                    'id' => $id,
                    'name' => $item['name'],
                    'admin_link' => $item['adminLink'] ?? null,
                    'unlocked' => (bool) $item['status'],
                ];
            }
        }

        $diagram = null;
        $sequenceResource = $repo->findRequirementForResource($sessionId, SequenceResource::SESSION_TYPE);
        if ($sequenceResource && $sequenceResource->hasGraph()) {
            $graph = $sequenceResource->getSequence()->getUnSerializeGraph();
            if (null !== $graph) {
                $diagram = $graphHelper->toDiagram($graph);
            }
        }

        return new JsonResponse([
            'requirements' => $requirements,
            'dependencies' => $dependencies,
            'graph' => $diagram,
            'unlocked' => $isUnlocked,
        ]);
    }
}
