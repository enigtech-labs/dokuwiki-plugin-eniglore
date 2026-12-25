<?php

use dokuwiki\Extension\AdminPlugin;
use dokuwiki\plugin\eniglore\Notebook;
use dokuwiki\plugin\eniglore\Setup;

/**
 * DokuWiki Plugin eniglore (Admin Component)
 *
 * Shows whether the setup is right, how to connect, and the latest notes. script.js adds what can
 * take long: the check of the embedding model, the state of the notes, and the button that updates the embeddings.
 *
 * @license GPL-2.0-or-later https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * @copyright 2026 Alvin Yang
 */
class admin_plugin_eniglore extends AdminPlugin
{
    /** How many of the latest notes to show */
    protected const NOTES = 20;

    /** @inheritdoc */
    public function html()
    {
        echo '<div class="plugin_eniglore" data-sectok="' . hsc(getSecurityToken()) . '">';
        echo '<h1>' . $this->text('menu') . '</h1>';
        $this->showSetup();
        $this->showConnection();
        $this->showNotes();
        $this->showEmbeddings();
        echo '</div>';
    }

    protected function text(string $key, string ...$values): string
    {
        return hsc(sprintf($this->getLang($key), ...$values));
    }

    protected function showSetup(): void
    {
        echo '<h2>' . $this->text('setup') . '</h2><div class="table"><table class="inline setup"><tbody>';
        foreach ((new Setup((string)$this->getConf('namespace')))->items() as $key => [$value, $fix]) {
            $state = $fix === ''
                ? '<td class="ok">' . $this->text('ok') . '</td>'
                : '<td class="bad">' . $this->text('attention') . ' ' . $this->text("fix_$fix") . '</td>';
            echo '<tr><th>' . $this->text("item_$key") . '</th><td>' . hsc($value) . "</td>$state</tr>";
        }
        echo '<tr><th>' . $this->text('item_health') . '</th><td></td>';
        echo '<td class="health">' . $this->text('needs_js') . '</td></tr>';
        echo '</tbody></table></div>';
    }

    protected function showConnection(): void
    {
        global $conf;
        $users = match (trim((string)$conf['remoteuser'])) {
            '!!not set!!' => $this->text('nobody'),
            '' => $this->text('everybody'),
            default => hsc($conf['remoteuser']),
        };
        echo '<h2>' . $this->text('connection') . '</h2><div class="table"><table class="inline"><tbody>';
        echo '<tr><th>' . $this->text('address') . '</th>';
        echo '<td><code>' . hsc(DOKU_URL . 'lib/plugins/mcp/mcp.php') . '</code></td></tr>';
        echo '<tr><th>' . $this->text('users') . "</th><td>$users</td></tr></tbody></table></div>";
        echo '<p>' . $this->text('connection_help') . '</p>';
    }

    /**
     * The latest notes, see Notebook::latest()
     */
    public function latest(): array
    {
        return (new Notebook((string)$this->getConf('namespace')))->latest(self::NOTES);
    }

    protected function showNotes(): void
    {
        [$total, $notes] = $this->latest();
        echo '<h2>' . $this->text('notes') . '</h2>';
        echo '<p>' . $this->text('notes_total', (string)$total, cleanID($this->getConf('namespace'))) . '</p>';
        if (!$notes) return;

        echo '<div class="table"><table class="inline notes"><thead><tr>';
        foreach (['note', 'date', 'author', 'embedded'] as $key) echo '<th>' . $this->text($key) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($notes as $number => $note) {
            echo '<tr><td><a href="' . wl($note['id']) . '" title="' . hsc($note['id']) . '">';
            echo hsc($note['title']) . '</a></td>';
            echo '<td>' . hsc(dformat($note['date'])) . '</td>';
            echo '<td>' . hsc($note['author']) . '</td>';
            echo '<td class="state" data-number="' . $number . '">' . $this->text('unknown') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    protected function showEmbeddings(): void
    {
        /** @var \helper_plugin_aichat|null $aichat */
        $aichat = plugin_load('helper', 'aichat');
        $ran = $aichat ? $aichat->getRunData()['embed ran at'] ?? '' : '';
        echo '<h2>' . $this->text('embeddings') . '</h2>';
        echo '<p>' . $this->text('embeddings_help') . '</p>';
        echo '<p>' . $this->text('ran_at', $ran === '' ? $this->getLang('never') : $ran) . '</p>';
        echo '<p class="waiting"></p>';
        echo '<p><button type="button" class="update" hidden>' . $this->text('update') . '</button> ';
        echo '<button type="button" class="stop" hidden>' . $this->text('stop') . '</button></p>';
        echo '<progress max="1" value="0" hidden></progress><p class="result" role="status"></p>';
    }
}
