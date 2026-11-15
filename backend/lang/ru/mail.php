<?php

return [
    'invitation' => [
        'subject' => 'Приглашение в :organization — HallVision',
        'greeting' => 'Вас приглашают в HallVision',
        'line' => ':inviter приглашает вас в «:organization» в роли «:role».',
        'action' => 'Принять приглашение',
        'expires' => 'Ссылка действует :days дн.',
    ],
    'roles' => ['owner' => 'владелец', 'manager' => 'управляющий', 'host' => 'хост', 'waiter' => 'официант', 'installer' => 'установщик'],
];
