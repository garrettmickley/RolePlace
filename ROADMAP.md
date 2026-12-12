# Role.Place roadmap

The goal for the first packaged beta is to let a host set up one Place and invite a small group to play. The work below is in priority order. The [changelog](CHANGELOG.md) covers what is already in the source.

## Milestone 1 — Beta reliability

Track the [combined acceptance session](tests/README.md#milestone-1-acceptance) separately from automated source checks. The WordPress, browser and database checks are pending.

1. **[Recover from reactivation](https://github.com/garrettmickley/RolePlace/issues/1).** Implemented with standalone regression coverage. Verify reactivation and automatic recovery on a WordPress site during runtime acceptance.
2. **[Make repeated erasure reliable](https://github.com/garrettmickley/RolePlace/issues/2).** Implemented with standalone coverage. Verify competing erasures, rollback, repeat participation and account deletion on a disposable site.
3. **[Connect character requests](https://github.com/garrettmickley/RolePlace/issues/3).** Implemented with standalone coverage. Verify the player forms, moderator queue, private history, unread conversation and competing retirement decisions in WordPress before packaging.
4. **[Show complete messages to moderators](https://github.com/garrettmickley/RolePlace/issues/4).** Implemented with standalone coverage. Verify the keyboard controls, line breaks and moderation actions in Reports and Archive.
5. **[Explain the outcome of each action](https://github.com/garrettmickley/RolePlace/issues/5).** Implemented with standalone coverage. Verify notices, duplicate submissions, competing decisions and the return link on a nested Place page.

### Historical privacy cleanup

Review character requests detached by earlier erasures. A separate cleanup should identify requests belonging to already anonymized characters, preview the affected count, and clear only leftover proposed names and search keys. Verify that active accounts and unrelated moderation records remain intact. The current eraser processes newly linked activity and does not run this historical cleanup.

## Milestone 2 — Beta usability

Guide new players through character creation and explain what to do when the Place is quiet. Make it clear that pressing **Continue** with both fields empty checks for new conversation. Review the page on small screens and make every control usable by keyboard.

Review moderator navigation, search and request management. Apply the host's chosen terminology consistently. Expand the hosting guide with cache exclusions and privacy limitations, then prepare a manual checklist for a multiplayer session with separate accounts.

## Milestone 3 — First distributed beta

The target is `0.2.0-beta.2`. Before packaging it, complete the first two milestones and verify the plugin in WordPress, including installation, upgrade, reactivation, multiplayer conversation, moderation and privacy workflows. Record those results separately from the automated source checks.

Build a reproducible installation ZIP that excludes development files, tests and local material. Verify the ZIP on a fresh installation and an upgrade, then publish it as a GitHub prerelease with release notes and upgrade instructions. Use the verified build to prepare The Castle demonstration and public website.

## Ideas saved for later

Future experiments could include multiple Places on one site, a way to see which characters are present, more character controls, and optional automatic conversation updates. Other possibilities include participant-authored notice boards, configurable conversation retention and federation between independently hosted communities. These ideas are outside the first beta's scope.
