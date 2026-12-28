<?php
/**
 * (c) Copyright Ascensio System SIA 2025.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 */

require_once __DIR__.'/../../main/inc/global.inc.php';

use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Security\Upload\AntivirusGuard;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use ChamiloSession as Session;

const ONLYOFFICE_CALLBACK_LOG_ENABLED = false;

$plugin = OnlyofficePlugin::create();

if (empty($_GET['hash'])) {
    sendNoCacheHeaders();
    @header('Content-Type: application/json');

    exit(json_encode([
        'status' => 'error',
        'error' => 'Missing hash',
    ]));
}

@header('X-Robots-Tag: noindex');
@header('X-Content-Type-Options: nosniff');

$appSettings = new OnlyofficeAppsettings($plugin);
$jwtManager = new OnlyofficeJwtManager($appSettings);

$hash = (string) $_GET['hash'];
$signingKey = $jwtManager->getSigningKey();

[$hashData, $error] = $jwtManager->readHash($hash, $signingKey);

if (null === $hashData) {
    sendNoCacheHeaders();
    @header('Content-Type: application/json');
    onlyofficeLog('ERROR', 'Invalid hash', ['error' => $error]);

    exit(json_encode([
        'status' => 'error',
        'error' => $error,
    ]));
}

$type = (string) getHashValue($hashData, 'type', '');
$courseId = (int) getHashValue($hashData, 'courseId', 0);
$userId = (int) getHashValue($hashData, 'userId', 0);
$docId = (int) getHashValue($hashData, 'docId', 0);
$resourceNodeId = (int) getHashValue($hashData, 'resourceNodeId', 0);
$groupId = (int) getHashValue($hashData, 'groupId', 0);
$sessionId = (int) getHashValue($hashData, 'sessionId', 0);
$isExercisePreview = 1 === (int) getHashValue($hashData, 'exercisePreview', 0);
$isReadOnly = 1 === (int) getHashValue($hashData, 'readOnly', 0);

// Only the signed value is trusted: a query parameter would let the caller
// replace the document the hash was issued for.
$docPath = (string) getHashValue($hashData, 'docPath', '');
$canEdit = (bool) getHashValue($hashData, 'canEdit', false);

$courseInfo = [];
$courseCode = '';

if ($courseId > 0) {
    $courseInfo = api_get_course_info_by_id($courseId);
    $courseCode = is_array($courseInfo) ? ($courseInfo['code'] ?? '') : '';
}

if ('' !== $docPath) {
    // A raw path may only address a file of the ONLYOFFICE directory of the course.
    $docPath = (string) OnlyofficeTools::getSafeExercisePath($docPath, is_array($courseInfo) ? $courseInfo : []);
    if ('' === $docPath) {
        onlyofficeCallbackDeny('Document path not allowed');
    }
}

onlyofficeLog('DEBUG', 'Callback entry', [
    'type' => $type,
    'courseId' => $courseId,
    'courseCode' => $courseCode,
    'userId' => $userId,
    'docId' => $docId,
    'resourceNodeId' => $resourceNodeId,
    'groupId' => $groupId,
    'sessionId' => $sessionId,
    'exercisePreview' => $isExercisePreview,
    'readOnly' => $isReadOnly,
    'docPath' => $docPath,
]);

if ($userId <= 0) {
    sendNoCacheHeaders();
    @header('Content-Type: application/json');

    exit(json_encode([
        'status' => 'error',
        'error' => 'User not found',
    ]));
}

$userInfo = api_get_user_info($userId);

if (empty($userInfo)) {
    sendNoCacheHeaders();
    @header('Content-Type: application/json');

    exit(json_encode([
        'status' => 'error',
        'error' => 'User not found',
    ]));
}

$identityCameFromHash = false;

if (api_is_anonymous()) {
    $loggedUser = [
        'user_id' => $userInfo['id'],
        'status' => $userInfo['status'],
        'uidReset' => true,
    ];

    Session::write('_user', $loggedUser);
    Login::init_user($loggedUser['user_id'], true);
    $identityCameFromHash = true;
} elseif ($userId !== (int) api_get_user_id()) {
    // A hash is bound to the user it was issued to: it cannot be replayed from another account.
    onlyofficeCallbackDeny('403 Access denied');
}

if ('' !== $docPath && !OnlyofficeTools::isAllowedToUseExercisePath($docPath, $userId)) {
    onlyofficeCallbackDeny('403 Access denied');
}

if (PHP_SESSION_ACTIVE === session_status()) {
    if ($identityCameFromHash) {
        // The hash names the user, and the document server is not a browser:
        // keep that identity in memory for this request only, so the caller
        // never receives a session it could reuse.
        session_abort();
    } else {
        session_write_close();
    }
}

