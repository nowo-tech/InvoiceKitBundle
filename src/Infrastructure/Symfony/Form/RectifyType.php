<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationCause;
use Nowo\InvoiceKitBundle\Domain\Enum\RectificationKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Starts a rectifying invoice (block B): the kind (by differences or full), the cause (R1 – R4), the rectifying series
 * and the notes for the customer; the corrective lines of one by differences are typed on its draft afterwards.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class RectifyType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $kinds = [];
        foreach (RectificationKind::cases() as $kind) {
            $kinds['rectification_kind.' . $kind->value] = $kind->value;
        }
        $causes = [];
        foreach (RectificationCause::cases() as $cause) {
            $causes['rectification_cause.' . $cause->value] = $cause->value;
        }
        $builder
            ->add('kind', ChoiceType::class, ['label' => 'rectify.kind', 'help' => 'rectify.kind_help', 'choices' => $kinds, 'expanded' => true])
            ->add('cause', ChoiceType::class, ['label' => 'rectify.cause', 'choices' => $causes])
            ->add('series', ChoiceType::class, ['label' => 'draft.series', 'choices' => $options['series'], 'choice_translation_domain' => false])
            ->add('customer_notes', TextareaType::class, ['label' => 'draft.customer_notes', 'required' => false, 'attr' => ['rows' => 3, 'maxlength' => 5000]]);
    }

    /**
     * Array data, CSRF token `nowo_invoice_kit_rectify`; option `series` (label => key).
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'csrf_protection' => true, 'csrf_token_id' => 'nowo_invoice_kit_rectify', 'translation_domain' => 'NowoInvoiceKitBundle', 'series' => []]);
        $resolver->setAllowedTypes('series', 'array');
    }
}
