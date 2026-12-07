<?php
/* =====================================================================
   ZYRON GAMING · Configuración PRIVADA
   Esta carpeta (private/) va FUERA de public_html. Rellena los datos y deja el
   archivo con permiso 600. Nunca lo subas a GitHub ni lo mandes por chat.
   ===================================================================== */
return [
    'db_host'    => 'localhost',
    'db_name'    => 'CAMBIAR_nombre_de_la_base',   // con prefijo si tu hosting lo pone
    'db_charset' => 'utf8mb4',

    'db_user'    => 'ZYRON_app',                 // usuario de la web (ver database/02_usuarios_y_permisos.sql)
    'db_pass'    => 'CAMBIAR_clave_1',

    'stats_user' => 'ZYRON_stats',               // usuario solo-lectura de estadísticas
    'stats_pass' => 'CAMBIAR_clave_2',

    'site_url'   => 'https://ZYRONgaming.cu',    // tu dominio real, con https y sin "/" final
    'mail_from'  => 'soporte@ZYRONgaming.cu',    // correo que envía la recuperación de contraseña (debe existir en tu hosting)
    'cookie_secure'  => true,                     // true en producción (HTTPS). Solo pon false para probar en localhost
    'terms_version'  => '2026-11',
];
