<?php

$_lang['area_activitypub'] = 'ActivityPub';
$_lang['area_config'] = 'Configuration';
$_lang['area_retention'] = 'Queue retention';
$_lang['area_moderation'] = 'Moderation';
$_lang['area_server'] = 'Server';

$_lang['setting_activitypub.nodeName'] = 'Node name';
$_lang['setting_activitypub.nodeName_desc'] = 'The name of your ActivityPub node. Defaults to "site_name" if empty.';
$_lang['setting_activitypub.nodeDescription'] = 'Node description';
$_lang['setting_activitypub.nodeDescription_desc'] = 'A short description for your ActivityPub node. Defaults to the homepage description field if empty.';
$_lang['setting_activitypub.attribution'] = 'Activity attribution';
$_lang['setting_activitypub.attribution_desc'] = 'Determines which actor activities are attributed to when resources are published. "site" attributes every activity to the site actor owned by the user set in activitypub.site_user. "author" attributes activities to the actor of the user publishing the resource. "author_with_fallback" attributes activities to the author actor, falling back to the site actor when the publishing user does not have one.';
$_lang['setting_activitypub.site_user'] = 'Site actor user';
$_lang['setting_activitypub.site_user_desc'] = 'The ID of the MODX user that owns the site actor. Defaults to 1.';
$_lang['setting_activitypub.base_path'] = 'API base path';
$_lang['setting_activitypub.base_path_desc'] = 'The URI path the ActivityPub API is served under, e.g. /activitypub. It builds the actor URIs (site_url + base_path + /users/username) and the .well-known redirect targets. Normalized to a leading slash without a trailing slash; empty falls back to /activitypub. The API front controller boots before MODX and reads the same path from the ACTIVITYPUB_BASE_PATH environment variable (or base_path_manage in config/local.php), so keep that value in sync with this setting.';
$_lang['setting_activitypub.blocklist'] = 'Federation blocklist';
$_lang['setting_activitypub.blocklist_desc'] = 'Remote domains to block from federation, one per line or comma separated (e.g. spam.example). Inbox posts from blocked domains are rejected and deliveries to them are skipped.';
$_lang['setting_activitypub.templates'] = 'Publish template filter';
$_lang['setting_activitypub.templates_desc'] = 'Which resource templates publish to ActivityPub, by template id, comma or space separated (e.g. "3, 7" or "-0, -2"). Empty publishes every template. A list of positive ids only publishes those templates. Any negative id turns the list into an exclusion: every template publishes except the negated ones — template 0 is a resource without a template. Positive ids mixed into an exclusion list are ignored with a warning, as are entries that are not template ids. Only publication is gated: retracting an already published post still federates its Delete.';
$_lang['setting_activitypub.require_signed_requests'] = 'Require signed requests';
$_lang['setting_activitypub.require_signed_requests_desc'] = 'When enabled, every ActivityPub content endpoint (posts, activities, post collections, outbox, followers, liked) requires a valid HTTP signature. Anonymous fetches get 401 with a Signature challenge; signed but unauthorized fetches get 404. The WebFinger, host-meta, NodeInfo and actor documents stay anonymous. Warning: this breaks federation with servers that do not sign GET requests — enable it only when you know your peers do. Followers-only posts are already protected without this setting; it additionally hides all public content from unsigned fetchers.';
$_lang['setting_activitypub.delivery_retention_days'] = 'Delivery retention (days)';
$_lang['setting_activitypub.delivery_retention_days_desc'] = 'How many days resolved (sent or dead) ap_delivery rows are kept before the cron worker prunes them. Defaults to 30; 0 keeps them forever. Pending and sending rows are never pruned. Dead rows stay available for diagnosis until this window passes.';
$_lang['setting_activitypub.delivery_prune_batch'] = 'Delivery prune batch size';
$_lang['setting_activitypub.delivery_prune_batch_desc'] = 'The maximum number of resolved ap_delivery rows the cron worker deletes per run. Defaults to 500. A small bound keeps the first prune of a large backlog a short delete; the next run continues where this one stopped.';
$_lang['setting_activitypub.crosspost_retention_days'] = 'Cross-post retention (days)';
$_lang['setting_activitypub.crosspost_retention_days_desc'] = 'How many days sent ap_crosspost rows are kept before the cron worker prunes them. Defaults to 365; 0 keeps them forever. A sent row holds the Mastodon status id, so deleting it ends edit/delete propagation for that post: a later local edit then goes dead with reason no_remote, and a later local delete writes nothing. Pending and failed rows are never pruned.';
$_lang['setting_activitypub.crosspost_dead_retention_days'] = 'Cross-post dead retention (days)';
$_lang['setting_activitypub.crosspost_dead_retention_days_desc'] = 'How many days dead ap_crosspost rows are kept before the cron worker prunes them. Defaults to 30; 0 keeps them forever. A dead row records why a post was not mirrored; pruning it only removes that audit. Pending and failed rows are never pruned.';
$_lang['setting_activitypub.crosspost_prune_batch'] = 'Cross-post prune batch size';
$_lang['setting_activitypub.crosspost_prune_batch_desc'] = 'The maximum number of sent rows and, separately, dead rows the cron worker deletes per run. Defaults to 500. A small bound keeps the first prune of a large backlog a short delete; the next run continues where this one stopped.';
$_lang['setting_activitypub.require_approval'] = 'Require outbound approval';
$_lang['setting_activitypub.require_approval_desc'] = 'When enabled, every new or edited post (resource or status) is held with a snapshot of its content until a user with the activitypub_moderate_outbound permission approves it in the Activities tab. Only the approved snapshot is delivered, cross-posted and served; a later edit waits for its own review, and an audience can be narrowed at once but only widened by approval. Deletions are never held. Posts federated before the setting was enabled are hidden until approved. Likes, boosts, follows and profile updates are not held. Backfill is refused while this is on.';
$_lang['setting_activitypub.inbound_require_approval'] = 'Require inbound approval';
$_lang['setting_activitypub.inbound_require_approval_desc'] = 'When enabled, remote replies to local posts are stored held and stay hidden from the reply collections, counts and notifications until a moderator approves them.';
$_lang['setting_activitypub.blocked_terms'] = 'Blocked terms';
$_lang['setting_activitypub.blocked_terms_desc'] = 'Comma or newline separated terms. A remote reply containing one of them is hidden from the reply collections, counts and notifications. Changes apply on the next request.';
$_lang['setting_activitypub.hashtag_page'] = 'Hashtag landing page';
$_lang['setting_activitypub.hashtag_page_desc'] = 'The id of the resource hashtag links point to, as ?tag=<tag> (for example a page calling the activitypubPosts snippet). 0 links to the site root. The page is not created for you.';

$_lang['setting_activitypub.lit'] = 'Asset cache marker';
$_lang['setting_activitypub.lit_desc'] = 'A timestamp written automatically when the package is installed or upgraded. It busts the browser cache for the manager assets (the setting value is appended to their URLs), so it should not normally be edited.';
