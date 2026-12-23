<?php

namespace MatDave\ActivityPub\Model\mysql;

class Report extends \MatDave\ActivityPub\Model\Report
{
    public static $metaMap = [
        'package' => 'MatDave\\ActivityPub\\Model\\',
        'version' => '3.0',
        'table' => 'ap_report',
        'tableMeta' => ['engine' => 'InnoDB'],
        'fields' => [
            'actor' => 0,
            'inbound' => null,
            'subject' => '',
            'target' => '',
            'reason' => '',
            'status' => 'open',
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
            'inbound' => [
                'dbtype' => 'int',
                'attributes' => 'unsigned',
                'precision' => '10',
                'phptype' => 'integer',
                'null' => true,
            ],
            'subject' => ['dbtype' => 'text', 'phptype' => 'string', 'null' => false, 'default' => ''],
            'target' => ['dbtype' => 'text', 'phptype' => 'string', 'null' => false, 'default' => ''],
            'reason' => ['dbtype' => 'text', 'phptype' => 'string', 'null' => false, 'default' => ''],
            'status' => [
                'dbtype' => 'varchar',
                'precision' => '16',
                'phptype' => 'string',
                'null' => false,
                'default' => 'open',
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
            'inbound' => [
                'alias' => 'inbound',
                'primary' => false,
                'unique' => false,
                'type' => 'BTREE',
                'columns' => ['inbound' => ['length' => '', 'collation' => 'A', 'null' => true]],
            ],
            'status' => [
                'alias' => 'status',
                'primary' => false,
                'unique' => false,
                'type' => 'BTREE',
                'columns' => ['status' => ['length' => '', 'collation' => 'A', 'null' => false]],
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
            'Inbound' => [
                'class' => 'MatDave\\ActivityPub\\Model\\Inbound',
                'local' => 'inbound',
                'foreign' => 'id',
                'cardinality' => 'one',
                'owner' => 'foreign',
            ],
        ],
    ];
}