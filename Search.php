<?php

namespace dokuwiki\plugin\eniglore;

use dokuwiki\ErrorHandler;
use dokuwiki\Search\FulltextSearch;
use dokuwiki\Utf8\PhpString;

/**
 * Search the pages the signed-in user may read: by meaning with AIChat, else by words
 */
class Search
{
    /** Longest excerpt, in characters */
    protected const EXCERPT = 320;

    /** @param float $threshold Lowest similarity, 0 to 1 */
    public function __construct(protected float $threshold)
    {
    }

    /**
     * @throws Outcome
     */
    public function run(mixed $query, mixed $limit): array
    {
        Note::check($query, 'query', 1, 512);
        $limit = Note::number($limit, 'limit', 1, 25);

        $results = null;
        try {
            $results = $this->semantic($query, $limit);
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
        }
        if ($results) return $this->answer('semantic', null, $results);

        $reason = $results === null ? 'semantic_unavailable' : 'semantic_empty';
        try {
            return $this->answer('fulltext', $reason, $this->fulltext($query, $limit));
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
        }
        if ($results === null) throw new Outcome('dependency_unavailable', 'The search does not work at the moment.');
        return $this->answer('semantic', 'fulltext_unavailable', []);
    }

    protected function answer(string $source, ?string $reason, array $results): array
    {
        return [
            'outcome' => 'success',
            'source' => $source,
            'fallbackReason' => $reason,
            'results' => $results,
        ];
    }

    /**
     * Search with AIChat
     *
     * This uses AIChat's helper, because its remote method does not return the matching text.
     *
     * @return array|null null when AIChat is not there or not allowed for this user
     */
    protected function semantic(string $query, int $limit): ?array
    {
        /** @var \helper_plugin_aichat|null $aichat */
        $aichat = plugin_load('helper', 'aichat');
        if (!$aichat || !$aichat->userMayAccess()) return null;

        $embeddings = $aichat->getEmbeddings();
        // a page can match with several passages, so ask for more than needed
        $embeddings->setConfigContextChunks(min(100, max(20, $limit * 4)));
        $embeddings->setSimilarityThreshold($this->threshold);
        $chunks = $embeddings->getSimilarChunks($query, $aichat->getLanguageLimit(), false);
        usort($chunks, static fn($a, $b) => $b->getScore() <=> $a->getScore());

        $results = [];
        foreach ($chunks as $chunk) {
            $id = $chunk->getPage();
            if (isset($results[$id]) || !page_exists($id) || auth_quickaclcheck($id) < AUTH_READ) continue;
            // AIChat puts the path of the page before each passage
            $text = preg_replace('/\A[^\n]*\n\n/', '', $chunk->getText());
            $results[$id] = $this->result($id, round((float)$chunk->getScore(), 3), $text, 'semantic');
            if (count($results) === $limit) break;
        }
        return array_values($results);
    }

    /**
     * Search with DokuWiki's own index
     */
    protected function fulltext(string $query, int $limit): array
    {
        $highlight = [];
        $search = new FulltextSearch();
        $results = [];
        foreach (array_slice(array_keys($search->pageSearch($query, $highlight)), 0, $limit) as $id) {
            $snippet = strip_tags((string)$search->snippet($id, $highlight));
            $snippet = html_entity_decode($snippet, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $results[] = $this->result($id, null, $snippet, 'fulltext');
        }
        return $results;
    }

    protected function result(string $id, ?float $score, string $text, string $source): array
    {
        return [
            'identity' => $id,
            'title' => Note::title($id, rawWiki($id)),
            'score' => $score,
            'excerpt' => PhpString::substr(trim(preg_replace('/\s+/u', ' ', $text)), 0, self::EXCERPT),
            'source' => $source,
        ];
    }
}
