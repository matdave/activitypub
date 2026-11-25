<?php
// Throwaway: the real SQL of the Phase 4b queries, built from the Inbound map.
require __DIR__ . '/../vendor/autoload.php';
use xPDO\xPDO;
$xpdo = new xPDO('mysql:host=localhost;dbname=unused;charset=utf8mb4', '', '', array(xPDO::OPT_TABLE_PREFIX => ''));
$xpdo->setLogLevel(xPDO::LOG_LEVEL_ERROR);
$xpdo->addPackage('MatDave\ActivityPub\Model', dirname(__DIR__) . '/src/', null, 'MatDave\\ActivityPub\\');

// 1. the grouped count query of the post collections
$q = $xpdo->newQuery(\MatDave\ActivityPub\Model\Inbound::class);
$q->where([
    'type:IN' => ['Create', 'Like', 'Announce'],
    ['resource:IN' => [42, 43], 'OR:target:IN' => [
        'https://example.test/activitypub/users/alice/posts/7',
        'https://example.test/activitypub/users/alice/posts/8',
    ]],
], 'AND');
$q->groupby('resource, type, target');
$q->select([
    'resource' => 'resource',
    'type' => 'type',
    'target' => 'target',
    'total' => 'COUNT(*)',
]);
$q->construct();
echo "COUNTS: ", $q->sql, "\n\n";

// 2. the same query without any resource
$q1 = $xpdo->newQuery(\MatDave\ActivityPub\Model\Inbound::class);
$q1->where([
    'type:IN' => ['Create', 'Like', 'Announce'],
    'target:IN' => ['https://example.test/activitypub/users/alice/posts/7'],
], 'AND');
$q1->groupby('resource, type, target');
$q1->select(['resource' => 'resource', 'type' => 'type', 'target' => 'target', 'total' => 'COUNT(*)']);
$q1->construct();
echo "COUNTS-NO-RESOURCE: ", $q1->sql, "\n\n";

// 3. the replies collection query
$q2 = $xpdo->newQuery(\MatDave\ActivityPub\Model\Inbound::class);
$q2->where([
    'type' => 'Create',
    ['resource' => 42, 'OR:target:=' => 'https://example.test/activitypub/users/alice/posts/7'],
]);
$q2->sortby('createdon', 'DESC');
$q2->limit(10, 0);
$q2->construct();
echo "REPLIES: ", $q2->sql, "\n\n";

// 4. the likes collection query
$q3 = $xpdo->newQuery(\MatDave\ActivityPub\Model\Inbound::class);
$q3->where(['type' => 'Like', 'target' => 'https://example.test/activitypub/users/alice/posts/7']);
$q3->construct();
echo "LIKES: ", $q3->sql, "\n\n";
