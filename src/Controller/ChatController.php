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
        // Naming a book in the question wins over whatever the conversation was last about,
        // so "explain chapter 3 in Krcmar" switches books mid-conversation.
        $preferredDocumentId = null;
        foreach ($em->getRepository(\App\Entity\Document::class)->findBy(['owner' => $user, 'status' => 'ready']) as $document) {
            foreach ([$document->getDisplayName(), $document->getBookTitle()] as $alias) {
                if ($alias !== null && mb_strlen($alias) >= 3 && mb_stripos($prompt, $alias) !== false) {
                    $preferredDocumentId = (int) $document->getId();
                    break 2;
                }
            }
        }
        foreach ($preferredDocumentId !== null ? [] : array_reverse($conversation->getMessages()->toArray()) as $previousMessage) {
            foreach ($previousMessage->getSources() ?? [] as $source) {
                if (isset($source['document_id'])) {
                    $preferredDocumentId = (int) $source['document_id'];
                    break 2;
                }
            }
        }
        $userMessage = new Message($conversation, 'user', $prompt);
        if ($conversation->getMessages()->isEmpty()) $conversation->setTitle($prompt);
        $conversation->touch(); $em->persist($userMessage); $em->flush();
        $history = [];
        foreach (array_slice($conversation->getMessages()->toArray(), -20) as $message) $history[] = ['role' => $message->getRole(), 'content' => $message->getContent()];
        $userId = (int) $user->getId();
        $thinking = array_key_exists('thinking', $payload) ? (bool) $payload['thinking'] : null;

        // Retrieval runs inside the stream so the browser gets progress immediately; searching a
        // large book first would otherwise leave the chat blank for seconds with nothing to show.
        return new StreamedResponse(function () use ($rag, $llama, $history, $conversation, $em, $prompt, $userId, $preferredDocumentId, $thinking): void {
            $emit = static function (array $event): void {
                echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
                if (ob_get_level()) ob_flush();
                flush();
            };

            $emit(['type' => 'status', 'text' => 'Searching your library…']);
            $sources = $rag->search($prompt, $userId, 6, $preferredDocumentId);
            $emit(['type' => 'status', 'text' => $rag->describeSources($sources)]);
            $emit(['type' => 'status', 'text' => 'Reading the passages and drafting an answer…']);

            $answer = '';
            try {
                foreach ($llama->stream($history, $sources, $thinking) as $event) {
                    if ($event['type'] === 'delta') {
                        $answer .= $event['text'];
                    }
                    $emit($event);
                }
                if ($answer !== '') {
                    $em->persist(new Message($conversation, 'assistant', $answer, $sources));
                    $conversation->touch();
                    $em->flush();
                }
            } catch (\Throwable $e) {
                $emit(['type' => 'error', 'text' => 'Model connection failed: '.$e->getMessage()]);
            }

            $emit(['type' => 'done']);
        }, 200, ['Content-Type' => 'application/x-ndjson; charset=utf-8', 'Cache-Control' => 'no-cache, no-transform', 'X-Accel-Buffering' => 'no']);
    }
}
