<?php
namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class SecurityController extends AbstractController
{
    #[Route('/chat/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $auth): Response
    {
        if ($this->getUser()) return $this->redirectToRoute('chat_index');
        return $this->render('security/login.html.twig', ['last_username' => $auth->getLastUsername(), 'error' => $auth->getLastAuthenticationError()]);
    }
    #[Route('/chat/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): never { throw new \LogicException('Handled by the security firewall.'); }
}
