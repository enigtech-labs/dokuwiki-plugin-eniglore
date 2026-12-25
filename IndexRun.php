<?php

namespace dokuwiki\plugin\eniglore;

use dokuwiki\ErrorHandler;
use dokuwiki\Search\Indexer;

/**
 * Goes through all notes in short steps, for the button on the admin page
 *
 * A page that is up to date in the index is skipped, so a new run goes on where the last one stopped.
 * Only the page in work is noted, because the web server can end a request that takes too long.
 */
class IndexRun extends Embedder
{
    /** Stop when this many pages in a row fail: then the reason is not the page */
    protected const FAILURES = 3;

    /** A page with more bytes than this gets a request of its own */
    protected const LARGE = 50000;

    /** @param string $namespace The namespace for notes, as configured. All other pages are left alone. */
    public function __construct(protected string $namespace)
    {
    }

    /** @var resource|null the file with the page in work; its lock lets only one run write */
    protected $work;

    /**
     * Does search by meaning work? Asks the model, so this can take long.
     *
     * @return string "ok", "no_aichat", "no_index", "other_model" or "failed"
     */
    public function health(): string
    {
        try {
            $aichat = $this->aichat();
            if (!$aichat) return 'no_aichat';
            $aichat->getEmbeddingModel()->getEmbedding('test');
            $this->checkStorage($aichat);
            if ($this->hasOtherModel($aichat)) return 'other_model';
            return $this->hasIndex($aichat) ? 'ok' : 'no_index';
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
            return 'failed';
        }
    }

    /**
     * Work on the pages from a position on, until the time is over
     *
     * @param int $from Position in DokuWiki's page index, 0 or "next" of the step before
     * @param bool $write Embed what is waiting, or only count it?
     * @return array "next" is null after the last page; "stop" is true after too many failures;
     *     only "busy" when another request still writes
     */
    public function step(int $from, bool $write, float $seconds = 10): array
    {
        $start = microtime(true);
        $end = $start + $seconds;
        try {
            $aichat = $this->aichat();
            if (!$aichat) return ['error' => 'no_aichat'];
            $this->checkStorage($aichat);
            if ($write) {
                if ($this->hasOtherModel($aichat)) return ['error' => 'other_model'];
                if (!$this->lock()) return ['busy' => true];
                $this->remember($aichat);
                // when the browser or the web server gives up, still finish the page
                ignore_user_abort(true);
                @set_time_limit(600);
            }
            $broken = $write ? $this->swapWork('') : '';

            $pages = $this->notes();
            $result = ['next' => null, 'total' => $pages ? max(array_keys($pages)) + 1 : 0,
                'waiting' => 0, 'done' => 0, 'failed' => [], 'stop' => false];
            $row = 0;
            clearstatcache();
            foreach ($pages as $number => $id) {
                if ($number < $from) continue;
                // at least one page in each step
                if ($number > $from && microtime(true) >= $end) {
                    $result['next'] = $number;
                    break;
                }
                $state = $this->state($aichat, $id, $number);
                $used = $result['done'] > 0 || microtime(true) > $start + 2;
                if ($write && $state === 'waiting' && $number > $from && $used && $this->isLarge($id)) {
                    $result['next'] = $number;
                    break;
                }
                if (!$write) {
                    if ($state === 'waiting') $result['waiting']++;
                } elseif ($state === 'skipped') {
                    $aichat->getEmbeddings()->dropPageChunks($id, $number * self::PASSAGES);
                } elseif ($state === 'waiting') {
                    // the request before was ended while it worked on this page
                    if ($id !== $broken && $this->tryStore($aichat, $id, $number)) {
                        $result['done']++;
                        $row = 0;
                    } else {
                        $result['failed'][] = $id;
                        $result['stop'] = ++$row >= self::FAILURES;
                        if ($result['stop']) break;
                    }
                }
            }
            if ($write && $this->mayFinish($aichat, $result)) $aichat->getStorage()->finalizeCreation();
            return $result;
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
            return ['error' => 'failed'];
        } finally {
            if ($this->work) fclose($this->work);
            $this->work = null;
        }
    }

    /**
     * @return string[] the pages of the namespace by their number in the page index
     */
    protected function notes(): array
    {
        $namespace = cleanID($this->namespace);
        return $namespace === '' ? [] : array_filter(
            (new Indexer())->getAllPages(),
            static fn($id) => str_starts_with($id, "$namespace:")
        );
    }

    protected function isLarge(string $id): bool
    {
        return filesize(wikiFN($id)) > self::LARGE;
    }

    /**
     * PHP releases the lock when the request ends, also when the web server ends it
     */
    protected function lock(): bool
    {
        global $conf;
        $this->work = fopen($conf['lockdir'] . '/eniglore-run.lock', 'c+') ?: null;
        return $this->work && flock($this->work, LOCK_EX | LOCK_NB);
    }

    /**
     * Note the page in work and return the one that was noted before
     */
    protected function swapWork(string $id): string
    {
        rewind($this->work);
        $before = (string)stream_get_contents($this->work);
        ftruncate($this->work, 0);
        rewind($this->work);
        fwrite($this->work, $id);
        fflush($this->work);
        return $before;
    }

    /**
     * Which of these pages are embedded?
     *
     * @param string[] $pages page ids by their number in the page index
     * @return string[] the states by the same numbers; empty when AIChat or its storage does not answer
     */
    public function states(array $pages): array
    {
        try {
            $aichat = $this->aichat();
            if (!$aichat) return [];
            $this->checkStorage($aichat);
            $states = [];
            foreach ($pages as $number => $id) $states[$number] = $this->state($aichat, $id, $number);
            return $states;
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
            return [];
        }
    }

    /**
     * Fail at once when the storage does not answer
     *
     * Otherwise some storages try again for each page, and then say that the page is not there.
     */
    protected function checkStorage(\helper_plugin_aichat $aichat): void
    {
        @$aichat->getStorage()->statistics();
    }

    protected function aichat(): ?\helper_plugin_aichat
    {
        return plugin_load('helper', 'aichat');
    }

    protected function hasOtherModel(\helper_plugin_aichat $aichat): bool
    {
        $model = $aichat->getRunData()['embed used'] ?? '';
        return $model !== '' && $model !== (string)$aichat->getEmbeddingModel();
    }

    /**
     * Note the model like AIChat's command, which needs it to see a later change of the model
     */
    protected function remember(\helper_plugin_aichat $aichat): void
    {
        $data = $aichat->getRunData();
        if (($data['embed used'] ?? '') !== '') return;
        $data['embed used'] = (string)$aichat->getEmbeddingModel();
        $aichat->setRunData($data);
    }

    protected function tryStore(\helper_plugin_aichat $aichat, string $id, int $number): bool
    {
        $this->swapWork($id);
        try {
            $this->store($aichat, $id, $number);
            return true;
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
            return false;
        } finally {
            $this->swapWork('');
        }
    }

    /**
     * A first index is only finished after its last page, any other one after each step
     */
    protected function mayFinish(\helper_plugin_aichat $aichat, array $result): bool
    {
        if ($result['next'] === null && !$result['stop']) return true;
        return $result['done'] > 0 && $this->isGrouped($aichat);
    }
}
