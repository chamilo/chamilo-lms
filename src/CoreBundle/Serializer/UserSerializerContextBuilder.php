<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Serializer;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\State\SerializerContextBuilderInterface;
use Chamilo\CoreBundle\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decorates the API Platform serializer context builder for User resources.
 *
 * Normalization (GET collection):
 *   Only admins keep the full "user:read" group. Every other role, including teachers and
 *   session managers, receives only "user:read:public" (id/username/name/photo): the item GET
 *   already refuses user:read to them (UserVoter::VIEW), so the collection must not hand it out
 *   either. Course-scoped tools that legitimately need a student's e-mail/profile data read it
 *   through course_rel_user:read (e.g. CourseRelUser's own `user` relation), not this collection.
 *
 * Denormalization (PUT/PATCH):
 *   "roles", "username", "plainPassword", "expiresAt" and "passwordUpdatedAt" belong to the
 *   "user:admin:write" group and are excluded from the standard "user:write" group. This builder
 *   adds "user:admin:write" to the denormalization context only when the current user is admin,
 *   preventing privilege escalation and self-service bypass of account expiry/password-rotation
 *   controls via the PUT/PATCH /api/users/{id} endpoint (a non-admin editing their own account
 *   still goes through UserVoter::EDIT, but may no longer write these admin-only fields).
 */
final readonly class UserSerializerContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(
        private SerializerContextBuilderInterface $decorated,
        private Security $security,
    ) {}

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);

        if (($context['resource_class'] ?? null) !== User::class) {
            return $context;
        }

        if ($normalization) {
            return $this->applyNormalizationContext($context);
        }

        return $this->applyDenormalizationContext($context);
    }

    private function isPrivileged(): bool
    {
        return $this->security->isGranted('ROLE_ADMIN')
            || $this->security->isGranted('ROLE_SUPER_ADMIN')
            || $this->security->isGranted('ROLE_GLOBAL_ADMIN');
    }

    /**
     * Restrict collection responses to public fields for unprivileged users.
     */
    private function applyNormalizationContext(array $context): array
    {
        $operation = $context['operation'] ?? null;
        if (!$operation instanceof CollectionOperationInterface) {
            return $context;
        }

        if ($this->isPrivileged()) {
            return $context;
        }

        $context['groups'] = ['user:read:public'];

        return $context;
    }

    /**
     * Allow writing admin-only fields (roles, username, plainPassword, expiresAt,
     * passwordUpdatedAt) only when the current user is admin.
     */
    private function applyDenormalizationContext(array $context): array
    {
        if (!$this->isPrivileged()) {
            return $context;
        }

        $context['groups'] = array_merge($context['groups'] ?? [], ['user:admin:write']);

        return $context;
    }
}
