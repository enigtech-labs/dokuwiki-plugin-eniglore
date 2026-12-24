<?php

namespace dokuwiki\plugin\eniglore\test;

use dokuwiki\Search\Indexer;
use DokuWikiTest;

/**
 * Search with the real AIChat. Only its model server is replaced, by ollama.php.
 *
 * @group plugin_eniglore
 * @group plugins
 */
class SearchTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['eniglore', 'aichat', 'sqlite'];

    protected static $server;
    protected static $port;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/ollama.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes
        );
        // also when a fatal error skips tearDownAfterClass
        register_shutdown_function(static fn() => is_resource(self::$server) && proc_terminate(self::$server));
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', self::$port); $i++) usleep(100000);
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        global $conf, $AUTH_ACL, $INPUT, $USERINFO;
        $conf['useacl'] = 1;
        $conf['superuser'] = '@admin';
        $AUTH_ACL = ['* @ALL 0', '* @user 1', 'secret:* @user 0'];
        $INPUT->server->set('REMOTE_USER', 'agent');
        $USERINFO = ['name' => 'Agent', 'mail' => 'agent@example.org', 'grps' => ['user']];
        $conf['plugin']['aichat'] = [
            'ollama_apiurl' => 'http://127.0.0.1:' . self::$port . '/api',
            'embedmodel' => 'Ollama test', 'chatmodel' => 'Ollama test', 'rephrasemodel' => 'Ollama test',
            'similarityThreshold' => 30, 'chunkSize' => 100,
        ];
    }

    protected function wiki(bool $embed): \remote_plugin_eniglore
    {
        // AIChat skips short pages; the stand-in model ignores words this short
        $fill = str_repeat(' So it is as it was, and so be it.', 6);
        $pages = [
            'rag:zebra' => "====== Zebra ======\n\nzebra stripes savanna zebra stripes savanna.$fill",
            'rag:long' => "====== Long ======\n\n" . str_repeat("Completely unrelated paragraph about cooking pasta.\n\n", 30)
                . 'zebra stripes savanna.',
            'rag:boat' => "====== Boat ======\n\nharbour sailing anchor vessel.$fill",
            'secret:zebra' => "====== Hidden ======\n\nzebra stripes savanna zebra stripes savanna.$fill",
        ];
        foreach ($pages as $id => $text) {
            saveWikiText($id, $text, 'test');
            (new Indexer())->addPage($id);
        }
        if ($embed) {
            sleep(1); // AIChat compares times in seconds
            plugin_load('helper', 'aichat')->getEmbeddings()->createNewIndex();
        }
        return plugin_load('remote', 'eniglore');
    }

    public function testSemantic(): void
    {
        $result = $this->wiki(true)->searchPages('zebra stripes savanna');
        $this->assertSame(['success', 'semantic', null], [
            $result['outcome'], $result['source'], $result['fallbackReason'],
        ]);
        $ids = array_column($result['results'], 'identity');
        $this->assertSame('rag:zebra', $ids[0]);
        $this->assertSame($ids, array_unique($ids));
        $this->assertNotContains('secret:zebra', $ids);

        $first = $result['results'][0];
        $this->assertSame(['Zebra', 'semantic'], [$first['title'], $first['source']]);
        $this->assertStringContainsString('zebra stripes savanna', $first['excerpt']);
        $this->assertStringNotContainsString('»', $first['excerpt']);
        $this->assertLessThanOrEqual(320, mb_strlen($first['excerpt']));
        $scores = array_column($result['results'], 'score');
        $sorted = $scores;
        rsort($sorted);
        $this->assertSame($sorted, $scores);
        $this->assertSame(round($scores[0], 3), $scores[0]);

        $this->assertCount(1, plugin_load('remote', 'eniglore')->searchPages('zebra stripes savanna', 1)['results']);
    }

    public function testDeletedPageIsDropped(): void
    {
        $remote = $this->wiki(true);
        saveWikiText('rag:zebra', '', 'delete');
        $ids = array_column($remote->searchPages('zebra stripes savanna')['results'], 'identity');
        $this->assertNotContains('rag:zebra', $ids);
    }

    protected function assertFulltext(array $result, string $reason): void
    {
        $this->assertSame(['success', 'fulltext', $reason], [
            $result['outcome'], $result['source'], $result['fallbackReason'],
        ]);
        $ids = array_column($result['results'], 'identity');
        sort($ids);
        $this->assertSame(['rag:long', 'rag:zebra'], $ids);
        $this->assertNull($result['results'][0]['score']);
        $this->assertStringContainsString('zebra', $result['results'][0]['excerpt']);
        $this->assertStringNotContainsString('<', $result['results'][0]['excerpt']);
    }

    public function testNothingSimilar(): void
    {
        global $conf;
        $conf['plugin']['eniglore']['threshold'] = 100;
        $this->assertFulltext($this->wiki(true)->searchPages('zebra'), 'semantic_empty');
    }

    public function testModelServerDown(): void
    {
        global $conf;
        $conf['plugin']['aichat']['ollama_apiurl'] = 'http://127.0.0.1:9/api';
        $result = $this->wiki(false)->searchPages('zebra');
        $this->assertFulltext($result, 'semantic_unavailable');
        $this->assertStringNotContainsString('127.0.0.1', json_encode($result));
    }

    public function testUserMayNotUseAichat(): void
    {
        global $conf;
        $conf['plugin']['aichat']['restrict'] = '@staff';
        $this->assertFulltext($this->wiki(false)->searchPages('zebra'), 'semantic_unavailable');
    }

    public function testWithoutAichat(): void
    {
        global $plugin_controller;
        $remote = $this->wiki(false);
        $plugin_controller->disable('aichat');
        $this->assertFulltext($remote->searchPages('zebra'), 'semantic_unavailable');
    }

    public function testFulltextFails(): void
    {
        $broken = static fn($semantic) => new class ($semantic) extends \dokuwiki\plugin\eniglore\Search {
            public function __construct(protected $answer)
            {
                parent::__construct(0.4);
            }

            protected function semantic(string $query, int $limit): ?array
            {
                return $this->answer ?? throw new \RuntimeException('x');
            }

            protected function fulltext(string $query, int $limit): array
            {
                throw new \RuntimeException('x');
            }
        };
        $empty = $broken([])->run('zebra', 5);
        $this->assertSame(['success', 'semantic', 'fulltext_unavailable', []], [
            $empty['outcome'], $empty['source'], $empty['fallbackReason'], $empty['results'],
        ]);
        $this->expectExceptionMessage('dependency_unavailable');
        $broken(null)->run('zebra', 5);
    }

    public function testLimits(): void
    {
        $remote = plugin_load('remote', 'eniglore');
        foreach ([['', 5], ['  ', 5], [str_repeat('a', 513), 5], ['a', 0], ['a', 26], ['a', 'x'], [['a'], 5]] as $args) {
            $this->assertSame('invalid_input', $remote->searchPages(...$args)['outcome']);
        }
    }
}
