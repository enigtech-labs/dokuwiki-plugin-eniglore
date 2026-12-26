<?php

namespace dokuwiki\plugin\eniglore\test;

use dokuwiki\plugin\eniglore\IndexRun;
use dokuwiki\plugin\eniglore\Setup;
use dokuwiki\plugin\eniglore\Statistics;
use DokuWikiTest;

/**
 * The admin page and its button
 *
 * @group plugin_eniglore
 * @group plugins
 */
class AdminTest extends DokuWikiTest
{
    use WithAIChat {
        setUp as setUpAIChat;
    }

    protected $pluginsEnabled = ['eniglore', 'mcp', 'aichat', 'sqlite'];

    public function setUp(): void
    {
        self::setupDataDir();
        unset($GLOBALS['DOKU_PLUGINS']);
        $this->setUpAIChat();
        if (session_id() === '') session_id('test'); // without a session there is no token
        global $conf, $AUTH_ACL;
        $conf['remote'] = 1;
        $conf['remoteuser'] = '@agents, bob';
        $AUTH_ACL = ['* @ALL 1', '* @user 1', 'rag:* @user 4'];
        foreach (['wiki:syntax', 'wiki:dokuwiki', 'mailinglist', 'int:editandsavetest'] as $id) {
            @unlink(wikiFN($id)); // pages of DokuWiki's own tests
        }
    }

    protected function signIn(string $user, string ...$groups): void
    {
        global $INPUT, $USERINFO;
        $INPUT->server->set('REMOTE_USER', $user);
        $USERINFO = $user === '' ? null : ['name' => $user, 'mail' => "$user@example.org", 'grps' => $groups];
    }

    /** What the button gets, as [status, answer] */
    protected function ask(array $values, string $method = 'POST'): array
    {
        global $INPUT;
        $_POST = $values;
        $_REQUEST = $values;
        $user = $INPUT->server->str('REMOTE_USER');
        $INPUT = new \dokuwiki\Input\Input();
        $INPUT->server->set('REMOTE_USER', $user);
        $INPUT->server->set('REQUEST_METHOD', $method);
        $action = plugin_load('action', 'eniglore');
        return $action->answer();
    }

    public function testOnlyAdminsWithTheToken(): void
    {
        $admin = plugin_load('admin', 'eniglore');
        foreach ([['', []], ['agent', ['user']]] as [$user, $groups]) {
            $this->signIn($user, ...$groups);
            $this->assertFalse($admin->isAccessibleByCurrentUser());
            $this->assertSame([403, []], $this->ask(['op' => 'count', 'sectok' => getSecurityToken()]));
        }
        $this->signIn('boss', 'admin');
        $this->assertTrue($admin->isAccessibleByCurrentUser());
        $this->assertSame([403, []], $this->ask(['op' => 'count']));
        $this->assertSame([403, []], $this->ask(['op' => 'count', 'sectok' => 'x']));
        $this->assertSame([403, []], $this->ask(['op' => 'count', 'sectok' => getSecurityToken()], 'GET'));
        $this->assertSame(200, $this->ask(['op' => 'count', 'sectok' => getSecurityToken()])[0]);
        $this->assertSame([400, []], $this->ask(['op' => 'other', 'sectok' => getSecurityToken()]));
    }

    /** @return string[] the items that need attention, with the key of their fix */
    protected function problems(): array
    {
        global $conf;
        $problems = [];
        foreach ((new Setup($conf['plugin']['eniglore']['namespace'] ?? 'rag'))->items() as $key => [$value, $fix]) {
            if ($fix !== '') $problems[$key] = $fix;
        }
        return $problems;
    }

    public function testSetup(): void
    {
        global $conf, $AUTH_ACL, $plugin_controller;
        $good = $conf;
        $this->assertSame([], $this->problems());

        foreach (
            [
                [['remote' => 0], ['remote' => 'remote']],
                [['remoteuser' => '!!not set!!'], ['users' => 'users_none']],
                [['remoteuser' => ' '], ['users' => 'users_all']],
                [['useacl' => 0], ['useacl' => 'useacl']],
                [['plugin' => ['eniglore' => ['namespace' => ':']]], ['namespace' => 'namespace']],
            ] as [$change, $problem]
        ) {
            $conf = array_merge($good, $change);
            $this->assertSame($problem, $this->problems());
        }
        $conf = $good;
        $AUTH_ACL[] = 'rag:* @ALL 4';
        $this->assertSame(['guests' => 'guests'], $this->problems());
        array_pop($AUTH_ACL);
        $plugin_controller->disable('mcp');
        $plugin_controller->disable('aichat');
        $this->assertSame(['mcp' => 'mcp', 'aichat' => 'aichat'], $this->problems());
    }

