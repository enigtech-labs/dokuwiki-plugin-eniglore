<?php

namespace dokuwiki\plugin\eniglore;

use dokuwiki\ChangeLog\PageChangeLog;
use dokuwiki\Remote\AccessDeniedException;
use dokuwiki\Remote\ApiCore;
use dokuwiki\Remote\RemoteException;
use dokuwiki\Search\Indexer;

/**
 * Read and write notes as the signed-in user
 */
class Notebook
{
    /** @var string[] pages of parts that the last contribute() deleted */
    public array $removed = [];

    /** Longest text returned by get(), in bytes */
    protected const MAX_BYTES = 262144;

    /**
     * @param string $namespace The namespace for new notes, as configured
     * @param \Closure|null $limit Gives the longest page in bytes; asked only for a long note
     */
    public function __construct(protected string $namespace, protected ?\Closure $limit = null)
    {
    }

    /**
     * Read a page
     *
     * @throws Outcome
     */
    public function get(mixed $identity): array
    {
        $id = is_string($identity) && strlen($identity) <= 255 ? cleanID($identity) : '';
        if ($id === '') throw new Outcome('invalid_input', 'identity must be a page id of 1 to 255 characters.');
        // one answer for both cases, so nobody can probe for hidden pages
        if (auth_quickaclcheck($id) < AUTH_READ || !page_exists($id)) {
            throw new Outcome('not_found', 'There is no such page, or you may not read it.');
        }

        $pages = $this->pages($id);
        $text = $this->text($pages);
        $size = strlen($text);
        $revision = $this->newest($pages);
        $change = (new PageChangeLog($this->changed($pages, $revision)))->getRevisionInfo($revision);

        return ['outcome' => 'success', 'knowledge' => [
            'identity' => $id,
            'title' => Note::title($id, $text),
            'content' => $this->cut($text),
            'revision' => $revision,
            'modifiedAt' => $this->time($revision),
            'author' => (string)($change['user'] ?? ''),
            'sizeBytes' => $size,
            'truncated' => $size > self::MAX_BYTES,
            'format' => Note::format($text),
        ]];
    }

    /**
     * Create or update a note
     *
     * @throws Outcome
     */
    public function contribute(mixed $key, mixed $title, mixed $content, mixed $source, mixed $baseRevision): array
    {
        global $conf;

        $namespace = cleanID($this->namespace);
        if ($namespace === '') {
            throw new Outcome('configuration_invalid', 'The namespace setting of the eniglore plugin is not valid.');
        }
        $id = Note::pageId($namespace, $key);
        $text = Note::text($title, $content, $source ?? '');
        $base = Note::number($baseRevision ?? 0, 'baseRevision', 0, PHP_INT_MAX);

        if (auth_quickaclcheck($id) < AUTH_CREATE) {
            throw new Outcome('forbidden', 'You may not write this note.');
        }

        // Compare and save as one step. PHP releases the lock when it ends, even after a crash.
        $mutex = fopen($conf['lockdir'] . '/eniglore.lock', 'c');
        if (!$mutex || !flock($mutex, LOCK_EX)) throw new \RuntimeException('Could not get the lock');
        try {
            return $this->save($id, $key, $title, $text, $base);
        } finally {
            fclose($mutex);
        }
    }

    /**
     * All notes, the latest first, for the admin page. This does not ask for permissions.
     *
     * @return array[] number in the page index => [id, date, size in bytes]
     */
    public function all(): array
    {
        $namespace = cleanID($this->namespace);
        if ($namespace === '') return [];
        $notes = [];
        $pages = (new Indexer())->getAllPages(true);
        foreach ($pages as $number => $id) {
            if (!str_starts_with($id, "$namespace:")) continue;
            $notes[$number] = ['id' => $id, 'date' => $this->revision($id), 'size' => (int)filesize(wikiFN($id))];
        }
        // parts are no notes of their own, but a long note is as new as its newest part and as large as all
        $numbers = array_flip(array_intersect_key($pages, $notes));
        foreach (array_keys($notes) as $number) {
            $parent = $numbers[Parts::parent($pages[$number]) ?? ''] ?? null;
            if ($parent === null || (int)substr($pages[$number], -2) > Parts::count(rawWiki($pages[$parent]))) continue;
            $notes[$parent]['date'] = max($notes[$parent]['date'], $notes[$number]['date']);
            $notes[$parent]['size'] += $notes[$number]['size'];
            unset($notes[$number]);
        }
        uasort($notes, static fn($a, $b) => $b['date'] <=> $a['date']);
        return $notes;
    }

