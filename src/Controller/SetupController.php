<?php

namespace App\Controller;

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
