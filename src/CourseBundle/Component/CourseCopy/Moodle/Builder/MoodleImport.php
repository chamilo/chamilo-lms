<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CourseBundle\Component\CourseCopy\Moodle\Builder;

use Chamilo\CoreBundle\Entity\Course as CourseEntity;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ChamiloHelper;
use Chamilo\CoreBundle\Helpers\DownloadFilenameHelper;
use Chamilo\CourseBundle\Component\CourseCopy\BackupArchive;
use Chamilo\CourseBundle\Component\CourseCopy\Course;
use Chamilo\CourseBundle\Component\CourseCopy\Moodle\Activities\CourseMetaExport;
use Chamilo\CourseBundle\Entity\CCourseDescription;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLinkCategory;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Doctrine\ORM\EntityManagerInterface;
use DocumentManager;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use stdClass;
use Throwable;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const FILEINFO_MIME_TYPE;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_EXTENSION;

/**
 * Moodle importer for Chamilo.
 */
class MoodleImport
{
    private ?string $ctxArchivePath = null;
    private ?EntityManagerInterface $ctxEm = null;
    private int $ctxCourseRealId = 0;
    private int $ctxSessionId = 0;
    private ?int $ctxSameFileNameOption = null;

    public function __construct(private bool $debug = false) {}

    public function attachContext(
        string $archivePath,
        EntityManagerInterface $em,
        int $courseRealId,
        int $sessionId = 0,
        ?int $sameFileNameOption = null
    ): self {
        $this->ctxArchivePath = $archivePath;
        $this->ctxEm = $em;
        $this->ctxCourseRealId = $courseRealId;
        $this->ctxSessionId = $sessionId;
        $this->ctxSameFileNameOption = $sameFileNameOption;

        return $this;
    }

    /**
     * Builds a Course ready for CourseRestorer::restore().
     */
    public function buildLegacyCourseFromMoodleArchive(string $archivePath): object
    {
        $rid = \function_exists('random_bytes') ? substr(bin2hex(random_bytes(3)), 0, 6) : substr(sha1((string) mt_rand()), 0, 6);
        if ($this->debug) { error_log("MBZ[$rid] START buildLegacyCourseFromMoodleArchive archivePath={$archivePath}"); }

        // 1) Extract archive to a temp working directory
        [$workDir] = $this->extractToTemp($archivePath);
        if ($this->debug) { error_log("MBZ[$rid] extracted workDir={$workDir}"); }

        $mbx = $workDir.'/moodle_backup.xml';
        if (!is_file($mbx)) {
            if ($this->debug) { error_log("MBZ[$rid] ERROR moodle_backup.xml missing at {$mbx}"); }
            throw new RuntimeException('Not a Moodle backup (moodle_backup.xml missing)');
        }

        // Optional: files.xml for documents/resources
        $fx = $workDir.'/files.xml';
        $hasFilesXml = is_file($fx);
        $fileIndex = $hasFilesXml ? $this->buildFileIndex($fx, $workDir) : ['byId' => [], 'byHash' => []];
        if ($this->debug) {
            $byId  = isset($fileIndex['byId']) ? count((array) $fileIndex['byId']) : 0;
            $byHash= isset($fileIndex['byHash']) ? count((array) $fileIndex['byHash']) : 0;
            error_log("MBZ[$rid] indexes moodle_backup.xml=1 files.xml=".($hasFilesXml?1:0)." fileIndex.byId={$byId} fileIndex.byHash={$byHash}");
        }

        // 2) Load main XMLs
        $mbDoc = $this->loadXml($mbx);
        $mb = new DOMXPath($mbDoc);

        // Detect meta sidecars early to drive import policy
        $hasQuizMeta = $this->hasQuizMeta($workDir);
        $hasLpMeta   = $this->hasLearnpathMeta($workDir);
        $hasDocumentMeta = $this->hasDocumentMeta($workDir);
        if ($this->debug) { error_log("MBZ[$rid] meta_flags hasQuizMeta=".($hasQuizMeta?1:0)." hasLpMeta=".($hasLpMeta?1:0)." hasDocumentMeta=".($hasDocumentMeta?1:0)); }

        $skippedQuizXml = 0; // stats

        // Optional course.xml (course meta, summary)
        $courseXmlPath = $workDir.'/course/course.xml';
        $courseMeta = $this->readCourseMeta($courseXmlPath); // NEW: safe, tolerant
        if ($this->debug) {
            $cm = array_intersect_key((array)$courseMeta, array_flip(['fullname','shortname','idnumber','format','language']));
            error_log("MBZ[$rid] course_meta ".json_encode($cm, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }

        // 3) Read sections & pre-build LP map (one LP per section)
        $sections = $this->readSections($mb);
        if ($this->debug) { error_log("MBZ[$rid] sections.count=".count((array)$sections)); }
        $lpMap = $this->sectionsToLearnpaths($sections);

        // 4) Init resource buckets (legacy snapshot shape)
        $resources = [
            'document'            => [],
            'Forum_Category'      => [],
            'forum'               => [],
            'thread'              => [],
            'post'                => [],
            'Link_Category'       => [],
            'link'                => [],
            'learnpath'           => [],
            'learnpath_category'  => [],
            'scorm_documents'     => [],
            'scorm'               => [],
            'announcement'        => [],
            'course_descriptions' => [],
            'tool_intro'          => [],
            'events'              => [],
            'quizzes'             => [],
            'quiz_question'       => [],
            'surveys'             => [],
            'survey_question'     => [],
            'works'               => [],
            'glossary'            => [],
            'wiki'                => [],
            'gradebook'           => [],
            'assets'              => [],
            'attendance'          => [],
            'course_illustration' => [],
            'course_tools'        => [],
            'course_settings'     => [],
        ];

        // 5) Settings that Moodle does not have (only in the backups of Chamilo)
        $activitySettings = $this->readActivitySettings($workDir);
        $documentsWithFile = $this->readDocumentsWithFile($workDir);

        // 6) Ensure document working dirs
        $this->ensureDir($workDir.'/document');
        $this->ensureDir($workDir.'/document/moodle_pages');

        // 7) Iterate activities and fill buckets
        $activityNodes = $mb->query('/moodle_backup/information/contents/activities/activity');

        if (!$activityNodes) {
            $activityNodes = $mb->query('//contents/activities/activity');
        }

        $activityCount = $activityNodes?->length ?? 0;
        if ($this->debug) {
            error_log("MBZ[$rid] activities.count total={$activityCount}");
        }
        $i = 0;

        foreach ($activityNodes as $node) {
            /** @var DOMElement $node */
            $i++;
            $modName   = (string) ($node->getElementsByTagName('modulename')->item(0)?->nodeValue ?? '');
            $dir       = (string) ($node->getElementsByTagName('directory')->item(0)?->nodeValue ?? '');
            $sectionId = (int)    ($node->getElementsByTagName('sectionid')->item(0)?->nodeValue ?? 0);

            if ($this->debug) { error_log("MBZ[$rid] activity #{$i} mod={$modName} dir={$dir} section={$sectionId}"); }

            // Locate module xml path
            $moduleXml = ('' !== $modName && '' !== $dir) ? $workDir.'/'.$dir.'/'.$modName.'.xml' : null;
            if (!$moduleXml || !is_file($moduleXml)) {
                // Some modules use different file names (resource, folder...) – handled separately
                if ($this->debug) { error_log("MBZ[$rid] activity #{$i} skip={$modName} reason=module_xml_not_found"); }
            }

            // --- Early mapping: Moodle forum(type=news) -> Chamilo announcements (skip normal forum path)
            if ($moduleXml && is_file($moduleXml) && strtolower((string)$modName) === 'forum') {
                if ($this->hasChamiloAnnouncementMeta($workDir)) {
                    if ($this->debug) { error_log("MBZ[$rid] forum early-map: announcements meta present -> keep non-news, skip news"); }
                } else {
                    $forumInfo = $this->readForumHeader($moduleXml);
                    if ($this->isNewsForum($forumInfo)) {
                        if ($this->debug) { error_log("MBZ[$rid] forum NEWS detected -> mapping to announcements"); }
                        $anns = $this->readAnnouncementsFromForum($moduleXml, $workDir);

                        if (empty($anns)) {
                            if ($this->debug) { error_log("MBZ[$rid] forum NEWS no-discussions fallback=module intro"); }
                            $f = $this->readForumModule($moduleXml);
                            $fallbackTitle = (string)($f['name'] ?? 'announcement');
                            $fallbackHtml  = (string)($f['description'] ?? '');
                            $fallbackTime  = (int)($f['timemodified'] ?? $f['timecreated'] ?? time());
                            if ($fallbackHtml !== '') {
                                $anns[] = [
                                    'title'       => $fallbackTitle,
                                    'html'        => $this->wrapHtmlIfNeeded($fallbackHtml, $fallbackTitle),
                                    'date'        => gmdate('Y-m-d H:i:s', $fallbackTime),
                                    'attachments' => [],
                                ];
                            }
                        }

                        foreach ($anns as $a) {
                            $iid = $this->nextId($resources['announcement']);
                            $payload = [
                                'title'               => (string) $a['title'],
                                'content'             => (string) $this->wrapHtmlIfNeeded($a['html'], (string)$a['title']),
                                'date'                => (string) $a['date'],
                                'display_order'       => 0,
                                'email_sent'          => 0,
                                'attachment_path'     => (string) ($a['first_path'] ?? ''),
                                'attachment_filename' => (string) ($a['first_name'] ?? ''),
                                'attachment_size'     => (int)    ($a['first_size'] ?? 0),
                                'attachment_comment'  => '',
                                'attachments'         => (array)  ($a['attachments'] ?? []),
                            ];
                            $resources['announcement'][$iid] = $this->mkLegacyItem('announcement', $iid, $payload, ['attachments']);
                        }
                        if ($this->debug) { error_log("MBZ[$rid] forum NEWS mapped announcements.count=".count($anns)." -> skip forum case"); }
                        continue; // Skip normal forum case
                    }
                }
            }

            switch ($modName) {
                case 'label': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }
                    $this->materializeActivityHtmlFiles($workDir, $dir, $fileIndex, $resources['document']);
                    $data = $this->readHtmlModule($moduleXml, 'label');
                    $title = (string) ($data['name'] ?? 'Label');
                    $html  = (string) $this->wrapHtmlIfNeeded(
                        $this->rewritePluginfileBasic((string) ($data['content'] ?? ''), 'label'),
                        $title
                    );
                    $descId = $this->nextId($resources['course_descriptions']);
                    $sourceDescId = (int) $this->extractActivitySourceMeta($moduleXml)['source_id'];
                    $resources['course_descriptions'][$descId] = $this->mkLegacyItem('course_descriptions', $descId, array_merge([
                        'title'            => $title,
                        'content'          => $html,
                        'description_type' => CCourseDescription::TYPE_CUSTOM,
                        'progress'         => 0,
                        'source_id'        => $descId,
                    ], $activitySettings['course_description'][$sourceDescId] ?? []));
                    if ($this->debug) { error_log("MBZ[$rid] label -> course_descriptions id={$descId} title=".json_encode($title)); }
                    break;
                }

                case 'page': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }
                    $this->materializeActivityHtmlFiles($workDir, $dir, $fileIndex, $resources['document']);
                    $isHomepage = $this->looksLikeCourseHomepage($dir, $moduleXml);

                    if ($isHomepage) {
                        $raw = $this->readPageContent($moduleXml);
                        $html = (string) $this->wrapHtmlIfNeeded(
                            $this->rewritePluginfileBasic($this->normalizePluginfileContent($raw), 'page'),
                            Container::getTranslator()->trans('Introduction')
                        );
                        if (!isset($resources['tool_intro']['course_homepage'])) {
                            $resources['tool_intro']['course_homepage'] = $this->mkLegacyItem('tool_intro', 0, [
                                'id'         => 'course_homepage',
                                'intro_text' => $html,
                                'title'      => 'Introduction',
                            ]);
                            if ($this->debug) { error_log("MBZ[$rid] page HOMEPAGE -> tool_intro[course_homepage] set"); }
                        } else {
                            if ($this->debug) { error_log("MBZ[$rid] page HOMEPAGE -> tool_intro[course_homepage] exists, skip overwrite"); }
                        }
                        break;
                    }

                    // A backup of Chamilo also has the document itself: a second one as a page is not needed.
                    if (isset($documentsWithFile[(int) $this->extractActivitySourceMeta($moduleXml)['source_id']])
                        && (!isset($lpMap[$sectionId]) || is_dir(rtrim($workDir, '/').'/chamilo/learnpath'))
                    ) {
                        break;
                    }

                    $data = $this->readHtmlModule($moduleXml, $modName);
                    $docId = $this->nextId($resources['document']);
                    $slug  = $data['slug'] ?: ('page_'.$docId);
                    if (is_file($workDir.'/document/moodle_pages/'.$slug.'.html')) {
                        $slug .= '-'.$docId;
                    }
                    $rel   = 'document/moodle_pages/'.$slug.'.html';
                    $abs   = $workDir.'/'.$rel;

                    $this->ensureDir(\dirname($abs));
                    $html = $this->wrapHtmlIfNeeded(
                        $this->rewritePluginfileBasic((string) ($data['content'] ?? ''), 'page'),
                        $data['name'] ?? ucfirst($modName)
                    );
                    file_put_contents($abs, $html);

                    $resources['document'][$docId] = $this->mkLegacyItem('document', $docId, [
                        'file_type' => 'file',
                        'path'      => '/'.$rel,
                        'title'     => (string) ($data['name'] ?? ucfirst($modName)),
                        'size'      => @filesize($abs) ?: 0,
                        'comment'   => '',
                        'source_id' => $docId,
                    ]);
                    if ($this->debug) { error_log("MBZ[$rid] page -> document id={$docId} path=/{$rel} title=".json_encode($resources['document'][$docId]->title)); }

                    if ($sectionId > 0 && isset($lpMap[$sectionId])) {
                        $lpMap[$sectionId]['items'][] = [
                            'item_type' => 'document',
                            'ref'       => $docId,
                            'title'     => $data['name'] ?? ucfirst($modName),
                            'path'      => '/'.$rel,
                        ];
                        if ($this->debug) { error_log("MBZ[$rid] page -> LP section={$sectionId} add document ref={$docId}"); }
                    }
                    break;
                }

                case 'forum': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }

                    // If there is Chamilo meta for announcements, prefer it and let non-news forums pass through
                    if ($this->hasChamiloAnnouncementMeta($workDir)) {
                        if ($this->debug) { error_log('MOODLE_IMPORT: announcements meta present → keep forum import for non-news'); }
                    }

                    // 1) Read forum type header
                    $forumInfo = $this->readForumHeader($moduleXml); // ['type' => 'news'|'general'|..., 'name' => ..., ...]
                    if ($this->debug) {
                        error_log('MOODLE_IMPORT: forum header peek -> ' . json_encode([
                                'name' => $forumInfo['name'] ?? null,
                                'type' => $forumInfo['type'] ?? null,
                            ]));
                    }

                    // 2) If it's a "news" forum and meta wasn't used → import as announcements (with fallback)
                    if (!$this->hasChamiloAnnouncementMeta($workDir) && $this->isNewsForum($forumInfo)) {
                        $anns = $this->readAnnouncementsFromForum($moduleXml, $workDir);
                        if ($this->debug) {
                            error_log('MOODLE_IMPORT: news-forum detected, announcements extracted=' . count($anns));
                        }

                        if (empty($anns)) {
                            if ($this->debug) { error_log('MOODLE_IMPORT: announcements empty -> intro fallback (in switch)'); }
                            $f = $this->readForumModule($moduleXml);
                            $fallbackTitle = (string)($f['name'] ?? 'announcement');
                            $fallbackHtml  = (string)($f['description'] ?? '');
                            $fallbackTime  = (int)($f['timemodified'] ?? $f['timecreated'] ?? time());
                            if ($fallbackHtml !== '') {
                                $anns[] = [
                                    'title'       => $fallbackTitle,
                                    'html'        => $this->wrapHtmlIfNeeded($fallbackHtml, $fallbackTitle),
                                    'date'        => gmdate('Y-m-d H:i:s', $fallbackTime),
                                    'attachments' => [],
                                ];
                            }
                        }

                        foreach ($anns as $a) {
                            $iid = $this->nextId($resources['announcement']);
                            $payload = [
                                'title'               => (string) $a['title'],
                                'content'             => (string) $this->wrapHtmlIfNeeded($a['html'], (string)$a['title']),
                                'date'                => (string) $a['date'],
                                'display_order'       => 0,
                                'email_sent'          => 0,
                                'attachment_path'     => (string) ($a['first_path'] ?? ''),
                                'attachment_filename' => (string) ($a['first_name'] ?? ''),
                                'attachment_size'     => (int)    ($a['first_size'] ?? 0),
                                'attachment_comment'  => '',
                                'attachments'         => (array)  ($a['attachments'] ?? []),
                            ];
                            $resources['announcement'][$iid] = $this->mkLegacyItem('announcement', $iid, $payload, ['attachments']);
                        }

                        // Do NOT also import as forum
                        break;
                    }

                    // 3) Normal forum path (general, Q&A, etc.)
                    $f = $this->readForumModule($moduleXml);

                    $catId    = (int) ($f['category_id'] ?? 0);
                    $catTitle = (string) ($f['category_title'] ?? '');
                    if ($catId > 0 && !isset($resources['Forum_Category'][$catId])) {
                        $resources['Forum_Category'][$catId] = $this->mkLegacyItem('Forum_Category', $catId, [
                            'id'          => $catId,
                            'cat_title'   => ('' !== $catTitle ? $catTitle : ('Category '.$catId)),
                            'cat_comment' => (string) ($activitySettings['Forum_Category'][$catId]['cat_comment'] ?? ''),
                            'title'       => ('' !== $catTitle ? $catTitle : ('Category '.$catId)),
                            'description' => '',
                        ]);
                        if ($this->debug) { error_log("MBZ[$rid] forum -> created Forum_Category id={$catId} title=".json_encode($catTitle)); }
                    }
                    // Without a category, the restorer uses the general one.
                    $dstCatId = max(0, $catId);
                    $sourceForumId = (int) $this->extractActivitySourceMeta($moduleXml)['source_id'];

                    $fid = $this->nextId($resources['forum']);
                    $resources['forum'][$fid] = $this->mkLegacyItem('forum', $fid, array_merge([
                        'id'             => $fid,
                        'forum_title'    => (string) ($f['name'] ?? 'Forum'),
                        'forum_comment'  => (string) ($f['description'] ?? ''),
                        'forum_category' => $dstCatId,
                        'default_view'   => 'flat',
                        'source_id'      => $sourceForumId > 0 ? $sourceForumId : $fid,
                    ], $activitySettings['forum'][$sourceForumId] ?? []));

                    $forumContent = $this->readForumDiscussions($moduleXml, $fid);
                    foreach ($forumContent['threads'] as $threadId => $threadPayload) {
                        $resources['thread'][$threadId] = $this->mkLegacyItem('thread', (int) $threadId, array_merge($threadPayload, $activitySettings['thread'][$threadId] ?? []));
                    }
                    foreach ($forumContent['posts'] as $postId => $postPayload) {
                        $resources['post'][$postId] = $this->mkLegacyItem('post', (int) $postId, $postPayload);
                    }

                    if ($this->debug) {
                        error_log(
                            "MBZ[$rid] forum -> forum id={$fid} category={$dstCatId} title="
                            .json_encode($resources['forum'][$fid]->forum_title)
                        );
                        error_log(
                            "MBZ[$rid] forum -> threads=".\count($forumContent['threads'])
                            ." posts=".\count($forumContent['posts'])
                        );
                    }

