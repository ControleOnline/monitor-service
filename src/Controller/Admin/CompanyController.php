<?php

namespace App\Controller\Admin;

use App\Client\ClientCatalog;
use App\Entity\Company;
use App\Form\CompanyType;
use App\Repository\CompanyRepository;
use App\Security\Voter\CompanyVoter;
use App\Util\Pager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Companies are managed by super-admins only. */
#[Route('/admin/companies')]
#[IsGranted(CompanyVoter::ADMINISTER)]
final class CompanyController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClientCatalog $catalog,
    ) {
    }

    #[Route('', name: 'admin_company_index', methods: ['GET'])]
    public function index(Request $request, CompanyRepository $companies): Response
    {
        $q = trim((string) $request->query->get('q'));
        $qb = $companies->createQueryBuilder('c')->orderBy('c.name');
        if ('' !== $q) {
            $qb->andWhere('c.name LIKE :q OR c.slug LIKE :q')->setParameter('q', '%' . addcslashes($q, '%_') . '%');
        }

        return $this->render('admin/company/index.html.twig', [
            'pager' => Pager::paginate($qb, $request->query->getInt('page', 1)),
            'q' => $q,
        ]);
    }

    #[Route('/new', name: 'admin_company_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $company = new Company();
        $form = $this->createForm(CompanyType::class, $company)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // Every company gets its registration token on creation; the plain value is shown once.
            $token = $company->regenerateRegistrationToken();
            $this->em->persist($company);
            $this->em->flush();
            $this->catalog->invalidate();
            $this->addFlash('success', sprintf('Empresa "%s" criada.', $company->getName()));
            $request->getSession()->getFlashBag()->add('registration_token', $token);

            return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
        }

        return $this->render('admin/company/form.html.twig', ['form' => $form, 'company' => $company], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/edit', name: 'admin_company_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, Company $company): Response
    {
        // The slug is the client id the agents send and the key of the state files: fixed after creation.
        $form = $this->createForm(CompanyType::class, $company, ['slug_locked' => true])->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->em->flush();
            $this->catalog->invalidate();
            $this->addFlash('success', 'Empresa atualizada.');

            return $this->redirectToRoute('admin_company_index');
        }

        return $this->render('admin/company/form.html.twig', ['form' => $form, 'company' => $company], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/toggle', name: 'admin_company_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggle(Request $request, Company $company): Response
    {
        if (!$this->isCsrfTokenValid('toggle-company-' . $company->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $company->setActive(!$company->isActive());
        $this->em->flush();
        $this->catalog->invalidate();
        $this->addFlash('success', $company->isActive() ? 'Empresa reativada.' : 'Empresa desativada.');

        return $this->redirectToRoute('admin_company_index');
    }
}