switch ($type) {
    case 'track':
        sendNoCacheHeaders();
        @header('Content-Type: application/json');
        exit(json_encode(track()));

    case 'download':
        download();
        exit;

    case 'empty':
        emptyFile();
        exit;

    default:
        sendNoCacheHeaders();
        @header('Content-Type: application/json');

        exit(json_encode([
            'status' => 'error',
            'error' => '404 Method not found',
        ]));
}

/**
 * Answer with an error and stop.
 */
function onlyofficeCallbackDeny(string $error): void
{
    sendNoCacheHeaders();
    @header('Content-Type: application/json');
    onlyofficeLog('ERROR', $error);

    exit(json_encode([
        'status' => 'error',
        'error' => $error,
    ]));
}

/**
 * Handle request from the document server with the document status information.
 */
function track(): array
{
    global $appSettings;
    global $jwtManager;
    global $courseCode;
    global $docId;
    global $resourceNodeId;
    global $docPath;
    global $sessionId;
    global $isExercisePreview;
    global $isReadOnly;
    global $courseId;
    global $canEdit;

    if ($isExercisePreview || $isReadOnly) {
        onlyofficeLog('INFO', 'Ignored write callback for read-only OnlyOffice editor', [
            'resourceNodeId' => $resourceNodeId,
            'exercisePreview' => $isExercisePreview,
            'readOnly' => $isReadOnly,
        ]);

        return ['error' => 0];
    }

    if (!$canEdit) {
        onlyofficeLog('ERROR', 'Hash was not issued for editing');

        return ['error' => 1];
    }

    // The hash's own canEdit claim only reflects the attempt's state when editor.php issued it -
    // it may since have been graded, reach its own time limit, or have its session turn read
    // only, before this save request arrives. Re-resolved from resourceNodeId against the
    // database here, never from a hash claim: a claim can be omitted to skip the check, a
    // database lookup cannot. Returns null (no check applies) for a resourceNodeId that is not a
    // student attempt file at all (a regular document, or a question's own template file).
    $ownedAttempt = OnlyofficeTools::findAttemptOwningResourceNode($resourceNodeId);
    if (null !== $ownedAttempt
        && !OnlyofficeTools::exerciseAttemptIsStillEditable(
            (int) $ownedAttempt->getTrackEExercise()->getExeId(),
            (int) $ownedAttempt->getQuestionId()
        )
    ) {
        onlyofficeLog('ERROR', 'Exercise attempt is no longer editable', [
            'resourceNodeId' => $resourceNodeId,
        ]);

        return ['error' => 1];
    }

    $bodyStream = file_get_contents('php://input');
    if (false === $bodyStream || '' === $bodyStream) {
        onlyofficeLog('ERROR', 'Empty callback body');

        return ['error' => 1];
    }

    $data = json_decode($bodyStream, true);
    if (!is_array($data)) {
        onlyofficeLog('ERROR', 'Invalid callback JSON');

        return ['error' => 1];
    }

    $status = (int) ($data['status'] ?? 0);

    if (\in_array($status, [1, 4], true)) {
        onlyofficeLog('INFO', 'Ignored callback status', ['status' => $status]);

        return ['error' => 0];
    }

    $payload = validateDocumentServerToken($data, $jwtManager, $appSettings);
    if (is_array($payload) && isset($payload['__error'])) {
        onlyofficeLog('ERROR', 'Token validation failed', ['error' => $payload['__error']]);

        return ['error' => 1];
    }

    if (\in_array($status, [3, 7], true)) {
        onlyofficeLog('WARNING', 'Document server reported save error', ['status' => $status]);

        return ['error' => 0];
    }

    if (!\in_array($status, [2, 6], true)) {
        onlyofficeLog('INFO', 'Ignored callback status', ['status' => $status]);

        return ['error' => 0];
    }

    $resolved = resolveDocumentSource($docId, $resourceNodeId, $courseCode, $sessionId, $docPath, $courseId);
    if (null !== $resolved && !empty($resolved['filePath']) && !OnlyofficeTools::isSupportedFormat((string) $resolved['filePath'])) {
        onlyofficeLog('ERROR', 'Unsupported format for save', ['docPath' => $docPath]);

        return ['error' => 1];
    }

    if (null === $resolved) {
        onlyofficeLog('ERROR', 'File not found for save', [
            'docId' => $docId,
            'docPath' => $docPath,
            'courseCode' => $courseCode,
            'sessionId' => $sessionId,
        ]);

        return ['error' => 1];
    }

    $downloadUrl = extractCallbackDownloadUrl($data, $payload);
    if ('' === $downloadUrl) {
        onlyofficeLog('ERROR', 'Missing callback download URL');

        return ['error' => 1];
    }

    $newContent = fetchRemoteBinary($downloadUrl);
    if (null === $newContent) {
        onlyofficeLog('ERROR', 'Failed to fetch updated document', [
            'downloadUrl' => $downloadUrl,
        ]);

        return ['error' => 1];
    }

    $writeResult = writeResolvedDocumentContent($resolved, $newContent);
    if (false === $writeResult) {
        onlyofficeLog('ERROR', 'Failed to write updated document', [
            'docId' => $docId,
            'documentKey' => $resolved['documentKey'] ?? '',
            'filePath' => $resolved['filePath'] ?? '',
            'storagePath' => $resolved['storagePath'] ?? '',
        ]);

        return ['error' => 1];
    }

    if (2 === $status) {
        // Status 2 closes the edited version. Advancing the C2 metadata here
        // makes the next editor opening use a new document key. Status 6 is a
        // force-save while the same editing session is still active, so its
        // key must remain stable until the final status 2 callback.
        syncResolvedDocumentMetadata($resolved, strlen($newContent));
    }

    onlyofficeLog('SUCCESS', 'File saved', [
        'docId' => $docId,
        'documentKey' => $resolved['documentKey'] ?? '',
        'filePath' => $resolved['filePath'] ?? '',
        'storagePath' => $resolved['storagePath'] ?? '',
        'size' => strlen($newContent),
        'sha1' => sha1($newContent),
    ]);

    return ['error' => 0];
}

