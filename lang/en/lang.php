<?php

/**
 * Texts of the admin page
 *
 * @license GPL-2.0-or-later https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 * @copyright 2026 Alvin Yang
 */

$lang['menu'] = 'EnigLore notebook';

$lang['setup'] = 'Setup';
$lang['ok'] = 'OK';
$lang['attention'] = 'Needs attention.';
$lang['needs_js'] = 'This check needs JavaScript.';
$lang['item_dokuwiki'] = 'DokuWiki';
$lang['item_php'] = 'PHP';
$lang['item_os'] = 'Operating system';
$lang['item_mcp'] = 'MCP plugin';
$lang['item_useacl'] = 'Access control';
$lang['item_remote'] = 'Remote access';
$lang['item_users'] = 'Users who may connect';
$lang['item_namespace'] = 'Namespace for notes';
$lang['item_guests'] = 'Visitors cannot write notes';
$lang['item_aichat'] = 'AIChat plugin';
$lang['item_health'] = 'Embedding model and index';
$lang['fix_dokuwiki'] = 'Update DokuWiki to 2026-07-14 or later.';
$lang['fix_php'] = 'Update PHP to 8.2 or later.';
$lang['fix_mcp'] = 'Install, enable or update the MCP plugin (2026-08-04 or later). Without it no AI client can connect.';
$lang['fix_useacl'] = 'Turn on "useacl" in the configuration. Without access control, everybody can write.';
$lang['fix_remote'] = 'Turn on "remote" in the configuration.';
$lang['fix_users_none'] = 'Nobody may connect. Add the users of your agents, or their group, to "remoteuser" in the configuration.';
$lang['fix_users_all'] = 'Every user may connect. Enter only the users of your agents, or their group, in "remoteuser" in the configuration.';
$lang['fix_namespace'] = 'The setting "namespace" of this plugin is not a valid name.';
$lang['fix_guests'] = 'Visitors without a login can create notes. Change the permissions of the namespace.';
$lang['fix_aichat'] = 'Install, enable or update the AIChat plugin (2026-08-27 or later) for search by meaning. Without it, search finds notes only by their words.';

$lang['connection'] = 'Connection';
$lang['address'] = 'Address for AI clients';
$lang['users'] = 'Users who may connect';
$lang['nobody'] = 'nobody';
$lang['everybody'] = 'every user';
$lang['connection_help'] = 'Each agent needs its own user and a token from the profile page of that user.';

$lang['notes'] = 'Notes';
$lang['all'] = 'All';
$lang['namespace'] = 'Namespace';
$lang['size'] = 'Size (bytes)';
$lang['latest_change'] = 'Latest change';

$lang['usage'] = 'MCP usage';
$lang['usage_since'] = 'Counting since %s.';
$lang['usage_no_sqlite'] = 'Calls are not counted. Install and enable the sqlite plugin to count them.';
$lang['usage_failed'] = 'The counts cannot be read. The error log of the wiki has details.';
$lang['tool'] = 'Tool';
$lang['calls'] = 'Calls';
$lang['successes'] = 'Successes';
$lang['errors'] = 'Errors';

$lang['latest'] = 'Latest notes';
$lang['no_notes'] = 'There are no notes yet.';
$lang['note'] = 'Note';
$lang['date'] = 'Changed';
$lang['author'] = 'By';
$lang['embedded'] = 'Embedded';
$lang['unknown'] = 'unknown';

$lang['embeddings'] = 'Embeddings';
$lang['embeddings_help'] = 'Search by meaning finds only pages that are embedded. Notes of agents are embedded while they are saved. This button embeds notes that were saved in another way or not embedded. For all other pages of the wiki, run AIChat\'s command regularly.';
$lang['ran_at'] = 'AIChat\'s own command ran last: %s';
$lang['never'] = 'never';
$lang['update'] = 'Update embeddings';
$lang['stop'] = 'Stop';

$lang['js']['checking'] = 'Checking…';
$lang['js']['state_done'] = 'yes';
$lang['js']['state_waiting'] = 'no';
$lang['js']['state_skipped'] = 'left out';
$lang['js']['health_ok'] = 'OK';
$lang['js']['health_no_aichat'] = 'Not in use without AIChat.';
$lang['js']['health_no_index'] = 'Needs attention. The model answers, but there is no complete index yet. Use the button below for the notes, or for all pages the command "php bin/plugin.php aichat embed".';
$lang['js']['health_other_model'] = 'Needs attention. The index was made with another model. Run the command "php bin/plugin.php aichat embed" on the server; it builds the index anew.';
$lang['js']['health_failed'] = 'Needs attention. The embedding model or the storage of the index does not answer. Check AIChat\'s settings; the error log of the wiki has details.';
$lang['js']['counting'] = 'Counting the notes that wait… {percent} %';
$lang['js']['waiting'] = 'Notes that wait to be embedded: {count}';
$lang['js']['running'] = 'Embedded: {done}. Keep this tab open.';
$lang['js']['busy'] = 'Embedded: {done}. Waiting for a large page. Keep this tab open.';
$lang['js']['finished'] = 'Finished. Embedded: {done}.';
$lang['js']['stopped'] = 'Stopped. Embedded: {done}. The next start goes on with the rest.';
$lang['js']['gave_up'] = 'Stopped after several failures in a row. Embedded: {done}. The error log of the wiki has details.';
$lang['js']['failed_pages'] = 'These pages could not be embedded: {pages}. AIChat\'s command can do pages that are too large for a web request.';
$lang['js']['no_answer'] = 'The wiki did not answer. Reload the page and try again.';
