<?php

$_lang['setting_activitypub.nodeName'] = 'Node name';
$_lang['setting_activitypub.nodeName_desc'] = 'The name of your ActiviyPub node. Defaults to "site_name" if empty.';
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
