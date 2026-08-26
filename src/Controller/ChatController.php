<?php
namespace App\Controller;

use App\Entity\Conversation;
use App\Entity\Generation;
use App\Entity\Message;
use App\Entity\User;
use App\Message\GenerateAnswer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

class ChatController extends AbstractController
{
    /** How long the reader waits on a generation nothing is writing to before calling it dead. */
    private const STALL_SECONDS = 900;
    private const QUIZ_WELCOME = 'Quiz time! What would you like to be quizzed about, which question types would you like—multiple choice, true/false, free response, single choice, or a mix—and how many questions?';
    private const QUIZ_ENDED = 'Quiz mode ended. What would you like to study next?';

    public function __construct(private readonly bool $enableThinking) {}

    #[Route('/chat', name: 'chat_index', methods: ['GET'])]
    #[Route('/chat/c/{id}', name: 'chat_show', methods: ['GET'])]
    public function index(EntityManagerInterface $em, ?Conversation $conversation = null): Response
    {
        /** @var User $user */ $user = $this->getUser();
        if ($conversation && $conversation->getOwner() !== $user) throw $this->createNotFoundException();
        $conversations = $em->getRepository(Conversation::class)->findBy(['owner' => $user], ['updatedAt' => 'DESC']);

        // An answer started on another device, or before this tab was closed, is still being
        // written by the worker; the page reattaches to it instead of showing nothing.
        $active = $conversation ? $em->getRepository(Generation::class)->findOneBy(
            ['conversation' => $conversation, 'status' => Generation::ACTIVE],
            ['id' => 'DESC'],
        ) : null;

        return $this->render('chat/index.html.twig', [
            'conversation' => $conversation,
            'conversations' => $conversations,
            'active_generation' => $active,
            'thinking_default' => $this->enableThinking,
        ]);
    }

