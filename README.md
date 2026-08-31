# RolePlace Alpha

RolePlace is an open-source WordPress plugin for small, self-hosted, place-based freeform roleplaying communities. The alpha proves its batch-based, semi-synchronous conversation lifecycle.

## Requirements

- WordPress 6.8 or newer
- PHP 8.1 or newer
- MySQL or MariaDB with InnoDB and transactions

## First run

1. Activate **RolePlace Alpha**.
2. Create and publish a WordPress page.
3. Add **RolePlace Conversation** and **RolePlace Interaction** directly to that page. They may be nested inside Core layout blocks.
4. Assign the page under **Settings → RolePlace**.
5. Exclude the page from full-page caches, reverse proxies, CDNs, and third-party prefetch/prerender tools.
6. Visit it while logged in, create a Character, and open another account in a separate browser session.

RolePlace sends private/no-store headers and excludes the Place path from WordPress Core speculative loading. Systems that intercept a request before PHP runs still require an explicit operator exclusion.

## Place composition

A Place is a WordPress page. Owners compose it with Core Gutenberg blocks, their theme, and RolePlace's interactive blocks.

RolePlace provides behavior and state that WordPress does not already provide, such as conversation and Character interaction. Static notices, descriptions, scenery, instructions, images, and layout remain ordinary WordPress page content. A dedicated Notice Board is not part of RolePlace Core; an optional dynamic postings system may be reconsidered later only if it requires RolePlace-specific behavior.

See [DESIGN.md](DESIGN.md) for the current authoritative product boundaries and design principles.

## Alpha limits

Conversation is intentionally not public history. First and stale arrivals receive a small experimental “walk-in” batch. Character renaming/deletion, moderation, retention, polling, WebSockets, and federation are deferred.
