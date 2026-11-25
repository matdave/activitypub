<?php

$_lang['activitypub'] = 'ActivityPub';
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

$_lang['activitypub.manage.actor'] = 'Actors';
$_lang['activitypub.manage.actor_desc'] = 'Manage Actors in your ActivityPub application.';
$_lang['activitypub.manage.activity'] = 'ActivityStream';
$_lang['activitypub.manage.activity_desc'] = 'Review and manage your Activities in your ActivityPub application.';
$_lang['activitypub.manage.follower'] = 'Followers';
$_lang['activitypub.manage.follower_desc'] = 'Review and approve the followers of your actors.';
$_lang['activitypub.manage.inbound'] = 'Inbound';
$_lang['activitypub.manage.inbound_desc'] = 'Review the activities delivered to your inboxes.';

$_lang['activitypub.home.page_title'] = 'ActivityPub Dashboard';

$_lang['activitypub.actor.page_title'] = 'Actors';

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

// remove confirmations, [[+name]] is the removed row's label
$_lang['activitypub.actor_remove_confirm'] = 'Remove the actor [[+name]] and all of its followers and activities?';
$_lang['activitypub.actor_remove_multiple_confirm'] = 'Remove the selected actors and all of their followers and activities?';
$_lang['activitypub.follower_remove_confirm'] = 'Remove the follower [[+name]]?';
$_lang['activitypub.follower_remove_multiple_confirm'] = 'Remove the selected followers?';
$_lang['activitypub.activity_remove_confirm'] = 'Remove the activity [[+name]] from the outbox history?';
$_lang['activitypub.activity_remove_multiple_confirm'] = 'Remove the selected activities?';
$_lang['activitypub.inbound_remove_confirm'] = 'Remove the inbound activity [[+name]]?';
$_lang['activitypub.inbound_remove_multiple_confirm'] = 'Remove the selected inbound activities?';

// combo empty text, referenced by the manager combos
$_lang['activitypub.combo.empty.directive'] = '- select -';

// the backfill snippet
$_lang['activitypub.snippet.backfill_desc'] = 'Publish the resources that were published before ActivityPub was installed.';
$_lang['activitypub.snippet.backfill_start_id_desc'] = 'The cursor: only resources with a greater id are read.';
$_lang['activitypub.snippet.backfill_limit_desc'] = 'The number of resources to read, 0 for all of them.';
$_lang['activitypub.snippet.backfill_context_desc'] = 'The context key to read, empty for every context.';
$_lang['activitypub.snippet.backfill_deliver_desc'] = 'Federate the created posts, off by default.';
$_lang['activitypub.snippet.backfill_dry_run_desc'] = 'Report what would be created without writing anything.';
$_lang['activitypub.snippet.backfill_include_excluded_desc'] = 'Ignore the activitypubExclude template variable.';
