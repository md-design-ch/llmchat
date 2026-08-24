<?php
namespace App\Controller;

use App\Entity\Conversation;
use App\Entity\Message;
use App\Entity\User;
use App\Service\LlamaClient;
use App\Service\RagClient;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

class ChatController extends AbstractController
{
    #[Route('/chat', name: 'chat_index', methods: ['GET'])]
    #[Route('/chat/c/{id}', name: 'chat_show', methods: ['GET'])]
    public function index(EntityManagerInterface $em, ?Conversation $conversation = null): Response
    {
        /** @var User $user */ $user = $this->getUser();
        if ($conversation && $conversation->getOwner() !== $user) throw $this->createNotFoundException();
        $conversations = $em->getRepository(Conversation::class)->findBy(['owner' => $user], ['updatedAt' => 'DESC']);
        return $this->render('chat/index.html.twig', ['conversation' => $conversation, 'conversations' => $conversations]);
    }

    #[Route('/chat/conversations', name: 'chat_create', methods: ['POST'])]
    public function create(Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('new-chat', (string) $request->request->get('_token'))) throw $this->createAccessDeniedException();
        /** @var User $user */ $user = $this->getUser(); $conversation = new Conversation($user);
        $em->persist($conversation); $em->flush(); return $this->redirectToRoute('chat_show', ['id' => $conversation->getId()]);
    }

    #[Route('/chat/c/{id}/messages', name: 'chat_message', methods: ['POST'])]
    public function message(Conversation $conversation, Request $request, EntityManagerInterface $em, RagClient $rag, LlamaClient $llama): Response
    {
        /** @var User $user */ $user = $this->getUser();
        if ($conversation->getOwner() !== $user) throw $this->createNotFoundException();
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !$this->isCsrfTokenValid('chat-message', (string) ($payload['_token'] ?? ''))) return new JsonResponse(['error' => 'Invalid request token'], 403);
        $prompt = trim((string) ($payload['message'] ?? ''));
        if ($prompt === '' || mb_strlen($prompt) > 12000) return new JsonResponse(['error' => 'Message must contain 1–12,000 characters.'], 422);
        $sources = $rag->search($prompt, (int) $user->getId());
        $userMessage = new Message($conversation, 'user', $prompt);
        if ($conversation->getMessages()->isEmpty()) $conversation->setTitle($prompt);
        $conversation->touch(); $em->persist($userMessage); $em->flush();
        $history = [];
        foreach (array_slice($conversation->getMessages()->toArray(), -20) as $message) $history[] = ['role' => $message->getRole(), 'content' => $message->getContent()];
        return new StreamedResponse(function () use ($llama, $history, $sources, $conversation, $em): void {
            $answer = '';
            try {
                foreach ($llama->stream($history, $sources) as $text) { $answer .= $text; echo $text; if (ob_get_level()) ob_flush(); flush(); }
                if ($answer !== '') { $em->persist(new Message($conversation, 'assistant', $answer, $sources)); $conversation->touch(); $em->flush(); }
            } catch (\Throwable $e) { echo "\n\n[Model connection failed: ".$e->getMessage().']'; }
        }, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-cache, no-transform', 'X-Accel-Buffering' => 'no']);
    }
}
