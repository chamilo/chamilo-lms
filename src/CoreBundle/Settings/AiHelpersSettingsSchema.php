<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Settings;

use Chamilo\CoreBundle\Form\Type\YesNoType;
use Sylius\Bundle\SettingsBundle\Schema\AbstractSettingsBuilder;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Regex;

class AiHelpersSettingsSchema extends AbstractSettingsSchema
{
    public function buildSettings(AbstractSettingsBuilder $builder): void
    {
        $builder
            ->setDefaults([
                'enable_ai_helpers' => 'false',
                'ai_providers' => '',
                'wysiwyg_translation_all_languages' => 'false',
                'learning_path_generator' => 'false',
                'exercise_generator' => 'false',
                'open_answers_grader' => 'false',
                'tutor_chatbot' => 'false',
                'task_grader' => 'false',
                'content_analyser' => 'false',
                'image_generator' => 'false',
                'glossary_terms_generator' => 'false',
                'video_generator' => 'false',
                'course_analyser' => 'false',
                'student_success_self_service' => 'false',
                'student_success_self_service_max_requests' => '3',
                'student_success_self_service_period' => 'week',
                'student_success_self_service_cooldown_minutes' => '60',
                'student_success_self_service_monthly_token_budget' => '0',
                'student_success_self_service_young_learner_mode' => 'auto',
                'student_success_self_service_young_learner_age' => '16',
                'student_success_self_service_share_with_teachers' => 'false',
                'student_success_self_service_retention_days' => '365',
                'toolbox' => 'false',
                'disclose_ai_assistance' => 'true',
            ])
        ;
    }

    public function buildForm(FormBuilderInterface $builder): void
    {
        $builder
            ->add('enable_ai_helpers', YesNoType::class)
            ->add('ai_providers', TextareaType::class, [
                'attr' => [
                    'rows' => 10,
                    'cols' => 100,
                    'style' => 'font-family: monospace;',
                ],
            ])
            ->add('wysiwyg_translation_all_languages', YesNoType::class)
        ;

        $featureChoices = [
            'Yes' => 'true',
            'No' => 'false',
            'Plugin-defined' => 'plugin_defined',
        ];

        foreach ([
            'learning_path_generator',
            'exercise_generator',
            'open_answers_grader',
            'tutor_chatbot',
            'task_grader',
            'content_analyser',
            'image_generator',
            'glossary_terms_generator',
            'video_generator',
            'course_analyser',
            'student_success_self_service',
            'toolbox',
        ] as $feature) {
            $builder->add($feature, ChoiceType::class, [
                'choices' => 'student_success_self_service' === $feature ? ['Yes' => 'true', 'No' => 'false'] : $featureChoices,
            ]);
        }

        $builder->add('student_success_self_service_share_with_teachers', YesNoType::class);
        $builder->add('student_success_self_service_period', ChoiceType::class, ['choices' => ['Day' => 'day', 'Week' => 'week', 'Month' => 'month']]);
        $builder->add('student_success_self_service_young_learner_mode', ChoiceType::class, ['choices' => ['Automatic' => 'auto', 'Always' => 'always', 'Never' => 'never']]);
        foreach (['max_requests', 'cooldown_minutes', 'monthly_token_budget', 'young_learner_age', 'retention_days'] as $suffix) {
            $builder->add('student_success_self_service_'.$suffix, TextType::class, [
                'constraints' => [new Regex(pattern: '/\A[0-9]{1,9}\z/')],
            ]);
        }
        $builder->add('disclose_ai_assistance', YesNoType::class);

        $this->updateFormFieldsFromSettingsInfo($builder);
    }
}
