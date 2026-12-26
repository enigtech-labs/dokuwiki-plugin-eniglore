<?php

namespace dokuwiki\plugin\eniglore;

use dokuwiki\ErrorHandler;
use dokuwiki\plugin\sqlite\SQLiteDB;

/**
 * Counts how often the tools are called, for the admin page
 *
 * Only the tool, the outcome and the day are stored: no user, no page and no text. Needs the sqlite
 * plugin; without it nothing is counted.
 */
class Statistics
{
    /** The tools, in the order of the admin page */
    protected const TOOLS = ['search', 'get', 'contribute'];

    /** Outcomes that are no errors */
    protected const GOOD = ['success', 'created', 'updated', 'duplicate_ignored'];

    /**
     * Count a call. A failure is logged and never reaches the caller.
     */
    public static function count(string $tool, string $outcome): void
    {
        if (plugin_isdisabled('sqlite')) return;
        try {
            self::db()->query(
                'INSERT INTO counters (topic, name, day, value) VALUES (?, ?, ?, 1)
                 ON CONFLICT (topic, name, day) DO UPDATE SET value = value + 1',
                ["mcp.$tool", $outcome, gmdate('Y-m-d')]
            )->closeCursor();
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
        }
    }

    /**
     * @return array|null [time of the start, tool => [calls, successes, errors]]; null when it cannot be read
     */
    public static function usage(): ?array
    {
        if (plugin_isdisabled('sqlite')) return null;
        try {
            $db = self::db();
            $tools = [];
            foreach (self::TOOLS as $tool) {
                $outcomes = $db->queryKeyValueList(
                    'SELECT name, SUM(value) FROM counters WHERE topic = ? GROUP BY name',
                    ["mcp.$tool"]
                );
                $calls = (int)array_sum($outcomes);
                $good = (int)array_sum(array_intersect_key($outcomes, array_flip(self::GOOD)));
                $tools[$tool] = [$calls, $good, $calls - $good];
            }
            return [(int)$db->getOpt('counting since'), $tools];
        } catch (\Throwable $e) {
            ErrorHandler::logException($e);
            return null;
        }
    }

    protected static function db(): SQLiteDB
    {
        $db = new SQLiteDB('eniglore', DOKU_PLUGIN . 'eniglore/db/');
        $db->getPdo()->setAttribute(\PDO::ATTR_TIMEOUT, 1); // a busy database must not hold up a call
        return $db;
    }
}
