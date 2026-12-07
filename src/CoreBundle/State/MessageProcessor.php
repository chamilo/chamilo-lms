<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\DeleteOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\Message;
use Chamilo\CoreBundle\Entity\MessageAttachment;
use Chamilo\CoreBundle\Entity\MessageRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\ResourceFileHelper;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Service\Message\MessageEmailOpenTrackingService;
use Chamilo\CoreBundle\Service\Message\MessageInboundMailService;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Notification;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * @implements ProcessorInterface<Message, Message|void>
 */
final readonly class MessageProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private ProcessorInterface $removeProcessor,
        private EntityManagerInterface $entityManager,
        private ResourceNodeRepository $resourceNodeRepository,
        private Security $security,
        private ResourceFileHelper $resourceFileHelper,
        private MessageEmailOpenTrackingService $emailOpenTrackingService,
        private MessageInboundMailService $inboundMailService,
    ) {}

    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): ?Message
    {
        if ($operation instanceof DeleteOperationInterface) {
            return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
        }

        // Only a file just uploaded for this message (not bound to any node yet) can be attached;
        // otherwise the file of another resource would move into the attachment.
        foreach ($data->getAttachments() as $attachment) {
            if (null !== $attachment->getResourceFileToAttach()->getResourceNode()) {
                throw new AccessDeniedHttpException();
            }
        }

        /** @var Message $message */
        $message = $this->persistProcessor->process($data, $operation, $uriVariables, $context);

        foreach ($message->getAttachments() as $attachment) {
            $attachment->resourceNode->addResourceFile(
                $attachment->getResourceFileToAttach()
            );

            foreach ($message->getReceivers() as $receiver) {
                $attachment->addUserLink($receiver->getReceiver());
            }
        }

        /** @var User $user */
        $user = $this->security->getUser();
        if (!$user) {
            throw new LogicException('User not found.');
        }

        // Check if the relationship already exists
        $messageRelUserRepository = $this->entityManager->getRepository(MessageRelUser::class);
        $existingRelation = $messageRelUserRepository->findOneBy([
            'message' => $message,
            'receiver' => $user,
            'receiverType' => MessageRelUser::TYPE_SENDER,
        ]);

        if (!$existingRelation) {
            $messageRelUser = new MessageRelUser();
            $messageRelUser->setMessage($message);
            $messageRelUser->setReceiver($user);
            $messageRelUser->setReceiverType(MessageRelUser::TYPE_SENDER);
            $this->entityManager->persist($messageRelUser);
        }

        if (Message::MESSAGE_TYPE_INBOX === $message->getMsgType()) {
            $this->saveNotificationForInboxMessage($message);
        }

        $this->entityManager->flush();

        return $message;
    }

    private function saveNotificationForInboxMessage(Message $message): void
    {
        $sender_info = api_get_user_info(
            $message->getSender()->getId()
        );

        $attachmentList = [];

        /** @var MessageAttachment $messageAttachment */
        foreach ($message->getAttachments() as $messageAttachment) {
            $resourceNode = $messageAttachment->getResourceNode();
            $resourceFile = $this->resourceFileHelper->resolveResourceFileByAccessUrl($resourceNode);

            if (!$resourceFile) {
                continue;
            }

            $stream = $this->resourceNodeRepository->getResourceNodeFileStream($resourceNode, $resourceFile);

            $attachmentList[] = [
                'stream' => $stream,
                'filename' => $messageAttachment->getFilename(),
            ];
        }

        foreach ($message->getReceivers() as $messageRelUser) {
            if (!\in_array(
                $messageRelUser->getReceiverType(),
                [MessageRelUser::TYPE_TO, MessageRelUser::TYPE_CC],
                true
            )) {
                continue;
            }

            $receiverId = (int) $messageRelUser->getReceiver()->getId();
            $this->emailOpenTrackingService->prepareForMessageRecipient(
                (int) $message->getId(),
                $receiverId
            );
            $inboundHeaders = $this->inboundMailService->prepareForMessageRecipient(
                (int) $message->getId(),
                $receiverId
            );

            try {
                (new Notification())->saveNotification(
                    $message->getId(),
                    Notification::NOTIFICATION_TYPE_MESSAGE,
                    [$receiverId],
                    $message->getTitle(),
                    $message->getContent(),
                    $sender_info,
                    $attachmentList,
                    false,
                    null,
                    $inboundHeaders,
                );
            } finally {
                $this->inboundMailService->clearPreparedReply();
                $this->emailOpenTrackingService->clearPreparedPixel();
            }
        }
    }
}
