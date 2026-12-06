<?php

namespace App\Controller;

use App\Setup\AdminInstaller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One-time web setup for hosting without SSH: runs pending migrations and, while there is no super-admin,
 * creates the first one. Disabled (404) when MONITOR_SETUP_TOKEN is empty. Also usable after deploys to run
 * new migrations.
 */
final class SetupController extends AbstractController
{
    public function __construct(
        #[Autowire(env: 'MONITOR_SETUP_TOKEN')]
        private readonly string $setupToken,
    ) {
    }

    #[Route('/setup', name: 'setup', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, AdminInstaller $installer): Response
    {
        if ('' === $this->setupToken) {
            throw $this->createNotFoundException();
        }

        $messages = [];
        $errors = [];
        $status = 200;
        if ($request->isMethod('POST')) {
            if (!hash_equals($this->setupToken, (string) $request->request->get('setup_token'))) {
                $errors[] = 'Token de setup inválido.';
                $status = 403;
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
                        $messages[] = 'Super-admin criado. Remova MONITOR_SETUP_TOKEN do .env.local.';
                    } else {
                        $status = 422;
                    }
                }
            }
        }

        $hasSuperAdmin = false;
        try {
            $hasSuperAdmin = $installer->hasSuperAdmin();
        } catch (\Throwable) {
            // Tables do not exist yet: the form runs the migrations first.
        }

        return $this->render('setup/index.html.twig', [
            'messages' => $messages,
            'errors' => $errors,
            'has_super_admin' => $hasSuperAdmin,
        ], new Response(status: $status));
    }
}
