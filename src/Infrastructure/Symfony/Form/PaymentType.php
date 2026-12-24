<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentMethod;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Records a payment or a refund of an issued invoice (block D): payment or refund (option `kinds`), the amount in the
 * invoice's currency, the date, the method and an optional reference (never a card number), with the request's
 * idempotency key and the invoice's version (hidden). Option `mark_paid`: the *Mark as paid* form, without kind and
 * amount (the whole outstanding amount).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class PaymentType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $methods = [];
        foreach (PaymentMethod::cases() as $method) {
            if ($method !== PaymentMethod::Gateway) {
                $methods['payment_method.' . $method->value] = $method->value;
            }
        }
        if ($options['mark_paid'] !== true) {
            /** @var list<string> $kinds */
            $kinds   = $options['kinds'];
            $choices = [];
            foreach ($kinds as $kind) {
                $choices['payment_form.kind_' . $kind] = $kind;
            }
            $builder
                ->add('kind', ChoiceType::class, ['label' => 'payment_form.kind', 'choices' => $choices, 'expanded' => true])
                ->add('amount', TextType::class, ['label' => 'payment_form.amount', 'help' => 'payment_form.amount_help', 'attr' => ['inputmode' => 'decimal', 'maxlength' => 20]]);
        }
        $builder
            ->add('paid_on', TextType::class, ['label' => 'payment_form.paid_on', 'attr' => ['type' => 'date']])
            ->add('method', ChoiceType::class, ['label' => 'payment_form.method', 'choices' => $methods])
            ->add('reference', TextType::class, ['label' => 'payment_form.reference', 'help' => 'payment_form.reference_help', 'required' => false, 'attr' => ['maxlength' => 140]])
            ->add('idempotency_key', HiddenType::class)
            ->add('version', HiddenType::class);
    }

    /**
     * Array data, CSRF token `nowo_invoice_kit_payment`; options `kinds` (payment, refund) and `mark_paid`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'csrf_protection' => true, 'csrf_token_id' => 'nowo_invoice_kit_payment', 'translation_domain' => 'NowoInvoiceKitBundle', 'kinds' => ['payment', 'refund'], 'mark_paid' => false]);
        $resolver->setAllowedTypes('kinds', 'array');
        $resolver->setAllowedTypes('mark_paid', 'bool');
    }
}
