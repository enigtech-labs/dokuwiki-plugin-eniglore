<?php

namespace dokuwiki\plugin\eniglore\test;

use DokuWikiTest;

/**
 * Get and contribute, through the remote methods
 *
 * @group plugin_eniglore
 * @group plugins
 */
class NotebookTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['eniglore'];

    /** @var \remote_plugin_eniglore */
    protected $remote;

    public function setUp(): void
    {
        parent::setUp();
        global $conf, $AUTH_ACL, $INPUT, $USERINFO;
        $conf['useacl'] = 1;
        $conf['superuser'] = '@admin';
        $AUTH_ACL = [
            '*           @ALL   0',
            '*           @user  1',
            'rag:*       @user  4',
            'rag:locked:* @user 2',
            'secret:*    @user  0',
        ];
        $INPUT->server->set('REMOTE_USER', 'agent');
        $USERINFO = ['name' => 'Agent', 'mail' => 'agent@example.org', 'grps' => ['user']];
        $this->remote = plugin_load('remote', 'eniglore');
    }

    public function testCreateUpdateDuplicate(): void
    {
        $new = $this->remote->contribute('test/one', 'One', 'First', 'src');
        $this->assertSame('created', $new['outcome']);
        $this->assertSame('rag:test:one', $new['knowledge']['identity']);
        $this->assertSame("<!DOCTYPE markdown>\n# One\n\nFirst\n\n---\nSource: src\n", rawWiki('rag:test:one'));

        $read = $this->remote->get('rag:test:one');
        $this->assertSame('success', $read['outcome']);
        $note = $read['knowledge'];
        $this->assertSame($new['knowledge']['revision'], $note['revision']);
        $this->assertSame(rawWiki('rag:test:one'), $note['content']);
        $this->assertSame(['One', 'agent', 'markdown', false], [
            $note['title'], $note['author'], $note['format'], $note['truncated'],
        ]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $note['modifiedAt']);

        // sending the page back unchanged
        $same = $this->remote->contribute('test/one', 'One', $note['content'], 'src');
        $this->assertSame('duplicate_ignored', $same['outcome']);
        $this->assertSame($note['revision'], $same['knowledge']['revision']);

        // at once, so in the same second as the creation
        $up = $this->remote->contribute('test/one', 'One', 'Second', '', $note['revision']);
        $this->assertSame('updated', $up['outcome']);
        $this->assertGreaterThan($note['revision'], $up['knowledge']['revision']);
        $this->assertStringContainsString('First', rawWiki('rag:test:one', $note['revision']));
        $log = (new \dokuwiki\ChangeLog\PageChangeLog('rag:test:one'))->getRevisionInfo($up['knowledge']['revision']);
        $this->assertSame(['agent', 'EnigLore: test/one'], [$log['user'], $log['sum']]);
    }

    public function testConflicts(): void
    {
        $gone = $this->remote->contribute('test/two', 'Two', 'Text', '', 12345);
        $this->assertSame('conflict', $gone['outcome']);
        $this->assertNull($gone['knowledge']['revision']);
        $this->assertFalse(page_exists('rag:test:two'));

        $rev = $this->remote->contribute('test/two', 'Two', 'Text')['knowledge']['revision'];
        foreach ([0, $rev - 1, $rev + 1] as $base) {
            $result = $this->remote->contribute('test/two', 'Two', 'Other', '', $base);
            $this->assertSame('conflict', $result['outcome']);
            $this->assertSame($rev, $result['knowledge']['revision']);
        }
        $this->assertStringContainsString('Text', rawWiki('rag:test:two'));
    }

    public function testLock(): void
    {
        global $INPUT;
        $INPUT->server->set('REMOTE_USER', 'human');
        lock('rag:test:three');
        $INPUT->server->set('REMOTE_USER', 'agent');
        $this->assertSame('conflict', $this->remote->contribute('test/three', 'T', 'Text')['outcome']);
        $this->assertFalse(page_exists('rag:test:three'));

        @unlink(wikiLockFN('rag:test:three'));
        lock('rag:test:three');
        $this->assertSame('created', $this->remote->contribute('test/three', 'T', 'Text')['outcome']);
    }

    public function testPermissions(): void
    {
        global $INPUT, $USERINFO;
        // edit without create is not enough, and an existing page is not revealed
        saveWikiText('rag:locked:here', 'x', 'x');
        foreach (['locked/here', 'locked/new'] as $key) {
            $result = $this->remote->contribute($key, 'T', 'Text');
            $this->assertSame('forbidden', $result['outcome']);
            $this->assertArrayNotHasKey('knowledge', $result);
        }
        $INPUT->server->set('REMOTE_USER', '');
        $USERINFO = null;
        $this->assertSame('forbidden', $this->remote->contribute('test/four', 'T', 'Text')['outcome']);
        $this->assertFalse(page_exists('rag:test:four'));
    }

    public function testNamespaceSetting(): void
    {
        global $conf;
        $conf['plugin']['eniglore']['namespace'] = 'secret';
        $remote = plugin_load('remote', 'eniglore', true);
        $this->assertSame('forbidden', $remote->contribute('a', 'T', 'Text')['outcome']);
        $conf['plugin']['eniglore']['namespace'] = ' : ';
        $remote = plugin_load('remote', 'eniglore', true);
        $this->assertSame('configuration_invalid', $remote->contribute('a', 'T', 'Text')['outcome']);
    }

    public function testMissingAndForbiddenLookTheSame(): void
    {
        global $conf;
        saveWikiText('secret:page', 'hidden', 'x');
        io_saveFile($conf['datadir'] . '/rag/_template.txt', 'a template');
        $missing = $this->remote->get('rag:nothing');
        $this->assertSame('not_found', $missing['outcome']);
        $this->assertSame($missing, $this->remote->get('secret:page'));
    }

    public function testLimits(): void
    {
        $long = str_repeat('ä', 65536);
        $this->assertSame('created', $this->remote->contribute('max', str_repeat('t', 512), $long)['outcome']);
        $bad = [
            ['k', '', 'x'], ['k', "a\nb", 'x'], ['k', str_repeat('t', 513), 'x'], ['k', 'T', " \n"],
            ['k', 'T', $long . 'x'], ['k', 'T', 'x', "a\nb"], ['k', 'T', 'x', str_repeat('s', 1025)],
            ['k', 'T', 'x', '', -1], ['k', 'T', 'x', '', 'abc'], ['k', ['T'], 'x'], ['k', 'T', 5],
        ];
        foreach ($bad as $args) {
            $this->assertSame('invalid_input', $this->remote->contribute(...$args)['outcome'], json_encode($args));
        }
        foreach (['', ':', str_repeat('a', 256), 3] as $identity) {
            $this->assertSame('invalid_input', $this->remote->get($identity)['outcome']);
        }
        $this->assertFalse(page_exists('rag:k'));
    }

    public function testLongPageIsCut(): void
    {
        saveWikiText('rag:long', 'x' . str_repeat('ä', 200000), 'x');
        $note = $this->remote->get('rag:long')['knowledge'];
        $this->assertTrue($note['truncated']);
        $this->assertSame(400001, $note['sizeBytes']);
        $this->assertSame(262143, strlen($note['content']));
        $this->assertTrue(\dokuwiki\Utf8\Clean::isUtf8($note['content']));
        $this->assertSame('dokuwiki', $note['format']);
        $this->assertSame('rag:long', $note['title']);
    }

    public function testBlockedWord(): void
    {
        global $conf, $INFO, $USERINFO;
        $conf['usewordblock'] = 1;
        $INFO = ['userinfo' => $USERINFO]; // DokuWiki reads this without checking that it exists
        $result = $this->remote->contribute('spam', 'T', 'See https://cheap-xanax.example/x');
        $this->assertSame('invalid_input', $result['outcome']);
        $this->assertFalse(page_exists('rag:spam'));
    }

    public function testUnexpectedErrorIsHidden(): void
    {
        $remote = new class extends \remote_plugin_eniglore {
            protected function notebook()
            {
                throw new \RuntimeException('secret /var/path');
            }
        };
        foreach ([$remote->get('a'), $remote->contribute('a', 'T', 'x')] as $result) {
            $this->assertSame('failed', $result['outcome']);
            $this->assertStringNotContainsString('secret', json_encode($result));
        }
    }

    public function testNothingRunsByItself(): void
    {
        $root = dirname(__DIR__);
        foreach (['cli', 'syntax', 'helper'] as $type) {
            $this->assertFileDoesNotExist("$root/$type.php");
            $this->assertDirectoryDoesNotExist("$root/$type");
        }
        // only answers the admin page and helps while a note is embedded, nothing on a page visit
        $events = new class extends \dokuwiki\Extension\EventHandler {
            public array $names = [];

            public function __construct()
            {
            }

            public function register_hook($event, $advise, $obj, $method, $param = null, $seq = 0)
            {
                $this->names[] = $event;
            }
        };
        plugin_load('action', 'eniglore')->register($events);
        $this->assertSame(['AJAX_CALL_UNKNOWN', 'INDEXER_PAGE_ADD'], $events->names);
        foreach (glob("$root/*.php") as $file) {
            $this->assertDoesNotMatchRegularExpression('#https?://|HTTPClient|curl_|exec\(#', php_strip_whitespace($file));
        }
    }
}
