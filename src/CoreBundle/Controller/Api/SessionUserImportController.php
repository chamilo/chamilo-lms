<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Admin\UserImportFile;
use Chamilo\CoreBundle\Service\Enrollment\SessionUserImporter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The general coach of a session imports its learners from a CSV or XML file, with the setting
 * "session.add_users_by_coach".
 */
#[IsGranted('ROLE_USER')]
final readonly class SessionUserImportController
{
    private const string PATH = '/api/global-reporting/sessions/{id}/user-import';

    public function __construct(
        private UserHelper $userHelper,
        private AccessUrlHelper $accessUrlHelper,
        private SessionRepository $sessionRepository,
        private SettingsManager $settingsManager,
        private SessionUserImporter $importer,
        private TranslatorInterface $translator,
    ) {}

    #[Route(self::PATH, name: 'session_coach_user_import_data', requirements: ['id' => '\d+'], methods: ['GET'], priority: 20)]
    public function data(int $id): JsonResponse
    {
        [, , $session] = $this->scope($id);

        return new JsonResponse(['title' => $session->getTitle()]);
    }

    #[Route(self::PATH, name: 'session_coach_user_import', requirements: ['id' => '\d+'], methods: ['POST'], priority: 20)]
    public function import(int $id, Request $request): JsonResponse
    {
        [$actor, $url, $session] = $this->scope($id);

        $format = $request->request->getString('file_type');
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid() || strtolower($file->getClientOriginalExtension()) !== $format) {
            return $this->error('You must import a file corresponding to the selected format');
        }

        try {
            $rows = UserImportFile::read($file->getPathname(), $format);
        } catch (InvalidArgumentException $exception) {
            return $this->error($exception->getMessage());
        }

        set_time_limit(0);
        $result = $this->importer->import($rows, $session, $url, $actor, $request->request->getBoolean('sendMail'));

        return new JsonResponse($result, [] === $result['errors'] ? 200 : 422);
    }

    /**
     * @return array{User, AccessUrl, Session}
     */
    private function scope(int $id): array
    {
        $user = $this->userHelper->getCurrent();
        $url = $this->accessUrlHelper->getCurrent();
        $session = $this->sessionRepository->find($id);
        if (null === $user || null === $url || null === $session
            || 'true' !== $this->settingsManager->getSetting('session.add_users_by_coach', true)
            || (!$this->userHelper->isPlatformAdmin() && !$session->hasUserAsGeneralCoach($user))
            || !$session->getUrls()->exists(static fn (int $key, $relation): bool => $relation->getUrl() === $url)
        ) {
            throw new AccessDeniedHttpException();
        }

        return [$user, $url, $session];
    }

    private function error(string $message): JsonResponse
    {
        return new JsonResponse(['error' => $this->translator->trans($message)], 422);
    }
}
