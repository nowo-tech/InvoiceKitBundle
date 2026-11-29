<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Sending an invoice: recipients (comma separated, at most 10), subject and body (empty: the tenant's template, else
 * the kit's default) and the e-mail locale.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class SendType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $locales = [];
        foreach (CustomerSnapshot::LOCALES as $locale) {
            $locales['locale.' . $locale] = $locale;
        }
        $builder
            ->add('recipients', TextType::class, ['label' => 'send.recipients', 'help' => 'send.recipients_help', 'attr' => ['maxlength' => 2600, 'autocomplete' => 'off']])
            ->add('subject', TextType::class, ['label' => 'send.subject', 'required' => false, 'attr' => ['maxlength' => 200]])
            ->add('body', TextareaType::class, ['label' => 'send.body', 'required' => false, 'attr' => ['rows' => 6, 'maxlength' => 10000]])
            ->add('locale', ChoiceType::class, ['label' => 'send.locale', 'choices' => $locales]);
    }

    /**
     * Array data, CSRF token `nowo_invoice_kit_send`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'csrf_protection' => true, 'csrf_token_id' => 'nowo_invoice_kit_send', 'translation_domain' => 'NowoInvoiceKitBundle']);
    }
}
