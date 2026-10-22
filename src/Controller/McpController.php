<?php
namespace App\Controller;

use App\Entity\Document;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class McpController extends AbstractController
{
    public function __construct(
        #[Autowire('%env(default::MCP_SHARED_SECRET)%')] private readonly ?string $secret,
        #[Autowire('%env(default::MCP_PUBLIC_URL)%')] private readonly ?string $publicUrl,
    ) {}

    #[Route('/chat/mcp/authorize', name: 'mcp_authorize', methods: ['GET', 'POST'])]
    public function authorize(Request $request): Response
    {
        if (!$this->secret || strlen($this->secret) < 32 || !$this->publicUrl) {
            throw $this->createNotFoundException('Book agent access is not configured.');
        }
        $ticket = (string) $request->query->get('ticket', '');
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', $parts[0], $this->secret), $parts[1])) {
            throw $this->createAccessDeniedException('Invalid authorization request.');
        }
        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $payload = $decoded === false ? null : json_decode($decoded, true);
        if (!is_array($payload) || ($payload['purpose'] ?? null) !== 'consent'
            || !is_int($payload['exp'] ?? null) || $payload['exp'] <= time() || $payload['exp'] > time() + 600
            || !is_string($payload['request_id'] ?? null) || !is_string($payload['redirect_uri'] ?? null)) {
            throw $this->createAccessDeniedException('Authorization request expired. Connect the agent again.');
        }
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('mcp-consent-'.$payload['request_id'], (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            /** @var User $user */
            $user = $this->getUser();
            $approval = ['purpose' => 'approval', 'request_id' => $payload['request_id'],
                'user_id' => $user->getId(), 'approved' => $request->request->get('decision') === 'approve',
                'exp' => time() + 60];
            $body = rtrim(strtr(base64_encode(json_encode($approval, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
            $signed = $body.'.'.hash_hmac('sha256', $body, $this->secret);
            $response = $this->redirect(rtrim($this->publicUrl, '/').'/approve?'.http_build_query(['ticket' => $signed]), 303);
        } else {
            $response = $this->render('mcp/authorize.html.twig', ['consent' => $payload]);
        }
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        return $response;
    }

    #[Route('/chat/books/{id}/pages/{page}', name: 'book_source_page', requirements: ['id' => '\d+', 'page' => '[1-9]\d{0,5}'], methods: ['GET'])]
    public function page(Document $document, int $page, Connection $db): Response
    {
        if ($document->getOwner()->getId() !== $this->getUser()->getId()) {
            throw $this->createNotFoundException();
        }
        $chunks = $db->fetchAllAssociative(
            'SELECT kind, content FROM document_chunk WHERE document_id = ? AND user_id = ? AND page = ? ORDER BY id',
            [$document->getId(), $this->getUser()->getId(), $page],
        );
        if ($chunks === []) {
            throw $this->createNotFoundException('No extracted content for this PDF page.');
        }
        $response = $this->render('mcp/source.html.twig', ['document' => $document, 'page' => $page, 'chunks' => $chunks]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
