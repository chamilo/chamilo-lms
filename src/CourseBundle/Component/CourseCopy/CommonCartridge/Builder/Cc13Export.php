<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CourseBundle\Component\CourseCopy\CommonCartridge\Builder;

use Chamilo\CoreBundle\Entity\Course as CourseEntity;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CoreBundle\Service\Exercise\Qti2FillBlanksWriter;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Doctrine\ORM\EntityManagerInterface;
use DOMDocument;
use DOMElement;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Uid\Uuid;
use Throwable;
use ZipArchive;

use const DIRECTORY_SEPARATOR;
use const ENT_HTML5;
use const ENT_NOQUOTES;
use const ENT_QUOTES;
use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_EXTENSION;
use const PHP_EOL;

/**
 * Common Cartridge 1.3 exporter for Chamilo 2.
 *
 * - Inputs: legacy Course bag from CourseBuilder.
 * - Exports:
 *   * Documents → webcontent files under "resources/...".
 *   * Web Links → IMS WebLink (imswl_xmlv1p3) under "weblinks/...".
 *   * Forums → IMS Discussion Topic (imsdt_xmlv1p3) under "discussions/...".
 *   * Tests → QTI 1.2 assessments under "quizzes/...", with the question types that the format has.
 * - Manifest: <resources> + a hierarchical <organization> tree.
 */
class Cc13Export
{
    /**
     * Legacy course container (DTO with resources[...]).
     */
    private object $course;

    private bool $selectionMode;
    private bool $debug;

    /**
     * Working directory on disk.
     */
    private string $workdir = '';

    /**
     * Absolute path to the resulting .imscc file.
     */
    private string $packagePath = '';

    /**
     * Doctrine & repositories.
     */
    private EntityManagerInterface $em;
    private CDocumentRepository $docRepo;
    private ResourceNodeRepository $rnRepo;

    /**
     * Project base dir.
     */
    private string $projectDir = '';

    /**
     * Cached CourseEntity for the current course code.
     */
    private ?CourseEntity $courseEntity = null;

    /**
     * Course code kept for legacy FS fallback.
     */
    private string $courseCodeForLegacy = '';

    /**
     * Path to debug log file (in system temp dir).
     */
    private string $logFile = '';

    /**
     * The documents in the package: resource node UUID => path.
     *
     * @var array<string, string>
     */
    private array $packagedDocuments = [];

    /**
     * Files that were not chosen, but that a chosen page, link, forum or test uses.
     *
     * @var array<int,array{identifier:string, href:string, type:string, title:string, path:string}>
     */
    private array $linkedFiles = [];

    /**
     * What could not be exported. The page translates the reasons.
     *
     * @var list<array{type: string, title: string, reason: string}>
     */
    private array $failures = [];

    /**
     * CC 1.3 namespaces.
     */
    private array $ns = [
        'imscc' => 'http://www.imsglobal.org/xsd/imsccv1p3/imscp_v1p1',
        'lomimscc' => 'http://ltsc.ieee.org/xsd/imsccv1p3/LOM/manifest',
        'lom' => 'http://ltsc.ieee.org/xsd/imsccv1p3/LOM/resource',
        'xsi' => 'http://www.w3.org/2001/XMLSchema-instance',
    ];

    /**
     * schemaLocation map (optional).
     */
    private array $schemaLocations = [
        'imscc' => 'http://www.imsglobal.org/profile/cc/ccv1p3/ccv1p3_imscp_v1p2_v1p0.xsd',
        'lomimscc' => 'http://www.imsglobal.org/profile/cc/ccv1p3/LOM/ccv1p3_lommanifest_v1p0.xsd',
        'lom' => 'http://www.imsglobal.org/profile/cc/ccv1p3/LOM/ccv1p3_lomresource_v1p0.xsd',
    ];

    public function __construct(object $course, bool $selectionMode = false, bool $debug = false)
    {
        $this->course = $course;
        $this->selectionMode = $selectionMode;
        $this->debug = $debug;

        // Resolve services safely (throw if missing)
        $this->em = Container::getEntityManager();

        $docRepo = Container::getDocumentRepository();
        if (!$docRepo instanceof CDocumentRepository) {
            throw new RuntimeException('CDocumentRepository service not available');
        }
        $this->docRepo = $docRepo;

        $rnRepoRaw = Container::$container->get(ResourceNodeRepository::class);
        if (!$rnRepoRaw instanceof ResourceNodeRepository) {
            throw new RuntimeException('ResourceNodeRepository service not available');
        }
        $this->rnRepo = $rnRepoRaw;

        $kernel = Container::$container->get('kernel');
        if (!$kernel instanceof KernelInterface) {
            throw new RuntimeException('Kernel service not available');
        }
        $this->projectDir = rtrim($kernel->getProjectDir(), '/');

        // Prepare log file in system temp dir
        $this->logFile = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'cc13_export.log';
        if ($this->debug) {
            $this->log('Exporter constructed', [
                'class_file' => (new ReflectionClass(self::class))->getFileName(),
                'projectDir' => $this->projectDir,
                'tempDir' => sys_get_temp_dir(),
            ]);
        }
    }

    /**
     * Build the .imscc package and return its absolute path.
     *
     * @param string      $courseCode current course code (api_get_course_id())
     * @param string|null $exportDir  optional subdir name; defaults to "cc13_YYYYmmdd_His"
     */
    public function export(string $courseCode, ?string $exportDir = null): string
    {
        $this->log('Export start', ['courseCode' => $courseCode]);

        $this->courseEntity = $this->em->getRepository(CourseEntity::class)->findOneBy(['code' => $courseCode]);
        if (!$this->courseEntity instanceof CourseEntity) {
            $this->log('Course not found', ['courseCode' => $courseCode], 'error');

            throw new RuntimeException('Course not found for code: '.$courseCode);
        }

        $this->courseCodeForLegacy = (string) $this->courseEntity->getCode();

        $exportDir = $exportDir ?: ('cc13_'.date('Ymd_His'));
        $baseTmp = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
        $this->workdir = $baseTmp.DIRECTORY_SEPARATOR.$exportDir;

        $this->log('Workdir prepare', ['workdir' => $this->workdir]);

        // Prepare working dir
        $this->rrmdir($this->workdir);
        $this->mkdirp($this->workdir.'/resources');
        $this->mkdirp($this->workdir.'/_generated'); // for inline-content exports

        // Environment checks
        $this->checkEnvironment();

        // Collect candidate resources
        $docList = $this->collectDocuments();
        $this->mkdirp($this->workdir.'/weblinks');
        $wlList = $this->collectWebLinks();
        $this->mkdirp($this->workdir.'/discussions');
        $dtList = $this->collectDiscussionTopics();

        $this->log('Collected resources', [
            'documents' => \count($docList),
            'weblinks' => \count($wlList),
            'discussions' => \count($dtList),
        ]);

        // Materialize into package and build resource entries
        $resourceEntries = [];
        $resourceEntries = array_merge(
            $resourceEntries,
            $this->copyDocumentsIntoPackage($docList)
        );
        $resourceEntries = array_merge(
            $resourceEntries,
            $this->writeWebLinksIntoPackage($wlList)
        );
        $resourceEntries = array_merge(
            $resourceEntries,
            $this->writeDiscussionTopicsIntoPackage($dtList)
        );
        $this->mkdirp($this->workdir.'/quizzes');
        $resourceEntries = array_merge($resourceEntries, $this->writeTestsIntoPackage(), $this->linkedFiles);

        // CHANGED: allow export as long as there is at least ONE resource of any supported type.
        if (empty($resourceEntries)) {
            $this->log('Nothing to export (no CC-compatible resources)', [], 'warn');

            throw new RuntimeException('Nothing to export (no CC 1.3-compatible resources: documents, links, discussions or tests).');
        }

        // Write imsmanifest.xml
        $this->writeManifest($resourceEntries);
        $this->log('imsmanifest.xml written', ['resourceCount' => \count($resourceEntries)]);

        // Its files are already in resources/
        $this->rrmdir($this->workdir.'/_generated');

        // Zip → .imscc
        $filename = \sprintf('%s_cc13_%s.imscc', $this->courseCodeForLegacy, date('Ymd_His'));
        $this->packagePath = $this->normalizePath($this->workdir.'/../'.$filename);

        $this->zipDir($this->workdir, $this->packagePath);
        $this->log('Package zipped', ['packagePath' => $this->packagePath]);

        // Cleanup temp working dir
        $this->rrmdir($this->workdir);
        $this->log('Workdir cleaned up', ['workdir' => $this->workdir]);

        $this->log('Export done', ['packagePath' => $this->packagePath]);

        return $this->packagePath;
    }