/**
 * Download the file for ONLYOFFICE.
 */
function download(): void
{
    global $courseCode;
    global $docId;
    global $resourceNodeId;
    global $docPath;
    global $sessionId;
    global $courseId;

    $resolved = resolveDocumentSource($docId, $resourceNodeId, $courseCode, $sessionId, $docPath, $courseId);

    if (null === $resolved) {
        sendNoCacheHeaders();
        @header('Content-Type: application/json');
        onlyofficeLog('ERROR', 'Download file not found', [
            'docId' => $docId,
            'docPath' => $docPath,
            'courseCode' => $courseCode,
            'sessionId' => $sessionId,
        ]);

        echo json_encode([
            'status' => 'error',
            'error' => 'File not found',
        ]);

        return;
    }

    $title = (string) ($resolved['title'] ?? 'document');
    $safeFilename = buildSafeDownloadFilename($title);
    $mimeType = (string) ($resolved['mimeType'] ?? getMimeTypeFromFilename($title));
    $size = (int) ($resolved['size'] ?? 0);

    sendNoCacheHeaders();
    @header('Content-Type: '.$mimeType);
    @header('Content-Disposition: inline; filename="'.$safeFilename.'"');
    @header('Content-Transfer-Encoding: binary');

    if ($size > 0) {
        @header('Content-Length: '.(string) $size);
    }

    onlyofficeLog('DEBUG', 'Download source resolved', [
        'docId' => $docId,
        'title' => $title,
        'mimeType' => $mimeType,
        'size' => $size,
        'storagePath' => $resolved['storagePath'] ?? '',
        'filePath' => $resolved['filePath'] ?? '',
    ]);

    if (!empty($resolved['stream']) && \is_resource($resolved['stream'])) {
        fpassthru($resolved['stream']);
        fclose($resolved['stream']);

        return;
    }

    if (!empty($resolved['filePath']) && file_exists($resolved['filePath'])) {
        readfile($resolved['filePath']);

        return;
    }

    sendNoCacheHeaders();
    @header('Content-Type: application/json');
    onlyofficeLog('ERROR', 'Download source resolved but unreadable', [
        'docId' => $docId,
    ]);

    echo json_encode([
        'status' => 'error',
        'error' => 'File not found',
    ]);
}

/**
 * Download an empty file template.
 */
function emptyFile(): void
{
    $template = TemplateManager::getEmptyTemplate('docx');

    if (!$template) {
        sendNoCacheHeaders();
        @header('Content-Type: application/json');

        echo json_encode([
            'status' => 'error',
            'error' => 'File not found',
        ]);

        return;
    }

    sendNoCacheHeaders();
    @header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    @header('Content-Disposition: inline; filename="docx.docx"');

    readfile($template);
}

/**
 * Resolve a course-relative document path to an existing file inside the course
 * directory. Returns null when the file is missing or the path escapes that root.
 */
function resolveContainedCoursePath(string $docPath): ?string
{
    // SYS_COURSE_PATH is not declared by the 2.x core, so treat it as unresolvable
    // rather than raising an undefined-constant error.
    if (!\defined('SYS_COURSE_PATH')) {
        return null;
    }

    $root = realpath(api_get_path(SYS_COURSE_PATH));

    if (false === $root) {
        return null;
    }

    $root = rtrim($root, '/').'/';
    $realPath = realpath($root.ltrim(str_replace('\\', '/', $docPath), '/'));

    if (false === $realPath || !str_starts_with($realPath, $root)) {
        return null;
    }

    return $realPath;
}

/**
 * Resolve a document source in C2 first, then legacy.
 */
