# Role.Place changelog

The dates below come from the project's Git history. The version numbers identify development builds. The first packaged beta is still [on the roadmap](ROADMAP.md).

## Unreleased

- Added WordPress dashboard updates from published GitHub releases, including optional automatic updates and SHA-256 verification. Older installations need one manual upgrade to add the updater. Version tags prepare a draft release with an installation ZIP and checksum.

- Fixed [#1](https://github.com/garrettmickley/RolePlace/issues/1). Reactivating a completed installation keeps the Place available. Opening the WordPress dashboard also restores Places left in maintenance by an earlier reactivation when the schema is current and writes are enabled.
- Fixed [#2](https://github.com/garrettmickley/RolePlace/issues/2). Erasure checks for new activity on every request, clears requested names and account references, and reports when there is nothing left to remove. WordPress account deletion stops if Role.Place cannot confirm erasure. Conversation text and moderator notes remain available for host review.
- Implemented [#3](https://github.com/garrettmickley/RolePlace/issues/3). Players can request a rename or retirement, cancel a request and check their five most recent outcomes. Moderators can assign and decide requests under **Role.Place → Character Requests**. Retiring a character also closes its remaining requests.
- Fixed [#4](https://github.com/garrettmickley/RolePlace/issues/4). Reports and Archive keep compact previews and let moderators expand the complete Action and Dialogue, including line breaks.
- Fixed [#5](https://github.com/garrettmickley/RolePlace/issues/5). Moderation screens explain action results and flag stale decisions. Report confirmations link to the published Place and distinguish repeat submissions.
- Updated the setup instructions, design notes and contributor guidance for the beta. Documented the limits of the current moderation and privacy tools.
- Added automated PHP, JavaScript, Composer and Git checks that run without starting WordPress. The [testing guide](tests/README.md) covers the separate WordPress integration suite.

## 0.2.0-beta.1 (August 31–September 1, 2026)

### Players and hosts

- Players can report a message they received. Moderators can review reports, search a private archive, hide or restore messages, and suspend or reinstate participants.
- Moderators can rename or retire characters. Role.Place keeps a name history and allows one active character per account. The code for player requests is in place, but players still need a way to submit and track them.
- Hosts can require an acknowledgement of age (18+) and site policies on the native WordPress registration form. This setting defaults to off.

### Data and maintenance

- Added a staged upgrade from the alpha database, with a maintenance screen while the upgrade runs. Added checks to prevent duplicate actions and record moderation decisions.
- Added WordPress personal data export and erasure tools and a hook for account deletion. Erasure retains conversation text and moderation records. Repeated erasure and error handling still need work.
- Added tests for upgrades, moderation, privacy and concurrent requests, along with a project-local PHPUnit setup.

## 0.1.0-alpha.1 (August 31, 2026)

- Introduced a single Place on a published WordPress page. The Conversation and Interaction blocks let signed-in players create a character, write an action or dialogue, and check for replies.
- Added a short view of recent messages on arrival and tracked what each character had seen. Players could catch up during a visit without browsing the full conversation history.
- Added duplicate submission checks and protections against caching and speculative page loads.
