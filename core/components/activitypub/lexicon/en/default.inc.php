<?php

$_lang['activitypub'] = 'ActivityPub';
$_lang['activitypub.admin'] = 'ActivityPub Admin';
$_lang['activitypub.desc'] = 'Manage your ActivityPub application';

$_lang['activitypub.field.fullname'] = 'Display Name';
$_lang['activitypub.field.type'] = 'Type';
$_lang['activitypub.field.icon'] = 'Avatar';
$_lang['activitypub.field.profile'] = 'Profile URL';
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
$_lang['activitypub.manage.inbound_desc'] = 'Review the activities delivered to your inboxes. Moderators can right-click an interaction to approve or hold it. Approval does not override mute or term rules.';
$_lang['activitypub.manage.remote'] = 'Remote';
$_lang['activitypub.manage.remote_desc'] = 'Like and boost (Announce) posts of the fediverse with your actors, and review what was sent.';

$_lang['activitypub.moderation.account_tab'] = 'Moderation';
$_lang['activitypub.moderation.manage_actor'] = 'Mute or report actor';
$_lang['activitypub.moderation.remote'] = 'Remote actor URI';
$_lang['activitypub.moderation.tab_mute'] = 'Mute';
$_lang['activitypub.moderation.tab_report'] = 'Report';
$_lang['activitypub.moderation.mute_desc'] = 'Mute a remote actor to hide its replies and interactions on your posts. To unmute it, enter the same URI used to mute it.';
$_lang['activitypub.moderation.report_desc'] = 'Report a remote actor, optionally naming the activity or content concerned. Reports are stored locally for the site moderators and are not sent to other servers.';
$_lang['activitypub.moderation.mute'] = 'Mute actor';
$_lang['activitypub.moderation.unmute'] = 'Unmute actor';
$_lang['activitypub.moderation.muted'] = 'The actor was muted.';
$_lang['activitypub.moderation.unmuted'] = 'The actor was unmuted.';
$_lang['activitypub.moderation.target'] = 'Remote activity or content URI (optional)';
$_lang['activitypub.moderation.reason'] = 'Report reason';
$_lang['activitypub.moderation.submit'] = 'Submit local report';
$_lang['activitypub.moderation.submitted'] = 'The local report was submitted.';
$_lang['activitypub.moderation.error'] = 'The moderation request failed.';
$_lang['activitypub.moderation.reports'] = 'Local reports';
$_lang['activitypub.moderation.reports_menu'] = 'ActivityPub reports';
$_lang['activitypub.moderation.reports_desc'] = 'Review and resolve local ActivityPub reports.';
$_lang['activitypub.moderation.empty_reports'] = 'There are no reports to display.';
$_lang['activitypub.moderation.select_report'] = 'Select a report first.';
$_lang['activitypub.moderation.reporter'] = 'Reporting actor ID';
$_lang['activitypub.moderation.status'] = 'Status';
$_lang['activitypub.moderation.all_statuses'] = 'All statuses';
$_lang['activitypub.moderation.open'] = 'Open';
$_lang['activitypub.moderation.reviewed'] = 'Reviewed';
$_lang['activitypub.moderation.dismissed'] = 'Dismissed';
$_lang['activitypub.moderation.view_report'] = 'View report';
$_lang['activitypub.moderation.mark_reviewed'] = 'Mark reviewed';
$_lang['activitypub.moderation.mark_dismissed'] = 'Dismiss report';
$_lang['activitypub.moderation.review_tools'] = 'Moderator tools';
$_lang['activitypub.moderation.review_inbound'] = 'Review inbound';
$_lang['activitypub.moderation.review_all_desc'] = 'Right-click an inbound interaction to approve or hold it. Approval does not override mute or term rules. Reports are site-wide.';
$_lang['activitypub.moderation.review_own_desc'] = 'Right-click an inbound interaction to approve or hold it. The list shows interactions on your own posts only; view-inbound permission is required to see all interactions. Approval does not override mute or term rules. Reports are site-wide.';
$_lang['activitypub.moderation.approval'] = 'Approval';
$_lang['activitypub.moderation.approved_inbound'] = 'Approved';
$_lang['activitypub.moderation.held_inbound'] = 'Held';
$_lang['activitypub.moderation.approval_unknown'] = 'Unknown';
$_lang['activitypub.moderation.approve_inbound'] = 'Approve interaction';
$_lang['activitypub.moderation.hold_inbound'] = 'Hold interaction';

