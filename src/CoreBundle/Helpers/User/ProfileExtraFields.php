<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\User;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\TagRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormInterface;

/**
 * Saves the extra fields of the profile form (ExtraFieldType).
 */
final readonly class ProfileExtraFields
{
    public function __construct(
        private ExtraFieldRepository $fieldRepository,
        private ExtraFieldValuesRepository $valueRepository,
        private TagRepository $tagRepository,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * Never write from a form event, from a disabled field or from raw request data.
     */
    public function applySubmittedValues(FormInterface $form, User $user): void
    {
        if (!$form->has('extra_fields') || !$form->isSubmitted() || !$form->isValid()) {
            return;
        }

        $inputs = array_filter(
            $form->get('extra_fields')->all(),
            static fn (FormInterface $input): bool => $input->isSubmitted() && !$input->isDisabled()
        );
        if ([] === $inputs) {
            return;
        }

        $fields = $this->fieldRepository->findBy([
            'itemType' => ExtraField::USER_FIELD_TYPE,
            'variable' => array_map('strval', array_keys($inputs)),
        ]);
        foreach ($fields as $field) {
            $this->save($field, $user, $inputs[$field->getVariable()]);
        }
    }

    private function save(ExtraField $field, User $user, FormInterface $input): void
    {
        switch ($field->getValueType()) {
            case ExtraField::FIELD_TYPE_TAG:
                $this->saveTags($field, $user, array_map('strval', (array) $input->getData()));

                return;

            case ExtraField::FIELD_TYPE_SELECT_MULTIPLE:
                $this->saveSelection($field, $user, array_map('strval', (array) $input->getData()));

                return;

            case ExtraField::FIELD_TYPE_CHECKBOX:
                // A checkbox with options is a list of boxes.
                if (\is_array($input->getData())) {
                    $this->saveSelection($field, $user, array_map('strval', $input->getData()));

                    return;
                }

                $value = true === $input->getData() ? '1' : '0';

                break;

            case ExtraField::FIELD_TYPE_INTEGER:
            case ExtraField::FIELD_TYPE_FLOAT:
                // Not the submitted text, whose decimal separator depends on the language.
                $value = (string) $input->getData();

                break;

            case ExtraField::FIELD_TYPE_DATE:
            case ExtraField::FIELD_TYPE_DATETIME:
                $value = $input->getViewData() ?: null;

                break;

            case ExtraField::FIELD_TYPE_GEOLOCALIZATION:
            case ExtraField::FIELD_TYPE_GEOLOCALIZATION_COORDINATES:
                $value = $input->getData();
                if (\is_array($value)) {
                    $value = ($value['address'] ?? '').'::'.($value['latitude'] ?? '').','.($value['longitude'] ?? '');
                }

                break;

            default:
                $value = (string) $input->getViewData();
        }

        $this->valueRepository->updateItemData($field, $user, $value);
    }

    /**
     * The user keeps exactly the submitted tags.
     *
     * @param array<string> $submitted
     */
    private function saveTags(ExtraField $field, User $user, array $submitted): void
    {
        $submitted = array_filter(array_map('trim', $submitted), static fn (string $tag): bool => '' !== $tag);
        $current = $this->tagRepository->getTagsByUser($field, $user);
        $currentTitles = array_map(static fn (Tag $tag): string => $tag->getTag(), $current);

        $added = [];
        foreach (array_diff($submitted, $currentTitles) as $title) {
            $this->tagRepository->addTagToUser($field, $user, $title);
            // The database ignores the case and the accents: "Chess" can give back the current "chess".
            $added[] = $this->tagRepository->findOneBy(['tag' => $title, 'field' => $field]);
        }

        foreach ($current as $tag) {
            if (!\in_array($tag->getTag(), $submitted, true) && !\in_array($tag, $added, true)) {
                $this->tagRepository->deleteTagFromUser($user, $tag);
            }
        }
    }

    /**
     * One row per selected option, as on the administrator page.
     *
     * @param array<string> $selected
     */
    private function saveSelection(ExtraField $field, User $user, array $selected): void
    {
        foreach ($this->valueRepository->findBy(['field' => $field, 'itemId' => $user->getId()]) as $value) {
            $this->entityManager->remove($value);
        }

        foreach ($selected as $option) {
            $this->entityManager->persist(
                (new ExtraFieldValues())
                    ->setField($field)
                    ->setItemId((int) $user->getId())
                    ->setFieldValue($option)
            );
        }
    }
}
