# Contributing to Role.Place

Start with the [design principles](DESIGN.md) and [roadmap](ROADMAP.md). A good change makes it easier for a small community to play together or for a host to look after the Place. If WordPress already lets a host create something with ordinary blocks, explain what additional behavior the plugin would provide.

## Getting started

Use Git, Bash, PHP 8.1 or later with PDO SQLite, Node.js and Composer 2 for the source checks. From a clone of the repository, run `bash tools/check.sh`. You can do this without installing project dependencies or setting up a website.

The optional [integration suite](tests/README.md) has separate requirements, including PHP 8.4 or later for the current locked development packages and a disposable database. Keep local settings, logs, player data and database dumps out of Git.

## Reporting a problem

Search [open issues](https://github.com/garrettmickley/RolePlace/issues) for an existing discussion. For a new bug, include your plugin, PHP and WordPress versions, what you did, what you expected and what happened instead. Use fictional characters and messages in examples. Follow the [security policy](SECURITY.md) for sensitive reports.

## Making a change

1. Start from the latest `main`. Fork the repository if you need your own place to push. Maintainer branches use `codex/` followed by a short description.
2. Keep the change focused on one issue. Include regression coverage where possible. A standalone PHP check belongs in `tools/checks/` and must run without WordPress, a database server or network access. Use only fictional data in memory.
3. Update the relevant guides and add user-facing changes to the Unreleased section of the [changelog](CHANGELOG.md). Preserve existing block names, plugin paths and stored data across upgrades.
4. Stage the intended files, run `bash tools/check.sh`, and inspect `git diff --cached`. Make a focused commit and push the branch.
5. Open a draft pull request against `main`. Link the issue, describe the behavior change and record what you checked and what still needs verification. For interface changes, include the steps a reviewer can use with fictional data.

Maintainers review changes before merging. Version tags and release archives are reserved for verified distribution builds.
