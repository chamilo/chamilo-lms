<?php
/* For licensing terms, see /license.txt */

use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLpItem;

/**
 * Process learning paths before pass it to search listing scripts.
 */
class learnpath_processor extends search_processor
{
    public $learnpaths = [];

    public function __construct($rows)
    {
        $this->rows = $rows;
        // group by learning path
        foreach ($rows as $row_id => $row_val) {
            $lp_id = $row_val['xapian_data'][SE_DATA]['lp_id'];
            $lp_item = $row_val['xapian_data'][SE_DATA]['lp_item'];
            $document_id = $row_val['xapian_data'][SE_DATA]['document_id'];
            $courseid = $row_val['courseid'];
            $item = [
                'courseid' => $courseid,
                'lp_item' => $lp_item,
                'score' => $row_val['score'],
                'row_id' => $row_id,
            ];
            $this->learnpaths[$courseid][$lp_id][] = $item;
            $this->learnpaths[$courseid][$lp_id]['total_score'] += $row_val['score'];
            $this->learnpaths[$courseid][$lp_id]['has_document_id'] = is_numeric($document_id);
        }
    }

    /**
     * @return array
     */
    public function process()
    {
        $results = [];
        foreach ($this->learnpaths as $courseid => $learnpaths) {
            $search_show_unlinked_results = 'true' == api_get_setting('search_show_unlinked_results');
            $course_visible_for_user = api_is_course_visible_for_user(null, $courseid);
            // can view course?
            if ($course_visible_for_user || $search_show_unlinked_results) {
                foreach ($learnpaths as $lp_id => $lp) {
                    // is visible?
                    $visibility = api_get_item_visibility(
                        api_get_course_info($courseid),
                        TOOL_LEARNPATH,
                        $lp_id
                    );
                    if ($visibility) {
                        list($thumbnail, $image, $name, $author) = $this->get_information($courseid, $lp_id, $lp['has_document_id']);
                        $url = api_get_path(WEB_CODE_PATH).'lp/lp_controller.php?cidReq=%s&action=view&lp_id=%s';
                        $url = sprintf($url, $courseid, $lp_id);
                        $result = [
                            'toolid' => TOOL_LEARNPATH,
                            'score' => $lp['total_score'] / (count($lp) - 1), // not count total_score array item
                            'url' => $url,
                            'thumbnail' => $thumbnail,
                            'image' => $image,
                            'title' => $name,
                            'author' => $author,
                        ];
                        if ($course_visible_for_user) {
                            $results[] = $result;
                        } else { // course not visible for user
                            if ($search_show_unlinked_results) {
                                $result['url'] = '';
                                $results[] = $result;
                            }
                        }
                    }
                }
            }
        }

        // get information to sort
        foreach ($results as $key => $row) {
            $score[$key] = $row['score'];
        }
        // Sort results with score descending
        array_multisort($score, SORT_DESC, $results);

        return $results;
    }

    /**
     * Get learning path information.
     */
    private function get_information($course_id, $lp_id, $has_document_id = true)
    {
        $course_information = api_get_course_info($course_id);
        $course_id = $course_information['real_id'];
        $course_path = $course_information['path'] ?? '';

        if (!empty($course_information)) {
            $lp_id = (int) $lp_id;

            // The first item of the learning path (c_lp_item and c_lp have no course column any more: ids are global).
            $qb = Database::getManager()->createQueryBuilder()
                ->select('lp.title AS name', 'lp.author AS author', 'i.path AS path')
                ->from(CLpItem::class, 'i')
                ->innerJoin('i.lp', 'lp')
                ->where('lp.iid = :lpId')
                ->andWhere('i.displayOrder = 1')
                ->orderBy('i.iid')
                ->setMaxResults(1)
                ->setParameter('lpId', $lp_id)
            ;
            $row = $qb->getQuery()->getOneOrNullResult();

            // Items of a lesson with a document id point to a document: the image is the document itself.
            if (null !== $row && $has_document_id) {
                $document = Database::getManager()->find(CDocument::class, (int) $row['path']);
                $row = null === $document ? null : array_merge($row, ['path' => $document->getTitle()]);
            }

            $thumbnail = '';
            $image = '';
            $author = '';
            $path = '';
            $name = '';
            if (null !== $row) {
                // Get the image path
                $img_location = api_get_path(WEB_COURSE_PATH).$course_path."/document/";
                $thumbnail_path = str_replace('.png.html', '_thumb.png', $row['path']);
                $big_img_path = str_replace('.png.html', '.png', $row['path']);
                $thumbnail = '';
                if (!empty($thumbnail_path)) {
                    $thumbnail = $img_location.$thumbnail_path;
                }
                $image = '';
                if (!empty($big_img_path)) {
                    $image = $img_location.$big_img_path;
                }
                $name = $row['name'];
                $author = $row['author'];
            }

            return [$thumbnail, $image, $name, $author];
        } else {
            return [];
        }
    }
}
