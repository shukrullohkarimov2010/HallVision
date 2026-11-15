<?php

// docs/06-business-logic.md section 4.3
return [
    'wait_exceeded' => ['title' => 'Стол :table: нужен официант', 'body' => 'Гости ждут :minutes мин. Зона: :zone'],
    'wait_exceeded_repeat' => ['title' => 'Стол :table: всё ещё ждут', 'body' => 'Уже :minutes мин без обслуживания'],
    'escalation' => ['title' => 'Эскалация: стол :table', 'body' => 'Ждут :minutes мин, официант не подошёл'],
    'cleaning_exceeded' => ['title' => 'Стол :table: нужна уборка', 'body' => 'Стол освободился :minutes мин назад'],
    'long_stay' => ['title' => 'Стол :table: долгое пребывание', 'body' => 'Гости сидят :minutes мин'],
    'device_offline' => ['title' => 'Устройство :name не на связи', 'body' => 'Нет связи :minutes мин. Проверьте интернет и питание'],
    'camera_offline' => ['title' => 'Камера :name недоступна', 'body' => 'Нет кадров :minutes мин'],
    'summary' => ['title' => 'Несколько столов требуют внимания', 'body' => ':count стола ждут официанта: :tables'],
    'no_zone' => 'без зоны',
];