function resolveDocumentSource(int $docId, int $resourceNodeId, string $courseCode, int $sessionId, string $docPath, int $courseId = 0): ?array
{
    if ('' !== $docPath) {
        $filePath = resolveContainedCoursePath($docPath);

        if (null !== $filePath) {
            onlyofficeLog('DEBUG', 'Resolved direct docPath', [
                'docPath' => $docPath,
                'filePath' => $filePath,
            ]);

            return [
                'filePath' => $filePath,
                'stream' => null,
                'storagePath' => '',
                'title' => basename($filePath),
                'documentKey' => basename($docPath),
                'resourceFileId' => 0,
                'resourceNodeId' => 0,
                'entityManager' => null,
                'resourceNodeRepository' => null,
                'size' => (int) filesize($filePath),
                'mimeType' => @mime_content_type($filePath) ?: getMimeTypeFromFilename($filePath),
            ];
        }

        onlyofficeLog('WARNING', 'Direct docPath not found inside the course directory', [
            'docPath' => $docPath,
        ]);
    }

    if ($resourceNodeId > 0) {
        if (!resourceNodeBelongsToSignedContext($resourceNodeId, $courseId, $sessionId)) {
            onlyofficeLog('WARNING', 'ResourceNode does not belong to the signed course', [
                'resourceNodeId' => $resourceNodeId,
                'courseId' => $courseId,
                'sessionId' => $sessionId,
            ]);

            return null;
        }

        $resolved = resolveResourceNodeSourceFromC2($resourceNodeId);
        if (null !== $resolved) {
            return $resolved;
        }
    }

    if ($docId > 0) {
        $resolved = resolveDocumentSourceFromC2($docId, $courseId);
        if (null !== $resolved) {
            return $resolved;
        }

        if ('' !== $courseCode) {
            $legacyDocInfo = DocumentManager::get_document_data_by_id($docId, $courseCode, false, $sessionId);

            if ($legacyDocInfo && !empty($legacyDocInfo['absolute_path']) && file_exists($legacyDocInfo['absolute_path'])) {
                $filePath = (string) $legacyDocInfo['absolute_path'];
                $title = (string) ($legacyDocInfo['title'] ?? basename($filePath));

                onlyofficeLog('DEBUG', 'Resolved legacy document', [
                    'docId' => $docId,
                    'filePath' => $filePath,
                    'title' => $title,
                ]);

                return [
                    'filePath' => $filePath,
                    'stream' => null,
                    'storagePath' => '',
                    'title' => $title,
                    'documentKey' => (string) $docId,
                    'resourceFileId' => 0,
                    'resourceNodeId' => 0,
                    'entityManager' => null,
                    'resourceNodeRepository' => null,
                    'size' => (int) filesize($filePath),
                    'mimeType' => @mime_content_type($filePath) ?: getMimeTypeFromFilename($title),
                ];
            }
        }
    }

    onlyofficeLog('ERROR', 'resolveDocumentSource failed', [
        'docId' => $docId,
        'resourceNodeId' => $resourceNodeId,
        'docPath' => $docPath,
        'courseCode' => $courseCode,
        'sessionId' => $sessionId,
    ]);

    return null;
}

/**
 * Resolve C2 document using CDocument -> ResourceNode -> ResourceFile.
 */
