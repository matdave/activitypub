<?php

require_once dirname(dirname(__FILE__)) . '/vendor/autoload.php';

// MODX 3 requires a global class named {Namespace}{Action}ManagerController
// (modManagerResponse::getControllerClassName); the file's return value is
// discarded, so the FQCN-return convention from MODX 2 does nothing here.
class ActivityPubAccountManagerController extends \MatDave\ActivityPub\Controllers\Account
{
}
