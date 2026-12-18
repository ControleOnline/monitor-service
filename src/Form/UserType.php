<?php

namespace App\Form;

use App\Entity\Company;
use App\Entity\User;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Options: "super" (true for super-admins: may pick any company and role) and "is_new" (password required).
 */
final class UserType extends AbstractType
{
    public const ROLE_LABELS = [
        'Usuário (consulta)' => User::ROLE_USER,
        'Admin da empresa' => User::ROLE_COMPANY_ADMIN,
        'Super-admin' => User::ROLE_SUPER_ADMIN,
    ];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $roles = self::ROLE_LABELS;
        if (!$options['super']) {
            unset($roles['Super-admin']);
        }

        $builder
            ->add('name', TextType::class, ['label' => 'Nome'])
            ->add('email', EmailType::class, ['label' => 'E-mail'])
            ->add('role', ChoiceType::class, ['label' => 'Papel', 'choices' => $roles]);

        if ($options['super']) {
            $builder->add('company', EntityType::class, [
                'label' => 'Empresa',
                'class' => Company::class,
                'required' => false,
                'placeholder' => '— sem empresa (só super-admin) —',
                'query_builder' => static fn (EntityRepository $r) => $r->createQueryBuilder('c')->orderBy('c.name'),
            ]);
        }

        $builder
            ->add('plainPassword', PasswordType::class, [
                'label' => $options['is_new'] ? 'Senha' : 'Nova senha (deixe em branco para manter)',
                'mapped' => false,
                'required' => $options['is_new'],
                'attr' => ['autocomplete' => 'new-password'],
                'constraints' => array_filter([
                    $options['is_new'] ? new Assert\NotBlank() : null,
                    new Assert\Length(min: 12, minMessage: 'A senha precisa de pelo menos {{ limit }} caracteres.'),
                ]),
            ])
            ->add('active', CheckboxType::class, ['label' => 'Ativo', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => User::class, 'super' => false, 'is_new' => true]);
        $resolver->setAllowedTypes('super', 'bool');
        $resolver->setAllowedTypes('is_new', 'bool');
    }
}
