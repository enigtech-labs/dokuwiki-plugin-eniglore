<?php

namespace dokuwiki\plugin\eniglore;

use dokuwiki\Utf8\PhpString;

/**
 * Rules for the name and the text of a note
 *
 * A note is a Markdown page: a type line, the title as heading, the content and, if there is one,
 * the source. Other tools write the same format, so changing it here breaks updates between them.
 */
class Note
{
    protected const TYPE = '<!DOCTYPE markdown>';

    /**
     * Get the page a key belongs to
     *
     * @throws Outcome when DokuWiki would store the page under another name
     */
    public static function pageId(string $namespace, mixed $key): string
    {
        $id = $namespace . ':' . (is_string($key) ? strtr($key, '/', ':') : '');
        if (
            !is_string($key) || strlen($key) > 128 ||
            !preg_match('#\A[a-z0-9_./-]+\z#', $key) || cleanID($id) !== $id
        ) {
            throw new Outcome('invalid_input', 'idempotencyKey must have 1 to 128 characters of a-z 0-9 - _ . and ' .
                '"/" between parts. Each part must start and end with a letter or digit.');
        }
        return $id;
    }

    /**
     * Build the page text
     *
     * A frame that was copied from the page is removed first, so a page text can be sent back.
     */
    public static function text(mixed $title, mixed $content, mixed $source): string
    {
        self::check($title, 'title', 1, 512, true);
        self::check($content, 'content', 1, 65536);
        self::check($source, 'sourceReference', 0, 1024, true);

        $content = preg_replace('/\r\n?/', "\n", $content);
        $frame = '/\A(?:' . preg_quote(self::TYPE, '/') . '\n+)?(?:# ' . preg_quote($title, '/') . '(?:\n+|\z))?/';
        $content = preg_replace($frame, '', $content);
        $content = rtrim($content, "\n");
        $last = strrpos("\n$content", "\n---\nSource: ");
        if ($last !== false && !str_contains(substr($content, $last + 4), "\n")) {
            $content = rtrim(substr($content, 0, $last), "\n");
        }
        if (trim($content) === '') throw new Outcome('invalid_input', 'content must not be empty.');

        $text = self::TYPE . "\n# $title\n\n$content\n";
        if ($source !== '') $text .= "\n---\nSource: $source\n";
        return $text;
    }

    public static function format(string $text): string
    {
        return str_starts_with($text, self::TYPE . "\n") ? 'markdown' : 'dokuwiki';
    }

    /**
     * Get the title of a Markdown note
     *
     * @return string|null null when the text is not Markdown or has no heading
     */
    public static function heading(string $text): ?string
    {
        if (self::format($text) !== 'markdown') return null;
        return preg_match('/^# (.*\S)/m', $text, $match) ? $match[1] : null;
    }

    /**
     * Get the best title for a page: the note's own, the wiki's, or the page name
     */
    public static function title(string $id, string $text): string
    {
        return self::heading($text) ?? (p_get_first_heading($id) ?: $id);
    }

    /**
     * Check a text argument
     *
     * @throws Outcome when it breaks a rule
     */
    public static function check(mixed $value, string $name, int $min, int $max, bool $oneLine = false): void
    {
        if (
            !is_string($value) || PhpString::strlen($value) > $max || PhpString::strlen(trim($value)) < $min ||
            ($oneLine && preg_match('/\R/u', $value))
        ) {
            throw new Outcome('invalid_input', "$name must have $min to $max characters" .
                ($oneLine ? ' on one line.' : '.'));
        }
    }

    /**
     * Read a whole number. Some clients send numbers as text.
     *
     * @throws Outcome when it is no number or out of range
     */
    public static function number(mixed $value, string $name, int $min, int $max): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($number === false || is_bool($value)) {
            throw new Outcome('invalid_input', "$name must be a whole number from $min" .
                ($max === PHP_INT_MAX ? '.' : " to $max."));
        }
        return $number;
    }
}
