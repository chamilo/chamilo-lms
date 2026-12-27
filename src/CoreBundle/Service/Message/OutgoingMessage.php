<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Message;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A message to send with MessageHelper.
 */
#[Exclude]
final readonly class OutgoingMessage
{
    /**
     * @param int                                            $senderId        0 for the current user
     * @param bool                                           $isDirect        true to use the subject of the message in the e-mail too, and not "You have a new message from..."
     * @param bool                                           $byEmail         false to leave it only in the inbox
     * @param bool                                           $isMassMailing   true for one of many e-mails: they can have their own transport
     * @param array<UploadedFile>                            $files
     * @param array<string>                                  $fileComments    in the order of the files
     * @param list<array{path: mixed, filename: mixed}>|null $emailFiles      files of the e-mail, null for those of the message
     * @param int|null                                       $type            one of the MESSAGE_TYPE_* of Message, null for the inbox
     * @param int                                            $groupId         social group where it is posted: its members are notified
     * @param int                                            $parentId        message that it answers
     * @param int                                            $editedId        post of the group to change, 0 to create the message
     * @param int                                            $topicId         first post of the conversation of the group
     * @param int                                            $forwardedId     message whose files are sent too
     * @param bool                                           $isSubjectForced like $isDirect, for the posts of a group too
     * @param string|null                                    $baseUrl         of the links of the e-mail, null for the current URL
     */
    public function __construct(
        public int $recipientId,
        public string $subject,
        public string $content,
        public int $senderId = 0,
        public bool $isDirect = false,
        public bool $byEmail = true,
        public bool $isMassMailing = false,
        public array $files = [],
        public array $fileComments = [],
        public ?array $emailFiles = null,
        public ?int $type = null,
        public int $groupId = 0,
        public int $parentId = 0,
        public int $editedId = 0,
        public int $topicId = 0,
        public int $forwardedId = 0,
        public bool $isSubjectForced = false,
        public ?string $baseUrl = null,
    ) {}
}
