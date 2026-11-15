<?php

// docs/06-business-logic.md section 4.3
return [
    'wait_exceeded' => ['title' => 'Table :table: waiter needed', 'body' => 'Guests waiting :minutes min. Zone: :zone'],
    'wait_exceeded_repeat' => ['title' => 'Table :table: still waiting', 'body' => ':minutes min without service'],
    'escalation' => ['title' => 'Escalation: table :table', 'body' => 'Waiting :minutes min, no waiter yet'],
    'cleaning_exceeded' => ['title' => 'Table :table: needs cleaning', 'body' => 'Table vacated :minutes min ago'],
    'long_stay' => ['title' => 'Table :table: long stay', 'body' => 'Guests seated :minutes min'],
    'device_offline' => ['title' => 'Device :name offline', 'body' => 'No connection for :minutes min'],
    'camera_offline' => ['title' => 'Camera :name unavailable', 'body' => 'No frames for :minutes min'],
    'summary' => ['title' => 'Several tables need attention', 'body' => ':count tables are waiting for a waiter: :tables'],
    'no_zone' => 'no zone',
];
