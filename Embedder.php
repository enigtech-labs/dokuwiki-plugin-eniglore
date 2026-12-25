<?php

namespace dokuwiki\plugin\eniglore;

use dokuwiki\Cache\CacheRenderer;
use dokuwiki\ErrorHandler;
use dokuwiki\Extension\Event;
use dokuwiki\plugin\sqlite\SQLiteDB;
use dokuwiki\Search\Indexer;

/**
 * Puts one saved page into AIChat's index, by the same rules as AIChat's own command
 */
class Embedder
{
    /** AIChat numbers the passages of a page from its number in DokuWiki's index times this */
    protected const PASSAGES = 100;

    /** Longest run of characters for AIChat's splitter while a page is embedded, else 0 */
    protected static int $run = 0;

    /**
     * Make sure that AIChat's splitter keeps the whole text
     *
     * It drops a long line without Latin words, such as a Chinese paragraph, and all text after it. This handles INDEXER_PAGE_ADD, which AIChat triggers before it splits a page,
     * but only for pages that this plugin embeds.
     */
    public static function breakLines(Event $event): void
    {
        if (self::$run === 0) return;
        // the same text that AIChat would take if no plugin prevented it
        $id = $event->data['page'];
        $text = $event->data['body'] . ' ' . p_cached_output(wikiFN($id), 'aichat', $id);
        $event->data['body'] = self::breakRuns($text, self::$run);
        $event->preventDefault();
    }

    /**
     * Break runs without a word boundary at the end of a sentence, else at a space, else anywhere
     *
     * The splitter finds only the boundaries of Latin words. All other text stays as it is.
     */
    public static function breakRuns(string $text, int $length): string
    {
        $pieces = "/.{1,$length}(?<=[。！？；!?])|.{1,$length}(?:(?<=\s)|\z)|.{1,$length}/u";
        return preg_replace_callback(
            '/[a-z0-9_]{' . ($length + 1) . ',}|[^a-z0-9_\n]{' . ($length + 1) . ',}/iu',
            static fn($run) => preg_match_all($pieces, $run[0], $match) ? implode("\n", $match[0]) : $run[0],
            $text
        ) ?? $text;
    }

    /**
     * @return string "done", "skipped", "unavailable" or "failed"
     */
    public function embed(string $id): string
    {
        try {
            /** @var \helper_plugin_aichat|null $aichat */
            $aichat = plugin_load('helper', 'aichat');
            if (!$aichat || !$this->hasIndex($aichat)) return 'unavailable';
            return $this->update($aichat, $id);
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
            return 'failed';
        }
    }

    /**
     * Embed the pages of one note
     *
     * @param string[] $ids
     * @param float $seconds Start no other page after this time, because web servers end long requests
     * @return string like embed(); "done" when a short part was left out, "partly" when the time was over
     */
    public function embedAll(array $ids, float $seconds = 20): string
    {
        $results = [];
        $start = microtime(true);
        foreach ($ids as $id) {
            if ($results && microtime(true) - $start > $seconds) return 'partly';
            $results[] = $result = $this->embed($id);
            // the others would only wait for the same model
            if ($result === 'unavailable' || $result === 'failed') return $result;
        }
        return in_array('done', $results, true) ? 'done' : 'skipped';
    }

    /**
     * The longest page in bytes that has at most 100 passages
     */
    public function longestPage(): int
    {
        $passage = PHP_INT_MAX;
        try {
            /** @var \helper_plugin_aichat|null $aichat */
            $aichat = plugin_load('helper', 'aichat');
            if ($aichat) {
                $passage = (int)$aichat->getConf('chunkSize');
                $passage = (int)$aichat->getEmbeddings()->getChunkSize(); // asks the model for its limit
            }
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
        }
        return Parts::limit($passage);
    }

    /**
     * Is there a complete index, made with the model that is configured now?
     */
    protected function hasIndex(\helper_plugin_aichat $aichat): bool
    {
        $model = $aichat->getRunData()['embed used'] ?? '';
        return $model !== '' && $model === (string)$aichat->getEmbeddingModel() && $this->isGrouped($aichat);
    }

    /**
     * AIChat's SQLite storage groups all passages at the end of the first run. One page must not start that.
     */
    protected function isGrouped(\helper_plugin_aichat $aichat): bool
    {
        if ($aichat->getConf('storage') !== 'SQLite') return true;
        $db = new SQLiteDB('aichat', DOKU_PLUGIN . 'aichat/db/');
        return $db->queryValue('SELECT COUNT(*) FROM clusters') > 0;
    }

