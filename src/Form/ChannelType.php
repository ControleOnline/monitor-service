<?php

namespace App\Form;

use App\Entity\Channel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Alert channel of a company. Tokens are write-only (not mapped): blank keeps the stored ones. */
final class ChannelType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $keep = $options['is_new'] ? ' Guardado cifrado; nunca é exibido.' : ' Deixe em branco para manter o atual (nunca é exibido).';
        $builder
            ->add('code', TextType::class, ['label' => 'Identificador', 'disabled' => !$options['is_new']])
            ->add('type', ChoiceType::class, ['label' => 'Tipo', 'choices' => ['WhatsApp' => 'whatsapp', 'E-mail' => 'email', 'Telegram' => 'telegram'], 'disabled' => !$options['is_new']])
            ->add('name', TextType::class, ['label' => 'Nome', 'required' => false])
            ->add('recipients', TextareaType::class, ['label' => 'Destinatários (um por linha)', 'help' => 'E-mail; WhatsApp com DDI e DDD (5511999999999); Telegram: chat id ou @canal.'])
            ->add('enabled', CheckboxType::class, ['label' => 'Ativo', 'required' => false])
            ->add('botToken', PasswordType::class, ['label' => 'Telegram: token do bot', 'mapped' => false, 'required' => false, 'help' => 'Só Telegram.' . $keep])
            ->add('provider', ChoiceType::class, ['label' => 'WhatsApp: provedor', 'choices' => ['api-whatsapp (não oficial)' => 'unofficial', 'Cloud API oficial' => 'official']])
            ->add('serverUrl', TextType::class, ['label' => 'WhatsApp: URL do servidor', 'required' => false, 'help' => 'Provedor não oficial (api-whatsapp).'])
            ->add('originNumber', TextType::class, ['label' => 'WhatsApp: número de origem', 'required' => false])
            ->add('phoneNumberId', TextType::class, ['label' => 'WhatsApp: phone_number_id', 'required' => false, 'help' => 'Só Cloud API oficial.'])
            ->add('apiKey', PasswordType::class, ['label' => 'WhatsApp: chave da API', 'mapped' => false, 'required' => false, 'help' => trim($keep)]);

        $builder->get('recipients')->addModelTransformer(new CallbackTransformer(
            static fn (?array $list) => implode("\n", $list ?? []),
            static fn (?string $text) => array_values(array_filter(array_map('trim', preg_split('/[\r\n,;]+/', (string) $text)))),
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Channel::class, 'is_new' => true]);
    }
}