function resolveDocumentSourceFromC2(int $docId, int $courseId = 0): ?array
{
    $entityManager = getEntityManager();
    if (null === $entityManager) {
        onlyofficeLog('ERROR', 'Entity manager could not be resolved');

        return null;
    }

    /** @var CDocument|null $document */
    $document = $entityManager->getRepository(CDocument::class)->find($docId);
    if (!$document instanceof CDocument) {
        onlyofficeLog('ERROR', 'CDocument not found', [
            'docId' => $docId,
        ]);

        return null;
    }

    $resourceNode = $document->getResourceNode();
    if (null === $resourceNode) {
        onlyofficeLog('ERROR', 'ResourceNode missing for document', [
            'docId' => $docId,
        ]);

        return null;
    }

    // The hash was issued for a course: the document has to be published in it.
    $inCourse = false;
    foreach ($resourceNode->getResourceLinks() as $link) {
        $linkCourse = $link->getCourse();
        if (null !== $linkCourse && (int) $linkCourse->getId() === $courseId) {
            $inCourse = true;

            break;
        }
    }

    if (!$inCourse) {
        onlyofficeLog('ERROR', 'Document does not belong to the course of the hash', [
            'docId' => $docId,
            'courseId' => $courseId,
        ]);

        return null;
    }

    $resourceFile = $resourceNode->getFirstResourceFile();
    if (!$resourceFile instanceof ResourceFile) {
        onlyofficeLog('ERROR', 'ResourceFile missing for document', [
            'docId' => $docId,
            'resourceNodeId' => (int) $resourceNode->getId(),
        ]);

        return null;
    }

    $resourceNodeRepository = getResourceNodeRepository();
    if (null === $resourceNodeRepository) {
        onlyofficeLog('ERROR', 'ResourceNodeRepository could not be resolved');

        return null;
    }

    $storagePath = '';
    try {
        $storagePath = (string) $resourceNodeRepository->getFilename($resourceFile);
    } catch (\Throwable $e) {
        onlyofficeLog('WARNING', 'Failed to resolve storage filename', [
            'message' => $e->getMessage(),
        ]);
    }

    try {
        $stream = $resourceNodeRepository->getResourceNodeFileStream($resourceNode, $resourceFile);
    } catch (\Throwable $e) {
        onlyofficeLog('ERROR', 'Failed to open resource stream', [
            'message' => $e->getMessage(),
        ]);

        return null;
    }

    if (!\is_resource($stream)) {
        onlyofficeLog('ERROR', 'Resource stream is not available', [
            'docId' => $docId,
            'resourceNodeId' => (int) $resourceNode->getId(),
            'resourceFileId' => (int) $resourceFile->getId(),
            'storagePath' => $storagePath,
            'originalName' => (string) $resourceFile->getOriginalName(),
            'title' => (string) $resourceFile->getTitle(),
        ]);

        return null;
    }

    $title = (string) ($resourceFile->getOriginalName() ?: $document->getTitle() ?: $resourceNode->getTitle());
    $size = (int) ($resourceFile->getSize() ?? 0);
    $mimeType = (string) ($resourceFile->getMimeType() ?: getMimeTypeFromFilename($title));

    onlyofficeLog('DEBUG', 'Resolved C2 resource file', [
        'docId' => $docId,
        'resourceNodeId' => (int) $resourceNode->getId(),
        'resourceFileId' => (int) $resourceFile->getId(),
        'storagePath' => $storagePath,
        'title' => $title,
        'size' => $size,
        'mimeType' => $mimeType,
    ]);

    return [
        'filePath' => null,
        'stream' => $stream,
        'storagePath' => $storagePath,
        'title' => $title,
        'documentKey' => (string) $docId,
        'resourceFileId' => (int) $resourceFile->getId(),
        'resourceNodeId' => (int) $resourceNode->getId(),
        'entityManager' => $entityManager,
        'resourceNodeRepository' => $resourceNodeRepository,
        'size' => $size,
        'mimeType' => $mimeType,
    ];
}

/**
 * The signature proves who issued the hash, not that the node belongs to the signed course.
 * A node is accepted only as an attempt file of an attempt in that course (and session),
 * or as the node of a question of a quiz linked to that course.
 */
function resourceNodeBelongsToSignedContext(int $resourceNodeId, int $courseId, int $sessionId): bool
{
    if ($resourceNodeId <= 0 || $courseId <= 0) {
        return false;
    }

    $entityManager = getEntityManager();
    if (null === $entityManager) {
        return false;
    }

    try {
        $queryBuilder = $entityManager->createQueryBuilder()
            ->select('saved.id')
            ->from(TrackEAttempt::class, 'saved')
            ->innerJoin('saved.trackExercise', 'exerciseAttempt')
            ->innerJoin('saved.attemptFiles', 'attemptFile')
            ->andWhere('IDENTITY(attemptFile.resourceNode) = :resourceNodeId')
            ->andWhere('IDENTITY(exerciseAttempt.course) = :courseId')
            ->setParameter('resourceNodeId', $resourceNodeId)
            ->setParameter('courseId', $courseId)
            ->setMaxResults(1)
        ;

        if ($sessionId > 0) {
            $queryBuilder
                ->andWhere('IDENTITY(exerciseAttempt.session) = :sessionId')
                ->setParameter('sessionId', $sessionId)
            ;
        } else {
            $queryBuilder->andWhere('exerciseAttempt.session IS NULL');
        }

        if (null !== $queryBuilder->getQuery()->getOneOrNullResult()) {
            return true;
        }

        $question = $entityManager->getRepository(CQuizQuestion::class)->findOneBy(['resourceNode' => $resourceNodeId]);
        if (!$question instanceof CQuizQuestion) {
            return false;
        }

        foreach ($question->getRelQuizzes() as $relation) {
            $quizNode = $relation->getQuiz()?->getResourceNode();
            if (!$quizNode instanceof ResourceNode) {
                continue;
            }

            foreach ($quizNode->getResourceLinks() as $link) {
                $linkedCourse = $link->getCourse();
                if (null !== $linkedCourse && (int) $linkedCourse->getId() === $courseId) {
                    return true;
                }
            }
        }
    } catch (\Throwable $exception) {
        onlyofficeLog('ERROR', 'Failed to validate the resource node course', [
            'message' => $exception->getMessage(),
            'resourceNodeId' => $resourceNodeId,
        ]);
    }

    return false;
}

/**
 * Resolve a C2 ResourceNode directly. Used for exercise AttemptFile documents.
 */
