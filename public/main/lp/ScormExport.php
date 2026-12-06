<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;

class ScormExport
{
    /**
     * Export selected learning path items to a PDF.
     */
    public static function exportToPdf(int $lpId, array $courseInfo, array $selectedItems = []): ?bool
    {
        /** @var CLp $lp */
        $lp = Container::getLpRepository()->find($lpId);
        if (!$lp || empty($courseInfo)) {
            return false;
        }

        $lpItemRepo = Container::getLpItemRepository();
        $documentRepo = Container::getDocumentRepository();
        $filesToExport = [];
        $courseCode = $courseInfo['code'];
        $scormPath = null;

        $entries     = learnpath::get_flat_ordered_items_list($lp, 0, true);

        foreach ($entries as $entry) {
            $itemId = is_array($entry) ? (int) $entry['iid'] : (int) $entry;

            if (!empty($selectedItems) && !in_array($itemId, $selectedItems)) {
                continue;
            }

            if (is_array($entry) && empty($entry['export_allowed'])) {
                continue;
            }

            /** @var CLpItem $item */
            $item = $lpItemRepo->find($itemId);
            if (!$item) {
                continue;
            }

            $type = $item->getItemType();

            switch ($type) {
                case 'document':
                    $document = $documentRepo->find((int) $item->getPath());
                    if (!$document instanceof CDocument) {
                        break;
                    }

                    $fileType = $document->getFiletype();
                    $resourceNode = $document->getResourceNode();

                    if ($fileType !== 'file' || !$resourceNode->hasResourceFile()) {
                        break;
                    }

                    try {
                        $content = $documentRepo->getResourceFileContent($document);

                        if (!is_string($content) || stripos(ltrim($content), '<') !== 0) {
                            break;
                        }

                        $filesToExport[] = [
                            'title' => $item->getTitle(),
                            'content' => $content,
                        ];
                    } catch (\Throwable) {
                        break;
                    }

                    break;

                case 'asset':
                case 'sco':
                    $filePath = $scormPath.'/'.$item->getPath();
                    if (file_exists($filePath)) {
                        $filesToExport[] = [
                            'title' => $item->getTitle(),
                            'path' => $filePath,
                        ];
                    }
                    break;

                case 'dir':
                    $filesToExport[] = [
                        'title' => $item->getTitle(),
                        'path' => null,
                    ];
                    break;
            }
        }

        $pdf = new PDF();

        return $pdf->html_to_pdf(
            $filesToExport,
            $lp->getTitle(),
            $courseCode,
            true,
            true,
            true,
            $lp->getTitle()
        );
    }
}
