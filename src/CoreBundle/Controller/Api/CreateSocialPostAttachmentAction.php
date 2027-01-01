<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\SocialPost;
use Chamilo\CoreBundle\Entity\SocialPostAttachment;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\SocialPostAttachmentRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\SocialPostVoter;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManager;
use Exception;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class CreateSocialPostAttachmentAction extends BaseResourceFileAction
{
    /**
     * @throws Exception
     */
    public function __invoke(Request $request, SocialPostAttachmentRepository $repo, EntityManager $em, Security $security): SocialPostAttachment
    {
        /** @var UploadedFile $uploadedFile */
        $uploadedFile = $request->files->get('file');
        $socialPostId = $request->request->get('messageId');

        if (!$uploadedFile instanceof UploadedFile) {
            throw new Exception('No file uploaded');
        }

        // Security: allowlist of safe MIME types for social post attachments (A03 - XSS prevention).
        // Only images and videos are accepted; everything else (HTML, JS, PDF, etc.) is rejected.
        $actualMimeType = strtolower((string) $uploadedFile->getMimeType());
        $isSafeCategory = str_starts_with($actualMimeType, 'image/') || str_starts_with($actualMimeType, 'video/');

        if (!$isSafeCategory) {
            throw new Exception('File type not allowed');
        }

        $socialPost = $em->getRepository(SocialPost::class)->find($socialPostId);
        if (!$socialPost) {
            throw new Exception('No social post found');
        }

        // Adding an attachment changes the post, so it needs the same right as editing it.
        if (!$security->isGranted(SocialPostVoter::EDIT, $socialPost)) {
            throw new AccessDeniedHttpException();
        }

        /** @var User $currentUser */
        $currentUser = $security->getUser();
        $attachment = new SocialPostAttachment();
        $attachment->setSocialPost($socialPost);
        $attachment->setPath(uniqid('social_post', true));
        $attachment->setFilename($uploadedFile->getClientOriginalName());
        $attachment->setSize($uploadedFile->getSize());
        $attachment->setInsertUserId($currentUser->getId());
        $attachment->setInsertDateTime(new DateTime('now', new DateTimeZone('UTC')));
        $attachment->setParent($currentUser);
        $attachment->addUserLink($currentUser);

        $em->persist($attachment);
        $em->flush();

        $repo->addFile($attachment, $uploadedFile);

        return $attachment;
    }
}
