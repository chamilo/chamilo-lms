<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Service\User;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Service\User\ProfileNotificationPreferences;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;

final class ProfileNotificationPreferencesTest extends TestCase
{
    private const string FIELD = 'mail_notify_message';

    #[DataProvider('storedValues')]
    public function testExistingPreferenceIsSelected(?string $stored, string $default, bool $hasRow, ?string $expected): void
    {
        $field = $this->field(self::FIELD)->setDefaultValue($default);
        $user = $this->user();
        $value = $hasRow ? $this->value($field, $stored) : null;
        $service = $this->service([$field], [self::FIELD => $value]);
        $form = $this->form($service, $user);

        self::assertSame($expected, $form->get(self::FIELD)->getData());
        $view = $form->get(self::FIELD)->createView();
        self::assertSame(['1', '8', '0'], array_map(static fn ($choice) => $choice->value, $view->vars['choices']));
    }

    public static function storedValues(): iterable
    {
        yield 'numeric immediate' => ['1', '8', true, '1'];

        yield 'numeric daily' => ['8', '1', true, '8'];

        yield 'numeric no' => ['0', '1', true, '0'];

        yield 'empty existing row' => ['', '8', true, '1'];

        yield 'null existing row' => [null, '8', true, '1'];

        yield 'no row, configured default' => [null, '8', false, '8'];

        yield 'no row, disabled by default' => [null, '0', false, '0'];

        yield 'legacy immediate' => ['At once', '1', true, '1'];

        yield 'legacy daily' => ['Daily', '1', true, '8'];

        yield 'legacy no' => ['No', '1', true, '0'];

        yield 'unknown preference' => ['unexpected', '1', true, null];
    }

    public function testValidSubmitPersistsCanonicalValueForCurrentUser(): void
    {
        $field = $this->field(self::FIELD);
        $user = $this->user();
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with(self::callback(
            static fn (ExtraFieldValues $value): bool => 57 === $value->getItemId()
                && $field === $value->getField()
                && '0' === $value->getFieldValue()
        ));
        $em->expects(self::never())->method('flush');
        $service = $this->service([$field], [], $em);
        $form = $this->form($service, $user);
        $form->submit([self::FIELD => '0']);
        self::assertTrue($form->isValid());
        $service->applySubmittedValues($form, $user);
    }

    public function testLegacyLabelIsConvertedWhenSaving(): void
    {
        $field = $this->field(self::FIELD);
        $value = $this->value($field, 'Daily');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with($value);
        $user = $this->user();
        $service = $this->service([$field], [self::FIELD => $value], $em);
        $form = $this->form($service, $user);
        $form->submit([self::FIELD => '8']);
        self::assertTrue($form->isValid());
        $service->applySubmittedValues($form, $user);
        self::assertSame('8', $value->getFieldValue());
    }

    public function testReadOnlyPreferenceCannotBeModified(): void
    {
        $field = $this->field(self::FIELD)->setChangeable(false);
        $value = $this->value($field, '1');
        $user = $this->user();
        $service = $this->service([$field], [self::FIELD => $value]);
        $form = $this->form($service, $user);
        self::assertTrue($form->get(self::FIELD)->isDisabled());
        $form->submit([self::FIELD => '0']);
        $service->applySubmittedValues($form, $user);
        self::assertSame('1', $value->getFieldValue());
    }

    public function testFineVisibilityCanRestrictButNotGrantEditPermission(): void
    {
        $first = $this->field('mail_notify_invitation');
        $second = $this->field(self::FIELD)->setChangeable(false);
        $third = $this->field('mail_notify_group_message');
        $service = $this->service([$first, $second, $third]);
        $form = $this->form($service, $this->user(), ['mail_notify_invitation' => false, self::FIELD => true]);
        self::assertTrue($form->get('mail_notify_invitation')->isDisabled());
        self::assertTrue($form->get(self::FIELD)->isDisabled());
        self::assertFalse($form->has('mail_notify_group_message'));
    }

    public function testInvalidChoiceDoesNotPersistAnyPreference(): void
    {
        $first = $this->field('mail_notify_invitation');
        $second = $this->field(self::FIELD);
        $user = $this->user();
        $service = $this->service([$first, $second]);
        $form = $this->form($service, $user);
        $form->submit(['mail_notify_invitation' => '0', self::FIELD => '999']);
        self::assertFalse($form->isValid());
        $service->applySubmittedValues($form, $user);
    }

    public function testUnsubmittedAndInheritedPreferencesAreNotWritten(): void
    {
        $field = $this->field(self::FIELD);
        $user = $this->user();
        $service = $this->service([$field]);
        $form = $this->form($service, $user);
        $service->applySubmittedValues($form, $user);
        $form->submit([self::FIELD => '1']);
        self::assertTrue($form->isValid());
        $service->applySubmittedValues($form, $user);
    }

    private function field(string $variable): ExtraField
    {
        return (new ExtraField())
            ->setVariable($variable)
            ->setItemType(ExtraField::USER_FIELD_TYPE)
            ->setValueType(ExtraField::FIELD_TYPE_SELECT)
            ->setVisibleToSelf(true)
            ->setChangeable(true)
            ->setDefaultValue('1')
        ;
    }

    private function user(): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn(57);

        return $user;
    }

    private function value(ExtraField $field, ?string $stored): ExtraFieldValues
    {
        return (new ExtraFieldValues())->setField($field)->setItemId(57)->setFieldValue($stored);
    }

    private function service(array $fields, array $values = [], ?EntityManagerInterface $em = null): ProfileNotificationPreferences
    {
        $fieldRepo = $this->createMock(ExtraFieldRepository::class);
        $fieldRepo->method('findBy')->with([
            'itemType' => ExtraField::USER_FIELD_TYPE,
            'valueType' => ExtraField::FIELD_TYPE_SELECT,
            'visibleToSelf' => true,
            'variable' => ProfileNotificationPreferences::VARIABLES,
        ])->willReturn($fields);
        $valueRepo = $this->createMock(ExtraFieldValuesRepository::class);
        $valueRepo->method('findOneBy')->willReturnCallback(static function (array $criteria, array $orderBy) use ($values): ?ExtraFieldValues {
            self::assertSame(57, $criteria['itemId']);
            self::assertSame(['id' => 'ASC'], $orderBy);

            return $values[$criteria['field']->getVariable()] ?? null;
        });
        if (null === $em) {
            $em = $this->createMock(EntityManagerInterface::class);
            $em->expects(self::never())->method('persist');
        }

        return new ProfileNotificationPreferences($fieldRepo, $valueRepo, $em);
    }

    private function form(ProfileNotificationPreferences $service, User $user, array $visibility = []): FormInterface
    {
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory()
        ;
        $builder = $factory->createBuilder(FormType::class);
        $service->addFields($builder, $user, $visibility);

        return $builder->getForm();
    }
}
