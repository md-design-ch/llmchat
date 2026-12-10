<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Project presentation (WPHH Registration slide deck), shown to signed-in Study Chat users.
 * It lives under /chat, so the chat's own login and access control protect it.
 * The deck's CSS/JS sit in presentation_assets/ (nginx sends all of /chat to PHP) and are
 * served by asset() below from a fixed list.
 */
final class PresentationController extends AbstractController
{
    private const ASSETS = [
        'app.js' => 'text/javascript',
        'presentation_controller.js' => 'text/javascript',
        'stimulus.js' => 'text/javascript',
        'presentation.css' => 'text/css',
        'wphh_event.jpg' => 'image/jpeg',
        'shot_board.jpg' => 'image/jpeg',
        'shot_ride_edit.jpg' => 'image/jpeg',
        'shot_m_board.jpg' => 'image/jpeg',
        'shot_m_ride.jpg' => 'image/jpeg',
        'shot_m_guest.jpg' => 'image/jpeg',
        'shot_m_walkie.jpg' => 'image/jpeg',
    ];

    /** The deck exists in German only; the old German URL keeps working. */
    #[Route('/chat/praesentation', name: 'app_presentation_de', methods: ['GET'])]
    public function german(): Response
    {
        return $this->redirectToRoute('app_presentation');
    }

    #[Route('/chat/presentation', name: 'app_presentation', defaults: ['_locale' => 'de'], methods: ['GET'])]
    public function index(Request $request): Response
    {
        $response = $this->render('presentation/index.html.twig', [
            'presenter' => 'presenter' === $request->query->get('view'),
        ]);

        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }

    #[Route('/chat/presentation/assets/{file}', name: 'app_presentation_asset', requirements: ['file' => '[a-z_]+\.(js|css|jpg)'], methods: ['GET'])]
    public function asset(string $file): Response
    {
        if (!isset(self::ASSETS[$file])) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($this->getParameter('kernel.project_dir').'/presentation_assets/'.$file);
        $type = self::ASSETS[$file];
        $response->headers->set('Content-Type', str_starts_with($type, 'text/') ? $type.'; charset=utf-8' : $type);
        $response->setPrivate();
        $response->setMaxAge(3600);
        $response->setAutoEtag();

        return $response;
    }
}
