<?php

namespace App\Controller\Admin;

use App\ClientConfig\ClientConfigStore;
use App\ClientConfig\InvalidClientConfig;
use App\ClientConfig\SecretBox;
use App\Entity\Company;
use App\Form\AiWebhookType;
use App\Form\ChannelType;
use App\Monitor\RegistrationStore;
use App\Security\Voter\CompanyVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Company-admins edit the AIs and alert channels of their company. Changes are saved to the client file
 * (config/clients/<slug>.yaml), which /monitor/run reads on the next execution.
 */
#[Route('/admin/company/{id}', requirements: ['id' => '\d+'])]
#[IsGranted(CompanyVoter::MANAGE, subject: 'company')]
final class ClientSettingsController extends AbstractController
{
    private const SECTIONS = [
        'ais' => ['form' => AiWebhookType::class, 'secrets' => ['secret'], 'label' => 'IA'],
        'channels' => ['form' => ChannelType::class, 'secrets' => ['bot_token', 'api_key'], 'label' => 'Canal'],
    ];

    public function __construct(
        private readonly ClientConfigStore $store,
        private readonly SecretBox $box,
        private readonly RegistrationStore $registrations,
    ) {
    }

    #[Route('/settings', name: 'admin_client_settings', methods: ['GET'])]
    public function index(Request $request, Company $company): Response
    {
        [$config, $error] = $this->config($company);

        return $this->render('admin/settings/index.html.twig', [
            'company' => $company,
            'config' => $config,
            'error' => $error,
            'file' => $company->getSlug() . '.yaml',
            'encryption_ready' => $this->box->isConfigured(),
            'registrations' => $this->registrations->forClient($company->getSlug()),
            // Shown only once, right after it was generated.
            'new_token' => $request->getSession()->getFlashBag()->get('registration_token')[0] ?? null,
        ]);
    }

    /** Generates a new SDK registration token; only its sha256 hash is kept in the client file. */
    #[Route('/registration-token', name: 'admin_client_registration_token', methods: ['POST'])]
    public function registrationToken(Request $request, Company $company): Response
    {
        if (!$this->isCsrfTokenValid('registration-token-' . $company->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        [$config, $error] = $this->config($company);
        if (null === $error) {
            $token = bin2hex(random_bytes(32));
            $config['registration']['token_hash'] = 'sha256:' . hash('sha256', $token);
            $this->store->save($company->getSlug(), $config);
            $request->getSession()->getFlashBag()->add('registration_token', $token);
        }

        return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
    }

    #[Route('/registrations/{serviceId}/delete', name: 'admin_client_registration_delete', requirements: ['serviceId' => 'sdk-[a-f0-9]{12}'], methods: ['POST'])]
    public function deleteRegistration(Request $request, Company $company, string $serviceId): Response
    {
        if (!$this->isCsrfTokenValid('delete-registration-' . $serviceId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        $this->registrations->remove($company->getSlug(), $serviceId);
        $this->addFlash('success', 'Registro removido. Se o SDK continuar ativo, ele se registra de novo.');

        return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
    }

    #[Route('/{section}/new', name: 'admin_client_item_new', requirements: ['section' => 'ais|channels'], methods: ['GET', 'POST'])]
    #[Route('/{section}/{itemId}/edit', name: 'admin_client_item_edit', requirements: ['section' => 'ais|channels', 'itemId' => '[a-z0-9-]+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, Company $company, string $section, ?string $itemId = null): Response
    {
        [$config, $error] = $this->config($company);
        if (null !== $error) {
            $this->addFlash('error', 'O arquivo do cliente está inválido; corrija-o antes de editar.');

            return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
        }
        $isNew = null === $itemId;
        $index = $isNew ? null : $this->find($config[$section], $itemId);
        $current = $isNew ? ['enabled' => true] : $config[$section][$index];

        $formData = $current;
        foreach (self::SECTIONS[$section]['secrets'] as $field) {
            $formData[$field] = null; // write-only: never sent back to the browser
        }
        $form = $this->createForm(self::SECTIONS[$section]['form'], $formData, ['is_new' => $isNew])->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $item = $this->merge($current, $form, self::SECTIONS[$section]['secrets']);
            if ($isNew && null !== $this->find($config[$section], $item['id'], false)) {
                $form->get('id')->addError(new FormError('Já existe um item com esse identificador.'));
            } else {
                $isNew ? $config[$section][] = $item : $config[$section][$index] = $item;
                try {
                    $this->store->save($company->getSlug(), $config);
                    $this->addFlash('success', sprintf('%s "%s" salvo.', self::SECTIONS[$section]['label'], $item['id']));

                    return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
                } catch (InvalidClientConfig $e) {
                    $form->addError(new FormError($e->getMessage()));
                } catch (\RuntimeException $e) {
                    $form->addError(new FormError('Não foi possível cifrar ou gravar: ' . $e->getMessage()));
                }
            }
        }

        return $this->render('admin/settings/item.html.twig', [
            'company' => $company,
            'form' => $form,
            'section' => $section,
            'label' => self::SECTIONS[$section]['label'],
            'is_new' => $isNew,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{section}/{itemId}/delete', name: 'admin_client_item_delete', requirements: ['section' => 'ais|channels', 'itemId' => '[a-z0-9-]+'], methods: ['POST'])]
    public function delete(Request $request, Company $company, string $section, string $itemId): Response
    {
        if (!$this->isCsrfTokenValid('delete-' . $section . '-' . $itemId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        [$config, $error] = $this->config($company);
        if (null === $error) {
            array_splice($config[$section], $this->find($config[$section], $itemId), 1);
            $this->store->save($company->getSlug(), $config);
            $this->addFlash('success', 'Item removido.');
        }

        return $this->redirectToRoute('admin_client_settings', ['id' => $company->getId()]);
    }

    /** @return array{0: array<string, mixed>, 1: ?string} */
    private function config(Company $company): array
    {
        if (!$this->store->exists($company->getSlug())) {
            return [$this->store->blank($company->getSlug(), $company->getName()), null];
        }
        try {
            return [$this->store->load($company->getSlug()), null];
        } catch (InvalidClientConfig $e) {
            return [$this->store->blank($company->getSlug(), $company->getName()), $e->getMessage()];
        }
    }

    /** @param list<array{id: string}> $items */
    private function find(array $items, string $id, bool $required = true): ?int
    {
        foreach ($items as $i => $item) {
            if ($item['id'] === $id) {
                return $i;
            }
        }
        if ($required) {
            throw $this->createNotFoundException();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $current
     * @param list<string> $secretFields
     * @return array<string, mixed>
     */
    private function merge(array $current, FormInterface $form, array $secretFields): array
    {
        $item = $current;
        foreach ($form->all() as $name => $child) {
            if ($child->isDisabled()) {
                continue;
            }
            $value = $child->getData();
            if (in_array($name, $secretFields, true)) {
                if (null !== $value && '' !== $value) {
                    $item[$name] = $this->box->encrypt((string) $value);
                }
                continue;
            }
            $item[$name] = is_string($value) ? trim($value) : $value;
            if ('' === $item[$name]) {
                $item[$name] = null;
            }
        }
        $item['enabled'] = (bool) ($item['enabled'] ?? false);
        if (null === ($item['name'] ?? null)) {
            $item['name'] = '';
        }

        return array_filter($item, static fn ($v) => null !== $v);
    }
}
