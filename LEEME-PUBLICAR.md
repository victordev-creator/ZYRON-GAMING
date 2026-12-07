# ZYRON GAMING · Paquete para publicar

```
tu-hosting/            (la carpeta de tu cuenta, ej. /home/usuario)
├── private/           ← FUERA de la web. Aquí van las claves, la base y la lógica
│   ├── config.php        (rellénalo: base de datos, dominio, correo)
│   ├── src/              (conexión segura, sesiones, contraseñas)
│   ├── database/         (01 = tablas, 02 = usuarios con mínimos permisos)
│   ├── tools/            (crear-usuario.php, crear-cupones.php, limpiar.sql)
│   ├── panel/            (admin.html y staff.html: solo salen con sesión)
│   └── storage/          (capturas de pago y logs: nunca públicos)
└── public_html/       ← la web que ve el mundo
    ├── index.html, pages/, assets/, sw.js, .htaccess, robots.txt
    └── api/              (login, registro, recuperar, stats, puerta del panel)
```

## Pasos (en este orden)
1. **Hosting:** activa HTTPS (candado) en tu dominio y PHP **8.1 o superior** (cPanel → «Seleccionar versión de PHP»).
2. **Base de datos:** crea una base vacía y su usuario en cPanel → «Bases de datos MySQL». phpMyAdmin → Importar `01_ZYRON_base_de_datos.sql` y **después** `03_etapa2_escuadras_servidor.sql` (escuadras con invitaciones; si ya tenías la base de antes, solo importa el 03). Opcional: `private/tools/importar-torneos-actuales.sql` mete los 7 torneos de ejemplo.
3. **Permisos:** crea los usuarios de `02_usuarios_y_permisos.sql` (edita las 2 claves y el nombre de la base). Si cPanel no te deja ejecutarlo, crea 2 usuarios a mano: uno con SELECT/INSERT/UPDATE/DELETE sobre la base (la web) y otro solo SELECT (estadísticas).
4. **Subir:** sube la carpeta `private/` **al lado** de `public_html` (no dentro), y el contenido de `public_html/` dentro de `public_html`.
5. **Configurar:** edita `private/config.php` (claves, `site_url`, `mail_from`). Permiso 600. La carpeta `private/storage/logs` debe poder escribirse (755).
6. **Crear tu administrador** (terminal SSH): `php private/tools/crear-usuario.php admin`. Staff: `php private/tools/crear-usuario.php staff`.
   Sin SSH: pídeme un instalador de un solo uso.
7. **Probar:** crea una cuenta de prueba en `/pages/login.html`; entra con tu admin y abre `/panel/admin.html`; intenta abrir `/panel/admin.html` en una ventana privada (debe mandarte al login); abre `/private/config.php` en el navegador (debe dar 404).
8. En los móviles que ya visitaron la web, el service worker se actualiza solo (subí a `zyron-v64`).

## Qué quedó CONECTADO de verdad
| Función | Estado |
|---|---|
| Registro de cuentas | ✅ Servidor + base (edad ≥15, usuario/correo únicos, límite por IP) |
| Iniciar sesión / cerrar sesión | ✅ Cookie HttpOnly, sesión en base, bloqueo tras 5 fallos |
| Recuperar contraseña | ✅ Por correo (enlace de 1 hora). Prueba que tu hosting envíe correos |
| Paneles admin/staff | ✅ Protegidos por el servidor (solo con sesión y rol) |
| Estadísticas de portada | ✅ Reales, desde la base |
| Cuentas de prueba y cupones visibles | ✅ Eliminados |

## Etapa 2 · ahora SÍ viven en el servidor
| Función | Estado |
|---|---|
| Torneos (lista, cupos reales, fechas) | ✅ `api/torneos.php` · la web lee la base. Si la base está vacía, no sale ninguno |
| Escuadras: crear (solo capitán), invitar por @usuario, aceptar/rechazar, solicitudes de unión, logo, salir, borrar | ✅ `api/escuadras.php` + Mi perfil + Social |
| Inscripciones (solo o por escuadra completa, cupos y lista de espera) | ✅ `api/inscripciones.php` |
| Validar pago / confirmar / rechazar (staff) y «quién no está inscrito» | ✅ API lista; el panel nuevo (Etapa 3) la usará |
| Qué hace cada staff, paso a paso (historial) | ✅ `api/actividad.php` (solo admin) |
| Cifras de la portada | ✅ reales desde `api/stats.php` |

⚠ El panel ANTIGUO (admin.html / staff.html) sigue guardando en el navegador y **no** ve nada de esto. Se reemplaza en las Etapas 3 y 4. Mientras tanto, los torneos se crean con el SQL opcional o desde phpMyAdmin.

