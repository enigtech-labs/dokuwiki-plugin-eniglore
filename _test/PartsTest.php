<?php

namespace dokuwiki\plugin\eniglore\test;

use dokuwiki\plugin\eniglore\Embedder;
use dokuwiki\plugin\eniglore\IndexRun;
use dokuwiki\plugin\eniglore\Note;
use dokuwiki\plugin\eniglore\Notebook;
use dokuwiki\plugin\eniglore\Outcome;
use dokuwiki\plugin\eniglore\Parts;
use dokuwiki\Search\Indexer;
use DokuWikiTest;

/**
 * Long notes in parts
 *
 * @group plugin_eniglore
 * @group plugins
 */
class PartsTest extends DokuWikiTest
{
    use WithAIChat {
        setUp as setUpAIChat;
    }

    protected $pluginsEnabled = ['eniglore', 'aichat', 'sqlite'];

    public function setUp(): void
    {
        self::setupDataDir();
        unset($GLOBALS['DOKU_PLUGINS']);
        $this->setUpAIChat();
        global $AUTH_ACL;
        $AUTH_ACL = ['* @ALL 0', '* @user 1', 'rag:* @user 4'];
    }

    protected static function chapters(int $count, string $words = 'zebra stripes savanna'): string
    {
        $text = '';
        for ($i = 1; $i <= $count; $i++) $text .= "## Chapter $i\n\n" . str_repeat("$words $i.\n", 40) . "\n";
        return $text;
    }

    public function texts(): array
    {
        return [
            'headings' => [self::chapters(60)],
            'paragraphs' => [str_repeat("Some words in a paragraph.\nAnd a second line.\n\n", 1300)],
            'lines' => [str_repeat("Only lines here.\n", 3500)],
            'one long line' => [str_repeat('長い文章', 5000)],
            'one long line of emoji' => ['x' . str_repeat('😀', 16000)],
            'blank lines' => ['a' . str_repeat("\n", 60000) . 'b'],
            'code' => ["```\n" . str_repeat("# a comment, not a heading\n", 2000) . "```\n" . self::chapters(5)],
        ];
    }

    /** @dataProvider texts */
    public function testSplitAndJoin(string $content): void
    {
        $text = Note::text('A | title', $content, 'src');
        $pages = Parts::split($text, 20000);
        $this->assertGreaterThan(2, count($pages));
        $this->assertSame($text, Parts::join($pages));
        $this->assertSame(count($pages) - 1, Parts::count($pages[0]));
        foreach (array_slice($pages, 1) as $i => $page) {
            $this->assertLessThanOrEqual(20000, strlen($page));
            $this->assertTrue(mb_check_encoding($page, 'UTF-8'));
            $this->assertTrue(Parts::isPart($page));
            $this->assertStringContainsString('# A | title (part ' . ($i + 1) . ' of ', $page);
        }
        $this->assertSame([$text], Parts::split($text, strlen($text)));
    }

    public function testCutsAtHeadings(): void
    {
        foreach (array_slice(Parts::split(Note::text('T', self::chapters(60), ''), 20000), 1) as $page) {
            $this->assertStringStartsWith('## Chapter ', explode("\n", $page, 4)[3]);
        }
        $pages = Parts::split(Note::text('T', "```\n" . str_repeat("# comment\n", 4000) . "```\n", ''), 20000);
        $this->assertStringContainsString('| part-02 | # comment |', $pages[0]);
    }

    public function testLimit(): void
    {
        $this->assertSame([131072, 131072, 65536, 8192], array_map(Parts::limit(...), [PHP_INT_MAX, 1500, 850, 100]));
    }

    protected function notebook(int $limit = 20000): Notebook
    {
        return new Notebook('rag', static fn() => $limit);
    }

    public function testSaveReadUpdateShrink(): void
    {
        $book = $this->notebook();
        $new = $book->contribute('long', 'Long', self::chapters(60), 'src', 0);
        $this->assertSame('created', $new['outcome']);
        $pages = $book->pages('rag:long');
        $this->assertGreaterThan(3, count($pages));
        $this->assertSame('rag:long:part-01', $pages[1]);

        $read = $book->get('rag:long')['knowledge'];
        $this->assertSame(Note::text('Long', self::chapters(60), 'src'), $read['content']);
        $this->assertSame([$new['knowledge']['revision'], 'Long', 'agent', strlen($read['content'])], [
            $read['revision'], $read['title'], $read['author'], $read['sizeBytes'],
        ]);
        $this->assertSame('duplicate_ignored', $book->contribute('long', 'Long', $read['content'], 'src', 0)['outcome']);

        // a small change saves only the part it is in
        $before = array_map(filemtime(...), array_map(wikiFN(...), $pages));
        $changed = str_replace('zebra stripes savanna 60.', 'volcano 60.', $read['content']);
        $update = $book->contribute('long', 'Long', $changed, 'src', $read['revision']);
        $this->assertSame('updated', $update['outcome']);
        $this->assertGreaterThan($read['revision'], $update['knowledge']['revision']);
        clearstatcache();
        $after = array_map(filemtime(...), array_map(wikiFN(...), $pages));
        $this->assertCount(1, array_diff_assoc($after, $before));
        $this->assertSame($changed, $book->get('rag:long')['knowledge']['content']);

        // the old revision is refused
        try {
            $book->contribute('long', 'Long', 'x', '', $read['revision']);
            $this->fail('no conflict');
        } catch (Outcome $e) {
            $this->assertSame('conflict', $e->toArray()['outcome']);
        }

        $short = $book->contribute('long', 'Long', 'Short now', '', $update['knowledge']['revision']);
        $this->assertSame('updated', $short['outcome']);
        $this->assertSame(['rag:long'], $book->pages('rag:long'));
        $this->assertSame([], $book->parts('rag:long'));
        $this->assertCount(count($pages) - 1, $book->removed);
    }

