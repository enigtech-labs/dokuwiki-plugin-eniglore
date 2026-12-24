<?php

namespace dokuwiki\plugin\eniglore;

use dokuwiki\ChangeLog\PageChangeLog;
use dokuwiki\Remote\AccessDeniedException;
use dokuwiki\Remote\ApiCore;
use dokuwiki\Remote\RemoteException;

/**
 * Read and write notes as the signed-in user
 */
class Notebook
{
    /** Longest text returned by get(), in bytes */
    protected const MAX_BYTES = 262144;

    /** @param string $namespace The namespace for new notes, as configured */
    public function __construct(protected string $namespace)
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

        $text = rawWiki($id);
        $size = strlen($text);
        $revision = $this->revision($id);
        $change = (new PageChangeLog($id))->getRevisionInfo($revision);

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
     * @throws Outcome
     */
    protected function save(string $id, string $key, string $title, string $text, int $base): array
    {
        clearstatcache();
        if (checklock($id)) throw $this->locked($id);

        $exists = page_exists($id);
        $current = $exists ? $this->revision($id) : null;
        if ($exists && rawWiki($id) === $text) return $this->saved('duplicate_ignored', $id, $title);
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
        return $this->saved($exists ? 'updated' : 'created', $id, $title);
    }

    protected function saved(string $outcome, string $id, string $title): array
    {
        $revision = $this->revision($id);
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
