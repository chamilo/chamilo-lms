<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptionRelFieldOption;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\ExtraFieldRelTag;
use Chamilo\CoreBundle\Entity\ExtraFieldSavedSearch;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\FormatHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use Gedmo\Translatable\Entity\Translation;
use InvalidArgumentException;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const JSON_THROW_ON_ERROR;
use const SORT_STRING;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin')]
final class SessionExtraFieldController extends AbstractController
{
    private const array OPTION_TYPES = [3, 4, 5, 8, 10, 13, 26, 27];
    private const array TREE_TYPES = [8, 26, 27];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly CidReqHelper $cidReqHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    // Field definitions are shared across access URLs, as in the legacy administration.
    #[IsGranted('ROLE_GLOBAL_ADMIN')]
    #[Route('/extra-field-directory-data', name: 'admin_extra_field_directory', methods: ['GET'], priority: 10)]
    public function directory(Request $request): JsonResponse
    {
        $this->scope($request);
        if (!$this->userHelper->isGlobalAdmin()) {
            throw $this->createAccessDeniedException();
        }

        $types = \ExtraField::getValidExtraFieldTypes();
        sort($types, SORT_STRING);

        return $this->reply(['types' => $types]);
    }

    #[Route('/session-extra-field-data', name: 'admin_session_extra_field_list', methods: ['GET'], priority: 10)]
    #[Route('/{handler}-extra-field-data', name: 'admin_extra_field_list', requirements: ['handler' => 'user|course'], methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        $this->scope($request);
        $handler = $this->handler($request);
        $itemType = $this->itemType($request);
        $types = \ExtraField::get_extra_fields_by_handler($handler);
        $items = [];
        foreach ($this->em->getRepository(ExtraField::class)->findBy(['itemType' => $itemType], ['fieldOrder' => 'ASC', 'id' => 'ASC']) as $field) {
            $items[] = $this->definition($field) + ['typeLabel' => $types[$field->getValueType()] ?? (string) $field->getValueType()];
        }
        $typeOptions = [];
        foreach ($types as $value => $label) {
            $typeOptions[] = ['value' => $value, 'label' => $label];
        }

