<?php
// Throwaway: build the real inbox-collection SQL from the regenerated Inbound map.
require __DIR__ . '/../vendor/autoload.php';
use xPDO\xPDO;
$xpdo = new xPDO('mysql:host=localhost;dbname=unused;charset=utf8mb4', '', '', array(xPDO::OPT_TABLE_PREFIX => ''));
$xpdo->setLogLevel(xPDO::LOG_LEVEL_ERROR);
$xpdo->addPackage('MatDave\ActivityPub\Model', dirname(__DIR__) . '/src/', null, 'MatDave\\ActivityPub\\');

$q = $xpdo->newQuery(\MatDave\ActivityPub\Model\Inbound::class);
$q->where(['resource:IN' => [42]]);
$q->orCondition(['target' => 'https://example.test/activitypub/users/alice']);
$q->sortby('createdon', 'DESC');
$q->limit(10, 10);
var_dump($q->construct());
echo "PERSONAL: ", $q->sql, "\n\n";

$q2 = $xpdo->newQuery(\MatDave\ActivityPub\Model\Inbound::class);
$q2->where(['target' => 'https://example.test/activitypub/users/alice']);
var_dump($q2->construct());
echo "EMPTY-RESOURCE-LIST: ", $q2->sql, "\n\n";

$q3 = $xpdo->newQuery(\MatDave\ActivityPub\Model\Inbound::class);
var_dump($q3->construct());
echo "SHARED: ", $q3->sql, "\n";
