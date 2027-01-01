<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

class CreateResourceFileAction
{
    private const BYTES_PER_TOKEN = 1048576;

    public function __construct(
        private readonly UserHelper $userHelper,
        private readonly Security $security,
        private readonly SettingsManager $settingsManager,
        private readonly RateLimiterFactory $resourceFileUploadLimiter,
    ) {}

    public function __invoke(Request $request): ResourceFile
    {
        $uploadedFile = $request->files->get('file');
        if (!$uploadedFile) {
            throw new BadRequestHttpException('"file" is required');
        }

        $this->checkUploadLimits($uploadedFile);

        $resourceFile = new ResourceFile();
        $resourceFile->setTitle($uploadedFile->getFilename());
        $resourceFile->setFile($uploadedFile);

        return $resourceFile;
    }

    /**
     * The file is not attached to anything yet, so it escapes every course and user quota.
     */
    private function checkUploadLimits(UploadedFile $uploadedFile): void
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $size = (int) $uploadedFile->getSize();
        $maxSize = (int) $this->settingsManager->getSetting('message.message_max_upload_filesize');
        if ($maxSize > 0 && $size > $maxSize) {
            throw new HttpException(413, 'The file is too large.');
        }

        $tokens = max(1, (int) ceil($size / self::BYTES_PER_TOKEN));
        $limiter = $this->resourceFileUploadLimiter->create((string) $this->userHelper->getCurrent()?->getId());
        if (!$limiter->consume($tokens)->isAccepted()) {
            throw new TooManyRequestsHttpException(null, 'Too many files uploaded. Try again later.');
        }
    }
}
