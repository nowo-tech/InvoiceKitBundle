<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\InvoiceKitBundle\Domain\Value\ReminderSettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The tenant's settings: retention years and the e-mail template (tokens {number}, {customer}, {total}, {due_date},
 * {issuer}), block D2's payment reminders (off by default; tokens also {outstanding} and {pay_link}), with the version.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class SettingsType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('retention_years', IntegerType::class, ['label' => 'settings.retention_years', 'help' => 'settings.retention_years_help', 'attr' => ['min' => 4, 'max' => 30]])
            ->add('mail_subject', TextType::class, ['label' => 'settings.mail_subject', 'required' => false, 'attr' => ['maxlength' => 200]])
            ->add('mail_body', TextareaType::class, ['label' => 'settings.mail_body', 'help' => 'settings.mail_tokens', 'required' => false, 'attr' => ['rows' => 6, 'maxlength' => 10000]])
            ->add('reminders_enabled', CheckboxType::class, ['label' => 'settings.reminders_enabled', 'help' => 'settings.reminders_help', 'required' => false])
            ->add('reminder_days_before', IntegerType::class, ['label' => 'settings.reminder_days_before', 'help' => 'settings.reminder_days_before_help', 'attr' => ['min' => 0, 'max' => ReminderSettings::MAX_DAYS_BEFORE]])
            ->add('reminder_every_days', IntegerType::class, ['label' => 'settings.reminder_every_days', 'attr' => ['min' => 1, 'max' => ReminderSettings::MAX_EVERY_DAYS]])
            ->add('reminder_max', IntegerType::class, ['label' => 'settings.reminder_max', 'attr' => ['min' => 1, 'max' => ReminderSettings::MAX_COUNT]])
            ->add('reminder_subject', TextType::class, ['label' => 'settings.reminder_subject', 'required' => false, 'attr' => ['maxlength' => 200]])
            ->add('reminder_body', TextareaType::class, ['label' => 'settings.reminder_body', 'help' => 'settings.reminder_tokens', 'required' => false, 'attr' => ['rows' => 6, 'maxlength' => 10000]])
            ->add('version', HiddenType::class);
    }

    /**
     * Array data, CSRF token `nowo_invoice_kit_settings`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'csrf_protection' => true, 'csrf_token_id' => 'nowo_invoice_kit_settings', 'translation_domain' => 'NowoInvoiceKitBundle']);
    }
}
