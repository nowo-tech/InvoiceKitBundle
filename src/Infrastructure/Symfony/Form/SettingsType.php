<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The tenant's settings: retention years and the e-mail template (tokens {number}, {customer}, {total}, {due_date},
 * {issuer}), with the version.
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
