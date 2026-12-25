<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CourseBundle\Component\CourseCopy;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CourseBundle\Entity\CDocument;

/**
 * Titles of the resources of a course copy, and the documents that a backup names by path.
 *
 * @author Bart Mollet <bart.mollet@hogent.be>
 * @author Julio Montoya <gugli100@gmail.com>
 */
class CourseSelectForm
{
    /**
     * Try to resolve a document iid by course and normalized path.
     *
     * A backup (also one of Chamilo 1.x) names a document by its path inside the documents tool of the course, as
     * "/folder/file.ext". The documents are resource nodes now: the path is the chain of the titles of the nodes from
     * the documents root of the course down to the document. Only documents linked to the course are considered; when
     * several match (the same file published twice) the oldest one wins.
     */
    private static function resolveDocumentIdByPath(int $courseRealId, string $normalizedPath): ?int
    {
        $wanted = trim($normalizedPath, '/');
        if ($courseRealId <= 0 || '' === $wanted) {
            return null;
        }

        $em = Container::getEntityManager();
        $course = $em->find(Course::class, $courseRealId);
        if (!$course instanceof Course) {
            return null;
        }

        // The path starts at the documents root of the course, or at the course itself for a document placed directly below it.
        $rootIds = array_filter([
            Container::getDocumentRepository()->getCourseDocumentsRootNode($course)?->getId(),
            $course->getResourceNode()?->getId(),
        ]);
        if ([] === $rootIds) {
            return null;
        }

        $segments = explode('/', $wanted);
        $candidates = $em->createQueryBuilder()
            ->select('d')
            ->from(CDocument::class, 'd')
            ->innerJoin('d.resourceNode', 'n')
            ->innerJoin('n.resourceLinks', 'l')
            ->where('l.course = :courseId')
            ->andWhere('d.title = :title')
            ->setParameter('courseId', $courseRealId)
            ->setParameter('title', end($segments))
            ->orderBy('d.iid', 'ASC')
            ->getQuery()
            ->getResult()
        ;

        foreach ($candidates as $document) {
            $titles = [];
            $node = $document->getResourceNode();
            while ($node instanceof ResourceNode && !\in_array($node->getId(), $rootIds, true) && \count($titles) < 50) {
                array_unshift($titles, $node->getTitle());
                $node = $node->getParent();
            }

            // The chain has to end at one of the roots: a node of another tree never matches.
            if ($node instanceof ResourceNode && $titles === $segments) {
                return (int) $document->getIid();
            }
        }

        return null;
    }

    /**
     * @return array
     */
    public static function getResourceTitleList()
    {
        $list = [];
        $list[RESOURCE_ASSET] = Container::getTranslator()->trans('Assets');
        $list[RESOURCE_GRADEBOOK] = Container::getTranslator()->trans('Assessments');
        $list[RESOURCE_EVENT] = Container::getTranslator()->trans('Events');
        $list[RESOURCE_ANNOUNCEMENT] = Container::getTranslator()->trans('Announcements');
        $list[RESOURCE_DOCUMENT] = Container::getTranslator()->trans('Documents');
        $list[RESOURCE_LINK] = Container::getTranslator()->trans('Links');
        $list[RESOURCE_COURSEDESCRIPTION] = Container::getTranslator()->trans('Course Description');
        $list[RESOURCE_FORUM] = Container::getTranslator()->trans('Forums');
        $list[RESOURCE_FORUMCATEGORY] = Container::getTranslator()->trans('Forum category');
        $list[RESOURCE_QUIZ] = Container::getTranslator()->trans('Tests');
        $list[RESOURCE_TEST_CATEGORY] = Container::getTranslator()->trans('Questions category');
        $list[RESOURCE_LEARNPATH] = Container::getTranslator()->trans('Learning path');
        $list[RESOURCE_LEARNPATH_CATEGORY] = Container::getTranslator()->trans('Learning path categories');
        $list[RESOURCE_SCORM] = 'SCORM';
        $list[RESOURCE_TOOL_INTRO] = Container::getTranslator()->trans('Tool introduction');
        $list[RESOURCE_SURVEY] = Container::getTranslator()->trans('Survey');
        $list[RESOURCE_GLOSSARY] = Container::getTranslator()->trans('Glossary');
        $list[RESOURCE_WIKI] = Container::getTranslator()->trans('Group wiki');
        $list[RESOURCE_THEMATIC] = Container::getTranslator()->trans('Thematic');
        $list[RESOURCE_ATTENDANCE] = Container::getTranslator()->trans('Attendance');
        $list[RESOURCE_WORK] = Container::getTranslator()->trans('Assignments');

        return $list;
    }
}
