---
title: Manager
description: The manager pages — the ActivityPub admin page with its five tabs, the self-service My ActivityPub page, and the ActivityPub tab of the resource form.
sidebar_position: 8
---

# The manager pages

The extra adds two pages to the MODX manager:

- the **ActivityPub** page for administrators (**Extras → ActivityPub**), with five tabs: **Actors**, **Followers**, **Inbound**, **Activities** and **Remote**,
- the **My ActivityPub** page for actor owners (**User → My ActivityPub**).

This chapter covers the admin page, the self-service page, and the ActivityPub tab of the resource form.

## The admin page

### Actors

The list of your actors, with their type, username, display name, profile URL, avatar and the manually-approves-followers flag. From here you can:

- **create an actor** — the create window lists only MODX users that do not have an actor yet (a user can own at most one), an actor type (Person, Application, Group, Organization or Service) and the approval checkbox. The username comes from the user name and is made URL-safe; if it is already taken, `-2`, `-3` … is added. You cannot type the username yourself,
- **edit** an actor, inline or through the window — the type, display name, profile URL, avatar and the approval flag can change. The username is not edited here; use **Rename Actor**,
- **rename** an actor — the context menu offers **Rename Actor**; see [Renaming an actor](#renaming-an-actor),
- **remove** an actor — see [Removing an actor](#removing-an-actor).

Each actor gets a public key the first time it is needed. Keys are made by the site, never typed in and never shown in the grid.

### Followers

The list of the remote followers, filterable by actor and searchable. From here you can:

- **approve / unapprove** a follower, inline or through the context menu. Approving a follower of an actor that requires approval also sends an `Accept` to the follower's own inbox, so their server knows the follow went through. If that send fails it is only logged — the approval itself is kept,
- **remove** followers, one or several at a time.

### Inbound

The activity your site received from the fediverse: the time, the type, the remote actor, the target and the local resource it belongs to. Removing a row takes that reply, like or share back out of the post's public collections.

### Activities

The history of what your actors published: the type, the time, the actor and the local resource. A hand-written post has no resource title, so the column shows a one-line excerpt and the audience instead. This tab is read-only except for removal: removing an activity row removes the post and its collections from the public outbox.

With outbound approval on, the **Review** column shows *Awaiting approval*, *Approved* or *Not reviewed*, and **Awaiting approval only** filters the list. Users with `activitypub_moderate_outbound` get **Approve post** (it shows the frozen snapshot — never the live page — and approves exactly that version) and **Reject post** (removes the pending row; the post stays on the site). See [Publishing → Outbound approval](./publishing.md#outbound-approval).

### Remote

From here your actors can **like** and **boost** any public post of the fediverse:

1. paste the **URL of the remote post** into the toolbar field — it must be the URL of an ActivityPub post (a `Note` and similar); the extra fetches it and reads its author,
2. pick the **local actor** that sends the interaction — the list defaults to the site actor,
3. press **Like** or **Boost** and confirm.

What happens then:

- the like or boost is signed with the actor's key and delivered: a **Like** goes to the remote author's inbox, a **Boost** also goes to your actor's followers, so it shows up in their timelines,
- the sent interaction is listed in the grid below, with its type, time, actor, the remote post and its author,
- a post this actor already liked or boosted is refused with a message; an undo frees it for a new like,
- posts on hosts you have blocked are refused before any request is made.

The grid's context menu offers:

- **Undo** — takes the like or boost back on the remote server and removes the row,
- **Remove** (single or selected) — deletes the local record only. Nothing is retracted on the remote server, and the post can be liked again afterwards.

## The My ActivityPub page

The self-service page is for the logged-in user's **own** actor. A user owns at most one actor, and the page always works on that one — never on anyone else's.

An actor that is not pending deletion has a **Profile** tab under the configuration cog and a **Rename Actor** button (the same window the admin grid offers). An actor that is pending deletion still renders, with a warning, and the Profile tab is left out until an administrator restores or purges the actor.

A user who can open the page but has no actor yet sees a message saying so; if they may also create one, a **Create actor** button opens the same create window the admin grid offers.

### The notification box

Above the tabs, the notification box shows the **unread notifications** of the actor, split by type:

- **Likes** and **Shares** — new likes and shares of the actor's own posts,
- **Replies** — new replies to the actor's own posts,
- **Followers** — new followers of the actor.

Each type links to the matching list: followers open the **Followers** tab filtered to pending requests, likes, replies and shares open the **Interactions** tab with the type filter applied. **Mark all read** clears every notification.

The checkboxes of the **Notification Preferences** tab (likes, replies, shares, new followers) control which types are reported. Turning a type off hides its count, but the notifications keep being recorded — turning it back on shows what arrived while it was off.

### The Profile tab

The Profile tab under the configuration cog edits the actor's own public details:

- **Type** — Person, Application, Group, Organization or Service,
- **Display Name** — at most 100 characters,
- **Profile** — the profile URL, at most 255 characters,
- **Avatar** — the avatar URL, at most 255 characters,
- **Manually Approves Followers** — when on, new followers wait for an approval.

Values are trimmed and limited to those lengths. The username is not edited here: use **Rename Actor**. Saving stores the new values and sends the updated details to the actor's followers. A save that changes nothing sends nothing.

### The Posts tab

The Posts tab is a simple composer and a list of the actor's own posts. It is the only place a post is written by hand.

The composer is a text area. The audience select offers the same **Public**, **Unlisted** and **Followers** levels as the resource tab, and the character counter is set to 500, which is Mastodon's default limit. An empty or oversized post is refused before it is sent.

A post written here is **not** a MODX resource and has **no page on your site**. It appears in your followers' timelines according to the chosen audience — the note above the composer says so.

The list shows only the actor's own posts, newest first, with an excerpt, the audience and the dates. Deleted posts disappear from the list. The context menu offers:

- **Edit** — loads the full content back into the composer,
- **Delete** — asks first, then removes the post everywhere. Deleting an already deleted post just says so and changes nothing.

### The Remote tab

Users with `activitypub_view_outbound` get a **Remote** tab: the same list as the manager page's Remote tab, limited to the likes and boosts **their own actor** has sent. The server enforces this — the page sends `own=1` with every request, and in that mode the list, **View payload**, **Like**, **Boost**, **Undo** and **Remove** act only on the caller's own actor and its rows, whatever actor or row id the request names.

There is no actor picker: Like and Boost always send as your actor. Those buttons, Undo and Remove also need `activitypub_publish`; without it the tab is read-only, and it is read-only for an actor pending deletion.

### The Moderation tab

The Moderation tab holds vertical tabs, like the configuration cog:

- **Mute** — enter a remote actor URI and press **Mute actor** to hide its replies and interactions on your posts, or **Unmute actor** to undo it (use the same URI you muted).
- **Report** — the remote actor, an optional activity or content URI, and a reason. **Submit local report** stores the report for the site moderators; it is not sent to other servers.
- **Moderator tools** — only for users with `activitypub_moderate_inbound`: **Review inbound** opens the inbound review grid and **Local reports** opens the report list. A moderator who has no actor yet (and therefore no tabs) sees these tools on the page itself.

**Manage actor** in the Interactions and Followers grids opens this tab with the actor filled in on both forms: on the Report tab when the row names an activity, on the Mute tab otherwise.

### The Linked account tab

The Linked account tab links the actor to a Mastodon account. There is no login redirect: you paste the instance address and an access token.

1. On the Mastodon instance, open **Preferences → Development → New application**, create an application with the `read:accounts` and `write:statuses` scopes, and copy its **access token**.
2. On this page, enter the instance address (`mastodon.social`, or `https://mastodon.social/` — no path or port) and paste the token. Once the typed address looks like a real instance, a helper link under the **Instance** field opens `{instance}/settings/applications/new` on the instance in a new tab — the same page as **Preferences → Development → New application**.
3. Press **Link account**. The token is checked against the instance before anything is stored, and it is stored encrypted. The page then shows the account handle, the display name, the avatar, the verification date, a **Cross-post new posts to this account** checkbox and **Unlink account** (with a confirmation).

Pasting a new token for the same instance replaces the old one and keeps the cross-post setting; it also clears the "re-link" warning that appears when the instance has rejected the stored token. Unlinking deletes the token and the account details here — posts already mirrored stay on the instance, and the only way to revoke the token itself is to delete the application on the instance (or unlink here).

#### What cross-posting mirrors

With the checkbox on, every newly published article and every new post written in the composer is mirrored to the linked Mastodon account:

- **An article** becomes the title, a blank line, the permalink, and the resource's hashtags — for example `Hello world`, a blank line, `https://example.com/article`, a blank line, `#modx`,
- **A post from the composer** becomes its text,
- **The audience maps to the Mastodon visibility**: public → public, unlisted → unlisted, followers → followers-only,
- **Long text is shortened** with one ellipsis, but the permalink is never cut,
- **Edits and deletes are mirrored too**, as long as the mirror still exists. Mastodon 3.5 or newer is needed for edits,
- **Nothing older is mirrored** — posts published before the account was linked stay where they are.

If a mirror cannot be updated or deleted anymore (the instance refused it, or it was already removed there), it is left alone and never retried; re-linking does not revive it. Mirrors are kept for a year by default; after that the extra can no longer edit or delete them on the instance — see [Configuration → Cross-post queue retention](./configuration.md#cross-post-queue-retention).

## Renaming an actor

A rename changes the username only. The actor, its key, its followers and its posts stay exactly as they are — nobody has to follow again.

- **Followers keep following.** Nothing changes for them.
- **Old links keep working.** They redirect to the new address.
- **The old name stays reserved.** No other actor can ever take it.
- **The followers are told.** An update is sent out so their servers show the new name.

The new username may only use lowercase letters, digits and dashes, and is at most 90 characters long. Uppercase letters, underscores, dots and `@` are refused with a clear message.

## Removing an actor

Removing an actor happens in two steps. First the actor is marked as deleted and every approved follower is sent a signed `Delete`. The actor, its followers and its history stay in place until the last of those messages has been delivered — that way no link breaks and remote servers can verify the message. When nothing is left to deliver, the actor and its data are removed for good.

While an actor is pending deletion, the grid marks it with a "(pending deletion)" suffix, and it is hidden by default — the toolbar's **Show deleted** filter lists it again. A pending deletion can still be undone by an administrator; after the cleanup it is gone.

## The ActivityPub tab of the resource form

The resource edit form gains an **ActivityPub** tab. It shows for resources whose state actually federates: it is hidden for a brand new resource and for resources whose template the `activitypub.templates` filter leaves out. An excluded resource keeps its tab — the exclude checkbox is how exclusion is undone.

The tab carries:

- **Exclude from ActivityPub** — the checkbox opts the resource out of federation. When the resource is excluded, the tab shows an "excluded" banner; unchecking it re-includes the resource on the next save,
- **Audience** — **Public**, **Unlisted** or **Followers**, the same levels the composer offers,
- **Hashtags** — a comma-separated list added to the post,
- **Interactions & Post Activity viewer** — the replies, likes and shares this resource received, with summary counts, a filterable and searchable list, paging, and a friendly notice when nothing has arrived yet.

All fields save with the resource form: save the resource and the values are stored at the same time.
