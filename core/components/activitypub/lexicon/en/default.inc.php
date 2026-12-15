<?php

$_lang['activitypub'] = 'ActivityPub';
$_lang['activitypub.admin'] = 'ActivityPub Admin';
$_lang['activitypub.desc'] = 'Manage your ActivityPub application';

$_lang['activitypub.field.fullname'] = 'Display Name';
$_lang['activitypub.field.type'] = 'Type';
$_lang['activitypub.field.icon'] = 'Avatar';
$_lang['activitypub.field.profile'] = 'Profile';
$_lang['activitypub.field.createdon'] = 'Created On';
$_lang['activitypub.field.summary'] = 'Summary';
$_lang['activitypub.field.actor'] = 'Actor';
$_lang['activitypub.field.pagetitle'] = 'Pagetitle';
$_lang['activitypub.field.public'] = 'Public';
$_lang['activitypub.field.sensitive'] = 'Sensitive';
$_lang['activitypub.field.user'] = 'User';
$_lang['activitypub.field.manuallyApprovesFollowers'] = 'Manually Approves Followers';
$_lang['activitypub.field.follower'] = 'Follower';
$_lang['activitypub.field.approved'] = 'Approved';
$_lang['activitypub.field.target'] = 'Target';
$_lang['activitypub.field.remoteid'] = 'Remote ID';
$_lang['activitypub.field.object'] = 'Remote post';
$_lang['activitypub.field.remoteactor'] = 'Remote actor';
$_lang['activitypub.field.editedon'] = 'Edited On';

$_lang['activitypub.manage.actor'] = 'Actors';
$_lang['activitypub.manage.actor_desc'] = 'Manage Actors in your ActivityPub application.';
$_lang['activitypub.manage.activity'] = 'ActivityStream';
$_lang['activitypub.manage.activity_desc'] = 'Review and manage your Activities in your ActivityPub application.';
$_lang['activitypub.manage.follower'] = 'Followers';
$_lang['activitypub.manage.follower_desc'] = 'Review and approve the followers of your actors.';
$_lang['activitypub.manage.inbound'] = 'Inbound';
$_lang['activitypub.manage.inbound_desc'] = 'Review the activities delivered to your inboxes.';
$_lang['activitypub.manage.remote'] = 'Remote';
$_lang['activitypub.manage.remote_desc'] = 'Like and boost (Announce) posts of the fediverse with your actors, and review what was sent.';

$_lang['activitypub.home.page_title'] = 'ActivityPub Dashboard';

// the self-service page: menu, header, review box, tabs
$_lang['activitypub.account'] = 'My ActivityPub';
$_lang['activitypub.account_desc'] = 'Manage your own actor: your activity, followers and the interactions on your posts.';
$_lang['activitypub.account.page_title'] = 'My ActivityPub';
$_lang['activitypub.account.header_desc'] = 'Your ActivityPub actor, its activity and its followers.';
$_lang['activitypub.account.no_actor'] = 'You do not have an ActivityPub actor yet. Ask an administrator to create one for you.';
$_lang['activitypub.account.no_actor_create'] = 'You do not have an ActivityPub actor yet. Create one to start federating.';
$_lang['activitypub.account.create_actor'] = 'Create actor';
$_lang['activitypub.account.actor_uri'] = 'Actor URI';
$_lang['activitypub.account.deleted'] = 'This actor is pending deletion. Its activity and followers are read-only until an administrator restores or purges it.';
$_lang['activitypub.account.new_activity'] = 'New activity';
$_lang['activitypub.account.none'] = 'No new activity.';
$_lang['activitypub.account.mark_all_read'] = 'Mark all read';
$_lang['activitypub.account.like'] = 'Likes';
$_lang['activitypub.account.reply'] = 'Replies';
$_lang['activitypub.account.share'] = 'Shares';
$_lang['activitypub.account.follow'] = 'Followers';
$_lang['activitypub.account.pending_followers'] = 'Pending follow requests';
$_lang['activitypub.account.toggle_like'] = 'Notify me about likes';
$_lang['activitypub.account.toggle_reply'] = 'Notify me about replies';
$_lang['activitypub.account.toggle_share'] = 'Notify me about shares';
$_lang['activitypub.account.toggle_follow'] = 'Notify me about new followers';
$_lang['activitypub.account.tab_activity'] = 'Activity';
$_lang['activitypub.account.tab_activity_desc'] = 'The outbox history of your actor.';
$_lang['activitypub.account.tab_followers'] = 'Followers';
$_lang['activitypub.account.tab_followers_desc'] = 'The remote followers of your actor. Approve, unapprove or remove them here.';
$_lang['activitypub.account.tab_inbound'] = 'Interactions';
$_lang['activitypub.account.tab_inbound_desc'] = 'The replies, likes and shares your posts received from the fediverse.';
$_lang['activitypub.account.empty_activity'] = 'Your actor has not published any activity yet.';
$_lang['activitypub.account.empty_inbound'] = 'Your posts have not received any fediverse interaction yet.';
$_lang['activitypub.account.empty_followers'] = 'Your actor has no followers yet.';
$_lang['activitypub.account.view_payload'] = 'View payload';
$_lang['activitypub.account.filter_pending'] = 'Pending only';
$_lang['activitypub.account.all_followers'] = 'All followers';
$_lang['activitypub.account.err_prefs'] = 'The notification preferences could not be read.';
$_lang['activitypub.account.err_type'] = 'One of the notification types is not supported.';
$_lang['activitypub.account.err_save'] = 'The notification preferences could not be saved.';

