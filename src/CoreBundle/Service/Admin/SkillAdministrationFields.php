<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Service\ExtraField\ItemExtraFields;
use Symfony\Component\HttpFoundation\Request;

/**
 * The extra fields in the form of a skill.
 */
final readonly class SkillAdministrationFields
{
    public function __construct(
        private ItemExtraFields $itemExtraFields,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(int $id): array
    {
        return $this->itemExtraFields->getDefinitions('skill', $id > 0 ? $id : null);
    }

    /**
     * The caller owns the transaction: a refused value or file must undo everything.
     *
     * @param array<string, mixed> $values extra_<variable> => value
     */
    public function save(int $id, array $values, Request $request): void
    {
        $this->itemExtraFields->saveValues('skill', $id, $values);
        $this->itemExtraFields->saveFiles('skill', $id, $request);
    }
}
