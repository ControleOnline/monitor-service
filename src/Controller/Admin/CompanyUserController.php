<?php

namespace App\Controller\Admin;

use App\Entity\Company;
use App\Entity\User;
use App\Form\UserType;
use App\Repository\UserRepository;
use App\Security\Voter\CompanyVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Users of one company (company-admins and plain users). Reached by the company-admin of that company and by
 * super-admins. Super-admins are never created here; editing goes through UserController (UserVoter).
 */
#[Route('/admin/company/{id}/users', requirements: ['id' => '\d+'])]
#[IsGranted(CompanyVoter::MANAGE, subject: 'company')]
final class CompanyUserController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    #[Route('', name: 'admin_client_users', methods: ['GET'])]
    public function index(Company $company, UserRepository $users): Response
    {
        return $this->render('admin/company/users.html.twig', [
            'company' => $company,
            'users' => $users->findBy(['company' => $company], ['name' => 'ASC']),
        ]);
    }

    #[Route('/new', name: 'admin_client_user_new', methods: ['GET', 'POST'])]
    public function new(Request $request, Company $company): Response
    {
        $user = (new User())->setCompany($company)->setRole(User::ROLE_USER);
        // "super" = false: no company field and no super-admin role in the choices.
        $form = $this->createForm(UserType::class, $user, ['super' => false, 'is_new' => true])->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $user->setCompany($company); // never trust the request
            $user->setPassword($this->hasher->hashPassword($user, (string) $form->get('plainPassword')->getData()));
            $this->em->persist($user);
            $this->em->flush();
            $this->addFlash('success', sprintf('Usuário "%s" criado.', $user->getEmail()));

            return $this->redirectToRoute('admin_client_users', ['id' => $company->getId()]);
        }

        return $this->render('admin/company/user_form.html.twig', ['form' => $form, 'company' => $company], new Response(status: $form->isSubmitted() ? 422 : 200));
    }
}