// the Posts section of the self-service page: the plain-text composer and the
// caller's own statuses. A status has no page on the site; its canonical
// object URI is {actor}/posts/{activity id}
$_lang['activitypub.status.tab_posts'] = 'Posts';
$_lang['activitypub.status.title'] = 'Post';
$_lang['activitypub.status.composer_desc'] = 'Write plain text. Your post has no page on this site; it is delivered to your followers and appears in their timelines according to the audience you choose.';
$_lang['activitypub.status.content'] = 'Post';
$_lang['activitypub.status.column_excerpt'] = 'Post';
$_lang['activitypub.status.empty'] = 'You have not published a post yet.';
$_lang['activitypub.status.post'] = 'Post';
$_lang['activitypub.status.update'] = 'Update post';
$_lang['activitypub.status.cancel'] = 'Cancel';
$_lang['activitypub.status.edit'] = 'Edit';
$_lang['activitypub.status.delete'] = 'Delete';
$_lang['activitypub.status.counter'] = 'Characters left:';
$_lang['activitypub.status.delete_confirm'] = 'Delete this post? A federated Delete (Tombstone) is sent to your followers and the post cannot be restored.';
$_lang['activitypub.status.audience_public'] = 'Public';
$_lang['activitypub.status.audience_unlisted'] = 'Unlisted';
$_lang['activitypub.status.audience_followers'] = 'Followers';
$_lang['activitypub.status.msg_created'] = 'The post was published.';
$_lang['activitypub.status.msg_updated'] = 'The post was updated.';
$_lang['activitypub.status.msg_unchanged'] = 'Nothing changed: the post was not updated.';
$_lang['activitypub.status.msg_deleted'] = 'The post was deleted.';
$_lang['activitypub.status.msg_already_deleted'] = 'The post was already deleted; nothing was sent.';
$_lang['activitypub.status.err_no_actor'] = 'You need an ActivityPub actor before you can post.';
$_lang['activitypub.status.err_empty'] = 'The post is empty.';
$_lang['activitypub.status.err_too_long'] = 'The post is longer than the allowed length.';
$_lang['activitypub.status.err_audience'] = 'The chosen audience is not supported.';
$_lang['activitypub.status.err_ns'] = 'No post specified.';
$_lang['activitypub.status.err_nfs'] = 'The post was not found.';
$_lang['activitypub.status.err_deleted'] = 'The post is deleted and cannot be edited.';
$_lang['activitypub.status.err_save'] = 'The post could not be saved.';
$_lang['activitypub.status.err_service'] = 'The ActivityPub service is unavailable.';


