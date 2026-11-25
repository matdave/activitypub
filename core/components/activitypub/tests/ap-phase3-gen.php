<?php
// Throwaway script: regenerate MatDave\ActivityPub model maps with the repaired
// in-repo vendor (xPDO) — bootstrapped from core/components/activitypub/vendor/autoload.php.
// Usage: php ap-phase3-gen.php <outDir>
$repo = dirname(__DIR__, 4);
require $repo . '/core/components/activitypub/vendor/autoload.php';

$schemaFile = $repo . '/core/components/activitypub/schema/activitypub.mysql.schema.xml';
$outDir = $argv[1] ?? sys_get_temp_dir() . '/ap-model-phase3/';
if (!is_dir($outDir)) {
    mkdir($outDir, 0777, true);
}

use xPDO\xPDO;

$xpdo = new xPDO('mysql:host=localhost;dbname=unused;charset=utf8mb4', '', '', array(
    xPDO::OPT_TABLE_PREFIX => '',
));
$manager = $xpdo->getManager();
$generator = $manager->getGenerator();
$ok = $generator->parseSchema($schemaFile, $outDir, array(
    'regenerate' => true,
    'namespacePrefix' => 'MatDave\ActivityPub',
));
echo $ok ? "parseSchema OK\n" : "parseSchema FAILED\n";
echo "Output dir: $outDir\n";
