<?php

namespace App\Controller;

use App\OpenApi\SpecBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public API documentation, same pattern as api.controleonline.com (API Platform + Scalar):
 * "/" renders the Scalar API reference and "/docs.json" serves the OpenAPI spec generated from the code.
 * The admin panel lives in /admin.
 */
final class DocsController extends AbstractController
{
    #[Route('/', name: 'home', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('docs/index.html.twig');
    }

    #[Route('/docs.json', name: 'docs_json', methods: ['GET'])]
    public function spec(Request $request, SpecBuilder $builder): JsonResponse
    {
        $response = new JsonResponse($builder->build($request->getSchemeAndHttpHost() . $request->getBasePath()));
        $response->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response->headers->set('Cache-Control', 'no-cache');

        return $response;
    }
}
