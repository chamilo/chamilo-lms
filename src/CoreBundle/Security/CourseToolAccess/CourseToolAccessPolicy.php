<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Security\CourseToolAccess;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CTool;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/** Additional restriction only. Passing a rule does not grant course or resource access. */
final readonly class CourseToolAccessPolicy
{
    private const string CACHE_KEY = '_chamilo_forum_access_denials';

    public function __construct(
        private SettingsManager $settings,
        private ExtraFieldRepository $fields,
        private ExtraFieldValuesRepository $values,
        private CourseToolAccessFieldTrust $trust,
        private EntityManagerInterface $entityManager,
        private RequestStack $requests,
        private LoggerInterface $logger,
    ) {}

    /**
     * Null means the configuration is malformed: fail closed for the supported tool only.
     * An empty list means there are no additional restrictions for this user.
     *
     * @return list<int>|null
     */
    public function deniedForumCourseIds(?User $user): ?array
    {
        $request = $this->requests->getMainRequest();
        $key = (string) ($user?->getId() ?? 0);
        $cached = $request?->attributes->get(self::CACHE_KEY, []) ?? [];
        if (\array_key_exists($key, $cached)) {
            return $cached[$key];
        }

        try {
            $rules = CourseToolAccessRules::parse($this->settings->getSetting('course.'.CourseToolAccessRules::SETTING, true));
        } catch (InvalidArgumentException) {
            $this->logger->warning('Invalid course tool access configuration. Forum access is restricted.');
            $cached[$key] = null;
            $request?->attributes->set(self::CACHE_KEY, $cached);

            return null;
        }

        $denied = [];
        $inputs = [];
        foreach ($rules as $rule) {
            $courseId = $rule['course_id'];
            if (isset($denied[$courseId])) {
                continue;
            }
            if (null === $user || null === $user->getId() || User::ANONYMOUS === $user->getStatus()) {
                $denied[$courseId] = true;

                continue;
            }
            $variable = $rule['field'];
            if (!\array_key_exists($variable, $inputs)) {
                $field = $this->fields->findByVariable(ExtraField::USER_FIELD_TYPE, $variable);
                $rows = null === $field ? [] : $this->values->findBy(['field' => $field, 'itemId' => $user->getId()], null, 2);
                $inputs[$variable] = [$field, 1 === \count($rows) && $rows[0] instanceof ExtraFieldValues ? $rows[0]->getFieldValue() : null];
            }
            [$field, $value] = $inputs[$variable];
            if (!$this->trust->isTrusted($field, $rule) || !CourseToolAccessRules::matches($rule, $value)) {
                $denied[$courseId] = true;
            }
        }
        $result = array_keys($denied);
        $cached[$key] = $result;
        $request?->attributes->set(self::CACHE_KEY, $cached);

        return $result;
    }

    public function canAccessForum(int $courseId, ?User $user): bool
    {
        $denied = $this->deniedForumCourseIds($user);

        return null !== $denied && ([] === $denied || ($courseId > 0 && !\in_array($courseId, $denied, true)));
    }

    /**
     * Check the stored resource tree, not a caller-supplied cid.
     */
    public function canAccessNode(ResourceNode $node, ?User $user): bool
    {
        $denied = $this->deniedForumCourseIds($user);
        if ([] === $denied) {
            return true;
        }

        $forum = false;
        $courseIds = [];
        for ($ancestor = $node; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            $type = $ancestor->getResourceType()->getTitle();
            if (\in_array($type, CourseToolAccessRules::FORUM_TYPES, true)) {
                $forum = true;
            }
            if ('links' === $type && null !== $ancestor->getId()) {
                $tool = $this->entityManager->getRepository(CTool::class)->findOneBy(['resourceNode' => $ancestor]);
                if ($tool instanceof CTool && 'forum' === $tool->getTool()->getTitle()) {
                    $forum = true;
                    $courseIds[] = (int) $tool->getCourse()->getId();
                }
            }
            if ($forum) {
                foreach ($ancestor->getResourceLinks() as $link) {
                    if (null !== $link->getCourse()) {
                        $courseIds[] = (int) $link->getCourse()->getId();
                    }
                }
            }
        }

        return !$forum || (null !== $denied && [] !== $courseIds && [] === array_intersect($courseIds, $denied));
    }
}
