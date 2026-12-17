<?php

return [
    'super_admin' => [
        'enabled' => false,
        'name' => 'super_admin',
        'define_via_gate' => false,
        'intercept_gate' => 'before',
    ],
    'panel_user' => [
        'enabled' => false,
        'name' => 'panel_user',
    ],
    'entities' => [
        'pages' => false,
        'widgets' => false,
        'resources' => true,
        'custom_permissions' => true,
    ],
];
