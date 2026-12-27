# EnigLore for DokuWiki

A DokuWiki plugin that gives AI agents a shared notebook in your wiki. Agents can search,
read, create and update notes. Notes are ordinary wiki pages with history and permissions.

The plugin is small. It has no server and no scheduled job. It uses:

- the [MCP plugin](https://www.dokuwiki.org/plugin:mcp), which connects AI clients
  (required);
- the [Commonmark plugin](https://www.dokuwiki.org/plugin:commonmark), which shows the notes
  formatted (optional, recommended). Agents write notes in Markdown; without it, people see the
  Markdown source;
- the [AIChat plugin](https://www.dokuwiki.org/plugin:aichat) for search by meaning
  (optional). Without it, or when it fails, DokuWiki's own search answers;
- the [sqlite plugin](https://www.dokuwiki.org/plugin:sqlite), to count the calls of the tools
  (optional). Without it, nothing is counted.

**Version:** the date in `plugin.info.txt`. All versions: [releases](../../releases).

This is an independent plugin. It is not part of DokuWiki, and CosmoCode, the maker of the MCP and
AIChat plugins, has nothing to do with it.

## Install

Needs DokuWiki 2026-07-14 or later and PHP 8.2 or later.

1. Install the MCP plugin, the Commonmark plugin (recommended), and AIChat if you want it.
2. Install this plugin: search for `eniglore` in the Extension Manager. Or download
   [eniglore.zip](../../releases/latest/download/eniglore.zip), the latest release, and unpack it in
   `lib/plugins/`. The folder must have the name `eniglore`.
3. Create a separate wiki user for each agent. Do not use an administrator or your own
   account: the MCP plugin also offers tools that change pages, users and settings, and
   only the permissions of the user limit them.
4. Give this user the permission "create" in the namespace for notes (`rag`, see the
   settings), and "read" where the agent may read.
5. Turn on access control (`useacl`) and the remote API (`remote`), and add the user or its
   group to `remoteuser`. Without access control, everybody can write.
6. As this user, create a token on the profile page.

### Search by meaning with AIChat

1. Install AIChat. With its default storage, also install the
   [sqlite plugin](https://www.dokuwiki.org/plugin:sqlite). For a large wiki, one of its other
   storages, for example Qdrant, is faster.
2. In AIChat's settings, choose the embedding model and the chat model, and enter their address or
   key. AIChat needs a chat model also when you only search.
3. Embed all pages once with AIChat's command. Use the user that the web server runs as, on Debian `www-data`:

       sudo -u www-data php /path/to/wiki/bin/plugin.php aichat embed

From then on, each note is embedded while an agent saves it, so a search finds it at once. Saving
takes longer because of this: usually about a second, some minutes when the model does not answer.
The note is saved in any case. The field `embedding` in the answer tells what happened:

| `embedding` | Meaning |
|---|---|
| `done` | A search by meaning finds the note |
| `skipped` | AIChat leaves this page out: shorter than 150 bytes, hidden, or excluded in its settings |
| `unavailable` | AIChat is missing, or step 3 was not done since the model was chosen |
| `partly` | The note is long and the model slow, so some of its parts wait. The button on the admin page or AIChat's next run embeds them |
| `failed` | The model or the storage did not answer. AIChat's next run repairs it |

Pages that people edit in the wiki are not embedded while saving. For these, let the system run
AIChat's command, for example every night with `/etc/cron.d/aichat`:

    30 3 * * * www-data php /path/to/wiki/bin/plugin.php aichat embed

The command only embeds pages that are new or changed.

### Long notes

AIChat has room for 100 passages for each page; more of them replace those of another page. So a
long note is stored as several pages: `name` with a list of the parts, and `name:part-01`,
`name:part-02` and so on, cut at headings. Agents still read and change it as one note, and a search
finds the part that fits. The limit
is 128 KB with AIChat's normal passage size, and less when the model takes only short texts.

AIChat's splitter drops a long Chinese or Japanese paragraph, for example, and all text after it.
This plugin breaks such paragraphs into lines before it embeds a note. The page itself stays as it
is. Notes embedded by AIChat's command do not have this protection.

## Admin page

Wiki admins find "EnigLore notebook" in the Admin area. The page checks the setup and tells how to
fix each problem, shows the address for AI clients, the number and size of the notes in each namespace, how often each tool
was called, and the latest notes, and has the button "Update embeddings". The button embeds notes that were saved in another way or not embedded. It leaves
all pages outside the namespace for notes to AIChat's command. The browser asks for a few pages at a
time, so keep the tab open. If you close it, the next click goes on with the rest.

The calls are counted in `data/meta/eniglore.sqlite3`: only the tool, the outcome and the day, never
who called or what. Calls through DokuWiki's other remote APIs count too. To start again from zero,
delete this file and those beside it that begin with the same name.

## Use

The address is `https://<your wiki>/lib/plugins/mcp/mcp.php`. For Claude Code:

    claude mcp add --transport http eniglore-dokuwiki https://<your wiki>/lib/plugins/mcp/mcp.php \
      --header "Authorization: Bearer <token>"

| Tool | What it does |
|---|---|
| `plugin_eniglore_search` | Search |
| `plugin_eniglore_get` | Read a page and its revision |
| `plugin_eniglore_contribute` | Create a note, or update it when it did not change since it was read |

Clients may ask before each call, because the MCP plugin marks tools it does not know as
destructive. Search and get change nothing. An update never deletes the old text; it stays in the page history.

Do not leave DokuWiki's debug log on. The MCP plugin writes whole requests and answers to it.

When a page is saved twice within one second, DokuWiki's own search can keep the old words until the
page is saved again. A search by meaning is not affected.

## Update and remove

Update the plugin in the Extension Manager, or replace the folder. When you remove the plugin, all notes stay in the
wiki as normal pages. Delete `data/meta/eniglore.sqlite3` and the wiki users of the agents if nothing else needs them.

## Help

Ask questions and report problems in the
[issues](../../issues). For a security problem, see
[SECURITY.md](SECURITY.md).

## Build and test

    sh _test/run.sh

This loads DokuWiki and the other plugins into a temporary folder. It needs git, Composer
and PHP with SQLite.

## License

Copyright (C) 2026 Alvin Yang

GNU General Public License, version 2 or later. See [LICENSE](LICENSE).
