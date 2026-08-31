# RolePlace tests

These tests use the standard WordPress PHPUnit test library and a disposable test database.

```sh
WP_TESTS_DIR=/path/to/wordpress-tests-lib phpunit -c phpunit.xml.dist
```

The concurrency test opens two independent `mysqli` connections and verifies that the Place row lock blocks a competing write. Never point the WordPress test suite at a production database.
