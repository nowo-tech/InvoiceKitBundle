<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use BackedEnum;
use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Nowo\InvoiceKitBundle\Domain\Enum\DeliveryStatus;
use Nowo\InvoiceKitBundle\Domain\Enum\DocumentType;
use Nowo\InvoiceKitBundle\Domain\Enum\Lifecycle;
use Nowo\InvoiceKitBundle\Domain\Enum\PaymentStatus;
use Nowo\InvoiceKitBundle\Domain\Read\InvoiceListQuery;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SearchType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function array_combine;
use function array_map;

/**
 * The invoice list filters (GET, no CSRF): text, document type, the three status dimensions, series (several, archived
 * ones included), issue date range, currency, sort, direction and rows per page.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class InvoiceFilterType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('q', SearchType::class, ['label' => 'list.filter.q', 'required' => false, 'attr' => ['maxlength' => 100]])
            ->add('type', ChoiceType::class, ['label' => 'list.filter.type', 'required' => false, 'placeholder' => 'list.filter.any', 'choices' => $this->choices(DocumentType::cases(), 'type.')])
            ->add('lifecycle', ChoiceType::class, ['label' => 'list.filter.lifecycle', 'required' => false, 'placeholder' => 'list.filter.any', 'choices' => $this->choices(Lifecycle::cases(), 'lifecycle.')])
            ->add('delivery', ChoiceType::class, ['label' => 'list.filter.delivery', 'required' => false, 'placeholder' => 'list.filter.any', 'choices' => $this->choices(DeliveryStatus::cases(), 'delivery.')])
            ->add('payment', ChoiceType::class, ['label' => 'list.filter.payment', 'required' => false, 'placeholder' => 'list.filter.any', 'choices' => $this->choices(PaymentStatus::cases(), 'payment.')])
            ->add('series_key', ChoiceType::class, ['label' => 'list.filter.series', 'required' => false, 'multiple' => true, 'choices' => $options['series'], 'choice_translation_domain' => false])
            ->add('from', TextType::class, ['label' => 'list.filter.from', 'required' => false, 'attr' => ['type' => 'date']])
            ->add('to', TextType::class, ['label' => 'list.filter.to', 'required' => false, 'attr' => ['type' => 'date']])
            ->add('currency', TextType::class, ['label' => 'list.filter.currency', 'required' => false, 'attr' => ['maxlength' => 3]])
            ->add('sort', ChoiceType::class, ['label' => 'list.filter.sort', 'required' => false, 'placeholder' => false, 'choices' => array_combine(array_map(static fn (string $s): string => 'list.sort.' . $s, InvoiceListQuery::SORTS), InvoiceListQuery::SORTS)])
            ->add('direction', ChoiceType::class, ['label' => 'list.filter.direction', 'required' => false, 'placeholder' => false, 'choices' => ['list.direction.desc' => 'desc', 'list.direction.asc' => 'asc']])
            ->add('per_page', ChoiceType::class, ['label' => 'list.filter.per_page', 'required' => false, 'placeholder' => false, 'choices' => array_combine(array_map('strval', InvoiceListQuery::PER_PAGE), InvoiceListQuery::PER_PAGE), 'choice_translation_domain' => false]);
    }

    /**
     * The choices of a backed enum (label key => value).
     *
     * @param list<BackedEnum> $cases
     *
     * @return array<string, int|string>
     */
    private function choices(array $cases, string $prefix): array
    {
        $choices = [];
        foreach ($cases as $case) {
            $choices[$prefix . $case->value] = $case->value;
        }

        return $choices;
    }

    /**
     * GET form without CSRF; option `series` (label => key).
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'method' => 'GET', 'csrf_protection' => false, 'allow_extra_fields' => true, 'translation_domain' => 'NowoInvoiceKitBundle', 'series' => []]);
        $resolver->setAllowedTypes('series', 'array');
    }

    /**
     * No name prefix: the query parameters are the field names.
     */
    public function getBlockPrefix(): string
    {
        return '';
    }
}
