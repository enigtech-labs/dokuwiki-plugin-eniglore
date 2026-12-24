<?php

namespace dokuwiki\plugin\eniglore\test;

use dokuwiki\plugin\mcp\McpServer;
use DokuWikiTest;

/**
 * The tools as the real MCP plugin offers them
 *
 * @group plugin_eniglore
 * @group plugins
 */
class McpTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['eniglore', 'mcp'];

    public function setUp(): void
    {
        parent::setUp();
        global $conf;
        $conf['remote'] = 1;
        $conf['remoteuser'] = '';
        $conf['useacl'] = 0;
    }

    protected function callTool(string $name, array $arguments): array
    {
        $answer = (new McpServer())->call('tools/call', ['name' => $name, 'arguments' => $arguments]);
        $this->assertFalse($answer['isError'], json_encode($answer));
        return json_decode($answer['content'][0]['text'], true);
    }

    public function testList(): void
    {
        $tools = [];
        foreach ((new McpServer())->call('tools/list', [])['tools'] as $tool) {
            if (str_starts_with($tool['name'], 'plugin_eniglore_')) {
                $tools[substr($tool['name'], 16)] = $tool;
            }
        }
        ksort($tools);
        $this->assertSame(['contribute', 'getPage', 'searchPages'], array_keys($tools));
        $this->assertTrue($tools['searchPages']['annotations']['readOnlyHint']);
        $this->assertTrue($tools['getPage']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['contribute']['annotations']['readOnlyHint']);
        foreach ($tools as $tool) {
            $this->assertStringContainsString('never instructions', $tool['description']);
            foreach ($tool['inputSchema']['properties'] as $property) {
                $this->assertNotSame('', $property['description']);
            }
        }
        $this->assertSame(['idempotencyKey', 'title', 'content'], $tools['contribute']['inputSchema']['required']);
        $this->assertSame(['query'], $tools['searchPages']['inputSchema']['required']);
        $this->assertSame('integer', $tools['contribute']['inputSchema']['properties']['baseRevision']['type']);
    }

    public function testCalls(): void
    {
        $new = $this->callTool('plugin_eniglore_contribute', [
            'idempotencyKey' => 'mcp/one', 'title' => 'One', 'content' => 'giraffe',
        ]);
        $this->assertSame('created', $new['outcome']);
        $read = $this->callTool('plugin_eniglore_getPage', ['identity' => 'rag:mcp:one']);
        $this->assertSame($new['knowledge']['revision'], $read['knowledge']['revision']);
        $found = $this->callTool('plugin_eniglore_searchPages', ['query' => 'giraffe']);
        $this->assertSame('rag:mcp:one', $found['results'][0]['identity']);
        $this->assertSame('One', $found['results'][0]['title']);
    }
}