$_lang['activitypub.home.page_title'] = 'ActivityPub Dashboard';

// the self-service page: menu, header, notification box, tabs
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
$_lang['activitypub.account.mark_all_read'] = 'Mark all read';
$_lang['activitypub.account.count_like'] = 'Likes';
$_lang['activitypub.account.count_reply'] = 'Replies';
$_lang['activitypub.account.count_share'] = 'Shares';
$_lang['activitypub.account.count_follow'] = 'New followers';
$_lang['activitypub.account.profile_save'] = 'Save profile';
$_lang['activitypub.account.profile_saved'] = 'The profile was saved.';
$_lang['activitypub.account.tab_profile'] = 'Profile';
$_lang['activitypub.account.tab_profile_desc'] = 'Update the public profile of your actor: display name, profile URL, avatar and follower approval.';
$_lang['activitypub.account.tab_activity'] = 'Activity';
$_lang['activitypub.account.tab_activity_desc'] = 'The outbox history of your actor.';
$_lang['activitypub.account.tab_interactions'] = 'Interactions';
$_lang['activitypub.account.tab_interactions_desc'] = 'The replies, likes and shares your posts received from the fediverse.';
$_lang['activitypub.account.tab_posts'] = 'Posts';
$_lang['activitypub.account.tab_followers'] = 'Followers';
$_lang['activitypub.account.tab_followers_desc'] = 'The remote followers of your actor. Approve, unapprove or remove them here.';
$_lang['activitypub.account.tab_remote_desc'] = 'The likes and boosts your actor has sent to remote posts. Paste the URL of a remote post to like or boost it as your actor; Undo retracts one on the remote server, Remove only deletes the local record.';
$_lang['activitypub.account.tab_config'] = 'Configuration';
$_lang['activitypub.account.tab_notifications'] = 'Notification Preferences';
$_lang['activitypub.account.tab_notifications_desc'] = 'Review what interactions you will be notified about.';
$_lang['activitypub.account.tab_linked'] = 'Linked account';
$_lang['activitypub.account.tab_linked_desc'] = 'Link a Mastodon account to this actor. On the Mastodon instance open Settings → Development → New application, create an application with the read:accounts and write:statuses scopes, then paste its access token here. The token is verified before it is stored, encrypted at rest, and never shown again.';
$_lang['activitypub.account.toggle_like'] = 'Notify me about likes';
$_lang['activitypub.account.toggle_reply'] = 'Notify me about replies';
$_lang['activitypub.account.toggle_share'] = 'Notify me about shares';
$_lang['activitypub.account.toggle_follow'] = 'Notify me about new followers';
$_lang['activitypub.account.empty_activity'] = 'Your actor has not published any activity yet.';
$_lang['activitypub.account.empty_interactions'] = 'Your posts have not received any fediverse interaction yet.';
$_lang['activitypub.account.empty_followers'] = 'Your actor has no followers yet.';
$_lang['activitypub.account.view_payload'] = 'View payload';
$_lang['activitypub.account.filter_pending'] = 'Pending only';
$_lang['activitypub.account.all_followers'] = 'All followers';
$_lang['activitypub.account.err_no_actor'] = 'You do not have an ActivityPub actor yet.';
$_lang['activitypub.account.err_deleted'] = 'This actor is pending deletion; its profile cannot be edited.';
$_lang['activitypub.account.err_prefs'] = 'The notification preferences could not be read.';
$_lang['activitypub.account.err_type'] = 'One of the notification types is not supported.';
$_lang['activitypub.account.err_save'] = 'The notification preferences could not be saved.';

