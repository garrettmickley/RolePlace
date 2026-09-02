# RolePlace tests

These tests use the standard WordPress PHPUnit test library and a disposable test database.

Install the project-local test runner with `composer install`. The tests also require the WordPress PHPUnit test library and a disposable test database; by default the bootstrap looks for the library at `/tmp/wordpress-tests-lib`.

```sh
WP_TESTS_DIR=/path/to/wordpress-tests-lib composer test
```

Never point the test configuration at the site's normal WordPress database. The test suite deletes data while it runs.

The concurrency test opens two independent `mysqli` connections and verifies that the Place row lock blocks a competing write. Never point the WordPress test suite at a production database.
