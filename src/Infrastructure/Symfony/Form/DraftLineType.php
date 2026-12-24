<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\InvoiceKitBundle\Domain\Enum\ExemptionCode;
use Nowo\InvoiceKitBundle\Domain\Enum\SupplyKind;
use Nowo\InvoiceKitBundle\Domain\Enum\TaxCategory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * One draft line as typed: description, quantity (up to 3 decimals), unit price and discounts (decimals of the
 * currency), tax category and rate (percent), exemption code and reason, supply kind. A row with no description is
 * ignored (the blank rows of the editor).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class DraftLineType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $codes = [];
        foreach (ExemptionCode::cases() as $code) {
            $codes['exemption.' . $code->value] = $code->value;
        }
        $builder
            ->add('description', TextType::class, ['label' => 'line.description', 'required' => false, 'attr' => ['maxlength' => 2000]])
            ->add('quantity', TextType::class, ['label' => 'line.quantity', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'maxlength' => 20]])
            ->add('unit_price', TextType::class, ['label' => 'line.unit_price', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'maxlength' => 20]])
            ->add('discount_percent', TextType::class, ['label' => 'line.discount_percent', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'maxlength' => 10]])
            ->add('discount_amount', TextType::class, ['label' => 'line.discount_amount', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'maxlength' => 20]])
            ->add('tax_category', ChoiceType::class, ['label' => 'line.tax_category', 'choices' => ['tax_category.standard' => TaxCategory::Standard->value, 'tax_category.exempt' => TaxCategory::Exempt->value]])
            ->add('tax_rate', TextType::class, ['label' => 'line.tax_rate', 'required' => false, 'attr' => ['inputmode' => 'decimal', 'maxlength' => 10]])
            ->add('exemption_code', ChoiceType::class, ['label' => 'line.exemption_code', 'required' => false, 'placeholder' => 'line.no_exemption', 'choices' => $codes])
            ->add('exemption_reason', TextType::class, ['label' => 'line.exemption_reason', 'required' => false, 'attr' => ['maxlength' => 200]])
            ->add('supply_kind', ChoiceType::class, ['label' => 'line.supply_kind', 'choices' => ['supply.services' => SupplyKind::Services->value, 'supply.goods' => SupplyKind::Goods->value]])
            ->add('withholding', CheckboxType::class, ['label' => 'line.withholding', 'required' => false]);
    }

    /**
     * Array data.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'translation_domain' => 'NowoInvoiceKitBundle']);
    }
}
