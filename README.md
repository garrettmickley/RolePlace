# Role.Place

Role.Place is a free, open-source WordPress plugin for small communities that enjoy freeform roleplaying. You build a setting on a page you host. Players enter as characters and write what they do and say. The story grows out of those exchanges.

Imagine a tavern where someone has nailed a map to the wall. You put the map on the page, along with a description of the room and the house rules. A player walks in and writes something that changes how everyone sees the map.

> **Mara** *turns the map upside down and holds it to the light.* “That’s our cellar.”

**Development status.** The source identifies itself as `0.2.0-beta.1`. Use a test site with fictional data while [beta reliability work](ROADMAP.md) is underway. The project has no published release yet. The automated checks on GitHub use fictional data in memory and run without WordPress or a database server.

## How play works

Log in with a WordPress account, choose an available character name of up to 80 characters, and select **Enter the Place**. Each account can have one active character.

On your first visit, you see up to 20 visible messages from the past hour. If the room is quiet, you can still start a scene. Enter **Action**, **Dialogue**, or both, then select **Continue**. Each field accepts up to 1,000 characters by default. Leave at least two seconds between posts.

To listen, leave both fields empty and select **Continue**. Each visit or submission replaces the current conversation with the visible messages since your character last looked, including anything someone wrote while you were typing. The page doesn't update automatically. After more than two hours away, you get the same recent glimpse as a newcomer.

Players have no scrollback archive. If a message needs attention, open **Report this message** while it's on screen, choose a reason, and optionally add details for the moderator. The confirmation tells you whether your report was received or was already on file. It leaves unread messages alone. Follow **Return to the Place** when you’re ready to read again. If the Place is unavailable, the link takes you to the site homepage.

### Request a character change

Open **Manage your character** below **Continue**. Enter a proposed name and choose **Request rename**, or read the retirement notice, check the confirmation box and choose **Request retirement**. Either form lets you add a message to the moderator. You can keep playing while you wait. A proposed name stays available to other players until a moderator approves it.

You can have one pending rename and one pending retirement at the same time. Use **Cancel request** to withdraw either one. The default limit is five submissions per account in a rolling hour, including requests you later cancel. Submitting or cancelling takes you to a confirmation without marking new conversation as read. **Return to the Place** starts a normal visit.

Check **Open requests** and **Recent outcomes** on the Place page. You can see your own open requests and the five most recent decisions or cancellations across your characters. After retirement, **Your character requests** appears below the new character form. You can choose a new character, but the retired name stays reserved. Renaming or retiring a character leaves earlier message bylines intact.

## Set up a Place

You need WordPress 6.8 or later, PHP 8.1 or later, and MySQL or MariaDB with InnoDB, transactions, and full-text indexing. This beta supports one Place per WordPress site.

1. With an installation ZIP, go to **Plugins → Add New Plugin → Upload Plugin**, select `roleplace.zip` and click **Install Now**. To test from source, copy `roleplace-alpha.php`, `includes/` and `assets/` into `wp-content/plugins/RolePlace_Alpha/`. Keep the folder structure intact. Composer is only needed for development.
2. Activate **RolePlace Beta** under **Plugins**. The plugin creates its own database tables. Back up the database before upgrading an existing installation.
3. Create a page in the WordPress block editor. Add the scenery, rules, images, and links with ordinary WordPress blocks.
4. Insert **RolePlace Conversation** where the writing should appear and **RolePlace Interaction** where players should enter and respond. Save both blocks in the page content itself. You can nest them inside a Group or Columns block. Publish the page.
5. Exclude that page's URL from full-page caching at the site, reverse proxy, and CDN. Disable third-party prefetching and prerendering for it. A page load can advance a character's conversation, and a cached response could show one player's messages to another.
6. In **Role.Place → Settings**, select the published **Place page** and save. Visit the page itself while logged in. To try a conversation, use a second account in a separate browser session.

The site's theme controls the setting. Visitors who are logged out can still see ordinary public page content. The plugin requires a login and permission to participate before it shows conversation.

### Getting updates from GitHub

If you installed an older copy without the updater, install a build that includes it once. Back up the files and database first. If the existing folder is `RolePlace_Alpha`, upload the installation ZIP and choose **Replace current with uploaded**. If your folder has another name, replace the plugin files inside that same folder instead. Avoid activating two copies. Several development copies share a version number.

