<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\InvoiceKitBundle\Domain\Enum\CustomerKind;
use Nowo\InvoiceKitBundle\Domain\Value\CustomerSnapshot;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * A draft (new and edit): series, customer (typed snapshot), currency and exchange rate, document locale, dates, payment
 * terms, notes and the lines (the stored ones plus blank rows; a row without a description is ignored). Edit carries the
 * version (a stale version answers the conflict message).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class DraftType extends AbstractType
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
        $builder->add('series', ChoiceType::class, ['label' => 'draft.series', 'choices' => $options['series'], 'choice_translation_domain' => false]);
        if ($options['rectifying'] !== true) {
            // A rectifying draft keeps its original's customer, currency, rate and tax choices (block B).
            $builder
                ->add('customer_name', TextType::class, ['label' => 'draft.customer_name', 'required' => false, 'attr' => ['maxlength' => 200]])
                ->add('customer_kind', ChoiceType::class, ['label' => 'draft.customer_kind', 'choices' => ['customer_kind.business' => CustomerKind::Business->value, 'customer_kind.consumer' => CustomerKind::Consumer->value]])
                ->add('customer_tax_id', TextType::class, ['label' => 'draft.customer_tax_id', 'required' => false, 'attr' => ['maxlength' => 32]])
                ->add('customer_country', TextType::class, ['label' => 'draft.customer_country', 'required' => false, 'attr' => ['maxlength' => 2]])
                ->add('customer_address_line1', TextType::class, ['label' => 'draft.customer_address_line1', 'required' => false, 'attr' => ['maxlength' => 200]])
                ->add('customer_postal_code', TextType::class, ['label' => 'draft.customer_postal_code', 'required' => false, 'attr' => ['maxlength' => 20]])
                ->add('customer_city', TextType::class, ['label' => 'draft.customer_city', 'required' => false, 'attr' => ['maxlength' => 100]])
                ->add('customer_email', EmailType::class, ['label' => 'draft.customer_email', 'required' => false, 'attr' => ['maxlength' => 254]])
                ->add('currency', TextType::class, ['label' => 'draft.currency', 'attr' => ['maxlength' => 3]])
                ->add('rate', TextType::class, ['label' => 'draft.rate', 'help' => 'draft.rate_help', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'maxlength' => 20]])
                ->add('withholding_rate', TextType::class, ['label' => 'draft.withholding_rate', 'help' => 'draft.withholding_rate_help', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'maxlength' => 10]])
                ->add('recargo', ChoiceType::class, ['label' => 'draft.recargo', 'required' => false, 'placeholder' => 'draft.recargo_customer', 'choices' => ['draft.recargo_yes' => '1', 'draft.recargo_no' => '0']]);
        }
        $builder
            ->add('locale', ChoiceType::class, ['label' => 'draft.locale', 'choices' => $locales])
            ->add('operation_date', TextType::class, ['label' => 'draft.operation_date', 'required' => false, 'attr' => ['type' => 'date']])
            ->add('due_date', TextType::class, ['label' => 'draft.due_date', 'required' => false, 'attr' => ['type' => 'date']])
            ->add('payment_terms', TextType::class, ['label' => 'draft.payment_terms', 'required' => false, 'attr' => ['maxlength' => 500]])
            ->add('customer_notes', TextareaType::class, ['label' => 'draft.customer_notes', 'required' => false, 'attr' => ['rows' => 3, 'maxlength' => 5000]]);
        if ($options['lines'] === true) {
            $builder->add('lines', CollectionType::class, ['label' => 'draft.lines', 'entry_type' => DraftLineType::class, 'entry_options' => ['label' => false], 'allow_add' => true, 'allow_delete' => true]);
        }
        if ($options['versioned'] === true) {
            $builder->add('version', HiddenType::class);
        }
    }

    /**
     * Array data, CSRF token `nowo_invoice_kit_draft`; options `series` (label => key), `versioned`, `rectifying` (no
     * customer, currency, rate nor tax choices) and `lines` (false: a full rectifying draft, whose lines are fixed).
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'csrf_protection' => true, 'csrf_token_id' => 'nowo_invoice_kit_draft', 'translation_domain' => 'NowoInvoiceKitBundle', 'series' => [], 'versioned' => false, 'rectifying' => false, 'lines' => true]);
        $resolver->setAllowedTypes('series', 'array');
        $resolver->setAllowedTypes('versioned', 'bool');
        $resolver->setAllowedTypes('rectifying', 'bool');
        $resolver->setAllowedTypes('lines', 'bool');
    }
}