    /**
     * @return list<array{type: string, title: string, reason: string}>
     */
    public function getFailures(): array
    {
        return $this->failures;
    }

    /**
     * Write imsmanifest.xml:
     * - <manifest> root with minimal LOM metadata
     * - <organizations> containing a hierarchical <organization>
     * - <resources> with entries for webcontent, weblink, and discussion topic
     *
     * @param array<int,array{identifier:string, href:string, type:string, title?:string, path?:string}> $resources
     */
    private function writeManifest(array $resources): void
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;

        $imscc = $this->ns['imscc'];

        // Root <manifest>
        $manifest = $doc->createElementNS($imscc, 'manifest');
        $manifest->setAttribute('identifier', 'MANIFEST-'.bin2hex(random_bytes(6)));

        // Namespace declarations
        foreach ($this->ns as $prefix => $uri) {
            $manifest->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:'.$prefix, $uri);
        }

        // xsi:schemaLocation (optional)
        $schemaLocation = '';
        foreach ($this->schemaLocations as $k => $loc) {
            if (!isset($this->ns[$k])) {
                continue;
            }
            $schemaLocation .= ($schemaLocation ? ' ' : '').$this->ns[$k].' '.$loc;
        }
        if ($schemaLocation) {
            $manifest->setAttributeNS($this->ns['xsi'], 'xsi:schemaLocation', $schemaLocation);
        }

        // Optional LOM metadata (very small payload)
        $metadata = $doc->createElementNS($imscc, 'metadata');
        $metadata->appendChild($doc->createElementNS($imscc, 'schema', 'IMS Common Cartridge'));
        $metadata->appendChild($doc->createElementNS($imscc, 'schemaversion', '1.3.0'));
        $lom = $doc->createElementNS($this->ns['lomimscc'], 'lom');
        $general = $doc->createElementNS($this->ns['lomimscc'], 'general');
        $title = $doc->createElementNS($this->ns['lomimscc'], 'title');
        $titleStr = $doc->createElementNS($this->ns['lomimscc'], 'string');
        $courseTitle = '';

        try {
            if ($this->courseEntity instanceof CourseEntity) {
                if (method_exists($this->courseEntity, 'getTitle')) {
                    $courseTitle = (string) $this->courseEntity->getTitle();
                }
                if ('' === $courseTitle && method_exists($this->courseEntity, 'getName')) {
                    $courseTitle = (string) $this->courseEntity->getName();
                }
            }
        } catch (Throwable) {
            // swallow
        }
        if ('' === $courseTitle) {
            $courseTitle = (string) ($this->courseCodeForLegacy ?: 'Course package');
        }
        $titleStr->textContent = $courseTitle;
        $title->appendChild($titleStr);
        $general->appendChild($title);

        $lang = $doc->createElementNS($this->ns['lomimscc'], 'language');
        $lang->nodeValue = 'en';
        $general->appendChild($lang);

        $lom->appendChild($general);
        $metadata->appendChild($lom);
        $manifest->appendChild($metadata);

        // <organizations> (single org with hierarchical items)
        $orgs = $doc->createElementNS($imscc, 'organizations');
        $orgId = 'ORG-'.bin2hex(random_bytes(4));
        $orgs->setAttribute('default', $orgId);
        $org = $doc->createElementNS($imscc, 'organization');
        $org->setAttribute('identifier', $orgId);
        $org->setAttribute('structure', 'rooted-hierarchy');
        // The format wants a single item at the top, without a title.
        $rootItem = $doc->createElementNS($imscc, 'item');
        $rootItem->setAttribute('identifier', 'ITEM-ROOT');
        $org->appendChild($rootItem);

        // Build <item> tree based on 'path' (preferred) or href-derived path
        $folderNodeByPath = [];
        $getOrCreateFolder = function (array $parts) use ($doc, $imscc, $rootItem, &$folderNodeByPath): DOMElement {
            $acc = '';
            $parent = $rootItem;
            foreach ($parts as $seg) {
                if ('' === $seg) {
                    continue;
                }
                $acc = ('' === $acc) ? $seg : ($acc.'/'.$seg);
                if (!isset($folderNodeByPath[$acc])) {
                    $item = $doc->createElementNS($imscc, 'item');
                    $item->setAttribute('identifier', 'ITEM-'.substr(sha1($acc), 0, 12));
                    $titleEl = $doc->createElementNS($imscc, 'title');
                    $titleEl->textContent = $seg;
                    $item->appendChild($titleEl);
                    $parent->appendChild($item);
                    $folderNodeByPath[$acc] = $item;
                }
                $parent = $folderNodeByPath[$acc];
            }

            return $parent;
        };

        foreach ($resources as $r) {
            $href = (string) ($r['href'] ?? '');
            if ('' === $href) {
                continue;
            }

            // Prefer explicit 'path' (e.g., "Web Links/Title.xml" or "Discussions/Title.xml")
            if (!empty($r['path'])) {
                $relForTree = trim((string) $r['path'], '/');
            } else {
                $relForTree = preg_replace('#^resources/#', '', $href) ?? $href;
                $relForTree = ltrim($relForTree, '/');
            }

            $parts = array_values(array_filter(explode('/', $relForTree), static fn ($s) => '' !== $s));
            if (empty($parts)) {
                continue;
            }

            $fileName = array_pop($parts);
            $folderParent = $getOrCreateFolder($parts);

            $item = $doc->createElementNS($imscc, 'item');
            $item->setAttribute('identifier', 'ITEM-'.substr(sha1($href.($r['identifier'] ?? '')), 0, 12));
            $item->setAttribute('identifierref', $r['identifier']);

            $t = $doc->createElementNS($imscc, 'title');
            $title = (string) ($r['title'] ?? $fileName);
            $t->textContent = '' !== $title ? $title : $fileName;
            $item->appendChild($t);

            $folderParent->appendChild($item);
        }

        $orgs->appendChild($org);
        $manifest->appendChild($orgs);

        // <resources>
        $resNode = $doc->createElementNS($imscc, 'resources');
        foreach ($resources as $r) {
            $res = $doc->createElementNS($imscc, 'resource');
            $res->setAttribute('identifier', $r['identifier']);
            $res->setAttribute('type', $r['type']);
            if ('webcontent' === $r['type']) {
                $res->setAttribute('href', $r['href']);
            }

            $file = $doc->createElementNS($imscc, 'file');
            $file->setAttribute('href', $r['href']);
            $res->appendChild($file);

            $resNode->appendChild($res);
        }
        $manifest->appendChild($resNode);

        $doc->appendChild($manifest);

