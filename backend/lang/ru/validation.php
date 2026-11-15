<?php

// Subset of rules used by the API; missing keys fall back to English.
return [
    'required' => 'Поле :attribute обязательно для заполнения.',
    'required_with' => 'Поле :attribute обязательно, когда указано :values.',
    'string' => 'Поле :attribute должно быть строкой.',
    'email' => 'Поле :attribute должно быть корректным email.',
    'unique' => 'Такое значение поля :attribute уже существует.',
    'exists' => 'Выбранное значение поля :attribute некорректно.',
    'in' => 'Выбранное значение поля :attribute некорректно.',
    'integer' => 'Поле :attribute должно быть целым числом.',
    'numeric' => 'Поле :attribute должно быть числом.',
    'boolean' => 'Поле :attribute должно быть true или false.',
    'array' => 'Поле :attribute должно быть массивом.',
    'timezone' => 'Поле :attribute должно быть корректным часовым поясом.',
    'regex' => 'Поле :attribute имеет неверный формат.',
    'current_password' => 'Неверный текущий пароль.',
    'size' => [
        'string' => 'Поле :attribute должно содержать :size символов.',
        'numeric' => 'Поле :attribute должно быть равно :size.',
        'array' => 'Поле :attribute должно содержать :size элементов.',
    ],
    'min' => [
        'string' => 'Поле :attribute должно содержать не менее :min символов.',
        'numeric' => 'Поле :attribute должно быть не меньше :min.',
        'array' => 'Поле :attribute должно содержать не менее :min элементов.',
    ],
    'max' => [
        'string' => 'Поле :attribute не должно превышать :max символов.',
        'numeric' => 'Поле :attribute не должно быть больше :max.',
        'array' => 'Поле :attribute не должно содержать более :max элементов.',
    ],
    'between' => [
        'numeric' => 'Поле :attribute должно быть между :min и :max.',
        'string' => 'Поле :attribute должно содержать от :min до :max символов.',
    ],
    'password' => [
        'letters' => 'Поле :attribute должно содержать хотя бы одну букву.',
        'numbers' => 'Поле :attribute должно содержать хотя бы одну цифру.',
        'mixed' => 'Поле :attribute должно содержать буквы в верхнем и нижнем регистре.',
        'symbols' => 'Поле :attribute должно содержать хотя бы один символ.',
    ],
    'attributes' => [
        'name' => 'имя',
        'email' => 'email',
        'login' => 'логин',
        'password' => 'пароль',
        'current_password' => 'текущий пароль',
        'organization_name' => 'название организации',
        'timezone' => 'часовой пояс',
        'country' => 'страна',
        'locale' => 'язык',
        'code' => 'код',
    ],
    'polygon' => [
        'points' => 'Полигон должен содержать от 3 до 64 точек.',
        'range' => 'Координаты точек должны быть числами от 0 до 1.',
        'duplicate' => 'Точки не должны повторяться.',
        'self_intersection' => 'Контур не должен пересекать сам себя.',
        'area' => 'Площадь области слишком мала.',
        'identical' => 'Эта область совпадает с другой.',
    ],
];