// the Linked account tab: the pasted Mastodon token, its encrypted storage and
// the (not yet implemented) cross-post toggle
$_lang['activitypub.credential.instance'] = 'Instance';
$_lang['activitypub.credential.instance_desc'] = 'The public HTTPS host of the instance, for example mastodon.social. A path or a port is not accepted.';
$_lang['activitypub.credential.instance_new_app'] = 'Create a new application on this instance';
$_lang['activitypub.credential.token'] = 'Access token';
$_lang['activitypub.credential.token_desc'] = 'Paste the access token of your application.';
$_lang['activitypub.credential.link'] = 'Link account';
$_lang['activitypub.credential.unlink'] = 'Unlink account';
$_lang['activitypub.credential.unlink_confirm_title'] = 'Unlink account';
$_lang['activitypub.credential.unlink_confirm'] = 'Unlink this Mastodon account? The stored token is deleted; published posts are no longer mirrored and the already-cross-posted statuses stay on the instance.';
$_lang['activitypub.credential.enabled'] = 'Cross-post new posts to this account';
$_lang['activitypub.credential.enabled_desc'] = 'Published articles and ad-hoc posts are mirrored to the linked account as they are published. New posts only: nothing already published is backfilled.';
$_lang['activitypub.credential.crosspost_help'] = 'Cross-posting mirrors each published article (title, permalink and hashtags) and each ad-hoc post (its text) to the linked account. Edits and deletes are mirrored too, and an audience of followers becomes a followers-only status. Only new posts are mirrored: there is no backfill of older content. The stored Mastodon id is pruned after a year by default, so edits and deletes of older posts can no longer reach Mastodon.';
$_lang['activitypub.credential.invalid'] = 'The instance rejected the stored token, so cross-posting stopped. Re-link the account with a fresh token to resume.';
$_lang['activitypub.credential.verified'] = 'Verified';
$_lang['activitypub.credential.err_no_actor'] = 'You do not have an ActivityPub actor to link an account to.';
$_lang['activitypub.credential.err_token'] = 'Paste an instance and an access token.';
$_lang['activitypub.credential.err_instance'] = 'That instance address is not a public HTTPS hostname.';
$_lang['activitypub.credential.err_unauthorized'] = 'The instance rejected the token. Check that it is an access token with read:accounts access.';
$_lang['activitypub.credential.err_rate_limited'] = 'The instance is rate limiting requests. Try again in [[+retry_after]] seconds.';
$_lang['activitypub.credential.err_unreachable'] = 'The instance could not be reached.';
$_lang['activitypub.credential.err_server'] = 'The instance returned a server error. Try again later.';
$_lang['activitypub.credential.err_response'] = 'The instance returned an unexpected response.';
$_lang['activitypub.credential.err_key'] = 'The credential encryption key is missing. Ask an administrator to run the package upgrade.';
$_lang['activitypub.credential.err_save'] = 'The linked account could not be saved.';
$_lang['activitypub.credential.err_not_linked'] = 'No Mastodon account is linked to this actor.';

