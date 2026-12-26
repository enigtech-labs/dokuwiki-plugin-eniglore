<?php

namespace dokuwiki\plugin\eniglore;

/**
 * Checks the settings of the wiki that the plugin needs. It changes nothing and asks no other server.
 */
class Setup
{
    /** Oldest versions that the plugin was tested with */
    protected const DOKUWIKI = '2026-07-14';
    protected const PHP = '8.2';
    protected const MCP = '2026-08-04';
    protected const AICHAT = '2026-08-27';

    public function __construct(protected string $namespace)
    {
    }

    /**
     * @return array[] name of the item => [value to show, name of the fix or '']
     */
    public function items(): array
    {
        global $conf;
        $wiki = getVersionData()['date'] ?? '';
        $runtime = getRuntimeVersions();
        $namespace = cleanID($this->namespace);
        $items = [
            'dokuwiki' => [$wiki, self::atLeast($wiki, self::DOKUWIKI) ? '' : 'dokuwiki'],
            'mcp' => $this->plugin('mcp', self::MCP),
            'aichat' => $this->plugin('aichat', self::AICHAT),
            'php' => [PHP_VERSION, version_compare(PHP_VERSION, self::PHP, '>=') ? '' : 'php'],
            // the name of the distribution is missing where PHP may not read it (open_basedir)
            'os' => [$runtime['dist'] ?? $runtime['os'], ''],
            'namespace' => [$namespace, $namespace === '' ? 'namespace' : ''],
            'useacl' => ['', $conf['useacl'] ? '' : 'useacl'],
            'remote' => ['', $conf['remote'] ? '' : 'remote'],
            'users' => ['', match (trim((string)$conf['remoteuser'])) {
                '!!not set!!' => 'users_none',
                '' => 'users_all',
                default => '',
            }],
        ];
        if ($namespace !== '' && $conf['useacl']) {
            $visitor = auth_aclcheck("$namespace:x", '', []);
            $items['guests'] = ['', $visitor >= AUTH_CREATE ? 'guests' : ''];
        }
        return $items;
    }

    protected function plugin(string $name, string $oldest): array
    {
        if (plugin_isdisabled($name)) return ['', $name];
        $date = confToHash(DOKU_PLUGIN . $name . '/plugin.info.txt')['date'] ?? '';
        return [$date, self::atLeast($date, $oldest) ? '' : $name];
    }

    /**
     * Compare dates like 2026-07-14 or 2026-07-14d
     */
    public static function atLeast(string $date, string $oldest): bool
    {
        return preg_match('/^\d{4}-\d\d-\d\d/', $date) && strcmp($date, $oldest) >= 0;
    }
}
