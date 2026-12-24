<?php

declare(strict_types=1);

namespace Nowo\InvoiceKitBundle\Infrastructure\Symfony\Form;

use Nowo\FormKitBundle\Attribute\FormKitConfig;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Confirms an issue: the draft's version, the confirmation of invoicing more than the source (Q-IK-22) and that of the
 * intra-EU reverse charge despite a failed VIES answer (block B).
 *
 * @extends AbstractType<mixed>
 */
#[FormKitConfig('invoice_kit')]
final class IssueType extends AbstractType
{
    /**
     * Adds the fields.
     *
     * @param array<string, mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('confirm_over_invoicing', CheckboxType::class, ['label' => 'issue.confirm_over_invoicing', 'required' => false])
            ->add('confirm_vies_failure', CheckboxType::class, ['label' => 'issue.confirm_vies_failure', 'help' => 'issue.confirm_vies_failure_help', 'required' => false])
            ->add('version', HiddenType::class);
    }

    /**
     * Array data, CSRF token `nowo_invoice_kit_issue`.
     */
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'csrf_protection' => true, 'csrf_token_id' => 'nowo_invoice_kit_issue', 'translation_domain' => 'NowoInvoiceKitBundle']);
    }
}
