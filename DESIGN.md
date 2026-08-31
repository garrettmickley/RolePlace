# RolePlace Design

This document is the concise, authoritative statement of RolePlace's current product direction. `roleplace-full-conversation.md` preserves the exploratory discussion that led here, but proposals in that transcript are not requirements. When the two documents conflict, this document governs.

## Product idea

RolePlace is an open-source WordPress plugin for small, self-hosted, place-based freeform roleplaying communities.

It should feel like entering a place with other people, not opening a public chat archive or adopting a game-management platform. Participants create the story. RolePlace supplies the communication mechanics without attempting to direct, score, or permanently summarize their play.

## A Place is a WordPress page

The Owner constructs a Place in the WordPress block editor. Its visible structure is not prescribed by RolePlace.

Core Gutenberg blocks and the active theme provide:

- titles, descriptions, and welcome text;
- scenery, signs, menus, maps, images, and atmospheric material;
- notices and notice-board-like content;
- columns, groups, backgrounds, spacing, and other layout or presentation;
- ordinary links, buttons, and navigation.

These elements may appear beside, above, below, or between RolePlace blocks in any arrangement the Owner chooses.

RolePlace provides blocks only where RolePlace-specific behavior or state is required. The alpha therefore provides:

- **RolePlace Conversation**, which displays the Character's current conversation batch; and
- **RolePlace Interaction**, which handles Character entry and Action/Dialogue submission.

Future RolePlace blocks must satisfy the same boundary. Presence, Character controls, or other stateful interaction may belong in the plugin. Static page content does not.

## Notice Board decision

A dedicated Notice Board is not a RolePlace Core feature or a deferred 1.0 requirement.

Owner-authored persistent notices are normal WordPress content. The Owner can create a Quest Board, jobs terminal, events panel, posted rules, or any equivalent presentation with standard blocks and place it anywhere on the page. RolePlace should not duplicate this with a notices table, publishing screen, shortcode, or custom block.

A dynamic postings system may be considered as a distinct future feature if a demonstrated need requires behavior such as:

- participant submissions and Owner approval;
- Character or author attribution;
- automatic expiration or scheduling;
- conditional visibility based on RolePlace state;
- interaction, moderation, or gameplay consequences; or
- a stateful feed shared across multiple views.

Until such a need exists, WordPress owns the content.

## Conversation model

Conversation is ephemeral from the participant's perspective and is not a public history. RolePlace delivers bounded batches according to each Character's arrival and read horizon. It must not expose older conversation merely to make an empty Place appear active.

An empty Place remains usable. Its atmosphere comes from the Owner's WordPress page composition and restrained state-neutral interface copy, while the Interaction block continues to accept Action and Dialogue.

## Core boundary

Use this rule when evaluating features:

> If the Owner can author it as ordinary page content, WordPress owns it. If it depends on RolePlace users, Characters, conversation, permissions, presence, or live state, RolePlace may own it.

RolePlace is a kit of interactive primitives within WordPress, not a page builder and not a fixed Place template.

## Alpha scope

The alpha exists to validate the unusual conversation lifecycle with multiple authenticated Characters using the Conversation and Interaction blocks together. Work that does not help validate that lifecycle should not delay the experiment.
