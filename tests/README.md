# Checking Role.Place

## Source checks

From the repository root, run the same checks as GitHub Actions.

```sh
bash tools/check.sh
```

The script needs Bash, Git, PHP CLI with PDO SQLite, Node.js and Composer 2. It checks tracked PHP and JavaScript syntax, validates the Composer manifest and lock, checks Git whitespace and runs any standalone PHP checks in `tools/checks/`. Stage new files first so Git includes them. Each standalone check runs in a separate process and must exit with a nonzero status on failure.

GitHub Actions runs the script on PHP 8.1 through 8.5 for pushes and pull requests. It does not install project dependencies, load WordPress or connect to a database server. A passing run leaves activation, upgrades, database server behavior and browser interactions unverified.

### Privacy erasure regression check

Run `php tools/checks/privacy-erasure.php` for the privacy cases alone. The real eraser, command and audit services run against fictional records in a fresh SQLite in-memory database. A small stand-in for WordPress simulates account lookups, the deletion hook, query failures and a replaced connection. It adapts MySQL syntax, removes locking clauses and represents unsigned owner IDs as text.

The check covers repeat requests, new activity, retained records, unrelated users, disabled writes, failed transactions and retries. It cannot verify WordPress hook ordering, MySQL or MariaDB locking, or the behavior of a real lost connection.

### Reactivation regression check

Run `php tools/checks/reactivation.php` to check the installer and migration classes in isolation. The script simulates WordPress options in memory. It verifies repeated reactivation, recovery during activation and admin initialization, disabled writes and preservation of installation errors.

For fresh installs, outdated schemas and failed or running migrations, the script simulates another process holding the migration lock. It checks that both entry points attempt migration and leave the stored state intact while the lock is held. It does not execute a database upgrade.

## WordPress integration suite

Run this separately only when you intend to start a WordPress test environment. The suite loads the plugin and runs its activation code. **The tests delete data. Use a dedicated disposable test database.** Never use a database that belongs to a development, staging or production site.

The plugin requires PHP 8.1 or later. The locked development packages currently require PHP 8.4 or later. You also need the WordPress PHPUnit test library, its configured WordPress source tree, and MySQL or MariaDB with InnoDB and transactions. The concurrency tests use independent mysqli connections.

After verifying that the WordPress test configuration points to the disposable database, run these commands from the repository root.

```sh
composer install
WP_TESTS_DIR=/path/to/wordpress-tests-lib composer test
```

The default library location is `/tmp/wordpress-tests-lib`. The bootstrap reads its `includes/functions.php` and `includes/bootstrap.php`. Keep standalone scripts outside this directory because the PHPUnit configuration discovers PHP files under `tests/`.

For privacy acceptance, run `tests/test-privacy.php` in that environment. Check rollback after a rejected update, contention between two connections, a fresh character after erasure and account deletion with writes disabled and then restored. Also verify the administrator sees a retryable error in WordPress and that retained free text remains available for review.
