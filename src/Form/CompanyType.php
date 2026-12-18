<?php

namespace App\Form;

use App\Entity\Company;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CompanyType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Nome'])
            ->add('slug', TextType::class, [
                'label' => 'Identificador',
                'help' => 'Id do cliente usado pelos agentes (HEALTHCHECK_CLIENT). Minúsculas, números e hífen; não muda depois.',
                'disabled' => $options['slug_locked'],
            ])
            ->add('active', CheckboxType::class, ['label' => 'Ativa', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Company::class, 'slug_locked' => false]);
    }
}
