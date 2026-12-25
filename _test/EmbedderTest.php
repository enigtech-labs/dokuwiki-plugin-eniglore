<?php

namespace dokuwiki\plugin\eniglore\test;

use dokuwiki\plugin\eniglore\Embedder;
use DokuWikiTest;

/**
 * Embedding a note while it is saved
 *
 * @group plugin_eniglore
 * @group plugins
 */
class EmbedderTest extends DokuWikiTest
{
    use WithAIChat {
        setUp as setUpAIChat;
    }

    protected $pluginsEnabled = ['eniglore', 'aichat', 'sqlite'];

    /** @var \remote_plugin_eniglore */
    protected $remote;

    public function setUp(): void
    {
        self::setupDataDir(); // the index of the test before
        unset($GLOBALS['DOKU_PLUGINS']);
        $this->setUpAIChat();
        global $AUTH_ACL;
        $AUTH_ACL = ['* @ALL 0', '* @user 1', 'rag:* @user 4', 'secret:* @ALL 0', 'secret:* @user 1'];
        $this->remote = plugin_load('remote', 'eniglore');
        $this->page('rag:boat', "====== Boat ======\n\nharbour sailing anchor vessel." . self::fill());
    }

    protected function write(string $key, string $content, int $base = 0): array
    {
        return $this->remote->contribute($key, 'Note', $content . self::fill(), '', $base);
    }

    /** @return string[] pages that a search by meaning finds */
    protected function similar(string $query): array
    {
        $found = $this->remote->search($query, 25);
        return $found['source'] === 'semantic' ? array_column($found['results'], 'identity') : [];
    }

    /** @return string[] the passages of a page in AIChat's index */
    protected function passages(string $id): array
    {
        $chunks = plugin_load('helper', 'aichat')->getStorage()->getPageChunks($id, 0);
        return array_map(static fn($chunk) => $chunk->getText(), $chunks);
    }

    public function testNewAndChangedNoteAreFoundAtOnce(): void
    {
        $this->embedAll();
        $new = $this->write('zoo', 'zebra stripes savanna');
        $this->assertSame(['created', 'done'], [$new['outcome'], $new['embedding']]);
        $this->assertSame(['rag:zoo'], $this->similar('zebra stripes savanna'));

        // at once, so in the same second
        $changed = $this->write('zoo', 'volcano magma crater', $new['knowledge']['revision']);
        $this->assertSame(['updated', 'done'], [$changed['outcome'], $changed['embedding']]);
        $this->assertSame(['rag:zoo'], $this->similar('volcano magma crater'));
        $this->assertNotContains('rag:zoo', $this->similar('zebra stripes savanna'));
        $this->assertSame(['rag:boat'], $this->similar('harbour sailing anchor vessel'));
    }

    public function testAIChatsCommandKeepsTheNote(): void
    {
        touch(wikiFN('rag:boat'), time() - 5); // AIChat itself needs a second between saving and embedding
        $this->embedAll();
        $this->write('zoo', 'zebra stripes savanna');
        $before = $this->passages('rag:zoo');
        $run = (new \dokuwiki\plugin\eniglore\IndexRun('rag'))->step(0, false);
        $this->assertSame([0, null], [$run['waiting'], $run['next']]);
        $this->embedAll();
        $this->assertSame($before, $this->passages('rag:zoo'));
        $this->assertSame(['rag:zoo'], $this->similar('zebra stripes savanna'));
    }

    public function testModelDown(): void
    {
        global $conf;
        $this->embedAll();
        $works = $conf['plugin']['aichat']['ollama_apiurl'];
        $this->fresh('http://127.0.0.1:9/api');
        $new = $this->write('zoo', 'zebra stripes savanna');
        $this->assertSame(['created', 'failed'], [$new['outcome'], $new['embedding']]);
        $this->assertStringContainsString('zebra', rawWiki('rag:zoo'));
        $this->assertStringNotContainsString('127.0.0.1', json_encode($new));

        $this->fresh($works);
        $again = $this->write('zoo', 'zebra stripes savanna');
        $this->assertSame(['duplicate_ignored', 'done'], [$again['outcome'], $again['embedding']]);
        $this->assertSame(['rag:zoo'], $this->similar('zebra stripes savanna'));
    }

    /** Give AIChat another address, with new objects */
    protected function fresh(string $url): void
    {
        global $conf;
        $conf['plugin']['aichat']['ollama_apiurl'] = $url;
        unset($GLOBALS['DOKU_PLUGINS']['helper']['aichat']);
    }

    public function testOnePassageFails(): void
    {
        $this->embedAll();
        $new = $this->write('zoo', 'zebra stripes savanna');
        $before = $this->passages('rag:zoo');
        $long = str_repeat("Completely unrelated paragraph about cooking pasta.\n\n", 30);
        $changed = $this->write('zoo', $long . 'unembeddable', $new['knowledge']['revision']);
        $this->assertSame(['updated', 'failed'], [$changed['outcome'], $changed['embedding']]);
        $this->assertSame($before, $this->passages('rag:zoo'));
        $this->assertStringNotContainsString('stand-in', json_encode($changed));
    }

