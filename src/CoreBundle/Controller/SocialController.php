<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\Legal;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageAttachment;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\MessageHelper;
use Chamilo\CoreBundle\Helpers\SocialContactLimitHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldOptionsRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\LegalRepository;
use Chamilo\CoreBundle\Repository\MessageRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\MessageAttachmentRepository;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\TrackEOnlineRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\GdprAdministrationVoter;
use Chamilo\CoreBundle\Security\Authorization\Voter\UsergroupVoter;
use Chamilo\CoreBundle\Security\CourseToolAccess\CourseToolAccessPolicy;
use Chamilo\CoreBundle\Serializer\UserToJsonNormalizer;
use Chamilo\CoreBundle\Service\Message\OutgoingMessage;
use Chamilo\CoreBundle\Service\Social\SocialMapService;
use Chamilo\CoreBundle\Service\User\PrivacyRequestFields;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Repository\CForumThreadRepository;
use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use Exception;
use ExtraFieldValue;
use Sabre\VObject\Component\VCard;
use SocialManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const LOG_GROUP_PORTAL_ID;
use const LOG_GROUP_PORTAL_USER_UNSUBSCRIBED;

#[IsGranted('ROLE_USER')]
#[Route('/social-network')]
class SocialController extends AbstractController
{
    private const array TERMS_SECTIONS = [
        0 => ['title' => 'Terms and Conditions', 'subtitle' => null],
        1 => ['title' => 'Personal data collection', 'subtitle' => 'Why do we collect this data?'],
        2 => ['title' => 'Personal data recording', 'subtitle' => 'Where do we record the data?'],
        3 => ['title' => 'Personal data organization', 'subtitle' => 'How is the data structured?'],
        4 => ['title' => 'Personal data structure', 'subtitle' => 'How is the data structured in this software?'],
        5 => ['title' => 'Personal data conservation', 'subtitle' => 'How long do we save the data?'],
        6 => ['title' => 'Personal data adaptation or modification', 'subtitle' => 'What changes can we make to the data?'],
        7 => ['title' => 'Personal data extraction', 'subtitle' => 'What do we extract data for and which data is it?'],
        8 => ['title' => 'Personal data queries', 'subtitle' => 'Who can consult the personal data? For what purpose?'],
        9 => ['title' => 'Personal data use', 'subtitle' => 'How and for what can we use the personal data?'],
        10 => ['title' => 'Personal data communication and sharing', 'subtitle' => 'With whom can we share them?'],
        11 => ['title' => 'Personal data interconnection', 'subtitle' => 'Do we have another system with which Chamilo interacts?'],
        12 => ['title' => 'Personal data limitation', 'subtitle' => 'What are the limits that we will always respect?'],
        13 => ['title' => 'Personal data deletion', 'subtitle' => 'After how long do we erase the data?'],
        14 => ['title' => 'Personal data destruction', 'subtitle' => 'What happens if the data is destroyed?'],
        15 => ['title' => 'Personal data profiling', 'subtitle' => 'For what purpose do we process personal data?'],
    ];

    public function __construct(
        private readonly UserHelper $userHelper,
        private readonly DateTimeHelper $dateTimeHelper,
        private readonly ExtraFieldValuesRepository $extraFieldValuesRepository,
        private readonly PrivacyRequestFields $privacyRequestFields,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly MessageHelper $messageHelper,
    ) {}