function resolveResourceNodeSourceFromC2(int $resourceNodeId): ?array
{
    $entityManager = getEntityManager();
    if (null === $entityManager) {
        onlyofficeLog('ERROR', 'Entity manager could not be resolved');

        return null;
    }

    /** @var ResourceNode|null $resourceNode */
    $resourceNode = $entityManager->getRepository(ResourceNode::class)->find($resourceNodeId);
    if (!$resourceNode instanceof ResourceNode) {
        onlyofficeLog('ERROR', 'ResourceNode not found', [
            'resourceNodeId' => $resourceNodeId,
        ]);

        return null;
    }

    $resourceFile = $resourceNode->getFirstResourceFile();
    if (!$resourceFile instanceof ResourceFile) {
        onlyofficeLog('ERROR', 'ResourceFile missing for ResourceNode', [
            'resourceNodeId' => $resourceNodeId,
        ]);

        return null;
    }

    $resourceNodeRepository = getResourceNodeRepository();
    if (null === $resourceNodeRepository) {
        onlyofficeLog('ERROR', 'ResourceNodeRepository could not be resolved');

        return null;
    }

    $storagePath = '';
    try {
        $storagePath = (string) $resourceNodeRepository->getFilename($resourceFile);
    } catch (\Throwable $e) {
        onlyofficeLog('WARNING', 'Failed to resolve storage filename', [
            'message' => $e->getMessage(),
        ]);
    }

    try {
        $stream = $resourceNodeRepository->getResourceNodeFileStream($resourceNode, $resourceFile);
    } catch (\Throwable $e) {
        onlyofficeLog('ERROR', 'Failed to open resource stream', [
            'message' => $e->getMessage(),
            'resourceNodeId' => $resourceNodeId,
        ]);

        return null;
    }

    if (!\is_resource($stream)) {
        onlyofficeLog('ERROR', 'Resource stream is not available', [
            'resourceNodeId' => $resourceNodeId,
            'resourceFileId' => (int) $resourceFile->getId(),
            'storagePath' => $storagePath,
        ]);

        return null;
    }

    $title = (string) ($resourceFile->getOriginalName() ?: $resourceFile->getTitle() ?: $resourceNode->getTitle());
    $size = (int) ($resourceFile->getSize() ?? 0);
    $mimeType = (string) ($resourceFile->getMimeType() ?: getMimeTypeFromFilename($title));

    return [
        'filePath' => null,
        'stream' => $stream,
        'storagePath' => $storagePath,
        'title' => $title,
        'documentKey' => 'rn'.$resourceNodeId,
        'resourceFileId' => (int) $resourceFile->getId(),
        'resourceNodeId' => (int) $resourceNode->getId(),
        'entityManager' => $entityManager,
        'resourceNodeRepository' => $resourceNodeRepository,
        'size' => $size,
        'mimeType' => $mimeType,
    ];
}

/**
 * Write content back to the resolved storage.
 */
