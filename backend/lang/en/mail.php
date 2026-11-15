<?php

return [
    'invitation' => [
        'subject' => 'Invitation to :organization — HallVision',
        'greeting' => 'You are invited to HallVision',
        'line' => ':inviter invites you to ":organization" as :role.',
        'action' => 'Accept invitation',
        'expires' => 'The link is valid for :days days.',
    ],
    'roles' => ['owner' => 'owner', 'manager' => 'manager', 'host' => 'host', 'waiter' => 'waiter', 'installer' => 'installer'],
];
