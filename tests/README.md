# Checking Role.Place

## Source checks

From the repository root, run the full set of source checks used by GitHub Actions.

```sh
bash tools/check.sh
```

The script needs Bash, Git, PHP CLI with PDO SQLite, Node.js and Composer 2. It checks tracked PHP and JavaScript syntax, validates the Composer manifest and lock, checks Git whitespace and runs any standalone PHP checks in `tools/checks/`. Stage new files first so Git includes them. Each standalone check runs in a separate process and must exit with a nonzero status on failure.

GitHub Actions runs the script on PHP 8.1 through 8.5 for pushes and pull requests. It does not install project dependencies, load WordPress or connect to a database server. A passing run leaves activation, upgrades, database server behavior and browser interactions unverified.

### GitHub update regression check

Run `php tools/checks/updates.php` for simulated GitHub responses and WordPress upgrader hooks. It checks version ordering, beta and stable eligibility, malformed responses, download verification, compatibility and folder preservation. It makes no network requests.

### GitHub update acceptance

During the approved disposable-site session, record the commit, environment, version, folder and ZIP checksum. Test with fictional data. Use simulated release metadata and a local copy of the candidate before publication. Check actual delivery separately when a newer approved release exists.

1. Install `roleplace.zip` on a fresh site. On another site, replace an older copy once, then activate RolePlace and confirm there is just one installation. Record an existing character, message, settings and the plugin path.
2. Open **Dashboard → Updates → Check again**. Check equal versions, a newer draft, an unavailable feed and an eligible newer release. Inspect **View details** and the release notes link. A stable copy should skip beta builds.
3. Try a changed ZIP and an incompatible package. Confirm the original plugin and data remain intact. Use **Update now** with the correct package. Check the installed version, active state, folder, stored data and play. Repeat with a custom folder and a bulk update.
4. On a separate copy enable WordPress automatic updates, run the scheduled check and confirm the same result. Leave automatic updates off on a control site and confirm it only shows the offer. Repeat with a published GitHub asset when available, including the download redirect and checksum.

### Privacy erasure regression check

Run `php tools/checks/privacy-erasure.php` for the privacy cases alone. The real eraser, command and audit services run against fictional records in a fresh SQLite in-memory database. A small stand-in for WordPress simulates account lookups, the deletion hook, query failures and a replaced connection. It adapts MySQL syntax, removes locking clauses and represents unsigned owner IDs as text.

The check covers repeat requests, new activity, retained records, unrelated users, disabled writes, failed transactions and retries. It cannot verify WordPress hook ordering, MySQL or MariaDB locking, or the behavior of a real lost connection.

### Reactivation regression check

Run `php tools/checks/reactivation.php` to check the installer and migration classes in isolation. The script simulates WordPress options in memory. It verifies repeated reactivation, recovery during activation and admin initialization, disabled writes and preservation of installation errors.

For fresh installs, outdated schemas and failed or running migrations, the script simulates another process holding the migration lock. It checks that both entry points attempt migration and leave the stored state intact while the lock is held. It does not execute a database upgrade.

### Moderation regression check

Run `php tools/checks/moderation.php` to render Reports and Archive with fictional messages. It checks compact previews, complete text, escaping, line breaks and moderator permissions. It also submits moderation forms and checks notices, conflicting decisions, duplicate commands, transaction failures and the return link after a report. The check examines the generated HTML. Keyboard interaction is part of milestone acceptance.

### Character request regression check

Run `php tools/checks/character-requests.php` independently with PHP CLI and PDO SQLite. It uses fictional accounts, simulated WordPress functions and a database in memory. It submits the generated forms to the registered handlers and checks authorization, duplicate submissions, the hourly limit, assignment, decisions, history, retirement and rollback. It cannot verify browser behavior or InnoDB locks.

## WordPress integration suite

Run this separately only when you intend to start a WordPress test environment. The suite loads the plugin and runs its activation code. **The tests delete data. Use a dedicated disposable test database.** Never use a database that belongs to a development, staging or production site.

The plugin requires PHP 8.1 or later. The locked development packages currently require PHP 8.4 or later. You also need the WordPress PHPUnit test library, its configured WordPress source tree, and MySQL or MariaDB with InnoDB and transactions. The concurrency tests use independent mysqli connections.

After verifying that the WordPress test configuration points to the disposable database, run these commands from the repository root.

```sh
composer install
WP_TESTS_DIR=/path/to/wordpress-tests-lib composer test
```

The default library location is `/tmp/wordpress-tests-lib`. The bootstrap reads its `includes/functions.php` and `includes/bootstrap.php`. Keep standalone scripts outside this directory because the PHPUnit configuration discovers PHP files under `tests/`.

## Milestone 1 acceptance

All items below are deferred until the maintainer approves one combined session. Record the commit, environment, date and outcome for each item. Run the integration suite on disposable data before setting up the fictional accounts for manual checks. Reuse those accounts and leave privacy erasure until the end.

- [ ] **#1 Reactivation.** Verify first activation, deactivate and reactivate twice, then check recovery from a stale maintenance status via the dashboard. Confirm disabled writes and failed or locked migrations stay protected.
- [ ] **#3 Character requests.** Follow the [player and moderator steps](#character-request-acceptance) below.
- [ ] **#4 Message review.** In **Reports** and **Archive**, use Tab and Enter or Space to expand and collapse **Full message**. Check a long Action, long Dialogue, single-field messages, blank lines, unbroken text and literal markup. Verify the end of each message, the search and moderation controls and denial of access for a player.
- [ ] **#5 Results and navigation.** Use a nested Place page. Submit a report twice and check the confirmation, unread position, return link and fallback when the page is unavailable. Check success, pending, conflict and failure notices in Reports, Archive, Characters and Suspensions. Have a second moderator restore a message while its report is open. The first moderator's stale decision must leave the report open and the message visible.
- [ ] **#2 Privacy.** For privacy acceptance, run `tests/test-privacy.php` in that environment. Check rollback after a rejected update, contention between two connections, a fresh character after erasure and account deletion with writes disabled and then restored. Also verify the administrator sees a retryable error in WordPress and that retained free text remains available for review.

### Character request acceptance

The WordPress tests in `test-character-requests.php` and `test-concurrency.php` cover ownership, unread position, competing decisions, retirement and stale forms. For manual acceptance on a disposable site, use two fictional players and two moderators in separate browser sessions.

1. Create Mara and Juniper. Check that **Manage your character** appears on Mara’s first arrival. With Mara’s form open, have Juniper post. Submit a rename and verify Mara’s reading position stays unchanged until she follows **Return to the Place**. Repeat with a new message and a cancellation.
2. Submit a rename and retirement together. Confirm that Juniper cannot see or cancel either. Repeat with a suspended account, a logged-out browser and an expired form. Check keyboard navigation and narrow screens with JavaScript off.
3. Let both moderators open the queue. Assign the rename in one session and try to approve the stale copy in the other. Refresh and verify a different moderator can still decide it. Try a name in use, reject the request with a public reason and a private note, then approve an available name on a new request. Check the name history and earlier message bylines.
4. Leave a rename pending alongside a retirement and approve retirement. Check the two outcomes, the new character form and the three audit events. Confirm that the private note never appears in player markup. Create a replacement character and submit an old form. It must leave the replacement unchanged.
5. Use a fresh account or wait for the hourly limit to reset. Repeat retirement through **Characters** with both request types pending. Check both cancellations and the five-outcome limit. On the disposable database, verify rollback, lost connections and two simultaneous decisions. Run these checks on both MySQL and MariaDB before accepting transaction behavior.