    /**
     * Number of notes, their size and the latest change, for each namespace directly below the one for notes
     *
     * @param array[] $notes from all()
     * @return array[] namespace, '' for notes in none => [number, size in bytes, date]
     */
    public function namespaces(array $notes): array
    {
        $start = strlen(cleanID($this->namespace)) + 1;
        $namespaces = [];
        foreach ($notes as ['id' => $id, 'date' => $date, 'size' => $size]) {
            $name = (string)strstr(substr($id, $start), ':', true);
            [$count, $sum, $latest] = $namespaces[$name] ?? [0, 0, 0];
            $namespaces[$name] = [$count + 1, $sum + $size, max($latest, $date)];
        }
        ksort($namespaces, SORT_STRING);
        return $namespaces;
    }

    /**
     * The latest notes with title and author
     *
     * @param array[] $notes from all()
     */
    public function latest(array $notes, int $limit): array
    {
        $latest = array_slice($notes, 0, $limit, true);
        foreach ($latest as $number => ['id' => $id, 'date' => $date]) {
            $change = (new PageChangeLog($this->changed($this->pages($id), $date)))->getRevisionInfo($date);
            $latest[$number]['title'] = Note::title($id, rawWiki($id));
            $latest[$number]['author'] = (string)($change['user'] ?? '');
        }
        return $latest;
    }

    /**
     * The pages of a note: its own and, for a long note, its parts
     *
     * @return string[] page ids
     */
    public function pages(string $id): array
    {
        $pages = [$id];
        $count = page_exists($id) ? Parts::count(rawWiki($id)) : 0;
        for ($i = 1; $i <= $count; $i++) {
            $part = Parts::pageId($id, $i);
            // somebody deleted a part: show what is there, not half a note
            if (!page_exists($part) || auth_quickaclcheck($part) < AUTH_READ) return [$id];
            $pages[] = $part;
        }
        return $pages;
    }

    protected function text(array $pages): string
    {
        $texts = array_map(rawWiki(...), $pages);
        return count($texts) === 1 ? $texts[0] : Parts::join($texts);
    }

    /**
     * @return string the page of a note that has this revision
     */
    protected function changed(array $pages, int $revision): string
    {
        return $pages[(int)array_search($revision, array_map($this->revision(...), $pages), true)];
    }

    protected function newest(array $pages): int
    {
        return max(array_map($this->revision(...), $pages));
    }

    /**
     * @throws Outcome
     */
    protected function save(string $id, string $key, string $title, string $text, int $base): array
    {
        clearstatcache();
        if (checklock($id)) throw $this->locked($id);
        $parent = Parts::parent($id);
        if ($parent !== null && Parts::count(rawWiki($parent)) > 0) {
            throw new Outcome('invalid_input', "This is a part of the note $parent. Read and change that note.");
        }

        $exists = page_exists($id);
        $pages = $this->pages($id);
        $current = $exists ? $this->newest($pages) : null;
        if ($exists && $this->text($pages) === $text) return $this->saved('duplicate_ignored', $id, $title);
        if ($base !== (int)$current) {
            throw new Outcome(
                'conflict',
                $exists
                    ? 'Not saved: the page exists and baseRevision is not its current revision. Read the page, ' .
                      'merge your change, and send it again with that revision as baseRevision.'
                    : 'Not saved: the page does not exist. Send it without baseRevision to create it.',
                ['identity' => $id, 'revision' => $current]
            );
        }

        $limit = strlen($text) > Parts::SMALL && $this->limit ? ($this->limit)() : PHP_INT_MAX;
        $texts = Parts::split($text, $limit);
        $old = $this->parts($id);
        if (count($texts) > 1 || $old) {
            $this->checkParts($id, $texts, $old);
            // the revision of a note in parts is its newest page, so each change needs a later second
            while (time() <= $current) usleep(50000);
        }
        // the index page last: until then the old revision is valid, so the agent can send it again
        for ($i = count($texts) - 1; $i > 0; $i--) $this->write(Parts::pageId($id, $i), $texts[$i], $key);
        $this->write($id, $texts[0], $key);
        foreach ($old as $number => $part) {
            if ($number < count($texts)) continue;
            $this->write($part, '', $key);
            $this->removed[] = $part;
        }
        return $this->saved($exists ? 'updated' : 'created', $id, $title);
    }