// the Posts section of the self-service page: the plain-text composer and the
// caller's own statuses. A status has no page on the site; its canonical
// object URI is {actor}/posts/{activity id}
$_lang['activitypub.status.title'] = 'Post';
$_lang['activitypub.status.composer_desc'] = 'Write plain text. Your post has no page on this site; it is delivered to your followers and appears in their timelines according to the audience you choose.';
$_lang['activitypub.status.content'] = 'Post';
$_lang['activitypub.status.attach'] = 'Add media';
$_lang['activitypub.status.media'] = 'Media';
$_lang['activitypub.status.media_description'] = 'Media description';
$_lang['activitypub.status.remove_attachment'] = 'Remove media';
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
$_lang['activitypub.status.err_attachments'] = 'One or more media attachments are invalid.';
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
$_lang['activitypub.actor.rename'] = 'Rename Actor';
$_lang['activitypub.actor.rename_username'] = 'New username';
$_lang['activitypub.actor.rename_confirm'] = 'Rename the actor [[+name]]? Renaming can cause problems with existing links and followers. The followers and links will attempt to be redirected to the new address.';
$_lang['activitypub.actor_rename_msg'] = 'The actor was renamed from [[+old]] to [[+username]]; a signed Update was sent to its followers.';
$_lang['activitypub.actor_rename_err_ns'] = 'Please enter a new username.';
$_lang['activitypub.actor_rename_err_nfs'] = 'The actor was not found, or you may not rename it.';
$_lang['activitypub.actor_rename_err_service'] = 'The ActivityPub service is unavailable.';
$_lang['activitypub.actor_rename_err_invalid_username'] = 'The username may only contain lowercase letters, digits and hyphens, and is at most [[+max]] characters long.';
$_lang['activitypub.actor_rename_err_unchanged'] = 'That is already the username of the actor; nothing was renamed.';
$_lang['activitypub.actor_rename_err_taken'] = 'That username is taken, or it was used by an actor before and is permanently reserved.';
$_lang['activitypub.actor_rename_err_not_ready'] = 'The usernames table is not installed yet; run the package upgrade before renaming.';
$_lang['activitypub.actor_rename_err_deleted'] = 'The actor is pending deletion; restore it before renaming.';
$_lang['activitypub.actor_rename_err_save_failed'] = 'The rename could not be saved; the actor keeps its current username.';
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
// outbound approval
$_lang['activitypub.review.column'] = 'Review';
$_lang['activitypub.review.state_pending'] = 'Awaiting approval';
$_lang['activitypub.review.state_approved'] = 'Approved';
$_lang['activitypub.review.state_unreviewed'] = 'Not reviewed';
$_lang['activitypub.review.filter_pending'] = 'Awaiting approval only';
$_lang['activitypub.review.approve'] = 'Approve post';
$_lang['activitypub.review.reject'] = 'Reject post';
$_lang['activitypub.review.audience'] = 'Audience';
$_lang['activitypub.review.approve_confirm'] = 'Approve exactly this version for federation? It is delivered to followers and served as shown below.';
$_lang['activitypub.review.reject_confirm'] = 'Reject this post version? It is removed and never federated. The post stays on the site.';
$_lang['activitypub.review_err_invalid'] = 'Invalid activity or decision.';
$_lang['activitypub.review_err_not_found'] = 'The activity or its actor no longer exists.';
$_lang['activitypub.review_err_not_held'] = 'This activity is not awaiting approval.';
$_lang['activitypub.review_err_schema'] = 'The outbound approval columns are missing; run the package upgrade.';
$_lang['activitypub.review_err_retracted'] = 'The post was unpublished or deleted; there is nothing to approve.';
$_lang['activitypub.review_err_changed'] = 'The post changed since you opened it. Review it again.';
$_lang['activitypub.review_err_save_failed'] = 'Unable to save the review.';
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

