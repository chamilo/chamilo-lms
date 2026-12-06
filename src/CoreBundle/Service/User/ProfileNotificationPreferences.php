<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\User;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;

/**
 * The three reserved mail preferences use notification frequencies, not option IDs.
 * Keep them separate from the generic extra-field PRE_SUBMIT writer.
 */
final readonly class ProfileNotificationPreferences
{
    public const array VARIABLES = [
        'mail_notify_invitation',
        'mail_notify_message',
        'mail_notify_group_message',
    ];

    private const array LABELS = [
        'mail_notify_invitation' => 'Notify of invitations by email',
        'mail_notify_message' => 'Notify of messages by email',
        'mail_notify_group_message' => 'Notify of group messages by email',
    ];

    // These frequencies are shared by the three notification types in notification.lib.php.
    private const array CHOICES = ['At once' => '1', 'Daily' => '8', 'No' => '0'];

    public function __construct(
        private ExtraFieldRepository $fieldRepository,
        private ExtraFieldValuesRepository $valueRepository,
        private EntityManagerInterface $entityManager,
    ) {}

    /**
     * @param array<string, mixed> $visibility The existing profile_fields_visibility map
     */
    public function addFields(FormBuilderInterface $builder, User $user, array $visibility): void
    {
        foreach ($this->getFields() as $field) {
            $variable = $field->getVariable();
            if ([] !== $visibility && !\array_key_exists($variable, $visibility)) {
                continue;
            }

            $editable = $field->isChangeable()
                && ([] === $visibility || (bool) $visibility[$variable]);

            $current = $this->currentValue($field, $this->findValue($field, $user));

            $builder->add($variable, ChoiceType::class, [
                'label' => $field->getDisplayText() ?: self::LABELS[$variable],
                'mapped' => false,
                'required' => false,
                'disabled' => !$editable,
                'choices' => self::CHOICES,
                'choice_translation_domain' => 'messages',
                'translation_domain' => 'messages',
                'placeholder' => null === $current ? 'Please select an option' : false,
                'data' => $current,
            ]);
        }
    }

    /**
     * Stage changes for the account controller's existing user update/flush.
     * Never write from a form event, from a disabled field or from raw request data.
     */
    public function applySubmittedValues(FormInterface $form, User $user): void
    {
        if (!$form->isSubmitted() || !$form->isValid()) {
            return;
        }

        foreach ($this->getFields() as $field) {
            $variable = $field->getVariable();
            if (!$field->isChangeable() || !$form->has($variable)) {
                continue;
            }

            $input = $form->get($variable);
            if ($input->isDisabled() || !$input->isSubmitted()) {
                continue;
            }

            $selected = $input->getData();
            if (!\in_array($selected, self::CHOICES, true)) {
                continue;
            }

            $value = $this->findValue($field, $user);
            $stored = $value?->getFieldValue();
            if ($selected === $stored) {
                continue;
            }

            // Do not materialize an inherited/default preference just by saving the profile.
            if ((null === $stored || '' === $stored) && $selected === $this->currentValue($field, $value)) {
                continue;
            }

            $value ??= (new ExtraFieldValues())
                ->setField($field)
                ->setItemId((int) $user->getId())
            ;
            $value->setFieldValue($selected);
            $this->entityManager->persist($value);
        }
    }

    /**
     * @return list<ExtraField>
     */
    private function getFields(): array
    {
        $fields = $this->fieldRepository->findBy([
            'itemType' => ExtraField::USER_FIELD_TYPE,
            'valueType' => ExtraField::FIELD_TYPE_SELECT,
            'visibleToSelf' => true,
            'variable' => self::VARIABLES,
        ]);
        $byVariable = [];
        foreach ($fields as $field) {
            $byVariable[$field->getVariable()] = $field;
        }

        $ordered = [];
        foreach (self::VARIABLES as $variable) {
            if (isset($byVariable[$variable])) {
                $ordered[] = $byVariable[$variable];
            }
        }

        return $ordered;
    }

    private function findValue(ExtraField $field, User $user): ?ExtraFieldValues
    {
        return $this->valueRepository->findOneBy([
            'field' => $field,
            'itemId' => $user->getId(),
        ], ['id' => 'ASC']);
    }

    private function currentValue(ExtraField $field, ?ExtraFieldValues $value): ?string
    {
        $stored = null === $value ? $field->getDefaultValue() : $value->getFieldValue();

        // The notification sender treats an empty preference as immediate delivery.
        // Text values were also used as option values by the installer. Accept them
        // when reading, but only persist the numeric frequencies from the choice field.
        return match (strtolower(trim((string) $stored))) {
            '', '1', 'at once' => '1',
            '8', 'daily' => '8',
            '0', 'no' => '0',
            default => null,
        };
    }
}
