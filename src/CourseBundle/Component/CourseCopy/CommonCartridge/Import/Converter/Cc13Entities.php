<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CourseBundle\Component\CourseCopy\CommonCartridge\Import\Converter;

use Chamilo\CourseBundle\Component\CourseCopy\CommonCartridge\Import\Cc1p3Convert;
use Chamilo\CourseBundle\Component\CourseCopy\CourseArchiver;

use const DIRECTORY_SEPARATOR;
use const ENT_HTML5;
use const ENT_QUOTES;
use const PATHINFO_EXTENSION;

class Cc13Entities extends CcEntities
{
    /**
     * What could not be imported. The page translates the reasons.
     *
     * @var list<array{type: string, title: string, reason: string}>
     */
    protected array $failures = [];

    /**
     * @return list<array{type: string, title: string, reason: string}>
     */
    public function getFailures(): array
    {
        return $this->failures;
    }

    protected function addFailure(string $type, string $title, string $reason): void
    {
        $title = trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $this->failures[] = ['type' => $type, 'title' => $title, 'reason' => $reason];
        Cc1p3Convert::logAction('Not imported: '.$type, ['title' => $title, 'reason' => $reason], false);
    }

    /**
     * Points the src and href of a text to the documents created from the files of the package.
     *
     * @param array<string, string> $fileUrls path inside the package => address of its document
     */
    protected function linkPackageFiles(string $html, array $fileUrls, string $baseDir = ''): string
    {
        if ([] === $fileUrls || '' === $html) {
            return $html;
        }

        return preg_replace_callback(
            '/\b(src|href)\s*=\s*(["\'])(.*?)\2/is',
            function (array $match) use ($fileUrls, $baseDir): string {
                $value = str_ireplace('%24', '$', html_entity_decode(trim($match[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ('' === $value || 1 === preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|#)~i', $value)) {
                    return $match[0];
                }

                $path = $this->fullPath($baseDir.'/'.rawurldecode((string) preg_replace('/[?#].*$/s', '', $value)), '/');
                // The base of $IMS-CC-FILEBASE$ depends on who wrote the package.
                while ('' !== $path) {
                    foreach ([$path, 'web_resources/'.$path] as $candidate) {
                        if (isset($fileUrls[$candidate])) {
                            return $match[1].'="'.htmlspecialchars($fileUrls[$candidate], ENT_QUOTES, 'UTF-8').'"';
                        }
                    }
                    $slash = strpos($path, '/');
                    $path = false === $slash ? '' : substr($path, $slash + 1);
                }

                return $match[0];
            },
            $html
        ) ?? $html;
    }

    public function getExternalXml($identifier)
    {
        $xpath = Cc1p3Convert::newxPath(Cc1p3Convert::$manifest, Cc1p3Convert::$namespaces);
        $files = $xpath->query(
            '/imscc:manifest/imscc:resources/imscc:resource[@identifier="'.$identifier.'"]/imscc:file/@href'
        );

        return ($files && $files->length > 0) ? $files->item(0)->nodeValue : '';
    }

    protected function getAllFiles(): array
    {
        // Permissions helper returned by Chamilo can be an int or an array.
        $permDirs = CourseArchiver::getDirectoryPermissions();
        $permMode = \is_int($permDirs)
            ? $permDirs
            : (\is_array($permDirs) && isset($permDirs['directory']) ? (int) $permDirs['directory'] : 0775);

        $allFiles = [];
        $xpath = Cc1p3Convert::newxPath(Cc1p3Convert::$manifest, Cc1p3Convert::$namespaces);

        foreach (Cc1p3Convert::$restypes as $type) {
            $files = $xpath->query(
                '/imscc:manifest/imscc:resources/imscc:resource[@type="'.$type.'"]/imscc:file/@href'
            );
            if (empty($files) || (0 === $files->length)) {
                continue;
            }
            foreach ($files as $file) {
                // Omit HTML-like files (simple heuristic).
                $ext = strtolower(pathinfo($file->nodeValue, PATHINFO_EXTENSION) ?: '');
                if (\in_array($ext, ['html', 'htm', 'xhtml'], true)) {
                    continue;
                }
                $allFiles[] = $file->nodeValue;
            }
            unset($files);
        }

        // If there are label-only items, ensure a generic icon is present.
        $xquery = '//imscc:item/imscc:item/imscc:item[imscc:title][not(@identifierref)]';
        $labels = $xpath->query($xquery);
        if (!empty($labels) && ($labels->length > 0)) {
            $tname = 'course_files';
            $dpath = Cc1p3Convert::$pathToManifestFolder.DIRECTORY_SEPARATOR.$tname;
            $rfpath = 'files.gif';
            if (!file_exists($dpath)) {
                // Create directory if missing.
                @mkdir($dpath, $permMode, true);
            }
            // Just reference the placeholder; actual file may be vendor-provided.
            $allFiles[] = $rfpath;
        }

        return $allFiles;
    }
}
