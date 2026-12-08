<?php
// Configuración de AutoTest DPRH. Edita estos valores antes de instalar.
return [
    'db' => [
        'host'    => 'localhost',
        'name'    => 'autotest_dprh',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],
    'admin_usuario'   => 'DPRH',   // usuario del administrador
    'horas_vigencia'  => 72,       // vigencia por defecto de un usuario temporal
    'timezone'        => 'America/Merida',
];
