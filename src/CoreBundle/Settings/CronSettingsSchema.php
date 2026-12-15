<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Settings;

use Chamilo\CoreBundle\Form\Type\YesNoType;
use Chamilo\CoreBundle\Service\Announcement\TrainingFollowUpPolicy;
use Sylius\Bundle\SettingsBundle\Schema\AbstractSettingsBuilder;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;

class CronSettingsSchema extends AbstractSettingsSchema
{
    public function buildSettings(AbstractSettingsBuilder $builder): void
    {
        $builder
            ->setDefaults(
                [
                    'cron_remind_course_finished_activate' => 'false',
                    'cron_remind_course_expiration_frequency' => '',
                    'cron_remind_course_expiration_activate' => 'false',
                    'cron_certificate_expiry_reminder_activate' => 'false',
                    'cron_certificate_expiry_reminder_days' => '30',
                ] + TrainingFollowUpPolicy::DEFAULTS
            )
        ;
        $allowedTypes = [
            'cron_remind_course_finished_activate' => ['string'],
            'cron_remind_course_expiration_frequency' => ['string'],
            'cron_remind_course_expiration_activate' => ['string'],
            'cron_certificate_expiry_reminder_activate' => ['string'],
            'cron_certificate_expiry_reminder_days' => ['string'],
        ];
        $this->setMultipleAllowedTypes($allowedTypes + array_fill_keys(array_keys(TrainingFollowUpPolicy::DEFAULTS), ['string']), $builder);
    }

    public function buildForm(FormBuilderInterface $builder): void
    {
        $builder
            ->add('cron_remind_course_finished_activate', YesNoType::class)
            ->add('cron_remind_course_expiration_frequency')
            ->add('cron_remind_course_expiration_activate', YesNoType::class)
            ->add('cron_certificate_expiry_reminder_activate', YesNoType::class)
            ->add('cron_certificate_expiry_reminder_days')
            ->add(TrainingFollowUpPolicy::ENABLED, YesNoType::class)
            ->add(TrainingFollowUpPolicy::INTERVAL)
            ->add(TrainingFollowUpPolicy::CRITERION, ChoiceType::class, ['choices' => [
                'Incomplete learning paths' => 'progress',
                'Certificate not issued' => 'certificate',
                'Either condition' => 'either',
            ]])
            ->add(TrainingFollowUpPolicy::SUBJECT)
            ->add(TrainingFollowUpPolicy::BODY, TextareaType::class)
        ;

        $this->updateFormFieldsFromSettingsInfo($builder);
    }
}
