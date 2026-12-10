<?php

namespace App\Form;

use App\Entity\ClientDatabase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class ClientDatabaseType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('host', TextType::class, ['label' => 'Host MySQL'])
            ->add('port', IntegerType::class, ['label' => 'Porta'])
            ->add('dbName', TextType::class, ['label' => 'Banco'])
            ->add('username', TextType::class, ['label' => 'Usuário', 'help' => 'Recomendado: usuário só leitura (GRANT SELECT). O monitor só faz SELECT em tenancies e servers.'])
            ->add('plainPassword', PasswordType::class, [
                'label' => 'Senha',
                'mapped' => false,
                'required' => $options['is_new'],
                'help' => $options['is_new'] ? 'Guardada cifrada; nunca é exibida.' : 'Deixe em branco para manter a atual (nunca é exibida).',
                'constraints' => $options['is_new'] ? [new Assert\NotBlank()] : [],
            ])
            ->add('urlTemplate', TextType::class, ['label' => 'URL de check', 'help' => '{app_host} vira o domínio de cada tenancy. Ex.: https://{app_host}/ ou https://{app_host}/health'])
            ->add('refreshMinutes', IntegerType::class, [
                'label' => 'Atualizar a lista a cada (minutos)',
                'required' => false,
                'help' => 'Intervalo em que o monitor volta a este banco para atualizar o que monitorar. Em branco: padrão global (cerca de 1 hora). As checagens seguem na frequência de cada serviço.',
            ])
            ->add('onlyInstalled', CheckboxType::class, ['label' => 'Só tenancies instaladas (installation_status = installed)', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ClientDatabase::class, 'is_new' => true]);
    }
}
