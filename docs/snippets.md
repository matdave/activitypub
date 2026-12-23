---
title: Front-end snippets
description: activitypubPosts and activitypubInteractions — a getPage-compatible feed of posts and articles, and the replies, likes and boosts of a post.
sidebar_position: 5.5
---

# Front-end snippets

Two snippets put the federated content on your own pages. Both work with getPage: they accept `limit` and `offset`, and write their total to the placeholder named by `totalVar` (default `total`).

A tpl is a chunk name, or `@INLINE <markup>`, or empty for the built-in markup. A chunk name that does not exist falls back to the built-in markup and logs an error. Every placeholder value has the MODX tag delimiters `[[`/`]]` encoded, so content can never run a snippet; remote HTML is additionally reduced to a small allowlist (paragraphs, line breaks, emphasis, lists, quotes, code and `http(s)` links marked `nofollow ugc`).

## activitypubPosts

Lists the local **posts** (hand-written statuses) and **articles** (federated resources), newest first. The list follows the outbox: only public posts (add `&includeUnlisted=1` for unlisted ones; followers-only posts are never listed), no deleted posts or actors, and under [outbound approval](./publishing.md#outbound-approval) only approved posts, shown as approved.

```
[[!getPage?
  &element=`activitypubPosts`
  &limit=`10`
  &type=`articles`
  &tplArticle=`myArticleTpl`
]]
[[!+page.nav]]
```

| Property | Default | |
| --- | --- | --- |
| `limit` / `offset` | `10` / `0` | Paging; `limit=0` lists everything. |
| `totalVar` | `total` | Placeholder that receives the total. |
| `type` | `all` | `all`, `posts` or `articles`. |
| `actor` | *(all)* | An actor username or id. |
| `tagVar` | `tag` | The GET parameter of the hashtag filter (`?tag=modx`, case-insensitive, `#` optional). |
| `tag` | | A fixed hashtag filter; overrides the GET parameter. |
| `sortDir` | `DESC` | `ASC` for oldest first. |
| `tpl`, `tplPost`, `tplArticle` | built-in | `tplPost`/`tplArticle` fall back to `tpl`. |
| `outputSeparator`, `toPlaceholder` | newline, | |
| `useMastodon`, `cacheTime` | `1`, `300` | See [the Mastodon source](#the-mastodon-source). |
| `dateFormat` | `Y-m-d` | For `[[+date]]`. |

Item placeholders: `idx`, `id` (the ActivityPub URI), `activity_id`, `kind` (`post`/`article`), `resource`, `status`, `url` (the article permalink; empty for a post), `link`, `name`, `name_html`, `summary`, `content`, `published` (ISO 8601), `timestamp`, `date`, `sensitive`, `audience`, `tags` (comma list), `tags_html` (links), `actor_username`, `actor_name`, `actor_url`, `actor_uri`, `replies`, `likes`, `shares`, `interactions_source` (`local`/`mastodon`), `mastodon_url`.

The hashtag filter has to render every candidate to read its tags, so on a large site a tag page costs more than a plain page.

### The hashtag landing page

`activitypub.hashtag_page` is the id of the page hashtag links point to, as `?tag=<tag>` — in the federated posts and in `[[+tags_html]]`. Create that page yourself (typically one calling `activitypubPosts`); it is not created for you. With `0` (the default), or when the page cannot be linked, tags point at the site root. Changing the setting changes the documents served from then on; posts already delivered keep the links they were sent with.

## activitypubInteractions

The replies, likes and boosts of one post: a totals tpl, then the comments (paged by `limit`/`offset`, total in `totalVar`). Without `post`, `status` or `resource` it reads the current resource. A post that is not public or unlisted, not approved, or deleted shows nothing.

```
[[!activitypubInteractions? &tplTotals=`apTotals` &tplComment=`apComment`]]
```

| Property | Default | |
| --- | --- | --- |
| `post` / `status` / `resource` | current resource | Which post. `post` is the activity id from its URI. |
| `limit` / `offset` / `totalVar` | `0` / `0` / `total` | Comment paging. |
| `tplTotals`, `tplComment` | built-in | |
| `showTotals`, `showComments` | `1`, `1` | |
| `totalsPlaceholder` | | Also put the rendered totals in this placeholder (useful with getPage, which repeats the output per page). |
| `sortDir` | `ASC` | Thread order; `DESC` for newest first. |
| `outputSeparator`, `toPlaceholder`, `useMastodon`, `cacheTime`, `dateFormat` | | As above; `dateFormat` defaults to `Y-m-d H:i`. |

Totals placeholders: `replies`, `likes`, `shares`, `comments` (the shown comment total), `source`, `post_uri`, `mastodon_url`. Comment placeholders: `idx`, `source`, `content`, `summary`, `published`, `timestamp`, `date`, `url`, `author_name`, `author_handle`, `author_url`, `author_avatar`, `in_reply_to`.

Local comments are the stored inbound replies after moderation: held replies, muted actors and blocked terms are hidden, exactly as in the federated collections. Author names come from already-cached actor documents only (no fetch during a page render); otherwise the handle is derived from the actor URI.

## The Mastodon source

When the post's owner has a linked Mastodon account and the post was cross-posted, both snippets read the interactions of the **Mastodon copy** instead of the local ones: the counts from `GET /api/v1/statuses/:id`, the comments from `/context`. Responses are cached in the MODX cache (`activitypub` provider) for `cacheTime` seconds (`0` disables the cache); a failed read is cached for at most a minute, and the snippet falls back to the local interactions meanwhile.

- The API is read anonymously, like any visitor: the cross-posting token usually has only `write:statuses`, which Mastodon refuses for reads. The token is used only when the instance refuses anonymous API reads.
- Only `public` and `unlisted` replies are shown (read with the token, the context also lists private mentions; they never reach the page).
- Mutes and blocked terms of the owner apply to the Mastodon replies too.
- The counts are Mastodon's own totals: `replies` counts direct replies and may include replies hidden here.
- A link with cross-posting switched off still counts — the copy exists. An invalidated token, or a deleted copy, means the local source.
- `&useMastodon=0` always uses the local source.