Keep RolePlace active. WordPress checks [GitHub releases](https://github.com/garrettmickley/RolePlace/releases) during its normal plugin update checks. To look sooner, open **Dashboard → Updates → Check again**. Under **Plugins → Installed Plugins**, choose **Update now** when a newer version is available. You can also select **Enable auto-updates** if your site allows it. Beta installations receive newer published betas and stable releases. Once you install a stable release, you receive stable releases only.

Use the attached `roleplace.zip` for manual installs. GitHub's automatic source archives use a different folder. A commit, tag or draft alone does not trigger a WordPress update. Keep Git checkouts current with Git.

The update check sends a request from your web server to GitHub, which can see the server's IP address. RolePlace sends no player data, site address or credentials in that request. If GitHub is unreachable or rate-limits the server, try **Check again** later. WordPress checks the package against GitHub's SHA-256 digest before unpacking it.

### Recovering after reactivation

If an earlier reactivation left your Place in maintenance, install the updated code and open the WordPress dashboard once. When the database upgrade is complete, the schema is current and writes are enabled, Role.Place restores the Place automatically. Reload the Place to confirm that players can enter. You don't need to reactivate again or edit the database.

If maintenance continues, check the Role.Place notice in the dashboard for an upgrade error. The recovery step respects disabled writes. Unfinished upgrades still follow the normal migration process.

### Accounts and registration

Use WordPress to manage accounts. The standard Subscriber, Contributor, Author, Editor, and Administrator roles receive participation access by default. Administrators also receive settings and moderation access.

Under **Role.Place → Settings**, you can require new users to acknowledge that they are at least 18 and agree to site policies. This option is off by default. It applies only to the native WordPress registration form and links to the site's Privacy Policy when configured. Participants declare their own age.

### Moderation and privacy

In the **Role.Place** menu, use **Reports** to assign, resolve, or dismiss reports. Use **Archive** to search messages and hide or restore them. In either screen, expand **Full message** to read the entire Action and Dialogue before making a decision. You can use Tab to reach the summary and Enter or Space to toggle it. **Characters** lets moderators rename or retire a character. **Suspensions** lets them suspend a WordPress user from play, set an optional end time in UTC, or lift a suspension.

After an action, check the notice at the top of the moderation screen. If another moderator changed the record, review the current state before acting again. If an action is still processing or its outcome is uncertain, check the record before retrying.

Open **Role.Place → Character Requests** to see the oldest pending requests first. **Assign to me** tells other moderators you are reviewing a request. Any moderator can still decide it. Enter a public reason for the player, optionally add a private moderator note, then choose **Approve** or **Reject**. If another moderator acted first, review the updated queue. If a name is unavailable, the request stays open.

Approving retirement cancels any pending rename. Retiring a character directly through **Characters** cancels both kinds of open requests for that character. The player sees an explanation for each cancellation.

**Messages stay in the site database after they leave the screen.** Moderators have a private archive. Hiding a message affects future delivery. Deactivating the plugin preserves its data.

### What happens when you erase personal data

Use **Tools → Erase Personal Data** in WordPress. Each request checks what is currently linked to the account, including new activity since a previous erasure. If nothing further needs removal, Role.Place reports that outcome. A player who still has a WordPress account can return and create a new character.

| Record | What Role.Place does |
|---|---|
| Active and retired characters | Retires active characters, removes account links and replaces names in character records, name history and message bylines. |
| Messages | Keeps Action and Dialogue text, including anything the player wrote about themselves. |
| Character requests | Cancels open requests and clears the account link, proposed name, search key and participant note on open and closed requests. |
| Reports and suspensions | Removes participant links and notes, lifts active suspensions and preserves past decisions. |
| Moderator and audit records | Removes matching account identifiers and identifying details from structured snapshots. Keeps decisions, reasons and private notes, flagging retained notes for review. |

**Review free text separately.** A player may have typed a real name into a conversation, or a moderator may have included it in a note. Explain retention to players and review those records even after a successful erasure. Older erasures may also have left proposed names on requests already detached from an account. These need [separate cleanup](ROADMAP.md#historical-privacy-cleanup).

### If erasure or account deletion stops

Role.Place checks the numeric account ID before WordPress deletes a user. If it cannot confirm erasure, it stops deletion. Check the dashboard for a database upgrade or disabled writes and resolve any database errors with your host. If the outcome is uncertain, verify the account's remaining records with **Tools → Export Personal Data** and review the retained records before retrying. An empty export alone cannot confirm what happened to records that are already detached. Retry the original erasure or deletion once the problem is resolved.

### Checking an older beta installation

Several development snapshots share the version number `0.2.0-beta.1`. If your copy predates the [privacy fix](https://github.com/garrettmickley/RolePlace/issues/2), the following warning still applies to that copy.

Repeat erasure requests can miss new activity, and some database failures may go unreported. Verify the result of any erasure before treating it as complete.

If an older copy stays in maintenance after reactivation, follow the [recovery instructions](#recovering-after-reactivation).

## Development

Read the [design principles](DESIGN.md), [roadmap](ROADMAP.md), and [change history](CHANGELOG.md) for context. The [contributing guide](CONTRIBUTING.md) and [testing guide](tests/README.md) cover the development workflow. Follow the [security policy](SECURITY.md) to report a vulnerability privately.

Role.Place is licensed under the [GNU General Public License](LICENSE), version 2 or any later version.
