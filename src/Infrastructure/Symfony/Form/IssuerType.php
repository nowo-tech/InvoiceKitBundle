<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The kit-stored issuer: legal and trade name, tax id, address, contact, bank account (the IBAN is never prefilled; an
 * empty field keeps the stored one), payment terms, default notes and legal footer, with the version.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class IssuerType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (['legal_name' => 200, 'trade_name' => 200, 'tax_id' => 32, 'country' => 2, 'address_line1' => 200, 'address_line2' => 200, 'postal_code' => 20, 'city' => 100, 'region' => 100] as $field => $max) {
            $builder->add($field, TextType::class, ['label' => 'issuer.field.' . $field, 'required' => false, 'attr' => ['maxlength' => $max]]);
        }
        $builder
            ->add('email', EmailType::class, ['label' => 'issuer.field.email', 'required' => false, 'attr' => ['maxlength' => 254]])
            ->add('phone', TextType::class, ['label' => 'issuer.field.phone', 'required' => false, 'attr' => ['maxlength' => 40]])
            ->add('iban', TextType::class, ['label' => 'issuer.field.iban', 'help' => 'issuer.iban_help', 'required' => false, 'attr' => ['maxlength' => 42, 'autocomplete' => 'off']])
            ->add('bic', TextType::class, ['label' => 'issuer.field.bic', 'required' => false, 'attr' => ['maxlength' => 11]])
            ->add('account_holder', TextType::class, ['label' => 'issuer.field.account_holder', 'required' => false, 'attr' => ['maxlength' => 200]])
            ->add('payment_terms_days', IntegerType::class, ['label' => 'issuer.field.payment_terms_days', 'attr' => ['min' => 0, 'max' => 365]])
            ->add('default_notes', TextareaType::class, ['label' => 'issuer.field.default_notes', 'required' => false, 'attr' => ['rows' => 3, 'maxlength' => 2000]])
            ->add('legal_footer', TextareaType::class, ['label' => 'issuer.field.legal_footer', 'required' => false, 'attr' => ['rows' => 3, 'maxlength' => 2000]])
            ->add('default_withholding', TextType::class, ['label' => 'issuer.field.default_withholding', 'help' => 'issuer.field.default_withholding_help', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'maxlength' => 10]])
            ->add('version', HiddenType::class);
    }

    /**
     * Array data, CSRF token `nowo_invoice_kit_issuer`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'csrf_protection' => true, 'csrf_token_id' => 'nowo_invoice_kit_issuer', 'translation_domain' => 'NowoInvoiceKitBundle']);
    }
}
