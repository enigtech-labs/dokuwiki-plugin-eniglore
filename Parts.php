<?php

namespace dokuwiki\plugin\eniglore;

use dokuwiki\Utf8\PhpString;

/**
 * Splits a long note into pages: an index page under the note's name, and parts below it
 *
 * AIChat has room for 100 passages for each page. More of them overwrite those of the next page.
 */
class Parts
{
    /** Longest page in bytes for passages of PASSAGE tokens: also with Chinese text below 100 passages */
    protected const BYTES = 131072;
    protected const PASSAGE = 1500;

    /** AIChat begins a passage with up to so many tokens of the one before */
    protected const OVERLAP = 200;

    /** Notes up to this size are never split */
    public const SMALL = 8192;

    protected const MARK = '/\A.*\n# .*\n\nThis note is stored in (\d{1,2}) parts,/';

    public static function pageId(string $id, int $number): string
    {
        return sprintf('%s:part-%02d', $id, $number);
    }

    /**
     * @return string|null the note that a page id with the form of a part belongs to
     */
    public static function parent(string $id): ?string
    {
        return preg_match('/\A(.+):part-\d\d\z/', $id, $match) ? $match[1] : null;
    }

    /**
     * @return int number of parts that an index page names, 0 for any other page
     */
    public static function count(string $text): int
    {
        return preg_match(self::MARK, $text, $match) ? (int)$match[1] : 0;
    }

    public static function isPart(string $text): bool
    {
        return (bool)preg_match('/ \(part \d+ of \d+\)\z/', Note::heading($text) ?? '');
    }

    /**
     * The longest page in bytes
     *
     * @param int $passage Highest number of tokens in a passage
     */
    public static function limit(int $passage): int
    {
        return max(self::SMALL, (int)(self::BYTES * min(1, ($passage - self::OVERLAP) / (self::PASSAGE - self::OVERLAP))));
    }

    /**
     * @return string[] the index page and then the parts, or only the text when it is short enough
     */
    public static function split(string $text, int $limit): array
    {
        if (strlen($text) <= $limit) return [$text];
        [$type, $heading, , $rest] = explode("\n", $text, 4);

        $slices = [];
        $budget = $limit - strlen("$type\n$heading (part 99 of 99)\n\n");
        while (strlen($rest) > $budget) {
            $end = self::cut($rest, $budget);
            $slices[] = substr($rest, 0, $end);
            $rest = substr($rest, $end);
        }
        $slices[] = $rest;

        $count = count($slices);
        $index = "$type\n$heading\n\nThis note is stored in $count parts, because it is long. " .
            "The get tool returns the whole text.\n\n| Part | Begins with |\n|---|---|\n";
        $pages = [];
        foreach ($slices as $i => $slice) {
            $first = PhpString::substr(trim(explode("\n", ltrim($slice), 2)[0]), 0, 100);
            $index .= sprintf("| part-%02d | %s |\n", $i + 1, str_replace('|', '\|', $first));
            $pages[] = "$type\n$heading (part " . ($i + 1) . " of $count)\n\n$slice";
        }
        return [$index, ...$pages];
    }

    /**
     * Put the text together again
     *
     * @param string[] $pages the index page and then the parts
     */
    public static function join(array $pages): string
    {
        [$type, $heading] = explode("\n", $pages[0], 3);
        $text = "$type\n$heading\n\n";
        foreach (array_slice($pages, 1) as $page) $text .= explode("\n", $page, 4)[3] ?? '';
        return $text;
    }

    /**
     * Find the best place to cut: before a heading, else after an empty line, else after a line
     *
     * The first quarter is not used, so that no part gets very short.
     */
    protected static function cut(string $text, int $budget): int
    {
        $places = ['heading' => 0, 'empty' => 0, 'line' => 0];
        $fence = '';
        $empty = false;
        for ($start = 0; $start <= $budget; $start = $next) {
            $end = strpos($text, "\n", $start);
            $next = $end === false ? strlen($text) : $end + 1;
            $line = substr($text, $start, min($next, $start + 20) - $start);
            $late = $start > $budget / 4;
            if ($start > 0) $places['line'] = $start;
            if ($late && $empty) $places['empty'] = $start;
            if (preg_match('/\A {0,3}(```|~~~)/', $line, $match)) {
                if ($fence === '') {
                    $fence = $match[1];
                } elseif ($fence === $match[1]) {
                    $fence = '';
                }
            } elseif ($late && $fence === '' && preg_match('/\A#{1,6}(\s|\z)/', $line)) {
                $places['heading'] = $start;
            }
            $empty = trim($line) === '';
            if ($end === false) break;
        }
        $place = $places['heading'] ?: $places['empty'] ?: $places['line'];
        if ($place) return $place;
        // one very long line: not in the middle of a character
        for ($place = $budget; (ord($text[$place]) & 0xC0) === 0x80; $place--);
        return $place;
    }
}