// the delivery queue banner: a standing configuration error, not dismissible
$_lang['activitypub.queue.banner_title'] = 'Delivery queue is not draining';
$_lang['activitypub.queue.banner_message'] = '[[+count]] deliveries are waiting in the queue and the oldest has been there for over 90 minutes. Add this cron job so retries run:';
$_lang['activitypub.queue.banner_message_one'] = '1 delivery is waiting in the queue and has been there for over 90 minutes. Add this cron job so retries run:';
$_lang['activitypub.queue.banner_cron'] = 'Cron job';

$_lang['activitypub.actor.page_title'] = 'Actors';
$_lang['activitypub.actor_pending_deletion'] = '(pending deletion)';
$_lang['activitypub.actor_removed'] = '(actor removed)';
$_lang['activitypub.actor.filter_showdeleted'] = 'Show deleted';
$_lang['activitypub.actor.filter_showdeleted_active'] = 'Active';
$_lang['activitypub.actor.filter_showdeleted_all'] = 'Include deleted';

$_lang['activitypub.activity.page_title'] = 'Activity';

// actor create/edit window
$_lang['activitypub.actor.create'] = 'Create Actor';
$_lang['activitypub.actor.update'] = 'Edit Actor';
$_lang['activitypub.actor.remove'] = 'Remove Actor';
$_lang['activitypub.actor_exists'] = 'An actor for this user already exists.';
$_lang['activitypub.actor_err_ns'] = 'No actor specified.';
$_lang['activitypub.actor_err_nfs'] = 'The actor was not found.';
$_lang['activitypub.actor_err_save'] = 'Unable to save the actor.';
$_lang['activitypub.actor_err_remove'] = 'Unable to remove the actor.';
$_lang['activitypub.actor_err_type'] = 'The given actor type is not supported.';
$_lang['activitypub.user_err_ns'] = 'Please choose a user.';
$_lang['activitypub.user_err_nf'] = 'The selected user does not exist.';

// follower approval
$_lang['activitypub.follower.approve'] = 'Approve';
$_lang['activitypub.follower.unapprove'] = 'Unapprove';
$_lang['activitypub.follower.filter_approved'] = 'Approved';
$_lang['activitypub.follower.filter_approved_all'] = 'All';
$_lang['activitypub.follower.filter_approved_yes'] = 'Yes';
$_lang['activitypub.follower.filter_approved_no'] = 'No';
$_lang['activitypub.follower_err_ns'] = 'No follower specified.';
$_lang['activitypub.follower_err_nfs'] = 'The follower was not found.';
$_lang['activitypub.follower_err_save'] = 'Unable to save the follower.';
$_lang['activitypub.follower_err_remove'] = 'Unable to remove the follower.';

// activity + inbound removal
$_lang['activitypub.activity_err_ns'] = 'No activity specified.';
$_lang['activitypub.activity_err_nfs'] = 'The activity was not found.';
$_lang['activitypub.activity_err_remove'] = 'Unable to remove the activity.';
$_lang['activitypub.inbound_err_ns'] = 'No inbound activity specified.';
$_lang['activitypub.inbound_err_nfs'] = 'The inbound activity was not found.';
$_lang['activitypub.inbound_err_remove'] = 'Unable to remove the inbound activity.';