    #[Route('/chat/conversations', name: 'chat_create', methods: ['POST'])]
    public function create(Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('new-chat', (string) $request->request->get('_token'))) throw $this->createAccessDeniedException();
        /** @var User $user */ $user = $this->getUser(); $conversation = new Conversation($user);
        $em->persist($conversation); $em->flush(); return $this->redirectToRoute('chat_show', ['id' => $conversation->getId()]);
    }

    #[Route('/chat/c/{id}/mode', name: 'chat_mode', methods: ['POST'])]
    public function mode(Conversation $conversation, Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */ $user = $this->getUser();
        if ($conversation->getOwner() !== $user) throw $this->createNotFoundException();

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !$this->isCsrfTokenValid('chat-message', (string) ($payload['_token'] ?? ''))) {
            return new JsonResponse(['error' => 'Invalid request token'], 403);
        }
        $mode = (string) ($payload['mode'] ?? '');
        if (!in_array($mode, Conversation::MODES, true)) {
            return new JsonResponse(['error' => 'Unknown conversation mode'], 422);
        }
        if ($em->getRepository(Generation::class)->findOneBy(['conversation' => $conversation, 'status' => Generation::ACTIVE])) {
            return new JsonResponse(['error' => 'Wait for the current answer or stop it before changing modes.'], 409);
        }

        if ($conversation->getMode() === $mode) {
            return new JsonResponse(['mode' => $mode, 'message' => null]);
        }

        $conversation->setMode($mode);
        $text = $mode === Conversation::MODE_QUIZ ? self::QUIZ_WELCOME : self::QUIZ_ENDED;
        $em->persist(new Message($conversation, 'assistant', $text));
        $conversation->touch();
        $em->flush();

        return new JsonResponse(['mode' => $mode, 'message' => $text]);
    }

    #[Route('/chat/c/{id}/messages', name: 'chat_message', methods: ['POST'])]
    public function message(Conversation $conversation, Request $request, EntityManagerInterface $em, MessageBusInterface $bus): Response
    {
        /** @var User $user */ $user = $this->getUser();
        if ($conversation->getOwner() !== $user) throw $this->createNotFoundException();
        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || !$this->isCsrfTokenValid('chat-message', (string) ($payload['_token'] ?? ''))) return new JsonResponse(['error' => 'Invalid request token'], 403);
        $prompt = trim((string) ($payload['message'] ?? ''));
        if ($prompt === '' || mb_strlen($prompt) > 12000) return new JsonResponse(['error' => 'Message must contain 1–12,000 characters.'], 422);
        $running = $em->getRepository(Generation::class)->findOneBy(['conversation' => $conversation, 'status' => Generation::ACTIVE]);
        if ($running) {
            // A worker killed mid-answer would otherwise lock this conversation out for good,
            // because nothing is left to move its row out of the running state.
            if ($running->getUpdatedAt() > new \DateTimeImmutable('-'.self::STALL_SECONDS.' seconds')) {
                return new JsonResponse(['error' => 'This conversation is still answering. Stop it before sending again.'], 409);
            }
            $running->setStatus(Generation::FAILED)->setError('The assistant stopped responding.');
            $em->flush();
        }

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

        $isFirstPrompt = true;
        foreach ($conversation->getMessages() as $existingMessage) {
            if ($existingMessage->getRole() === 'user') {
                $isFirstPrompt = false;
                break;
            }
        }

        $userMessage = new Message($conversation, 'user', $prompt);
        if ($isFirstPrompt) $conversation->setTitle($this->titleFromPrompt($prompt));
        $conversation->touch();
        $em->persist($userMessage);
        $thinking = array_key_exists('thinking', $payload) ? (bool) $payload['thinking'] : null;
        $generation = new Generation($conversation, $prompt, $thinking, $preferredDocumentId);
        $em->persist($generation);
        $em->flush();

        // Finished rows are only useful while a browser might still be reading them.
        $em->getConnection()->executeStatement(
            "DELETE FROM generation WHERE conversation_id = ? AND status NOT IN ('queued', 'running') AND updated_at < ?",
            [$conversation->getId(), (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s')],
        );

        $bus->dispatch(new GenerateAnswer((int) $generation->getId()));

        return new JsonResponse(['generation' => $generation->getId()], 201);
    }

    /** Produce a stable one-line label immediately, without spending a second model request. */
    private function titleFromPrompt(string $prompt): string
    {
        $title = preg_replace('/\s+/u', ' ', trim($prompt)) ?? trim($prompt);
        $title = preg_replace(
            '/^(?:please\s+|bitte\s+)?(?:(?:can|could|would)\s+you\s+|i\s+(?:want|would\s+like)\s+you\s+to\s+|'
                .'(?:teach|tell|show)\s+me\s+(?:about\s+)?|erkl(?:ä|ae)re?\s+mir\s+(?:bitte\s+)?)/iu',
            '',
            $title,
        ) ?? $title;
        $title = trim($title, " \t\n\r\0\x0B.,;:!?-–—");
        if ($title === '') return 'New conversation';

        $maximum = 56;
        if (mb_strlen($title) > $maximum) {
            $short = mb_substr($title, 0, $maximum - 1);
            $lastSpace = mb_strrpos($short, ' ');
            if ($lastSpace !== false && $lastSpace >= 28) $short = mb_substr($short, 0, $lastSpace);
            $title = rtrim($short, " \t.,;:!?-–—").'…';
        }

        return mb_strtoupper(mb_substr($title, 0, 1)).mb_substr($title, 1);
    }

    /**
     * Replays a generation from the offsets the browser already has and then follows it live.
     * Nothing here talks to the model: the answer is produced by the worker either way, so the
     * browser can disconnect and reattach — or never attach at all — without affecting it.
     */
    #[Route('/chat/g/{id}/stream', name: 'chat_generation_stream', methods: ['GET'])]
    public function follow(Generation $generation, Request $request, EntityManagerInterface $em): Response
    {
        if ($generation->getConversation()->getOwner() !== $this->getUser()) throw $this->createNotFoundException();

        // A streaming request holds the session lock for its whole life, which would block the
        // stop button and every other tab. This request needs nothing from the session again.
        $request->getSession()->save();

        $connection = $em->getConnection();
        $id = (int) $generation->getId();
        $sentContent = max(0, $request->query->getInt('content'));
        $sentReasoning = max(0, $request->query->getInt('reasoning'));
        $knownRevision = $request->query->getInt('revision', -1);
        $sentStatus = null;

        return new StreamedResponse(function () use ($connection, $id, $sentContent, $sentReasoning, $knownRevision, $sentStatus): void {
            $emit = static function (array $event): void {
                echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
                if (ob_get_level()) ob_flush();
                flush();
            };

            $lastProgress = time();
            $lastPing = time();
            while (true) {
                $progressed = false;
                $row = $connection->fetchAssociative(
                    'SELECT status, status_text, reasoning, content, error, revision, updated_at FROM generation WHERE id = ?',
                    [$id],
                );
                if ($row === false) {
                    $emit(['type' => 'error', 'text' => 'This answer is no longer available.']);
                    break;
                }

                // The model threw its first attempt away; the browser has to drop it too.
                if ((int) $row['revision'] !== $knownRevision) {
                    $knownRevision = (int) $row['revision'];
                    $sentContent = $sentReasoning = 0;
                    $emit(['type' => 'reset', 'revision' => $knownRevision]);
                }

                if ($row['status_text'] !== $sentStatus) {
                    $sentStatus = (string) $row['status_text'];
                    $emit(['type' => 'status', 'text' => $sentStatus]);
                    $progressed = true;
                }
                if (strlen((string) $row['reasoning']) > $sentReasoning) {
                    $chunk = substr((string) $row['reasoning'], $sentReasoning);
                    $sentReasoning += strlen($chunk);
                    $emit(['type' => 'thinking', 'text' => $chunk, 'offset' => $sentReasoning]);
                    $progressed = true;
                }
                if (strlen((string) $row['content']) > $sentContent) {
                    $chunk = substr((string) $row['content'], $sentContent);
                    $sentContent += strlen($chunk);
                    $emit(['type' => 'delta', 'text' => $chunk, 'offset' => $sentContent]);
                    $progressed = true;
                }

                if (!in_array($row['status'], Generation::ACTIVE, true)) {
                    if ($row['error'] !== null) $emit(['type' => 'error', 'text' => (string) $row['error']]);
                    $emit(['type' => 'done', 'status' => $row['status']]);
                    break;
                }

                if ($progressed) $lastProgress = time();
                if (time() - $lastProgress > self::STALL_SECONDS) {
                    // Nothing has written to the row for a quarter of an hour: the worker died.
                    $connection->executeStatement(
                        "UPDATE generation SET status = 'failed', error = ?, updated_at = NOW() WHERE id = ? AND status IN ('queued', 'running')",
                        ['The assistant stopped responding.', $id],
                    );
                    continue;
                }

                // Writing something regularly is what makes a closed tab detectable; without it
                // this reader would poll to the end of the answer for a browser that is gone.
                if (time() - $lastPing >= 10) {
                    $lastPing = time();
                    $emit(['type' => 'ping']);
                }
                if (connection_aborted()) break;

                usleep(150_000);
            }
        }, 200, [
            'Content-Type' => 'application/x-ndjson; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    #[Route('/chat/g/{id}/cancel', name: 'chat_generation_cancel', methods: ['POST'])]
    public function cancel(Generation $generation, Request $request, EntityManagerInterface $em): Response
    {
        if ($generation->getConversation()->getOwner() !== $this->getUser()) throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('chat-message', (string) $request->request->get('_token'))) throw $this->createAccessDeniedException();

        // A queued run has no worker to notice the flag yet, so stop it here.
        if ($generation->getStatus() === Generation::QUEUED) $generation->setStatus(Generation::CANCELED);
        $generation->requestCancel();
        $em->flush();

        return new JsonResponse(null, 204);
    }
}
