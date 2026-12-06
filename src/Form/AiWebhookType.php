<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/** AI webhook entry of a client file. The secret is write-only: blank keeps the stored one. */
final class AiWebhookType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('id', TextType::class, ['label' => 'Identificador', 'disabled' => !$options['is_new'], 'constraints' => [new Assert\NotBlank(), new Assert\Regex('/^[a-z0-9][a-z0-9-]{0,39}$/')]])
            ->add('name', TextType::class, ['label' => 'Nome', 'required' => false])
            ->add('webhook_url', UrlType::class, ['label' => 'URL do webhook (https)', 'default_protocol' => null, 'constraints' => [new Assert\NotBlank(), new Assert\Url(protocols: ['https'], requireTld: true)]])
            ->add('secret', PasswordType::class, [
                'label' => 'Segredo HMAC',
                'required' => $options['is_new'],
                'help' => $options['is_new'] ? 'Usado para assinar o payload (X-Monitor-Signature).' : 'Deixe em branco para manter o atual.',
                'constraints' => $options['is_new'] ? [new Assert\NotBlank(), new Assert\Length(min: 16)] : [new Assert\Length(min: 16)],
            ])
            ->add('enabled', CheckboxType::class, ['label' => 'Ativo', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['is_new' => true]);
    }
}
