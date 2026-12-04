<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\DataProvider\Extension;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Chamilo\CoreBundle\Entity\ResourceFile;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Security\CourseToolAccess\CourseToolAccessPolicy;
use Chamilo\CoreBundle\Security\CourseToolAccess\CourseToolAccessRules;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CTool;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/** Additional restriction on generic resource collection queries, before count and pagination. */
final readonly class CourseToolAccessExtension implements QueryCollectionExtensionInterface
{
    public function __construct(
        private Security $security,
        private CourseToolAccessPolicy $policy,
    ) {}

    public function applyToCollection(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        ?Operation $operation = null,
        array $context = [],
    ): void {
        if (!\in_array($resourceClass, [ResourceNode::class, ResourceFile::class, CForum::class, CForumCategory::class, CForumThread::class, CForumPost::class, CForumAttachment::class], true) || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }
        $user = $this->security->getUser();
        $denied = $this->policy->deniedForumCourseIds($user instanceof User ? $user : null);
        if ([] === $denied) {
            return;
        }
        $node = $queryBuilder->getRootAliases()[0];
        if (ResourceNode::class !== $resourceClass) {
            $file = $node;
            $node = $queryNameGenerator->generateJoinAlias('course_tool_access_node');
            $queryBuilder->leftJoin("$file.resourceNode", $node);
        }
        $typeParam = $queryNameGenerator->generateParameterName('course_tool_forum_types');
        $toolParam = $queryNameGenerator->generateParameterName('course_tool_forum');
        $queryBuilder->setParameter($typeParam, CourseToolAccessRules::FORUM_TYPES)->setParameter($toolParam, 'forum');
        $forumPath = "(cta_forum.id = $node.id OR (cta_forum.path IS NOT NULL AND LOCATE(cta_forum.path, $node.path) = 1))";
        $toolPath = "(cta_tool_node.id = $node.id OR (cta_tool_node.path IS NOT NULL AND LOCATE(cta_tool_node.path, $node.path) = 1))";
        $forumWhere = "cta_forum_type.title IN (:$typeParam) AND $forumPath";
        $toolWhere = "cta_tool_model.title = :$toolParam AND $toolPath";
        if (null !== $denied) {
            $courseParam = $queryNameGenerator->generateParameterName('course_tool_denied_courses');
            $queryBuilder->setParameter($courseParam, $denied);
            // Unlinked forum resources are not admitted when the user's policy has restrictions.
            $forumWhere .= " AND (cta_forum_link.course IN (:$courseParam) OR cta_forum_link.course IS NULL)";
            $toolWhere .= " AND cta_tool.course IN (:$courseParam)";
        }
        $queryBuilder->andWhere(
            'NOT EXISTS (SELECT cta_forum.id FROM '.ResourceNode::class.' cta_forum'
            .' JOIN cta_forum.resourceType cta_forum_type LEFT JOIN cta_forum.resourceLinks cta_forum_link WHERE '.$forumWhere.')'
        )->andWhere(
            'NOT EXISTS (SELECT cta_tool.iid FROM '.CTool::class.' cta_tool'
            .' JOIN cta_tool.resourceNode cta_tool_node JOIN cta_tool.tool cta_tool_model WHERE '.$toolWhere.')'
        );
    }
}
