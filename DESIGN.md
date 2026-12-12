# Role.Place design

Role.Place gives a small community somewhere to meet in character. This document guides product decisions. The [README](README.md) describes the current implementation, and the [roadmap](ROADMAP.md) tracks work still to come.

## Let the players make the story

A host sets the scene. Each player decides what their character does or says and leaves room for someone else to respond. Action and Dialogue can stand alone or appear together. A player can also watch quietly without posting a message.

A group can bring its own rules, choose a game master, or improvise the whole evening. Role.Place leaves character stats, scoring, plot direction, and decisions about what becomes part of the world's history to the group.

## Give the host control of the page

A Place is a published WordPress page. The host can put a map above the conversation, a menu beside it, or a warning between the conversation and the writing form. The theme and ordinary blocks determine how the setting looks.

Use this rule when evaluating a proposed feature.

> If the host can author it as ordinary page content, WordPress owns it. If it depends on users, characters, conversation, permissions, presence, or live state, it may belong in Role.Place.

The two interactive blocks follow that rule. **RolePlace Conversation** displays the messages available to this character on this visit. **RolePlace Interaction** handles character entry and lets the player write or listen. A host can arrange the blocks independently. Both draw on the same visit, so rendering the page twice in one request must never advance the conversation twice.

A tavern's notice board is a useful example. A host can publish jobs, rumors, or house rules with ordinary blocks. A dedicated Notice Board is outside the core product and is not a requirement for 1.0. A future feature for player submissions would need a specific reason to involve Role.Place, such as character attribution, host approval, or visibility tied to events in the Place.

## Let arrival matter

A newcomer should hear enough to join the scene. If the most recent conversation happened yesterday, the room should feel quiet today. The host's setting still gives players something to respond to, and the writing form stays available.

The beta delivers conversation in batches. Each character has a separate record of how far the conversation has advanced for them. A first arrival or a return after a long absence gets a limited sample of recent visible messages. During an active visit, each successful look shows what has happened since the last one. A character who posts should see contributions that arrived while the player was typing, alongside their own.

Only an intentional visit to the assigned page should advance play. Editor previews, background requests, and speculative loads must leave the character's place in the conversation alone. A failed submission should preserve the player's draft and unread messages. A retry of the same submission should produce at most one message.

## Keep character requests separate from conversation

Character changes belong in Interaction so players can ask for help without leaving the setting to find a moderator. The request forms post independently of **Continue**. A confirmation links back to the configured Place and leaves the player in control of when to read the next conversation batch.

Requests belong to the account and refer to a specific character. A form from a previous visit must never change a replacement character. Show open requests and the five most recent outcomes even if the player has retired their last character. Select only the fields the player needs and require both the request and character to belong to the current account.

One rename and one retirement can be pending together. Assignment coordinates moderators, while the request version decides whether a submitted action is still current. Lock competing requests in a consistent order. A retirement, the cancellation of any remaining requests and their audit events must commit together. Direct retirement follows the same rule. A moderator's public reason goes to the requester. Private notes stay out of player views.

## Keep the archive separate from play

Players experience a passing conversation. Hosts still need enough information to handle reports, review moderation decisions, and respond to privacy requests. The private archive and moderation records serve those purposes. They should never supply old material just to make a quiet room look busy.

A player should be able to report a message they received. Moderators need its full context, and players should receive public reasons for decisions that affect them. Private moderator notes belong in the moderation tools. A hidden message should stay out of future conversation batches, and restoring it should not rewind anyone's reading position.

Hosts need to know what the site stores and what survives an erasure request. Removing an account association cannot remove personal details someone wrote into a story. Keep those limits visible in the documentation and account tools as the beta evolves.

## Treat each erasure as a fresh request

A player can return after erasure and make a new character. Each request must check current account links under the Place and user locks. A previous completion says nothing about later activity. When there is no work, leave character versions and the audit trail alone.

Keep the changes, completion record and audit events in one transaction. Report removal only after confirming the commit on the original connection. If confirmation fails, stop account deletion so the host can investigate and retry. Preserve decisions while removing identifiers, including references to a moderator on another player's records. The [retention table](README.md#what-happens-when-you-erase-personal-data) describes the host's review responsibilities.
