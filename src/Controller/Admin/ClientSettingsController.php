<?php

namespace App\Controller\Admin;

use App\Client\ClientCatalog;
use App\Entity\AiProvider;
use App\Entity\AlertPolicy;
use App\Entity\Channel;
use App\Entity\Company;
use App\Entity\CompanyItem;
use App\Entity\Monitor;
use App\Form\AiProviderType;
use App\Form\AlertPolicyType;
use App\Form\ChannelType;
use App\Form\MonitorType;
use App\Monitor\RegistrationStore;
use App\Security\SecretBox;
use App\Security\Voter\CompanyVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Company-admins manage the configuration of their company, stored in the database: alert policy, monitors,
 * AIs, alert channels and the registration token of the healthcheck agents. Every change drops the cached
 * catalog (ClientCatalog), so the next /monitor/run reads it again.
 */
#[Route('/admin/company/{id}', requirements: ['id' => '\d+'])]
#[IsGranted(CompanyVoter::MANAGE, subject: 'company')]
final class ClientSettingsController extends AbstractController
{
    /** Per section: entity, form, write-only secret fields (form field => setter) and label. */
    private const SECTIONS = [
        'monitors' => ['entity' => Monitor::class, 'form' => MonitorType::class, 'secrets' => [], 'label' => 'Monitor'],
        'ais' => ['entity' => AiProvider::class, 'form' => AiProviderType::class, 'secrets' => ['secret' => 'setSecretEncrypted'], 'label' => 'IA'],
        'channels' => ['entity' => Channel::class, 'form' => ChannelType::class, 'secrets' => ['botToken' => 'setBotTokenEncrypted', 'apiKey' => 'setApiKeyEncrypted'], 'label' => 'Canal'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SecretBox $box,
        private readonly RegistrationStore $registrations,
        private readonly ClientCatalog $catalog,
    ) {
    }

    #[Route('/settings', name: 'admin_client_settings', methods: ['GET', 'POST'])]
    public function index(Request $request, Company $company): Response
    {
        $policy = $this->em->getRepository(AlertPolicy::class)->findOneBy(['company' => $company]) ?? new AlertPolicy($company);
        $form = $this->createForm(AlertPolicyType::class, $policy)->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->em->persist($policy);
            $this->em->flush();
            $this->catalog->invalidate();
            $this->addFlash('success', 'Política de alertas salva.');

            return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
        }

        $items = [];
        foreach (self::SECTIONS as $section => $spec) {
            $items[$section] = $this->em->getRepository($spec['entity'])->findBy(['company' => $company], ['code' => 'ASC']);
        }

        return $this->render('admin/settings/index.html.twig', [
            'company' => $company,
            'policy_form' => $form,
            'monitors' => $items['monitors'],
            'ais' => $items['ais'],
            'channels' => $items['channels'],
            'encryption_ready' => $this->box->isConfigured(),
            'registrations' => $this->registrations->forClient($company->getSlug()),
            // Shown only once, right after it was generated.
            'new_token' => $request->getSession()->getFlashBag()->get('registration_token')[0] ?? null,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    /** Generates a new registration token for the agents; only its sha256 hash is stored. */
    #[Route('/registration-token', name: 'admin_client_registration_token', methods: ['POST'])]
    public function registrationToken(Request $request, Company $company): Response
    {
        if (!$this->isCsrfTokenValid('registration-token-' . $company->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $token = $company->regenerateRegistrationToken();
        $this->em->flush();
        $request->getSession()->getFlashBag()->add('registration_token', $token);

        return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
    }

    #[Route('/registrations/{serviceId}/delete', name: 'admin_client_registration_delete', requirements: ['serviceId' => 'sdk-[a-f0-9]{12}'], methods: ['POST'])]
    public function deleteRegistration(Request $request, Company $company, string $serviceId): Response
    {
        if (!$this->isCsrfTokenValid('delete-registration-' . $serviceId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $this->registrations->remove($company->getSlug(), $serviceId);
        $this->addFlash('success', 'Registro removido. Se o agente continuar ativo, ele se registra de novo.');

        return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
    }

    #[Route('/{section}/new', name: 'admin_client_item_new', requirements: ['section' => 'monitors|ais|channels'], methods: ['GET', 'POST'])]
    #[Route('/{section}/{itemId}/edit', name: 'admin_client_item_edit', requirements: ['section' => 'monitors|ais|channels', 'itemId' => '[a-z0-9-]+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, Company $company, string $section, ?string $itemId = null): Response
    {
        $spec = self::SECTIONS[$section];
        $isNew = null === $itemId;
        $item = $isNew ? new $spec['entity']($company) : $this->find($company, $section, $itemId);

        $form = $this->createForm($spec['form'], $item, ['is_new' => $isNew])->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->applySecrets($form, $item, $spec['secrets'])) {
            if ($isNew) {
                $this->em->persist($item);
            }
            $this->em->flush();
            $this->catalog->invalidate();
            $this->addFlash('success', sprintf('%s "%s" salvo.', $spec['label'], $item->getCode()));

            return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
        }
        if ($form->isSubmitted() && !$isNew) {
            // Do not keep invalid in-memory changes on a managed entity.
            $this->em->refresh($item);
        }

        return $this->render('admin/settings/item.html.twig', [
            'company' => $company,
            'form' => $form,
            'section' => $section,
            'label' => $spec['label'],
            'is_new' => $isNew,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{section}/{itemId}/delete', name: 'admin_client_item_delete', requirements: ['section' => 'monitors|ais|channels', 'itemId' => '[a-z0-9-]+'], methods: ['POST'])]
    public function delete(Request $request, Company $company, string $section, string $itemId): Response
    {
        if (!$this->isCsrfTokenValid('delete-' . $section . '-' . $itemId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $this->em->remove($this->find($company, $section, $itemId));
        $this->em->flush();
        $this->catalog->invalidate();
        $this->addFlash('success', 'Item removido.');

        return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
    }

    private function find(Company $company, string $section, string $code): CompanyItem
    {
        return $this->em->getRepository(self::SECTIONS[$section]['entity'])->findOneBy(['company' => $company, 'code' => $code])
            ?? throw $this->createNotFoundException();
    }

    /**
     * Encrypts the write-only secret fields that were filled (blank keeps the stored value), then runs the
     * rules that depend on them. Returns false and adds form errors when something is wrong.
     *
     * @param array<string, string> $secrets form field => setter
     */
    private function applySecrets(FormInterface $form, CompanyItem $item, array $secrets): bool
    {
        foreach ($secrets as $field => $setter) {
            $plain = (string) $form->get($field)->getData();
            if ('' === $plain) {
                continue;
            }
            if (!$this->box->isConfigured()) {
                $form->addError(new FormError('MONITOR_SECRET_KEY não configurada no servidor: não é possível guardar segredos.'));

                return false;
            }
            $item->{$setter}($this->box->encrypt($plain));
        }
        if ($item instanceof AiProvider && '' === $item->getSecretEncrypted()) {
            $form->get('secret')->addError(new FormError('Informe o segredo HMAC.'));

            return false;
        }
        if ($item instanceof Channel) {
            foreach ($item->problems() as $problem) {
                $form->addError(new FormError($problem));
            }

            return [] === $item->problems();
        }

        return true;
    }
}
