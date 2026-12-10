<?php

namespace App\Controller\Admin;

use App\Entity\PaperclipSettings;
use App\Paperclip\IncidentReporter;
use App\Paperclip\PaperclipClient;
use App\Paperclip\PaperclipException;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Monitor-wide settings (super admin): connection to Paperclip. The company and the responsible agent are
 * chosen by name from lists read live from the Paperclip API; the credential is stored encrypted and never
 * shown back.
 */
#[Route('/admin/settings')]
#[IsGranted('ROLE_SUPER_ADMIN')]
final class SettingsController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SecretBox $box,
        private readonly PaperclipClient $paperclip,
        private readonly IncidentReporter $incidents,
    ) {
    }

    #[Route('', name: 'admin_settings', methods: ['GET'])]
    public function index(): Response
    {
        $settings = $this->settings();
        [$companies, $agents, $error] = $this->lists($settings);

        return $this->render('admin/settings/paperclip.html.twig', [
            'settings' => $settings,
            'companies' => $companies,
            'agents' => $agents,
            'list_error' => $error,
            'incidents' => $this->incidents->incidents(),
            'box_ready' => $this->box->isConfigured(),
        ]);
    }

    #[Route('', name: 'admin_settings_save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $this->checkCsrf($request, 'paperclip-settings');
        $settings = $this->settings();
        $previousUrl = $settings->getBaseUrl();

        $url = trim((string) $request->request->get('base_url'));
        if (!preg_match('~^https?://[^\s/?#]+(:\d+)?(/[^\s?#]*)?$~i', $url)) {
            $this->addFlash('error', 'Informe a URL base do Paperclip, por exemplo ' . PaperclipSettings::DEFAULT_BASE_URL . '.');

            return $this->redirectToRoute('admin_settings');
        }
        $settings->setBaseUrl($url);

        $key = trim((string) $request->request->get('api_key'));
        $keyChanged = '' !== $key;
        if ($keyChanged) {
            if (!$this->box->isConfigured()) {
                $this->addFlash('error', 'MONITOR_SECRET_KEY não configurada no servidor: não é possível guardar a credencial.');

                return $this->redirectToRoute('admin_settings');
            }
            $settings->setApiKeyEncrypted($this->box->encrypt($key));
        }
        if ($keyChanged || $previousUrl !== $settings->getBaseUrl()) {
            $settings->recordTest(false, 'Conexão ainda não testada com os dados novos.');
        }

        // Company and agent: only ids present in the lists read from Paperclip are accepted (names come from there).
        $companyId = (string) $request->request->get('company_id');
        $agentId = (string) $request->request->get('agent_id');
        [$companies, , $error] = $this->lists($settings, false);
        if (null === $error) {
            if ('' === $companyId || isset($companies[$companyId])) {
                if ($companyId !== $settings->getCompanyId()) {
                    $settings->setAgent(null, null); // agents belong to a company
                }
                $settings->setCompany($companyId ?: null, $companies[$companyId] ?? null);
            }
            if (null !== $settings->getCompanyId() && $companyId === $settings->getCompanyId()) {
                try {
                    $agents = $this->paperclip->agents($settings->getBaseUrl(), $this->key($settings), $settings->getCompanyId());
                    if ('' === $agentId || isset($agents[$agentId])) {
                        $settings->setAgent($agentId ?: null, $agents[$agentId] ?? null);
                    }
                } catch (PaperclipException $e) {
                    $error = $e->getMessage();
                }
            }
        }

        $settings->setEnabled($request->request->getBoolean('enabled'));
        $this->em->persist($settings);
        $this->em->flush();

        if (null !== $error && $settings->hasApiKey()) {
            $this->addFlash('error', 'Configuração salva, mas não foi possível ler empresas/agentes: ' . $error);
        } elseif ($settings->isEnabled() && !$settings->isReady()) {
            $this->addFlash('error', 'Configuração salva. Para abrir issues, escolha a empresa e o agente responsável.');
        } else {
            $this->addFlash('success', 'Configuração salva.');
        }

        return $this->redirectToRoute('admin_settings');
    }

    #[Route('/test', name: 'admin_settings_test', methods: ['POST'])]
    public function test(Request $request): Response
    {
        $this->checkCsrf($request, 'paperclip-test');
        $settings = $this->settings();
        if (!$settings->hasApiKey()) {
            $this->addFlash('error', 'Salve a credencial de API antes de testar.');

            return $this->redirectToRoute('admin_settings');
        }

        try {
            $companies = $this->paperclip->companies($settings->getBaseUrl(), $this->key($settings));
            $message = sprintf('Conexão OK: %d empresa(s) visível(is).', count($companies));
            if (null !== $settings->getCompanyId()) {
                $agents = $this->paperclip->agents($settings->getBaseUrl(), $this->key($settings), $settings->getCompanyId());
                $message .= sprintf(' %d agente(s) em %s.', count($agents), $settings->getCompanyName());
                if (null !== $settings->getAgentId() && !isset($agents[$settings->getAgentId()])) {
                    throw new PaperclipException('O agente escolhido não está mais ativo nesta empresa.');
                }
            }
            $settings->recordTest(true, null);
            $this->addFlash('success', $message);
        } catch (PaperclipException $e) {
            $settings->recordTest(false, $e->getMessage());
            $this->addFlash('error', $e->getMessage());
        }
        $this->em->flush();

        return $this->redirectToRoute('admin_settings');
    }

    /** @return array{0: array<string, string>, 1: array<string, string>, 2: ?string} companies, agents, error */
    private function lists(PaperclipSettings $settings, bool $withAgents = true): array
    {
        if (!$settings->hasApiKey() || !$this->box->isConfigured()) {
            return [[], [], null];
        }
        try {
            $companies = $this->paperclip->companies($settings->getBaseUrl(), $this->key($settings));
            $agents = $withAgents && null !== $settings->getCompanyId()
                ? $this->paperclip->agents($settings->getBaseUrl(), $this->key($settings), $settings->getCompanyId())
                : [];

            return [$companies, $agents, null];
        } catch (PaperclipException $e) {
            return [[], [], $e->getMessage()];
        }
    }

    private function key(PaperclipSettings $settings): string
    {
        return $this->box->reveal((string) $settings->getApiKeyEncrypted());
    }

    private function settings(): PaperclipSettings
    {
        return $this->em->getRepository(PaperclipSettings::class)->findOneBy([]) ?? new PaperclipSettings();
    }

    private function checkCsrf(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
    }
}
