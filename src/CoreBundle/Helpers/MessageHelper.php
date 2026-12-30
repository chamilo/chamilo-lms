<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageAttachment;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\MessageRepository;
use Chamilo\CoreBundle\Repository\Node\MessageAttachmentRepository;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Security\Upload\UploadFilenamePolicy;
use Chamilo\CoreBundle\Service\Message\MessageEmailOpenTrackingService;
use Chamilo\CoreBundle\Service\Message\OutgoingMessage;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Notification;
use PauseTraining;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use UserGroupModel;

use const FILTER_VALIDATE_EMAIL;
use const PHP_URL_HOST;
use const UPLOAD_ERR_OK;

/**
 * Sends messages: they stay in the inbox of the recipient, who is told by e-mail if he wants to.
 */
class MessageHelper
{
    private const int MAX_NOTIFIED_MEMBERS = 1000;

    /**
     * Those who are only invited, or who asked to join, do not read the group yet. 0 is how the readers of a class are
     * stored.
     */
    private const array NOTIFIED_RELATION_TYPES = [
        0,
        Usergroup::GROUP_USER_PERMISSION_ADMIN,
        Usergroup::GROUP_USER_PERMISSION_READER,
        Usergroup::GROUP_USER_PERMISSION_MODERATOR,
        Usergroup::GROUP_USER_PERMISSION_HRM,
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageRepository $messageRepository,
        private readonly MessageAttachmentRepository $attachmentRepository,
        private readonly UserRepository $userRepository,
        private readonly UsergroupRepository $usergroupRepository,
        private readonly ExtraFieldValuesRepository $extraFieldValuesRepository,
        private readonly MessageEmailOpenTrackingService $emailOpenTracking,
        private readonly UploadFilenamePolicy $uploadFilenamePolicy,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
        private readonly RequestStack $requestStack,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly MailerInterface $mailer,
    ) {}

    /**
     * @return int id of the message, 0 when it is not sent: a user is missing or inactive, there is no subject, the
     *             files are too big, or the sender cannot post in the group or change the post
     */
    public function send(OutgoingMessage $outgoing): int
    {
        $senderId = $outgoing->senderId ?: (int) $this->userHelper->getCurrentId();
        $sender = $senderId > 0 ? $this->userRepository->find($senderId) : null;
        $recipient = $this->userRepository->find($outgoing->recipientId);
        if (null === $sender || null === $recipient || !$recipient->isActive()) {
            return 0;
        }
        if (('' === $outgoing->subject && 0 === $outgoing->groupId) || $this->areTooBig($outgoing->files)) {
            return 0;
        }

        $message = 0 === $outgoing->editedId
            ? $this->create($outgoing, $sender, $recipient)
            : $this->edit($outgoing, $sender);
        if (null === $message) {
            return 0;
        }

        if (0 !== $outgoing->forwardedId) {
            foreach ($this->messageRepository->find($outgoing->forwardedId)?->getAttachments() ?? [] as $attachment) {
                $message->addAttachment($attachment);
            }
        }
        foreach (array_values($outgoing->files) as $index => $file) {
            $this->attach($message, $file, $outgoing->fileComments[$index] ?? '');
        }
        $this->addToSent($message, $sender);
        $this->entityManager->flush();

        if ($outgoing->byEmail && !$this->hasPausedEmails($outgoing->recipientId)) {
            $this->notify($outgoing, $message, $senderId);
        }

        return (int) $message->getId();
    }

    /**
     * Sends the same message to all the administrators.
     */
    public function sendToAdministrators(string $subject, string $content, int $senderId): void
    {
        foreach ($this->userRepository->getAdministratorIds() as $administratorId) {
            $this->send(new OutgoingMessage($administratorId, $subject, $content, $senderId));
        }
    }

