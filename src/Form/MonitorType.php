<?php

namespace App\Form;

use App\Entity\Monitor;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Service checked by the monitor, registered by hand in the admin. */
final class MonitorType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('code', TextType::class, ['label' => 'Identificador', 'disabled' => !$options['is_new']])
            ->add('name', TextType::class, ['label' => 'Nome', 'required' => false])
            ->add('url', UrlType::class, ['label' => 'URL', 'default_protocol' => null])
            ->add('method', ChoiceType::class, ['label' => 'Método', 'choices' => array_combine(Monitor::METHODS, Monitor::METHODS)])
            ->add('timeout', IntegerType::class, ['label' => 'Timeout (segundos, 1 a 30)'])
            ->add('expectedStatus', TextType::class, ['label' => 'Status HTTP esperados', 'help' => 'Separados por vírgula. Ex.: 200, 301'])
            ->add('minInterval', IntegerType::class, ['label' => 'Intervalo mínimo entre checks (segundos, mínimo 30)'])
            ->add('source', ChoiceType::class, ['label' => 'Origem', 'choices' => ['Manual' => 'manual', 'Healthcheck SDK' => 'sdk', 'Banco do cliente' => 'database']])
            ->add('contract', CheckboxType::class, ['label' => 'Validar o contrato JSON do healthcheck', 'required' => false])
            ->add('enabled', CheckboxType::class, ['label' => 'Ativo', 'required' => false]);

        $builder->get('expectedStatus')->addModelTransformer(new CallbackTransformer(
            static fn (?array $list) => implode(', ', $list ?? []),
            static fn (?string $text) => array_values(array_map('intval', array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) $text)), 'is_numeric'))),
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Monitor::class, 'is_new' => true]);
    }
}