    public function testLeftOutByAIChatsRules(): void
    {
        global $conf;
        $conf['hidepages'] = 'hidden';
        $this->embedAll();
        $this->assertSame('skipped', $this->remote->contribute('short', 'S', 'zebra')['embedding']);
        $this->assertSame('skipped', $this->write('hidden', 'zebra stripes savanna')['embedding']);
        $this->assertSame('skipped', $this->write('sandbox/one', 'zebra stripes savanna')['embedding']);
        $conf['plugin']['aichat']['matchRegex'] = '^:public:';
        $this->fresh($conf['plugin']['aichat']['ollama_apiurl']);
        $this->assertSame('skipped', $this->write('zoo', 'zebra stripes savanna')['embedding']);
        $this->assertSame([], $this->similar('zebra stripes savanna'));
    }

    public function testNoteThatBecomesShortIsDropped(): void
    {
        $this->embedAll();
        $new = $this->write('zoo', 'zebra stripes savanna');
        $short = $this->remote->contribute('zoo', 'Note', 'zebra', '', $new['knowledge']['revision']);
        $this->assertSame('skipped', $short['embedding']);
        $this->assertSame([], $this->passages('rag:zoo'));
    }

    public function testUnavailable(): void
    {
        global $plugin_controller;
        // AIChat's command never ran
        $this->assertSame('unavailable', $this->write('one', 'zebra stripes savanna')['embedding']);
        $aichat = plugin_load('helper', 'aichat');
        // its first run has started and is not done
        $aichat->setRunData(['embed ran at' => 'now', 'embed used' => (string)$aichat->getEmbeddingModel()]);
        $this->assertSame('unavailable', $this->write('two', 'zebra stripes savanna')['embedding']);
        // another model made the index
        $this->embedAll();
        $aichat->setRunData(['embed ran at' => 'now', 'embed used' => 'Other model']);
        $this->assertSame('unavailable', $this->write('three', 'zebra stripes savanna')['embedding']);
        $this->assertSame([], $this->passages('rag:three'));

        $plugin_controller->disable('aichat');
        $new = $this->write('four', 'zebra stripes savanna');
        $this->assertSame(['created', 'unavailable'], [$new['outcome'], $new['embedding']]);
    }

    public function testRenderedWithoutTheWritersRights(): void
    {
        global $EVENT_HANDLER, $INPUT, $USERINFO;
        $this->embedAll();
        $seen = [];
        $look = new class ($seen) {
            public function __construct(public array &$seen)
            {
            }

            public function look(): void
            {
                $this->seen[] = auth_quickaclcheck('secret:page');
            }
        };
        $EVENT_HANDLER->register_hook('RENDERER_CONTENT_POSTPROCESS', 'BEFORE', $look, 'look');
        $user = $USERINFO;
        $this->assertSame('done', $this->write('zoo', 'zebra stripes savanna')['embedding']);
        $this->assertSame([AUTH_NONE], array_values(array_unique($seen)));
        $this->assertSame(['agent', $user], [$INPUT->server->str('REMOTE_USER'), $USERINFO]);
        $this->assertSame(AUTH_READ, auth_quickaclcheck('secret:page'));
    }

    public function testPageChangedMeanwhile(): void
    {
        $this->embedAll();
        $this->page('rag:zoo', '====== Zoo ======' . "\n\nzebra stripes savanna." . self::fill());
        $slow = new class extends Embedder {
            protected function passages(\helper_plugin_aichat $aichat, string $id, int $first): array
            {
                $chunks = parent::passages($aichat, $id, $first);
                saveWikiText($id, 'volcano', 'somebody else');
                return $chunks;
            }
        };
        $this->assertSame('failed', $slow->embed('rag:zoo'));
        $this->assertSame([], $this->passages('rag:zoo'));
    }

    public function testManyPassages(): void
    {
        global $conf;
        $conf['plugin']['aichat']['chunkSize'] = 20;
        $this->embedAll();
        // not saved by contribute, which would split it
        $this->page('rag:zoo', "====== Zoo ======\n\n" . str_repeat("zebra stripes savanna volcano magma.\n\n", 900));
        $this->assertSame('done', (new Embedder())->embed('rag:zoo'));
        $this->assertCount(100, $this->passages('rag:zoo'));
    }

    public function longLines(): array
    {
        return [
            'Chinese' => [str_repeat('今天的天气很好，我们去公园散步。', 100)],
            'Chinese without stops' => [str_repeat('今天的天气很好我们去公园散步', 100)],
            'Arabic' => [str_repeat('ذهبنا اليوم إلى الحديقة ', 100)],
            'one long word' => [str_repeat('Zm9vYmFy', 400)],
            'emoji' => [str_repeat('😀', 900)],
        ];
    }

    /**
     * AIChat's splitter drops a long line without spaces and all text after it
     *
     * @dataProvider longLines
     */
    public function testNothingIsLostAfterALongLine(string $line): void
    {
        global $conf;
        $conf['plugin']['aichat']['chunkSize'] = 400;
        $this->page('rag:boat', "====== Boat ======\n\nharbour sailing anchor." . self::fill());
        $this->embedAll();
        $text = "====== Long ======\n\nbegin zebra.\n\n$line\n\nvolcano magma crater.\n";
        $this->page('rag:line', $text);
        $this->assertSame('done', (new Embedder())->embed('rag:line'));
        $aichat = plugin_load('helper', 'aichat');
        $stored = '';
        foreach ($aichat->getStorage()->getPageChunks('rag:line', 0) as $chunk) $stored .= $chunk->getText();
        $this->assertStringContainsString('volcano magma crater', $stored);
        $kept = preg_replace('/\s+/u', '', $stored);
        foreach (mb_str_split(preg_replace('/\s+/u', '', $line), 40) as $piece) {
            $this->assertStringContainsString(mb_substr($piece, 0, 8), $kept);
        }
    }
}
