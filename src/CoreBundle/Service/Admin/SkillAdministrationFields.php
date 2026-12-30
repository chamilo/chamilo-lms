<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Admin;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Doctrine\ORM\EntityManagerInterface;
use ExtraFieldValue;
use InvalidArgumentException;

/** Keep unsupported legacy field types on the existing form instead of silently dropping values. */
final readonly class SkillAdministrationFields
{
    public function __construct(
        private EntityManagerInterface $em
    ) {}

    /**
     * @return list<ExtraField>
     */
    private function fields(): array
    {
        return $this->em->getRepository(ExtraField::class)->findBy(['itemType' => ExtraField::SKILL_FIELD_TYPE], ['fieldOrder' => 'ASC', 'id' => 'ASC']);
    }

    public function supportsVue(): bool
    {
        $seen = [];
        foreach ($this->fields() as $field) {
            if (!$field->isVisibleToSelf() || !$field->isChangeable() || ExtraField::FIELD_TYPE_TAG !== $field->getValueType()
                || !\in_array($field->getDefaultValue(), [null, ''], true) || isset($seen[$field->getVariable()]) || !preg_match('/^[a-zA-Z0-9_]+$/D', $field->getVariable())) {
                return false;
            }
            $seen[$field->getVariable()] = true;
        }

        return true;
    }

    public function definitions(int $id): array
    {
        $result = [];
        foreach ($this->fields() as $field) {
            $values = [];
            if ($id > 0) {
                foreach ($this->em->getRepository(ExtraFieldRelTag::class)->findBy(['field' => $field, 'itemId' => $id], ['id' => 'ASC']) as $relation) {
                    if (null !== $relation->getTag()) {
                        $values[] = $relation->getTag()->getTag();
                    }
                }
            }
            $result[] = [
                'variable' => $field->getVariable(),
                'displayText' => $field->getDisplayText() ?? $field->getVariable(),
                'valueType' => ExtraField::FIELD_TYPE_TAG,
                'initialValue' => array_values(array_unique($values)),
                'options' => [],
                'required' => false,
                'readOnly' => false,
            ];
        }

        return $result;
    }

    public function validate(mixed $values, int $id): array
    {
        if (!$this->supportsVue() || !\is_array($values)) {
            throw new InvalidArgumentException('Invalid data');
        }
        $definitions = $this->definitions($id);
        if ([] !== array_diff(array_keys($values), array_column($definitions, 'variable'))) {
            throw new InvalidArgumentException('Invalid data');
        }
        $result = [];
        foreach ($definitions as $field) {
            $variable = $field['variable'];
            $tags = $values[$variable] ?? null;
            if (!\is_array($tags) || !array_is_list($tags) || \count($tags) > 100) {
                throw new InvalidArgumentException('Invalid data');
            }
            if ($tags === $field['initialValue']) {
                $result[$variable] = $tags;

                continue;
            }
            $normalized = [];
            foreach ($tags as $tag) {
                if (!\is_string($tag) || !mb_check_encoding($tag, 'UTF-8')) {
                    throw new InvalidArgumentException('Invalid data');
                }
                $tag = UserExtraFieldFormService::sanitizePlainText($tag);
                if ('' === $tag || '0' === $tag || mb_strlen($tag) > 255) {
                    throw new InvalidArgumentException('Invalid data');
                }
                $normalized[] = $tag;
            }
            $result[$variable] = array_values(array_unique($normalized));
        }

        return $result;
    }

    public function save(int $id, array $values): void
    {
        $existing = array_column($this->definitions($id), 'initialValue', 'variable');
        $params = ['item_id' => $id];
        $changed = [];
        foreach ($values as $variable => $tags) {
            if ($tags === ($existing[$variable] ?? [])) {
                continue;
            }
            $params['extra_'.$variable] = $tags;
            $changed[] = $variable;
        }
        if ([] !== $changed && false === (new ExtraFieldValue('skill'))->saveFieldValues($params, true, false, $changed)) {
            throw new InvalidArgumentException('Invalid data');
        }
    }
}
