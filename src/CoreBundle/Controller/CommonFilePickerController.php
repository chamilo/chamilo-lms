<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CommonFileHelper;
use Chamilo\CoreBundle\Repository\CommonFileRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const PHP_SESSION_ACTIVE;

/**
 * The common files of the current URL, offered to every logged-in user in the file picker of the
 * editor. Read only: the files are managed from the administration. The files themselves are public;
 * the list is not, so that an anonymous visitor cannot take an inventory of them.
 */
#[IsGranted('ROLE_USER')]
class CommonFilePickerController extends AbstractController
{
    #[Route('/common-files-data', name: 'common_files_picker_data', methods: ['GET'])]
    public function list(
        Request $request,
        CommonFileRepository $repository,
        CommonFileHelper $commonFileHelper,
        AccessUrlHelper $accessUrlHelper,
    ): JsonResponse {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        $url = $accessUrlHelper->getCurrent();
        if (null === $url) {
            return $this->json(['items' => []]);
        }

        $imagesOnly = 'images' === $request->query->get('type');

        $items = [];
        foreach ($repository->findByUrl($url) as $file) {
            $isImage = CommonFileHelper::isImageFileName($file->getFileName());
            if ($imagesOnly && !$isImage) {
                continue;
            }

            $items[] = [
                'id' => $file->getId(),
                'title' => $file->getTitle(),
                'url' => $commonFileHelper->getPublicPath($file),
                'mimeType' => $file->getMimeType(),
                'size' => $file->getSize(),
                'isImage' => $isImage,
            ];
        }

        return $this->json(['items' => $items]);
    }
}
