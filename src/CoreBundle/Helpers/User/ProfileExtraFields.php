<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers\User;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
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
                // The page removes a tag with its own request, so only the new ones are saved here.
                foreach ((array) $input->getData() as $tag) {
                    $this->tagRepository->addTagToUser($field, $user, (string) $tag);
                }

                return;

            case ExtraField::FIELD_TYPE_SELECT_MULTIPLE:
                $this->saveSelection($field, $user, array_map('strval', (array) $input->getData()));

                return;

            case ExtraField::FIELD_TYPE_CHECKBOX:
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