// front-end snippets
$_lang['activitypub.snippet.posts_desc'] = 'A getPage-compatible list of local posts (statuses) and articles (federated resources), newest first, with an actor filter and a ?tag= hashtag filter. The snippet is called activitypubPosts.';
$_lang['activitypub.snippet.posts_limit_desc'] = 'Items per page, 0 for all.';
$_lang['activitypub.snippet.posts_offset_desc'] = 'Items to skip (getPage sets it).';
$_lang['activitypub.snippet.posts_totalVar_desc'] = 'The placeholder that receives the total number of items.';
$_lang['activitypub.snippet.posts_type_desc'] = 'all, posts (statuses only) or articles (resources only).';
$_lang['activitypub.snippet.posts_actor_desc'] = 'An actor username or id; empty lists every actor.';
$_lang['activitypub.snippet.posts_tagVar_desc'] = 'The GET parameter that carries the hashtag filter.';
$_lang['activitypub.snippet.posts_tag_desc'] = 'A fixed hashtag filter; overrides the GET parameter.';
$_lang['activitypub.snippet.posts_sortDir_desc'] = 'DESC (newest first) or ASC.';
$_lang['activitypub.snippet.posts_includeUnlisted_desc'] = 'Also list unlisted posts; followers-only posts are never listed.';
$_lang['activitypub.snippet.posts_tpl_desc'] = 'The tpl of every item: a chunk name or @INLINE markup. Empty uses the built-in markup.';
$_lang['activitypub.snippet.posts_tplPost_desc'] = 'The tpl of a post (status); falls back to tpl.';
$_lang['activitypub.snippet.posts_tplArticle_desc'] = 'The tpl of an article (resource); falls back to tpl.';
$_lang['activitypub.snippet.posts_outputSeparator_desc'] = 'The separator between items; a newline by default.';
$_lang['activitypub.snippet.posts_toPlaceholder_desc'] = 'Set the output to this placeholder instead of returning it.';
$_lang['activitypub.snippet.posts_useMastodon_desc'] = 'Read the interaction counts of cross-posted items from the linked Mastodon account.';
$_lang['activitypub.snippet.posts_cacheTime_desc'] = 'Seconds the Mastodon API reads are cached.';
$_lang['activitypub.snippet.posts_dateFormat_desc'] = 'The PHP date() format of the [[+date]] placeholder.';
$_lang['activitypub.snippet.interactions_desc'] = 'The replies, likes and boosts of one local post: a totals tpl and a getPage-compatible list of comments. Cross-posted posts read them from Mastodon. The snippet is called activitypubInteractions.';
$_lang['activitypub.snippet.interactions_post_desc'] = 'The post (activity) id.';
$_lang['activitypub.snippet.interactions_resource_desc'] = 'The resource id; the current resource when no post, status or resource is given.';
$_lang['activitypub.snippet.interactions_status_desc'] = 'The status id.';
$_lang['activitypub.snippet.interactions_limit_desc'] = 'Comments per page, 0 for all.';
$_lang['activitypub.snippet.interactions_offset_desc'] = 'Comments to skip (getPage sets it).';
$_lang['activitypub.snippet.interactions_totalVar_desc'] = 'The placeholder that receives the total number of comments.';
$_lang['activitypub.snippet.interactions_tplTotals_desc'] = 'The tpl of the totals ([[+replies]], [[+likes]], [[+shares]]): a chunk name or @INLINE markup.';
$_lang['activitypub.snippet.interactions_tplComment_desc'] = 'The tpl of one comment: a chunk name or @INLINE markup.';
$_lang['activitypub.snippet.interactions_showTotals_desc'] = 'Render the totals.';
$_lang['activitypub.snippet.interactions_showComments_desc'] = 'Render the comments.';
$_lang['activitypub.snippet.interactions_sortDir_desc'] = 'ASC (oldest first, thread order) or DESC.';
$_lang['activitypub.snippet.interactions_outputSeparator_desc'] = 'The separator between comments; a newline by default.';
$_lang['activitypub.snippet.interactions_toPlaceholder_desc'] = 'Set the output to this placeholder instead of returning it.';
$_lang['activitypub.snippet.interactions_totalsPlaceholder_desc'] = 'Also set the rendered totals to this placeholder.';
$_lang['activitypub.snippet.interactions_useMastodon_desc'] = 'Read the interactions of cross-posted posts from the linked Mastodon account.';
$_lang['activitypub.snippet.interactions_cacheTime_desc'] = 'Seconds the Mastodon API reads are cached.';
$_lang['activitypub.snippet.interactions_dateFormat_desc'] = 'The PHP date() format of the [[+date]] placeholder.';
