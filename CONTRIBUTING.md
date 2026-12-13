# Contributing to Role.Place

Start with the [design principles](DESIGN.md) and [roadmap](ROADMAP.md). A good change makes it easier for a small community to play together or for a host to look after the Place. If WordPress already lets a host create something with ordinary blocks, explain what additional behavior the plugin would provide.

## Getting started

Use Git, Bash, PHP 8.1 or later with PDO SQLite, Node.js and Composer 2 for the source checks. From a clone of the repository, run `bash tools/check.sh`. You can do this without installing project dependencies or setting up a website.

The optional [integration suite](tests/README.md) has separate requirements, including PHP 8.4 or later for the current locked development packages and a disposable database. Keep local settings, logs, player data and database dumps out of Git.

## Reporting a problem

Search [open issues](https://github.com/garrettmickley/RolePlace/issues) for an existing discussion. For a new bug, include your plugin, PHP and WordPress versions, what you did, what you expected and what happened instead. Use fictional characters and messages in examples. Follow the [security policy](SECURITY.md) for sensitive reports.

## Making a change

During the private testing phase, the maintainer works directly on the latest `main` for routine fixes. Keep each change small enough to review or revert on its own. Use a short-lived branch and a pull request for high-risk changes such as migrations or erasure, experiments that may be discarded and contributions from other people. Maintainer branches start with `codex/`. External contributors can use a fork.

1. Start with one GitHub issue. Preserve existing block names, plugin paths and stored data across upgrades.
2. Add regression coverage. Standalone PHP checks in `tools/checks/` use fictional data in memory and run without WordPress, a database server or network access.
3. Update the relevant guides and the Unreleased section of the [changelog](CHANGELOG.md). Add any remaining runtime checks to the [milestone checklist](tests/README.md#milestone-1-acceptance).
4. Stage the intended files, inspect `git diff --cached` and run `bash tools/check.sh`. Commit with a reference to the issue and push. Verify all five GitHub Actions jobs for that commit. Fix any failing checks before moving on.
5. When using a pull request, link the issue, explain what changed and list any checks still pending. Merge after review and passing checks, then update local `main` before starting the next issue. Use the maintainer's GitHub no-reply address for local commits and verify the author email before publishing merges.

## Testing and releases

Group WordPress, browser and database checks into a single planned session at each milestone. Wait for the maintainer to approve the session. Use a disposable environment with fictional accounts and record the commit, results and remaining gaps. If a check fails, repeat the affected checks after the fix.

A push to `main` updates the development source. Run the full regression, installation and upgrade checks before distributing a build. Reserve version tags and release archives for verified builds.

### Preparing a WordPress update

1. Increase both the plugin header version and `ROLEPLACE_VERSION` in `roleplace-alpha.php`. Use `0.2.0-beta.2` for the planned first beta or a three-part version like `1.0.0` for a stable release. Update the README and changelog, then commit the candidate.
2. Run `bash tools/package.sh` from the reviewed commit. This requires Git, Bash, unzip and shasum. It reads only committed files from HEAD and writes `dist/roleplace.zip` and `dist/roleplace.zip.sha256`. Compare two builds and complete the [installation and update checks](tests/README.md#github-update-acceptance).
3. After acceptance, push a tag matching the version with a leading `v`, such as `v0.2.0-beta.2`. The **Prepare RolePlace release** workflow creates a draft with the ZIP and checksum attached. Beta tags automatically select the prerelease option.
4. Confirm the five source checks passed for that commit. Compare the draft asset with the tested ZIP, review the release notes and include upgrade instructions and known limitations. Publish the approved draft to offer the update to sites. Keep the asset name `roleplace.zip` and directory `RolePlace_Alpha` unchanged. Use a new version for corrections.
