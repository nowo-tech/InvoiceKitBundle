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
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\SearchType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function array_combine;
use function array_map;

/**
 * The invoice list filters (GET, no CSRF): text, document type, the three status dimensions, issue date range, series
 * (several, archived ones included), currency, sort, direction and rows per page. Written once for both looks of the
 * host's list filters (UiKit `theme.pages.list.filters.names`: labels above, or names inside the fields).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class InvoiceFilterType extends AbstractType
{
    /** A native date input that reads and gives `YYYY-MM-DD`. */
    private const DATE = ['required' => false, 'widget' => 'single_text', 'input' => 'string', 'input_format' => 'Y-m-d'];

    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('q', SearchType::class, ['label' => 'list.filter.q', 'required' => false, 'attr' => ['maxlength' => 100]])
            ->add('type', ChoiceType::class, ['label' => 'list.filter.type', 'required' => false, 'placeholder' => 'list.filter.any_type', 'choices' => $this->choices(DocumentType::cases(), 'type.')])
            ->add('lifecycle', ChoiceType::class, ['label' => 'list.filter.lifecycle', 'required' => false, 'placeholder' => 'list.filter.any_lifecycle', 'choices' => $this->choices(Lifecycle::cases(), 'lifecycle.')])
            ->add('payment', ChoiceType::class, ['label' => 'list.filter.payment', 'required' => false, 'placeholder' => 'list.filter.any_payment', 'choices' => $this->choices(PaymentStatus::cases(), 'payment.')])
            ->add('from', DateType::class, ['label' => 'list.filter.from'] + self::DATE)
            ->add('to', DateType::class, ['label' => 'list.filter.to'] + self::DATE)
            ->add('delivery', ChoiceType::class, ['label' => 'list.filter.delivery', 'required' => false, 'placeholder' => 'list.filter.any_delivery', 'choices' => $this->choices(DeliveryStatus::cases(), 'delivery.')]);
        if ($options['with_series'] === true) {
            // Check boxes (`series_key[]`), drawn as a one-line field when the names go inside the fields.
            $builder->add('series_key', ChoiceType::class, ['label' => 'list.filter.series', 'required' => false, 'multiple' => true, 'expanded' => true, 'choices' => $options['series'], 'choice_translation_domain' => false]);
        }
        $builder
            ->add('currency', TextType::class, ['label' => 'list.filter.currency', 'required' => false, 'attr' => ['maxlength' => 3, 'autocapitalize' => 'characters', 'spellcheck' => 'false']])
            ->add('sort', ChoiceType::class, ['label' => 'list.filter.sort', 'required' => false, 'placeholder' => false, 'choices' => array_combine(array_map(static fn (string $s): string => 'list.sort.' . $s, InvoiceListQuery::SORTS), InvoiceListQuery::SORTS)])
            ->add('direction', ChoiceType::class, ['label' => 'list.filter.direction', 'required' => false, 'placeholder' => false, 'choices' => ['list.direction.desc' => 'desc', 'list.direction.asc' => 'asc']])
            ->add('per_page', ChoiceType::class, [
                'label'                         => 'list.filter.per_page',
                'label_attr'                    => ['class' => 'visually-hidden'],
                'required'                      => false,
                'placeholder'                   => false,
                'choices'                       => InvoiceListQuery::PER_PAGE,
                'choice_label'                  => static fn (): string => 'list.filter.per_page_option',
                'choice_translation_parameters' => static fn (int $rows): array => ['%count%' => $rows],
            ]);
    }

    /**
     * Leaves the default direction out of the view: UiKit counts every folded field that has a value as an active
     * filter, and "Newest first" is not one. The select shows it all the same, as its first option.
     *
     * @param FormInterface<mixed> $form
     * @param array<string, mixed> $options
     */
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        if ($form->get('direction')->getData() === 'desc') {
            $view->children['direction']->vars['value'] = '';
        }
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
     * GET form without CSRF; options `series` (label => key) and `with_series` (whether the series filter shows).
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'method' => 'GET', 'csrf_protection' => false, 'allow_extra_fields' => true, 'translation_domain' => 'NowoInvoiceKitBundle', 'series' => [], 'with_series' => false]);
        $resolver->setAllowedTypes('series', 'array');
        $resolver->setAllowedTypes('with_series', 'bool');
    }

    /**
     * No name prefix: the query parameters are the field names.
     */
    public function getBlockPrefix(): string
    {
        return '';
    }
}
