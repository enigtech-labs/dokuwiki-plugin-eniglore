<?php

use dokuwiki\Extension\AdminPlugin;
use dokuwiki\plugin\eniglore\Notebook;
use dokuwiki\plugin\eniglore\Setup;
use dokuwiki\plugin\eniglore\Statistics;

/**
 * DokuWiki Plugin eniglore (Admin Component)
 *
 * Shows whether the setup is right, how to connect, the numbers of notes and calls, and the latest notes.
 * script.js adds what can take long: the check of the embedding model, the state of the notes, and the
 * button that updates the embeddings.
 *
 * @license GPL-2.0-or-later https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * @copyright 2026 Alvin Yang
 */
class admin_plugin_eniglore extends AdminPlugin
{
    /** How many of the latest notes to show */
    protected const NOTES = 20;

    /** The sections of the page in their order: keys of their headings */
    protected const SECTIONS = ['setup', 'connection', 'embeddings', 'notes', 'usage', 'latest'];

    /** @inheritdoc */
    public function getTOC()
    {
        return array_map(
            fn($key) => html_mktocitem($this->anchor($key), $this->getLang($key), 1),
            self::SECTIONS
        );
    }

    /** @inheritdoc */
    public function html()
    {
        $notes = $this->notebook()->all();
        echo '<div class="plugin_eniglore" data-sectok="' . hsc(getSecurityToken()) . '">';
        echo '<h1>' . $this->text('menu') . '</h1>';
        $this->showSetup();
        $this->showConnection();
        $this->showEmbeddings();
        $this->showNotes($notes);
        $this->showUsage();
        $this->showLatest($notes);
        echo '</div>';
    }

    protected function text(string $key, string ...$values): string
    {
        return hsc(sprintf($this->getLang($key), ...$values));
    }

    /** The id of a heading, for the table of contents */
    protected function anchor(string $key): string
    {
        return "plugin_eniglore_$key";
    }

    protected function heading(string $key): string
    {
        return '<h2 id="' . $this->anchor($key) . '">' . $this->text($key) . '</h2>';
    }

    protected function showSetup(): void
    {
        echo $this->heading('setup') . '<div class="table"><table class="inline setup"><tbody>';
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
        echo $this->heading('connection') . '<div class="table"><table class="inline"><tbody>';
        echo '<tr><th>' . $this->text('address') . '</th>';
        echo '<td><code>' . hsc(DOKU_URL . 'lib/plugins/mcp/mcp.php') . '</code></td></tr>';
        echo '<tr><th>' . $this->text('users') . "</th><td>$users</td></tr></tbody></table></div>";
        echo '<p>' . $this->text('connection_help') . '</p>';
    }

    protected function notebook(): Notebook
    {
        return new Notebook((string)$this->getConf('namespace'));
    }

    /**
     * The latest notes, see Notebook::latest()
     *
     * @param array[]|null $notes from Notebook::all(), if the caller has them
     */
    public function latest(?array $notes = null): array
    {
        $notebook = $this->notebook();
        return $notebook->latest($notes ?? $notebook->all(), self::NOTES);
    }

    /**
     * The start of a table; the columns after the first are numbers, except those named in $texts
     */
    protected function tableHead(string $class, array $columns, array $texts = []): string
    {
        $html = '<div class="table"><table class="inline ' . $class . '"><thead><tr>';
        foreach ($columns as $i => $key) {
            $number = $i > 0 && !in_array($key, $texts, true);
            $html .= ($number ? '<th class="number">' : '<th>') . $this->text($key) . '</th>';
        }
        return $html . '</tr></thead><tbody>';
    }

    protected function number(int $number): string
    {
        return '<td class="number">' . number_format($number) . '</td>';
    }

    protected function showNotes(array $notes): void
    {
        $namespace = cleanID($this->getConf('namespace'));
        $rows = $this->notebook()->namespaces($notes);
        $all = [count($notes), array_sum(array_column($rows, 1)), max([0, ...array_column($rows, 2)])];

        echo $this->heading('notes');
        echo $this->tableHead('namespaces', ['namespace', 'notes', 'size', 'latest_change'], ['latest_change']);
        $this->showNamespace($this->text('all'), $all);
        foreach ($rows as $name => $row) {
            $this->showNamespace(hsc((string)$name === '' ? "($namespace)" : $name), $row);
        }
        echo '</tbody></table></div>';
    }

    /** @param string $label HTML */
    protected function showNamespace(string $label, array $row): void
    {
        [$count, $size, $date] = $row;
        echo "<tr><th>$label</th>" . $this->number($count) . $this->number($size);
        echo '<td>' . ($date ? hsc(dformat($date)) : '') . '</td></tr>';
    }

    protected function showUsage(): void
    {
        echo $this->heading('usage');
        $usage = Statistics::usage();
        if ($usage === null) {
            echo '<p>' . $this->text(plugin_isdisabled('sqlite') ? 'usage_no_sqlite' : 'usage_failed') . '</p>';
            return;
        }
        [$since, $tools] = $usage;
        echo '<p>' . $this->text('usage_since', dformat($since)) . '</p>';
        echo $this->tableHead('usage', ['tool', 'calls', 'successes', 'errors']);
        foreach ($tools as $tool => $numbers) {
            echo "<tr><th>plugin_eniglore_$tool</th>" . implode('', array_map($this->number(...), $numbers)) . '</tr>';
        }
        echo '</tbody></table></div>';
    }

    protected function showLatest(array $notes): void
    {
        $notes = $this->latest($notes);
        echo $this->heading('latest');
        if (!$notes) {
            echo '<p>' . $this->text('no_notes') . '</p>';
            return;
        }
        echo $this->tableHead('notes', ['note', 'date', 'author', 'embedded'], ['date', 'author', 'embedded']);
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
        echo $this->heading('embeddings');
        echo '<p>' . $this->text('embeddings_help') . '</p>';
        echo '<p>' . $this->text('ran_at', $ran === '' ? $this->getLang('never') : $ran) . '</p>';
        echo '<p class="waiting"></p>';
        echo '<p><button type="button" class="update" hidden>' . $this->text('update') . '</button> ';
        echo '<button type="button" class="stop" hidden>' . $this->text('stop') . '</button></p>';
        echo '<progress max="1" value="0" hidden></progress><p class="result" role="status"></p>';
    }
}