    /**
     * Sends a simple message with optional attachments and notifications to HR users, without an e-mail.
     *
     * @param bool                $uploadFiles    not used: only the files of $attachmentList are sent
     * @param array<UploadedFile> $attachmentList
     */
    public function sendMessageSimple(
        int $receiverUserId,
        string $subject,
        string $message,
        int $senderId = 0,
        bool $sendCopyToDrhUsers = false,
        bool $uploadFiles = true,
        array $attachmentList = []
    ): ?int {
        $result = $this->sendMessage(
            $receiverUserId,
            $subject,
            $message,
            $attachmentList,
            senderId: $senderId
        );

        if ($sendCopyToDrhUsers) {
            $accessUrl = $this->accessUrlHelper->getCurrent();
            if (null !== $accessUrl) {
                $drhList = $this->userRepository->getHrmListFromUser($receiverUserId, $accessUrl->getId());
                if (!empty($drhList)) {
                    $receiverInfo = $this->userRepository->find($receiverUserId);

                    foreach ($drhList as $drhUser) {
                        $drhMessage = \sprintf(
                            'Copy of message sent to %s',
                            $receiverInfo->getFirstname().' '.$receiverInfo->getLastname()
                        ).' <br />'.$message;

                        $this->sendMessageSimple(
                            $drhUser->getId(),
                            $subject,
                            $drhMessage,
                            $senderId
                        );
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Sends a message with attachments, forwards, and additional settings.
     *
     * The recipient only has an e-mail with $forceTitleWhenSendingEmail. Use send() for the usual notification.
     *
     * @param array<UploadedFile> $attachments
     * @param array<string>       $fileCommentList
     */
    public function sendMessage(
        int $receiverUserId,
        string $subject,
        string $content,
        array $attachments = [],
        array $fileCommentList = [],
        int $groupId = 0,
        int $parentId = 0,
        int $editMessageId = 0,
        int $senderId = 0,
        int $forwardId = 0,
        bool $checkCurrentAudioId = false,
        bool $forceTitleWhenSendingEmail = false,
        ?int $msgType = null
    ): ?int {
        // There is no current user to replace a missing sender here.
        $sender = $this->userRepository->find($senderId);
        $receiver = $this->userRepository->find($receiverUserId);
        if (null === $sender || null === $receiver) {
            return null;
        }

        $id = $this->send(new OutgoingMessage(
            $receiverUserId,
            $subject,
            $content,
            $senderId,
            byEmail: false,
            files: $attachments,
            fileComments: $fileCommentList,
            type: $msgType,
            groupId: $groupId,
            parentId: $parentId,
            editedId: $editMessageId,
            forwardedId: $forwardId
        ));
        $message = 0 === $id ? null : $this->messageRepository->find($id);
        if (null === $message) {
            return null;
        }

        if ($checkCurrentAudioId) {
            $this->attachAudioMessage($message);
        }
        if ($forceTitleWhenSendingEmail) {
            $this->sendEmailNotification($message, $receiver, $subject, $content, $attachments);
        }

        return $id;
    }

    /**
     * Attaches an audio message from the current session to the message.
     */
    private function attachAudioMessage(Message $message): void
    {
        $session = $this->requestStack->getCurrentRequest()?->hasSession() ? $this->requestStack->getSession() : null;
        if (null !== $session && $session->has('current_audio')) {
            $audio = $session->get('current_audio');

            if (!empty($audio['name'])) {
                $attachment = new MessageAttachment();
                $attachment->setFilename($audio['name'])
                    ->setComment('audio_message')
                    ->setMessage($message)
                ;

                $message->addAttachment($attachment);

                $this->entityManager->persist($attachment);
                $this->entityManager->flush();
            }
        }
    }

    /**
     * Sends an email notification to $receiver with given subject/content and optional attachments.
     * - Validates recipient email.
     * - Uses buildFromAddress() to construct a proper FROM (name + address).
     * - Attaches only OK-uploaded files.
     */
    private function sendEmailNotification(
        Message $message,
        User $receiver,
        string $subject,
        string $content,
        array $attachmentList
    ): void {
        // Validate recipient email early
        $toAddress = $receiver->getEmail();
        if (!filter_var($toAddress, FILTER_VALIDATE_EMAIL)) {
            // No valid recipient → nothing to send (could log if needed)
            return;
        }

        try {
            $htmlContent = $this->emailOpenTracking->appendTrackingPixelForMessageRecipient(
                (int) $message->getId(),
                (int) $receiver->getId(),
                $content
            );

            $email = (new Email())
                ->from($this->buildFromAddress())
                ->to(new Address($toAddress, $receiver->getFullName() ?: $receiver->getUsername()))
                ->subject($subject)
                ->text($content)
                ->html($htmlContent)
            ;

            // Attach files if provided in the expected structure
            foreach ($attachmentList as $file) {
                if ($file instanceof UploadedFile && UPLOAD_ERR_OK === $file->getError()) {
                    $email->attachFromPath($file->getRealPath(), $file->getClientOriginalName());
                }
            }

            $this->mailer->send($email);
        } catch (Throwable $e) {
            // Soft-fail: log and continue
            error_log('Failed to send email: '.$e->getMessage());
        }
    }

    /**
     * Builds the FROM address used in outgoing emails.
     * Priority (name): mail.mailer_from_name → platform.site_name → "Chamilo"
     * Priority (email): mail.mailer_from_email → admin.administrator_email → noreply@{host}
     * Host resolution: AccessUrl → RequestStack → 'example.org'.
     */
    private function buildFromAddress(): Address
    {
        // Resolve display name
        $fromName = $this->settingsManager->getSetting('mail.mailer_from_name')
            ?: $this->settingsManager->getSetting('platform.site_name', true)
                ?: 'Chamilo';

        // Resolve email candidates (only existing/valid settings)
        $candidates = [
            $this->settingsManager->getSetting('mail.mailer_from_email'),
            $this->settingsManager->getSetting('admin.administrator_email'),
        ];
        foreach ($candidates as $cand) {
            if ($cand && filter_var($cand, FILTER_VALIDATE_EMAIL)) {
                return new Address($cand, $fromName);
            }
        }

        // Fallback host inference
        $host = null;
        $accessUrl = $this->accessUrlHelper->getCurrent();
        if ($accessUrl && method_exists($accessUrl, 'getUrl')) {
            $host = parse_url((string) $accessUrl->getUrl(), PHP_URL_HOST);
        }
        if (!$host) {
            $req = $this->requestStack->getCurrentRequest();
            $host = $req?->getHost();
        }

        if (!$host || !str_contains($host, '.')) {
            $host = 'example.org';
        }

        // Last-resort fallback
        return new Address('noreply@'.$host, $fromName);
    }

    /**
     * Only the members of a group and the administrators post in it, and a reply stays in the group of its thread.
     */
    private function create(OutgoingMessage $outgoing, User $sender, User $recipient): ?Message
    {
        $parent = 0 === $outgoing->parentId ? null : $this->messageRepository->find($outgoing->parentId);
        if (0 !== $outgoing->groupId
            && (!(new UserGroupModel())->is_group_member($outgoing->groupId, (int) $sender->getId())
                || (null !== $parent && $outgoing->groupId !== (int) $parent->getGroup()?->getId()))
        ) {
            return null;
        }

        $message = (new Message())
            ->setSender($sender)
            ->addReceiverTo($recipient)
            ->setTitle($outgoing->subject)
            ->setContent($outgoing->content)
            ->setGroup(0 === $outgoing->groupId ? null : $this->entityManager->find(Usergroup::class, $outgoing->groupId))
            ->setParent($parent)
        ;
        if (null !== $outgoing->type) {
            $message->setMsgType($outgoing->type);
        }
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        return $message;
    }

    /**
     * Only the posts of the groups can change: by their author, a moderator of the group or an administrator.
     */
    private function edit(OutgoingMessage $outgoing, User $sender): ?Message
    {
        $message = $this->messageRepository->find($outgoing->editedId);
        if (null === $message
            || Message::MESSAGE_TYPE_GROUP !== $message->getMsgType()
            || $outgoing->groupId !== (int) $message->getGroup()?->getId()
        ) {
            return null;
        }
        if ($sender->getId() !== $message->getSender()?->getId()
            && !$this->security->isGranted('ROLE_ADMIN')
            && !$this->usergroupRepository->isGroupModerator($outgoing->groupId, (int) $sender->getId())
        ) {
            return null;
        }

        return $message->setTitle($outgoing->subject)->setContent($outgoing->content);
    }

    /**
     * @param array<UploadedFile> $files
     */
    private function areTooBig(array $files): bool
    {
        $size = array_sum(array_map(static fn (UploadedFile $file): int => (int) $file->getSize(), array_filter(
            $files,
            static fn (UploadedFile $file): bool => UPLOAD_ERR_OK === $file->getError()
        )));

        return $size > (int) $this->settingsManager->getSetting('message.message_max_upload_filesize', true);
    }

    /**
     * The sender and the recipients can download the file. A forbidden one is left out.
     */
    private function attach(Message $message, UploadedFile $file, string $comment): void
    {
        $allowed = $this->uploadFilenamePolicy->filter($file->getClientOriginalName());
        if (UPLOAD_ERR_OK !== $file->getError() || !$allowed['allowed']) {
            return;
        }

        $sender = $message->getSender();
        $attachment = (new MessageAttachment())
            ->setSize((int) $file->getSize())
            ->setPath($allowed['filename'])
            ->setFilename($allowed['filename'])
            ->setComment($comment)
            ->setParent($sender)
            ->setMessage($message)
        ;
        $this->entityManager->persist($attachment);
        $this->attachmentRepository->addFile($attachment, $file);
        $attachment->addUserLink($sender);
        foreach ($message->getReceivers() as $receiver) {
            $attachment->addUserLink($receiver->getReceiver());
        }
    }

    /**
     * The sender has the message too, among those that he sent.
     */
    private function addToSent(Message $message, User $sender): void
    {
        $relation = ['message' => $message, 'receiver' => $sender, 'receiverType' => MessageRelUser::TYPE_SENDER];
        if (null !== $this->entityManager->getRepository(MessageRelUser::class)->findOneBy($relation)) {
            return;
        }

        $this->entityManager->persist(
            (new MessageRelUser())
                ->setMessage($message)
                ->setReceiver($sender)
                ->setReceiverType(MessageRelUser::TYPE_SENDER)
        );
    }

    /**
     * With the PauseTraining plugin, the users can stop the e-mails: always, or between two dates.
     */
    private function hasPausedEmails(int $userId): bool
    {
        $plugin = PauseTraining::create();
        if (!$plugin->isEnabled() || 'true' !== $plugin->get('allow_users_to_edit_pause_formation')) {
            return false;
        }
        if ('1' === $this->getUserValue($userId, 'disable_emails')) {
            return true;
        }

        $start = $this->getUserValue($userId, 'start_pause_date');
        $end = $this->getUserValue($userId, 'end_pause_date');
        if ('1' !== $this->getUserValue($userId, 'pause_formation') || '' === $start || '' === $end) {
            return false;
        }

        return time() > strtotime($start.' UTC') && time() < strtotime($end.' UTC');
    }

    private function getUserValue(int $userId, string $variable): string
    {
        return (string) $this->extraFieldValuesRepository
            ->getValueByVariableAndItem($variable, $userId, ExtraField::USER_FIELD_TYPE)
            ?->getFieldValue()
        ;
    }

    private function notify(OutgoingMessage $outgoing, Message $message, int $senderId): void
    {
        $messageId = (int) $message->getId();
        $baseUrl = $outgoing->baseUrl ?? $this->accessUrlHelper->getCurrentBaseUrl();
        // In an e-mail the links need the domain.
        $content = (string) preg_replace(
            '/(href|src)="(\/[^"]*)"/',
            '$1="'.addcslashes(rtrim($baseUrl, '/'), '\$').'$2"',
            $outgoing->content
        );
        $files = $outgoing->emailFiles ?? array_values(array_map(
            static fn (UploadedFile $file): array => ['path' => $file->getPathname(), 'filename' => $file->getClientOriginalName()],
            array_filter($outgoing->files, static fn (UploadedFile $file): bool => UPLOAD_ERR_OK === $file->getError())
        ));
        $headers = $outgoing->isMassMailing ? ['massMailing' => true] : [];
        $senderInfo = api_get_user_info($senderId);
        $notification = new Notification();

        if (0 !== $outgoing->groupId) {
            $usergroup = new UserGroupModel();
            $group = $usergroup->get($outgoing->groupId);
            $group['topic_id'] = $outgoing->topicId;
            $group['msg_id'] = $messageId;
            $members = $usergroup->get_users_by_group(
                $outgoing->groupId,
                false,
                self::NOTIFIED_RELATION_TYPES,
                0,
                self::MAX_NOTIFIED_MEMBERS
            );
            $notification->saveNotification(
                $messageId,
                Notification::NOTIFICATION_TYPE_GROUP,
                array_diff(array_column($members, 'id'), [$senderId]),
                \sprintf($this->translator->trans('There is a new message in group %s'), $group['title']),
                $content,
                ['group_info' => $group, 'user_info' => $senderInfo],
                $files,
                $outgoing->isSubjectForced,
                $baseUrl,
                $headers
            );

            return;
        }

        $this->emailOpenTracking->prepareForMessageRecipient($messageId, $outgoing->recipientId, $baseUrl);

        try {
            $notification->saveNotification(
                $messageId,
                $outgoing->isDirect ? Notification::NOTIFICATION_TYPE_DIRECT_MESSAGE : Notification::NOTIFICATION_TYPE_MESSAGE,
                [$outgoing->recipientId],
                $outgoing->subject,
                $content,
                $senderInfo,
                $files,
                $outgoing->isSubjectForced,
                $baseUrl,
                $headers
            );
        } finally {
            $this->emailOpenTracking->clearPreparedPixel();
        }
    }
}
