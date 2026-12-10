<?php

namespace App\Controller;

use App\OpenApi\ApiDoc;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    #[Route('/login', name: 'login', methods: ['GET', 'POST'])]
    #[ApiDoc(
        summary: 'Login do painel (HTML)',
        description: "Formulário de login do painel. Não é API JSON: o POST é o form_login do Symfony "
            . "(`email`, `password`, `_csrf_token`) e responde com redirecionamento.\n\n"
            . "Quem abre `/admin` sem sessão é levado para cá e, depois do login, volta para a página pedida "
            . "(padrão: `/admin`). Limite: 5 tentativas por minuto por e-mail+IP.",
        tag: 'Navegador',
        requestBody: [
            'contentType' => 'application/x-www-form-urlencoded',
            'schema' => [
                'type' => 'object',
                'required' => ['email', 'password', '_csrf_token'],
                'properties' => [
                    'email' => ['type' => 'string', 'format' => 'email'],
                    'password' => ['type' => 'string', 'format' => 'password'],
                    '_csrf_token' => ['type' => 'string', 'description' => 'Token CSRF da página de login.'],
                ],
            ],
        ],
        responses: [
            200 => ['description' => 'Formulário de login (GET).', 'contentType' => 'text/html', 'schema' => ['type' => 'string']],
            302 => ['description' => 'POST: login aceito → página pedida antes (ou `/admin`); recusado, CSRF inválido ou bloqueado por excesso de tentativas → `/login` com a mensagem de erro. GET com sessão ativa → `/admin`.'],
        ],
    )]
    public function login(AuthenticationUtils $auth): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('admin_dashboard');
        }

        return $this->render('security/login.html.twig', [
            'last_username' => $auth->getLastUsername(),
            'error' => $auth->getLastAuthenticationError(),
        ]);
    }

    #[Route('/logout', name: 'logout', methods: ['GET', 'POST'])]
    public function logout(): never
    {
        throw new \LogicException('Handled by the firewall.');
    }
}