    public function testChangeOfAPartIsSeen(): void
    {
        $book = $this->notebook();
        $old = $book->contribute('long', 'Long', self::chapters(60), '', 0)['knowledge']['revision'];
        sleep(1);
        $this->page('rag:long:part-02', rawWiki('rag:long:part-02') . "by a person\n");
        $read = $book->get('rag:long')['knowledge'];
        $this->assertStringContainsString('by a person', $read['content']);
        $this->assertGreaterThan($old, $read['revision']);
        // the list on the admin page shows the note once, with the date of the newest part
        $this->page('rag:own:part-01', 'not a part of anything');
        $notes = $book->all();
        $this->assertCount(2, $notes);
        $sizes = array_map(static fn($id) => filesize(wikiFN($id)), $book->pages('rag:long'));
        $this->assertGreaterThan(1, count($sizes));
        $this->assertSame(array_sum($sizes), array_column($notes, 'size', 'id')['rag:long']);
        $this->assertSame(['', 'own'], array_keys($book->namespaces($notes)));
        $dates = array_column($book->latest($notes, 20), 'date', 'id');
        ksort($dates);
        $this->assertSame(['rag:long', 'rag:own:part-01'], array_keys($dates));
        $this->assertSame($read['revision'], $dates['rag:long']);
        $this->expectExceptionMessage('conflict');
        $book->contribute('long', 'Long', 'x', '', $old);
    }

    public function testRefusals(): void
    {
        global $AUTH_ACL;
        $book = $this->notebook();
        $outcome = static function (callable $call): string {
            try {
                return $call()['outcome'];
            } catch (Outcome $e) {
                return $e->toArray()['outcome'];
            }
        };
        $book->contribute('long', 'Long', self::chapters(60), '', 0);
        $revision = $book->get('rag:long:part-01')['knowledge']['revision'];
        $this->assertSame('invalid_input', $outcome(fn() => $book->contribute('long/part-01', 'P', 'x', '', $revision)));
        // a name like a part is fine for a note of its own
        $this->assertSame('created', $outcome(fn() => $book->contribute('other/part-01', 'P', 'x', '', 0)));
        // but then a long note cannot take it, and nothing is saved
        $this->assertSame('conflict', $outcome(fn() => $book->contribute('other', 'O', self::chapters(60), '', 0)));
        $this->assertFalse(page_exists('rag:other'));
        $this->assertFalse(page_exists('rag:other:part-02'));

        $AUTH_ACL[] = 'rag:closed:* @user 1';
        $this->assertSame('forbidden', $outcome(fn() => $book->contribute('closed', 'C', self::chapters(60), '', 0)));
        $this->assertFalse(page_exists('rag:closed'));
    }

    public function testSlowModel(): void
    {
        global $conf;
        $conf['plugin']['aichat']['chunkSize'] = 400;
        $this->page('rag:boat', "====== Boat ======\n\nharbour sailing anchor." . self::fill());
        $this->embedAll();
        $book = $this->notebook();
        $book->contribute('long', 'Long', self::chapters(60), '', 0);
        $pages = $book->pages('rag:long');
        // no time left after the first page: the save is not held up, and the button does the rest
        $this->assertSame('partly', (new Embedder())->embedAll($pages, 0));
        $run = new IndexRun('rag');
        $numbered = array_intersect((new Indexer())->getAllPages(), $pages);
        $this->assertSame(count($pages) - 1, array_count_values($run->states($numbered))['waiting']);
        for ($from = 0; $from !== null; $from = $step['next']) $step = $run->step($from, true);
        $this->assertSame(['done'], array_values(array_unique($run->states($numbered))));
        $this->assertSame('done', (new Embedder())->embedAll($pages, 60));
    }

    public function testEveryPartIsFoundByMeaning(): void
    {
        global $conf;
        $conf['plugin']['aichat']['chunkSize'] = 400;
        $this->page('rag:boat', "====== Boat ======\n\nharbour sailing anchor." . self::fill());
        $this->embedAll();
        $words = 'zebra stripes savanna';
        $text = self::chapters(55, $words) . "## End\n\n" . str_repeat("volcano magma crater.\n", 100);
        $remote = plugin_load('remote', 'eniglore');
        $new = $remote->contribute('long', 'Long', $text);
        $this->assertSame(['created', 'done'], [$new['outcome'], $new['embedding']]);

        $storage = plugin_load('helper', 'aichat')->getStorage();
        $pages = (new Notebook('rag'))->pages('rag:long');
        $this->assertGreaterThan(3, count($pages));
        foreach (array_slice($pages, 1) as $page) {
            $passages = count($storage->getPageChunks($page, 0));
            $this->assertGreaterThan(0, $passages);
            $this->assertLessThan(100, $passages);
        }
        $this->assertSame(end($pages), $remote->search('volcano magma crater')['results'][0]['identity']);

        $short = $remote->contribute('long', 'Long', $words . self::fill(), '', $new['knowledge']['revision']);
        $this->assertSame(['updated', 'done'], [$short['outcome'], $short['embedding']]);
        $this->assertSame([], $storage->getPageChunks(end($pages), 0));
    }
}
