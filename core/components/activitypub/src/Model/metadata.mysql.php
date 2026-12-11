<?php
$xpdo_meta_map = array (
    'version' => '3.0',
    'namespace' => 'MatDave\\ActivityPub\\Model',
    'namespacePrefix' => 'MatDave\\ActivityPub',
    'class_map' => 
    array (
        'MODX\\Revolution\\modUser' => 
        array (
            0 => 'MatDave\\ActivityPub\\Model\\User',
        ),
        'xPDO\\Om\\xPDOSimpleObject' => 
        array (
            0 => 'MatDave\\ActivityPub\\Model\\Actor',
            1 => 'MatDave\\ActivityPub\\Model\\Activity',
            2 => 'MatDave\\ActivityPub\\Model\\Follower',
            3 => 'MatDave\\ActivityPub\\Model\\Inbound',
            4 => 'MatDave\\ActivityPub\\Model\\Outbound',
            5 => 'MatDave\\ActivityPub\\Model\\ResourceData',
            6 => 'MatDave\\ActivityPub\\Model\\Delivery',
        ),
    ),
);