    public function testOrder(): void
    {
        $items = (new Setup('rag'))->items();
        $this->assertSame(
            ['dokuwiki', 'mcp', 'aichat', 'php', 'os', 'namespace', 'useacl', 'remote', 'users', 'guests'],
            array_keys($items)
        );
        $this->assertNotSame('', $items['os'][0]);

        $this->signIn('boss', 'admin');
        preg_match_all('/<h2 id="(.*?)">(.*?)<\/h2>/', $this->html(), $headings);
        $this->assertSame(
            ['Setup', 'Connection', 'Embeddings', 'Notes', 'MCP usage', 'Latest notes'],
            $headings[2]
        );
        // the table of contents leads to these headings
        $toc = plugin_load('admin', 'eniglore')->getTOC();
        $this->assertSame($headings[2], array_column($toc, 'title'));
        $this->assertSame(array_map(static fn($id) => "#$id", $headings[1]), array_column($toc, 'link'));
    }

    /** @return string[][] the text of the cells of a table on the page */
    protected function table(string $class): array
    {
        $page = new \DOMDocument();
        @$page->loadHTML('<?xml encoding="utf-8"?>' . $this->html());
        $rows = [];
        foreach ((new \DOMXPath($page))->query("//table[contains(@class,'$class')]/tbody/tr") as $row) {
            $rows[] = array_map(static fn($cell) => trim($cell->textContent), iterator_to_array($row->childNodes));
        }
        return $rows;
    }

    public function testNotesByNamespace(): void
    {
        $this->signIn('boss', 'admin');
        $this->assertSame([['All', '0', '0', '']], $this->table('namespaces'));

        $files = ['rag:top' => 10, 'rag:zoo:ape' => 1000, 'rag:zoo:cage:lion' => 234, 'rag:2026:plan' => 5, 'ragged:x' => 7];
        $time = 1700000000;
        foreach ($files as $id => $size) {
            io_saveFile(wikiFN($id), str_repeat('x', $size));
            touch(wikiFN($id), $time += 86400);
            (new \dokuwiki\Search\Indexer())->addPage($id);
        }
        $this->assertSame([
            ['All', '4', '1,249', dformat(1700000000 + 4 * 86400)],
            ['(rag)', '1', '10', dformat(1700000000 + 86400)],
            ['2026', '1', '5', dformat(1700000000 + 4 * 86400)],
            ['zoo', '2', '1,234', dformat(1700000000 + 3 * 86400)],
        ], $this->table('namespaces'));
    }

    public function testUsage(): void
    {
        global $plugin_controller, $conf;
        $start = time();
        $this->signIn('boss', 'admin');
        $this->assertSame([
            ['plugin_eniglore_search', '0', '0', '0'],
            ['plugin_eniglore_get', '0', '0', '0'],
            ['plugin_eniglore_contribute', '0', '0', '0'],
        ], $this->table('usage'));

        $this->signIn('agent', 'user');
        $remote = plugin_load('remote', 'eniglore');
        $remote->search('giraffe');
        $remote->search('');
        $this->assertSame('created', $remote->contribute('zoo', 'Zoo', 'monkey')['outcome']);
        $this->assertSame('duplicate_ignored', $remote->contribute('zoo', 'Zoo', 'monkey')['outcome']);
        $this->assertSame('conflict', $remote->contribute('zoo', 'Zoo', 'ape')['outcome']);
        $remote->get('rag:zoo');
        $this->signIn('boss', 'admin');
        $this->assertSame([
            ['plugin_eniglore_search', '2', '1', '1'],
            ['plugin_eniglore_get', '1', '1', '0'],
            ['plugin_eniglore_contribute', '3', '2', '1'],
        ], $this->table('usage'));
        $since = Statistics::usage()[0];
        $this->assertTrue($since >= $start && $since <= time());

        // only the tool, the outcome and the day are stored
        $db = new \dokuwiki\plugin\sqlite\SQLiteDB('eniglore', DOKU_PLUGIN . 'eniglore/db/');
        $rows = $db->queryAll('SELECT * FROM counters WHERE topic = ? ORDER BY name', ['mcp.search']);
        $this->assertSame(['invalid_input', 'success'], array_column($rows, 'name'));
        $this->assertSame(['topic', 'name', 'day', 'value'], array_keys($rows[0]));
        $this->assertSame(['counters', 'opts'], array_column(
            $db->queryAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite%' ORDER BY name"),
            'name'
        ));
        // the counts of other days are added
        $db->exec("INSERT INTO counters (topic, name, day, value) VALUES ('mcp.get', 'success', '2026-01-01', 1200)");
        $this->assertSame('1,201', $this->table('usage')[1][1]);

        // a call does not fail because of the counter, and does not wait long for it
        $db->getPdo()->exec('BEGIN IMMEDIATE');
        $time = microtime(true);
        $this->assertSame('success', $remote->get('rag:zoo')['outcome']);
        $this->assertLessThan(3, microtime(true) - $time);
        $db->getPdo()->exec('ROLLBACK');
        unset($db);
        foreach (glob($conf['metadir'] . '/eniglore.sqlite3*') as $file) unlink($file);
        file_put_contents($conf['metadir'] . '/eniglore.sqlite3', str_repeat('broken', 1000));
        $this->assertSame('success', $remote->get('rag:zoo')['outcome']);
        $this->assertStringContainsString('The counts cannot be read', $this->html());
        $plugin_controller->disable('sqlite');
        $this->assertSame('success', $remote->get('rag:zoo')['outcome']);
        $this->assertStringContainsString('Calls are not counted', $this->html());
    }

