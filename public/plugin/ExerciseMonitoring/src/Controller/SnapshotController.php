<?php

/* For license terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\ExerciseMonitoring\Controller;

use Chamilo\CoreBundle\Security\Authorization\Voter\TrackEExerciseVoter;
use Chamilo\PluginBundle\ExerciseMonitoring\Repository\LogRepository;
use ExerciseMonitoringPlugin;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpFoundation\Request as HttpRequest;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

readonly class SnapshotController
{
    public function __construct(
        private ExerciseMonitoringPlugin $plugin,
        private HttpRequest $request,
        private LogRepository $logRepository,
        private FilesystemOperator $pluginsFilesystem,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {}

    public function __invoke(): HttpResponse
    {
        if (!$this->plugin->isEnabled(true)) {
            throw new AccessDeniedHttpException(HttpResponse::$statusTexts[HttpResponse::HTTP_FORBIDDEN]);
        }

        $filename = $this->request->query->getString('f');

        if (empty($filename)) {
            throw new NotFoundHttpException(HttpResponse::$statusTexts[HttpResponse::HTTP_NOT_FOUND]);
        }

        // Only the snapshots of an attempt are served, never any other file of the plugins storage.
        $log = $this->logRepository->findOneByImageFilename($filename);
        $trackExe = $log?->getExe();

        if (null === $trackExe) {
            throw new NotFoundHttpException(HttpResponse::$statusTexts[HttpResponse::HTTP_NOT_FOUND]);
        }

        if (!$this->authorizationChecker->isGranted(TrackEExerciseVoter::MANAGE, $trackExe)) {
            throw new AccessDeniedHttpException(HttpResponse::$statusTexts[HttpResponse::HTTP_FORBIDDEN]);
        }

        // The stored path, not the requested one: the lookup ignores case and trailing spaces, the storage does not.
        $path = $log->getImageFilename();

        if (!$this->pluginsFilesystem->fileExists($path)) {
            throw new NotFoundHttpException(HttpResponse::$statusTexts[HttpResponse::HTTP_NOT_FOUND]);
        }

        $content = $this->pluginsFilesystem->read($path);
        $mimeType = ExerciseMonitoringPlugin::getSnapshotMimeType($content);

        if (null === $mimeType) {
            throw new NotFoundHttpException(HttpResponse::$statusTexts[HttpResponse::HTTP_NOT_FOUND]);
        }

        return new HttpResponse($content, HttpResponse::HTTP_OK, [
            'Content-Type' => $mimeType,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