        $path = $this->workdir.'/imsmanifest.xml';
        if (false === file_put_contents($path, $doc->saveXML() ?: '')) {
            $this->log('Failed to write imsmanifest.xml', ['path' => $path], 'error');

            throw new RuntimeException('Failed to write imsmanifest.xml');
        }
    }

    /**
     * Collect documents from the legacy bag.
     * For files, resolve absolute filesystem path via multi-step strategy.
     *
     * @return array<int,array{src:string, relZip:string, is_dir:bool, title?:string, uuid?:string, debug?:array}>
     */
    private function collectDocuments(): array
    {
        $docs = [];

        $res = \is_array($this->course->resources ?? null) ? $this->course->resources : [];
        $docKey = $this->firstExistingKey(
            $res,
            ['document', 'Document', \defined('RESOURCE_DOCUMENT') ? (string) RESOURCE_DOCUMENT : '']
        );

        if (!$docKey || empty($res[$docKey]) || !\is_array($res[$docKey])) {
            $this->log('No "document" bucket found in course bag', [], 'warn');

            return $docs;
        }

        $this->log('Scanning document bucket', ['items' => \count($res[$docKey])]);

        foreach ($res[$docKey] as $id => $wrap) {
            if (!\is_object($wrap)) {
                continue;
            }

            $entity = $this->unwrap($wrap);
            $attempts = []; // per-item trace

            // Path (tolerant)
            $raw = (string) ($entity->path ?? $entity->full_path ?? '');
            if ('' === $raw) {
                $raw = '/document/'.((string) ($entity->title ?? ''));
            }

            $segments = $this->extractDocumentSegmentsFromPath($raw);
            if (empty($segments)) {
                $this->log('Skipping non-document path', ['raw' => $raw, 'id' => (string) $id], 'debug');

                continue;
            }

            $fileType = strtolower((string) ($entity->file_type ?? $entity->filetype ?? ''));
            $isDir = ('folder' === $fileType) || str_ends_with($raw, '/');

            $relDoc = implode('/', $segments);
            $relZip = 'resources/'.$relDoc;

            if ($isDir) {
                $docs[] = ['src' => '', 'relZip' => rtrim($relZip, '/').'/', 'is_dir' => true, 'debug' => ['note' => 'folder']];
                $this->log('Folder queued', ['rel' => $relZip], 'debug');

                continue;
            }

            // Resolution pipeline
            $abs = null;

            $abs = $this->resolveByWrapperSourceId($wrap, $attempts);
            if (!$abs) {
                $abs = $this->resolveByEntityResourceNodeBestFile($entity, $attempts);
            }
            if (!$abs) {
                $abs = $this->resolveAbsoluteForDocumentSegments($segments, $attempts);
            }
            if (!$abs) {
                $abs = $this->resolveLegacyFilesystemBySegments($segments, $attempts);
            }
            $generatedAbs = null;
            if (!$abs) {
                $generatedAbs = $this->generateFromInlineContentIfAny($entity, $relDoc, $attempts);
                if ($generatedAbs) {
                    $abs = $generatedAbs;
                }
            }

            if (!$abs) {
                $this->log('Missing file after pipeline', [
                    'raw' => $raw,
                    'iid' => (int) ($entity->iid ?? $entity->id ?? 0),
                    'attempts' => $attempts,
                ], 'warn');

                $docs[] = [
                    'src' => '',
                    'relZip' => $relZip,
                    'is_dir' => false,
                    'debug' => $attempts,
                ];

                continue;
            }

            $docs[] = [
                'src' => $abs,
                'relZip' => $relZip.$this->missingExtension($wrap, $relZip, $abs),
                'title' => trim((string) ($entity->title ?? '')),
                'uuid' => (string) ($entity->resource_node_uuid ?? ''),
                'is_dir' => false,
                'debug' => $attempts + ['resolved' => $abs, 'generated' => (bool) $generatedAbs],
            ];

            $this->log('Resolved document', [
                'relDoc' => $relDoc,
                'abs' => $abs,
                'generated' => (bool) $generatedAbs,
                'pipeline' => $attempts,
            ], 'info');
        }

        return $docs;
    }

    /**
     * Collect Web Links from legacy bag.
     * Tries common keys and fields: url|href|link, title|name, description|comment.
     *
     * @return array<int,array{title:string,url:string,description:string}>
     */
    private function collectWebLinks(): array
    {
        $out = [];
        $res = \is_array($this->course->resources ?? null) ? $this->course->resources : [];

        $wlKey = $this->firstExistingKey($res, ['weblink', 'weblinks', 'link', 'links', 'Link', 'Links', 'URL', 'Urls', 'urls']);
        if (!$wlKey || empty($res[$wlKey]) || !\is_array($res[$wlKey])) {
            $this->log('No Web Links bucket found', ['candidates' => $wlKey], 'debug');

            return $out;
        }

        foreach ($res[$wlKey] as $wrap) {
            if (!\is_object($wrap)) {
                continue;
            }
            $e = $this->unwrap($wrap);

            // URL
            $url = (string) ($e->url ?? $e->href ?? $e->link ?? '');
            if ('' === $url && !empty($e->path) && \is_string($e->path) && preg_match('~^https?://~i', $e->path)) {
                $url = (string) $e->path;
            }
            if ('' === $url || !preg_match('~^https?://~i', $url)) {
                $this->log('Skipping weblink without valid URL', ['raw' => $url], 'debug');

                continue;
            }

            // Title
            $title = (string) ($e->title ?? $e->name ?? $e->label ?? $url);
            if ('' === $title) {
                $title = $url;
            }

            // Description (optional)
            $desc = (string) ($e->description ?? $e->comment ?? $e->content ?? '');

            $out[] = ['title' => $title, 'url' => $url, 'description' => $desc];
        }

        $this->log('Web Links collected', ['count' => \count($out)], 'info');

        return $out;
    }

    /**
     * Collect Discussion Topics from legacy bag (Chamilo-friendly).
     * - One topic per forum, with its title and description, as the import makes one forum per topic.
     * - Without forums: one per thread (forum_topic | ForumTopic | thread | Thread), with the text of its first post.
     *
     * @return array<int,array{title:string,body:string}>
     */
    private function collectDiscussionTopics(): array
    {
        $out = [];
        $res = \is_array($this->course->resources ?? null) ? $this->course->resources : [];

        // Buckets
        $topicKey = $this->firstExistingKey($res, ['forum_topic', 'ForumTopic', 'thread', 'Thread']);
        $postKey = $this->firstExistingKey($res, ['forum_post', 'Forum_Post', 'post', 'Post']);
        $forumKey = $this->firstExistingKey($res, ['forum', 'Forum']);

        if ($forumKey) {
            foreach ($res[$forumKey] as $fWrap) {
                if (!\is_object($fWrap)) {
                    continue;
                }
                $f = $this->unwrap($fWrap);
                $title = (string) ($f->forum_title ?? $f->title ?? 'Forum');
                $desc = (string) ($f->forum_comment ?? $f->description ?? $f->comment ?? '');
                $out[] = ['title' => $title, 'body' => $desc];
            }
            $this->log('Discussion Topics collected', ['count' => \count($out)], 'info');

            return $out;
        }

        // Map first post text by thread/topic id
        $firstPostByThread = [];
        if ($postKey && \is_array($res[$postKey])) {
            foreach ($res[$postKey] as $pid => $pWrap) {
                if (!\is_object($pWrap)) {
                    continue;
                }
                $p = $this->unwrap($pWrap);
                $tid = (int) ($p->thread_id ?? $p->topic_id ?? 0);
                if ($tid <= 0) {
                    continue;
                }

                // Common fields for post content
                $txt = (string) ($p->post_text ?? $p->message ?? $p->text ?? $p->content ?? $p->comment ?? '');
                if ('' === $txt) {
                    continue;
                }

                // keep the first one we see (starter post)
                if (!isset($firstPostByThread[$tid])) {
                    $firstPostByThread[$tid] = $txt;
                }
            }
        }

        // Topics from topic bucket(s)
        if ($topicKey && \is_array($res[$topicKey])) {
            foreach ($res[$topicKey] as $tid => $tWrap) {
                if (!\is_object($tWrap)) {
                    continue;
                }
                $t = $this->unwrap($tWrap);

                // Title fields typical in Chamilo forum topics/threads
                $title = (string) ($t->thread_title ?? $t->title ?? $t->subject ?? '');
                if ('' === $title) {
                    $title = 'Discussion';
                }

                // Body: look on the topic first, otherwise fallback to first post text
                $body = (string) ($t->text ?? $t->description ?? $t->comment ?? $t->content ?? '');
                if ('' === $body) {
                    $body = $firstPostByThread[(int) ($t->id ?? $tid)]
                        ?? $firstPostByThread[(int) ($t->thread_id ?? 0)]
                        ?? '';
                }

                $out[] = ['title' => $title, 'body' => $body];
            }
        }

        $this->log('Discussion Topics collected', ['count' => \count($out)], 'info');

        return $out;
    }

    /**
     * Copy documents into workdir/resources and produce manifest resource list.
     *
     * @param array<int,array{src:string, relZip:string, is_dir:bool, title?:string, uuid?:string, debug?:array}> $docs
     *
     * @return array<int,array{identifier:string, href:string, type:string, title?:string, path?:string}>
     */
    private function copyDocumentsIntoPackage(array $docs): array
    {
        $out = [];
        $pages = [];
        $used = [];

        foreach ($docs as $d) {
            $targetRel = $d['relZip'];
            // Two documents of a folder can come from files with the same name.
            if (!$d['is_dir']) {
                $extension = pathinfo($targetRel, PATHINFO_EXTENSION);
                $base = '' === $extension ? $targetRel : substr($targetRel, 0, -\strlen($extension) - 1);
                for ($i = 1; isset($used[mb_strtolower($targetRel)]); ++$i) {
                    $targetRel = $base.'_'.$i.('' === $extension ? '' : '.'.$extension);
                }
                $used[mb_strtolower($targetRel)] = true;
            }
            $targetAbs = $this->workdir.'/'.$targetRel;

            if ($d['is_dir']) {
                $this->mkdirp($targetAbs);

                continue; // folders are not listed as <resource>
            }

            // Ensure parent dir exists
            $this->mkdirp(\dirname($targetAbs));

            // Copy or write placeholder + diagnostics
            if ('' !== $d['src'] && is_file($d['src'])) {
                if ($this->pathsAreSame($d['src'], $targetAbs)) {
                    // Already generated in place
                    $this->log('Skipping copy (already in place)', ['path' => $targetAbs], 'debug');
                } elseif (!@copy($d['src'], $targetAbs)) {
                    $msg = "Failed to copy source file: {$d['src']}\n";
                    @file_put_contents($targetAbs.'.missing.txt', $msg);
                    $this->writeWhyFile($targetAbs, $d['debug'] ?? [], 'copy_failed', $d['src']);
                    $targetRel .= '.missing.txt';
                    $this->log('Copy failed', ['src' => $d['src'], 'dst' => $targetAbs], 'warn');
                }
            } else {
                @file_put_contents($targetAbs.'.missing.txt', "Missing source file (unresolved)\n");
                $this->writeWhyFile($targetAbs, $d['debug'] ?? [], 'unresolved', null);
                $targetRel .= '.missing.txt';
                $this->log('Wrote missing placeholder', ['dst' => $targetAbs.'.missing.txt'], 'debug');
            }

            if ('' !== ($d['uuid'] ?? '') && !str_ends_with($targetRel, '.missing.txt')) {
                $this->packagedDocuments[strtolower($d['uuid'])] = $targetRel;
            }
            if (\in_array(strtolower(pathinfo($targetRel, PATHINFO_EXTENSION)), ['html', 'htm'], true)) {
                $pages[] = $targetRel;
            }

            // Derive a friendly title and a normalized relative "document" path for organization
            $relPathUnderResources = preg_replace('#^resources/#', '', $targetRel) ?? $targetRel;
            $relPathUnderResources = ltrim($relPathUnderResources, '/');
            $friendlyTitle = basename(rtrim($relPathUnderResources, '/'));

            // Basic webcontent resource
            $out[] = [
                'identifier' => 'RES-'.bin2hex(random_bytes(5)),
                'href' => $targetRel,
                'type' => 'webcontent',
                'title' => '' !== ($d['title'] ?? '') ? $d['title'] : $friendlyTitle,
                'path' => $relPathUnderResources,
            ];
        }

        // Now that every file has its place, the pages can point to them.
        foreach ($pages as $page) {
            $html = (string) file_get_contents($this->workdir.'/'.$page);
            $pointed = $this->pointToPackage($html, str_repeat('../', substr_count($page, '/')));
            if ($pointed !== $html) {
                file_put_contents($this->workdir.'/'.$page, $pointed);
            }
        }

        return $out;
    }

    /**
     * Changes the addresses that only this platform has by the path of the same document in the package.
     */
    private function pointToPackage(string $html, string $root): string
    {
        // The length has a limit because the images written inside a page can be very long.
        return preg_replace_callback(
            '~(?<=["\'(=])[^"\'\s<>()]{0,200}/r/document/files/([0-9a-f-]{36})/view(?:\?[^"\'\s<>()]*)?~i',
            function (array $match) use ($root): string {
                $path = $this->packagedDocuments[strtolower($match[1])] ?? $this->addLinkedFile(strtolower($match[1]));

                return null === $path ? $match[0] : $root.implode('/', array_map(rawurlencode(...), explode('/', $path)));
            },
            $html
        ) ?? $html;
    }

    /**
     * Puts in the package a document of this course that was not chosen, and returns its path.
     */
    private function addLinkedFile(string $uuid): ?string
    {
        if (!Uuid::isValid($uuid) || !$this->courseEntity instanceof CourseEntity) {
            return null;
        }
        $node = $this->rnRepo->findOneBy(['uuid' => Uuid::fromString($uuid)]);
        $document = null === $node ? null : $this->docRepo->findOneBy(['resourceNode' => $node]);
        if (!$document instanceof CDocument || null === $document->getFirstResourceLinkFromCourseSession($this->courseEntity)) {
            return null;
        }
        $source = $this->resolveByDocumentEntityBestFile($document);
        if (null === $source) {
            return null;
        }

        $name = $this->safeFileName(basename((string) $node->getFirstResourceFile()?->getOriginalName()) ?: $document->getTitle());
        $path = 'resources/linked/'.\count($this->linkedFiles).'_'.$name;
        $this->mkdirp($this->workdir.'/resources/linked');
        if (!copy($source, $this->workdir.'/'.$path)) {
            return null;
        }
        $this->linkedFiles[] = [
            'identifier' => 'RES-'.bin2hex(random_bytes(5)),
            'href' => $path,
            'type' => 'webcontent',
            'title' => $document->getTitle(),
            'path' => substr($path, \strlen('resources/')),
        ];

        return $this->packagedDocuments[$uuid] = $path;
    }

    /**
     * Without its extension, no other platform knows what a file is: the pages made in Chamilo have none.
     */
    private function missingExtension(object $wrap, string $path, string $file): string
    {
        if ('' !== pathinfo($path, PATHINFO_EXTENSION)) {
            return '';
        }
        $document = is_numeric($wrap->source_id ?? null) ? $this->docRepo->find((int) $wrap->source_id) : null;
        $mimeType = (string) $document?->getResourceNode()?->getFirstResourceFile()?->getMimeType();
        // A page without <html> is often taken for a plain text.
        $isPage = \in_array($mimeType, ['', 'text/html', 'text/plain'], true)
            && 1 === preg_match('~<(?:!doctype|html|body|p|div|span|h[1-6]|ul|ol|table|img|a|br)\b[^<>]*>~i', (string) file_get_contents($file, false, null, 0, 65536));
        $extension = $isPage || 'text/html' === $mimeType ? 'html' : (MimeTypes::getDefault()->getExtensions($mimeType)[0] ?? '');

        return '' === $extension ? '' : '.'.$extension;
    }

    /**
     * Extract segments after "/document", e.g. "/document/Folder/file.pdf" → ["Folder","file.pdf"].
     *
     * @return array<int,string>
     */
    private function extractDocumentSegmentsFromPath(string $raw): array
    {
        $decoded = urldecode($raw);
        // Remove optional leading slash and "document" root (case-insensitive): the course bag writes it twice
        $rel = preg_replace('~^(?:document(?:/|$)){1,2}~i', '', ltrim($decoded, '/')) ?? '';
        $rel = trim($rel, '/');

        if ('' === $rel) {
            return [];
        }

        // Split and normalize
        $parts = array_values(array_filter(explode('/', $rel), static fn ($s) => '' !== $s));

        return array_map(static fn ($s) => trim($s), $parts);
    }

    /**
     * STEP 0: Resolve by wrapper source_id (copy scenarios).
     */
    private function resolveByWrapperSourceId(object $wrap, ?array &$log = null): ?string
    {
        try {
            $sourceId = null;
            if (isset($wrap->source_id) && is_numeric($wrap->source_id)) {
                $sourceId = (int) $wrap->source_id;
            } elseif (isset($wrap->extra['source_id']) && is_numeric($wrap->extra['source_id'])) {
                $sourceId = (int) $wrap->extra['source_id'];
            }
            $this->appendAttempt($log, 'source_id_check', ['source_id' => $sourceId]);

            if ($sourceId && $sourceId > 0) {
                /** @var CDocument|null $doc */
                $doc = $this->em->getRepository(CDocument::class)->find($sourceId);
                $this->appendAttempt($log, 'source_id_entity', ['found' => (bool) $doc]);
                if ($doc) {
                    $tmp = $this->resolveByDocumentEntityBestFile($doc, $log, 'source_id');
                    if ($tmp) {
                        return $tmp;
                    }
                }
            }
        } catch (Throwable $e) {
            $this->appendAttempt($log, 'source_id_error', ['error' => $e->getMessage()]);
            $this->log('resolveByWrapperSourceId error', ['e' => $e->getMessage()], 'debug');
        }

        return null;
    }

    /**
     * STEP 1: Resolve by the actual entity ResourceNode (handles multiple files).
     */
    private function resolveByEntityResourceNodeBestFile(object $entity, ?array &$log = null): ?string
    {
        try {
            $iid = null;
            if (isset($entity->iid) && is_numeric($entity->iid)) {
                $iid = (int) $entity->iid;
            } elseif (isset($entity->id) && is_numeric($entity->id)) {
                $iid = (int) $entity->id;
            } elseif (method_exists($entity, 'getIid')) {
                $iid = (int) $entity->getIid();
            }
            $this->appendAttempt($log, 'entity_iid', ['iid' => $iid]);

            if ($iid && $iid > 0) {
                /** @var CDocument|null $doc */
                $doc = $this->em->getRepository(CDocument::class)->find($iid);
                $this->appendAttempt($log, 'entity_doc_found', ['found' => (bool) $doc]);
                if ($doc) {
                    return $this->resolveByDocumentEntityBestFile($doc, $log, 'entity_rn');
                }
            }
        } catch (Throwable $e) {
            $this->appendAttempt($log, 'entity_rn_error', ['error' => $e->getMessage()]);
            $this->log('RN resolve error', ['e' => $e->getMessage()], 'debug');
        }

        return null;
    }

    /**
     * Resolve best absolute path for any CDocument entity by inspecting all ResourceFiles.
     * Strategy: prefer the largest regular file (non-zero size), otherwise the first readable file.
     */
    private function resolveByDocumentEntityBestFile(CDocument $doc, ?array &$log = null, string $tag = 'rn'): ?string
    {
        $rn = $doc->getResourceNode();
        $this->appendAttempt($log, $tag.'_rn_present', ['present' => (bool) $rn]);
        if (!$rn) {
            return null;
        }

        // Try "first file" fast-path
        if (method_exists($rn, 'getFirstResourceFile') && ($file = $rn->getFirstResourceFile())) {
            $abs = $this->absolutePathFromResourceFile($file, $log, $tag.'_first');
            if ($abs) {
                return $abs;
            }
        }

        // Iterate all files if available
        if (method_exists($rn, 'getResourceFiles')) {
            $bestAbs = null;
            $bestSize = -1;

            foreach ($rn->getResourceFiles() as $idx => $file) {
                if ($file->isDocumentAlternativeFormat()) {
                    continue;
                }
                $abs = $this->absolutePathFromResourceFile($file, $log, $tag.'_iter_'.$idx);
                if (!$abs) {
                    continue;
                }
                $sz = @filesize($abs);
                if (false === $sz) {
                    $sz = -1;
                }
                $this->appendAttempt($log, $tag.'_iter_size_'.$idx, ['size' => $sz]);
                if ($sz > $bestSize) {
                    $bestSize = $sz;
                    $bestAbs = $abs;
                }
            }

            if ($bestAbs) {
                $this->appendAttempt($log, $tag.'_best', ['abs' => $bestAbs, 'size' => $bestSize]);

                return $bestAbs;
            }
        } else {
            $this->appendAttempt($log, $tag.'_no_iter', ['hint' => 'getResourceFiles not available']);
        }

        return null;
    }

    /**
     * Get a local path to read a ResourceFile, whatever the storage.
     */
    private function absolutePathFromResourceFile(ResourceFile $resourceFile, ?array &$log = null, string $tag = 'rf'): ?string
    {
        $abs = $this->rnRepo->getLocalPath($resourceFile);
        $this->appendAttempt($log, $tag.'_local_path', ['abs' => $abs, 'ok' => null !== $abs]);

        return $abs;
    }

    /**
     * Walk children by title from the course documents root and return the absolute file path.
     *
     * @param array<int,string> $segments
     *
     * @return string|null Absolute path or null if not found
     */
    private function resolveAbsoluteForDocumentSegments(array $segments, ?array &$log = null): ?string
    {
        if (!$this->courseEntity instanceof CourseEntity) {
            $this->appendAttempt($log, 'titlewalk_no_course', []);

            return null;
        }

        $root = $this->docRepo->getCourseDocumentsRootNode($this->courseEntity);
        $this->appendAttempt($log, 'titlewalk_root_present', ['present' => (bool) $root]);
        if (!$root) {
            return null;
        }

        $node = $root;
        foreach ($segments as $title) {
            $child = $this->docRepo->findChildNodeByTitle($node, $title);
            $this->appendAttempt($log, 'titlewalk_step', ['title' => $title, 'found' => (bool) $child]);
            if (!$child) {
                return null;
            }
            $node = $child;
        }

        $file = method_exists($node, 'getFirstResourceFile') ? $node->getFirstResourceFile() : null;
        $this->appendAttempt($log, 'titlewalk_file_present', ['present' => (bool) $file]);
        if (!$file) {
            return null;
        }

        $abs = $this->absolutePathFromResourceFile($file, $log, 'titlewalk_rf');
        if ($abs && is_readable($abs) && is_file($abs)) {
            return $abs;
        }

        return null;
    }

    /**
     * Legacy filesystem fallback under courses/<CODE>/document/...
     * Tries a few common base paths used in older deployments.
     */
    private function resolveLegacyFilesystemBySegments(array $segments, ?array &$log = null): ?string
    {
        if ('' === $this->courseCodeForLegacy) {
            $this->appendAttempt($log, 'legacy_no_code', []);

            return null;
        }

        $bases = [
            $this->projectDir.'/var/courses/'.$this->courseCodeForLegacy.'/document',
            $this->projectDir.'/app/courses/'.$this->courseCodeForLegacy.'/document',
            $this->projectDir.'/courses/'.$this->courseCodeForLegacy.'/document',
        ];
        $rel = implode('/', $segments);

        foreach ($bases as $base) {
            $cand = rtrim($base, '/').'/'.$rel;
            $ok = (is_readable($cand) && is_file($cand));
            $this->appendAttempt($log, 'legacy_try', ['candidate' => $cand, 'ok' => $ok]);
            if ($ok) {
                return $cand;
            }
        }

        return null;
    }

    /**
     * Some documents are inline HTML stored in DB (no ResourceFile).
     * If we can read text content from the entity, generate a temp file to export.
     *
     * Returns the absolute path of the generated file, or null.
     */
    private function generateFromInlineContentIfAny(object $entity, string $relDoc, ?array &$log = null): ?string
    {
        try {
            $content = null;
            if (method_exists($entity, 'getContent')) {
                $content = $entity->getContent();
            } elseif (isset($entity->content)) {
                $content = $entity->content;
            } elseif (isset($entity->comment) && \is_string($entity->comment) && strip_tags($entity->comment) !== $entity->comment) {
                $content = $entity->comment;
            }

            $text = (string) ($content ?? '');
            $this->appendAttempt($log, 'inline_check', ['hasContent' => ('' !== $text)]);

            if ('' === $text) {
                return null;
            }

            $ext = strtolower(pathinfo($relDoc, PATHINFO_EXTENSION));
            if ('' === $ext) {
                $relDoc .= '.html';
            }

            $generatedAbs = $this->workdir.'/_generated/'.$relDoc;
            $this->mkdirp(\dirname($generatedAbs));

            $payload = $text;
            $looksHtml = false !== stripos($text, '<html') || false !== stripos($text, '<!doctype') || false !== stripos($text, '<body');
            if (!$looksHtml) {
                $payload = "<!doctype html><html><meta charset=\"utf-8\"><body>\n".$text."\n</body></html>";
            }

            if (false === @file_put_contents($generatedAbs, $payload)) {
                $this->appendAttempt($log, 'inline_write_fail', ['path' => $generatedAbs]);

                return null;
            }

            $this->appendAttempt($log, 'inline_generated', ['path' => $generatedAbs]);

            return $generatedAbs;
        } catch (Throwable $e) {
            $this->appendAttempt($log, 'inline_error', ['error' => $e->getMessage()]);
            $this->log('generateFromInlineContentIfAny error', ['e' => $e->getMessage()], 'debug');

            return null;
        }
    }

    private function unwrap(object $o): object
    {
        return (isset($o->obj) && \is_object($o->obj)) ? $o->obj : $o;
    }

    /**
     * Get first existing key from a set of candidates.
     */
    private function firstExistingKey(array $arr, array $candidates): ?string
    {
        foreach ($candidates as $k) {
            if ('' === $k || null === $k) {
                continue;
            }
            if (isset($arr[$k]) && \is_array($arr[$k]) && !empty($arr[$k])) {
                return (string) $k;
            }
        }

        return null;
    }

    private function mkdirp(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0775, true) && !is_dir($path)) {
            $this->log('Failed to create directory', ['path' => $path], 'error');

            throw new RuntimeException('Failed to create directory: '.$path);
        }
    }

    private function rrmdir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $it = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);
        $ri = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($ri as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($path);
    }

    private function normalizePath(string $p): string
    {
        $p = str_replace('\\', '/', $p);

        return preg_replace('#/+#', '/', $p) ?? $p;
    }

    private function zipDir(string $dir, string $zipPath): void
    {
        $zip = new ZipArchive();
        if (true !== $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            $this->log('Cannot open zip', ['zipPath' => $zipPath], 'error');

            throw new RuntimeException('Cannot open zip: '.$zipPath);
        }

        $dir = rtrim($dir, DIRECTORY_SEPARATOR);

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($it as $file) {
            /** @var SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            $abs = $file->getRealPath();
            $rel = substr($abs, \strlen($dir) + 1);
            $rel = str_replace('\\', '/', $rel);
            $zip->addFile($abs, $rel);
        }

        $zip->close();
    }

    private function pathsAreSame(string $a, string $b): bool
    {
        $na = $this->normalizePath($a);
        $nb = $this->normalizePath($b);

        return rtrim($na, '/') === rtrim($nb, '/');
    }

    /**
     * Write a companion .why.txt file with pipeline diagnostics for a given missing file.
     */
    private function writeWhyFile(string $targetAbsNoExt, array $attempts, string $reason, ?string $src): void
    {
        try {
            $whyPath = $targetAbsNoExt.'.why.txt';
            $payload = "CC13 resolution diagnostics\n"
                ."Reason: {$reason}\n"
                .'Source: '.($src ?? '(none)')."\n"
                ."Attempts (JSON):\n"
                .json_encode($attempts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                ."\n";
            @file_put_contents($whyPath, $payload);
        } catch (Throwable $e) {
            $this->log('Failed to write .why.txt', ['dst' => $targetAbsNoExt, 'e' => $e->getMessage()], 'debug');
        }
    }

    /**
     * Write Web Links (IMS CC) files and return resource entries.
     *
     * @param array<int,array{title:string,url:string,description:string}> $links
     *
     * @return array<int,array{identifier:string, href:string, type:string, title:string, path:string}>
     */
    private function writeWebLinksIntoPackage(array $links): array
    {
        $out = [];
        foreach ($links as $idx => $l) {
            $id = 'WL-'.substr(sha1($l['title'].$l['url'].$idx.random_bytes(2)), 0, 10);
            $fn = $this->workdir.'/weblinks/'.$id.'.xml';
            $rel = 'weblinks/'.$id.'.xml';

            // Build minimal IMS WebLink XML
            $doc = new DOMDocument('1.0', 'UTF-8');
            $doc->formatOutput = true;

            $ns = 'http://www.imsglobal.org/xsd/imsccv1p3/imswl_v1p3';
            $root = $doc->createElementNS($ns, 'wl:webLink');

            $t = $doc->createElementNS($ns, 'wl:title');
            $t->textContent = $l['title'];
            $root->appendChild($t);

            $url = $doc->createElementNS($ns, 'wl:url');
            $url->setAttribute('href', $l['url']);
            $root->appendChild($url);

            if ('' !== $l['description']) {
                $d = $doc->createElementNS($ns, 'wl:description');
                $d->textContent = $this->pointToPackage($l['description'], '$IMS-CC-FILEBASE$../');
                $root->appendChild($d);
            }

            $doc->appendChild($root);
            if (false === @file_put_contents($fn, $doc->saveXML() ?: '')) {
                $this->log('Failed to write WebLink XML', ['path' => $fn], 'warn');

                continue;
            }

            $out[] = [
                'identifier' => 'RES-'.substr($id, 3),
                'href' => $rel,
                'type' => 'imswl_xmlv1p3',
                'title' => $l['title'],
                'path' => 'Web Links/'.$this->safeFileName($l['title']).'.xml',
            ];
        }

        return $out;
    }

    /**
     * Write Discussion Topics (IMS CC) files and return resource entries.
     *
     * @param array<int,array{title:string,body:string}> $topics
     *
     * @return array<int,array{identifier:string, href:string, type:string, title:string, path:string}>
     */
    private function writeDiscussionTopicsIntoPackage(array $topics): array
    {
        $out = [];
        foreach ($topics as $idx => $tpc) {
            $id = 'DT-'.substr(sha1($tpc['title'].$tpc['body'].$idx.random_bytes(2)), 0, 10);
            $fn = $this->workdir.'/discussions/'.$id.'.xml';
            $rel = 'discussions/'.$id.'.xml';

            // Build minimal IMS Discussion Topic XML
            $doc = new DOMDocument('1.0', 'UTF-8');
            $doc->formatOutput = true;

            $ns = 'http://www.imsglobal.org/xsd/imsccv1p3/imsdt_v1p3';
            $root = $doc->createElementNS($ns, 'dt:topic');

            $title = $doc->createElementNS($ns, 'dt:title');
            $title->textContent = '' !== $tpc['title'] ? $tpc['title'] : 'Discussion';
            $root->appendChild($title);

            $text = $doc->createElementNS($ns, 'dt:text');
            $text->setAttribute('texttype', 'text/html');

            // Put body inside CDATA to preserve HTML
            $body = $this->pointToPackage($tpc['body'], '$IMS-CC-FILEBASE$../');
            $cdata = $doc->createCDATASection($body);
            $text->appendChild($cdata);

            $root->appendChild($text);
            $doc->appendChild($root);

            if (false === @file_put_contents($fn, $doc->saveXML() ?: '')) {
                $this->log('Failed to write Discussion XML', ['path' => $fn], 'warn');

                continue;
            }

            // Safe filename in the logical path used by <organizations>
            $safeTitle = $this->safeFileName('' !== $tpc['title'] ? $tpc['title'] : 'Discussion');

            $out[] = [
                'identifier' => 'RES-'.substr($id, 3),
                'href' => $rel,
                'type' => 'imsdt_xmlv1p3',
                'title' => $tpc['title'],
                'path' => 'Discussions/'.$safeTitle.'.xml',
            ];
        }

        return $out;
    }

    /**
     * Write the tests (QTI 1.2 assessments) and return resource entries.
     *
     * @return array<int,array{identifier:string, href:string, type:string, title:string, path:string}>
     */
    private function writeTestsIntoPackage(): array
    {
        $out = [];
        foreach ((array) ($this->course->resources['quiz'] ?? []) as $id => $wrap) {
            $test = $this->em->find(CQuiz::class, (int) ($wrap->source_id ?? $id));
            if (!$test instanceof CQuiz) {
                continue;
            }

            $title = $this->plainText($test->getTitle());
            $doc = new DOMDocument('1.0', 'UTF-8');
            $doc->formatOutput = true;
            $root = $doc->createElementNS('http://www.imsglobal.org/xsd/ims_qtiasiv1p2', 'questestinterop');
            $doc->appendChild($root);

            $assessment = $this->addElement($root, 'assessment', ['ident' => 'QZ-'.$test->getIid(), 'title' => $title]);
            $attempts = (int) $test->getMaxAttempt();
            $fields = [
                'cc_profile' => 'cc.exam.v0p1',
                'qmd_assessmenttype' => 'Examination',
                'qmd_scoretype' => 'Percentage',
                'cc_maxattempts' => $attempts > 0 ? (string) $attempts : 'unlimited',
            ];
            if ((int) $test->getExpiredTime() > 0) {
                $fields['qmd_timelimit'] = (string) (int) $test->getExpiredTime();
            }
            $this->addQtiMetadata($assessment, $fields);
            if ('' !== trim((string) $test->getDescription())) {
                $this->addMaterial($this->addElement($assessment, 'rubric'), (string) $test->getDescription());
            }
            $section = $this->addElement($assessment, 'section', ['ident' => 'root_section']);

            /** @var CQuizRelQuestion[] $relations */
            $relations = $this->em->getRepository(CQuizRelQuestion::class)->findBy(['quiz' => $test], ['questionOrder' => 'ASC']);
            $count = 0;
            foreach ($relations as $relation) {
                $question = $relation->getQuestion();
                if (PAGE_BREAK === (int) $question->getType()) {
                    continue;
                }
                if ($this->addQuestion($section, $question)) {
                    ++$count;
                } else {
                    $this->failures[] = ['type' => 'question', 'title' => $title.': '.$this->plainText($question->getQuestion()), 'reason' => 'question_type'];
                }
            }
            if (0 === $count) {
                $this->failures[] = ['type' => 'test', 'title' => $title, 'reason' => 'no_questions'];

                continue;
            }

            $href = 'quizzes/QZ-'.$test->getIid().'.xml';
            if (false === file_put_contents($this->workdir.'/'.$href, (string) $doc->saveXML())) {
                $this->failures[] = ['type' => 'test', 'title' => $title, 'reason' => 'error'];

                continue;
            }
            $out[] = [
                'identifier' => 'RES-QZ-'.$test->getIid(),
                'href' => $href,
                'type' => 'imsqti_xmlv1p2/imscc_xmlv1p3/assessment',
                'title' => $title,
                'path' => 'Quizzes/'.$this->safeFileName($title).'.xml',
            ];
        }

        return $out;
    }

    /**
     * Adds a question to a section, or nothing when Common Cartridge cannot have it.
     */
    private function addQuestion(DOMElement $section, CQuizQuestion $question): bool
    {
        /** @var CQuizAnswer[] $answers */
        $answers = $this->em->getRepository(CQuizAnswer::class)->findBy(['question' => $question], ['position' => 'ASC']);
        $right = array_filter($answers, static fn (CQuizAnswer $answer): bool => 1 === (int) $answer->getCorrect());
        $type = (int) $question->getType();
        $blank = null;

        switch ($type) {
            case UNIQUE_ANSWER:
                $profile = 'cc.multiple_choice.v0p1';
                if (1 !== \count($right)) {
                    return false;
                }

                break;

            case MULTIPLE_ANSWER:
                $profile = 'cc.multiple_response.v0p1';
                if ([] === $right) {
                    return false;
                }

                break;

            case FILL_IN_BLANKS:
                $profile = 'cc.fib.v0p1';
                $blank = [] === $answers ? null : Qti2FillBlanksWriter::parse($answers[0]->getAnswer());
                // The format has a single blank by question, without a list to choose from.
                if (null === $blank || 1 !== \count($blank['blanks']) || 'menu' === $blank['blanks'][0]['type'] || [''] === $blank['blanks'][0]['options']) {
                    return false;
                }

                break;

            case FREE_ANSWER:
                $profile = 'cc.essay.v0p1';

                break;

            default:
                return false;
        }

        // Other platforms do not show the title of a question: its text starts with it.
        $title = $this->plainText($question->getQuestion());
        $hasHtmlTitle = strip_tags($question->getQuestion()) !== $question->getQuestion();
        $text = ($hasHtmlTitle ? $question->getQuestion() : '<p>'.htmlspecialchars($title, ENT_NOQUOTES, 'UTF-8').'</p>').$question->getDescription();
        if (null !== $blank) {
            $text .= $blank['segments'][0].'_____'.$blank['segments'][1];
        }

        $id = 'QU-'.$question->getIid();
        $item = $this->addElement($section, 'item', ['ident' => $id, 'title' => $title]);
        $this->addQtiMetadata($this->addElement($item, 'itemmetadata'), [
            'cc_profile' => $profile,
            'cc_weighting' => (string) (float) $question->getPonderation(),
        ]);
        $presentation = $this->addElement($item, 'presentation');
        $this->addMaterial($presentation, $text);

        $hasChoices = \in_array($type, [UNIQUE_ANSWER, MULTIPLE_ANSWER], true);
        $feedbacks = [];
        if ($hasChoices) {
            $response = $this->addElement($presentation, 'response_lid', ['ident' => 'response1', 'rcardinality' => UNIQUE_ANSWER === $type ? 'Single' : 'Multiple']);
            $choices = $this->addElement($response, 'render_choice');
            foreach ($answers as $answer) {
                $this->addMaterial($this->addElement($choices, 'response_label', ['ident' => 'A'.$answer->getIid()]), $answer->getAnswer());
                $feedbacks['A'.$answer->getIid()] = (string) $answer->getComment();
            }
        } else {
            $response = $this->addElement($presentation, 'response_str', ['ident' => 'response1', 'rcardinality' => 'Single']);
            $this->addElement($response, 'render_fib');
            if (null !== $blank) {
                $feedbacks[html_entity_decode($blank['blanks'][0]['options'][0], ENT_QUOTES | ENT_HTML5, 'UTF-8')] = (string) $answers[0]->getComment();
            }
        }
        $feedbacks = array_filter($feedbacks, static fn (string $feedback): bool => '' !== trim($feedback));
        $general = trim((string) $question->getFeedback());
        if (FREE_ANSWER === $type && '' === $general) {
            return true;
        }

        $processing = $this->addElement($item, 'resprocessing');
        $this->addElement($this->addElement($processing, 'outcomes'), 'decvar', ['maxvalue' => '100', 'minvalue' => '0', 'varname' => 'SCORE', 'vartype' => 'Decimal']);
        $texts = [];
        if ('' !== $general) {
            $condition = $this->addElement($processing, 'respcondition', ['continue' => 'Yes']);
            $this->addElement($this->addElement($condition, 'conditionvar'), 'other');
            $this->addElement($condition, 'displayfeedback', ['feedbacktype' => 'Response', 'linkrefid' => 'general_fb']);
            $texts['general_fb'] = $general;
        }
        foreach ($feedbacks as $answer => $feedback) {
            $reference = 'fb_'.\count($texts);
            $condition = $this->addElement($processing, 'respcondition', ['continue' => 'Yes']);
            $this->addElement($this->addElement($condition, 'conditionvar'), 'varequal', ['respident' => 'response1'], (string) $answer);
            $this->addElement($condition, 'displayfeedback', ['feedbacktype' => 'Response', 'linkrefid' => $reference]);
            $texts[$reference] = $feedback;
        }

        if (FREE_ANSWER !== $type) {
            $condition = $this->addElement($processing, 'respcondition', ['continue' => 'No']);
            $variables = $this->addElement($condition, 'conditionvar');
            if (null !== $blank) {
                $case = 'case:false' === $question->getExtra() ? 'No' : 'Yes';
                foreach ($blank['blanks'][0]['options'] as $word) {
                    $this->addElement($variables, 'varequal', ['respident' => 'response1', 'case' => $case], html_entity_decode($word, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
            } else {
                $parent = UNIQUE_ANSWER === $type ? $variables : $this->addElement($variables, 'and');
                foreach ($answers as $answer) {
                    $isRight = 1 === (int) $answer->getCorrect();
                    if ($isRight || MULTIPLE_ANSWER === $type) {
                        $this->addElement($isRight ? $parent : $this->addElement($parent, 'not'), 'varequal', ['respident' => 'response1'], 'A'.$answer->getIid());
                    }
                }
            }
            $this->addElement($condition, 'setvar', ['action' => 'Set', 'varname' => 'SCORE'], '100');
        }

        foreach ($texts as $reference => $feedback) {
            $this->addMaterial($this->addElement($this->addElement($item, 'itemfeedback', ['ident' => $reference]), 'flow_mat'), $feedback);
        }

        return true;
    }

    /**
     * @param array<string, string> $attributes
     */
    private function addElement(DOMElement $parent, string $name, array $attributes = [], string $text = ''): DOMElement
    {
        $element = $parent->ownerDocument->createElementNS($parent->namespaceURI, $name);
        foreach ($attributes as $attribute => $value) {
            $element->setAttribute($attribute, $value);
        }
        $element->textContent = $text;
        $parent->appendChild($element);

        return $element;
    }

    private function addMaterial(DOMElement $parent, string $html): void
    {
        $this->addElement($this->addElement($parent, 'material'), 'mattext', ['texttype' => 'text/html'], $this->pointToPackage($html, '$IMS-CC-FILEBASE$../'));
    }

    /**
     * @param array<string, string> $fields
     */
    private function addQtiMetadata(DOMElement $parent, array $fields): void
    {
        $metadata = $this->addElement($parent, 'qtimetadata');
        foreach ($fields as $label => $entry) {
            $field = $this->addElement($metadata, 'qtimetadatafield');
            $this->addElement($field, 'fieldlabel', [], $label);
            $this->addElement($field, 'fieldentry', [], $entry);
        }
    }

    private function plainText(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * Create a filesystem-safe short filename (still human readable).
     */
    private function safeFileName(string $name): string
    {
        $name = trim($name);
        // Replace slashes and other risky chars
        $name = preg_replace('/[\/\x00-\x1F?<>\:\"|*]+/u', '_', $name) ?? 'item';
        // Collapse spaces/underscores and trim length
        $name = preg_replace('/[ _]+/u', ' ', $name) ?? $name;
        $name = trim($name);
        if ('' === $name) {
            $name = 'item';
        }
        // Keep it reasonable for manifest readability
        if (\function_exists('mb_substr')) {
            $name = mb_substr($name, 0, 80);
        } else {
            $name = substr($name, 0, 80);
        }

        return $name;
    }

    /**
     * Environment checks to help diagnose missing files.
     */
    private function checkEnvironment(): void
    {
        // Legacy doc dirs
        $paths = [
            'legacy_var_courses' => $this->projectDir.'/var/courses/'.$this->courseCodeForLegacy.'/document',
            'legacy_app_courses' => $this->projectDir.'/app/courses/'.$this->courseCodeForLegacy.'/document',
            'legacy_courses' => $this->projectDir.'/courses/'.$this->courseCodeForLegacy.'/document',
        ];
        foreach ($paths as $name => $path) {
            $this->log('Legacy path check', [
                'name' => $name,
                'path' => $path,
                'exists' => file_exists($path),
                'is_dir' => is_dir($path),
                'readable' => is_readable($path),
            ], 'debug');
        }
    }

    /**
     * Append a step/attempt into the per-item debug array.
     */
    private function appendAttempt(?array &$log, string $step, array $data): void
    {
        if (null === $log) {
            return;
        }
        $log[] = ['step' => $step, 'data' => $data];
    }

    /**
     * Centralized logger. Writes both to PHP error_log and to a dedicated log file.
     */
    private function log(string $msg, array $ctx = [], string $level = 'info'): void
    {
        if (!$this->debug && 'debug' === $level) {
            return; // skip noisy logs if not in debug
        }

        $line = '[CC13]['.strtoupper($level).'] '.date('c').' '.$msg;
        if (!empty($ctx)) {
            $json = json_encode($ctx, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $line .= ' | '.$json;
        }

        // Standard PHP error log
        error_log($line);

        // Dedicated file in /tmp (or system temp dir)
        @error_log($line.PHP_EOL, 3, $this->logFile);
    }
}