## Lo que AÚN NO está conectado (sigue en el navegador)
- **Datos del panel** (torneos, inscripciones, VIP, noticias, ajustes): el panel ya exige tu login real, pero guarda sus datos en tu navegador, no en la base. No los compartas entre dispositivos ni entre admin y staff hasta la siguiente fase.
- **Comprobantes de pago:** siguen yendo por WhatsApp (la inscripción sí queda en la base; el staff valida el pago).
- **Cupones:** ahora ninguno es válido en la web (estaban a la vista de todos). Se generan con `crear-cupones.php`, pero falta validarlos en el servidor.
- **Ranking, noticias, recargas/pedidos, VIP:** siguen fijos en el código.
- **Números de pago:** siguen en `0000…` en `pagos.js`; pon los reales antes de abrir.
- Google/Gmail para entrar: no activado (muestra «estamos terminando»).

## Siguiente fase (te la hago cuando quieras)
Endpoints PHP para torneos, inscripciones, pagos y pedidos, y reescribir el panel para leer/escribir en la base.

## Seguridad incluida
HTTPS forzado + HSTS, cabeceras anti-clickjacking, cookies `HttpOnly/Secure/SameSite`, protección CSRF (mismo origen + cabecera propia), consultas preparadas, contraseñas Argon2id/bcrypt, mensajes que no revelan qué cuentas existen, límite de intentos, un solo admin, sesiones revocables, historial de acciones, `private/` fuera de la web.
Pendiente de tu lado: copias de seguridad de la base (cPanel → Respaldos) y 2FA/clave larga en tu cuenta del hosting.

> No pude ejecutar PHP aquí (no hay PHP/MySQL en mi entorno): revisé la sintaxis y la lógica a mano. Haz las pruebas del paso 7 y, si algo falla, pásame el mensaje de error.


## Etapa 3 · Panel de administrador nuevo
Archivos nuevos: `public_html/api/admin.php`, `public_html/assets/js/panel/admin.js`, `public_html/assets/css/adminpanel.css`.
Archivo reemplazado: `private/panel/admin.html`. No hay SQL nuevo: se sube igual que antes.
Entra en `/panel/admin.html` con la cuenta de administrador.

## Etapa 4 · Panel de staff y compartir
- Nuevo `private/panel/staff.html` (usa el mismo `admin.js`, con solo Inicio, Torneos y Mi actividad).
- `api/actividad.php`: el staff solo ve su propia actividad; el administrador ve a todos.
- Compartir: `app.css` (ventanas limpias) y `pages.js` (foto del ranking: máximo 5 filas, sin tapar).
- `sw.js` subió a v56 para que los teléfonos descarguen los cambios.


## Etapa 5 · Panel moderno, noticias y fotos
**Nuevo diseño** del panel (admin y staff): barra inferior en el móvil, pestañas arriba en el computador, tarjetas con foto y botones del mismo estilo de la web.

**Lo que se puede hacer desde el panel** (administrador y staff, mismas funciones; el administrador ve todo lo que hace el staff en *Staff → historial*):
- **Torneos:** crear, editar, duplicar, subir/cambiar/quitar la foto, cambiar fecha y hora (la frase «Vie 27 nov · 6:00 PM» se escribe sola), cupos, precio, premio, estado. Solo el administrador puede borrar.
- **Inscripciones:** validar pago, confirmar cupo, rechazar, **quitar inscripción**, reabrir, escribir por WhatsApp y ver quién falta por inscribirse.
- **Noticias (nuevo):** crear, editar, foto, categoría, fecha, fijar arriba, ocultar/publicar. Solo el administrador puede borrar (el staff puede ocultar).
- La web pública lee las noticias del servidor. Mientras no crees ninguna, se siguen viendo las de ejemplo.

**Archivos nuevos:** `private/database/04_panel_noticias_fotos.sql`, `private/src/media.php`, `public_html/api/media.php`, `public_html/api/noticias.php`.
**Archivos cambiados:** `api/torneos.php` (foto), `assets/js/panel/admin.js`, `assets/css/adminpanel.css`, `assets/js/core/api.js` (noticias), `sw.js` (v61).

**Para activarlo:** (1) phpMyAdmin → importa `04_panel_noticias_fotos.sql` (solo crea la tabla de fotos; no toca nada más). (2) Sube los archivos. (3) Si creaste el usuario de la base con `02_usuarios_y_permisos.sql`, descomenta la línea GRANT al final del 04 y cámbiale el nombre de la base.
Las fotos se reducen solas en el navegador (máx. 1280 px) y se guardan en la base.


## Identidad y dominio

La marca visible del sitio es **ZYRON GAMING**. Se conserva el dominio existente `https://ZYRONgaming.cu` y las referencias internas antiguas necesarias para compatibilidad con la base de datos y las cuentas actuales. No cambies esos identificadores internos sin una migración planificada.

**Antes de publicar:** haz una copia de seguridad de los archivos y de la base de datos actuales. `private/config.php` contiene valores de ejemplo (`CAMBIAR_...`): debes completar los datos reales del hosting antes de poner el sitio en producción.
