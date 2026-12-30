<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Form;

use Chamilo\CoreBundle\Entity\ContactCategory;
use Chamilo\CoreBundle\Form\ContactCategoryType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;

final class ContactCategoryTypeTest extends TestCase
{
    #[DataProvider('inputCases')]
    public function testContactCategoryValidation(string $title, string $email, bool $valid): void
    {
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory()
        ;
        $category = new ContactCategory();
        $form = $factory->create(ContactCategoryType::class, $category);
        $form->submit(['title' => $title, 'email' => $email]);

        self::assertSame($valid, $form->isValid());
        if ($valid) {
            self::assertSame(trim($title), $category->getTitle());
            self::assertSame(trim($email), $category->getEmail());
        }
    }

    public static function inputCases(): iterable
    {
        yield 'valid' => ['Support', 'support@example.test', true];

        yield 'trimmed' => [' Support ', ' support@example.test ', true];

        yield 'empty title' => ['', 'support@example.test', false];

        yield 'whitespace title' => ['   ', 'support@example.test', false];

        yield 'empty address' => ['Support', '', false];

        yield 'invalid address' => ['Support', 'not-an-email', false];

        yield 'address too long' => ['Support', str_repeat('a', 256).'@example.test', false];
    }
}
