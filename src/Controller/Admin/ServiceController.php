<?php

namespace App\Controller\Admin;

use App\Entity\Company;
use App\Monitor\StateStore;
use App\Security\Voter\CompanyVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Service details (status, last check, response time, history, metrics), filtered by company. */
#[Route('/admin/company/{id}/services', requirements: ['id' => '\d+'])]
#[IsGranted(CompanyVoter::VIEW, subject: 'company')]
final class ServiceController extends AbstractController
{
    public function __construct(private readonly StateStore $states)
    {
    }

    #[Route('', name: 'admin_service_index', methods: ['GET'])]
    public function index(Company $company): Response
    {
        $services = $this->states->forClient($company->getSlug());
        uasort($services, static fn (array $a, array $b) => [StateStore::DOWN !== $a['status'], $a['target']['name'] ?? ''] <=> [StateStore::DOWN !== $b['status'], $b['target']['name'] ?? '']);

        return $this->render('admin/service/index.html.twig', ['company' => $company, 'services' => $services]);
    }

    #[Route('/{serviceId}', name: 'admin_service_show', requirements: ['serviceId' => '[a-z0-9-]+'], methods: ['GET'])]
    public function show(Company $company, string $serviceId): Response
    {
        $service = $this->states->forClient($company->getSlug())[$serviceId] ?? throw $this->createNotFoundException();

        return $this->render('admin/service/show.html.twig', ['company' => $company, 'id' => $serviceId, 'service' => $service]);
    }
}
