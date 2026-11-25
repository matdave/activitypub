<?php
require __DIR__ . '/../vendor/autoload.php';
use xPDO\xPDO;
$xpdo = new xPDO('mysql:host=localhost;dbname=unused;charset=utf8mb4', '', '', array(xPDO::OPT_TABLE_PREFIX => ''));
$xpdo->setLogLevel(xPDO::LOG_LEVEL_ERROR);
$xpdo->addPackage('MatDave\ActivityPub\Model', dirname(__DIR__) . '/src/', null, 'MatDave\\ActivityPub\\');
$q = $xpdo->newQuery(\MatDave\ActivityPub\Model\Activity::class);
$q->where(['resource:IN' => [1, 2]]);
$q->orCondition(['inReplyTo' => 'https://x/activitypub/users/a/posts/7']);
$q->sortby('createdon', 'DESC');
$q->limit(10, 10);
var_dump($q->construct());
echo "SQL: ", $q->sql, "\n";
