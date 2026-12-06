<?php

namespace App\Controller\Admin;

use App\ClientConfig\SecretBox;
use App\ClientDatabase\ClientServerCatalog;
use App\ClientDatabase\ServerReader;
use App\Entity\ClientDatabase;
use App\Entity\Company;
use App\Form\ClientDatabaseType;
use App\Security\Voter\CompanyVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** The company-admin registers the company database and sees the services found in it. */
#[Route('/admin/company/{id}/database', requirements: ['id' => '\d+'])]
#[IsGranted(CompanyVoter::MANAGE, subject: 'company')]
final class ClientDatabaseController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SecretBox $box,
        private readonly ClientServerCatalog $catalog,
        private readonly ServerReader $reader,
    ) {
    }

    #[Route('', name: 'admin_client_database', methods: ['GET', 'POST'])]
    public function edit(Request $request, Company $company): Response
    {
        $db = $this->find($company);
        $isNew = null === $db;
        $db ??= new ClientDatabase($company);

        $form = $this->createForm(ClientDatabaseType::class, $db, ['is_new' => $isNew])->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $plain = (string) $form->get('plainPassword')->getData();
            if ('' !== $plain) {
                if (!$this->box->isConfigured()) {
                    $this->addFlash('error', 'MONITOR_SECRET_KEY não configurada no servidor: não é possível guardar a senha.');

                    return $this->redirectToRoute('admin_client_database', ['id' => $company->getId()]);
                }
                $db->setPasswordEncrypted($this->box->encrypt($plain));
            }
            $this->em->persist($db);
            $this->em->flush();
            $this->catalog->invalidate($company->getSlug());
            $this->addFlash('success', 'Banco salvo. Use "Testar conexão" para ver os serviços encontrados.');

            return $this->redirectToRoute('admin_client_database', ['id' => $company->getId()]);
        }

        $services = [];
        $cachedAt = null;
        if (!$isNew) {
            $cachedAt = $this->catalog->storedAt($company->getSlug());
            $services = null === $cachedAt ? [] : $this->catalog->forCompany($db->toCacheArray());
        }

        return $this->render('admin/database/edit.html.twig', [
            'company' => $company,
            'database' => $isNew ? null : $db,
            'form' => $form,
            'services' => $services,
            'cached_at' => $cachedAt,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/test', name: 'admin_client_database_test', methods: ['POST'])]
    public function test(Request $request, Company $company): Response
    {
        if (!$this->isCsrfTokenValid('test-database-' . $company->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $db = $this->find($company) ?? throw $this->createNotFoundException();

        try {
            $services = $this->reader->read($db->toCacheArray());
            $db->recordTest(true, null);
            // Refresh the disk cache with what was just read.
            $this->catalog->invalidate($company->getSlug());
            $this->catalog->store($company->getSlug(), $services);
            $this->addFlash('success', sprintf('Conexão OK: %d serviço(s) encontrado(s).', count($services)));
        } catch (\Throwable $e) {
            $db->recordTest(false, ClientServerCatalog::describe($e));
            $this->addFlash('error', 'Falha no teste: ' . ClientServerCatalog::describe($e));
        }
        $this->em->flush();

        return $this->redirectToRoute('admin_client_database', ['id' => $company->getId()]);
    }

    private function find(Company $company): ?ClientDatabase
    {
        return $this->em->getRepository(ClientDatabase::class)->findOneBy(['company' => $company]);
    }
}