        return $this->reply(['items' => $items, 'types' => $typeOptions, 'optionTypes' => self::OPTION_TYPES]);
    }

    #[Route('/session-extra-field-data/{id}', name: 'admin_session_extra_field_detail', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    #[Route('/{handler}-extra-field-data/{id}', name: 'admin_extra_field_detail', requirements: ['handler' => 'user|course', 'id' => '\d+'], methods: ['GET'], priority: 10)]
    public function detail(int $id, Request $request): JsonResponse
    {
        $this->scope($request);

        return $this->reply($this->state($this->field($id, $request)));
    }

    #[Route('/session-extra-field-data/{id}', name: 'admin_session_extra_field_save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    #[Route('/{handler}-extra-field-data/{id}', name: 'admin_extra_field_save', requirements: ['handler' => 'user|course', 'id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        $this->scope($request);

        try {
            $data = $request->toArray();
            $itemType = $this->itemType($request);
            $field = $id ? $this->field($id, $request) : (new ExtraField())->setTranslatableLocale((string) $this->getParameter('locale'));
            $state = $id ? $this->state($field) : null;
            if ($id && !$this->current($data, $state)) {
                return $this->reply(['error' => 'The data has changed. Please refresh the page.'], 409);
            }
            $name = $id && ($data['displayText'] ?? null) === $state['field']['displayText'] ? $state['field']['displayText'] : $this->text($data, 'displayText', 255, true);
            $variable = $id && ($data['variable'] ?? null) === $field->getVariable() ? $field->getVariable() : $this->text($data, 'variable', 255);
            if (!$id || $variable !== $field->getVariable()) {
                $variable = mb_strtolower(str_replace(' ', '_', '' === $variable ? $name : $variable));
                if (!preg_match('/^[a-z0-9_][a-z0-9_.-]*$/D', $variable)) {
                    throw new InvalidArgumentException('Invalid field label.');
                }
            }
            $type = $this->integer($data, 'valueType', 1, 28);
            if (!isset(\ExtraField::get_extra_fields_by_handler($this->handler($request))[$type])) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            if ($id && ($variable !== $field->getVariable() || $type !== $field->getValueType())
                && ($state['valueCount'] || $state['tagCount'] || $state['searchCount'] || $state['workflowCount'] || $state['options'])) {
                throw new InvalidArgumentException('A field with existing data or dependencies cannot change its label or type.');
            }
            $duplicate = $this->em->getRepository(ExtraField::class)->findOneBy(['itemType' => $itemType, 'variable' => $variable]);
            if ($duplicate && $duplicate->getId() !== $field->getId()) {
                throw new InvalidArgumentException('A field with this label already exists.');
            }
            $description = $this->text($data, 'description', 20000, false, true);
            if (!$id || $description !== ($field->getDescription() ?? '')) {
                $description = Security::remove_XSS($description, COURSEMANAGER);
            }
            $helper = $id && ($data['helperText'] ?? null) === $state['field']['helperText'] ? $state['field']['helperText'] : $this->text($data, 'helperText', 10000);
            $default = $id && ($data['defaultValue'] ?? null) === $state['field']['defaultValue'] ? $state['field']['defaultValue'] : $this->text($data, 'defaultValue', 10000);
            $order = $this->integer($data, 'fieldOrder', 0, 2147483647);
            $flags = [];
            foreach (['visibleToSelf', 'visibleToOthers', 'changeable', 'filter'] as $flag) {
                if (!\is_bool($data[$flag] ?? null)) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
                $flags[$flag] = $data[$flag];
            }
            $initial = $id ? [] : $this->initialOptions($type, $data['possibleValues'] ?? '');
            if (ExtraField::USER_FIELD_TYPE === $itemType) {
                if (!\is_bool($data['autoRemove'] ?? null)) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
                $field->setAutoRemove($data['autoRemove']);
            }
            $field->setItemType($itemType)->setVariable($variable)->setValueType($type)
                ->setDisplayText($name)->setDescription($description)->setHelperText($helper)->setDefaultValue($default)
                ->setFieldOrder($order)->setVisibleToSelf($flags['visibleToSelf'])->setVisibleToOthers($flags['visibleToOthers'])
                ->setChangeable($flags['changeable'])->setFilter($flags['filter'])
            ;
            $this->em->wrapInTransaction(function () use ($field, $initial): void {
                $this->em->persist($field);
                $this->em->flush();
                $this->persistInitialOptions($field, $initial);
            });

            return $this->reply(['id' => $field->getId()], $id ? 200 : 201);
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        }
    }

    #[Route('/session-extra-field-data/{id}/delete', name: 'admin_session_extra_field_delete', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    #[Route('/{handler}-extra-field-data/{id}/delete', name: 'admin_extra_field_delete', requirements: ['handler' => 'user|course', 'id' => '\d+'], methods: ['POST'], priority: 10)]
    public function delete(int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $field = $this->field($id, $request);
        $state = $this->state($field);
        $data = $request->toArray();
        if (!$this->current($data, $state)) {
            return $this->reply(['error' => 'The data has changed. Please refresh the page.'], 409);
        }
        if (true !== ($data['confirmed'] ?? false) || $state['tagCount'] || $state['workflowCount']) {
            return $this->reply(['error' => 'The field has dependencies or the deletion was not confirmed.'], 422);
        }
        // The definition is global. Deleting it also removes stored values and saved searches.
        // Do not remove associated assets: they may be shared with another resource.
        foreach ([ExtraFieldValues::class, ExtraFieldSavedSearch::class, ExtraFieldOptions::class] as $class) {
            foreach ($this->em->getRepository($class)->findBy(['field' => $field]) as $item) {
                $this->em->remove($item);
            }
        }
        $this->em->remove($field);
        $this->em->flush();

        return $this->reply(['deleted' => true]);
    }

    #[Route('/session-extra-field-data/{id}/options/{optionId}', name: 'admin_session_extra_field_save_option', requirements: ['id' => '\d+', 'optionId' => '\d+'], methods: ['POST'], priority: 10)]
    #[Route('/{handler}-extra-field-data/{id}/options/{optionId}', name: 'admin_extra_field_save_option', requirements: ['handler' => 'user|course', 'id' => '\d+', 'optionId' => '\d+'], methods: ['POST'], priority: 10)]
    public function saveOption(int $id, int $optionId, Request $request): JsonResponse
    {
        $this->scope($request);
        $field = $this->field($id, $request);
        $state = $this->state($field);
        $data = $request->toArray();
        if (!$this->current($data, $state)) {
            return $this->reply(['error' => 'The data has changed. Please refresh the page.'], 409);
        }

        try {
            if (!\in_array($field->getValueType(), self::OPTION_TYPES, true)) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $option = $optionId ? $this->option($field, $optionId) : (new ExtraFieldOptions())->setTranslatableLocale((string) $this->getParameter('locale'));
            $name = $optionId && ($data['displayText'] ?? null) === $option->getDisplayText() ? $option->getDisplayText() : $this->text($data, 'displayText', 255, true);
            $value = $optionId ? (string) $option->getValue() : $this->text($data, 'value', 255, true);
            if (!$optionId) {
                if (\in_array($field->getValueType(), self::TREE_TYPES, true)) {
                    $this->validateParent($field, $value);
                }
                foreach ($state['options'] as $other) {
                    if ($other['value'] === $value && (!\in_array($field->getValueType(), self::TREE_TYPES, true) || $other['displayText'] === $name)) {
                        throw new InvalidArgumentException('This option already exists.');
                    }
                }
            }
            $priority = $this->text($data, 'priority', 1);
            if (!\in_array($priority, ['', '1', '2', '3', '4'], true)) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $message = $optionId && ($data['priorityMessage'] ?? null) === $option->getPriorityMessage() ? $option->getPriorityMessage() : $this->text($data, 'priorityMessage', 255);
            $order = $this->integer($data, 'optionOrder', 0, 2147483647);
            $option->setField($field)->setValue($value)->setDisplayText($name)->setOptionOrder($order)->setPriority($priority)->setPriorityMessage($message);
            $this->em->persist($option);
            $this->em->flush();

            return $this->reply(['id' => $option->getId()], $optionId ? 200 : 201);
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        }
    }

    #[Route('/session-extra-field-data/{id}/options/{optionId}/delete', name: 'admin_session_extra_field_delete_option', requirements: ['id' => '\d+', 'optionId' => '\d+'], methods: ['POST'], priority: 10)]
    #[Route('/{handler}-extra-field-data/{id}/options/{optionId}/delete', name: 'admin_extra_field_delete_option', requirements: ['handler' => 'user|course', 'id' => '\d+', 'optionId' => '\d+'], methods: ['POST'], priority: 10)]
    public function deleteOption(int $id, int $optionId, Request $request): JsonResponse
    {
        $this->scope($request);
        $field = $this->field($id, $request);
        $option = $this->option($field, $optionId);
        $state = $this->state($field);
        $data = $request->toArray();
        if (!$this->current($data, $state)) {
            return $this->reply(['error' => 'The data has changed. Please refresh the page.'], 409);
        }
        if (true !== ($data['confirmed'] ?? false) || $state['valueCount'] || $state['tagCount'] || $state['searchCount'] || $state['workflowCount'] || '' !== $state['field']['defaultValue']) {
            return $this->reply(['error' => 'Options cannot be deleted while the field has values, a default value or dependencies.'], 422);
        }
        if (\in_array($field->getValueType(), self::TREE_TYPES, true) && $this->em->getRepository(ExtraFieldOptions::class)->count(['field' => $field, 'value' => (string) $optionId])) {
            return $this->reply(['error' => 'Delete child options first.'], 422);
        }
        $this->em->remove($option);
        $this->em->flush();

        return $this->reply(['deleted' => true]);
    }

    #[Route('/session-extra-field-data/{id}/workflow/{role}', name: 'admin_session_extra_field_workflow', requirements: ['id' => '\d+', 'role' => '\d+'], methods: ['GET'], priority: 10)]
    #[Route('/{handler}-extra-field-data/{id}/workflow/{role}', name: 'admin_extra_field_workflow', requirements: ['handler' => 'user|course', 'id' => '\d+', 'role' => '\d+'], methods: ['GET'], priority: 10)]
    public function workflow(int $id, int $role, Request $request): JsonResponse
    {
        $this->scope($request);
        $field = $this->workflowField($id, $role, $request);

        return $this->reply($this->workflowState($field, $role));
    }

    #[Route('/session-extra-field-data/{id}/workflow/{role}', name: 'admin_session_extra_field_save_workflow', requirements: ['id' => '\d+', 'role' => '\d+'], methods: ['POST'], priority: 10)]
    #[Route('/{handler}-extra-field-data/{id}/workflow/{role}', name: 'admin_extra_field_save_workflow', requirements: ['handler' => 'user|course', 'id' => '\d+', 'role' => '\d+'], methods: ['POST'], priority: 10)]
    public function saveWorkflow(int $id, int $role, Request $request): JsonResponse
    {
        $this->scope($request);
        $field = $this->workflowField($id, $role, $request);
        $data = $request->toArray();
        $state = $this->workflowState($field, $role);
        if (!$this->current($data, $state)) {
            return $this->reply(['error' => 'The data has changed. Please refresh the page.'], 409);
        }
        $options = [];
        foreach ($this->em->getRepository(ExtraFieldOptions::class)->findBy(['field' => $field]) as $option) {
            $options[$option->getId()] = $option;
        }
        $transitions = $data['transitions'] ?? null;
        if (!\is_array($transitions) || !array_is_list($transitions) || \count($transitions) > \count($options) ** 2) {
            return $this->reply(['error' => 'Invalid selection.'], 422);
        }
        $desired = [];
        foreach ($transitions as $key) {
            if (!\is_string($key) || !preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D', $key, $parts)
                || !isset($options[$parts[1]], $options[$parts[2]]) || isset($desired[$key])) {
                return $this->reply(['error' => 'Invalid selection.'], 422);
            }
            $desired[$key] = [$options[$parts[1]], $options[$parts[2]]];
        }
        // Legacy matrix rows are the current status (related option), columns are the next status.
        $existing = $this->em->getRepository(ExtraFieldOptionRelFieldOption::class)->findBy(['field' => $field, 'roleId' => $role]);
        foreach ($existing as $relation) {
            $from = $relation->getRelatedFieldOption()->getId();
            $to = $relation->getExtraFieldOption()->getId();
            if (!isset($options[$from], $options[$to])) {
                // Preserve inconsistent historical data rather than silently deleting it.
                continue;
            }
            $key = $from.':'.$to;
            if (isset($desired[$key])) {
                unset($desired[$key]);
            } else {
                $this->em->remove($relation);
            }
        }
        foreach ($desired as [$from, $to]) {
            $relation = (new ExtraFieldOptionRelFieldOption())->setField($field)->setRoleId($role)
                ->setRelatedFieldOption($from)->setExtraFieldOption($to)
            ;
            $this->em->persist($relation);
        }
        $this->em->flush();

        return $this->reply($this->workflowState($field, $role));
    }

    #[Route('/session-extra-field-data/{id}/translations/{optionId}', name: 'admin_session_extra_field_translations', requirements: ['id' => '\d+', 'optionId' => '\d+'], methods: ['GET'], priority: 10)]
    #[Route('/{handler}-extra-field-data/{id}/translations/{optionId}', name: 'admin_extra_field_translations', requirements: ['handler' => 'user|course', 'id' => '\d+', 'optionId' => '\d+'], methods: ['GET'], priority: 10)]
    public function translations(int $id, int $optionId, Request $request): JsonResponse
    {
        $this->scope($request);
        $field = $this->field($id, $request);
        $target = $optionId ? $this->option($field, $optionId) : $field;

        return $this->reply($this->translationState($target));
    }

    #[Route('/session-extra-field-data/{id}/translations/{optionId}', name: 'admin_session_extra_field_save_translations', requirements: ['id' => '\d+', 'optionId' => '\d+'], methods: ['POST'], priority: 10)]
    #[Route('/{handler}-extra-field-data/{id}/translations/{optionId}', name: 'admin_extra_field_save_translations', requirements: ['handler' => 'user|course', 'id' => '\d+', 'optionId' => '\d+'], methods: ['POST'], priority: 10)]
    public function saveTranslations(int $id, int $optionId, Request $request): JsonResponse
    {
        $this->scope($request);
        $field = $this->field($id, $request);
        $target = $optionId ? $this->option($field, $optionId) : $field;
        $state = $this->translationState($target);
        $data = $request->toArray();
        if (!$this->current($data, $state)) {
            return $this->reply(['error' => 'The data has changed. Please refresh the page.'], 409);
        }

        try {
            $rows = $data['translations'] ?? null;
            $languages = array_column($state['translations'], null, 'id');
            if (!\is_array($rows) || !array_is_list($rows) || \count($rows) > \count($languages)) {
                throw new InvalidArgumentException('Invalid selection.');
            }
            $changes = [];
            $seen = [];
            foreach ($rows as $row) {
                if (!\is_array($row) || !\is_int($row['id'] ?? null) || !isset($languages[$row['id']]) || isset($seen[$row['id']])) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
                $language = $languages[$row['id']];
                $seen[$row['id']] = true;
                // Like the original form, blank translations leave the existing text untouched.
                if (($row['value'] ?? null) === $language['value']) {
                    continue;
                }
                $value = $this->text($row, 'value', 255);
                if ('' !== $value) {
                    $changes[$language['locale']] = $value;
                }
            }
            $repository = $this->em->getRepository(Translation::class);
            foreach ($changes as $locale => $value) {
                $repository->translate($target, 'displayText', $locale, $value);
            }
            $this->em->flush();

            return $this->reply($this->translationState($target));
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        }
    }

    private function translationState(ExtraField|ExtraFieldOptions $target): array
    {
        $repository = $this->em->getRepository(Translation::class);
        $translations = $repository->findTranslations($target);
        $rows = [];
        foreach ($this->em->getRepository(Language::class)->getAllAvailable(true)->addOrderBy('l.id', 'ASC')->getQuery()->getResult() as $language) {
            $locale = $language->getIsocode();
            $rows[] = [
                'id' => $language->getId(), 'locale' => $locale,
                'label' => $language->getOriginalName() ?: $locale,
                'value' => (string) ($translations[$locale]['displayText'] ?? ''),
            ];
        }
        $state = ['displayText' => $target->getDisplayText() ?? '', 'translations' => $rows];
        $state['revision'] = hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));

        return $state;
    }

    private function workflowField(int $id, int $role, Request $request): ExtraField
    {
        $field = $this->field($id, $request);
        if (4 !== $field->getValueType() || !\in_array($role, [STUDENT, COURSEMANAGER], true)) {
            throw $this->createNotFoundException();
        }

        return $field;
    }

    private function workflowState(ExtraField $field, int $role): array
    {
        $options = $this->state($field)['options'];
        $ids = array_fill_keys(array_column($options, 'id'), true);
        $transitions = [];
        foreach ($this->em->getRepository(ExtraFieldOptionRelFieldOption::class)->findBy(['field' => $field, 'roleId' => $role]) as $relation) {
            $from = $relation->getRelatedFieldOption()->getId();
            $to = $relation->getExtraFieldOption()->getId();
            if (isset($ids[$from], $ids[$to])) {
                $transitions[] = $from.':'.$to;
            }
        }
        sort($transitions, SORT_STRING);
        $state = ['options' => $options, 'role' => $role, 'transitions' => $transitions];
        $state['revision'] = hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));

        return $state;
    }

    /**
     * Validate the legacy possible-values syntax before persisting anything.
     */
    private function initialOptions(int $type, mixed $input): array
    {
        if (!\is_string($input) || mb_strlen($input) > 10000) {
            throw new InvalidArgumentException('Invalid selection.');
        }
        if ('' === trim($input)) {
            return [];
        }
        if (!\in_array($type, self::OPTION_TYPES, true)) {
            throw new InvalidArgumentException('Invalid selection.');
        }
        $label = fn (string $value): string => $this->text(['label' => $value], 'label', 255, true);
        $node = static fn (string $name, ?string $value = null, array $children = []): array => ['name' => $name, 'value' => $value, 'children' => $children];
        $items = [];
        if (8 === $type || 26 === $type) {
            foreach (\ExtraField::extra_field_double_select_convert_string_to_array($input) as $item) {
                $children = [];
                foreach ($item['options'] as $child) {
                    if (26 === $type) {
                        throw new InvalidArgumentException('Invalid selection.');
                    }
                    $children[] = $node($label($child));
                }
                $items[] = $node($label($item['label']), null, $children);
            }
        } elseif (27 === $type) {
            foreach (\ExtraField::tripleSelectConvertStringToArray($input) as $root) {
                $children = [];
                foreach ($root['options'] as $branch) {
                    $leaves = [];
                    foreach ($branch['options'] as $group) {
                        foreach ($group as $leaf) {
                            $leaves[] = $node($label($leaf));
                        }
                    }
                    $children[] = $node($label($branch['label']), null, $leaves);
                }
                $items[] = $node($label($root['label']), null, $children);
            }
        } else {
            foreach (explode(';', $input) as $item) {
                $name = $label($item);
                $value = trim(FormatHelper::toSafeName($name));
                if ('' === $value) {
                    throw new InvalidArgumentException('Invalid selection.');
                }
                $items[] = $node($name, $value);
            }
        }
        $count = 0;
        $validate = function (array $nodes) use (&$validate, &$count): void {
            $seen = [];
            foreach ($nodes as $item) {
                $key = mb_strtolower($item['value'] ?? $item['name']);
                if (isset($seen[$key]) || ++$count > 200) {
                    throw new InvalidArgumentException('Duplicate or too many initial options.');
                }
                $seen[$key] = true;
                $validate($item['children']);
            }
        };
        $validate($items);

        return $items;
    }

    private function persistInitialOptions(ExtraField $field, array $nodes, string $parent = '0'): void
    {
        foreach ($nodes as $index => $node) {
            $option = (new ExtraFieldOptions())->setTranslatableLocale((string) $this->getParameter('locale'))->setField($field)->setDisplayText($node['name'])->setValue($node['value'] ?? $parent)->setOptionOrder($index + 1);
            $this->em->persist($option);
            if ($node['children']) {
                $this->em->flush();
                $this->persistInitialOptions($field, $node['children'], (string) $option->getId());
            }
        }
    }

    private function field(int $id, Request $request): ExtraField
    {
        $field = $this->em->getRepository(ExtraField::class)->findOneBy(['id' => $id, 'itemType' => $this->itemType($request)]);
        if (!$field) {
            throw $this->createNotFoundException();
        }

        $field->setTranslatableLocale((string) $this->getParameter('locale'));
        $this->em->refresh($field);

        return $field;
    }

    private function option(ExtraField $field, int $id): ExtraFieldOptions
    {
        $option = $this->em->getRepository(ExtraFieldOptions::class)->findOneBy(['id' => $id, 'field' => $field]);
        if (!$option) {
            throw $this->createNotFoundException();
        }

        $option->setTranslatableLocale((string) $this->getParameter('locale'));
        $this->em->refresh($option);

        return $option;
    }

    private function definition(ExtraField $field): array
    {
        $definition = [
            'id' => $field->getId(), 'displayText' => $field->getDisplayText() ?? '', 'variable' => $field->getVariable(),
            'valueType' => $field->getValueType(), 'description' => $field->getDescription() ?? '', 'helperText' => $field->getHelperText() ?? '',
            'defaultValue' => $field->getDefaultValue() ?? '', 'fieldOrder' => $field->getFieldOrder() ?? 0,
            'visibleToSelf' => $field->isVisibleToSelf(), 'visibleToOthers' => $field->isVisibleToOthers(),
            'changeable' => (bool) $field->isChangeable(), 'filter' => $field->isFilter(),
        ];
        if (ExtraField::USER_FIELD_TYPE === $field->getItemType()) {
            $definition['autoRemove'] = $field->getAutoRemove();
        }

        return $definition;
    }

    private function state(ExtraField $field): array
    {
        $options = [];
        foreach ($this->em->getRepository(ExtraFieldOptions::class)->findBy(['field' => $field], ['optionOrder' => 'ASC', 'id' => 'ASC']) as $option) {
            $option->setTranslatableLocale((string) $this->getParameter('locale'));
            $this->em->refresh($option);
            $options[] = ['id' => $option->getId(), 'displayText' => $option->getDisplayText() ?? '', 'value' => $option->getValue() ?? '', 'optionOrder' => $option->getOptionOrder() ?? 0, 'priority' => $option->getPriority() ?? '', 'priorityMessage' => $option->getPriorityMessage() ?? ''];
        }
        // Workflow references can also originate in a different field.
        $workflow = (int) $this->em->createQueryBuilder()->select('COUNT(DISTINCT w.id)')->from(ExtraFieldOptionRelFieldOption::class, 'w')
            ->join('w.extraFieldOption', 'o')->join('w.relatedFieldOption', 'r')
            ->where('w.field = :field OR o.field = :field OR r.field = :field')->setParameter('field', (int) $field->getId())->getQuery()->getSingleScalarResult()
        ;
        $state = [
            'field' => $this->definition($field), 'options' => $options,
            'valueCount' => $this->em->getRepository(ExtraFieldValues::class)->count(['field' => $field]),
            'tagCount' => $this->em->getRepository(Tag::class)->count(['field' => $field]) + $this->em->getRepository(ExtraFieldRelTag::class)->count(['field' => $field]),
            'searchCount' => $this->em->getRepository(ExtraFieldSavedSearch::class)->count(['field' => $field]),
            'workflowCount' => $workflow,
        ];
        $state['revision'] = hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));

        return $state;
    }

    private function current(array $data, array $state): bool
    {
        return \is_string($data['revision'] ?? null) && hash_equals($state['revision'], $data['revision']);
    }

    private function validateParent(ExtraField $field, string $value): void
    {
        if ('0' === $value) {
            return;
        }
        if (!ctype_digit($value) || 26 === $field->getValueType()) {
            throw new InvalidArgumentException('Invalid parent option.');
        }
        $parent = $this->em->getRepository(ExtraFieldOptions::class)->findOneBy(['field' => $field, 'id' => (int) $value]);
        if (!$parent) {
            throw new InvalidArgumentException('Invalid parent option.');
        }
        if ('0' === $parent->getValue()) {
            return;
        }
        if (27 === $field->getValueType() && ctype_digit((string) $parent->getValue())) {
            $root = $this->em->getRepository(ExtraFieldOptions::class)->findOneBy(['field' => $field, 'id' => (int) $parent->getValue()]);
            if ($root && '0' === $root->getValue()) {
                return;
            }
        }

        throw new InvalidArgumentException('Invalid parent option.');
    }

    private function text(array $data, string $key, int $max, bool $required = false, bool $html = false): string
    {
        $value = $data[$key] ?? null;
        if (!\is_string($value) || mb_strlen($value) > $max) {
            throw new InvalidArgumentException('Invalid selection.');
        }
        $value = $html ? $value : UserExtraFieldFormService::sanitizePlainText($value);
        if ($required && '' === trim($value)) {
            throw new InvalidArgumentException('Required field');
        }

        return $value;
    }

    private function integer(array $data, string $key, int $min, int $max): int
    {
        $value = $data[$key] ?? null;
        if (!\is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException('Invalid selection.');
        }

        return $value;
    }

    private function handler(Request $request): string
    {
        $handler = $request->attributes->get('handler', 'session');
        if (!\is_string($handler) || !\in_array($handler, ['user', 'course', 'session'], true)) {
            throw $this->createNotFoundException();
        }

        return $handler;
    }

    private function itemType(Request $request): int
    {
        return match ($this->handler($request)) {
            'user' => ExtraField::USER_FIELD_TYPE,
            'course' => ExtraField::COURSE_FIELD_TYPE,
            'session' => ExtraField::SESSION_FIELD_TYPE,
            default => throw $this->createNotFoundException(),
        };
    }

    private function scope(Request $request): void
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->userHelper->isPlatformAdmin() || $this->studentView->isActive()
            || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true))
            || $this->cidReqHelper->hasContext()
        ) {
            throw $this->createAccessDeniedException();
        }
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
