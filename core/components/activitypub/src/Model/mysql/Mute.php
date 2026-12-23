<?php

namespace MatDave\ActivityPub\Model\mysql;

class Mute extends \MatDave\ActivityPub\Model\Mute
{
    public static $metaMap = [
        'package' => 'MatDave\\ActivityPub\\Model\\',
        'version' => '3.0',
        'table' => 'ap_mute',
        'tableMeta' => ['engine' => 'InnoDB'],
        'fields' => [
            'actor' => 0,
            'remote' => '',
            'createdon' => 0,
        ],
        'fieldMeta' => [
            'actor' => [
                'dbtype' => 'int',
                'attributes' => 'unsigned',
                'precision' => '10',
                'phptype' => 'integer',
                'null' => false,
                'default' => 0,
            ],
            'remote' => [
                'dbtype' => 'text',
                'phptype' => 'string',
                'null' => false,
                'default' => '',
            ],
            'createdon' => [
                'dbtype' => 'int',
                'precision' => '20',
                'phptype' => 'timestamp',
                'null' => false,
                'default' => 0,
            ],
        ],
        'indexes' => [
            'actor' => [
                'alias' => 'actor',
                'primary' => false,
                'unique' => false,
                'type' => 'BTREE',
                'columns' => ['actor' => ['length' => '', 'collation' => 'A', 'null' => false]],
            ],
            'remote' => [
                'alias' => 'remote',
                'primary' => false,
                'unique' => false,
                'type' => 'BTREE',
                'columns' => ['remote' => ['length' => '191', 'collation' => 'A', 'null' => false]],
            ],
        ],
        'aggregates' => [
            'Actor' => [
                'class' => 'MatDave\\ActivityPub\\Model\\Actor',
                'local' => 'actor',
                'foreign' => 'id',
                'cardinality' => 'one',
                'owner' => 'foreign',
            ],
        ],
    ];
}