                    if ($sectionId > 0 && isset($lpMap[$sectionId])) {
                        $lpMap[$sectionId]['items'][] = [
                            'item_type' => 'forum',
                            'ref'       => $fid,
                            'title'     => $f['name'] ?? 'Forum',
                        ];
                        if ($this->debug) { error_log("MBZ[$rid] forum -> LP section={$sectionId} add forum ref={$fid}"); }
                    }
                    break;
                }

                case 'url': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }
                    $u = $this->readUrlModule($moduleXml);
                    $urlVal = trim((string) ($u['url'] ?? ''));
                    if ('' === $urlVal) { if ($this->debug) { error_log("MBZ[$rid] url -> empty url, skip"); } break; }

                    $catId    = (int) ($u['category_id'] ?? 0);
                    $catTitle = (string) ($u['category_title'] ?? '');
                    if ($catId > 0 && !isset($resources['Link_Category'][$catId])) {
                        $resources['Link_Category'][$catId] = $this->mkLegacyItem('Link_Category', $catId, [
                            'id'          => $catId,
                            'title'       => ('' !== $catTitle ? $catTitle : ('Category '.$catId)),
                            'description' => (string) ($activitySettings['Link_Category'][$catId]['description'] ?? ''),
                        ]);
                        if ($this->debug) { error_log("MBZ[$rid] url -> created Link_Category id={$catId} title=".json_encode($catTitle)); }
                    }

                    $lid       = $this->nextId($resources['link']);
                    $linkTitle = ($u['name'] ?? '') !== '' ? (string) $u['name'] : $urlVal;

                    $sourceLinkId = (int) ($u['source_id'] ?? 0);

                    $resources['link'][$lid] = $this->mkLegacyItem('link', $lid, [
                        'id' => $lid,
                        'source_id' => $sourceLinkId > 0 ? $sourceLinkId : $lid,
                        'source_activity_id' => (int) ($u['source_activity_id'] ?? 0),
                        'source_moduleid' => (int) ($u['source_moduleid'] ?? 0),
                        'title' => $linkTitle,
                        'description' => (string) ($activitySettings['link'][$sourceLinkId]['description'] ?? $u['description'] ?? ''),
                        'url' => $urlVal,
                        'target' => (string) ($activitySettings['link'][$sourceLinkId]['target'] ?? ''),
                        'category_id' => $catId,
                        'on_homepage' => false,
                    ]);
                    if ($this->debug) { error_log("MBZ[$rid] url -> link id={$lid} url=".json_encode($urlVal)); }

                    if ($sectionId > 0 && isset($lpMap[$sectionId])) {
                        $lpMap[$sectionId]['items'][] = [
                            'item_type' => 'link',
                            'ref'       => $lid,
                            'title'     => $linkTitle,
                        ];
                        if ($this->debug) { error_log("MBZ[$rid] url -> LP section={$sectionId} add link ref={$lid}"); }
                    }
                    break;
                }

                case 'scorm': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }
                    $sc = $this->readScormModule($moduleXml);
                    $sid = $this->nextId($resources['scorm_documents']);

                    $resources['scorm_documents'][$sid] = $this->mkLegacyItem('scorm_documents', $sid, [
                        'id'    => $sid,
                        'title' => (string) ($sc['name'] ?? 'SCORM package'),
                    ]);
                    $resources['scorm'][$sid] = $resources['scorm_documents'][$sid];
                    if ($this->debug) { error_log("MBZ[$rid] scorm -> scorm_documents id={$sid}"); }

                    if ($sectionId > 0 && isset($lpMap[$sectionId])) {
                        $lpMap[$sectionId]['items'][] = [
                            'item_type' => 'scorm',
                            'ref'       => $sid,
                            'title'     => $sc['name'] ?? 'SCORM package',
                        ];
                        if ($this->debug) { error_log("MBZ[$rid] scorm -> LP section={$sectionId} add scorm ref={$sid}"); }
                    }
                    break;
                }

                case 'quiz': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }
                    if ($hasQuizMeta) {
                        $peekTitle = $this->peekQuizTitle($moduleXml);
                        if ($sectionId > 0 && isset($lpMap[$sectionId])) {
                            $lpMap[$sectionId]['items'][] = [
                                'item_type' => 'quiz',
                                'ref'       => null,
                                'title'     => $peekTitle ?? 'Quiz',
                            ];
                            if ($this->debug) { error_log("MBZ[$rid] quiz(meta) -> LP section={$sectionId} add quiz (ref=null) title=".json_encode($peekTitle ?? 'Quiz')); }
                        }
                        $skippedQuizXml++;
                        if ($this->debug) { error_log("MBZ[$rid] quiz(meta) skipping heavy XML (skipped={$skippedQuizXml})"); }
                        break;
                    }

                    [$quiz, $questions] = $this->readQuizModule($workDir, $dir, $moduleXml);
                    if (!empty($quiz)) {
                        $qid = $this->nextId($resources['quizzes']);
                        $resources['quizzes'][$qid] = $this->mkLegacyItem('quizzes', $qid, $quiz);
                        if ($this->debug) { error_log("MBZ[$rid] quiz -> quizzes id={$qid} title=".json_encode($quiz['name'] ?? 'Quiz')); }
                        if ($sectionId > 0 && isset($lpMap[$sectionId])) {
                            $lpMap[$sectionId]['items'][] = [
                                'item_type' => 'quiz',
                                'ref'       => $qid,
                                'title'     => $quiz['name'] ?? 'Quiz',
                            ];
                            if ($this->debug) { error_log("MBZ[$rid] quiz -> LP section={$sectionId} add quiz ref={$qid}"); }
                        }
                        foreach ($questions as $q) {
                            $qqid = $this->nextId($resources['quiz_question']);
                            $resources['quiz_question'][$qqid] = $this->mkLegacyItem('quiz_question', $qqid, $q);
                        }
                        if ($this->debug) { error_log("MBZ[$rid] quiz -> quiz_question added=".count($questions)); }
                    }
                    break;
                }

                case 'survey':
                case 'feedback': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }

                    $parsed = $this->readSurveyMetaActivity($workDir, $dir);
                    $fromChamiloMeta = !empty($parsed);
                    if (!$fromChamiloMeta) {
                        $parsed = $this->readSurveyModule($moduleXml, $modName);
                    }

                    $surveyData = (array) ($parsed['survey'] ?? []);
                    $surveyQuestions = (array) ($parsed['questions'] ?? []);

                    if (!empty($surveyData)) {
                        $sid = $this->nextId($resources['surveys']);

                        $questionIds = [];
                        foreach ($surveyQuestions as $q) {
                            $legacyQid = $this->nextId($resources['survey_question']);
                            $q['survey_id'] = $sid;

                            $resources['survey_question'][$legacyQid] = $this->mkLegacyItem(
                                'survey_question',
                                $legacyQid,
                                $q,
                                ['answers']
                            );
                            $questionIds[] = $legacyQid;
                        }

                        $surveyData['question_ids'] = $questionIds;

                        $resources['surveys'][$sid] = $this->mkLegacyItem(
                            'surveys',
                            $sid,
                            $surveyData,
                            ['question_ids']
                        );

                        if ($this->debug) {
                            error_log(
                                "MBZ[$rid] {$modName} -> surveys id={$sid} questions=".count($questionIds)
                                .' source='.($fromChamiloMeta ? 'chamilo-meta' : 'moodle-xml')
                            );
                        }

                        if ($sectionId > 0 && isset($lpMap[$sectionId])) {
                            $lpMap[$sectionId]['items'][] = [
                                'item_type' => 'survey',
                                'ref'       => $sid,
                                'title'     => $surveyData['title'] ?? $surveyData['name'] ?? ucfirst($modName),
                            ];
                            if ($this->debug) {
                                error_log("MBZ[$rid] {$modName} -> LP section={$sectionId} add survey ref={$sid}");
                            }
                        }
                    }

                    break;
                }

                case 'assign': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }
                    $w = $this->readAssignModule($moduleXml);
                    if (!empty($w)) {
                        $wid = $this->nextId($resources['works']);
                        $resources['works'][$wid] = $this->mkLegacyItem('works', $wid, $w);
                        $resources['works'][$wid]->params = $activitySettings['work'][$w['source_id']] ?? [];
                        if ($this->debug) { error_log("MBZ[$rid] assign -> works id={$wid}"); }
                        if ($sectionId > 0 && isset($lpMap[$sectionId])) {
                            $lpMap[$sectionId]['items'][] = [
                                'item_type' => 'works',
                                'ref'       => $wid,
                                'title'     => $w['name'] ?? 'Assignment',
                            ];
                            if ($this->debug) { error_log("MBZ[$rid] assign -> LP section={$sectionId} add works ref={$wid}"); }
                        }
                    }
                    break;
                }

                case 'glossary': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }
                    $g = $this->readGlossaryModule($moduleXml);
                    $added = 0;
                    foreach ((array) ($g['entries'] ?? []) as $term) {
                        $title = (string) ($term['concept'] ?? '');
                        if ($title === '') { continue; }
                        $descHtml = $this->wrapHtmlIfNeeded((string) ($term['definition'] ?? ''), $title);
                        $gid = $this->nextId($resources['glossary']);
                        $resources['glossary'][$gid] = $this->mkLegacyItem('glossary', $gid, [
                            'id'          => $gid,
                            'title'       => $title,
                            'description' => $descHtml,
                            'category'    => (string) ($term['category'] ?? ''),
                            'approved'    => (int) ($term['approved'] ?? 1),
                            'aliases'     => (array) ($term['aliases'] ?? []),
                            'userid'      => (int) ($term['userid'] ?? 0),
                            'timecreated' => (int) ($term['timecreated'] ?? 0),
                            'timemodified'=> (int) ($term['timemodified'] ?? 0),
                        ]);
                        $added++;
                    }
                    if ($this->debug) { error_log("MBZ[$rid] glossary -> entries added={$added}"); }
                    break;
                }

                case 'wiki': {
                    if (!$moduleXml || !is_file($moduleXml)) { break; }
                    [$meta, $pages] = $this->readWikiModuleFull($moduleXml);
                    $added = 0;
                    if (!empty($pages)) {
                        foreach ($pages as $p) {
                            $payload = [
                                'pageId'  => (int) $p['id'],
                                'reflink' => (string) ($p['reflink'] ?? $this->slugify((string)$p['title'])),
                                'title'   => (string) $p['title'],
                                'content' => (string) $this->wrapHtmlIfNeeded($this->rewritePluginfileBasic((string)($p['content'] ?? ''), 'wiki'), (string)$p['title']),
                                'userId'  => (int) ($p['userid'] ?? 0),
                                'groupId' => 0,
                                'dtime'   => gmdate('Y-m-d H:i:s', (int) ($p['timemodified'] ?? time())),
                                'progress'=> '',
                                'version' => (int) ($p['version'] ?? 1),
                                'source_id'       => (int) $p['id'],
                                'source_moduleid' => (int) ($meta['moduleid'] ?? 0),
                                'source_sectionid'=> (int) ($meta['sectionid'] ?? 0),
                            ];
                            $wkid = $this->nextId($resources['wiki']);
                            $resources['wiki'][$wkid] = $this->mkLegacyItem('wiki', $wkid, $payload);
                            $added++;
                        }
                    }
                    if ($this->debug) { error_log("MBZ[$rid] wiki -> pages added={$added}"); }
                    break;
                }

                case 'resource': {
                    // Resource files are imported later through document handling:
                    // - authoritative Chamilo document meta when available
                    // - readDocuments() fallback using resource.xml + inforef.xml
                    if ($this->debug) {
                        error_log(
                            "MBZ[$rid] resource -> deferred to ".
                            ($hasDocumentMeta ? 'document meta' : 'readDocuments fallback')
                        );
                    }
                    break;
                }

                case 'folder': {
                    // Folder files are imported later through document handling:
                    // - authoritative Chamilo document meta when available
                    // - readDocuments() fallback for mod_folder entries from files.xml
                    if ($this->debug) {
                        error_log(
                            "MBZ[$rid] folder -> deferred to ".
                            ($hasDocumentMeta ? 'document meta' : 'readDocuments fallback')
                        );
                    }
                    break;
                }

                default:
                    if ($this->debug) { error_log("MBZ[$rid] unhandled module {$modName}"); }
                    break;
            }

            if ($this->debug && ($i % 10 === 0)) {
                $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
                error_log("MBZ[$rid] progress.counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            }
        }

        // 8) Documents: prefer Chamilo sidecar document tree, fallback to Moodle files.xml parsing
        $docsFromMeta = $this->tryImportDocumentMeta($workDir, $resources);

        if (!$docsFromMeta) {
            $this->readDocuments($workDir, $mb, $fileIndex, $resources, $lpMap);
            if ($this->debug) {
                $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
                error_log("MBZ[$rid] after.readDocuments fallback counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            }
        } elseif ($this->debug) {
            $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
            error_log("MBZ[$rid] after.tryImportDocumentMeta counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        } else {
            if ($this->debug) {
                $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
                error_log("MBZ[$rid] after.documentMeta counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            }
        }

        $this->linkAssignmentDocuments($resources);

        // 8.1) Import quizzes from meta when present (skipping XML ensured above)
        if ($hasQuizMeta) {
            $this->tryImportQuizMeta($workDir, $resources);
            if ($this->debug) {
                $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
                error_log("MBZ[$rid] after.quizMeta counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            }
        }

        // 8.2) Prefer LP meta; otherwise fallback to sections
        $lpFromMeta = false;
        if ($hasLpMeta) {
            $lpFromMeta = $this->tryImportLearnpathMeta($workDir, $resources);
            if ($this->debug) {
                error_log("MBZ[$rid] lpFromMeta=".($lpFromMeta?1:0));
                $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
                error_log("MBZ[$rid] after.lpMeta counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
            }
        }

        // 8.3) Thematic meta (authoritative)
        $this->tryImportThematicMeta($workDir, $resources);
        if ($this->debug) {
            $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
            error_log("MBZ[$rid] after.thematicMeta counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }

        // 8.4) Attendance meta (authoritative)
        $this->tryImportAttendanceMeta($workDir, $resources);
        if ($this->debug) {
            $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
            error_log("MBZ[$rid] after.attendanceMeta counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }

        // 8.5) Gradebook meta (authoritative)
        $this->tryImportGradebookMeta($workDir, $resources);
        if ($this->debug) {
            $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
            error_log("MBZ[$rid] after.gradebookMeta counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }

        // 8.6) Course-level Chamilo metadata (Moodle path only)
        $this->tryImportCourseIllustrationMeta($workDir, $resources);
        $this->tryImportCourseToolsMeta($workDir, $resources);
        $this->tryImportCourseSettingsMeta($workDir, $resources);
        if ($this->debug) {
            $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
            error_log("MBZ[$rid] after.courseMeta counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }

        // 9) Build learnpaths from sections (fallback only if no meta)
        if (!$lpFromMeta && !empty($lpMap)) {
            $this->backfillLpRefsFromResources($lpMap, $resources, [
                \defined('RESOURCE_QUIZ') ? RESOURCE_QUIZ : 'quiz',
                'quizzes',
                'document',
                'forum',
                'link',
                'scorm',
            ]);

            foreach ($lpMap as $sid => $lp) {
                if (empty($resources['learnpath_category'])) {
                    $catId = $this->nextId($resources['learnpath_category']);
                    $resources['learnpath_category'][$catId] = $this->mkLegacyItem('learnpath_category', $catId, [
                        'id'    => $catId,
                        'name'  => 'Sections',
                        'title' => 'Sections',
                    ]);
                    if ($this->debug) { error_log("MBZ[$rid] lp.category created id={$catId}"); }
                }

                $linked = $this->collectLinkedFromLpItems($lp['items']);
                $lid    = $this->nextId($resources['learnpath']);

                $resources['learnpath'][$lid] = $this->mkLegacyItem(
                    'learnpath',
                    $lid,
                    [
                        'id'          => $lid,
                        'source_id'   => $lid,
                        'name'        => (string) $lp['title'],
                        'title'       => (string) $lp['title'],
                        'lp_type'     => 1,
                        'path'        => '',
                        'description' => '',
                        'category_id' => array_key_first($resources['learnpath_category']),
                    ],
                    ['items','linked_resources']
                );
                $resources['learnpath'][$lid]->items = array_map(
                    static fn (array $i) => [
                        'item_type' => (string) $i['item_type'],
                        'title'     => (string) $i['title'],
                        'path'      => '',
                        'ref'       => $i['ref'] ?? null,
                    ],
                    $lp['items']
                );
                $resources['learnpath'][$lid]->linked_resources = $linked;

                if ($this->debug) { error_log("MBZ[$rid] lp.created id={$lid} name=".json_encode($resources['learnpath'][$lid]->name)); }
            }
        }

        // 10) Course descriptions / tool intro from course meta (safe fallbacks)
        if (!empty($courseMeta['summary'])) {
            $cdId = $this->nextId($resources['course_descriptions']);
            $resources['course_descriptions'][$cdId] = $this->mkLegacyItem('course_descriptions', $cdId, [
                'title'            => 'Course summary',
                'content'          => (string) $courseMeta['summary'],
                'description_type' => 1,
                'progress'         => 0,
                'source_id'        => $cdId,
            ]);

            if (!isset($resources['tool_intro']['course_homepage'])) {
                $resources['tool_intro']['course_homepage'] = $this->mkLegacyItem('tool_intro', 0, [
                    'id'         => 'course_homepage',
                    'title'      => 'Introduction',
                    'intro_text' => (string) $courseMeta['summary'],
                ]);
            }
            if ($this->debug) { error_log("MBZ[$rid] course_meta -> added summary to course_descriptions id={$cdId} and tool_intro[course_homepage]"); }
        }

        // 11) Events (course-level calendar) — optional
        $events = $this->readCourseEvents($workDir);
        foreach ($events as $e) {
            $eid = $this->nextId($resources['events']);
            $e = array_merge($e, $activitySettings['calendar_event'][$e['source_id']] ?? []);
            $resources['events'][$eid] = $this->mkLegacyItem('events', $eid, $e, ['attachments']);
        }
        if ($this->debug) { error_log("MBZ[$rid] events.added count=".count($events)); }

        $resources = $this->canonicalizeResourceBags($resources);
        if ($this->debug) {
            $counts = array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources);
            error_log("MBZ[$rid] final.counts ".json_encode($counts, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        }

        // 12) Compose Course snapshot
        $course = new Course();
        $course->resources   = $resources;
        $course->backup_path = $workDir;

        // 13) Meta: "metaexport" + derived moodle meta
        $meta = [
            'import_source' => 'moodle',
            'generated_at'  => date('c'),
            'moodle'        => [
                'fullname'  => (string) ($courseMeta['fullname'] ?? ''),
                'shortname' => (string) ($courseMeta['shortname'] ?? ''),
                'idnumber'  => (string) ($courseMeta['idnumber'] ?? ''),
                'startdate' => (int)    ($courseMeta['startdate'] ?? 0),
                'enddate'   => (int)    ($courseMeta['enddate'] ?? 0),
                'format'    => (string) ($courseMeta['format'] ?? ''),
                'language'  => (string) ($courseMeta['language'] ?? ''),
            ],
        ];

        // Merge metaexport JSON if present (export_meta.json | meta_export.json)
        $meta = $this->mergeMetaExportIfPresent($workDir, $meta); // NEW

        $course->meta = $meta;
        $course->resources['__meta'] = $meta;

        // 14) Optional course basic info
        if (property_exists($course, 'code')) {
            $course->code = (string) Container::getCidReqHelper()->getDoctrineCourseEntity()?->getCode();
        }
        if (property_exists($course, 'type')) {
            $course->type = 'partial';
        }
        if (property_exists($course, 'encoding')) {
            $course->encoding = 'UTF-8';
        }

        if ($this->debug) {
            error_log('MOODLE_IMPORT: resources='.json_encode(
                    array_map(static fn ($b) => \is_array($b) ? \count($b) : 0, $resources),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ));
            error_log('MOODLE_IMPORT: backup_path='.$course->backup_path);
            if (property_exists($course, 'code') && property_exists($course, 'encoding')) {
                error_log('MOODLE_IMPORT: course_code='.$course->code.' encoding='.$course->encoding);
            }
            error_log("MBZ[$rid] DONE buildLegacyCourseFromMoodleArchive");
        }

        return $course;
    }


    private function extractToTemp(string $archivePath): array
    {
        $base = rtrim(sys_get_temp_dir(), '/').'/moodle_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
        if (!@mkdir($base, 0775, true)) {
            throw new RuntimeException('Cannot create temp dir');
        }

        // Format comes from the magic bytes. A .mbz may be gzip tar or a legacy
        // zip, and an upload may have been stored under a .zip name either way.
        BackupArchive::extract($archivePath, $base);

        if (!is_file($base.'/moodle_backup.xml')) {
            throw new RuntimeException('Not a Moodle backup (moodle_backup.xml missing)');
        }

        return [$base];
    }

    private function loadXml(string $path): DOMDocument
    {
        $xml = @file_get_contents($path);
        if (false === $xml || '' === $xml) {
            throw new RuntimeException('Cannot read XML: '.$path);
        }
        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = false;
        if (!@$doc->loadXML($xml, LIBXML_NONET)) {
            throw new RuntimeException('Invalid XML: '.$path);
        }

        return $doc;
    }

    /**
     * Build an index from files.xml.
     * Returns ['byId' => [id => row], 'byHash' => [hash => row]].
     * Each row contains: id, hash, filename, filepath, component, filearea, mimetype, filesize, contextid, blob(abs path).
     */
    private function buildFileIndex(string $filesXmlPath, string $workDir): array
    {
        $doc = $this->loadXml($filesXmlPath);
        $xp = new DOMXPath($doc);

        $byId = [];
        $byHash = [];

        foreach ($xp->query('//file') as $f) {
            /** @var DOMElement $f */
            $id = (int) ($f->getAttribute('id') ?? 0);
            $hash = (string) ($f->getElementsByTagName('contenthash')->item(0)?->nodeValue ?? '');
            if ('' === $hash) {
                continue;
            }

            $name = basename(str_replace('\\', '/', (string) ($f->getElementsByTagName('filename')->item(0)?->nodeValue ?? '')));
            $fp = (string) ($f->getElementsByTagName('filepath')->item(0)?->nodeValue ?? '/');
            $comp = (string) ($f->getElementsByTagName('component')->item(0)?->nodeValue ?? '');
            $fa = (string) ($f->getElementsByTagName('filearea')->item(0)?->nodeValue ?? '');
            $mime = (string) ($f->getElementsByTagName('mimetype')->item(0)?->nodeValue ?? '');
            $size = (int) ($f->getElementsByTagName('filesize')->item(0)?->nodeValue ?? 0);
            $ctx = (int) ($f->getElementsByTagName('contextid')->item(0)?->nodeValue ?? 0);

            $blob = $this->contentHashPath($workDir, $hash);

            $row = [
                'id' => $id,
                'hash' => $hash,
                'filename' => $name,
                'filepath' => $fp,
                'component' => $comp,
                'filearea' => $fa,
                'mimetype' => $mime,
                'filesize' => $size,
                'contextid' => $ctx,
                'blob' => $blob,
            ];

            if ($id > 0) {
                $byId[$id] = $row;
            }
            $byHash[$hash] = $row;
        }

        return ['byId' => $byId, 'byHash' => $byHash];
    }

    private function readSections(DOMXPath $xp): array
    {
        $out = [];
        foreach ($xp->query('//section') as $s) {
            /** @var DOMElement $s */
            $id = (int) ($s->getElementsByTagName('sectionid')->item(0)?->nodeValue ?? 0);
            if ($id <= 0) {
                $id = (int) ($s->getElementsByTagName('number')->item(0)?->nodeValue
                    ?? $s->getElementsByTagName('id')->item(0)?->nodeValue
                    ?? 0);
            }
            $name = (string) ($s->getElementsByTagName('name')->item(0)?->nodeValue ?? '');
            $summary = (string) ($s->getElementsByTagName('summary')->item(0)?->nodeValue ?? '');
            if ($id > 0) {
                $out[$id] = ['id' => $id, 'name' => $name, 'summary' => $summary];
            }
        }

        return $out;
    }

    private function sectionsToLearnpaths(array $sections): array
    {
        $map = [];
        foreach ($sections as $sid => $s) {
            $title = $s['name'] ?: ('Section '.$sid);
            $map[(int) $sid] = [
                'title' => $title,
                'items' => [],
            ];
        }

        return $map;
    }

    private function readHtmlModule(string $xmlPath, string $type): array
    {
        $doc = $this->loadXml($xmlPath);
        $xp = new DOMXPath($doc);

        $name = (string) ($xp->query('//name')->item(0)?->nodeValue ?? ucfirst($type));

        // The intro of a page is only its summary, and it is usually empty.
        $content = (string) $xp->query('//content')->item(0)?->nodeValue;
        if ('' === trim($content)) {
            $content = (string) $xp->query('//intro')->item(0)?->nodeValue;
        }

        // NEW: normalize @@PLUGINFILE@@ placeholders so local files resolve
        $content = $this->normalizePluginfileContent($content);

        return [
            'name' => $name,
            'content' => $content,
            'slug' => $this->slugify($name),
        ];
    }

    private function readForumModule(string $xmlPath): array
    {
        $doc = $this->loadXml($xmlPath);
        $xp = new DOMXPath($doc);

        $name = trim((string) ($xp->query('//forum/name')->item(0)?->nodeValue ?? ''));
        $description = (string) ($xp->query('//forum/intro')->item(0)?->nodeValue ?? '');
        $type = trim((string) ($xp->query('//forum/type')->item(0)?->nodeValue ?? 'general'));

        $catId = 0;
        $catTitle = '';
        if (preg_match('/CHAMILO2:forum_category_id:(\d+)/', $description, $m)) {
            $catId = (int) $m[1];
        }
        if (preg_match('/CHAMILO2:forum_category_title:([^\-]+?)\s*-->/u', $description, $m)) {
            $catTitle = trim($m[1]);
        }

        return [
            'name' => ('' !== $name ? $name : 'Forum'),
            'description' => $this->withoutChamiloComments($description),
            'type' => ('' !== $type ? $type : 'general'),
            'category_id' => $catId,
            'category_title' => $catTitle,
        ];
    }

    /**
     * Settings written by CourseMetaExport, by type of resource and id in the source course.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function readActivitySettings(string $workDir): array
    {
        $file = rtrim($workDir, '/').'/chamilo/course/activities.json';
        $rows = is_file($file) ? ($this->readJsonFile($file)['activities'] ?? null) : null;

        $settings = [];
        foreach (CourseMetaExport::ACTIVITY_SETTINGS as $type => $names) {
            foreach (\is_array($rows[$type] ?? null) ? $rows[$type] : [] as $id => $values) {
                if (!\is_array($values)) {
                    continue;
                }
                $values = array_intersect_key($values, array_flip($names));
                $lists = array_filter([
                    'documents' => array_filter((array) ($values['documents'] ?? []), 'is_string'),
                    'attachments' => $this->readEventAttachments((array) ($values['attachments'] ?? [])),
                ]);
                unset($values['documents'], $values['attachments']);
                $settings[$type][(int) $id] = array_filter($values, 'is_scalar') + $lists;
            }
        }

        return $settings;
    }

    /**
     * @return array<int, true> ids in the source course of the documents that have their file in the backup
     */
    private function readDocumentsWithFile(string $workDir): array
    {
        $file = rtrim($workDir, '/').'/chamilo/document/index.json';
        $rows = is_file($file) ? ($this->readJsonFile($file)['documents'] ?? null) : null;

        $ids = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $hash = \is_array($row) && \is_string($row['contenthash'] ?? null) ? $row['contenthash'] : '';
            if ((int) ($row['source_id'] ?? 0) > 0 && '' !== $hash && is_file($this->contentHashPath($workDir, $hash))) {
                $ids[(int) $row['source_id']] = true;
            }
        }

        return $ids;
    }

    /**
     * @return list<array{path: string, filename: string, comment: string}>
     */
    private function readEventAttachments(array $rows): array
    {
        $attachments = [];
        foreach ($rows as $row) {
            $path = \is_array($row) && \is_string($row['path'] ?? null) ? $row['path'] : '';
            $filename = \is_array($row) && \is_string($row['filename'] ?? null) ? basename(str_replace('\\', '/', $row['filename'])) : '';
            if ('' === $filename || !preg_match('#^chamilo/calendar_event/\d+$#D', $path)) {
                continue;
            }
            $attachments[] = ['path' => $path, 'filename' => $filename, 'comment' => \is_string($row['comment'] ?? null) ? $row['comment'] : ''];
        }

        return $attachments;
    }

    /**
     * The backup names the documents of an assignment by their uuid: change it for their place in this backup.
     */
    private function linkAssignmentDocuments(array $resources): void
    {
        $documents = [];
        foreach ((array) ($resources['document'] ?? []) as $id => $document) {
            $uuid = (string) ($document->resource_node_uuid ?? '');
            if ('' !== $uuid) {
                $documents[$uuid] = (int) $id;
            }
        }
        foreach ((array) ($resources['works'] ?? []) as $work) {
            if (isset($work->params['documents'])) {
                $work->params['documents'] = array_values(array_intersect_key($documents, array_flip($work->params['documents'])));
            }
        }
    }

    private function withoutChamiloComments(string $html): string
    {
        return rtrim((string) preg_replace('/\s*<!--\s*CHAMILO2:.*?-->/su', '', $html));
    }

    /**
     * Read Moodle forum discussions/posts into the legacy buckets consumed by CourseRestorer.
     *
     * The discussion and post ids are preserved because Gradebook metadata stores the source
     * thread iid and restore_gradebook() needs that source id to resolve the destination thread.
     *
     * @return array{threads: array<int, array<string, mixed>>, posts: array<int, array<string, mixed>>}
     */
    private function readForumDiscussions(string $xmlPath, int $forumResourceId): array
    {
        $doc = $this->loadXml($xmlPath);
        $xp = new DOMXPath($doc);

        $threads = [];
        $posts = [];

        foreach ($xp->query('//forum/discussions/discussion') as $discussion) {
            if (!$discussion instanceof DOMElement) {
                continue;
            }

            $threadId = (int) $discussion->getAttribute('id');
            if ($threadId <= 0) {
                continue;
            }

            $threadTitle = trim((string) ($discussion->getElementsByTagName('name')->item(0)?->nodeValue ?? ''));
            if ('' === $threadTitle) {
                $threadTitle = 'Discussion '.$threadId;
            }

            $threadTimestamp = (int) ($discussion->getElementsByTagName('timemodified')->item(0)?->nodeValue ?? 0);
            if ($threadTimestamp <= 0) {
                $threadTimestamp = time();
            }

            $threads[$threadId] = [
                'title' => $threadTitle,
                'thread_title' => $threadTitle,
                'forum_id' => $forumResourceId,
                'thread_date' => gmdate('Y-m-d H:i:s', $threadTimestamp),
                'thread_sticky' => (int) ($discussion->getElementsByTagName('pinned')->item(0)?->nodeValue ?? 0),
                'thread_title_qualify' => '',
                'thread_qualify_max' => 0.0,
                'thread_weight' => 0.0,
                'thread_peer_qualify' => 0,
            ];

            foreach ($discussion->getElementsByTagName('post') as $post) {
                if (!$post instanceof DOMElement) {
                    continue;
                }

                $postId = (int) $post->getAttribute('id');
                if ($postId <= 0) {
                    continue;
                }

                $postTitle = trim((string) ($post->getElementsByTagName('subject')->item(0)?->nodeValue ?? ''));
                if ('' === $postTitle) {
                    $postTitle = 'Post '.$postId;
                }

                $postTimestamp = (int) ($post->getElementsByTagName('created')->item(0)?->nodeValue ?? 0);
                if ($postTimestamp <= 0) {
                    $postTimestamp = (int) ($post->getElementsByTagName('modified')->item(0)?->nodeValue ?? 0);
                }
                if ($postTimestamp <= 0) {
                    $postTimestamp = $threadTimestamp;
                }

                $posts[$postId] = [
                    'title' => $postTitle,
                    'post_title' => $postTitle,
                    'post_text' => (string) ($post->getElementsByTagName('message')->item(0)?->nodeValue ?? ''),
                    'thread_id' => $threadId,
                    'forum_id' => $forumResourceId,
                    'post_notification' => 0,
                    'visible' => 1,
                    'status' => CForumPost::STATUS_VALIDATED,
                    'post_parent_id' => (int) (
                        $post->getElementsByTagName('parent')->item(0)?->nodeValue ?? 0
                    ),
                    'poster_id' => (int) (
                        $post->getElementsByTagName('userid')->item(0)?->nodeValue ?? 0
                    ),
                    'post_date' => gmdate('Y-m-d H:i:s', $postTimestamp),
                ];
            }
        }

        return [
            'threads' => $threads,
            'posts' => $posts,
        ];
    }

    private function readUrlModule(string $xmlPath): array
    {
        $doc = $this->loadXml($xmlPath);
        $xp = new DOMXPath($doc);
        $meta = $this->extractActivitySourceMeta($xmlPath);
        $name = trim($xp->query('//url/name')->item(0)?->nodeValue ?? '');
        $url = trim($xp->query('//url/externalurl')->item(0)?->nodeValue ?? '');
        $intro = (string) ($xp->query('//url/intro')->item(0)?->nodeValue ?? '');

        $catId = 0;
        $catTitle = '';
        if (preg_match('/CHAMILO2:link_category_id:(\d+)/', $intro, $m)) {
            $catId = (int) $m[1];
        }
        if (preg_match('/CHAMILO2:link_category_title:([^\-]+?)\s*-->/u', $intro, $m)) {
            $catTitle = trim($m[1]);
        }

        return [
            'name' => $name,
            'url' => $url,
            // The description of a link is shown as plain text
            'description' => trim(html_entity_decode(strip_tags($intro), ENT_QUOTES)),
            'category_id' => $catId,
            'category_title' => $catTitle,
            'source_id' => (int) ($meta['source_id'] ?? 0),
            'source_activity_id' => (int) ($meta['activity_id'] ?? 0),
            'source_moduleid' => (int) ($meta['module_id'] ?? 0),
        ];
    }

    private function readScormModule(string $xmlPath): array
    {
        $doc = $this->loadXml($xmlPath);
        $xp = new DOMXPath($doc);

        return [
            'name' => (string) ($xp->query('//name')->item(0)?->nodeValue ?? 'SCORM'),
        ];
    }

    private function collectLinkedFromLpItems(array $items): array
    {
        $map = [
            'document' => 'document',
            'video' => 'document',
            'forum' => 'forum',
            'url' => 'link',
            'link' => 'link',
            'weblink' => 'link',
            'work' => 'works',
            'assignment' => 'works',
            'student_publication' => 'works',
            'quiz' => 'quiz',
            'exercise' => 'quiz',
            'survey' => 'survey',
            'scorm' => 'scorm',
        ];

        $out = [];
        foreach ($items as $i) {
            $t = (string) ($i['item_type'] ?? '');
            $r = $i['path'] ?? ($i['identifierref'] ?? ($i['ref'] ?? null));
            if ('' === $t || null === $r) {
                continue;
            }
            $bag = $map[$t] ?? $t;
            $out[$bag] ??= [];
            $out[$bag][] = (int) $r;
        }

        return $out;
    }

    private function nextId(array $bucket): int
    {
        $max = 0;
        foreach ($bucket as $k => $_) {
            $i = is_numeric($k) ? (int) $k : 0;
            if ($i > $max) {
                $max = $i;
            }
        }

        return $max + 1;
    }

    private function slugify(string $s): string
    {
        // The slug becomes a wiki reflink, whose column holds 255 characters,
        // and CJK titles slug to several characters per character.
        $slug = rtrim(substr(DownloadFilenameHelper::slug($s, 'item'), 0, 255), '-');

        return '' !== $slug ? $slug : 'item';
    }

    private function wrapHtmlIfNeeded(string $content, string $title = 'Page'): string
    {
        $trim = ltrim($content);
        $looksHtml = str_contains(strtolower(substr($trim, 0, 200)), '<html')
            || str_contains(strtolower(substr($trim, 0, 200)), '<!doctype');

        if ($looksHtml) {
            return $content;
        }

        return "<!doctype html>\n<html><head><meta charset=\"utf-8\"><title>".
            htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').
            "</title></head><body>\n".$content."\n</body></html>";
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create directory: '.$dir);
        }
    }

    /**
     * Resolve physical path for a given contenthash.
     * Our exporter writes blobs in: files/<first two letters of hash>/<hash>.
     */
    private function contentHashPath(string $workDir, string $hash): string
    {
        $h = trim($hash);
        if ('' === $h || \strlen($h) < 2) {
            return $this->confineToWorkDir($workDir, $workDir.'/files/'.$h);
        }

        // export convention: files/<two first letters>/<full-hash>
        return $this->confineToWorkDir($workDir, $workDir.'/files/'.substr($h, 0, 2).'/'.$h);
    }

    /**
     * Resolve a candidate source path and confirm it stays inside the extraction root.
     *
     * Returns the canonical path only when it points to an existing readable file located
     * inside $workDir. Rejects ../ traversal, absolute paths and symlinks that resolve
     * outside the work directory, which a crafted backup can plant in import metadata
     * (asset_relpath, contenthash, manifest paths). Returns '' on any rejection, so every
     * caller's is_file() guard keeps treating an escaping path as a missing file.
     */
    private function confineToWorkDir(string $workDir, string $candidate): string
    {
        $rootReal = realpath($workDir);
        if (false === $rootReal) {
            return '';
        }

        $real = realpath($candidate);
        if (false === $real) {
            return '';
        }

        if ($real !== $rootReal && !str_starts_with($real, rtrim($rootReal, '/').'/')) {
            return '';
        }

        return $real;
    }

    /**
     * Fast-path: persist only Links (and Link Categories) from a Moodle backup
     * directly with Doctrine entities. This bypasses the generic Restorer so we
     * avoid ResourceType#tool and UserAuthSource#url cascade issues.
     *
     * @return array{categories:int,links:int}
     */
    public function restoreLinks(
        string $archivePath,
        EntityManagerInterface $em,
        int $courseRealId,
        int $sessionId = 0,
        ?object $courseArg = null
    ): array {
        // Resolve parent entities
        /** @var CourseEntity|null $course */
        $course = $em->getRepository(CourseEntity::class)->find($courseRealId);
        if (!$course) {
            throw new RuntimeException('Destination course entity not found (real_id='.$courseRealId.')');
        }

        /** @var SessionEntity|null $session */
        $session = $sessionId > 0
            ? $em->getRepository(SessionEntity::class)->find($sessionId)
            : null;

        // Fast-path: use filtered snapshot if provided (import/resources selection)
        if ($courseArg && isset($courseArg->resources) && \is_array($courseArg->resources)) {
            $linksBucket = (array) ($courseArg->resources['link'] ?? []);
            $catsBucket = (array) ($courseArg->resources['Link_Category'] ?? []);

            if (empty($linksBucket)) {
                if ($this->debug) {
                    error_log('MOODLE_IMPORT[restoreLinks]: snapshot has no selected links');
                }

                return ['categories' => 0, 'links' => 0];
            }

            // Build set of category ids actually referenced by selected links
            $usedCatIds = [];
            foreach ($linksBucket as $L) {
                $oldCatId = (int) ($L->category_id ?? 0);
                if ($oldCatId > 0) {
                    $usedCatIds[$oldCatId] = true;
                }
            }

            // Persist only needed categories
            $catMapByOldId = [];
            $newCats = 0;

            foreach ($catsBucket as $oldId => $C) {
                if (!isset($usedCatIds[$oldId])) {
                    continue;
                }

                $cat = (new CLinkCategory())
                    ->setTitle((string) ($C->title ?? ('Category '.$oldId)))
                    ->setDescription((string) ($C->description ?? ''))
                ;

                // Parent & course/session links BEFORE persist (prePersist needs a parent)
                if (method_exists($cat, 'setParent')) {
                    $cat->setParent($course);
                } elseif (method_exists($cat, 'setParentResourceNode') && method_exists($course, 'getResourceNode')) {
                    $cat->setParentResourceNode($course->getResourceNode());
                }
                if (method_exists($cat, 'addCourseLink')) {
                    $cat->addCourseLink($course, $session);
                }

                $em->persist($cat);
                $catMapByOldId[(int) $oldId] = $cat;
                $newCats++;
            }
            if ($newCats > 0) {
                $em->flush();
            }

            // Persist selected links
            $newLinks = 0;
            foreach ($linksBucket as $L) {
                $url = trim((string) ($L->url ?? ''));
                if ('' === $url) {
                    continue;
                }

                $title = (string) ($L->title ?? '');
                if ('' === $title) {
                    $title = $url;
                }

                $link = (new CLink())
                    ->setUrl($url)
                    ->setTitle($title)
                    ->setDescription((string) ($L->description ?? ''))
                    ->setTarget((string) ($L->target ?? ''))
                ;

                if (method_exists($link, 'setParent')) {
                    $link->setParent($course);
                } elseif (method_exists($link, 'setParentResourceNode') && method_exists($course, 'getResourceNode')) {
                    $link->setParentResourceNode($course->getResourceNode());
                }
                if (method_exists($link, 'addCourseLink')) {
                    $link->addCourseLink($course, $session);
                }

                $oldCatId = (int) ($L->category_id ?? 0);
                if ($oldCatId > 0 && isset($catMapByOldId[$oldCatId])) {
                    $link->setCategory($catMapByOldId[$oldCatId]);
                }

                $em->persist($link);
                $newLinks++;
            }

            $em->flush();

            if ($this->debug) {
                error_log('MOODLE_IMPORT[restoreLinks]: persisted (snapshot)='.
                    json_encode(['cats' => $newCats, 'links' => $newLinks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }

            return ['categories' => $newCats, 'links' => $newLinks];
        }

        // Extract & open main XML
        [$workDir] = $this->extractToTemp($archivePath);

        $mbx = $workDir.'/moodle_backup.xml';
        if (!is_file($mbx)) {
            throw new RuntimeException('Not a Moodle backup (moodle_backup.xml missing)');
        }
        $mbDoc = $this->loadXml($mbx);
        $mb = new DOMXPath($mbDoc);

        // Collect URL activities -> { name, url, category hints }
        $links = [];
        $categories = []; // oldCatId => ['title' => ...]
        foreach ($mb->query('//activity') as $node) {
            /** @var DOMElement $node */
            $modName = (string) ($node->getElementsByTagName('modulename')->item(0)?->nodeValue ?? '');
            if ('url' !== $modName) {
                continue;
            }

            $dir = (string) ($node->getElementsByTagName('directory')->item(0)?->nodeValue ?? '');
            $moduleXml = ('' !== $dir) ? $workDir.'/'.$dir.'/url.xml' : null;
            if (!$moduleXml || !is_file($moduleXml)) {
                if ($this->debug) {
                    error_log('MOODLE_IMPORT[restoreLinks]: skip url (url.xml not found)');
                }

                continue;
            }

            $u = $this->readUrlModule($moduleXml);

            $urlVal = trim((string) ($u['url'] ?? ''));
            if ('' === $urlVal) {
                if ($this->debug) {
                    error_log('MOODLE_IMPORT[restoreLinks]: skip url (empty externalurl)');
                }

                continue;
            }

            $oldCatId = (int) ($u['category_id'] ?? 0);
            $oldCatTitle = (string) ($u['category_title'] ?? '');
            if ($oldCatId > 0 && !isset($categories[$oldCatId])) {
                $categories[$oldCatId] = [
                    'title' => ('' !== $oldCatTitle ? $oldCatTitle : ('Category '.$oldCatId)),
                    'description' => '',
                ];
            }

            $links[] = [
                'name' => (string) ($u['name'] ?? ''),
                'url' => $urlVal,
                'description' => '',
                'target' => '',
                'old_cat_id' => $oldCatId,
            ];
        }

        if ($this->debug) {
            error_log('MOODLE_IMPORT[restoreLinks]: to_persist='.
                json_encode(['cats' => \count($categories), 'links' => \count($links)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        if (empty($links) && empty($categories)) {
            return ['categories' => 0, 'links' => 0];
        }

        // Helper: robustly resolve an IID as int after flush
        $resolveIid = static function ($entity): int {
            // try entity->getIid()
            if (method_exists($entity, 'getIid')) {
                $iid = $entity->getIid();
                if (\is_int($iid)) {
                    return $iid;
                }
                if (is_numeric($iid)) {
                    return (int) $iid;
                }
            }
            // fallback: resource node iid
            if (method_exists($entity, 'getResourceNode')) {
                $node = $entity->getResourceNode();
                if ($node && method_exists($node, 'getIid')) {
                    $nid = $node->getIid();
                    if (\is_int($nid)) {
                        return $nid;
                    }
                    if (is_numeric($nid)) {
                        return (int) $nid;
                    }
                }
            }
            // last resort: primary ID
            if (method_exists($entity, 'getId')) {
                $id = $entity->getId();
                if (\is_int($id)) {
                    return $id;
                }
                if (is_numeric($id)) {
                    return (int) $id;
                }
            }

            return 0;
        };

        // Persist categories first -> flush -> refresh -> map iid
        $catMapByOldId = [];   // oldCatId => CLinkCategory entity
        $iidMapByOldId = [];   // oldCatId => int iid
        $newCats = 0;

        foreach ($categories as $oldId => $payload) {
            $cat = (new CLinkCategory())
                ->setTitle((string) $payload['title'])
                ->setDescription((string) $payload['description'])
            ;

            // Parent & course/session links BEFORE persist (prePersist needs a parent)
            if (method_exists($cat, 'setParent')) {
                $cat->setParent($course);
            } elseif (method_exists($cat, 'setParentResourceNode') && method_exists($course, 'getResourceNode')) {
                $cat->setParentResourceNode($course->getResourceNode());
            }
            if (method_exists($cat, 'addCourseLink')) {
                $cat->addCourseLink($course, $session);
            }

            $em->persist($cat);
            $catMapByOldId[(int) $oldId] = $cat;
            $newCats++;
        }

        // Flush categories to get identifiers assigned
        if ($newCats > 0) {
            $em->flush();
            // Refresh & resolve iid
            foreach ($catMapByOldId as $oldId => $cat) {
                $em->refresh($cat);
                $iidMapByOldId[$oldId] = $resolveIid($cat);
                if ($this->debug) {
                    error_log('MOODLE_IMPORT[restoreLinks]: category persisted {old='.$oldId.', iid='.$iidMapByOldId[$oldId].', title='.$cat->getTitle().'}');
                }
            }
        }

        // Persist links (single flush at the end)
        $newLinks = 0;
        foreach ($links as $L) {
            $url = trim((string) $L['url']);
            if ('' === $url) {
                continue;
            }

            $title = (string) ($L['name'] ?? '');
            if ('' === $title) {
                $title = $url;
            }

            $link = (new CLink())
                ->setUrl($url)
                ->setTitle($title)
                ->setDescription((string) ($L['description'] ?? ''))
                ->setTarget((string) ($L['target'] ?? ''))
            ;

            // Parent & course/session links
            if (method_exists($link, 'setParent')) {
                $link->setParent($course);
            } elseif (method_exists($link, 'setParentResourceNode') && method_exists($course, 'getResourceNode')) {
                $link->setParentResourceNode($course->getResourceNode());
            }
            if (method_exists($link, 'addCourseLink')) {
                $link->addCourseLink($course, $session);
            }

            // Attach category if it existed in Moodle
            $oldCatId = (int) ($L['old_cat_id'] ?? 0);
            if ($oldCatId > 0 && isset($catMapByOldId[$oldCatId])) {
                $link->setCategory($catMapByOldId[$oldCatId]);
            }

            $em->persist($link);
            $newLinks++;
        }

        $em->flush();

        if ($this->debug) {
            error_log('MOODLE_IMPORT[restoreLinks]: persisted='.
                json_encode(['cats' => $newCats, 'links' => $newLinks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return ['categories' => $newCats, 'links' => $newLinks];
    }

    /**
     * Fast-path: persist only Forum Categories and Forums from a Moodle backup,
     * wiring proper parents and course/session links with Doctrine entities.
     *
     * @return array{categories:int,forums:int}
     */
    public function restoreForums(
        string $archivePath,
        EntityManagerInterface $em,
        int $courseRealId,
        int $sessionId = 0,
        ?object $courseArg = null
    ): array {
        /** @var CourseEntity|null $course */
        $course = $em->getRepository(CourseEntity::class)->find($courseRealId);
        if (!$course) {
            throw new RuntimeException('Destination course entity not found (real_id='.$courseRealId.')');
        }

        /** @var SessionEntity|null $session */
        $session = $sessionId > 0
            ? $em->getRepository(SessionEntity::class)->find($sessionId)
            : null;

        // Fast-path: use filtered snapshot if provided (import/resources selection)
        if ($courseArg && isset($courseArg->resources) && \is_array($courseArg->resources)) {
            $forumsBucket = (array) ($courseArg->resources['forum'] ?? []);
            $catsBucket = (array) ($courseArg->resources['Forum_Category'] ?? []);

            if (empty($forumsBucket)) {
                if ($this->debug) {
                    error_log('MOODLE_IMPORT[restoreForums]: snapshot has no selected forums');
                }

                return ['categories' => 0, 'forums' => 0];
            }

            // Categories actually referenced by selected forums
            $usedCatIds = [];
            foreach ($forumsBucket as $F) {
                $oldCatId = (int) ($F->forum_category ?? 0);
                if ($oldCatId > 0) {
                    $usedCatIds[$oldCatId] = true;
                }
            }

            // Persist only needed categories
            $catMapByOldId = [];
            $newCats = 0;
            foreach ($catsBucket as $oldId => $C) {
                if (!isset($usedCatIds[$oldId])) {
                    continue;
                }

                $cat = (new CForumCategory())
                    ->setTitle((string) ($C->cat_title ?? $C->title ?? ('Category '.$oldId)))
                    ->setCatComment((string) ($C->cat_comment ?? $C->description ?? ''))
                    ->setParent($course)
                    ->addCourseLink($course, $session)
                ;
                $em->persist($cat);
                $catMapByOldId[(int) $oldId] = $cat;
                $newCats++;
            }
            if ($newCats > 0) {
                $em->flush();
            }

            // Fallback default category if none referenced
            $defaultCat = null;
            $ensureDefault = function () use (&$defaultCat, $course, $session, $em): CForumCategory {
                if ($defaultCat instanceof CForumCategory) {
                    return $defaultCat;
                }
                $defaultCat = (new CForumCategory())
                    ->setTitle('General')
                    ->setCatComment('')
                    ->setParent($course)
                    ->addCourseLink($course, $session)
                ;
                $em->persist($defaultCat);
                $em->flush();

                return $defaultCat;
            };

            // Persist selected forums
            $newForums = 0;
            foreach ($forumsBucket as $F) {
                $title = (string) ($F->forum_title ?? $F->title ?? 'Forum');
                $comment = (string) ($F->forum_comment ?? $F->description ?? '');

                $dstCategory = null;
                $oldCatId = (int) ($F->forum_category ?? 0);
                if ($oldCatId > 0 && isset($catMapByOldId[$oldCatId])) {
                    $dstCategory = $catMapByOldId[$oldCatId];
                } elseif (1 === \count($catMapByOldId)) {
                    $dstCategory = reset($catMapByOldId);
                } else {
                    $dstCategory = $ensureDefault();
                }

                $forum = (new CForum())
                    ->setTitle($title)
                    ->setForumComment($comment)
                    ->setForumCategory($dstCategory)
                    ->setAllowAttachments(1)
                    ->setAllowNewThreads(1)
                    ->setDefaultView('flat')
                    ->setParent($dstCategory)
                    ->addCourseLink($course, $session)
                ;

                $em->persist($forum);
                $newForums++;
            }

            $em->flush();

            if ($this->debug) {
                error_log('MOODLE_IMPORT[restoreForums]: persisted (snapshot) cats='.$newCats.' forums='.$newForums);
            }

            return ['categories' => $newCats + ($defaultCat ? 1 : 0), 'forums' => $newForums];
        }

        [$workDir] = $this->extractToTemp($archivePath);

        $mbx = $workDir.'/moodle_backup.xml';
        if (!is_file($mbx)) {
            throw new RuntimeException('Not a Moodle backup (moodle_backup.xml missing)');
        }
        $mbDoc = $this->loadXml($mbx);
        $mb = new DOMXPath($mbDoc);

        $forums = [];
        $categories = [];
        foreach ($mb->query('//activity') as $node) {
            /** @var DOMElement $node */
            $modName = (string) ($node->getElementsByTagName('modulename')->item(0)?->nodeValue ?? '');
            if ('forum' !== $modName) {
                continue;
            }

            $dir = (string) ($node->getElementsByTagName('directory')->item(0)?->nodeValue ?? '');
            $moduleXml = ('' !== $dir) ? $workDir.'/'.$dir.'/forum.xml' : null;
            if (!$moduleXml || !is_file($moduleXml)) {
                if ($this->debug) {
                    error_log('MOODLE_IMPORT[restoreForums]: skip (forum.xml not found)');
                }

                continue;
            }

            $f = $this->readForumModule($moduleXml);

            $oldCatId = (int) ($f['category_id'] ?? 0);
            $oldCatTitle = (string) ($f['category_title'] ?? '');
            if ($oldCatId > 0 && !isset($categories[$oldCatId])) {
                $categories[$oldCatId] = [
                    'title' => ('' !== $oldCatTitle ? $oldCatTitle : ('Category '.$oldCatId)),
                    'description' => '',
                ];
            }

            $forums[] = [
                'name' => (string) ($f['name'] ?? 'Forum'),
                'description' => (string) ($f['description'] ?? ''),
                'type' => (string) ($f['type'] ?? 'general'),
                'old_cat_id' => $oldCatId,
            ];
        }

        if ($this->debug) {
            error_log('MOODLE_IMPORT[restoreForums]: found forums='.\count($forums).' cats='.\count($categories));
        }

        if (empty($forums) && empty($categories)) {
            return ['categories' => 0, 'forums' => 0];
        }

        $catMapByOldId = []; // oldCatId => CForumCategory
        $newCats = 0;

        foreach ($categories as $oldId => $payload) {
            $cat = (new CForumCategory())
                ->setTitle((string) $payload['title'])
                ->setCatComment((string) $payload['description'])
                ->setParent($course)
                ->addCourseLink($course, $session)
            ;
            $em->persist($cat);
            $catMapByOldId[(int) $oldId] = $cat;
            $newCats++;
        }
        if ($newCats > 0) {
            $em->flush();
        }

        $defaultCat = null;
        $ensureDefault = function () use (&$defaultCat, $course, $session, $em): CForumCategory {
            if ($defaultCat instanceof CForumCategory) {
                return $defaultCat;
            }
            $defaultCat = (new CForumCategory())
                ->setTitle('General')
                ->setCatComment('')
                ->setParent($course)
                ->addCourseLink($course, $session)
            ;
            $em->persist($defaultCat);
            $em->flush();

            return $defaultCat;
        };

        $newForums = 0;

        foreach ($forums as $F) {
            $title = (string) ($F['name'] ?? 'Forum');
            $comment = (string) ($F['description'] ?? '');

            $dstCategory = null;
            $oldCatId = (int) ($F['old_cat_id'] ?? 0);
            if ($oldCatId > 0 && isset($catMapByOldId[$oldCatId])) {
                $dstCategory = $catMapByOldId[$oldCatId];
            } elseif (1 === \count($catMapByOldId)) {
                $dstCategory = reset($catMapByOldId);
            } else {
                $dstCategory = $ensureDefault();
            }

            $forum = (new CForum())
                ->setTitle($title)
                ->setForumComment($comment)
                ->setForumCategory($dstCategory)
                ->setAllowAttachments(1)
                ->setAllowNewThreads(1)
                ->setDefaultView('flat')
                ->setParent($dstCategory)
                ->addCourseLink($course, $session)
            ;

            $em->persist($forum);
            $newForums++;
        }

        $em->flush();

        if ($this->debug) {
            error_log('MOODLE_IMPORT[restoreForums]: persisted cats='.$newCats.' forums='.$newForums);
        }

        return ['categories' => $newCats, 'forums' => $newForums];
    }

    /**
     * Fast-path: restore only Documents from a Moodle backup, wiring ResourceFiles directly.
     * CHANGE: We already normalize paths and explicitly strip a leading "Documents/" segment,
     * so the Moodle top-level "Documents" folder is treated as the document root in Chamilo.
     */
    public function restoreDocuments(
        string $archivePath,
        EntityManagerInterface $em,
        int $courseRealId,
        int $sessionId = 0,
        int $sameFileNameOption = 2,
        ?object $courseArg = null
    ): array {
        // Use filtered snapshot if provided; otherwise build from archive
        $legacy = $courseArg ?: $this->buildLegacyCourseFromMoodleArchive($archivePath);

        if (!\defined('FILE_SKIP')) {
            \define('FILE_SKIP', 1);
        }
        if (!\defined('FILE_RENAME')) {
            \define('FILE_RENAME', 2);
        }
        if (!\defined('FILE_OVERWRITE')) {
            \define('FILE_OVERWRITE', 3);
        }
        $filePolicy = \in_array($sameFileNameOption, [1, 2, 3], true) ? $sameFileNameOption : FILE_RENAME;

        /** @var CDocumentRepository $docRepo */
        $docRepo = Container::getDocumentRepository();
        $courseEntity = Container::getCourseRepository()->find($courseRealId);
        $sessionEntity = (int) $sessionId > 0
            ? Container::getSessionRepository()->find((int) $sessionId)
            : Container::getCidReqHelper()->getDoctrineSessionEntity();
        $groupEntity = Container::getCidReqHelper()->getDoctrineGroupEntity();

        if (!$courseEntity) {
            throw new RuntimeException('Destination course entity not found (real_id='.$courseRealId.')');
        }

        $srcRoot = rtrim((string) ($legacy->backup_path ?? ''), '/').'/';
        if (!is_dir($srcRoot)) {
            throw new RuntimeException('Moodle working directory not found: '.$srcRoot);
        }

        $docs = [];
        if (!empty($legacy->resources['document']) && \is_array($legacy->resources['document'])) {
            $docs = $legacy->resources['document'];
        } elseif (!empty($legacy->resources['Document']) && \is_array($legacy->resources['Document'])) {
            $docs = $legacy->resources['Document'];
        }
        if (empty($docs)) {
            if ($this->debug) {
                error_log('MOODLE_IMPORT[restoreDocuments]: no document bucket found');
            }

            return ['documents' => 0, 'folders' => 0];
        }

        $courseInfo = ['real_id' => $courseEntity->getId(), 'code' => $courseEntity->getCode()];
        $courseDir = $courseEntity->getCode();

        $DBG = function (string $msg, array $ctx = []): void {
            error_log('[MOODLE_IMPORT:RESTORE_DOCS] '.$msg.(empty($ctx) ? '' : ' '.json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        };

        // Path normalizer: keep only the logical relative path that must remain visible in Chamilo.
        $normalizeMoodleRel = function (string $rawPath): string {
            $relative = $this->normalizeImportedDocumentRelativePath($rawPath);

            return '' === $relative ? '/' : '/'.$relative;
        };

        $isFolderItem = static function (object $item): bool {
            $e = (isset($item->obj) && \is_object($item->obj)) ? $item->obj : $item;
            $ft = strtolower((string) ($e->file_type ?? $e->filetype ?? ''));
            if ('folder' === $ft) {
                return true;
            }
            $p = (string) ($e->path ?? '');

            return '' !== $p && '/' === substr($p, -1);
        };
        $effectiveEntity = static function (object $item): object {
            return (isset($item->obj) && \is_object($item->obj)) ? $item->obj : $item;
        };

        // Ensure folder chain and return destination parent iid
        $ensureFolder = function (string $relPath) use ($docRepo, $courseEntity, $courseInfo, $sessionEntity, $groupEntity, $sessionId, $DBG) {
            $normalized = $this->normalizeImportedDocumentRelativePath($relPath);
            $rel = '' === $normalized ? '/' : '/'.$normalized;
            if ('/' === $rel || '' === $rel) {
                return 0;
            }
            $parts = array_values(array_filter(explode('/', trim($rel, '/'))));

            // If first segment is "document", skip it; we are already under the course document root.
            $start = (isset($parts[0]) && 'document' === strtolower($parts[0])) ? 1 : 0;

            $accum = '';
            $parentId = 0;
            for ($i = $start; $i < \count($parts); $i++) {
                $seg = $parts[$i];
                $accum = $accum.'/'.$seg;
                $title = $seg;
                $parent = $parentId ? $docRepo->find($parentId) : $courseEntity;

                $existing = $docRepo->findCourseResourceByTitle(
                    $title,
                    $parent->getResourceNode(),
                    $courseEntity,
                    $sessionEntity,
                    $groupEntity
                );

                if ($existing) {
                    $parentId = method_exists($existing, 'getIid') ? (int) $existing->getIid() : 0;

                    continue;
                }

                $entity = DocumentManager::addDocument(
                    ['real_id' => $courseInfo['real_id'], 'code' => $courseInfo['code']],
                    $accum,
                    'folder',
                    0,
                    $title,
                    null,
                    0,
                    null,
                    0,
                    (int) $sessionId,
                    0,
                    false,
                    '',
                    $parentId,
                    ''
                );
                $parentId = method_exists($entity, 'getIid') ? (int) $entity->getIid() : 0;
                $DBG('ensureFolder:create', ['accum' => $accum, 'iid' => $parentId]);
            }

            return $parentId;
        };

        $isHtmlFile = static function (string $filePath, string $nameGuess): bool {
            $ext1 = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            $ext2 = strtolower(pathinfo($nameGuess, PATHINFO_EXTENSION));
            if (\in_array($ext1, ['html', 'htm'], true) || \in_array($ext2, ['html', 'htm'], true)) {
                return true;
            }
            $peek = (string) @file_get_contents($filePath, false, null, 0, 2048);
            if ('' === $peek) {
                return false;
            }
            $s = strtolower($peek);
            if (str_contains($s, '<html') || str_contains($s, '<!doctype html')) {
                return true;
            }
            if (\function_exists('finfo_open')) {
                $fi = finfo_open(FILEINFO_MIME_TYPE);
                if ($fi) {
                    $mt = @finfo_buffer($fi, $peek) ?: '';
                    finfo_close($fi);
                    if (str_starts_with($mt, 'text/html')) {
                        return true;
                    }
                }
            }

            return false;
        };

        // Create folders (preserve tree) with normalized paths; track destination iids
        $folders = []; // map: normalized folder rel -> iid
        $nFolders = 0;

        foreach ($docs as $k => $wrap) {
            $e = $effectiveEntity($wrap);
            if (!$isFolderItem($wrap)) {
                continue;
            }

            $rawPath = (string) ($e->path ?? '');
            if ('' === $rawPath) {
                continue;
            }

            // Normalize to avoid 't/', 'moodle_pages/', 'Documents/' phantom roots
            $rel = $normalizeMoodleRel($rawPath);
            if ('/' === $rel) {
                continue;
            }

            $parts = array_values(array_filter(explode('/', trim($rel, '/'))));
            $accum = '';
            $parentId = 0;

            foreach ($parts as $i => $seg) {
                $accum .= '/'.$seg;
                if (isset($folders[$accum])) {
                    $parentId = $folders[$accum];

                    continue;
                }

                $parentRes = $parentId ? $docRepo->find($parentId) : $courseEntity;
                $title = ($i === \count($parts) - 1) ? ((string) ($e->title ?? $seg)) : $seg;

                $existing = $docRepo->findCourseResourceByTitle(
                    $title,
                    $parentRes->getResourceNode(),
                    $courseEntity,
                    $sessionEntity,
                    $groupEntity
                );

                if ($existing) {
                    $iid = method_exists($existing, 'getIid') ? (int) $existing->getIid() : 0;
                    $DBG('folder:reuse', ['title' => $title, 'iid' => $iid]);
                } else {
                    $entity = DocumentManager::addDocument(
                        ['real_id' => $courseInfo['real_id'], 'code' => $courseInfo['code']],
                        $accum,
                        'folder',
                        0,
                        $title,
                        null,
                        0,
                        null,
                        0,
                        (int) $sessionId,
                        0,
                        false,
                        '',
                        $parentId,
                        ''
                    );
                    $iid = method_exists($entity, 'getIid') ? (int) $entity->getIid() : 0;
                    $DBG('folder:create', ['title' => $title, 'iid' => $iid]);
                    $nFolders++;
                }

                $folders[$accum] = $iid;
                $parentId = $iid;
            }

            if (isset($legacy->resources['document'][$k])) {
                $legacy->resources['document'][$k]->destination_id = $parentId;
            }
        }

        // Build maps in two passes: non-HTML first (images), then rewrite HTML.
        $urlMapByRel = [];
        $urlMapByBase = [];
        $urlMapByUuid = [];

        $registerRestoredDoc = static function ($wrap, $entity) use (
            &$urlMapByRel,
            &$urlMapByBase,
            &$urlMapByUuid,
            $docRepo,
            $effectiveEntity
        ): void {
            if (!$entity || !method_exists($entity, 'getIid')) {
                return;
            }
            $url = (string) $docRepo->getResourceFileUrl($entity);
            if ('' === $url) {
                return;
            }
            $e = $effectiveEntity($wrap);
            $path = (string) ($e->path ?? $wrap->path ?? '');
            if ('' !== $path) {
                $urlMapByRel[$path] = $urlMapByRel[$path] ?? $url;
                $urlMapByRel[ltrim($path, '/')] = $urlMapByRel[ltrim($path, '/')] ?? $url;
                $base = basename(str_replace('\\', '/', $path));
                if ('' !== $base) {
                    $urlMapByBase[$base] = $urlMapByBase[$base] ?? $url;
                }
            }
            $uuid = strtolower(trim((string) (
                $wrap->resource_node_uuid
                ?? $e->resource_node_uuid
                ?? ((isset($wrap->obj) && \is_object($wrap->obj)) ? ($wrap->obj->resource_node_uuid ?? '') : '')
                ?? ''
            )));
            if ('' !== $uuid && preg_match('/^[0-9a-f-]{16,64}$/', $uuid)) {
                $urlMapByUuid[$uuid] = $url;
            }
        };

        // PRE-SCAN: package-based legacy map (best-effort for old /courses/... embeds)
        foreach ($docs as $k => $wrap) {
            $e = $effectiveEntity($wrap);
            if ($isFolderItem($wrap)) {
                continue;
            }

            $title = (string) ($e->title ?? basename((string) $e->path));
            $src = $srcRoot.(string) $e->path;

            if (!is_file($src) || !is_readable($src)) {
                continue;
            }
            if (!$isHtmlFile($src, $title)) {
                continue;
            }

            $html = (string) @file_get_contents($src);
            if ('' === $html) {
                continue;
            }

            try {
                $maps = ChamiloHelper::buildUrlMapForHtmlFromPackage(
                    $html,
                    $courseDir,
                    $srcRoot,
                    $folders,
                    $ensureFolder,
                    $docRepo,
                    $courseEntity,
                    $sessionEntity,
                    $groupEntity,
                    (int) $sessionId,
                    (int) $filePolicy,
                    $DBG
                );

                foreach ($maps['byRel'] ?? [] as $kRel => $vUrl) {
                    if (!isset($urlMapByRel[$kRel])) {
                        $urlMapByRel[$kRel] = $vUrl;
                    }
                }
                foreach ($maps['byBase'] ?? [] as $kBase => $vUrl) {
                    if (!isset($urlMapByBase[$kBase])) {
                        $urlMapByBase[$kBase] = $vUrl;
                    }
                }
            } catch (Throwable $te) {
                $DBG('html:map:failed', ['err' => $te->getMessage()]);
            }
        }

        // Pass A: import non-HTML binaries first and register path/uuid maps.
        foreach ($docs as $k => $wrap) {
            $e = $effectiveEntity($wrap);
            if ($isFolderItem($wrap)) {
                continue;
            }
            $rawTitle = (string) ($e->title ?? basename((string) $e->path));
            $srcPath = $srcRoot.(string) $e->path;
            if (!is_file($srcPath) || !is_readable($srcPath) || $isHtmlFile($srcPath, $rawTitle)) {
                continue;
            }

            $rel = $normalizeMoodleRel((string) $e->path);
            $parentRel = rtrim(\dirname($rel), '/');
            $parentId = $folders[$parentRel] ?? 0;
            if (!$parentId) {
                $parentId = $ensureFolder($parentRel);
                $folders[$parentRel] = $parentId;
            }
            $parentRes = $parentId ? $docRepo->find($parentId) : $courseEntity;
            $findExistingIid = function (string $title) use ($docRepo, $parentRes, $courseEntity, $sessionEntity, $groupEntity): ?int {
                $ex = $docRepo->findCourseResourceByTitle(
                    $title,
                    $parentRes->getResourceNode(),
                    $courseEntity,
                    $sessionEntity,
                    $groupEntity
                );

                return $ex && method_exists($ex, 'getIid') ? (int) $ex->getIid() : null;
            };
            $finalTitle = $rawTitle;
            $existsIid = $findExistingIid($finalTitle);
            if ($existsIid && FILE_SKIP === $filePolicy) {
                if (isset($legacy->resources['document'][$k])) {
                    $legacy->resources['document'][$k]->destination_id = $existsIid;
                }
                $existing = $docRepo->find($existsIid);
                $registerRestoredDoc($wrap, $existing);
                continue;
            }
            if ($existsIid && FILE_RENAME === $filePolicy) {
                $pi = pathinfo($rawTitle);
                $name = $pi['filename'] ?? $rawTitle;
                $ext2 = isset($pi['extension']) && '' !== $pi['extension'] ? '.'.$pi['extension'] : '';
                $i = 1;
                while ($findExistingIid($finalTitle)) {
                    $finalTitle = $name.'_'.$i.$ext2;
                    $i++;
                }
            }

            try {
                $entity = DocumentManager::addDocument(
                    ['real_id' => $courseInfo['real_id'], 'code' => $courseInfo['code']],
                    $rel,
                    'file',
                    (int) (@filesize($srcPath) ?: 0),
                    $finalTitle,
                    (string) ($e->comment ?? ''),
                    0,
                    null,
                    0,
                    (int) $sessionId,
                    0,
                    false,
                    '',
                    $parentId,
                    $srcPath
                );
                if (isset($legacy->resources['document'][$k]) && $entity && method_exists($entity, 'getIid')) {
                    $legacy->resources['document'][$k]->destination_id = (int) $entity->getIid();
                }
                $registerRestoredDoc($wrap, $entity);
            } catch (Throwable $te) {
                $DBG('file:binary:error', ['title' => $finalTitle, 'err' => $te->getMessage()]);
            }
        }
        $DBG('global.map.stats', [
            'byRel' => \count($urlMapByRel),
            'byBase' => \count($urlMapByBase),
            'byUuid' => \count($urlMapByUuid),
        ]);

        // Pass B: import HTML files with rewritten image embeds.
        $nFiles = 0;
        foreach ($docs as $k => $wrap) {
            $e = $effectiveEntity($wrap);
            if ($isFolderItem($wrap)) {
                continue;
            }

            $rawTitle = (string) ($e->title ?? basename((string) $e->path));
            $srcPath = $srcRoot.(string) $e->path;

            if (!is_file($srcPath) || !is_readable($srcPath)) {
                $DBG('file:skip:src-missing', ['src' => $srcPath, 'title' => $rawTitle]);

                continue;
            }
            // Non-HTML already imported in pass A.
            if (!$isHtmlFile($srcPath, $rawTitle)) {
                continue;
            }

            // Parent folder: from normalized path (this strips "Documents/")
            $rel = $normalizeMoodleRel((string) $e->path);
            $parentRel = rtrim(\dirname($rel), '/');
            $parentId = $folders[$parentRel] ?? 0;
            if (!$parentId) {
                $parentId = $ensureFolder($parentRel);
                $folders[$parentRel] = $parentId;
            }
            $parentRes = $parentId ? $docRepo->find($parentId) : $courseEntity;

            // Handle name collisions based on $filePolicy
            $findExistingIid = function (string $title) use ($docRepo, $parentRes, $courseEntity, $sessionEntity, $groupEntity): ?int {
                $ex = $docRepo->findCourseResourceByTitle(
                    $title,
                    $parentRes->getResourceNode(),
                    $courseEntity,
                    $sessionEntity,
                    $groupEntity
                );

                return $ex && method_exists($ex, 'getIid') ? (int) $ex->getIid() : null;
            };

            $baseTitle = $rawTitle;
            $finalTitle = $baseTitle;

            $existsIid = $findExistingIid($finalTitle);
            if ($existsIid) {
                $DBG('file:collision', ['title' => $finalTitle, 'policy' => $filePolicy]);
                if (FILE_SKIP === $filePolicy) {
                    if (isset($legacy->resources['document'][$k])) {
                        $legacy->resources['document'][$k]->destination_id = $existsIid;
                    }

                    continue;
                }
                if (FILE_RENAME === $filePolicy) {
                    $pi = pathinfo($baseTitle);
                    $name = $pi['filename'] ?? $baseTitle;
                    $ext2 = isset($pi['extension']) && '' !== $pi['extension'] ? '.'.$pi['extension'] : '';
                    $i = 1;
                    while ($findExistingIid($finalTitle)) {
                        $finalTitle = $name.'_'.$i.$ext2;
                        $i++;
                    }
                }
                // FILE_OVERWRITE => let DocumentManager handle it
            }

            // Prepare payload for addDocument
            $content = '';
            $realPath = '';

            $raw = @file_get_contents($srcPath) ?: '';
            if (\defined('UTF8_CONVERT') && UTF8_CONVERT) {
                $raw = utf8_encode($raw);
            }
            $DBG('html:rewrite:before', [
                'title' => $finalTitle,
                'maps' => [\count($urlMapByRel), \count($urlMapByBase), \count($urlMapByUuid)],
            ]);

            try {
                $rew = ChamiloHelper::rewriteLegacyCourseUrlsWithMap(
                    $raw,
                    $courseDir,
                    $urlMapByRel,
                    $urlMapByBase,
                    $urlMapByUuid
                );
                $content = (string) ($rew['html'] ?? $raw);
                $DBG('html:rewrite:after', [
                    'replaced' => (int) ($rew['replaced'] ?? 0),
                    'misses' => (int) ($rew['misses'] ?? 0),
                ]);
            } catch (Throwable $te) {
                $content = $raw; // fallback to original HTML
                $DBG('html:rewrite:error', ['err' => $te->getMessage()]);
            }

            try {
                $entity = DocumentManager::addDocument(
                    ['real_id' => $courseInfo['real_id'], 'code' => $courseInfo['code']],
                    $rel,
                    'file',
                    (int) ($e->size ?? 0),
                    $finalTitle,
                    (string) ($e->comment ?? ''),
                    0,
                    null,
                    0,
                    (int) $sessionId,
                    0,
                    false,
                    $content,
                    $parentId,
                    $realPath
                );
                $iid = method_exists($entity, 'getIid') ? (int) $entity->getIid() : 0;

                if (isset($legacy->resources['document'][$k])) {
                    $legacy->resources['document'][$k]->destination_id = $iid;
                }

                $nFiles++;
                $DBG('file:created', ['title' => $finalTitle, 'iid' => $iid, 'html' => $isHtml ? 1 : 0]);
            } catch (Throwable $eX) {
                $DBG('file:create:failed', ['title' => $finalTitle, 'error' => $eX->getMessage()]);
            }
        }

        $DBG('summary', ['files' => $nFiles, 'folders' => $nFolders]);

        return ['documents' => $nFiles, 'folders' => $nFolders];
    }

    /**
     * Read documents from activities/resource + files.xml and populate $resources['document'].
     * NEW behavior:
     * - Treat Moodle's top-level "Documents" folder as the ROOT of /document (do NOT create a "Documents" node).
     * - Preserve any real subfolders beneath "Documents/".
     * - Copies blobs from files/<hash> to the target /document/... path
     * - Adds LP items when section map exists.
     */
    private function readDocuments(
        string $workDir,
        DOMXPath $mb,
        array $fileIndex,
        array &$resources,
        array &$lpMap
    ): void {
        $resources['document'] ??= [];

        // Ensure physical /document dir exists in the working dir (snapshot points there).
        $this->ensureDir($workDir.'/document');

        // Small helper: ensure folder chain (legacy snapshot + filesystem) under /document
        // using only the logical relative path that should remain visible in Chamilo.
        $ensureFolderChain = function (string $base, string $fp) use (&$resources, $workDir): string {
            $base = rtrim($base, '/'); // expected "/document"
            $relative = $this->normalizeImportedDocumentRelativePath($fp);

            if ('' === $relative) {
                $this->ensureDir($workDir.$base);

                return $base;
            }

            $parts = array_values(array_filter(explode('/', trim($relative, '/'))));
            $accRel = $base;
            foreach ($parts as $seg) {
                $accRel .= '/'.$seg;
                $this->ensureDir($workDir.$accRel);
                $this->ensureFolderLegacy($resources['document'], $accRel, $seg);
            }

            return $accRel;
        };

        // A) Restore "resource" activities (single-file resources)
        foreach ($mb->query('//activity[modulename="resource"]') as $node) {
            /** @var DOMElement $node */
            $dir = (string) ($node->getElementsByTagName('directory')->item(0)?->nodeValue ?? '');
            if ('' === $dir) {
                continue;
            }

            $resourceXml = $workDir.'/'.$dir.'/resource.xml';
            $inforefXml = $workDir.'/'.$dir.'/inforef.xml';
            if (!is_file($resourceXml) || !is_file($inforefXml)) {
                continue;
            }

            [$resName, $resIntro] = $this->readResourceMeta($resourceXml);

            $fileIds = $this->parseInforefFileIds($inforefXml);
            if (empty($fileIds)) {
                continue;
            }

            foreach ($fileIds as $fid) {
                $f = $fileIndex['byId'][$fid] ?? null;
                if (!$f) {
                    continue;
                }

                $fp = $this->normalizeSlash($f['filepath'] ?? '/');
                $base = '/document';
                $parentRel = $ensureFolderChain($base, $fp);

                $fileName = ltrim((string) ($f['filename'] ?? ''), '/');
                if ('' === $fileName) {
                    $fileName = 'file_'.$fid;
                }

                $targetRel = rtrim($parentRel, '/').'/'.$fileName;
                $targetAbs = $workDir.$targetRel;

                $this->ensureDir(\dirname($targetAbs));
                $this->safeCopy((string) $f['blob'], $targetAbs);

                $docId = $this->nextId($resources['document']);
                $resources['document'][$docId] = $this->mkLegacyItem(
                    'document',
                    $docId,
                    [
                        'file_type' => 'file',
                        'path' => $targetRel,
                        'title' => ('' !== $resName ? $resName : (string) $fileName),
                        'comment' => $resIntro,
                        'size' => (string) ($f['filesize'] ?? 0),
                    ]
                );

                $sectionId = (int) ($node->getElementsByTagName('sectionid')->item(0)?->nodeValue ?? 0);
                if ($sectionId > 0 && isset($lpMap[$sectionId])) {
                    $resourcesDocTitle = $resources['document'][$docId]->title ?? (string) $fileName;
                    $lpMap[$sectionId]['items'][] = [
                        'item_type' => 'document',
                        'ref' => $docId,
                        'title' => $resourcesDocTitle,
                    ];
                }
            }
        }

        // B) Restore files that belong to mod_folder activities.
        foreach ($fileIndex['byId'] as $f) {
            if (($f['component'] ?? '') !== 'mod_folder') {
                continue;
            }

            $fp = $this->normalizeSlash($f['filepath'] ?? '/');
            $base = '/document';

            // Ensure folder chain exists on disk and in legacy map; get parent rel
            $parentRel = $ensureFolderChain($base, $fp);

            $fileName = ltrim((string) ($f['filename'] ?? ''), '/');
            if ('' === $fileName) {
                $fileName = 'file_'.$this->nextId($resources['document']);
            }

            $rel = rtrim($parentRel, '/').'/'.$fileName;
            $abs = $workDir.$rel;

            $this->ensureDir(\dirname($abs));
            $this->safeCopy((string) $f['blob'], $abs);

            $docId = $this->nextId($resources['document']);
            $resources['document'][$docId] = $this->mkLegacyItem(
                'document',
                $docId,
                [
                    'file_type' => 'file',
                    'path' => $rel,
                    'title' => (string) ($fileName ?: 'file '.$docId),
                    'size' => (string) ($f['filesize'] ?? 0),
                    'comment' => '',
                ]
            );
        }
    }

    /**
     * Extract resource name and intro from activities/resource/resource.xml.
     */
    private function readResourceMeta(string $resourceXml): array
    {
        $doc = $this->loadXml($resourceXml);
        $xp = new DOMXPath($doc);
        $name = (string) ($xp->query('//resource/name')->item(0)?->nodeValue ?? '');
        $intro = (string) ($xp->query('//resource/intro')->item(0)?->nodeValue ?? '');

        return [$name, $intro];
    }

    /**
     * Parse file ids referenced by inforef.xml (<inforef><fileref><file><id>..</id>).
     */
    private function parseInforefFileIds(string $inforefXml): array
    {
        $doc = $this->loadXml($inforefXml);
        $xp = new DOMXPath($doc);
        $ids = [];
        foreach ($xp->query('//inforef/fileref/file/id') as $n) {
            $v = (int) ($n->nodeValue ?? 0);
            if ($v > 0) {
                $ids[] = $v;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Create (if missing) a legacy folder entry at $folderPath in $bucket and return its id.
     *
     * @param int|null $visibility ResourceLink visibility (0/1/2); applied to leaf when provided
     */
    private function ensureFolderLegacy(array &$bucket, string $folderPath, string $title, ?int $visibility = null): int
    {
        foreach ($bucket as $k => $it) {
            if (($it->file_type ?? '') === 'folder' && (($it->path ?? '') === $folderPath)) {
                if (null !== $visibility) {
                    $it->visibility = $visibility;
                    if (isset($it->obj) && \is_object($it->obj)) {
                        $it->obj->visibility = $visibility;
                    }
                    $bucket[$k] = $it;
                }

                return (int) $k;
            }
        }
        $payload = [
            'file_type' => 'folder',
            'path' => $folderPath,
            'title' => $title,
            'size' => '0',
        ];
        if (null !== $visibility) {
            $payload['visibility'] = $visibility;
        }
        $id = $this->nextId($bucket);
        $bucket[$id] = $this->mkLegacyItem('document', $id, $payload);

        return $id;
    }

    /**
     * Normalize document visibility from sidecar JSON / bag values.
     *
     * @return int|null ResourceLink visibility constant, or null when absent/invalid
     */
    private function normalizeDocumentVisibility(mixed $raw): ?int
    {
        if (null === $raw || '' === $raw) {
            return null;
        }
        if (\is_bool($raw)) {
            return $raw
                ? ResourceLink::VISIBILITY_PUBLISHED
                : ResourceLink::VISIBILITY_DRAFT;
        }
        $value = (int) $raw;
        if (\in_array(
            $value,
            [
                ResourceLink::VISIBILITY_DRAFT,
                ResourceLink::VISIBILITY_PENDING,
                ResourceLink::VISIBILITY_PUBLISHED,
            ],
            true
        )) {
            return $value;
        }

        return null;
    }

    /**
     * Copy a file if present (tolerant if blob is missing).
     */
    private function safeCopy(string $src, string $dst): void
    {
        if (!is_file($src)) {
            if ($this->debug) {
                error_log('MOODLE_IMPORT: blob not found: '.$src);
            }

            return;
        }
        if (!is_file($dst)) {
            @copy($src, $dst);
        }
    }

    /**
     * Normalize a path to have single slashes and end with a slash.
     */
    private function normalizeSlash(string $p): string
    {
        if ('' === $p || '.' === $p) {
            return '/';
        }
        $p = preg_replace('#/+#', '/', $p);

        return rtrim($p, '/').'/';
    }

    private function mkLegacyItem(string $type, int $sourceId, array|object $obj, array $arrayKeysToPromote = []): stdClass
    {
        $objArray = \is_object($obj) ? get_object_vars($obj) : (array) $obj;

        $legacySourceId = (int) ($objArray['source_id'] ?? $sourceId);
        if ($legacySourceId <= 0) {
            $legacySourceId = $sourceId;
        }

        $o = new stdClass();
        $o->type = $type;
        $o->source_id = $legacySourceId;
        $o->destination_id = null;
        $o->has_obj = true;
        $o->obj = (object) $objArray;

        if (!isset($o->obj->source_id) || (int) $o->obj->source_id <= 0) {
            $o->obj->source_id = $legacySourceId;
        }

        if (!isset($o->obj->iid)) {
            $o->obj->iid = $sourceId;
        }
        if (!isset($o->id)) {
            $o->id = $sourceId;
        }
        if (!isset($o->obj->id)) {
            $o->obj->id = $sourceId;
        }

        foreach ($objArray as $k => $v) {
            if (\is_scalar($v) || null === $v) {
                if (!property_exists($o, $k)) {
                    $o->{$k} = $v;
                }
            }
        }

        foreach ($arrayKeysToPromote as $k) {
            if (isset($objArray[$k]) && \is_array($objArray[$k])) {
                $o->{$k} = $objArray[$k];
            }
        }

        if ('document' === $type) {
            $o->path = (string) ($o->path ?? $o->full_path ?? $o->obj->path ?? $o->obj->full_path ?? '');
            $o->full_path = (string) ($o->full_path ?? $o->path ?? $o->obj->full_path ?? $o->obj->path ?? '');
            $o->file_type = (string) ($o->file_type ?? $o->filetype ?? $o->obj->file_type ?? $o->obj->filetype ?? '');
            $o->filetype = (string) ($o->filetype ?? $o->file_type ?? $o->obj->filetype ?? $o->obj->file_type ?? '');
            $o->title = (string) ($o->title ?? $o->obj->title ?? '');
            if (!isset($o->name) || '' === $o->name || null === $o->name) {
                $o->name = '' !== $o->title ? $o->title : ('document '.$sourceId);
            }
        }

        if (!isset($o->name) || '' === $o->name || null === $o->name) {
            if (isset($objArray['name']) && '' !== (string) $objArray['name']) {
                $o->name = (string) $objArray['name'];
            } elseif (isset($objArray['title']) && '' !== (string) $objArray['title']) {
                $o->name = (string) $objArray['title'];
            } else {
                $o->name = $type.' '.$sourceId;
            }
        }

        return $o;
    }

    /**
     * Normalize a relative document path coming from Moodle XML or sidecar files
     * so that only the logical Chamilo document tree remains visible.
     */

    private function normalizeImportedDocumentRelativePath(string $rawPath): string
    {
        $path = trim(str_replace('\\', '/', $rawPath));
        $path = preg_replace('#/+#', '/', $path);
        $path = trim((string) $path, '/');

        if ('' === $path || '.' === $path) {
            return '';
        }

        $path = preg_replace('~^(?:t|courses)/[^/]+/document/~i', '', $path);
        $path = preg_replace('~^main/document/~i', '', $path);
        $path = preg_replace('~^document/~i', '', $path);

        do {
            $before = $path;
            foreach (['Documents/', 'documents/', 'moodle_pages/', 't/'] as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    $path = substr($path, \strlen($prefix));
                }
            }
            $path = trim((string) preg_replace('#/+#', '/', $path), '/');
        } while ($path !== '' && $path !== $before);

        $segments = array_values(array_filter(
            explode('/', $path),
            static fn ($part) => '' !== trim((string) $part)
        ));

        if (empty($segments)) {
            return '';
        }

        // Only drop a host-like prefix when there is still a remaining path after it.
        // This avoids treating real filenames like "Cuzco.png" as if they were a hostname.
        if (
            \count($segments) > 1 &&
            preg_match('~^(localhost(?:-\d+)?|127(?:\.\d+){3}|[a-z0-9.-]+\.[a-z]{2,})$~i', (string) $segments[0])
        ) {
            array_shift($segments);
        }

        foreach ($segments as $index => $segment) {
            $hasExtension = '' !== (string) pathinfo($segment, PATHINFO_EXTENSION);

            // Clean technical folder suffixes like certificates-23443 => certificates
            if (!$hasExtension && preg_match('~^(.+)-\d{3,}$~', $segment, $matches)) {
                $segment = (string) $matches[1];
            }

            // The path is also a directory on the server's disk: replace the characters Windows
            // refuses in a file or folder name ("Module 1: Intro", "What's next?.html") and the
            // trailing dots and spaces it drops. The document keeps its original title.
            $segments[$index] = rtrim((string) preg_replace('~[:<>"|?*\x00-\x1F]~', '-', $segment), '. ');
        }

        $segments = array_values(array_filter(
            $segments,
            static fn ($part) => '' !== trim((string) $part)
        ));

        if (empty($segments)) {
            return '';
        }

        return implode('/', $segments);
    }

    /**
     * Address of a file of the backup. An export made before the fix of the exporters changed the
     * address of a file outside the course (a personal file) into "files/{uuid}/view": it gets its
     * resource address back.
     */
    private function importedDocumentUrl(string $relative): string
    {
        if (preg_match('~^files/[0-9a-f-]{36}/(?:view|download|link)$~i', $relative)) {
            return '/r/document/'.$relative;
        }

        return '/document/'.$relative;
    }

    private function normalizePluginfileContent(string $html): string
    {
        if ('' === $html || !str_contains($html, '@@PLUGINFILE@@')) {
            return $html;
        }

        return (string) preg_replace_callback(
            "~@@PLUGINFILE@@/([^\"'\\)\\s>]+)~i",
            function (array $m): string {
                $relative = $this->normalizeImportedDocumentRelativePath((string) ($m[1] ?? ''));
                if ('' === $relative) {
                    return '@@PLUGINFILE@@/'.ltrim((string) ($m[1] ?? ''), '/');
                }

                return $this->importedDocumentUrl($relative);
            },
            $html
        );
    }

    /**
     * Copy files referenced by an activity in inforef.xml into the logical /document tree
     * and register them in the legacy document bucket so CourseRestorer can relink them.
     */
    private function materializeActivityHtmlFiles(string $workDir, string $dir, array $fileIndex, array &$documentBucket): void
    {
        $inforefXml = rtrim($workDir, '/').'/'.trim($dir, '/').'/inforef.xml';
        if (!is_file($inforefXml)) {
            return;
        }

        $fileIds = $this->parseInforefFileIds($inforefXml);
        if (empty($fileIds)) {
            return;
        }

        foreach ($fileIds as $fileId) {
            $row = $fileIndex['byId'][$fileId] ?? null;
            if (!\is_array($row)) {
                continue;
            }

            $filename = (string) ($row['filename'] ?? '');
            if ('' === $filename || '.' === $filename) {
                continue;
            }

            $blob = (string) ($row['blob'] ?? '');
            if ('' === $blob || !is_file($blob)) {
                continue;
            }

            $filepath = trim((string) ($row['filepath'] ?? '/'), '/');
            $relative = '' !== $filepath ? $filepath.'/'.$filename : $filename;
            $relative = $this->normalizeImportedDocumentRelativePath($relative);
            if ('' === $relative) {
                continue;
            }

            $targetRel = 'document/'.$relative;
            $targetAbs = rtrim($workDir, '/').'/'.$targetRel;
            $this->ensureDir(dirname($targetAbs));

            if (!is_file($targetAbs)) {
                @copy($blob, $targetAbs);
            }

            $folderParts = array_values(array_filter(explode('/', trim(dirname('/'.$targetRel), '/'))));
            $accum = '';
            foreach ($folderParts as $part) {
                if ('' === $part) {
                    continue;
                }
                $accum .= '/'.$part;
                $this->ensureFolderLegacy($documentBucket, $accum, $part);
            }

            $legacyPath = '/'.$targetRel;
            $already = false;
            foreach ($documentBucket as $existing) {
                if (!\is_object($existing)) {
                    continue;
                }
                $path = (string) (($existing->path ?? '') ?: ($existing->obj->path ?? ''));
                if ($path === $legacyPath) {
                    $already = true;
                    break;
                }
            }
            if ($already) {
                continue;
            }

            $docId = $this->nextId($documentBucket);
            $documentBucket[$docId] = $this->mkLegacyItem('document', $docId, [
                'file_type' => 'file',
                'path' => $legacyPath,
                'title' => basename($relative),
                'size' => @filesize($targetAbs) ?: 0,
                'comment' => '',
                'source_id' => $docId,
            ]);
        }
    }

    private function readCourseMeta(string $courseXmlPath): array
    {
        if (!is_file($courseXmlPath)) {
            return [];
        }
        $doc = $this->loadXml($courseXmlPath);
        $xp  = new DOMXPath($doc);

        $get = static function (string $q) use ($xp) {
            $n = $xp->query($q)->item(0);

            return $n ? (string) $n->nodeValue : '';
        };

        // Moodle course.xml typical nodes
        $fullname  = $get('//course/fullname');
        $shortname = $get('//course/shortname');
        $idnumber  = $get('//course/idnumber');
        $summary   = $get('//course/summary');
        $format    = $get('//course/format');
        $language  = $get('//course/lang');

        $startdate = (int) ($get('//course/startdate') ?: 0);
        $enddate   = (int) ($get('//course/enddate')   ?: 0);

        return [
            'fullname'  => $fullname,
            'shortname' => $shortname,
            'idnumber'  => $idnumber,
            'summary'   => $summary,
            'format'    => $format,
            'language'  => $language,
            'startdate' => $startdate,
            'enddate'   => $enddate,
        ];
    }

    private function mergeMetaExportIfPresent(string $workDir, array $meta): array
    {
        $candidates = ['meta_export.json', 'export_meta.json', 'meta.json'];
        foreach ($candidates as $fn) {
            $p = rtrim($workDir,'/').'/'.$fn;
            if (is_file($p)) {
                $raw = @file_get_contents($p);
                if (false !== $raw && '' !== $raw) {
                    $j = json_decode($raw, true);
                    if (\is_array($j)) {
                        // shallow merge under 'metaexport'
                        $meta['metaexport'] = $j;
                    }
                }
                break;
            }
        }

        return $meta;
    }

    private function readQuizModule(string $workDir, string $dir, string $quizXmlPath): array
    {
        $doc = $this->loadXml($quizXmlPath);
        $xp  = new DOMXPath($doc);
        $meta = $this->extractActivitySourceMeta($quizXmlPath);

        $name  = (string) ($xp->query('//quiz/name')->item(0)?->nodeValue ?? 'Quiz');
        $intro = (string) ($xp->query('//quiz/intro')->item(0)?->nodeValue ?? '');
        $timeopen  = (int) ($xp->query('//quiz/timeopen')->item(0)?->nodeValue ?? 0);
        $timeclose = (int) ($xp->query('//quiz/timeclose')->item(0)?->nodeValue ?? 0);
        $timelimit = (int) ($xp->query('//quiz/timelimit')->item(0)?->nodeValue ?? 0);

        $quiz = [
            'name' => $name,
            'title' => $name,
            'description' => $intro,
            'timeopen' => $timeopen,
            'timeclose' => $timeclose,
            'timelimit' => $timelimit,
            'attempts' => (int) ($xp->query('//quiz/attempts')->item(0)?->nodeValue ?? 0),
            'shuffle' => (int) ($xp->query('//quiz/shufflequestions')->item(0)?->nodeValue ?? 0),
            'source_id' => (int) $meta['source_id'],
            'source_activity_id' => (int) $meta['activity_id'],
            'source_moduleid' => (int) $meta['module_id'],
            'source_sectionid' => (int) $meta['section_id'],
        ];

        $qxml = $workDir.'/'.$dir.'/questions.xml';
        $questions = [];
        if (is_file($qxml)) {
            $qDoc = $this->loadXml($qxml);
            $qx   = new DOMXPath($qDoc);

            foreach ($qx->query('//question') as $qn) {
                /** @var DOMElement $qn */
                $qtype = strtolower((string) $qn->getAttribute('type'));
                $qname = (string) ($qn->getElementsByTagName('name')->item(0)?->getElementsByTagName('text')->item(0)?->nodeValue ?? '');
                $qtext = (string) ($qn->getElementsByTagName('questiontext')->item(0)?->getElementsByTagName('text')->item(0)?->nodeValue ?? '');

                $q = [
                    'type' => $qtype ?: 'description',
                    'name' => $qname ?: 'Question',
                    'questiontext' => $qtext,
                    'answers' => [],
                    'defaultgrade' => (float) ($qn->getElementsByTagName('defaultgrade')->item(0)?->nodeValue ?? 1.0),
                    'single' => null,
                    'correct' => [],
                ];

                if ('multichoice' === $qtype) {
                    $single = (int) ($qn->getElementsByTagName('single')->item(0)?->nodeValue ?? 1);
                    $q['single'] = $single;

                    foreach ($qn->getElementsByTagName('answer') as $an) {
                        /** @var DOMElement $an */
                        $t = (string) ($an->getElementsByTagName('text')->item(0)?->nodeValue ?? '');
                        $f = (float) ($an->getAttribute('fraction') ?: 0);
                        $q['answers'][] = ['text' => $t, 'fraction' => $f];
                        if ($f > 0) {
                            $q['correct'][] = $t;
                        }
                    }
                } elseif ('truefalse' === $qtype) {
                    foreach ($qn->getElementsByTagName('answer') as $an) {
                        $t = (string) ($an->getElementsByTagName('text')->item(0)?->nodeValue ?? '');
                        $f = (float) ($an->getAttribute('fraction') ?: 0);
                        $q['answers'][] = ['text' => $t, 'fraction' => $f];
                        if ($f > 0) {
                            $q['correct'][] = $t;
                        }
                    }
                }

                $questions[] = $q;
            }
        }

        return [$quiz, $questions];
    }

    private function readAssignModule(string $xmlPath): array
    {
        $doc = $this->loadXml($xmlPath);
        $xp  = new DOMXPath($doc);
        $meta = $this->extractActivitySourceMeta($xmlPath);

        $name     = trim((string) ($xp->query('//assign/name')->item(0)?->nodeValue ?? 'Assignment'));
        $intro    = (string) ($xp->query('//assign/intro')->item(0)?->nodeValue ?? '');
        $duedate  = (int) ($xp->query('//assign/duedate')->item(0)?->nodeValue ?? 0);
        $allowsub = (int) ($xp->query('//assign/teamsubmission')->item(0)?->nodeValue ?? 0);

        if ('' === $name) {
            $name = 'Assignment';
        }

        return [
            'title' => $name,
            'name' => $name,
            'description' => $intro,
            'deadline' => $duedate,
            'group' => $allowsub,
            'source_id' => (int) $meta['source_id'],
            'source_activity_id' => (int) $meta['activity_id'],
            'source_moduleid' => (int) $meta['module_id'],
            'source_sectionid' => (int) $meta['section_id'],
        ];
    }

    /**
     * Read a Chamilo survey sidecar for one Moodle activity directory.
     *
     * Returning an empty array intentionally falls back to Moodle feedback.xml,
     * which keeps third-party Moodle backups fully supported.
     */
    private function readSurveyMetaActivity(string $workDir, string $activityDir): array
    {
        if (!preg_match('#(?:^|/)feedback_(\d+)$#', trim($activityDir, '/'), $matches)
            && !preg_match('#(?:^|/)survey_(\d+)$#', trim($activityDir, '/'), $matches)) {
            return [];
        }

        $moduleId = (int) ($matches[1] ?? 0);
        if ($moduleId <= 0) {
            return [];
        }

        $baseDir = rtrim($workDir, '/').'/chamilo/survey/survey_'.$moduleId;
        $surveyFile = $baseDir.'/survey.json';
        $questionsFile = $baseDir.'/questions.json';

        if (!is_file($surveyFile) || !is_file($questionsFile)) {
            return [];
        }

        $surveyJson = $this->readJsonFile($surveyFile);
        $questionsJson = $this->readJsonFile($questionsFile);

        $survey = (array) ($surveyJson['survey'] ?? []);
        $questions = (array) ($questionsJson['questions'] ?? []);
        if (empty($survey)) {
            return [];
        }

        $survey['source_moduleid'] = (int) ($survey['_context']['module_id'] ?? $moduleId);
        $survey['source_sectionid'] = (int) ($survey['_context']['section_id'] ?? 0);
        $survey['source_id'] = (int) (
            $survey['source_id']
            ?? $survey['survey_id']
            ?? $survey['id']
            ?? 0
        );
        $survey['name'] = (string) ($survey['name'] ?? $survey['title'] ?? 'Survey');

        $normalizedQuestions = [];
        foreach ($questions as $question) {
            if (!\is_array($question)) {
                continue;
            }

            $question['survey_question_type'] = (string) (
                $question['survey_question_type']
                ?? $question['type']
                ?? 'open'
            );
            $question['type'] = (string) ($question['type'] ?? $question['survey_question_type']);
            $question['answers'] = \is_array($question['answers'] ?? null) ? $question['answers'] : [];
            $normalizedQuestions[] = $question;
        }

        return [
            'survey' => $survey,
            'questions' => $normalizedQuestions,
        ];
    }

    private function readSurveyModule(string $xmlPath, string $type): array
    {
        $doc = $this->loadXml($xmlPath);
        $xp  = new DOMXPath($doc);
        $meta = $this->extractActivitySourceMeta($xmlPath);

        $base = "//{$type}";
        $name = (string) ($xp->query($base.'/name')->item(0)?->nodeValue ?? ucfirst($type));
        $intro = (string) ($xp->query($base.'/intro')->item(0)?->nodeValue ?? '');
        $thanks = (string) ($xp->query($base.'/page_after_submit')->item(0)?->nodeValue ?? '');

        $sourceId = (int) $meta['source_id'];
        $surveyCode = $sourceId > 0
            ? $type.'_'.$sourceId
            : $type.'_'.substr(sha1($name), 0, 16);

        $survey = [
            'title' => $name,
            'name' => $name,
            'code' => $surveyCode,
            'subtitle' => '',
            'intro' => $intro,
            'surveythanks' => $thanks,
            'thanks' => $thanks,
            'survey_type' => $type,
            'anonymous' => 0,
            'source_id' => (int) $meta['source_id'],
            'source_activity_id' => (int) $meta['activity_id'],
            'source_moduleid' => (int) $meta['module_id'],
            'source_sectionid' => (int) $meta['section_id'],
        ];

        $questions = [];

        foreach ($xp->query($base.'/items/item') as $itemNode) {
            /** @var DOMElement $itemNode */
            $itemId = (int) ($itemNode->getAttribute('id') ?: 0);

            $itemType = trim((string) ($xp->evaluate('string(typ)', $itemNode) ?? ''));
            $presentation = (string) ($xp->evaluate('string(presentation)', $itemNode) ?? '');
            $questionText = trim((string) ($xp->evaluate('string(name)', $itemNode) ?? ''));
            $label = trim((string) ($xp->evaluate('string(label)', $itemNode) ?? ''));
            $position = (int) ($xp->evaluate('number(position)', $itemNode) ?? 0);
            $required = (int) ($xp->evaluate('number(required)', $itemNode) ?? 0);

            if ('' === $questionText) {
                $questionText = $label;
            }
            if ('' === $questionText) {
                continue;
            }

            $answers = [];
            $questionType = 'open';
            $display = 'vertical';

            $presentationDecoded = html_entity_decode($presentation, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            switch ($itemType) {
                case 'multichoice':
                    $mode = '';
                    $optionsRaw = $presentationDecoded;

                    if (preg_match('/^([rcd])>{5}(.*)$/u', $presentationDecoded, $m)) {
                        $mode = $m[1];
                        $optionsRaw = (string) $m[2];
                    }

                    $options = array_values(array_filter(array_map(
                        static fn ($v) => trim((string) $v),
                        explode('|', $optionsRaw)
                    ), static fn ($v) => '' !== $v));

                    foreach ($options as $idx => $opt) {
                        $answers[] = [
                            'option_text' => $opt,
                            'sort' => $idx + 1,
                            'value' => 0,
                        ];
                    }

                    if ('c' === $mode) {
                        $questionType = 'multipleresponse';
                    } elseif ('d' === $mode) {
                        $questionType = 'dropdown';
                    } else {
                        if (count($options) === 2) {
                            $lower = array_map(static fn ($v) => mb_strtolower($v), $options);
                            if (in_array('yes', $lower, true) && in_array('no', $lower, true)) {
                                $questionType = 'yesno';
                            } else {
                                $questionType = 'multiplechoice';
                            }
                        } else {
                            $questionType = 'multiplechoice';
                        }
                    }
                    break;

                case 'textfield':
                case 'textarea':
                    $questionType = 'open';
                    break;

                case 'numeric':
                    $questionType = 'score';
                    break;

                default:
                    $questionType = 'open';
                    break;
            }

            $questions[] = [
                'id' => $itemId > 0 ? $itemId : (count($questions) + 1),
                'survey_question' => $questionText,
                'survey_question_comment' => '',
                'survey_question_type' => $questionType,
                'type' => $questionType,
                'display' => $display,
                'sort' => $position,
                'is_required' => $required > 0,
                'answers' => $answers,
            ];
        }

        return [
            'survey' => $survey,
            'questions' => $questions,
        ];
    }

    private function readGlossaryModule(string $xmlPath): array
    {
        $doc = $this->loadXml($xmlPath);
        $xp  = new DOMXPath($doc);

        $name  = (string) ($xp->query('//glossary/name')->item(0)?->nodeValue ?? 'Glossary');
        $intro = (string) ($xp->query('//glossary/intro')->item(0)?->nodeValue ?? '');

        $categoriesByEntryId = [];
        foreach ($xp->query('//glossary/categories/category') as $categoryNode) {
            if (!$categoryNode instanceof DOMElement) {
                continue;
            }

            $categoryName = trim((string) ($xp->evaluate('string(name)', $categoryNode) ?? ''));
            if ('' === $categoryName) {
                continue;
            }

            foreach ($xp->query('category_entries/category_entry', $categoryNode) as $categoryEntryNode) {
                if (!$categoryEntryNode instanceof DOMElement) {
                    continue;
                }

                $entryId = (int) $xp->evaluate('number(entryid)', $categoryEntryNode);
                if ($entryId > 0 && !isset($categoriesByEntryId[$entryId])) {
                    $categoriesByEntryId[$entryId] = $categoryName;
                }
            }
        }

        $entries = [];
        foreach ($xp->query('//glossary/entries/entry') as $eNode) {
            /** @var DOMElement $eNode */
            $entryId    = (int) $eNode->getAttribute('id');
            $concept    = trim((string) ($xp->evaluate('string(concept)', $eNode) ?? ''));
            $definition = (string) ($xp->evaluate('string(definition)', $eNode) ?? '');
            $approved   = (int) $xp->evaluate('number(approved)', $eNode);
            $userId     = (int) $xp->evaluate('number(userid)', $eNode);
            $created    = (int) $xp->evaluate('number(timecreated)', $eNode);
            $modified   = (int) $xp->evaluate('number(timemodified)', $eNode);

            // Collect aliases
            $aliases = [];
            foreach ($xp->query('aliases/alias/alias_text', $eNode) as $aNode) {
                $aliases[] = (string) $aNode->nodeValue;
            }

            $entries[] = [
                'id'          => $entryId,
                'concept'     => $concept,
                'definition'  => $definition, // keep HTML; resolver for @@PLUGINFILE@@ can run later
                'category'    => $categoriesByEntryId[$entryId] ?? '',
                'approved'    => $approved ?: 1,
                'userid'      => $userId,
                'timecreated' => $created,
                'timemodified'=> $modified,
                'aliases'     => $aliases,
            ];
        }

        return [
            'name'        => $name,
            'description' => $intro,
            'entries'     => $entries,
        ];
    }

    /**
     * Read course-level events from /course/calendar.xml (as written by CourseExport).
     * Returns legacy-shaped payloads for the 'events' bag.
     *
     * @return array<int,array<string,mixed>>
     */
    private function readCourseEvents(string $workDir): array
    {
        $candidates = [
            rtrim($workDir, '/').'/course/events.xml',
            rtrim($workDir, '/').'/course/calendarevents.xml',
            rtrim($workDir, '/').'/course/calendar.xml',
        ];

        $path = '';
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $path = $candidate;
                break;
            }
        }

        if ('' === $path) {
            return [];
        }

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = false;

        $prev = libxml_use_internal_errors(true);
        $ok = @$doc->load($path);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (!$ok) {
            return [];
        }

        $xp = new \DOMXPath($doc);

        $evNodes = $xp->query('/events/event');
        if (!$evNodes || $evNodes->length === 0) {
            $evNodes = $xp->query('/calendar/event');
        }
        if (!$evNodes || $evNodes->length === 0) {
            return [];
        }

        $out = [];

        /** @var \DOMElement $ev */
        foreach ($evNodes as $ev) {
            $get = static function (\DOMElement $ctx, string $tag): ?string {
                $n = $ctx->getElementsByTagName($tag)->item(0);

                return $n ? (string) $n->nodeValue : null;
            };

            $name       = trim((string) ($get($ev, 'name') ?? ''));
            $desc       = (string) ($get($ev, 'description') ?? '');
            $timestartV = (string) ($get($ev, 'timestart') ?? '');
            $durationV  = (string) ($get($ev, 'timeduration') ?? $get($ev, 'duration') ?? '');
            $alldayV    = (string) ($get($ev, 'allday') ?? '');
            $visibleV   = (string) ($get($ev, 'visible') ?? '1');
            $eventtype  = (string) ($get($ev, 'eventtype') ?? 'course');
            $uuid       = (string) ($get($ev, 'uuid') ?? '');

            $toTs = static function (string $v, int $fallback = 0): int {
                if ('' === $v) {
                    return $fallback;
                }
                if (is_numeric($v)) {
                    return (int) $v;
                }

                $t = @\strtotime($v);

                return false !== $t ? (int) $t : $fallback;
            };

            $timestart = $toTs($timestartV, time());
            $duration  = max(0, (int) $durationV);
            $allday    = (int) $alldayV ? 1 : 0;
            $visible   = (int) $visibleV ? 1 : 0;

            $out[] = [
                'source_id'   => (int) $ev->getAttribute('id'),
                'name'        => '' !== $name ? $name : 'Event',
                'description' => $desc,
                'timestart'   => $timestart,
                'duration'    => $duration,
                'allday'      => $allday,
                'visible'     => $visible,
                'eventtype'   => $eventtype,
                'uuid'        => $uuid,
            ];
        }

        if ($this->debug) {
            @error_log('MOODLE_IMPORT: events loaded file='.basename($path).' count='.\count($out));
        }

        return $out;
    }

    /**
     * Restore selected buckets using the generic CourseRestorer to persist them.
     * This lets us reuse the legacy snapshot you already build.
     */
    private function restoreWithRestorer(
        string $archivePath,
        EntityManagerInterface $em,
        int $courseRealId,
        int $sessionId,
        array $allowedBuckets,          // ej: ['quizzes','quiz_question']
        ?object $courseArg = null
    ): array {
        $legacy = $courseArg ?: $this->buildLegacyCourseFromMoodleArchive($archivePath);
        $legacy->resources = isset($legacy->resources) && \is_array($legacy->resources)
            ? $this->canonicalizeResourceBags($legacy->resources)
            : [];

        $expanded = $this->expandBucketAliases($allowedBuckets);
        $legacy->resources = array_intersect_key(
            (array) $legacy->resources,
            array_flip($expanded)
        );

        $total = 0;
        foreach ($legacy->resources as $v) {
            $total += \is_array($v) ? \count($v) : 0;
        }
        if ($total === 0) {
            return ['imported' => 0, 'notes' => ['No resources to restore for '.implode(',', $allowedBuckets)]];
        }

        $restorerClass = '\\Chamilo\\CourseBundle\\Component\\CourseCopy\\CourseRestorer';
        if (!\class_exists($restorerClass)) {
            return ['imported' => 0, 'notes' => ['CourseRestorer not available']];
        }
        $restorer = new $restorerClass($em, $courseRealId, $sessionId);

        if (property_exists($restorer, 'course')) {
            $restorer->course = $legacy;
        } elseif (\method_exists($restorer, 'setCourse')) {
            $restorer->setCourse($legacy);
        }

        $destCode = (string) Container::getCourseRepository()->find($courseRealId)?->getCode();

        if (\method_exists($restorer, 'restore')) {
            $restorer->restore($destCode, $sessionId, false, false);
        } else {
            return ['imported' => 0, 'notes' => ['No supported restore() method in CourseRestorer']];
        }

        return ['imported' => $total, 'notes' => ['Restored: '.implode(',', $expanded)]];
    }

    private function expandBucketAliases(array $buckets): array
    {
        $map = [
            'quizzes'        => ['quizzes', 'quiz', \defined('RESOURCE_QUIZ') ? (string) RESOURCE_QUIZ : 'quiz'],
            'quiz'           => ['quiz', 'quizzes', \defined('RESOURCE_QUIZ') ? (string) RESOURCE_QUIZ : 'quiz'],
            'quiz_question'  => ['quiz_question', 'Exercise_Question', \defined('RESOURCE_QUIZQUESTION') ? (string) RESOURCE_QUIZQUESTION : 'quiz_question'],
            'scorm'             => ['scorm', 'scorm_documents'],
            'scorm_documents'   => ['scorm_documents', 'scorm'],
            'document'       => ['document', 'Document'],
            'forum'          => ['forum'],
            'Forum_Category' => ['Forum_Category'],
            'link'           => ['link'],
            'Link_Category'  => ['Link_Category'],
            'learnpath'          => ['learnpath'],
            'learnpath_category' => ['learnpath_category'],
            'thematic'    => ['thematic', \defined('RESOURCE_THEMATIC') ? (string) RESOURCE_THEMATIC : 'thematic'],
            'attendance'  => ['attendance', \defined('RESOURCE_ATTENDANCE') ? (string) RESOURCE_ATTENDANCE : 'attendance'],
            'gradebook'   => ['gradebook', 'Gradebook', \defined('RESOURCE_GRADEBOOK') ? (string) RESOURCE_GRADEBOOK : 'gradebook'],
            'announcement' => array_values(array_unique(array_filter([
                'announcement',
                'news',
                \defined('RESOURCE_ANNOUNCEMENT') ? (string) RESOURCE_ANNOUNCEMENT : null,
            ]))),
            'news' => ['news', 'announcement'],
        ];

        $out = [];
        foreach ($buckets as $b) {
            $b = (string) $b;
            $out = array_merge($out, $map[$b] ?? [$b]);
        }

        return array_values(array_unique($out));
    }

    /**
     * Convenience: restore a set of specific buckets using the generic CourseRestorer.
     * Keeps all logic inside MoodleImport (no new classes).
     *
     * @param string[] $buckets
     * @return array{imported:int,notes:array}
     */
    public function restoreSelectedBuckets(
        string $archivePath,
        EntityManagerInterface $em,
        int $courseRealId,
        int $sessionId = 0,
        array $buckets = [],
        ?object $courseArg = null
    ): array {
        if (empty($buckets)) {
            return ['imported' => 0, 'notes' => ['No buckets requested']];
        }

        // Delegate to the generic restorer while filtering the snapshot to the requested buckets.
        return $this->restoreWithRestorer(
            $archivePath,
            $em,
            $courseRealId,
            $sessionId,
            $buckets,
            $courseArg
        );
    }

    /** Quizzes (+ question bank minimal snapshot) */
    public function restoreQuizzes(
        string $archivePath,
        EntityManagerInterface $em,
        int $courseRealId,
        int $sessionId = 0,
        ?object $courseArg = null
    ): array {
        return $this->restoreSelectedBuckets(
            $archivePath, $em, $courseRealId, $sessionId,
            ['quizzes', 'quiz_question'],
            $courseArg
        );
    }

    /** SCORM packages */
    public function restoreScorm(
        string $archivePath,
        EntityManagerInterface $em,
        int $courseRealId,
        int $sessionId = 0,
        ?object $courseArg = null
    ): array {
        // Keep both keys for maximum compatibility with CourseRestorer implementations
        return $this->restoreSelectedBuckets(
            $archivePath, $em, $courseRealId, $sessionId,
            ['scorm_documents', 'scorm'],
            $courseArg
        );
    }

    /**
     * Archives produced from legacy data can contain a final_item with display_order=0.
     * It is a terminal LP item, so move only invalid final-item positions after all regular items.
     *
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalizeFinalItemDisplayOrder(array $items): array
    {
        $maxNonFinalOrder = 0;

        foreach ($items as $item) {
            if ('final_item' === strtolower((string) ($item['item_type'] ?? ''))) {
                continue;
            }

            $maxNonFinalOrder = max($maxNonFinalOrder, (int) ($item['display_order'] ?? 0));
        }

        $nextFinalOrder = $maxNonFinalOrder + 1;
        foreach ($items as $index => $item) {
            if ('final_item' !== strtolower((string) ($item['item_type'] ?? ''))) {
                continue;
            }

            $currentOrder = (int) ($item['display_order'] ?? 0);
            if ($currentOrder <= $maxNonFinalOrder) {
                $items[$index]['display_order'] = $nextFinalOrder++;

                continue;
            }

            $nextFinalOrder = max($nextFinalOrder, $currentOrder + 1);
        }

        return $items;
    }

    /**
     * Preferred Learnpath importer using Chamilo sidecar JSON under chamilo/learnpath.
     * Returns true if LPs (and categories) were imported from meta.
     */
    private function tryImportLearnpathMeta(string $workDir, array &$resources): bool
    {
        $base = rtrim($workDir, '/').'/chamilo/learnpath';
        $indexFile = $base.'/index.json';
        if (!is_file($indexFile)) {
            return false;
        }

        $index = $this->readJsonFile($indexFile);
        $cats = $this->readJsonFile($base.'/categories.json');

        // 1) Categories
        $resources['learnpath_category'] ??= [];
        $existingCatIds = array_map('intval', array_keys((array) ($resources['learnpath_category'] ?? [])));

        foreach ((array) ($cats['categories'] ?? []) as $c) {
            $cid = (int) ($c['id'] ?? 0);
            $title = (string) ($c['title'] ?? '');

            if ($cid <= 0) {
                continue;
            }

            if (!\in_array($cid, $existingCatIds, true)) {
                $resources['learnpath_category'][$cid] = $this->mkLegacyItem('learnpath_category', $cid, [
                    'id' => $cid,
                    'name' => $title,
                    'title' => $title,
                ]);
                $existingCatIds[] = $cid;
            }
        }

        // 2) Build indexes for item ref remapping
        $idx = $this->buildResourceIndexes($resources);

        $resources['learnpath'] ??= [];

        $imported = 0;

        // Maps from exported LP meta -> local snapshot LP ids
        $sourceLpToLocalLp = [];
        $pathToLocalLp = [];
        $titleToLocalLp = [];

        $normalizeLpPathKey = static function (?string $raw): string {
            $path = trim(str_replace('\\', '/', (string) $raw));
            $path = preg_replace('#/+#', '/', $path) ?? $path;
            $path = trim($path, '/');

            return mb_strtolower($path);
        };

        $normalizeTitleKey = static function (?string $raw): string {
            return mb_strtolower(trim((string) $raw));
        };

        // 3) Import LPs from sidecar
        foreach ((array) ($index['learnpaths'] ?? []) as $row) {
            $dir = (string) ($row['dir'] ?? '');
            if ('' === $dir) {
                continue;
            }

            $lpJson = $this->readJsonFile($base.'/'.$dir.'/learnpath.json');
            $itemsJson = $this->readJsonFile($base.'/'.$dir.'/items.json');

            $lpRaw = (array) ($lpJson['learnpath'] ?? []);
            $lpTitle = (string) ($lpRaw['title'] ?? $lpRaw['name'] ?? ($row['title'] ?? 'Lesson'));
            $lpType = (int) ($lpRaw['lp_type'] ?? $row['lp_type'] ?? 1);
            $catId = (int) ($lpRaw['category_id'] ?? $row['category_id'] ?? 0);

            $lid = $this->nextId($resources['learnpath']);

            $sourceLpId = (int) ($lpRaw['id'] ?? ($row['id'] ?? 0));
            $lpPath = (string) ($lpRaw['path'] ?? '');
            $lpRef = (string) ($lpRaw['ref'] ?? '');

            $payload = [
                'id' => $lid,
                'source_id' => $sourceLpId > 0 ? $sourceLpId : $lid,
                'lp_type' => $lpType,
                'title' => $lpTitle,
                'name' => $lpTitle,
                'path' => $lpPath,
                'ref' => $lpRef,
                'description' => (string) ($lpRaw['description'] ?? ''),
                'content_local' => (string) ($lpRaw['content_local'] ?? ''),
                'default_encoding' => (string) ($lpRaw['default_encoding'] ?? ''),
                'default_view_mod' => (string) ($lpRaw['default_view_mod'] ?? ''),
                'prevent_reinit' => (bool) ($lpRaw['prevent_reinit'] ?? false),
                'force_commit' => (bool) ($lpRaw['force_commit'] ?? false),
                'content_maker' => (string) ($lpRaw['content_maker'] ?? ''),
                'display_order' => (int) ($lpRaw['display_order'] ?? 0),
                'js_lib' => (string) ($lpRaw['js_lib'] ?? ''),
                'content_license' => (string) ($lpRaw['content_license'] ?? ''),
                'debug' => (bool) ($lpRaw['debug'] ?? false),
                'visibility' => (string) ($lpRaw['visibility'] ?? '1'),
                'author' => (string) ($lpRaw['author'] ?? ''),
                'use_max_score' => (int) ($lpRaw['use_max_score'] ?? 0),
                'autolaunch' => (int) ($lpRaw['autolaunch'] ?? 0),
                'created_on' => (string) ($lpRaw['created_on'] ?? ''),
                'modified_on' => (string) ($lpRaw['modified_on'] ?? ''),
                'published_on' => (string) ($lpRaw['published_on'] ?? ''),
                'expired_on' => (string) ($lpRaw['expired_on'] ?? ''),
                'session_id' => 0,
                'category_id' => $catId > 0 ? $catId : (array_key_first($resources['learnpath_category']) ?? 0),
                '_src' => [
                    'lp_id' => $sourceLpId,
                ],
            ];

            // Only what the backup says: the older ones do not have all of it.
            $settings = [
                'theme', 'prerequisite', 'hide_toc_frame', 'seriousgame_mode', 'max_attempts', 'subscribe_users',
                'subscribe_user_by_date', 'display_not_allowed_lp', 'accumulate_scorm_time', 'accumulate_work_time',
                'next_lp_id', 'duration', 'auto_forward_video',
            ];
            $payload += array_intersect_key($lpRaw, array_flip($settings));

            $resources['learnpath'][$lid] = $this->mkLegacyItem('learnpath', $lid, $payload, ['items', 'linked_resources']);

            $rawItems = $this->normalizeFinalItemDisplayOrder((array) ($itemsJson['items'] ?? []));
            usort(
                $rawItems,
                static fn (array $a, array $b): int => (int) ($a['display_order'] ?? 0) <=> (int) ($b['display_order'] ?? 0)
            );

            $items = [];
            foreach ($rawItems as $it) {
                $mappedRef = $this->mapLpItemRef($it, $idx, $resources);
                $srcPath = (string) ($it['path'] ?? '');
                $srcRef = $it['ref'] ?? null;
                $srcIdRef = (string) ($it['identifierref'] ?? '');

                // When we resolved a local bag id, rewrite path/identifierref so
                // CourseRestorer can look up destination_id by bag key after quizzes/surveys restore.
                // Keep original values under _src for diagnostics.
                $pathForRestore = $srcPath;
                $idRefForRestore = $srcIdRef;
                if (null !== $mappedRef && $mappedRef > 0) {
                    $itype = strtolower((string) ($it['item_type'] ?? ''));
                    if (\in_array(
                        $itype,
                        [
                            'document', 'video', 'quiz', 'quizzes', 'exercise',
                            'survey', 'feedback', 'link', 'weblink', 'url',
                            'work', 'works', 'assignment', 'student_publication', 'forum',
                        ],
                        true
                    )) {
                        $pathForRestore = (string) $mappedRef;
                        $idRefForRestore = (string) $mappedRef;
                    }
                }

                $items[] = [
                    'id' => (int) ($it['id'] ?? 0),
                    'item_type' => (string) ($it['item_type'] ?? ''),
                    'ref' => $mappedRef,
                    'title' => (string) ($it['title'] ?? ''),
                    'name' => (string) ($it['name'] ?? $lpTitle),
                    'description' => (string) ($it['description'] ?? ''),
                    'path' => $pathForRestore,
                    'identifierref' => $idRefForRestore,
                    'min_score' => (float) ($it['min_score'] ?? 0),
                    'max_score' => isset($it['max_score']) ? (float) $it['max_score'] : null,
                    'mastery_score' => isset($it['mastery_score']) ? (float) $it['mastery_score'] : null,
                    'parent_item_id' => (int) ($it['parent_item_id'] ?? 0),
                    'previous_item_id' => isset($it['previous_item_id']) ? (int) $it['previous_item_id'] : null,
                    'next_item_id' => isset($it['next_item_id']) ? (int) $it['next_item_id'] : null,
                    'display_order' => (int) ($it['display_order'] ?? 0),
                    'level' => isset($it['level'])
                        ? (int) $it['level']
                        : (isset($it['lvl']) ? (int) $it['lvl'] : null),
                    'prerequisite' => (string) ($it['prerequisite'] ?? ''),
                    'prerequisite_min_score' => isset($it['prerequisite_min_score'])
                        ? (float) $it['prerequisite_min_score']
                        : null,
                    'prerequisite_max_score' => isset($it['prerequisite_max_score'])
                        ? (float) $it['prerequisite_max_score']
                        : null,
                    'parameters' => (string) ($it['parameters'] ?? ''),
                    'launch_data' => (string) ($it['launch_data'] ?? ''),
                    'audio' => (string) ($it['audio'] ?? ''),
                    'duration' => isset($it['duration']) ? (int) $it['duration'] : null,
                    'export_allowed' => isset($it['export_allowed']) ? (bool) $it['export_allowed'] : null,
                    'max_time_allowed' => isset($it['max_time_allowed']) ? (string) $it['max_time_allowed'] : null,
                    '_src' => [
                        'ref' => $srcRef,
                        'path' => $srcPath,
                        'identifierref' => $srcIdRef,
                        'mapped_ref' => $mappedRef,
                    ],
                ];
            }

            $resources['learnpath'][$lid]->items = $items;
            $resources['learnpath'][$lid]->linked_resources = $this->collectLinkedFromLpItems($items);

            if ($sourceLpId > 0) {
                $sourceLpToLocalLp[$sourceLpId] = $lid;
            }

            $lpPathKey = $normalizeLpPathKey($lpPath);
            if ('' !== $lpPathKey) {
                $pathToLocalLp[$lpPathKey] = $lid;

                $baseName = basename($lpPathKey);
                if ('' !== $baseName) {
                    $pathToLocalLp[$baseName] = $lid;
                }
            }

            $titleKey = $normalizeTitleKey($lpTitle);
            if ('' !== $titleKey) {
                $titleToLocalLp[$titleKey] = $lid;
            }

            $imported++;
        }

        // 4) Import SCORM sidecar when present
        $scormIndex = $this->readJsonFile($base.'/scorm_index.json');
        $scormRows = (array) ($scormIndex['scorm'] ?? []);

        if (!empty($scormRows)) {
            // Prefer sidecar data over weak Moodle XML placeholders for C2->C2 reimport
            $resources['scorm'] = [];
            $resources['scorm_documents'] = [];

            foreach ($scormRows as $row) {
                if (!\is_array($row)) {
                    continue;
                }

                $raw = (array) ($row['raw'] ?? []);

                $name = trim((string) ($raw['name'] ?? $raw['title'] ?? $row['name'] ?? 'SCORM package'));
                $path = trim(str_replace('\\', '/', (string) ($raw['path'] ?? $row['path'] ?? '')), '/');
                $zip = trim(str_replace('\\', '/', (string) ($raw['zip'] ?? $row['zip'] ?? '')), '/');

                if ('' === $name && '' !== $path) {
                    $name = basename($path);
                }
                if ('' === $name && '' !== $zip) {
                    $name = basename($zip);
                }
                if ('' === $name) {
                    $name = 'SCORM package';
                }

                $sourceLpId = (int) (
                    $raw['source_lp_id']
                    ?? $row['source_lp_id']
                    ?? $raw['lp_id']
                    ?? $raw['learnpath_id']
                    ?? 0
                );

                $localLpId = 0;

                if ($sourceLpId > 0 && isset($sourceLpToLocalLp[$sourceLpId])) {
                    $localLpId = (int) $sourceLpToLocalLp[$sourceLpId];
                }

                if ($localLpId <= 0 && '' !== $path) {
                    $pathKey = $normalizeLpPathKey($path);
                    if (isset($pathToLocalLp[$pathKey])) {
                        $localLpId = (int) $pathToLocalLp[$pathKey];
                    } else {
                        $baseName = basename($pathKey);
                        if ('' !== $baseName && isset($pathToLocalLp[$baseName])) {
                            $localLpId = (int) $pathToLocalLp[$baseName];
                        }
                    }
                }

                if ($localLpId <= 0) {
                    $titleKey = $normalizeTitleKey($name);
                    if (isset($titleToLocalLp[$titleKey])) {
                        $localLpId = (int) $titleToLocalLp[$titleKey];
                    }
                }

                $sid = $this->nextId($resources['scorm']);

                $payload = [
                    'id' => $sid,
                    'source_id' => (int) ($raw['id'] ?? $row['id'] ?? $sid),
                    'source_lp_id' => $localLpId,
                    'lp_id_dest' => 0,
                    'title' => $name,
                    'name' => $name,
                    'path' => $path,
                    'zip' => $zip,
                ];

                $resources['scorm'][$sid] = $this->mkLegacyItem('scorm', $sid, $payload);
                $resources['scorm_documents'][$sid] = $this->mkLegacyItem('scorm_documents', $sid, $payload);
            }
        }

        if ($this->debug) {
            @error_log(
                'MOODLE_IMPORT: LPs from meta imported='
                .$imported
                .' scorm='.\count((array) ($resources['scorm'] ?? []))
            );
        }

        return $imported > 0;
    }

    /** Read JSON file safely; return [] on error. */
    private function readJsonFile(string $file): array
    {
        $raw = @file_get_contents($file);
        if ($raw === false) { return []; }
        $data = json_decode($raw, true);
        return \is_array($data) ? $data : [];
    }

    /**
     * Build look-up indexes over the freshly collected resources to resolve LP item refs.
     * Index by bag key, source_id, path, title, url — LP items usually store the source iid in path.
     */
    private function buildResourceIndexes(array $resources): array
    {
        $idx = [
            'documentByPath' => [],
            'documentByTitle' => [],
            'documentBySourceId' => [],
            'linkByUrl' => [],
            'linkBySourceId' => [],
            'forumByTitle' => [],
            'forumBySourceId' => [],
            'quizByTitle' => [],
            'quizBySourceId' => [],
            'surveyByTitle' => [],
            'surveyBySourceId' => [],
            'workByTitle' => [],
            'workBySourceId' => [],
            'scormByTitle' => [],
        ];

        $indexSourceIds = static function (array &$target, int $bagId, $wrap): void {
            // The items of a learning path say the id of the source course: it goes before
            // the position in the backup, which can be the same number as another resource.
            $isFree = !isset($target[$bagId]);
            $ids = [];
            if (\is_object($wrap)) {
                $ids[] = (int) ($wrap->source_id ?? 0);
                $ids[] = (int) ($wrap->id ?? 0);
                $ids[] = (int) ($wrap->iid ?? 0);
                $ids[] = (int) ($wrap->source_moduleid ?? 0);
                $ids[] = (int) ($wrap->source_activity_id ?? 0);
                if (isset($wrap->obj) && \is_object($wrap->obj)) {
                    $ids[] = (int) ($wrap->obj->source_id ?? 0);
                    $ids[] = (int) ($wrap->obj->id ?? 0);
                    $ids[] = (int) ($wrap->obj->iid ?? 0);
                    $ids[] = (int) ($wrap->obj->source_moduleid ?? 0);
                    $ids[] = (int) ($wrap->obj->source_activity_id ?? 0);
                }
            } elseif (\is_array($wrap)) {
                $ids[] = (int) ($wrap['source_id'] ?? 0);
                $ids[] = (int) ($wrap['id'] ?? 0);
                $ids[] = (int) ($wrap['iid'] ?? 0);
            }
            foreach ($ids as $sid) {
                if ($sid > 0 && $sid !== $bagId) {
                    $target[$sid] = $bagId;
                }
            }
            if ($isFree) {
                $target[$bagId] = $bagId;
            }
        };

        $docBag = (array) (
            $resources['document']
            ?? $resources['documents']
            ?? ($resources[\defined('RESOURCE_DOCUMENT') ? RESOURCE_DOCUMENT : 'document'] ?? [])
        );
        foreach ($docBag as $id => $doc) {
            $bagId = (int) $id;
            $arr = \is_object($doc) ? get_object_vars($doc) : (array) $doc;
            if (isset($doc->obj) && \is_object($doc->obj)) {
                $arr = array_merge(get_object_vars($doc->obj), $arr);
            }
            $p = (string) ($arr['path'] ?? '');
            $t = (string) ($arr['title'] ?? '');
            if ('' !== $p) {
                $idx['documentByPath'][$p] = $bagId;
                // Numeric path is often the source document iid.
                if (ctype_digit($p)) {
                    $idx['documentBySourceId'][(int) $p] = $bagId;
                }
            }
            if ('' !== $t) {
                $idx['documentByTitle'][mb_strtolower($t)][] = $bagId;
            }
            $indexSourceIds($idx['documentBySourceId'], $bagId, $doc);
        }

        $linkBag = (array) (
            $resources['link']
            ?? $resources['links']
            ?? ($resources[\defined('RESOURCE_LINK') ? RESOURCE_LINK : 'link'] ?? [])
        );
        foreach ($linkBag as $id => $lnk) {
            $bagId = (int) $id;
            $arr = \is_object($lnk) ? get_object_vars($lnk) : (array) $lnk;
            $u = (string) ($arr['url'] ?? '');
            if ('' !== $u) {
                $idx['linkByUrl'][$u] = $bagId;
            }
            $indexSourceIds($idx['linkBySourceId'], $bagId, $lnk);
        }

        foreach ((array) ($resources['forum'] ?? $resources['forums'] ?? []) as $id => $f) {
            $bagId = (int) $id;
            $arr = \is_object($f) ? get_object_vars($f) : (array) $f;
            $t = (string) ($arr['forum_title'] ?? $arr['title'] ?? '');
            if ('' !== $t) {
                $idx['forumByTitle'][mb_strtolower($t)][] = $bagId;
            }
            $indexSourceIds($idx['forumBySourceId'], $bagId, $f);
        }

        $quizBag = (array) (
            $resources['quizzes']
            ?? $resources['quiz']
            ?? ($resources[\defined('RESOURCE_QUIZ') ? RESOURCE_QUIZ : 'quiz'] ?? [])
        );
        foreach ($quizBag as $id => $q) {
            $bagId = (int) $id;
            $arr = \is_object($q) ? get_object_vars($q) : (array) $q;
            if (isset($q->obj) && \is_object($q->obj)) {
                $arr = array_merge(get_object_vars($q->obj), $arr);
            }
            $t = (string) ($arr['name'] ?? $arr['title'] ?? '');
            if ('' !== $t) {
                $idx['quizByTitle'][mb_strtolower($t)][] = $bagId;
            }
            $indexSourceIds($idx['quizBySourceId'], $bagId, $q);
        }

        $surveyBag = (array) (
            $resources['surveys']
            ?? $resources['survey']
            ?? ($resources[\defined('RESOURCE_SURVEY') ? RESOURCE_SURVEY : 'survey'] ?? [])
        );
        foreach ($surveyBag as $id => $s) {
            $bagId = (int) $id;
            $arr = \is_object($s) ? get_object_vars($s) : (array) $s;
            if (isset($s->obj) && \is_object($s->obj)) {
                $arr = array_merge(get_object_vars($s->obj), $arr);
            }
            $t = (string) ($arr['name'] ?? $arr['title'] ?? '');
            if ('' !== $t) {
                $idx['surveyByTitle'][mb_strtolower($t)][] = $bagId;
            }
            $indexSourceIds($idx['surveyBySourceId'], $bagId, $s);
        }

        $workBag = (array) (
            $resources['works']
            ?? $resources['work']
            ?? ($resources[\defined('RESOURCE_WORK') ? RESOURCE_WORK : 'work'] ?? [])
        );
        foreach ($workBag as $id => $w) {
            $bagId = (int) $id;
            $arr = \is_object($w) ? get_object_vars($w) : (array) $w;
            $t = (string) ($arr['name'] ?? $arr['title'] ?? '');
            if ('' !== $t) {
                $idx['workByTitle'][mb_strtolower($t)][] = $bagId;
            }
            $indexSourceIds($idx['workBySourceId'], $bagId, $w);
        }

        foreach ((array) ($resources['scorm'] ?? $resources['scorm_documents'] ?? []) as $id => $s) {
            $arr = \is_object($s) ? get_object_vars($s) : (array) $s;
            $t = (string) ($arr['title'] ?? $arr['name'] ?? '');
            if ('' !== $t) {
                $idx['scormByTitle'][mb_strtolower($t)][] = (int) $id;
            }
        }

        return $idx;
    }

    /**
     * Resolve LP item reference from meta (source system) into a local bag resource id.
     *
     * LP items store the source resource iid in path / identifierref (ref is often empty).
     * Prefer source-id / path matches over title so renames or duplicate titles stay correct.
     */
    private function mapLpItemRef(array $item, array $idx, array $resources): ?int
    {
        $type = strtolower((string) ($item['item_type'] ?? ''));
        $srcRef = $item['ref'] ?? null;
        $path = (string) ($item['path'] ?? '');
        $idRef = (string) ($item['identifierref'] ?? '');
        $title = mb_strtolower((string) ($item['title'] ?? ''));

        $numericCandidates = [];
        // In native Chamilo LPs, path/identifierref identify the referenced
        // resource. ref can be only the LP-local item reference (for example 5, 6,
        // 7) and may collide with sequential import bag keys. Resolve the resource
        // identifiers first and keep ref only as a compatibility fallback.
        foreach ([$path, $idRef, $srcRef] as $cand) {
            if (null === $cand || '' === $cand) {
                continue;
            }
            if (ctype_digit((string) $cand)) {
                $numericCandidates[] = (int) $cand;
            }
        }
        $numericCandidates = array_values(array_unique($numericCandidates));

        $firstFrom = static function (array $map, array $ids): ?int {
            foreach ($ids as $id) {
                if ($id > 0 && isset($map[$id])) {
                    return (int) $map[$id];
                }
            }

            return null;
        };

        switch ($type) {
            case 'document':
            case 'video':
                $hit = $firstFrom($idx['documentBySourceId'] ?? [], $numericCandidates);
                if (null !== $hit) {
                    return $hit;
                }
                if ('' !== $path && isset($idx['documentByPath'][$path])) {
                    return (int) $idx['documentByPath'][$path];
                }
                if ('' !== $title && !empty($idx['documentByTitle'][$title])) {
                    return (int) $idx['documentByTitle'][$title][0];
                }

                return null;

            case 'link':
            case 'weblink':
            case 'url':
                $hit = $firstFrom($idx['linkBySourceId'] ?? [], $numericCandidates);
                if (null !== $hit) {
                    return $hit;
                }
                if (null !== $srcRef && isset($idx['linkByUrl'][$srcRef])) {
                    return (int) $idx['linkByUrl'][$srcRef];
                }
                if ('' !== $path && isset($idx['linkByUrl'][$path])) {
                    return (int) $idx['linkByUrl'][$path];
                }

                return null;

            case 'forum':
                $hit = $firstFrom($idx['forumBySourceId'] ?? [], $numericCandidates);
                if (null !== $hit) {
                    return $hit;
                }
                if ('' !== $title && !empty($idx['forumByTitle'][$title])) {
                    return (int) $idx['forumByTitle'][$title][0];
                }

                return null;

            case 'quiz':
            case 'quizzes':
            case 'exercise':
                $hit = $firstFrom($idx['quizBySourceId'] ?? [], $numericCandidates);
                if (null !== $hit) {
                    return $hit;
                }
                if ('' !== $title && !empty($idx['quizByTitle'][$title])) {
                    return (int) $idx['quizByTitle'][$title][0];
                }

                return null;

            case 'survey':
            case 'feedback':
                $hit = $firstFrom($idx['surveyBySourceId'] ?? [], $numericCandidates);
                if (null !== $hit) {
                    return $hit;
                }
                if ('' !== $title && !empty($idx['surveyByTitle'][$title])) {
                    return (int) $idx['surveyByTitle'][$title][0];
                }

                return null;

            case 'work':
            case 'works':
            case 'assignment':
            case 'student_publication': // backups of older versions
                $hit = $firstFrom($idx['workBySourceId'] ?? [], $numericCandidates);
                if (null !== $hit) {
                    return $hit;
                }
                if ('' !== $title && !empty($idx['workByTitle'][$title])) {
                    return (int) $idx['workByTitle'][$title][0];
                }

                return null;

            case 'scorm':
                if ('' !== $title && !empty($idx['scormByTitle'][$title])) {
                    return (int) $idx['scormByTitle'][$title][0];
                }

                return null;

            default:
                return null;
        }
    }

    /**
    " Import quizzes from QuizMetaExport sidecars under chamilo/quiz/quiz_.
     * Builds 'quiz' and 'quiz_question' (and their constant-key aliases if defined).
     * Returns true if at least one quiz was imported.
     */
    private function tryImportQuizMeta(string $workDir, array &$resources): bool
    {
        $base = rtrim($workDir, '/').'/chamilo/quiz';
        if (!is_dir($base)) {
            return false;
        }

        $quizKey = \defined('RESOURCE_QUIZ') ? RESOURCE_QUIZ : 'quiz';
        $quizCompatKey = 'quizzes';

        $qqKey = \defined('RESOURCE_QUIZQUESTION') ? RESOURCE_QUIZQUESTION : 'Exercise_Question';
        $qqCompatKey = 'quiz_question';

        $imported = 0;
        $importedIds = [];

        $dh = @opendir($base);
        if (!$dh) {
            return false;
        }

        while (false !== ($entry = readdir($dh))) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $dir = $base.'/'.$entry;
            if (!is_dir($dir) || strpos($entry, 'quiz_') !== 0) {
                continue;
            }

            $quizJsonFile = $dir.'/quiz.json';
            $questionsFile = $dir.'/questions.json';
            $answersFile = $dir.'/answers.json';

            $quizWrap = $this->readJsonFile($quizJsonFile);
            $qList = $this->readJsonFile($questionsFile);

            if (empty($quizWrap) || empty($qList)) {
                if ($this->debug) {
                    @error_log("MOODLE_IMPORT: Quiz meta missing or incomplete in {$entry}");
                }
                continue;
            }

            $quizArr = (array) ($quizWrap['quiz'] ?? []);
            $questions = (array) ($qList['questions'] ?? []);

            if (!isset($resources[$quizKey])) {
                $resources[$quizKey] = [];
            }
            if (!isset($resources[$quizCompatKey])) {
                $resources[$quizCompatKey] = [];
            }
            if (!isset($resources[$qqKey])) {
                $resources[$qqKey] = [];
            }
            if (!isset($resources[$qqCompatKey])) {
                $resources[$qqCompatKey] = [];
            }

            $title = (string) ($quizArr['title'] ?? $quizArr['name'] ?? 'Quiz');
            // Two tests of a course can have the same title: do not take the one of a previous turn.
            $pending = [
                $quizKey => array_diff_key((array) $resources[$quizKey], $importedIds),
                $quizCompatKey => array_diff_key((array) $resources[$quizCompatKey], $importedIds),
            ];
            $qidLocal = $this->findExistingQuizIdByTitle($pending, $title, [$quizKey, $quizCompatKey]);
            if (!$qidLocal) {
                $qidLocal = $this->nextId($resources[$quizKey] ?? []);
            }
            $importedIds[$qidLocal] = true;

            $srcIds = array_map('intval', (array) ($quizArr['question_ids'] ?? []));
            $srcOrder = array_map('intval', (array) ($quizArr['question_orders'] ?? []));

            $normalizedQuestions = [];
            $srcToLocalQ = [];

            $nextLocalQid = $this->nextId($resources[$qqKey]);
            $nextSyntheticSrcQid = 1;

            foreach ($questions as $qArr) {
                $srcQid = (int) ($qArr['id'] ?? 0);

                if ($srcQid <= 0 || isset($srcToLocalQ[$srcQid])) {
                    while (isset($srcToLocalQ[$nextSyntheticSrcQid])) {
                        $nextSyntheticSrcQid++;
                    }
                    $srcQid = $nextSyntheticSrcQid;
                    $nextSyntheticSrcQid++;
                }

                $srcToLocalQ[$srcQid] = $nextLocalQid;
                $normalizedQuestions[] = [
                    '_src_qid' => $srcQid,
                    '_data' => (array) $qArr,
                ];
                $nextLocalQid++;
            }

            $sourceQuizId = (int) (
                $quizArr['source_moduleid']
                ?? $quizArr['moduleid']
                ?? $quizArr['source_activity_id']
                ?? $quizArr['source_id']
                ?? $quizArr['iid']
                ?? $quizArr['id']
                ?? 0
            );

            $sourceModuleId = (int) (
                $quizArr['source_moduleid']
                ?? $quizArr['moduleid']
                ?? 0
            );

            $payload = [
                'title' => (string) ($quizArr['title'] ?? $quizArr['name'] ?? ''),
                'description' => (string) ($quizArr['description'] ?? ''),
                'type' => (int) ($quizArr['type'] ?? 0),
                'random' => (int) ($quizArr['random'] ?? 0),
                'random_answers' => (bool) ($quizArr['random_answers'] ?? false),
                'results_disabled' => (int) ($quizArr['results_disabled'] ?? 0),
                'max_attempt' => (int) ($quizArr['max_attempt'] ?? 0),
                'feedback_type' => (int) ($quizArr['feedback_type'] ?? 0),
                'expired_time' => (int) ($quizArr['expired_time'] ?? 0),
                'review_answers' => (int) ($quizArr['review_answers'] ?? 0),
                'random_by_category' => (int) ($quizArr['random_by_category'] ?? 0),
                'text_when_finished' => (string) ($quizArr['text_when_finished'] ?? ''),
                'text_when_finished_failure' => (string) ($quizArr['text_when_finished_failure'] ?? ''),
                'display_category_name' => (int) ($quizArr['display_category_name'] ?? 0),
                'save_correct_answers' => (int) ($quizArr['save_correct_answers'] ?? 0),
                'propagate_neg' => (int) ($quizArr['propagate_neg'] ?? 0),
                'hide_question_title' => (bool) ($quizArr['hide_question_title'] ?? false),
                'hide_question_number' => (int) ($quizArr['hide_question_number'] ?? 0),
                'question_selection_type' => (int) ($quizArr['question_selection_type'] ?? 0),
                'access_condition' => (string) ($quizArr['access_condition'] ?? ''),
                'pass_percentage' => $quizArr['pass_percentage'] ?? null,
                'start_time' => (string) ($quizArr['start_time'] ?? ''),
                'end_time' => (string) ($quizArr['end_time'] ?? ''),
                'source_id' => $sourceQuizId > 0 ? $sourceQuizId : $qidLocal,
                'source_moduleid' => $sourceModuleId,
                'question_ids' => [],
                'question_orders' => [],
                'question_category_counts' => (array) ($quizArr['question_category_counts'] ?? []),
            ];
            // Only what the backup says: the older ones do not have all of it.
            $payload += array_intersect_key($quizArr, array_flip([
                'hide_question_type', 'prevent_backwards', 'show_previous_button', 'notifications', 'autolaunch',
                'hide_attempts_table', 'page_result_configuration', 'display_chart_degree_certainty',
                'send_email_chart_degree_certainty', 'not_display_balance_percentage_categorie_question',
                'display_chart_degree_certainty_category', 'gather_questions_categories', 'duration',
            ]));

            $localIds = [];
            $localOrder = [];

            if (!empty($srcIds) && !empty($srcOrder) && \count($srcIds) === \count($srcOrder)) {
                foreach ($srcIds as $i => $srcQid) {
                    if (isset($srcToLocalQ[$srcQid])) {
                        $localIds[] = $srcToLocalQ[$srcQid];
                        $localOrder[] = (int) $srcOrder[$i];
                    }
                }
            } else {
                usort(
                    $normalizedQuestions,
                    static fn (array $a, array $b): int =>
                        (int) (($a['_data']['_order'] ?? 0)) <=> (int) (($b['_data']['_order'] ?? 0))
                );

                foreach ($normalizedQuestions as $row) {
                    $srcQid = (int) $row['_src_qid'];
                    $qArr = (array) $row['_data'];

                    if (isset($srcToLocalQ[$srcQid])) {
                        $localIds[] = $srcToLocalQ[$srcQid];
                        $localOrder[] = (int) ($qArr['_order'] ?? 0);
                    }
                }
            }

            $payload['question_ids'] = $localIds;
            $payload['question_orders'] = $localOrder;

            $resources[$quizKey][$qidLocal] =
                $this->mkLegacyItem($quizKey, $qidLocal, $payload, ['question_ids', 'question_orders', 'question_category_counts']);
            $resources[$quizCompatKey][$qidLocal] = $resources[$quizKey][$qidLocal];

            $ansFlat = $this->readJsonFile($answersFile);
            $flatAnswers = (array) ($ansFlat['answers'] ?? []);

            foreach ($normalizedQuestions as $row) {
                $srcQid = (int) $row['_src_qid'];
                $qArr = (array) $row['_data'];
                $qid = $srcToLocalQ[$srcQid];

                $qPayload = [
                    'source_id' => $srcQid > 0 ? $srcQid : $qid,
                    'question' => (string) ($qArr['question'] ?? ''),
                    'description' => (string) ($qArr['description'] ?? ''),
                    'ponderation' => (float) ($qArr['ponderation'] ?? 0),
                    'position' => (int) ($qArr['position'] ?? 0),
                    'type' => (int) ($qArr['type'] ?? ($qArr['quiz_type'] ?? 0)),
                    'quiz_type' => (int) ($qArr['quiz_type'] ?? ($qArr['type'] ?? 0)),
                    'picture' => (string) ($qArr['picture'] ?? ''),
                    'level' => (int) ($qArr['level'] ?? 0),
                    'extra' => (string) ($qArr['extra'] ?? ''),
                    'feedback' => (string) ($qArr['feedback'] ?? ''),
                    'question_code' => (string) ($qArr['question_code'] ?? ''),
                    'mandatory' => (int) ($qArr['mandatory'] ?? 0),
                    'duration' => $qArr['duration'] ?? null,
                    'parent_media_id' => $qArr['parent_media_id'] ?? null,
                    'answers' => [],
                    'categories' => (array) ($qArr['categories'] ?? []),
                ];

                $ansList = [];
                if (isset($qArr['answers']) && \is_array($qArr['answers'])) {
                    $ansList = $qArr['answers'];
                } else {
                    foreach ($flatAnswers as $flatRow) {
                        if ((int) ($flatRow['question_id'] ?? -1) === $srcQid && isset($flatRow['data'])) {
                            $ansList[] = $flatRow['data'];
                        }
                    }
                }

                $pos = 1;
                foreach ($ansList as $a) {
                    $qPayload['answers'][] = [
                        'id' => (int) ($a['id'] ?? $pos),
                        'answer' => (string) ($a['answer'] ?? ''),
                        'comment' => (string) ($a['comment'] ?? ''),
                        'ponderation' => (float) ($a['ponderation'] ?? 0),
                        'position' => (int) ($a['position'] ?? $pos),
                        'hotspot_coordinates' => $a['hotspot_coordinates'] ?? null,
                        'hotspot_type' => $a['hotspot_type'] ?? null,
                        'correct' => $a['correct'] ?? null,
                    ];
                    $pos++;
                }

                if (isset($qArr['question_options']) && \is_array($qArr['question_options'])) {
                    $qPayload['question_options'] = array_map(
                        static fn ($o) => [
                            'id' => (int) ($o['id'] ?? 0),
                            'name' => (string) ($o['name'] ?? ''),
                            'position' => (int) ($o['position'] ?? 0),
                        ],
                        $qArr['question_options']
                    );
                }

                $resources[$qqKey][$qid] =
                    $this->mkLegacyItem($qqKey, $qid, $qPayload, ['answers', 'question_options', 'categories']);
                $resources[$qqCompatKey][$qid] = $resources[$qqKey][$qid];
            }

            $imported++;
        }

        closedir($dh);

        if ($this->debug) {
            @error_log("MOODLE_IMPORT: Quizzes from meta imported={$imported}");
        }

        return $imported > 0;
    }

    /** Find an existing quiz by title (case-insensitive) in any of the provided bags. */
    private function findExistingQuizIdByTitle(array $resources, string $title, array $bags): ?int
    {
        $needle = mb_strtolower(trim($title));
        foreach ($bags as $bag) {
            foreach ((array) ($resources[$bag] ?? []) as $id => $q) {
                $arr = \is_object($q) ? get_object_vars($q) : (array) $q;
                $t   = (string) ($arr['title'] ?? $arr['name'] ?? '');
                if ($needle !== '' && mb_strtolower($t) === $needle) {
                    return (int) $id;
                }
            }
        }
        return null;
    }

    /** Quick probe: do we have at least one chamilo/quiz/quiz_quiz.json + questions.json ? */
    private function hasQuizMeta(string $workDir): bool
    {
        $base = rtrim($workDir, '/').'/chamilo/quiz';
        if (!is_dir($base)) return false;
        if (!$dh = @opendir($base)) return false;
        while (false !== ($e = readdir($dh))) {
            if ($e === '.' || $e === '..') continue;
            $dir = $base.'/'.$e;
            if (is_dir($dir) && str_starts_with($e, 'quiz_')
                && is_file($dir.'/quiz.json') && is_file($dir.'/questions.json')) {
                closedir($dh);
                return true;
            }
        }
        closedir($dh);
        return false;
    }

    /** Quick probe: typical LearnpathMetaExport artifacts */
    private function hasLearnpathMeta(string $workDir): bool
    {
        $base = rtrim($workDir, '/').'/chamilo/learnpath';
        return is_dir($base) && (is_file($base.'/index.json') || is_file($base.'/categories.json'));
    }

    /** Quick probe: Chamilo-sidecar document index. */
    private function hasDocumentMeta(string $workDir): bool
    {
        return is_file(rtrim($workDir, '/').'/chamilo/document/index.json');
    }

    /**
     * Import the authoritative Chamilo document sidecar and materialize files under workDir/document.
     */
    private function tryImportDocumentMeta(string $workDir, array &$resources): bool
    {
        $indexFile = rtrim($workDir, '/').'/chamilo/document/index.json';
        if (!is_file($indexFile)) {
            return false;
        }

        $data = $this->readJsonFile($indexFile);
        $rows = (array) ($data['documents'] ?? []);
        if (empty($rows)) {
            return false;
        }

        $rows = $this->normalizeDocumentMetaFileFolderCollisions($workDir, $rows);

        $resources['document'] ??= [];
        $this->ensureDir($workDir.'/document');

        $existing = [];
        foreach ((array) $resources['document'] as $item) {
            $path = '';

            if (\is_object($item)) {
                $path = (string) ($item->path ?? '');
                if ('' === $path && isset($item->obj) && \is_object($item->obj)) {
                    $path = (string) ($item->obj->path ?? '');
                }
            } elseif (\is_array($item)) {
                $path = (string) ($item['path'] ?? '');
            }

            if ('' !== $path) {
                $existing[$path] = true;
            }
        }

        $ensureFolderChain = function (string $relative) use (&$resources, $workDir, &$existing): void {
            $segments = array_values(array_filter(
                explode('/', trim($relative, '/')),
                static fn ($part) => '' !== trim((string) $part)
            ));

            $acc = '/document';
            $this->ensureDir($workDir.$acc);

            foreach ($segments as $segment) {
                $acc .= '/'.$segment;
                $this->ensureDir($workDir.$acc);

                if (!isset($existing[$acc])) {
                    $this->ensureFolderLegacy($resources['document'], $acc, $segment);
                    $existing[$acc] = true;
                }
            }
        };

        $fileRows = 0;
        $materialized = 0;

        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }

            $relative = $this->normalizeImportedDocumentRelativePath((string) ($row['path'] ?? ''));
            if ('' === $relative) {
                continue;
            }

            $fileType = strtolower((string) ($row['file_type'] ?? 'file'));
            $title = trim((string) ($row['title'] ?? basename($relative)));
            $comment = (string) ($row['comment'] ?? '');
            $size = (int) ($row['size'] ?? 0);
            $visibility = $this->normalizeDocumentVisibility($row['visibility'] ?? null);

            if ('folder' === $fileType) {
                // Build parent chain without forcing intermediate visibility; apply leaf visibility.
                $parent = trim((string) dirname($relative), '.');
                if ('.' === $parent) {
                    $parent = '';
                }
                if ('' !== $parent) {
                    $ensureFolderChain($parent);
                }
                $legacyFolderPath = '/document/'.$relative;
                $this->ensureDir($workDir.$legacyFolderPath);
                $leafTitle = '' !== $title ? $title : basename($relative);
                $this->ensureFolderLegacy($resources['document'], $legacyFolderPath, $leafTitle, $visibility);
                $existing[$legacyFolderPath] = true;
                continue;
            }

            $fileRows++;

            $parent = trim((string) dirname($relative), '.');
            if ('.' === $parent) {
                $parent = '';
            }

            if ('' !== $parent) {
                $ensureFolderChain($parent);
            } else {
                $this->ensureDir($workDir.'/document');
            }

            $legacyPath = '/document/'.$relative;
            $targetAbs = rtrim($workDir, '/').$legacyPath;
            $this->ensureDir(\dirname($targetAbs));

            $contentHash = trim((string) ($row['contenthash'] ?? ''));
            $assetRelPath = ltrim((string) ($row['asset_relpath'] ?? ''), '/');

            $sourceAbs = '';
            if ('' !== $contentHash) {
                $candidate = $this->contentHashPath($workDir, $contentHash);
                if (is_file($candidate)) {
                    $sourceAbs = $candidate;
                }
            }

            if ('' === $sourceAbs && '' !== $assetRelPath) {
                $candidate = $this->confineToWorkDir($workDir, rtrim($workDir, '/').'/'.$assetRelPath);
                if ('' !== $candidate && is_file($candidate)) {
                    $sourceAbs = $candidate;
                }
            }

            if ('' !== $sourceAbs && !is_file($targetAbs)) {
                @copy($sourceAbs, $targetAbs);
            }

            if (!is_file($targetAbs)) {
                if ($this->debug) {
                    error_log('MOODLE_IMPORT: document meta file missing '.$legacyPath);
                }
                continue;
            }

            $materialized++;

            if (isset($existing[$legacyPath])) {
                // Still refresh visibility if sidecar provides it (authoritative for C2 reimport).
                if (null !== $visibility) {
                    foreach ($resources['document'] as $k => $it) {
                        $p = \is_object($it) ? (string) ($it->path ?? '') : '';
                        if ($p === $legacyPath) {
                            $it->visibility = $visibility;
                            if (isset($it->obj) && \is_object($it->obj)) {
                                $it->obj->visibility = $visibility;
                            }
                            $resources['document'][$k] = $it;
                            break;
                        }
                    }
                }
                continue;
            }

            $docId = $this->nextId($resources['document']);
            $payload = [
                'file_type' => \in_array($row['filetype'] ?? null, ['html', 'video', 'certificate'], true) ? $row['filetype'] : 'file',
                'path' => $legacyPath,
                'title' => '' !== $title ? $title : basename($relative),
                'comment' => $comment,
                'size' => (string) ($size > 0 ? $size : (@filesize($targetAbs) ?: 0)),
                'source_id' => (int) ($row['source_id'] ?? $row['id'] ?? $docId),
            ];
            if ($payload['source_id'] <= 0) {
                $payload['source_id'] = $docId;
            }
            if (null !== $visibility) {
                $payload['visibility'] = $visibility;
            }
            $resourceNodeUuid = trim((string) ($row['resource_node_uuid'] ?? ''));
            if ('' !== $resourceNodeUuid && preg_match('/^[0-9a-fA-F-]{16,64}$/', $resourceNodeUuid)) {
                $payload['resource_node_uuid'] = $resourceNodeUuid;
            }

            $resources['document'][$docId] = $this->mkLegacyItem(
                'document',
                $docId,
                $payload
            );

            $existing[$legacyPath] = true;
        }

        return $fileRows > 0 && $materialized === $fileRows;
    }

    /**
     * Resolve impossible file/folder path collisions in Chamilo document sidecars.
     *
     * Older C2 exports can contain a file path without its physical extension while
     * also using that same path as the parent of a folder. The filesystem cannot
     * materialize both entries. When files.xml contains the authoritative
     * mod_resource filename for the same content hash, keep the sidecar hierarchy
     * and restore the file with that physical filename instead.
     *
     * @param array<int,mixed> $rows
     *
     * @return array<int,mixed>
     */
    private function normalizeDocumentMetaFileFolderCollisions(string $workDir, array $rows): array
    {
        $folderPaths = [];

        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }

            if ('folder' !== strtolower((string) ($row['file_type'] ?? 'file'))) {
                continue;
            }

            $path = $this->normalizeImportedDocumentRelativePath((string) ($row['path'] ?? ''));
            if ('' !== $path) {
                $folderPaths[$path] = true;
            }
        }

        if (empty($folderPaths)) {
            return $rows;
        }

        $filenameByHash = $this->readModResourceFilenameByContentHash($workDir);

        foreach ($rows as $index => $row) {
            if (!\is_array($row) || 'folder' === strtolower((string) ($row['file_type'] ?? 'file'))) {
                continue;
            }

            $relative = $this->normalizeImportedDocumentRelativePath((string) ($row['path'] ?? ''));
            if ('' === $relative) {
                continue;
            }

            $conflicts = isset($folderPaths[$relative]);
            if (!$conflicts) {
                foreach ($folderPaths as $folderPath => $_) {
                    if (str_starts_with($folderPath, $relative.'/')) {
                        $conflicts = true;
                        break;
                    }
                }
            }

            if (!$conflicts) {
                continue;
            }

            $contentHash = strtolower(trim((string) ($row['contenthash'] ?? '')));
            $physicalName = $filenameByHash[$contentHash] ?? '';
            $physicalName = basename(str_replace('\\', '/', $physicalName));

            if ('' === $physicalName || '.' === $physicalName || '..' === $physicalName) {
                continue;
            }

            $parent = trim((string) dirname($relative), '.');
            if ('.' === $parent) {
                $parent = '';
            }

            $corrected = '' === $parent ? $physicalName : $parent.'/'.$physicalName;
            $corrected = $this->normalizeImportedDocumentRelativePath($corrected);

            if ('' === $corrected || isset($folderPaths[$corrected])) {
                continue;
            }

            if ($this->debug) {
                error_log(sprintf(
                    'MOODLE_IMPORT: corrected document meta path collision "%s" -> "%s"',
                    $relative,
                    $corrected
                ));
            }

            $row['path'] = $corrected;
            $row['parent_path'] = '' === $parent ? '' : $parent;
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * @return array<string,string> contenthash => filename
     */
    private function readModResourceFilenameByContentHash(string $workDir): array
    {
        $filesXml = rtrim($workDir, '/').'/files.xml';
        if (!is_file($filesXml)) {
            return [];
        }

        try {
            $doc = $this->loadXml($filesXml);
            $xp = new DOMXPath($doc);
        } catch (\Throwable) {
            return [];
        }

        $out = [];

        foreach ($xp->query('//file') as $file) {
            if (!$file instanceof DOMElement) {
                continue;
            }

            $component = (string) ($file->getElementsByTagName('component')->item(0)?->nodeValue ?? '');
            if ('mod_resource' !== $component) {
                continue;
            }

            $hash = strtolower(trim((string) ($file->getElementsByTagName('contenthash')->item(0)?->nodeValue ?? '')));
            $filename = trim((string) ($file->getElementsByTagName('filename')->item(0)?->nodeValue ?? ''));

            if ('' === $hash || '' === $filename || '.' === $filename) {
                continue;
            }

            $out[$hash] = $filename;
        }

        return $out;
    }

    /** Cheap reader: obtain <quiz><name> from module xml without building resources. */
    private function peekQuizTitle(string $moduleXml): ?string
    {
        try {
            $doc = $this->loadXml($moduleXml);
            $xp  = new DOMXPath($doc);
            $name = $xp->query('//quiz/name')->item(0)?->nodeValue ?? null;
            return $name ? (string) $name : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * For LP fallback items with missing 'ref', try to resolve by title against resources bags.
     * Matching is case-insensitive and checks both 'title' and 'name' fields in resources.
     */
    private function backfillLpRefsFromResources(array &$lpMap, array $resources, array $bags): void
    {
        // Build lookup: item_type => [lower(title) => id]
        $lookups = [];

        foreach ($bags as $bag) {
            foreach ((array) ($resources[$bag] ?? []) as $id => $wrap) {
                $obj = \is_object($wrap) ? $wrap : (object) $wrap;
                // candidate fields
                $title = '';
                if (isset($obj->title) && \is_string($obj->title)) {
                    $title = $obj->title;
                } elseif (isset($obj->name) && \is_string($obj->name)) {
                    $title = $obj->name;
                } elseif (isset($obj->obj) && \is_object($obj->obj)) {
                    $title = (string) ($obj->obj->title ?? $obj->obj->name ?? '');
                }
                if ($title === '') continue;

                $key = mb_strtolower($title);
                $typeKey = $this->normalizeItemTypeKey($bag); // e.g. 'quiz' for ['quiz','quizzes']
                if (!isset($lookups[$typeKey])) $lookups[$typeKey] = [];
                $lookups[$typeKey][$key] = (int) $id;
            }
        }

        // Walk all LP items and fill 'ref' when empty
        foreach ($lpMap as &$lp) {
            foreach ($lp['items'] as &$it) {
                if (!empty($it['ref'])) continue;
                $type = $this->normalizeItemTypeKey((string) ($it['item_type'] ?? ''));
                $t    = mb_strtolower((string) ($it['title'] ?? ''));
                if ($t !== '' && isset($lookups[$type][$t])) {
                    $it['ref'] = $lookups[$type][$t];
                }
            }
            unset($it);
        }
        unset($lp);
    }

    /** Normalize various bag/item_type labels into a stable key used in lookup. */
    private function normalizeItemTypeKey(string $s): string
    {
        $s = strtolower($s);
        return match ($s) {
            'quizzes', 'quiz', \defined('RESOURCE_QUIZ') ? strtolower((string) RESOURCE_QUIZ) : 'quiz' => 'quiz',
            'document', 'documents' => 'document',
            'forum', 'forums' => 'forum',
            'link', 'links' => 'link',
            'scorm', 'scorm_documents' => 'scorm',
            'coursedescription'   => 'course_description',
            'course_descriptions' => 'course_description',
            default => $s,
        };
    }

    /** Merge bag aliases into canonical keys to avoid duplicate groups. */
    private function canonicalizeResourceBags(array $res): array
    {
        // Canonical keys (fall back to strings if constants not defined)
        $QUIZ_KEY = \defined('RESOURCE_QUIZ') ? RESOURCE_QUIZ : 'quiz';
        $QQ_KEY   = \defined('RESOURCE_QUIZQUESTION') ? RESOURCE_QUIZQUESTION : 'quiz_question';

        // ---- Quizzes ----
        $mergedQuiz = [];
        foreach (['quizzes', 'quiz', 'Exercise', $QUIZ_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $item) {
                    $mergedQuiz[(int)$id] = $item;
                }
            }
            unset($res[$k]);
        }
        $res[$QUIZ_KEY] = $mergedQuiz;

        // ---- Quiz Questions ----
        $mergedQQ = [];
        foreach (['quiz_question', 'Exercise_Question', $QQ_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $item) {
                    $mergedQQ[(int)$id] = $item;
                }
            }
            unset($res[$k]);
        }
        $res[$QQ_KEY] = $mergedQQ;

        $THEM_KEY = \defined('RESOURCE_THEMATIC') ? RESOURCE_THEMATIC : 'thematic';
        $mergedThematic = [];
        foreach (['thematic', $THEM_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $item) {
                    $mergedThematic[(int)$id] = $item;
                }
            }
            unset($res[$k]);
        }
        if (!empty($mergedThematic)) {
            $res[$THEM_KEY] = $mergedThematic;
        }

        $ATT_KEY = \defined('RESOURCE_ATTENDANCE') ? RESOURCE_ATTENDANCE : 'attendance';
        $merged = [];
        foreach (['attendance', $ATT_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $it) { $merged[(int)$id] = $it; }
            }
            unset($res[$k]);
        }
        if ($merged) { $res[$ATT_KEY] = $merged; }

        $GB_KEY = \defined('RESOURCE_GRADEBOOK') ? RESOURCE_GRADEBOOK : 'gradebook';
        $merged = [];
        foreach (['gradebook', 'Gradebook', $GB_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $it) { $merged[(int)$id] = $it; }
            }
            unset($res[$k]);
        }
        if ($merged) { $res[$GB_KEY] = $merged; }

        // ---- Surveys (RESOURCE_SURVEY = 'survey'; importer historically used 'surveys') ----
        $SURVEY_KEY = \defined('RESOURCE_SURVEY') ? RESOURCE_SURVEY : 'survey';
        $mergedSurvey = [];
        foreach (['surveys', 'survey', $SURVEY_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $it) {
                    $mergedSurvey[(int) $id] = $it;
                }
            }
            unset($res[$k]);
        }
        if ($mergedSurvey) {
            $res[$SURVEY_KEY] = $mergedSurvey;
        }

        $SQ_KEY = \defined('RESOURCE_SURVEYQUESTION') ? RESOURCE_SURVEYQUESTION : 'survey_question';
        $mergedSQ = [];
        foreach (['survey_question', 'survey_questions', $SQ_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $it) {
                    $mergedSQ[(int) $id] = $it;
                }
            }
            unset($res[$k]);
        }
        if ($mergedSQ) {
            $res[$SQ_KEY] = $mergedSQ;
        }

        // ---- Documents ----
        $DOC_KEY = \defined('RESOURCE_DOCUMENT') ? RESOURCE_DOCUMENT : 'document';
        $mergedDoc = [];
        foreach (['document', 'documents', $DOC_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $it) {
                    $mergedDoc[(int) $id] = $it;
                }
            }
            unset($res[$k]);
        }
        if ($mergedDoc) {
            $res[$DOC_KEY] = $mergedDoc;
        }

        // ---- Links / works / forums (aliases used across importer + restorer) ----
        $LINK_KEY = \defined('RESOURCE_LINK') ? RESOURCE_LINK : 'link';
        $mergedLink = [];
        foreach (['link', 'links', $LINK_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $it) {
                    $mergedLink[(int) $id] = $it;
                }
            }
            unset($res[$k]);
        }
        if ($mergedLink) {
            $res[$LINK_KEY] = $mergedLink;
        }

        $WORK_KEY = \defined('RESOURCE_WORK') ? RESOURCE_WORK : 'work';
        $mergedWork = [];
        foreach (['works', 'work', 'assignment', 'student_publication', $WORK_KEY] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $it) {
                    $mergedWork[(int) $id] = $it;
                }
            }
            unset($res[$k]);
        }
        if ($mergedWork) {
            $res[$WORK_KEY] = $mergedWork;
        }

        $mergedForum = [];
        foreach (['forum', 'forums'] as $k) {
            if (!empty($res[$k]) && \is_array($res[$k])) {
                foreach ($res[$k] as $id => $it) {
                    $mergedForum[(int) $id] = $it;
                }
            }
            unset($res[$k]);
        }
        if ($mergedForum) {
            $res['forum'] = $mergedForum;
        }

        return $res;
    }

    /**
     * Import Thematic sidecars written by ThematicMetaExport.
     * Authoritative: if present, replaces any pre-filled bag.
     *
     * @return bool true if at least one thematic was imported
     */
    private function tryImportThematicMeta(string $workDir, array &$resources): bool
    {
        $THEM_KEY = \defined('RESOURCE_THEMATIC') ? RESOURCE_THEMATIC : 'thematic';

        $base = rtrim($workDir, '/').'/chamilo/thematic';
        if (!is_dir($base)) {
            return false;
        }

        // 1) Discover files (prefer manifest, fallback to glob)
        $files = [];
        $manifest = @json_decode((string)@file_get_contents(rtrim($workDir, '/').'/chamilo/manifest.json'), true);
        if (\is_array($manifest['items'] ?? null)) {
            foreach ($manifest['items'] as $it) {
                if (($it['kind'] ?? '') === 'thematic' && !empty($it['path'])) {
                    $path = $this->confineToWorkDir($workDir, rtrim($workDir, '/').'/'.ltrim((string)$it['path'], '/'));
                    if ('' !== $path && is_file($path)) {
                        $files[] = $path;
                    }
                }
            }
        }
        if (empty($files)) {
            foreach ((array)@glob($base.'/thematic_*.json') as $f) {
                if (is_file($f)) {
                    $files[] = $f;
                }
            }
        }
        if (empty($files)) {
            return false;
        }

        // Authoritative: reset bag to avoid duplicates
        $resources[$THEM_KEY] = [];

        $imported = 0;
        foreach ($files as $f) {
            $payload = @json_decode((string)@file_get_contents($f), true);
            if (!\is_array($payload)) {
                continue;
            }

            // Exporter shape: { "type":"thematic", ..., "title","content","active","advances":[...], "plans":[...] }
            $title   = (string)($payload['title']   ?? 'Thematic');
            $content = (string)($payload['content'] ?? '');
            $active  = (int)   ($payload['active']  ?? 1);

            // Prefer explicit id inside nested shapes if present
            $iid = (int)($payload['id'] ?? 0);
            if ($iid <= 0) {
                // Derive from filename thematic_{moduleId}.json or moduleid
                $iid = (int)($payload['moduleid'] ?? 0);
                if ($iid <= 0 && preg_match('/thematic_(\d+)\.json$/', (string)$f, $m)) {
                    $iid = (int)$m[1];
                }
                if ($iid <= 0) {
                    $iid = $this->nextId($resources[$THEM_KEY] ?? []);
                }
            }

            // Normalize lists
            $advances = [];
            foreach ((array)($payload['advances'] ?? []) as $a) {
                $a = (array)$a;
                $advances[] = [
                    'id'            => (int)   ($a['id'] ?? ($a['iid'] ?? 0)),
                    'thematic_id'   => (int)   ($a['thematic_id'] ?? $iid),
                    'content'       => (string)($a['content'] ?? ''),
                    'start_date'    => (string)($a['start_date'] ?? ''),
                    'duration'      => (int)   ($a['duration'] ?? 0),
                    'done_advance'  => (bool)  ($a['done_advance'] ?? false),
                    'attendance_id' => (int)   ($a['attendance_id'] ?? 0),
                    'room_id'       => (int)   ($a['room_id'] ?? 0),
                ];
            }

            $plans = [];
            foreach ((array)($payload['plans'] ?? []) as $p) {
                $p = (array)$p;
                $plans[] = [
                    'id'               => (int)   ($p['id'] ?? ($p['iid'] ?? 0)),
                    'thematic_id'      => (int)   ($p['thematic_id'] ?? $iid),
                    'title'            => (string)($p['title'] ?? ''),
                    'description'      => (string)($p['description'] ?? ''),
                    'description_type' => (int)   ($p['description_type'] ?? 0),
                ];
            }

            // mkLegacyItem wrapper with explicit list fields
            $item = $this->mkLegacyItem($THEM_KEY, $iid, [
                'id'      => $iid,
                'title'   => $title,
                'content' => $content,
                'active'  => $active,
            ], ['thematic_advance_list','thematic_plan_list']);

            // Attach lists on the wrapper (builder-friendly)
            $item->thematic_advance_list = $advances;
            $item->thematic_plan_list    = $plans;

            $resources[$THEM_KEY][$iid] = $item;
            $imported++;
        }

        if ($this->debug) {
            @error_log('MOODLE_IMPORT: Thematic meta imported='.$imported);
        }

        return $imported > 0;
    }

    /**
     * Import Attendance sidecars written by AttendanceMetaExport.
     * Authoritative: if present, replaces any pre-filled bag to avoid duplicates.
     *
     * @return bool true if at least one attendance was imported
     */
    private function tryImportAttendanceMeta(string $workDir, array &$resources): bool
    {
        $ATT_KEY = \defined('RESOURCE_ATTENDANCE') ? RESOURCE_ATTENDANCE : 'attendance';
        $base    = rtrim($workDir, '/').'/chamilo/attendance';
        if (!is_dir($base)) {
            return false;
        }

        // 1) Discover files via manifest (preferred), fallback to glob
        $files = [];
        $manifestFile = rtrim($workDir, '/').'/chamilo/manifest.json';
        $manifest = @json_decode((string)@file_get_contents($manifestFile), true);
        if (\is_array($manifest['items'] ?? null)) {
            foreach ($manifest['items'] as $it) {
                if (($it['kind'] ?? '') === 'attendance' && !empty($it['path'])) {
                    $path = $this->confineToWorkDir($workDir, rtrim($workDir, '/').'/'.ltrim((string)$it['path'], '/'));
                    if ('' !== $path && is_file($path)) {
                        $files[] = $path;
                    }
                }
            }
        }
        if (empty($files)) {
            foreach ((array)@glob($base.'/attendance_*.json') as $f) {
                if (is_file($f)) {
                    $files[] = $f;
                }
            }
        }
        if (empty($files)) {
            return false;
        }

        // Authoritative: clear bag to avoid duplicates
        $resources[$ATT_KEY] = [];

        $imported = 0;
        foreach ($files as $f) {
            $payload = @json_decode((string)@file_get_contents($f), true);
            if (!\is_array($payload)) {
                continue;
            }

            // ---- Map top-level fields (robust against naming variants)
            $iid   = (int)($payload['id'] ?? 0);
            if ($iid <= 0) {
                $iid = (int)($payload['moduleid'] ?? 0);
            }
            if ($iid <= 0 && preg_match('/attendance_(\d+)\.json$/', (string)$f, $m)) {
                $iid = (int)$m[1];
            }
            if ($iid <= 0) {
                $iid = $this->nextId($resources[$ATT_KEY] ?? []);
            }

            $title = (string)($payload['title'] ?? $payload['name'] ?? 'Attendance');
            $desc  = (string)($payload['description'] ?? $payload['intro'] ?? '');
            $active= (int)   ($payload['active'] ?? 1);
            $locked= (int)   ($payload['locked'] ?? 0);

            // Qualify block may be nested or flattened
            $qual   = \is_array($payload['qualify'] ?? null) ? $payload['qualify'] : [];
            $qualTitle = (string)($qual['title'] ?? $payload['attendance_qualify_title'] ?? '');
            $qualMax   = (int)   ($qual['max']   ?? $payload['attendance_qualify_max'] ?? 0);
            $weight    = (float) ($qual['weight']?? $payload['attendance_weight'] ?? 0.0);

            // ---- Normalize calendars
            $calIn  = (array)($payload['calendars'] ?? []);
            $cals   = [];
            foreach ($calIn as $c) {
                if (!\is_array($c) && !\is_object($c)) {
                    continue;
                }
                $c = (array)$c;
                $cid   = (int)($c['id'] ?? $c['iid'] ?? 0);
                $aid   = (int)($c['attendance_id'] ?? $iid);
                $dt    = (string)($c['date_time'] ?? $c['datetime'] ?? '');
                $done  = (bool)  ($c['done_attendance'] ?? false);
                $block = (bool)  ($c['blocked'] ?? false);
                $dur   = $c['duration'] ?? null;
                $dur   = (null !== $dur) ? (int)$dur : null;

                $cals[] = [
                    'id'              => $cid > 0 ? $cid : $this->nextId($cals),
                    'attendance_id'   => $aid,
                    'date_time'       => $dt,
                    'done_attendance' => $done,
                    'blocked'         => $block,
                    'duration'        => $dur,
                ];
            }

            // ---- Wrap as legacy item compatible with builder
            $item = $this->mkLegacyItem(
                $ATT_KEY,
                $iid,
                [
                    'id'                        => $iid,
                    'title'                     => $title,
                    'name'                      => $title,   // keep alias
                    'description'               => $desc,
                    'active'                    => $active,
                    'attendance_qualify_title'  => $qualTitle,
                    'attendance_qualify_max'    => $qualMax,
                    'attendance_weight'         => $weight,
                    'locked'                    => $locked,
                ],
                ['attendance_calendar'] // list fields that will be appended below
            );

            // Attach calendars collection on the wrapper
            $item->attendance_calendar = $cals;

            $resources[$ATT_KEY][$iid] = $item;
            $imported++;
        }

        if ($this->debug) {
            @error_log('MOODLE_IMPORT: Attendance meta imported='.$imported);
        }

        return $imported > 0;
    }

    /**
     * Import Gradebook sidecars written by GradebookMetaExport.
     * Authoritative: if present, replaces any pre-filled bag to avoid duplicates.
     *
     * @return bool true if at least one gradebook was imported
     */
    private function tryImportGradebookMeta(string $workDir, array &$resources): bool
    {
        $GB_KEY = \defined('RESOURCE_GRADEBOOK') ? RESOURCE_GRADEBOOK : 'gradebook';
        $base   = rtrim($workDir, '/').'/chamilo/gradebook';
        if (!is_dir($base)) {
            return false;
        }

        // 1) Discover files via manifest (preferred), fallback to glob
        $files = [];
        $manifestFile = rtrim($workDir, '/').'/chamilo/manifest.json';
        $manifest = @json_decode((string)@file_get_contents($manifestFile), true);
        if (\is_array($manifest['items'] ?? null)) {
            foreach ($manifest['items'] as $it) {
                if (($it['kind'] ?? '') === 'gradebook' && !empty($it['path'])) {
                    $path = $this->confineToWorkDir($workDir, rtrim($workDir, '/').'/'.ltrim((string)$it['path'], '/'));
                    if ('' !== $path && is_file($path)) {
                        $files[] = $path;
                    }
                }
            }
        }
        if (empty($files)) {
            foreach ((array)@glob($base.'/gradebook_*.json') as $f) {
                if (is_file($f)) {
                    $files[] = $f;
                }
            }
        }
        if (empty($files)) {
            return false;
        }

        // Authoritative: clear bag to avoid duplicates
        $resources[$GB_KEY] = [];

        $imported = 0;
        foreach ($files as $f) {
            $payload = @json_decode((string)@file_get_contents($f), true);
            if (!\is_array($payload)) {
                continue;
            }

            // Categories are already serialized by the builder; pass them through.
            $categories = \is_array($payload['categories'] ?? null) ? $payload['categories'] : [];

            // Determine a stable id (not really used by Moodle, but kept for parity)
            $iid = (int)($payload['id'] ?? 0);
            if ($iid <= 0) { $iid = (int)($payload['moduleid'] ?? 0); }
            if ($iid <= 0 && preg_match('/gradebook_(\d+)\.json$/', (string)$f, $m)) {
                $iid = (int)$m[1];
            }
            if ($iid <= 0) { $iid = 1; }

            // Build a minimal legacy-like object compatible with GradebookMetaExport::findGradebookBackup()
            $gb = (object)[
                // matches what the exporter looks for
                'categories' => $categories,

                // helpful hints
                'id'        => $iid,
                'source_id' => $iid,
                'title'     => (string)($payload['title'] ?? 'Gradebook'),
            ];

            // Store in canonical bag
            $resources[$GB_KEY][$iid] = $gb;
            $imported++;
        }

        if ($this->debug) {
            @error_log('MOODLE_IMPORT: Gradebook meta imported='.$imported);
        }

        return $imported > 0;
    }

    /**
     * Import course illustration from Chamilo sidecar or Moodle overviewfiles in files.xml.
     *
     * @return bool true when a usable illustration entry was added to resources
     */
    private function tryImportCourseIllustrationMeta(string $workDir, array &$resources): bool
    {
        $resources['course_illustration'] = $resources['course_illustration'] ?? [];

        $meta = null;
        $sidecar = rtrim($workDir, '/').'/chamilo/course/illustration.json';
        if (is_file($sidecar)) {
            $decoded = $this->readJsonFile($sidecar);
            if (\is_array($decoded) && !empty($decoded['contenthash'])) {
                $meta = $decoded;
            }
        }

        if (null === $meta) {
            $meta = $this->findOverviewFileFromFilesXml($workDir);
        }

        if (null === $meta || empty($meta['contenthash'])) {
            return false;
        }

        $contentHash = trim((string) $meta['contenthash']);
        if ('' === $contentHash || !preg_match('/^[a-f0-9]{40}$/i', $contentHash)) {
            return false;
        }

        $sourceAbs = $this->contentHashPath($workDir, $contentHash);
        if (!is_file($sourceAbs)) {
            if ($this->debug) {
                @error_log('MOODLE_IMPORT: course illustration blob missing for hash='.$contentHash);
            }

            return false;
        }

        $filename = basename(str_replace('\\', '/', (string) ($meta['filename'] ?? 'course_image.jpg')));
        if ('' === $filename || '.' === $filename) {
            $filename = 'course_image.jpg';
        }

        $mimetype = trim((string) ($meta['mimetype'] ?? ''));
        if ('' === $mimetype) {
            $mimetype = 'application/octet-stream';
        }

        $filesize = (int) ($meta['filesize'] ?? 0);
        if ($filesize <= 0) {
            $stat = @stat($sourceAbs);
            $filesize = (int) ($stat['size'] ?? 0);
        }

        $resources['course_illustration'][1] = $this->mkLegacyItem('course_illustration', 1, [
            'id' => 1,
            'source_id' => 1,
            'contenthash' => strtolower($contentHash),
            'filename' => $filename,
            'mimetype' => $mimetype,
            'filesize' => $filesize,
            'component' => 'course',
            'filearea' => 'overviewfiles',
            'itemid' => 0,
        ]);

        if ($this->debug) {
            @error_log('MOODLE_IMPORT: course illustration imported hash='.$contentHash.' file='.$filename);
        }

        return true;
    }

    /**
     * Import base-course tool visibility from chamilo/course/tools.json.
     *
     * @return bool true when at least one tool entry was imported
     */
    private function tryImportCourseToolsMeta(string $workDir, array &$resources): bool
    {
        $resources['course_tools'] = $resources['course_tools'] ?? [];

        $sidecar = rtrim($workDir, '/').'/chamilo/course/tools.json';
        if (!is_file($sidecar)) {
            return false;
        }

        $decoded = $this->readJsonFile($sidecar);
        $rows = (array) ($decoded['tools'] ?? []);
        if (empty($rows)) {
            return false;
        }

        $imported = 0;
        foreach ($rows as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            if ('' === $title) {
                continue;
            }

            // Tool keys are platform-defined identifiers (e.g. document, course_homepage).
            // Reject path-like or otherwise unexpected values.
            if (1 !== preg_match('/^[A-Za-z][A-Za-z0-9_\-]{0,127}$/', $title)) {
                continue;
            }

            $visibility = array_key_exists('visibility', $row)
                ? (bool) $row['visibility']
                : true;
            $position = (int) ($row['position'] ?? 0);
            $id = $imported + 1;

            $resources['course_tools'][$id] = $this->mkLegacyItem('course_tools', $id, [
                'id' => $id,
                'source_id' => $id,
                'title' => $title,
                'visibility' => $visibility,
                'position' => $position,
            ]);
            $imported++;
        }

        if ($this->debug) {
            @error_log('MOODLE_IMPORT: course tools imported='.$imported);
        }

        return $imported > 0;
    }

    /**
     * Import course settings from chamilo/course/settings.json.
     *
     * The controller decides whether this bag is applied. Selective imports never
     * restore it; keeping it in the snapshot lets the full restore path stay explicit.
     */
    private function tryImportCourseSettingsMeta(string $workDir, array &$resources): bool
    {
        $resources['course_settings'] = $resources['course_settings'] ?? [];

        $sidecar = rtrim($workDir, '/').'/chamilo/course/settings.json';
        if (!is_file($sidecar)) {
            return false;
        }

        $decoded = $this->readJsonFile($sidecar);
        $items = \is_array($decoded) ? ($decoded['settings'] ?? null) : null;
        if (!\is_array($items)) {
            return false;
        }

        $imported = 0;
        foreach (array_slice($items, 0, 1000) as $raw) {
            if (!\is_array($raw)) {
                continue;
            }

            $variable = trim((string) ($raw['variable'] ?? ''));
            if ('' === $variable || !preg_match('/^[A-Za-z0-9_.:-]{1,255}$/D', $variable)) {
                continue;
            }

            $value = $raw['value'] ?? null;
            if (null !== $value && !\is_scalar($value)) {
                continue;
            }

            $id = $this->nextId($resources['course_settings']);
            $resources['course_settings'][$id] = $this->mkLegacyItem('course_settings', $id, [
                'id' => $id,
                'variable' => $variable,
                'value' => null === $value ? null : $this->truncateCourseSettingValue((string) $value),
                'category' => $this->normalizeCourseSettingMetaString($raw['category'] ?? null),
                'subkey' => $this->normalizeCourseSettingMetaString($raw['subkey'] ?? null),
                'type' => $this->normalizeCourseSettingMetaString($raw['type'] ?? null),
                'title' => $this->normalizeCourseSettingMetaString($raw['title'] ?? null) ?: $variable,
                'comment' => $this->normalizeCourseSettingMetaString($raw['comment'] ?? null),
                'subkeytext' => $this->normalizeCourseSettingMetaString($raw['subkeytext'] ?? null),
            ]);
            $imported++;
        }

        if ($this->debug) {
            @error_log('MOODLE_IMPORT: Course settings meta imported='.$imported);
        }

        return $imported > 0;
    }

    private function normalizeCourseSettingMetaString(mixed $value): ?string
    {
        if (null === $value || !\is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);
        if ('' === $value) {
            return '';
        }

        return \function_exists('mb_substr') ? \mb_substr($value, 0, 255) : substr($value, 0, 255);
    }

    private function truncateCourseSettingValue(string $value): string
    {
        return \function_exists('mb_substr') ? \mb_substr($value, 0, 65535) : substr($value, 0, 65535);
    }

    /**
     * Locate Moodle course overview image entry in files.xml.
     *
     * @return array<string,mixed>|null
     */
    private function findOverviewFileFromFilesXml(string $workDir): ?array
    {
        $filesXml = rtrim($workDir, '/').'/files.xml';
        if (!is_file($filesXml)) {
            return null;
        }

        try {
            $doc = $this->loadXml($filesXml);
            $xp = new DOMXPath($doc);
            $nodes = $xp->query('//file');
            if (!$nodes) {
                return null;
            }

            foreach ($nodes as $node) {
                if (!$node instanceof DOMElement) {
                    continue;
                }
                $component = trim((string) ($xp->evaluate('string(component)', $node) ?? ''));
                $filearea = trim((string) ($xp->evaluate('string(filearea)', $node) ?? ''));
                if ('course' !== $component || 'overviewfiles' !== $filearea) {
                    continue;
                }

                $filename = trim((string) ($xp->evaluate('string(filename)', $node) ?? ''));
                // Moodle directory placeholders use filename="." — skip them.
                if ('' === $filename || '.' === $filename) {
                    continue;
                }

                $contenthash = trim((string) ($xp->evaluate('string(contenthash)', $node) ?? ''));
                if ('' === $contenthash || !preg_match('/^[a-f0-9]{40}$/i', $contenthash)) {
                    continue;
                }

                return [
                    'contenthash' => strtolower($contenthash),
                    'filename' => basename(str_replace('\\', '/', $filename)),
                    'mimetype' => trim((string) ($xp->evaluate('string(mimetype)', $node) ?? '')),
                    'filesize' => (int) ($xp->evaluate('string(filesize)', $node) ?? 0),
                    'component' => 'course',
                    'filearea' => 'overviewfiles',
                    'itemid' => 0,
                ];
            }
        } catch (Throwable $e) {
            if ($this->debug) {
                @error_log('MOODLE_IMPORT: files.xml overviewfiles scan error: '.$e->getMessage());
            }
        }

        return null;
    }

    /**
     * Read activities/wiki_{moduleId}/wiki.xml and return:
     *  - meta: module-level info (name, moduleid, sectionid)
     *  - pages: array of pages with id,title,content,contentformat,version,userid,timecreated,timemodified
     */
    private function readWikiModuleFull(string $xmlPath): array
    {
        $document = $this->loadXml($xmlPath);
        $xpath = new DOMXPath($document);
        $activity = $xpath->query('/activity')->item(0);
        $moduleId = (int) ($activity?->getAttribute('moduleid') ?? 0);
        $name = (string) ($xpath->query('//wiki/name')->item(0)?->nodeValue ?? 'Wiki');
        $sectionId = (int) ($activity?->getAttribute('contextid') ?? 0);
        $pages = [];

        foreach ($xpath->query('//wiki/subwikis/subwiki/pages/page') as $pageNode) {
            if (!$pageNode instanceof DOMElement) {
                continue;
            }

            $pageId = (int) ($pageNode->getAttribute('id') ?: 0);
            if ($pageId <= 0) {
                continue;
            }
            $title = (string) ($pageNode->getElementsByTagName('title')->item(0)?->nodeValue ?? ('Wiki page '.$pageId));
            $pageUserId = (int) ($pageNode->getElementsByTagName('userid')->item(0)?->nodeValue ?? 0);
            $timeCreated = (int) ($pageNode->getElementsByTagName('timecreated')->item(0)?->nodeValue ?? time());
            $timeModified = (int) ($pageNode->getElementsByTagName('timemodified')->item(0)?->nodeValue ?? $timeCreated);
            $cachedContent = (string) ($pageNode->getElementsByTagName('cachedcontent')->item(0)?->nodeValue ?? '');
            $versionsElement = $pageNode->getElementsByTagName('versions')->item(0);
            $hasVersions = false;

            if ($versionsElement instanceof DOMElement) {
                foreach ($versionsElement->getElementsByTagName('version') as $versionNode) {
                    // Each version has inside its number, in an element with the same name.
                    if (!$versionNode instanceof DOMElement || $versionNode->parentNode !== $versionsElement) {
                        continue;
                    }
                    $hasVersions = true;
                    $versionNumber = max(1, (int) ($versionNode->getElementsByTagName('version')->item(0)?->nodeValue ?? 1));
                    $versionTime = (int) ($versionNode->getElementsByTagName('timecreated')->item(0)?->nodeValue ?? $timeModified);
                    $versionUserId = (int) ($versionNode->getElementsByTagName('userid')->item(0)?->nodeValue ?? $pageUserId);
                    $content = (string) ($versionNode->getElementsByTagName('content')->item(0)?->nodeValue ?? '');
                    if ('' === trim($content)) {
                        $content = $cachedContent;
                    }

                    $pages[] = [
                        'id' => $pageId,
                        'version_id' => (int) ($versionNode->getAttribute('id') ?: 0),
                        'title' => $title,
                        'content' => $content,
                        'contentformat' => 'html',
                        'version' => $versionNumber,
                        'timecreated' => $timeCreated,
                        'timemodified' => $versionTime,
                        'userid' => $versionUserId,
                        'reflink' => $this->slugify($title),
                    ];
                }
            }

            if (!$hasVersions) {
                $pages[] = [
                    'id' => $pageId,
                    'version_id' => 0,
                    'title' => $title,
                    'content' => $cachedContent,
                    'contentformat' => 'html',
                    'version' => 1,
                    'timecreated' => $timeCreated,
                    'timemodified' => $timeModified,
                    'userid' => $pageUserId,
                    'reflink' => $this->slugify($title),
                ];
            }
        }

        usort(
            $pages,
            static fn (array $left, array $right): int => [
                $left['id'],
                $left['version'],
                $left['version_id'],
            ] <=> [
                $right['id'],
                $right['version'],
                $right['version_id'],
            ],
        );

        $homePageId = null;
        $homeCandidates = array_fill_keys(array_map(
            fn (string $candidate): string => $this->slugify($candidate),
            ['index', 'home', 'homepage', 'home-page', 'main-page', 'inicio', 'portada'],
        ), true);
        foreach ($pages as $page) {
            if (isset($homeCandidates[(string) $page['reflink']])) {
                $homePageId = (int) $page['id'];
                break;
            }
        }
        if (null === $homePageId && [] !== $pages) {
            $homePageId = (int) $pages[0]['id'];
        }
        if (null !== $homePageId) {
            foreach ($pages as &$page) {
                if ((int) $page['id'] === $homePageId) {
                    $page['reflink'] = 'index';
                }
            }
            unset($page);
        }

        return [
            [
                'moduleid' => $moduleId,
                'sectionid' => $sectionId,
                'name' => $name,
            ],
            $pages,
        ];
    }


    private function rewritePluginfileBasic(string $html, string $context): string
    {
        if ($html === '' || !str_contains($html, '@@PLUGINFILE@@')) {
            return $html;
        }

        // src/href/poster/data
        $html = (string)preg_replace_callback(
            '~\b(src|href|poster|data)\s*=\s*([\'\"])@@PLUGINFILE@@/([^\'\"]+)\2~i',
            function (array $m): string {
                $attr = (string) ($m[1] ?? 'src');
                $quote = (string) ($m[2] ?? '"');
                $relative = $this->normalizeImportedDocumentRelativePath((string) ($m[3] ?? ''));

                return $attr.'='.$quote.$this->importedDocumentUrl($relative).$quote;
            },
            $html
        );

        // url(...) in inline styles
        $html = (string)preg_replace_callback(
            '~url\((["\']?)@@PLUGINFILE@@/([^)\'\"]+)\1\)~i',
            function (array $m): string {
                $quote = (string) ($m[1] ?? '');
                $relative = $this->normalizeImportedDocumentRelativePath((string) ($m[2] ?? ''));

                return 'url('.$quote.$this->importedDocumentUrl($relative).$quote.')';
            },
            $html
        );

        return $html;
    }

    /** Check if chamilo manifest has any 'announcement' kind to avoid duplicates */
    private function hasChamiloAnnouncementMeta(string $exportRoot): bool
    {
        $mf = rtrim($exportRoot, '/').'/chamilo/manifest.json';
        if (!is_file($mf)) { return false; }
        $data = json_decode((string)file_get_contents($mf), true);
        if (!is_array($data) || empty($data['items'])) { return false; }
        foreach ((array)$data['items'] as $it) {
            $k = strtolower((string)($it['kind'] ?? ''));
            if ($k === 'announcement' || $k === 'announcement') {
                return true;
            }
        }
        return false;
    }

    /** Read minimal forum header (type, name) */
    private function readForumHeader(string $moduleXml): array
    {
        $doc = $this->loadXml($moduleXml);
        $xp  = new \DOMXPath($doc);
        $type = (string) ($xp->query('//forum/type')->item(0)?->nodeValue ?? '');
        $name = (string) ($xp->query('//forum/name')->item(0)?->nodeValue ?? '');
        return ['type' => $type, 'name' => $name];
    }

    /**
     * Parse forum.xml (news) → array of announcements:
     * [
     *   [
     *     'title' => string,
     *     'html'  => string,
     *     'date'  => 'Y-m-d H:i:s',
     *     'attachments' => [ {path, filename, size, comment, asset_relpath}... ],
     *     'first_path'  => string,
     *     'first_name'  => string,
     *     'first_size'  => int,
     *   ], ...
     * ]
     */
    private function readAnnouncementsFromForum(string $moduleXml, string $exportRoot): array
    {
        $doc = $this->loadXml($moduleXml);
        $xp  = new \DOMXPath($doc);

        $anns = [];
        // One discussion = one announcement; firstpost = main message
        foreach ($xp->query('//forum/discussions/discussion') as $d) {
            /** @var \DOMElement $d */
            $title = (string) ($d->getElementsByTagName('name')->item(0)?->nodeValue ?? 'Announcement');
            $firstPostId = (int) ($d->getElementsByTagName('firstpost')->item(0)?->nodeValue ?? 0);
            $created = (int) ($d->getElementsByTagName('timemodified')->item(0)?->nodeValue ?? time());

            // find post by id
            $postNode = null;
            foreach ($d->getElementsByTagName('post') as $p) {
                /** @var \DOMElement $p */
                $pid = (int) $p->getAttribute('id');
                if ($pid === $firstPostId || ($firstPostId === 0 && !$postNode)) {
                    $postNode = $p;
                    if ($pid === $firstPostId) { break; }
                }
            }
            if (!$postNode) { continue; }

            $subject = (string) ($postNode->getElementsByTagName('subject')->item(0)?->nodeValue ?? $title);
            $message = (string) ($postNode->getElementsByTagName('message')->item(0)?->nodeValue ?? '');
            $createdPost = (int) ($postNode->getElementsByTagName('created')->item(0)?->nodeValue ?? $created);

            // Normalize HTML and rewrite @@PLUGINFILE@@
            $html = $this->rewritePluginfileForAnnouncements($message, $exportRoot, (int)$postNode->getAttribute('id'));

            // Attachments from files.xml (component=mod_forum, filearea=post, itemid=postId)
            $postId = (int) $postNode->getAttribute('id');
            $attachments = $this->extractForumPostAttachments($exportRoot, $postId);

            // First attachment info (builder-style)
            $first = $attachments[0] ?? null;
            $anns[] = [
                'title'       => $subject !== '' ? $subject : $title,
                'html'        => $html,
                'date'        => gmdate('Y-m-d H:i:s', $createdPost ?: $created),
                'attachments' => $attachments,
                'first_path'  => (string) ($first['path'] ?? ''),
                'first_name'  => (string) ($first['filename'] ?? ''),
                'first_size'  => (int)    ($first['size'] ?? 0),
            ];
        }

        return $anns;
    }

    /**
     * Rewrite @@PLUGINFILE@@ URLs in forum messages to point to /document/announcements/{postId}/<file>.
     * The physical copy is handled by extractForumPostAttachments().
     */
    private function rewritePluginfileForAnnouncements(string $html, string $exportRoot, int $postId): string
    {
        if ($html === '' || !str_contains($html, '@@PLUGINFILE@@')) { return $html; }

        $targetBase = '/document/announcements/'.$postId.'/';

        // src/href/poster/data
        $html = (string)preg_replace(
            '~\b(src|href|poster|data)\s*=\s*([\'"])@@PLUGINFILE@@/([^\'"]+)\2~i',
            '$1=$2'.$targetBase.'$3$2',
            $html
        );

        // url(...) in inline styles
        $html = (string)preg_replace(
            '~url\((["\']?)@@PLUGINFILE@@/([^)\'"]+)\1\)~i',
            'url($1'.$targetBase.'$2$1)',
            $html
        );

        return $html;
    }

    /**
     * Copy attachments for a forum post from files.xml store to /document/announcements/{postId}/
     * and return normalized descriptors for the announcement payload.
     */
    private function extractForumPostAttachments(string $exportRoot, int $postId): array
    {
        $fx = rtrim($exportRoot, '/').'/files.xml';
        if (!is_file($fx)) { return []; }

        $doc = $this->loadXml($fx);
        $xp  = new \DOMXPath($doc);

        // files/file with these conditions
        $q = sprintf("//files/file[component='mod_forum' and (filearea='attachment' or filearea='post') and itemid='%d']", $postId);
        $list = $xp->query($q);

        if ($list->length === 0) { return []; }

        $destBase = rtrim($exportRoot, '/').'/document/announcements/'.$postId;
        $this->ensureDir($destBase);

        $out = [];
        foreach ($list as $f) {
            /** @var \DOMElement $f */
            $filename = basename(str_replace('\\', '/', (string) ($f->getElementsByTagName('filename')->item(0)?->nodeValue ?? '')));
            if ($filename === '' || $filename === '.') { continue; } // skip directories

            $contenthash = (string) ($f->getElementsByTagName('contenthash')->item(0)?->nodeValue ?? '');
            $filesize    = (int)    ($f->getElementsByTagName('filesize')->item(0)?->nodeValue ?? 0);

            // Moodle file path inside backup: files/aa/<contenthash>
            $src = $this->contentHashPath(rtrim($exportRoot, '/'), $contenthash);
            $dst = $destBase.'/'.$filename;

            if ('' !== $src && is_file($src)) {
                @copy($src, $dst);
            } else {
                // keep record even if missing; size may still be useful
                if ($this->debug) { error_log("MOODLE_IMPORT: forum post attachment missing file=$src"); }
            }

            $rel = 'document/announcements/'.$postId.'/'.$filename; // relative inside backup root
            $out[] = [
                'path'           => $rel,            // builder sets 'attachment_path' from first item
                'filename'       => $filename,
                'size'           => $filesize,
                'comment'        => '',
                'asset_relpath'  => $rel,            // mirrors builder's asset_relpath semantics
            ];
        }

        return $out;
    }

    private function isNewsForum(array $forumInfo): bool
    {
        $type  = strtolower((string)($forumInfo['type'] ?? ''));
        if ($type === 'news') {
            return true;
        }
        $name  = strtolower((string)($forumInfo['name'] ?? ''));
        $intro = strtolower((string)($forumInfo['description'] ?? $forumInfo['intro'] ?? ''));

        // Common names across locales
        $nameHints = ['announcement'];
        foreach ($nameHints as $h) {
            if ($name !== '' && str_contains($name, $h)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect the special "course homepage" Page exported as activities/page_0.
     * Heuristics:
     *  - directory ends with 'activities/page_0'
     *  - or <activity id="0" moduleid="0" modulename="page">
     *  - or page name equals 'Introduction' (soft signal)
     */
    private function looksLikeCourseHomepage(string $dir, string $moduleXml): bool
    {
        if (preg_match('~/activities/page_0/?$~', $dir)) {
            return true;
        }

        try {
            $doc = $this->loadXml($moduleXml);
            $xp  = new DOMXPath($doc);

            $idAttr       = $xp->query('/activity/@id')->item(0)?->nodeValue ?? null;
            $moduleIdAttr = $xp->query('/activity/@moduleid')->item(0)?->nodeValue ?? null;
            $modNameAttr  = $xp->query('/activity/@modulename')->item(0)?->nodeValue ?? null;
            $nameNode     = $xp->query('//page/name')->item(0)?->nodeValue ?? '';

            $id       = is_numeric($idAttr)       ? (int) $idAttr       : null;
            $moduleId = is_numeric($moduleIdAttr) ? (int) $moduleIdAttr : null;
            $modName  = is_string($modNameAttr)   ? strtolower($modNameAttr) : '';

            if ($id === 0 && $moduleId === 0 && $modName === 'page') {
                return true;
            }
            if (trim($nameNode) === 'Introduction') {
                // Soft hint: do not exclusively rely on this, but keep as fallback
                return true;
            }
        } catch (\Throwable $e) {
            // Be tolerant: if parsing fails, just return false
        }

        return false;
    }

    /**
     * Read <page><content>...</content></page> as decoded HTML.
     */
    private function readPageContent(string $moduleXml): string
    {
        $doc = $this->loadXml($moduleXml);
        $xp  = new DOMXPath($doc);

        $node = $xp->query('//page/content')->item(0);
        if (!$node) {
            return '';
        }

        // PageExport wrote content with htmlspecialchars; decode back to HTML.
        return html_entity_decode($node->nodeValue ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function extractActivitySourceMeta(string $xmlPath): array
    {
        try {
            $doc = $this->loadXml($xmlPath);
            $xp = new DOMXPath($doc);

            $activityId = (int) ($xp->query('/activity/@id')->item(0)?->nodeValue ?? 0);
            $moduleId = (int) ($xp->query('/activity/@moduleid')->item(0)?->nodeValue ?? 0);

            $sectionId = (int) ($xp->query('/activity/sectionid')->item(0)?->nodeValue ?? 0);
            if ($sectionId <= 0) {
                $sectionId = (int) ($xp->query('/activity/@sectionid')->item(0)?->nodeValue ?? 0);
            }

            $sourceId = $activityId > 0 ? $activityId : $moduleId;
            if ($sourceId <= 0) {
                $sourceId = 0;
            }

            return [
                'activity_id' => $activityId,
                'module_id' => $moduleId,
                'section_id' => $sectionId,
                'source_id' => $sourceId,
            ];
        } catch (\Throwable) {
            return [
                'activity_id' => 0,
                'module_id' => 0,
                'section_id' => 0,
                'source_id' => 0,
            ];
        }
    }

}
