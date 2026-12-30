<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Serializer;

use ApiPlatform\State\SerializerContextBuilderInterface;
use Chamilo\CoreBundle\Entity\Course;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decorates the API Platform serializer context builder for Course resources.
 *
 * Denormalization (POST/PATCH):
 *   "sticky" (platform-wide featured status) and "popularity" belong to the "course:admin:write"
 *   group and are excluded from the standard "course:write" group. This builder adds
 *   "course:admin:write" to the denormalization context only when the current user is admin,
 *   preventing a teacher from forging either field through POST /api/courses (Patch is already
 *   restricted to admins at the operation's own security).
 */
final readonly class CourseSerializerContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(
        private SerializerContextBuilderInterface $decorated,
        private Security $security,
    ) {}

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);

        if ($normalization || Course::class !== ($context['resource_class'] ?? null)) {
            return $context;
        }

        if (!$this->security->isGranted('ROLE_ADMIN')) {
            return $context;
        }

        $context['groups'] = array_merge($context['groups'] ?? [], ['course:admin:write']);

        return $context;
    }
}
