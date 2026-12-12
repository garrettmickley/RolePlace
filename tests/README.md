# Checking Role.Place

## Source checks

Run `php tools/checks/character-requests.php` independently with PHP CLI and PDO SQLite. It uses fictional accounts, simulated WordPress functions and a database in memory. It submits the generated forms to the registered handlers and checks authorization, duplicate submissions, the hourly limit, assignment, decisions, history, retirement and rollback. It cannot verify browser behavior or InnoDB locks.

From the repository root, run the full set of source checks used by GitHub Actions.

```sh
bash tools/check.sh
```

The script needs Bash, Git, PHP CLI with PDO SQLite, Node.js and Composer 2. It checks tracked PHP and JavaScript syntax, validates the Composer manifest and lock, checks Git whitespace and runs any standalone PHP checks in `tools/checks/`. Stage new files first so Git includes them. Each standalone check runs in a separate process and must exit with a nonzero status on failure.

GitHub Actions runs the script on PHP 8.1 through 8.5 for pushes and pull requests. It does not install project dependencies, load WordPress or connect to a database server. A passing run leaves activation, upgrades, database server behavior and browser interactions unverified.

## WordPress integration suite

Run this separately only when you intend to start a WordPress test environment. The suite loads the plugin and runs its activation code. **The tests delete data. Use a dedicated disposable test database.** Never use a database that belongs to a development, staging or production site.

The plugin requires PHP 8.1 or later. The locked development packages currently require PHP 8.4 or later. You also need the WordPress PHPUnit test library, its configured WordPress source tree, and MySQL or MariaDB with InnoDB and transactions. The concurrency tests use independent mysqli connections.

After verifying that the WordPress test configuration points to the disposable database, run these commands from the repository root.

```sh
composer install
WP_TESTS_DIR=/path/to/wordpress-tests-lib composer test
```

### Character request acceptance

The WordPress tests in `test-character-requests.php` and `test-concurrency.php` cover ownership, unread position, competing decisions, retirement and stale forms. For manual acceptance on a disposable site, use two fictional players and two moderators in separate browser sessions.

1. Create Mara and Juniper. Check that **Manage your character** appears on Mara’s first arrival. With Mara’s form open, have Juniper post. Submit a rename and verify Mara’s reading position stays unchanged until she follows **Return to the Place**. Repeat with a new message and a cancellation.
2. Submit a rename and retirement together. Confirm that Juniper cannot see or cancel either. Repeat with a suspended account, a logged-out browser and an expired form. Check keyboard navigation and narrow screens with JavaScript off.
3. Let both moderators open the queue. Assign the rename in one session and try to approve the stale copy in the other. Refresh and verify a different moderator can still decide it. Try a name in use, reject the request with a public reason and a private note, then approve an available name on a new request. Check the name history and earlier message bylines.
4. Leave a rename pending alongside a retirement and approve retirement. Check the two outcomes, the new character form and the three audit events. Confirm that the private note never appears in player markup. Create a replacement character and submit an old form. It must leave the replacement unchanged.
5. Use a fresh account or wait for the hourly limit to reset. Repeat retirement through **Characters** with both request types pending. Check both cancellations and the five-outcome limit. On the disposable database, verify rollback, lost connections and two simultaneous decisions. Run these checks on both MySQL and MariaDB before accepting transaction behavior.

The default library location is `/tmp/wordpress-tests-lib`. The bootstrap reads its `includes/functions.php` and `includes/bootstrap.php`. Keep standalone scripts outside this directory because the PHPUnit configuration discovers PHP files under `tests/`.
