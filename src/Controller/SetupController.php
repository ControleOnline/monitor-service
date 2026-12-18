<?php

namespace App\Controller;

use App\OpenApi\ApiDoc;
use App\Setup\AdminInstaller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Web setup for hosting without SSH, with no token:
 * - while there is no super-admin (first install), it is open: runs pending migrations and creates the first one;
 * - after that, only a logged-in super-admin can use it, to run the migrations of new deploys.
 */
final class SetupController extends AbstractController
{
    #[Route('/setup', name: 'setup', methods: ['GET', 'POST'])]
    #[ApiDoc(
        summary: 'Instalação e migrations (HTML)',
        description: "Página de instalação para hospedagem sem SSH. Não é API JSON.\n\n"
            . "- Sem super-admin (primeira instalação): aberta; o POST roda as migrations pendentes e cria o primeiro super-admin.\n"
            . "- Com super-admin: só um super-admin logado usa (para rodar as migrations de novos deploys); os demais vão para `/login`.",
        tag: 'Navegador',
        requestBody: [
            'contentType' => 'application/x-www-form-urlencoded',
            'schema' => [
                'type' => 'object',
                'required' => ['_csrf_token'],
                'properties' => [
                    '_csrf_token' => ['type' => 'string'],
                    'email' => ['type' => 'string', 'format' => 'email', 'description' => 'Só na primeira instalação.'],
                    'name' => ['type' => 'string'],
                    'password' => ['type' => 'string', 'format' => 'password'],
                ],
            ],
        ],
        responses: [
            200 => ['description' => 'Página de instalação (com o resultado das migrations após o POST).', 'contentType' => 'text/html', 'schema' => ['type' => 'string']],
            302 => ['description' => 'Já instalado e o usuário não é super-admin logado → `/login`.'],
            400 => ['description' => 'Token CSRF inválido ou sessão expirada.', 'contentType' => 'text/html', 'schema' => ['type' => 'string']],
            422 => ['description' => 'Dados do super-admin inválidos (e-mail, nome ou senha).', 'contentType' => 'text/html', 'schema' => ['type' => 'string']],
        ],
    )]
    public function __invoke(Request $request, AdminInstaller $installer): Response
    {
        $hasSuperAdmin = $this->hasSuperAdmin($installer);
        if ($hasSuperAdmin && !$this->isGranted('ROLE_SUPER_ADMIN')) {
            return $this->redirectToRoute('login');
        }

        $messages = [];
        $errors = [];
        $status = 200;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('setup', (string) $request->request->get('_csrf_token'))) {
                $errors[] = 'Sessão expirada. Recarregue a página e tente de novo.';
                $status = 400;
            } else {
                $count = $installer->migrate();
                $messages[] = sprintf('Migrations executadas: %d.', $count);

                if (!$installer->hasSuperAdmin() && '' !== (string) $request->request->get('email')) {
                    $errors = $installer->createSuperAdmin(
                        (string) $request->request->get('email'),
                        (string) $request->request->get('name'),
                        (string) $request->request->get('password'),
                    );
                    if (!$errors) {
                        $messages[] = 'Super-admin criado. Entre pelo login.';
                    } else {
                        $status = 422;
                    }
                }
                $hasSuperAdmin = $this->hasSuperAdmin($installer);
            }
        }

        return $this->render('setup/index.html.twig', [
            'messages' => $messages,
            'errors' => $errors,
            'has_super_admin' => $hasSuperAdmin,
        ], new Response(status: $status));
    }

    private function hasSuperAdmin(AdminInstaller $installer): bool
    {
        try {
            return $installer->hasSuperAdmin();
        } catch (\Throwable) {
            // Tables do not exist yet: the form runs the migrations first.
            return false;
        }
    }
}
