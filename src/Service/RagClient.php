<?php
namespace App\Service;

use App\Entity\Document;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class RagClient
{
    private const PAGE_RANGE = '/\b(?:pages?|seiten?|pp?\.)\s*(\d{1,4})\s*(?:[-–—]|to|through|bis)\s*(\d{1,4})\b/iu';
    private const SINGLE_PAGE = '/\b(?:page|seite|s\.|p\.)\s*(\d{1,4})\b/iu';
    private const CHAPTER = '/\b(?:chapters?|kapitels?|kap|abschnitt(?:e|es)?|unterkapitel|teilkapitel|section)\.?\s*(\d{1,3}(?:\.\d{1,3}){0,3})\b/iu';
    // Rejects a following digit, and a separator that leads into one, so "12.05.2024" is not a
    // section while a sentence-final "Erkläre 3.5." still is.
    private const BARE_SECTION = '/(?:^|[^\w.,\/])(\d{1,2}(?:\.\d{1,2}){1,3})(?![\d.,\/]?\d)/u';
    private const DEFINITION = '/\b(?:was\s+(?:ist|sind|bedeutet|versteht\s+man\s+unter)|definitionen?\s+(?:von|of|f(?:ü|ue)r|for)|definiere|erkl(?:ä|ae)re?\s+(?:den\s+)?begriff|begriffe?|definition|what\s+(?:is|are)|define|meaning\s+of)\b[:\s]*(.{2,120})/iu';
    private const FIGURE_REF = '/\b(?:abb(?:ildung)?|fig(?:ure)?|tab(?:elle)?|bild|schaubild|grafik)\.?\s*(\d{1,2}(?:\.\d{1,3})?)\b/iu';
    private const VISUAL = '/\b(?:bild(?:er)?|grafik(?:en)?|diagramm(?:e)?|abbildung(?:en)?|schaubild|darstellung|figure|picture|image|illustration|zeig(?:e|en)?|show)\b/iu';
    private const SCOPED_FOLLOW_UP = '/\b(?:compare|comparison|verify|check|fact[- ]?check|complete(?:ness)?|missing|omitted|'
        .'previous|earlier|above|what\s+you\s+(?:sent|wrote|said|explained)|your\s+(?:answer|explanation|summary)|'
        .'actual\s+(?:book|text|source)|original\s+(?:book|text|source)|same\s+(?:chapter|section|pages?|material|context)|'
        .'that\s+(?:chapter|section|answer|explanation|material)|the\s+(?:chapter|section|pages?|book\s+text)|'
        .'vergleich|vergleiche|prüf(?:e|en)|kontrollier(?:e|en)|vollständig(?:keit)?|fehl(?:t|en|ende)|ausgelassen|'
        .'vorherig(?:e|en|er|es)|obig(?:e|en|er|es)|deine\s+(?:antwort|erklärung|zusammenfassung)|'
        .'das\s+(?:kapitel|buch|original)|diesen?\s+(?:abschnitt|text)|dieses\s+(?:kapitel|material))\b/iu';
    private const TERM_STOPWORDS = ['der', 'die', 'das', 'den', 'dem', 'des', 'ein', 'eine', 'einen', 'einem', 'einer', 'the', 'a', 'an', 'of', 'von'];

    public function __construct(private HttpClientInterface $http, private string $ragBaseUrl) {}

    public function search(
        string $query,
        int $userId,
        int $limit = 6,
        ?int $preferredDocumentId = null,
        array $previousSources = [],
        bool $alwaysInheritScope = false,
    ): array
    {
        try {
            $payload = ['query' => $query, 'user_id' => $userId, 'limit' => $limit]
                + $this->routeQuery($query, $previousSources, $alwaysInheritScope);
            if ($preferredDocumentId !== null) {
                $payload['document_id'] = $preferredDocumentId;
            }

            $response = $this->http->request('POST', rtrim($this->ragBaseUrl, '/').'/search', ['json' => $payload, 'timeout' => 30]);
            return $response->toArray()['results'] ?? [];
        } catch (\Throwable) { return []; }
    }

    /**
     * A short, honest account of what retrieval actually did, shown in the chat while the
     * model is still working. It also makes the routing visible when a query is misread.
     *
     * @param array<int, array<string, mixed>> $sources
     */
    public function describeSources(array $sources): string
    {
        if ($sources === []) {
            return 'No matching passages found — answering without book context.';
        }

        $metadata = $sources[0]['metadata'] ?? [];
        $pages = array_filter(array_column($sources, 'page'), static fn ($page): bool => $page !== null);
        $span = '';
        if ($pages !== []) {
            $span = min($pages) === max($pages)
                ? 'page '.min($pages)
                : sprintf('pages %d–%d', min($pages), max($pages));
        }

        return match ($metadata['retrieval'] ?? null) {
            'chapter' => trim(sprintf(
                'Reading chapter %s · %s (%s)',
                $metadata['chapter'] ?? '?',
                $metadata['chapter_title'] ?? '',
                $span
            )),
            'page_range' => sprintf('Reading %s of %s', $span, $sources[0]['title'] ?? 'your book'),
            'figure' => sprintf('Found %s (%s)', $sources[0]['title'] ?? 'the figure', $span),
            'definition' => sprintf(
                'Looking up “%s” across %d passages (%s)',
                $metadata['term'] ?? '',
                count($sources),
                $span
            ),
            default => sprintf('%d passages from %s (%s)', count($sources), $sources[0]['title'] ?? 'your book', $span),
        };
    }

    /**
     * Turn a structural question ("chapter 2", "pages 40-45", "was ist ein Informationssystem")
     * into deterministic retrieval hints. Vector search alone cannot resolve these.
     *
     * @return array<string, int|string>
     */
    private function routeQuery(string $query, array $previousSources = [], bool $alwaysInheritScope = false): array
    {
        if (preg_match(self::PAGE_RANGE, $query, $matches) === 1) {
            $start = (int) $matches[1];
            $end = (int) $matches[2];
            if ($start > $end) {
                [$start, $end] = [$end, $start];
            }
            if ($start >= 1 && $end - $start < 50) {
                return ['page_start' => $start, 'page_end' => $end];
            }
        }

        // Figures first: "Abb. 3.2" names a figure, while a bare "3.2" names a section.
        if (preg_match(self::FIGURE_REF, $query, $matches) === 1) {
            return ['figure' => $matches[1], 'visual' => true];
        }

        if (preg_match(self::CHAPTER, $query, $matches) === 1) {
            return ['chapter' => $matches[1]];
        }

        if (preg_match(self::BARE_SECTION, $query, $matches) === 1) {
            return ['chapter' => $matches[1]];
        }

        if (preg_match(self::SINGLE_PAGE, $query, $matches) === 1 && (int) $matches[1] >= 1) {
            return ['page_start' => (int) $matches[1], 'page_end' => (int) $matches[1]];
        }

        $visual = preg_match(self::VISUAL, $query) === 1 ? ['visual' => true] : [];

        if (preg_match(self::DEFINITION, $query, $matches) === 1) {
            $term = $this->normalizeTerm($matches[1]);
            if ($term !== null) {
                return ['term' => $term] + $visual;
            }
        }

        if ($alwaysInheritScope || preg_match(self::SCOPED_FOLLOW_UP, $query) === 1) {
            return $this->inheritedRoute($previousSources) + $visual;
        }

        return $visual;
    }

    /**
     * Restore the structural selector from the last sourced answer. The old passages themselves
     * are intentionally not copied into chat history; this selector makes RAG fetch them again.
     *
     * @param array<int, array<string, mixed>> $sources
     *
     * @return array<string, int|string>
     */
    private function inheritedRoute(array $sources): array
    {
        if ($sources === []) return [];

        $metadata = $sources[0]['metadata'] ?? [];
        return match ($metadata['retrieval'] ?? null) {
            'chapter' => isset($metadata['chapter']) ? ['chapter' => (string) $metadata['chapter']] : [],
            'page_range' => $this->inheritedPageRange($sources),
            'figure' => isset($metadata['figure']) ? ['figure' => (string) $metadata['figure'], 'visual' => true] : [],
            'definition' => isset($metadata['term']) ? ['term' => (string) $metadata['term']] : [],
            default => [],
        };
    }

    /** @param array<int, array<string, mixed>> $sources */
    private function inheritedPageRange(array $sources): array
    {
        $pages = array_values(array_filter(
            array_map(static fn (array $source): ?int => isset($source['page']) ? (int) $source['page'] : null, $sources),
            static fn (?int $page): bool => $page !== null && $page >= 1,
        ));

        return $pages === [] ? [] : ['page_start' => min($pages), 'page_end' => max($pages)];
    }

    private function normalizeTerm(string $candidate): ?string
    {
        $candidate = preg_split('/[,;:?!.\n]|\b(?:und|and|oder|or)\b/iu', trim($candidate), 2)[0] ?? '';
        $candidate = trim($candidate, " \t\"'«»„“”()[]");
        $words = preg_split('/\s+/u', $candidate, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        while ($words !== [] && in_array(mb_strtolower($words[0]), self::TERM_STOPWORDS, true)) {
            array_shift($words);
        }
        $term = implode(' ', array_slice($words, 0, 8));

        return mb_strlen($term) >= 3 ? $term : null;
    }

    public function ingest(Document $document, string $absolutePath): void
    {
        $handle = fopen($absolutePath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('The uploaded PDF cannot be opened.');
        }

        try {
            $response = $this->http->request('POST', rtrim($this->ragBaseUrl, '/').'/ingest', ['body' => ['document_id' => (string) $document->getId(), 'user_id' => (string) $document->getOwner()->getId(), 'title' => $document->getLabel(), 'file' => $handle], 'timeout' => 3600]);
            $response->getContent();
        } finally {
            fclose($handle);
        }
    }
}
