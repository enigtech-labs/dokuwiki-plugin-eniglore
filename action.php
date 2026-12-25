<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
use dokuwiki\plugin\eniglore\Embedder;
use dokuwiki\plugin\eniglore\IndexRun;

/**
 * DokuWiki Plugin eniglore (Action Component)
 *
 * Answers the requests of the admin page
 *
 * @license GPL-2.0-or-later https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * @copyright 2026 Alvin Yang
 */
class action_plugin_eniglore extends ActionPlugin
{
    /** @inheritdoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('AJAX_CALL_UNKNOWN', 'BEFORE', $this, 'ajax');
        // after all other plugins, because it takes their text
        $controller->register_hook('INDEXER_PAGE_ADD', 'BEFORE', $this, 'breakLines', null, PHP_INT_MAX);
    }

    public function breakLines(Event $event): void
    {
        Embedder::breakLines($event);
    }

    public function ajax(Event $event): void
    {
        if ($event->data !== 'plugin_eniglore') return;
        $event->preventDefault();
        $event->stopPropagation();

        [$status, $answer] = $this->answer();
        http_status($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode((object)$answer);
    }

    /**
     * @return array [HTTP status, answer]
     */
    public function answer(): array
    {
        global $INPUT;
        if (
            $INPUT->server->str('REQUEST_METHOD') !== 'POST' ||
            $INPUT->server->str('REMOTE_USER') === '' ||
            !auth_isadmin() ||
            $INPUT->post->str('sectok') === '' ||
            !checkSecurityToken($INPUT->post->str('sectok'))
        ) {
            return [403, []];
        }
        $run = new IndexRun((string)$this->getConf('namespace'));
        $from = max(0, $INPUT->post->int('from'));
        return match ($INPUT->post->str('op')) {
            'health' => [200, ['health' => $run->health()]],
            'states' => [200, ['states' => $this->states($run)]],
            'count' => [200, $run->step($from, false)],
            'update' => [200, $run->step($from, true)],
            default => [400, []],
        };
    }

    protected function states(IndexRun $run): object
    {
        [, $notes] = plugin_load('admin', 'eniglore')->latest();
        return (object)$run->states(array_map(static fn($note) => $note['id'], $notes));
    }
}
