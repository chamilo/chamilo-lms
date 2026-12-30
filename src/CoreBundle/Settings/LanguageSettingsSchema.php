<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Settings;

use Chamilo\CoreBundle\Form\Type\YesNoType;
use Chamilo\CoreBundle\Framework\Container;
use Sylius\Bundle\SettingsBundle\Schema\AbstractSettingsBuilder;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\LanguageType;
use Symfony\Component\Form\FormBuilderInterface;

class LanguageSettingsSchema extends AbstractSettingsSchema
{
    public function buildSettings(AbstractSettingsBuilder $builder): void
    {
        $builder
            ->setDefaults(
                [
                    'platform_language' => 'en',
                    'allow_use_sub_language' => 'false',
                    'language_by_resource' => 'false',
                    'auto_detect_language_custom_pages' => 'true',
                    'show_different_course_language' => 'true',
                    'language_priority_1' => 'course_lang',
                    'language_priority_2' => 'user_profil_lang',
                    'language_priority_3' => 'user_selected_lang',
                    'language_priority_4' => 'platform_lang',
                    'show_language_selector_in_menu' => 'true',
                    'language_flags_by_country' => 'false',
                    'allow_course_multiple_languages' => 'false',
                    'template_activate_language_filter' => 'false',
                ]
            )
        ;

        $allowedTypes = [
            'platform_language' => ['string'],
            'allow_use_sub_language' => ['string'],
            'language_by_resource' => ['string'],
            'auto_detect_language_custom_pages' => ['string'],
            'show_different_course_language' => ['string'],
        ];
        $this->setMultipleAllowedTypes($allowedTypes, $builder);
    }

    public function buildForm(FormBuilderInterface $builder): void
    {
        $choices = [
            '' => '',
            'Platform language' => 'platform_lang',
            // default platform language
            'User profile language' => 'user_profil_lang',
            // profile language of current user
            'Selected from login' => 'user_selected_lang',
            // language selected by user at login
            'Course language' => 'course_lang',
            // language of the current course
        ];

        $languages = Container::getLanguageRepository()->getAllAvailableToArray();
        $list = [];
        foreach ($languages as $index => $value) {
            $list[html_entity_decode($value)] = $index;
        }

        $options = [
            'choices' => $list,
            'choice_loader' => null,
        ];
        $builder
            ->add('platform_language', LanguageType::class, $options)
            ->add('allow_use_sub_language', YesNoType::class)
            ->add('language_by_resource', YesNoType::class)
            ->add('auto_detect_language_custom_pages', YesNoType::class)
            ->add('show_different_course_language', YesNoType::class)
            ->add('language_priority_1', ChoiceType::class, [
                'choices' => $choices,
            ])
            ->add('language_priority_2', ChoiceType::class, [
                'choices' => $choices,
            ])
            ->add('language_priority_3', ChoiceType::class, [
                'choices' => $choices,
            ])
            ->add('language_priority_4', ChoiceType::class, [
                'choices' => $choices,
            ])
            ->add('show_language_selector_in_menu', YesNoType::class)
            ->add('language_flags_by_country', YesNoType::class)
            ->add('allow_course_multiple_languages', YesNoType::class)
            ->add('template_activate_language_filter', YesNoType::class)
        ;

        $this->updateFormFieldsFromSettingsInfo($builder);
    }
}