function writeResolvedDocumentContent(array $resolved, string $content): bool
{
    try {
        Container::$container->get(AntivirusGuard::class)
            ->assertContent($content, (string) ($resolved['title'] ?? 'document'), 'onlyoffice');
    } catch (HttpException) {
        return false;
    }

    if (!empty($resolved['filePath'])) {
        $filePath = (string) $resolved['filePath'];

        if (false === @file_put_contents($filePath, $content, LOCK_EX)) {
            return false;
        }

        clearstatcache(true, $filePath);

        return true;
    }

    $resourceNodeRepository = $resolved['resourceNodeRepository'] ?? null;
    $storagePath = (string) ($resolved['storagePath'] ?? '');

    if ($resourceNodeRepository instanceof ResourceNodeRepository && '' !== $storagePath) {
        try {
            $filesystem = $resourceNodeRepository->getFileSystem();

            try {
                if ($filesystem->fileExists($storagePath)) {
                    $filesystem->delete($storagePath);
                }
            } catch (\Throwable $e) {
                onlyofficeLog('WARNING', 'Flysystem delete before write failed', [
                    'storagePath' => $storagePath,
                    'message' => $e->getMessage(),
                ]);
            }

            $filesystem->write($storagePath, $content);

            onlyofficeLog('DEBUG', 'Content written through Flysystem', [
                'storagePath' => $storagePath,
                'size' => strlen($content),
                'sha1' => sha1($content),
            ]);

            return true;
        } catch (\Throwable $e) {
            onlyofficeLog('ERROR', 'Flysystem write failed', [
                'storagePath' => $storagePath,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    return false;
}

/**
 * Update DB metadata after save.
 */
function syncResolvedDocumentMetadata(array $resolved, ?int $contentSize = null): void
{
    $entityManager = $resolved['entityManager'] ?? null;
    $resourceFileId = (int) ($resolved['resourceFileId'] ?? 0);
    $resourceNodeId = (int) ($resolved['resourceNodeId'] ?? 0);
    $title = (string) ($resolved['title'] ?? '');

    if (null === $entityManager || $resourceFileId <= 0) {
        return;
    }

    $size = max(0, (int) $contentSize);
    $mimeType = getMimeTypeFromFilename($title);

    if (!empty($resolved['filePath']) && file_exists((string) $resolved['filePath'])) {
        $filePath = (string) $resolved['filePath'];
        $size = (int) filesize($filePath);
        $mimeType = @mime_content_type($filePath) ?: $mimeType;
    }

    try {
        $connection = $entityManager->getConnection();
        $now = gmdate('Y-m-d H:i:s');

        $connection->executeStatement(
            'UPDATE resource_file
             SET size = :size,
                 mime_type = :mime_type,
                 updated_at = :now
             WHERE id = :id',
            [
                'size' => $size,
                'mime_type' => $mimeType,
                'now' => $now,
                'id' => $resourceFileId,
            ]
        );

        if ($resourceNodeId > 0) {
            $connection->executeStatement(
                'UPDATE resource_node
                 SET updated_at = :now
                 WHERE id = :id',
                [
                    'now' => $now,
                    'id' => $resourceNodeId,
                ]
            );
        }

        onlyofficeLog('DEBUG', 'Metadata synced', [
            'resourceFileId' => $resourceFileId,
            'resourceNodeId' => $resourceNodeId,
            'size' => $size,
            'mimeType' => $mimeType,
        ]);
    } catch (\Throwable $e) {
        onlyofficeLog('WARNING', 'Metadata sync failed', [
            'message' => $e->getMessage(),
        ]);
    }
}

/**
 * Validate JWT from ONLYOFFICE document server.
 */
function validateDocumentServerToken(array $data, $jwtManager, $appSettings): object|array|null
{
    if (!$jwtManager->isJwtEnabled()) {
        return null;
    }

    $token = '';

    if (!empty($data['token']) && is_string($data['token'])) {
        $token = $data['token'];
    } else {
        $token = readBearerToken((string) $appSettings->getJwtHeader());
    }

    if ('' === $token) {
        // With JWT enabled the document server signs every callback: an unsigned one cannot be trusted.
        return ['__error' => '403 Access denied'];
    }

    try {
        $decoded = $jwtManager->decode($token, $appSettings->getJwtKey());

        if (is_object($decoded) && isset($decoded->payload) && is_object($decoded->payload)) {
            return $decoded->payload;
        }

        if (is_object($decoded)) {
            return $decoded;
        }

        return null;
    } catch (\Throwable $e) {
        return ['__error' => '403 Access denied'];
    }
}

/**
 * Extract the updated file URL from callback body or payload.
 */
function extractCallbackDownloadUrl(array $data, mixed $payload): string
{
    // When the callback is signed, only the signed copy of the URL is trusted.
    if (is_object($payload) && property_exists($payload, 'url') && is_string($payload->url)) {
        return $payload->url;
    }

    if (!is_object($payload) && !empty($data['url']) && is_string($data['url'])) {
        return $data['url'];
    }

    return '';
}

/**
 * Reduce a URL to scheme://host[:port], or '' when it is not an http(s) URL.
 */
function extractUrlOrigin(string $url): string
{
    $parts = parse_url($url);

    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return '';
    }

    $scheme = strtolower((string) $parts['scheme']);

    if (!\in_array($scheme, ['http', 'https'], true)) {
        return '';
    }

    $origin = $scheme.'://'.strtolower((string) $parts['host']);

    if (!empty($parts['port'])) {
        $origin .= ':'.(int) $parts['port'];
    }

    return $origin;
}

/**
 * Origins the callback is allowed to download from: the configured document server.
 *
 * The document server legitimately lives on a private network in most
 * installations, so the control is an origin allowlist rather than a
 * private-range block.
 */
function isAllowedDownloadUrl(string $url, $appSettings): bool
{
    $origin = extractUrlOrigin($url);

    if ('' === $origin) {
        return false;
    }

    $allowed = [];

    foreach ([$appSettings->getDocumentServerUrl(), $appSettings->getDocumentServerInternalUrl()] as $serverUrl) {
        $serverOrigin = extractUrlOrigin((string) $serverUrl);

        if ('' !== $serverOrigin) {
            $allowed[] = $serverOrigin;
        }
    }

    return \in_array($origin, $allowed, true);
}

/**
 * Fetch remote binary data.
 */
function fetchRemoteBinary(string $url): ?string
{
    global $appSettings;

    // The URL comes from the callback body, so it must point at the document server.
    if (!isAllowedDownloadUrl($url, $appSettings)) {
        onlyofficeLog('ERROR', 'Rejected download URL outside the document server origin', [
            'origin' => extractUrlOrigin($url),
        ]);

        return null;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);

        if (false !== $ch) {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 20);
            curl_setopt($ch, CURLOPT_TIMEOUT, 120);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

            $content = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);

            curl_close($ch);

            if (false !== $content && $httpCode >= 200 && $httpCode < 300) {
                return (string) $content;
            }

            onlyofficeLog('WARNING', 'cURL download failed', [
                'url' => $url,
                'httpCode' => $httpCode,
                'error' => $error,
            ]);
        }
    }

    $context = stream_context_create([
        'http' => [
            'follow_location' => 0,
            'timeout' => 120,
        ],
    ]);

    $content = @file_get_contents($url, false, $context);

    if (false === $content) {
        return null;
    }

    return $content;
}

