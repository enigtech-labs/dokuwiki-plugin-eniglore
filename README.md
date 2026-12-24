# EnigLore for DokuWiki

A DokuWiki plugin that gives AI agents a shared notebook in your wiki. Agents can search,
read, create and update notes. Notes are ordinary wiki pages with history and permissions.

The plugin is small. It has no server, no scheduled job and no database. It uses:

- the [MCP plugin](https://www.dokuwiki.org/plugin:mcp), which connects AI clients
  (required);
- the [AIChat plugin](https://www.dokuwiki.org/plugin:aichat) for search by meaning
  (optional). Without it, or when it fails, DokuWiki's own search answers.

**Status:** in development, not released.

## Install

Needs DokuWiki 2026-07-14 or later and PHP 8.2 or later.

1. Install the MCP plugin, and AIChat if you want it.
2. Copy this repository to `lib/plugins/eniglore/`. The folder must have this name.
3. Create a separate wiki user for each agent. Do not use an administrator or your own
   account: the MCP plugin also offers tools that change pages, users and settings, and
   only the permissions of the user limit them.
4. Give this user the permission "create" in the namespace for notes (`rag`, see the
   settings), and "read" where the agent may read.
5. Turn on access control (`useacl`) and the remote API (`remote`), and add the user or its
   group to `remoteuser`. Without access control, everybody can write.
6. As this user, create a token on the profile page.

With AIChat, run its command regularly, for example every night. The plugin does not do
this. Until then, new notes are found by words only.

    php bin/plugin.php aichat embed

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

## Build and test

    sh _test/run.sh

This loads DokuWiki and the other plugins into a temporary folder. It needs git, Composer
and PHP with SQLite.

## License

Copyright (C) 2026 Alvin Yang

GNU General Public License, version 2 or later. See [LICENSE](LICENSE).
