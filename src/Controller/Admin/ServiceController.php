<?php

namespace App\Controller\Admin;

use App\ClientDatabase\ClientServerCatalog;
use App\Entity\Company;
use App\Monitor\StateStore;
use App\Security\Voter\CompanyVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Service details (status, last check, response time, history, metrics), filtered by company.
 * A second tab lists the client database services that are not monitored (tenancies.monitored = 0).
 */
#[Route('/admin/company/{id}/services', requirements: ['id' => '\d+'])]
#[IsGranted(CompanyVoter::VIEW, subject: 'company')]
final class ServiceController extends AbstractController
{
    public function __construct(private readonly StateStore $states, private readonly ClientServerCatalog $servers)
    {
    }

    #[Route('', name: 'admin_service_index', methods: ['GET'])]
    public function index(Company $company, Request $request): Response
    {
        try {
            $unmonitored = $this->servers->unmonitored($company->getSlug());
        } catch (\Throwable) {
            $unmonitored = []; // the monitor database is down: the checked services are still listed
        }
        // A service that just stopped being monitored keeps no status here, even before its state is pruned.
        $services = array_diff_key($this->states->forClient($company->getSlug()), array_column($unmonitored, null, 'id'));
        uasort($services, static fn (array $a, array $b) => [StateStore::DOWN !== $a['status'], $a['target']['name'] ?? ''] <=> [StateStore::DOWN !== $b['status'], $b['target']['name'] ?? '']);

        return $this->render('admin/service/index.html.twig', [
            'company' => $company,
            'services' => $services,
            'unmonitored' => $unmonitored,
            'tab' => 'unmonitored' === $request->query->get('tab') ? 'unmonitored' : 'monitored',
        ]);
    }

    #[Route('/{serviceId}', name: 'admin_service_show', requirements: ['serviceId' => '[a-z0-9-]+'], methods: ['GET'])]
    public function show(Company $company, string $serviceId): Response
    {
        $service = $this->states->forClient($company->getSlug())[$serviceId] ?? throw $this->createNotFoundException();

        return $this->render('admin/service/show.html.twig', ['company' => $company, 'id' => $serviceId, 'service' => $service]);
    }
}
