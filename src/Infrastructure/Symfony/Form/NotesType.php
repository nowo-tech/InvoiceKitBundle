<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The internal notes of an invoice (never printed; writable after issue) and its version.
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class NotesType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('internal_notes', TextareaType::class, ['label' => 'show.internal_notes', 'required' => false, 'attr' => ['rows' => 3, 'maxlength' => 10000]])
            ->add('version', HiddenType::class);
    }

    /**
     * Array data, CSRF token `nowo_invoice_kit_notes`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'csrf_protection' => true, 'csrf_token_id' => 'nowo_invoice_kit_notes', 'translation_domain' => 'NowoInvoiceKitBundle']);
    }
}