    /**
     * @return string[] all parts below a note by their number, also those left from an earlier text
     */
    public function parts(string $id): array
    {
        $parts = [];
        foreach (glob(dirname(wikiFN("$id:x")) . '/part-[0-9][0-9].txt') ?: [] as $file) {
            $number = (int)substr($file, -6, 2);
            $part = Parts::pageId($id, $number);
            if (Parts::isPart(rawWiki($part))) $parts[$number] = $part;
        }
        return $parts;
    }

    /**
     * Find reasons against saving the parts before the first one is saved
     *
     * @throws Outcome
     */
    protected function checkParts(string $id, array $texts, array $old): void
    {
        if (checkwordblock(implode("\n", $texts))) {
            throw new Outcome('invalid_input', 'The wiki blocks a word or address in this text.');
        }
        $ids = $old;
        for ($i = 1; $i < count($texts); $i++) $ids[$i] = Parts::pageId($id, $i);
        foreach ($ids as $number => $part) {
            if (auth_quickaclcheck($part) < AUTH_CREATE) {
                throw new Outcome('forbidden', 'This note is long, and you may not write the pages for its parts.');
            }
            if (checklock($part)) throw $this->locked($part);
            if (page_exists($part) && !isset($old[$number])) {
                throw new Outcome('conflict', "Not saved: the page $part exists and is not a part of this note.", [
                    'identity' => $part,
                ]);
            }
        }
    }

    /**
     * @throws Outcome
     */
    protected function write(string $id, string $text, string $key): void
    {
        if (page_exists($id) && rawWiki($id) === $text) return;
        try {
            (new ApiCore())->savePage($id, $text, "EnigLore: $key");
        } catch (AccessDeniedException) {
            throw new Outcome('forbidden', 'You may not write this note.');
        } catch (RemoteException $e) {
            throw match ($e->getCode()) {
                133 => $this->locked($id),
                134 => new Outcome('invalid_input', 'The wiki blocks a word or address in this text.'),
                default => $e,
            };
        }

        clearstatcache();
        // another plugin can stop a save without an error
        if (rawWiki($id) !== $text) throw new \RuntimeException("The page $id was not saved");
    }

    protected function saved(string $outcome, string $id, string $title): array
    {
        clearstatcache();
        $revision = $this->newest($this->pages($id));
        return ['outcome' => $outcome, 'knowledge' => [
            'identity' => $id,
            'title' => $title,
            'revision' => $revision,
            'modifiedAt' => $this->time($revision),
        ]];
    }

    protected function locked(string $id): Outcome
    {
        return new Outcome('conflict', 'Not saved: another user is editing the page. Try again later.', [
            'identity' => $id,
        ]);
    }

    protected function revision(string $id): int
    {
        return (int)filemtime(wikiFN($id));
    }

    protected function time(int $revision): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $revision);
    }

    /**
     * Cut a text to the size limit without breaking a character
     */
    protected function cut(string $text): string
    {
        if (strlen($text) <= self::MAX_BYTES) return $text;
        $end = self::MAX_BYTES;
        while ($end > 0 && (ord($text[$end]) & 0xC0) === 0x80) $end--;
        return substr($text, 0, $end);
    }
}
