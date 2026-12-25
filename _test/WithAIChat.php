<?php

namespace dokuwiki\plugin\eniglore\test;

use dokuwiki\Search\Indexer;

/**
 * The real AIChat with a stand-in for its model server, see ollama.php
 */
trait WithAIChat
{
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
            'similarityThreshold' => 30, 'chunkSize' => 100, 'skipRegex' => ':(playground|sandbox)(:|$)',
        ];
    }

    /** Text that AIChat's size limit accepts; the stand-in model ignores words this short */
    protected static function fill(): string
    {
        return str_repeat(' So it is as it was, and so be it.', 6);
    }

    protected function page(string $id, string $text): void
    {
        saveWikiText($id, $text, 'test');
        (new Indexer())->addPage($id);
    }

    /** What AIChat's own command does */
    protected function embedAll(): void
    {
        global $conf;
        $aichat = plugin_load('helper', 'aichat');
        $aichat->setRunData(['embed ran at' => 'now', 'embed used' => (string)$aichat->getEmbeddingModel()]);
        $aichat->getEmbeddings()->createNewIndex('/' . $conf['plugin']['aichat']['skipRegex'] . '/');
    }
}