// the Remote tab: outbound Like/Boost (Announce) to remote posts
$_lang['activitypub.remote.object_url'] = 'URL of the remote post';
$_lang['activitypub.remote.like'] = 'Like';
$_lang['activitypub.remote.boost'] = 'Boost';
$_lang['activitypub.remote.undo'] = 'Undo';
$_lang['activitypub.remote.like_confirm'] = 'Like this post with the selected actor? The Like is signed and delivered to its author.';
$_lang['activitypub.remote.boost_confirm'] = 'Boost this post with the selected actor? The Announce is delivered to its author and your followers.';
$_lang['activitypub.remote_err_input'] = 'Choose an actor and paste the URL of the remote post.';
$_lang['activitypub.remote_err_ns'] = 'No outbound record specified.';
$_lang['activitypub.remote_err_nfs'] = 'The outbound record was not found.';
$_lang['activitypub.remote_err_already_liked'] = 'This actor has already liked this post.';
$_lang['activitypub.remote_err_already_announced'] = 'This actor has already boosted this post.';
$_lang['activitypub.remote_err_blocked_host'] = 'The remote host is on the blocklist; nothing was sent.';
$_lang['activitypub.remote_err_remote_unreachable'] = 'The remote object or actor could not be fetched, or the delivery was not accepted.';
$_lang['activitypub.remote_err_placeholder_base'] = 'The base URL of this site is a placeholder (e.g. http://localhost); nothing is federated.';
$_lang['activitypub.remote_err_not_ready'] = 'The ActivityPub tables are not installed yet.';
$_lang['activitypub.remote_err_not_found'] = 'No stored Like or Boost of this post was found.';
$_lang['activitypub.remote_err_undo_failed'] = 'The Undo was not delivered; the record is kept, nothing was retracted.';
$_lang['activitypub.remote_err_save_failed'] = 'The activity was sent but could not be recorded locally; try again (it may be sent twice).';

// the manager payload viewers ("View payload" in the grid menus): every
// window renders the payload as encoded text only, never as HTML
$_lang['activitypub.payload.title'] = 'Payload';
$_lang['activitypub.payload.copy'] = 'Copy';
$_lang['activitypub.payload.copied'] = 'Copied';
$_lang['activitypub.payload.loading'] = 'Loading...';
$_lang['activitypub.payload.err'] = 'The payload could not be loaded.';
$_lang['activitypub.payload.not_json'] = 'The stored text is not valid JSON; showing it verbatim:';

// the inbound payload viewer shows the raw stored activity as received
$_lang['activitypub.inbound.view_payload'] = 'View payload';
$_lang['activitypub.inbound.payload_title'] = 'Inbound payload - as received';
$_lang['activitypub.inbound.payload_note'] = 'The raw activity document the remote server delivered to the inbox, stored as received.';
$_lang['activitypub.inbound_err_payload_missing'] = 'The stored payload of this inbound activity is empty; nothing to show.';

// the activity viewer rebuilds the document through the public API pipeline,
// so it shows what the API serves now, never a historical snapshot
$_lang['activitypub.activity.view_payload'] = 'View payload';
$_lang['activitypub.activity.payload_title'] = 'Activity payload - as served now';
$_lang['activitypub.activity.payload_note'] = 'Rebuilt from the current database state: what the public API serves now, not a historical snapshot.';
$_lang['activitypub.activity_err_actor_missing'] = 'The actor of this activity no longer exists; the payload cannot be rebuilt.';

// the outbound viewer shows the exact delivery bytes that were stored
$_lang['activitypub.remote.view_payload'] = 'View payload';
$_lang['activitypub.remote.payload_title'] = 'Outbound payload - as delivered';
$_lang['activitypub.remote.payload_note'] = 'The exact delivery that was sent to the remote server.';
$_lang['activitypub.remote_err_payload_missing'] = 'The stored payload of this outbound record is empty; nothing to show.';

// remove confirmations; single-row keys take [[+name]] from the clicked record, bulk keys get no placeholders
$_lang['activitypub.actor_remove_confirm'] = 'Remove the actor [[+name]]? It is marked as deleted now and a signed Delete is sent to its followers; the actor is permanently removed once its queued deliveries finish.';
$_lang['activitypub.actor_remove_multiple_confirm'] = 'Remove the selected actors? They are marked as deleted now and a signed Delete is sent to their followers; each actor is permanently removed once its queued deliveries finish.';
$_lang['activitypub.follower_remove_confirm'] = 'Remove the follower [[+name]]?';
$_lang['activitypub.follower_remove_multiple_confirm'] = 'Remove the selected followers?';
$_lang['activitypub.activity_remove_confirm'] = 'Remove the activity [[+name]] from the outbox history?';
$_lang['activitypub.activity_remove_multiple_confirm'] = 'Remove the selected activities?';
$_lang['activitypub.inbound_remove_confirm'] = 'Remove the inbound activity [[+name]]?';
$_lang['activitypub.inbound_remove_multiple_confirm'] = 'Remove the selected inbound activities?';
$_lang['activitypub.remote_undo_confirm'] = 'Undo the stored [[+name]]? A federated Undo is sent and the post is freed for a new Like or Boost.';
$_lang['activitypub.remote_remove_confirm'] = 'Remove the record of [[+name]] from the local history only? Nothing is undone on the remote server.';
$_lang['activitypub.remote_remove_multiple_confirm'] = 'Remove the selected records from the local history only? Nothing is undone on the remote servers.';