    /**
     * The state of a page in the index, without a change: "done", "waiting" or "skipped"
     */
    public function state(\helper_plugin_aichat $aichat, string $id, int $number): string
    {
        if (!$this->belongs($aichat, $id)) return 'skipped';
        $chunk = $aichat->getStorage()->getChunk($number * self::PASSAGES);
        $done = $chunk && $chunk->getPage() === $id && filemtime(wikiFN($id)) < $chunk->getCreated();
        return $done ? 'done' : 'waiting';
    }

    protected function update(\helper_plugin_aichat $aichat, string $id): string
    {
        $number = array_search($id, (new Indexer())->getAllPages(), true);
        if ($number === false) throw new \RuntimeException("The page $id is not in the wiki's index");
        clearstatcache();
        $state = $this->state($aichat, $id, $number);
        if ($state === 'done') return 'done';
        if ($state === 'skipped') {
            $aichat->getStorage()->deletePageChunks($id, $number * self::PASSAGES);
            return 'skipped';
        }
        if (!$this->store($aichat, $id, $number)) return 'skipped';
        try {
            $aichat->getStorage()->finalizeCreation();
        } catch (\Throwable $e) {
            // it would look complete, but a search might not find it
            $aichat->getStorage()->deletePageChunks($id, $number * self::PASSAGES);
            throw $e;
        }
        return 'done';
    }

    /**
     * Embed the page and replace its old passages
     *
     * @return bool false when the page has no text to embed
     */
    protected function store(\helper_plugin_aichat $aichat, string $id, int $number): bool
    {
        $first = $number * self::PASSAGES;
        $text = rawWiki($id);
        $chunks = $this->passages($aichat, $id, $first);
        // this can take a while, so somebody may have changed the page
        if (rawWiki($id) !== $text) throw new \RuntimeException("The page $id changed while it was embedded");

        // AIChat takes a page as new when both times are the same second
        $time = filemtime(wikiFN($id)) + 1;
        foreach ($chunks as $chunk) $chunk->setCreated(max($time, $chunk->getCreated()));

        $storage = $aichat->getStorage();
        $storage->deletePageChunks($id, $first);
        if (!$chunks) return false;
        try {
            $storage->addPageChunks($chunks);
        } catch (\Throwable $e) {
            // half an entry would look complete to AIChat's next run
            $storage->deletePageChunks($id, $first);
            throw $e;
        }
        return true;
    }

    /**
     * AIChat's rules for the pages in its index
     */
    protected function belongs(\helper_plugin_aichat $aichat, string $id): bool
    {
        if (!page_exists($id) || isHiddenPage($id) || filesize(wikiFN($id)) < 150) return false;
        // like AIChat, ignore an expression that is not valid
        $skip = (string)$aichat->getConf('skipRegex');
        if ($skip !== '' && @preg_match("/$skip/", $id)) return false;
        $match = (string)$aichat->getConf('matchRegex');
        return $match === '' || @preg_match("/$match/", ":$id") !== 0;
    }

    /**
     * Split and embed the page as a visitor without a login sees it
     *
     * Another plugin may show parts of private pages to the writer, and everybody can search the index.
     */
    protected function passages(\helper_plugin_aichat $aichat, string $id, int $first): array
    {
        global $ID, $INPUT, $USERINFO;
        $before = [$ID, $INPUT->server->str('REMOTE_USER'), $USERINFO];

        $embeddings = clone $aichat->getEmbeddings();
        $embeddings->setLogger(StopOnError::create());
        // AIChat compares the time of its text cache in seconds; two changes can happen in one
        (new CacheRenderer($id, wikiFN($id), 'aichat'))->removeCache();
        try {
            $INPUT->server->remove('REMOTE_USER');
            $USERINFO = null;
            // the splitter takes runs below a quarter of a passage, and a character can have three tokens
            self::$run = max(20, intdiv($embeddings->getChunkSize(), 16));
            $chunks = $embeddings->createPageChunks($id, $first);
        } finally {
            self::$run = 0;
            [$ID, $user, $USERINFO] = $before;
            $INPUT->server->set('REMOTE_USER', $user);
        }
        return array_slice($chunks, 0, self::PASSAGES); // more would replace those of the next page
    }
}