    #[Route('/map/config', name: 'chamilo_core_social_map_config', methods: ['GET'])]
    public function getMapConfig(#[CurrentUser] User $viewer, SocialMapService $mapService): JsonResponse
    {
        return $this->json($mapService->getConfiguration($viewer), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/map/markers', name: 'chamilo_core_social_map_markers', methods: ['GET'])]
    public function getMapMarkers(#[CurrentUser] User $viewer, SocialMapService $mapService): JsonResponse
    {
        return $this->json($mapService->getMarkers($viewer), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/personal-data/{userId}', name: 'chamilo_core_social_personal_data', requirements: ['userId' => '\d+'])]
    public function getPersonalData(
        int $userId,
        #[CurrentUser]
        User $currentUser,
        SettingsManager $settingsManager,
        UserToJsonNormalizer $userToJsonNormalizer,
        UserRepository $userRepo
    ): JsonResponse {
        if ($userId !== $currentUser->getId()) {
            // Same rule as handlePrivacyRequest(): GdprAdministrationVoter::MANAGE_USER also
            // refuses an admin target, a soft-deleted user, and (unless the actor is truly
            // unrestricted) a user registered on more than one access URL -- not just the
            // access-URL membership AccessUrlScopeHelper::canEditUser() alone would check.
            $targetUser = $userRepo->find($userId);
            if (!$targetUser || !$this->isGranted(GdprAdministrationVoter::MANAGE_USER, $targetUser)) {
                throw $this->createAccessDeniedException();
            }
        }

        $propertiesToJson = $userToJsonNormalizer->serializeUserData($userId);
        $properties = $propertiesToJson ? json_decode($propertiesToJson, true) : [];

        $officerData = [
            ['name' => $settingsManager->getSetting('privacy.data_protection_officer_name')],
            ['role' => $settingsManager->getSetting('privacy.data_protection_officer_role')],
            ['email' => $settingsManager->getSetting('privacy.data_protection_officer_email')],
        ];
        $properties['officer_data'] = $officerData;

        $dataForVue = [
            'personalData' => $properties,
        ];

        return $this->json($dataForVue);
    }

    #[Route('/terms-and-conditions/{userId}', name: 'chamilo_core_social_terms')]
    public function getLegalTerms(
        int $userId,
        Request $request,
        SettingsManager $settingsManager,
        TranslatorInterface $translator,
        LegalRepository $legalTermsRepo,
        UserRepository $userRepo,
        LanguageRepository $languageRepo
    ): JsonResponse {
        $currentUser = $this->getUser();
        if (!$currentUser instanceof User || ($userId !== $currentUser->getId() && !$this->isGranted('ROLE_ADMIN'))) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isTermsConditionsEnabled($settingsManager)) {
            return $this->json($this->getEmptyTermsResponse('1' === (string) $request->query->get('accepted', '0')));
        }

        $user = $userRepo->find($userId);
        if (!$user) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }

        $isoCode = $user->getLocale();
        $showAccepted = '1' === (string) $request->query->get('accepted', '0');

        $languageId = 0;
        $version = 0;

        if ($showAccepted) {
            $extraFieldValue = new ExtraFieldValue('user');
            $value = $extraFieldValue->get_values_by_handler_and_field_variable($userId, 'legal_accept');

            if (empty($value['value'])) {
                return $this->json($this->getEmptyTermsResponse(true));
            }

            $parts = explode(':', (string) $value['value']);
            $languageId = (int) ($parts[1] ?? 0);
            $version = (int) ($parts[0] ?? 0);

            if ($languageId <= 0 || $version <= 0) {
                return $this->json($this->getEmptyTermsResponse(true));
            }
        } else {
            $resolved = $this->resolveLatestTermsVersion($isoCode, $languageRepo, $legalTermsRepo, $settingsManager);
            if (!$resolved) {
                return $this->json($this->getEmptyTermsResponse(false));
            }

            $languageId = (int) $resolved['languageId'];
            $version = (int) $resolved['version'];
        }

        $rows = $legalTermsRepo->findByLanguageAndVersion($languageId, $version);
        if (empty($rows)) {
            return $this->json($this->getEmptyTermsResponse($showAccepted));
        }

        $terms = [];
        foreach ($rows as $row) {
            $type = $row->getType();
            $section = self::TERMS_SECTIONS[$type] ?? self::TERMS_SECTIONS[0];

            $content = trim((string) ($row->getContent() ?? ''));
            if ('' === $content) {
                continue;
            }

            $terms[] = [
                'title' => $translator->trans($section['title'], [], 'messages', $isoCode),
                'subtitle' => $section['subtitle']
                    ? $translator->trans($section['subtitle'], [], 'messages', $isoCode)
                    : null,
                'content' => $content,
            ];
        }

        if (empty($terms)) {
            return $this->json($this->getEmptyTermsResponse($showAccepted));
        }

        $pubDate = $this->dateTimeHelper->localTimeYmdHis($rows[0]->getDate(), null, 'UTC');

        return $this->json([
            'terms' => $terms,
            'date_text' => $translator->trans('Publication date', [], 'messages', $isoCode).': '.$pubDate,
            'version' => $version,
            'language_id' => $languageId,
            'showing_accepted' => $showAccepted,
            'available' => true,
        ]);
    }

    #[Route('/legal-status/{userId}', name: 'chamilo_core_social_legal_status')]
    public function getLegalStatus(
        int $userId,
        #[CurrentUser]
        User $currentUser,
        SettingsManager $settingsManager,
        TranslatorInterface $translator,
        UserRepository $userRepo,
        LanguageRepository $languageRepo,
        LegalRepository $legalTermsRepo
    ): JsonResponse {
        if ($userId !== $currentUser->getId()) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isTermsConditionsEnabled($settingsManager)) {
            return $this->json($this->getUnavailableLegalStatusResponse());
        }

        $isoCode = $currentUser->getLocale();

        $resolved = $this->resolveLatestTermsVersion($isoCode, $languageRepo, $legalTermsRepo, $settingsManager);
        if (!$resolved) {
            return $this->json($this->getUnavailableLegalStatusResponse());
        }

        $latestLanguageId = (int) $resolved['languageId'];
        $latestVersion = (int) $resolved['version'];

        $extraFieldValue = new ExtraFieldValue('user');
        $value = $extraFieldValue->get_values_by_handler_and_field_variable($userId, 'legal_accept');

        if (empty($value['value'])) {
            return $this->json([
                'available' => true,
                'isAccepted' => false,
                'acceptDate' => null,
                'message' => $translator->trans('Send legal agreement', [], 'messages'),
            ]);
        }

        $parts = explode(':', (string) $value['value']);
        $acceptedVersion = (int) ($parts[0] ?? 0);
        $acceptedLanguageId = (int) ($parts[1] ?? 0);
        $acceptedTime = (int) ($parts[2] ?? 0);

        $dateTime = new DateTime('@'.$acceptedTime);

        $isLatestAccepted =
            $acceptedLanguageId === $latestLanguageId
            && $acceptedVersion === $latestVersion;

        if (!$isLatestAccepted) {
            return $this->json([
                'available' => true,
                'isAccepted' => false,
                'acceptDate' => $dateTime->format('Y-m-d H:i:s'),
                'message' => $translator->trans('Please accept the latest version of the terms and conditions.', [], 'messages'),
            ]);
        }

        return $this->json([
            'available' => true,
            'isAccepted' => true,
            'acceptDate' => $dateTime->format('Y-m-d H:i:s'),
            'message' => '',
        ]);
    }
    #[Route('/send-legal-term', name: 'chamilo_core_social_send_legal_term', methods: ['POST'])]
    public function sendLegalTerm(
        Request $request,
        #[CurrentUser]
        User $currentUser,
        SettingsManager $settingsManager,
        TranslatorInterface $translator,
        LegalRepository $legalTermsRepo,
        UserRepository $userRepo,
        LanguageRepository $languageRepo
    ): JsonResponse {
        if (!$this->isTermsConditionsEnabled($settingsManager)) {
            return $this->json([
                'success' => false,
                'message' => $translator->trans('No terms and conditions available', [], 'messages'),
            ], Response::HTTP_BAD_REQUEST);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return $this->json(['error' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        $requestedUserId = isset($data['userId']) ? (int) $data['userId'] : 0;

        // Non-admin users can only accept terms for themselves.
        if (!$this->isGranted('ROLE_ADMIN')) {
            $targetUserId = $currentUser->getId();
            $user = $currentUser;
        } else {
            $targetUserId = $requestedUserId > 0 ? $requestedUserId : 0;
            if (0 === $targetUserId) {
                return $this->json(['error' => 'Missing or invalid userId'], Response::HTTP_BAD_REQUEST);
            }

            $user = $userRepo->find($targetUserId);
            if (!$user) {
                return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
            }

            // Same rule as handlePrivacyRequest(): an admin must not accept legal terms on
            // behalf of a user of another access URL, an admin account, or a soft-deleted one.
            if (!$this->isGranted(GdprAdministrationVoter::MANAGE_USER, $user)) {
                return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
            }
        }

        $isoCode = $user->getLocale();
        $resolved = $this->resolveLatestTermsVersion($isoCode, $languageRepo, $legalTermsRepo, $settingsManager);

        if (!$resolved) {
            return $this->json([
                'success' => false,
                'message' => $translator->trans('No terms and conditions available', [], 'messages'),
            ], Response::HTTP_BAD_REQUEST);
        }

        $languageId = (int) $resolved['languageId'];
        $version = (int) $resolved['version'];

        $legalAcceptType = $version.':'.$languageId.':'.time();
        $this->extraFieldValuesRepository->saveValue(ExtraField::USER_FIELD_TYPE, 'legal_accept', (int) $targetUserId, $legalAcceptType);

        foreach ($userRepo->getStudentBossIds((int) $targetUserId) as $bossId) {
            $subjectEmail = \sprintf(
                $translator->trans('User %s signed the agreement.', [], 'messages'),
                $user->getFullName()
            );
            $contentEmail = \sprintf(
                $translator->trans('User %s signed the agreement the %s.', [], 'messages'),
                $user->getFullName(),
                $this->dateTimeHelper->localTimeYmdHis(null, null, 'UTC')
            );

            $this->messageHelper->send(new OutgoingMessage($bossId, $subjectEmail, $contentEmail, (int) $targetUserId));
        }

        return $this->json([
            'success' => true,
            'message' => $translator->trans('Terms accepted successfully.', [], 'messages'),
        ]);
    }

    #[Route('/delete-legal', name: 'chamilo_core_social_delete_legal', methods: ['POST'])]
    public function deleteLegal(
        #[CurrentUser]
        User $currentUser,
        Request $request,
        TranslatorInterface $translator,
        UserRepository $userRepo
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return $this->json(['error' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        // Backward compatible: if userId is not provided, default to current user.
        $requestedUserId = isset($data['userId']) ? (int) $data['userId'] : 0;

        // Non-admin users can only revoke their own consent (ignore provided userId if different).
        if (!$this->isGranted('ROLE_ADMIN')) {
            $targetUserId = $currentUser->getId();
        } else {
            // Admin must explicitly provide a valid userId.
            $targetUserId = $requestedUserId > 0 ? $requestedUserId : 0;
            if (0 === $targetUserId) {
                return $this->json(['error' => 'Missing or invalid userId'], Response::HTTP_BAD_REQUEST);
            }

            $targetUser = $userRepo->find($targetUserId);
            // Same rule as handlePrivacyRequest(): an admin must not revoke the legal consent of
            // a user of another access URL, an admin account, or a soft-deleted one.
            if (!$targetUser || !$this->isGranted(GdprAdministrationVoter::MANAGE_USER, $targetUser)) {
                return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
            }
        }

        $extraFieldValue = new ExtraFieldValue('user');

        $value = $extraFieldValue->get_values_by_handler_and_field_variable($targetUserId, 'legal_accept');
        if (!empty($value['id'])) {
            $extraFieldValue->delete($value['id']);
        }

        $value = $extraFieldValue->get_values_by_handler_and_field_variable($targetUserId, 'termactivated');
        if (!empty($value['id'])) {
            $extraFieldValue->delete($value['id']);
        }

        return $this->json([
            'success' => true,
            'message' => $translator->trans('Legal consent revoked successfully.'),
        ]);
    }

    #[Route('/handle-privacy-request', name: 'chamilo_core_social_handle_privacy_request', methods: ['POST'])]
    public function handlePrivacyRequest(
        Request $request,
        #[CurrentUser]
        User $currentUser,
        SettingsManager $settingsManager,
        UserRepository $userRepo,
        TranslatorInterface $translator,
        MailerInterface $mailer
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return $this->json(['success' => false, 'message' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        if (!\is_string($data['explanation'] ?? null) || !\is_string($data['requestType'] ?? null)
            || (isset($data['userId']) && !\is_int($data['userId']) && (!\is_string($data['userId']) || !ctype_digit($data['userId'])))) {
            return $this->json(['success' => false, 'message' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }
        $requestedUserId = (int) ($data['userId'] ?? 0);
        $explanation = $data['explanation'];
        $requestType = $data['requestType'];

        // Non-admin users can only create requests for themselves
        if (!$this->isGranted('ROLE_ADMIN')) {
            $targetUserId = $currentUser->getId();
            $user = $currentUser;
        } else {
            // Admin can create requests for another user if explicitly provided
            $targetUserId = $requestedUserId > 0 ? $requestedUserId : 0;
            if (0 === $targetUserId) {
                return $this->json(['success' => false, 'message' => 'Missing or invalid userId'], Response::HTTP_BAD_REQUEST);
            }
            $user = $userRepo->find($targetUserId);
            if (!$user) {
                return $this->json(['success' => false, 'message' => 'User not found'], Response::HTTP_NOT_FOUND);
            }
        }

        if ('true' === (string) $settingsManager->getSetting('privacy.disable_gdpr')) {
            return $this->json(['success' => false, 'message' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }
        if ($targetUserId !== $currentUser->getId() && !$this->isGranted(GdprAdministrationVoter::MANAGE_USER, $user)) {
            return $this->json(['success' => false, 'message' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $link = $this->accessUrlHelper->getCurrentBaseUrl().'admin/gdpr/requests';

        $safeName = htmlspecialchars($user->getFullName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeExplanation = htmlspecialchars($explanation, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeLink = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ('delete_account' === $requestType) {
            $fieldToUpdate = PrivacyRequestFields::DELETE_ACCOUNT;
            $emailSubject = $translator->trans('Request for account removal');
            $emailContent = \sprintf(
                $translator->trans('User %s asked for the deletion of his/her account, explaining that "%s". You can process the request here: %s'),
                $safeName,
                $safeExplanation,
                '<a href="'.$safeLink.'">'.$safeLink.'</a>'
            );
        } elseif ('delete_legal' === $requestType) {
            $fieldToUpdate = PrivacyRequestFields::DELETE_LEGAL;
            $emailSubject = $translator->trans('Request for consent withdrawal on legal terms');
            $emailContent = \sprintf(
                $translator->trans('User %s asked for the removal of his/her consent to our legal terms, explaining that "%s". You can process the request here: %s'),
                $safeName,
                $safeExplanation,
                '<a href="'.$safeLink.'">'.$safeLink.'</a>'
            );
        } else {
            return $this->json(['success' => false, 'message' => 'Invalid action type'], Response::HTTP_BAD_REQUEST);
        }

        // Creates the fields when they are missing.
        $this->privacyRequestFields->getIds();
        $this->extraFieldValuesRepository->saveValue(ExtraField::USER_FIELD_TYPE, $fieldToUpdate, (int) $targetUserId, '1');
        $this->extraFieldValuesRepository->saveValue(
            ExtraField::USER_FIELD_TYPE,
            $fieldToUpdate.PrivacyRequestFields::JUSTIFICATION_SUFFIX,
            (int) $targetUserId,
            $explanation
        );

        $emailOfficer = (string) $settingsManager->getSetting('profile.data_protection_officer_email');

        if ('' !== trim($emailOfficer)) {
            $email = (new Email())
                ->from($user->getEmail())
                ->to($emailOfficer)
                ->subject($emailSubject)
                ->html($emailContent)
            ;

            $mailer->send($email);
        } else {
            $this->messageHelper->sendToAdministrators($emailSubject, $emailContent, (int) $user->getId());
        }

        return $this->json([
            'success' => true,
            'message' => $translator->trans('Your request has been received.'),
        ]);
    }

    #[Route('/groups/{userId}', name: 'chamilo_core_social_groups')]
    public function getGroups(
        int $userId,
        #[CurrentUser]
        User $currentUser,
        UsergroupRepository $usergroupRepository,
        CForumThreadRepository $forumThreadRepository,
        CourseRepository $courseRepository,
        SettingsManager $settingsManager,
        RequestStack $requestStack,
        CourseToolAccessPolicy $toolAccessPolicy
    ): JsonResponse {
        if ($userId !== $currentUser->getId() && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        $baseUrl = $requestStack->getCurrentRequest()->getBaseUrl();
        $cid = (int) $settingsManager->getSetting('forum.global_forums_course_id');
        $items = [];
        $goToUrl = '';

        // The forum tool lives at /resources/forum/{courseResourceNodeId}/, so the
        // global-forums course has to resolve to a resource node before any link can
        // be built; without one there is no forum to point at.
        $forumNodeId = $courseRepository->find($cid)?->getResourceNode()?->getId();

        if (!empty($cid) && null !== $forumNodeId) {
            if (!$this->isGranted('ROLE_ADMIN') && !$toolAccessPolicy->canAccessForum($cid, $currentUser)) {
                return $this->json(['items' => [], 'go_to' => '']);
            }
            $courseQuery = http_build_query(['cid' => $cid, 'sid' => 0, 'gid' => 0]);
            $threads = $forumThreadRepository->getThreadsBySubscriptions($userId, $cid);
            foreach ($threads as $thread) {
                $threadId = $thread->getIid();
                $forumId = (int) $thread->getForum()->getIid();
                $items[] = [
                    'id' => $threadId,
                    'name' => $thread->getTitle(),
                    'description' => '',
                    'url' => $baseUrl.'/resources/forum/'.$forumNodeId.'/forum/'.$forumId.'/thread/'.$threadId.'?'.$courseQuery,
                ];
            }
            $goToUrl = $baseUrl.'/resources/forum/'.$forumNodeId.'/?'.$courseQuery;
        } else {
            $groups = $usergroupRepository->getGroupsByUser($userId);
            foreach ($groups as $group) {
                $items[] = [
                    'id' => $group->getId(),
                    'name' => $group->getTitle(),
                    'description' => $group->getDescription(),
                    'url' => $baseUrl.'/resources/usergroups/show/'.$group->getId(),
                ];
            }
        }

        return $this->json([
            'items' => $items,
            'go_to' => $goToUrl,
        ]);
    }

    #[Route('/group/{groupId}/discussion/{discussionId}/messages', name: 'chamilo_core_social_group_discussion_messages')]
    public function getDiscussionMessages(
        $groupId,
        $discussionId,
        MessageRepository $messageRepository,
        UserRepository $userRepository,
        MessageAttachmentRepository $attachmentRepository,
        UsergroupRepository $usergroupRepository
    ): JsonResponse {
        $group = $usergroupRepository->find((int) $groupId);
        if (null === $group) {
            return $this->json(['error' => 'Group not found'], Response::HTTP_NOT_FOUND);
        }
        // Only members of the group may read its discussion threads.
        $this->denyAccessUnlessGranted(UsergroupVoter::VIEW, $group);

        $messages = $messageRepository->getMessagesByGroupAndMessage((int) $groupId, (int) $discussionId);

        $formattedMessages = $this->formatMessagesHierarchy($messages, $userRepository, $attachmentRepository);

        return $this->json($formattedMessages);
    }

    #[Route('/get-forum-link', name: 'get_forum_link')]
    public function getForumLink(
        SettingsManager $settingsManager,
        CourseRepository $courseRepository,
        RequestStack $requestStack,
        CourseToolAccessPolicy $toolAccessPolicy
    ): JsonResponse {
        $baseUrl = $requestStack->getCurrentRequest()->getBaseUrl();
        $cid = (int) $settingsManager->getSetting('forum.global_forums_course_id');

        $goToLink = '';
        $forumNodeId = $courseRepository->find($cid)?->getResourceNode()?->getId();
        if (!empty($cid) && null !== $forumNodeId) {
            $user = $this->getUser();
            if (!$this->isGranted('ROLE_ADMIN') && !$toolAccessPolicy->canAccessForum($cid, $user instanceof User ? $user : null)) {
                return $this->json(['go_to' => '']);
            }
            $goToLink = $baseUrl.'/resources/forum/'.$forumNodeId.'/?'.http_build_query(
                ['cid' => $cid, 'sid' => 0, 'gid' => 0]
            );
        }

        return $this->json(['go_to' => $goToLink]);
    }

    #[Route('/invite-friends/{userId}/{groupId}', name: 'chamilo_core_social_invite_friends')]
    public function inviteFriends(
        int $userId,
        int $groupId,
        #[CurrentUser]
        User $currentUser,
        UserRepository $userRepository,
        UsergroupRepository $usergroupRepository,
        IllustrationRepository $illustrationRepository,
        SettingsManager $settingsManager
    ): JsonResponse {
        // A user may only enumerate their own friend list.
        if ($userId !== $currentUser->getId() && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        $user = $userRepository->find($userId);
        if (!$user) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }

        $group = $usergroupRepository->find($groupId);
        if (!$group) {
            return $this->json(['error' => 'Group not found'], Response::HTTP_NOT_FOUND);
        }

        $friends = $userRepository->getFriendsNotInGroup($userId, $groupId);

        $friendsList = array_map(function ($friend) use ($illustrationRepository) {
            return [
                'id' => $friend->getId(),
                'name' => $friend->getFirstName().' '.$friend->getLastName(),
                'avatar' => $illustrationRepository->getIllustrationUrl($friend),
            ];
        }, $friends);

        return $this->json([
            'friends' => $friendsList,
            'canInviteAnyUser' => $this->canInviteAnyUser($settingsManager),
        ]);
    }

    /**
     * The users found by their name to invite them to a group, when the platform does not limit it to friends.
     */
    #[Route('/group/{groupId}/invitable-users', name: 'chamilo_core_social_group_invitable_users', requirements: ['groupId' => '\d+'], methods: ['GET'])]
    public function invitableUsers(
        int $groupId,
        Request $request,
        #[CurrentUser]
        User $currentUser,
        UserRepository $userRepository,
        UsergroupRepository $usergroupRepository,
        SettingsManager $settingsManager,
        IllustrationRepository $illustrationRepository
    ): JsonResponse {
        $this->getModeratedSocialGroup($groupId, $usergroupRepository);
        if (!$this->canInviteAnyUser($settingsManager)) {
            throw $this->createAccessDeniedException();
        }

        $query = trim((string) $request->query->get('q', ''));
        if ('' === $query) {
            return $this->json(['users' => []]);
        }

        $users = [];
        foreach ($userRepository->findUsersToSendMessage((int) $currentUser->getId(), $query) as $user) {
            if (20 === \count($users)) {
                break;
            }
            // The members and the users already invited do not need another invitation.
            if (null === $usergroupRepository->getUserGroupRole($groupId, (int) $user->getId())) {
                $users[] = [
                    'id' => $user->getId(),
                    'name' => $user->getFullName(),
                    'avatar' => $illustrationRepository->getIllustrationUrl($user),
                ];
            }
        }

        return $this->json(['users' => $users]);
    }

    #[Route('/add-users-to-group/{groupId}', name: 'chamilo_core_social_add_users_to_group')]
    public function addUsersToGroup(
        Request $request,
        int $groupId,
        UsergroupRepository $usergroupRepository,
        SettingsManager $settingsManager,
        UserRepository $userRepository,
        TranslatorInterface $translator,
        #[CurrentUser]
        User $currentUser
    ): JsonResponse {
        $group = $usergroupRepository->find($groupId);
        if (null === $group) {
            return $this->json(['error' => 'Group not found'], Response::HTTP_NOT_FOUND);
        }
        // Only a moderator/admin of the group may add members.
        $this->denyAccessUnlessGranted(UsergroupVoter::EDIT, $group);

        $data = json_decode($request->getContent(), true);
        $userIds = $data['userIds'] ?? [];
        if (!\is_array($userIds)) {
            return $this->json(['success' => false, 'message' => 'Invalid users.'], Response::HTTP_BAD_REQUEST);
        }
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));

        // Posted ids are free: unless the platform allows inviting non-friends, only the inviter's
        // friends may be added.
        if (!$this->canInviteAnyUser($settingsManager)) {
            $friendIds = $usergroupRepository->getConfirmedFriendIds((int) $currentUser->getId());
            if (!empty(array_diff($userIds, $friendIds))) {
                return $this->json(
                    ['success' => false, 'message' => 'Only your friends can be invited to this group.'],
                    Response::HTTP_FORBIDDEN
                );
            }
        }

        try {
            foreach ($userIds as $userId) {
                $role = $usergroupRepository->getUserGroupRole($groupId, $userId);
                if (null === $role) {
                    // They join when they accept.
                    $usergroupRepository->addUserToGroup($userId, $groupId, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION);
                    $this->notifyGroupInvitation($group, $userRepository->find($userId), $translator);
                } elseif (Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER === $role) {
                    // They had already asked to join.
                    $usergroupRepository->updateUserRole($userId, $groupId, Usergroup::GROUP_USER_PERMISSION_READER);
                }
            }

            return $this->json(['success' => true, 'message' => 'Users invited to group successfully.']);
        } catch (Exception $e) {
            return $this->json(['success' => false, 'message' => 'An error occurred: '.$e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
    }

    private function notifyGroupInvitation(Usergroup $group, User $guest, TranslatorInterface $translator): void
    {
        $locale = $guest->getLocale() ?: null;
        $trans = static fn (string $text): string => $translator->trans($text, [], 'messages', $locale);

        $this->messageHelper->send(new OutgoingMessage(
            (int) $guest->getId(),
            $trans('You are invited to group').' '.$group->getTitle(),
            $trans('You are invited to access a group content').' '.htmlspecialchars($group->getTitle()).'<br />'
                .$trans('To subscribe, click the link below').'<br />'
                .'<a href="/resources/friends/invitations">'.$trans('Subscribe').'</a>'
        ));
    }

    #[Route('/group/{groupId}/invited-users', name: 'chamilo_core_social_group_invited_users')]
    public function groupInvitedUsers(int $groupId, UsergroupRepository $usergroupRepository, IllustrationRepository $illustrationRepository): JsonResponse
    {
        $group = $usergroupRepository->find($groupId);
        if (null === $group) {
            return $this->json(['error' => 'Group not found'], Response::HTTP_NOT_FOUND);
        }
        // Only a moderator/admin of the group may see its pending invitations.
        $this->denyAccessUnlessGranted(UsergroupVoter::EDIT, $group);

        $invitedUsersList = array_map(static fn (User $user): array => [
            'id' => $user->getId(),
            'name' => $user->getFullName(),
            'avatar' => $illustrationRepository->getIllustrationUrl($user),
        ], $usergroupRepository->getInvitedUsers($groupId));

        return $this->json(['invitedUsers' => $invitedUsersList]);
    }

    #[Route('/group/{groupId}/waiting-list', name: 'chamilo_core_social_group_waiting_list', requirements: ['groupId' => '\d+'], methods: ['GET'])]
    public function groupWaitingList(
        int $groupId,
        UsergroupRepository $usergroupRepository,
        IllustrationRepository $illustrationRepository,
    ): JsonResponse {
        $group = $this->getModeratedSocialGroup($groupId, $usergroupRepository);

        $users = array_map(static fn (User $user): array => [
            'id' => $user->getId(),
            'fullName' => $user->getFullName(),
            'username' => $user->getUsername(),
            'avatar' => $illustrationRepository->getIllustrationUrl($user),
        ], $usergroupRepository->getUsersWaitingToJoin((int) $group->getId()));

        return $this->json([
            'users' => $users,
            'canAddModerators' => $this->canAddGroupModerators($groupId, $usergroupRepository),
        ]);
    }

    #[Route('/group/{groupId}/waiting-list', name: 'chamilo_core_social_group_waiting_list_action', requirements: ['groupId' => '\d+'], methods: ['POST'])]
    public function answerGroupJoinRequest(
        int $groupId,
        Request $request,
        UsergroupRepository $usergroupRepository,
    ): JsonResponse {
        $this->getModeratedSocialGroup($groupId, $usergroupRepository);

        $payload = $request->getPayload();
        $userId = (int) $payload->get('userId');
        $action = (string) $payload->get('action');

        // Only a request still waiting can be answered: this never changes or removes a member.
        if (Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER !== $usergroupRepository->getUserGroupRole($groupId, $userId)) {
            return $this->json(['error' => 'This user is not waiting to join the group'], Response::HTTP_NOT_FOUND);
        }

        if ('deny' === $action) {
            $usergroupRepository->removeUserFromGroup($userId, $groupId, false);

            return $this->json(['success' => true]);
        }

        if ('accept' !== $action && 'set_moderator' !== $action) {
            return $this->json(['error' => 'Unknown action'], Response::HTTP_BAD_REQUEST);
        }

        if ('set_moderator' === $action && !$this->canAddGroupModerators($groupId, $usergroupRepository)) {
            throw $this->createAccessDeniedException();
        }

        $usergroupRepository->updateUserRole(
            $userId,
            $groupId,
            'accept' === $action ? Usergroup::GROUP_USER_PERMISSION_READER : Usergroup::GROUP_USER_PERMISSION_MODERATOR
        );

        return $this->json(['success' => true]);
    }

    /**
     * The moderators remove readers; only the administrator of the group adds and removes moderators. The administrator
     * himself cannot be changed here, so that the group always has someone in charge.
     */
    #[Route('/group/{groupId}/members', name: 'chamilo_core_social_group_member_action', requirements: ['groupId' => '\d+'], methods: ['POST'])]
    public function changeGroupMember(
        int $groupId,
        Request $request,
        UsergroupRepository $usergroupRepository,
        #[CurrentUser]
        User $currentUser,
    ): JsonResponse {
        $this->getModeratedSocialGroup($groupId, $usergroupRepository);

        $payload = $request->getPayload();
        $userId = (int) $payload->get('userId');
        $action = (string) $payload->get('action');

        $expectedRoles = [
            'remove' => Usergroup::GROUP_USER_PERMISSION_READER,
            'set_moderator' => Usergroup::GROUP_USER_PERMISSION_READER,
            'remove_moderator' => Usergroup::GROUP_USER_PERMISSION_MODERATOR,
        ];
        if (!isset($expectedRoles[$action])) {
            return $this->json(['error' => 'Unknown action'], Response::HTTP_BAD_REQUEST);
        }
        if ('remove' !== $action && !$this->canAddGroupModerators($groupId, $usergroupRepository)) {
            throw $this->createAccessDeniedException();
        }
        if ($expectedRoles[$action] !== $usergroupRepository->getUserGroupRole($groupId, $userId)) {
            return $this->json(['error' => 'This action is not available for this member'], Response::HTTP_CONFLICT);
        }

        if ('remove' === $action) {
            $usergroupRepository->removeUserFromGroup($userId, $groupId, false);
            Event::addEvent(
                LOG_GROUP_PORTAL_USER_UNSUBSCRIBED,
                LOG_GROUP_PORTAL_ID,
                'gid: '.$groupId.' - uid: '.$userId,
                null,
                $currentUser->getId()
            );
        } else {
            $usergroupRepository->updateUserRole(
                $userId,
                $groupId,
                'set_moderator' === $action
                    ? Usergroup::GROUP_USER_PERMISSION_MODERATOR
                    : Usergroup::GROUP_USER_PERMISSION_READER
            );
        }

        return $this->json(['success' => true]);
    }

    #[Route('/user-profile/{userId}', name: 'chamilo_core_social_user_profile')]
    public function getUserProfile(
        int $userId,
        SettingsManager $settingsManager,
        LanguageRepository $languageRepository,
        UserRepository $userRepository,
        TrackEOnlineRepository $trackOnlineRepository,
        ExtraFieldRepository $extraFieldRepository,
        ExtraFieldOptionsRepository $extraFieldOptionsRepository,
        AccessUrlHelper $accessUrlHelper,
        AccessUrlRepository $accessUrlRepository
    ): JsonResponse {
        $user = $userRepository->find($userId);
        if (!$user) {
            throw $this->createNotFoundException('User not found');
        }

        // With several access URLs, a profile of another one must not be disclosed.
        if ($accessUrlHelper->isMultiple()) {
            $currentUrl = $accessUrlHelper->getCurrent();
            if (!$currentUrl || !$accessUrlRepository->isUrlActiveForUser($currentUrl, $user)) {
                throw $this->createNotFoundException('User not found');
            }
        }

        $profileFieldsVisibilityJson = $settingsManager->getSetting('profile.profile_fields_visibility');
        $decoded = json_decode($profileFieldsVisibilityJson, true);
        $profileFieldsVisibility = (\is_array($decoded) && isset($decoded['options']))
            ? $decoded['options']
            : [];

        $vCardUserLink = ($profileFieldsVisibility['vcard'] ?? true) && $this->canExportVcard($userId)
            ? $this->generateUrl('chamilo_core_social_vcard', ['userId' => $userId])
            : '';

        $languageInfo = null;
        if ($profileFieldsVisibility['language'] ?? true) {
            $language = $languageRepository->findByIsoCode($user->getLocale());
            if ($language) {
                $languageInfo = [
                    'label' => $language->getOriginalName(),
                    'value' => $language->getEnglishName(),
                    'code' => $language->getIsocode(),
                ];
            }
        }

        $canSeeStatus = [] !== whoIsOnlineFilterUserIds([$userId]);
        $isUserOnline = $canSeeStatus && $trackOnlineRepository->isUserOnline($userId);
        $userOnlyInChat = $canSeeStatus && $this->checkUserStatus($userId, $userRepository);
        $extraFields = $this->getExtraFieldBlock($userId, $userRepository, $settingsManager, $extraFieldRepository, $extraFieldOptionsRepository);

        $response = [
            'vCardUserLink' => $vCardUserLink,
            'language' => $languageInfo,
            'visibility' => $profileFieldsVisibility,
            'isUserOnline' => $isUserOnline,
            'userOnlyInChat' => $userOnlyInChat,
            'extraFields' => $extraFields,
        ];

        return $this->json($response);
    }

    private function getExtraFieldBlock(
        int $userId,
        UserRepository $userRepository,
        SettingsManager $settingsManager,
        ExtraFieldRepository $extraFieldRepository,
        ExtraFieldOptionsRepository $extraFieldOptionsRepository
    ): array {
        $user = $userRepository->find($userId);
        if (!$user) {
            return [];
        }

        $fieldVisibilityConfig = $settingsManager->getSetting('profile.profile_fields_visibility');
        $decoded = json_decode($fieldVisibilityConfig, true);
        $fieldVisibility = (\is_array($decoded) && isset($decoded['options']))
            ? $decoded['options']
            : [];

        $extraUserData = $userRepository->getExtraUserData($userId);
        $extraFieldsFormatted = [];
        foreach ($extraUserData as $key => $value) {
            $fieldVariable = str_replace('extra_', '', $key);

            $extraField = $extraFieldRepository->getHandlerFieldInfoByFieldVariable($fieldVariable, ExtraField::USER_FIELD_TYPE);
            if (!$extraField || !isset($fieldVisibility[$fieldVariable]) || !$fieldVisibility[$fieldVariable]) {
                continue;
            }

            $fieldValue = \is_array($value) ? implode(', ', $value) : $value;

            switch ($extraField['type']) {
                case ExtraField::FIELD_TYPE_RADIO:
                case ExtraField::FIELD_TYPE_SELECT:
                    $extraFieldOptions = $extraFieldOptionsRepository->getFieldOptionByFieldAndOption(
                        $extraField['id'],
                        $fieldValue,
                        ExtraField::USER_FIELD_TYPE
                    );
                    if (!empty($extraFieldOptions)) {
                        $fieldValue = implode(
                            ', ',
                            array_map(
                                fn (ExtraFieldOptions $opt) => $opt->getDisplayText(),
                                $extraFieldOptions
                            )
                        );
                    }

                    break;

                case ExtraField::FIELD_TYPE_GEOLOCALIZATION_COORDINATES:
                case ExtraField::FIELD_TYPE_GEOLOCALIZATION:
                    $geoData = explode('::', $fieldValue ?: '');
                    $locationName = $geoData[0];
                    $coordinates = $geoData[1] ?? '';
                    $fieldValue = $locationName;

                    break;
            }

            $extraFieldsFormatted[] = [
                'variable' => $fieldVariable,
                'label' => $extraField['display_text'],
                'value' => $fieldValue,
            ];
        }

        return $extraFieldsFormatted;
    }

    /**
     * The business card of a user, as a vCard file.
     */
    #[Route('/vcard/{userId}', name: 'chamilo_core_social_vcard', requirements: ['userId' => '\d+'], methods: ['GET'])]
    public function vcard(
        int $userId,
        SettingsManager $settingsManager,
        UserRepository $userRepository,
        AccessUrlRepository $accessUrlRepository,
        TranslatorInterface $translator
    ): Response {
        $user = $userRepository->find($userId);
        if (!$user) {
            throw $this->createNotFoundException('User not found');
        }
        if ($this->accessUrlHelper->isMultiple()) {
            $currentUrl = $this->accessUrlHelper->getCurrent();
            if (!$currentUrl || !$accessUrlRepository->isUrlActiveForUser($currentUrl, $user)) {
                throw $this->createNotFoundException('User not found');
            }
        }
        if (!$this->canExportVcard($userId)) {
            throw $this->createAccessDeniedException();
        }

        $firstname = (string) $user->getFirstname();
        $lastname = (string) $user->getLastname();
        $vcard = new VCard([
            'VERSION' => '3.0',
            'N' => [$lastname, $firstname, '', '', ''],
            'FN' => trim($firstname.' '.$lastname),
        ]);
        if ('true' === $settingsManager->getSetting('display.show_email_addresses', true) && '' !== (string) $user->getEmail()) {
            $vcard->add('EMAIL', $user->getEmail());
        }
        if ('' !== (string) $user->getPhone()) {
            $vcard->add('TEL', $user->getPhone(), ['TYPE' => 'CELL']);
        }
        $vcard->add('NOTE', $translator->trans('Language').': '.$user->getLocale());

        $filename = (new AsciiSlugger())->slug($firstname.'-'.$lastname)->toString() ?: 'vcard';

        return new Response($vcard->serialize(), Response::HTTP_OK, [
            'Content-Type' => 'text/vcard; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.vcf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The user himself, his contacts and the administrators.
     */
    private function canExportVcard(int $userId): bool
    {
        $currentUserId = (int) $this->userHelper->getCurrent()?->getId();

        return $currentUserId === $userId
            || $this->userHelper->isPlatformAdmin()
            || 0 !== SocialManager::get_relation_between_contacts($currentUserId, $userId);
    }

    #[Route('/invitations/{userId}', name: 'chamilo_core_social_invitations')]
    public function getInvitations(
        int $userId,
        MessageRepository $messageRepository,
        UsergroupRepository $usergroupRepository,
        UserRepository $userRepository,
        TranslatorInterface $translator
    ): JsonResponse {
        $user = $this->userHelper->getCurrent();
        if ($userId !== $user->getId()) {
            return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $receivedMessages = $messageRepository->findReceivedInvitationsByUser($user);
        $receivedInvitations = [];
        foreach ($receivedMessages as $message) {
            $sender = $message->getSender();
            $receivedInvitations[] = [
                'id' => $message->getId(),
                'itemId' => $sender->getId(),
                'itemName' => $sender->getFirstName().' '.$sender->getLastName(),
                'itemPicture' => $userRepository->getUserPicture($sender->getId()),
                'content' => $message->getContent(),
                'date' => $message->getSendDate()->format('Y-m-d H:i:s'),
                'canAccept' => true,
                'canDeny' => true,
            ];
        }

        $sentMessages = $messageRepository->findSentInvitationsByUser($user);
        $sentInvitations = [];
        foreach ($sentMessages as $message) {
            foreach ($message->getReceivers() as $receiver) {
                $receiverUser = $receiver->getReceiver();
                $sentInvitations[] = [
                    'id' => $message->getId(),
                    'itemId' => $receiverUser->getId(),
                    'itemName' => $receiverUser->getFirstName().' '.$receiverUser->getLastName(),
                    'itemPicture' => $userRepository->getUserPicture($receiverUser->getId()),
                    'content' => $message->getContent(),
                    'date' => $message->getSendDate()->format('Y-m-d H:i:s'),
                    'canAccept' => false,
                    'canDeny' => false,
                ];
            }
        }

        $pendingGroupInvitations = [];
        $pendingGroups = $usergroupRepository->getGroupsByUser($userId, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION);

        /** @var Usergroup $group */
        foreach ($pendingGroups as $group) {
            $isGroupVisible = 1 === (int) $group->getVisibility();
            $infoVisibility = !$isGroupVisible ? ' - '.$translator->trans('This group is closed.') : '';
            $pendingGroupInvitations[] = [
                'id' => $group->getId(),
                'itemId' => $group->getId(),
                'itemName' => $group->getTitle().$infoVisibility,
                'itemPicture' => $usergroupRepository->getUsergroupPicture($group->getId()),
                'content' => $group->getDescription(),
                'date' => $group->getCreatedAt()->format('Y-m-d H:i:s'),
                'canAccept' => true,
                'canDeny' => true,
            ];
        }

        return $this->json([
            'receivedInvitations' => $receivedInvitations,
            'sentInvitations' => $sentInvitations,
            'pendingGroupInvitations' => $pendingGroupInvitations,
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/invitations/count/{userId}', name: 'chamilo_core_social_invitations_count')]
    public function getInvitationsCount(
        int $userId,
        MessageRepository $messageRepository,
        UsergroupRepository $usergroupRepository
    ): JsonResponse {
        $user = $this->userHelper->getCurrent();
        if ($userId !== $user->getId()) {
            return $this->json(['error' => 'Unauthorized']);
        }

        $receivedMessagesCount = \count($messageRepository->findReceivedInvitationsByUser($user));
        $pendingGroupInvitationsCount = \count($usergroupRepository->getGroupsByUser($userId, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION));
        $totalInvitationsCount = $receivedMessagesCount + $pendingGroupInvitationsCount;

        return $this->json(['totalInvitationsCount' => $totalInvitationsCount]);
    }

    #[Route('/search', name: 'chamilo_core_social_search')]
    public function search(
        Request $request,
        UserRepository $userRepository,
        UsergroupRepository $usergroupRepository,
        TrackEOnlineRepository $trackOnlineRepository,
        MessageRepository $messageRepository,
        SettingsManager $settingsManager
    ): JsonResponse {
        $query = $request->query->get('query', '');
        $type = $request->query->get('type', 'user');
        $from = $request->query->getInt('from', 0);
        // Capped: an attacker-chosen number_of_items must never let a single request dump the
        // platform's whole user (or group) list.
        $numberOfItems = min($request->query->getInt('number_of_items', 1000), 100);

        $formattedResults = [];
        if ('user' === $type) {
            $user = $this->userHelper->getCurrent();
            $results = $userRepository->searchUsersByTags($query, $user->getId(), 0, $from, $numberOfItems);
            $visibleIds = array_flip(whoIsOnlineFilterUserIds(array_column($results, 'id')));
            foreach ($results as $item) {
                $isUserOnline = isset($visibleIds[$item['id']]) && $trackOnlineRepository->isUserOnline($item['id']);
                $relation = $userRepository->getUserRelationWithType($user->getId(), $item['id'])
                    ?? $userRepository->getUserRelationWithType($item['id'], $user->getId());
                $userReceiver = $userRepository->find($item['id']);
                if (!$userReceiver instanceof User) {
                    continue;
                }

                $existingInvitations = $messageRepository->existingInvitations($user, $userReceiver);
                $relationType = isset($relation['relationType']) ? (int) $relation['relationType'] : null;
                $alreadyRelated = \in_array(
                    $relationType,
                    [
                        UserRelUser::USER_RELATION_TYPE_FRIEND,
                        UserRelUser::USER_RELATION_TYPE_GOODFRIEND,
                        UserRelUser::USER_RELATION_TYPE_FRIEND_REQUEST,
                    ],
                    true
                );
                $canInvite = !$alreadyRelated
                    && !$existingInvitations
                    && $this->canSendFriendInvitation($user, $userReceiver, $settingsManager);

                $formattedResults[] = [
                    'id' => $item['id'],
                    'username' => (string) ($item['username'] ?? ''),
                    'name' => $item['firstname'].' '.$item['lastname'],
                    'avatar' => $userRepository->getUserPicture($item['id']),
                    'role' => $userReceiver->isAdmin() || $userReceiver->isSuperAdmin()
                        ? 'admin'
                        : ($userReceiver->isStudent() ? 'student' : 'teacher'),
                    'status' => $isUserOnline ? 'online' : 'offline',
                    'url' => '/social?uid='.$item['id'],
                    'relationType' => $relationType,
                    'existingInvitations' => $existingInvitations,
                    'canInvite' => $canInvite,
                ];
            }
        } elseif ('group' === $type) {
            // Perform group search
            $results = $usergroupRepository->searchGroupsByTags($query, $from, $numberOfItems);
            foreach ($results as $item) {
                $formattedResults[] = [
                    'id' => $item['id'],
                    'name' => $item['title'],
                    'description' => $item['description'] ?? '',
                    'image' => $usergroupRepository->getUsergroupPicture((int) $item['id'], 128),
                    'url' => '/resources/usergroups/show/'.$item['id'],
                ];
            }
        }

        return $this->json(['results' => $formattedResults]);
    }

    #[Route('/group-details/{groupId}', name: 'chamilo_core_social_group_details')]
    public function groupDetails(
        int $groupId,
        UsergroupRepository $usergroupRepository,
        TrackEOnlineRepository $trackOnlineRepository,
        IllustrationRepository $illustrationRepository
    ): JsonResponse {
        $user = $this->userHelper->getCurrent();
        if (!$user) {
            return $this->json(['error' => 'User not authenticated'], Response::HTTP_UNAUTHORIZED);
        }

        // findGroupById() keeps the lookup inside the current portal.
        /** @var null|Usergroup $group */
        $group = $usergroupRepository->findGroupById($groupId);
        if (!$group) {
            return $this->json(['error' => 'Group not found'], Response::HTTP_NOT_FOUND);
        }

        // A class is an administrative object, readable by its own members and admins only.
        // A closed social group still returns its title and description, as
        // main/social/group_view.php did in 1.11.x, so a non-member can ask to join it.
        if (Usergroup::NORMAL_CLASS === $group->getGroupType()
            && !$this->isGranted(UsergroupVoter::VIEW, $group)
        ) {
            return $this->json(['error' => 'Access denied'], Response::HTTP_FORBIDDEN);
        }

        $isMember = $usergroupRepository->isGroupMember($groupId, $user);
        $role = $usergroupRepository->getUserGroupRole($groupId, $user->getId());
        $isUserOnline = $trackOnlineRepository->isUserOnline($user->getId());
        $isModerator = $usergroupRepository->isGroupModerator($groupId, $user->getId());

        $groupDetails = [
            'id' => $group->getId(),
            'title' => $group->getTitle(),
            'description' => $group->getDescription(),
            'url' => $group->getUrl(),
            'image' => $usergroupRepository->getUsergroupPicture((int) $group->getId(), 256),
            'hasPicture' => $illustrationRepository->hasIllustration($group),
            'visibility' => (int) $group->getVisibility(),
            'allowMembersToLeaveGroup' => $group->getAllowMembersToLeaveGroup(),
            'isMember' => $isMember,
            'isModerator' => $isModerator,
            'role' => $role,
            'isUserOnline' => $isUserOnline,
            'isAllowedToLeave' => 1 === $group->getAllowMembersToLeaveGroup(),
        ];

        return $this->json($groupDetails);
    }

    #[Route('/group-action', name: 'chamilo_core_social_group_action', methods: ['POST'])]
    public function group(
        Request $request,
        #[CurrentUser]
        User $currentUser,
        UsergroupRepository $usergroupRepository,
        EntityManagerInterface $em,
        MessageRepository $messageRepository,
        TranslatorInterface $translator
    ): JsonResponse {
        if (str_starts_with((string) $request->headers->get('Content-Type'), 'multipart/form-data')) {
            $groupId = $request->request->get('groupId');
            $action = $request->request->get('action');
            $title = $request->request->get('title', '');
            $content = $request->request->get('content', '');
            $parentId = $request->request->get('parentId', 0);
            $editMessageId = $request->request->get('messageId', 0);

            $files = array_filter($request->files->all('files'));
        } else {
            $data = json_decode($request->getContent(), true);
            $groupId = $data['groupId'] ?? null;
            $action = $data['action'] ?? null;
        }

        // The actor/sender is always the authenticated user; a body-supplied userId is
        // never trusted (prevents impersonation and forcing arbitrary users in/out).
        $userId = $currentUser->getId();

        if (!$groupId || !$action) {
            return $this->json(['error' => 'Missing parameters'], Response::HTTP_BAD_REQUEST);
        }

        // findGroupById() keeps the lookup inside the current portal.
        /** @var Usergroup|null $group */
        $group = $usergroupRepository->findGroupById((int) $groupId);
        if (null === $group) {
            return $this->json(['error' => 'Group not found'], Response::HTTP_NOT_FOUND);
        }

        // Posting/editing requires group membership; deleting a thread requires moderation.
        if (\in_array($action, ['reply_message_group', 'edit_message_group', 'add_message_group'], true)) {
            $this->denyAccessUnlessGranted(UsergroupVoter::VIEW, $group);
        } elseif ('delete_message_group' === $action) {
            $this->denyAccessUnlessGranted(UsergroupVoter::EDIT, $group);
        }

        try {
            switch ($action) {
                case 'accept':
                    // Only an invitation made by the group can be accepted: a request to join waits for a moderator.
                    if (Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION === $usergroupRepository->getUserGroupRole((int) $groupId, $userId)) {
                        $usergroupRepository->updateUserRole($userId, $groupId, Usergroup::GROUP_USER_PERMISSION_READER);
                    }

                    break;

                case 'join':
                    if (Usergroup::SOCIAL_CLASS !== $group->getGroupType()) {
                        return $this->json(['error' => 'Not allowed'], Response::HTTP_FORBIDDEN);
                    }

                    $isOpen = Usergroup::GROUP_PERMISSION_OPEN === (int) $group->getVisibility();
                    $newRole = match ($usergroupRepository->getUserGroupRole((int) $groupId, $userId)) {
                        null => $isOpen
                            ? Usergroup::GROUP_USER_PERMISSION_READER
                            : Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER,
                        // The group page also answers an invitation with "join", and the legacy pages store a reader as 0.
                        0, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION => Usergroup::GROUP_USER_PERMISSION_READER,
                        // The group was closed when the user asked to join.
                        Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER => $isOpen
                            ? Usergroup::GROUP_USER_PERMISSION_READER
                            : null,
                        default => null,
                    };

                    if (null !== $newRole) {
                        $usergroupRepository->updateUserRole($userId, $groupId, $newRole);
                    }

                    break;

                case 'deny':
                    // Declining skips the "members may leave" rule, so it only withdraws a pending invitation or request.
                    if (\in_array($usergroupRepository->getUserGroupRole((int) $groupId, $userId), [
                        Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION,
                        Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER,
                    ], true)) {
                        $usergroupRepository->removeUserFromGroup($userId, $groupId, false);
                    }

                    break;

                case 'leave':
                    $usergroupRepository->removeUserFromGroup($userId, $groupId);

                    break;

                case 'reply_message_group':
                    $title = $title ?: substr(strip_tags($content), 0, 50);

                    // no break
                case 'edit_message_group':
                case 'add_message_group':
                    $messageId = $this->messageHelper->send(new OutgoingMessage(
                        (int) $userId,
                        (string) $title,
                        (string) $content,
                        (int) $userId,
                        files: $files,
                        type: Message::MESSAGE_TYPE_GROUP,
                        groupId: (int) $groupId,
                        parentId: (int) $parentId,
                        editedId: (int) $editMessageId
                    ));
                    if (0 === $messageId) {
                        return $this->json(['error' => $translator->trans('An error occurred')], Response::HTTP_UNPROCESSABLE_ENTITY);
                    }

                    break;

                case 'delete_message_group':
                    $messageId = $data['messageId'] ?? null;

                    if (!$messageId) {
                        return $this->json(['error' => 'Missing messageId parameter'], Response::HTTP_BAD_REQUEST);
                    }

                    $messageRepository->deleteTopicAndChildren($groupId, $messageId);

                    break;

                default:
                    return $this->json(['error' => 'Invalid action'], Response::HTTP_BAD_REQUEST);
            }

            $em->flush();

            return $this->json(['success' => 'Action completed successfully']);
        } catch (Exception $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/user-action', name: 'chamilo_core_social_user_action')]
    public function user(
        Request $request,
        #[CurrentUser]
        User $authUser,
        UserRepository $userRepository,
        MessageRepository $messageRepository,
        EntityManagerInterface $em,
        TranslatorInterface $translator,
        SettingsManager $settingsManager,
        SocialContactLimitHelper $contactLimit
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);

        $targetUserId = $data['targetUserId'] ?? null;
        $action = $data['action'] ?? null;
        $subject = $data['subject'] ?? '';
        $content = $data['content'] ?? '';

        if (!$targetUserId || !$action) {
            return $this->json(['error' => 'Missing parameters']);
        }

        // The actor ("from") is always the authenticated user; a body-supplied userId is
        // never trusted (prevents forging friendships/invitations on behalf of others).
        $currentUser = $authUser;
        $friendUser = $userRepository->find($targetUserId);

        if (null === $friendUser) {
            return $this->json(['error' => 'User not found']);
        }

        if (\in_array($action, ['send_friend_request_message', 'send_invitation', 'send_message'], true)
            && !$contactLimit->consume($currentUser)
        ) {
            return $this->json(
                ['error' => $translator->trans('Too many invitations or messages sent. Please try again later.')],
                Response::HTTP_TOO_MANY_REQUESTS
            );
        }

        try {
            switch ($action) {
                case 'send_friend_request_message':
                    $receiverLocale = $friendUser->getLocale() ?: null;

                    $subject = $translator->trans(
                        'You have a new friend request',
                        [],
                        'messages',
                        $receiverLocale
                    );

                    $content = $translator->trans(
                        'You have received a new friend request. Visit the invitations page to accept or reject the request.',
                        [],
                        'messages',
                        $receiverLocale
                    ).' <a href="/resources/friends/invitations">'.
                        $translator->trans(
                            'here',
                            [],
                            'messages',
                            $receiverLocale
                        ).'</a>';

                    $this->messageHelper->send(new OutgoingMessage(
                        (int) $friendUser->getId(),
                        (string) $subject,
                        (string) $content
                    ));

                    break;

                case 'send_invitation':
                    if (!$this->canSendFriendInvitation($currentUser, $friendUser, $settingsManager)) {
                        return $this->json(
                            ['error' => 'Friend invitations from teachers or administrators to learners are disabled.'],
                            Response::HTTP_FORBIDDEN
                        );
                    }

                    $result = $messageRepository->sendInvitationToFriend($currentUser, $friendUser, $subject, $content);
                    if (!$result) {
                        return $this->json(['error' => 'Invitation already exists or could not be sent']);
                    }

                    break;

                case 'send_message':
                    $receiverLocale = $friendUser->getLocale() ?: null;

                    $isFriendInvitationMessage =
                        'You have a new friend request' === trim((string) $subject)
                        && str_contains(
                            (string) $content,
                            'You have received a new friend request. Visit the invitations page to accept or reject the request.'
                        );

                    if ($isFriendInvitationMessage) {
                        $subject = $translator->trans(
                            'You have a new friend request',
                            [],
                            'messages',
                            $receiverLocale
                        );

                        $content = $translator->trans(
                            'You have received a new friend request. Visit the invitations page to accept or reject the request.',
                            [],
                            'messages',
                            $receiverLocale
                        ).' <a href="/resources/friends/invitations">'.
                            $translator->trans(
                                'here',
                                [],
                                'messages',
                                $receiverLocale
                            ).'</a>';
                    } elseif (!$this->canSendSocialMessage($currentUser, $friendUser, $userRepository, $messageRepository)) {
                        return $this->json(['error' => 'You cannot send a message to this user.'], Response::HTTP_FORBIDDEN);
                    }

                    $this->messageHelper->send(new OutgoingMessage(
                        (int) $friendUser->getId(),
                        (string) $subject,
                        (string) $content
                    ));

                    break;

                case 'add_friend':
                    if (!$messageRepository->invitationAccepted($friendUser, $currentUser)) {
                        return $this->json(['error' => 'Pending invitation was not found'], Response::HTTP_BAD_REQUEST);
                    }

                    break;

                case 'deny_friend':
                    $messageRepository->invitationDenied($friendUser, $currentUser);

                    break;

                default:
                    return $this->json(['error' => 'Invalid action']);
            }

            $em->flush();

            return $this->json(['success' => 'Action completed successfully']);
        } catch (Exception $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * The same recipients MessageVoter accepts for a message created through the API.
     */
    private function canSendSocialMessage(
        User $sender,
        User $receiver,
        UserRepository $userRepository,
        MessageRepository $messageRepository
    ): bool {
        $isPrivileged = $this->isGranted('ROLE_ADMIN')
            || $this->isGranted('ROLE_TEACHER')
            || $this->isGranted('ROLE_SESSION_MANAGER');

        return $userRepository->isReachableAsMessageRecipient((int) $sender->getId(), (int) $receiver->getId(), $isPrivileged)
            || $messageRepository->usersHaveSharedMessages($sender, $receiver);
    }

    private function canSendFriendInvitation(
        User $sender,
        User $receiver,
        SettingsManager $settingsManager
    ): bool {
        $senderIsTeacherOrAdmin = $sender->isTeacher()
            || $sender->isAdmin()
            || $sender->isSuperAdmin()
            || 'ROLE_TEACHER' === User::getRoleFromStatus($sender->getStatus());
        $receiverIsStudent = $receiver->isStudent()
            || 'ROLE_STUDENT' === User::getRoleFromStatus($receiver->getStatus());

        if (!$senderIsTeacherOrAdmin || !$receiverIsStudent) {
            return true;
        }

        $setting = strtolower(trim((string) $settingsManager->getSetting('social.social_make_teachers_friend_all')));

        return \in_array($setting, ['1', 'true', 'yes', 'on'], true);
    }

    #[Route('/user-relation/{currentUserId}/{profileUserId}', name: 'chamilo_core_social_get_user_relation')]
    public function getUserRelation(int $currentUserId, int $profileUserId, EntityManagerInterface $em): JsonResponse
    {
        $isAllowed = $this->checkUserRelationship($currentUserId, $profileUserId, $em);

        return $this->json([
            'isAllowed' => $isAllowed,
        ]);
    }

    #[Route('/online-status', name: 'chamilo_core_social_get_online_status', methods: ['POST'])]
    public function getOnlineStatus(Request $request, TrackEOnlineRepository $trackOnlineRepository): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $userIds = \is_array($data['userIds'] ?? null) ? array_map('intval', $data['userIds']) : [];
        $visibleIds = array_flip(whoIsOnlineFilterUserIds($userIds));

        $onlineStatuses = [];
        foreach ($userIds as $userId) {
            $onlineStatuses[$userId] = isset($visibleIds[$userId]) && $trackOnlineRepository->isUserOnline($userId);
        }

        return $this->json($onlineStatuses);
    }

    #[Route('/upload-group-picture/{groupId}', name: 'chamilo_core_social_upload_group_picture')]
    public function uploadGroupPicture(
        Request $request,
        int $groupId,
        UsergroupRepository $usergroupRepository,
        IllustrationRepository $illustrationRepository
    ): JsonResponse {
        $userGroup = $usergroupRepository->find($groupId);
        if (null === $userGroup) {
            return $this->json(['error' => 'Group not found'], Response::HTTP_NOT_FOUND);
        }
        // Only a moderator/admin of the group may change its picture.
        $this->denyAccessUnlessGranted(UsergroupVoter::EDIT, $userGroup);

        $file = $request->files->get('picture');
        if ($file instanceof UploadedFile) {
            // Allowlist real image MIME types; never trust the client-provided extension.
            $allowedMimeTypes = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];
            if (!\in_array((string) $file->getMimeType(), $allowedMimeTypes, true)) {
                return $this->json(['error' => 'Invalid image type'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
            }

            $illustrationRepository->addIllustration($userGroup, $this->userHelper->getCurrent(), $file);
        } elseif ($request->request->getBoolean('removePicture')) {
            $illustrationRepository->deleteIllustration($userGroup);
        }

        return new JsonResponse(['success' => 'Group and image saved successfully'], Response::HTTP_OK);
    }

    #[Route('/terms-restrictions/{userId}', name: 'chamilo_core_social_terms_restrictions')]
    public function checkTermsRestrictions(
        int $userId,
        UserRepository $userRepo,
        ExtraFieldRepository $extraFieldRepository,
        TranslatorInterface $translator,
        SettingsManager $settingsManager
    ): JsonResponse {
        $currentUser = $this->userHelper->getCurrent();
        if (null === $currentUser || ($userId !== $currentUser->getId() && !$this->isGranted('ROLE_ADMIN'))) {
            throw $this->createAccessDeniedException();
        }

        /** @var User $user */
        $user = $userRepo->find($userId);

        if (!$user) {
            return $this->json(['error' => 'User not found'], Response::HTTP_NOT_FOUND);
        }

        $isAdmin = $user->isAdmin() || $user->isSuperAdmin();

        $termActivated = false;
        $blockButton = false;
        $infoMessage = '';

        if (!$isAdmin) {
            if ('true' === $settingsManager->getSetting('profile.show_terms_if_profile_completed')) {
                $extraFieldValue = new ExtraFieldValue('user');
                $value = $extraFieldValue->get_values_by_handler_and_field_variable($userId, 'termactivated');
                if (isset($value['value'])) {
                    $termActivated = !empty($value['value']) && 1 === (int) $value['value'];
                }

                if (false === $termActivated) {
                    $blockButton = true;
                    $infoMessage .= $translator->trans('The terms and conditions have not yet been validated by your tutor.').'&nbsp;';
                }

                if (!$user->isProfileCompleted()) {
                    $blockButton = true;
                    $infoMessage .= $translator->trans('You must first fill your profile to enable the terms and conditions validation.');
                }
            }
        }

        return $this->json([
            'blockButton' => $blockButton,
            'infoMessage' => $infoMessage,
        ]);
    }

    /**
     * Formats a hierarchical structure of messages for display.
     *
     * This function takes an array of Message entities and recursively formats them into a hierarchical structure.
     * Each message is formatted with details such as user information, creation date, content, and attachments.
     * The function also assigns a level to each message based on its depth in the hierarchy for display purposes.
     */
    private function formatMessagesHierarchy(array $messages, UserRepository $userRepository, MessageAttachmentRepository $attachmentRepository, ?int $parentId = null, int $level = 0): array
    {
        $formattedMessages = [];

        /** @var Message $message */
        foreach ($messages as $message) {
            if (($message->getParent() ? $message->getParent()->getId() : null) === $parentId) {
                $attachments = $message->getAttachments();
                $attachmentsUrls = [];
                $attachmentSize = 0;
                if ($attachments) {
                    /** @var MessageAttachment $attachment */
                    foreach ($attachments as $attachment) {
                        $attachmentsUrls[] = [
                            'link' => $attachmentRepository->getResourceFileDownloadUrl($attachment),
                            'filename' => $attachment->getFilename(),
                            'size' => $attachment->getSize(),
                        ];
                        $attachmentSize += $attachment->getSize();
                    }
                }
                $formattedMessage = [
                    'id' => $message->getId(),
                    'user' => $message->getSender()->getFullName(),
                    'created' => $message->getSendDate()->format(DateTimeInterface::ATOM),
                    'title' => $message->getTitle(),
                    'content' => $message->getContent(),
                    'parentId' => $message->getParent() ? $message->getParent()->getId() : null,
                    'avatar' => $userRepository->getUserPicture($message->getSender()->getId()),
                    'senderId' => $message->getSender()->getId(),
                    'attachment' => $attachmentsUrls ?? null,
                    'attachmentSize' => $attachmentSize > 0 ? $attachmentSize : null,
                    'level' => $level,
                ];

                $children = $this->formatMessagesHierarchy($messages, $userRepository, $attachmentRepository, $message->getId(), $level + 1);
                if (!empty($children)) {
                    $formattedMessage['children'] = $children;
                }

                $formattedMessages[] = $formattedMessage;
            }
        }

        return $formattedMessages;
    }

    /**
     * Checks the relationship between the current user and another user.
     *
     * This method first checks for a direct relationship between the two users. If no direct relationship is found,
     * it then checks for indirect relationships through common friends (friends of friends).
     */
    private function checkUserRelationship(int $currentUserId, int $otherUserId, EntityManagerInterface $em): bool
    {
        if ($currentUserId === $otherUserId) {
            return true;
        }

        $relation = $em->getRepository(UserRelUser::class)
            ->findOneBy([
                'relationType' => [
                    UserRelUser::USER_RELATION_TYPE_FRIEND,
                    UserRelUser::USER_RELATION_TYPE_GOODFRIEND,
                ],
                'friend' => $otherUserId,
                'user' => $currentUserId,
            ])
        ;

        if (null !== $relation) {
            return true;
        }

        $friendsOfCurrentUser = $em->getRepository(UserRelUser::class)
            ->findBy([
                'relationType' => [
                    UserRelUser::USER_RELATION_TYPE_FRIEND,
                    UserRelUser::USER_RELATION_TYPE_GOODFRIEND,
                ],
                'user' => $currentUserId,
            ])
        ;

        foreach ($friendsOfCurrentUser as $friendRelation) {
            $friendId = $friendRelation->getFriend()->getId();
            $relationThroughFriend = $em->getRepository(UserRelUser::class)
                ->findOneBy([
                    'relationType' => [
                        UserRelUser::USER_RELATION_TYPE_FRIEND,
                        UserRelUser::USER_RELATION_TYPE_GOODFRIEND,
                    ],
                    'friend' => $otherUserId,
                    'user' => $friendId,
                ])
            ;

            if (null !== $relationThroughFriend) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks the chat status of a user based on their user ID. It verifies if the user's chat status
     * is active (indicated by a status of 1).
     */
    private function checkUserStatus(int $userId, UserRepository $userRepository): bool
    {
        $userStatus = $userRepository->getExtraUserDataByField($userId, 'user_chat_status');

        return !empty($userStatus) && isset($userStatus['user_chat_status']) && 1 === (int) $userStatus['user_chat_status'];
    }

    /**
     * Retrieves the most recent legal terms for a specified language. If no terms are found for the given language,
     * the function attempts to retrieve terms for the platform's default language. If terms are still not found,
     * it defaults to English ('en_US').
     */
    private function getLastConditionByLanguage(LanguageRepository $languageRepo, string $isoCode, LegalRepository $legalTermsRepo, SettingsManager $settingsManager): ?Legal
    {
        $language = $languageRepo->findByIsoCode($isoCode);
        $languageId = (int) $language->getId();
        $term = $legalTermsRepo->getLastConditionByLanguage($languageId);
        if (!$term) {
            $defaultLanguage = $settingsManager->getSetting('language.platform_language');
            $language = $languageRepo->findByIsoCode($defaultLanguage);
            $languageId = (int) $language->getId();
            $term = $legalTermsRepo->getLastConditionByLanguage((int) $languageId);
            if (!$term) {
                $language = $languageRepo->findByIsoCode('en_US');
                $languageId = (int) $language->getId();
                $term = $legalTermsRepo->getLastConditionByLanguage((int) $languageId);
            }
        }

        return $term;
    }

    private function resolveLegalLanguageId(
        LanguageRepository $languageRepo,
        string $isoCode,
        SettingsManager $settingsManager
    ): int {
        $candidates = [
            $isoCode,
            (string) $settingsManager->getSetting('language.platform_language'),
            'en_US',
        ];

        foreach ($candidates as $code) {
            if ('' === trim((string) $code)) {
                continue;
            }

            $language = $languageRepo->findByIsoCode($code);
            if ($language) {
                return (int) $language->getId();
            }
        }

        return 0;
    }

    private function resolveLatestTermsVersion(
        string $isoCode,
        LanguageRepository $languageRepo,
        LegalRepository $legalRepo,
        SettingsManager $settingsManager
    ): ?array {
        $candidates = [];

        $lang = $languageRepo->findByIsoCode($isoCode);
        if ($lang) {
            $candidates[] = (int) $lang->getId();
        }

        $platformIso = (string) $settingsManager->getSetting('language.platform_language');
        if ('' === $platformIso || 'false' === $platformIso) {
            $platformIso = (string) $settingsManager->getSetting('platformLanguage');
        }

        if ('' !== $platformIso && 'false' !== $platformIso) {
            $platformLang = $languageRepo->findByIsoCode($platformIso);
            if ($platformLang) {
                $candidates[] = (int) $platformLang->getId();
            }
        }

        $candidates = array_values(array_unique(array_filter($candidates)));

        foreach ($candidates as $languageId) {
            $version = $legalRepo->findLatestVersionByLanguage($languageId);
            if ($version > 0) {
                return [
                    'languageId' => $languageId,
                    'version' => $version,
                ];
            }
        }

        return null;
    }

    private function isTermsConditionsEnabled(SettingsManager $settingsManager): bool
    {
        return 'true' === (string) $settingsManager->getSetting('registration.allow_terms_conditions')
            || 'true' === (string) $settingsManager->getSetting('allow_terms_conditions');
    }

    private function getEmptyTermsResponse(bool $showingAccepted = false): array
    {
        return [
            'terms' => [],
            'date_text' => '',
            'version' => null,
            'language_id' => null,
            'showing_accepted' => $showingAccepted,
            'available' => false,
        ];
    }

    private function getUnavailableLegalStatusResponse(): array
    {
        return [
            'available' => false,
            'isAccepted' => false,
            'acceptDate' => null,
            'message' => '',
        ];
    }

    /**
     * It reads the setting of now, not the one that the session of the user keeps.
     */
    private function canInviteAnyUser(SettingsManager $settingsManager): bool
    {
        return 'true' === $settingsManager->getSetting('group.allow_invite_non_friends_to_social_groups', true);
    }

    private function getModeratedSocialGroup(int $groupId, UsergroupRepository $usergroupRepository): Usergroup
    {
        // findGroupById() keeps the lookup inside the current portal.
        /** @var null|Usergroup $group */
        $group = $usergroupRepository->findGroupById($groupId);
        if (null === $group || Usergroup::SOCIAL_CLASS !== $group->getGroupType()) {
            throw $this->createNotFoundException('Group not found');
        }

        $this->denyAccessUnlessGranted(UsergroupVoter::EDIT, $group);

        return $group;
    }

    /**
     * As in 1.11.x, moderators are named by the group administrator, or a platform administrator.
     */
    private function canAddGroupModerators(int $groupId, UsergroupRepository $usergroupRepository): bool
    {
        $userId = (int) $this->userHelper->getCurrent()?->getId();

        return $this->isGranted('ROLE_ADMIN')
            || Usergroup::GROUP_USER_PERMISSION_ADMIN === $usergroupRepository->getUserGroupRole($groupId, $userId);
    }
}