// combo empty text, referenced by the manager combos
$_lang['activitypub.combo.empty.directive'] = '- select -';

// the resource edit tab (the ActivityPub tab of the resource form)
$_lang['activitypub.resource.tab_desc'] = 'How this resource federates as an ActivityPub post. The audience and hashtags below apply when the resource is saved; the exclude checkbox opts the resource out.';
$_lang['activitypub.resource.audience'] = 'Audience';
$_lang['activitypub.resource.audience_desc'] = 'Who receives the post: Public lists it in the public outbox, Unlisted keeps it readable but out of the public timeline, Followers delivers it to your followers only.';
$_lang['activitypub.resource.hashtags'] = 'Hashtags';
$_lang['activitypub.resource.hashtags_desc'] = 'Comma-separated hashtags merged into the post tags, e.g. modx, webdev.';
$_lang['activitypub.resource.exclude'] = 'Exclude from ActivityPub';
$_lang['activitypub.resource.exclude_desc'] = 'Never federate this resource.';
$_lang['activitypub.resource.excluded'] = 'This resource is excluded from ActivityPub. Uncheck "Exclude from ActivityPub" to federate it again.';
$_lang['activitypub.resource.viewer_coming'] = 'A viewer for the replies, likes and shares of this post arrives in the next release.';
$_lang['activitypub.resource.activity_title'] = 'Interactions & Post Activity';
$_lang['activitypub.resource.activity_desc'] = 'Inbound fediverse activity received for this post, including replies, likes, and shares.';
$_lang['activitypub.resource.no_activity'] = 'No fediverse activity recorded for this resource yet.';
$_lang['activitypub.resource.replies'] = 'Replies';
$_lang['activitypub.resource.likes'] = 'Likes';
$_lang['activitypub.resource.shares'] = 'Shares';
$_lang['activitypub.resource.total_interactions'] = 'Total';
$_lang['activitypub.resource.type_reply'] = 'Reply';
$_lang['activitypub.resource.type_like'] = 'Like';
$_lang['activitypub.resource.type_share'] = 'Share';
$_lang['activitypub.filter.all'] = 'All';
$_lang['activitypub.filter.clear'] = 'Clear';

// the backfill snippet
$_lang['activitypub.snippet.backfill_desc'] = 'Publish the resources that were published before ActivityPub was installed. The snippet is called activitypubBackfill.';
$_lang['activitypub.snippet.backfill_start_id_desc'] = 'The cursor: only resources with a greater id are read.';
$_lang['activitypub.snippet.backfill_limit_desc'] = 'The number of resources to read, 0 for all of them.';
$_lang['activitypub.snippet.backfill_context_desc'] = 'The context key to read, empty for every context.';
$_lang['activitypub.snippet.backfill_deliver_desc'] = 'Federate the created posts, off by default.';
$_lang['activitypub.snippet.backfill_dry_run_desc'] = 'Report what would be created without writing anything.';
$_lang['activitypub.snippet.backfill_include_excluded_desc'] = 'Ignore the per-resource opt-out (the ActivityPub tab of the resource).';
$_lang['activitypub.snippet.backfill_site_url_desc'] = 'The base URL of the site, e.g. https://example.tld; the override applies to this run only and is never written to the database.';
$_lang['activitypub.snippet.backfill_allow_placeholder_desc'] = 'Write the rows even when the base URL is a placeholder, e.g. http://localhost.';
$_lang['activitypub.snippet.backfill_repair_cc_desc'] = 'Rewrite the cc of the rows that were written already, no new rows.';
