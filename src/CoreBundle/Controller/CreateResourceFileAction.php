<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

use const UPLOAD_ERR_FORM_SIZE;
use const UPLOAD_ERR_INI_SIZE;

class CreateResourceFileAction
{
    private const int BYTES_PER_TOKEN = 1048576;

    public function __construct(
        private readonly UserHelper $userHelper,
        private readonly Security $security,
        private readonly SettingsManager $settingsManager,
        private readonly RateLimiterFactoryInterface $resourceFileUploadLimiter,
    ) {}

    public function __invoke(Request $request, EntityManagerInterface $em): ResourceFile
    {
        $uploadedFile = $request->files->get('file');
        if (!$uploadedFile) {
            throw new BadRequestHttpException('"file" is required');
        }

        // PHP itself refused the file: there is nothing to read.
        if (!$uploadedFile->isValid()) {
            $tooLarge = \in_array($uploadedFile->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);

            throw $tooLarge ? new HttpException(413, 'The file is too large.') : new BadRequestHttpException('The file could not be uploaded.');
        }

        $this->checkUploadLimits($uploadedFile);

        $resourceFile = new ResourceFile();
        $resourceFile->setTitle($uploadedFile->getFilename());
        $resourceFile->setFile($uploadedFile);

        if ($request->request->has('language')) {
            $resourceFile->setLanguage($this->findLanguageFromRequest($request, $em));
        }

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

    private function findLanguageFromRequest(Request $request, EntityManagerInterface $em): ?Language
    {
        $languageCode = trim((string) $request->request->get('language', ''));
        if ('' === $languageCode) {
            return null;
        }

        if (preg_match('#/api/languages/(\d+)#', $languageCode, $matches)) {
            $language = $em->getRepository(Language::class)->find((int) $matches[1]);

            if ($language instanceof Language) {
                return $language;
            }

            throw new BadRequestHttpException('Invalid resource language.');
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{1,8}$/', $languageCode)) {
            throw new BadRequestHttpException('Invalid resource language.');
        }

        $language = $em->getRepository(Language::class)->findOneBy([
            'isocode' => $languageCode,
            'available' => true,
        ]);

        if ($language instanceof Language) {
            return $language;
        }

        throw new BadRequestHttpException('Invalid resource language.');
    }
}