    public function testVersions(): void
    {
        $this->assertTrue(Setup::atLeast('2026-07-14d', '2026-07-14'));
        $this->assertTrue(Setup::atLeast('2026-08-01', '2026-07-14'));
        $this->assertFalse(Setup::atLeast('2025-05-14b', '2026-07-14'));
        $this->assertFalse(Setup::atLeast('unknown', '2026-07-14'));
    }

    protected function html(): string
    {
        ob_start();
        try {
            plugin_load('admin', 'eniglore')->html();
        } finally {
            $html = ob_get_clean();
        }
        return $html;
    }

    public function testPage(): void
    {
        $this->signIn('eve<b>', 'user');
        for ($i = 1; $i <= 22; $i++) {
            // not saved through DokuWiki, which would correct the date
            io_saveFile(wikiFN("rag:note$i"), "====== Note $i ======\n\nzebra stripes savanna." . self::fill());
            touch(wikiFN("rag:note$i"), 1700000000 + $i);
            (new \dokuwiki\Search\Indexer())->addPage("rag:note$i");
        }
        $this->page('other:page', "====== Other ======\n\nharbour sailing." . self::fill());
        $this->embedAll();
        $this->page('rag:new', "====== <script>new</script> ======\n\nvolcano." . self::fill());
        $this->page('rag:tiny', 'x');

        $this->signIn('boss', 'admin');
        $html = $this->html();
        $this->assertStringContainsString(DOKU_URL . 'lib/plugins/mcp/mcp.php', $html);
        $this->assertStringContainsString('@agents, bob', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;new', $html);
        $this->assertStringNotContainsString('eve<b>', $html);

        $page = new \DOMDocument();
        @$page->loadHTML('<?xml encoding="utf-8"?>' . $html);
        [$status, $answer] = $this->ask(['op' => 'states', 'sectok' => getSecurityToken()]);
        $this->assertSame(200, $status);
        $rows = [];
        foreach ((new \DOMXPath($page))->query('//table[contains(@class,"notes")]/tbody/tr') as $row) {
            $cells = [];
            foreach ($row->getElementsByTagName('td') as $cell) $cells[] = trim($cell->textContent);
            $this->assertSame('unknown', $cells[3]);
            $cells[3] = $answer['states']->{$cell->getAttribute('data-number')};
            $rows[] = $cells;
        }
        $this->assertCount(20, $rows);
        $states = array_column($rows, 3, 0);
        $this->assertSame('waiting', $states['<script>new</script>']);
        $this->assertSame('skipped', $states['rag:tiny'] ?? $states['tiny']);
        $this->assertSame('done', $states['Note 22']);
        $this->assertSame(['Note 22', 'Note 21'], [$rows[2][0], $rows[3][0]]);
        $this->assertSame('eve<b>', array_column($rows, 2, 0)['<script>new</script>']);
        $this->assertStringContainsString('24', $html);
    }

    /** Pages for the index, one that AIChat leaves out, and one that does not exist any more */
    protected function pages(): void
    {
        $this->page('rag:zebra', "====== Zebra ======\n\nzebra stripes savanna." . self::fill());
        $this->page('rag:boat', "====== Boat ======\n\nharbour sailing anchor." . self::fill());
        $this->page('rag:short', 'short');
        $this->page('rag:sandbox:one', "====== Box ======\n\nsandbox castle." . self::fill());
        $this->page('rag:map', "====== Map ======\n\nstreet square bridge." . self::fill());
        $this->page('town:hall', "====== Hall ======\n\nnot a note." . self::fill());
        $this->page('rag:gone', "====== Gone ======\n\nvolcano magma crater." . self::fill());
    }

    /** Run until the end, each step only long enough for one page */
    protected function runAll(bool $write, float $seconds = 0): array
    {
        $sum = ['waiting' => 0, 'done' => 0, 'failed' => [], 'steps' => 0];
        $from = 0;
        do {
            $step = (new IndexRun('rag'))->step($from, $write, $seconds);
            $this->assertArrayNotHasKey('error', $step, json_encode($step));
            foreach (['waiting', 'done'] as $key) $sum[$key] += $step[$key];
            $sum['failed'] = array_merge($sum['failed'], $step['failed']);
            $sum['steps']++;
            $this->assertTrue($step['next'] === null || $step['next'] > $from);
            $from = $step['next'];
        } while ($from !== null && !$step['stop']);
        return $sum;
    }

    /** @return array page => [passages, are they grouped] */
    protected function index(): array
    {
        $db = new \dokuwiki\plugin\sqlite\SQLiteDB('aichat', DOKU_PLUGIN . 'aichat/db/');
        $index = [];
        foreach ($db->queryAll('SELECT page, chunk, cluster FROM embeddings ORDER BY page, id') as $row) {
            $index[$row['page']][] = [$row['chunk'], $row['cluster'] !== null];
        }
        return $index;
    }

    public function testSameIndexAsAIChat(): void
    {
        $this->pages();
        $run = $this->runAll(true);
        $this->assertSame([4, []], [$run['done'], $run['failed']]);
        $this->assertGreaterThan(4, $run['steps']);
        $mine = $this->index();
        $this->assertSame(['rag:boat', 'rag:gone', 'rag:map', 'rag:zebra'], array_keys($mine));

        plugin_load('helper', 'aichat')->getEmbeddings()->createNewIndex('/:(playground|sandbox)(:|$)/', '', true);
        $theirs = $this->index();
        $this->assertArrayHasKey('town:hall', $theirs); // the button leaves other pages alone
        unset($theirs['town:hall']);
        $this->assertSame($mine, $theirs);
    }

    public function testChangedAndDeletedPages(): void
    {
        $this->pages();
        $this->runAll(true);
        $this->assertSame([0, 0], [$this->runAll(false)['waiting'], $this->runAll(true)['done']]);

        $this->page('rag:boat', "====== Boat ======\n\nbicycle wheel." . self::fill());
        saveWikiText('rag:gone', '', 'delete');
        $before = $this->index();
        $this->assertSame(1, $this->runAll(false)['waiting']);
        $this->assertSame($before, $this->index());
        $this->assertSame(1, $this->runAll(true)['done']);
        $index = $this->index();
        $this->assertSame(['rag:boat', 'rag:map', 'rag:zebra'], array_keys($index));
        $this->assertStringContainsString('bicycle', $index['rag:boat'][0][0]);
        $this->assertTrue($index['rag:boat'][0][1]);
    }

    public function testStoppedFirstRunContinues(): void
    {
        $this->pages();
        $first = (new IndexRun('rag'))->step(0, true, 0);
        $this->assertSame(1, $first['done']);
        $this->assertNotNull($first['next']);
        // a note that is saved now must not group the passages of an unfinished index
        $note = plugin_load('remote', 'eniglore')->contribute('zoo', 'Zoo', 'monkey' . self::fill());
        $this->assertSame(['created', 'unavailable'], [$note['outcome'], $note['embedding']]);
        $this->assertSame(4, $this->runAll(true)['done']);
        foreach ($this->index() as $passages) $this->assertTrue($passages[0][1]);
    }

    public function testFailures(): void
    {
        $this->pages();
        $this->page('rag:bad', "====== Bad ======\n\nunembeddable." . self::fill());
        $this->page('rag:last', "====== Last ======\n\npiano violin." . self::fill());
        $run = $this->runAll(true, 10);
        $this->assertSame([['rag:bad'], 5], [$run['failed'], $run['done']]);
        foreach (['a', 'b', 'c'] as $n) $this->page("rag:x$n", "====== Bad ======\n\nunembeddable." . self::fill());
        $run = $this->runAll(true, 60);
        $this->assertSame([3, 1], [count($run['failed']), $run['steps']]);
        $this->assertStringNotContainsString('stand-in', json_encode($run));
    }

    public function testRequestThatWasEnded(): void
    {
        global $conf;
        $this->pages();
        // another request still works
        $file = fopen($conf['lockdir'] . '/eniglore-run.lock', 'c+');
        flock($file, LOCK_EX);
        $this->assertSame(['busy' => true], (new IndexRun('rag'))->step(0, true));
        $this->assertArrayNotHasKey('busy', (new IndexRun('rag'))->step(0, false));
        // the web server ends it: the lock is free and the page in work is still noted
        fwrite($file, 'rag:boat');
        fclose($file);
        $run = $this->runAll(true, 60);
        $this->assertSame([['rag:boat'], 3], [$run['failed'], $run['done']]);
        // the next run tries the page again
        $run = $this->runAll(true, 60);
        $this->assertSame([[], 1], [$run['failed'], $run['done']]);
    }

    public function testLargePageStartsARequest(): void
    {
        global $conf;
        $conf['plugin']['aichat']['chunkSize'] = 1500;
        $this->page('rag:zebra', "====== Zebra ======\n\nzebra stripes savanna." . self::fill());
        $this->page('rag:large', "====== Large ======\n\n" . str_repeat("harbour sailing anchor vessel.\n\n", 1700));
        $this->page('rag:boat', "====== Boat ======\n\nbicycle wheel." . self::fill());
        $first = (new IndexRun('rag'))->step(0, true, 60);
        $this->assertSame([1, 1], [$first['done'], $first['next']]);
        $second = (new IndexRun('rag'))->step(1, true, 60);
        $this->assertSame([2, null], [$second['done'], $second['next']]);
    }

    public function testRefused(): void
    {
        global $plugin_controller, $conf;
        $this->pages();
        $this->embedAll();
        $aichat = plugin_load('helper', 'aichat');
        $aichat->setRunData(['embed ran at' => 'now', 'embed used' => 'Other model']);
        $before = $this->index();
        $this->assertSame(['error' => 'other_model'], (new IndexRun('rag'))->step(0, true));
        $this->assertSame($before, $this->index());
        $this->assertSame('other_model', (new IndexRun('rag'))->health());

        $aichat->setRunData([]);
        $this->assertSame('no_index', (new IndexRun('rag'))->health());
        $this->embedAll();
        $this->assertSame('ok', (new IndexRun('rag'))->health());

        $plugin_controller->disable('aichat');
        $this->assertSame(['error' => 'no_aichat'], (new IndexRun('rag'))->step(0, false));
        $this->assertSame('no_aichat', (new IndexRun('rag'))->health());
        $this->assertStringContainsString('unknown', $this->html());
    }

    public function testStorageDown(): void
    {
        global $conf;
        $this->pages();
        $conf['plugin']['aichat'] += ['storage' => 'Qdrant', 'qdrant_baseurl' => 'http://127.0.0.1:9'];
        unset($GLOBALS['DOKU_PLUGINS']);
        $start = microtime(true);
        $this->html();
        $this->assertLessThan(2, microtime(true) - $start);
        // one round of AIChat's own retries, not one for each page
        $this->assertSame([], (new IndexRun('rag'))->states([0 => 'rag:zebra', 1 => 'rag:boat', 2 => 'rag:short']));
        $this->assertSame(['error' => 'failed'], (new IndexRun('rag'))->step(0, false));
        $this->assertLessThan(20, microtime(true) - $start);
    }

    public function testModelDown(): void
    {
        global $conf;
        $this->pages();
        $this->embedAll();
        $conf['plugin']['aichat']['ollama_apiurl'] = 'http://127.0.0.1:9/api';
        unset($GLOBALS['DOKU_PLUGINS']);
        $this->assertSame('failed', (new IndexRun('rag'))->health());
        $this->assertSame(['error' => 'failed'], (new IndexRun('rag'))->step(0, true));
        $this->assertArrayNotHasKey('error', (new IndexRun('rag'))->step(0, false));
    }

    public function testKeepsAIChatsOwnRecord(): void
    {
        $this->pages();
        $aichat = plugin_load('helper', 'aichat');
        $this->runAll(true);
        $this->assertSame(['embed used' => (string)$aichat->getEmbeddingModel()], $aichat->getRunData());
        $aichat->setRunData(['embed ran at' => 'yesterday', 'embed used' => (string)$aichat->getEmbeddingModel()]);
        $this->runAll(true);
        $this->assertSame('yesterday', $aichat->getRunData()['embed ran at']);
        $this->signIn('boss', 'admin');
        $this->assertStringContainsString('yesterday', $this->html());
    }
}
