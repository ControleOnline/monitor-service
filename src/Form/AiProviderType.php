<?php

namespace App\Form;

use App\Entity\AiProvider;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/** AI webhook of a company. The secret is write-only (not mapped): blank keeps the stored one. */
final class AiProviderType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('code', TextType::class, ['label' => 'Identificador', 'disabled' => !$options['is_new']])
            ->add('name', TextType::class, ['label' => 'Nome', 'required' => false])
            ->add('webhookUrl', UrlType::class, ['label' => 'URL do webhook (https)', 'default_protocol' => null])
            ->add('secret', PasswordType::class, [
                'label' => 'Segredo HMAC',
                'mapped' => false,
                'required' => $options['is_new'],
                'help' => $options['is_new'] ? 'Usado para assinar o payload (X-Monitor-Signature). Guardado cifrado; nunca é exibido.' : 'Deixe em branco para manter o atual (nunca é exibido).',
                'constraints' => $options['is_new'] ? [new Assert\NotBlank(), new Assert\Length(min: 16)] : [new Assert\Length(min: 16)],
            ])
            ->add('enabled', CheckboxType::class, ['label' => 'Ativo', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => AiProvider::class, 'is_new' => true]);
    }
}
