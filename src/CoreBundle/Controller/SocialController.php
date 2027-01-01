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
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\SocialContactLimitHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldOptionsRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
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
use Chamilo\CoreBundle\Security\Authorization\Voter\UsergroupVoter;
use Chamilo\CoreBundle\Serializer\UserToJsonNormalizer;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Repository\CForumThreadRepository;
use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use ExtraFieldValue;
use MessageManager;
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
use Symfony\Contracts\Translation\TranslatorInterface;
use UserManager;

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
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    #[Route('/personal-data/{userId}', name: 'chamilo_core_social_personal_data')]
    public function getPersonalData(
        int $userId,
        #[CurrentUser]
        User $currentUser,
        SettingsManager $settingsManager,
        UserToJsonNormalizer $userToJsonNormalizer,
        UserRepository $userRepo,
        AccessUrlScopeHelper $accessUrlScope
    ): JsonResponse {
        if ($userId !== $currentUser->getId()) {
            // A plain ROLE_ADMIN is not enough: an admin of one access URL must not dump the
            // personal data of a user of another one. Same scope as UserVoter::EDIT.
            if (!$this->isGranted('ROLE_ADMIN')) {
                throw $this->createAccessDeniedException();
            }

            $targetUser = $userRepo->find($userId);
            if (!$targetUser || !$accessUrlScope->canEditUser($currentUser, $targetUser)) {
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
        LanguageRepository $languageRepo,
        AccessUrlScopeHelper $accessUrlScope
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

            // An admin must not accept legal terms for a user they may not edit.
            if ($targetUserId !== $currentUser->getId() && !$accessUrlScope->canEditUser($currentUser, $user)) {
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
        UserManager::update_extra_field_value($targetUserId, 'legal_accept', $legalAcceptType);

        $bossList = UserManager::getStudentBossList($targetUserId);
        if (!empty($bossList)) {
            $bossList = array_column($bossList, 'boss_id');

            foreach ($bossList as $bossId) {
                $subjectEmail = \sprintf(
                    $translator->trans('User %s signed the agreement.', [], 'messages'),
                    $user->getFullName()
                );
                $contentEmail = \sprintf(
                    $translator->trans('User %s signed the agreement the %s.', [], 'messages'),
                    $user->getFullName(),
                    $this->dateTimeHelper->localTimeYmdHis(null, null, 'UTC')
                );

                MessageManager::send_message_simple(
                    (int) $bossId,
                    $subjectEmail,
                    $contentEmail,
                    $targetUserId
                );
            }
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
        UserRepository $userRepo,
        AccessUrlScopeHelper $accessUrlScope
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

            // An admin must not revoke the consent of a user they may not edit.
            $targetUser = $userRepo->find($targetUserId);
            if ($targetUserId !== $currentUser->getId()
                && (!$targetUser || !$accessUrlScope->canEditUser($currentUser, $targetUser))
            ) {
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
        MailerInterface $mailer,
        AccessUrlScopeHelper $accessUrlScope
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return $this->json(['success' => false, 'message' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        $requestedUserId = isset($data['userId']) ? (int) $data['userId'] : 0;
        $explanation = (string) ($data['explanation'] ?? '');
        $requestType = (string) ($data['requestType'] ?? '');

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
            if ($targetUserId !== $currentUser->getId() && !$accessUrlScope->canEditUser($currentUser, $user)) {
                return $this->json(['success' => false, 'message' => 'Access denied.'], Response::HTTP_FORBIDDEN);
            }
        }

        $link = $this->accessUrlHelper->getCurrentBaseUrl().'main/admin/user_list_consent.php';

        if ('delete_account' === $requestType) {
            $fieldToUpdate = 'request_for_delete_account';
            $justificationFieldToUpdate = 'request_for_delete_account_justification';
            $emailSubject = $translator->trans('Request for account removal');
            $emailContent = \sprintf(
                $translator->trans('User %s asked for the deletion of his/her account, explaining that "%s". You can process the request here: %s'),
                $user->getFullName(),
                $explanation,
                '<a href="'.$link.'">'.$link.'</a>'
            );
        } elseif ('delete_legal' === $requestType) {
            $fieldToUpdate = 'request_for_legal_agreement_consent_removal';
            $justificationFieldToUpdate = 'request_for_legal_agreement_consent_removal_justification';
            $emailSubject = $translator->trans('Request for consent withdrawal on legal terms');
            $emailContent = \sprintf(
                $translator->trans('User %s asked for the removal of his/her consent to our legal terms, explaining that "%s". You can process the request here: %s'),
                $user->getFullName(),
                $explanation,
                '<a href="'.$link.'">'.$link.'</a>'
            );
        } else {
            return $this->json(['success' => false, 'message' => 'Invalid action type'], Response::HTTP_BAD_REQUEST);
        }

        UserManager::createDataPrivacyExtraFields();
        UserManager::update_extra_field_value($targetUserId, $fieldToUpdate, '1');
        UserManager::update_extra_field_value($targetUserId, $justificationFieldToUpdate, $explanation);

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
            MessageManager::sendMessageToAllAdminUsers($user->getId(), $emailSubject, $emailContent);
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
        RequestStack $requestStack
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
        RequestStack $requestStack
    ): JsonResponse {
        $baseUrl = $requestStack->getCurrentRequest()->getBaseUrl();
        $cid = (int) $settingsManager->getSetting('forum.global_forums_course_id');

        $goToLink = '';
        $forumNodeId = $courseRepository->find($cid)?->getResourceNode()?->getId();
        if (!empty($cid) && null !== $forumNodeId) {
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
        IllustrationRepository $illustrationRepository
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

        return $this->json(['friends' => $friendsList]);
    }

    #[Route('/add-users-to-group/{groupId}', name: 'chamilo_core_social_add_users_to_group')]
    public function addUsersToGroup(
        Request $request,
        int $groupId,
        UsergroupRepository $usergroupRepository,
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

        // Posted ids are free: only the inviter's friends may be added.
        $friendIds = $usergroupRepository->getConfirmedFriendIds((int) $currentUser->getId());
        if (!empty(array_diff($userIds, $friendIds))) {
            return $this->json(
                ['success' => false, 'message' => 'Only your friends can be invited to this group.'],
                Response::HTTP_FORBIDDEN
            );
        }

        try {
            foreach ($userIds as $userId) {
                $usergroupRepository->addUserToGroup($userId, $groupId);
            }

            return $this->json(['success' => true, 'message' => 'Users added to group successfully.']);
        } catch (Exception $e) {
            return $this->json(['success' => false, 'message' => 'An error occurred: '.$e->getMessage()], Response::HTTP_BAD_REQUEST);
        }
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

        $invitedUsers = $usergroupRepository->getInvitedUsersByGroup($groupId);

        $invitedUsersList = array_map(function ($user) {
            return [
                'id' => $user['id'],
                'name' => $user['username'],
                // 'avatar' => $illustrationRepository->getIllustrationUrl($user),
            ];
        }, $invitedUsers);

        return $this->json(['invitedUsers' => $invitedUsersList]);
    }

    #[Route('/user-profile/{userId}', name: 'chamilo_core_social_user_profile')]
    public function getUserProfile(
        int $userId,
        SettingsManager $settingsManager,
        LanguageRepository $languageRepository,
        UserRepository $userRepository,
        RequestStack $requestStack,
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

        $baseUrl = $requestStack->getCurrentRequest()->getBaseUrl();
        $profileFieldsVisibilityJson = $settingsManager->getSetting('profile.profile_fields_visibility');
        $decoded = json_decode($profileFieldsVisibilityJson, true);
        $profileFieldsVisibility = (\is_array($decoded) && isset($decoded['options']))
            ? $decoded['options']
            : [];

        $vCardUserLink = $profileFieldsVisibility['vcard'] ?? true ? $baseUrl.'/main/social/vcard_export.php?userId='.(int) $userId : '';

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
        MessageRepository $messageRepository
    ): JsonResponse {
        $query = $request->query->get('query', '');
        $type = $request->query->get('type', 'user');
        $from = $request->query->getInt('from', 0);
        // Capped, so that a single request cannot dump the whole user or group list.
        $numberOfItems = min($request->query->getInt('number_of_items', 1000), 100);

        $formattedResults = [];
        if ('user' === $type) {
            $user = $this->userHelper->getCurrent();
            $results = $userRepository->searchUsersByTags($query, $user->getId(), 0, $from, $numberOfItems);
            $visibleIds = array_flip(whoIsOnlineFilterUserIds(array_column($results, 'id')));
            foreach ($results as $item) {
                $isUserOnline = isset($visibleIds[$item['id']]) && $trackOnlineRepository->isUserOnline($item['id']);
                $relation = $userRepository->getUserRelationWithType($user->getId(), $item['id']);
                $userReceiver = $userRepository->find($item['id']);
                $existingInvitations = $messageRepository->existingInvitations($user, $userReceiver);
                $formattedResults[] = [
                    'id' => $item['id'],
                    'name' => $item['firstname'].' '.$item['lastname'],
                    'avatar' => $userRepository->getUserPicture($item['id']),
                    'role' => 5 === $item['status'] ? 'student' : 'teacher',
                    'status' => $isUserOnline ? 'online' : 'offline',
                    'url' => '/social?uid='.$item['id'],
                    'relationType' => $relation['relationType'] ?? null,
                    'existingInvitations' => $existingInvitations,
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
        TrackEOnlineRepository $trackOnlineRepository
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
        MessageRepository $messageRepository
    ): JsonResponse {
        if (str_starts_with($request->headers->get('Content-Type'), 'multipart/form-data')) {
            $groupId = $request->request->get('groupId');
            $action = $request->request->get('action');
            $title = $request->request->get('title', '');
            $content = $request->request->get('content', '');
            $parentId = $request->request->get('parentId', 0);
            $editMessageId = $request->request->get('messageId', 0);

            $structuredFiles = [];
            if ($request->files->has('files')) {
                $files = $request->files->get('files');
                foreach ($files as $file) {
                    $structuredFiles[] = [
                        'name' => $file->getClientOriginalName(),
                        'full_path' => $file->getRealPath(),
                        'type' => $file->getMimeType(),
                        'tmp_name' => $file->getPathname(),
                        'error' => $file->getError(),
                        'size' => $file->getSize(),
                    ];
                }
            }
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
                    $userRole = $usergroupRepository->getUserGroupRole((int) $groupId, $userId);
                    // Only an invitation sent by a group admin or moderator can be accepted by the user.
                    if (Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION === $userRole) {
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
                        // The legacy pages store a reader as 0. An invited user accepts the invitation.
                        0, Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION => Usergroup::GROUP_USER_PERMISSION_READER,
                        // A request to a closed group waits for a moderator.
                        Usergroup::GROUP_USER_PERMISSION_PENDING_INVITATION_SENT_BY_USER => $isOpen
                            ? Usergroup::GROUP_USER_PERMISSION_READER
                            : null,
                        default => null,
                    };

                    if (null !== $newRole) {
                        $usergroupRepository->updateUserRole($userId, (int) $groupId, $newRole);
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
                    $res = MessageManager::send_message(
                        $userId,
                        $title,
                        $content,
                        $structuredFiles,
                        [],
                        $groupId,
                        $parentId,
                        $editMessageId,
                        0,
                        $userId,
                        false,
                        0,
                        false,
                        false,
                        Message::MESSAGE_TYPE_GROUP
                    );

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
        SocialContactLimitHelper $contactLimit
    ): JsonResponse {
        $data = json_decode($request->getContent(), true);

        $targetUserId = $data['targetUserId'] ?? null;
        $action = $data['action'] ?? null;
        $isMyFriend = $data['is_my_friend'] ?? false;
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

                    $result = MessageManager::send_message(
                        $friendUser->getId(),
                        $subject,
                        $content
                    );

                    break;

                case 'send_invitation':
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

                    $result = MessageManager::send_message(
                        $friendUser->getId(),
                        $subject,
                        $content
                    );

                    break;

                case 'add_friend':
                    $relationType = $isMyFriend ? UserRelUser::USER_RELATION_TYPE_FRIEND : UserRelUser::USER_UNKNOWN;

                    $userRepository->relateUsers($currentUser, $friendUser, $relationType);
                    $userRepository->relateUsers($friendUser, $currentUser, $relationType);

                    $messageRepository->invitationAccepted($friendUser, $currentUser);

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
}
