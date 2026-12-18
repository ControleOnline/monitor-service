<?php

namespace App\Form;

use App\Entity\AlertPolicy;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class AlertPolicyType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('confirmFailures', IntegerType::class, ['label' => 'Falhas seguidas para considerar fora do ar (1 a 10)'])
            ->add('notifyRecovery', CheckboxType::class, ['label' => 'Avisar também quando normalizar', 'required' => false])
            ->add('minSecondsBetweenAlerts', IntegerType::class, ['label' => 'Intervalo mínimo entre alertas do mesmo serviço (segundos)']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => AlertPolicy::class]);
    }
}
