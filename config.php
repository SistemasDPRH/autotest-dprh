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

    // Seguridad (revisa estos valores al subir al servidor)
    'forzar_https'        => false,  // true en producción: redirige a HTTPS y marca las cookies como seguras
    'confiar_proxy'       => false,  // true solo si un proxy/balanceador de confianza envía X-Forwarded-Proto / X-Forwarded-For
    'inactividad_admin'   => 3600,   // segundos sin actividad antes de cerrar la sesión del administrador
    'inactividad_evaluado'=> 7200,   // idem para evaluados (el autoguardado cuenta como actividad)
];