/**
 * Read a property from decoded hash payload safely.
 */
function getHashValue(mixed $data, string $key, mixed $default = null): mixed
{
    if (is_array($data) && array_key_exists($key, $data)) {
        return $data[$key];
    }

    if (is_object($data) && property_exists($data, $key)) {
        return $data->{$key};
    }

    return $default;
}

/**
 * Read Bearer token from request headers.
 */
function readBearerToken(string $headerName): string
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];

    foreach ($headers as $name => $value) {
        if (0 === strcasecmp((string) $name, $headerName)) {
            $value = (string) $value;

            if (str_starts_with($value, 'Bearer ')) {
                return trim(substr($value, 7));
            }

            return trim($value);
        }
    }

    return '';
}

/**
 * Resolve Doctrine entity manager.
 */
function getEntityManager()
{
    try {
        if (isset(Container::$container) && null !== Container::$container) {
            if (Container::$container->has('doctrine.orm.entity_manager')) {
                $entityManager = Container::$container->get('doctrine.orm.entity_manager');

                onlyofficeLog('DEBUG', 'Entity manager resolved from container', [
                    'serviceId' => 'doctrine.orm.entity_manager',
                    'class' => get_class($entityManager),
                ]);

                return $entityManager;
            }

            if (Container::$container->has('doctrine')) {
                $doctrine = Container::$container->get('doctrine');
                $entityManager = $doctrine->getManager();

                onlyofficeLog('DEBUG', 'Entity manager resolved from doctrine service', [
                    'serviceId' => 'doctrine',
                    'class' => get_class($entityManager),
                ]);

                return $entityManager;
            }
        }
    } catch (\Throwable $e) {
        onlyofficeLog('WARNING', 'Doctrine container access failed', [
            'message' => $e->getMessage(),
        ]);
    }

    if (class_exists('Database') && method_exists('Database', 'getManager')) {
        try {
            $entityManager = Database::getManager();

            onlyofficeLog('DEBUG', 'Entity manager resolved from Database::getManager', [
                'class' => get_class($entityManager),
            ]);

            return $entityManager;
        } catch (\Throwable $e) {
            onlyofficeLog('WARNING', 'Database::getManager failed', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    return null;
}

/**
 * Resolve ResourceNodeRepository.
 */
function getResourceNodeRepository(): ?ResourceNodeRepository
{
    try {
        if (isset(Container::$container) && null !== Container::$container) {
            if (Container::$container->has(ResourceNodeRepository::class)) {
                $repo = Container::$container->get(ResourceNodeRepository::class);

                if ($repo instanceof ResourceNodeRepository) {
                    onlyofficeLog('DEBUG', 'ResourceNodeRepository resolved by class name');

                    return $repo;
                }
            }

            $serviceIds = [
                'Chamilo\\CoreBundle\\Repository\\ResourceNodeRepository',
                'chamilo.repository.resource_node',
            ];

            foreach ($serviceIds as $serviceId) {
                if (!Container::$container->has($serviceId)) {
                    continue;
                }

                $repo = Container::$container->get($serviceId);

                if ($repo instanceof ResourceNodeRepository) {
                    onlyofficeLog('DEBUG', 'ResourceNodeRepository resolved by service id', [
                        'serviceId' => $serviceId,
                    ]);

                    return $repo;
                }
            }
        }
    } catch (\Throwable $e) {
        onlyofficeLog('WARNING', 'ResourceNodeRepository access failed', [
            'message' => $e->getMessage(),
        ]);
    }

    return null;
}

/**
 * Build a safe download filename.
 */
function buildSafeDownloadFilename(string $filename): string
{
    $filename = trim($filename);
    if ('' === $filename) {
        return 'document';
    }

    return preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'document';
}

/**
 * Resolve mime type from filename.
 */
function getMimeTypeFromFilename(string $filename): string
{
    $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

    return match ($extension) {
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc' => 'application/msword',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xls' => 'application/vnd.ms-excel',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'ppt' => 'application/vnd.ms-powerpoint',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        default => 'application/octet-stream',
    };
}

/**
 * Send anti-cache headers.
 */
function sendNoCacheHeaders(): void
{
    @header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    @header('Pragma: no-cache');
    @header('Expires: 0');
}

/**
 * Structured logger helper.
 */
function onlyofficeLog(string $level, string $message, array $context = []): void
{
    if (!ONLYOFFICE_CALLBACK_LOG_ENABLED) {
        return;
    }

    $line = 'ONLYOFFICE CALLBACK: '.$level.' - '.$message;

    if (!empty($context)) {
        $json = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (false !== $json) {
            $line .= ' | '.$json;
        }
    }

    error_log($line);
}
