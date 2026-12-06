<?php

namespace App\Controller\Admin;

use App\Entity\User;
use App\Form\UserType;
use App\Repository\UserRepository;
use App\Security\Voter\UserVoter;
use App\Util\Pager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Super-admins manage every user; company-admins only the users of their own company.
 */
#[Route('/admin/users')]
#[IsGranted('ROLE_COMPANY_ADMIN')]
final class UserController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    #[Route('', name: 'admin_user_index', methods: ['GET'])]
    public function index(Request $request, UserRepository $users): Response
    {
        $me = $this->me();
        $q = trim((string) $request->query->get('q'));
        $qb = $users->createQueryBuilder('u')->leftJoin('u.company', 'c')->addSelect('c')->orderBy('u.name');
        if (!$me->isSuperAdmin()) {
            $qb->andWhere('u.company = :company')->setParameter('company', $me->getCompany());
        }
        if ('' !== $q) {
            $qb->andWhere('u.name LIKE :q OR u.email LIKE :q OR c.name LIKE :q')->setParameter('q', '%' . addcslashes($q, '%_') . '%');
        }

        return $this->render('admin/user/index.html.twig', [
            'pager' => Pager::paginate($qb, $request->query->getInt('page', 1)),
            'q' => $q,
        ]);
    }

    #[Route('/new', name: 'admin_user_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $me = $this->me();
        $user = new User();
        if (!$me->isSuperAdmin()) {
            $user->setCompany($me->getCompany());
        }
        $form = $this->createForm(UserType::class, $user, ['super' => $me->isSuperAdmin(), 'is_new' => true])->handleRequest($request);
        if ($form->isSubmitted() && $this->validateAndSave($form, $user, true)) {
            $this->addFlash('success', sprintf('Usuário "%s" criado.', $user->getEmail()));

            return $this->redirectToRoute('admin_user_index');
        }

        return $this->render('admin/user/form.html.twig', ['form' => $form, 'user' => $user], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/edit', name: 'admin_user_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted(UserVoter::EDIT, subject: 'user')]
    public function edit(Request $request, User $user): Response
    {
        $form = $this->createForm(UserType::class, $user, ['super' => $this->me()->isSuperAdmin(), 'is_new' => false])->handleRequest($request);
        if ($form->isSubmitted() && $this->validateAndSave($form, $user, false)) {
            $this->addFlash('success', 'Usuário atualizado.');

            return $this->redirectToRoute('admin_user_index');
        }

        return $this->render('admin/user/form.html.twig', ['form' => $form, 'user' => $user], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/toggle', name: 'admin_user_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted(UserVoter::EDIT, subject: 'user')]
    public function toggle(Request $request, User $user): Response
    {
        if (!$this->isCsrfTokenValid('toggle-user-' . $user->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        if ($user->getId() === $this->me()->getId()) {
            $this->addFlash('error', 'Você não pode desativar o próprio usuário.');

            return $this->redirectToRoute('admin_user_index');
        }
        $user->setActive(!$user->isActive());
        $this->em->flush();
        $this->addFlash('success', $user->isActive() ? 'Usuário reativado.' : 'Usuário desativado.');

        return $this->redirectToRoute('admin_user_index');
    }

    private function validateAndSave(FormInterface $form, User $user, bool $isNew): bool
    {
        $me = $this->me();
        if (!$me->isSuperAdmin()) {
            // Never trust the request: company-admins stay inside their company and below super-admin.
            $user->setCompany($me->getCompany());
            if ($user->isSuperAdmin()) {
                $form->get('role')->addError(new FormError('Papel não permitido.'));
            }
        } elseif (!$user->isSuperAdmin() && null === $user->getCompany()) {
            $form->get('company')->addError(new FormError('Escolha a empresa do usuário.'));
        }
        if (null !== $user->getId() && $user->getId() === $me->getId()) {
            $original = $this->em->getUnitOfWork()->getOriginalEntityData($user);
            if (!$user->isActive() || $user->getRole() !== ($original['role'] ?? null)) {
                $form->addError(new FormError('Você não pode desativar nem mudar o papel do próprio usuário.'));
            }
        }
        if (!$form->isValid()) {
            if (null !== $user->getId()) {
                // Discard in-memory changes of a managed entity (it may be the logged-in user).
                $this->em->refresh($user);
            }

            return false;
        }

        $plain = (string) $form->get('plainPassword')->getData();
        if ('' !== $plain) {
            $user->setPassword($this->hasher->hashPassword($user, $plain));
        }
        if ($isNew) {
            $this->em->persist($user);
        }
        $this->em->flush();

        return true;
    }

    private function me(): User
    {
        $user = $this->getUser();
        \assert($user instanceof User);

        return $user;
    }
}
