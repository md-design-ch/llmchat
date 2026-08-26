<?php
namespace App\Service;

use App\Entity\Conversation;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class LlamaClient
{
    private const MAX_TOKENS = 16000;
    /**
     * Reasoning is allowed to be long — a definition lookup legitimately used ~11k characters —
     * but a runaway scratchpad has produced 55k-70k with no answer at all. Past this, abandon the
     * attempt and let stream() retry without thinking rather than burning the whole token budget.
     */
    private const REASONING_WATCHDOG = 20000;

    /**
     * The chat renders answers as HTML, so the output contract lives in code rather than in the
     * operator's SYSTEM_PROMPT, where it could be dropped by accident.
     */
    /**
     * Deliberately light. An earlier version dictated an HTML tag allowlist, and this model spent
     * its whole token budget reasoning about the rules instead of answering (5977 reasoning tokens,
     * zero answer tokens). The chat renders Markdown into real HTML, so the reader never sees
     * "##" or "**" either way, and the model is left free to just write.
     */
    private const FORMAT_INSTRUCTIONS = "\n\nStructure answers with Markdown: ## and ### for headings,"
        ." - for bullet lists, **bold** for key terms, and a blank line between paragraphs."
        ." The interface renders this as formatted HTML, so do not write raw HTML tags"
        ." and do not wrap the answer in a code fence."
        ." The retrieved context is extracted from a PDF and may contain hyphenation or spacing artefacts;"
        ." silently write the words correctly and never comment on them.";
    private const QUIZ_INSTRUCTIONS = "\n\nYou are in quiz mode. Follow these rules:"
        ."\n- Use the quiz topic and question-type preferences established in the conversation. If the latest user message supplies them, begin the quiz immediately."
        ."\n- Ask exactly one question per response, then stop and wait for the user's answer."
        ."\n- After the user answers, clearly say whether it is correct, explain the answer briefly using the retrieved book material, then ask exactly one next question."
        ."\n- The user may request a question count, such as 5 or 10. When a count is supplied, label every question 'Question N of TOTAL', maintain the score across turns, and after grading the final answer give the final score plus a concise review instead of asking another question."
        ."\n- If no count is supplied, continue one question at a time until the user stops the quiz."
        ."\n- Never reveal a question's answer before the user attempts it."
        ."\n- Multiple-choice questions may have multiple correct options and must say 'Select all that apply'. Single-choice questions must have exactly one correct option. True/false has two options. Free-response expects typed prose. For mixed mode, rotate naturally among these formats."
        ."\n- Keep the same topic, formats, and requested count until the user changes them or ends the quiz. Do not repeatedly ask for setup or permission to continue."
        ."\n- Match the user's language. Keep scoring feedback concise and questions unambiguous."
        ."\n- If the user asks to stop or leave quiz mode, acknowledge it briefly instead of asking another question.";
    public function __construct(
        private HttpClientInterface $http,
        private string $llamaBaseUrl,
        private string $llamaModel,
        private string $systemPrompt,
        private bool $enableThinking = true,
    ) {}
    /**
     * @param array<int, array{role:string,content:string}> $history
     * @param array<int, array<string,mixed>> $sources
     * @return \Generator<int, array{type:string,text:string}>
     */
    public function stream(
        array $history,
        array $sources,
        ?bool $thinkingOverride = null,
        string $mode = Conversation::MODE_STUDY,
    ): \Generator
    {
        $context = '';
        $retrieval = null;
        $chapterLabel = null;
        $figures = [];
        foreach ($sources as $i => $source) {
            $retrieval ??= $source['metadata']['retrieval'] ?? null;
            foreach ($source['figures'] ?? [] as $figure) {
                $figures[] = (int) $figure;
            }
            $chapterLabel ??= $this->chapterLabel($source);
            $chapter = $this->chapterLabel($source);
            $context .= sprintf(
                "\n[%d] %s, page %s%s (%s)\n%s\n",
                $i + 1,
                $source['title'] ?? 'Document',
                $source['page'] ?? '?',
                $chapter !== null ? ', '.$chapter : '',
                $source['kind'] ?? 'text',
                $source['content'] ?? ''
            );
        }
        $retrievalInstructions = match ($retrieval) {
            'page_range' => "\n\nThe context was retrieved deterministically for an explicit PDF page range. It contains one ordered entry per requested page."
                ." Explain what those pages actually say, in order and in full detail, keeping the book's definitions, lists and examples rather than condensing them."
                ." Do not infer content from the table of contents. Only call a page unavailable when its entry explicitly says no extractable content was found.",
            'chapter' => sprintf(
                "\n\nThe context is the body text of %s, retrieved deterministically from the book's outline as one ordered entry per page."
                ." Teach this material rather than summarizing it: go through it in the book's own order and keep every definition, distinction, enumeration, criterion and worked example, explaining each so it can be understood without the book."
                ." Start writing the answer immediately and keep the planning short."
                ." Never answer from the table of contents and never claim the chapter could not be found."
                ." Only call a page unavailable when its entry explicitly says no extractable content was found.",
                $chapterLabel ?? 'the requested chapter'
            ),
            'figure' => "\n\nThe user asked about a figure from the book. The context contains the matching figure and the text of the page it appears on. Explain what the figure shows using that page, and place the figure's marker in your answer so the reader sees the image.",
            'definition' => "\n\nThe user asked for the meaning of a term. The context mixes passages that literally contain the term with semantically related ones, and passages from the book's terminology chapter come first. Quote the book's own definition where one is present, note competing definitions the book contrasts, and cite the page each comes from.",
            default => '',
        };
        if ($context === '') {
            $retrievalInstructions .= "\n\nNo book context was retrieved for this question, so answer it from your own knowledge."
                ." Do not mention the absence of context or the library; just answer.";
        }
        if (str_contains($context, '[INCOMPLETE RETRIEVAL]')) {
            $retrievalInstructions .= "\n\nThe context ends with an [INCOMPLETE RETRIEVAL] notice. Follow it: explain everything that is present, then state plainly which pages and sections were not retrieved, and name them so the reader can ask for them next.";
        }
        $figures = array_values(array_unique($figures));
        if ($figures !== []) {
            $retrievalInstructions .= sprintf(
                "\n\nThe context contains figures from the book. Each one appears as a marker of the form [[figure:ID]] next to its description and caption. "
                ."When a figure supports your answer, reproduce its marker verbatim on its own line at the point where the reader should see it — the interface replaces the marker with the actual image. "
                ."Never invent a marker, never alter an ID, never put one in code formatting, and always place a marker on a line of its own. "
                ."Every figure listed here belongs to the material you are explaining, so place each one at the point where the text discusses it and do not leave any of them out. Available markers: %s.",
                implode(', ', array_map(static fn (int $id): string => '[[figure:'.$id.']]', $figures))
            );
        }
        $modeInstructions = $mode === Conversation::MODE_QUIZ ? self::QUIZ_INSTRUCTIONS : '';
        $messages = [[
            'role' => 'system',
            'content' => $this->systemPrompt.self::FORMAT_INSTRUCTIONS.$modeInstructions.$retrievalInstructions
                .($context ? "\n\nRetrieved book context:\n".$context : ''),
        ], ...$history];

        $thinkingForThisTurn = $thinkingOverride ?? $this->enableThinking;

        $produced = 0;
        foreach ($this->send($messages, $thinkingForThisTurn) as $event) {
            if ($event['type'] === 'delta') {
                ++$produced;
            }
            yield $event;
        }

        // A reasoning model can burn its entire budget deliberating and never start the answer.
        // Rather than handing back an empty reply, run it once more with the scratchpad disabled.
        if ($produced === 0 && $thinkingForThisTurn) {
            yield ['type' => 'retry', 'text' => ''];
            yield ['type' => 'status', 'text' => 'The model kept thinking without starting an answer. Retrying with its scratchpad off…'];
            yield from $this->send($messages, false);
        }
    }

    /**
     * @param array<int, array{role:string,content:string}> $messages
     * @return \Generator<int, array{type:string,text:string}>
     */
    private function send(array $messages, bool $thinkingEnabled): \Generator
    {
        $response = $this->http->request('POST', rtrim($this->llamaBaseUrl, '/').'/v1/chat/completions', [
            'json' => [
                'model' => $this->llamaModel,
                'messages' => $messages,
                'stream' => true,
                'temperature' => 0.2,
                // Without a ceiling a reasoning model can loop in its scratchpad until the slot
                // context is exhausted and return nothing at all, which is exactly what happened.
                'max_tokens' => self::MAX_TOKENS,
                'chat_template_kwargs' => ['enable_thinking' => $thinkingEnabled],
            ],
            'buffer' => false, 'timeout' => 600,
        ]);
        $buffer = '';
        $carry = '';
        $thinking = false;
        $reasoningChars = 0;
        $answered = 0;
        foreach ($this->http->stream($response) as $chunk) {
            if ($chunk->isTimeout()) continue;
            $buffer .= $chunk->getContent();
            while (($pos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $pos)); $buffer = substr($buffer, $pos + 1);
                if (!str_starts_with($line, 'data:')) continue;
                $data = trim(substr($line, 5));
                if ($data === '[DONE]') break 2;
                $json = json_decode($data, true);
                $delta = $json['choices'][0]['delta'] ?? [];

                // Servers that expose reasoning as its own field (llama.cpp, DeepSeek-style APIs).
                $reasoning = $delta['reasoning_content'] ?? $delta['reasoning'] ?? '';
                if (is_string($reasoning) && $reasoning !== '') {
                    $reasoningChars += strlen($reasoning);
                    yield ['type' => 'thinking', 'text' => $reasoning];
                    if ($thinkingEnabled && $answered === 0 && $reasoningChars > self::REASONING_WATCHDOG) {
                        $response->cancel();

                        return;
                    }
                }

                $text = $delta['content'] ?? '';
                if (is_string($text) && $text !== '') {
                    foreach ($this->splitReasoning($text, $thinking, $carry) as $event) {
                        if ($event['type'] === 'delta') {
                            ++$answered;
                        }
                        yield $event;
                    }
                }
            }
        }

        // Whatever was held back waiting for a possible tag boundary still belongs to the answer.
        if ($carry !== '') {
            yield ['type' => $thinking ? 'thinking' : 'delta', 'text' => $carry];
        }
    }

    /**
     * Reasoning models inline their scratchpad in <think>…</think>. Split it out of the token
     * stream so the chat can show it separately, holding back partial tags across chunks.
     *
     * @return array<int, array{type:string,text:string}>
     */
    private function splitReasoning(string $chunk, bool &$thinking, string &$carry): array
    {
        $carry .= $chunk;
        $events = [];
        while (true) {
            $tag = $thinking ? '</think>' : '<think>';
            $position = strpos($carry, $tag);
            if ($position !== false) {
                if ($position > 0) {
                    $events[] = ['type' => $thinking ? 'thinking' : 'delta', 'text' => substr($carry, 0, $position)];
                }
                $carry = substr($carry, $position + strlen($tag));
                $thinking = !$thinking;
                continue;
            }

            $hold = $this->partialTagLength($carry, $tag);
            $ready = $hold > 0 ? substr($carry, 0, -$hold) : $carry;
            if ($ready !== '') {
                $events[] = ['type' => $thinking ? 'thinking' : 'delta', 'text' => $ready];
            }
            $carry = $hold > 0 ? substr($carry, -$hold) : '';

            return $events;
        }
    }

    /** Length of the trailing run of $text that could still grow into $tag. */
    private function partialTagLength(string $text, string $tag): int
    {
        for ($length = min(strlen($tag) - 1, strlen($text)); $length > 0; $length--) {
            if (substr($text, -$length) === substr($tag, 0, $length)) {
                return $length;
            }
        }

        return 0;
    }

    /** @param array<string, mixed> $source */
    private function chapterLabel(array $source): ?string
    {
        $number = $source['chapter_number'] ?? null;
        $title = $source['chapter_title'] ?? null;
        if ($number === null && $title === null) {
            return null;
        }

        return trim(sprintf('chapter %s %s', (string) $number, (string) $title));
    }
}
