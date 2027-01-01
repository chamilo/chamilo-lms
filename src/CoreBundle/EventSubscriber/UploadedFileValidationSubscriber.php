<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Security\Upload\UploadFilenamePolicy;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

final class UploadedFileValidationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly UploadFilenamePolicy $policy
    ) {}

    public static function getSubscribedEvents(): array
    {
        // Run early so every controller/action sees sanitized files.
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 20],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if ($request->files->count() <= 0) {
            return;
        }

        $files = $request->files->all();
        // The Support Bot importer reads JSON in memory and never stores the upload.
        // Its dedicated validation remains responsible for the file contents.
        $supportBotImport = $request->isMethod('POST')
            && '/api/support-bot/admin/trees/import' === $request->getPathInfo();
        // BBB uses a direct legacy script rather than a resolved Symfony route.
        // Only its top-level analytics file is eligible for the in-memory JSON exception.
        $bbbFile = $files['analytics_file'] ?? null;
        $importFile = $files['import_file'] ?? null;
        if ($importFile instanceof UploadedFile && $this->isUserXmlImport($request)) {
            unset($files['import_file']);
            $sanitized = $this->sanitizeRecursive($files);
            $sanitized['import_file'] = $this->sanitizeUploadedFile($importFile, userXmlImport: true);
        } elseif ($importFile instanceof UploadedFile && $this->isUserAnonymizeImport($request)) {
            unset($files['import_file']);
            $sanitized = $this->sanitizeRecursive($files);
            $sanitized['import_file'] = $this->sanitizeUploadedFile($importFile, userTextImport: true);
        } elseif ($bbbFile instanceof UploadedFile && $this->isBbbAnalyticsImport($request)) {
            unset($files['analytics_file']);
            $sanitized = $this->sanitizeRecursive($files, $supportBotImport);
            $sanitized['analytics_file'] = $this->sanitizeUploadedFile($bbbFile, false, true);
        } else {
            $sanitized = $this->sanitizeRecursive($files, $supportBotImport);
        }

        $request->files->replace($sanitized);
    }

    private function isUserXmlImport(Request $request): bool
    {
        if (!$request->isMethod('POST') || 'xml' !== ($request->request->all()['file_type'] ?? null)) {
            return false;
        }

        // These controllers parse temporary XML data without publishing the uploaded file.
        if (1 === preg_match('#^/api/global-reporting/sessions/\d+/user-import$#D', $request->getPathInfo())) {
            return 'session_coach_user_import' === $request->attributes->get('_route');
        }

        return match ($request->getPathInfo()) {
            '/admin/user-import-data' => 'admin_user_import_start' === $request->attributes->get('_route'),
            '/admin/user-update-import-data' => 'admin_user_update_import_start' === $request->attributes->get('_route'),
            default => false,
        };
    }

    private function isUserAnonymizeImport(Request $request): bool
    {
        return $request->isMethod('POST')
            && '/admin/user-anonymize-import-data' === $request->getPathInfo()
            && 'admin_user_anonymize_import_preview' === $request->attributes->get('_route');
    }

    private function isBbbAnalyticsImport(Request $request): bool
    {
        if (!$request->isMethod('POST')
            || '1' !== ($request->query->all()['admin'] ?? null)
            || 'import' !== ($request->request->all()['analytics_action'] ?? null)) {
            return false;
        }

        $path = $request->getPathInfo();
        if ('/plugin/Bbb/analytics.php' !== $path
            && !('/' === $path && str_ends_with($request->getBaseUrl(), '/plugin/Bbb/analytics.php'))) {
            return false;
        }

        // Resolve the actual PHP entry point, not just a client-controlled URL.
        $expected = realpath(\dirname(__DIR__, 3).'/public/plugin/Bbb/analytics.php');
        $script = $request->server->get('SCRIPT_FILENAME');

        return false !== $expected && \is_string($script) && $expected === realpath($script);
    }

    /**
     * @param mixed $value
     *
     * @return mixed
     */
    private function sanitizeRecursive($value, bool $supportBotImport = false)
    {
        if ($value instanceof UploadedFile) {
            return $this->sanitizeUploadedFile($value, $supportBotImport);
        }

        // FileBag may contain null for UPLOAD_ERR_NO_FILE after conversion.
        // We must not re-insert null back into FileBag::replace().
        if (null === $value) {
            return null;
        }

        if (\is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $san = $this->sanitizeRecursive(
                    $v,
                    $supportBotImport && 'file' === $k && $v instanceof UploadedFile
                );

                // Drop nulls entirely, otherwise FileBag->replace() will throw.
                if (null === $san) {
                    continue;
                }

                $out[$k] = $san;
            }

            return $out;
        }

        // Anything else inside Request::files is invalid; drop it.
        return null;
    }

    private function sanitizeUploadedFile(UploadedFile $file, bool $supportBotImport = false, bool $bbbAnalyticsImport = false, bool $userXmlImport = false, bool $userTextImport = false): UploadedFile
    {
        // Keep invalid uploads untouched; controllers usually handle isValid()/getError().
        if (!$file->isValid()) {
            return $file;
        }

        $originalName = (string) $file->getClientOriginalName();

        $decision = $this->policy->filter($originalName);

        // XML user imports may bypass only a missing document whitelist entry.
        // Keep explicit blacklist decisions and reject compound or unsafe filenames.
        if ($userXmlImport) {
            if (1 !== preg_match('/\A[\pL\pN][\pL\pN _-]{0,127}\.xml\z/uiD', $originalName)
                || \in_array($decision['reason'] ?? '', ['Extension in blacklist', 'Extension replaced (blacklist)'], true)) {
                throw new BadRequestHttpException('File upload rejected by extension policy.');
            }

            if (\in_array($decision['reason'] ?? '', ['Extension not in whitelist', 'Extension replaced (whitelist)'], true)) {
                return $file;
            }
        }

        // A username list is parsed as bounded UTF-8 text and is never published.
        // Bypass only a missing whitelist entry for this exact route and field.
        if ($userTextImport) {
            if (1 !== preg_match('/\A[\pL\pN][\pL\pN _-]{0,127}\.txt\z/uiD', $originalName)
                || \in_array($decision['reason'] ?? '', ['Extension in blacklist', 'Extension replaced (blacklist)'], true)) {
                throw new BadRequestHttpException('File upload rejected by extension policy.');
            }
            if (\in_array($decision['reason'] ?? '', ['Extension not in whitelist', 'Extension replaced (whitelist)'], true)) {
                return $file;
            }
        }

        // BBB never stores the temporary file. Still require a simple JSON filename
        // and honor explicit blacklist decisions, including replacement mode.
        if ($bbbAnalyticsImport && (1 !== preg_match('/\A[\pL\pN][\pL\pN _-]{0,127}\.json\z/uiD', $originalName)
            || \in_array($decision['reason'] ?? '', ['Extension in blacklist', 'Extension replaced (blacklist)'], true))) {
            throw new BadRequestHttpException('File upload rejected by extension policy.');
        }

        // Whitelist-only exception for administrator in-memory JSON imports.
        // Explicit blacklist denials and all other routes retain the global policy.
        // Restrict filenames to one .json extension to prevent double-extension tricks.
        if (
            ($supportBotImport || $bbbAnalyticsImport)
            && 1 === preg_match('/\A[\pL\pN][\pL\pN _-]{0,127}\.json\z/uiD', $originalName)
            && \in_array(
                $decision['reason'] ?? '',
                ['Extension not in whitelist', 'Extension replaced (whitelist)'],
                true
            )
        ) {
            return $file;
        }

        if (!($decision['allowed'] ?? false)) {
            throw new BadRequestHttpException('File upload rejected by extension policy.');
        }

        $safeName = (string) ($decision['filename'] ?? $originalName);
        if ($safeName === $originalName) {
            return $file;
        }

        // Preserve "test mode" semantics for synthetic UploadedFile objects.
        $path = $file->getPathname();
        $isRealUpload = @is_uploaded_file($path);
        $test = !$isRealUpload;

        $mimeType = $file->getMimeType();
        $error = $file->getError();

        return new UploadedFile($path, $safeName, $mimeType, $error, $test);
    }
}
