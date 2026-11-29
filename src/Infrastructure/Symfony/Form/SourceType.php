<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Confirms a draft made from a source document (its lines, currency and customer are copied): the series to use.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class SourceType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('series', ChoiceType::class, ['label' => 'draft.series', 'choices' => $options['series'], 'choice_translation_domain' => false]);
    }

    /**
     * Array data, CSRF token `nowo_invoice_kit_source`; option `series` (label => key).
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'csrf_protection' => true, 'csrf_token_id' => 'nowo_invoice_kit_source', 'translation_domain' => 'NowoInvoiceKitBundle', 'series' => []]);
        $resolver->setAllowedTypes('series', 'array');
    }
}
