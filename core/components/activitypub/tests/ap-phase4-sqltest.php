<?php
// Throwaway: verify xPDO OR-condition SQL for the inbox collection query.
require __DIR__ . '/../vendor/autoload.php';

use xPDO\xPDO;

$xpdo = new xPDO('mysql:host=localhost;dbname=unused;charset=utf8mb4', '', '', array(
    xPDO::OPT_TABLE_PREFIX => '',
));
$xpdo->setLogLevel(xPDO::LOG_LEVEL_ERROR);
$xpdo->addPackage('MatDave\ActivityPub\Model', dirname(__DIR__) . '/src/', null, 'MatDave\\ActivityPub\\');

$q = $xpdo->newQuery(\MatDave\ActivityPub\Model\Activity::class);
$q->where(['resource:IN' => [1, 2]]);
$q->orCondition(['inReplyTo' => 'https://x/activitypub/users/a/posts/7']);
$q->sortby('createdon', 'DESC');
$q->limit(10, 10);
echo "OR-SHAPE: ", $q->toSQL(), "\n\n";

$q2 = $xpdo->newQuery(\MatDave\ActivityPub\Model\Activity::class);
$q2->where(['inReplyTo' => 'https://x']);
echo "SINGLE: ", $q2->toSQL(), "\n\n";

// what happens with an empty IN array?
try {
    $q3 = $xpdo->newQuery(\MatDave\ActivityPub\Model\Activity::class);
    $q3->where(['resource:IN' => []]);
    echo "EMPTY-IN: ", $q3->toSQL(), "\n";
} catch (Throwable $e) {
    echo "EMPTY-IN threw: ", $e->getMessage(), "\n";
}

// getCount with a query object shape
$q4 = $xpdo->newQuery(\MatDave\ActivityPub\Model\Activity::class);
$q4->where(['resource:IN' => [1, 2]]);
$q4->orCondition(['inReplyTo' => 'https://x']);
$crit = $xpdo->newQuery(\MatDave\ActivityPub\Model\Activity::class);
$crit->query['where'] = $q4->query['where'];
echo "CLONED-WHERE: ", $crit->toSQL(), "\n";
