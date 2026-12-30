<?php

declare(strict_types=1);

/**
 * MK-Director Configuration
 *
 * Configuración centralizada para el paquete mk-laravel.
 * Publicar con: php artisan vendor:publish --tag=mk-config
 */

return [
    /*
    |--------------------------------------------------------------------------
    | List & Pagination Settings
    |--------------------------------------------------------------------------
    */
    'list' => [
        'default_per_page' => env('MK_LIST_DEFAULT_PER_PAGE', 15),
        'max_per_page' => env('MK_LIST_MAX_PER_PAGE', 100),
    ],

    /*
    |--------------------------------------------------------------------------
    | Alta masiva (`POST` con una lista de registros)
    |--------------------------------------------------------------------------
    |
    | Con más registros que `max_items` responde un 422 en `items` sin revisar
    | ninguno. Cada registro pasa sus propias reglas: con un cuerpo de 1 MB son
    | cientos de miles, y el pedido ocupaba el proceso más de un minuto.
    */
    'bulk' => [
        'max_items' => env('MK_BULK_MAX_ITEMS', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Search Settings
    |--------------------------------------------------------------------------
    */
    'search' => [
        'min_chars' => env('MK_SEARCH_MIN_CHARS', 3),
        'mode' => env('MK_SEARCH_MODE', 'like'), // like, exact, fulltext
    ],

    /*
    |--------------------------------------------------------------------------
    | Pluggable Features
    |--------------------------------------------------------------------------
    | Enable or disable core ecosystem features.
    */
    'features' => [
        'auto_cache' => env('MK_AUTO_CACHE', false),
        'dynamic_joins' => env('MK_DYNAMIC_JOINS', true),
        'file_webp' => env('MK_FILE_WEBP', true),
        'ai_analysis' => env('MK_AI_ANALYSIS', false),

        // ListManager HTTP Toggle Settings
        'dynamic_includes' => env('MK_DYNAMIC_INCLUDES', true),
        'filters' => env('MK_FILTERS', true),
        'sorting' => env('MK_SORTING', true),
        'search' => env('MK_SEARCH', true),
        'remember_state' => env('MK_REMEMBER_STATE', false),

        /*
         * Con qué parámetro el CLIENTE pide que se le devuelva el último
         * estado del listado (búsqueda, filtros, orden) que había elegido.
         *
         * 🔴 Existe porque antes no existía: el estado se re-inyectaba en
         * CUALQUIER pedido que no lo trajera, y eso hacía que un listado
         * devolviera la respuesta de otra consulta. Medido:
         * `?q=branches` y después `?per_page=500` devolvía las 7 filas del
         * primero, con `total: 7` y `success: true`, teniendo 83 en la base.
         *
         * Un pedido que no manda `q` está pidiendo la lista SIN buscar. Eso es
         * una instrucción, no una omisión. Guardar el estado se mantiene;
         * aplicarlo ahora lo decide quien pregunta.
         */
        'remember_state_param' => env('MK_REMEMBER_STATE_PARAM', 'restore_state'),
        'pagination_type' => env('MK_PAGINATION_TYPE', 'length_aware'), // Options: length_aware, cursor

        /*
         * ¿`CRUDSmart` invoca la Policy del modelo en cada verbo del CRUD?
         *
         * 🔴 EXISTE PORQUE EL PAQUETE EMITÍA POLICIES QUE NADIE LLAMABA.
         *
         * `mk:make:auth-user X --with-crud` genera una Policy por modelo, la
         * registra con `Gate::policy()` y lo documenta — y `CRUDSmart` no
         * tenía una sola referencia a `Gate`, `authorize()` ni `can()`. O sea:
         * el scaffolder producía código de seguridad MUERTO, y el consumer no
         * tenía cómo notarlo, porque ve la Policy en su repo y asume que corre.
         *
         * Medido en el piloto de NetPizza: con la Policy devolviendo `false`
         * en todos sus métodos —`before` incluido— los tests del backoffice
         * seguían en verde. La única autorización real era el `mk.ability:`
         * de la ruta.
         *
         * ── 🔴 POR QUÉ EL DEFAULT ES `false` Y NO `true` ──────────────────
         *
         * Prenderlo por default rompería a cualquier consumer que ya tenga
         * Policies registradas, y las rompería EN SILENCIO al hacer
         * `composer update`: una Policy que nunca corrió es una Policy que
         * nunca se probó. En NetPizza, la primera vez que la del scope
         * gestionado se ejecutó, tiró **500 TypeError** — tipaba el usuario
         * del scope equivocado. Una Policy dormida no está bien escrita: está
         * sin estrenar.
         *
         * Así que la migración es del consumer, no del paquete: se prende
         * cuando decidió prenderlo y probó sus Policies.
         *
         * ── LO QUE SÍ ES SEGURO POR CONSTRUCCIÓN ──────────────────────────
         *
         * Con esto en `true`, un modelo SIN Policy registrada no cambia en
         * nada. Sin esa condición, prenderlo cerraría el CRUD entero de un
         * consumer sin Policies: `Gate::authorize()` sin policy resuelve
         * contra las abilities sueltas del Gate, no encuentra ninguna, y
         * DENIEGA.
         *
         * Se puede pinear por controller en
         * `$mkConfig['features']['authorize_with_policy']`, que gana sobre
         * este valor en los dos sentidos.
         */
        'authorize_with_policy' => env('MK_AUTHORIZE_WITH_POLICY', false),

        /*
         * 🔴 LAS `rules()` DE UN FORMREQUEST NO LIMITAN LO QUE SE ESCRIBE.
         *
         * `CRUDSmart` usa `$request->all()` y filtra contra `$fillable`.
         * `validateResolved()` verifica lo que llegó pero NO lo recorta, así que
         * cualquier campo `fillable` ausente de `rules()` viaja hasta la escritura.
         *
         * Eso convierte «no lo puse en las reglas» en una defensa IMAGINARIA, que es la
         * peor clase: se lee en el diff como si defendiera. El autor de un
         * `UpdateRequest` cree que declara qué se puede EDITAR, y sólo declara qué se
         * VALIDA. Lo que se puede editar es `$fillable`, que vive en otro archivo y se
         * escribió pensando en el ALTA.
         *
         * En un piloto el campo expuesto era el eje de aislamiento
         * (`branch_id`): un área que cambiaba de sucursal dejaba sus mesas apuntando a
         * otro edificio, y como el scope filtra por esa columna la fila DESAPARECE de la
         * pantalla de quien la acaba de editar. El síntoma no es «se movió», es «se
         * borró».
         *
         * Con esto en `true`, `store()`/`update()` toman la entrada de `validated()`
         * cuando hay un FormRequest configurado.
         *
         * ⚠️ DEFAULT `true` DESDE EL 2026-12-04. Antes venía en `false` para no
         * cambiarle los datos a un consumidor que dependiera de escribir un campo no
         * declarado. El costo fue peor: cada app nueva tenía que acordarse de prenderlo,
         * y la que no se acordaba dejaba escribir por `PUT` cualquier columna fillable.
         *
         * 🔴 Lo que cambia al actualizar: un campo que el front manda y el FormRequest no
         * declara deja de escribirse SIN ERROR —la fila se guarda con el valor viejo—.
         * Antes de actualizar hay que declarar en cada request lo que su formulario
         * manda. Quien necesite lo anterior lo apaga a propósito:
         * `MK_WRITE_ONLY_VALIDATED=false`.
         *
         * 🔴 Sólo aplica si hay un FormRequest resuelto: `validated()` no existe en una
         * `Request` común, así que un controller sin `store_request`/`update_request`
         * dejaría de escribir TODO. Eso no sería una defensa, sería el CRUD roto en
         * silencio.
         *
         * Se puede pinear por controller en
         * `$mkConfig['features']['write_only_validated']`, que gana sobre este valor en
         * los dos sentidos.
         */
        'write_only_validated' => env('MK_WRITE_ONLY_VALIDATED', true),

        /*
         * Optimistic locking: que dos personas editando el mismo registro no se
         * pisen en silencio. Con esto en `true`, `show()`/`update()` responden
         * `ETag` con la versión de la fila (`updated_at`) y `update()` exige
         * `If-Match`: 412 `ERR_PRECONDITION_FAILED` si la versión cambió, 428
         * `ERR_PRECONDITION_REQUIRED` si falta. Los fronts del paquete
         * (`useMkCrud`) mandan `If-Match` solos con el `updated_at` de la fila.
         *
         * ⚠️ DEFAULT `false` A PROPÓSITO: prendido, todo `update` sin `If-Match`
         * responde 428, y un consumidor que llama `api.put` a mano se rompería en
         * un `composer update`.
         *
         * 🔴 El modelo necesita timestamps: sin `updated_at` el update tira una
         * `LogicException` en vez de dejar pasar sin proteger.
         *
         * Se puede pinear por controller en
         * `$mkConfig['features']['optimistic_locking']`, que gana sobre este
         * valor en los dos sentidos.
         */
        'optimistic_locking' => env('MK_OPTIMISTIC_LOCKING', false),

        // R-PKG-007: auto-run `mk:discover-abilities` on every boot.
        // Solo usar en sandbox/dev. Idempotente (UPSERT), pero agrega overhead.
        'auto_discover_abilities' => env('MK_AUTO_DISCOVER_ABILITIES', false),

        // R-PKG-045 D2: auto-register `FileStoragePlugin` por default en
        // `MkServiceProvider::registerPlugins()`. Default `true` — opt-out
        // vía env `MK_FILE_STORAGE_PLUGIN=false` si el consumer quiere
        // controlar manualmente qué plugins carga (e.g. RETO pre-R-PKG-045
        // que pineaba `plugins => []` esperando "no plugins"). Ver CHANGELOG
        // [Unreleased] § "R-PKG-045 D2 BC analysis" para detalles.
        'file_storage_plugin' => env('MK_FILE_STORAGE_PLUGIN', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Media (tabla polimórfica `mk_media`)
    |--------------------------------------------------------------------------
    | Usada por el trait `HasMkMedia` para adjuntar N archivos/embeds a
    | cualquier modelo. Resuelve el caso de galería, que `FileStoragePlugin`
    | no cubre (ese plugin es 1 columna = 1 path y sigue siendo lo correcto
    | para un avatar).
    |
    | `table` es configurable para que un consumer con una tabla `mk_media`
    | preexistente pueda renombrarla sin forkear el paquete — mismo patrón
    | que `mk_progressive_codes`.
    */
    'media' => [
        'table' => env('MK_MEDIA_TABLE', 'mk_media'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage: los dos roles de disk
    |--------------------------------------------------------------------------
    | El paquete no nombra proveedores: guarda en el disk del rol `public`
    | (avatares, galerías) o del rol `private` (documentos que sólo ve quien
    | tiene permiso). Cada rol es un disk de `config/filesystems.php`: un disk
    | `s3` cubre Cloudflare R2, S3 y MinIO sólo con variables de entorno.
    |
    | Sin configurar quedan `public` y `local`, lo que el paquete usaba antes.
    | `Mk\Director\Storage\MkStorage` es el único que arma el link de un
    | archivo: público con `url()`, privado firmado por `signed_url_ttl` segundos.
    |
    | SUBIDA DIRECTA (`Mk\Director\Storage\DirectUpload\MkDirectUpload`): el
    | navegador sube en partes de `part_size` bytes a links firmados que valen
    | `upload_ttl` segundos; la API nunca ve los bytes. Sólo con un disk `s3`.
    | Cada subida es una fila de `uploads_table`.
    |
    | `mk:uploads:prune` (programalo una vez por día) aborta las subidas que
    | vencieron sin terminar y borra el objeto de las Completed que nadie
    | adjuntó en `prune_unattached_after_hours` horas.
    |
    | `profiles`: qué entra en cada clase de archivo. `mimes` es MIME =>
    | extensiones aceptadas (la primera es la que guarda el servidor);
    | `max_megapixels` marca un perfil de imágenes; `prefix`, la carpeta de la
    | key. Una app agrega los suyos (o pisa estos) en su config publicada.
    |
    | `routes`: las 3 rutas de subida, OPT-IN. Un grupo por scope, cada uno con
    | su prefijo y su middleware, e.g.
    |   'admin' => ['prefix' => 'api/admin', 'middleware' => ['api', 'mk.auth:admin']]
    | monta `POST api/admin/uploads`, `POST api/admin/uploads/{upload}/complete`
    | y `DELETE api/admin/uploads/{upload}` (nombres `mk.uploads.admin.*`).
    */
    'storage' => [
        'public_disk' => env('MK_STORAGE_PUBLIC_DISK', 'public'),
        'private_disk' => env('MK_STORAGE_PRIVATE_DISK', 'local'),
        'signed_url_ttl' => (int) env('MK_STORAGE_SIGNED_URL_TTL', 7200),
        'upload_ttl' => 21600,          // 6 h para terminar de subir
        'part_size' => 8 * 1024 * 1024, // 8 MiB por parte
        'uploads_table' => env('MK_UPLOADS_TABLE', 'mk_uploads'),
        'prune_unattached_after_hours' => 24,
        'profiles' => [
            'avatar' => [
                'role' => 'public',
                'mimes' => ['image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp']],
                'max_bytes' => 2 * 1024 * 1024,
                'max_megapixels' => 25,
                'prefix' => 'avatars',
            ],
            'image' => [
                'role' => 'public',
                'mimes' => ['image/jpeg' => ['jpg', 'jpeg'], 'image/png' => ['png'], 'image/webp' => ['webp'], 'image/gif' => ['gif']],
                'max_bytes' => 10 * 1024 * 1024,
                'max_megapixels' => 25,
                'prefix' => 'media/images',
            ],
            'video' => [
                'role' => 'public',
                'mimes' => ['video/mp4' => ['mp4'], 'video/quicktime' => ['mov'], 'video/webm' => ['webm']],
                'max_bytes' => 50 * 1024 * 1024,
                'prefix' => 'media/videos',
            ],
            'document' => [
                'role' => 'public',
                'mimes' => ['application/pdf' => ['pdf']],
                'max_bytes' => 20 * 1024 * 1024,
                'prefix' => 'media/documents',
            ],
        ],
        'routes' => [
            'register' => env('MK_UPLOADS_REGISTER_ROUTES', false),
            'scopes' => [],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Ayuda y manuales (MkHelp)
    |--------------------------------------------------------------------------
    | Los manuales son archivos Markdown con front matter en `content_path`
    | (por defecto `admin/`, `member/`, `business/`: la carpeta de arriba ES la
    | audiencia; `audiences` las cambia).
    | `mk:help:sync` los indexa en `articles_table`; corrélo en cada deploy.
    |
    | 🔴 Los permisos NUNCA esconden un artículo: el `ability` del front matter
    | es informativo, el front muestra «Necesitás el permiso …».
    |
    | Imágenes: `![alt](img/x.webp)` con la ruta RELATIVA A LA CARPETA DEL `.md`
    | (`admin/kyc/aprobar.md` → `admin/kyc/img/x.webp`); sólo png/jpg/jpeg/webp.
    | La sync las sube por contenido al rol PÚBLICO del storage
    | (`<image_prefix>/<sha1>.<ext>`) y reescribe el cuerpo con su URL.
    |
    | `screens.yaml` en la raíz de `content_path`: las pantallas de los fronts,
    | `admin.kyc.index: Lista de verificaciones`. Un artículo que lista una
    | pantalla que no está ahí (o sin ese archivo) hace fallar la sync; las que
    | ningún artículo lista salen en el reporte.
    |
    | Un enlace a otro artículo se escribe con su slug, como en `related`:
    | `[Pagar un retiro](admin/retiros/pagar)`. Todo enlace sin esquema se lee
    | así, y uno que no lleva a un artículo hace fallar la sync.
    |
    | `routes`: OPT-IN. Un grupo por scope, cada uno con su prefijo, su
    | middleware y las audiencias que ve, e.g.
    |   'admin' => ['prefix' => 'api/admin', 'middleware' => ['api', 'mk.auth:admin'],
    |               'audiences' => ['admin', 'business'], 'share' => true]
    | monta `GET api/admin/help/tree`, `help/articles/{slug}`, `help/search?q=`,
    | `help/screens/{screen}` (el artículo de una pantalla, o 404) y
    | `help/manual/{audience}` (el manual entero, para imprimir), con nombres
    | `mk.help.admin.*`.
    |
    | El `README.md` de la raíz de `content_path` no se indexa: es para quien
    | escribe los manuales.
    |
    | Enlaces públicos (`share`): un scope con `share: true` suma
    | `GET/POST help/share-links` y `DELETE help/share-links/{id}`, sólo para
    | quien tiene `canMk(share.ability)` (null = nadie) y cada uno con SUS
    | enlaces. `target` es `slug:<slug>` o `manual:<audience>` de lo que ese
    | scope ve; dura `hours` (1..`max_hours`). La URL es `public_url` + '/' +
    | token, y el token sale UNA vez: la tabla guarda su sha256. La página
    | pública lee `GET {routes.public.prefix}/shared/{token}` y
    | `…/shared/{token}/articles/{slug}`, sin sesión y con el throttle de
    | `routes.public.middleware`; vencido o revocado es 410. Lo compartido se
    | ve entero: los permisos no esconden nada.
    |
    | `repos`: alias → carpeta del repo git, para `sources` del front matter
    | (`api:app/Modules/Kyc/**`) y `mk:help:stale`. Declara la clave de cada
    | repo aunque en un servidor no tenga carpeta: un alias que no está acá hace
    | fallar la sync; una carpeta que no existe se avisa y se saltea.
    |   'repos' => ['api' => base_path(), 'admin' => env('MK_HELP_REPO_ADMIN')]
    */
    'help' => [
        'content_path' => resource_path('help'),
        // The top folders of `content_path`, one manual each. An app with other users (couriers, the platform owner…)
        // lists its own; each route scope then says which of them it reads (`routes.scopes.*.audiences`).
        'audiences' => ['admin', 'member', 'business'],
        'articles_table' => env('MK_HELP_ARTICLES_TABLE', 'mk_help_articles'),
        'share_links_table' => env('MK_HELP_SHARE_LINKS_TABLE', 'mk_help_share_links'),
        'image_prefix' => 'help',                 // carpeta en el rol público del storage
        'repos' => ['api' => base_path()],        // alias → carpeta git, para `sources`
        'routes' => [
            'register' => env('MK_HELP_REGISTER_ROUTES', false),
            'scopes' => [],
            'public' => ['prefix' => 'api/help', 'middleware' => ['api', 'throttle:60,1']],
        ],
        'share' => [
            'ability' => null,                    // e.g. 'admin.help.share'; null = nadie comparte
            'max_hours' => 720,
            'public_url' => env('MK_HELP_SHARE_URL'), // base de la página pública; se le agrega el token
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Reacciones (tabla polimórfica `mk_reactions`)
    |--------------------------------------------------------------------------
    | Usada por el trait `HasMkReactions`. Contenido y autor son ambos
    | polimórficos: en un consumer con varios guards (RETO tiene admin y
    | member) puede reaccionar cualquiera de los dos.
    |
    | El UNIQUE de esa tabla es lo que hace que el contador no se pueda
    | desincronizar; ver el docblock de la migración.
    */
    'reactions' => [
        'table' => env('MK_REACTIONS_TABLE', 'mk_reactions'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Comentarios (tabla polimórfica `mk_comments`)
    |--------------------------------------------------------------------------
    | Usada por el trait `HasMkComments`. Anidamiento de UN solo nivel
    | (comentario → respuesta, y ahí termina) y `SoftDeletes` de verdad — el
    | legacy tenía la columna `deleted_at` sin el trait, así que el borrado
    | era físico y la columna sólo daba una falsa sensación de reversibilidad.
    |
    | `per_page` es el default de `paginatedComments()`. Existe porque el hilo
    | de comentarios NO se devuelve entero nunca: un post viral con 5.000
    | comentarios no puede serializarse en una respuesta.
    */
    'comments' => [
        'table' => env('MK_COMMENTS_TABLE', 'mk_comments'),
        'per_page' => (int) env('MK_COMMENTS_PER_PAGE', 15),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reportes de comentarios (tabla `mk_comment_reports`)
    |--------------------------------------------------------------------------
    | Moderación comunitaria: un miembro reporta un comentario, un admin lo
    | revisa y decide (ocultar / borrar / descartar). El comentario oculto le
    | sale al autor como lápida con el motivo, y desaparece del muro público.
    |
    | 🔴 Un reporte por persona por comentario lo garantiza el UNIQUE de la
    | tabla, NO el código — misma defensa que el like (ver `reactions`).
    */
    'comment_reports' => [
        'table' => env('MK_COMMENT_REPORTS_TABLE', 'mk_comment_reports'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Embeds (YouTube / TikTok / Instagram)
    |--------------------------------------------------------------------------
    | Usado por `MkEmbedService`. CERO API keys: YouTube no necesita red
    | (su miniatura sale por convención de URL) y TikTok/Instagram usan sus
    | oEmbed públicos.
    |
    | `timeout` es bajo a propósito: esto corre mientras alguien espera que se
    | guarde su publicación, y un tercero lento no puede hacerlo esperar. Si se
    | vence, el embed se guarda igual sin miniatura.
    |
    | `cache_ttl` (segundos) aplica tanto al éxito como al fallo — cachear sólo
    | el éxito haría que una URL que el proveedor no reconoce le pegue en cada
    | request que muestre el post.
    */
    'embeds' => [
        'timeout' => (int) env('MK_EMBEDS_TIMEOUT', 3),
        'cache_ttl' => (int) env('MK_EMBEDS_CACHE_TTL', 86400),
    ],

    /*
    |--------------------------------------------------------------------------
    | URL del storage según el host de la request (DESARROLLO)
    |--------------------------------------------------------------------------
    | `config/filesystems.php` arma la url del disk `public` desde `APP_URL`,
    | que es UN solo valor. En desarrollo eso no alcanza: el navegador de tu
    | máquina llega por `127.0.0.1` y el celular con la app por la IP de LAN,
    | así que uno de los dos siempre recibe URLs que no puede resolver. Y como
    | la IP de LAN la reparte DHCP, se rompe sola cuando cambia el lease.
    |
    | Con esto activo, la url se arma con el host de la request entrante y cada
    | cliente recibe una que SÍ puede resolver.
    |
    | 🔴 `null` = automático, y automático significa SOLO EN LOCAL.
    |
    | No lo pongas en `true` en producción: derivar URLs del header `Host` es
    | host header injection / envenenamiento de caché. Un atacante manda
    | `Host: evil.com` y tu app emite URLs a su servidor, que después terminan
    | en mails y en cachés compartidas. En producción el único valor correcto
    | es `APP_URL` (o el CDN).
    */
    'storage_url' => [
        'follow_request_host' => env('MK_STORAGE_URL_FOLLOW_REQUEST_HOST', null),
    ],

    /*
    |--------------------------------------------------------------------------
    | Module Discovery Paths
    |--------------------------------------------------------------------------
    |
    | Path(s) donde viven los módulos del consumer. Usado por:
    |   - `mk:module` scaffolder para localizar `app/Modules/`.
    |   - `mk:discover-abilities` (R-PKG-007) para escanear controllers
    |     y providers cuando el provider NO implementa `discoverAbilities()`.
    |
    | Default: `app_path('Modules')` — match la convención generada por
    | `mk:module {Name}`. Override per-project via `.env`:
    |   `MK_MODULES_PATH=custom/Modules`
    | o vía `config/mk_director.php` publicado.
    */
    'paths' => [
        'modules' => env('MK_MODULES_PATH', app_path('Modules')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Auth Scope
    |--------------------------------------------------------------------------
    |
    | Config del scope de autenticación del consumer. Estos valores son
    | **opcionales** — quedan en null por default para que cada consumer
    | (que respeta DDD) defina su propio modelo de usuario y su propio
    | default_user_type en su `config/mk_director.php` publicado.
    |
    | El paquete NO hardcodea:
    |   - `\App\Models\User` (modelo default de Laravel, que rompe MME
    |     porque los modelos viven en `App\Modules\<Scope>\Models`).
    |   - un módulo específico del paquete (rompe DDD — el paquete no
    |     debe conocer los modelos concretos del consumer).
    |
    | `user_model`       — modelo Eloquent concreto que el consumer usa
    |                       como user autenticable (ej:
    |                       `App\Modules\Admin\Models\Admin`). Override
    |                       por entorno vía `MK_AUTH_USER_MODEL`.
    |
    | `default_user_type` — clase que mk-director usa cuando un endpoint
    |                       no especifica un type concreto. Override por
    |                       entorno vía `MK_AUTH_DEFAULT_USER_TYPE`. Si
    |                       queda null, el consumer debe setearlo
    |                       explícitamente en su config publicado.
    |
    | Ambos son null por default. Razón: mk-director es multi-tenant por
    | scope (Admin, Member, Customer, etc.) y el modelo concreto depende
    | de la decisión de arquitectura del consumer, no del paquete.
    |
    | Generá un scope concreto con: `php artisan mk:make:auth-user {Scope}`.
    */
    'auth' => [
        'user_model' => env('MK_AUTH_USER_MODEL'),
        'default_user_type' => env('MK_AUTH_DEFAULT_USER_TYPE'),

        // R-PKG-009: campo de login default para scopes nuevos generados con
        // `mk:make:auth-user {Scope}`. Default BC: `email`. Otros casos
        // comunes: `ci` (Bolivia), `phone`, `username`, `documento`.
        //
        // NOTA: Este config es el DEFAULT para el scaffolder. Cada subclase
        // concreta (Admin, Member) puede override `$loginField` en su propio
        // modelo (via `--login-field=<campo>` al ejecutar mk:make:auth-user).
        // El config se usa en `MkAuthenticate` para resolver `auth_identifier`
        // cuando el token no trae ability explícita.
        'login_field' => env('MK_LOGIN_FIELD', 'email'),

        // Chequeos EXTRA de "esta cuenta puede autenticarse", del consumidor.
        //
        // Lista de clases invocables `(Authenticatable $user): bool`. Las
        // resuelve el contenedor y las consulta `AccountStatus` en las tres
        // puertas de una vez: login, refresh y el middleware `mk.auth`.
        //
        // 🔴 Sólo pueden NEGAR: un `true` no rehabilita a un usuario que su
        // propio `status` ya bloqueó.
        //
        // El caso que lo pidió: suspender a la EMPRESA tiene que cortarles a
        // todos sus usuarios, al que está entrando y al que ya tiene un token
        // vivo. Escrito como middleware nuevo sólo cubre al segundo; repetido
        // a mano en las tres puertas, algún día va a estar puesto en dos.
        //
        // Corren en cada request autenticado: el que consulte la base debería
        // cachear (registrarlo como singleton alcanza).
        //
        // Cada chequeo puede declarar `denialMessage()`, `denialCode()` y
        // `denialStatus()` (4xx). Sin ellos: el texto genérico,
        // `ERR_ACCOUNT_DISABLED`, 403 en el login y 401 en el request y el refresh.
        'account_checks' => [],

        // 🔴 NO es un ability check. Ninguna ruta de auth exige ability: `/me`,
        // `/logout` y el resto sólo piden `mk.auth:{scope}`. Este bloque lo lee
        // ÚNICAMENTE `mk:prune-abilities`, como nombres que no debe borrar
        // aunque ningún atributo ni ruta los declare. Poner acá un nombre no
        // protege ningún endpoint.
        //
        // Era el check opcional de `/me` y `/logout` del AuthController
        // generado (R-PKG-010); ese check se fue cuando el controller pasó a
        // heredar de BaseAuthController, y la clave quedó para el prune.
        'abilities' => [
            'me' => env('MK_AUTH_ABILITY_ME'),
            'logout' => env('MK_AUTH_ABILITY_LOGOUT'),
        ],

        // Nombre del ROL BASE de cada scope: el que junta las abilities
        // declaradas con `#[Ability(..., baseline: true)]` — las que tiene
        // cualquier usuario autenticado del scope por el solo hecho de existir
        // (ver el propio perfil, ver el muro, cambiarse la clave).
        //
        // Hay un rol base POR SCOPE, distinguidos por `guard`, igual que
        // super-admin/admin/editor/viewer: `base`+`admin` y `base`+`member` son
        // dos filas distintas.
        //
        // Lo mantiene `php artisan mk:discover-abilities`, que lo crea cuando
        // hay al menos una baseline declarada y después lo sincroniza. Nunca
        // crea un rol vacío.
        //
        // 🔴 CAMBIARLE EL NOMBRE CON DATOS YA SEMBRADOS NO RENOMBRA NADA: la
        // próxima corrida del discovery crea un rol NUEVO con el nombre nuevo y
        // deja el viejo donde estaba, con sus usuarios adentro. Si hay que
        // cambiarlo, va con una migración de datos.
        'base_role' => env('MK_AUTH_BASE_ROLE', 'base'),

        // R-PKG-010: rate limits por endpoint público del AuthController.
        // Aplican via middleware `throttle:{limit},{minutes}` solo cuando
        // el scope se genera con `--with-auth-rbac`.
        //
        // Default seguro:
        //   login   = 5 attempts / minuto (anti brute-force)
        //   forgot  = 3 attempts / minuto (anti enumeration)
        //   reset   = 3 attempts / minuto (anti abuse)
        //
        // El consumer puede customizar via env o config publicada.
        // Rate limit agresivo puede bloquear usuarios reales — tunable.
        'rate_limits' => [
            'login' => env('MK_AUTH_RATE_LIMIT_LOGIN', '5,1'),
            'forgot' => env('MK_AUTH_RATE_LIMIT_FORGOT', '3,1'),
            'reset' => env('MK_AUTH_RATE_LIMIT_RESET', '3,1'),
            // `POST /auth/refresh` es PÚBLICO (el refresh token viaja en el
            // body). Más holgado que login: el front lo llama solo al expirar.
            'refresh' => env('MK_AUTH_RATE_LIMIT_REFRESH', '20,1'),
            // `POST /auth/register`, sólo si el scope se generó con
            // `--with-register`. Sin CRUD es un alta PÚBLICA: mismo corte
            // anti-abuso que forgot/reset.
            'register' => env('MK_AUTH_RATE_LIMIT_REGISTER', '3,1'),

            // `POST /auth/password/change`, por CUENTA y no por IP ni por sesión:
            // la ruta prueba la clave actual, y con un token robado se podía
            // adivinar sin freno. Lo cuenta `BaseAuthController`, no un
            // `throttle:` de ruta, así que rige también en scopes ya generados.
            'password_change' => env('MK_AUTH_RATE_LIMIT_PWD_CHANGE', '5,10'),

            // 2026-07-15-profile-edit-password-otp (ADR-3): route-level
            // throttle for the two authenticated OTP password-change
            // endpoints. `password_code_request` = 3 requests/10min,
            // `password_code_confirm` = 5 attempts/10min.
            'password_code_request' => env('MK_AUTH_RATE_LIMIT_PWD_CODE_REQ', '3,10'),
            'password_code_confirm' => env('MK_AUTH_RATE_LIMIT_PWD_CODE_CONFIRM', '5,10'),

            // forgot-vía-OTP: throttle de los dos endpoints NO autenticados de
            // reset por PIN (`password/reset/code/request|confirm`). Mismos
            // defaults que la variante autenticada. El throttle es por IP
            // (endpoint público) → protege sin filtrar qué cuentas existen.
            'password_reset_code_request' => env('MK_AUTH_RATE_LIMIT_PWD_RESET_CODE_REQ', '3,10'),
            'password_reset_code_confirm' => env('MK_AUTH_RATE_LIMIT_PWD_RESET_CODE_CONFIRM', '5,10'),

            // Verificación en dos pasos (§ 3.20). Las dos primeras son PÚBLICAS
            // (llevan la credencial que emitió el login, no un token), así que
            // el corte es por IP; `two_factor_manage` cubre los cuatro endpoints
            // autenticados, que adivinan códigos de seis dígitos.
            //
            // Cada ruta generada usa un prefijo propio (`{scope}-2fa-*`): sin
            // él, quemar el desafío le come los intentos al login.
            'two_factor_challenge' => env('MK_AUTH_RATE_LIMIT_2FA_CHALLENGE', '10,10'),
            'two_factor_setup' => env('MK_AUTH_RATE_LIMIT_2FA_SETUP', '10,10'),
            'two_factor_manage' => env('MK_AUTH_RATE_LIMIT_2FA_MANAGE', '10,10'),

            // `POST /auth/social/{provider}` (§ 3.22), sólo si el consumer la
            // cablea. Pública: el corte es por IP, igual que login.
            'social' => env('MK_AUTH_RATE_LIMIT_SOCIAL', '10,1'),
            // `POST /me/social/{provider}/code` (§ 3.22.6): el código al correo
            // para que una cuenta SIN contraseña vincule otro proveedor. Mismo
            // corte que `password_code_request`; sólo si el consumer la cablea.
            'social_link_code_request' => env('MK_AUTH_RATE_LIMIT_SOCIAL_LINK_CODE_REQ', '3,10'),
        ],

        // Login con Google y Apple por ID token (DEVELOPER_GUIDE § 3.22).
        //
        // 🔴 ESTO NO PRENDE NINGUNA RUTA. El endpoint existe en cada scope sólo
        // si el consumer agrega `Route::post('social/{provider}', …)` a las
        // rutas del scope. Y es sólo lo que lee el resolver por defecto
        // (`ConfigSocialProviderConfigResolver`): un consumer que guarda las
        // credenciales en su base bindea su propio
        // `SocialProviderConfigResolver` y esta sección no se lee.
        //
        // `client_ids` = las audiencias aceptadas (array o CSV):
        //   - google: los client ids OAuth de web, iOS y Android.
        //   - apple:  el Services ID (web) y los bundle ids de las apps.
        // Sin client ids, o con `enabled = false`, el proveedor responde 403.
        'social' => [
            'providers' => [
                'google' => [
                    'enabled' => filter_var(env('MK_AUTH_SOCIAL_GOOGLE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
                    'client_ids' => env('MK_AUTH_SOCIAL_GOOGLE_CLIENT_IDS', ''),
                ],
                'apple' => [
                    'enabled' => filter_var(env('MK_AUTH_SOCIAL_APPLE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
                    'client_ids' => env('MK_AUTH_SOCIAL_APPLE_CLIENT_IDS', ''),
                    // La clave de «Sign in with Apple» (§ 3.22.5): con las tres,
                    // el login canjea el código y al borrar la cuenta se revoca.
                    // Sin alguna, ninguna de las dos cosas. La lee
                    // `ConfigAppleSigningKeyResolver`; un consumer con la clave en
                    // su base bindea su `AppleSigningKeyResolver`.
                    'team_id' => env('MK_AUTH_SOCIAL_APPLE_TEAM_ID', ''),
                    'key_id' => env('MK_AUTH_SOCIAL_APPLE_KEY_ID', ''),
                    'private_key' => env('MK_AUTH_SOCIAL_APPLE_PRIVATE_KEY', ''),
                ],
            ],
        ],

        // Verificación en dos pasos por TOTP (DEVELOPER_GUIDE § 3.20).
        //
        // 🔴 LA POLÍTICA NO ESTÁ ACÁ. Qué exige cada scope (`off` | `optional` |
        // `required`) lo dice su propio controller
        // (`BaseAuthController::twoFactorPolicy()`), igual que `loginField()`:
        // un mapa global obligaría al paquete a conocer los nombres de los
        // scopes del consumer, y dejaría el comportamiento del login en un
        // archivo que ningún test del scope lee.
        //
        // Acá va SÓLO lo que es global de verdad. Los parámetros del algoritmo
        // (SHA1, 6 dígitos, paso de 30 s, ventana de ±1) son constantes de
        // `TotpService`: un valor distinto no se ve como una opción mal puesta,
        // se ve como «el código no es válido».
        'two_factor' => [
            // Nombre con el que la cuenta aparece en la app del usuario. Vacío =
            // `config('app.name')`.
            'issuer' => env('MK_AUTH_2FA_ISSUER'),

            // Vida del DESAFÍO que devuelve el login: el rato que tarda alguien
            // en abrir su autenticador y tipear seis dígitos.
            'challenge_ttl_seconds' => (int) env('MK_AUTH_2FA_CHALLENGE_TTL_SECONDS', 300),

            // Vida de la credencial de ENROLAMIENTO (política `required`, usuario
            // sin segundo factor): más larga, porque incluye instalar la app.
            'setup_ttl_seconds' => (int) env('MK_AUTH_2FA_SETUP_TTL_SECONDS', 900),

            // Intentos por credencial antes de bloquearla (423). Cuenta los
            // intentos del CÓDIGO, no del desafío: el desafío sobrevive a un
            // dígito mal tipeado.
            'max_attempts' => (int) env('MK_AUTH_2FA_MAX_ATTEMPTS', 5),
        ],

        // 2026-07-15-profile-edit-password-otp (ADR-2 + ADR-3): config
        // surface consumed by `EmailOtpService` for the email-OTP
        // password-change flow (`purpose=password_change`).
        //
        //   `length`       — PIN digits, 4..6. Default 6.
        //   `ttl_seconds`  — code expiry. Default 600 (~10 min).
        //   `max_attempts` — confirm attempt cap before the code locks.
        //   `throttle.*`   — request-side guard read by
        //                    `EmailOtpService::isRequestThrottled()`,
        //                    defense-in-depth OVER the route throttle
        //                    above (the route throttle is IP/session
        //                    keyed by Laravel; the service throttle is
        //                    keyed by `(auth_scope, purpose, identifier)`
        //                    so it survives across IPs/sessions for the
        //                    same account).
        //                    `max` codes per `window_seconds`, one per
        //                    minute while the last one still works. Counted
        //                    in the cache: a store that does not persist
        //                    (`array`) leaves only the minute.
        'otp' => [
            'length' => (int) env('MK_AUTH_OTP_LENGTH', 6),
            'ttl_seconds' => (int) env('MK_AUTH_OTP_TTL_SECONDS', 600),
            'max_attempts' => (int) env('MK_AUTH_OTP_MAX_ATTEMPTS', 5),
            'throttle' => [
                'max' => (int) env('MK_AUTH_OTP_THROTTLE_MAX', 3),
                'window_seconds' => (int) env('MK_AUTH_OTP_THROTTLE_WINDOW', 600),
            ],
        ],

        // F1.3 (LAR-02 + LAR-08 + XPK-12 HIGH) — Real auth config merge.
        // Pre-fix, estas claves vivían en `config/auth_defaults.php`
        // (orphaned file — MkServiceProvider solo carga mk_director.php vía
        // `mergeConfigFrom`). El consumer podía pinear `mk_director.php`,
        // pero las claves `auth.guards/admin`, `auth.tables.abilities`, etc.
        // CAÍAN al fallback default en runtime — no se leían del env. El
        // toggle `auth.refresh.rotate_on_refresh` (consumido por
        // TokenIssuer para rotación B2B) NI EXISTÍA en la config canónica.
        //
        // Moverlas al único archivo pineable (`php artisan vendor:publish
        // --tag=mk-config`) es la Single Source of Truth que los tests del
        // consumer esperaban — `XPK-12` fix.
        //
        // BC: los nombres de claves (`auth.ttl.access_seconds`,
        // `auth.tables.abilities`) matchean lo que el stub de
        // `mk:make:auth-user` y TokenIssuer ya leen, así que el merge es
        // purely additive para consumers existentes.
        'guards' => [
            // Mapea scope lógico → guard name de Laravel. Default BC: ambos
            // scopes consumen el guard `web` (consistente con la doc del
            // paquete hasta v2.0.0). Consumer puede override con
            // MK_AUTH_GUARD_ADMIN=sanctum y MK_AUTH_GUARD_MEMBER=web.
            'admin' => env('MK_AUTH_GUARD_ADMIN', 'web'),
            'member' => env('MK_AUTH_GUARD_MEMBER', 'web'),
        ],
        'tables' => [
            // Nombres de tablas para roles/abilities/pivots. Default BC:
            // convención del paquete hasta v2.0.0. Consumer puede override
            // (típico cuando se usan prefijos de schema, e.g. `admin.roles`).
            'roles' => env('MK_AUTH_TABLES_ROLES', 'roles'),
            'abilities' => env('MK_AUTH_TABLES_ABILITIES', 'abilities'),
            'role_user' => env('MK_AUTH_TABLES_ROLE_USER', 'role_user'),
            'ability_role' => env('MK_AUTH_TABLES_ABILITY_ROLE', 'ability_role'),
        ],
        'ttl' => [
            // TTL corto para access tokens (Sanctum PersonalAccessToken).
            // Default BC: 15 minutos.
            'access_seconds' => (int) env('MK_AUTH_TTL_ACCESS_SECONDS', 15 * 60),
            // TTL largo para refresh tokens. Default BC: 7 días.
            'refresh_seconds' => (int) env('MK_AUTH_TTL_REFRESH_SECONDS', 7 * 24 * 60 * 60),
            // «Equipo público»: un login con `public_device: true` emite un
            // refresh que vence a estos segundos SIN USO; cada pedido con el
            // access (y cada refresh) lo extiende. Nunca más que el refresh del
            // scope. Default: 15 minutos.
            'public_device_idle_seconds' => (int) env('MK_AUTH_TTL_PUBLIC_DEVICE_IDLE_SECONDS', 15 * 60),
        ],
        'refresh' => [
            // Si `true`, el refresh_token se invalida después de cada uso
            // y se emite uno nuevo (recomendado para B2B). Default BC: false
            // (mantiene el mismo refresh_token a lo largo de múltiples usos).
            // Es el default GLOBAL: cada scope lo pisa con
            // `BaseAuthController::rotatesRefreshTokens()` (y el TTL con
            // `refreshTtlSeconds()`). Rotar prende la detección de
            // reutilización (DEVELOPER_GUIDE § 3.23).
            //
            // FILTER_VALIDATE_BOOLEAN respeta los env vars typeados: 'true',
            // '1', 'yes' → true; 'false', '0', 'no', '' → false. Sin este
            // cast, (bool) 'false' sigue siendo `true` en PHP (string
            // no-vacío es truthy), así que la rotación se activaría por error.
            'rotate_on_refresh' => filter_var(
                env('MK_AUTH_REFRESH_ROTATE_ON_REFRESH', false),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ],
        'dpop' => [
            // Tokens atados a una clave del cliente (RFC 9449, adaptado;
            // DEVELOPER_GUIDE § 3.24). Un token robado no sirve sin la clave
            // privada, que el navegador guarda como no exportable.
            //
            // `scopes`: los scopes que EXIGEN la prueba (lista separada por
            // coma, ej. `admin`). Vacío por defecto: ningún consumidor cambia.
            // Un token que ya salió atado exige la prueba siempre, esté o no
            // su scope en esta lista: la exigencia sale del token.
            'scopes' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('MK_AUTH_DPOP_SCOPES', '')),
            ))),
            // Cuánto vale una prueba alrededor del reloj del servidor, para
            // los dos lados: se acepta |ahora - iat| <= max_age_seconds.
            'max_age_seconds' => (int) env('MK_AUTH_DPOP_MAX_AGE_SECONDS', 60),
            // Dónde se anotan los `jti` ya usados (anti-replay). null = el
            // store default. 🔴 Con varios servidores tiene que ser COMPARTIDO
            // (base o Redis): con `array` o `file` cada servidor acepta la
            // misma prueba una vez.
            'cache_store' => env('MK_AUTH_DPOP_CACHE_STORE'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Progressive Codes (HasProgressiveCode Trait)
    |--------------------------------------------------------------------------
    | Settings for generating sequential custom codes.
    */
    'progressive_codes' => [
        'table' => env('MK_PROGRESSIVE_CODES_TABLE', 'mk_progressive_codes'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Export / Reportes async (PDF · XLSX · CSV)
    |--------------------------------------------------------------------------
    |
    | El motor de exportación de listados. Un pedido de export SIEMPRE responde
    | 202 con un `uuid`; el archivo lo arma un job y el front hace polling.
    |
    | 🔴 POR QUÉ SIEMPRE ASYNC, sin modo sync.
    |
    | Un export sync se muere de dos maneras distintas y las dos son invisibles
    | hasta que el listado crece: el request se pasa de `max_execution_time`, o
    | se queda sin memoria armando el HTML. Medido en producción con la lista de
    | accesos —198.004 filas, ~422 MB de JSON— el request ni siquiera llegaba a
    | responder: el browser mostraba "Failed to fetch". Encolar hace que apretar
    | "Exportar" cueste lo mismo con 20 filas que con 200.000.
    |
    | `retention_hours` es el ÚNICO lugar donde vive la retención. En la versión
    | anterior ese número estaba escrito cuatro veces por separado (dos dispatchers que
    | sellan `expires_at` y un command que barre por antigüedad); como los dos
    | criterios se aplican, ganaba el más corto, y quien cambiara uno solo iba a
    | creer que subió la retención cuando no la subió.
    |
    | ⚠️ Un valor inválido NO puede significar "borrar todo": `MK_EXPORT_
    | RETENTION_HOURS=` vacío da `(int) '' === 0`, y una retención de 0 horas se
    | lleva puesto cada reporte apenas se genera. `MkReport::retentionHours()`
    | cae al fallback ante cualquier cosa que no sea un entero positivo.
    */
    'export' => [
        // Nombre de tabla configurable, mismo patrón que `media` y
        // `progressive_codes`: un consumer con una tabla `mk_reports`
        // preexistente puede renombrarla sin forkear el paquete.
        'table' => env('MK_EXPORT_TABLE', 'mk_reports'),

        // Disk y carpeta donde viven los archivos generados.
        'disk' => env('MK_EXPORT_DISK', 'local'),
        'directory' => env('MK_EXPORT_DIRECTORY', 'reports'),

        // Horas que vive un reporte antes de que el limpiador se lo lleve,
        // con su archivo. Ver la nota de arriba sobre el 0.
        'retention_hours' => env('MK_EXPORT_RETENTION_HOURS', 48),

        // El modelo de usuario para los reportes SIN `user_type` (anteriores
        // a esa columna) y para la relación `user()`. Los nuevos guardan el
        // tipo de quien los pidió y se resuelven con SU modelo, así que un
        // consumer con varios scopes no necesita elegir uno. Null =
        // `auth.providers.users.model` de Laravel.
        'user_model' => env('MK_EXPORT_USER_MODEL', null),

        /*
        | Filas por chunk, por formato. El PDF es el más chico A PROPÓSITO:
        | mPDF mantiene el documento entero en memoria mientras lo arma, así
        | que un chunk grande no acelera, revienta. XLSX y CSV escriben en
        | streaming y toleran mucho más.
        |
        | Cada `ExportConfig` puede pisarlos con `chunkSize(string $format)`.
        */
        'chunk_size' => [
            'pdf' => env('MK_EXPORT_CHUNK_PDF', 20),
            'xlsx' => env('MK_EXPORT_CHUNK_XLSX', 500),
            'csv' => env('MK_EXPORT_CHUNK_CSV', 1000),
        ],

        // Límite de memoria que el job se pone a sí mismo mientras arma el
        // archivo. El worker corre con esto, no el request.
        //
        // ⚠️ Es un PISO, no un techo: `MemoryLimit::atLeast()` nunca BAJA un
        // límite que ya sea mayor. Un `ini_set` a secas sí lo baja, y en modo
        // `sync` eso le recorta la memoria a todo lo que venga después.
        'job_memory_limit' => env('MK_EXPORT_JOB_MEMORY', '2G'),

        // Máximo de filas por export. Con más, el reporte queda `failed` con
        // un mensaje que pide acotar el filtro, en vez de agotar la memoria
        // del worker armando el archivo. 0 = sin tope.
        // Viene en 20000 desde el 2026-12-04: con `0` de fábrica, cada app nueva
        // exportaba el filtro entero hasta que alguien se acordaba de fijarlo.
        // ⚠️ Lo aplica el `index()` de CRUDSmart. Un controller con `index()`
        // propio que use `ExportaListados` arma su consulta y no lo ve.
        'max_rows' => (int) env('MK_EXPORT_MAX_ROWS', 20000),

        /*
        | Directorios donde mPDF busca fuentes.
        |
        | ⚠️ Van AMBOS o ninguno. Con sólo el directorio propio, mPDF no
        | encuentra la fuente de respaldo (`DejaVuSerifCondensed.ttf`) y tira
        | excepción; con sólo el suyo, las fuentes del proyecto no se cargan.
        | `null` usa únicamente el de mPDF, que es lo correcto si no traés
        | fuentes propias.
        */
        'pdf_font_dir' => null,

        // La familia tipográfica del PDF. Tiene que existir en `pdf_font_dir`
        // o ser una que mPDF ya traiga.
        'pdf_font_family' => env('MK_EXPORT_PDF_FONT', 'sans-serif'),

        // Orientación por defecto de la hoja: 'P' vertical, 'L' apaisada.
        // 🔴 Un reporte con doce columnas de meses más categoría y total no
        // entra en A4 vertical: las columnas quedan tan angostas que los
        // importes se parten.
        'pdf_orientation' => env('MK_EXPORT_PDF_ORIENTATION', 'P'),

        /*
        |------------------------------------------------------------------
        | Márgenes del PDF, en milímetros
        |------------------------------------------------------------------
        |
        | 🔴 EL PROBLEMA QUE ESTO RESUELVE, Y POR QUÉ NO ES UNA CONSTANTE.
        |
        | El margen inferior tiene que ser al menos tan alto como el pie, o el
        | contenido lo pisa. En el motor original eso era un `25` escrito en el
        | código, MEDIDO a mano contra UN pie concreto: logo de 22 px más dos
        | líneas legales. Funcionaba para ese pie y para ningún otro.
        |
        | Y el modo de fallar era feo: con `18` el contenido llegaba hasta los
        | 279 mm, pasaba por encima del logo (274,5) pero no de las líneas
        | (280,3). O sea que el reporte salía BIEN casi siempre y mal a veces
        | — el reporte real de +200 páginas se veía "respeta las 2 líneas, a
        | veces se come el logo". Un bug que aparece cada tantas páginas es más
        | caro de encontrar que uno que aparece siempre.
        |
        | Un pie personalizado por proyecto —tres líneas legales en vez de dos,
        | un logo más alto, un bloque de datos fiscales— vuelve a romper ese
        | número, y nada avisa.
        |
        | LA SOLUCIÓN: mPDF SABE MEDIR SU PROPIO PIE. Con `auto_bottom` en
        | `'stretch'` recalcula el margen en CADA PÁGINA con el alto real del
        | pie renderizado. El `bottom` de acá abajo deja de ser la medida y
        | pasa a ser un PISO.
        |
        | Modos:
        |   - 'stretch' (default): margen = max(bottom, footer + alto + padding).
        |                          Crece si hace falta, nunca baja del piso.
        |   - 'pad':               margen = footer + alto + bottom, siempre.
        |                          El `bottom` es colchón puro. Más espacio
        |                          desperdiciado, cero riesgo.
        |   - false:               fijo en `bottom`. Para quien ya midió y no
        |                          quiere que nada se mueva.
        |
        | `auto_padding` es la perilla de prueba y error: los milímetros de aire
        | entre la última fila y el pie. Subilo si en tu proyecto el contenido
        | queda demasiado pegado.
        |
        | ⚠️ Los altos NO se pueden calcular sin renderizar: dependen de la
        | fuente, del tamaño, del ancho de la hoja y de cuántas líneas envuelva
        | cada bloque. Por eso lo mide mPDF y no una fórmula nuestra. Para saber
        | qué número le tocó a tu pie, poné `log_margins` en true: cada reporte
        | deja en el log el alto medido y el margen resultante.
        */
        'margins' => [
            'top' => 8,
            // Piso, no la medida. Ver arriba.
            'bottom' => 10,
            'left' => 10,
            'right' => 10,

            // Distancia del borde de la hoja al bloque de encabezado/pie.
            'header' => 9,
            'footer' => 9,

            'auto_top' => 'stretch',
            'auto_bottom' => 'stretch',

            // Milímetros de aire. La perilla de ajuste fino.
            'auto_padding' => 2,
        ],

        // Deja en el log el alto medido del encabezado y del pie, y los
        // márgenes que salieron. Para ajustar `auto_padding` con un número en
        // vez de a ojo.
        'log_margins' => env('MK_EXPORT_LOG_MARGINS', false),

        // Separador por defecto del CSV. Excel en es-* suele preferir ';'.
        // Cada `ExportConfig` lo pisa con `csvSeparator()`.
        'csv_separator' => env('MK_EXPORT_CSV_SEPARATOR', ','),

        /*
        | Cómo se ve una fecha en un reporte. Los patrones de `date()` de PHP
        | que usa TODO reporte: PDF, XLSX y CSV. Cambiar acá cambia el sistema
        | entero — si mañana se muestra año/mes/día, es `'Y-m-d'` en `date` y
        | no hay que tocar ningún reporte.
        |
        | 🔴 Están acá porque en el motor original estuvieron en TRES lugares a
        | la vez —`DateFormat`, `ColumnDefinition` y el mapa de celdas del
        | generador de XLSX— y se separaron: `date` daba `Y-m-d` de un lado y
        | `d/m/Y` del otro. El usuario veía una fecha en pantalla y otra en el
        | PDF del mismo dato.
        |
        | ⚠️ Si cambiás `date` o `datetime`, mirá también `xlsx_cell_formats`:
        | son los mismos formatos escritos en el idioma de Excel, y si se
        | separan el PDF y la planilla muestran fechas distintas.
        */
        'date_formats' => [
            'date' => env('MK_EXPORT_DATE_FORMAT', 'd/m/Y'),
            'datetime' => env('MK_EXPORT_DATETIME_FORMAT', 'd/m/Y H:i'),
            'time' => env('MK_EXPORT_TIME_FORMAT', 'H:i'),
        ],

        // El equivalente para las celdas de Excel, que no entiende los
        // patrones de PHP y usa los suyos. Tienen que decir lo mismo que los
        // de arriba: si `date` es `d/m/Y`, acá va `dd/mm/yyyy`.
        'xlsx_cell_formats' => [
            'date' => env('MK_EXPORT_XLSX_DATE_FORMAT', 'dd/mm/yyyy'),
            'datetime' => env('MK_EXPORT_XLSX_DATETIME_FORMAT', 'dd/mm/yyyy hh:mm'),
            'time' => env('MK_EXPORT_XLSX_TIME_FORMAT', 'hh:mm'),
        ],

        /*
        | Zona horaria con la que se MUESTRAN las fechas.
        |
        | 🔴 La base guarda en UTC. Sin convertir no corre sólo la hora: corre
        | el DÍA. Medido en producción (UTC-4): **629 de 10169 pagos y 11 de 70
        | alertas** caen en una fecha distinta según se lean en UTC o en la
        | zona local — un pago de las 21:00 aparecía al día siguiente.
        |
        | Null usa la `app.timezone` de Laravel.
        */
        'display_timezone' => env('MK_EXPORT_DISPLAY_TIMEZONE', null),

        /*
        | El "marco" del reporte: el pie legal y el logo del pie.
        |
        | Un `ExportConfig` puede pisar el pie entero devolviendo HTML desde
        | `footerHtml()`. Esto es el default del sistema.
        |
        | `footer_logo` es una ruta ABSOLUTA a un archivo de imagen, o null.
        | Se lee una sola vez por proceso y se cachea como data URI: mPDF no
        | puede resolver rutas relativas ni URLs desde dentro de un job.
        */
        'chrome' => [
            'legal_lines' => [],
            'footer_logo' => env('MK_EXPORT_FOOTER_LOGO', null),
            'footer_logo_width' => env('MK_EXPORT_FOOTER_LOGO_WIDTH', 102),
            'footer_logo_height' => env('MK_EXPORT_FOOTER_LOGO_HEIGHT', 22),

            // Los dos rótulos del bloque de firmas. Vacío = sin firmas.
            'signatures' => [],
        ],

        // Prefijo de las rutas del motor: GET /{prefix}, POST
        // /{prefix}/{type}/export, GET /{prefix}/{uuid}/status, etc.
        //
        // El default NO lleva versión de API: el paquete no sabe si el
        // consumer versiona sus rutas ni con qué nombre. Traía `v3/reports`,
        // un prefijo versionado, y se montaba así en proyectos que nunca
        // tuvieron un v3 (hallazgo 48 de NetPizza). El que versiona lo pone
        // acá: `MK_EXPORT_ROUTE_PREFIX=v2/reports`.
        'route_prefix' => env('MK_EXPORT_ROUTE_PREFIX', 'reports'),

        // Middleware del grupo de rutas. Igual que el resto del paquete,
        // el scope de auth lo decide el consumer.
        //
        // ⚠️ Vacío deja el historial de reportes PÚBLICO. Los params guardados
        // dicen qué estuvo mirando cada usuario, así que esto va con auth sí o
        // sí; el default trae `mk.auth` y el consumer le pone el scope.
        'route_middleware' => ['api', 'mk.auth'],

        // 🔴 OPT-IN: el motor NO monta sus rutas si el consumer no lo pide.
        // Antes venía en `true` y montaba 7 endpoints en todo proyecto que
        // instalara el paquete, lo usara o no. Una ruta que nadie pidió es
        // superficie que nadie vigila.
        //
        // `MK_EXPORT_REGISTER_ROUTES=true` las activa sin publicar la config.
        // ⚠️ Apagado, `MkReport::getDownloadUrl()` no tiene la ruta
        // `mk.reports.download` para resolver: quien use el motor con las
        // rutas declaradas a mano tiene que ponerles los mismos nombres.
        'register_routes' => (bool) env('MK_EXPORT_REGISTER_ROUTES', false),

        /*
        | Dónde buscar los `ExportConfig` y los `CustomReport`.
        |
        | `paths` null usa `app/Modules` si existe. Un consumer que organice
        | distinto —`app/Domain`, varios directorios— los declara acá.
        |
        | La búsqueda es RECURSIVA: un módulo anidado
        | (`Modules/Finanzas/Pagos/Export/`) también se encuentra.
        */
        'discovery' => [
            'paths' => null,
            'config_dir' => 'Export',
            'custom_dir' => 'CustomReports',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Notificaciones push
    |--------------------------------------------------------------------------
    |
    | El envío sale SIEMPRE del servidor: `MkPush::to($user)->send(...)`. Las
    | credenciales del servicio son secretas y nunca viajan a la app.
    |
    | `driver` elige el servicio: 'fcm' | 'onesignal' | 'log' | 'null'. El
    | default es 'null' (no manda nada), así que instalar el paquete no empieza
    | a mandar avisos. 'log' escribe en el log qué saldría y a qué teléfonos:
    | sirve para desarrollar sin credenciales.
    |
    | Un solo servicio activo a la vez: los teléfonos registrados con otro
    | dejan de recibir hasta que la app los vuelva a registrar.
    */
    'push' => [
        'driver' => env('MK_PUSH_DRIVER', 'null'),            // fcm | onesignal | log | null

        // 🔴 OPT-IN, como el export: sin esto no se monta ninguna ruta.
        'register_routes' => env('MK_PUSH_REGISTER_ROUTES', false),
        'route_prefix' => 'api/push',

        // El scope de auth lo decide el consumer. El controller igual falla
        // cerrado (401) si no hay un usuario autenticado.
        'route_middleware' => ['api'],                        // e.g. ['api', 'mk.auth:member']

        'queue' => env('MK_PUSH_QUEUE'),                      // null = default queue

        // Cuántas direcciones se leen y se le pasan al servicio por tanda en un
        // envío a un tema o a un grupo grande. Un config publicado sin esta
        // clave usa 500.
        'chunk' => 500,

        // `mk:push:prune` borra los teléfonos que no se vieron en estos días
        // (el registro refresca `last_seen_at` cada vez que la app arranca con
        // sesión). Hace falta porque OneSignal no siempre avisa de una
        // dirección muerta. 0 o null la apaga. Programalo una vez por día.
        'prune_after_days' => env('MK_PUSH_PRUNE_AFTER_DAYS', 60),
        'fcm' => [
            'credentials' => env('MK_PUSH_FCM_CREDENTIALS'),   // path to service-account JSON
            // Segundos que se espera la respuesta de Google por cada teléfono
            // (y por el token). Un envío masivo con FCM lento no pasa de esto
            // por teléfono.
            'timeout' => (int) env('MK_PUSH_FCM_TIMEOUT', 5),
        ],

        // Canales (grupos de avisos). Un mensaje con `channel: 'payments'`
        // hereda lo que dice su canal, y lo que diga el mensaje gana. Un
        // mensaje sin canal va a `default_channel` (null = sin canal).
        //
        // `sound` e `icon` son NOMBRES de recursos que vienen dentro de la app
        // (el plugin de expo-notifications los empaqueta). La app crea los
        // mismos canales al arrancar (`MkPushProvider` `channels`): en Android
        // 8+ el sonido y la importancia son del canal, se fijan al crearlo y
        // no cambian después; otro sonido = otro id de canal.
        //
        // 'payments' => ['name' => 'Pagos', 'sound' => 'cash.wav', 'importance' => 'high',
        //                'icon' => 'ic_payment', 'color' => '#16A34A'],
        'channels' => [],
        'default_channel' => env('MK_PUSH_DEFAULT_CHANNEL', 'default'),
        'onesignal' => ['app_id' => env('MK_PUSH_ONESIGNAL_APP_ID'), 'api_key' => env('MK_PUSH_ONESIGNAL_API_KEY')],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cache Strategy
    |--------------------------------------------------------------------------
    */
    'cache' => [
        'default_ttl' => env('MK_CACHE_TTL', 3600),
        'store' => env('MK_CACHE_STORE', null), // Configured in cache.php

        // R-PKG-024 (rc13): gate for `CacheManager::flush()` fallback path.
        // When the cache driver does NOT support tags (e.g. file/database
        // cache in dev), the only way to invalidate is `$cache->clear()`
        // which wipes the ENTIRE application cache (not just this module's
        // keys). This is a "nuke" — opt-in via this flag.
        //
        // Default `false` (safe). Set to `true` ONLY in dev environments
        // that use file/database cache AND understand the nuke risk.
        // Production MUST use a cache store that supports tags (Redis,
        // Memcached) — see `cache.store` config above.
        'allow_full_clear' => env('MK_CACHE_ALLOW_FULL_CLEAR', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Response Envelope
    |--------------------------------------------------------------------------
    |
    | R-PKG-024 (v1.7.0 GA) — SINGLE-LEVEL ENVELOPE. The canonical shape is:
    |
    |   {
    |     "success": true,
    |     "message": "...",
    |     "data": [...items...],          // ← array directo para colecciones
    |     "__extraData": { ... },         // ← SIEMPRE top-level (sibling de `data`)
    |     "debugMsg": []
    |   }
    |
    | PROHIBIDO:
    |   ❌ `data: { data: [...], links, meta }` (Laravel paginator nested → data.data)
    |   ❌ `data: { data: {...resource...} }` (resource nested → data.data)
    |   ❌ `__extraData` nested inside `data`
    |
    | The R-PKG-023 rc12 opt-in flag (removed in v1.7.0) is no longer
    | referenced. The legacy nested shape is gone — the envelope is always
    | single-level.
    |
    | Migration from rc11/rc12: see CHANGELOG.md `## [v1.7.0] - GA - Single-level
    | envelope (R-PKG-024)` for the migration guide.
    |
    | @see https://github.com/makroz/mk-director-laravel/blob/main/CHANGELOG.md
    */
    'response' => [
        // R-PKG-024: the rc12 opt-in flag (removed in v1.7.0 GA) is no
        // longer referenced here. The envelope is always single-level (no
        // `data.data`, no nested `__extraData`). Consumers that ran rc12
        // with the flag on see no change. Consumers that ran rc12 with the
        // flag off see the new shape — RETO migration tracked in sprint
        // `2026-06-28-fase-12-retos-bump-v170`.

        // 🔴 EL SOBRE `{success}` ES CONTRATO DURO DEL CLIENTE, Y HASTA ACÁ SÓLO LO
        // EMITÍA `BaseController::sendResponse()`.
        //
        // `@makroz/core` hace `if (result.success !== true) throw`, así que CUALQUIER
        // 2xx sin `success` explota en el cliente. Y `CRUDSmart` no sirve para tomar
        // un pedido, cobrar ni sincronizar: para eso el consumidor escribe un
        // controller que extiende `Illuminate\Routing\Controller` y devuelve
        // `{data: ...}` sin sobre. Válido para Laravel, ilegible para el cliente del
        // propio paquete. En el piloto NetPizza eso fueron 9 rutas con 200 sin sobre
        // —detrás de 473 tests en verde— y 15 más que lo perdían en el error.
        //
        // Con esto en `true`, `Mk\Director\Http\Middleware\MkEnvelope` se empuja al
        // grupo `api` y toda respuesta JSON sale con el sobre. El `data` se LEVANTA,
        // no se anida: nunca produce `data.data`.
        //
        // ⚠️ DEFAULT `false` A PROPÓSITO, igual que `authorize_with_policy`:
        // prenderlo en un `composer update` reescribiría el cuerpo de todas las
        // respuestas JSON sin que nadie lo pidiera. Un consumidor que ya normalizó el
        // sobre por su cuenta tiene que sacar su middleware ANTES de prender esto.
        //
        // Para una parte de la API en vez de todo el grupo `api`, está el alias
        // `mk.envelope`, que se registra siempre.
        'force_envelope' => env('MK_FORCE_ENVELOPE', false),

        // Qué rutas envuelve `force_envelope`, con la sintaxis de `Request::is()`.
        // Se engancha como middleware GLOBAL (hallazgo 66): las rutas de módulo
        // no pasan por el grupo `api`.
        'envelope_paths' => ['api/*'],

        // Rutas que `force_envelope` NO envuelve aunque caigan en `envelope_paths`
        // (misma sintaxis; la exclusión gana). Para las que tienen contrato de un
        // TERCERO: un webhook de pagos que lee `result`/`token` en la raíz del JSON
        // no puede recibirlos adentro de `data` (hallazgo 78). Ej.:
        // ['api/webhooks/*'].
        'envelope_except' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Debug
    |--------------------------------------------------------------------------
    |
    | `enabled` (env `MK_DIRECTOR_DEBUG`): master switch for the debug
    | payload merged into every response by `BaseController::sendResponse()`,
    | the plugin requirement audit in `PluginManager::validateRequirements()`,
    | and the cache-flush log in `MkServiceProvider`. This is the same flag
    | that lived at the top of this file as a flat `'debug' => bool` before
    | v1.7.0; it moved in here when the block became nested. Read it through
    | `MkDebugConfig::enabled()`, never as a raw `config('mk_director.debug')`
    | truthiness check — the value is an ARRAY and an array is always truthy.
    |
    | R-PKG-024 (rc13, lifted forward — unrelated to envelope change): gate
    | for the optional `EXPLAIN` query analysis in `BaseController::getDebugData()`.
    | When this flag is `false` (default), slow-query candidates are logged via
    | `Log::debug()` for offline analysis — no `EXPLAIN` is executed against the
    | database. When the flag is `true`, the SQL is logged as a `warning` so a
    | developer can
    | run `EXPLAIN` manually in a safe environment.
    |
    | The previous behavior (rc12 and earlier) interpolated the query
    | directly into `DB::select("EXPLAIN " . $query)`, which is a SQL
    | injection vector if the query contains user-controlled values.
    | This flag prevents the unsafe path by default. See CHANGELOG rc13.
    */
    'debug' => [
        'enabled' => env('MK_DIRECTOR_DEBUG', false),
        'explain_enabled' => env('MK_DIRECTOR_DEBUG_EXPLAIN_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Plugins / Extensions
    |--------------------------------------------------------------------------
    | Array of plugin classes that extend mk-laravel behavior.
    */
    'plugins' => [
        // \App\MkPlugins\AuditPlugin::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Tenant (opt-in)
    |--------------------------------------------------------------------------
    |
    | When `tenant.enabled` is true:
    |   - The `TenantResolver` middleware is appended to the `api` group.
    |   - Models using the `HasTenantScope` trait get a global scope
    |     that filters by the tenant id in the current request.
    |
    | When `tenant.enabled` is false (default), the trait and the
    | middleware are both no-ops — opt-in per ADR-003. Enable
    | explicitly in your project's `config/mk_director.php` after
    | publishing.
    |
    | Resolver strategies:
    |   - `header`    : read from a request header (default X-Tenant-ID).
    |   - `path`      : first URI segment, resolved to a tenant id
    |                   via the configured `tenant.model` by slug.
    |   - `subdomain` : leftmost subdomain, same lookup by slug.
    |
    | `strict` (default true): reject the request with 400 if the
    | tenant cannot be resolved. Set to false for public endpoints
    | that should run without a tenant. Read via filter_var so the
    | value 'false' in config/env correctly evaluates to false
    | (LAR-05 fix — PHP (bool) footgun).
    |
    | `allowlist_routes` (LAR-05): array of path patterns exempt from
    | the strict tenant-membership gate. Used when an authenticated
    | user has no `getTenantId()` method (no HasTenantMembership trait)
    | — without allowlisting, strict mode rejects the request with 403
    | `ERR_TENANT_MEMBERSHIP_REQUIRED`. The package's own auth endpoints
    | (login, refresh, forgot, reset) are pre-allowlisted because a user
    | authenticating has not yet proven tenant membership. Add additional
    | patterns here for other public routes (webhooks, health checks,
    | password reset confirmations, etc.).
    |
    | `fail_closed` (LAR-11): when true AND the tenant context is null
    | AND the model has `HasTenantScope` enabled, the scope injects
    | an impossible predicate (`where 1 = 0`) so the query returns 0
    | rows. El predicado NO toca la columna de tenant a propósito:
    | comparar contra ella obliga a elegir un tipo, y `where tenant_id = -1`
    | —lo que había antes— tira `SQLSTATE[22P02] invalid input syntax
    | for type uuid` en Postgres con `tenant_id uuid`. Un fail-closed
    | que revienta en vez de cerrar no cierra nada.
    | Default false (BC-safe) — single-tenant apps see
    | no behavior change. Enable this in multi-tenant deployments to
    | close the IDOR loophole when TenantResolver misconfiguration
    | (strict=false, malformed header, etc.) would otherwise leak rows
    | across tenants. Read via filter_var (same pattern as `strict`).
    */
    'tenant' => [
        'enabled' => filter_var(env('MK_TENANT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'resolver' => env('MK_TENANT_RESOLVER', 'header'),
        'header_name' => env('MK_TENANT_HEADER', 'X-Tenant-ID'),
        'model' => env('MK_TENANT_MODEL', null), // e.g. App\Models\Tenant
        'strict' => filter_var(env('MK_TENANT_STRICT', true), FILTER_VALIDATE_BOOLEAN),
        'allowlist_routes' => [
            'api/*/auth/login',
            'api/*/auth/refresh',
            'api/*/auth/forgot',
            'api/*/auth/reset',
        ],
        'fail_closed' => filter_var(env('MK_TENANT_FAIL_CLOSED', false), FILTER_VALIDATE_BOOLEAN),

        /*
         | CRUZAR DE TENANT. Un usuario con tenant (o sin tenant) actúa en el
         | tenant del header sólo si es el suyo, si `belongsToTenant()` dice que
         | sí, o si tiene ESTA ability por nombre exacto (rol o grant directo).
         | `*` no la cubre: el dueño de un tenant tiene `*` dentro de su tenant.
         | Para que un super-admin navegue tenants, dásela a él o a su rol:
         |   php artisan mk:auth:grant admin <login> --abilities=tenancy.any
         | Vacío = nadie cruza por permiso. Ver TenantMembershipGate::allows().
         */
        'cross_tenant_ability' => env('MK_TENANT_CROSS_TENANT_ABILITY', 'tenancy.any'),

        /*
         | ROLES POR TENANT (opt-in). Sin esto los roles son GLOBALES: en un
         | consumer multi-tenant, el CRUD de roles de un tenant edita, vacía o
         | borra los roles que usan TODOS los demás (medido en NetPizza, 200).
         |
         | Prendido:
         |   - `roles.tenant_id` (la columna la agrega el consumer, con el tipo
         |     de SU id de tenant) dice de quién es el rol; `null` = de la
         |     plataforma, visible para todos.
         |   - Con un tenant en el contexto, `Role` sólo ve los de la plataforma
         |     y los de ese tenant, y un rol creado nace de ese tenant.
         |   - Sin contexto (consola, seeders, migraciones) ve todos y crea de la
         |     plataforma.
         |   - `AccessGrantGuard`: desde un tenant no se tocan los roles de la
         |     plataforma ni el catálogo de abilities, ni con `*`.
         */
        'roles_per_tenant' => filter_var(env('MK_ROLES_PER_TENANT', false), FILTER_VALIDATE_BOOLEAN),

        /*
         | CONEXIÓN POR TENANT (opt-in). Clase que implementa
         | `Mk\Director\Tenancy\TenantConnectionResolver`: dado un tenant devuelve
         | el nombre de su conexión de base, o `null` para la conexión por defecto.
         | Mientras el tenant está activo esa conexión pasa a ser la por defecto
         | (la anterior vuelve al limpiar el tenant). El default no cambia nada.
         */
        'connection_resolver' => \Mk\Director\Tenancy\NullTenantConnectionResolver::class,

        /*
         | Conexión de los modelos CENTRALES del paquete (`UsesCentralConnection`:
         | catálogo de abilities y manuales de ayuda), los que son de la
         | plataforma y no de un tenant. `null` = la conexión por defecto.
         */
        'central_connection' => null,

        /*
         | El tenant activo viaja en el payload de los jobs encolados y el job
         | corre con ese tenant; un job encolado sin tenant corre sin tenant.
         | Apagado, payload y ejecución quedan como los de Laravel.
         */
        'queue_propagation' => filter_var(env('MK_TENANT_QUEUE_PROPAGATION', false), FILTER_VALIDATE_BOOLEAN),

        /*
         | ROW LEVEL SECURITY (opt-in, sólo Postgres). Al cambiar el tenant se
         | fija `set_config('app.tenant_id', <id>, false)` en la conexión activa
         | (y se vacía al limpiarlo); las políticas que crea `Tenancy\Rls::enable()`
         | en las migraciones filtran por ese valor. Apagado, o con otro driver,
         | no ejecuta ninguna query. Ver docs/guides/MULTI_TENANT.md.
         */
        'rls' => filter_var(env('MK_TENANT_RLS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Frontend CORS (R-PKG-042 FASE18-07)
    |--------------------------------------------------------------------------
    |
    | El scaffolder `mk:make:auth-user` pinea `config/cors.php` con `paths:`
    | apuntando a `['api/*']` (los endpoints del paquete) y los `allowed_origins`
    | leídos desde esta config. Sin esta config pineada, el consumer debe
    | agregar manualmente `config/cors.php` (riesgo de olvidar) o sufrir
    | errores CORS silenciosos en dev (el browser bloquea preflight y la app
    | muestra `TypeError: Failed to fetch` en vez del error real).
    |
    | `frontend_origins`: array de origins permitidos (e.g. `http://localhost:3000`
    | para Next.js dev, `https://admin.example.com` para prod). Default dev-friendly
    | para que el scaffolder pinee un `config/cors.php` que funcione out-of-the-box
    | en local. **Override en prod vía env var** (`FRONTEND_ORIGINS=https://admin.example.com,https://app.example.com`).
    |
    | `supports_credentials`: si el consumer usa Sanctum SPA flow (cookie-based
    | auth), necesita `true`. Default `true` consistente con el patrón canónico
    | de Sanctum v4. Si no usás cookies, podés setear `false` y `allowed_headers`
    | no necesita `Authorization` (CORS lo bloquea).
    |
    | El scaffolder pinea un `config/cors.php` que lee estos valores via
    | `env('FRONTEND_ORIGINS', implode(',', config('mk_director.frontend.frontend_origins')))`.
    | Si querés override granular (paths custom, methods custom, etc.), publicá
    | el config con `php artisan vendor:publish --tag=mk-director-cors` y editá.
    */
    'frontend' => [
        'frontend_origins' => array_filter(array_map('trim', explode(',', (string) env('FRONTEND_ORIGINS', 'http://localhost:3000,http://127.0.0.1:3000')))),
        'supports_credentials' => (bool) env('FRONTEND_SUPPORTS_CREDENTIALS', true),
        // Paths CORS allow-list. Default `['api/*']` cubre todos los endpoints
        // del paquete. Sumá `'sanctum/csrf-cookie'` si usás Sanctum SPA flow
        // (cookie-based auth) — el scaffolder ya lo pinea automáticamente
        // cuando el scope se crea con `--with-auth-rbac`.
        'paths' => ['api/*'],
    ],

    /*
    |--------------------------------------------------------------------------
    | OpenAPI / Swagger (LAR-04)
    |--------------------------------------------------------------------------
    |
    | F1.4: las rutas `GET /mk/openapi.json` y `GET /mk/docs` ahora están
    | GATEADAS por `enabled` (default `false` — opt-in).
    |
    | Pre-fix, las rutas salían siempre públicas para cualquier consumer
    | que tuviera `mk-director-laravel` instalado — fuga del schema
    | completo de la API (rutas, params, modelos) accesible sin auth en
    | prod. Ahora tenés que pinear explícito para habilitar:
    |
    |   - .env:  MK_OPENAPI_ENABLED=true
    |   - o `config/mk_director.php` publicado:
    |       `'openapi' => ['enabled' => true, 'middleware' => ['mk.auth:admin']]`
    |
    | `middleware` es un array opcional de middleware que se aplican al
    | `Route::group` que envuelve las rutas. Útil para forzar `mk.auth:{scope}`,
    | `auth.basic`, o `web` (si querés sesiones en vez de tokens Sanctum).
    | Default array vacío = sin middleware extra.
    |
    | Ver CHANGELOG [Unreleased] (entrada `LAR-04`) para el rationale
    | completo + audit source.
    */
    'openapi' => [
        'enabled' => filter_var(env('MK_OPENAPI_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'middleware' => array_values(array_filter(array_map('trim', explode(',', (string) env('MK_OPENAPI_MIDDLEWARE', ''))))),
    ],
];
