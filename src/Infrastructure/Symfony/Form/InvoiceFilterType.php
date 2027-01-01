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
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\SearchType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function array_combine;
use function array_map;
use function checkdate;
use function is_int;
use function is_string;
use function preg_match;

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
    /** The order and the rows per page of the list when the URL does not say, or says one that does not exist. */
    public const ORDER = ['sort' => 'created_at', 'direction' => 'desc', 'per_page' => 25];

    /** A native date input that reads and gives `YYYY-MM-DD`. */
    private const DATE = ['required' => false, 'trim' => false, 'widget' => 'single_text', 'input' => 'string', 'input_format' => 'Y-m-d'];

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
        foreach (['from', 'to'] as $name) {
            $builder->get($name)->addEventListener(FormEvents::PRE_SUBMIT, self::exactDate(...));
        }
    }

    /**
     * Refuses a text that is not exactly a real `YYYY-MM-DD`: the date field alone reads `26-01-01` as the year 26 and
     * `2026-01-01xyz` as the day it begins with.
     *
     * @throws TransformationFailedException shown by the field as its error
     */
    private static function exactDate(FormEvent $event): void
    {
        $text = $event->getData();
        if (is_string($text) && $text !== '' && (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $text, $part) !== 1 || !checkdate((int) $part[2], (int) $part[3], (int) $part[1]))) {
            throw new TransformationFailedException('Not a real YYYY-MM-DD date.');
        }
    }

    /**
     * Shows the order and the rows per page that the list really uses, also when the URL asks for one that does not exist
     * (the select has its error). They order the rows and filter nothing, so none counts as an active filter: UiKit
     * leaves `sort` and `per_page` out by name, and a field that is not `checked`.
     *
     * @param FormInterface<mixed> $form
     * @param array<string, mixed> $options
     */
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        foreach (self::ORDER as $name => $default) {
            $data                                 = $form->get($name)->getData();
            $view->children[$name]->vars['value'] = (string) (is_string($data) || is_int($data) ? $data : $default);
        }
        $view->children['direction']->vars['checked'] = false;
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
