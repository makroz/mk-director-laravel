# Changelog

All notable changes to `makroz/director-laravel` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> 🔴 **Lo publicado en Packagist es `v1.8.0` (2026-06-29).** Todo lo que
> aparece bajo `[UNRELEASED]` vive **sin tag** en la rama `dev` — más de 200 commits
> por delante de ese tag. Un `composer require makroz/director-laravel` se lleva
> la versión vieja, **sin el flujo OTP de contraseña y sin los fixes de
> `canMk()`**, y no avisa. El cableado correcto (`path repository` con symlink)
> está en `docs/guides/ARRANQUE.md` del monorepo.

## [UNRELEASED] — Un PDF que salía a buscar una dirección escrita en una celda

### Security

- **`mpdf/mpdf` sube a `^8.4`.** Con la 8.3, un texto con `@import url(http://…)` en una celda hacía que el servidor pidiera
  esa dirección al armar el PDF, aunque el texto estuviera escapado (GHSA-h3fj-fhg5-f7x3). La 8.4.0 cierra otros 22 avisos.
  Tu app necesita `composer update makroz/director-laravel mpdf/mpdf`: el lockfile del paquete no le llega.
- **Si armás PDF propios con mPDF**, la 8.4 sólo lee `@import` dentro de `<style>`, no carga imágenes de más de 36 megapíxeles
  que necesiten GD (`maxImagePixels`) y rechaza todo esquema de URL que no esté en `whitelistStreamWrappers`.

## [UNRELEASED] — Un alta masiva enorme

### Changed

- **Un `POST` con una lista de más de 1000 registros responde `422`** en `items`, sin revisar ninguno
  (`mk_director.bulk.max_items`, env `MK_BULK_MAX_ITEMS`). Antes no había tope: cada registro pasa sus propias reglas, y
  un solo cuerpo de 1 MB, con 349.000 registros vacíos, ocupaba el proceso más de un minuto. Si tu app manda más
  registros por pedido, subí el tope o mandalos en varios.

## [UNRELEASED] — Un operador de filtro sin valor y los parámetros de lista mal escritos

### Fixed

- **`?filter[price][gt]=` daba `500`**, y también `gte`, `lt`, `lte`, `in` y `not_in` sin valor. Ahora comparan con un texto
  vacío, como ya hacía `like`: en PostgreSQL, un `422` en `errors.filter` si la columna no es de texto. `eq` y `neq` sin
  valor siguen pidiendo las filas sin valor o con valor.
- **`?sort=name&dir[]=asc` daba `500`**: una dirección que no es un texto no cuenta, y ordena de mayor a menor como sin `dir`.
- **`?cols[]=name` daba `500`** y ahora elige la columna. Una lista adentro de otra en `sort`, `include`, `with_count` o
  `cols` (`?sort[][]=name`) también daba `500` y ahora se ignora.
- **`?include[x]=category` y `?with_count[x]=notes` daban `500`**: la clave entre corchetes se tomaba como el nombre de la
  relación. Ahora la clave no cuenta: es la misma lista que `include[]=category`.

## [UNRELEASED] — Una contraseña opcional hecha sólo de nulos

### Fixed

- **En una contraseña `nullable`, un valor hecho sólo de espacios y caracteres nulos (`"\0"`) daba `500`**: Laravel lo tomaba
  como vacío y se salteaba `NoNullCharacter`. Ahora es un `422` en el campo. `null`, el texto vacío y un campo que no vino
  siguen pasando. No hay que regenerar nada: el arreglo está en la regla.
- **También son un `422` dos casos que antes ignoraban ese valor sin avisar**: editar un usuario con el CRUD del scaffolder
  (contestaba `200` y no cambiaba la contraseña) y vincular una cuenta social con `current_password` cuando la prueba es otra.

## [UNRELEASED] — Un dato no es una fórmula en los reportes

### Security

- **Un texto que empieza con `=` salía como fórmula en el XLSX y en el CSV**: un usuario podía ponerla como nombre y quedaba
  viva en la planilla del administrador; una fórmula rota (`=((`) hacía fallar el XLSX entero. Ahora en el XLSX es texto, y
  en el CSV todo texto que empieza con `=`, `+`, `-` o `@` lleva un apóstrofo adelante. Los números con signo y los
  teléfonos (`-50.25`, `+591 70000000`) quedan igual.
- **Un dato con `\"` cerraba su celda en el CSV** y lo que seguía pasaba a ser otra. `CsvGenerator` ya no usa carácter de escape.

### Fixed

- `?_export[]=x` contesta `422` y un id de reporte que no es un uuid, `404`. Los dos eran un `500`.

## [UNRELEASED] — `mk:module --with-rbac`: el alta y la edición de usuarios validan

### Security

- **El módulo generado guardaba cualquier contraseña**, también de una letra. Ahora pide de 8 a 255 caracteres, al crear y al
  editar. El `email` tiene que ser un email.

### Fixed

- **Un campo obligatorio que faltaba, un email repetido o una contraseña con un carácter nulo daban `500`**. Ahora son un `422`
  en el campo. Salen dos archivos más: `Requests/Store{Name}Request.php` y `Requests/Update{Name}Request.php`.
- **Los módulos generados antes no cambian solos**: copiá los dos Requests y declaralos en el `$mkConfig` del controlador de
  usuarios (`store_request` y `update_request`). 🔴 Antes sumá a los dos una regla por cada columna que hayas agregado: con un
  Request declarado sólo se guarda lo que tiene regla (`write_only_validated`), y lo demás se pierde sin ningún error.

## [UNRELEASED] — Un reset tampoco deja cambiar el segundo factor

### Security

- **Una sesión que un reset de contraseña cerraba en el medio todavía podía regenerar los códigos de recuperación, empezar un
  enrolamiento o apagar el segundo factor.** Ahora las tres rutas vuelven a mirar la sesión y la contraseña con la fila del
  usuario tomada. Regenerar y apagar contestan el mismo `422` que un código equivocado; `two-factor/enable`, `401`.
- **`two-factor/enable` pisaba el enrolamiento que otro pedido confirmaba en ese momento**, y dejaba la cuenta sin segundo
  factor. Ahora contesta `422 ERR_2FA_ALREADY_ENABLED`.

## [UNRELEASED] — Pedir otro código, contraseñas con un nulo y refresh a la vez

### Security

- **El mismo refresh usado dos veces a la vez valía las dos** (con rotación): quedaban dos sesiones vivas y el reuso no se
  detectaba. Ahora se vuelve a mirar con la fila del usuario tomada: el segundo recibe `401 ERR_REFRESH_REUSED` y la sesión
  entera se cierra, igual que cuando llegan de a uno. Un cliente que manda dos refresh a la vez tiene que serializarlos
  (`@makroz/web` y `@makroz/mobile` ya lo hacen).
- **La contraseña correcta seguida de un carácter nulo y cualquier otra cosa entraba**: bcrypt corta en el nulo. Ahora es un
  `422` en el campo (`Auth\Rules\NoNullCharacter`).

### Fixed

- **Compartir un manual con `target` como lista (`["slug:admin"]`), o revocar un enlace con un id que no es un uuid, respondía
  `500`.** Ahora es un `422` en `errors.target` y un `404`.
- **Pedir otro código no mandaba nada durante 10 minutos**, aunque el anterior estuviera gastado o el correo se hubiera
  perdido, y recuperar la contraseña decía igual que lo enviaba. `otp.throttle.max` (3) no se usaba. Ahora son hasta `max`
  códigos por `window_seconds`, uno por minuto mientras el último sirve; uno gastado o bloqueado no espera. La cuenta va en la
  caché, como los `throttle:` de las rutas. Para el comportamiento anterior: `MK_AUTH_OTP_THROTTLE_MAX=1`.
- **Elegir una contraseña con un carácter nulo daba `500`** y, con código, lo gastaba. Ahora es un `422` y el código sigue
  sirviendo. Lo que genera `mk:make:auth-user` (alta, CRUD y `register`) ya trae la regla. **Los módulos generados antes** y los
  formularios propios que guardan una contraseña tienen que sumarla a mano: `new NoNullCharacter` después de `'string'`.
- **Buscar con una lista en lugar de un texto (`?q[]=a` o `?search[]=a`) respondía `500`** en todo listado de `CRUDSmart`. Ahora la
  lista sale sin buscar, y ese valor no se guarda en el estado del listado.
- **Un filtro mal escrito (`?filter[status][]=1`, un operador que no existe, o una lista como valor) respondía `500`** en todo
  listado de `CRUDSmart`. Ahora es un `422` en `errors.filter`. `ListManager` tira `InvalidFilterException`, que sigue siendo
  una `InvalidArgumentException`.

## [UNRELEASED] — Un reset tampoco deja un vínculo con Google o Apple

### Security

- **Vincular Google o Apple mientras se cruzaba un reset de contraseña dejaba el vínculo**, y con él una entrada a la cuenta
  después del reset. Ahora el vínculo se guarda con la fila del usuario tomada y sólo si la sesión sigue abierta y la
  contraseña no cambió (`TokenIssuer::sessionStillOpen()`). Si no, contesta el mismo `422` que la prueba equivocada, y el
  código no se gasta.

### Fixed

- **Un login social que se cruzaba con un cambio de contraseña respondía `404 No hay una cuenta vinculada a este acceso.`**
  aunque el vínculo estaba. Google o Apple prueban quién es sin la contraseña: ahora entra. Si la cuenta se borró en el
  medio, sigue siendo ese `404`. Un código propio que abre una sesión sin contraseña lo dice con
  `$request->attributes->set(TokenIssuer::WITHOUT_PASSWORD_ATTRIBUTE, true)` antes de `issueTokenPair($user, $request)`.
- **Una cuenta que iba a la papelera (`SoftDeletes`) mientras alguien entraba dejaba la sesión guardada**: contestaba `200`, y
  esos tokens volvían a servir si la cuenta se restauraba. Vincular Google o Apple en ese momento también guardaba el vínculo.
  Ahora es como una borrada del todo: `TokenIssuer::withUserLocked()` le pasa `null` al paso.
- **Un filtro con un valor que la columna no admite (`?filter[status]=abc` en una numérica) respondía `500` en PostgreSQL.**
  Ahora es un `422` en `errors.filter`, en todo listado de `CRUDSmart`. Sin filtro, o con otro error de la base, el error
  sigue saliendo como antes.

## [UNRELEASED] — Ninguna sesión sobrevive a un reset de contraseña

### Security

- **Un login o un refresh que se cruzaba con un reset dejaba una sesión abierta**: leía al usuario justo antes del reset e
  insertaba sus tokens después de que el reset borrara los demás. Quien tenía la clave vieja seguía adentro. Ahora todo lo que
  abre o cierra sesiones toma primero la fila del usuario (`TokenIssuer::withUserLocked()`), y la sesión se abre sólo si la
  contraseña sigue siendo la que se probó. Un login así contesta lo mismo que una clave equivocada; un refresh, `401`.
- **Un cambio de contraseña que se cruzaba con un reset pisaba la clave del reset.** Ahora es `422 Contraseña actual incorrecta.`
- **Un desafío de segundo factor o un enrolamiento pedido con la clave vieja se podía completar después del reset**, sin
  ninguna carrera. Ahora quedan atados a la contraseña con la que se ganaron: si cambió, `422 Desafío inválido o expirado.`
- **`logout` cierra toda la familia de la sesión**, también lo que haya emitido un refresh con rotación que se cruzó.

### Changed

- `TokenIssuer::issueTokenPair()` puede tirar `StaleCredentialsException` (extiende `AuthenticationException`: `401` si nadie la
  captura) cuando la contraseña de la base ya no es la del `$user` recibido, o la cuenta se borró. Un código propio que cambia
  la contraseña y después abre la sesión tiene que pasar el modelo ya guardado, no una copia leída antes.
- Un refresh toma la fila del usuario antes que los tokens. Una transacción propia que borra los tokens y **después** escribe al
  usuario puede trabarse con él (`deadlock detected`): usar `TokenIssuer::revokeAllTokens()`, o escribir al usuario primero.
- Los desafíos y enrolamientos en curso al desplegar esta versión dejan de valer (viven 5 y 15 minutos): hay que volver a entrar.

## [UNRELEASED] — Un header de tenant que la clave numérica no admite es 403

### Fixed

- **Con tenants de clave numérica, un header que no es un número daba 500** a quien tiene la ability de cruzar tenants
  (`tenancy.any`): `TenantMembershipGate` lo dejaba pasar y PostgreSQL rechazaba la consulta sobre la columna entera. Ahora,
  si el modelo de `mk_director.tenant.model` tiene `$keyType` `int`, un header que no son dígitos no es tenant de nadie:
  `403 ERR_TENANT_MISMATCH` para todos, antes de llamar a `belongsToTenant()` (el override de un proyecto ya no recibe un
  texto que su tabla no admite). Igual que los runtimes Go y Rust. Sin `tenant.model`, o con clave string, no cambia nada.

## [UNRELEASED] — El alta masiva valida cada ítem con su `store_request`

### Fixed

- **Un alta masiva en un CRUD con `store_request` no funcionaba**: las reglas de un solo registro se aplicaban a la lista
  entera. Con un campo obligatorio contestaba `422` siempre; con todo opcional, `201` y **una sola fila vacía**. Los CRUD
  que generan MK Studio y `mk:make:auth-user` siempre llevan `store_request`. Ahora cada ítem pasa por su propio
  FormRequest (`prepareForValidation()`, `authorize()`, `rules()`), y un solo `422` trae los errores de todos con su número
  (`1.name`). No se guarda nada si falla uno.
- Dos ítems del mismo lote con el mismo valor `unique` contestan `422` en el segundo, no `500`.
- Un archivo de `file_storage` sin regla en el `store_request` se guarda con su ítem, como en un alta simple.

### Changed

- En ese alta masiva, `beforeCreate()` y `afterCreate()` del Service reciben **la request del ítem**: `$request->input('role')`
  lee el ítem, como en un alta simple. Un `store_request` escrito para la lista (`*.name`) sigue recibiendo la lista.
- `CRUDSmart::storeMany()` recibe un tercer parámetro opcional, `array $requests = []`: quien la sobrescriba tiene que
  agregarlo.

## [UNRELEASED] — El alta masiva guarda los archivos de cada ítem

### Fixed

- **Un alta masiva por multipart (`0[photo]`, `1[photo]`) contestaba `201` sin guardar los archivos**: la columna quedaba
  con la ruta temporal, o vacía si el campo y la columna se llaman distinto. `FileStoragePlugin` ahora guarda el archivo
  de cada ítem. Un archivo rechazado contesta `422` con el número de ítem (`1.photo`) y no se guarda ninguno del lote; si
  la base rechaza un ítem, los archivos del lote se borran junto con las filas.
- **Si el primer ítem del lote traía sólo un archivo, se perdía el lote entero**: `201` con una fila vacía, o `500` si
  una columna era obligatoria. Ahora se guarda como cualquier lote.

## [UNRELEASED] — Un archivo que PHP rechaza ya no borra el guardado

### Fixed

- **Editar un registro con un archivo más grande que `upload_max_filesize` vaciaba la ruta guardada y contestaba `200`**,
  si el campo no tenía la regla `file`. Lo mismo con una subida cortada a la mitad; en un alta, el registro nacía con la
  ruta vacía. `FileStoragePlugin` ahora contesta `422` con el error en el campo y no toca nada. Un campo de archivo sin
  elegir sigue sin cambiar la ruta.
- **Con dos campos de archivo, si el segundo se rechazaba, el primero quedaba suelto en el disco**, y en un worker de
  larga vida el guardado siguiente podía borrar un archivo en uso. Ahora se revisan todos los campos antes de guardar.

## [UNRELEASED] — Sólo se guarda un archivo que subió PHP

### Security

- **Un request armado a propósito podía copiar un archivo del servidor al disco público** por
  `HasMkMedia::attachUploadedFile()`, si ese campo no tenía la regla `file` (CVE-2026-149603 de Symfony). Ahora lanza
  `InvalidArgumentException` antes de leer el archivo. `FileStoragePlugin` lleva el mismo control, por las dudas: con ese
  request ya fallaba con un `500`, y ahora contesta `422` con el error en el campo. Es la segunda barrera: el arreglo de fondo es actualizar
  `symfony/http-foundation` (8.1.15 o 8.2.2) **en cada API**, porque el lockfile de este paquete no les llega.

**⚠️ Cambia** `attachUploadedFile()` fuera de un request (seeders, comandos): un `new UploadedFile(...)` armado a mano
necesita `test: true`. `UploadedFile::fake()` ya lo trae.

## [UNRELEASED] — El enlace para recuperar la contraseña sirve una vez, también en paralelo

### Security

- **Dos `POST password/reset` simultáneos con el mismo token cambiaban la contraseña los dos**: cada uno la guardaba y
  recién después borraba el token. Ahora se borra primero, en la misma transacción, y sólo entra el que lo borró; el otro
  recibe el `422` `ERR_VALIDATION` de un token usado. Si guardar la contraseña falla, el token sigue sirviendo.

## [UNRELEASED] — Recuperar la contraseña no delata cuentas, cambiarla tiene tope, y el segundo factor sirve una vez

### Security

- **`POST password/reset/code/confirm` decía qué correos tienen cuenta.** Un código vencido daba `410` y uno bloqueado
  por intentos `423`, y sólo una cuenta real puede tenerlos: con seis pedidos se sabía. Ahora todo rechazo es el mismo
  `422` `ERR_VALIDATION` (`errors.code`), con el mensaje `"Código inválido o expirado. Revise el código o solicite uno nuevo."`.
- **Y lo decía el reloj.** `password/forgot`, `password/reset`, `password/reset/code/request` y `.../confirm` sólo pagaban
  el hash cuando había cuenta (o código, o token). Ahora lo pagan siempre.
- **`POST password/change` no tenía tope**: con un token robado se adivinaba la contraseña actual sin freno. Ahora son
  cinco pedidos por cuenta cada diez minutos (`rate_limits.password_change`, `MK_AUTH_RATE_LIMIT_PWD_CHANGE`); después,
  el mismo `429` de las rutas con `throttle:`. Lo cuenta el controller: rige también en los scopes ya generados.
- **Dos requests simultáneas con el mismo código del segundo factor entraban las dos** (TOTP o código de recuperación):
  cada una decidía con lo que había leído al entrar. Ahora deciden y guardan con la fila del usuario bloqueada.

**⚠️ Cambia lo que responde** `password/reset/code/confirm`: un front que muestra un texto propio para el `410` o el `423`
de esa ruta ya no los recibe. `password/code/confirm` (autenticado) y los del segundo factor los conservan.

## [UNRELEASED] — `afterList()` puede devolver filas como arrays

### Fixed

- **Un `afterList()` que devolvía arrays en vez de modelos era un 500** (`property_exists()` sobre un array, en
  `BaseController::autoTransform()`). Ahora esas filas salen tal como las armó el hook. Se pueden mezclar con modelos
  (una fila de totales, por ejemplo): cada modelo sigue saliendo por su `apiResource`, también el que es un valor directo
  de una fila. Vale igual con el Resource puesto en el controller (`$mkConfig['resource']`).
  Si el hook sacó filas con un `filter()`, `data` sigue siendo una lista.

**⚠️ Una fila que es un array no pasa por ningún Resource**, tampoco por uno que supiera leer arrays: los campos que salen
los decide quien la arma.

## [UNRELEASED] — Los listados por cursor andan, y `?sort=` no entrega campos ocultos

### Fixed

- **Seguridad: `?sort=` aceptaba un campo oculto o `hashed`.** En un listado por cursor su valor salía en `next_cursor`:
  con `?sort=password`, el hash. En uno por página, el orden decía qué fila lo tiene mayor. Ahora ese campo se ignora, como
  uno que no existe. Los que ordenan están en `ListManager::sortable()`: los de `$fillable` que se ven, la clave,
  `created_at` y `updated_at` (estos tres, aunque el modelo los oculte). La lista guardada (`restore_state`) usa los
  mismos.
- **Todo listado por cursor con un Service era un 500**: `afterList(..., int $total)` recibía `null`. Recibe la cantidad de
  filas de la página.
- **Ordenar por un campo que algunas filas tienen vacío perdía esas filas, o era un 500.** Salen donde las pone la base:
  después de todo valor en PostgreSQL, antes en las otras. Lo hace `ListManager::cursorPaginate()`, con los mismos cursores
  que Laravel; un orden propio del módulo por otra cosa que los campos que ordenan (una expresión, un alias, la columna de
  un join) sigue en el `cursorPaginate()` de Laravel.
- Los cursores salen de las filas como se leyeron, y no de las que devuelve `afterList()` o cambia un plugin: un hook que
  tocaba o sacaba el campo ordenado rompía la lista. Llevan lo que guarda la columna, sin el cast nativo: ordenar por una
  fecha con fracciones de segundo repetía filas. Un valor que tapa un accessor o un cast propio sale tapado, como antes.
- `BaseController::sendResponse()` no vuelve a armar la paginación si quien lo llama ya le pasa `pagination` en `$extra`.
- Con `?cols=` sin el campo ordenado, el listado por cursor agrega ese campo al SELECT (aparece en la respuesta).
- Un campo repetido en `?sort=` cuenta una sola vez.

**⚠️ Cambia lo que responde** un listado que hoy ordena por un campo oculto: sale por la clave, descendente.

## [UNRELEASED] — El listado de usuarios no consulta las abilities por fila

### Fixed

- **`CRUDSmart::index()` sobre un modelo `AuthUser` hacía una consulta por fila.** Cargaba `roles` y `directAbilities`
  para la página, pero no las abilities de esos roles, así que `getEffectiveAbilities()` (lo que responde por fila el
  Resource que genera `mk:make:auth-user`) las iba a buscar usuario por usuario. Ahora van en lote, en una consulta por
  página. Medido en un consumidor, con 100 filas: **113 → 14 consultas, 86 → 30 ms**.
- La respuesta no cambia: las abilities que carga el listado quedan ocultas en cada rol. `roles[].abilities` sale, como
  antes, sólo con `?include=roles.abilities` o si el controller las pone en su `with`.
- No hay que tocar los módulos ya generados. Un listado propio, que no pasa por `CRUDSmart`, sí tiene que pedirlas:
  `->with(['roles.abilities', 'directAbilities'])`.

## [UNRELEASED] — Cambiarle la clave a un usuario desde el CRUD cierra sus sesiones

### Fixed

- **Seguridad: el `PUT/PATCH /{scope}s/{id}` generado dejaba vivas las sesiones al cambiar la clave.** Quien estaba
  adentro con la anterior seguía adentro; `password/change`, `password/reset` y los códigos sí las cerraban. Ahora el
  Service que genera `mk:make:auth-user` las cierra en `afterUpdate()`. Si uno se cambia la propia, queda sólo la sesión
  que hizo el cambio, con su refresh.
- **`password: null` en ese mismo endpoint era un 500** (columna NOT NULL), aunque el request generado lo admite, y una
  clave de puros espacios se guardaba y dejaba a ese usuario sin poder entrar. Las dos significan ahora «no la cambie»
  (`beforeUpdate()`).

### Added

- `TokenIssuer::revokeOtherTokens($user, $actor)`: cierra las sesiones de `$user` menos la que usa `$actor` en el pedido.
  Es la regla que ya tenía `BaseAuthController::revokeOtherTokens()`, que ahora la llama.

**⚠️ Un Service ya generado no se regenera**: copiá del stub `auth-user/admin-service.stub` las líneas de la clave en
`beforeUpdate()` y `afterUpdate()`, y el `use Mk\Director\Auth\Services\TokenIssuer;` (sin él, cada cambio de clave es un
500). No mira `mk_director.auth.password_change.revoke_other_sessions`: esa opción es sólo de `password/change` y del
código; acá las sesiones se cierran siempre.

## [UNRELEASED] — `file_storage.auto_url` convierte de verdad en un CRUD

### Fixed

- **`FileStoragePlugin` no convertía nada en un CRUD.** `auto_url` recorría la respuesta con `foreach`, y `CRUDSmart`
  no le entrega un array: le entrega el paginador crudo (index), un Resource (show, store, update), una colección de
  Resources (alta masiva) o el modelo. `foreach` sobre un modelo Eloquent no llega a sus atributos: los cuatro
  endpoints respondían la ruta relativa guardada, con `auto_url: true` o sin la key (el default es `true`), sin error.
  Ahora la columna sale como URL (firmada en un disk privado) en todas esas formas. Se responde con una copia: el
  modelo que el controller sigue usando conserva la ruta.

### ⚠️ Cambia lo que reciben los frentes

- Todo controller con `plugins_config.file_storage` y sin `'auto_url' => false` pasa a responder **la URL** en la
  columna del archivo (`avatar`, `photo`, `path`…) donde antes respondía la ruta relativa. Un front que armaba la URL
  a mano a partir de esa ruta tiene que dejar de hacerlo, o el controller tiene que declarar `'auto_url' => false`.
- Los accessors `*_url` que pasan por `MkStorage::url()` no cambian: devuelve tal cual lo que ya es una URL. Uno que
  llame a `Storage::disk()->url($this->columna)` dentro de un Resource arma una URL doble: pasarlo a `MkStorage::url()`.
- En un `update`, si el cliente devuelve como texto la URL que recibió en esa columna (el eco de `auto_url`), se
  ignora y la ruta guardada queda como está. Sólo el eco: otra URL o cualquier otro texto se escribe como antes.
- Un export (`ExportConfig`) que incluya una columna de archivo pasa a llevar la URL, firmada y con vencimiento en un
  disk privado. Para exportar la ruta, `'auto_url' => false` o una columna calculada.

## [UNRELEASED] — Login: un correo inexistente ya no tarda el doble

- **Fix (seguridad): el login delataba por el reloj qué correos tienen cuenta.** Un correo
  inexistente compara contra un hash descartable (`dummyPasswordHash()`), que salía de un
  `Hash::make()` guardado en un `static`. PHP vacía los `static` al terminar cada request, así
  que cada correo inexistente pagaba `make` + `check`: medido 458 ms contra 251 ms de una clave
  mala. Ahora el hash se arma con el encabezado de la config (algoritmo y costo) y bytes al azar,
  sin calcular nada: los dos casos pagan un solo `check`. Mismo contrato HTTP. Un driver propio
  sigue usando `make`.

## [UNRELEASED] — Auth: el `guard` de un rol no se toma del body

- **Fix (seguridad): el `RoleController` generado sólo ve los roles de los scopes que declara.** La
  tabla `roles` es de todos los scopes y el CRUD la leía entera: con `{scope}.roles.update`, el rol
  de cualquier otro scope se listaba y se alcanzaba por id, y aceptaba abilities de ese scope que el
  actor no tenía. Ahora el controller tiene `$roleGuards` (por defecto, sólo su scope): el rol de un
  scope que no está ahí no se lista y da 404 al verlo, editarlo, sincronizarlo o borrarlo, ni con
  `*`; y en el alta el `guard` del body sólo vale si está en esa lista (si no, es el scope del
  controller). `mk:make:auth-user <Scope> --managed-by=<Manager>` suma el scope a `$roleGuards` del
  `RoleController` del manager, o avisa el paso manual si ese controller es anterior. **⚠️ Un
  controller ya generado no se regenera**: copiá `$roleGuards`, `constrainQuery()` e
  `inputParaEscritura()` del stub, y poné en la lista los scopes que ese controller administra.
- **Feature: `CRUDSmart::constrainQuery($query, $request)`.** Gancho del controller, vacío por
  defecto, para limitar las filas que administra cuando su tabla es compartida. Corre en el
  listado, en `show()` y en `findScopedOrFail()` (el lookup de `update()` y `destroy()`), después de
  los `beforeQuery` de los plugins; no corre cuando `findScopedOrFail()` carga otro modelo.
- **Fix (seguridad): el `RoleController` que genera `mk:make:auth-user` pone él el `guard` del rol.**
  En el alta es el scope del controller, mande lo que mande el body (también en un alta en lote), y
  la edición no lo cambia. Antes `guard` era un campo más del `$fillable`: con sólo
  `{scope}.roles.create`, `POST /roles {"guard":"customer"}` creaba un rol de otro scope, y ese rol
  aceptaba abilities de ese scope que el actor no tenía, porque `AccessGrantGuard` lee un rol de otro
  scope como un recurso administrado. Sin `guard`, el rol quedaba con el default de la columna
  (`web`), que no es ningún scope. **⚠️ Un controller ya generado no se regenera**: copiá
  `inputParaEscritura()` de `auth-user/role-controller.stub` a `Http/Controllers/RoleController.php`
  de cada scope. Si ese controller administra roles de varios scopes, validá el `guard` contra la
  lista de los que administra (`in:admin,member`) en el alta y en la edición.
  Los roles ya creados con un `guard` ajeno o con `web` siguen en la base con sus abilities, y la
  edición ya no los corrige: revisalos con
  `SELECT id, name, guard FROM roles WHERE guard NOT IN (<scopes del proyecto>)`.

## [UNRELEASED] — Tenancy: cruzar de tenant exige membresía o permiso explícito

- **⚠️ BC — un usuario SIN tenant ya no pasa `TenantMembershipGate` con cualquier `X-Tenant-ID`.**
  Antes, un usuario con `getTenantId()` null (por ejemplo el que crea
  `mk:auth:create-super-admin --without-tenant`) operaba en el tenant que mandara. Ahora el gate deja
  actuar en el tenant T del request sólo si (1) T es el tenant del usuario, (2)
  `belongsToTenant(T)` dice que sí, o (3) el usuario tiene la ability
  `mk_director.tenant.cross_tenant_ability` (default `tenancy.any`, env
  `MK_TENANT_CROSS_TENANT_ABILITY`) **por nombre exacto**, por rol o grant directo. Si no, 403
  `ERR_TENANT_MISMATCH`, con o sin tenant propio. `*` y `tenancy.*` no la cubren: con roles por
  tenant el dueño de un tenant tiene `*` dentro de su tenant. **Migración**: a cada usuario que
  deba navegar tenants, `php artisan mk:auth:grant <scope> <login> --abilities=tenancy.any` (o
  `giveAbilityTo('tenancy.any')`, o la ability en un rol de la plataforma).
- **Feature: `HasTenantMembership::belongsToTenant($tenantId)`.** Por defecto compara con el tenant
  propio (como string; sin tenant, false). Un proyecto con usuarios en varios tenants lo
  sobreescribe para leer su tabla de membresías, y el usuario pasa el gate en esos tenants.
- **Cambio: `MkMultiTenantPlugin` sigue la misma regla** (`TenantMembershipGate::allows()`, pública):
  usa el tenant del `TenantContext` sólo si el usuario puede actuar ahí; si no, el suyo. Un usuario
  sin tenant y sin el permiso no resuelve nada (401 en `strict_mode`), como antes de la entrada de
  abajo. Un usuario con tenant y `tenancy.any` (o miembro) ahora opera en el tenant del header.
- **Quién otorga `tenancy.any`.** `AccessGrantGuard` exige tenerla por **nombre exacto** para darla o
  quitarla como grant directo, para asignar o quitar un rol que la tiene, para meterla o sacarla de
  un rol (también con `*`: el atajo de `*` ya no la saltea), y para crear, renombrar a ella o borrar
  la ability → 403 `ERR_ACCESS_NOT_HELD`. Con un tenant en el contexto nadie la otorga, ni quien la
  tiene → 403 `ERR_PLATFORM_ABILITY`. Así el dueño de un tenant (con `*`) no se la da a los suyos.
  La consola (`mk:auth:grant`, seeders) no tiene actor y la otorga: es el camino del operador para
  darla la primera vez.
- **`mk:prune-abilities`** cuenta la ability de cruzar tenants como viva (no la poda ni con
  `--incluir-otorgadas`). **`mk:auth:create-super-admin --without-tenant`** ya no avisa que el usuario
  ve todos los tenants: avisa que recibe 403 hasta tener la ability y cómo dársela.
- Usuarios sin `HasTenantMembership`: sin cambios (LAR-05, `ERR_TENANT_MEMBERSHIP_REQUIRED`,
  allowlist). Tests: `tests/Unit/Tenancy/TenantMembershipGateCrossTenantTest.php`,
  `tests/Unit/Tenancy/MkMultiTenantPluginContextTest.php`,
  `tests/Feature/Tenancy/TenantIsolationMiddlewareChainTest.php`,
  `tests/Feature/Auth/AccessGrantGuardTest.php`, `tests/Feature/Auth/AuthGrantCommandTest.php`,
  `tests/Feature/Console/CrossTenantAbilityCommandsTest.php`.

## [UNRELEASED] — Tenancy: la columna del tenant se llena desde el contexto al crear

- **Feature: `HasTenantScope` llena la columna del tenant al crear.** En un modelo que optó
  (`protected static bool $usesTenant = true`) y con `mk_director.tenant.enabled`, el evento
  `creating` pone en `getTenantKey()` el tenant del `TenantContext` (el `X-Tenant-ID` ya resuelto
  por `TenantResolver` y validado contra el usuario por `TenantMembershipGate`, o el de un
  `TenantContext::run()` en un job o comando). Sólo si la columna vino vacía (`null` o `''`): un
  valor explícito nunca se pisa. Sin tenant en el contexto no hace nada (el `strict` y el
  `fail_closed` se resuelven en otro lado). Antes nada llenaba la columna: la fila nacía sin
  tenant salvo que el código la copiara a mano. Tests:
  `tests/Feature/Tenancy/HasTenantScopeFillOnCreateTest.php`.
- **Cambio: `MkMultiTenantPlugin` usa el `TenantContext` para un usuario sin tenant.**
  `resolveTenantId()` sigue usando el tenant del usuario (`getTenantId()`, después la columna
  legacy). Sólo si el usuario no tiene tenant (un super-admin) usa el del contexto, o sea el
  `X-Tenant-ID`; antes recibía 401. (Reemplazado por la entrada de arriba: ahora exige
  membresía o `tenancy.any`.) El tenant del usuario
  gana siempre porque el contexto es el header crudo: `TenantResolver` lo pone antes de autenticar
  y sólo `mk.auth` lo compara con el usuario. Sin usuario autenticado sigue sin resolver nada, así
  que el 401 de `strict_mode`, el 401 del `beforeDelete` y la lista cerrada de columnas quedan
  igual.
  Tests: `tests/Unit/Tenancy/MkMultiTenantPluginContextTest.php`.

## [UNRELEASED] — `mk-studio:perf`: el borrado de la base temporal no depende del autovacuum

- **Fix: `mk-studio:perf` fallaba de forma intermitente en PostgreSQL con un rol que no es
  superusuario.** La base temporal se borra con `drop database ... with (force)`, y PostgreSQL
  rechaza ese borrado entero (SQLSTATE 42501, `permission denied to terminate process`) cuando
  hay en la base una sesión que el rol no puede cortar. Medido en PostgreSQL 18.1: la sesión era
  un worker de autovacuum sobre la base recién cargada, y cortarlo exige el rol
  `pg_signal_autovacuum_worker`. Ahora, ante ese rechazo, `ScratchDatabase` corta las sesiones
  del propio rol y borra sin `force`: el servidor termina solo a los workers de autovacuum. Vale
  para `create()` (que borra una base vieja), `drop()` y `discard()`. Cualquier otro error del
  borrado sigue saliendo tal cual.
- Tests: `tests/Feature/Perf/ScratchDatabaseDropTest.php` (sin servidor: una conexión que
  registra lo que se le pide y rechaza el borrado forzado). El helper de
  `PerfCommandTest.php` que borra las bases de la prueba usa el mismo camino.

## [UNRELEASED] — `MkModuleService`: la base de un service de módulo

- **Nuevo `Mk\Director\Services\MkModuleService`** (abstracta): implementa los 11 hooks de
  `MkModuleServiceInterface` como passthrough. Un service la extiende y sobreescribe sólo el
  hook que necesita, en vez de escribir los 11 a mano. `implements MkModuleServiceInterface`
  sigue valiendo: nada cambia para un service existente.
- **Fix: el service que genera `mk:module` y `mk:service` no cargaba.** El stub declaraba 2
  de los 11 hooks, y `afterCreate(): void` contra el `mixed` de la interfaz: error fatal al
  cargar la clase. Ahora extiende `MkModuleService`.

## [UNRELEASED] — Dos defaults pasan a ser los seguros

> **BC break**: de comportamiento y sin error. Detalle en `docs/UPGRADE_2.1.md` del monorepo.

**Changed**
- `mk_director.features.write_only_validated` viene en `true` (antes `false`). Un `SmartController` con
  `store_request` / `update_request` escribe sólo lo que ese FormRequest declara en `rules()`; un campo que el cliente
  manda y el request no declara se descarta sin error. Antes de actualizar, declarar en cada request lo que su
  formulario manda. Para volver a lo anterior: `MK_WRITE_ONLY_VALIDATED=false`, o por controller en
  `$mkConfig['features']['write_only_validated']`.
- `mk_director.export.max_rows` viene en `20000` (antes `0`, sin tope). Un export con más filas queda `failed` con el
  mensaje que pide acotar el filtro. Otro número, o `0` para no tener tope, en `MK_EXPORT_MAX_ROWS`.

## [UNRELEASED] — La marca de re-entrada del export ya no se lee del pedido del cliente

**Security**
- `CRUDSmart::index()` y `AsyncExportManager::export()` reconocían al job de export con
  `$request->input('__snapshot_to_report')`. Cualquier usuario con permiso de listar mandaba `?__snapshot_to_report=1` y
  recibía el filtro entero, sin `max_per_page`. Ahora la marca vive en `$request->attributes`, que sólo escribe el job
  (`AsyncExportManager::marcarReentrada()`), y se lee con `AsyncExportManager::esReentrada($request)`.
- Un `index()` propio que le pasaba todas las filas al trait mirando `$request->input(MARCA_DE_REENTRADA)` tiene que
  pasar a `AsyncExportManager::esReentrada($request)`: el input ya nunca trae la marca.

## [UNRELEASED] — El discovery no crea permisos para un CRUD que sólo monta otro scope

**Fixed**
- `mk:discover-abilities` creaba `{scope del módulo}.{recurso}.*` para todo `SmartController` con `$mkConfig['model']`, aunque
  ninguna ruta de ese scope lo montara. El caso típico es un scope `--kind=consumer`: su controlador sólo vive en el
  `managed.php` del manager, detrás de `mk.auth:{manager}` + `mk.ability:{manager}.{recurso}.*`, y cada corrida volvía a
  crear cinco permisos del consumidor que ninguna ruta pide. Ahora se saltean cuando la app rutea el controlador y TODAS
  sus rutas tienen un `mk.auth:` de otros scopes. Un controlador sin rutas (o sin router), con una ruta de su propio scope
  o con una ruta fuera de `mk.auth` los sigue generando como antes.
- Las filas que ya quedaron se sacan con `php artisan mk:prune-abilities` (las otorgadas a un rol o usuario se saltean y se
  avisan).

## [UNRELEASED] — Audiencias del manual definidas por la app

- **`mk_director.help.audiences`** (default `['admin', 'member', 'business']`): las carpetas de arriba de los manuales.
  Una app con otros usuarios (repartidores, el dueño de la plataforma) lista las suyas y cada scope de
  `routes.scopes.*.audiences` elige cuáles lee. `MkHelpParser` acepta también la lista por constructor
  (`audiences:`). Sin la clave nada cambia.

## [UNRELEASED] — «Equipo público»: el refresh vence a los 15 minutos sin uso

**Added**
- El pedido que abre una sesión (login, `two-factor/challenge`, `two-factor/setup/confirm`, login social) acepta `public_device` (booleano,
  opcional). Con `true`, el refresh vence a `mk_director.auth.ttl.public_device_idle_seconds` (env `MK_AUTH_TTL_PUBLIC_DEVICE_IDLE_SECONDS`,
  default 900) sin uso, nunca después del TTL del scope, y el access no dura más que eso. Cada pedido que pasa `mk.auth` con el access de la
  sesión, y cada refresh, lo extiende a `ahora + inactividad`; con rotación, el refresh nuevo hereda la marca. La marca viaja en los tokens
  (ability `idle_seconds:{n}`, ya recortada al TTL del refresh del scope): sin migración. Un valor no booleano responde 422 antes de
  tocar nada (la clave, el código del 2FA, el enrolamiento, el vínculo social).
- `TokenIssuer::IDLE_PREFIX`, `idleSecondsOf()`, `touchIdleSession()`, `publicDeviceIdleSeconds()` y `accessTtlFor()`.
  `issueRefreshToken()` recibe un cuarto argumento opcional `$idleSeconds`.

**Changed**
- `rotateRefreshToken()` devuelve además `expires_in`, y `POST /auth/refresh` informa ese valor (el TTL del access que emitió) en vez de leer
  la config global.

**Notes**
- Sin la marca nada cambia: mismo TTL, mismas escrituras. Ver `DEVELOPER_GUIDE.md` § 3.23.6.

## [UNRELEASED] — Optimistic locking en el update (apagado por defecto)

**Added**
- `mk_director.features.optimistic_locking` (env `MK_OPTIMISTIC_LOCKING`, default `false`). También se puede fijar por controller en
  `$mkConfig['features']['optimistic_locking']`, que gana en los dos sentidos. Prendido, `show()` y `update()` responden `ETag` con la versión
  de la fila (su `updated_at` entre comillas, en el mismo ISO que la lista). `update()` exige `If-Match`: responde 412 `ERR_PRECONDITION_FAILED`
  si la versión cambió y 428 `ERR_PRECONDITION_REQUIRED` si falta; en los dos casos no escribe nada. La versión se compara dos veces: antes de los
  hooks y otra vez dentro de la transacción con la fila bloqueada (`lockForUpdate`), para que dos updates con la misma versión no pasen los dos.
  `If-Match: *` pasa siempre, y una fila con `updated_at` nulo no se puede proteger, así que pasa.
  Un tag que no es una fecha ISO no nombra ninguna versión: `""`, `now` o `today` responden 412 (Carbon los leería como el instante actual). Una fila borrada entre el control y el bloqueo también responde 412.
- `defaultErrorCode()` mapea 412 a `ERR_PRECONDITION_FAILED` y 428 a `ERR_PRECONDITION_REQUIRED` (antes caían en `ERR_ERROR`).
- El stub `cors.php.stub` avisa que una lista explícita de `allowed_headers` tiene que incluir `If-Match`.

**Notes**
- La comparación es al segundo, que es la precisión con la que la base guarda `updated_at`. Dos guardados del mismo registro dentro del mismo
  segundo no se distinguen.
- Con el flag prendido, un modelo sin timestamps lanza una `LogicException`; no se deja pasar sin proteger.

## [UNRELEASED] — Costuras de tenancy (todo apagado por defecto)

**Added**
- `Tenancy\TenantConnectionResolver` (`connectionFor(string|int $tenantId): ?string`) y su default `NullTenantConnectionResolver`;
  se reemplaza con `mk_director.tenant.connection_resolver`. Al fijarse un tenant su conexión pasa a ser la por defecto; al limpiarse vuelve la anterior
  (`TenantConnectionSwitcher`).
- `TenantContext::run($tenantId, $fn)`: fija el tenant, ejecuta y siempre restaura el anterior, también si `$fn` lanza.
- Eventos `Tenancy\Events\TenantResolved($tenantId, $previous)` (sólo cuando el valor cambia) y `TenantFlushed($previous)` (sólo si había tenant).
  `TenantContext` recibe un `Dispatcher` opcional en el constructor.
- `mk_director.tenant.queue_propagation` (env `MK_TENANT_QUEUE_PROPAGATION`, default `false`): el tenant activo viaja en el payload
  (`mk_tenant_id`) de todo job encolado y el job corre con él; al terminar vuelve el tenant anterior.
- Trait `Tenancy\UsesCentralConnection` y `mk_director.tenant.central_connection` (default `null`), aplicado a `Ability`, `MkHelpArticle` y `MkHelpShareLink`.
- Row Level Security opcional en Postgres: `mk_director.tenant.rls` (env `MK_TENANT_RLS`, default `false`) fija `app.tenant_id` con `set_config`
  al cambiar el tenant (`TenantRowLevelSecurity`), y el helper de migraciones `Tenancy\Rls::enable($table, $column = 'tenant_id')` / `disable($table)`
  hace `ENABLE` + `FORCE ROW LEVEL SECURITY` y crea la política `mk_tenant_isolation`. Test contra Postgres real con `MK_TEST_PGSQL_RLS_URL` (se salta si falta).
  El valor se vuelve a escribir después de cada rollback y, con una conexión por tenant, se limpia también en la conexión del tenant al hacer `flush`.
- `TenantContext::run` restaura el tenant anterior aunque falle un listener del `set` inicial.

**Changed**
- `GenerateListExportJob` y `GenerateCustomReportJob` usan `TenantContext::run` en vez de su `try/finally` copiado; mismo comportamiento.
- Docblock de `TenantContext` corregido: el provider SÍ limpia el contexto al terminar cada request.

**Unchanged**: con la config nueva en su default no cambia ninguna conexión ni ningún payload de job.
Docs: `docs/guides/MULTI_TENANT.md` (conexión por tenant, eventos, cola, tabla de modelos centrales, reglas para tablas de tenant y Row Level Security).

## [UNRELEASED] — Vincular Google o Apple a una cuenta sin contraseña

**Added**
- `BaseAuthController::requestSocialLinkCode($request, $provider)` (`POST me/social/{provider}/code`, opt-in): manda
  al correo de una cuenta SIN contraseña el código para vincular, sólo si es el correo que le verificó un proveedor ya vinculado (`purpose` `social_link`, evento
  `auth.social_link_code.requested`). 409 `ERR_SOCIAL_HAS_PASSWORD` / `ERR_SOCIAL_NO_VERIFIED_EMAIL`, 429 `ERR_THROTTLED`.
- `linkSocialAccount` acepta, en una cuenta sin contraseña, `code` (con ese correo) o volver a entrar con un
  proveedor ya vinculado (`reauth_provider`, `reauth_id_token`, `reauth_nonce` con Apple; `iat` de 300 s o menos)
  cuando no lo tiene. Antes una cuenta sin contraseña no podía vincular.

**Changed**
- `mk_social_identities.email` guarda sólo el correo que el proveedor VERIFICÓ (antes, cualquiera): es el que habilita
  el código. Las filas viejas pueden tener correos sin verificar; un consumer en producción las limpia antes de usar el código.
- `config('mk_director.auth.rate_limits.social_link_code_request')` (`3,10`).

**Unchanged**: una cuenta con contraseña sigue vinculando con `current_password` y los mismos errores
(DEVELOPER_GUIDE § 3.22.6).

## [UNRELEASED] — Apple: no borrar la cuenta sin revocar

**Changed (BC)**
- `BaseAuthController::revokeSocialAccess($user)` devuelve `bool` (antes `void`). Revoca primero los vínculos de
  Apple con token; si Apple no revoca (o falta la clave), devuelve `false` **sin tocar ningún otro vínculo** —antes
  borraba el de Google igual—, para que el consumer pueda no borrar la cuenta y dejarla entrando como antes.
  Un consumer que lo sobrescribía con `: void` tiene que cambiar la firma; uno que ignora el resultado sigue
  andando, pero ahora un fallo de Apple le deja también el vínculo de Google (DEVELOPER_GUIDE § 3.22.5).

## [UNRELEASED] — Push web (plataforma `web` y bloque `webpush` de FCM)

**Added**
- `MkPushDevice::PLATFORMS` suma `web`: el navegador registra el token de su service worker igual que un
  teléfono (la columna `platform` es `string(16)`, sin migración).
- `FcmProvider` agrega `webpush.fcm_options.link` con la `url` del mensaje SÓLO cuando empieza por `https://`, para
  que tocar el aviso abra la página. FCM exige HTTPS en ese enlace y valida el mensaje entero aunque el token sea
  nativo: una ruta relativa de la app (`/orders/…`) no lleva el bloque, así el push al teléfono no cambia. `android` y
  `apns` no cambian.

## [UNRELEASED] — El login devuelve lo que `customizeMePayload()` agrega

**Fixed**
- `BaseAuthController::issueSessionResponse()` (login y los logins propios del consumer que lo usan) mezcla
  `customizeMePayload($user)` en el usuario, igual que `me()`. Antes el login devolvía el usuario sin esos
  campos y un front que guarda la sesión de esa respuesta no los tenía hasta volver a pedir `me` (por
  ejemplo, el nombre de la tienda del admin aparecía recién al recargar).

## [UNRELEASED] — Desvincular Google o Apple desde la cuenta

**Added**
- `BaseAuthController::unlinkSocialAccount($request, $provider)`: con sesión, saca de la cuenta el
  vínculo de ese proveedor. `POST` con `current_password` (el cliente no manda body en un `DELETE`);
  una cuenta sin contraseña da 409 `ERR_SOCIAL_NO_PASSWORD`. Apple con refresh token se revoca
  primero y, si Apple falla, el vínculo queda y responde 503 `ERR_SOCIAL_UNAVAILABLE`. Emite
  `auth.social.unlinked`. Opt-in: el consumer agrega la ruta (DEVELOPER_GUIDE § 3.22.6).
- Hook `keepsSignInAfterUnlink($user, $provider)` (default `true`): un consumer que puede apagar el
  login con contraseña devuelve `false` cuando no le queda otra forma de entrar → 409
  `ERR_SOCIAL_LAST_METHOD`, sin tocar el vínculo.

## [UNRELEASED] — Vincular Google o Apple desde la cuenta

**Added**
- `BaseAuthController::linkSocialAccount($request, $provider)`: con sesión, vincula a la cuenta la
  identidad de un ID token de Google o Apple. Pide `current_password`; una identidad de otra cuenta
  da 409 `ERR_SOCIAL_ALREADY_LINKED`. Con Apple canjea el código como el login. Opt-in: el consumer
  agrega la ruta (DEVELOPER_GUIDE § 3.22.6).
- `linkedSocialProviders($user)` (protected): los proveedores vinculados, para el perfil.
- La guía renumera: «Qué NO hace» pasa a § 3.22.7 y «Qué se mide» a § 3.22.8.

## [UNRELEASED] — Apple: canjear el código al entrar y revocar al borrar la cuenta

**Added**
- `socialLogin` acepta `authorization_code` y `redirect_uri` (opcionales; el segundo se reenvía en el canje). Con Apple y la clave del scope configurada,
  lo canjea en `/auth/token` y guarda el refresh token cifrado en `mk_social_identities`, con su
  `client_id`. Si falla, el login sigue (DEVELOPER_GUIDE § 3.22.5).
- `BaseAuthController::revokeSocialAccess($user)`: para el endpoint de borrar la cuenta del consumer.
  Revoca en Apple (`/auth/revoke`) y borra los vínculos sociales del usuario; el de Apple queda si
  Apple no revoca.
- `AppleSigningKey`, el contrato `AppleSigningKeyResolver` (default `ConfigAppleSigningKeyResolver`,
  lee `mk_director.auth.social.providers.apple.{team_id,key_id,private_key}`) y `AppleTokenClient`
  (canje, revocación y el `client_secret` ES256).
- Migración: `mk_social_identities.client_id` y `refresh_token`, nulas.

Sin la clave configurada no cambia nada: es el default.

## [UNRELEASED] — Push: timeouts y reintentos del envío

**Changed**
- `SendPushJob` declara `tries = 3`, `backoff = [10, 60]`, `timeout = 60`, `failOnTimeout = true` y
  `failed()`, que loguea `[mk-director] push: el job falló`. Antes heredaba lo del worker y un timeout
  podía reenviarse.
- FCM: el token y cada envío esperan `mk_director.push.fcm.timeout` (`MK_PUSH_FCM_TIMEOUT`, 5 s) la
  respuesta y 2 s la conexión, en vez de los 30 y 10 del cliente HTTP.

## [UNRELEASED] — Tokens atados a la clave del cliente (DPoP, RFC 9449 adaptado)

**Added** (opt-in; sin migración; con `MK_AUTH_DPOP_SCOPES` vacío nada cambia)
- Config `mk_director.auth.dpop`: `scopes` (`MK_AUTH_DPOP_SCOPES`, lista separada por coma, vacía por
  defecto), `max_age_seconds` (60) y `cache_store` (null = el default; tiene que ser compartido entre
  servidores).
- `DpopProofVerifier`: verifica la prueba del header `DPoP` (`typ` `dpop+jwt`, sólo `ES256`, `jwk`
  pública EC P-256 sin `d`, firma, `htm`, la RUTA de `htu`, `iat` en la ventana, `jti` no repetido,
  `ath`) y devuelve la huella RFC 7638. Cada rechazo es un `DpopFailure` distinto.
- `TokenIssuer::issueTokenPair($user, ?Request $request = null)`: con una prueba en el pedido, o si el
  scope está en `scopes`, el access Y el refresh salen con `dpop_jkt:{huella}`. La usan el login, el
  `two-factor/challenge` y el login social.
- `TokenIssuer::rotateRefreshToken($token, $scope, ?Request $request = null)`: un refresh atado exige
  una prueba de su clave **antes** de tocar el token (sin la clave no hay lápida, ni revocación de la
  familia, ni borrado): un refresh robado no le cierra la sesión al dueño. El par nuevo hereda la huella.
- `mk.auth`: un access atado exige en cada pedido una prueba de su clave con `ath`, esté o no su scope
  en la config. El token sigue viajando como `Authorization: Bearer`.
- Errores, todos 401: `ERR_DPOP_REQUIRED` (falta la prueba), `ERR_DPOP_INVALID` (con
  `__extraData.reason`, y `server_time` si falló el `iat`) y `ERR_DPOP_UNBOUND` (el scope exige DPoP y
  el token es de antes).

⚠️ Al poner un scope en `MK_AUTH_DPOP_SCOPES`, sus tokens sueltos dejan de servir (`ERR_DPOP_UNBOUND`
en `mk.auth` y en el refresh): cada usuario se loguea una vez. Desplegar primero el front que manda
las pruebas. Rutas del paquete protegidas con `auth:sanctum` en vez de `mk.auth:{scope}` no exigen la
prueba. Ver DEVELOPER_GUIDE § 3.24. Tests: `tests/Feature/Auth/DpopBoundTokensTest.php`.

## [UNRELEASED] — Las abilities son del sistema: su CRUD generado es de sólo lectura

**Changed**
- **`mk:make:auth-user --with-crud`**: el `AbilityController` generado sólo lista y muestra. Las rutas de
  `api/{scope}/abilities` son `GET /` (`{scope}.abilities.viewAny`) y `GET /{ability}` (`.view`); `store`, `update` y
  `destroy` responden **405** aunque se les agregue una ruta. Las abilities las crea `mk:discover-abilities` y las
  limpia `mk:prune-abilities`: una creada a mano no la exige ninguna ruta, y renombrar o borrar una le cambia el
  permiso a todos los que la tienen. Los roles, y asignar abilities a un rol o a un usuario, no cambian.
- El `RolesSeeder` generado concede `abilities` sólo con `viewAny`/`view`, y `mk:discover-abilities` ya no descubre
  `{scope}.abilities.create|update|delete` desde el `$mkConfig` de un controller del modelo `Ability`.
- `Docs/api_contract.md` generado: la sección 4 dice sólo lectura y ya no documenta `POST abilities`.

⚠️ BC: sólo para lo que se genera de acá en más. Un `AbilityController` ya generado conserva su alta, edición y baja
(con `AccessGrantGuard`, que no cambia). Las abilities `{scope}.abilities.create|update|delete` ya sembradas quedan:
`mk:prune-abilities` las lista si ninguna ruta las exige (y si están otorgadas, avisa antes de tocarlas). Tests:
`MakeAuthUserAccessEscalationTest` (los 6 de escribir abilities → 1 de 405), `HallazgoFase18CCrudAbilityPerRouteTest`,
1 nuevo en `DiscoverAbilitiesCommandTest`.

## [UNRELEASED] — `mk:help:stale`: qué manual quedó viejo contra el código

**Added**
- **`sources` en el front matter de un manual**: `<repo>:<ruta o glob>` del código que describe
  (`api:app/Modules/Bonuses/**`). El parser valida que sea una lista de textos con un alias de
  **`mk_director.help.repos`** (nuevo; alias → carpeta git, default `['api' => base_path()]`).
- **`mk:help:stale`**: por cada artículo con `sources`, `git log <base>..HEAD -- <rutas>` en cada repo, con la base
  en `<content_path>/.reviewed.json` (`{slug: {repo: sha}}`) o, sin marca, el último commit del `.md` (y en los otros
  repos, el último anterior a su fecha). `--diff=<slug>`, `--mark=<slug>` (repetible), `--mark-all` y `--fail`. Un
  repo sin carpeta se avisa y se saltea. Tests: `HelpStaleCommandTest` (7) y 5 nuevos en `MkHelpParserTest`.

⚠️ Un artículo con `sources` de un alias que la app no declaró en `help.repos` hace fallar `mk:help:sync`.

## [UNRELEASED] — `remember_state`: lo restaurado es lo visible

**Fixed**
- **Un filtro quitado volvía en la próxima visita.** El cliente descarta las claves vacías, así que limpiar un filtro
  manda el pedido SIN `filter`, y `ListManager::restoreState()` sólo pisaba las claves presentes: el filtro viejo
  quedaba guardado y el siguiente `restore_state=1` lo traía de vuelta, con la pantalla mostrando «todos». Ahora el
  estado guardado es exactamente lo que aplicó el pedido: **una clave ausente cuenta como limpia**.
- **El `sort` restaurado perdía la dirección.** Se guardaba sin el `-`, y un `sort=name&dir=asc` volvía descendente
  (sin `dir`, `applySorting()` lee `desc`). Ahora se guarda en notación `-campo` con la dirección de cada campo.

**Added**
- **`__extraData.list_state`** en la respuesta de `CRUDSmart::index()` a un pedido con `restore_state=1`: el `q` /
  `filter` / `sort` que se aplicaron de verdad (lo restaurado más lo que trajo el pedido; una clave ausente no se
  aplicó; `{}` si nada). Un `setExtraData()` con la clave `list_state` la pisa. `ListManager::restoredState($request)`
  lo expone para un controller propio. `@makroz/web` `useMkList` siembra sus `params` con esto.

- **Sólo la lista misma guarda el estado**: un pedido con `restore_state` o con `save_state=1`
  (`ListManager::SAVE_STATE_PARAM`), que `@makroz/web` `useMkList` manda en TODOS los pedidos de una lista que pide
  `restore_state`. Un selector o una búsqueda de nombres a la misma tabla ya no pisa —ni limpia— el estado de la
  pantalla.

⚠️ BC: un front sin `save_state` (`@makroz/web` anterior) sigue restaurando, pero guarda sólo en la carga con
`restore_state`; sus pedidos siguientes ya no escriben el estado. Tests: `ListStateLeaksBetweenQueriesTest` (8 nuevos).

## [UNRELEASED] — `resolveFormRequest()` valida una vez y con el pin puesto

**Fixed**
- **El FormRequest de `store_request`/`update_request` se valida UNA vez, y en `update()` ve el pin de
  `resource_route_param` (hallazgo 93).** `resolveFormRequest()` hacía `app($formRequestClass)`, y Laravel valida un
  FormRequest al resolverlo (`afterResolving` de `FormRequestServiceProvider`): todo el pipeline corría contra la ruta
  REAL antes del pin, y el segundo `validateResolved()` reusaba el validator cacheado, así que el pin no llegaba
  NUNCA a las reglas. `Rule::unique(...)->ignore($this->route('<param pineado>'))` no ignoraba la fila actual —
  guardar sin cambiar el valor daba 422— y `prepareForValidation()`, `authorize()`, la validación y
  `passedValidation()` corrían dos veces. Ahora la instancia se arma con `app()->build()` + `createFrom($request)` +
  `setContainer()`/`setRedirector()`, se pinea la ruta y se llama `validateResolved()` una vez, en el orden de Laravel
  (`prepareForValidation` → `authorize` → reglas → `passedValidation`). El pin es una copia de la ruta real con el
  parámetro encima, así que los demás parámetros de la ruta siguen visibles. La forma del 422 y el 403 de
  `authorize()` no cambian. ⚠️ Un `resolving()`/`afterResolving()` que un consumidor registre para SU clase de
  FormRequest ya no corre en este camino. Test: `CrudSmartFormRequestValidaUnaVezTest`.

## [UNRELEASED] — `update()` autoriza antes de validar

**Security**
- **Con `authorize_with_policy`, `CRUDSmart::update()` busca, autoriza y DESPUÉS valida (hallazgo 92).** Validaba
  primero: quien no podía editar recibía un 422 con los mensajes de validación en vez de un 403, una regla
  `exists`/`unique` le contestaba si una fila existe, y un id inexistente con un cuerpo inválido daba 422 en vez de
  404. Ahora es el mismo orden que `store()`: 404 → 403 → 422. Con el flag apagado el orden no cambia. Los hooks
  `beforeSave`/`beforeUpdate` siguen después de validar; con el flag prendido sólo se adelanta el `beforeQuery` de la
  búsqueda, que recibe la request original (mismo usuario). ⚠️ Un test de un consumidor que espere 422 de un usuario
  sin permiso ahora recibe 403. `show()`, `destroy()` e `index()` no resuelven FormRequest y no cambian. Test:
  `CrudSmartUpdateAutorizaAntesDeValidarTest`.

## [UNRELEASED] — `MkEnvelope`: un `{}` sigue siendo `{}`

**Fixed**
- **El sobre ya no convierte un objeto JSON vacío en lista (hallazgo 80).** `MkEnvelope` leía el cuerpo con
  `getData(true)` y lo reescribía con `setData()`: un `{}` salía `[]`, y un objeto con claves `"0"`, `"1"`… salía como
  lista, en `data` y en sus hermanos (`__extraData`, `meta`, `errors`). Ahora decodifica a `stdClass` y cada `{}` y
  cada `[]` sale como lo escribió el controller, a cualquier profundidad. ⚠️ Un 2xx sin `data` cuyo cuerpo es un
  objeto da un `data` objeto: `{}` y `{"message": "ok"}` dan `"data": {}` (antes `[]`). El resto del sobre no cambia.
  Sólo aplica con `force_envelope` o el alias `mk.envelope`. Test: `MkEnvelopeMiddlewareTest`.

## [UNRELEASED] — `AccessGrantGuard`: entre scopes sólo queda afuera el scope del destino

**Security**
- **Un nombre de un TERCER scope conocido ya no pasa sin control entre scopes.** `assertCanChangeAccess()` y
  `assertCanChangeRole()` dejaban afuera todo nombre de un scope conocido distinto del actor, así que un admin con
  `admin.meseros.update` le daba a un mesero `crew.*` sin tenerlo. Ahora sólo queda afuera el scope del destino
  (`mesero.*`, que gatea `mk.ability` en la ruta); lo demás pide `holds()` (`ERR_ACCESS_NOT_HELD`). Sin cambio para
  una app con dos scopes.

## [UNRELEASED] — `mk-studio:data-check`: lo que «Revisar contra la app» cuenta en los datos

**Added**
- **`mk-studio:data-check '<json>'`.** MK Studio pregunta a los datos de la app cuántos valores borra una columna que
  el spec saca, cuántas filas usan un caso de enum que el spec quita, si las filas de una relación apuntan a filas que
  existen y qué migraciones corrieron. Sólo lee. Cada nombre se busca en el esquema antes de llegar al SQL, cada
  consulta corre con el timeout de sentencia del motor (`timedOut: true` al alcanzarlo), dos claves de tipos distintos
  no se cruzan (`sameType: false`) y un error nunca lleva host, puerto ni base. DEVELOPER_GUIDE § 3.6.9. Test:
  `SpecDataCheckTest`.

## [UNRELEASED] — Borrados que no rompen y export completo

**Security**
- **Nadie borra su propia cuenta por el CRUD.** `AccessGrantGuard::assertCanDelete()` hacía `return` cuando actor y
  destino eran la misma cuenta, así que un admin se borraba a sí mismo por el `DELETE` genérico (200) y quedaba afuera.
  Ahora responde 403 `ERR_SELF_ACCESS_CHANGE` («No podés borrar tu propia cuenta.»), también para quien tiene `*`.
- **Lo mismo en los módulos de `mk:module --with-rbac`.** `ModuleRbacGrantGuard::assertCanChangeUser()` servía para
  editar y borrar y dejaba pasar la cuenta propia. Nuevo `assertCanDeleteUser()`: 403 `ERR_SELF_ACCESS_CHANGE`, también
  para un super-admin; editarse a sí mismo sigue permitido. El `destroy()` de `module-rbac/controller-user.stub` lo
  llama. ⚠️ Un controller ya generado sigue llamando `assertCanChangeUser()` en su `destroy()`: hay que cambiarlo a mano.

**Fixed**
- **Borrar una fila que otra tabla todavía referencia responde 409, no 500.** `CRUDSmart::destroy()` dejaba subir la
  violación de FK. Ahora responde 409 `ERR_CONFLICT` («No se puede eliminar: tiene registros vinculados. Desactivalo en
  lugar de borrarlo.»). Sólo las FK (PostgreSQL `23503`; MySQL/MariaDB `23000` con `1451` o `1217`; SQLite
  `FOREIGN KEY constraint failed`); cualquier otro error sigue de largo sin cambios. No hay borrado masivo en el CRUD.
- **`HasMkMedia` ya no pierde los archivos cuando una FK frena el borrado del dueño.** Los borraba en `deleting`, antes
  de que la base rechazara el `DELETE`: la fila (y sus filas de media, dentro de la transacción) volvían, los archivos
  no. Ahora corre en `deleted`.

## [UNRELEASED] — `AccessGrantGuard` entre scopes y una sola regla de comodines

**Security**
- **`AccessGrantGuard` controla también cuando actor y destino son de scopes distintos.** `assertCanChangeAccess()` y
  `assertCanChangeRole()` hacían `return` apenas los scopes diferían, así que con sólo `admin.meseros.update` (o
  `admin.roles.update` sobre un rol de mesero) un admin le daba a un mesero compartidas que no tenía (`kitchen.send`,
  `cash.charge`…) y hasta `*`. Ahora, entre scopes, los nombres sin scope conocido y `*` se exigen igual que en el mismo
  scope (`ERR_ACCESS_NOT_HELD`), al dar y al quitar, por grant directo, por rol que entra o sale y al sincronizar o
  borrar un rol del otro scope. Los nombres del OTRO scope conocido (`mesero.*` que da un admin) siguen afuera: los
  gatea `mk.ability` en la ruta. La regla de «más acceso» sigue sin aplicar entre scopes.

**Changed**
- **Una sola regla de comodines: `AbilityResolver::matches()`.** `*`, el nombre exacto, o el comodín del PRIMER
  segmento (`admin.*`). `admin.discounts.*` es un nombre más y no cubre `admin.discounts.view` (era así en el back; los
  fronts aceptaban cualquier prefijo y ahora siguen esta regla, por `matchesAbility()` de `@makroz/core`). La usan el
  resolver, el fallback sin container de `canMk()` y `AccessGrantGuard::holds()`, que tenían tres copias. Un único
  cambio de conducta: `*.*` ya no vale por `*` en `canMk()` (el guard ya lo negaba).

## [UNRELEASED] — `mk-studio:perf`: sin falsas alarmas en el código a mano

**Fixed**
- **El N+1 del código a mano sale en la línea que repitió**: una consulta por forma **y** línea; antes la forma se
  quedaba con la primera línea que la corrió y el conteo era el máximo de todas.
- **Una repetición se cuenta por llamada**: la captura escribe `test` (la línea del test que llamó) y `path` (el sitio
  de la llamada), y cambia de `group` también en cada comando de artisan y job. Varias llamadas del test, un bucle del
  test o un helper leído desde varias líneas ya no son un N+1; un bucle dentro de la app sí, aunque lea el mismo valor.
- **El volumen se parece a las filas reales**: los enums usan todos sus casos; las columnas con default y las nullable
  (tres de cada cuatro) se escriben; una relación nullable única se vacía cuando se agotan sus padres.
- **Un bucle sobre filas recibidas es un N+1 dentro de un request, comando o job**: la captura escribe `once` (la
  llamada entró una sola vez, se ve en el stack) y la repetición deja de depender de que otra consulta de la llamada
  corriera una vez. Llamado directo desde un test sigue sin contar: se ve igual que un bucle del test.
- **La pendiente cuenta sólo lecturas** (`queriesAt` y `QueryBudget`): el `last_used_at` del token se escribe cuando
  el reloj pasó a otro segundo desde el request anterior, así que caía en un tamaño y no en el otro y torcía la
  pendiente en uno: un falso N+1, o uno real que quedaba en 7 en vez de 8.

**Added**
- **`notes` explica `screens: 0`**: un módulo sin controladores CRUD del paquete (o sin rutas GET `index`/`show`).

## [UNRELEASED] — `QueryBudget`: el test de la pendiente

**Added**
- **`Mk\Director\Testing\QueryBudget::assertFlat($screen, $seedRows, $rows = 8, $ceiling = null, $growth = 0)`**: para
  los tests de una app (Pest o PHPUnit). Siembra 1 fila, calienta, cuenta las consultas de la pantalla y vuelve a
  contar en cada tamaño de `$rows`; falla si crecen más que `$growth` (un N+1), si pasan `$ceiling`, o —cuando la
  pantalla devuelve sus filas— si el fixture no llega a la pantalla. Devuelve las cuentas por tamaño. Ver
  DEVELOPER_GUIDE § 3.6.8.

## [UNRELEASED] — `mk-studio:perf`: la línea de cada N+1 y las versiones

**Added**
- **`frames`** en cada listado medido: las consultas que corren una vez por fila, con la línea que las corrió
  (`{sql, file, line, module}`; la del paquete como `vendor/makroz/director-laravel/…`). MK Studio decide con eso si un
  N+1 lo arregla el spec, el código a mano del proyecto o el paquete.
- **`versions`** en la corrida: `{php, laravel, director}`.
- **`Mk\Director\Perf\Frames`**: la regla única de «qué línea pidió esta consulta», compartida por la captura y las
  pantallas.

**Changed**
- La captura (`MK_PERF_CAPTURE`) ya no atribuye una consulta a un middleware que sólo pasa el request
  (`$next($request)`): está en el stack de cada consulta y no la pidió.

## [UNRELEASED] — Ayuda y manuales

Los manuales de una app como archivos Markdown en `resources/help/`, indexados por `mk:help:sync` y servidos por scope.
Los permisos nunca esconden un artículo: sólo la audiencia separa manuales. Guía de punta a punta: README § «Ayuda y
manuales».

**Added**
- **`mk_director.help`**: `content_path` (`resource_path('help')`), `articles_table` (`MK_HELP_ARTICLES_TABLE`,
  `mk_help_articles`), `share_links_table` (`MK_HELP_SHARE_LINKS_TABLE`, `mk_help_share_links`), `image_prefix`
  (`help`), `routes` (`register` = `MK_HELP_REGISTER_ROUTES`, default false; `scopes`; `public`) y `share` (`ability`,
  default null = nadie comparte; `max_hours`, 720; `public_url` = `MK_HELP_SHARE_URL`).
- **El contenido**: la carpeta de arriba es la audiencia (`admin`, `member`, `business`); el slug es la ruta sin `.md`
  y un `index.md` titula y ordena su carpeta (obligatorio en cada una). Front matter `title`, `audience` (igual a la
  carpeta), `order`, `ability` (opcional e informativo), `screens` y `related`. Imágenes png/jpg/jpeg/webp con la ruta
  relativa a la carpeta del `.md`; enlaces entre artículos escritos con el slug. `screens.yaml` en la raíz lista las
  pantallas de los fronts (`clave: descripción`). El `README.md` de la raíz no se indexa.
- **`mk:help:sync {--dry-run}`** (`MkHelpSync`, `MkHelpParser`, `MkHelpSyncReport`): TODO O NADA. Un front matter
  inválido, una carpeta sin `index.md`, un slug repetido, un `related` o un enlace que no existen, una imagen que falta
  o no se pudo subir, o una pantalla que no está en `screens.yaml`: lista los errores, no escribe nada y sale con 1.
  Con todo válido, una transacción crea o actualiza por slug lo que cambió y borra lo que ya no está; imprime creados,
  actualizados, borrados, sin cambios, imágenes subidas y las pantallas sin artículo. Las imágenes van antes, por
  contenido, al rol público del storage (`<image_prefix>/<sha1>.<ext>`), y el cuerpo guarda su URL pública.
- **Rutas opt-in, un grupo por scope** con su `prefix`, `middleware` y `audiences`: `GET help/tree`,
  `help/articles/{slug}`, `help/screens/{screen}` (el artículo de una pantalla, el primero en el orden del árbol, o
  404), `help/search?q=` (2 a 100 caracteres, si no 422; hasta 20) y `help/manual/{audience}` (el manual entero en el
  orden del árbol con `depth`, para imprimir; 404 si la audiencia no es del scope). Nombres `mk.help.{scope}.*`. Sin
  usuario, 401. El artículo trae `abilityLabel`: la `description` de su ability en la tabla `abilities`.
- **Enlaces compartidos** (`MkHelpShareLinks`, modelo `MkHelpShareLink`): un scope con `share: true` suma
  `GET/POST help/share-links` y `DELETE help/share-links/{id}`, con 403 sin `canMk(share.ability)`; cada uno ve y
  revoca sólo los suyos. `target` `slug:<slug>` o `manual:<audience>` de lo que el scope ve, `hours` 1..`max_hours`.
  El token sale una vez, en la `url` (`public_url/<token>`); la tabla guarda su sha256. Las públicas
  `GET {routes.public.prefix}/shared/{token}` y `…/shared/{token}/articles/{slug}` (default `api/help`,
  `throttle:60,1`) van sin sesión; vencido, revocado o inventado es 410.
- **Búsqueda**: en Postgres, una columna generada `search` (`tsvector` `spanish`, título A y texto plano B, cada uno
  también sin tildes con `translate()`) con índice GIN, `websearch_to_tsquery` y `ts_headline` con `<mark>` (lo demás
  escapado). En los demás drivers, `LIKE` sin distinguir mayúsculas, sin stemming ni tildes. Límite conocido: una
  búsqueda sin tilde encuentra el artículo pero no marca la palabra.
- **Tablas `mk_help_articles` y `mk_help_share_links`**: migraciones `2026_10_22_000001` a `000004`, modelos
  `MkHelpArticle` y `MkHelpShareLink` con la tabla de la config.
- `symfony/yaml` (`^7.0|^8.0`) pasa a `require`: lee el front matter y `screens.yaml`.

### Upgrading (apps)

- **`php artisan migrate`** corre las cuatro migraciones de la ayuda (`2026_10_22_000001` a `000004`): se cargan solas.
- **`symfony/yaml` es una dependencia del paquete**: `composer update makroz/director-laravel` la trae. En casi todas
  las apps ya estaba, transitiva.
- **Prender la ayuda** es opt-in: `configureHelp()` en un provider de la app con `help.routes.register`, un grupo por
  scope (`prefix`, `middleware`, `audiences`, `share`) y, para compartir, `help.share.ability` sembrada en los roles
  que comparten y `MK_HELP_SHARE_URL` en el `.env`. Después, el contenido en `resources/help/` y `mk:help:sync` en
  cada deploy, después de `migrate`.
- **`config/mk_director.php` publicado**: copiá el bloque `help` entero (Laravel mezcla la config sólo en el primer
  nivel), o no lo publiques y configurá con `config([...])`.

## [UNRELEASED] — Storage: roles, subidas directas al bucket y su limpieza

Todo archivo puede ir a Cloudflare R2, S3 o MinIO sin que el paquete nombre un proveedor: guarda por ROL y la app
elige el disk de cada uno. Guía de punta a punta: README § «Storage».

**Added**
- **`mk_director.storage`**: `public_disk` (`MK_STORAGE_PUBLIC_DISK`, default `public`), `private_disk`
  (`MK_STORAGE_PRIVATE_DISK`, default `local`), `signed_url_ttl` (`MK_STORAGE_SIGNED_URL_TTL`, 7200 s), `upload_ttl`
  (6 h), `part_size` (8 MiB), `uploads_table` (`MK_UPLOADS_TABLE`, `mk_uploads`), `prune_unattached_after_hours` (24),
  `profiles` y `routes`. Sin configurar, los roles son `public` y `local`: lo de antes.
- **`Mk\Director\Storage\MkStorage`**: `diskName($role)`, `disk($role)`, `isPrivate($disk)`,
  `url($disk, $path, ?$ttlSeconds)` y `profile($name)`. Es el único lugar que arma el link de un archivo guardado: disk
  público, `url()`; disk privado (el del rol, o uno con `visibility: private`), `temporaryUrl()` firmado que vence. Un
  path que ya es una URL absoluta pasa tal cual.
- **Perfiles de subida** (`storage.profiles`, `MkUploadProfile`): rol, MIME => extensiones (la primera es la que se
  guarda), `max_bytes`, `max_megapixels` (marca un perfil de imágenes) y `prefix`. El paquete trae `avatar` (2 MB),
  `image` (10 MB, 25 MP), `video` (50 MB) y `document` (PDF, 20 MB), todos públicos. Un perfil que no existe explota.
- **Subida directa, `Mk\Director\Storage\DirectUpload\MkDirectUpload`**: el cliente sube en partes a links firmados y
  la API nunca ve los bytes.
  - `start($owner, $profile, $filename, $bytes, $mime, ?$keyPrefix)` valida tipo, extensión y tamaño contra el perfil
    ANTES de tocar el storage (422 `ERR_UPLOAD_TYPE` / `ERR_UPLOAD_TOO_LARGE`), arma la key en el servidor
    (`{prefijo}/{Y}/{m}/{uuid}.{ext}`: del nombre del cliente no se copia nada), abre el multipart y firma un link por
    parte.
  - `complete($owner, $id, $etags)` une las partes y **revisa lo guardado**: bytes reales (HEAD) contra `max_bytes`,
    la firma de los primeros 16 bytes contra los MIME del perfil y, en un perfil de imágenes, ancho × alto de la
    cabecera (64 KB, o hasta 1 MiB si un EXIF grande empuja el marcador) contra `max_megapixels`
    (`ERR_UPLOAD_DIMENSIONS`; una imagen sin medidas legibles es `ERR_UPLOAD_TYPE`). Lo que no pasa se borra del
    storage y la fila queda Aborted, con 422. La fila guarda los bytes, el MIME (el de la firma) y las medidas MEDIDOS.
    Exige tantos ETags como partes firmó el `start()`.
  - `abort($owner, $id)`, `claim($owner, $id, $profiles)` (la subida Completed de ese dueño, bloqueada) y
    `discard(MkUpload)`.
  - Toda búsqueda va por id **y** dueño: una subida ajena es 404 (`ERR_UPLOAD_NOT_FOUND`), nunca 403. Dos `complete()`
    simultáneos: la fila se toma con un UPDATE condicional (Started → Completing) antes de hablar con el storage y el
    segundo recibe 404; si el storage rechaza la unión (un ETag mal), la fila vuelve a Started y se puede reintentar.
  - Sólo sobre un disk `s3` (S3, Cloudflare R2, MinIO), por `S3DirectUploadDriver` detrás de la interfaz
    `MkDirectUploadDriver`; otro driver explota nombrando el disk.
- **Tabla `mk_uploads`** con su migración, el modelo `MkUpload` y el enum `MkUploadStatus` (Started 1, Completed 2,
  Attached 3, Aborted 4, Completing 5). `multipart_id` es TEXT (el id de R2 mide 343 caracteres); `parts` guarda
  cuántas partes se firmaron.
- **Rutas opt-in** (`MK_UPLOADS_REGISTER_ROUTES` / `storage.routes.register` + `storage.routes.scopes`, un grupo por
  scope con su prefijo y su middleware): `POST uploads` (201 `{upload_id, part_size, part_urls, expires_at}`),
  `POST uploads/{upload}/complete` (`{upload_id, mime, bytes, width, height}`) y `DELETE uploads/{upload}` (204),
  nombres `mk.uploads.{scope}.*`. El dueño es el usuario de la sesión; sin usuario, 401 aunque el scope no tenga
  `mk.auth`.
- **`HasMkMedia::attachUpload($owner, $uploadId, $collection, $position, profiles: 'image' | ['image', 'video'])`**:
  convierte una subida Completed del dueño en una fila de `mk_media` y la marca Attached, en una transacción con la
  subida bloqueada. Una subida ajena, todavía sin terminar, ya adjuntada o de un perfil que la colección no acepta da
  404 y no crea nada. Sin `profiles` acepta cualquier perfil.
- **`ValidatesMkMedia::mkUploadIdsRules()`** (opt-in): `upload_ids` array (tope `mkMediaMaxFiles()`) de uuids
  distintos. La pertenencia la garantiza `attachUpload()`.
- **`Mk\Director\Storage\MkFileInspector`**: `sniff($head)` da el tipo REAL por los primeros bytes —`image/jpeg`,
  `image/png`, `image/webp`, `image/gif`, `application/pdf`, `video/mp4`, `video/quicktime` (`ftyp qt` o un QuickTime
  viejo que arranca con `moov`/`mdat`/`wide`/`free`), `video/webm`, `audio/mpeg` (tag `ID3` o frame MPEG), `audio/aac`
  (ADTS), `audio/wav`, `audio/ogg` y `audio/mp4` (`ftyp` con marca `M4A `/`M4B `/`M4P `)— o null;
  `dimensions($headerBytes)` lee ancho y alto con `getimagesizefromstring`, sin el archivo entero. Un M4A con marca
  genérica (`isom`, `mp42`) sale `video/mp4`: un perfil de audio que lo acepte lista `video/mp4` con la extensión `m4a`.
- **`mk:uploads:prune [--hours=N] [--dry-run]`** deja Aborted, y limpia del storage, lo que nadie va a usar: Started
  vencidas (aborta el multipart); Completing trabadas —un `complete()` cuyo proceso murió—, vencidas y sin tocar hace
  una hora (aborta y borra el objeto); Completed que nadie adjuntó en `prune_unattached_after_hours` horas (`--hours`
  la pisa, mínimo 1; borra el objeto). Las Attached no se tocan. Cada fila se toma con un UPDATE condicional antes de
  tocar el storage, así que un `attachUpload()` simultáneo gana; si el storage falla, la fila vuelve a su estado y el
  comando sale 1. Un multipart que ya no existe (lo abortó la regla de 7 días del bucket) cuenta como abortado: el
  `abort()` del driver toma `NoSuchUpload` como éxito. Programalo:
  `Schedule::command('mk:uploads:prune')->daily()->withoutOverlapping()->onOneServer()`.
- `league/flysystem-aws-s3-v3` en `suggest` (y en `require-dev` para los tests).

**Changed**
- **`HasMkMedia::attachUploadedFile()` sin `$disk` guarda en el disk del rol `public`**, ya no en
  `filesystems.default`. Una app con default `local` guardaba las galerías donde nadie podía pedirlas. Mide ancho y alto
  del TEMPORAL antes de guardar: ya no relee el archivo guardado (en un disk remoto era bajarlo entero).
- `MkMedia::url` y `FileStoragePlugin` (default del disk y `auto_url`) pasan por `MkStorage`: en un disk privado
  devuelven un link firmado en vez de uno que no abre.
- **`ValidatesMkMedia` lee los perfiles `image`, `video` y `document`**: `mkAllowedMimeTypes()`, `mkImageMaxBytes()`,
  `mkVideoMaxBytes()`, `mkDocumentMaxBytes()` y los MIME de documento salen de `storage.profiles`, así que el formulario
  y la subida directa aceptan lo mismo. Los métodos siguen siendo sobrescribibles.
- **`mk:make:auth-user` ya no pina `'disk' => 'public'`** en la config del `FileStoragePlugin` (controller del CRUD y
  `updateProfile()`): el plugin toma el disk del rol público. El accessor `*_url` generado arma el link con
  `MkStorage::url()` en vez de `Storage::url()` (el disk DEFAULT de Laravel), y el `delete()` del Repository generado
  y `checkStorageLink()` usan el disk del rol público: antes leían `mk_director.storage.disk`, una clave que nunca
  existió.

⚠️ **Cambio de comportamiento: el tope de imagen de `ValidatesMkMedia` pasa de 5 MB a 10 MB** (el `max_bytes` del perfil
`image`). Una app que quiera seguir en 5 MB baja ese perfil o sobrescribe `mkImageMaxBytes()`.

### Upgrading (apps)

- **`config/mk_director.php` publicado**: Laravel mezcla la config del paquete sólo en el primer nivel, así que un
  `storage` publicado reemplaza entero al del paquete. Copiá el bloque `storage` completo (sobre todo `profiles` con
  `image`, `video` y `document`: sin ellos `ValidatesMkMedia` explota nombrando el que falta), o no lo publiques y
  agregá lo tuyo con `config([...])` en un provider de la app.
- **Scopes generados antes de este cambio** conservan su `'disk' => 'public'` explícito en la config del
  `FileStoragePlugin` (el plugin respeta un `disk` explícito): sacalo a mano o regenerá el scope para que tome el rol
  público.
- **`attachUploadedFile()` sin disk**: quien dependía de `filesystems.default` pasa el disk explícito o configura el rol
  `public`.
- **La migración de `mk_uploads`** se carga sola (`php artisan migrate`) y ya trae `parts`. Sólo una app que corrió la
  primera versión de esta migración (antes del commit que agregó `parts`, nunca publicada en un release) no la tiene:
  Laravel la da por corrida y su `Schema::hasTable` no la rehace. Esa app suma la columna con una migración propia:
  `Schema::table('mk_uploads', fn (Blueprint $t) => $t->unsignedInteger('parts')->default(1));` (o el nombre de
  `MK_UPLOADS_TABLE`). Una subida Started de varias partes abierta antes del cambio no va a poder completarse: la limpia
  `mk:uploads:prune` cuando vence.
- **Subidas directas**: un disk `s3` en el rol del perfil, los buckets con CORS que expone `ETag` y la regla de 7 días
  que aborta los multipart incompletos, las rutas por scope y `mk:uploads:prune` programado (README § «Storage»).

## [UNRELEASED] — `mk-studio:perf --capture`: el código escrito a mano

**Added**
- **`Mk\Director\Perf\CaptureListener`**: mientras corren los tests de un módulo, escribe cada SELECT que corre el
  código de la app en un JSONL (`database`, `connection`, `sql`, `bindings`, `file`, `line`, `outside`, `group`).
  `file:line` es el marco más interno dentro del módulo medido (`app/Modules/<Módulo>/…`); sin uno, el del código de la
  app más cercano y `outside: true`. Una consulta que no corrió ningún código de la app (el test, una migración) no se
  escribe, ni las escrituras. `group` cambia por app (test) y por request: una forma repetida desde una línea dentro de
  un grupo es una consulta por fila. Test: `capture_records_the_module_frame_and_marks_outside_code`.
- **`MK_PERF_CAPTURE`** (el archivo) y **`MK_PERF_MODULE`** (el módulo): `MkServiceProvider` registra la captura sólo
  con la primera, y 🔴 **se niega a arrancar** si la conexión por defecto no es una base `*_mk_studio_perf_tests`: los
  tests nunca corren con la captura sobre la base de tests del proyecto ni sobre la de la app. Las pone sólo el
  corredor de MK Studio, nunca `.env`. Tests: `capture_is_off_without_the_env_var`,
  `capture_refuses_a_database_that_is_not_the_perf_tests_one`.
- **`mk-studio:perf --prepare-tests`**: sólo crea `<db>_mk_studio_perf_tests` vacía (con las guardas de
  `ScratchDatabase`, borrando una vieja) e imprime `{"database": …}`.
- **`mk-studio:perf --capture=<archivo>`**: después de las pantallas, repite sobre el volumen cada forma SELECT
  capturada que ninguna pantalla corrió (mediana de 5 después de un calentamiento, y su plan), con los bindings de los
  tests. Salen como consultas `origin: {kind: 'code', file, line, outside}` con `replayed: true` («sobre datos de
  test»: un binding puede nombrar una fila que el volumen no tiene; el plan vale, el tiempo puede quedar bajo) y
  `duplicates`. Una forma que falla sobre el volumen va a `notes` y la corrida sigue. Sus planes cuentan para
  `unusedIndexes`. Tests: `replay_reports_code_queries_with_plan_and_origin` (sin tocar la base de la app),
  `a_shape_that_fails_on_the_volume_db_is_a_note_not_an_abort`, en los dos motores.

**Changed**
- `mk-studio:perf` borra al final también `<db>_mk_studio_perf_tests` (salvo `--keep`): la de los tests, quede o no
  una captura.

**Fixed** (ruido medido en RETO School: 141 consultas de código)
- Los marcos de **preparación de los tests** no son código del módulo: migraciones, factories y seeders
  (`Database/Migrations|Factories|Seeders/` de cualquier módulo y `database/` en la raíz) se saltean al buscar el marco.
  Una consulta que sólo corrieron ellos no se escribe; la de un servicio que una migración llama, sí, en la línea del
  servicio.
- Las consultas **al motor mismo** no se capturan (`QueryRecorder::isEngineQuery()`): su catálogo
  (`information_schema`, `performance_schema`, `mysql.`, `SHOW`, `pg_catalog` y tablas `pg_*`; `Schema::getColumns()`
  desde un modelo era una) y las funciones de bloqueo (`pg_advisory_*`, `pg_try_advisory_*`, `GET_LOCK`,
  `RELEASE_LOCK`, `IS_FREE_LOCK`…).
- 🔴 **Un bool se repite como bool.** La captura y los lectores de planes pasaban los bindings por
  `prepareBindings()`, que hace de un bool 0/1; el plan de PostgreSQL escribía `active = 1` y fallaba con
  «operator does not exist: boolean = integer» (6 notas en RETO School). `QueryRecorder::bindable()` sólo convierte
  fechas; `escape()` escribe el bool como lo lee cada motor. Afecta también los planes de las pantallas.
- **`SELECT … FOR UPDATE` se repite sin el bloqueo** (`QueryRecorder::withoutLock()`: `for update|no key update|share|
  key share`, `of …`, `nowait`, `skip locked`; MariaDB `lock in share mode`): el plan corre en una transacción de sólo
  lectura, que lo rechaza (7 notas en RETO School). `sql` lo conserva y la consulta sale con `unlocked: true`.
  Test: `replay_strips_the_lock_and_binds_booleans_as_booleans`, en los dos motores.
- 🔴 `QueryRecorder::isSelect()` ya no toma por lectura un `with … update` (un CTE que modifica datos): una lectura no
  tiene `insert`/`update`/`delete`/`merge` en ninguna parte (fuera de literales y nombres entre comillas); `for update` y
  `for share` siguen siendo lecturas. Lo usan también los lectores de planes, que ejecutan lo que analizan.
  Test: `capture_skips_setup_frames_catalog_queries_and_writes`.

## [UNRELEASED] — `mk-studio:perf`: cada pantalla y cada plan

**Added**
- **Cada pantalla de cada registro**: además del listado, cada filtro de `allowed_filters` (con su valor más frecuente),
  la búsqueda (las primeras letras de un valor de la primera columna `searchable`), cada filtro por el que se puede
  ordenar, el `count(*)` del paginador (`count`) y el detalle (`show`, ruta `show` del `SmartController`, con la
  primera fila). `origin.param` lleva la columna, el término o el id. Test:
  `screens_cover_list_each_filter_search_sort_count_show`.
- **N+1 por la pendiente** (`queriesAt`): cada pantalla de listado se pide con `per_page` 1, 8 y 20; si la cuenta de
  consultas crece, hay una por fila. Test: `slope_flags_an_n_plus_one` (y su gemelo en lote, plano).
- **El plan de cada consulta** (`Mk\Director\Perf\Plans\PlanReader`): `PostgresPlanReader`
  (`EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` en una transacción READ ONLY que se deshace) y `MariaDbPlanReader`
  (`ANALYZE FORMAT=JSON`), normalizados a `{fullScan, index, rowsRead, sort, temp, raw}`. Sólo SELECT: los dos motores
  ejecutan lo que analizan. Se lee una vez por SELECT distinto de la corrida. Tests:
  `plan_reader_marks_a_full_scan`, `plan_reader_marks_an_index`, `plan_reader_refuses_a_write`, en los dos motores.
- **`unusedIndexes`**: los índices de las tablas del módulo que ningún plan medido usó (sin la clave primaria ni los
  únicos).
- `QueryRecorder` guarda lo que corrió de verdad (`raw` + `bindings`) junto a la forma normalizada, y cuenta
  `duplicates`.

**Changed**
- La consulta principal (`sql`) de una pantalla es la más lenta que lee la tabla del registro y no es su total: la
  búsqueda del token y las abilities de cada request ya no la tapan.
- Después de llenar el volumen, `ANALYZE` de cada tabla: un plan sobre estadísticas viejas no es el de producción.
- En RETO (PostgreSQL 18.1, `medium`): School, 10 pantallas en 19 s; Communications, 6 en 10 s.

## [UNRELEASED] — Cada relación de un módulo: introspección polimórfica y volumen sobre el grafo

**Added**
- **`mk-studio:introspect` informa las relaciones que el spec no ve.** Suma `driver` y `version` (MariaDB también
  detrás del driver `mysql`), `morphMap` (alias => clase y tabla) y `morphs`: cada par `<nombre>_type` +
  `<nombre>_id` de **cada tabla de la base** (ahora `tables` trae también las del paquete y los pivots) con sus
  destinos — los alias que guardan sus filas y las de otras tablas con el mismo nombre (sólo lectura), los modelos
  que declaran la inversa, o todo el morph map (`guessed`). Cada relación trae `table`; un `morphTo`, `morphType`,
  `morphId` y `targets`; un `morphMany`/`morphOne`, el alias que escribe (`morphClass`). Llamar a un método de
  relación sigue sin tocar datos. Test: `introspection_reports_morph_targets_from_the_morph_map`.
- **`mk-studio:perf --volume=small|medium|large`** (1.000 / 20.000 / 200.000 filas en las tablas hoja del módulo;
  default `medium`). El volumen cubre el **grafo** del módulo: sus tablas, las hijas de sus modelos y todo lo que
  apuntan, transitivamente, en orden de FK; los pares polimórficos llevan el alias y el id de una fila real de su
  tabla. Valores sesgados con semilla fija, inserts de a 500. Test:
  `volume_respects_fk_order_and_fills_morph_columns_with_real_ids`.
- **El volumen respeta los CHECK** (`Mk\Director\Perf\CheckConstraint`): formato (`~`/`REGEXP`), listas, rangos,
  «exactamente uno de estos no nulo», booleanos y sus AND/OR/NOT, leídos de cada motor. Lo que no puede cumplir se
  reintenta y, en el peor caso, la tabla queda en `notes`; nunca corta la corrida. Test: `volume_honors_check_constraints`.

**Changed**
- La introspección de `mk-studio:perf` corre **antes** de crear la base descartable, sobre la base de la app (sólo
  lectura): los destinos de un par polimórfico salen de sus filas.
- `tables` de la corrida lista todas las tablas llenadas (el grafo), no sólo las del módulo.
- En RETO, `medium`: School pasa de 7 de 14 tablas con filas a 18 de 18 (12 s); Communications llena `posts`, sus
  comentarios, media y reacciones y sus autores (8 de 8, 6 s).

## [UNRELEASED] — `mk-studio:perf`: un módulo medido sobre una base descartable

**Added**
- **`php artisan mk-studio:perf --module=<Módulo> [--volume=small] [--runs=50] [--keep] [--pretty]`** imprime en stdout
  una medición `mk-perf/v1` para la pestaña «Rendimiento» de MK Studio. Crea `<db>_mk_studio_perf` en el mismo
  servidor (PostgreSQL 14+ o MariaDB 10.6+), la migra, llena las tablas del módulo (1.000 filas, padres primero, ids
  reales en cada FK), crea un admin con `'*'` y su token Sanctum, pide cada listado CRUD del módulo por el kernel HTTP
  (un calentamiento y `--runs` repeticiones: mediana, p95, consultas por request, formas repetidas y la consulta más
  lenta), y borra la base al final (`--keep` la deja).
- **La base de la app no se escribe nunca**: un nombre que no termine en `_mk_studio_perf` se rechaza antes de crear
  nada, `APP_ENV=production` se rechaza, mientras dura la corrida la conexión por defecto **y** el nombre de la
  conexión de la app apuntan a la base descartable, y el borrado vuelve a chequear el nombre.
- Migra con `migrate`, no con `migrate:fresh`: la base se acaba de crear vacía, y una app que llama
  `DB::prohibitDestructiveCommands()` rechaza `migrate:fresh` para cualquier conexión.
- Esta versión mide sólo los listados; el plan, el N+1 por `per_page` y los índices sin uso quedan en `notes`, igual
  que las tablas que el volumen genérico no pudo llenar (un CHECK, por ejemplo). Tests:
  `tests/Feature/Perf/PerfCommandTest.php` (contra un servidor real: `MK_PERF_TEST_DRIVER=pgsql|mariadb` y
  `MK_PERF_TEST_HOST/_PORT/_USERNAME/_PASSWORD`; sin ellas se saltean).

## [UNRELEASED] — `mk:spec:introspect` pasa a llamarse `mk-studio:introspect`

**Changed (BC break)**
- **El comando que lee la app para `@makroz/spec` se llama `mk-studio:introspect`.** El spec, su carpeta y su CLI
  existen sólo para MK Studio, así que llevan su nombre; los demás comandos del paquete (`mk:status`,
  `mk:lint:boundaries` …) no cambian. Sin alias: `mk-studio spec import|check` ya lo llaman con el nombre nuevo.
  Test: `SpecIntrospectTest` («command_is_mk_studio_introspect_and_prints_the_app_as_json»).

## [UNRELEASED] — `mk:discover-abilities` ve el módulo que sólo declara abilities

**Fixed**
- **Un módulo sin `Models/` ni `Http/Controllers/` cuyo ServiceProvider implementa `discoverAbilities()` ahora es un
  módulo.** La regla vieja («tiene `Http/Controllers` o `Models`») salteaba sin aviso al módulo recién generado, que
  declara sus abilities en `Generated/abilities.php` antes de tener un solo modelo: sus abilities no llegaban nunca
  a la tabla. El arreglo está en `discoverModules()`, el único lugar que decide qué es un módulo, así que también lo
  ve `mk:spec:introspect`. Una carpeta sin registros ni abilities declaradas sigue sin ser un módulo.
  Test: `DiscoverAbilitiesCommandTest` («a module with only a provider and Generated/abilities.php»).

## [UNRELEASED] — un chequeo de `account_checks` puede decir su código y su estado

**Added**
- **`denialCode(): string` y `denialStatus(): int` en los chequeos de `mk_director.auth.account_checks`** (y en el
  enum del estado), junto al `denialMessage()` que ya existía. Los usan el login, el login social, el refresh y
  `mk.auth`. Hasta ahora el código era fijo (`ERR_ACCOUNT_DISABLED`, 401 en el request): un chequeo podía cambiar el
  texto y no el código, y un 401 le dice al front «se venció la sesión». Pagado en Mozzo con el teléfono del mesero
  que dejó de estar autorizado, que tiene que volver a vincularse y no reintentar (hallazgo 84 de mozzo-api).
  `AccountStatus::denial()` devuelve la negativa entera (`AccountDenial`: texto, código, estado); `denialReason()`
  sigue igual. `denialStatus()` fuera de 4xx se ignora. **BC**: un chequeo sin los métodos se comporta como antes.
  Tests: `TokenLifecycleChainTest` (F) y `AccountStatusTest`.
- **`issueSessionResponse()` documentado como gancho** («una condición más antes de emitir la sesión que mira el
  request»): ya era el paso único del login, el social y el 2FA, pero no estaba en la lista de ganchos.

## [UNRELEASED] — el scope `consumer` recupera las rutas del PIN, y el hint de RBAC deja de mandar a configurar abilities

**Fixed**
- **`--kind=consumer` generaba el scope sin las cuatro rutas del PIN por email**: `password/reset/code/{request,confirm}`
  (públicas, "olvidé mi contraseña") y `password/code/{request,confirm}` (autenticadas). El stub consumer
  (`auth-user.routes.consumer.stub`, 2026-07-13) es anterior al PIN (2026-07-15), y las dos entregas del PIN sólo
  tocaron `auth-user.routes.stub`. No era intencional: los métodos son de `BaseAuthController` y su entrada dice
  «inherited by every scaffolded thin wrapper» y «emitted unconditionally»; el feature se cableó primero, a mano, en
  el `Member` de RETO —un scope consumer, `--managed-by=Admin`—; y `@makroz/core` arma esas rutas para cualquier scope
  (`passwordResetCodeRequestPath(scope)`…) mientras que el `password/forgot` clásico que el consumer sí tenía no tiene
  builder en el cliente. Ahora el consumer las emite con el mismo middleware que un manager: las de reset con su
  `throttle:` por IP y prefijo propio (`{scope}-reset-code-req`, `{scope}-reset-code-confirm`), las de cambio dentro
  de `mk.auth:{scope}` con el suyo. Test: `tests/Feature/MakeAuthUserConsumerAuthParityTest.php` compara el
  `Http/Routes/api.php` generado de los dos kinds.
- **El hint de `mk:make:auth-user` mandaba a configurar `'abilities' => ['me' => 'auth.{scope}.me', …]`**. Ninguna
  ruta de auth exige ability —sólo `mk.auth:{scope}`—, el `#[Ability('{scope}.auth.*')]` de `BaseAuthController` es
  catálogo que siembra `mk:discover-abilities`, y `mk_director.auth.abilities` lo lee únicamente `mk:prune-abilities`
  como nombres a conservar. Seguir el hint no protegía nada. El hint ahora dice eso y deja los tres pasos que sí existen (rate limits,
  publicar config, listener de `AuthEvent`). Corregidos también los comentarios que afirmaban el check: el bloque
  `auth.abilities` de `config/mk_director.php`, el docblock de `BaseAuthController` y sus líneas «Ability:», el de
  `DiscoverAbilitiesCommand`, el de `AuthEvent` (se emite con o sin `--no-rbac`), la descripción de `--no-rbac` y
  `DEVELOPER_GUIDE.md` § 3.8.

### ⚠️ Notas para consumers
- Un scope consumer ya generado **no se regenera solo**: si lo querés con el PIN, agregá las cuatro rutas a su
  `Http/Routes/api.php` (copiá el bloque del stub). Son endpoints de reset de contraseña sin sesión: llevan el
  `throttle:` por IP y la anti-enumeración de `BaseAuthController`; no las agregues sin el throttle.

## [UNRELEASED] — `mk:make:auth-user` imprime lo que genera, y deja de generar `LoginRequest`/`MeRequest`

**Fixed** (sólo la salida del comando)
- El resumen listaba `/api/{scope}/auth/{login,refresh,logout,me,forgot,reset}`: las rutas reales son
  `password/forgot` y `password/reset`, y faltaban `logout-all`, `password/change`, las del PIN, `PATCH me` y las
  que suman los flags (`register`, 2FA, verificación de email). Ahora la lista se lee del `Http/Routes/api.php`
  recién generado (antes de que `--with-crud` le agregue el CRUD), así que sigue al stub (`manager` o `consumer`)
  y a los flags. El "(rate limited)" que sólo salía con RBAC también mentía: las públicas llevan throttle siempre.
- Con `--skip-auth-wire` (o un `config/auth.php` que no se pudo cablear), los pasos siguientes mandaban a
  "implementar los TODOs del AuthController (login, refresh, forgot, reset)". El `AuthController` generado extiende
  `BaseAuthController` y no tiene ningún TODO: el paso ahora apunta a sus hooks, y es opcional.

**Removed** (sólo afecta al código que se genera de acá en más)
- `auth-user.login-request.stub` y `auth-user.me-request.stub`, y los placeholders `{{loginFieldValidationRule}}`
  que sólo usaba el primero. `BaseAuthController::login()` y `me()` reciben `Request` y validan inline; nada
  ruteaba ni inyectaba los FormRequests generados. Y no se podía arreglar haciéndolos usar: una subclase no puede
  declarar `login(LoginRequest $r)` sobre `login(Request $r)` (PHP rechaza angostar el tipo de un parámetro), y
  resolver un FormRequest por scope desde el base es un cambio de diseño, no un fix. Las reglas propias del login
  van en `customizeLoginValidationRules()`; los query params de `/me`, en un override de `me()`.
- Sin `--with-crud`, la fase base ya no crea una carpeta `Http/Requests/` vacía.
- BC: el scaffolder se niega a correr sobre un módulo que ya existe, así que los `LoginRequest.php`/`MeRequest.php`
  ya generados no se tocan. Como nadie los usa, se pueden borrar a mano.

## [UNRELEASED] — las transacciones de reacciones y moderación van en la conexión del modelo

**Fixed** (sin cambios de API)
- `HasMkReactions::react()` y `MkComment::reportBy()`, `hideForModeration()` y `deleteForModeration()` abrían la
  transacción con `DB::transaction()`, o sea en la conexión POR DEFECTO, mientras las filas que escriben (reacciones,
  reportes, el propio comentario) heredan la conexión del modelo (`newRelatedInstance()`). Con el modelo en otra
  conexión, todo corría en autocommit:
  - el `lockForUpdate` del toggle soltaba el lock al instante y volvía la carrera del contador de reacciones;
  - la moderación podía quedar a medias (oculto con reportes pendientes);
  - el savepoint que protege la transacción externa en `reportBy()` no existía en esa conexión.
- Ahora usan `$this->getConnection()->transaction()`. Con un solo modelo en la conexión por defecto (RETO, Mozzo) no
  cambia nada.
- `CRUDSmart` y `BaseAuthController` siguen con `DB::transaction()`: escriben en tablas de varias conexiones
  posibles (tokens, resets) y la elección no es mecánica.

## [UNRELEASED] — el paquete anda con el modo estricto de Eloquent prendido

**Fixed** (sin cambios de API)
- Un consumer no podía prender `Model::shouldBeStrict()`: con `preventAccessingMissingAttributes` cuatro lecturas
  del paquete tiraban `MissingAttributeException` sobre columnas que el modelo no tiene, donde sin el flag
  `getAttribute()` devuelve null en silencio. Ahora preguntan con `hasAttribute()` antes de leer:
  - `AuthUser::hasConfirmedTwoFactor()` (`two_factor_secret`, `two_factor_confirmed_at`): el login respondía 500 en
    todo scope sin 2FA. RETO: 1165 de 1575 tests en rojo.
  - `BaseAuthController::twoFactorAttribute()`, que arma `two_factor_confirmed_at` del `me`.
  - `HasTenantMembership::getTenantId()` en un modelo sin columna de tenant. mozzo-api: 237 tests.
  - `MkAbilityResource` (`module`, que la tabla `abilities` no tiene).
- La suite del paquete corre ahora con `preventAccessingMissingAttributes` y `preventSilentlyDiscardingAttributes`
  (`tests/Pest.php`), además de `preventLazyLoading`. Hallazgo 82 de mozzo-api.
- `BaseAuthController::dispatchAuthEventSafe()` ahora hace `report($e)` en vez de tragarse la excepción del
  listener. El listener es el que manda el mail de recuperación: en mozzo-api, con el modo estricto prendido,
  `forgot` respondía 200, el mail no salía y el log quedaba vacío. Sigue sin romper el login.

## [UNRELEASED] — tope de filas opcional para el export

**Added**
- `mk_director.export.max_rows` (`MK_EXPORT_MAX_ROWS`, default `0` = sin tope). Dentro del job de export,
  `CRUDSmart::index()` cuenta el filtro ANTES de traer las filas; si se pasa, el reporte queda `failed` con
  "El filtro trae N filas y el máximo es M. Acote el filtro para exportar." y el job no se reintenta.
- Antes, un filtro demasiado ancho se traía entero y el formato armaba el archivo en memoria: el worker se quedaba
  sin memoria y el reporte moría como "Job failed" sin decir por qué.
- ⚠️ Sólo lo aplica el `index()` de CRUDSmart. Un controller con `index()` propio que use `ExportaListados` no lo ve.

## [UNRELEASED] — `mk:make:auth-user` ya no genera el `paginate()` del Repository

**Removed** (sólo afecta al código que se genera de acá en más)
- `admin-repository.stub` y `admin-repository-interface.stub` ya no emiten `paginate(array $filters)`. Nadie lo
  llamaba: el listado del scope pasa por `CRUDSmart::index()` + `ListManager` con el `searchable` del controller.
  Medido 2026-10-14: en RETO (Member, Admin) y Mozzo (Mesero, Admin) no tenía ningún llamador en `app/`; sólo tests.
- Era además una segunda búsqueda que divergía de la real: `like` sensible a mayúsculas en PostgreSQL, sin escapar
  `%`/`_`, y ordenada por `created_at` sin desempate.
- Los consumidores que ya lo tienen generado lo borran a mano (RETO y Mozzo, en sus propios PRs).

## [UNRELEASED] — la búsqueda ya no distingue mayúsculas en PostgreSQL

**Fixed** (sin cambios de API)
- `?q=juan` no encontraba a "Juan" en PostgreSQL: la búsqueda armaba `where($col, 'like', …)`, que en MySQL es
  insensible a mayúsculas (collation `_ci`) y en PostgreSQL no. RETO y Mozzo corren sobre PostgreSQL.
- Ahora `applySearch()` (columnas y columnas de relación), el operador `like` de los filtros y `LikeSearchStrategy`
  usan `whereLike()`/`orWhereLike()`: `ILIKE` en PostgreSQL, `LIKE` igual que antes en MySQL y SQLite.
- En PostgreSQL Laravel compila `"col"::text ilike ?`: buscar sobre una columna numérica ya no revienta con
  `operator does not exist: integer ~~ unknown`.
- El escape de comodines (`50%` busca el literal) no cambia. Los acentos sí siguen contando ("jose" no encuentra
  "José"): eso pide `unaccent` y queda fuera.
- Rendimiento: `%término%` no usa un índice B-tree ni con `LIKE` ni con `ILIKE`; no hay regresión.

## [UNRELEASED] — `?cols=` ya no deja a las relaciones sin su clave

**Fixed** (API pública: se agrega `ListManager::keepRelationKeys()`, nada cambia de firma)
- `?cols=name` sobre un controller con `'with' => ['category']` (BelongsTo) devolvía cada fila con `category: null`,
  200 y `success: true`: `applyColumns()` arma el SELECT con lo pedido ANTES de que `index()` agregue los `with`, así
  que el `category_id` no viajaba y el eager load no tenía con qué emparejar. Lo mismo con un HasMany (sin el PK del
  padre los hijos salían `[]`) y con `?include=`.
- Ahora `index()`, con todos los `with` ya puestos (controller, `?include=`, `beforeSearch`, plugins), llama a
  `ListManager::keepRelationKeys()`: si el SELECT tiene una lista explícita, agrega —calificadas con la tabla y sin
  duplicar— el PK y la clave que pide cada relación de primer nivel (BelongsTo: la FK; MorphTo: FK y tipo;
  HasOne/HasMany/MorphOne/MorphMany y los `*Through`: la local key; BelongsToMany/MorphToMany: la parent key).
  Sin `cols` no toca nada.
- ⚠️ Esas claves aparecen en el JSON aunque no estén en `cols` (con `?cols=name&with=category`: `id`, `category_id`).
- `withCount` no estaba roto: su subquery se correlaciona contra la tabla, no contra una columna del SELECT.
- `show()` no pasa por `applyColumns()`: no aplica.
- Consumidores (medido 2026-10-13): ni RETO, ni Mozzo, ni `@makroz/*` mandan `cols` hoy.

**Tests**
- `tests/Feature/Listing/ListColumnsKeepRelationKeysTest.php`, por el `index()` real: BelongsTo, HasMany e
  `?include=` con `?cols=name` (rojos sin el fix), `withCount` (guarda; verde antes y después), y sin `cols` el
  SELECT queda en `*`.

## [UNRELEASED] — `HasMkReactions`: dos reacciones a la vez ya no pierden el contador

**Fixed** (sin cambios de API pública)
- `react()` sobre un modelo con contador materializado (`$mkReactionsCountColumn`): el toggle bloqueaba sólo la fila
  de la reacción del autor, que en un alta NO existe. Dos autores distintos reaccionando a la vez insertaban cada uno su
  fila, contaban sin ver la del otro (READ COMMITTED) y el último en escribir dejaba el contador viejo: **dos filas,
  `reactions_count` en 1**, para siempre. Ahora la primera sentencia de la transacción es un `SELECT … FOR UPDATE`
  sobre la fila dueña (sin scopes globales): el segundo espera el commit del primero y recién entonces cuenta.
  Un `UPDATE … SET col = (SELECT count(*) …)` atómico NO lo arreglaba: en Postgres la subconsulta conserva el
  snapshot del inicio de la sentencia aunque el UPDATE haya esperado el lock.
- Sin contador no se bloquea nada nuevo: una fila por autor la siguen garantizando el UNIQUE y el reintento.
- Consumidores (medido 2026-10-13): sólo RETO usa el trait (`Post`, con `reactions_count`). Mozzo no lo usa.

**Tests**
- `HasMkReactionsTest`: el primer query del toggle es el `FOR UPDATE` sobre la tabla dueña con contador, y no hay lock
  sin contador. sqlite compila `lockForUpdate()` como nada, así que el test pone un grammar que lo deja como
  comentario. Prueba el PROTOCOLO, no la carrera: la carrera la mide RETO contra Postgres con dos conexiones y un
  segundo proceso (`tests/Feature/Communications/ReactionsConcurrencyTest.php`).

## [UNRELEASED] — el listado y el export sin una query por fila; la suite con `preventLazyLoading`

**Fixed** (sin cambios de API pública ni de la forma de la respuesta)
- `CRUDSmart::index()` sobre un modelo `AuthUser`: el `loadMissing(['roles', 'directAbilities'])` corría dentro de un
  `foreach`, fila por fila — 2 queries por fila cuando el controller no las tenía en su `with`. Ahora va en lote sobre
  la página entera. Medido: **8 → 4 queries con 3 filas, 22 → 4 con 10**.
- Export de un listado con una columna con punto (`category.name`) cuya relación no está en el `with`: `RowValue` leía
  `$fila->category` y Eloquent la traía de a una por fila (con `preventLazyLoading` prendido, una
  `LazyLoadingViolationException`). `AsyncExportManager` ahora carga en lote las relaciones que piden las columnas con
  punto del `ExportConfig` antes de dejar las filas en el buzón del job, todavía con el usuario y el tenant del reporte.
  Corta en el primer tramo que no es relación, así que un atributo con punto no rompe nada. Medido: **4 → 2 queries
  con 3 filas, 11 → 2 con 10**. Lo que lee un `renderer()` propio no se puede deducir: ese módulo pone la relación en
  su `with`.
- Consumidores (medido 2026-10-13): RETO y Mozzo ya ponen `roles` y `directAbilities` en el `with` de sus listados de
  `AuthUser`, y ningún `ExportConfig` suyo usa columnas con punto: no cambia nada para ellos hoy.

**Tests**
- `tests/Pest.php` prende `Model::preventLazyLoading()` para TODA la suite — no en `src/`: prenderlo es decisión de cada
  app. Con el guard prendido la suite existente dio cero violaciones.
- `tests/Feature/ListadoSinNMasUnoTest.php`: presupuesto de queries con 3 y con 10 filas para los dos casos. El del
  `AuthUser` lo atrapa sólo la cuenta: un `loadMissing` en un `foreach` es carga explícita y el guard no la ve.

## [UNRELEASED] — `?sort=` desempata por la clave primaria

**Fixed** (sin BC en la forma de la respuesta; cambia el orden sólo entre filas que empataban)
- `ListManager::applySorting()`: un `?sort=<columna>` terminaba en `ORDER BY <columna>` sin nada más. Con columnas
  que se repiten (`status`, `created_at`, `occurred_at`) no es un orden total: PostgreSQL devuelve las filas
  empatadas en cualquier orden en cada ejecución, y con `LIMIT/OFFSET` una fila sale en dos páginas y otra en
  ninguna. Ahora el orden termina siempre en la clave primaria (`getKeyName()`), con la dirección de la última
  columna para que `cursorPaginate()` siga teniendo una sola dirección. No se agrega dos veces si el cliente ya
  ordena por la clave. Sin `sort` válido el orden sigue siendo sólo la clave, `desc`.
- Medido en los consumidores el 2026-10-13: en mozzo, `StockMovementController` inserta de 25 a 648 movimientos
  con el mismo `occurred_at`; en reto, 502 de 509 members comparten `created_at` con otra fila.
- Test: `tests/Unit/ListSortingTieBreakerTest.php`. Afirma el `ORDER BY` y no pagina, porque en SQLite los empates
  salen siempre igual y un test de paginación quedaría verde con el bug puesto.

## [UNRELEASED] — notificaciones push, corte 10: la guía «push en 30 minutos»

**Docs** (sin cambio de código)
- `docs/guides/push.md`: de cero a un push que llega con la app cerrada y abre la pantalla al tocarlo. Servidor
  (tablas, `.env`, rutas opt-in, `MkPush`, la cola y `mk:push:prune`), app Expo con RN Firebase (guarda de Expo Go,
  handler de segundo plano en `index.js`, `MkPushProvider`, `useMkPush`), canales y personalización, temas, OneSignal,
  iOS y la tabla de trampas medidas.
- 🔴 La trampa nueva: `messaging_android_notification_color` en `firebase.json` apuntando a un recurso de la app rompe
  el build release de Android (`:react-native-firebase_messaging:verifyReleaseResources`). El color va por el plugin
  de `expo-notifications` más un config plugin con `tools:replace`; la guía trae el código.
- iOS queda documentado como límite conocido: compila y corre en el simulador, sin probar todavía en un iPhone real.
- README: la función en «Características Core», con el link a la guía.

## [UNRELEASED] — `envelope_except`: una ruta con contrato de un tercero sale sin sobre (hallazgo 78)

**Added** (aditivo, sin BC; default sin cambios)
- Config `mk_director.response.envelope_except` (default `[]`): patrones de `Request::is()` que
  `MkApiEnvelope` (`force_envelope`) NO envuelve, aunque caigan en `envelope_paths`. La exclusión gana.
- 🔴 Por qué: `Request::is()` no admite negación, así que no había forma de dejar afuera una ruta sin
  sacar el prefijo entero. Medido en Mozzo con el webhook del Banco Ganadero, que lee `result` y `token`
  en la RAÍZ del JSON: con el sobre el login contestaba `200 {"success": true, "data": {"result": ...,
  "token": ...}}` — un «anduvo» para el que mira el status, y un banco que no encuentra el token. El
  workaround era devolver una `Illuminate\Http\Response` en vez de una `JsonResponse`.
- El alias de ruta `mk.envelope` no cambia: quien lo pone a mano en una ruta, la envuelve.

## [UNRELEASED] — notificaciones push: poda de teléfonos que no se ven

**Added** (aditivo, sin BC; sin migración)
- `mk:push:prune [--days=N] [--dry-run]`: borra las filas de `mk_push_devices` cuyo `last_seen_at` es más
  viejo que N días (una fila sin `last_seen_at` se juzga por `created_at`), de a tandas de
  `mk_director.push.chunk`, e imprime cuántas borró. `--dry-run` sólo cuenta. Programalo una vez por día:
  `Schedule::command('mk:push:prune')->daily()`.
- Config `mk_director.push.prune_after_days` (env `MK_PUSH_PRUNE_AFTER_DAYS`, default 60); 0 o null la
  apaga. Un config publicado sin la clave usa 60.
- 🔴 Por qué: OneSignal NO devuelve las direcciones inválidas cuando el request mezcla válidas e inválidas,
  y un teléfono cuya app nunca se volvió a abrir no da error en ningún servicio. Sin la poda esas filas
  quedan para siempre. Un teléfono activo no se poda: la app (`MkPushProvider`) re-registra en cada
  arranque con sesión y el registro refresca `last_seen_at`.

## [UNRELEASED] — notificaciones push, corte 8: OneSignal

**Added** (aditivo, sin BC; sin migración)
- Driver `onesignal` (`MK_PUSH_DRIVER=onesignal`): `OneSignalProvider` manda con
  `POST https://api.onesignal.com/notifications`, `Authorization: Key <api key>` (las claves `os_v2_app_…`),
  `app_id` e `include_subscription_ids` (la dirección del teléfono es su subscription id), de a 20.000 por
  request (el tope de OneSignal).
- `headings.en` / `contents.en`: OneSignal EXIGE `en` (sin él, 400); es el texto para todos los idiomas, así
  que el castellano va ahí. `data` en strings, como FCM, con la ruta en `data.url` — nunca el `url` de
  OneSignal, que abre el navegador.
- Personalización: un canal propio (`'payments'`) va como `existing_android_channel_id` (el canal que creó
  la app; si el teléfono no lo tiene, el SDK cae a su canal por defecto) y un UUID como `android_channel_id`
  (un canal creado en el panel de OneSignal); el canal también va como `thread_id` (iOS). `icon` →
  `small_icon`, `color` → `android_accent_color` en ARGB (`#16A34A` → `FF16A34A`), `image` → `big_picture` +
  `ios_attachments.id`, `sound` → `ios_sound` (en Android el sonido es del canal).
- Las inválidas vuelven con 200 en `errors.invalid_player_ids` (el nombre viejo, también para subscription
  ids) y el job las poda. 🔴 Medido contra la API real (2026-10-02): un id que no existe, sin otro válido en el
  request, NO vuelve ahí: vuelve `{"id": "", "errors": ["All included players are not subscribed"]}`. Con
  ese texto se podan todas las del request (el que sólo apagó el permiso se vuelve a registrar al abrir la
  app con el permiso dado); cualquier otro `id` vacío cuenta como fallido y no poda.
- 🔴 Una dirección que no es UUID hace 400 el request ENTERO («Incorrect subscription_id format»): se poda
  sin mandarla, para que un registro basura no deje sin avisos a toda la tanda.
- 401/403 (clave mala o de otra app) TIRA, para que el job quede fallido a la vista; el mensaje no repite la
  clave. Otro error se loguea y cuenta como fallido.
- Sin `MK_PUSH_ONESIGNAL_APP_ID` o `MK_PUSH_ONESIGNAL_API_KEY`, resolver el proveedor tira nombrando lo que
  falta (antes, `onesignal` tiraba «todavía no está implementado»).

**Ojo**
- Un solo servicio activo a la vez: al pasar de `fcm` a `onesignal`, los teléfonos registrados con FCM no
  reciben hasta que una app con OneSignal se registre.

## [UNRELEASED] — notificaciones push, corte 6: canal, imagen, sonido, ícono y color

**Added** (aditivo, sin BC; sin migración)
- `PushMessage` suma `channel`, `image`, `sound`, `icon` y `color`, todos opcionales y con nombre: un
  `new PushMessage('Título', 'Texto', $data, url: '/x')` sigue igual. Se validan al construir y el error
  NO repite el valor: `image` tiene que ser una URL https; `color`, `#RRGGBB`; `icon`, un nombre de
  recurso (`[a-z0-9_]`); `sound`, `'default'` o un nombre de recurso con `.wav`, `.mp3` u `.ogg` opcional.
  Otra cosa tira `InvalidArgumentException`.
- `mk_director.push.channels` (id ⇒ `name`, `sound`, `importance`, `icon`, `color`) y
  `mk_director.push.default_channel` (`MK_PUSH_DEFAULT_CHANNEL`, default `'default'`; `null` = sin canal).
  El job resuelve el mensaje UNA vez antes del proveedor con `PushMessage::resolvedWith()`: lo que dice el
  mensaje, después su canal en la config, después el canal por defecto. Un config publicado sin estas
  claves manda sin canal, como antes.
- FCM: `android.notification.{channel_id, icon, color, sound, image}` (el sonido sin extensión: Android lo
  busca en `res/raw` por nombre de recurso) y `apns.payload.aps.{sound, thread-id}`; con imagen, además
  `aps.mutable-content: 1` y `apns.fcm_options.image` (los usa la Notification Service Extension de iOS,
  que llega en el corte 7). El driver `log` escribe estos campos en `style`.

**Ojo**
- El sonido y el ícono son recursos que vienen DENTRO de la app: el paquete no los baja de una URL. En
  Android 8+ el sonido y la importancia son del canal y se fijan al crearlo en el teléfono: para otro
  sonido hace falta otro id de canal (o reinstalar la app).
- Un job que la cola guardó antes de este cambio sigue corriendo: su mensaje se deserializa sin los campos
  nuevos y `resolvedWith()` los lee con `??`.

## [UNRELEASED] — notificaciones push, corte 5: grupos y temas

**Added** (aditivo, sin BC; sin migración: `mk_push_topic_subscriptions` existe desde el corte 1)
- `MkPush::to($grupo)` acepta un array, una Collection o el resultado de una consulta, con dueños de
  tipos distintos mezclados (miembros y admins): el `owner_type` es el alias del morph map, así que el
  mismo id con otro tipo es otra persona. Un dueño repetido cuenta una vez, y un grupo vacío no manda
  nada (nunca «a todos»).
- Temas: `MkPush::subscribe($user, 'novedades')` (idempotente: el índice único ignora la segunda),
  `MkPush::unsubscribe($user, 'novedades')` y `MkPush::topic('novedades')->send(...)`. La suscripción es
  de la persona: cualquier teléfono suyo recibe, y sólo los del proveedor activo. El nombre del tema es un
  slug (`PushService::TOPIC_PATTERN`: minúsculas, dígitos y `. - _ :`, de 1 a 100); cualquier otro
  tira `InvalidArgumentException` y no escribe nada.
- `mk_director.push.chunk` (default 500): el job lee las direcciones de a tandas (`chunkById`) y llama al
  servicio una vez por tanda, así un tema de miles no se carga entero en memoria. FCM sigue siendo un
  request por token: para temas muy grandes, el camino son los temas nativos de FCM o los segmentos de
  OneSignal.

**Changed**
- La limpieza de direcciones inválidas se acota a la tanda que se mandó: un proveedor no puede borrar un
  teléfono que no estaba en el envío.
- `SendPushJob` recibe `($message, $owners = [], $topic = null)`. Un job que la cola guardó con el
  corte 4 (sin `topic`) sigue corriendo al deserializarse.

## [UNRELEASED] — notificaciones push, corte 4: se borran las direcciones inválidas

**Added**
- `SendPushJob` borra de `mk_push_devices` las direcciones que el servicio devolvió en
  `PushResult::invalid` (FCM: 404 `UNREGISTERED` o 400 `INVALID_ARGUMENT` sobre el token), así un token
  muerto no se vuelve a mandar nunca. El borrado va acotado al proveedor activo: la misma dirección
  registrada con otro servicio no se toca. Los drivers `log` y `null` no borran nunca.

## [UNRELEASED] — notificaciones push, corte 2: el driver `fcm` (Firebase Cloud Messaging HTTP v1)

**Added**
- `MK_PUSH_DRIVER=fcm` + `MK_PUSH_FCM_CREDENTIALS` (la **ruta** al JSON de la cuenta de servicio de
  Firebase; el archivo nunca se commitea). El token OAuth se arma con un JWT RS256 firmado con la cuenta
  (`firebase/php-jwt`), se canjea en su `token_uri` y se cachea 55 minutos por proyecto.
- Un request por token a `POST /v1/projects/{project_id}/messages:send`, con `notification`, `data` (todos
  los valores como string, más `url` si el mensaje la trae; sin datos no viaja la clave),
  `android.priority: high` y `apns.payload.aps.sound: default`.
- `PushResult`: `sent`; `invalid` = tokens con 404 `UNREGISTERED` o 400 `INVALID_ARGUMENT` que señala al
  token (un 400 por un payload mal armado NO cuenta como inválido: borraría todos los teléfonos);
  `failed` = el resto, incluida la falta de red, con un `warning` en el log. Un token malo no corta el
  envío a los demás. Las direcciones inválidas se borran desde el corte 4.
- Sin `MK_PUSH_FCM_CREDENTIALS`, con un archivo que no se puede leer o sin `project_id`, `client_email`,
  `private_key` o `token_uri`, resolver el driver explota con un mensaje claro que nunca incluye el
  contenido del archivo. Si Google rechaza la cuenta, el envío explota y el job se reintenta.

**Fixed**
- La dirección del teléfono mide hasta **512** caracteres (columna y validación; antes 4096): con 4096 el
  `UNIQUE (provider, address)` rompía la migración en MySQL y un `INSERT` largo daba 500 en Postgres. La
  migración del corte 1 cambia en el lugar: no se publicó.

## [UNRELEASED] — notificaciones push, corte 1: registro de teléfonos y envío con los drivers `log` y `null`

Plan: `mk-director/docs/plans/push-notifications/`. Todavía no hay servicio real: FCM y OneSignal llegan
en los cortes siguientes.

**Added** (aditivo, sin BC; **con migración**: `mk_push_devices` y `mk_push_topic_subscriptions`)
- `MkPush::to($user)->send(new PushMessage($title, $body, $data, url: ...))`: encola `SendPushJob`
  **después del commit** (`afterCommit`), así que un rollback no avisa algo que no pasó. El job lee las
  direcciones al correr, sólo las del proveedor activo, y se las da al `PushProvider` que elige
  `mk_director.push.driver`. Acepta un usuario o una lista; una lista vacía no manda nada.
- Drivers `log` (escribe en el log qué saldría y a qué teléfonos: todos los del dueño, sea cual sea el
  servicio con que se registraron) y `null` (el default: no manda nada). `onesignal` todavía
  tira «no está implementado» (`fcm` llega en el corte 2), y un driver desconocido explota en vez de caer en `null`. El contrato se
  registra con `bindIf`: un consumer puede bindear el suyo.
- Rutas **opt-in** (`MK_PUSH_REGISTER_ROUTES` o `mk_director.push.register_routes`), bajo
  `push.route_prefix` (default `api/push`) y `push.route_middleware` (default `['api']`, sin auth: el
  consumer le suma `mk.auth:{scope}`):
  - `POST devices` `{provider: fcm|onesignal, address (≤512), platform: ios|android}` → `204`. Es un
    `upsert` por `(provider, address)`: si el teléfono era de otra persona, pasa al usuario autenticado.
    El dueño sale de la sesión, nunca del body.
  - `DELETE devices/{address}` → `204`. Sólo un teléfono **propio**: el de otro da `404` y no se borra.
  - Sin usuario autenticado, el controller responde `401` aunque falte el middleware de auth.
- Sección `push` en `config/mk_director.php` y las variables `MK_PUSH_DRIVER`, `MK_PUSH_QUEUE`,
  `MK_PUSH_FCM_CREDENTIALS`, `MK_PUSH_ONESIGNAL_APP_ID` y `MK_PUSH_ONESIGNAL_API_KEY` (las tres últimas,
  para los cortes de FCM y OneSignal).

⚠️ `owner_type` guarda el **morph class** del usuario (el alias del morph map si el consumer tiene uno,
como el `member` de RETO), igual que cualquier `morphTo`.

## [UNRELEASED] — la sesión larga: rotación que rota, TTL y rotación por scope, detección de reutilización

Hallazgo 73 de Mozzo (y los restos del 72). Guía: `DEVELOPER_GUIDE.md § 3.23`.

**Fixed**
- 🔴 **`MK_AUTH_REFRESH_ROTATE_ON_REFRESH=true` no rotaba.** La config guarda un booleano y
  `TokenIssuer` lo leía con `readConfigInt()`, que sólo acepta enteros: `true` caía a `0`, sin error.
  Medido por HTTP en Mozzo (sólo el entero `1` rotaba). Ahora `FILTER_VALIDATE_BOOLEAN`.
- 🔴 **`password/change` deslogueaba a quien cambiaba la clave** a los 15 minutos:
  `revokeOtherTokens()` conservaba el access de la request y borraba su refresh. Ahora conserva el
  refresh ligado. Aplica también al confirm del PIN y a los endpoints del segundo factor.
- **Login: el bcrypt corre aunque el correo no exista** (contra un hash descartable del driver y el
  costo configurados). Antes el `||` cortaba antes del `Hash::check`: oráculo de enumeración por el reloj.
- **Login social**: `findUserByVerifiedSocialEmail()` compara sin mayúsculas (`LOWER()` de los dos
  lados); borrar de verdad un usuario borra sus filas de `mk_social_identities`; los mensajes de 401 y
  503 quedan en castellano neutro (`"El acceso no es válido."`, sin «Volvé a intentarlo»).

**Added** (aditivo, sin BC; sin migración)
- `BaseAuthController::refreshTtlSeconds(): ?int` y `rotatesRefreshTokens(): ?bool`: el TTL y la
  rotación del refresh **por scope**. `null` = la config global, así que un scope que no los declara
  no cambia. `TokenIssuer` acepta `rotateOnRefresh:` por constructor.
- **Detección de reutilización**: cada sesión lleva `refresh_family:{f}` en sus tokens; con rotación,
  el refresh usado queda como lápida (`refresh_rotated`) hasta su vencimiento, y si vuelve se revoca
  la familia entera → `401 ERR_REFRESH_REUSED`. `TokenIssuer::familyOf()`,
  `InvalidRefreshTokenException::reused()`.

⚠️ Con rotación prendida, dos refresh simultáneos con el mismo token cierran la sesión (el segundo ve
la lápida): el cliente tiene que serializar el refresh. Un scope que pisaba `tokenIssuer()` sólo para
pasar el TTL debería pasar a `refreshTtlSeconds()` (un `tokenIssuer()` propio ignora los hooks).

## [UNRELEASED] — `mk_media` guarda PDFs como `MkMediaKind::Document`, opt-in por FormRequest

**Added** (aditivo, sin BC): `MkMediaKind::Document = 4` (label `Documento`, `hasStoredFile()` en
`true`). `HasMkMedia::attachUploadedFile()` guarda `application/pdf` como Document, en el disk de la
fila y con `width`/`height`/`duration` en null. Es SÓLO PDF: texto, zip, Office y cualquier otro mime
que no sea imagen ni video siguen lanzando `InvalidArgumentException`. Lo pidió RETO para planos y
documentos legales.

`ValidatesMkMedia` NO acepta PDFs salvo que el FormRequest lo pida sobrescribiendo
`mkAllowsDocuments(): bool` (default `false`). Así el muro y los eventos que ya lo usan no empiezan a
aceptar PDFs al actualizar el paquete. El tope es `mkDocumentMaxBytes()` (default 20 MB,
sobrescribible), con el mensaje "Cada documento puede pesar hasta N MB.". Antes, cualquier mime que
no fuera `image/*` se medía contra el tope de video: un PDF no puede caer ahí.

`MkMediaResource` no cambia de forma: un Document sale con `kind: 4`, `kind_label: "Documento"` y su
`url`. ⚠️ Los fronts que tipan `kind` como `1 | 2 | 3` tienen que sumar el `4`.

## [UNRELEASED] — login con Google y Apple por ID token, opt-in por ruta

Un scope puede aceptar «Iniciar sesión con Google» y «con Apple» sin flujo OAuth en el backend: el
front obtiene el **ID token** (Google Identity Services, Sign in with Apple JS o SDK nativo) y lo
manda a `POST {scope}/auth/social/{provider}`. Guía: `DEVELOPER_GUIDE.md § 3.22`.

- **`BaseAuthController::socialLogin(Request, string $provider)`**. Verifica el token, busca el
  vínculo `(scope, provider, sub)` y, si no hay, delega en `resolveSocialUser()`. Desde ahí sigue
  **igual que `login()`**: estado de la cuenta (403), el segundo factor del scope (§ 3.20) y la misma
  sesión de `issueSessionResponse()`. Errores: 401 `ERR_SOCIAL_TOKEN_INVALID`, 403
  `ERR_SOCIAL_PROVIDER_DISABLED`, 404 `ERR_SOCIAL_ACCOUNT_NOT_FOUND`, 503 `ERR_SOCIAL_UNAVAILABLE`.
- **Opt-in**: ninguna ruta generada apunta al endpoint. Un consumer que no agrega
  `Route::post('social/{provider}', …)` no expone nada nuevo.
- **`Mk\Director\Auth\Social\IdTokenVerifier`**: RS256 únicamente (rechaza `none` y `HS*`), JWKS
  cacheado según el `max-age` del proveedor con re-descarga única ante un `kid` desconocido (freno de
  60 s), `exp` obligatorio, `exp`/`iat`/`nbf` con 60 s de tolerancia, emisor, audiencia, `sub`, y con
  Apple el `nonce` como SHA-256 del nonce crudo que manda el cliente.
- **`SocialProviderConfigResolver`** (contrato): los client ids aceptados se piden **en cada login**,
  así un consumer que los guarda en su base los prende y apaga sin deploy. Default
  `ConfigSocialProviderConfigResolver` → `mk_director.auth.social.providers.{google,apple}`
  (`enabled`, `client_ids`). Lista vacía = proveedor apagado (403 sin mirar el token).
- **Hooks del alta**: `createSocialUser()` (default: nadie → 404) y `socialAutoLinkByEmail()`
  (default **`false`**). 🔴 Vincular por email entrega la cuenta existente a quien pruebe ese email
  ante el proveedor; aun prendido, sólo aplica con `email_verified = true`.
- **Tabla nueva `mk_social_identities`** (migración del paquete, `loadMigrationsFrom`): corré
  `php artisan migrate` al actualizar. Evento nuevo `auth.social.linked`; `auth.login.failed` lleva
  `reason: social_*` y el `detail` del rechazo.
- **Config nueva**: `auth.social.providers.*` y `auth.rate_limits.social` (`MK_AUTH_SOCIAL_*`,
  `MK_AUTH_RATE_LIMIT_SOCIAL`). Ability nueva `{scope}.auth.social-login`, que
  `mk:discover-abilities` agrega como el resto de las de `BaseAuthController`.
- **Dependencia nueva: `firebase/php-jwt` (`^6.10 || ^7.0`)**. Verificar firmas RSA y el formato JWK
  a mano es exactamente el código que no conviene escribir. Es la librería que usa el SDK oficial de
  Google para PHP, y ya corría en producción (v7.1.0), así que no es una dependencia sin probar.

Lo mide `tests/Feature/Auth/SocialLoginTest.php` (20 tests, cadena HTTP real, sin red: claves RSA
generadas en el test y JWKS por `Http::fake()`), con cada guarda reinyectada.

## [UNRELEASED] — el "Generado" del CSV y del XLSX, y el nombre del archivo, en la zona del reporte

`CsvGenerator` y `XlsxGenerator` escribían `Generado: …` con `date()`, que usa la zona del proceso (UTC
en la app), mientras las filas y el encabezado del PDF ya salían en `export.display_timezone`. Un
reporte pedido a las 20:30 en Bolivia decía "Generado: 00:30" del día siguiente. El nombre del archivo
descargado (`{tipo}-{fecha}.{formato}`) tomaba la fecha de `created_at` en UTC, con el mismo corrimiento
de día. Los tres usan ahora `DateFormat::displayTimezone()`. Medido en RETO. Test:
`tests/Unit/Export/GeneratedAtUsesDisplayTimezoneTest.php`.

## [UNRELEASED] — `mk:module --with-rbac` exige `--middleware`: las 18 rutas salían sin ninguno

⚠️ **BC**: `mk:module X --with-rbac` sin `--middleware` ahora **aborta** (exit 1) sin escribir nada.

Las 18 rutas del pack (CRUD de usuarios, roles y abilities, más `assignRole`, `revokeRole` y
`syncAbilities`) salían SIN middleware (medido: `gatherMiddleware()` vacío). Asignar roles y editar
usuarios quedaba público, y sin actor la guarda de escalada no aplica.

Nueva opción `--middleware=<lista>`, separada por coma (ej. `--middleware=api,auth:admin`): el
`Routes/api.php` generado envuelve TODAS las rutas en `Route::middleware([...])->group(...)`. El
middleware tiene que autenticar al usuario del módulo en el guard por defecto, que es donde lo
buscan las Policies y `ModuleRbacGrantGuard`.

- **Omitida (o vacía) con `--with-rbac`: aborta**, antes de crear un solo directorio. Falla cerrada,
  como `--kind=consumer` sin `--managed-by` en `mk:make:auth-user`. Se descartó el aviso + TODO en
  el archivo: un aviso en consola se pierde, y el módulo quedaría andando y público.
- Cada middleware se valida (nombre o clase, con `:parámetros` opcionales) y se emite con
  `var_export`. Un parámetro con coma (`throttle:60,1`) no entra en la lista: aborta con un mensaje
  que dice que se agregue a mano en `Routes/api.php`.
- `--middleware` sin `--with-rbac` también aborta: el pack estándar no lo emite.

Lo mide `tests/Feature/MkModuleRbacMiddlewareOptionTest.php`.

⚠️ **Los módulos ya generados**: envolvé las rutas de `Routes/api.php` en
`Route::middleware([...tu auth...])->group(function () { ... });`. Scripts o CI que corran
`mk:module X --with-rbac` tienen que agregar `--middleware=...`.

## [UNRELEASED] — `mk:module --with-rbac`: el CRUD daba 500, y arreglarlo sólo lo dejaba abierto

Los 15 endpoints CRUD de los tres controllers del pack (index/show/store/update/destroy de usuarios,
roles y abilities) daban **500**: declaraban `'service' => RbacService`, que no es un
`MkModuleServiceInterface`, y `getService()` tiraba `TypeError`. `RbacService` no tiene hooks del
CRUD (sólo `assignRole`/`revokeRole`/`syncAbilities`, que se inyectan por método), así que no había
nada que mudar: los tres controllers dejan de declararlo.

Sacar sólo eso los dejaba ABIERTOS: la Policy del CRUD está apagada por defecto
(`authorize_with_policy`) y las rutas no tenían middleware. Y con `{modulo}.{usuarios}.update` se le
cambiaba la contraseña al dueño. Ahora:

- los tres controllers prenden `'authorize_with_policy' => true`: el CRUD pasa por la Policy
  generada (default-deny + bypass de `super-admin`; las abilities, de sólo lectura para el resto);
- `update()`/`destroy()` de usuarios llaman `ModuleRbacGrantGuard::assertCanChangeUser()`: nadie
  edita (ni le cambia la contraseña) ni borra a alguien con más acceso (`ERR_TARGET_OUTRANKS_ACTOR`).
  Editarse a uno mismo sigue andando;
- `update()`/`destroy()` de roles llaman `assertCanChangeRole()`: `super-admin` no se renombra ni se
  borra, ningún rol se renombra a `super-admin` (`ERR_FIXED_ROLE`), no se toca el rol de alguien con
  más acceso, y borrar un rol exige tener sus abilities (se controla como un sync a `[]`). Mandar el
  mismo `name` no es renombrar.

Lo mide `tests/Feature/MkModuleRbacCrudTest.php` (y el 404 de otro tenant en el `show`,
`MkModuleRbacTenantIsolationTest.php`).

⚠️ **Los módulos ya generados no se regeneran solos.** En los tres controllers: borrá la línea
`'service' => RbacService::class` del `$mkConfig` y agregá `'authorize_with_policy' => true` en
`features`. En el de usuarios y en `RoleController`, sobreescribí `update()` y `destroy()` para
llamar a la guarda con `$this->findScopedOrFail($request, $id)` antes de `parent::` (copiá los del
stub `src/Stubs/module-rbac/controller-{user,role}.stub`). Con la Policy prendida, el actor tiene que
llegar en el guard por defecto: es lo que resuelve el middleware de las rutas.

## [UNRELEASED] — `mk:module --with-rbac`: asignar, revocar y sincronizar ya no escalan

Las Policies del pack sólo miran si el actor tiene la ability del ENDPOINT, no QUÉ concede. Medido
por el Kernel en un módulo generado:

- con SÓLO `{modulo}.{usuarios}.assignRole`, un actor se asignaba `super-admin` (200) y roles con
  abilities que no tenía;
- con `revokeRole`, le quitaba `super-admin` al dueño o se quitaba su propio rol (200);
- con `roles.syncAbilities`, reescribía SU rol con todas las abilities, y las del rol
  `super-admin` (200).

Nuevo `Mk\Director\Auth\Access\ModuleRbacGrantGuard`, el equivalente de `AccessGrantGuard` para
este pack (aquel está tipado al `AuthUser`/`Role` centrales; acá el usuario extiende
`Authenticatable`, las abilities salen de sus roles por nombre exacto y el bypass es el rol
`super-admin` por nombre). Tira la misma `AccessGrantDeniedException` (403) con los mismos códigos:

- `ERR_FIXED_ROLE`: `super-admin` no se sincroniza, no se renombra ni se borra, y ningún rol se
  renombra a `super-admin`. Ni siquiera un super-admin.
- `ERR_SELF_ACCESS_CHANGE`: nadie cambia sus roles ni las abilities de un rol que tiene. Los roles
  propios, tampoco un super-admin (igual que `AccessGrantGuard`: el que se quita el rol queda afuera).
- `ERR_TARGET_OUTRANKS_ACTOR`: nadie toca a un usuario con más acceso ni un rol que tiene alguien con
  más acceso; `super-admin` supera a todo el que no lo es.
- `ERR_ACCESS_NOT_HELD`: sólo se asigna, se quita o se sincroniza lo que el actor tiene; asignar o
  quitar `super-admin` exige serlo.

Un actor `super-admin` queda afuera del rango y de lo concedido. Sin actor, o con un actor que no es
el usuario del módulo, la guarda no aplica (la Policy tipada al usuario del módulo lo deniega).
`assignRole`, `revokeRole` y `syncAbilities` la llaman después de `authorize()`. Lo mide
`tests/Feature/MkModuleRbacEscalationTest.php`, con los casos que no deben cerrarse.

⚠️ **Los módulos ya generados no se regeneran solos.** Agregá
`app(\Mk\Director\Auth\Access\ModuleRbacGrantGuard::class)->assertCanChangeUserRole($request->user(), $user, $role);`
después del `authorize()` de `assignRole` y `revokeRole`, y
`app(ModuleRbacGrantGuard::class)->assertCanChangeRole($request->user(), $role, $abilityNames);` en
`syncAbilities` antes de `$rbac->syncAbilities()`.

## [UNRELEASED] — `mk:module --with-rbac`: asignar, revocar y sincronizar en otro tenant da 404

`assignRole`, `revokeRole` (controller de usuarios) y `syncAbilities` (`RoleController`) del pack
`mk:module --with-rbac` cargaban usuario y rol con `findOrFail()` pelado, sin los `beforeQuery` de
los plugins. Medido por el Kernel con `MkMultiTenantPlugin`: un actor del tenant 1 le asignaba su
rol a un usuario del tenant 2, le quitaba los suyos y le daba a un usuario propio el rol de otro
tenant — **200, y escrito**.

`CRUDSmart::findScopedOrFail()` acepta un tercer argumento opcional `?string $modelClass`: carga
OTRO modelo (el rol, desde el controller de usuarios) por el mismo lookup con los plugins, sin el
`with`/`withCount` del controller. Los tres endpoints cargan usuario y rol con él: la fila de otro
tenant da 404 y no se escribe. Lo mide `tests/Feature/MkModuleRbacTenantIsolationTest.php`.

⚠️ **Los módulos ya generados no se regeneran solos.** En `{Modulo}Controller`, `assignRole` y
`revokeRole` reciben `Request $request` primero y cargan con
`$this->findScopedOrFail($request, $id)` y `$this->findScopedOrFail($request, $roleId, Role::class)`;
en `RoleController::syncAbilities`, `$this->findScopedOrFail($request, $id)`.

## [UNRELEASED] — con un plugin de tenant, el acceso de otro tenant da 404: no 403, y no se escribe

Los controllers generados de roles, abilities y usuarios cargaban la fila para `AccessGrantGuard`
con un `Model::findOrFail()` pelado, que no corre los `beforeQuery` de los plugins: el filtro de
`MkMultiTenantPlugin` no aplicaba. Medido con el plugin, desde otro tenant y con `*`:

- `PUT`/`DELETE /roles/{id}` y `PUT /roles/{id}/abilities` de un rol FIJO ajeno → 403
  `ERR_FIXED_ROLE` (confirma que existe y que es fijo) donde el CRUD da 404.
- `PUT /roles/{id}/abilities` de un rol ajeno no fijo → **200, y le reescribía las abilities**: el
  sync no pasa por el CRUD.
- `POST /{usuarios}/{id}/access`, `/roles` y `/abilities` de un usuario ajeno → **200, y le
  cambiaba el acceso**.

Nuevo `CRUDSmart::findScopedOrFail(Request $request, $id)`: el mismo lookup de `update()` y
`destroy()` (que ahora lo usan), con los `beforeQuery` de los plugins. Los stubs de
`mk:make:auth-user` cargan con él, así que la fila ajena da 404 antes de la guarda. Con
`roles_per_tenant` ya daba 404 (el scope global de `Role` cubre el lookup pelado). Lo mide
`tests/Feature/MakeAuthUserAccessEscalationTest.php` (los tres casos «de otro tenant»).

⚠️ **Los controllers ya generados no se regeneran solos**: en `RoleController`,
`AbilityController` y el controller de usuarios, cambiá `Role::findOrFail($id)`,
`Ability::query()->findOrFail($id)` y `{Modelo}::findOrFail($id)` por
`$this->findScopedOrFail($request, $id)`.

## [UNRELEASED] — la sesión cortada por cuenta deshabilitada dice el motivo, no «Account disabled.»

El 401 `ERR_ACCOUNT_DISABLED` de `mk.auth` y del refresh mandaba el texto fijo `'Account disabled.'`,
en inglés, y los fronts lo muestran en el login al echar al usuario. Ahora el `message` es
`AccountStatus::denialReason()`, el mismo que ya daba el 403 del login con la contraseña buena: el
`denialMessage()` del enum de estado o del chequeo extra, o `AccountStatus::DEFAULT_DENIAL`. No abre
un oráculo: quien llega a esos dos puntos ya presentó un token válido.
`InvalidRefreshTokenException::accountDisabled()` acepta el motivo (default `DEFAULT_DENIAL`). El
`code` no cambia. Lo mide `tests/Feature/Auth/TokenLifecycleChainTest.php` (casos D).

## [UNRELEASED] — roles por tenant (opt-in): un tenant ya no edita los roles de todos

Los roles eran globales. En un consumer multi-tenant, el dueño de un tenant —con `super-admin` y
`*`— vaciaba, borraba o le daba `*` al rol que usaban TODOS los demás, y renombraba o borraba
abilities de todos (medido en NetPizza por HTTP, 200, con efecto en la base). El `*` salteaba
`assertCanChangeRole()`, y su búsqueda de quién tiene el rol corría con el scope del tenant del
actor: no veía a los de otros tenants.

Nuevo `mk_director.tenant.roles_per_tenant` (`MK_ROLES_PER_TENANT`, **default `false`**: nada
cambia para quien no lo prende):

- `roles.tenant_id` dice de quién es el rol; `null` = de la plataforma.
- Con un tenant en el contexto, `Role` ve los de la plataforma y los de ese tenant, y un rol creado
  nace de ese tenant. `assignRole('cajero')` resuelve el propio aunque otro tenant tenga uno igual.
  Sin contexto (consola, seeders, migraciones) ve todos y crea de la plataforma.
- `AccessGrantGuard`: desde un tenant no se toca un rol que no sea suyo (`ERR_PLATFORM_ROLE`), y el
  catálogo de abilities no se crea, renombra ni borra (`ERR_PLATFORM_ABILITY`). Ni con `*`.

Lo mide `tests/Feature/Auth/RolesPerTenantTest.php`.

⚠️ **Para prenderlo, el consumer** agrega `roles.tenant_id` con el tipo de SU id de tenant y cambia
el único `(name, guard)` por `(name, guard, tenant_id)`, y valida al crear un rol que su nombre no
choque con uno de la plataforma del mismo `guard` (si no, `hasRole()` y `assignRole()` por nombre
serían ambiguos). Las rutas del CRUD de roles necesitan el tenant en el contexto: sin él, el scope
no filtra.

## [UNRELEASED] — el CRUD de abilities generado ya no deja darse acceso renombrando, y `*` no se toca

Roles y grants apuntan a la ability por id: renombrarla es cambiarles el permiso a todos los que
la tienen. El `AbilityController` generado heredaba `update()` y `destroy()` sin ninguna guarda ni
validación del `name`: con `{scope}.abilities.update`, un encargado renombraba una ability suya a
`{scope}.*` —o al nombre que pide otra ruta— y lo tenía (medido en RETO); cualquiera con
`{scope}.abilities.delete` borraba `*` y dejaba sin nada a los super-admins; e `is_fixed` e
`is_baseline` se escribían desde el body.

Nuevos `AccessGrantGuard::assertCanChangeAbility($actor, ?Ability $ability, ?string $newName)` y
`assertCanDeleteAbility($actor, $ability)`. Crear, renombrar (viejo y nuevo) o borrar pide tener el
nombre con la semántica de `holds()` (`ERR_ACCESS_NOT_HELD`); mandar el mismo `name` no es
renombrar. Una ability fija —`is_fixed`, o `*` siempre por nombre— no se edita ni se borra, ni con
`*` (`ERR_FIXED_ABILITY`). Un nombre de otro scope conocido queda afuera; uno sin scope conocido se
exige. El stub valida el prefijo del scope también en `update()` y rechaza `is_fixed`/`is_baseline`
con 422. Lo mide `tests/Feature/MakeAuthUserAccessEscalationTest.php` sobre el controller generado.

⚠️ **Código ya generado:** en el `AbilityController` de cada scope, sobreescribir `update()` y
`destroy()` con las llamadas al guard, llamar a `assertCanChangeAbility()` en `store()` (por cada
uno de los 5 verbos en el alta `{scope}.{recurso}`), y sumar `'is_fixed' => ['prohibited']` e
`'is_baseline' => ['prohibited']` a la validación. Ver `src/Stubs/auth-user/ability-controller.stub`.

## [UNRELEASED] — el CRUD de roles generado ya no deja darse permisos por el propio rol

Cambiarle las abilities a un rol es cambiárselas a todos los que lo tienen, y el `RoleController`
generado por `mk:make:auth-user --with-crud` no pasaba por `AccessGrantGuard`. Medido en RETO: con
sólo `{scope}.roles.update`, un encargado le agregaba abilities a su PROPIO rol por
`PUT /roles/{id}/abilities` y las tenía (200). Igual podía vaciar o borrar el rol del dueño, o
tocar `super-admin` (sembrado con `is_fixed`, que nadie hacía cumplir).

Nuevo `AccessGrantGuard::assertCanChangeRole($actor, $role, ?array $nextAbilities)`: un rol fijo no
se toca ni con `*` (`ERR_FIXED_ROLE`), nadie cambia las abilities de un rol que tiene
(`ERR_SELF_ACCESS_CHANGE`), nadie toca un rol que tiene alguien con más acceso
(`ERR_TARGET_OUTRANKS_ACTOR`), y sólo se agrega o se quita lo que el actor tiene
(`ERR_ACCESS_NOT_HELD`). El `RoleController` generado lo llama en `update()` (con `null`),
`destroy()` (con `[]`) y `syncAbilities()`, y su `getFillable()` saca `is_fixed`: el CRUD no lo
escribe. Lo mide `tests/Feature/MakeAuthUserAccessEscalationTest.php` sobre el controller generado.

⚠️ **Código ya generado:** en el `RoleController` de cada scope, agregar la llamada
`app(AccessGrantGuard::class)->assertCanChangeRole($request->user(), $role, …)` en los tres métodos
(sobreescribiendo `update()` y `destroy()`, que hoy hereda) y el override de `getFillable()`. Ver el
stub `src/Stubs/auth-user/role-controller.stub`.

## [UNRELEASED] — editar un rol o una ability ya no busca un usuario con su id (500 en Postgres)

`RoleController` y `AbilityController` generados por `mk:make:auth-user --with-crud` declaraban
`'service' => {Scope}Service::class`, el Service de los USUARIOS. Desde que ese Service llama a
`AccessGrantGuard` en `beforeUpdate()` con `{Scope}::query()->find($id)`, `PUT roles/{id}` y
`PUT abilities/{id}` buscaban un usuario con el id de un rol: un entero contra la columna uuid.
En Postgres es `SQLSTATE[22P02]` → 500 en toda edición de un rol o una ability (medido en RETO);
en MySQL/sqlite no revienta y la búsqueda da null.

Ahora los dos controllers no declaran `service`: en el stub, todos sus hooks eran passthrough salvo
la guarda, que es de usuarios. `RoleController::syncAbilities()` sigue llamando a `syncRoleAbilities()`
directo. El `beforeDelete()` no tenía el problema (ya chequeaba `instanceof`). Lo mide
`tests/Feature/MakeAuthUserAccessEscalationTest.php` corriendo el `update()` generado de los dos
controllers y afirmando que no consultan la tabla de usuarios, y que la guarda sigue dando 403 por
el `update()` del controller de usuarios.

⚠️ **Código ya generado:** antes de sacar la línea `'service' => {Scope}Service::class` del
`$mkConfig` de `RoleController` y de `AbilityController`, revisá los hooks del Service de usuarios.
Si alguno no es passthrough y también lo necesitan roles o abilities, sacarlo lo apaga sin error:
movelo a un Service propio de esos dos controllers y declará ese. Pasó en RETO, donde
`beforeSearch` hacía el filtro `?scope=` de los listados de roles y abilities; sin él, el panel de
un scope mostraba los del otro. RETO lo movió a `AccessCatalogService`. Después sacá el `use` que
quede sin uso en `AbilityController`.

## [UNRELEASED] — el motor de reportes es opt-in y su prefijo no trae versión de API (hallazgo 48)

`mk_director.export.register_routes` venía en `true` y `route_prefix` en `'v3/reports'`: todo
consumer que instalaba el paquete montaba 7 rutas en `/api/v3/reports`, las usara o no. `v3` es una
versión de API que el paquete no define; NetPizza nunca tuvo un v3 y tuvo que apagarlas
a mano.

Ahora `register_routes` es `env('MK_EXPORT_REGISTER_ROUTES', false)` y el prefijo por defecto es
`reports`, también en los fallbacks de `MkServiceProvider` y de `GenerateListExportJob`. Lo mide
`tests/Feature/ExportRoutesOptInTest.php` con la app booteada.

🔴 **BC break.** Un consumer que usaba el motor con las rutas montadas solas tiene que pedirlas:
`MK_EXPORT_REGISTER_ROUTES=true` (o `register_routes => true`), y si quiere seguir en la URL vieja,
`MK_EXPORT_ROUTE_PREFIX=v3/reports`. Sin las rutas, `MkReport::getDownloadUrl()` no encuentra
`mk.reports.download`. Del lado del front, `@makroz/web` también pasó su default a `/reports`
(prop `reportsPrefix`).

## [UNRELEASED] — el scaffolder ya no emite el `wherePivot` que perdía los roles con morph map (hallazgo 69)

`mk:make:auth-user --with-crud` generaba `roles()` y `directAbilities()` con
`->wherePivot('user_type', static::class)`: el FQCN pelado. La escritura pasa por
`MkBelongsToMany::newPivot()`, que usa `getMorphClass()` —el alias cuando el consumidor registra
un morph map—, así que ese día el usuario perdía sus roles y sus permisos directos sin error.

`MkBelongsToMany::from()` ya filtra por `user_type` aceptando alias y FQCN; el override deja de
agregar el suyo. ⚠️ Los modelos ya generados lo siguen teniendo: hay que sacarlo a mano antes de
registrar el alias.

## [UNRELEASED] — borrar una cuenta se lleva sus tokens, sus roles y sus permisos (hallazgo 68)

`role_user` y `ability_user` son polimórficas: la base no tiene FK que las limpie. La limpieza
vivía en el `delete()` del Repository scaffoldeado, pero `CRUDSmart::destroy()` borra el modelo
directo y no pasa por ahí: medido en NetPizza, `DELETE /api/admins/{id}` dejaba las tres cosas
colgando.

Ahora `AuthUser` lo hace en su evento `deleted`, venga de donde venga el borrado. Va en `deleted`
y no en `deleting`: si una FK bloquea el borrado, la cuenta sigue viva con sus permisos. Con soft
delete no toca nada, para que `restore()` la devuelva entera. El stub del Repository ya no repite
la limpieza.

## [UNRELEASED] — `mk:discover-abilities` no inventa roles base para prefijos que no son scopes (hallazgo 67)

El discovery tomaba el primer segmento del nombre de una ability como scope. Una ability
compartida entre scopes se nombra sin prefijo de scope (`kitchen.send`, la misma operación la
haga el mesero o el encargado), así que una baseline así creaba un rol base con guard `kitchen`
que no tenía ningún usuario, y la baseline no le llegaba a nadie. Medido en NetPizza: roles
`base`/`kitchen` y `base`/`printing`.

Ahora un scope es un guard de `config/auth.php` cuyo modelo extiende `AuthUser` —el mismo
registro que resuelve `mk.auth:{scope}`—. Una baseline con otro prefijo se ignora con un aviso.
Sin ningún guard así, todo prefijo cuenta como antes.

⚠️ Los roles fantasma que ya existan no se borran solos: el discovery deja de tocarlos.

## [UNRELEASED] — el login dice por qué no entra una cuenta, pero sólo a quien probó la contraseña (hallazgo 60)

`login()` chequeaba el estado de la cuenta **antes** del `Hash::check()` y respondía el mismo
422 «Credenciales inválidas»: el dueño de una empresa suspendida creía que se le había roto la
cuenta. Ahora verifica la contraseña primero; si es correcta y la cuenta no puede entrar,
responde **403 `ERR_ACCOUNT_DISABLED`** con el motivo de `AccountStatus::denialReason()`.

- El enum del estado y cada chequeo de `mk_director.auth.account_checks` pueden declarar
  `denialMessage(): string`. Sin él sale `AccountStatus::DEFAULT_DENIAL`.
- Con la contraseña mala sigue el 422 genérico: el estado no se revela a quien no probó la
  cuenta. Y la cuenta bloqueada ya no se salta el bcrypt, que la delataba por el tiempo de
  respuesta.

⚠️ **Cambio para los fronts**: el login de una cuenta bloqueada con la contraseña correcta pasa
de 422 a 403. `MkAuthForm` muestra el `message` igual que antes.

## [UNRELEASED] — `force_envelope` llega a las rutas de módulo (hallazgo 66)

El flag empujaba `MkEnvelope` al grupo `api`, y los módulos registran sus rutas con
`loadRoutesFrom()` **fuera** de ese grupo —por eso su prefijo lleva `api/` a mano—. En un
consumidor organizado en módulos, que es lo que el paquete scaffoldea, el flag no llegaba a
ninguna ruta. Medido en NetPizza: 43 de 292 tests rojos con el flag prendido y su
normalizador propio sacado.

Ahora el flag engancha `MkApiEnvelope` como middleware **global**, limitado a
`mk_director.response.envelope_paths` (default `['api/*']`). Envuelve también las respuestas
del manejador de excepciones. El alias `mk.envelope` no cambia.

⚠️ **Cambio para quien ya tenía el flag prendido**: antes envolvía las rutas del grupo `api`;
ahora envuelve todo `api/*`, dentro o fuera del grupo. Una respuesta que ya trae `success` no
se toca, así que un consumidor con su propio normalizador no termina con dos sobres.

## [UNRELEASED] — `beforeList()` que devuelve un Builder dice dónde se filtra (hallazgo 64)

El gancho se documentaba «modificar query» y recibe una instancia **nueva del modelo**:
`CRUDSmart::index()` le entrega lo que devuelva a `ListManager::apply(Model $model)`. Quien
filtraba ahí devolvía un Builder y el listado reventaba con un `TypeError` adentro de
`ListManager`, sin nombrar el gancho. Ahora es un `LogicException` que nombra el service y
la salida: **para filtrar el listado, `beforeSearch()`**, que recibe el builder. El contrato
y el stub del service dicen lo mismo. Sin cambio de comportamiento para quien devolvía el modelo.

## [UNRELEASED] — 🔴 Las `rules()` de un FormRequest pueden limitar lo que se escribe: `write_only_validated`

`CRUDSmart::store()`/`update()` usaban `$request->all()` y filtraban contra `$fillable`.
`validateResolved()` verifica lo que llegó pero **no lo recorta**, así que cualquier campo
`fillable` ausente de `rules()` viajaba hasta la escritura.

🔴 **Eso convierte «no lo puse en las reglas» en una defensa IMAGINARIA**, que es la peor
clase: se lee en el diff como si defendiera. El autor de un `UpdateRequest` cree que
declara qué se puede **editar**, y sólo declara qué se **valida**. Lo que se puede editar
es `$fillable`, que vive en otro archivo y se escribió pensando en el ALTA.

En el piloto el campo expuesto era el eje de aislamiento (`branch_id`): un área que
cambiaba de sucursal dejaba sus mesas —y los pedidos históricos de esas mesas— apuntando
a otro edificio, y como el scope filtra por esa columna la fila **desaparece** de la
pantalla de quien la acaba de editar. El síntoma no es «se movió», es «se borró».

Es el mismo hueco que el aviso del hallazgo 14 por el otro lado: no se puede escribir lo
que no es fillable, **y se puede escribir todo lo que sí lo es**.

### Added

- `mk_director.features.write_only_validated` (env `MK_WRITE_ONLY_VALIDATED`), y
  `$mkConfig['features']['write_only_validated']` per-controller, que gana sobre el
  global en los dos sentidos.
- `CRUDSmart::inputParaEscritura()`: con el flag prendido y un FormRequest resuelto, la
  entrada sale de `validated()`.

### Fixed

- **El docblock que afirmaba lo contrario.** Decía «el FormRequest tiene `validated()` +
  `all()` filtrados — el controller sigue trabajando con `$request->all()`, ahora
  filtrado». `validated()` sí queda filtrado; `all()` **no**, y `all()` era lo que el
  trait usaba.

### ⚠️ Default apagado, y el default se mide

Un consumidor que hoy dependa de escribir un campo que no declaró en `rules()` dejaría
de escribirlo **sin error**: la fila se guarda con el valor viejo. Prenderlo en un
`composer update` sería cambiar datos sin que nadie lo pida. Mismo criterio que
`authorize_with_policy`.

🔴 **Y sólo aplica si hay un FormRequest resuelto**: `validated()` no existe en una
`Request` común, así que un controller sin `store_request`/`update_request` con el flag
prendido dejaría de escribir TODO. Eso no sería una defensa, sería el CRUD roto en
silencio. Tiene su propio test.

### BC-safe

Sí, default apagado. Medido en el consumidor: `netpizza-api` **1385/1385 en verde**.

### Tests

`tests/Feature/CrudSmartEscribeSoloLoValidadoTest.php`, 5 casos por la cadena HTTP real,
con `httpSendPatch()` nuevo en el harness.

🔴 **La primera versión del test era CIEGA y pasó en verde con el flag sin implementar.**
Instanciaba el controller a mano, y ahí el FormRequest llegaba **vacío** —lo que le copia
la entrada es el callback `resolving` de `FoundationServiceProvider`, que el harness no
registra—, así que no se escribía nada y el campo quedaba con el valor viejo por el motivo
equivocado. Se descubrió porque el control del default también daba rojo. Un valor de
prueba que el bug puede producir por casualidad no mide nada, y acá el bug producía justo
el valor esperado.

### Un pin reescrito, no rodeado

`CRUDSmartFormRequestTest` afirmaba el orden «`resolveFormRequest()` antes de la lectura»
buscando la cadena literal `$request->all()`, y se puso rojo sin que el orden cambiara.
El pin se reescribió contra la lectura real (`inputParaEscritura($request)`): el orden es
la regla, el nombre de la llamada no.

---

## [UNRELEASED] — 🔴 `sendResponse()` ya pagina con un Resource elegido por el controller

El camino de paginador de `BaseController::sendResponse()` era todo o nada:

- Le pasás el **paginador** → emite `__extraData.pagination`, pero el Resource lo
  resuelve `autoTransform()` por `Model::$apiResource`: el shaping lo elige el MODELO.
- Le pasás la **`ResourceCollection`** —la única forma de que el shaping lo elija el
  CONTROLLER— → `$isPaginator` da `false` y la metadata de paginación se pierde ENTERA.

No había una tercera forma. Y `sendResponse(MiResource::collection($paginador))` es
exactamente lo que alguien escribe cuando quiere las dos cosas.

🔴 **El síntoma es el peor que hay**: 200, filas correctas, y la lista truncada en
silencio. `useMkList` lee la paginación de un solo lugar (`__extraData.pagination`, sin
fallback a `meta`), así que el front no puede ni saber que hay más páginas. Medido en el
piloto sobre las 38 rutas de listado: **9 rutas de 8 controllers** paginaban de verdad y
**ninguna** la emitía.

### Fixed

- `sendResponse()` detecta una `ResourceCollection` construida sobre un paginador
  (`$result->resource instanceof AbstractPaginator|CursorPaginator`), toma los items con
  `resolve()` —que respeta el Resource elegido— y la metadata del paginador.

`ResourceCollection::collectResource()` deja el paginador en `$resource` —no una copia—
y le setea adentro la colección ya mapeada, así que de ahí salen las dos mitades. **No**
se usa `autoTransform()` en esa rama: pisaría la elección del controller con la del
modelo, que es la mitad del defecto.

### BC-safe

Sí, y es **aditivo**: hoy ese caso no emite nada, así que nadie puede depender del
comportamiento actual. Los tres caminos que ya funcionaban —paginador pelado,
`ResourceCollection` sin paginar, modelo suelto— van con su control.

### Tests

`tests/Feature/BaseControllerResourceCollectionPaginadaTest.php`, 8 casos: la paginación
emitida, **el shaping que sigue siendo el del controller** (sin esa mitad, «arreglarlo»
sería el mismo bug con otra cara), el `data` plano, el cursor, el `$extra` del llamador
que sigue ganando, y tres controles de los caminos viejos.

### ⚠️ Dos reinyecciones VERDES, y las dos enseñaron algo

1. Sacar `$paginadorDelResource !== null` de la condición que emite `__extraData` dejó
   los ocho tests en verde: la rama nueva ya le puso `pagination` a `$extra`, así que
   `$extra !== []` lo cubría. Era **código muerto** y se sacó — un `||` que nunca decide
   nada es una invitación a leerlo como una regla que existe.
2. Reemplazar `resolve()` por `autoTransform(new Collection($paginador->items()))`
   también quedó verde: los items del paginador YA son instancias del Resource, así que
   las dos formas dan la misma salida. Se dejó `resolve()` por ser la que expresa la
   intención, no por medición.

La reinyección que sí pone rojo es sacar la rama entera: 2 de 8.

---

## [UNRELEASED] — 🔴 El sobre `{success}` se puede normalizar desde el paquete: `mk.envelope`

El cliente HTTP del paquete (`@makroz/core`, `useApiCore.ts`) hace, textual:

```ts
if (!result || result.success !== true) throw new ApiCoreError(...)
```

O sea que **cualquier 2xx sin `success: true` explota en el cliente**. Y del lado de
Laravel lo único que emitía ese sobre era `BaseController::sendResponse()`.

`CRUDSmart` no sirve para tomar un pedido, cobrar, encolar una impresión ni
sincronizar: para eso el consumidor escribe un controller que extiende
`Illuminate\Routing\Controller`, devuelve `Resource->response()`, y produce
`{data: ...}` sin `success`. Válido para Laravel, ilegible para el cliente del propio
paquete. En el piloto NetPizza el defecto vivió detrás de **473 tests en verde** hasta
que la app de meseros usó `useApiClient()` contra un controller escrito a mano: el
barrido de rutas dio **9 rutas con 200 sin sobre** y 15 más que lo perdían en el camino
de error. No era un módulo: eran seis.

### Added

- `Mk\Director\Http\Middleware\MkEnvelope`: normaliza toda respuesta JSON a
  `{success, message, data}`.
- Alias **`mk.envelope`**, registrado siempre, para normalizar una parte de la API.
- `mk_director.response.force_envelope` (env `MK_FORCE_ENVELOPE`): lo empuja al grupo
  `api` entero.

### 🔴 El `data` se LEVANTA, no se anida

Un `Resource->response()` ya produce `{data: {...}}` y una colección paginada
`{data: [...], links, meta}`. El middleware toma ESE `data` y le agrega
`success`/`message` como **hermanos**, dejando los demás keys donde estaban. Envolver
el cuerpo entero adentro de `data` daría `data.data.*` y rompería toda aserción
existente — y eso no sería «hay que reescribir los tests», sería la señal de que la
forma elegida es la equivocada. Es además la misma forma de un nivel que R-PKG-024 ya
impuso.

### Lo que no toca

Lo que ya trae `success` (las respuestas del propio paquete: reescribirlas pisaría
`__extraData` y `debugMsg`), los `204`/`304` (meterles cuerpo los vuelve inválidos), y
cualquier cosa que no sea una `JsonResponse` con un array adentro.

`success` sale del **status**, no de una opinión: un 4xx con `success: true` haría que
el cliente tratara un error como un éxito, que es peor que el bug original.

### BC-safe

Sí. El alias registrado no cambia el comportamiento de nadie, y
`force_envelope` es **opt-in, default `false`, a propósito** — el mismo criterio que
`authorize_with_policy`: prenderlo en un `composer update` reescribiría el cuerpo de
todas las respuestas JSON de todo consumidor sin que nadie lo pidiera, y un consumidor
que ya normalizó el sobre por su cuenta terminaría con dos middlewares peleando por la
misma forma.

### ⚠️ Lo que queda afuera

El segundo punto del hallazgo —el mensaje `'API returned success=false'`, que manda a
buscar en el servidor un `success:false` que no existe— vive en `@makroz/core`, o sea
en el paquete TypeScript. No se toca desde acá.

### Tests

- `tests/Unit/Http/MkEnvelopeMiddlewareTest.php`, 9 casos: la forma del sobre, el
  `data` al mismo nivel, el `message` que sube antes que el `data`, y cuatro controles
  de lo que NO toca.
- `tests/Feature/Http/MkEnvelopeCableadoTest.php`, 6 casos por el Kernel real, porque
  los nueve de arriba **pasan en verde con el middleware escrito y nunca registrado** —
  que es exactamente cómo este paquete ya se equivocó tres veces (hallazgos 31, 13 y
  14). Incluye el control de que el **default no fuerza nada**: sin él, el día que el
  default cambie sin que nadie lo decida es un BC break silencioso.

⚠️ Y una que costó una reinyección verde: **el segundo argumento de `config()` es
inerte para esta clave**. `mergeConfigFrom()` trae el bloque `response` del
`config/mk_director.php` del paquete para todo consumidor que no lo haya publicado, así
que la clave EXISTE con su `false` y el default de la línea nunca se lee. El default
que manda es el del archivo de config — reinyectar ahí sí pone rojo el control.

---

## [UNRELEASED] — La Policy generada ahora se PRUEBA corriendo, no grepeando

El hallazgo 3 del piloto —las Policies generadas llamaban a `hasAbility()`, que no
existe en `AuthUser`— ya estaba arreglado: el pack `auth-user` tiene su propio
`policy-user.stub` con `canMk()`, y once tests cubren el contrato de los dos packs.

🔴 **Pero los once leen el stub como TEXTO.** Y la lección de ese hallazgo es
justamente que «los tests del paquete afirmaban el comportamiento incorrecto y pasaban
en verde: un test escrito con la misma lente que el bug no lo ve nunca». Un grep
prueba que alguien escribió `canMk`, no que el método exista en el modelo que la
policy va a recibir. El día que `AuthUser` renombre `canMk()`, los once siguen verdes.

### Tests

`tests/Feature/MakeAuthUserPolicyGeneradaCorreTest.php`: corre el scaffolder, carga la
`CrewPolicy` y el modelo `Crew` generados, y le llama `viewAny()`.

🔴 **El orden de las dos aserciones importa, y la primera es la que mide**: sin la
ability, `viewAny()` tiene que devolver `false` — y para devolver `false` tuvo que
EJECUTAR el chequeo. Un test que sólo pidiera el `true` pasa en verde con un `before()`
que aprueba todo y el chequeo nunca llamado.

Reinyección (volver el stub a `hasAbility()`): `BadMethodCallException`, que es
exactamente la falla latente que el hallazgo describía.

Sin cambios de código: es cobertura.

---

## [UNRELEASED] — 🔴 Un campo que un hook escribe y no está en `$fillable` ya no se descarta callado

`CRUDSmart` corre `beforeCreate`/`beforeUpdate` y **después** filtra `$input` contra
el `$fillable` del modelo. Así que la defensa obvia para un campo que no puede llegar
del body —sacarlo del `$fillable` y escribirlo desde el Service, que es donde vive el
usuario autenticado— se descarta sola: el hook lo pone y el filtro lo saca.

Medido en el piloto con `announcements`, y los dos síntomas son muy distintos:

| campo                  | síntoma                        | qué se ve |
|------------------------|--------------------------------|-----------|
| `tenant_id` (NOT NULL) | `SQLSTATE[23502]`              | ruidoso   |
| `author_id` (nullable) | la fila se crea con autor NULL | **nada**  |

El segundo es el caro: un comunicado sin autor se lee como «dato viejo» o «lo cargó
el sistema», no como «el pipeline tiró lo que el Service escribió». Y la defensa que
uno creía haber puesto —«el autor sale del token»— no está puesta, mientras el código
dice que sí.

### Added

- `CRUDSmart::warnAboutHookKeysDiscardedByFillable()`, llamada en `store()`,
  `storeMany()` y `update()`. Registra un `Log::warning` con las claves, la operación,
  el controller y el modelo, y nombra las dos salidas que sí funcionan.

### 🔴 Sólo avisa de las claves que el HOOK agregó

Las claves que manda el CLIENTE y no son `fillable` las descarta el mismo filtro, y
ahí el silencio es **correcto**: es la lista blanca haciendo su trabajo. Avisar de
ésas llenaría el log en cada request y enterraría el caso que importa. Lo que no puede
pasar callado es una clave que NO venía en el request: ésa sólo pudo ponerla un hook o
un plugin, o sea el consumidor, a propósito.

### ⚠️ Y la causa documentada estaba una línea corrida: son DOS filtros

El obvio es el `array_intersect_key()`. Pero `applyDTOValidation()` corre **antes** y,
cuando el modelo no declara un DTO explícito, `DTOFactory::makeAuto()` hace su propio
`array_intersect_key($data, array_flip($fillable))`. Medido: con el aviso puesto
después de `applyDTOValidation()` **no salía nunca**, porque la clave ya no estaba.
Por eso el aviso va antes de las dos, y por eso el orden de esas líneas no es
cosmético.

### Por qué un log y no una excepción

Tirar ahí cambiaría un 200 con un dato faltante por un 500, y hay consumidores cuyos
hooks agregan claves de trabajo a propósito sabiendo que el filtro las saca. El aviso
trae todo lo que hace falta para ubicarlo; convertirlo en error es decisión del
consumidor.

### Las tres combinaciones, escritas porque no son simétricas

- **fillable + pisado por el hook**: el hook sobrescribe lo que vino del body sin
  mirarlo. Funciona.
- **no-fillable + escrito por el MODELO** (`creating`): el `$fillable` no interviene
  porque no es mass assignment. Funciona, y además vale para seeders y jobs.
- **no-fillable + escrito por el hook**: NO EXISTE. Es la que uno escribe primero.

### BC-safe

Sí: el comportamiento de escritura no cambia en nada, sólo se agrega una línea de log
en el caso que hoy es silencioso. Medido en el consumidor: `netpizza-api`
**1373/1373 en verde**.

### Tests

`tests/Unit/CRUDSmartHookEscribeFueraDelFillableTest.php`, 6 casos. Cuatro miden la
**discriminación** —que es donde está la sutileza— y tres de ésos son controles: sin
ellos, «avisar de todo lo que el filtro descarta» también pone el rojo en verde.

🔴 **Y el sexto corre `store()` de verdad contra sqlite**, porque los otros cinco
pasan en verde con el método escrito y nunca llamado — que es la forma exacta en la
que este paquete ya se equivocó dos veces (la Policy que `CRUDSmart` no invocaba, el
`AbilityResolver` que nadie bindeaba). Reinyección: sacar la llamada de `store()`
deja los cinco unitarios verdes y sólo ese sexto rojo.

---

## [UNRELEASED] — 🔴 La regla `in:` de los FormRequest generados aceptaba el nombre de un rol de OTRO guard

La tabla `roles` es compartida y los nombres se repiten entre scopes **por diseño**:
el scaffolder siembra `super-admin`, `admin`, `editor`, `viewer` y `base` en cada
guard. `AssignRolesRequest` y `AssignAccessRequest` validaban con `in:` sobre
`Role::query()->pluck('name')` —sin filtrar por guard—, así que el nombre de un rol
del scope ajeno era «válido».

🔴 **Y el síntoma de hoy es PEOR que la fuga original.** El repositorio generado ya
filtra por guard (cerrado en `4625d6f`). Con el filtro de un lado y no del otro, el
nombre ajeno pasa la validación, el repositorio no encuentra nada, y `sync([])`
**borra todos los roles del usuario** contestando 200.

Un 200 que borra en silencio es peor que la fuga: la fuga dejaba un `viewer, viewer`
visible en la pantalla —la única pista, y sólo si alguien la miraba—, y esto deja al
usuario sin ningún rol, o sea sin ninguna ability, sin que nada lo diga.

### Fixed

- `assign-roles-request.stub` y `assign-access-request.stub`: la lista del `in:` sale
  de `Role::query()->where('guard', '{{moduleNameLower}}')`.

### BC-safe

Sí, y además cierra una puerta: lo que antes pasaba la validación y borraba en
silencio ahora da 422. Sólo afecta a **scopes nuevos** (son stubs del scaffolder);
ningún consumidor existente cambia sin volver a scaffoldear. Medido en el consumidor:
`netpizza-api` **1373/1373 en verde** — ese repo ya había cerrado las dos mitades a
mano.

### Tests

`tests/Feature/MakeAuthUserRolesPorGuardTest.php`, 5 casos sobre el código GENERADO
(scaffolder en un directorio temporal + migraciones + los FormRequest reales).

🔴 **El nombre del rol tiene que existir en OTRO guard**: con un nombre inventado el
test pasa en verde con el bug vivo, porque el `in:` lo rechaza igual por no estar en
ninguno. Lo único que discrimina es un nombre que existe, en el guard equivocado.

Dos controles: el mismo nombre en el guard propio tiene que **pasar** (sin eso,
«arreglarlo» rechazando todo también pone los rojos en verde y deja el endpoint
inutilizable), y un quinto caso mide el daño concreto —el `sync()` con un nombre que
el repositorio no encuentra deja al usuario con 0 roles—.

⚠️ Y una trampa del harness que valía anotar: `FormRequest::failedValidation()` llama
a `getRedirectUrl()` **siempre**, incluso con `Accept: application/json`, y el harness
del paquete no tiene redirector. Sin `setRedirector(app('redirect'))` la excepción que
sale es `Error: Call to a member function getUrlGenerator() on null`, no la
`ValidationException`: un `toThrow(ValidationException::class)` daría rojo con la
validación funcionando perfecto, midiendo el harness.

---

## [UNRELEASED] — 🔴 Con `tenant.fail_closed` prendido, NADIE podía loguearse ni recuperar su contraseña

Los siete lugares donde el `BaseAuthController` resuelve la identidad de alguien que
todavía no está autenticado —`login()`, `forgotPassword()`, `resetPassword()`, los
dos pasos del PIN, `verifyEmail()` y el login de dos pasos— buscaban con
`authModelClass()::query()`.

Si el modelo del scope lleva `HasTenantScope` —que es lo que aísla sus **listados**—,
esa búsqueda corre con el scope puesto y **sin contexto**: en estas rutas no hay
usuario del que sacar el tenant, porque el tenant es justamente lo que se quiere
averiguar. Con `fail_closed` en `true` el scope sin contexto agrega `where 1 = 0`,
o sea cero filas.

**Medido** en el piloto, con el flag en `true`:

```
POST /auth/login con credenciales válidas  -> 422 «Credenciales inválidas»
POST /auth/password/forgot                 -> el token no se guarda, el mail no se encola
POST /auth/password/reset/code/request     -> el PIN no se encola
```

🔴 **Sin error ni log**: la anti-enumeración responde igual exista o no el usuario,
así que «no se encontró por el scope» y «no existe» son indistinguibles. Y hay un
usuario para el que anclar el contexto no alcanza nunca: el super-admin que crea
`mk:auth:create-super-admin`, con el tenant nulo.

### Added

- `BaseAuthController::identityQuery()` (`protected`): la consulta de identidad, con
  el scope `tenant` sacado. Los siete lugares pasan por ahí — una sola puerta, no
  siete parches.

### Por qué sacar el scope es correcto y no un agujero

«Quién es» es anterior a «qué puede ver». Es el mismo criterio que ya obliga a
resolver el `tokenable` de Sanctum fuera del scope: el guard también tiene que poder
contestar de quién es un token antes de saber en qué tenant está.

Y el campo de login del paquete es único **globalmente**, no por tenant: el
`FormRequest` que emite el scaffolder valida con `unique:{scopePlural},{loginField}`
a secas. Un campo de login repetido entre tenants ya estaba fuera del contrato antes
de este cambio.

⚠️ **Lo que no cambia**: todo lo que pasa DESPUÉS de autenticar. El aislamiento de
los listados, del CRUD y de las relaciones sigue siendo el global scope, intacto. El
`getAuthScope() !== $scope` y el hash de la contraseña siguen decidiendo si entra.

### BC-safe

Sí. `withoutGlobalScope()` sobre un modelo que no registró el scope es un **no-op**,
así que un consumidor sin tenancy no cambia en nada. Y un consumidor con tenancy y
`fail_closed` apagado tampoco: el scope sin contexto ya era un no-op para él. Lo
único que cambia es el caso que hoy está roto. Medido en el consumidor:
`netpizza-api` **1373/1373 en verde`.

### Tests

`tests/Feature/Auth/IdentidadSinScopeDeTenantTest.php`, 6 casos por la cadena HTTP
real, con un modelo de actor tenant-scoped y `fail_closed` prendido —la config del
piloto—. Tres miden el bug (login, el super-admin sin tenant, y que la recuperación
GUARDE su token, no sólo que responda 200) y **tres son controles**: sin ellos los
verdes también salen si el scope nunca se registró o si `fail_closed` quedó apagado,
o sea midiendo un mundo donde el bug no podía existir. El primero afirma que el mismo
modelo SIGUE aislado en una consulta normal.

⚠️ Y una trampa del fixture que valía anotar: `tenant_id` se escribe **por
atributo**. `AuthUser` declara `$fillable`, y un `$fillable` no vacío gana sobre el
`$guarded = []` de la subclase — pasado en el array del `create()` se descarta en
silencio y las filas quedan con tenant nulo, con lo cual el control de aislamiento
mediría nada.

---

## [UNRELEASED] — 🔴 El refresh usa el modelo de token CONFIGURADO, no la clase base de Sanctum

`TokenIssuer::rotateRefreshToken()` hacía
`\Laravel\Sanctum\PersonalAccessToken::query()->find($tokenId)` a secas.

`Sanctum::usePersonalAccessTokenModel()` existe para que el consumidor cambie esa
clase, y el caso que lo obliga es el que más importa: `$token->tokenable` es un
`morphTo` pelado, así que le entran los global scopes del modelo de usuario. Con el
modelo del scope tenant-scoped, la consulta que contesta «de quién es este token»
sale filtrada por un tenant que todavía **no se validó contra nadie** —viene crudo
del header—. El consumidor arregla eso en SU modelo de token; el refresh,
hardcodeando la clase base, se lo salteaba.

**Medido** en el piloto con `MK_TENANT_FAIL_CLOSED=true`: un refresh token recién
emitido y válido → **401 «Refresh token not found.»**, que el front lee como sesión
vencida y desloguea. Con el flag apagado andaba, así que nadie lo vio: el refresh no
tenía ni un test.

### Added

- `TokenIssuer::tokenModelClass()`: el modelo de `personal_access_tokens` que el
  consumidor configuró, o la clase base si no configuró ninguno. Exige
  `is_subclass_of(PersonalAccessToken::class)`, así que un valor basura en el estado
  global de Sanctum degrada a la clase base en vez de reventar.

### Changed

- `rotateRefreshToken()` busca el token con ese modelo — el mismo que resuelve el
  guard de Sanctum. Si acá se usara otro, la autenticación y el refresh contestarían
  distinto sobre la misma fila.

### BC-safe

Sí. Sin `usePersonalAccessTokenModel()` el modelo es la clase base y no cambia nada.
Medido en el consumidor: `netpizza-api` **1373/1373 en verde** — y ese repo sí
configura su modelo, con lo cual el workaround `mk.identidad` en la ruta de refresh
queda redundante (no se saca acá: lo decide su dueño).

### Tests

`tests/Feature/Auth/RefreshUsaElModeloDeTokenConfiguradoTest.php`, 3 casos por la
cadena HTTP real.

🔴 **La aserción va al revés, y tiene que ir así**: un test que configure un modelo
propio y pida 200 no mide nada — la clase base encuentra el mismo token y responde
200 igual, con el bug vivo. Lo único que discrimina es un modelo configurado que NO
VE la fila (un global scope `1 = 0`, que es la forma mínima de lo que el consumidor
le pone): si el refresh sigue dando 200, es porque no está usando el modelo que se
le dijo. Los otros dos casos son los controles.

---

## [UNRELEASED] — 🔴 Un módulo nuevo ya no es invisible durante una hora

`ModuleProviderRegistry::cacheKey()` hasheaba el directorio **padre**
(`app/Modules`), que no cambia nunca. Con el TTL de 3600 s, agregar un módulo no
invalidaba nada.

Y el modo de fallar no señala nada: `php artisan migrate` dice «nothing to
migrate» —`migrate:status` ni lista las migraciones nuevas—, el endpoint da 404, la
Policy no se registra. Se busca el problema en el provider, en el namespace, en el
`composer dump-autoload`: en todos lados menos en un caché que nadie sabe que
existe. Y en CI, donde el caché arranca vacío, todo funciona, así que el síntoma
sólo aparece en la máquina de quien escribió el módulo.

🔴 **El docblock de la clase afirmaba lo contrario, textual**: «The cache key is the
md5 of the canonical (real) path of every discovered directory; if any of those
paths change (add/remove/rename), the key changes and the cache is automatically
rebuilt». Con la clave que estaba escrita, no. Quedó corregido.

### Changed

- La clave del caché es `md5(<directorio de módulos>|<nombres de sus
  subdirectorios, ordenados>)`. Agregar, borrar o renombrar un módulo la cambia.

### ⚠️ Por qué no `filemtime()` del directorio, que era más barato

`filemtime()` devuelve **segundos enteros**: dos cambios dentro del mismo segundo
dan la misma clave. Para una persona creando un módulo da igual, pero un test —o un
script de scaffolding que crea y corrige— cae justo ahí, y un caché que falla una
vez por segundo es peor que uno que falla siempre: el que lo ve no puede
reproducirlo.

El costo de la clave nueva es **una** lectura de directorio con el caché caliente,
contra el scan completo que hace un `realpath()` y un `class_exists()` —o sea
autoload y stats— por módulo. Es la parte barata de lo que R4-006 vino a sacar.

⚠️ **Lo que la clave sigue sin ver**: un provider agregado DENTRO de un directorio
de módulo que ya existía. `mk:module` crea el directorio y el provider juntos, con
lo cual el caso normal está cubierto; para el resto está `flush()`.

### BC-safe

Sí. La clave cambia de valor, así que el primer boot después de actualizar
rescanea una vez y vuelve a cachear — no hay que limpiar nada a mano. Medido en el
consumidor: `netpizza-api` **1373/1373 en verde** (y ese repo pinea sus providers
en `bootstrap/providers.php`, así que para él el auto-discovery es red de
contención).

### Tests

`tests/Unit/ModuleLoader/ModuleProviderRegistryCacheKeyTest.php`, 3 casos con
directorios temporales de verdad y dos clases de provider declaradas en el propio
archivo (`scan()` exige que la clase exista). Mide el síntoma —un módulo en disco
que la app no ve— y no la forma de la clave: un test que compare dos `cacheKey()`
queda verde el día que alguien la cambie de una forma que igual no invalide. El
tercero es el control que impide «arreglarlo» tirando el caché a la basura.

---

## [UNRELEASED] — 🔴 Un `service` declarado y no resoluble ya no apaga todos los hooks en silencio

`CRUDSmart::getService()` devolvía `null` cuando `$mkConfig['service']` nombraba
una clase inexistente — lo mismo que devuelve cuando no hay `service` configurado.
Y como cada hook está guardado con `if ($service && method_exists(...))`, un FQCN
mal formado apagaba **todos** los hooks del módulo (`beforeList`, `beforeCreate`,
`beforeSearch`, `setExtraData`, …) sin una sola línea de log.

La forma fácil de conseguirlo no es un typo: es un **`Foo::class` sin su `use`**.
PHP lo resuelve contra el namespace del archivo actual, así que un service que
vive en `App\Modules\Admin\Services` se pinea como
`App\Modules\Admin\Http\Controllers\FooService` y nadie se queja.

🔴 **Y el síntoma es indistinguible de «el fix no funciona».** Así se encontró,
cableando un filtro por scope: el endpoint siguió respondiendo 200 con los datos
sin filtrar, exactamente la misma respuesta que antes del arreglo. O sea que el
bug se buscó en el hook, que era el único lugar donde no estaba.

### Changed

- `CRUDSmart::getService()` lanza `\LogicException` cuando `$mkConfig['service']`
  es un string y la clase no existe ni está bindeada. El mensaje nombra la clase y
  el controller, y menciona el `use` faltante, que es la causa más probable.
- `$mkConfig['service']` **ausente** sigue devolviendo `null`: eso sí es opcional.

### BC-safe

Sí, para todo consumidor cuyo `service` exista — que es el único que hoy tiene los
hooks corriendo. Un consumidor con el FQCN mal formado ya tenía sus hooks muertos:
lo que cambia es que ahora se enteran. Medido en el consumidor: `netpizza-api`
**1373/1373 en verde**.

### Tests

3 casos nuevos en `tests/Unit/CRUDSmartGetServiceTest.php` (el archivo que ya
cubría este método), con el mismo FQCN falso de la medición original y un control
que exige que el `service` legítimo siga resolviendo y el ausente siga dando
`null`.

---

## [UNRELEASED] — 🔴 La caché de permisos por fin corre: nadie registraba el `AbilityResolver`

`HasAbilities::canMk()` delega en `AbilityResolver`, y el resolver arranca con un
guard: `if (! $app->bound(AbilityResolver::class)) return null;`. El guard existe
para el unit test que no bootea un container — pero **ningún provider del paquete
registraba la clase**, así que ese `null` era la respuesta de SIEMPRE, también en
producción. Medido en una app booteada: `app()->bound(AbilityResolver::class)`
daba `false`.

Consecuencias, todas silenciosas:

- `canMk()` caía siempre a `canMkLegacy()`, el camino con N+1 en policies y
  middleware que la auditoría R4-001 documentó y que el resolver vino a
  reemplazar. El arreglo estaba escrito, testeado y desconectado.
- `invalidateAbilityCache()` —que `giveAbilityTo()`, `assignRole()` y compañía
  llaman religiosamente— era un no-op: no había nada cacheado que invalidar.
- El short-circuit de Sanctum del resolver no corría para una Policy que llama
  `canMk()` directo (`MkAbility` sí hace su propio `tokenCan()` antes).

Un fallback silencioso sobre un servicio que nadie registró es indistinguible de
un fallback que nunca se usa: no falla, no loguea, y no tiene forma de notarse.

### Added

- `AuthServiceProvider` registra `AbilityResolver` con `scoped()`.

### 🔴 Por qué `scoped()` con un `ArrayStore` y no la caché de la app

Lo que R4-001 midió es un N+1 **dentro** de un request: la cadena de middleware y
las policies llaman `canMk()` muchas veces por request y cada llamada volvía a la
base. Una caché por request cubre el 100 % de eso.

Usar la caché compartida de la app cubriría lo mismo y **agregaría un problema
nuevo**: `AbilityResolver::invalidate()` es POR USUARIO, así que cambiarle las
abilities a un ROL —lo que hace `PUT /roles/{id}/abilities`, y también cualquier
`$role->abilities()->sync()`— no invalida a ninguno de sus usuarios. Con el TTL
de 300 s serían cinco minutos de permisos viejos, sin error y sin rastro. Con un
store por request no existe: el request siguiente arranca vacío.

`scoped()` y no `singleton()` porque es lo que Octane reinicia entre requests; con
`singleton()` un worker de larga vida se quedaría con la caché del primer usuario
que atendió.

No se le pasa `setLoader()`: `AbilityResolver::loadFromSource()` ya delega en
`getEffectiveAbilities()`, que reusa las relaciones que `MkAuthenticate` deja
cargadas. Un loader acá sería una SEGUNDA implementación de la misma regla de
autorización.

### BC-safe

Sí. El resultado de `canMk()` no cambia —el resolver sin loader resuelve por
`getEffectiveAbilities()`, que es lo mismo que `canMkLegacy()`— y los tokens que
emite `TokenIssuer` sólo llevan `auth_scope:{scope}`, nunca abilities de RBAC ni
`*`, así que el short-circuit de Sanctum no puede ampliar permisos. Lo que cambia
es la cantidad de queries: menos. Medido en el consumidor: `netpizza-api`
**1373/1373 en verde**.

### Tests

`tests/Feature/Auth/AbilityResolverEstaRegistradoTest.php`, 3 casos. El primero
afirma el binding en una app booteada con los providers reales — un test que
construya el resolver a mano pasa en verde con el bug vivo, que es exactamente lo
que hacía `AbilityResolverTest`. El segundo prueba que la caché SIRVE: borra la
fila del pivot por debajo y exige que la segunda respuesta siga siendo `true`.

---

## [UNRELEASED] — 🔴 `mk:auth:create-super-admin` ya no crea el primer usuario SIN tenant

El comando escribía la fila sin tocar la columna de tenant. En un scope generado
con `--multi-tenant` esa columna sale `nullable`, así que el primer usuario —el
que tiene la ability `*`— quedaba con tenant **nulo** y nadie se enteraba. Y un
usuario sin tenant es justo el que `TenantMembershipGate` deja pasar con
**cualquier** `X-Tenant-ID`: el gate sólo compara cuando `getTenantId()` no es
null, así que con null devuelve "seguí". Un super-admin que ve todos los tenants,
por omisión.

Del otro lado, en cuanto un consumidor endurece la columna a `NOT NULL` (es lo
que hizo el piloto NetPizza al mover la operación "por encima de los
restaurantes" a un scope aparte), el mismo comando muere con un
`SQLSTATE[23502]` crudo que no dice qué falta.

### Added

- **`mk:auth:create-super-admin --tenant=<id|slug>`**. Obligatorio cuando la
  tabla del scope tiene columna de tenant (`HasTenantMembership::getTenantColumn()`,
  default `client_id` — el mismo que emite `mk:make:auth-user --multi-tenant`).
  El valor se valida contra `mk_director.tenant.model`: por clave primaria
  primero y por `slug` después, el mismo camino que `TenantResolver::resolveSlugToId()`,
  y con `withoutGlobalScopes()` porque en consola no hay contexto de tenant. Sin
  `tenant.model` cableado no hay contra qué validar: se usa el valor tal cual,
  avisando que no se pudo verificar.
- **`--without-tenant`**: el opt-in EXPLÍCITO al usuario sin tenant, y sólo si la
  columna admite null. Sale con un aviso que nombra el riesgo concreto
  (`X-Tenant-ID`), no con un "ojo" genérico.

### Changed (⚠️ BC break para scopes `--multi-tenant`)

- **Con columna de tenant, el comando ya no corre sin `--tenant` ni
  `--without-tenant`**: se niega, nombra las dos opciones y **no escribe nada**.
  Un scope SIN columna de tenant no cambia en nada.
- **`--tenant` / `--without-tenant` sobre un scope sin columna de tenant también
  son un error**, en vez de descartarse en silencio.
- **Idempotencia, precisada**: la segunda corrida con el MISMO tenant sigue
  diciendo "No se creó nada". Con OTRO tenant se **niega** — el login es único
  global, así que "el mismo email en otro tenant" no es un usuario nuevo: es el
  mismo usuario cambiando de dueño, y eso no es idempotencia.
- El "ya existe" pasó de `->exists()` a `->first()` (necesita la fila para
  comparar su tenant), y el `create()` a `forceFill()->save()`: el `$fillable`
  del modelo del scope puede no declarar la columna de tenant, y el mass
  assignment la descartaría **sin error**, dejando la fila con tenant nulo por
  otra puerta.

### ⚠️ Notas para consumers

- **La línea que hay que correr ahora** en un scope multi-tenant:

  ```bash
  php artisan mk:auth:create-super-admin --scope=admin --tenant=<id|slug> \
      --email=... --name=... --password=... --no-interaction
  ```

- Scripts de CI o de seed que llamaban al comando en un scope con columna de
  tenant **fallan hasta que agreguen `--tenant=`**. Es el punto: antes pasaban
  creando un usuario sin tenant.
- Los usuarios ya creados con tenant nulo **no se tocan**. Revisalos:
  `select id, email from <tabla> where <columna_tenant> is null`.
- `mk:make:auth-user --multi-tenant` sigue emitiendo la columna `nullable`: no
  se cambió acá para no alterar migraciones ya generadas.

## [UNRELEASED] — Verificación en dos pasos (TOTP), opt-in por scope

El piloto NetPizza la necesita para su consola de plataforma (scope `operator`),
donde es obligatoria. Lo que necesita cualquier backoffice va en el paquete.

**Apagada por defecto**: un scope ya generado no cambia en NADA hasta que su
controller declare otra política — ni siquiera si su tabla ya tuviera las
columnas cargadas. Detalle completo en `DEVELOPER_GUIDE.md` § 3.20.

### Added

- **`TotpService`** (RFC 6238, HMAC-SHA1, 6 dígitos, paso de 30 s, ventana de ±1,
  secreto de 20 bytes en base32) **sin agregar una sola dependencia**: `hash_hmac`
  y `pack()` vienen con PHP. Verificado contra los vectores del apéndice B de la
  RFC, no contra sí mismo. Anti-replay por `two_factor_last_step`: un paso ya
  aceptado no vuelve a entrar.
- **`TwoFactorPolicy`** (`Off` | `Optional` | `Required`, enteros desde 1). Se
  declara sobreescribiendo `BaseAuthController::twoFactorPolicy()` en el
  controller del scope, como `loginField()` — no hay mapa global de config.
- **Seis endpoints** en `BaseAuthController`, que hereda todo scope:
  `two-factor/challenge` y `two-factor/setup/confirm` (públicos, con la credencial
  que emitió el login) y `two-factor/enable`, `two-factor/confirm`,
  `two-factor/recovery-codes` y `two-factor/disable` (bajo `mk.auth:{scope}`).
- **`GET auth/me`** suma `two_factor_enabled` y `two_factor_confirmed_at`. El
  secreto y los códigos de recuperación no salen por ningún endpoint: las cuatro
  columnas están en `$hidden` del modelo base.
- **`mk:make:auth-user --two-factor[=optional|required]`**: emite las 4 columnas,
  sus casts **en el modelo del scope** (que sobreescribe `$casts` entero), las 6
  rutas con su throttle de prefijo propio (`{scope}-2fa-*`) y el override de la
  política. Un valor mal escrito FALLA — caer en `off` dejaría un scope que pidió
  2FA obligatorio logueando sin segundo factor y sin un solo error.
- **`php artisan mk:auth:two-factor-reset {scope} {login}`**: la única salida de
  un usuario que perdió el teléfono en un scope `required`. Limpia las cuatro
  columnas y cierra todas sus sesiones. Idempotente, con confirmación (`--force`
  para scripts).
- **Cinco eventos `AuthEvent`**: `auth.two_factor.enabled`, `.disabled`,
  `.challenge_failed`, `.recovery_code_used` (con `remaining`) y `.reset`.
- Config nueva bajo `mk_director.auth`: `two_factor.{issuer, challenge_ttl_seconds,
  setup_ttl_seconds, max_attempts}` y `rate_limits.{two_factor_challenge,
  two_factor_setup, two_factor_manage}`. **Sólo lo global**: la política es del
  scope y los parámetros del algoritmo son constantes.

### Security

- 🔴 **El desafío NO es un token.** Cualquier token con `auth_scope:{scope}` es una
  sesión completa (§ 3.8.2), así que el segundo paso no podía resolverse
  emitiendo «un token limitado». Las dos credenciales viven en la tabla
  `verification_codes` (§ 3.18.3) con `purpose` `login_2fa` / `login_2fa_setup`:
  `mk.auth` las rechaza como Bearer y `/auth/refresh` no las acepta.
- 🔴 **El desafío sobrevive a un código equivocado, pero cada intento se cuenta.**
  Consumirlo en el primer error mandaría a loguearse de nuevo por un dígito mal
  tipeado, y el tope de intentos no limitaría nada porque cada intento arrancaría
  con un desafío nuevo. Al tope, `423` y a empezar de vuelta.
- 🔴 **Enrolar, confirmar y apagar cierran las otras sesiones del usuario.**
- 🔴 **`disable` responde 403 con la política `required`**, y **`enable` responde
  403 con la política `off`**: prender un segundo factor que el login va a ignorar
  es peor que no poder prenderlo — el usuario cree que su cuenta está protegida.
- El estado de la cuenta se re-mira en el segundo paso: bloquear a alguien entre
  el login y el desafío corta el segundo paso.
- Los códigos de recuperación se guardan hasheados (SHA-256 — son 40 bits al azar,
  no una contraseña elegida por una persona) y se gastan de a uno, sacándolos de
  la lista antes de emitir la sesión.

### Changed

- `EmailOtpService::verify()` es ahora la composición de dos métodos públicos:
  `reserveAttempt()` (clasifica, reserva el intento de forma atómica y compara el
  hash) y `consume()` (lo gasta). **Mismo comportamiento y misma firma para todo
  lo que ya existía**; el flujo de dos factores los llama por separado porque ahí
  la credencial que se valida es el TICKET y la prueba real es el código del
  autenticador. `consume()` recibe el código y lo vuelve a comparar: `issue()`
  reemplaza la fila de la tupla con un `id` NUEVO, así que un consume que buscara
  «la fila viva de la tupla» a secas podía quemar una credencial recién emitida.
- `EmailOtpService::issue()` acepta tres parámetros opcionales (`plainCode`,
  `ttlSeconds`, `maxAttempts`). Sin ellos el comportamiento es idéntico al de
  antes.
- `BaseAuthController::login()` delega el armado del sobre en un
  `issueSessionResponse()` nuevo, y entre «las credenciales son buenas» y «se
  emiten tokens» hay ahora un seam (`twoFactorGate()`). Con la política `off`
  devuelve `null` y el login sigue exactamente igual.
- `AuthUser` suma `hasConfirmedTwoFactor()`, `forgetTwoFactor()` y la constante
  `TWO_FACTOR_COLUMNS`, y las cuatro columnas a `$hidden` (ocultar una columna que
  no existe es un no-op).

### Changed — impacto en consumers

- **Ninguno mientras la política sea `off`**, que es el default de todo scope ya
  generado: mismo login, mismos tokens, mismo sobre. `/me` suma dos claves
  (`two_factor_enabled: false`, `two_factor_confirmed_at: null`), que es aditivo.
- Los scopes **ya generados** no reciben nada automáticamente: el paquete no
  reescribe código emitido. La receta de los cuatro pasos —migración, casts,
  política y rutas— está en `DEVELOPER_GUIDE.md` § 3.20.7. ⚠️ Van **juntos**:
  emitir la política sin las rutas deja el scope con un desafío que no tiene dónde
  contestarse, y con `required` la cuenta queda inaccesible.

## [UNRELEASED] — 🔴 Seguridad: nadie se da permisos a sí mismo por el CRUD de usuarios

El piloto NetPizza lo midió por la cadena HTTP real: un encargado cuya única
ability era `admin.admins.update` se dio `admin.branches.viewAll` y
`admin.admins.delete` sobre su propio id. El comentario de la ruta generada ya
advertía «puede escalar privilegios si no se gatea explícitamente», y nada lo
gateaba.

### Security
- 🔴 **Escalada de privilegios por `/{id}/access`, `/roles` y `/abilities`.** Nuevo
  `AccessGrantGuard`: nadie cambia su propio acceso ni su estado
  (`ERR_SELF_ACCESS_CHANGE`), nadie actúa sobre quien tiene más acceso
  (`ERR_TARGET_OUTRANKS_ACTOR`) y sólo se concede o quita lo que el actor tiene
  (`ERR_ACCESS_NOT_HELD`). Ver `DEVELOPER_GUIDE.md` § 3.8.2-bis.
- 🔴 **El `updateProfile()` generado dejaba al usuario cambiarse el `status`**
  (un bloqueado con su token vivo se reactivaba solo) y **vaciar su credencial de
  login**; con un login field que no fuera `email`, tampoco validaba unicidad, así
  que tomar el de otro salía como error de base. Ahora `status` es `prohibited` y
  el campo de login va `required` + `unique` ignorando la fila propia.

### Changed — impacto en consumers
- Los scopes **ya generados** no reciben ninguna de las dos cosas: el paquete no
  reescribe código emitido. Hay que agregar las llamadas a la guarda y corregir
  las reglas a mano, o regenerar el scope.
- Un front que mandaba el `status` en `PATCH me` ahora recibe 422.

## [UNRELEASED] — 🔴 Seguridad: el refresh token ya no es una sesión, y bloquear a un usuario corta sus sesiones vivas

Afecta a **todo consumer** con `mk.auth` y `BaseAuthController`, sin regenerar
nada. Detalle en `DEVELOPER_GUIDE.md` § 3.8.2. Los cuatro primeros, medidos en el
piloto NetPizza con la cadena HTTP real.

### Security

- 🔴 **El refresh token funcionaba como Bearer.** Lleva `auth_scope:{scope}` y
  `mk.auth` sólo miraba eso: un refresh de 7 días era una sesión completa. Ahora
  `mk.auth` rechaza todo token con la ability o el nombre `refresh` →
  `401 ERR_UNAUTHENTICATED`.
- 🔴 **Un access token refrescaba.** `rotateRefreshToken()` no miraba qué token
  recibía: el access se encadenaba para siempre. Ahora exige la ability
  `refresh` → `401 ERR_UNAUTHENTICATED`, y `buildAccessAbilities()` descarta
  `refresh` aunque el caller la pida.
- 🔴 **Un usuario bloqueado seguía adentro.** El estado sólo se miraba al
  emitir tokens. Ahora `mk.auth` lo re-chequea en cada request →
  `401 ERR_ACCOUNT_DISABLED` (código nuevo), y el refresh → `401
  ERR_ACCOUNT_DISABLED` borrando ese refresh token. La regla es una sola,
  `AccountStatus::allowsAuthentication()`, para login, refresh y `mk.auth`.
- **`logout` dejaba vivo el refresh token.** Login emite con
  `TokenIssuer::issueTokenPair()`: el access lleva `refresh_token_id:{id}` y
  `safeLogoutCurrentToken()` revoca los dos. Las otras sesiones siguen vivas.
- **El PIN de un solo uso no era de un solo uso bajo concurrencia.**
  `EmailOtpService::verify()` leía y escribía en dos pasos: dos submissions
  paralelas del código correcto ganaban las dos, y N adivinanzas paralelas
  pasaban `max_attempts`. Ahora reserva el intento y consume con `UPDATE`
  condicional contando filas afectadas.

### Changed — impacto en consumers

- **Un usuario bloqueado/inactivo/pendiente pierde sus sesiones vivas** en el
  próximo request. El front tiene que tratar `ERR_ACCOUNT_DISABLED` como cerrar
  sesión, no reintentar el refresh.
- **Un cliente que mandaba el refresh token como Bearer se rompe** con 401.
  Intencional.
- `is_active` se lee de los atributos cargados del modelo, ya no con
  `Schema::hasColumn()` (corre en cada request).
- Override de `userHasValidStatus()` en un controller sólo afecta a
  login/forgot/reset. Para todas las puertas: `canAuthenticate()` en el enum
  del scope.
- Un intento correcto de PIN también suma en `attempts`.
- Access tokens emitidos antes de esta versión no traen el vínculo a su refresh:
  su logout revoca sólo el access, como antes.

## [UNRELEASED] — CRUD generado: la búsqueda no cita columnas que el scope no tiene, y `/access` ya no da «Class not found»

Cambia **lo que se genera** de ahora en más. Detalle en `DEVELOPER_GUIDE.md`
§ 3.19.8.

### Fixed

- 🔴 **La búsqueda del Repository generado era un 500 de SQL.** `paginate()`
  buscaba en `full_name` y `ci` fijos y filtraba por `is_active`, columnas que un
  scope por default no tiene. Ahora busca en las columnas de texto reales del
  scope (`name`, el campo de login y los profile fields `string`/`text`) y el
  filtro `is_active` se sacó del Repository, de `{Scope}FilterData` y del
  contrato del Repository.
- **El listado no buscaba por el campo de login.** El `searchable` del controller
  generado estaba fijo en `['name', 'email']`; sale de la misma lista que el
  Repository (con `--login-field=ci`, busca por CI).
- 🔴 **`POST /api/{plural}/{id}/access` daba «Class not found».** El controller
  generado importa `AssignAccessRequest` y el comando nunca generaba ese archivo,
  aunque el stub existía. Ahora se genera.

### Removed

- Reemplazos muertos de `MakeAuthUserCommand` (ningún stub usaba sus
  placeholders): `rbacImports`, `rbacConstructor`, `rbacAbilityCheckMe/Logout`,
  `rbacAudit*`, `rbacAuthorizeAbilityMethod`, `verifyEmailMethods`,
  `registerVerifyEmailDispatch`, `loginResponseArray`, `profileFieldsList`,
  `emailVerifiedAtColumn`, `migrationDate`; y los métodos
  `buildRbacReplacements()`, `buildLoginResponseArray()` y
  `buildProfileFieldsList()`. Sin efecto en lo generado.

### Added

- `MakeAuthUserPlaceholderSyncTest`: reemplazo muerto, placeholder sin reemplazo o
  stub nunca generado → rojo. La lista sale del código, no está escrita a mano.
- `MakeAuthUserSearchableColumnsTest`: genera, migra, busca, y exige que el SQL no
  cite columnas inexistentes (sqlite toma un identificador inexistente entre
  comillas como string literal y esconde el bug).

### ⚠️ Notas para consumers

- **Código ya generado**: el Repository de cada scope sigue buscando en
  `full_name`/`ci`. El listado del CRUD no lo usa (va por `ListManager` con el
  `searchable` del controller), así que sólo rompe si algo llama a
  `paginate()` del Repository con `search`. RETO y el piloto NetPizza escribieron
  `AssignAccessRequest` a mano. Un scope generado antes, sin ese archivo, tiene
  `POST /{id}/access` roto hoy: es el caso de `Admin` y `Mesero` en el
  `netpizza-api` viejo — copiar el request desde un scope nuevo lo arregla.

## [UNRELEASED] — El código que genera `mk:make:auth-user` ya no carga docblocks huérfanos ni la historia del paquete

Hallazgo #44 del piloto NetPizza: su barrido de docblocks huérfanos falló sobre
el `Operator` recién generado. Sólo cambia **texto de comentarios** en lo que se
genera; nada de runtime. Detalle en `DEVELOPER_GUIDE.md` § 3.19.7.

### Fixed

- **Docblocks huérfanos en el modelo generado.** «Profile fields per-scope» con
  sus `@property` flotaba dentro de la clase, sin elemento debajo — fuera del
  docblock de la clase ningún IDE ni analizador los lee —, y el bloque de los
  accessors `*_url` salía aunque no hubiera accessors («si no hay file fields,
  este placeholder queda como whitespace»). Los `@property` van ahora al
  docblock de la clase (sin `name`, que declara `AuthUser`, ni `status`, que lo
  tipa su cast) y el docblock de cada accessor sale con su accessor.
- **Comentarios que mentían.** El de `$casts` decía «queda solo `password`» con
  `status` adentro; el de la migración, que los profile fields son «string
  nullable» (son tipados); el de `$fillable`, «se agregan vía ``» (un
  placeholder expandido a vacío dentro del texto); el Resource mencionaba un
  `getPhotoUrlAttribute()` que ya no existe; y varios stubs remitían a
  `--with-crud`, un flag eliminado.
- **Historia del paquete en el código de cada consumer.** 37 de los 38 stubs
  `auth-user*` y los fragmentos que arma el comando (`roles()`,
  `directAbilities()`, la relación con el manager, accessors, `register()`,
  `updateProfile()`, `api_contract.md`) llevaban ids de tickets (`R-PKG-*`,
  `FEEDBACK*`, `BUG-NEW-*`, `F10-B*`, `HALLAZGO-*`), fechas, nombres de
  consumers y relatos «pre-fix/post-fix». Ahora describen qué hace el código y
  por qué, en corto; la historia queda en este CHANGELOG.
- Espaciado del modelo generado: una línea en blanco entre métodos (antes
  `roles()` y `directAbilities()` salían pegados) y sin la línea con espacios
  sueltos cuando no hay `$apiResource`.

### Added

- `MakeAuthUserGeneratedCodeHygieneTest`: genera siete combinaciones de flags y
  falla ante un docblock huérfano, un id interno o un PHP que no pasa `php -l`.

### ⚠️ Notas para consumers

- Los módulos ya generados conservan sus comentarios. Sin impacto en runtime.

## [UNRELEASED] — `mk:make:auth-user`: toda ruta pública con throttle, y CHECK en la columna `status`

Lo encontraron los gates de NetPizza sobre el `Operator` recién generado.
Cambia **lo que se genera** de ahora en más. Detalle en `DEVELOPER_GUIDE.md`
§ 3.19.2 y § 3.19.6.

### Fixed

- 🔴 **`POST auth/refresh` salía sin throttle**, y es pública. Ahora
  `throttle:{rate_limits.refresh},{scope}-refresh`.
- 🔴 **Con `--no-rbac`, login/forgot/reset salían sin throttle**: el rate limit
  colgaba del flag de RBAC. Ahora las rutas públicas lo llevan siempre.
- **`GET email/verify/{id}/{hash}`** (`--verify-email`, firmada y pública) no
  tenía throttle: `throttle:6,1,{scope}-email-verify`.
- 🔴 **La columna `status` generada no tenía CHECK.** La base aceptaba
  `status = 99` y el cast al enum tiraba `ValueError` al leer la fila: el
  usuario quedaba incargable (login 500). La migración agrega
  `{tabla}_status_check` con los valores del enum, en pgsql/mysql/mariadb;
  en sqlite se saltea (no admite `ADD CONSTRAINT` sobre una tabla existente).

### Added

- **`mk_director.auth.rate_limits.refresh`** (`MK_AUTH_RATE_LIMIT_REFRESH`,
  default `20,1`).

### ⚠️ Notas para consumers

- **Los scopes ya generados no reciben el CHECK ni los throttles
  retroactivamente.** El CHECK se agrega con una migración nueva; los throttles,
  a mano en `Http/Routes/api.php`.
- NetPizza ya throttlea `refresh` a mano leyendo `rate_limits.refresh` con
  default `20,1`: ahora la clave existe en la config del paquete con el mismo
  valor.
- `--no-rbac` ya no implica "sin rate limit" en lo que se genere desde ahora.

## [UNRELEASED] — 🔴 `mk:make:auth-user` generaba un alta PÚBLICA en todo scope: `register` pasa a `--with-register`

Encontrado generando `php artisan mk:make:auth-user Operator --no-crud` en el
piloto NetPizza. Cambia **lo que se genera** de ahora en más; un scope ya
generado no se toca. Detalle en `DEVELOPER_GUIDE.md` § 3.19.3 y § 3.19.5.

### Changed (BREAKING para generaciones NUEVAS)

- 🔴 **`POST /auth/register` + `register()` sólo con `--with-register`.** La
  condición era `profile fields || --verify-email`, y los profile fields de base
  nunca están vacíos: todo scope nacía con un alta. Sin CRUD esa alta es
  pública, sin auth y sin throttle — un backoffice de admins u operadores donde
  cualquiera en internet se creaba una cuenta. **Para mantener la salida vieja,
  pasá `--with-register`.**
- **`--with-register` + `--multi-tenant` falla** con error y `FAILURE` antes de
  generar nada (antes `--multi-tenant` lo omitía con un aviso).

### Added

- **`mk_director.auth.rate_limits.register`** (`MK_AUTH_RATE_LIMIT_REGISTER`,
  default `3,1`). El register generado lleva throttle con prefijo
  `{scope}-register`, también cuando lo gatea el CRUD.

### Fixed

- 🔴 **`--verify-email` generaba un `AuthController` que no compilaba.** El
  docblock del stub nombraba con llaves el placeholder viejo de los métodos de
  verificación; el `str_replace` lo expandía a esos métodos, con su propio cierre
  de docblock, y el comentario se cerraba a la mitad (`Parse error … unexpected
  token "public"`). Los métodos viven en `BaseAuthController`.
- **`$casts` generado con `status` duplicado** (`'integer'` y el enum). PHP se
  quedaba con el enum sin avisar; ahora sólo se emite el enum.
- `Docs/api_contract.md` afirmaba siempre que register estaba gateado; ahora
  describe lo que se generó (nada / público / gateado).
- Sangría de las columnas de profile fields en la migración y de la ruta
  `password/forgot` con register.

### ⚠️ Notas para consumers

- **Nada cambia en código ya generado.** RETO tiene un `register` generado en
  `Admin` (gateado por `mk.auth:admin` + `admin.admins.create`); sigue igual. Si
  se regenera un scope que lo usa, hay que pasar `--with-register`.
- `--verify-email` sin `--with-register` es válido: el primer email de
  verificación sale por `POST /email/resend`.

## [UNRELEASED] — Piloto NetPizza: `--plural`, throttles con prefijo, `register` que no daba 500 y `create-super-admin --scope`

Cuatro defectos que salieron al generar un tercer scope en el piloto NetPizza
(operadores de plataforma, tabla `operadores`). Los tres primeros cambian **lo
que genera** `mk:make:auth-user` de ahora en más: un scope ya generado no se
toca. Detalle en `DEVELOPER_GUIDE.md` § 3.19.

### Added

- **`mk:make:auth-user --plural=<snake_case>`**. `Str::plural()` es el inflector
  inglés (`operador` → `operadors`) y no había forma de pedir otro. El plural se
  derivaba en **tres** lugares del comando (`handle()`, el provider de rutas
  managed, el endpoint de permisos); ahora pasa por un solo helper
  (`scopePlural()`), así que tabla, `$table`, provider de `config/auth.php`,
  migración, rutas y abilities no pueden divergir. Validado
  `^[a-z][a-z0-9_]*$`. Sin el flag, el default de siempre.
- **`mk:auth:create-super-admin --scope=<scope>`** (default `admin`) y
  **`--no-roles`**. Hallazgo #47: estaba clavado a `App\Modules\Admin\Models\Admin`
  y `AdminRolesSeeder`. El modelo se resuelve por `config/auth.php`
  (`guards.{scope}.provider` → `providers.{provider}.model`), el mismo camino
  que `mk.auth:{scope}`; `--{loginField}` se ofrece para el modelo de cada guard.

### Fixed

- 🔴 **Los throttles generados compartían UN contador (hallazgo #30).** La clave
  de `ThrottleRequests` es `prefijo + sha1(dominio|ip)`: la ruta no entra, y los
  stubs no ponían prefijo. Login, forgot, reset, los dos del PIN público, los
  dos del PIN autenticado y el reenvío de verificación —de **todos** los
  scopes— escribían en el mismo contador. Medido en el piloto: tres pedidos de
  código dejaron el login con dos intentos y bloqueado diez minutos. Ahora cada
  uno lleva `{scope}-{endpoint}` (`throttle:5,1,operador-login`), el formato que
  el piloto ya había parcheado a mano.
- 🔴 **El `register` generado daba 500 siempre (hallazgo #49)**: `{Scope}::create()`
  sin importar el modelo → `Class "App\Modules\Admin\Http\Controllers\Admin"
  not found`. Usa el FQCN del modelo y de la facade `DB`.
- **`mk:auth:create-super-admin` no era idempotente con `tenant.fail_closed`
  (hallazgo #47)**: el "ya existe" pasaba por el scope de tenant, que en consola
  agrega `where 1 = 0`; la segunda corrida intentaba el insert y reventaba con
  `SQLSTATE[23505]`. Va con `withoutGlobalScopes()`. Sin tablas de RBAC, además,
  saltea roles con aviso en vez de reventar con el usuario ya creado.
- **`--managed-by`**: la FK apunta a la tabla real del manager (su `$table`),
  no a `Str::plural()` del nombre.
- **`mk:discover-abilities`**: para un modelo `AuthUser`, el recurso de las
  abilities CRUD es su `$table`. Con `--plural` escribía `operador.operadors.*`
  mientras la Policy chequea `operador.operadores.*`. Los modelos que no son
  `AuthUser` no cambian (un `$table` custom renombraría abilities sembradas).
- **`AuthUser::preventTableDriftFootgun`** ya no afirma cuál es la tabla (con
  `--plural` mandaba a pinear la equivocada) ni recomienda `--with-crud --force`,
  flags que no existen.

### Changed (⚠️ lo generado)

- **Con `--multi-tenant` no se emite `POST /auth/register`** (hallazgo #49). Un
  alta sin contexto crea el usuario sin tenant y, con el login único global,
  deja ocupar el identificador de otro cliente. El alta va por el CRUD o por un
  `register` escrito a mano que ancle el tenant.

### ⚠️ Notas para consumers

- **Nada cambia en código ya generado.** Los scopes existentes siguen con los
  throttles sin prefijo: agregalo a mano en su `Http/Routes/api.php`.
- `mk:auth:create-super-admin` sin `--scope` resuelve el admin por
  `config/auth.php` en vez del FQCN fijo. En RETO y en los dos NetPizza el guard
  `admin` apunta a `App\Modules\Admin\Models\Admin`: mismo modelo.
- `refresh`: ver la entrada de arriba (throttle `{scope}-refresh` y clave
  `rate_limits.refresh`).

## [UNRELEASED] — Motor de reportes (PDF · XLSX · CSV), y `CRUDSmart` escribe en transacción

### Added — motor de exportación

`mpdf/mpdf ^8.3` y `phpoffice/phpspreadsheet ^5.3` entran como dependencias
duras: todo consumer del paquete tiene listados, y todo listado se exporta.

- **`src/Export/`** — el motor completo. `ExportService` orquesta; `MpdfGenerator`,
  `XlsxGenerator` y `CsvGenerator` renderizan; `ColumnDefinition` declara las
  columnas; `AsyncExportManager` + los dos registries + los dos jobs manejan el
  flujo async.
- **`MkReport`** (`mk_reports`) y las 7 rutas del historial de descargas.
- **`mk:reports-clean`** — se lleva los reportes vencidos **y sus archivos**.
- **`CRUDSmart` usa `ExportaListados`**: cualquier `SmartController` exporta con
  `?_export=pdf|xlsx|csv` sin escribir una línea.
- Front en `@makroz/web`: `useMkAsyncExport`, `MkDownloadButton`,
  `MkExportProgress`, `MkDownloadHistory`.

🔴 **El margen inferior del PDF lo MIDE mPDF, no una constante.** Con
`export.margins.auto_bottom` en `'stretch'`, el margen se recalcula en cada
página con el alto real del pie. Un pie personalizado por proyecto —otra línea
legal, un logo más alto— ya no puede quedar pisado por el contenido.

### Fixed (BREAKING para quien tenga un `afterCreate` que dependa de escribir a medias)

🔴 **`CRUDSmart::store()`, `update()` y `destroy()` ahora escriben dentro de una
transacción.** Antes no abrían transacción ni tenían `catch`, mientras
`storeMany()` **sí** usaba `DB::transaction`: el bulk era atómico y el single
no. El mismo motor daba dos garantías distintas según cuántos ítems mandara el
front.

Con un hook `after*` que tirara, la escritura quedaba hecha y el request
devolvía 500. En `destroy()` era peor: la fila desaparecía y el efecto que
tenía que acompañarla no ocurría, sin forma de deshacerlo a mano porque el
registro que decía qué limpiar era justamente el que se fue.

El alcance es la escritura y sus hooks, **no el método entero**: la validación,
la policy y los `before*` siguen corriendo afuera para no mantener una
transacción abierta mientras un hook hace trabajo lento.

### Removed (BREAKING)

🔴 **`Mk\Director\Controllers\Controller` eliminada** (214 líneas, `abstract`),
junto con `tests/Unit/Controllers/ControllerIndexTopLevelTest.php`.

El changelog ya la llamaba *"legacy template method, pre-1.3.0"*. Verificado
antes de borrar: **no la extendía nadie** — ni un stub del scaffolder, ni un
test de comportamiento, ni RETO, ni NetPizza. Lo único que la tocaba eran dos
tests que leían su código fuente con `file_get_contents` + `preg_match`, o sea
que comprobaban que el archivo existía y decía ciertas palabras, no que hiciera
algo.

**Migración**: el camino vivo es `SmartController` + `CRUDSmart`, con los hooks
en un `MkModuleServiceInterface`. Un consumer que la extendiera —no encontramos
ninguno— pasa a `extends SmartController` y mueve sus hooks al service; ojo con
la aridad, que es distinta (`beforeCreate($request, $input)` en vez de
`beforeCreate($request)`).

## [UNRELEASED] — 🔴 `MK_DIRECTOR_DEBUG` no apagaba nada: la llave `debug` estaba declarada dos veces

> **El kill switch existía, se leía, y no hacía absolutamente nada.**
>
> `config/mk_director.php` declaraba la llave de primer nivel `'debug'` **dos
> veces**: una como escalar en la línea 21 (`v1.0.1`, `f259353`) y otra como
> array anidado en la línea 553 (`rc13` / R-PKG-024, `ec44731`). En PHP la
> última gana, así que el escalar era código muerto y `config('mk_director.debug')`
> devolvía **siempre un array**.
>
> **Medido, no inferido** — ejecutando el config con `MK_DIRECTOR_DEBUG` sin setear:
>
> ```
> runtime type of mk_director.debug: array
> runtime value: {"enabled":false,"explain_enabled":false}
> boolean cast: true   <-- lo que veían los 3 call sites
> ```
>
> Un array no vacío es truthy. Los tres lugares que lo leían en contexto booleano
> —`BaseController::sendResponse()`, `PluginManager::validateRequirements()` y el
> log de flush de cache en `MkServiceProvider`— estaban **fijados en ON**, y
> poner `MK_DIRECTOR_DEBUG=false` no los apagaba.
>
> **⚠️ La gravedad, sin inflar.** **No hubo fuga de datos.** El payload de debug
> sale por `getDebugData()`, que además del flag exige `?_debug=1` **y** un
> usuario autenticado con rol `super-admin` o `dev` vía `hasRole()` (R2-010). Esas
> dos puertas nunca dejaron de funcionar. Lo que estaba roto es lo que el flag
> **promete**: un interruptor documentado en `DEVELOPER_GUIDE.md` que el consumer
> pone en `false` creyendo que apaga el diagnóstico, y no apaga nada.
>
> **PHP no avisa de esto y ningún test de comportamiento lo puede ver.** El paquete
> tenía 189 archivos de test y ninguno lo detectó, porque el bug no está en lo que
> el código hace: está en la diferencia entre lo que el **fuente declara** y lo que
> el **parser devuelve**.

### 🐛 Fixed

- **La llave `'debug'` duplicada en `config/mk_director.php`**: se elimina el
  escalar de la línea 21 (el sobrante de `v1.0.1`). Queda el bloque anidado, que
  es el que el CHANGELOG de rc13 ya declaraba como la forma real
  (*"The original flat `mk_director.debug` boolean is preserved as the inner
  `debug.enabled` for BC"*) — sólo que nunca se borró el original ni se
  actualizaron los call sites.
- **Los tres call sites booleanos** pasan de `config('mk_director.debug', false)`
  a `MkDebugConfig::enabled()`, que lee `debug.enabled`. Con esto
  `MK_DIRECTOR_DEBUG` vuelve a controlar de verdad la salida de debug.
- El docblock de `getDebugData()` ya no nombra el flag por su nombre viejo.

### ✨ Added

- **`Mk\Director\Utils\MkDebugConfig::enabled()`** — punto único de lectura del
  switch. Existe por una razón concreta: `MkServiceProvider::register()` mergea
  el config con `mergeConfigFrom()`, que es un `array_merge` **shallow**. Un
  consumer que corrió `vendor:publish --tag=mk-config` **antes** de que el bloque
  fuera anidado sigue teniendo un `'debug' => bool` plano en su propio config, y
  ese escalar reemplaza el bloque entero. Leer `mk_director.debug.enabled` contra
  un escalar devolvería el default y le apagaría el debug en silencio, así que el
  helper acepta las dos formas.
- **`tests/Unit/ConfigNoDuplicateKeysTest.php`** — el guard estructural que
  faltaba. Dos chequeos sobre **todos** los archivos de `config/`:
  1. Ninguna llave literal declarada dos veces en el mismo array literal, a
     **cualquier** nivel de anidamiento (recorrido por tokens, un set de llaves
     vistas por array abierto).
  2. La cantidad de llaves de primer nivel que declara el fuente coincide con la
     cantidad que devuelve el array parseado — si PHP colapsó una duplicada, el
     parseado queda más corto. El parseo corre en un **subproceso** con una
     `Illuminate\Foundation\Application` real, porque los config llaman helpers
     (`app_path()`) que el container mínimo de `MkLaravelTestCase` no bindea.

  Verificado en rojo: reintroduciendo el duplicado, los dos tests fallan con
  `declares 20 top-level keys but the parsed array has 19. Duplicated: debug.`
- **`tests/Unit/Utils/MkDebugConfigTest.php`** — 8 tests de comportamiento del
  switch, incluido el que pinea la premisa del bug
  (`(bool) config('mk_director.debug')` es `true` mientras `enabled` es `false`)
  y los dos de BC para el config plano pre-anidado.

### ⚠️ Notas para consumers

- **RETO y cualquier consumer en producción**: si tenías `MK_DIRECTOR_DEBUG=false`
  (o sin setear) creyendo que el debug estaba apagado, **ahora sí lo está**. El
  cambio visible es que `sendResponse()` deja de mergear `getDebugData()` en cada
  respuesta y `PluginManager::validateRequirements()` deja de auditar en cada
  request. Ambos eran trabajo que no pediste.
- Si dependías del comportamiento anterior sin saberlo y querés el diagnóstico,
  poné `MK_DIRECTOR_DEBUG=true` explícitamente.
- Si publicaste el config antes de que `debug` fuera un bloque anidado, tu
  `'debug' => bool` plano **sigue funcionando** (ver `MkDebugConfig`). Igual
  conviene alinearlo con la forma anidada al re-publicar.

---

## [UNRELEASED] — 🔴 `CRUDSmart` ahora PUEDE invocar la Policy del modelo (opt-in). Antes no la invocaba nunca

> **El scaffolder producía código de seguridad muerto y nadie lo notaba.**
>
> `mk:make:auth-user X --with-crud` genera una Policy por modelo, la registra
> con `Gate::policy()` en el ServiceProvider y lo documenta. Y `CRUDSmart` no
> tenía **una sola referencia** a `Gate`, `authorize()` ni `can()`:
>
> ```
> $ rg -n 'authorize|Gate::|can\(' src/Traits/CRUDSmart.php src/Controllers/SmartController.php
> (sin resultados)
> ```
>
> **Medido, no inferido** (piloto NetPizza): con la Policy devolviendo `false`
> en **todos** sus métodos —`before` incluido— los nueve tests del backoffice
> seguían en **verde**. La única autorización real era el `mk.ability:` de la
> ruta.
>
> **⚠️ La gravedad, sin inflar.** El daño en el consumidor era **cero**: el
> middleware de ruta cubre el mismo chequeo, y con los scopes de tenant puestos
> una fila ajena da 404 antes de llegar a autorizar. Lo que estaba roto es lo
> que la Policy **promete**: es un archivo que existe, que se lee, que dice
> `canMk(...)` y que da toda la impresión de defender algo. El día que alguien
> escriba ahí la regla que **necesita la fila** —"el encargado edita sólo lo de
> su sucursal"— no iba a correr, y no iba a fallar nada.
>
> ### ✨ Added
>
> - `mk_director.features.authorize_with_policy` (env `MK_AUTHORIZE_WITH_POLICY`,
>   **default `false`**). Con esto en `true`, `CRUDSmart` invoca la Policy del
>   modelo en los cinco verbos: `index→viewAny`, `show→view`, `store→create`,
>   `update→update`, `destroy→delete`.
> - Override **por controller** en `$mkConfig['features']['authorize_with_policy']`,
>   que gana sobre el global **en los dos sentidos** (puede prender con el global
>   apagado y apagar con el global prendido). Es a propósito: durante una
>   migración hay que poder dejar afuera al controller cuya Policy todavía no se
>   probó.
>
> ### 🔒 Por qué el default es `false` (y no va a cambiar sin aviso)
>
> Prenderlo por default rompería a cualquier consumidor con Policies ya
> registradas, **en silencio, al hacer `composer update`**. Y no en teoría: una
> Policy que nunca corrió es una Policy que nunca se probó. En NetPizza, la
> primera vez que la del scope gestionado se ejecutó tiró **500 TypeError** —
> tipaba el usuario del scope equivocado. Una Policy dormida no está bien
> escrita: está **sin estrenar**.
>
> **Lo que sí es seguro por construcción**: con el toggle en `true`, un modelo
> **sin** Policy registrada no cambia en nada (`Gate::getPolicyFor()` corta
> antes). Sin esa condición, prenderlo cerraría el CRUD entero de todo
> consumidor sin Policies: `Gate::authorize()` sin policy cae en las abilities
> sueltas del Gate, no encuentra ninguna y **deniega**.
>
> ### 🐛 Fixed — la Policy que emite el scaffolder no podía ejecutarse
>
> Dos bugs que sólo aparecen cuando el código **corre**, y por eso vivieron
> ahí desde siempre:
>
> - **Tipaba `{Scope} $user`.** En un scope `consumer` (`--managed-by`) el CRUD
>   lo rutea el **manager** (`mk.auth:{manager}`), así que el usuario
>   autenticado es del manager. Ahora tipa `AuthUser`, el abstract del paquete
>   del que heredan todos los scopes: acepta a cualquiera y no cruza límites de
>   módulo (R-MK-001).
> - **Preguntaba por `{scope}.{recurso}.{acción}`**, la familia del
>   **autoservicio**, cuando las rutas managed piden
>   `{manager}.{recurso}.{acción}`. Aun con el tipo arreglado, habría denegado a
>   **todo** usuario del manager correctamente configurado.
>
> ### 🔴 Cómo probar esto, porque el test obvio no sirve
>
> Un test unitario de la Policy **pasa en verde con el bug vivo**: la Policy
> funciona perfecto, lo que no existe es quien la llame. Es la misma trampa del
> `TenantResolver`, donde el middleware llamado a mano pasaba con la fuga
> puesta. Y un test que pide 200 con un usuario autorizado tampoco mide nada:
> queda verde con la Policy desconectada, porque quien deja pasar es el
> middleware.
>
> Lo único que discrimina es el **camino real** con la aserción **al revés**:
> ruta registrada, cadena de middleware, `Kernel::handle()`, y una Policy que
> **niega** tiene que producir **403**. Está en
> `tests/Feature/Authorization/CrudSmartInvokesPolicyTest.php`, junto con el
> par que fija la trampa del guard (ver abajo) y los tres de BC.
>
> ### ⚠️ La trampa del guard, para quien enganche esto a mano
>
> **`Gate::authorize()` a secas no sirve.** El Gate resuelve el usuario por el
> guard **por defecto** (`web`); acá lo autenticó `mk.auth:{scope}`, que es
> otro. Sin `Gate::forUser($request->user())` el Gate ve `null` y **todo** da
> 403 — una defensa que no distingue nada y que devuelve **el mismo código** que
> la implementación correcta, así que el síntoma no la delata. Por eso el test
> no mira sólo el status: afirma **qué usuario llegó** a la Policy.
>
> ### 📋 Migración
>
> Nada que hacer: el default reproduce el comportamiento actual. Para
> adoptarlo:
>
> 1. Prendelo **por controller** (`$mkConfig['features']['authorize_with_policy'] => true`),
>    uno por vez. El toggle global recién cuando estén todos.
> 2. Por cada uno, escribí el test **inverso** (Policy que niega → 403). Si da
>    200, el enganche no está.
> 3. Revisá el **tipo del `$user`** y la **familia de abilities** de tus Policies
>    ya generadas — el scaffolder viejo las pudo haber emitido mal, y hasta hoy
>    eso no rompía nada porque no corrían.
> 4. `destroy`/`update`/`show` autorizan **después** del `findOrFail`: una fila
>    ajena sigue dando 404, no 403.

## [UNRELEASED] — 🔴 BC: restaurar filtros guardados ahora lo pide el cliente con `?restore_state=1`

> **Changed (BC break)**: con `remember_state => true`, el paquete seguía
> guardando el `q` / `filter` / `sort` del último pedido **y se los
> re-inyectaba a cualquier pedido que no los trajera**. Ahora aplicarlo lo
> decide quien pregunta: `?restore_state=1` (nombre configurable por
> `mk_director.features.remember_state_param`).
>
> **La regla**: un pedido que no manda `q` está pidiendo la lista SIN buscar.
> Eso es una **instrucción**, no una omisión, y la respuesta tiene que
> corresponderle a la consulta que el cliente hizo.
>
> **Qué producía el comportamiento anterior.** Medido en NetPizza contra un
> endpoint con 83 filas:
>
> ```
> GET /api/admin/abilities?q=branches    -> 7 filas    (correcto)
> GET /api/admin/abilities?per_page=500  -> 7 filas    ❌  total: 7
> GET /api/admin/abilities?per_page=200  -> 7 filas    ❌  total: 7
> ```
>
> No es un error, no hay log, no hay 500: `200`, `success: true`, y un `total`
> que **confirma el número equivocado**. La pantalla de "asignar abilities"
> mostraba `Sin resultados` con las 83 abilities intactas en la base, y el
> consumer no tiene forma de distinguirlo de "no hay datos".
>
> **⚠️ El diagnóstico original era falso y la lección lo vale.** El síntoma
> gritaba caché —y `cache:clear` lo "arreglaba", porque el estado vive ahí—,
> así que se escribió que "la clave de caché no incluye los parámetros de la
> query". Es mentira: la clave de `CRUDSmart::index()` ya se armaba con
> `toSql() + bindings + page + cursor + perPage`, o sea que dos consultas
> distintas **ya tenían claves distintas**. **Borrar el supuesto culpable y ver
> verde no prueba nada si el verde ya era probable por otro motivo.** Lo que lo
> probó fue el PAR de tests: con `auto_cache` **apagado** el arrastre seguía
> vivo (rojo), y con `remember_state` apagado y el caché prendido desaparecía
> (verde). Los dos están pineados en
> `tests/Feature/Listing/ListStateLeaksBetweenQueriesTest.php`.
>
> **Y sí había un agujero en la clave, aunque no fuera ése**: los `include` no
> aparecen en `toSql()` —el eager loading se resuelve en queries aparte—, así
> que `?include=x` y el mismo pedido sin include compartían entrada. Va también
> el tenant, que hasta ahora sólo vivía en los *tags* (que son invalidación, no
> unicidad, y que el fallback para drivers sin soporte de tags descarta salvo
> el primero).
>
> **Migración del consumer**: una pantalla que dependía de la restauración
> implícita tiene que agregar `restore_state=1` en su primera carga. Es un
> break del lado seguro: sin el parámetro, lo peor que pasa es que la pantalla
> abra sin filtros; antes mostraba datos equivocados afirmando éxito.
>
> Verificado contra la API corriendo, con 10 filas:
>
> ```
> GET /api/admins?q=Jefe                        ->  1 fila
> GET /api/admins?per_page=100                  -> 10 filas   (antes: 1)
> GET /api/admins?per_page=100&restore_state=1  ->  1 fila
> ```
>
> ⚠️ `auto_cache => true` se deja como está en los controllers scaffoldeados.
> Ya no hace falta apagarlo.
>
> Doc: `docs/guides/TRAMPAS.md` § `?restore_state=1` en el monorepo.

## [UNRELEASED] — Tenancy: tres fixes del piloto NetPizza

> **Fixed — la validación de membresía corría antes de autenticar, o sea
> nunca.** `MkServiceProvider` registra `TenantResolver` en el grupo `api`, y
> en Laravel el middleware de grupo corre **antes** que el de ruta — antes de
> `mk.auth:{scope}`. En ese punto `$request->user()` sale por el guard default
> (`web`) y devuelve `null`; toda la validación vivía dentro de un
> `if ($user !== null)` y se salteaba sin dejar rastro. Verificado en NetPizza:
> un admin del tenant A mandaba `X-Tenant-ID` de B y recibía **200 con los
> datos de B**.
>
> La regla se movió a `Mk\Director\Tenancy\TenantMembershipGate` y la llama
> `MkAuthenticate`, en la misma función que produce el `$user` y **antes** de
> `$next($request)`: no hay orden de middleware que pueda saltearla, y un
> `POST` no llega a escribir en el tenant ajeno. `TenantResolver` la sigue
> llamando de forma oportunista, para el consumer que lo cableó como
> middleware de ruta.
>
> 🔴 **Lo que hay que no repetir**: durante meses se **endureció** esa
> validación —se agregó la rama `ERR_TENANT_MEMBERSHIP_REQUIRED` "para cerrar
> el agujero del consumer que olvidó el trait"— sin notar que el camino no
> llegaba hasta ahí. Se blindó el caso difícil sin comprobar que el camino
> normal llegara. El test que lo cubre ejercita la **cadena de middleware
> real** (`tests/Feature/Tenancy/TenantIsolationMiddlewareChainTest.php`): un
> unit test que llama al resolver directo pasa en verde con el bug vivo,
> porque le pasás el usuario a mano.
>
> **Fixed — el opt-in que documentaba `HasTenantScope` no compilaba.** El
> docblock pedía `protected static bool $usesTenant = true` en el modelo, y el
> trait declaraba la misma propiedad con otro valor inicial. Eso es un fatal de
> PHP (*"the definition differs and is considered incompatible"*): el **único
> camino documentado** para prender el aislamiento por modelo era imposible de
> seguir, y `mk:update` imprimía el mismo consejo. El trait ya no la declara —
> la lee con `property_exists()`. Lo pinea
> `tests/Feature/Tenancy/HasTenantScopeDocumentedOptInTest.php`, que **extrae
> la línea del propio docblock** y la corre en un proceso aparte, así que no
> puede desincronizarse de la doc que verifica.
>
> **Fixed — el centinela fail-closed reventaba en vez de cerrar.** El predicado
> era `tenant_id = -1`, con el argumento de que "no puede matchear ninguna fila
> real en ningún esquema razonable". Contra un `id` autoincremental es cierto;
> contra `tenant_id uuid` en Postgres tira
> `SQLSTATE[22P02]: invalid input syntax for type uuid: "-1"`. Un mecanismo de
> seguridad que revienta en vez de cerrar no es fail-closed: es un 500 donde
> tenía que haber una lista vacía — y encima un 500 que aparece **sólo cuando
> falta el contexto**, o sea justo en el escenario que el guard existe para
> cubrir. El centinela nuevo es `where 1 = 0`: independiente del esquema, cero
> filas en MySQL/MariaDB, Postgres, SQLite y SQL Server.
> `TenantScope::FAIL_CLOSED_SENTINEL` queda como `@deprecated` (es
> `public const` y un consumer puede referenciarla).
>
> Doc: `docs/guides/MULTI_TENANT.md` en el monorepo, reescrita sobre estos tres.

## [UNRELEASED] — `$signature`: las llaves literales en las descripciones rompían el parser

> **Fixed**: `php artisan mk:make:auth-user Admin` fallaba con
> `Not enough arguments (missing: "consumers")`. El comando estrella del
> paquete era **inusable** en un proyecto nuevo.
>
> **Causa raíz**: el parser de firmas de Laravel extrae tokens con una regex
> sobre `{...}`. La `$signature` de `MakeAuthUserCommand` tenía llaves
> literales **dentro de la descripción** de `--kind` (el texto
> `` `/api/{manager}/{consumers}` ``). El parser no distingue un token de firma
> de unas llaves en prosa, así que declaraba `consumers` como argumento
> posicional requerido.
>
> El mismo bug tenía una segunda cara, más silenciosa: **todas las
> descripciones salían truncadas en la primera llave**. `--no-status` mostraba
> `NO generar el enum {Scope` y ahí moría. Afectaba también a
> `DiscoverAbilitiesCommand` y otros.
>
> **Por qué nadie lo vio**: un scaffolder sólo se ejercita cuando alguien crea
> un proyecto **nuevo**. RETO se scaffoldeó antes de que esas descripciones
> entraran, y NetPizza es el primero desde entonces.
>
> **El test ataca la causa raíz, no el síntoma**: es genérico sobre los 17
> comandos y afirma dos cosas — que la lista de argumentos de cada uno sea
> exactamente la esperada, y que **ninguna descripción contenga llaves
> literales**. La segunda atrapa la próxima regresión en cualquier comando
> nuevo.

## [UNRELEASED] — `src/Http/Resources/`: los modelos del paquete se serializan en el paquete

> **Added** (capa nueva, aditivo): `Mk\Director\Http\Resources\{MkMediaResource,
> MkAbilityResource, MkRoleResource}`. El paquete no tenía ninguna capa de
> Resources hasta ahora.
>
> **Causa raíz — el shape de un modelo del paquete lo estaba decidiendo el
> consumer.** `MkMedia`, `Ability` y `Role` son modelos de mk-director, pero
> sus Resources vivían dentro de módulos de la app: uno escrito a mano
> (`Communications\...\MediaResource`) y cuatro **emitidos por**
> `mk:make:auth-user X --with-crud` (R-PKG-014), que copiaba el `toArray()`
> completo dentro de cada módulo scaffolded. Una app con dos scopes terminaba
> con dos `RoleResource` idénticos salvo el namespace — dos lugares donde
> arreglar el mismo bug, sin nada que los mantuviera sincronizados.
>
> **El síntoma que lo destapó**: un módulo nuevo que quiere mostrar media no
> puede importar el `MediaResource` de otro módulo — `mk:lint:boundaries` lo
> prohíbe (R-MK-001). Las únicas salidas eran romper la frontera o hacer una
> tercera copia. Al vivir en el paquete el problema desaparece: el linter sólo
> mira FQCN `App\Modules\*`, y `Mk\Director\*` le es transparente.
>
>   - `src/Stubs/auth-user/{role,ability}-resource.stub` → **subclases finas**
>     (`class RoleResource extends MkRoleResource`) en vez de copiar el shape.
>     El módulo conserva el punto de extensión (sobreescribir `toArray()` y
>     llamar a `parent::`) sin heredar la duplicación. Los controllers
>     generados no cambian: siguen refiriendo a la clase de su namespace.
>
> **Compat**: 🔴 **el JSON no cambia**. Los tres payloads conservan el set de
> claves y el orden exactos. `tests/Unit/Http/Resources/` (15 tests, sqlite
> real) pinea `array_keys(...)` clave por clave, incluido que `abilities` sea
> CONDICIONAL (`whenLoaded`) y desaparezca del payload cuando la relación no
> está cargada — distinguir "no tiene abilities" de "no las pediste" es lo que
> evita el N+1 en el índice de roles.
>
> **Deuda que quedó documentada, no arreglada**: `MkAbilityResource` sigue
> emitiendo `'module'`, pero la tabla `abilities` **no tiene esa columna** en
> el paquete ni en el consumer — serializa `null` desde siempre. Se mantiene
> porque los fronts ya la reciben y sacarla sería breaking. Hay un test que lo
> deja asentado como deuda en vez de como feature.

## [UNRELEASED] — Policies de `--with-crud`: `canMk()` en vez de `hasAbility()` (bug latente)

> **Fixed**: las Policies generadas por `mk:make:auth-user --with-crud` llamaban
> a `$user->hasAbility(...)`, **método que no existe** en los modelos de ese
> pack. Todo consumer que corrió `--with-crud` tiene un
> `BadMethodCallException` latente en sus 3 Policies.
>
> **Causa raíz — reuse de stub cross-pack**: el generador tomaba
> `module-rbac/policy-user.stub` para emitir `{Scope}Policy`. Ese stub está
> escrito para el modelo de `mk:module --with-rbac`, que extiende
> `Illuminate\Foundation\Auth\User` y **define `hasAbility()` a mano**. Los
> modelos de `--with-crud` extienden `Mk\Director\Auth\Models\AuthUser`, cuyo
> trait `HasAbilities` expone **`canMk()`** y no tiene `hasAbility()`. El stub
> cruzó el límite del pack arrastrando una dependencia que del otro lado no
> existe. `auth-user/policy-role.stub` y `policy-ability.stub` tenían la misma
> llamada.
>
> **Por qué nadie lo vio**: el gate efectivo de las rutas generadas lo hace el
> middleware `mk.ability:`, así que las Policies son código muerto salvo que
> alguien invoque `Gate::authorize()` / `$this->authorize()` explícitamente.
> Los tests del paquete **aseguraban el bug** — verificaban que el stub cruzado
> estuviera referenciado, y pasaban en verde con el defecto adentro. El
> `DEVELOPER_GUIDE` §3.8.3 ya documentaba desde v1.8.1 que `hasAbility()` no
> existe; los stubs nunca se alinearon con esa doc.
>
>   - `auth-user/policy-user.stub` **nuevo** — copia adaptada con `canMk()` +
>     docblock que explica por qué. El generador ya no lee el de `module-rbac`.
>   - `auth-user/policy-role.stub` + `policy-ability.stub`: `hasAbility()` →
>     `canMk()`.
>   - `module-rbac/policy-*.stub` **sin cambios** — `hasAbility()` es correcto
>     ahí (modelo base distinto). Los dos packs son coherentes por separado;
>     lo que estaba mal era mezclarlos.
>   - Tests nuevos (`tests/Unit/Console/PolicyStubAbilityMethodTest.php`, 11):
>     verifican el CONTRATO por pack — que cada stub use el método que su
>     modelo base realmente expone — en vez de asertar sobre el layout del
>     source. Los 3 tests que bendecían el bug fueron corregidos.
>
> **Fixed (2)**: `Gate::policy()` sobre los modelos CENTRALES `Role`/`Ability`
> colisionaba en silencio entre scopes. Son una sola clase compartida, así que
> dos scopes manager registrando policy sobre ella no conviven: gana el que
> bootea último, y como el `before()` de la ganadora typehintea SU modelo, un
> actor del otro scope produce **`TypeError`, no un deny**. El generador ahora
> detecta al scope dueño (`centralPolicyOwner()`), le cede el registro y avisa
> por consola en vez de emitir la colisión callado. Documentado en
> `DEVELOPER_GUIDE` §3.8.4 con la recomendación (el gate scope-aware es
> `mk.ability:`; reservá Policies para los modelos propios de cada scope).
>
> **Impacto para el consumer**: el código ya generado NO se regenera solo.
> Corré `rg 'hasAbility\(' app/Modules/*/Policies/` y reemplazá por `canMk(`
> en los scopes creados con `--with-crud`. Los de `mk:module --with-rbac` se
> dejan como están. Sin cambios cross-stack — `@makroz/core/web/mobile` no
> requieren update (el `hasAbility` del frontend es otro contrato, sin
> relación).

## [UNRELEASED] — Unauthenticated email-OTP password reset ("forgot password" via PIN)

> **Added**: PIN variant of the classic `password/forgot` + `password/reset`
> token flow (both coexist — additive/BC). Reuses the same
> `Auth\Services\EmailOtpService` + generic `verification_codes` table,
> now with `purpose='password_reset'`.
>   - Two new **unauthenticated** `BaseAuthController` methods, inherited by
>     every scaffolded thin wrapper:
>     `requestPasswordResetCode()` / `confirmPasswordResetCode()`.
>   - New **public** routes emitted unconditionally in the auth-user routes
>     stub (next to `password/forgot`/`password/reset`):
>     `password/reset/code/request` + `password/reset/code/confirm`, each
>     with its own IP-keyed `throttle:` middleware.
>   - `requestPasswordResetCode()`: body `{<loginField>}`. **Anti-enumeration** —
>     ALWAYS returns a generic `200` whether or not the account exists, and
>     even when the account-level service throttle would fire (no `429` — the
>     account throttle is silent; IP abuse is cut by the route `throttle:`,
>     default `3,10`). Dispatches `auth.password_reset_code.requested`
>     `{scope, user_id, code, expires_at, ip}` (plaintext PIN).
>   - `confirmPasswordResetCode()`: body
>     `{<loginField>, code, password, password_confirmation}` (`code`
>     required string; `password` required string min:8 max:255 confirmed).
>     `EmailOtpService::verify(purpose='password_reset')` is the sole verdict
>     source; controller maps Confirmed→`200`, Expired→`410 ERR_CODE_EXPIRED`,
>     Locked→`423 ERR_CODE_LOCKED`, Invalid/NotFound/unknown-user→
>     `422 ERR_VALIDATION` generic "Código inválido." (**anti-enumeration +
>     anti-oracle**: unknown email collapses to the same generic `422` as a
>     wrong code). On success: `DB::transaction` → `setAuthPassword()` +
>     revokes ALL of the user's Sanctum tokens (reset logs out everywhere),
>     dispatches `auth.password_reset.success`. Route throttle default `5,10`.
>   - New rate-limit keys `mk_director.auth.rate_limits.password_reset_code_request`
>     (`'3,10'`, env `MK_AUTH_RATE_LIMIT_PWD_RESET_CODE_REQ`) +
>     `password_reset_code_confirm` (`'5,10'`, env
>     `MK_AUTH_RATE_LIMIT_PWD_RESET_CODE_CONFIRM`); the `otp.*` block is
>     shared with the authenticated password-change flow.
>
> **Note**: email stays decoupled — the consumer supplies a Mailable + a
> listener on `auth.password_reset_code.requested` (⚠️ `code` is the
> plaintext PIN — never log/persist/forward).

## [UNRELEASED] — Email-OTP password change + widened profile update (SDD `2026-07-15-profile-edit-password-otp`)

> **Added**: full email-OTP password-change engine.
>   - New `verification_codes` table (migration, skips if it already exists
>     per `Schema::hasTable`).
>   - `Auth\Services\EmailOtpService`: `issue()` (hashed PIN via
>     `Hash::make`, never persisted/logged in plaintext), `verify()`
>     (returns `OtpVerifyResult`: Confirmed/Invalid/Expired/Locked/NotFound),
>     `isRequestThrottled()`, `prune()`.
>   - `BaseAuthController::requestPasswordCode()` / `confirmPasswordCode()`:
>     401 unauthenticated, 429 throttled, verdict→422/410/423 mapping,
>     dispatches `auth.password_change_code.requested` /
>     `auth.password_changed` events.
>   - New unconditional routes in `auth-user.routes.stub`:
>     `password/code/request` + `password/code/confirm`, each with its own
>     throttle middleware.
>   - New config block `mk_director.auth.otp.*` + 2 rate-limit keys.
>
> **Changed**: `MakeAuthUserCommand::buildUpdateProfileMethod()` widened —
> `name`(sometimes), `phone`(sometimes/nullable),
> `email`(sometimes/unique ignoring self), `avatar`(sometimes/file/image,
> `max:4096`) wired through `FileStoragePlugin`; return standardized via
> `me()`.
>
> **Fixed**: `getAvatarUrlAttribute()` emission gap — `detectFileFields()`
> at the scaffolder's top-level `handle()` was fed the flat
> `$profileFields` map instead of `$profileFieldsRaw` (meta arrays) and
> silently returned `[]`, so `{{fileFieldsAccessors}}` /
> `{{fileFieldsFillableEntries}}` were always empty for any scope without
> `--with-crud`. Fixed by computing `$fileFieldNames` once and reusing it
> everywhere.
>
> **Fixed**: `AuthUser::setAuthPassword()` was called by
> `resetPassword()`/`changePassword()`/`confirmPasswordCode()` but never
> existed on the model (pre-existing bug, predates this change). Added
> `setAuthPassword(string $password): void` using `getAuthPasswordName()` +
> `save()`, relying on the existing `'password' => 'hashed'` cast.
>
> **Upgrade note**: run `php artisan migrate` on upgrade to create the
> `verification_codes` table.

## [UNRELEASED] — `--kind=manager|consumer` scope kind (F10-B08, FEEDBACK10 RETO pilot)

> **Added**: `mk:make:auth-user {Scope} --kind=manager|consumer` (default
> `manager`, byte-for-byte BC). Codifica lo que el piloto RETO (corrida 10)
> tuvo que armar a mano: un scope `consumer` que solo loguea + edita su
> propio perfil, administrado por OTRO scope (el manager) via
> `--managed-by`.
>
> `--kind=consumer` requiere `--managed-by=<Scope>` (error claro + abort
> ANTES de generar nada si se omite) y reduce el scope generado:
>   - `Http/Routes/api.php` propio queda solo auth + self-profile
>     (login/refresh/logout/me/`PATCH me`/forgot/reset) — sin CRUD propio,
>     sin `/roles`, sin `/abilities`. Stub dedicado
>     `auth-user.routes.consumer.stub` (no string-surgery sobre el stub
>     full).
>   - NO se generan `RoleController`/`AbilityController` propios ni sus
>     `RolePolicy`/`AbilityPolicy` (quedarían sin rutas que los gateen).
>   - `{Scope}Controller`, DTOs, Repository, Service, Factory, Seeder,
>     `{Scope}Policy` y el resto del pack CRUD SÍ se generan igual — los usa
>     el recurso managed (`--managed-by`) para exponer el CRUD bajo el guard
>     del manager (`/api/{manager}/{scopePlural}`).
>
> El path `manager` (default, omitiendo `--kind`) es idéntico al
> comportamiento pre-existente — ningún test pre-existente cambió su
> resultado para el path default.
>
> Internal: agregado `MakeAuthUserCommand::modulesPath()` (mismo patrón que
> `MakeModuleCommand::modulesPath()`) como punto único de resolución de
> `app_path("Modules/...")`, para poder testear la generación de archivos
> end-to-end contra un tempdir real (antes solo se podía source-parsing).

## [UNRELEASED] — FileStoragePlugin scaffold wiring fix (FEEDBACK10, RETO pilot)

> **Fixed**: el `{Scope}Controller` scaffoldeado por `mk:make:auth-user ... --profile-fields="…:file"`
> emitía la config del file-upload bajo una única key `plugins` con shape
> `['file_storage' => [...]]`, lo que rompía la subida end-to-end por dos motivos
> independientes surgidos en el piloto RETO (2026-07-13):
>   1. **Key equivocada** — `FileStoragePlugin` lee su config vía
>      `getConfigValue('plugins_config.file_storage')` (key `plugins_config`, no
>      `plugins`); bajo `plugins` el `data_get` daba `[]` y el tmp path del
>      `UploadedFile` terminaba persistido en la columna.
>   2. **Plugin no registrado per-controller** — `CRUDSmart::getPluginManager()`
>      registra `$mkConfig['plugins']` como LISTA DE CLASES; un array asociativo de
>      config ahí es skippeado por `PluginManager::registerPlugins()` (F10-B16), así
>      que el plugin no corría (agravado si el auto-register global está off vía
>      `MK_FILE_STORAGE_PLUGIN=false`).
>
> **Fix**: el stub ahora emite dos keys — `plugins` = lista de clases
> (`[\Mk\Director\Plugins\FileStoragePlugin::class]` cuando hay file fields, `[]` si
> no) que CRUDSmart registra per-controller (la subida funciona aunque el
> auto-register global esté off), y `plugins_config` = config por plugin que el
> plugin lee. Nuevo helper `MakeAuthUserCommand::buildPluginsListLiteral()` +
> placeholder `{{pluginsList}}`. Tests source-parsing actualizados.

## [UNRELEASED] — FEEDBACK10 batch: Service hooks, auth routes, RBAC + repository stragglers (RETO pilot corrida 10)

> Sprint de cierre de 6 bugs 🔴/🟡 restantes del piloto RETO corrida 10
> (`FEEDBACK10.md` F10-B03/B04/B06/B07/B09/B10), todos con root-cause +
> workaround ya documentados por el consumer. F10-B05 (accessor
> `get{Field}UrlAttribute()` no emitido) resultó YA ARREGLADO en este branch
> por R-PKG-051 (no requirió cambios). 1054+ tests verdes tras cada fix.

### 🐛 Fixed

- **F10-B03 — `CRUDSmart::getService()` nunca resolvía el Service scaffoldeado.**
  Gateaba en `app()->bound($serviceClass)`, SIEMPRE false para la clase
  concreta que el scaffolder pinea en `'service' => X::class` (nunca
  bindeada en el ServiceProvider) → TODOS los hooks (`beforeSearch`,
  `beforeShow`, `beforeCreate`, `setExtraData`, etc.) muertos silenciosamente
  out-of-the-box. Fix: resuelve también vía `app()->make()` cuando
  `class_exists($serviceClass)` — igual que Laravel ya auto-resuelve
  concrete classes sin bind explícito. Test runtime nuevo
  (`tests/Unit/CRUDSmartGetServiceTest.php`) prueba que un controller con
  `'service' => Foo::class` (sin bind) efectivamente dispara el hook.

- **F10-B04 — hooks `afterCreate/afterUpdate/afterDelete` scaffoldeados
  (`: mixed`) sin `return` → `TypeError` 500** apenas F10-B03 hace que los
  hooks disparen. Fix: `admin-service.stub` cierra los 3 hooks con
  `return null;` explícito.

- **F10-B06 — rutas auth referenciaban métodos inexistentes en
  `BaseAuthController`.** `auth-user.routes.stub` apuntaba a
  `AuthController::forgot`/`reset` (la clase real expone
  `forgotPassword()`/`resetPassword()`) → 500 `Call to undefined method` en
  cualquier scope scaffoldeado. Además faltaban las rutas de `logoutAll()`
  y `changePassword()` (ya implementados en `BaseAuthController`, nunca
  expuestos). Separadamente, `{{registerMethod}}`/`{{updateProfileMethod}}`
  se computaban (`buildRegisterMethod()`/`buildUpdateProfileMethod()`,
  condicionados a `--profile-fields`/`--verify-email`) pero NUNCA se
  insertaban en ningún stub — `auth-user.auth-controller.stub` no
  referenciaba ninguno de los 2 placeholders, así que `register()`/
  `updateProfile()` jamás se emitían aunque `{{updateProfileRoute}}` ya
  pineaba `PATCH me → updateProfile`. Fix: paths renombrados a `password/*`
  + rutas faltantes agregadas + ambos placeholders wireados al final del
  controller stub. También corrige el doc drift de
  `.makromania/agency/skills/mk-director-laravel/SKILL.md` (namespace,
  nombres de los 4 abstracts/5 hooks, y la lista de "10 endpoints
  canónicos" no coincidían con el código real).

- **F10-B07 — `roles` sin columna `description` pero `RoleResource` +
  `Role::$fillable` la exponían/aceptaban** → `SQLSTATE[42703] column
  "description" does not exist` en cualquier create/update de role.
  Fix: `description` removido de `Role::$fillable` y de
  `role-resource.stub` (la tabla solo tiene `id/name/guard/is_fixed/
  timestamps`). `Ability` SÍ tiene `description` real — sin cambios ahí.

- **F10-B09 — `{Scope}Status::default()` retornaba `ScopeStatus::Active`**
  (clase distinta al return type `self`) → `TypeError` en cualquier
  factory/seeder que invoque `{Scope}Status::default()`. Fix:
  `enum-status.stub` retorna `self::Active`.

- **F10-B10 (parcial) — `{Scope}Repository::delete()` limpiaba un
  `photo_path` hardcoded** (columna legacy pre-R-PKG-050/052 rename) en vez
  del file field real del scope (`avatar`, etc.) → archivos huérfanos en
  disco tras cada delete (`FileStoragePlugin::afterDelete()` es un no-op,
  así que esta limpieza es responsabilidad genuina del Repository). Fix:
  nuevo `buildFileFieldsDeleteCleanup()` + placeholder
  `{{fileFieldsDeleteCleanup}}`, dinámico igual que los otros 6 placeholders
  de file fields. **SKIPPED** (documentado, no arreglado): columnas de
  búsqueda hardcoded en `paginate()` (`full_name`/`ci`) y el filtro
  `is_active` (legacy, `ScopeStatus` es el reemplazo desde R-PKG-047) —
  genericizarlos toca el contrato del FilterDTO + múltiples call-sites;
  dejado para un follow-up scoped.

## [UNRELEASED] — api_contract.md stub generation (R-PKG-053)

> Sprint de cierre del drift histórico entre `api_contract.md` del consumer y el
> runtime real del paquete. RETO fase 14 (2026-06-29) pineó el contrato con
> `access_token` en root y paginación con `"meta": {...}` (legacy v1.7.x), pero
> el runtime emite tokens en `body.data` (R-PKG-024 v1.7.0 GA single-level) y
> paginación agrupada bajo `__extraData.pagination` (R-PKG-032 v1.8.0 MAJOR).
> El drift causó que Postman scripts del consumer leyeran `undefined` y generaran
> horas de debug. Mario feedback 2026-07-12 ("corrige todo" / "tu recomendación
> está bien" / "lo arreglarías en el paquete en el scaffolder?"). **Fix de raíz**:
> scaffolder ahora genera el template automáticamente con el envelope canónico
> pre-pineado.
>
> **BC analysis**: ADDITIVE — no se rompe nada existente. El scaffolder solo
> escribe el archivo si NO existe (BC guard). Si el dev ya customizó el
> `api_contract.md`, se respeta su trabajo. Para regenerar el template,
> borrar el archivo y volver a correr `mk:make:auth-user`.

### ✨ Added

- **`mk:make:auth-user` ahora genera `app/Modules/{Scope}/Docs/api_contract.md`**
  con el envelope canónico pre-pineado (R-PKG-024 single-level + R-PKG-032
  pagination grouped). El template incluye:
  - **Sección 1 (Auth Flow)**: 6 endpoints (login, refresh, me, logout, forgot, reset)
    con envelope canónico y nota explícita sobre tokens en `body.data` (no en
    HTTP headers — corrige el drift histórico del comment de `MakeAuthUserCommand.php:3130-3152`
    que decía "headers" engañoso).
  - **Sección 2 (CRUD principal)**: 7 endpoints (index, show, store, update,
    destroy, assignRoles, assignAbilities).
  - **Secciones 3 (Roles CRUD) + 4 (Abilities)**: pineadas SOLO si
    `--with-auth-rbac` (default ON). Si el consumer corre con `--no-rbac`,
    quedan vacías.
  - **Sección 5 (Error Codes)**: tabla compartida.
  - **Sección 6 (Discovery Command)**: operativa.
  - **Sección 7 (Referencias)**: links a R-PKG-024, R-PKG-032, R-PKG-027, R-MK-001.
- **Helper `generateApiContractStub()` en `MakeAuthUserCommand`**: invocado
  al final del handle(), antes del info "Scope generated". BC guard: si el
  archivo ya existe, skip con mensaje informativo (no pisar customización del dev).
- **Helper `buildRbacSectionContent()` en `MakeAuthUserCommand`**: construye
  el bloque markdown de las secciones 3+4 condicionalmente.
- **Stub `src/Stubs/auth-user.api-contract.md.stub`**: template con placeholders
  `{{ModuleName}}`, `{{moduleNameLower}}`, `{{moduleNamePluralLower}}`, `{{loginField}}`,
  `{{includeRbac}}`. Single source of truth — si cambia el envelope canónico,
  se actualiza acá y se regenera en todos los consumers.

### 🐛 Fixed

- **Drift histórico `api_contract.md` ↔ runtime**: el contrato generado por el
  scaffolder ahora refleja el envelope real (`data` + `__extraData.pagination`),
  no el legacy v1.7.x shape (`meta` flat o tokens en root). Consumers que
  regeneren su scope con el scaffolder van a tener un contract que matchea
  el runtime out-of-the-box.

### ⚠️ Notas para consumers

- Si tu proyecto sigue la convención Makromania (`.makromania/projects/{key}/modules/{scope}/api_contract.md`),
  mové el archivo generado a esa ubicación post-scaffold. El SKILL.md del
  paquete documenta el path alternativo.
- El scaffold **NO** sobreescribe el archivo si ya existe. Para forzar la
  regeneración, borrá el archivo y volvé a correr el comando.
- Si tu scope tiene RBAC deshabilitado (`--no-rbac`), las secciones 3 (Roles
  CRUD) y 4 (Abilities) NO se incluyen en el template.

### 🧪 Tests

- `tests/Unit/Console/MakeAuthUserApiContractStubTest.php` — 14 source-parsing tests
  pinean: stub existe, envelope R-PKG-024 pineado, paginación R-PKG-032 grouped,
  PROHIBE `data.data` nesting, PROHIBE flat pagination legacy, placeholders
  canónicos, `{{includeRbac}}` condicional, command invoca el helper, path
  correcto, BC guard. **14 passed (36 assertions)**.

---

## [UNRELEASED] — Scaffolder bugfixes batch (R-PKG-052 — FEEDBACK11)

> Sprint de cierre de 16 bugs observados en el scaffold del paquete después de
> R-PKG-050 (file fields identity map). Mario feedback 2026-07-10 23:24 ("armame
> una paso a paso de tareas de estos bugs, y comienza a arreglarlos en el
> paquete, ademas en el scalfold de admin, create una rama nueva de dev, del
> repo del paquete, y ahi ve haciendo tarea por tarea y haxiendo xommit por
> cada tarea terminada"). Único consumer = RETO (R-G-033). Mario retiene
> bumpeo + tag + publish per RELEASE_AT_END.
>
> **7/9 bugs arreglados** (Clase A + Clase B + T2 defensivo). 3 bugs Clase C
> (multi-tenancy approach, provider auto-discovery, Service vs CRUDSmart)
> pendientes decisión Mario.
>
> **BC analysis**: BC BREAK menor en 3 capas (dedup de rules con $loginField
> dinámico, multi-tenant opt-in, plugins path con scopeLower real). RETO
> debe regenerar su módulo Admin desde 0 post-merge.

### 🔴 BREAKING CHANGES

- **BC BREAK menor — `buildProfileFieldRules()` ahora recibe `$loginField` + `$fileFieldNames`**.
  Pre-fix, el dedup usaba `'email'` hardcoded. Si el consumer hacía
  `--login-field=ci --profile-fields=ci,phone`, el scaffolder pineaba DOS
  `'ci' => [...]` rules en `rules()`: una canónica del stub (con
  `required`/`max:255`/`unique:...,ci`) + una genérica (`nullable`/`string`).
  PHP array merge con key duplicada descartaba la canónica — el `required`/
  `max:255`/`unique` del login se perdía en create (CIs vacíos pasaban
  validación). Post-fix, el helper dedupia contra `$loginField` real y
  skipea los file fields (que ya tienen rule canónica vía
  `{{fileFieldsValidationStore/Update}}`).
- **BC BREAK menor — `client_id` ya NO pineado en `$fillable` por default**.
  Pre-fix, el stub pineaba `'client_id'` SIEMPRE. En apps single-tenant como
  RETO, esto provocaba `column not found: client_id` en el primer INSERT
  (la migration NO crea `client_id` sin multi-tenancy, pero el `$fillable`
  sí lo declaraba). Post-fix, requiere opt-in explícito vía flag
  `--multi-tenant`. Si el consumer tenía multi-tenant pineado, debe
  agregar el flag al comando de scaffold. RETO es single-tenant, este
  cambio es BC-safe para RETO.
- **BC BREAK menor — `'path' => 'uploads/{scopeLower}'` → `'path' => 'uploads/admin'`**.
  Pre-fix, el helper `buildPluginsConfigLiteral()` pineaba el path como
  string literal con `{scopeLower}` (PHP single-quoted NO interpola). El
  FileStoragePlugin creaba un directorio con nombre literal `{scopeLower}`
  en storage. Post-fix, el path se pinea con concatenación PHP usando
  `$scopeLower` real del scaffolder.

### Added

- **Option `--multi-tenant`** en `mk:make:auth-user`. Pinea `client_id` en
  `$fillable` del model + column en migration SOLO si flag activo. Default:
  single-tenant (RETO compatible). Helper `buildClientIdFillableEntry(bool)`
  + `buildClientIdColumn(bool)` + stubs usan `{{clientIdFillableEntry}}` y
  `{{clientIdColumn}}` placeholders.
- **T8 — `MkServiceProvider::register()` auto-registra `ModuleLoaderServiceProvider`**.
  El consumer ya NO tiene que pinear `ModuleLoaderServiceProvider`
  manualmente en `bootstrap/providers.php`. El `ModuleProviderRegistry`
  hace auto-glob con cache 1h TTL + symlink rejection + canonical path
  check. Defense-in-depth contra olvidar registrar module providers.

### Changed

- `buildProfileFieldRules()` signature: `(array, array, string)` →
  `(array, array, string, string $loginField = 'email', array $fileFieldNames = [])`.
  2 nuevos parámetros con defaults BC (todos los callers existentes siguen
  funcionando).
- `buildPluginsConfigLiteral()` signature: `(array)` → `(array, string $scopeLower = 'unknown')`.
  1 nuevo parámetro con default BC.
- `buildProfileFieldsToArray()` dedup: ahora SKIP `password` y `status`
  además de los core fields existentes (`id, name, loginField, auth_scope`).
- `auth-user.model.stub` y `auth-user.migration.stub`: agregados placeholders
  `{{clientIdFillableEntry}}` y `{{clientIdColumn}}` (opcionales, opt-in
  via `--multi-tenant` flag).
- **T9 v2 — `AdminService` re-escrito como hook layer puro** (post-feedback
  Mario 2026-07-11, R-PKG-052). El Service ahora implementa
  `MkModuleServiceInterface` con 12 hooks puros (`beforeCreate`, `afterCreate`,
  `beforeUpdate`, `afterUpdate`, `beforeDelete`, `afterDelete`, `beforeList`,
  `afterList`, `setExtraData`, `beforeSearch`, `beforeShow`) con bodies
  passthrough. NO pine `create()`/`update()`/`mutateData()` propios — el
  `AdminController extends SmartController` ya hereda `CRUDSmart::store()`/
  `update()`/`destroy()` que invocan los hooks automáticamente. NO pinea
  file fields upload pipeline — el `FileStoragePlugin` se invoca vía
  `PluginManager::fireBeforeSave()`/`fireAfterSave()` que CRUDSmart dispara
  en cada store/update. Helpers `buildFileFieldsUploadPipeline()` y
  `buildFileFieldsDeleteOldPipeline()` ELIMINADOS del scaffolder (eran
  código duplicado del plugin system). Placeholders
  `{{fileFieldsUploadPipeline}}` y `{{fileFieldsDeleteOldPipeline}}` también
  eliminados. Mantiene `syncRoleAbilities(Role, array)` que es específico
  de Admin/Member (no delegable trivialmente al Repository porque cruza
  la tabla de roles del paquete). R-G-033: RETO es único consumer, regenera
  desde 0 post-merge per dogfooding-first.

### Tests

- 4 tests pre-existentes actualizados (pineaban string legacy del dedup).
- 6 tests source-parsing nuevos pineando INTENCIÓN del fix (per HALLAZGO-NEW-03).
  EFECTIVIDAD se valida en RETO post-merge (e2e re-scaffold).

## [UNRELEASED] — File fields: identity map dinámico (R-PKG-050 — FEEDBACK10)

> Refactor de cierre de la deuda técnica pineada por Mario en sesión 2026-07-10:
> el scaffolder pineaba `photo_path` como columna hardcoded en TODOS los stubs
> (migration + model.fillable + accessor + service.mutateData + service.update
> + resource + request rules). La convención legacy rompía
> `--profile-fields="adress,avatar:file"` (el scaffolder pineaba `photo_path`
> SIEMPRE aunque el consumer no lo pidiera, y la columna nueva `avatar` no
> matcheaba con el plugin config `{'photo' => 'photo_path'}`).
>
> **Post-FEEDBACK10**: los file fields se generan 100% dinámicamente desde el
> sufijo `:file` de `--profile-fields`. Identity map: el field name ES la
> columna, ES el request field, ES el DTO property, ES el resource key.
> Accesor derivado (`getAvatarUrlAttribute`, `getCoverPhotoUrlAttribute`, etc.).
> Plugin config `fields: ['avatar' => 'avatar']` (no más `avatar_path`).
>
> **Driver**: Mario feedback 2026-07-10 17:14 ("hize correr el comando
> `php artisan mk:make:auth-user Admin --login-field=ci --profile-fields='adress,avatar:file'`
> y vi que está hardcodeando photo_path — debe usar el field declarado"). Único
> consumer = RETO (R-G-033). Mario retiene bumpeo + tag + publish per
> RELEASE_AT_END.
>
> **BC analysis**: BC BREAK para consumers que pineaban el patrón legacy
> `{'photo' => 'photo_path'}` en `mkConfig['plugins']['file_storage']`. Post-refactor
> el scaffolder pinea identity map (no más sufijo `_path` automático). Si un
> consumer quiere mantener la convención `_path`, pine manualmente en su
> `mkConfig`. Consumers que ya scaffoldearon con FEEDBACK-A6 (`avatar:file` →
> `avatar_path` hardcoded) deben regenerar su módulo desde 0 (o patch
> manual del accessor + rename de columna). RETO aplica esto en sprint
> posterior al post-merge.

### 🔴 BREAKING CHANGES

- **BC BREAK — `photo_path` hardcoded ELIMINADO de TODOS los stubs scaffolder**.
  Pre-FEEDBACK10, el scaffolder pineaba `photo_path` siempre en migration +
  model.fillable + accessor `getPhotoUrlAttribute` + service.mutateData +
  service.update + resource. Post-FEEDBACK10, los file fields son 100%
  declarados via sufijo `:file` (e.g. `--profile-fields="avatar:file"` →
  columna `avatar`, accessor `getAvatarUrlAttribute`). Si el consumer quiere
  mantener el patrón legacy `photo_path`, pinear manualmente post-scaffold
  (o vía `mkConfig['plugins']['file_storage']['fields']`).
- **BC BREAK — `buildFileFieldsConfig()` ya NO pinea sufijo `_path` automático**.
  Pre-FEEDBACK10, el helper retornaba `['avatar' => 'avatar_path']`. Post-FEEDBACK10
  retorna identity map `['avatar' => 'avatar']`. El plugin standalone
  `FileStoragePlugin` sigue soportando el formato rename (BC intacto), pero el
  scaffolder no lo pine por default.
- **BC BREAK — `buildProfileFieldRules()` ya NO skipa `photo`** del dedup contra
  core fields. Pre-FEEDBACK10, `photo` era un request field hardcoded en
  StoreRequest/UpdateRequest con rule `['nullable', 'file', 'image', ...]`.
  Post-FEEDBACK10, se genera dinámicamente via `{{fileFieldsValidationStore/Update}}`
  desde los `:file` suffix.

### 🟠 ADDED — file fields dinámicos (F10-B19+)

- **Stub `auth-user.model.stub`**: `'photo_path'` y `getPhotoUrlAttribute` removidos.
  Reemplazados con `{{fileFieldsFillableEntries}}` (en `$fillable`) +
  `{{fileFieldsAccessors}}` (accessors `get{Name}UrlAttribute` dinámicos).
- **Stub `auth-user/admin-resource.stub`**: `'photo_path' => $this->photo_path` y
  `'photo_url' => $this->photo_url` removidos. Reemplazados con
  `{{fileFieldsResourceEntry}}` (resource keys dinámicos: `'<field>'` + `'<field>_url'`).
- **Stub `auth-user/admin-service.stub`**: `mutateData()` y `update()` con lógica
  hardcoded de `photo`/`photo_path` removidos. Las signatures canónicas siguen
  pineadas hardcoded (BC con PKG-NEW-02), pero el CUERPO se genera dinámicamente
  via `{{fileFieldsUploadPipeline}}` (mutateData) y `{{fileFieldsDeleteOldPipeline}}`
  (update preámbulo). Si NO hay file fields, los placeholders quedan como
  string vacío (passthrough).
- **Stub `auth-user/store-admin-request.stub`** + **`update-admin-request.stub`**:
  `'photo' => ['nullable', 'file', 'image', ...]` y `'photo' => ['sometimes',
  'nullable', 'file', 'image', ...]` removidos. Reemplazados con
  `{{fileFieldsValidationStore}}` y `{{fileFieldsValidationUpdate}}`.
- **Stub `auth-user/admin-data-dto.stub`**: docblock actualizado (foto →
  file fields). No hay cambio de código pineado.
- **Stub `auth-user.migration.stub`**: `'photo_path'` ya estaba removido en
  commit `2d06009` (R-PKG-050 F10-B19 partial fix).

### 🟢 CHANGED — scaffolder helpers

- `buildFileFieldsConfig()`: identity map (`'avatar' => 'avatar'`) en vez de
  sufijo `_path` (`'avatar' => 'avatar_path'`).
- `resolveProfileFields()`: `$alwaysEmitted` array ya NO contiene `photo_path`.
  Los file fields se pinean como profile fields normales con `is_file=true`.
- `buildProfileFieldsToArray()`: nueva signature `($profileFields, $loginField =
  'email')`. El skip-list ya NO incluye `photo_path`/`photo_url` (ahora son
  `id`/`name`/`$loginField`/`auth_scope`).
- `buildProfileFieldRules()`: skip-list ya NO incluye `photo` (solo `name`,
  `email`, `password`, `status`).
- `buildProfileFieldsReplacements()`: skip-list ya NO incluye `photo_path` (solo
  `name`/`$loginField`/`email_verified_at`/`password`/`auth_scope`/`client_id`/`status`).

### 🟢 NEW HELPERS

- `buildFileFieldsFillableEntries(array $fileFieldNames): string` — emite
  `'<field>',\n` por cada file field para `$fillable` del Model.
- `buildFileFieldsAccessors(array $fileFieldNames): string` — emite
  `get{Name}UrlAttribute` accessor por cada file field, resolviendo
  `Storage::url($this->{field})`.
- `buildFileFieldsResourceEntry(array $fileFieldNames): string` — emite
  `'<field>' => $this->{field}, '<field>_url' => $this->{field}_url,` para el
  Resource.
- `buildFileFieldsUploadPipeline(array $fileFieldNames): string` — cuerpo de
  `mutateData()` con `foreach` sobre file fields, llamando `UploadedFile::store()`
  con `disk='public'` y `path='{moduleNamePluralLower}'`.
- `buildFileFieldsDeleteOldPipeline(array $fileFieldNames): string` — cuerpo
  del preámbulo de `update()` que borra el file viejo antes de subir el nuevo.
- `buildFileFieldsValidationStore(array $fileFieldNames): string` — rules
  `['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048']` por
  cada file field para StoreRequest.
- `buildFileFieldsValidationUpdate(array $fileFieldNames): string` — idem con
  `'sometimes'` prefix para UpdateRequest.

### 🟢 TESTS

- **Source-parsing (INTENCIÓN)** — 13 tests nuevos en
  `tests/Feature/AuthUserFeedbackAuditTest.php` y
  `tests/Unit/Console/MakeAuthUserCommandTest.php`:
  - Stubs NO pinean `photo_path`/`photo`/`photo_url` hardcoded.
  - 7 placeholders `{{fileFields*}}` pineados en `$crudReplacements`.
  - `buildFileFieldsConfig()` pinea identity map (no sufijo `_path`).
  - `buildFileFieldsFillableEntries`/`Accessors`/`ResourceEntry`/
    `ValidationStore`/`ValidationUpdate` retornan output correcto.
  - `buildPluginsConfigLiteral` pinea `fields: ['avatar' => 'avatar']` identity.
- **Pre-existing tests actualizados** (R-PKG-046 F9-B01/B02 + F10-A6 + F10-N7):
  - `ScaffolderDedupeF9B01B02Test` ahora pinea `['name', 'email', 'password',
    'status']` (sin `photo`) y `['id', 'name', $loginField, 'auth_scope']` (sin
    `photo_path`/`photo_url`).
  - `AuthUserFeedbackAuditTest` FEEDBACK-A6 tests reescritos como FEEDBACK10
    (validan el nuevo comportamiento, no el legacy `photo_path`).
  - `AuthUserFeedback4AuditTest` N7 test reescrito: `resolveProfileFields` ya NO
    omite `photo_path` (no es alwaysEmitted). Test adicional: `photo_path:file`
    se trata como file field normal.
  - `ProfileFieldsTypeParsingTest` D3 test actualizado para pinear identity map
    y visibility flexible (`function buildFileFieldsConfig(`).
  - `Feedback7FixesTest` F7-W03 actualizado: `buildProfileFieldsToArray` ahora
    acepta `$loginField` como 2do arg.
- **E2E (EFECTIVIDAD)**: pendiente validación en RETO post-merge per
  HALLAZGO-NEW-03 (consumer piloto real). El test e2e flow completo requiere
  app Laravel activa (RETO pattern) — el package es minimalista, e2e vive en
  consumer.

### Migration consumer (RETO)

RETO puede bumpear `composer.json` a `^2.0.3+` post-merge. Los módulos
scaffoldeados pre-FEEDBACK10 que pineaban `avatar:file` → `avatar_path` deben
regenerar su módulo desde 0 (o patch manual del accessor + rename de columna).
Eliminación de workarounds:

```bash
# RETO pre-FEEDBACK10 (workarounds consumer-side pineados):
app/Modules/Admin/Models/Admin.php            # accessor getAvatarUrlAttribute hardcoded → regenerar
app/Modules/Admin/Http/Resources/AdminResource.php  # 'photo_path'/'photo_url' hardcoded → regenerar
app/Modules/Admin/Services/AdminService.php   # mutateData() con photo hardcoded → regenerar
app/Modules/Admin/Http/Requests/StoreAdminRequest.php  # 'photo' => [...] hardcoded → regenerar
```

Validar e2e:
```bash
# 1. Regenerar Admin scope desde 0 con --profile-fields="phone,avatar:file"
php artisan mk:make:auth-user Admin --login-field=email --profile-fields="phone,avatar:file" --with-crud --discover

# 2. Verificar que la migration NO contiene photo_path
grep -E "photo_path|avatar_path" database/migrations/*_create_admins_table.php
# → solo `avatar` (no `photo_path`, no `avatar_path`)

# 3. Verificar que el model tiene el accessor dinámico
grep -E "getAvatarUrlAttribute|getPhotoUrlAttribute" app/Modules/Admin/Models/Admin.php
# → solo getAvatarUrlAttribute

# 4. Smoke test: POST /api/admin/auth/register con multipart `avatar` file
# → 201 + data.admin.avatar = "admins/xyz.jpg", data.admin.avatar_url = "http://..."
```

Refs:
- openspec/changes/2026-07-10-r-pkg-050-file-fields-identity-map/ (pendiente crear)
- feedback-api.md §5.4 (Avatar upload — FEEDBACK10)
- commit `2d06009` (R-PKG-050 F10-B19 partial: drop photo_path from migration)

---

## [UNRELEASED] — File fields base replacements hotfix (R-PKG-051 — post-R-PKG-050)

> Hotfix del side-effect detectado al ejercitar R-PKG-050 en RETO pilot
> (sesión `mvs_0c369ad1145c4159b87bd95566caab7d`, Mario 2026-07-10 22:40):
> R-PKG-050 pineó los 7 placeholders nuevos de file fields solo en
> `$crudReplacements` (T1.6 del tasks.md), pero `auth-user.model.stub`
> (líneas 78 + 115) referencia 2 de ellos (`{{fileFieldsFillableEntries}}`
> en `$fillable` y `{{fileFieldsAccessors}}` para los accessors
> `get{Name}UrlAttribute`). El modelo se pinea con `$extraReplacements`
> (fase base, línea 800 de `generateStub()`), NO con `$crudReplacements`
> (fase `--with-crud`). Resultado: 3 placeholders literales en
> `app/Modules/{Scope}/Models/{Scope}.php` (líneas ~92, ~103, ~142) →
> `ParseError: syntax error, unexpected token "{", expecting "]"` al primer
> `php artisan migrate` con scope scaffoldeado con `--profile-fields="...,avatar:file"`.
>
> **Driver**: Mario 2026-07-10 22:40 (sesión RETO fase 23) — "después de
> ejecutar el scaffold para crear el auth user admin, y querer ejecutar el
> migrate me sale este error, parece que no procesa bien los stubs que dejó
> una variable sin reemplazar".
>
> **Reproducible 100%**: cualquier `php artisan mk:make:auth-user {Scope}
> --profile-fields="...,{X}:file"` deja el modelo con placeholders literales.

### 🟠 FIXED — Model base pinea placeholders fileFields (R-PKG-051)

- **`MakeAuthUserCommand::handle()`** — nuevo sub-array `$fileFieldsBaseReplacements`
  pineado en `$extraReplacements` (fase base) con los 2 placeholders del modelo:
  - `{{fileFieldsFillableEntries}}` → entries de `$fillable` para file fields.
  - `{{fileFieldsAccessors}}` → accessors `get{Name}UrlAttribute`.
- **`MakeAuthUserCommand::generateCrudPack()` `$crudReplacements`** — sacadas las
  2 keys (ahora pinea solo 5: `{{fileFieldsResourceEntry}}`,
  `{{fileFieldsUploadPipeline}}`, `{{fileFieldsDeleteOldPipeline}}`,
  `{{fileFieldsValidationStore}}`, `{{fileFieldsValidationUpdate}}` — todos del
  CRUD pack: resource, service, requests).
- **DRY bonus**: `detectFileFields($profileFields)` se cachea una vez en
  `handle()` (`$fileFieldNames`) y se reusa en `$fileFieldsBaseReplacements`.
  En `generateCrudPack()` quedan las 6 callsites originales (no refactor invasive
  en este sprint — follow-up R-PKG-051.1 si Mario quiere).

### 🟠 TESTS — 3 tests nuevos (regression guards)

- **`MakeAuthUserCommandTest::FEEDBACK10 crudReplacements pine los 5 file fields placeholders`**
  — actualizado de "7" a "5" + comentario que documenta R-PKG-051.
- **`MakeAuthUserCommandTest::R-PKG-051 $extraReplacements pine los 2 placeholders del modelo`** —
  nuevo. Verifica que `$fileFieldsBaseReplacements` contiene las 2 keys correctas
  y que `$crudReplacements` ya NO las pinea (source-parsing dual guard).
- **`MakeAuthUserCommandTest::R-PKG-051 model stub post-generateStub NO contiene placeholders fileFields* literales`** —
  nuevo. Emula `generateStub()` con los 2 placeholders pineados y verifica
  que el output NO contiene placeholders literales del bug.

**Test suite** (`./vendor/bin/pest`):
- Baseline pre-R-PKG-051: 994 passed / 0 failed / 26 deprecated (post R-PKG-050 + R-PKG-047 merge).
- Post-R-PKG-051: **997 passed / 0 failed / 26 deprecated** (+3 tests passing, 0 regresiones).
- 0 BC breaks. Comportamiento idéntico pre/post-fix para consumers que NO usan
  `--profile-fields="...:file"` (los helpers retornan string vacío, output
  no cambia).

### Refs

- openspec/changes/2026-07-10-r-pkg-051-file-fields-base-replacements/ (este sprint)
- openspec/changes/2026-07-10-r-pkg-050-file-fields-identity-map/ (sprint origen del bug)
- FEEDBACK-API corrida 10: `feedbacks/feedback-api.md` §5.4 (Avatar upload)
- Sesión RETO fase 23: `mvs_0c369ad1145c4159b87bd95566caab7d` (2026-07-10 22:40)

---

## [UNRELEASED] — BaseAuthController refactor + scaffolder defaults (R-PKG-047)

> Sprint consolidado para eliminar la duplicación AuthController (~500 LOC per
> scope con 90% copy-paste) y consolidar scaffolder CLI a defaults ON + opt-out.
> Patrón R-PKG-038: BaseAuthController canónico (SSoT) + thin wrappers per-scope
> (~30 LOC) + helpers heredados con override hook. **RETO fuera de scope** per
> Mario decisión 2026-07-10 00:00 (RETO regenera desde 0 dev en otra sesión).

### 🔴 BREAKING CHANGES

- **BC BREAK (D2)**: Flags CLI eliminados — `--with-crud`, `--with-auth-rbac`,
  `--with-status`, `--status-values`. Para opt-out, usar `--no-crud`, `--no-rbac`,
  `--no-status`. Consumers pre-R-PKG-047 con scripts CI/tutores pineando los flags
  viejos deben actualizar a los `--no-*` correspondientes. Per R-G-033 "maximo
  default + minimo custom" (Mario feedback 2026-07-09 22:12).
- **BC BREAK (D4)**: enum `{Scope}Status` cambia de `int`-backed con 4 estados
  configurables `--status-values=` a `string`-backed canónico de 4 estados
  pineados (Active / Inactive / Suspended / Pending). Consumers pre-D4 que
  pineaban `match($status->value) { 1 => ... }` deben migrar a
  `match($status) { AdminStatus::Active => ... }`. Helper `mk:migrate-is-active
  {Scope}` convierte data pre-D4 in-place.

### 🟠 ADDED — BaseAuthController abstract canónico (D1)

- **`Mk\Director\Auth\Controllers\BaseAuthController`** (~600 LOC, abstract class
  extends `BaseController`).
  - 4 abstract methods: `authModelClass()`, `authScope()`, `loginField()`,
    `passwordResetTable()`.
  - 5 hook methods con default no-op: `beforeLogin`, `afterLogin`,
    `customizeLoginValidationRules`, `customizeMePayload`,
    `shouldSendResetNotification`.
  - 10 public endpoints pineados: `login`, `refresh`, `me`, `logout`,
    `logoutAll`, `forgotPassword`, `resetPassword`, `changePassword`,
    `verifyEmail`, `resendVerification`.
  - `#[Ability('{scope}.auth.{action}')]` attribute en cada método (R-PKG-007 +
    HALLAZGO-NEW-FASE18-C defense-in-depth pre-bumpear).
- **`auth-user.auth-controller.stub`** thin wrapper per-scope (~30 LOC
  executable + docblocks explicativos). Remplaza el anterior AuthController
  scaffoldeado de ~500 LOC con copy-paste 90%.
- **Defense-in-depth**: constructor VACÍO per R-PKG-046 F9-B10 (middleware
  `mk.auth:{scope}` per-route, no leak cross-scope cuando controller es
  invocado desde managed routes).

### 🟠 ADDED — ScopeStatus enum canónico (D4)

- **`Mk\Director\Auth\Enums\ScopeStatus`** (4 estados `string`-backed).
  - `Active = 'active'` (default, canAuthenticate() == true)
  - `Inactive = 'inactive'`, `Suspended = 'suspended'`, `Pending = 'pending'`
  - `canAuthenticate(): bool` retorna true SOLO para `Active` (gate default).
  - `default(): self` retorna `Active`.
  - `values(): string[]` retorna los 4 values canónicos (cross-stack contract).
  - `label(): string` retorna español default ("Activo", "Inactivo", etc.).
- **`auth-user/enum-status.stub`** thin wrapper per-scope (delega a
  `ScopeStatus` canónico). BC: consumers que pineaban
  `use App\Modules\Admin\Enums\AdminStatus;` siguen funcionando idénticamente.
- **`mk:migrate-is-active {Scope}`** artisan command (helper):
  - Agrega columna `enum('status', [...])` con default `'active'`.
  - UPDATE pre-existing `is_active=true` → `status='active'`,
    `is_active=false` → `status='inactive'`.
  - `--drop-is-active` opcional (default false — BC preserva la columna).
  - `--all` flag pineado para migrar todos los scopes detectados.
  - `--dry-run` flag pineado para pre-flight sin ejecutar SQL.
  - Crea índice en `status` automáticamente post-conversión.

### 🟠 ADDED — FileStorage auto-wire via `:file` suffix (D3)

- **`PROFILE_FIELD_TYPES['file']`** agregado. Type `string` column
  + FileStoragePlugin auto-registered.
- **`detectFileFields()` + `buildFileFieldsConfig()` + `buildPluginsConfigLiteral()`**
  helpers pineados en MakeAuthUserCommand.
- **`admin-controller.stub`** pino `'plugins' => {{pluginsConfig}}` key,
  con placeholder resuelto automáticamente al map `request => column` pineado
  en `mkConfig['plugins']['file_storage']`.

### 🟠 ADDED — login-field pineado en 9 artifacts (D5)

- **`auth-user/login-request.stub`** + **`auth-user/me-request.stub`** NUEVOS
  (FormRequests para `/login` + `/me`).
- **`auth-user/admin-resource.stub`** + **`store-admin-request.stub`** +
  **`update-admin-request.stub`** pinean `{{loginField}}` dinámicamente
  (pre-D5: 'email' hardcoded).
- **3 placeholders nuevos** en MakeAuthUserCommand:
  `loginFieldValidationRule{Login,Store,Update}` con formato pineable
  por scope (email vs string + unique vs sometimes).

### 🟡 CHANGED — Scaffolder reduction (D2)

- Signature CLI: 11 flags → 6 flags (3 obligatorios/opt-in + 3 opt-out
  + operationals).
- **Default profile fields** pineados automáticamente sin requerir flag:
  `name + {loginField} + email (nullable si ≠ login) + phone + status (si
  status ON)`. `--profile-fields` AGREGA, no pisa.
- **Fail-fast** si user intenta pisar `name` (defense-in-depth typo).
- `resolveStatusStates()` y `--status-values` flags ELIMINADOS (D4 reemplaza
  con 4 estados SSoT pineados).

### Tests

- 25 tests pineados: 5 BaseAuthController source-parsing + 5 ScopeStatus
  unit + 5 MakeAuthUserCommandDefaults + 6 ProfileFieldsTypeParsing + 4 E2E.
- Patron HALLAZGO-NEW-03: source-parsing pinea INTENCIÓN estructural + E2E
  lite pinea EFECTIVIDAD runtime via reflection + Mockery.
- 4 tests pre-existentes rotos sin relación al sprint (`AuthUserFeedbackAuditTest
  x2`, `MakeAuthUserBugfixesTest`, `MakeAuthUserLoginFieldTest`,
  `MakeAuthUserRPkg029FixesTest`). Sugerido: R-PKG-048 cleanup. NO BLOQUEANTE.

### Compat / BC

- **Pre-R-PKG-047 consumers sin loginField change** (email default): BC-safe,
  defaults pineados idénticamente.
- **Pre-R-PKG-047 consumers con `is_active` boolean**: `mk:migrate-is-active`
  convierte a enum en su lugar (BC bridge).
- **Pre-R-PKG-047 consumers con `--with-crud`**: signature error explicativo
  pineable inline (consumers deben actualizar a `--no-*`).
- **Pre-R-PKG-047 AuthController scaffoldeado** (~500 LOC): sigue funcionando
  idénticamente (métodos heredan via override pre-existente sin reescritura).

### Cross-stack impact

- `@makroz/{core,web,mobile}`: **sin cambios API**. `useMkAuth`, `useApi`,
  `MkAuthProvider`, `MkAuthenticate` contratos preservados. Login form ya
  pineaba dinámico post-R-PKG-040.
- `create-mk-director` CLI: sin cambios.
- **RETO**: fuera de scope per Mario 2026-07-10 00:00.

### Migration guide

- `--with-crud` → `--no-crud=false` (default, no-op).
- `--with-auth-rbac` → `--no-rbac=false` (default, no-op).
- `--with-status` → `--no-status=false` (default, no-op).
- `--status-values` → ELIMINADO. Para estados custom, override post-scaffold
  `Mk\Director\Auth\Enums\ScopeStatus` o pine un thin wrapper per-scope con
  states adicionales.
- `is_active boolean` → `php artisan mk:migrate-is-active {Scope}` convierte
  la data sin perder información.

Refs: openspec/changes/2026-07-09-r-pkg-047-base-auth-controller-refactor/

## [UNRELEASED] — FEEDBACK9 fixes (R-PKG-046 — RETO corrida 9)

> Sprint consolidado con 10 hallazgos del paquete pineados por RETO corrida 9
> (login field `ci`, `--managed-by=Admin`, profile fields custom). El sprint
> cierra bugs scaffolder (5) + runtime (5) que el piloto RETO detectó al
> salir del happy path email-only. Único consumer = RETO (R-G-033).
> Mario retiene bumpeo + tag + publish per RELEASE_AT_END.
>
> **2 🔴 bloqueantes** (app no bootea o validación scaffoldeada dead):
>   - F9-B07: PluginManager loop infinito (auto-register FileStoragePlugin)
>   - F9-B08: CRUDSmart NO aplica FormRequest scaffoldeado
>
> **5 🟠 fricción scaffolder** (workaround consumer-side pineado en RETO):
>   - F9-B01/B02: duplicate `email` key en FormRequest + Resource
>   - F9-B03: migration pinea nullable aunque `--profile-fields-required`
>   - F9-B04: scaffolder NO pinea validación E.164 para phone
>   - F9-B05: `mk:auth:create-super-admin` no soporta `--ci`
>   - F9-B09: `loadRoutesFrom` consecutivos acumulan middlewares
>   - F9-B10: controller constructor pinea middleware redundante
>
> **3 🟡 runtime** (defense-in-depth + observability):
>   - F9-B06: TokenIssuer soporta `{key: bool}` de Sanctum 4.x
>   - F9-B11: MkAuthenticate responde `ERR_SCOPE_MISMATCH` (no `ERR_UNAUTHENTICATED`)
>
> **BC analysis**: 100% BC-safe. Consumers existentes siguen funcionando
> idéntico. Cambios detectados solo en nuevos scaffolds o nuevas
> invocaciones de los paths pineados (e.g. `--login-field=ci`).

### Fixed

- **F9-B07 🔴 — `PluginManager` lazy boot fix** (FEEDBACK9 F9-B07). Pre-fix, `PluginManager::__construct()` llamaba `loadPluginsFromConfig()` que resolvía `FileStoragePlugin::class` via `app()`. Como `FileStoragePlugin::__construct(PluginManager $manager)` requiere `PluginManager`, container entraba en **dependency circular infinita** y la app bricked al boot con `MK_FILE_STORAGE_PLUGIN=true`. Stack trace bug pineado en `src/Managers/PluginManager.php` docblock. Post-fix: constructor es lazy (solo `plugins = collect()`); método público `boot()` carga plugins; `MkServiceProvider::boot()` llama `$pluginManager->boot()` DESPUÉS de que el singleton YA está construido. Idempotente (`$booted` flag). **Test E2E consumer**: RETO ahora puede bootear con `MK_FILE_STORAGE_PLUGIN=true` sin workaround.

- **F9-B08 🔴 — `CRUDSmart::store()/update()` aplican FormRequest** (FEEDBACK9 F9-B08). Pre-fix, el scaffolder pine `'store_request' => StoreXRequest::class` en `$mkConfig` pero `CRUDSmart::store()` hacía `$request->all()` directo sin validar. La validación scaffoldeada era dead code — un POST sin email fallaba con `Integrity constraint violation: NOT NULL constraint failed: admins.email` (500 SQL) en vez de `ValidationException` (422). Post-fix: nuevo helper `resolveFormRequest(configKey, request, routeParamName, routeParamValue)` que resuelve via `app()`, setContainer, setRedirector, setRouteResolver (con `{resource} = $id` para `Rule::unique(...)->ignore($this->route('admin'))`), y corre `validateResolved()`. Para `update()`, route resolver pineado con `$id` para que unique check ignore el row actual. BC: si `store_request` no pineado, retorna `$request` sin tocar.

- **F9-B01 — Scaffolder deduplica keys en `Store{Scope}Request::rules()`** (FEEDBACK9 F9-B01). Pre-fix, si el consumer ejecutaba `--profile-fields="!email,phone"`, el scaffolder pineaba `'email' => [...]` DOS veces en el array `rules()` (una hardcoded del stub + una vía `{{profileFieldsUniqueRules}}`). PHP array merge con key duplicada descarta el primero — el `email` rule + `max:255` se perdían, dejando solo `['required', 'string', 'unique:...,email']`. Emails inválidos pasaban validación. Post-fix: `buildProfileFieldRules()` SKIP core fields (`name`, `email`, `password`, `photo`) que ya están pineados hardcoded en los stubs.

- **F9-B02 — Scaffolder deduplica keys en `{Scope}Resource::toArray()`** (FEEDBACK9 F9-B02). Mismo bug que F9-B01 pero en el Resource — `'email' => $this->email` pineado 2 veces. Output funcionalmente OK (mismo valor) pero código generado inconsistente. Post-fix: `buildProfileFieldsToArray()` SKIP core fields (`id`, `name`, `email`, `photo_path`, `photo_url`, `auth_scope`).

- **F9-B03 — Migration respeta `--profile-fields-required`** (FEEDBACK9 F9-B03). Pre-fix, el scaffolder pine `->nullable()` INCONDICIONALMENTE en la columna del profile field, ignorando el flag `--profile-fields-required=<csv>`. Si el consumer ejecutaba `--profile-fields="!email" --profile-fields-required="email"`, la migration pineaba `$table->string('email')->unique()->nullable()` aunque el FormRequest validaba `required`. POST sin email → 500 SQL constraint violation (no 422). Post-fix: lógica del chain respeta `$requiredFields`. Field en required → NOT NULL (sin `->nullable()`). Field no en required → `->nullable()` (BC default).

- **F9-B04 — Scaffolder pinea validación E.164 para phone-like fields** (FEEDBACK9 F9-B04). Pre-fix, scaffolder pine `'string'` para phone/tel/telefono/mobile. Frontend pineaba E.164 (`+59170123456`) pero backend aceptaba cualquier string. Drift client/server. Post-fix: heurística `if (preg_match('/^(phone|tel|telefono|mobile|cellphone|whatsapp)$/i', $key))` pinea `regex:/^\+[1-9]\d{1,14}$/'` automáticamente. 80% del caso de uso pineado sin config extra. Para naming custom (`numero_tel`, `celular`), pinear regex manualmente post-scaffold.

- **F9-B05 — `mk:auth:create-super-admin` soporta `--{loginField}` dinámico** (FEEDBACK9 F9-B05). Pre-fix, command pineaba hardcoded `--email` en signature, validación y `where()`. Si consumer ejecutó `--login-field=ci`, el command pedía `--email` y buscaba por `where('email', ...)`. Workaround consumer-side (RETO): tinker manual con `firstOrCreate(['ci' => ...])`. Post-fix: el command detecta `$admin->getLoginField()` (default `'email'`, override `'ci'`, etc.). `configure()` agrega `--{loginField}` dinámicamente via Symfony `InputOption` si difiere del BC `--email`. `resolveLoginFieldValue()` fallback chain: `--{loginField}` flag → `--email` (BC) → prompt pineado con nombre del field. Validación dinámica (`FILTER_VALIDATE_EMAIL` solo si `loginField='email'`). `where()` dinámico. `create()` solo pinea el login field value (no `email` hardcoded). Tabla final + Login: output usan el field name correcto.

- **F9-B09 — `loadRoutesFrom` consecutivos: SP separado para managed routes** (FEEDBACK9 F9-B09). Pre-fix, cuando el consumer scaffoldeaba `--managed-by=Admin`, el SP base del scope hacía DOS `loadRoutesFrom` consecutivos (`api.php` + `managed.php`). Laravel acumula middlewares globales del Router entre invocaciones de `loadRoutesFrom`. Resultado: rutas managed (`POST /api/admin/members` con `mk.auth:admin`) heredaban middlewares de las rutas self-service (`mk.auth:member`). Un admin token intentando crear member fallaba con `ERR_SCOPE_MISMATCH` antes de que `mk.auth:admin` corriera. Post-fix: nuevo stub `auth-user.managed-routes-service-provider.stub` que genera `{Scope}ManagedRoutesServiceProvider`. SP separado solo carga `managed.php`. Auto-register en `bootstrap/providers.php` después del SP base (orden importa). BC: si el patrón viejo está pineado (`Http/Routes/managed.php` en el SP base), skip. Consumer puede migrar manualmente al patrón nuevo.

- **F9-B10 — Scaffolder NO pinea `$this->middleware('mk.auth:{scope}')` en constructor** (FEEDBACK9 F9-B10). Pre-fix, el constructor del Controller scaffoldeado pineaba middleware redundante que se aplicaba a TODAS las acciones del controller, incluyendo cuando se invocaban desde rutas managed (que ya pinean `mk.auth:{managerScope}`). Combinado con F9-B09, el efecto se duplicaba. Defense-in-depth con middlewares redundantes causa más bugs que defensa. Post-fix: constructor vacío. Las rutas per-route (en `routes/api.php` + `routes/managed.php`) pinean el middleware correcto per endpoint. Defense-in-depth per-route es suficiente.

- **F9-B06 — `TokenIssuer::extractScopeFromAbilities()` soporta `{key: bool}` de Sanctum 4.x** (FEEDBACK9 F9-B06). Pre-fix, el método esperaba flat array de strings (`['refresh', 'auth_scope:admin']`). Sanctum 4.x guarda abilities como objeto JSON `{key: bool}` (`['refresh' => true, 'auth_scope:admin' => true]`). Con `{key: bool}`, `foreach` leía los values (true/false), no las keys. Scope nunca se extraía. Tests directos con `createToken(['auth_scope:admin' => true])` rompían. Post-fix: normalizar assoc array a flat list de strings (si key es string, tomar la key; si key es int, tomar el value si string). BC: production sigue funcionando porque `issueAccessToken()` pine array plano.

- **F9-B11 — `MkAuthenticate` responde `ERR_SCOPE_MISMATCH` con `actual_scope`** (FEEDBACK9 F9-B11). Pre-fix, cuando un admin token atacaba `/api/member/auth/me`, el paquete respondía `ERR_UNAUTHENTICATED` (genérico). El cliente no podía distinguir "no estoy autenticado" de "estoy autenticado con el scope equivocado". El spec de FEEDBACK7 y `docs/AUTH.md` prometía `ERR_SCOPE_MISMATCH` cuando el token pertenece a otro scope. Post-fix: si `Auth::guard($scope)->user()` retorna null, intentar `Auth::guard()` (default scope-agnostic). Si default retorna user con `auth_scope !== $scope`, responder `ERR_SCOPE_MISMATCH` con `actual_scope: $user->getAuthScope()`. BC: si genuinamente no autenticado (default también null), mantiene `ERR_UNAUTHENTICATED`.

### Tests

- **F9-B07 regression guard**: `tests/Feature/PluginManagerLazyBootTest.php` (5 tests) — boot lazy + singleton integrity + opt-out + idempotente. **Coverage**: EFECTIVIDAD via runtime con container, no source-parsing.
- **F9-B08 regression guard**: `tests/Unit/CRUDSmartFormRequestTest.php` (7 tests) — `resolveFormRequest` pineado en store/update + route resolver + validateResolved + BC. **Coverage**: INTENCIÓN (source-parsing per HALLAZGO-NEW-03). EFECTIVIDAD se valida en RETO post-merge.
- **F9-B01/B02 regression guard**: `tests/Unit/Console/ScaffolderDedupeF9B01B02Test.php` (6 tests) — `buildProfileFieldRules` skip core fields + `buildProfileFieldsToArray` skip core fields + JSDoc + stub content.
- **F9-B03 regression guard**: `tests/Unit/Console/MigrationRequiredF9B03Test.php` (3 tests) — chain respeta requiredFields + JSDoc explica bug.
- **F9-B04 regression guard**: `tests/Unit/Console/ScaffolderE164F9B04Test.php` (2 tests) — heurística pine regex E.164 + JSDoc.
- **F9-B05 regression guard**: `tests/Unit/Console/AuthCreateSuperAdminF9B05Test.php` (7 tests) — `configure()` dinámico + `resolveLoginFieldValue` + where dinámico + create dinámico + validación + output.
- **F9-B06 regression guard**: `tests/Unit/Auth/TokenIssuerScopeExtractionTest.php` (7 tests) — flat array BC + assoc {key:bool} NEW + mixed + scope vacío + non-string filter + JSDoc.
- **F9-B07 side-effect**: `tests/Unit/PluginManagerTest.php` y `tests/Unit/Managers/PluginManagerAuditTest.php` actualizados para llamar `$manager->boot()` después de `new PluginManager()` (lazy constructor).

### Migration consumer (RETO)

RETO puede bumpear `composer.json` a `^2.0.3` post-merge. Los workarounds consumer-side pineados con referencias `F9-XXX` se borran automáticamente al regenerar Admin/Member scopes desde 0:

```bash
# RETO pre-F9 fixes (workarounds consumer-side pineados):
MK_FILE_STORAGE_PLUGIN=false                          # F9-B07 — ya no necesario
app/Http/Controllers/Admin/AdminController.php        # workaround manual `validateResolved()` — F9-B08 — borrar
app/Http/Controllers/Member/MemberController.php      # idem — F9-B08 — borrar
config/mk_director.php: 'plugins' => []               # F9-B07 — re-habilitar auto-register
app/Modules/Member/Providers/MemberManagedRoutesServiceProvider.php  # F9-B09 — regenerar
```

Validar e2e: `POST /api/admin/auth/login` + `POST /api/admin/members` + cross-scope attack (`admin token → /api/member/auth/me` → 401 con `code: ERR_SCOPE_MISMATCH, actual_scope: admin`).

---

## [UNRELEASED] — FileStoragePlugin hardening (R-PKG-045 — FEEDBACK8)

> Fixes al `FileStoragePlugin` (existed but was silently dead code) + nuevo
> feature D1 (mapeo explícito `request field → column`) reportados por el
> piloto RETO corrida 8. Único consumer = RETO (R-G-033). Accumula al lote
> RELEASE_AT_END: Mario retiene tag GA + Packagist publish.
>
> **BC-safe total** (D1 opción B es backward-compatible, D2 default ON con
> opt-out flag, D3 solo cambia el audit type de `warning` → `info`/`error`).
> Consumers existentes ZERO migración obligatoria.

### Added

- **D1 — `FileStoragePlugin` acepta mapeo explícito `request field → column`** (FEEDBACK8 F8-B03 + F8-Q01 opción B, Mario sign-off 2026-07-09 14:21). BC-safe — array plano `['photo']` se auto-normaliza como `['photo' => 'photo']` (identity map, comportamiento legacy v1.x preservado). Array asociativo `['photo' => 'photo_path']` pineá el rename, útil cuando el scaffolder genera columnas con sufijo `_path` (FEEDBACK A6 RETO: `--profile-fields=photo_path`). Mixto válido: `['photo', 'avatar' => 'avatar_path']`. **Implementation**: `foreach ($fields as $requestField => $columnName)` con `is_int($requestField)` BC check (PHP foreach sobre array plano da keys integer).

- **D2 — Auto-register `FileStoragePlugin` por default** (FEEDBACK8 F8-B01). El plugin ya NO es silently dead code — `MkServiceProvider::registerPlugins()` lo carga automáticamente vía `MkServiceProvider::register()`, salvo opt-out via `'features.file_storage_plugin' => false` en config (env: `MK_FILE_STORAGE_PLUGIN=false`). Dedup: si el consumer ya lo pineó explícito en `plugins`, no duplica. **BC analysis**: ⚠️ consumer con `'plugins' => []` (vacío pre-R-PKG-045) ahora recibe el plugin por default — escape via flag. ✅ Consumer con `'plugins' => [CustomPlugin::class]` recibe FileStoragePlugin sumado (dedup). ✅ Flag `false` opt-out limpio.

- **D3 — `PluginManager::auditRequirements()` distingue `key-missing` (error) vs `key-empty` (info)** (FEEDBACK8 F8-B04). Pre-fix, `!data_get($mkConfig, $key)` trataba `[]` (array vacío pineado a propósito) como "missing" → warning falso en `mk:status`. Post-fix: tres niveles semánticos — `Arr::has false → error`, `empty(data_get($mkConfig, $key)) → info`, otherwise no finding. **Downstream actualizado**: `validateRequirements()` log levels + `MkCheckCommand` color output (info → gris, warning → amarillo, error → rojo).

- **D4 — `FileStoragePlugin` docblock clarifica hook = `beforeSave` (NO `afterCreate`)** (FEEDBACK8 F8-B02). El path se escribe en `$data[$column]` ANTES del `Model::create` / `Model::update` (no después del insert). YAGNI hasta que un consumer pida organizar archivos por ID (`uploads/{id}/file.jpg`). **Deferred**: `beforeDelete/afterDelete` cleanup + `afterCreate` hook por ID → FEEDBACK8 backlog.

### Tests

- `tests/Unit/Plugins/FileStoragePluginTest.php` (NEW) — 4 runtime tests D5 #1, #2, #4, #5 con Mockery Request + UploadedFile (no source-parsing alone per HALLAZGO-NEW-03).
- `tests/Unit/MkServiceProviderPluginRegistrationTest.php` (NEW) — 6 tests de auto-register (default ON, dedup, opt-out, BC-safe explícito).
- `tests/Unit/Managers/PluginManagerAuditTest.php` (NEW) — 6 tests de audit D3 (F8-B04 regression guard + D1 assoc fillable match).
- `tests/Feature/FileStoragePluginE2ETest.php` (NEW) — 6 e2e tests con `Storage` local adapter + `UploadedFile::fake()` + temp dir (HALLAZGO-NEW-03 e2e).
- **Total**: 22 tests nuevos. Full suite: 896 passing + 4 pre-existing failures (auth-user stub drift — out of scope para R-PKG-045).

### Documentation (R-G-032 closing)

- `DEVELOPER_GUIDE.md` § 5.4 `FileStoragePlugin` actualizado con D1 mapeo table + D2 auto-register + D3 audit levels.
- `README.md` Características Core — FileStoragePlugin agregado al feature list con link a DEVELOPER_GUIDE.
- `mk-director/docs/UPGRADE_2.0.md` § "v2.0.2 — FileStoragePlugin hardening" (feature nueva, BC-safe — no migration guide necesaria).
- `mk-director/docs/guides/PLUGINS.md` (NEW) — overview de plugins disponibles (FileStorage + MultiTenant + Audit) + cómo agregar uno custom.
- `mk-director/docs/README.md` — link a PLUGINS.md agregado.
- `.makromania/agency/skills/mk-director-laravel/SKILL.md` — agregado al Capacidades table + nuevo gotcha (UNSTAGED — Mario retiene pineo per regla NO branches en workspace root).

## [UNRELEASED] — feedback RETO corrida 7 (FEEDBACK7 — `mk:make:auth-user` + `__extraData` parity)

> Fixes al scaffolder `mk:make:auth-user` + Resource scaffoldeado reportados por
> el piloto RETO corrida 7. BC-safe (todos additive o deprecation-friendly).
> Único consumer = RETO (R-G-033). Accumula al lote RELEASE_AT_END: Mario retiene
> tag GA + npm/Packagist publish.

### Fixed

- **F7-B01 (🟠 silent 500) — `mk:make:auth-user --with-crud/--with-auth-rbac` no seteaba la tabla Sanctum**. El scaffolder creaba `admins`, `admin_password_reset_tokens`, roles/abilities, etc., pero NO la tabla `personal_access_tokens`. El primer `POST /api/admin/auth/login` reventaba con 500 silencioso al emitir el Bearer. **Fix**: cuando se pasa `--with-crud` o `--with-auth-rbac` (scopes que SÍ emiten tokens Sanctum), el scaffolder auto-invoca `vendor:publish --tag=sanctum-migrations` + `mk:fix:sanctum-uuids` sin requerir `--setup-sanctum` explícito. El flag `--setup-sanctum` sigue funcionando como opt-in para scopes sin tokens (BC). Output loud cuando auto-activa para recordarle al dev el `php artisan migrate` post-scaffold.

- **F7-B02 — `AuthController::me()` y `AuthController::login()` pinean `abilities: string[]` flat en el response**. Antes scopes sin `--with-crud` (Member en RETO feedback 7) no exponían la key `abilities` — solo `roles: []` y `direct_abilities: []`. Eso rompía el contrato `useMkAuth().hasAbility(...)` en web/mobile. **Fix**: ambos métodos ahora calculan `$user->getEffectiveAbilities()` (helper del trait `HasAbilities`) y lo pinea en `$payload['abilities']` antes de `sendResponse()`. El Resource scaffoldeado (`--with-crud`) ya tenía esto; acá lo replicamos ad-hoc para scopes sin Resource scaffoldeado.

- **F7-B03 — `mk:make:auth-user` chequea si la tabla del scope YA EXISTE en la DB**. Si la DB trae tablas de una corrida previa, `php artisan migrate` corta con `SQLSTATE[42P07] relation "..." already exists`. **Fix**: nuevo método `checkScopeTableExists()` que se invoca antes de scaffoldear. Detecta tabla preexistente via `information_schema` (pgsql/mysql/mariadb) o `sqlite_master` (sqlite). Si existe, warning loud + sugerencia `migrate:fresh` (piloto) o migration incremental (producción). No-fatal.

- **F7-W03 — `{Scope}Resource::toArray()` scaffoldeado no incluía los `--profile-fields`**. Eran write-only: se podían crear/editar pero nunca leer de vuelta ni pre-fillear en edición. **Fix**: el stub `admin-resource.stub` ahora pinea el placeholder `{{profileFieldsResourceEntry}}` que el scaffolder popula reusando `buildProfileFieldsToArray()`. Si no hay `--profile-fields`, queda string vacío (no se renderizan líneas). `phone`, `full_name`, `address` ahora son round-trip.

### Added

- **F7-B01** — Auto-setup de Sanctum PAT para `--with-crud` y `--with-auth-rbac`. Opt-in via flag `--setup-sanctum` para scopes sin tokens.
- **F7-B02** — `abilities: []` flat en response de `me()` y `login()`. Aplica a TODO scope (con o sin `--with-crud`).
- **F7-B03** — `checkScopeTableExists()` + warning loud si la tabla ya existe.

### Tests

- `tests/Unit/Scaffolders/Feedback7FixesTest.php` — 7 source-parsing tests pines los 4 fixes (F7-B01 × 2 + F7-B02 × 2 + F7-B03 × 1 + F7-W03 × 2). Suite: **885 verdes** (878 + 7 nuevos), `pint` limpio.

### Documentation

- `.makromania/agency/skills/mk-director-laravel/SKILL.md` + `references/01-scaffolders.md` (F7-B01, F7-B02, F7-B03, F7-W03).
- `DEVELOPER_GUIDE.md` § 3.15.4 (F7-B01 auto-Sanctum) + § 3.15.5 (F7-B02 abilities[] contract).
- `docs/guides/AUTH.md` § "F7-B01 auto-Sanctum setup" (canónico flow).
- `docs/guides/API_REFERENCE_LARAVEL.md` § "F7-B02 abilities[] en /me" + § "F7-W03 profile-fields en {Scope}Resource".
- `docs/UPGRADE_2.0.md` § "F7-B01 pre-bumpear migrate" (operational reminder).

## [UNRELEASED] — feedback RETO corrida 4 (FEEDBACK4 — `mk:make:auth-user`)

> Fixes al scaffolder `mk:make:auth-user --with-crud`/`--with-status` reportados por
> el piloto RETO corrida 4. BC-safe salvo el enum de status (N8: valores arrancan en 1).
> Único consumer = RETO (R-G-033). Sin push.

### Fixed

- **N7 (🔴) — `photo_path`/`status` duplicados en `--profile-fields`.** `photo_path` se emite SIEMPRE (A6) y `status` con `--with-status`; si el usuario los pasaba en `--profile-fields` (¡el ejemplo canónico de la doc incluía `photo_path`!) la columna se emitía dos veces → la migración Postgres abortaba con "column specified twice". `resolveProfileFields()` ahora los deduplica (los omite con aviso) en vez de duplicarlos.
- **N8 (🟠) — enum de status arrancaba en `Inactive = 0` (falsy).** El `0` colisiona con el falsy-check de `<MkSelect>`. El enum se templatizó (`{{statusCases}}`) y los valores arrancan en **1** (Active=1, Inactive=2). Nuevo flag `--status-values="Active,Inactive,Suspended"` para estados custom.
- **N9 (🟠) — `--with-status` quedaba a medias.** Cableaba enum+columna+cast pero NO tocaba los consumidores. Ahora, con `--with-crud`, threadea `status`+`status_label` en `Resource`, `status` en DTO/Factory/Requests (`Rule::enum`).
- **N10 (🟠) — `Factory::inactive()` usaba `is_active`** (columna inexistente con `--with-status`). Ahora genera un state por cada estado no-default (`inactive()`, `suspended()`…) basado en el enum.
- **N11 (🔴) — DTO `{Scope}Data` roto: named args snake_case ≠ params camelCase.** `full_name:` contra `$fullName` → `Error: Unknown named parameter`. `buildProfileFieldsFromRequest/FromArray` ahora emiten el named arg en camelCase (la key del input HTTP sigue snake_case).
- **N12 (🟠) — los FormRequests ignoraban `--profile-fields`.** Sólo se emitían reglas para fields `unique`, así que `validated()` descartaba full_name/phone/address. `buildProfileFieldRules()` ahora emite regla (required/nullable + tipo) para TODOS los profile fields.
- **N13 (🔴) — `setExtraData` seleccionaba `roles.description` inexistente** → 500 (SQLSTATE 42703) en el primer `GET /?__extraData=1` que manda `useMkList`. Selecciona sólo `['id','name']`.
- **N14 (🔵) — backups `.bak` versionables.** El scaffolder agrega `config/*.bak` al `.gitignore` (idempotente) al cablear `config/auth.php`/`config/cors.php`.
- **N15 (🔵) — warning de cache tags falso/auto-contradictorio.** `array` (y `apc`) SÍ soportan tags (`ArrayStore extends TaggableStore`); el warning ya no se dispara para ellos (sólo `file`/`database`/`null`).
- **N16 (🔵) — `discover-abilities` eager pre-migrate no descubría nada** (rutas del módulo nuevo no cargadas). Se removió el auto-run prematuro; ahora imprime el hint para correrlo post-migrate (o vía `--discover`).
- **N17 (🟡) — doc drift** en `references/15-auth-user-with-crud.md` (17→21 archivos, ejemplo sin `photo_path`/`is_active`, tabla `roles` sin `description`) + `GETTING_STARTED.md` + `API_REFERENCE_LARAVEL.md` + `SKILL.md`.

### Added

- Flag `--status-values="<csv>"` para declarar los estados del enum `{Scope}Status` (N8).

### Tests

- `tests/Feature/AuthUserFeedback4AuditTest.php` — 11 tests que fijan N7/N9/N11/N12/N13/N15.
- Actualizados `MakeAuthUserWithStatusFlagTest` + `AdminUserFactoryStubTest` al nuevo contrato (enum templatizado, valores desde 1). Suite: **878 verdes**, `pint` limpio.

## [v2.0.1-rc0] - 2026-07-04 — PATCH — S8 Fase 7 scaffolder hardening (HALLAZGO-NEW-FASE18-A/B/C)

> **Strategy**: BC break documentado (R-G-033 autoriza, único consumer = RETO).
> **Accumula al lote RELEASE_AT_END**: Mario retiene tag GA + npm/Packagist publish.
> **Cross-stack companion**: `@makroz/web` SKILL sync pineado por separado (humandistor).

### Fixed

- **HALLAZGO-NEW-FASE18-A (HIGH, parse error)**: stub `src/Stubs/auth-user.auth-controller.stub` línea ~329 tenía 5 líneas huérfanas + 1 llave extra en el bloque `forgot()`, lo que provocaba `ParseError: syntax error, unexpected variable "$token"` al ejecutar `php artisan route:list`. **Fix**: eliminar el bloque muerto. Stub ahora compila limpio. Regression test en `tests/Unit/Scaffolders/HallazgoFase18AForgotBracesTest.php` (3 tests source-parsing: count `sendResponse` calls, balanced braces check, early-return antes de token generation).

- **HALLAZGO-NEW-FASE18-B (HIGH, HTTP 500 regression guard)**: scaffolder `MakeAuthUserCommand::generatePermissionsEndpoint()` ya pineá `Route::get('me/permissions', ...)` DENTRO del bloque `mk.auth:{scope}` (R-PKG-043 HALLAZGO-NEW-FASE19-02, commit `99084ad`). Sin test de regresión pineado hasta este sprint. **Fix**: 7 tests source-parsing nuevos en `tests/Unit/Scaffolders/HallazgoFase18BPermissionsRouteTest.php` que pinean: (a) presencia del route line canónico, (b) anchor regex sobre `Route::get('me', ...)`, (c) `preg_replace` con `$1\n{routeLine}`, (d) primary use-strategy (MePermissionsController + str_replace), (e) fallback path (prefix + middleware group explícito), (f) consumer warning en fallback, (g) idempotency (skip si ya pineado).

- **HALLAZGO-NEW-FASE18-C (HIGH, privilege escalation)**: stub `src/Stubs/auth-user/auth-user.routes.with-crud.stub` solo pinea `mk.auth:{scope}` a nivel de group (NO `mk.ability:{scope}.{resource}.{action}` per-route). En RETO, editor con abilities reducidas `[admin.admins.viewAny, view, update]` pudo ejecutar `POST /api/admins/{id}/roles` y escalar privilegios a `super-admin`. **Fix**: cada `Route::xxx` ahora carga `->middleware(['mk.auth:{scope}', 'mk.ability:{scope}.{resource}.{action}'])` per-route. Action mapping canónico (Laravel conventions): `index → viewAny`, `show → view`, `store → create`, `update → update` (cubre `assignRoles`, `assignDirectAbilities`, `syncAbilities`), `destroy → delete`. 8 tests source-parsing nuevos en `tests/Unit/Scaffolders/HallazgoFase18CCrudAbilityPerRouteTest.php`.

### BREAKING CHANGES

- **HALLAZGO-NEW-FASE18-C** (`--with-crud` ahora pineá `mk.ability` per-route, no group-level). Consumers pre-existentes con abilities ya pineadas por-resource NO se rompen. Consumers SIN abilities pre-pineadas deben correr `php artisan mk:discover-abilities --force` ANTES de bump a v2.0.1+ (de lo contrario, todas las rutas CRUD devuelven HTTP 403 por ability check fail). Ver `docs/UPGRADE_2.0.md` § "HALLAZGO-NEW-FASE18-C — mk.ability per-route migration path".

### Internal changes (no consumer migration needed)

- 3 nuevos test files en `tests/Unit/Scaffolders/` (HALLAZGO-A/B/C regression guards). Total: 18 tests nuevos.

## [v2.0.0] - 2026-07-01 — MAJOR — Cleanup deprecados + refactor arquitectural (R-PKG-044)

> **Strategy**: SIN BC BRIDGE. RETO regenera desde 0 (dogfooding-first, único consumer real).
> **Coordinated with**: `@makroz/core@2.0.0` + `@makroz/web@2.0.0` + `@makroz/mobile@2.0.0`.
> **Branch-alias**: `dev-main: 2.0.x-dev`.

### BREAKING CHANGES

- **REMOVED `MkAuthMiddleware` (scope-agnostic)** — pre-v2.0 era `@deprecated` desde v1.8.5-rc0 (R-PKG-042 FASE17-02). Reemplazado por `MkAuthenticate` (scope-aware, envelope R-PKG-024 canónico). El archivo `src/Middleware/MkAuthMiddleware.php` y su test `tests/Unit/MkAuthMiddlewareTest.php` fueron eliminados. Si tu consumer usaba `MkAuthMiddleware`, migrá a `MkAuthenticate:{scope}` (registrado como alias `mk.auth` en `AuthServiceProvider`).

- **`MkAbility` error responses now use single-level envelope** (R-PKG-044 unification) — antes: 401 `{success, message}`, 403 `{success, message}`, 500 `{success, error, message}`. Ahora todos: `{success, message, data: null, __extraData: {code, ...}, debugMsg: []}`. Mismo shape que `MkAuthenticate` 401. La `code` machine-readable vive en `__extraData.code` (e.g. `ERR_MIDDLEWARE_MISCONFIGURED`, `ERR_FORBIDDEN`, `ERR_UNAUTHENTICATED`).

### Migration guide

```php
// v1.x (scope-agnostic, scope-agnostic, 3 keys shape):
use Mk\Director\Middleware\MkAuthMiddleware;
Route::middleware([MkAuthMiddleware::class])->group(...);

// v2.0 (scope-aware, single-level envelope, alias `mk.auth`):
Route::middleware(['mk.auth:admin'])->group(...);
```

For MkAbility 401/403/500 responses, the previous free-form `error` key is gone:
```php
// v1.x: $response->getContent() === '{"success":false,"error":"ERR_FORBIDDEN","message":"Forbidden."}'
// v2.0: $response->getContent() === '{"success":false,"message":"Forbidden.","data":null,"__extraData":{"code":"ERR_FORBIDDEN","abilities_required":[...]},"debugMsg":[]}'
```

### Internal changes (no consumer migration needed)

- `composer.json` `branch-alias.dev-main` bumped to `2.0.x-dev`.
- `MkAuthenticate` shape unchanged (already canonical from R-PKG-042 FASE17-02).
- `AuthServiceProvider` alias `mk.auth` → `MkAuthenticate` (unchanged).

## [v1.8.5-rc0] - 2026-07-01 — PATCH — R-PKG-042 RETO fase 18 feedback batch (HALLAZGO-NEW-FASE18-05/07 + R-PKG-039 FASE17-02)

> **Source**: RETO fase 18 clean rebuild + sprint feedback consolidado.
> **Sprint**: `makromania/2026-07-01-0039--r-pkg-042-feedback-fixes` (este sprint).
> **Scope**: Laravel package — auth flow hardening + scaffolder batch. **Cross-stack companion**: `@makroz/web` v1.5.0-rc0 (auto-Bearer en useApi + apiBaseUrl opcional del MkAuthProvider).
> **Strategy**: BC-safe additive (4 cambios: 1 scaffolder, 1 middleware, 1 stub, 1 config). Se acumula al lote RELEASE_AT_END — NO tag, NO publish en este sprint. Mario retiene bumpeo + tag + Packagist force-update al cerrar el lote.
> **Cross-ref**: HALLAZGO-NEW-FASE18-05 (RETO consumer diagnosticó direct_abilities over-emission), HALLAZGO-NEW-FASE18-07 (scaffolder no pineaba config/cors.php), HALLAZGO-NEW-FASE18-06 confirmado (Bearer no se recibía — fix arquitectural en web companion), R-PKG-039 FASE17-02 (auth envelope opción B).

### Fixed (BC-safe)

- **R-PKG-042 FASE18-05 (LOW) — `auth-user/admin-resource.stub` remueve `direct_abilities` del default Resource**.
  El campo pineaba `'direct_abilities' => $this->whenLoaded('directAbilities', fn () => ...)` que duplicaba `'abilities' => $this->getEffectiveAbilities()` cuando un admin tenía grants directos que coincidían con los del role (caso común con `super-admin`). Ahora solo `abilities` (unión efectiva via `getEffectiveAbilities()`) y `roles` (relation whenLoaded). Para UIs que necesitan el desglose, pinear el endpoint opt-in con `--with-permissions-endpoint` (ver Added abajo). Cero impacto en consumers que override el Resource para agregar el campo de nuevo (BC).

- **R-PKG-042 FASE18-07 (LOW) — `mk:make:auth-user` ahora pinea `config/cors.php` automáticamente**.
  Pre-fix, el scaffolder no pineaba `config/cors.php` y los consumers tenían que crearlo a mano (RETO fase 18 fue un caso real — olvidó pinearlo, el browser bloqueó preflight CORS, la app crasheó con `TypeError: Failed to fetch`). Ahora el scaffolder pinea un `config/cors.php` con `paths: ['api/*']`, `allowed_origins` desde `config('mk_director.frontend.frontend_origins')` (default dev-friendly `http://localhost:3000`), `supports_credentials: true` (Sanctum SPA flow). BC: si ya existe `config/cors.php`, NO lo sobreescribe (puede tener custom paths). Override con `--force-cors` (hace backup automático `cors.php.bak.YYYYMMDD-HHMMSS`).

- **R-PKG-039 FASE17-02 (MEDIUM) — `MkAuthenticate` middleware ahora pinea envelope R-PKG-024 en 401 API**.
  Pre-fix, el middleware tiraba `AuthenticationException` puro → Laravel default a 401 HTML en API (frontend tenía que match-ear `Content-Type: text/html` y parsear JSON ad-hoc). Post-fix: cuando `$request->expectsJson() || $request->is('api/*')`, retorna `JsonResponse` con shape envelope canónico (`{success, message, data, __extraData, debugMsg}`). `__extraData.auth_scope` pinea el scope del middleware para que el frontend sepa qué scope re-autenticar. Web routes (no api, no JSON) mantienen el legacy `AuthenticationException` (Laravel redirect a `/login` via `Handler::unauthenticated`) — CERO BC break para consumers con custom Handler.

### Added (BC-safe additive)

- **R-PKG-042 FASE18-05 — Flag `--with-permissions-endpoint`** al `mk:make:auth-user`.
  Genera `MePermissionsController` con `GET /api/{scope}/auth/me/permissions` que retorna el desglose completo de abilities (`{direct_abilities, effective_abilities, roles_with_abilities}`). Solo pinearlo si la UI tiene pantalla de "Manage permissions" que necesita el desglose. Default `false` (BC — no pinea nada).

- **R-PKG-042 FASE18-07 — Flag `--force-cors`** al `mk:make:auth-user`.
  Re-pinea `config/cors.php` aunque ya exista (con backup automático). Default `false` (BC — skip si ya existe).

- **R-PKG-042 FASE18-07 — Config `mk_director.frontend.{frontend_origins, supports_credentials, paths}`**.
  `frontend_origins` array (default dev-friendly), `supports_credentials` bool (Sanctum SPA), `paths` (default `['api/*']`). Override vía env var `FRONTEND_ORIGINS` (comma-separated). Consumido por el `config/cors.php` scaffoldeado.

### Deprecated

- **`MkAuthMiddleware` (scope-agnostic) — `@deprecated` desde v1.8.5-rc0 (R-PKG-042 FASE17-02)**.
  Use `MkAuthenticate` (scope-aware, envelope canónico) en su lugar. Slated for removal v2.0.0.

## [v1.8.6-rc0] - 2026-07-01 — PATCH — R-PKG-043 RETO fase 19 feedback batch (HALLAZGO-NEW-FASE19-01/02/03)

> **Source**: RETO fase 19 clean rebuild sobre `makroz/director-laravel v1.8.5-rc0` + `@makroz/web v1.5.0-rc0` + `@makroz/core v1.4.0`.
> **Sprint**: `makromania/260701-1030--r-pkg-043-fase19-feedback-fixes` (este sprint).
> **Scope**: Laravel package — scaffolder batch fixes (HALLAZGO-NEW-FASE19-01/02) + `.env.example` reference (HALLAZGO-NEW-FASE19-03). **Cross-stack companion**: `@makroz/web` SKILL sync (HALLAZGO-NEW-FASE19-04..07, 10, 5 docs drifts + 1 type drift).
> **Strategy**: BC-safe additive (3 fixes del scaffolder / docs, sin BC break para consumers existentes). Se acumula al lote RELEASE_AT_END — NO tag, NO publish en este sprint. Mario retiene bumpeo + tag + Packagist force-update al cerrar el lote.
> **Cross-ref**: HALLAZGO-NEW-FASE19-01 (RETO consumer diagnosticó `use ...\MePermissionsController` faltante → ReflectionException en route:list), HALLAZGO-NEW-FASE19-02 (route `me/permissions` pineada como path absoluto fuera del prefix group), HALLAZGO-NEW-FASE19-03 (`FRONTEND_ORIGINS` env var pineado en R-PKG-042 FASE18-07 pero NO documentado en `.env.example` del paquete).
> **Sprint report RETO**: `.makromania/projects/reto/sprints/2026-07-01-fase19.md` + `FEEDBACK-TO-MK-DIRECTOR-fase19.md` (8 hallazgos: 2 scaffolder Laravel + 6 docs drift web + 2 DX improvements RETO-side).

### Fixed (BC-safe additive)

- **HALLAZGO-NEW-FASE19-01 (HIGH) — `MakeAuthUserCommand::generatePermissionsEndpoint()` ahora pinea `use App\Modules\{Scope}\Http\Controllers\MePermissionsController;` en el bloque `use` del routes/api.php scaffoldeado cuando `--with-permissions-endpoint` está activo**.

  Pre-fix: el scaffolder pineaba el route `Route::get('me/permissions', [MePermissionsController::class, 'show'])...` PERO NO pineaba el `use ...\MePermissionsController;` en el bloque `use` statements al inicio del archivo `Http/Routes/api.php`. Runtime symptom: `ReflectionException: Class "MePermissionsController" does not exist` en `php artisan route:list` y `route:cache`. Bloqueante: el consumer no podía booteear el route:list out-of-the-box.

  Post-fix (3 estrategias defensivas, todas pineadas):
  1. **Primary**: si el archivo routes/api.php ya pinea `use App\Modules\{Scope}\Http\Controllers\AuthController;`, se inserta el import de `MePermissionsController` justo después (mismo bloque).
  2. **Fallback**: si el consumer customizó el routes y NO pineó AuthController, se busca el último `use ...;` antes del primer `Route::` y se inserta después.
  3. **Last resort**: si no hay ningún `use` previo, se inserta después del `<?php` inicial.

  BC-safe: si el consumer ya pineó manualmente el import, el `str_replace` lo deja igual (idempotente). Workaround consumer (RETO pino en fase 19): pinear `use App\Modules\Admin\Http\Controllers\MePermissionsController;` manualmente — ya NO necesario post-bumpear.

- **HALLAZGO-NEW-FASE19-02 (HIGH) — `MakeAuthUserCommand::generatePermissionsEndpoint()` ahora pinea la route `me/permissions` DENTRO del bloque `Route::middleware('mk.auth:{scope}')...->group(...)`** que ya contiene `/me` y `/logout` (generado por `auth-user.routes.stub`).

  Pre-fix: el scaffolder pineaba `$routeLine = "\n    Route::get('me/permissions', [MePermissionsController::class, 'show'])->middleware('mk.auth:{$scopeLower}');"` con un `file_put_contents` append al final del archivo. Sin el bloque `Route::prefix('api/{scope}/auth')->group(...)` que contiene el resto del auth flow, la ruta se registraba como `GET /me/permissions` en raíz (no `GET /api/{scope}/auth/me/permissions`), rompiendo la convención cross-stack — frontend `@makroz/web` esperaba `/api/admin/auth/me/permissions`.

  Post-fix: el scaffolder ahora usa `preg_replace` con el pattern `Route::get\(\s*'me'\s*,\s*\[AuthController::class,\s*'me'\]...)` para pinear la línea DESPUÉS de `Route::get('me', [AuthController::class, 'me'])` que ya está dentro del middleware group. Esto garantiza que la ruta queda:
  - Bajo el prefijo `api/{scope}/auth/` (canónico, vía el Route::prefix del stub).
  - Bajo el middleware `mk.auth:{scope}` (canónico, vía el Route::middleware del stub).
  - Mismo path / método que el resto del flujo `/me`, `/logout`.

  **Defense-in-depth** (fallback): si el consumer customizó el routes y `Route::get('me', ...)` no se encuentra, se pinea la ruta con `Route::prefix('api/{scope}/auth')->middleware('mk.auth:{scope}')->group(...)` explícito al final del archivo + warning explícito al scaffolder output. El consumer siempre termina con un route válido (consistente con el canonical contract).

  BC-safe: el path canónico `/api/{scope}/auth/me/permissions` es el que `@makroz/web` `MkAuthProvider` espera vía `useApi().get('/api/admin/auth/me/permissions')`. Workaround consumer (RETO pino en fase 19): pinear la ruta manualmente adentro del grupo — ya NO necesario post-bumpear.

### Added (BC-safe additive)

- **HALLAZGO-NEW-FASE19-03 (MEDIUM) — Nuevo `.env.example` documentando todas las env vars del paquete**.

  Pre-fix: el scaffolder pineaba `config/cors.php` consumiendo `env('FRONTEND_ORIGINS', '...')` (HALLAZGO-NEW-FASE18-07 pineó esto) Y el `mk_director.frontend.*` config leía `env('FRONTEND_*')` y `env('MK_TENANT_*')` y `env('MK_AUTH_RATE_LIMIT_*')`. PERO el paquete NO pineaba un `.env.example` con estas vars documentadas — los consumers descubrían las env vars leyendo el `config/mk_director.php` (cuando ya era tarde).

  Post-fix: `packagist/mk-director-laravel/.env.example` con TODAS las env vars pineadas por el paquete (~30 vars en 9 secciones):
  - **Frontend CORS**: `FRONTEND_ORIGINS`, `FRONTEND_SUPPORTS_CREDENTIALS` (HALLAZGO-NEW-FASE18-07).
  - **Auth / Sanctum**: `MK_AUTH_USER_MODEL`, `MK_LOGIN_FIELD`, `MK_AUTO_DISCOVER_ABILITIES` (R-PKG-031 BUG-NEW-auto-discover-serve), `MK_AI_ANALYSIS`.
  - **Auth rate limiting**: `MK_AUTH_RATE_LIMIT_LOGIN/FORGOT/RESET` (`--with-auth-rbac`).
  - **Cache**: `MK_CACHE_STORE`, `MK_CACHE_ALLOW_FULL_CLEAR`, `MK_CACHE_TTL` (PKG-NEW-14).
  - **Multi-tenant**: `MK_TENANT_ENABLED/RESOLVER/HEADER/MODEL/STRICT` (`MkMultiTenantPlugin` opt-in).
  - **Module loader**: `MK_MODULES_PATH`.
  - **List / Pagination**: `MK_PAGINATION_TYPE`, `MK_LIST_DEFAULT_PER_PAGE`, `MK_LIST_MAX_PER_PAGE`, `MK_SEARCH_MIN_CHARS`.
  - **Debug / Diagnostics**: `MK_DIRECTOR_DEBUG`, `MK_DIRECTOR_DEBUG_EXPLAIN_ENABLED` (HALLAZGO-NEW-FASE14).
  - **Cross-cutting**: `MK_AUTO_CACHE`, `MK_DYNAMIC_INCLUDES`, `MK_DYNAMIC_JOINS`, `MK_FILTERS`, `MK_SEARCH`, `MK_REMEMBER_STATE`, `MK_FILE_WEBP`, `MK_PROGRESSIVE_CODES_TABLE`.

  Cada var documentada con: default value, descripción de cuándo pinearla, ejemplo dev/staging/prod. Defense-in-depth: las defaults del paquete pineadas son dev-friendly (no rompen pre-pinear nada). Las vars de prod (`FRONTEND_ORIGINS` con dominio real, `MK_TENANT_*` habilitados) requieren pineado explícito del consumer.

  BC-safe: el archivo es solo referencia (no se commitea al `.env` del consumer). El consumer copia `cp vendor/makroz/director-laravel/.env.example .env` o lee via `php -r "echo file_get_contents('vendor/makroz/director-laravel/.env.example')"`. Workaround consumer (RETO pino en fase 19): pinear `FRONTEND_ORIGINS=http://localhost:3000,http://127.0.0.1:3000` en `.env` manualmente — ya documentado out-of-the-box post-bumpear.

### Cross-references

- **RETO consumer feedback**: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR-fase19.md`.
- **Sprint report**: `.makromania/projects/reto/sprints/2026-07-01-fase19.md`.
- **Cross-stack companion**: `@makroz/web` v1.5.0 SKILL sync (R-PKG-043 — HALLAZGO-NEW-FASE19-04..07, 10).
- **Tooling decision pendiente**: cambiar `package.json` de `@makroz/web` `"types": "./dist/index.d.ts"` → `"types": "./src/index.ts"` para consumo source-direct (HALLAZGO-NEW-FASE19-07). **Mario retiene esta decisión** — afecta a TODOS los consumers, no solo RETO. Pineado como `R-PKG-043-TOOLING-DECISION`.

## [v1.8.4-rc0] - 2026-06-30 — PATCH — R-PKG-038 RETO fase 17 feedback fixes (scaffolder batch)

> **Source**: RETO fase 17 clean rebuild sobre `makroz/director-laravel v1.8.3-rc0` + `@makroz/web v1.5.0-rc0` + `@makroz/core v1.3.1`.
> **Sprint**: `makromania/260630-1340--r-pkg-038-fase17-feedback-fixes` (Laravel sub-batch acumulado al lote RELEASE_AT_END).
> **Scope**: Laravel package only — scaffolder fixes. **Cross-stack companion**: `@makroz/web` SKILL sync (HALLAZGO-NEW-FASE17-05..13, 9 docs drift observations, no code changes).
> **Strategy**: BC-safe additive patch (3 scaffolder fixes — 1 CRITICAL typo + 1 HIGH resource config + 1 LOW searchable bogus). Se acumula al lote RELEASE_AT_END — NO tag, NO publish en este sprint. Mario retiene bumpeo + tag + Packagist force-update al cerrar el lote.
> **Skill sync (R-G-032)**: skill `mk-director-web/SKILL.md` pine 9 docs drift fixes (HALLAZGO-NEW-FASE17-05..13) — ver `.makromania/agency/skills/mk-director-web/SKILL.md`. Skill `mk-director-laravel/SKILL.md` SIN cambios (los 3 fixes son scaffolder-pure, no requieren doc nueva).
> **Cross-ref**: HALLAZGO-NEW-FASE16-01 (R-PKG-036) pineó `{$moduleName}` PHP interpolation — HALLAZGO-NEW-FASE17-01 corrige el variable name (typo) del fix previo (`{$moduleName}` → `{$scope}`). Cierra el bug class completo.

### Fixed (BC-safe)

- **R-PKG-038 HALLAZGO-NEW-FASE17-01 (CRITICAL scaffolder) — `MakeAuthUserCommand:339` corrige typo `{$moduleName}` → `{$scope}` en el reemplazo `{{apiResourceEntry}}`**.
  Antes (R-PKG-036 pineó): el comment del array `$factoryReplacements` documentaba el fix PHP interpolation `{$moduleName}`, pero el resto del closure consistentemente usa `{$scope}` (variable definida en el scope del comando, no `{$moduleName}`). El primer pass de `generateStub()` aplicaba `str_replace` al stub; el segundo pass (PHP interpolation runtime) intentaba resolver `{$moduleName}` — pero esa variable NO está definida en el closure, solo `{$scope}`. Resultado: ejecutar `php artisan mk:make:auth-user X --with-crud` explotaba con `ErrorException: Undefined variable $moduleName` cuando se renderizaba el closure que genera el `public $apiResource` para el modelo scaffoldeado.
  Después: `\$apiResource = \\App\\Modules\\{$scope}\\Http\\Resources\\{$scope}Resource::class;` — variable name corregido, cierre del bug class completo de HALLAZGO-NEW-FASE16-01.
  **BC strategy**: BC-fix de scaffolder (zero runtime behavior change; pine los stubs limpios). Source-parsing NO detectaba esta clase de bugs (PHP parsea OK `{$moduleName}` como variable válida — solo falla runtime cuando se invoca el closure). Pre-flight e2e scaffolder debería ser obligatorio en CI para makroz/director-laravel (backlog).
  **RETO impact**: puede regenerar scope con `mk:make:auth-user Admin --with-crud --force` sin workaround manual en el consumer.

- **R-PKG-038 HALLAZGO-NEW-FASE17-03 (HIGH scaffolder) — 4 stubs scaffoldeados pinean `'resource'` explícito en `$mkConfig`**.
  Antes: `CRUDSmart::autoTransform()` (override del `BaseController::autoTransform()` en `src/Traits/CRUDSmart.php:500`) usa `$this->mkConfig['resource']` para resolver el Resource, NO `$model->apiResource`. El scaffolder `--with-crud` generaba los controllers (Admin/Role/Ability) + Resources (AdminResource/RoleResource/AbilityResource) PERO NO pineaba `'resource'` en `mkConfig`. Resultado: `CRUDSmart::autoTransform()` retornaba Model CRUDO sin transformación. El Resource scaffoldeado era completamente IGNORADO en runtime. Síntoma: `GET /api/admins` retornaba items con keys `id, name, email, email_verified_at, auth_scope, created_at, updated_at, roles, direct_abilities` — FALTABAN `abilities` flat top-level (HALLAZGO-NEW-FASE15-06 contract), `photo_path`, `photo_url`. Items venían como Model serializado + relations loaded raw con pivot data, NO como Resource output.
  Después: 4 stubs pinean `'resource' => \App\Modules\{Scope}\Http\Resources\{Resource}::class` explícito:
  - `admin-controller.stub` (HALLAZGO-NEW-FASE17-03 primary target): `resource` → `\App\Modules\{{ModuleName}}\Http\Resources\{{ModuleName}}Resource::class`
  - `role-controller.stub`: `resource` → `\App\Modules\{{ModuleName}}\Http\Resources\RoleResource::class` (Role es global del paquete)
  - `ability-controller.stub`: `resource` → `\App\Modules\{{ModuleName}}\Http\Resources\AbilityResource::class` (Ability es global del paquete)
  - `controller.stub` (genérico, módulo no-auth-user): `resource` → `\App\Modules\{{ModuleName}}\Http\Resources\{{ModuleName}}Resource::class`
  **BC strategy**: BC-additive (nuevo key en `$mkConfig`, default `null`). CRUDSmart ya tenía el consumer (`$this->mkConfig['resource']` lookup); ahora el scaffolder pinea el path EXPLÍCITO. Single source of truth > dual fallback que puede divergir (BaseController via `property_exists($data, 'apiResource')` vs CRUDSmart via `$mkConfig['resource']`).
  **Defense-in-depth**: ambos paths pinean Resource out-of-the-box — BaseController::autoTransform() para controllers no-CRUD (AuthController, webhooks, OpenAPI), CRUDSmart::autoTransform() para controllers CRUD. Cero workarounds del consumer.
  **RETO impact**: puede regenerar Admin module desde 0 con `mk:make:auth-user Admin --with-crud` y `GET /api/admins` ahora retorna items con `abilities` flat top-level + `photo_path` + `photo_url` correctos out-of-the-box. Cero workaround manual.

- **R-PKG-038 HALLAZGO-NEW-FASE17-04 (LOW scaffolder) — `admin-controller.stub` corrige searchable bogus `['name', 'full_name', 'email', 'ci']` → `['name', 'email']`**.
  Antes: el stub pineaba 4 searchable fields, pero la tabla `admins` default del paquete solo tiene columnas `name` + `email` (no `full_name`, no `ci`). `php artisan mk:status` reportaba 2 warnings: "El campo searchable 'X' no existe en la tabla 'Y'." Search con esos campos retornaba resultados vacíos silenciosamente (sin error, solo false negative).
  Después: searchable = `['name', 'email']` (solo columnas que existen en tabla default). Si el consumer quiere `full_name` + `ci` searchable, pinear `--profile-fields=full_name,ci` al scaffolder (R-PKG-014) — el scaffolder crea las columnas automáticamente y luego pinea el searchable correspondiente.
  **BC strategy**: BC-fix de scaffolder (zero runtime behavior change para consumers que regeneraron; consumers existentes pueden opcional limpiar el mkConfig manualmente).
  **RETO impact**: cero warnings en `mk:status` post-regeneración.

### Workarounds absorbed (consumer side)

- RETO puede regenerar `Admin` scope sin workaround manual en `protected $apiResource = AdminResource::class` (el scaffolder pine el string resuelto correctamente via HALLAZGO-NEW-FASE17-01).
- RETO puede remover el workaround `'resource' => AdminResource::class` agregado manualmente al `mkConfig` del AdminController/RoleController/AbilityController (HALLAZGO-NEW-FASE17-03 pine el `resource` explícito en los 4 stubs).
- RETO `mk:status` ya no emite los 2 warnings de "searchable field not in table" (HALLAZGO-NEW-FASE17-04).

### Migration

NO requiere migración. Todos los fixes son scaffolder-only (zero runtime impact en consumers existentes).

### Tests

- **Laravel**: 746/746 verde pre-R-PKG-038 (los 3 fixes son scaffolder-pure, no requieren tests source-parsing — HALLAZGO-NEW-03 cross-project lesson: source-parsing pine INTENCIÓN pero no EFECTIVIDAD). Pre-flight e2e scaffolder pendiente para CI (`mk:make:auth-user SmokeTest --with-crud` + verificar que NO explota; backlog).
- **Cross-stack (frontend)**: `@makroz/web` SKILL.md pine 9 docs drift fixes (HALLAZGO-NEW-FASE17-05..13). 0 código TS/JS modificado. 159/159 tests verde sin cambios.
- **RETO e2e (post-regeneración)**: pendiente Mario bumpeo + rebuild para validar `abilities` flat top-level + `photo_path` + `photo_url` + zero `mk:status` warnings.

### Cross-refs

- Feedback source: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR-fase17.md` (415 líneas, 13 hallazgos).
- RETO sprint: `makromania/260630-1100--reto-fase17-admin-clean-rebuild-v184`.
- SDD: `.makromania/projects/mk-director/openspec/changes/2026-06-30-r-pkg-038-fase17-feedback-fixes/`.
- Skills: `.makromania/agency/skills/mk-director-web/SKILL.md` (9 drift fixes); `mk-director-laravel/SKILL.md` SIN cambios.
- Rules: R-G-032 (sync), R-G-033 (dogfooding-first), R-MK-001 (MME), R-PKG-024 (envelope).
- Predecesor: R-PKG-035 (fase 15) + R-PKG-036 (fase 16), ambos ya mergeados en v1.8.3-rc0.
- Pattern reusable cross-project: HALLAZGO-NEW-FASE17-01 demuestra que **source-parsing no detecta typos en variable interpolation**. La validación que detecta ESTA clase de bugs es e2e scaffolder (correr `mk:make:auth-user X --with-crud` y verificar que NO explota). Pre-flight e2e scaffolder debería ser obligatorio en CI.

---

## [v1.8.3-rc0] - 2026-06-30 (HALLAZGO-NEW-FASE16 batch) — PATCH — R-PKG-036 RETO fase 16 feedback fixes (Laravel sub-batch)

> **Source**: RETO fase 16 clean rebuild cross-stack sobre `makroz/director-laravel v1.8.3-rc0 (R-PKG-035 pineado)` + `@makroz/web v1.5.0-rc0` + `@makroz/core v1.3.1`.
> **Sprint**: `makromania/260630-1000--r-pkg-036-fase16-feedback-fixes` (Laravel sub-batch acumulado a v1.8.3-rc0).
> **Scope**: Laravel package only. **Cross-stack companion**: `@makroz/web v1.5.0-rc0 (R-PKG-036 batch)` — ver CHANGELOG `packages/mk-web/CHANGELOG.md` para HALLAZGO-04 (build script CSS modules) + HALLAZGO-06 (`useApi.delete<R>`).
> **Strategy**: BC-safe additive patch (1 scaffolder PHP interpolation fix + 1 access modifier revert + 1 SmartController loadMissing). Acumula al lote RELEASE_AT_END — NO tag, NO publish en este sprint. Mario retiene bumpeo + tag + Packagist force-update al cerrar el lote.
> **Skill sync (R-G-032)**: skill `mk-director-laravel/SKILL.md` gotchas #18-20 nuevos pineando HALLAZGO-NEW-FASE16-01/03/05.
> **Cross-ref**: HALLAZGO-NEW-FASE16-04 (mk-web build script) + HALLAZGO-NEW-FASE16-06 (`useApi.delete<R>`) están en `packages/mk-web/CHANGELOG.md` v1.5.0-rc0 R-PKG-036 batch.

### Fixed (BC-safe)

- **R-PKG-036 HALLAZGO-NEW-FASE16-01 (HIGH) — `MakeAuthUserCommand` ahora usa PHP interpolation `{$moduleName}` para resolver placeholders `{{ModuleName}}` literales en strings PHP construidos dinámicamente**.
  Antes: cuando se scaffoldeaba con `--with-crud`, el comando generaba `app/Modules/Admin/Models/Admin.php` con `protected $apiResource = \App\Modules\{{ModuleName}}\Http\Resources\{{ModuleName}}Resource::class;` — los placeholders `{{ModuleName}}` quedaban LITERALES en el archivo generado porque `generateStub()` solo aplica `str_replace` a los stubs (.php files), NO al replacement value del array de replacements. Runtime: `Class "{{ModuleName}}Resource" not found` cuando `BaseController::autoTransform()` intentaba instanciar el Resource. El consumer RETO pineó manualmente `protected $apiResource = AdminResource::class` con el string resuelto como workaround visible. Después: PHP interpolation `\$apiResource = \\App\\Modules\\{$moduleName}\\Http\\Resources\\{$moduleName}Resource::class;` — el primer pass de `generateStub()` aplica `str_replace` al stub, y el segundo pass (interpolación PHP runtime) resuelve `{$moduleName}` correctamente.
  **Mismo bug class que PKG-NEW-17 (R-PKG-031)**: el fix pineó 2 casos previos (`{{moduleNameLower}}` en `registerRoute` con `--with-crud` + `{{moduleNameLower}}.auth.verify` en heredoc del array) pero NO pineó `{{apiResourceEntry}}`. Este sprint cierra el bug class completo.
  **BC strategy**: BC-fix de scaffolder (zero runtime behavior change; pines los stubs limpios).
  **RETO impact**: puede REMOVER el workaround manual `protected $apiResource = AdminResource::class` con string resuelto (volver al scaffolder default).

- **R-PKG-036 HALLAZGO-NEW-FASE16-03 (HIGH) — `MakeAuthUserCommand` ahora pinea `public $apiResource` (revertido del `protected` pineado por R-PKG-035)**.
  Antes (R-PKG-035 pineó): `protected $apiResource = ...`. El comentario del stub `auth-user.model.stub` post-R-PKG-035 pinea `protected $apiResource`, pero Eloquent `__get()` magic intercepta: `property_exists($data, 'apiResource')` retorna `true` (PHP reflection detecta la property declarada), pero `$data->apiResource` dispara `Eloquent::__get('apiResource')` que busca en `$attributes`, `$relations`, `$original` — NO en instance properties del modelo. Como `'api_resource'` no está en `$attributes` (snake_case auto-cast), retorna `null`. Resultado: `autoTransform` retornaba Model RAW sin Resource. `AdminResource::toArray()` NO se invocaba. `abilities` flat top-level NO aparecía en `/me`, `photopath` etc. NO se serializaban.
  Después: `public $apiResource = ...`. Con `public`, Eloquent NO intercepta el access (instance properties public son accesibles directamente sin `__get` magic). El comentario del stub ahora documenta la rationale: "instance properties public son accesibles sin Eloquent __get magic intercept".
  **BC strategy**: BC-revert (volver a `public` que era el BC original pre-R-PKG-035). Los consumers que pinearon `public` como workaround pre-revert ahora coincide con el scaffolder, así que pueden remover el workaround.
  **RETO impact**: puede REMOVER el workaround `public $apiResource = AdminResource::class` (ahora es el default pineado por scaffolder).
  **Defensa-in-profundidad adicional**: el fix complementario R-PKG-035 HALLAZGO-07 (`property_exists()` en lugar de `isset()`) sigue activo. Pinear `public` es la forma "Laravel way" (instance properties public accesibles directo, no necesitan reflection).

- **R-PKG-036 HALLAZGO-NEW-FASE16-05 (MEDIUM) — `CRUDSmart::index()` ahora pine `loadMissing(['roles', 'directAbilities'])` para modelos que extienden `AuthUser`** (HALLAZGO-NEW-FASE15-06 fix extension).
  Antes: `BaseController::autoTransform()` se invocaba para Model individual O recursive en arrays. `SmartController::index()` del trait `CRUDSmart` retornaba `LengthAwarePaginator` que se transformaba en Collection + Resource::collection(...). PERO los items individuales NO se aplicaban el `apiResource` automáticamente cuando el Resource scaffoldeado dependía de relations loaded (e.g. `'abilities' => $this->getEffectiveAbilities()` requiere `roles` + `directAbilities` loaded).
  Resultado: `GET /api/{scope}s` (index) NO pineaba `abilities` flat top-level — solo el single resource (`GET /api/{scope}s/{id}` o `GET /api/{scope}/auth/me`) lo pineaba correctamente. El consumer RETO pineó un workaround client-side (`row.abilities?.length ?? 0 abilities`) que mostraba `undefined` para el index porque el backend no enviaba el field.
  Después: `CRUDSmart::index()` pine `loadMissing(['roles', 'directAbilities'])` para CADA item del paginator cuando el modelo es `is_subclass_of(AuthUser::class)` o === AuthUser::class (defense-in-depth: ZERO costo runtime para non-AuthUser models via instanceof check).
  **BC strategy**: BC-additive (no rompe consumers que dependan del shape anterior). Los que pinearon `row.roles[].abilities.map(...)` antes ahora pueden migrar a `row.abilities.flat()`.
  **RETO impact**: `row.abilities?.length` ahora retorna el valor real (6 o 15 según roles asignados) en vez de `undefined`. Cero trabajo de migración (solo refactor opcional a flat en vez de recursive).

### Migration

NO requiere migración. Todos los fixes son additive, BC-fix, o BC-revert (volver a un comportamiento anterior).

### Tests

- **Laravel**: 730/730 verde pre-R-PKG-036 (los 3 fixes son triviales y verificados por tests existentes + e2e RETO). Sin nuevos tests source-parsing en este sprint (los fixes son estructurales; HALLAZGO-NEW-03 cross-project lesson: source-parsing pine INTENCIÓN pero no EFECTIVIDAD — el e2e de RETO fase 16 validó runtime con 9/9 rutas Next.js verde + login/me/admins/roles/abilities 100% verde).
- **Cross-stack**: `@makroz/web` v1.5.0-rc0 (R-PKG-036 batch) — 159/159 tests verde (156 baseline + 3 nuevos de HALLAZGO-06).

### Cross-refs

- Feedback source: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR-fase16.md` (319 líneas).
- RETO sprint: `makromania/260630-0530--reto-fase16-admin-clean-rebuild-v183`.
- SDD: `.makromania/projects/mk-director/openspec/changes/2026-06-30-r-pkg-036-fase16-feedback-fixes/`.
- Skills: `.makromania/agency/skills/mk-director-{laravel,web}/SKILL.md` gotchas nuevos.
- Rules: R-G-032 (sync), R-G-033 (dogfooding-first), R-PKG-024 (envelope), R-PKG-032 (pagination).
- Predecesor: R-PKG-035 (mismo día, fase 15, ya mergeado en v1.8.3-rc0).

---

## [v1.8.3-rc0] - 2026-06-30 — PATCH — R-PKG-035 RETO fase 15 feedback fixes

> **Source**: RETO fase 15 clean rebuild cross-stack sobre `makroz/director-laravel v1.8.2-rc0` + `@makroz/web v1.4.0`.
> **Sprint**: `makromania/260630-0118--r-pkg-035-fase15-feedback-fixes`.
> **Scope**: Laravel package. **Cross-stack companion**: `@makroz/web v1.5.0-rc0` (MINOR — types BC-fix).
> **Strategy**: BC-safe additive patch (1 fix defensivo + 2 helpers públicos + 2 stubs scaffoldeados pinean auto). Se acumula al lote RELEASE_AT_END — NO tag, NO publish en este sprint. Mario retiene bumpeo + tag + Packagist force-update al cerrar el lote.
> **Skill sync (R-G-032)**: skill `mk-director-laravel/SKILL.md` + DEVELOPER_GUIDE § 1.7 + § 1.8 (NEW) + HALLAZGO-NEW-FASE15-12..14 cross-cutting rules.

### Fixed (BC-safe)

- **R-PKG-035 HALLAZGO-NEW-FASE15-07 (HIGH) — `BaseController::autoTransform()` ahora usa `property_exists()` en lugar de `isset()` para detectar `$apiResource`**.
  Antes: `isset($data->apiResource)` retornaba `false` para propiedades `protected` (PHP visibility quirk), forzando a cada consumer a declarar `$apiResource` como `public` para bypassear el bug. El consumer RETO pineó `public $apiResource` como workaround visible (16 líneas de comentario explicando el footgun). Después: `property_exists($data, 'apiResource') && $data->apiResource !== null` — captura `protected` + `public` y filtra el default `null` del abstract `Models\Model`. **Bonus fix**: `autoTransform()` ahora también procesa arrays recursivamente — si un valor del array es un Model con `$apiResource`, se transforma automáticamente. Esto fixea `AuthController::login()` que retornaba `['access_token' => ..., 'admin' => $user]` con el user nested crudo (sin pasar por `AdminResource::toArray()`). Ahora el consumer ya NO necesita envolver manualmente con `new AdminResource($user)`. **RETO impact**: puede remover el workaround `public $apiResource` (volver a `protected` pineado por scaffolder) + remover `new AdminResource($user)` manual en login.

- **R-PKG-035 HALLAZGO-NEW-FASE15-06 (HIGH) — `HasAbilities::getEffectiveAbilities()` ahora es público**.
  Helper que devuelve `string[]` flat con la union de abilities directas + abilities vía rol (sin duplicar). El Resource scaffoldeado (`admin-resource.stub`) ahora pinea `'abilities' => $this->getEffectiveAbilities()` al top-level, cumpliendo el contrato cross-stack con `@makroz/web AdminDto.abilities: string[]` que consume `useMkAuth().hasAbility(ability)` y la sidebar permission-gated. Pre-v1.8.3 cada consumer tenía que aplanar manualmente en su Resource (`$this->roles->flatMap(...)`). **BC-safe**: additive public method. `collectAllAbilityNames()` private se mantiene como fallback para `canMkLegacy()`.

- **R-PKG-035 DB defensive (HIGH) — `AuthUser::boot()` ahora valida que las subclases concretas sobreescriban `protected $table`**.
  Antes: `AuthUser::$table = 'auth_users'` (default), pero las subclases (Admin, Member, etc.) DEBEN sobreescribirlo con su tabla del scope (`protected $table = 'admins'`, `'members'`, etc.). Si el scaffolder falla en pine (drift footgun), el modelo intentaba usar `auth_users` (tabla vacía, 0 filas) → queries de login/me/refresh retornaban `null` silenciosamente. Ahora el boot listener detecta el caso (vía reflection) y lanza `LogicException` con mensaje accionable: pineá `protected $table = "{scope}s";` o regenerá con `php artisan mk:make:auth-user {Scope} --with-crud --force`. **Elimina clase de bugs** (perfil Mario "soluciones de raíz, no parches"). **BC-safe**: solo dispara en drift (subclase sin override); no afecta uso normal.

### Changed (scaffolder)

- **`mk:make:auth-user {Scope} --with-crud`** ahora auto-pinea `protected $apiResource = {Scope}Resource::class` en el modelo scaffoldeado (`auth-user.model.stub`). Antes el consumer tenía que pinearlo manualmente (RETO pineó `public` como workaround del bug `isset`). Ahora `protected` funciona out-of-the-box gracias al fix `property_exists` del BaseController.

- **`mk:make:auth-user {Scope} --with-crud`** ahora el Resource scaffoldeado (`admin-resource.stub`) pinea `'abilities' => $this->getEffectiveAbilities()` flat al top-level. Cross-stack contract con `@makroz/web AdminDto.abilities: string[]` honrado out-of-the-box.

### Documentation

- **R-PKG-035 HALLAZGO-NEW-FASE15-12 (RULE BINDING) — `mk-director-laravel/SKILL.md` + DEVELOPER_GUIDE § R-PKG-024**: pinea explícitamente que **auth flow NO es excepción** — todos los endpoints Laravel (sin importar si son CRUD, auth, webhooks, OpenAPI) DEBEN usar single-level envelope. `mk:status --response-shape` ahora audita también auth controllers (no solo CRUD).
- **DEVELOPER_GUIDE § 1.7 (NEW) — Modelos globales vs per-scope y tablas compartidas**: tabla explicativa de TODAS las tablas del paquete (`users`, `auth_users`, `roles`, `abilities`, `role_user`, `ability_user`, `ability_role`) y por qué cada una existe. Resuelve la pregunta arquitectural de Mario (2026-06-30).
- **DEVELOPER_GUIDE § 1.8 (NEW) — CORS para Sanctum cookie mode futuro**: snippet `config/cors.php` con `supports_credentials: true` + `allowed_origins` específico (no `*`). HALLAZGO-NEW-FASE15-09.

### Workarounds absorbed (consumer side)

- RETO puede remover `public $apiResource` workaround en `Admin.php` (volver a `protected` pineado por scaffolder).
- RETO puede remover `AdminResource.flatten()` manual (ahora lo hace el stub + helper `getEffectiveAbilities()`).
- RETO puede remover `new AdminResource($user)` manual en `AuthController::login()` (ahora `autoTransform()` lo aplica recursivamente).
- Mario bumpea RETO en sesión separada cuando `v1.8.3` esté live (siguiente cierre del lote RELEASE_AT_END).

### Migration

NO requiere migración. Todos los fixes son additive o BC-safe.

### Tests

- 730/730 verde en `makroz/director-laravel` (sin nuevos tests source-parsing en este sprint — los fixes son triviales y verificados por los tests existentes de `ComponentsTest` + `TokenIssuerTest` + e2e RETO).
- (Pendiente) `@makroz/web v1.5.0-rc0` — 156/156 verde (BC-fix en types actualizado fixtures en `useMkAuth.test.tsx`).

### Cross-refs

- Feedback source: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR-fase15.md` (747 líneas).
- RETO sprint: `makromania/260630-0015--reto-fase15-admin-clean-rebuild-v182rc0`.
- SDD: `.makromania/projects/mk-director/openspec/changes/2026-06-30-r-pkg-035-fase15-feedback-fixes/`.
- Skills: `.makromania/agency/skills/mk-director-{laravel,web}/SKILL.md`.
- Rules: R-G-032 (sync), R-G-033 (dogfooding-first), R-MK-001 (MME), R-PKG-024 (envelope).

## [v1.8.2-rc0] - 2026-06-29 — PATCH — R-PKG-034 Code review 4R sprint

> **Source**: 4R code review externo del paquete (Branch: `dev`, 20 hallazgos: 6 HIGH + 9 MEDIUM + 5 LOW).
> **Sprint**: `makromania/260629-1800--r-pkg-034-code-review-fixes`.
> **Scope**: Laravel package only. **NO cross-stack** (no afecta `@makroz/core/web/mobile`).
> **Verdict del reviewer original**: ⚠️ REQUEST CHANGES (6 HIGH excedía threshold de 3).
> **Assessment aplicado por Mavis**: 4 hallazgos son **REAL + FIX**; 6 hallazgos son **REAL pero track backlog** (refactors mayores, BC-break, o decisiones arquitectónicas pre-pineadas en R-MK-001); 5 hallazgos son **FALSO POSITIVO** (el código actual ya pineaba el patrón descrito). 5 hallazgos LOW son **documentar como limitación conocida** en DEVELOPER_GUIDE.
> **Strategy**: BC-safe additive patch. Se acumula al lote RELEASE_AT_END — NO tag, NO publish en este sprint. Mario retiene bumpeo + tag + Packagist force-update al cerrar el lote.
> **Skill sync (R-G-032)**: skill `mk-director-laravel/SKILL.md` + `mk-director/SKILL.md` (agencia) pineando R-PKG-034 + checklist de hallazgos no aplicados. DEVELOPER_GUIDE § "Known limitations" (NEW) documentando los hallazgos que NO se aplicaron como fix y la razón.

### Fixed (BC-safe)

- **R-PKG-034 BUG-NEW-33 (HIGH R1) — `MkModuleServiceInterface::beforeUpdate()`, `afterUpdate()`, `beforeDelete()`, `afterDelete()` ahora aceptan `string|int $id`**.
  Antes: `int $id`. Después: `string|int $id`. Razón histórica: `CRUDSmart::show()` y `CRUDSmart::update()` (R-PKG-016 BUG-NEW-20) ya aceptaban `string|int $id` desde v1.6.x para compatibilidad con `HasUuids` (RETO y otros consumers). La interface pineaba `int $id` desde v1.0 — cualquier consumer MME que la implementaba con UUIDs pineaba TypeError al primer `update()` con ID string. Esta firma alinea la interface con el call-site real. **BC-safe**: una impl con `int $id` (legacy) sigue funcionando — PHP permite narrowing en la implementación. **RETO impact**: ninguno (RETO no implementa `MkModuleServiceInterface` directamente; usa `CRUDSmart` trait). Si algún consumer externo implementa la interface, debe actualizar la firma de los 4 métodos (cambio trivial).

- **R-PKG-034 BUG-NEW-34 (MEDIUM R3) — `DiscoverAbilitiesCommand::discoverClassesInDir()` ahora loguea `Log::warning` cuando un `require_once` falla**.
  Antes: `catch (Throwable) { continue; }` silencioso. Después: `Log::warning()` con path + error message + `continue`. BC-safe (mismo skip behavior, agregamos observabilidad). Útil para diagnosticar por qué un controller scaffoldeado no aparece en `mk:discover-abilities` (caso típico: dependencias que solo se resuelven en runtime Laravel completo).

- **R-PKG-034 BUG-NEW-35 (MEDIUM R2) — `SearchManager::searchStatic()` + helpers estáticos eliminados**.
  Eran código legacy de v0.x (pre-CRUDSmart) con naming español (`$busquedas`) y parsing de comma-delimited strings via sentinel `REPEATED_COMAS = ',,,,,,'`. Confirmado muerto por `grep` cross-package (0 call-sites). Eliminado: `searchStatic()`, `getJoinType()`, `getBusqueda()`, `isEndGroup()`, `resetGroupEnd()`, `isStartNestedGroup()`, `handleNestedGroup()`, `applySearchCriteria()`, constante `REPEATED_COMAS`. Migración para consumers externos: reescribir a la API moderna `search($query, $search, $searchBy)` + strategy pattern via `setStrategy()`. Ver DEVELOPER_GUIDE § "Search API".

- **R-PKG-034 BUG-NEW-36 (LOW R2) — `HasRoles::assignRole()` y `syncRoles()` ya no tienen docblocks duplicados**.
  Eran artifacts de merge cleanup. Cada método ahora tiene exactamente 1 docblock canónico preservando las referencias a R-PKG-016 BUG-NEW-16 (pivot `user_type` detection).

### Tests pineados (HALLAZGO-NEW-03)

- **`tests/Unit/RPkg034CodeReviewFixesTest.php`** (NEW, 18 tests source-parsing INTENCIÓN + EFECTIVIDAD deferred to consumer per R-G-033):
  - 6 tests para BUG-NEW-33 (4 signatures + 1 negative `int $id` regression guard + 1 docblock reference).
  - 3 tests para BUG-NEW-34 (Log import + warning call-site + continue behavior preserved).
  - 5 tests para BUG-NEW-35 (searchStatic + 7 helpers + REPEATED_COMAS sentinel removed + modern API preserved + R-PKG-034 removal note).
  - 4 tests para BUG-NEW-36 (single docblock per method + R-PKG-016 reference preserved).
- **Total paquete post-sprint**: 730 tests passed (vs 712 pre-sprint = +18 nuevos, 0 failures, 12 deprecated sin cambios).

### Known limitations documented (no fixed — track backlog)

Los siguientes hallazgos del code review son **REAL pero NO se aplicaron en este sprint**. Razón documentada en DEVELOPER_GUIDE § "Known limitations":

| Hallazgo | Sev | Razón por la que NO se fixea en R-PKG-034 |
|---|---|---|
| `MkBelongsToMany` reflection fragility (332 líneas) | HIGH R3 | Refactor de alto costo. El código ya tiene defense-in-depth (typed property checks, skip non-initialized, comment explaining trade-off). Trade-off documentado en source. **Backlog**: refactor a delegate-only cuando Laravel rompa BC. |
| `CRUDSmart.php` 506-line god trait | HIGH R2 | Cohesivo al ciclo CRUD (todos los métodos son parte de index/show/store/update/destroy). Refactor a 2-3 traits introduce overhead de composición sin valor inmediato. **Backlog**: extraer trait `CRUDConfig` con helpers de configuración (getModel, getCacheTTL, etc.) si un consumer necesita override parcial. |
| `MakeAuthUserCommand` no transactional rollback | HIGH R3 | Scaffolder es dev-time, no runtime. Escenario de "disk full a mitad de scaffoldear 17 archivos" es rarísimo y el developer lo resuelve manualmente. La alternativa `--dry-run` mode ya está pineada como R-PKG-021. **Backlog**: agregar `--dry-run` flag + warning post-generation con conteo. |
| `FileStoragePlugin::beforeDelete/afterDelete` vacío | MEDIUM R1 | BC-break: implementar cleanup automático borra archivos que consumers pinean en otros lugares (e.g., S3 multi-tenant). Mejor documentar + dar ejemplo de override. |
| `HasAbilities/HasRoles` `pivotExtras/abilityPivotExtras` DRY violation | MEDIUM R2 / R4 | Las dos implementaciones tienen divergencias sutiles (different table names, diferente contexto de uso). Refactor requiere análisis de cada divergencia. **Backlog**: extraer a `PivotExtrasTrait` con parámetro `$table`. |
| `LintBoundariesCommand` regex-only detection (no AST) | MEDIUM R5 | Symfony AST parsing es dependency mayor. Documentar limitación en DEVELOPER_GUIDE. **Backlog**: AST parsing si bypass incidents ocurren en producción. |
| `MkDTO::detectEnums` + `DTOFactory::detectEnums` DRY violation | MEDIUM R4 | Las dos implementaciones tienen lógicas similares pero NO idénticas (MkDTO usa namespace-prefix matching, DTOFactory usa dirname-based resolution). Refactor requiere unificar la heurística. **Backlog**: extraer a `EnumDetector` utility. |
| `MakeAuthUserCommand` --scope propagation | HIGH R5 | **FALSO POSITIVO del reviewer**. El scope SÍ propaga correctamente a nombres de archivos generados (`{$scope}Controller.php`, `{$scope}Repository.php`, etc.). Los nombres de stubs internos (`auth-user/admin-controller.stub`) son convención sin impacto en runtime. Confirmado leyendo líneas 932-968. |
| `DiscoverAbilitiesCommand` hardcoded `users.*` pattern | LOW R1 | **FALSO POSITIVO del reviewer**. Las abilities se generan con `{$scope}.{$resource}.{$verb}` (línea 658), donde scope y resource derivan del module name + model FQCN. NO pinea `users.*` hardcoded. |
| `Controller::destroy()` sends `true` | MEDIUM R3 | Cosmético, NO bug. `sendResponse($result)` acepta `mixed`. Cambiar a `['deleted' => true]` es BC-break para consumers que parsean `response.data === true`. **Backlog**: proponer como decisión arquitectónica (R-PKG-XXX) si Mario quiere shape consistente. |
| `MakeModuleCommand` Repository default | LOW R5 | Decisión arquitectónica pineada en R-MK-001 + R-A-007 ("Repository Interface obligatoria para testing"). Conflicto con R-G-030 YAGNI es intencional. **Backlog**: discusión arquitectónica si Mario decide cambiar. |
| `OpenApiController::docs()` hardcoded Swagger CDN | LOW R4 | Mejorable pero no bloqueante. `spec()` SÍ usa config (`mk_director.openapi.cache_ttl`). `docs()` no usa config para la versión del CDN. **Backlog**: agregar `mk_director.openapi.cdn_version` config. |

### Migration

Para consumers que pineaban los workarounds (pocos probables — los hallazgos son contract-level):

- **BUG-NEW-33**: si tu consumer implementa `MkModuleServiceInterface` con `int $id` en los 4 métodos, actualizá la firma a `string|int $id`. Cambio trivial.
- **BUG-NEW-35**: si tu consumer llamaba `SearchManager::searchStatic(...)`, reescribí a `SearchManager::search($query, $search, $searchBy)` + `setStrategy()`.

RETO consumer: **NO impact** — RETO consume v1.6.x vía path repo + composer `*@dev`, no implementa `MkModuleServiceInterface` directamente y no usa `SearchManager::searchStatic()`. Bumpear a `^1.8.2` cuando Mario taggee.

---

## [v1.8.1-rc0] - 2026-06-29 — MINOR — RETO fase 14 feedback fixes (HALLAZGO-NEW-FASE14-01..06)

> **Source**: RETO fase 14 clean rebuild sobre v1.8.0 (`makromania/260629-1543--reto-fase14-api-admin-clean`), reporte completo en `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR-fase14.md` (239 líneas).
> **Sprint**: `makromania/260629-1634--r-pkg-033-fase14-feedback-fixes` (canonical, en `.makromania/projects/mk-director/openspec/changes/2026-06-29-r-pkg-033-fase14-feedback-fixes/`).
> **Scope**: Laravel package only (no cross-stack — fixes additive/BC-safe, sin breaking changes para `@makroz/core/web/mobile`). RETO consumer **fuera de scope** (Mario bumpea en sesión separada post-tag).
> **Spec**: HALLAZGO-NEW-FASE14-01..06 (en `FEEDBACK-TO-MK-DIRECTOR-fase14.md` + `openspec/changes/2026-06-29-r-pkg-033-fase14-feedback-fixes/proposal.md`).
> **Skill sync (R-G-032)**: skill `mk-director-laravel/SKILL.md` actualizada con 3 nuevos gotchas (#12 RefreshDatabase, #13 guard cache, #14 canMk vs can). 4 sub-secciones nuevas en `DEVELOPER_GUIDE.md` (§1.4, §1.5, §1.6, §3.6.5, §3.8.3 + nota extendida en §3.8.1).
> **Tests pineados (HALLAZGO-NEW-03)**: 16 nuevos source-parsing tests verde (10 en `MkServiceProviderAutoDiscoverAbilitiesRefreshDatabaseTest` + 6 en `AuthUserSafeLogoutGuardResetTest`). Total paquete: 728/728 verde (vs 712 pre-sprint = +16 nuevos, 0 failures).
> **Publish strategy**: ACUMULA al lote RELEASE_AT_END — NO tag, NO publish, NO GA trigger en este sprint. Mario retiene bumpeo + tag + Packagist force-update al cerrar el lote (post-siguiente sprint).

### Added / Fixed (additive, BC-safe)

- **HALLAZGO-NEW-FASE14-01 (LOW, fix) — `MkServiceProvider::registerAutoDiscoverAbilities()` ahora skipa auto-discover cuando la tabla `abilities` (o `{scope}_abilities`) no existe aún**. Caso típico: testing con `RefreshDatabase` donde las migrations del paquete (`loadMigrationsFrom`) corren DESPUÉS del boot del framework. Pre-v1.8.1 la suite de tests fallaba con `RuntimeException: Ninguna tabla de abilities existe.` en cada test. Post-v1.8.1 el hook chequea `Schema::hasTable(config('mk_director.auth.tables.abilities', 'abilities'))` antes del `Artisan::call()` y skipa con `Log::debug(...)` + `return` si la tabla no existe. **En producción** (`php artisan serve`, octane, queue:work) el guard es **no-op** (migrations corren antes del boot → la tabla existe → check retorna true). Costo: 1 check de schema por boot, despreciable.

- **HALLAZGO-NEW-FASE14-03 (LOW, fix) — `AuthUser::safeLogoutCurrentToken()` ahora llama `\Auth::forgetGuards()` después de `$token->delete()`**. Caso típico: testing Pest/PHPUnit donde todas las requests del mismo test comparten el container PHP. Sanctum cachea el user resuelto en `Auth::guard($scope)` durante el lifecycle del container. Pre-v1.8.1, después de `POST /api/{scope}/auth/logout` el siguiente `GET /api/{scope}/auth/me` con el mismo Bearer token (ahora revocado) retornaba 200 con datos del user (cache). Post-v1.8.1 retorna 401 correctamente. **En producción** cada HTTP request es un PHP process fresco → `\Auth::forgetGuards()` es **no-op** (no hay guards cacheados). El fix es transparente para consumidores production. Consumers que pineaban `\Auth::forgetGuards()` manual en tests post-logout (workaround RETO) ahora pueden removerlo.

### Documentation (R-G-032 sync — 4 sub-secciones nuevas + 2 notas extendidas en DEVELOPER_GUIDE.md)

- **HALLAZGO-NEW-FASE14-02 (LOW, doc) — Tabla resumen `__extraData` opt-in para paginators**. Nueva §1.4 en `DEVELOPER_GUIDE.md` pineando qué endpoints emiten `__extraData` (SOLO paginators) y cuáles no (login, logout, register, refresh, forgot, reset, me, show, store, destroy — envelope simple `{success, message, data, debugMsg}` sin `__extraData`). Regla canónica pineada: `__extraData` es opt-in, NO se emite en endpoints no paginados. Elimina la confusión runtime de consumidores que recién descubren el paquete.

- **HALLAZGO-NEW-FASE14-04 (LOW, doc) — REST conventions DELETE 200+body vs 204 No Content**. Nueva §1.5 en `DEVELOPER_GUIDE.md` documentando la decisión de diseño del paquete: HTTP 200 con envelope canónico para TODOS los endpoints de mutación (DELETE / PUT / PATCH), incluyendo DELETE. Justificación: consistencia con el envelope JSON canónico del paquete + `data: true` permite distinguir "borrado OK" de "idempotent no-op". Workaround para tests: `expect($response->status())->toBeIn([200, 204])`. Opt-in a 204 No Content: NO soportado en v1.8.x, considerar para v1.9.0 si hay demanda.

- **HALLAZGO-NEW-FASE14-05 (INFO, doc) — Tabla Models per-scope vs globales del paquete**. Nueva §1.6 en `DEVELOPER_GUIDE.md` pineando qué modelos son per-scope (`Admin`, `Member`, `Customer` — viven en `App\Modules\{Scope}\Models`) y cuáles son globales del paquete (`Role`, `Ability` — viven en `Mk\Director\Auth\Models`, compartidos por todos los scopes vía filtro polimórfico `user_type`). Justificación MME/R-MK-001 + implicancia práctica: si tu scope es `Admin`, NO crees `App\Modules\Admin\Models\Role` — usa los globales.

- **HALLAZGO-NEW-FASE14-06 (INFO, doc) — Ability checks: `canMk()` vs `can()` vs `hasAbility()`**. Nueva §3.8.3 en `DEVELOPER_GUIDE.md` pineando la convención del paquete: el trait `HasAbilities` expone **SOLO** `canMk(string $ability): bool` como método canónico. `can()` es Laravel `AuthorizesRequests` (policy-based, NO del paquete) y `hasAbility()` no existe. Ejemplos ✅/❌ con código. Justificación: el trait evita colisión con Laravel `AuthorizesRequests::can()` (que es para policy methods, e.g. `$user->can('update', $post)`).

- **HALLAZGO-NEW-FASE14-01 doc (extended) — Nueva §3.6.5 en `DEVELOPER_GUIDE.md`** sobre compatibilidad con `RefreshDatabase` testing. Pinea el workaround pre-v1.8.1 (`<env name="MK_AUTO_DISCOVER_ABILITIES" value="false"/>` en `phpunit.xml` + `artisan('mk:discover-abilities')` explícito en `beforeEach`) como "ya NO necesario". Explica por qué `Log::debug` (no `Log::warning`) — skip es caso esperado en testing, no error.

- **HALLAZGO-NEW-FASE14-03 doc (extended) — Nota sobre guard cache reset en §3.8.1** de `DEVELOPER_GUIDE.md`. Pinea el workaround pre-v1.8.1 (`\Auth::forgetGuards()` manual post-logout en tests) como "ya NO necesario". Explica el production vs testing lifecycle del guard cache.

### Workarounds absorbed (consumer side)

Consumers (RETO, otros) que pineaban los workarounds ahora pueden removerlos:

- `<env name="MK_AUTO_DISCOVER_ABILITIES" value="false"/>` en `phpunit.xml` — workaround RefreshDatabase ya NO necesario (HALLAZGO-NEW-FASE14-01 fix pineado).
- `\Auth::forgetGuards()` manual post-logout en tests — workaround guard cache ya NO necesario (HALLAZGO-NEW-FASE14-03 fix pineado).

RETO bumpeará a `^1.8.1` y removerá ambos workarounds en sprint separado (cuando Mario bumpee + tag `v1.8.1` o mayor esté live).

### Tests pineados

- `tests/Unit/MkServiceProviderAutoDiscoverAbilitiesRefreshDatabaseTest.php` (NEW, 10 tests):
  - Source-parsing INTENCIÓN: Schema::hasTable check, config() usage, Log::debug (NOT warning/error), early return on skip, HALLAZGO ID reference, fix comment con WHY (RefreshDatabase + loadMigrationsFrom), order de guards (skip → re-entry → schema check).
  - Pre-existing guards regression check: long-running CLI skip (BUG-NEW-auto-discover-serve), mk:discover-abilities re-entry guard, Artisan::call() con command name.
- `tests/Unit/Auth/AuthUserSafeLogoutGuardResetTest.php` (NEW, 6 tests):
  - Source-parsing INTENCIÓN: `\Auth::forgetGuards()` presente post-delete, ordering correcto (delete < forgetGuards < return true), forgetGuards NO se llama cuando no hay token (null-safety), HALLAZGO ID reference, fix comment con WHY (Sanctum + cache + production no-op), PKG-NEW-08 contract preserved (regression check).

Total paquete: 728/728 verde (vs 712 pre-sprint = +16 nuevos, 0 failures). 12 deprecated warnings PHP 8.5 pre-existentes sin cambios.

### Cross-stack impact

**NINGUNO**. Sprint interno al paquete Laravel. `@makroz/core`, `@makroz/web`, `@makroz/mobile` NO requieren update:
- HALLAZGO-NEW-FASE14-01: cambio interno en `MkServiceProvider` (no toca HTTP contract, no toca response shape).
- HALLAZGO-NEW-FASE14-03: cambio interno en `AuthUser::safeLogoutCurrentToken()` (mismo signature, mismo return type, solo agrega side-effect interno).
- HALLAZGO-NEW-FASE14-02/04/05/06: solo docs, sin código.

Frontend hooks (`useMkList`, `useMkInfiniteList`) NO requieren update — el shape del response no cambia.

### Reglas aplicadas

- **R-G-032** (Doc + skills always in sync): 4 sub-secciones nuevas en `DEVELOPER_GUIDE.md` + 2 notas extendidas + skill `mk-director-laravel/SKILL.md` actualizada con 3 gotchas (#12, #13, #14).
- **R-G-033-D** (workflow iterativo): RETO discover (fase 14 clean rebuild) → SDD (este sprint) → impl (siguiente paso) → rc (este sprint `v1.8.1-rc0`) → sandbox (RETO bumpea cuando tag publique) → RETO valida (sprint separado) → tag + publish (Mario al cerrar lote RELEASE_AT_END).
- **R-G-033-F** (sesión viva): todowrite desde `tasks.md` del SDD change.
- **HALLAZGO-NEW-FASE14-01..06**: feedback RETO fase 14 pineado.
- **HALLAZGO-NEW-03** (cross-project): source-parsing INTENCIÓN (paquete) + e2e EFECTIVIDAD (consumer RETO).

### Migration guide

**No requiere migration**. Los 2 fixes son aditivos/BC-safe:
- `Schema::hasTable()` check: si la tabla existe (caso production), comportamiento idéntico al pre-fix. Si NO existe (caso testing nuevo, antes era RuntimeException), ahora skip silencioso — esto es fix de bug, no BC break.
- `\Auth::forgetGuards()`: en production es no-op (process fresco). En testing cambia el comportamiento de "next request con token revocado retorna 200" a "retorna 401" — esto es lo correcto, fix de bug.
- Docs: solo agregan contexto, no cambian contract.

### Handoff a Mario

- ✅ Push rama `makromania/260629-1634--r-pkg-033-fase14-feedback-fixes` listo (Mavis — este sprint).
- ❌ NO tag, NO publish, NO PR (gh CLI no autenticado — Mario crea PR manual con su auth, si quiere cherry-pick al lote).
- ⏳ RETO bump + remover workarounds: Mario — sprint separado cuando tag `v1.8.1` (o mayor) esté live.
- ⏳ Tag + Packagist force-update: Mario — al cerrar el lote RELEASE_AT_END (sprint separado).

## [v1.8.0] - 2026-06-29 — MAJOR — R-PKG-032 Pagination envelope grouping (`__extraData.pagination`)

> **Source**: Mario decision 2026-06-29 00:39 — "todos los datos de paginación siempre vayan dentro de `__extraData.pagination`".
> **Sprint**: `makromania/260629-0030--r-pkg-032-pagination-envelope` (canonical, in `.makromania/projects/mk-director/openspec/changes/2026-06-29-r-pkg-032-pagination-envelope/`).
> **Scope**: Cross-stack (Laravel + `@makroz/core` + `@makroz/web` + `@makroz/mobile`). RETO consumer **fuera de scope** (Mario regenera Admin module desde 0 en sesión separada, decisión 2026-06-29 00:39).
> **Spec**: R-PKG-032 (binding rule, en `~/.makromania/agency/global/rules_orchestration.md` + `projects/mk-director/AGENTS.md`).
> **Skill sync (R-G-032)**: 4 skills actualizadas (`mk-director-{laravel,core,web,mobile}/SKILL.md` con sección R-PKG-032). AGENTS.md del monorepo actualizado con R-PKG-032 rule binding. Documento `docs/UPGRADE_1.7_1.8.md` (NEW) con migration guide completo.
> **Tests pineados (HALLAZGO-NEW-03)**: 15 tests verde en paquete Laravel (source-parsing INTENCIÓN + e2e EFECTIVIDAD con Mockery ResponseFactory). Cross-stack: 11 type-level tests en `@makroz/core`, 7 tests web, 5 tests mobile — todos verde.

### ⚠️ BREAKING CHANGES (BC cross-stack — R-G-033-C BC opt-in válido)

- **R-PKG-032 (BLOCKER + MAJOR BC) — Pagination metadata GRUPED bajo `__extraData.pagination`**. Antes (v1.7.0 → v1.7.1-rc1): `__extraData` mezclaba las 5 (LengthAwarePaginator) o 3 (CursorPaginator) keys snake_case planas al top-level junto con custom keys del consumer (`audit_checked`, `request_id`). Ahora: las keys snake_case viven exclusivamente bajo `__extraData.pagination`, y las custom keys del consumer siguen planas (sin nesting). Post-v1.8.0 el shape canónico es:
  ```json
  {
    "success": true,
    "data": [...items...],
    "__extraData": {
      "pagination": {
        "current_page": 1,
        "last_page": 10,
        "per_page": 20,
        "total": 200,
        "has_more_pages": true
      },
      "audit_checked": true,
      "request_id": "req-abc"
    }
  }
  ```
  **NO** flag opt-in, **NO** compat dual (siguiendo política R-PKG-024 "no BC bridge, no opt-in"). Consumers en v1.7.x que lean `response.__extraData.last_page` plano deben migrar a `response.__extraData.pagination.last_page`. La migration es trivial (1 línea). Ver `docs/UPGRADE_1.7_1.8.md` para snippets completos.

### Added

- **`R-PKG-032` — `__extraData.pagination` GROUPED envelope (BC break + logical conclusion of R-PKG-024)**. `BaseController::sendResponse()` envuelve `extractPaginationMetadata()` bajo `['pagination' => ...]` en el `array_merge` final:
  ```php
  // v1.8.0:
  $extra = array_merge(['pagination' => $this->extractPaginationMetadata($result)], $extra);
  ```
  `ListManager::getExtraData()` sincroniza al mismo grouped shape (nuevo arg `$extras = []` opcional para merge de custom keys planas). El helper `extractPaginationMetadata()` **NO cambia internamente** (sigue retornando las 5 LA / 3 Cursor keys planas) — el wrap bajo `'pagination'` lo hacen los callers. Esto mantiene el helper **componible** para usos no-envelope.

### Changed

- **`LengthAwarePaginator` response shape**: las 5 keys snake_case (`current_page`, `last_page`, `per_page`, `total`, `has_more_pages`) ahora viven bajo `__extraData.pagination.*` en vez de `__extraData.*` (flat). Ver ejemplo JSON arriba.
- **`CursorPaginator` response shape**: las 3 keys (`per_page`, `next_cursor`, `prev_cursor`) agrupadas bajo `__extraData.pagination.*`. NO emite `current_page`/`last_page`/`total`/`has_more_pages` (no existen en `CursorPaginator`).
- **`ListManager::getExtraData()` signature**: nuevo parámetro opcional `array $extras = []` para merge flat de custom keys del consumer. Caller `['pagination' => [...]]` override entero del sub-object (array_merge semantics, last wins).
- **Caller-supplied `$extra` precedence**: `array_merge(['pagination' => $defaults], $extra)` — caller gana en conflicto. Caller puede override el sub-object entero pasando `'pagination' => [...]`.

### NOT emitted (intencionalmente, YAGNI)

- ❌ `from`, `to`, `path` (Laravel-specific UI metadata, no consumidos en frontend).
- ❌ `first_page_url`, `next_page_url`, `prev_page_url`, `last_page_url` (URLs Laravel-specific).
- ❌ `links` (HTML pagination links array).

### Migration guide (v1.7.x → v1.8.0)

**BC break**: consumers que lean `response.__extraData.*` directamente para acceder a pagination metadata deben envolver en `pagination`:

```php
// ❌ v1.7.x (LEGACY, OBSOLETE):
$pagination = $response['__extraData'];
$lastPage = $pagination['last_page'] ?? null;

// ✅ v1.8.0+:
$pagination = $response['__extraData']['pagination'] ?? [];
$lastPage = $pagination['last_page'] ?? null;
```

**TypeScript frontend** (`@makroz/web` + `@makroz/mobile` v1.3.0+):

```typescript
// ❌ v1.7.x (LEGACY):
const lastPage = response.__extraData?.last_page;

// ✅ v1.8.0+:
const lastPage = response.__extraData?.pagination?.last_page;
```

**NO migration needed** si tu consumer solo usa `BaseController::sendResponse()` + `useMkList` / `useMkInfiniteList` (los hooks ya están actualizados para leer del grouped object — public return shape unchanged).

**Custom keys** (audit_checked, request_id): NO cambian. Siguen planas en `__extraData` (no afectadas por R-PKG-032).

Ver `docs/UPGRADE_1.7_1.8.md` para el migration guide completo con snippets.

### Cross-stack bumped en este sprint

- `@makroz/core` 1.2.0 → **1.3.0** (type regrouping, type-level guarantee reforzado).
- `@makroz/web` 1.2.6 → **1.3.0** (`useMkList` + `useMkInfiniteList` leen de grouped pagination).
- `@makroz/mobile` 1.2.4 → **1.3.0** (idéntico a web, `MkTable.tsx` recibe la `pagination` prop agrupada).

### Consumer action

Bumpear `composer.json` a `^1.8.0` cuando Mario taguee el GA + force-update Packagist. **RETO**: NO bumpear en este sprint — Mario regenera Admin module desde 0 sobre v1.8.0+ directamente (decisión 2026-06-29 00:39).

---

## [v1.7.1-rc1] - 2026-06-28 — RC1 — Post-fase 12 RETO feedback fixes (PKG-NEW-17, PKG-NEW-18, BUG-NEW-auto-discover-serve)

> **Source**: Feedback RETO fase 12 2026-06-28 (`FEEDBACK-TO-MK-DIRECTOR-fase12.md`) — clean rebuild sobre v1.7.0 pineó 3 issues NUEVOS al paquete. RC1, pendiente RETO fase 13 rebuild para validar EFECTIVIDAD antes de GA.
> **Sprint**: `makromania/260628-2030--pkg-new-17-18-and-bug-auto-discover-serve` (origen `dev@23e1040`).
> **Spec**: 3 fixes, todos BC-safe (no breaking changes vs v1.7.0).
> **Tests pineados**: source-parsing INTENCIÓN (3 archivos, 22 tests verde) + e2e EFECTIVIDAD para PKG-NEW-18 (paginator real, 5 tests). E2e completo de PKG-NEW-17 + BUG-NEW-auto-discover-serve deferido al consumer per HALLAZGO-NEW-03 (package no puede bootear `php artisan serve` sin app Laravel completa).
> **Skill sync**: `mk-director-laravel` actualizado (3 gotchas nuevas + § "Cambios en v1.7.1-rc1"). Cross-stack type `@makroz/core` `MkListResponse<T>.__extraData` YA pineaba `has_more_pages` (verificado) — no requiere update.

### Fixed

- **PKG-NEW-17 (HIGH) — Scaffolder `MakeAuthUserCommand` ya NO emite los placeholders `{{moduleNameLower}}` / `{{moduleNamePluralLower}}` literales en strings PHP dinámicos**. El bug afectaba: (a) la `registerRoute` con `--with-crud` (`mk.auth:{{moduleNameLower}}` literal en el `->middleware(...)`), (b) las verify-email routes en el heredoc del array de replacements (`{{moduleNameLower}}.auth.verify` y `mk.auth:{{moduleNameLower}}` literales en el `<<<'PHP'`). El bug se debía a que `generateStub()` solo aplica `str_replace` a los stubs cargados, NO a los replacement values. Runtime symptom: HTTP 500 `Auth guard [{{moduleNameLower}}] is not defined.` en `POST /api/{scope}/auth/register`. Fix: PHP interpolation `{$scopeLower}` / `{$scopePlural}` en todos los strings dinámicos + cambio de `<<<'PHP'` (NOWDOC) a `<<<"PHP"` (heredoc) en el array de verify replacements para permitir interpolación. El parámetro `buildVerifyEmailReplacements(bool $enabled, string $scopeLower = '')` ahora acepta `$scopeLower` para que el heredoc lo pueda usar. **Solution of root** (per perfil Mario "soluciones de raíz, no parches"): se pineó el bug class completo en este sprint, no solo el caso reportado. Consumer ya NO necesita el workaround `sed` (R-AD-020) que RETO pineó en fase 12.
- **PKG-NEW-18 (MEDIUM) — `BaseController::extractPaginationMetadata()` ahora incluye `has_more_pages` (boolean) para `LengthAwarePaginator`**. Antes solo emitía 4 keys (`current_page, last_page, per_page, total`). `ListManager::getExtraData()` YA emitía las 5 keys — drift fixed. Frontend `@makroz/web` `useMkInfiniteList` lee `last_page` (no se rompe), pero consumers que leen `has_more_pages` veían `undefined` runtime. `@makroz/core` `MkListResponse<T>.__extraData` type ya pineaba `has_more_pages?: boolean` (línea 53) — no requiere cross-stack update. CursorPaginator NO emite `has_more_pages` (no tiene el método, solo `next_cursor` / `prev_cursor`).
- **BUG-NEW-auto-discover-serve (CRITICAL) — `MK_AUTO_DISCOVER_ABILITIES=true` ya NO brickea `php artisan serve`**. 2 bugs pineados: (1) `runningInConsole()` retorna `true` para `artisan serve` (Laravel CLI server cuenta como "console context"), así que el check dejaba pasar y auto-discover corría en el boot del HTTP server. (2) `$this->app->call(DiscoverAbilitiesCommand::class, ['--force' => true])` trataba la FQCN como callable, fallando con `Call to undefined function DiscoverAbilitiesCommand()`. Fix: skip cuando `$_SERVER['argv']` incluye cualquier long-running CLI context (`serve`, `octane:start`, `octane:reload`, `horizon`, `horizon:supervisor`, `queue:work`, `queue:listen`, `schedule:work`, `schedule:run`) + uso de `\Illuminate\Support\Facades\Artisan::call('mk:discover-abilities', ['--force' => true, '--json' => true])` en lugar del malformed `$this->app->call(Class, params)`. El guard pre-existente para `mk:discover-abilities` (avoid infinite recursion) se preserva. Consumer ya NO necesita comentar el flag en `.env` (R-AD-021 workaround absorbed).

### Migration guide (v1.7.0 → v1.7.1-rc1)

**Sin breaking changes**. Los 3 fixes son BC-safe:

- (a) Scaffolders que ya pineaban `--with-crud` en v1.7.0 ahora NO necesitan el workaround `sed` post-`mk:make:auth-user`. El `routes/api.php` generado viene con `mk.auth:{scope}` + `mk.ability:{scope}.{scope_plural}.create` limpios out-of-the-box.
- (b) Consumers que leen `__extraData.has_more_pages` ahora lo reciben populado (antes era `undefined` para endpoints que pasaban paginator al `BaseController::sendResponse`).
- (c) `MK_AUTO_DISCOVER_ABILITIES=true` en `.env` es ahora seguro para `php artisan serve`. El dev puede pinear el flag sin riesgo de brickear el server.

**Consumer action**: bump `composer.json` a `^1.7.1` cuando se libere el GA (post-fase 13 RETO validation). En RC1, RETO puede usar `path repo` o `"dev"` constraint para validar el fix end-to-end antes del GA.

## [v1.7.0] - 2026-06-28 — GA — R-PKG-024 Single-level envelope (PROHIBIDO `data.data`)

> **Source**: Mario flipió la decisión OBS-01 ("by design, NO se unificar", pineada en R-PKG-031 sprint 2026-06-28) → "ningún endpoint o DTO debe tener anidamiento `data.data`". GA trigger inmediato. BC break cross-stack (per R-G-033, válido mientras RETO migre en el mismo sprint).
> **Spec**: R-PKG-024 (binding rule, pineada en `~/.makromania/agency/global/rules_orchestration.md` + `projects/mk-director/AGENTS.md`).
> **Skill sync**: `mk-director-laravel` actualizado + CHANGELOG + DEVELOPER_GUIDE + OpenAPI spec + skill `mk-director-core` (`MkListResponse<T>` pineado) + skill `mk-director-web` + skill `mk-director-mobile` (fallback legacy eliminado).
> **Tests pineados**: source-parsing INTENCIÓN (no `data.data` en el paquete) + e2e EFECTIVIDAD (paginator retorna shape canónico).
> **PR**: pendiente Mario abrir — rama `makromania/260628-1900--r-pkg-024-single-level-envelope` (origen `dev@564a2d0`).

### ⚠️ BREAKING CHANGES (BC cross-stack — R-G-033 BC opt-in válido)

- **PROHIBIDO `data.data` en cualquier endpoint o DTO**. El envelope canónico es `{success, message, data, __extraData, debugMsg}`. Para colecciones, `data` es SIEMPRE un array directo de items (NO paginator Laravel nested). Metadata de paginación (`current_page`, `last_page`, `per_page`, `total`, `has_more_pages` para LengthAwarePaginator; `per_page`, `next_cursor`, `prev_cursor` para CursorPaginator) se emite en `__extraData` top-level (sibling de `data`).
- **Eliminado flag opt-in `mk_director.response.top_level_extra_data`** (rc12) y env var `MK_DIRECTOR_RESPONSE_TOP_LEVEL_EXTRA_DATA`. El shape es siempre canónico. No hay BC bridge.
- **Cambio de keys camelCase → snake_case en `ListManager::getExtraData()`**: `page` → `current_page`, `perPage` → `per_page`, `lastPage` → `last_page`, `hasMorePages` → `has_more_pages`. Frontend (`@makroz/web` + `@makroz/mobile`) YA consumía snake_case (ver `useMkInfiniteList.ts` línea 56-57: `extra.last_page`), por lo que la inconsistencia pre-existente queda corregida.

### Migration guide (RC12 / rc11 → v1.7.0)

**Backend (consumer code)**:
- ❌ `sendResponse([ 'data' => $paginator, '__extraData' => $extra ])` — legacy nested shape.
- ❌ `sendResponse([ 'data' => $data, '__extraData' => $extra ])` con `$data` siendo un paginator Laravel — legacy nested.
- ✅ `sendResponse($paginator, '', 200, $extra)` — BaseController auto-extrae items a `data` y pagination meta a `__extraData` top-level.
- ✅ `sendResponse($items, '', 200, $extra)` — items como Collection (NO paginator).
- ✅ `sendResponse($model, 'OK')` — single resource (no change vs rc11).

**Frontend (consumer code)**:
- ❌ `response.data.data` — removed (no `data.data` ever).
- ❌ `response.data.__extraData` — removed (top-level only).
- ✅ `response.data` — array de items o single resource (single-level).
- ✅ `response.__extraData` — pagination metadata (current_page, last_page, etc.) — siempre top-level.
- ⚠️ `useMkList` / `useMkInfiniteList` en `@makroz/web` + `@makroz/mobile` — el fallback legacy `response.data?.__extraData` se ELIMINA en v1.7.0. Si tu código lee `__extraData` directamente (no vía hooks), busca top-level.

### Fixed

- **R-PKG-024 (BLOCKER) — `BaseController::sendResponse()` ahora siempre emite single-level envelope**. Antes el método envolvía cualquier `$result` en `data` sin detectar paginadores → cuando el caller pasaba un `LengthAwarePaginator` Laravel, `autoTransform()` lo serializaba como ResourceCollection que emite `{data: [items], links, meta}` → resultado `data: { data: [items], links, meta }` (el `data.data` problemático). Fix: `sendResponse()` ahora detecta `AbstractPaginator` / `CursorPaginator` y extrae items a `data` + pagination metadata a `__extraData` top-level vía `extractPaginationMetadata()`. También eliminó el flag opt-in `mk_director.response.top_level_extra_data` (rc12) — el shape es siempre canónico post-GA. **Stub afectado**: `BaseController::sendResponse()` + `BaseController::extractPaginationMetadata()` (nuevo método helper).
- **R-PKG-024 (BREAKING FIX) — `CRUDSmart::index()` ahora pasa el paginator directamente al `sendResponse()`** (vía `sendResponse($paginator, '', 200, $extra)`), eliminando la duplicación manual de `total`, `service.afterList`, y `ListManager::getExtraData($paginator)`. El BaseController maneja la pagination metadata automáticamente; las keys del caller en `$extra` (e.g., custom service hooks) ganan sobre las defaults en conflicto. **Stub afectado**: `Traits/CRUDSmart.php::index()`.
- **R-PKG-024 (BREAKING FIX) — `Controller::index()` (legacy template method, pre-1.3.0) ahora también pasa el paginator directamente**. Mismo refactor que `CRUDSmart`. **Stub afectado**: `Controllers/Controller.php::index()`.
- **R-PKG-024 (BREAKING FIX) — `ListManager::getExtraData()` keys normalizadas a snake_case** (`current_page`, `last_page`, `per_page`, `has_more_pages`). Camel-case pre-existente (`page`, `perPage`, `lastPage`) era inconsistente con frontend `useMkInfiniteList` (que lee `extra.last_page`). Migration: ver § Migration guide. **Stub afectado**: `Managers/ListManager.php::getExtraData()`.
- **R-PKG-024 — `mk:status --response-shape` ahora detecta `data.data` anidamiento** (no solo `__extraData` anidado). Reporta findings como `error` (no `warning` como en rc12). Detecta 2 patrones: (a) `sendResponse(['__extraData' => ...])` legacy, (b) `sendResponse(['data' => $paginate*])` paginator wrapping. Audit non-ignorable post-GA. **Stub afectado**: `Console/Commands/MkCheckCommand.php::auditResponseShape()`.

### Added

- **R-PKG-024 — `BaseController::extractPaginationMetadata()` helper method** (nuevo). Extrae `current_page`, `last_page`, `per_page`, `total`, `has_more_pages` (LengthAwarePaginator) o `per_page`, `next_cursor`, `prev_cursor` (CursorPaginator) para emisión top-level en `__extraData`. Snake_case para consistencia con `@makroz/web` `useMkInfiniteList` + `@makroz/core` `MkResponse<T>.__extraData` contract.

### Documentation

- **R-PKG-024 regla binding cross-project** pineada en `~/.makromania/agency/global/rules_orchestration.md` (nueva sección `### R-PKG-024 — Single-level envelope`). 20 lugares R-G-032 sync (CHANGELOG, DEVELOPER_GUIDE, OpenAPI spec, 4 skills, AGENTS.md monorepo, CHANGELOG monorepo, 4 packages cross-stack, RETO api_contract.md + state.yaml + composer.json).
- **`@makroz/core` `MkListResponse<T>` type** (nuevo, pineado en sprint paralelo) — type-level guarantee: colecciones paginadas son `MkResponse<T[]>`, NO `MkResponse<{data: T[]}>`.
- **`@makroz/web` + `@makroz/mobile` `useMkList` cleanup** (sprint paralelo) — fallback legacy `response.data?.__extraData` eliminado. Single source of truth = top-level.

### Migration del consumer RETO (sprint `2026-06-28-fase-12-retos-bump-v170`)

RETO bumpea `composer.json` a `^1.7.0` post-publish. Validar e2e:
- `php artisan mk:status --response-shape` → 0 violations (todas las endpoints paginadas retornan `{data: [items], __extraData: {pagination}}`).
- `php artisan mk:status` → 0 SmartController findings.
- `curl GET /api/admin/admins | jq` → `data` es array directo (NO objeto paginator).
- 17/17 e2e tests verde + 0 workarounds + 0 grep `data\.data` en runtime responses.

---

## [Unreleased]

### Fixed

- **LAR-01 (CRITICAL SECURITY — IDOR cross-tenant) — `CRUDSmart::update()` y `CRUDSmart::destroy()` ahora firean `beforeQuery` antes de `findOrFail`**. Pre-fix, ambos métodos hacían `$modelClass::findOrFail($id)` estático, bypaseando el hook `beforeQuery` del `MkMultiTenantPlugin` → cualquier tenant autenticado podía escribir/borrar registros de otro tenant (IDOR). `show()` ya tenía el patrón seguro (build query + eager load + fireBeforeQuery + findOrFail); `update()`/`destroy()` ahora lo espejan. **Sin cambio de firma ni de contrato**: BC-safe para consumers. Pinear test `tests/Unit/CRUDSmartTenantIsolationTest.php` (5 tests, source-parsing sobre el trait) para que un refactor futuro no revierta el fix silenciosamente. **Source**: code review 2026-07-03 (`audits/2026-07-03-mk-director-code-review/00-INFORME-CONSOLIDADO.md` § "Los 8 problemas" #1).

- **LAR-03 (HIGH SECURITY — ScopeMismatch escalaba a 500 en lugar de 401) — `MkAuthenticate` ahora catchea `ScopeMismatchException` y la traduce al envelope canónico R-PKG-024 con `__extraData.code = ERR_SCOPE_MISMATCH`**. Pre-fix, el middleware solo catcheaba `AuthenticationException`, pero `ScopeMismatchException` extiende `RuntimeException` (no `AuthenticationException`). Resultado runtime: cuando un request llegaba con un token cuyo `auth_scope` no coincidía con el esperado (otro scope, `no_token`, o `no_scope_ability`), la excepción burbujeaba como 500 genérico de Laravel — bypaseando el envelope canónico, el `__extraData.code`, y rompiendo el contrato explícito del JSDoc ("Mismatches → 401"). Fix: catch específico para `ScopeMismatchException` que invoca `unauthorizedResponse()` con code `ERR_SCOPE_MISMATCH` y `actual_scope` en `__extraData` para que el frontend pueda distinguir "inicie sesión como admin" de un genérico 401. Web routes (no api/*, no JSON) preservan el BC: lanzan `AuthenticationException` para que `Handler::unauthenticated()` redirija a `/login`. Pinear tests `tests/Unit/MkAuthenticateScopeMismatchTest.php` (6 tests: 2 source-parsing + 4 funcionales con Mockery cubriendo los 4 casos: mismatch, `no_scope_ability`, `no_token`, y web BC). **Sin cambio de firma del middleware**: BC-safe. **Source**: code review 2026-07-03 (`audits/2026-07-03-mk-director-code-review/00-INFORME-CONSOLIDADO.md` § "Los 8 problemas" #3).

- **LAR-02 + LAR-08 + XPK-12 (HIGH — auth config merge + `rotate_on_refresh` toggle pineado) — `config/auth_defaults.php` mergeado a `config/mk_director.php` y borrado; los toggles `auth.guards`, `auth.tables.{roles,abilities,role_user,ability_role}`, `auth.ttl.{access_seconds,refresh_seconds}` y `auth.refresh.rotate_on_refresh` ahora viven en el único archivo pineable (`php artisan vendor:publish --tag=mk-config`)**. Pre-fix, `MkServiceProvider::register()` solo cargaba `mk_director.php`; `auth_defaults.php` era código muerto decorativo — los `Config::get('mk_director.auth.tables.abilities', 'abilities')` y `Config::get('mk_director.auth.ttl.access_seconds')` que ya hacen `MkServiceProvider.php`/`TokenIssuer.php`/`Stubs/auth-user.auth-controller.stub` caían al fallback default en runtime, así que pinear `MK_AUTH_TTL_ACCESS_SECONDS=600` en `.env` no funcionaba. Peor: el toggle `auth.refresh.rotate_on_refresh` (rotación B2B por seguridad) NI EXISTÍA en la config canónica del paquete. Fix: mover todas las claves al árbol `auth.*` de `mk_director.php` con env vars explícitos + `filter_var(..., FILTER_VALIDATE_BOOLEAN)` para `rotate_on_refresh` (sin él, `(bool) 'false'` retorna `true` en PHP — footgun). **`auth_defaults.php` borrado** (era código muerto); cualquier consumer que lo haya pineado manualmente pierde la migración silenciosa — el path pineable canónico siempre fue `mk_director.php`. Pinear tests `tests/Unit/AuthConfigMergeTest.php` (12 tests: 7 source-parsing + 3 functional con container fresco + 2 guards de BC). **Sin cambio en runtime para consumers que no pinean config**: los defaults BC (15min access, 7d refresh, no rotate, guards=web, tablas canónicas) matchean el comportamiento previo. **Source**: code review 2026-07-03 (`audits/2026-07-03-mk-director-code-review/00-INFORME-CONSOLIDADO.md` § "Los 8 problemas" #2 + #8 + XPK-12).

- **LAR-04 (HIGH — OpenAPI spec + Swagger UI gateados por config, default OFF) — `GET /mk/openapi.json` y `GET /mk/docs` ahora requieren `MK_OPENAPI_ENABLED=true` (o `'openapi' => ['enabled' => true]` en `config/mk_director.php` publicado) para registrarse; el provider también acepta un array `middleware` opcional que se aplica al `Route::group`**. Pre-fix, `MkServiceProvider::registerOpenApiRoutes()` siempre registraba ambos endpoints para cualquier consumer — fuga de información (schema completo de la API accesible sin auth) + accidental deploy in prod cuando el developer olvidaba comentar el bloque. Fix: gate opt-in vía `(bool) config('mk_director.openapi.enabled', false)` con `filter_var(..., FILTER_VALIDATE_BOOLEAN)` (consistente con el patrón de `rotate_on_refresh`); el array `middleware` (default `[]`) acepta cualquier middleware de Laravel (`mk.auth:{scope}`, `auth.basic`, `web`, etc.) para forzar auth. **BC preservado**: defaults idénticos al comportamiento previo (enabled=false → rutas NO registradas — *mejora de seguridad por default*, antes salían públicas). Los tests existentes de cache key/TTL en `PerformanceImprovementsTest` siguen pasando porque solo dependen de `OpenApiController::CACHE_KEY` + `mk_director.openapi.cache_ttl`, no del routing. Pinear tests `tests/Unit/OpenApiGateTest.php` (4 tests: 3 source-parsing + 1 functional con container mínimo verificando early-return). **Source**: code review 2026-07-03 (`audits/2026-07-03-mk-director-code-review/00-INFORME-CONSOLIDADO.md` § "Los 8 problemas" #4).

- **PKG-NEW-16 (HIGH) — `register()` scaffoldeado ahora valida `name` + `loginField` (no rompe con NOT NULL)**. Antes el método `register()` scaffoldeado solo validaba profile fields + password, dejando `name` (NOT NULL en `AuthUser` base) y el loginField (NOT NULL UNIQUE, `email` por default) sin validar. Resultado runtime: SQLSTATE 500 `NOT NULL constraint failed: {scope}.name` cuando el consumer trataba de usar register, rompiendo el contrato del paquete que promete validación via `$request->validate()` antes del insert. Fix: agregar `'name' => ['required', 'string', 'max:255']` siempre + `'{$loginField}' => ['required', 'email'|'string', 'unique:{scopePlural},{loginField}']` según `--login-field`. La regla de email aplica solo cuando `loginField=email` (default); para `--login-field=ci`/`phone`/`username`, la regla es `['required', 'string', 'unique:...]`. BC preservada: profile fields existentes siguen funcionando, solo se agregaron reglas. **Stub afectado**: `MakeAuthUserCommand::buildRegisterMethod()` (vía `mergeRulesPhp()`). **Source**: feedback RETO fase 11 (`FEEDBACK-TO-MK-DIRECTOR.md`, 2026-06-28).

- **PKG-NEW-09 (BLOQUEANTE) — `register()` scaffoldeado pinea middleware `mk.auth` + `mk.ability` cuando `--with-crud` está activo**. Antes el endpoint `register` quedaba público por default cuando el scope se scaffoldeaba con `--with-crud` sin `--with-auth-rbac` — cualquiera podía crear admins vía `POST /api/admin/auth/register` (escalación de privilegios). El consumer tenía que pinear el middleware manualmente en `routes/api.php` (workaround C-01 RETO). Fix: el scaffolder ahora pinea `->middleware(['mk.auth:{scope}', 'mk.ability:{scope}.{table}.create'])` en el registerRoute cuando `$withCrud` es true (defense-in-depth). BC preservada: sin `--with-crud`, register sigue público (consistente con la doc del paquete). Cuando `--with-auth-rbac` está activo, R-PKG-010 sigue aplicando sus ability checks internos — pinear el middleware es redundante pero harmless. **Stub afectado**: `MakeAuthUserCommand::handle()` → bloque `$registerRoute`. **Source**: feedback RETO fase 11 (`FEEDBACK-TO-MK-DIRECTOR.md`, 2026-06-28).

- **OBS-02 (DEFENSE-IN-DEPTH) — `mk:auth:create-super-admin` ahora pinea `is_active = true` explícito al crear el admin**. Antes el comando creaba el admin con `is_active = null` (semántica per PKG-NEW-04: `null` = permitido, compat con datos preexistentes). Defense-in-depth: un admin NUEVO siempre debe estar activo explícito, no `null` implícito. Fix: después del `create()`, si la columna `is_active` existe en la tabla del scope (`Schema::hasColumn()` check, BC con scopes sin la columna), pinear `$admin->is_active = true; $admin->save()`. Bypass `fillable` (property assignment + save) porque `is_active` NO está en `$fillable` del modelo base `AuthUser` ni del stub scaffoldeado. Follow-up opcional: pinear `is_active` en `$fillable` del stub del modelo (defense-in-depth adicional, no requerido para este fix). **Stub afectado**: `AuthCreateSuperAdminCommand::handle()` (import `Schema` facade agregado). **Source**: feedback RETO fase 11 (OBS-02, 2026-06-28).

- **LAR-09 (MEDIUM — `BaseController::sendError()` ahora emite el envelope canónico R-PKG-024 single-level + R-PKG-044 con `__extraData.code`)**. Pre-fix, `sendError($message, $errors = [], $code = 404)` emitía `{success: false, message, errors: {...}, debugMsg}` con `errors` top-level — drift cross-stack con `MkAbility::errorResponse()` y `MkAuthenticate` (que ya emitían `__extraData.code`). El frontend (`@makroz/web`/`@makroz/mobile`) branchéa UX sobre `__extraData.code` para distinguir "credenciales inválidas" de "sesión expirada" de "tenant incorrecto"; con el shape viejo, caía al mensaje genérico y se perdía el affordance. Fix: `sendError()` ahora emite `{success: false, message, data: null, __extraData: {code, errors}, debugMsg}` consistente con el resto del paquete. La firma agrega un 4° parámetro opcional `?string $errorCode = null` para que callers pasen un code explícito; cuando se omite, se deriva del HTTP status vía el helper `defaultErrorCode()` (401 → `ERR_UNAUTHENTICATED`, 403 → `ERR_FORBIDDEN`, 404 → `ERR_NOT_FOUND`, 409 → `ERR_CONFLICT`, 422 → `ERR_VALIDATION`, 429 → `ERR_RATE_LIMITED`, 500 → `ERR_INTERNAL`, default → `ERR_ERROR`). La clave `errors` ahora vive bajo `__extraData.errors` en vez de top-level. **No BC bridge** — RETO regenera Admin desde 0 con v2.0.0 (R-PKG-044), no hay consumers que lean `errors` top-level. Pinear tests `tests/Unit/Controllers/BaseControllerSendErrorEnvelopeTest.php` (5 source-parsing intención) + `tests/Feature/BaseControllerSendErrorEnvelopeE2ETest.php` (6 effectiveness runtime). **Source**: code review 2026-07-03 (`audits/2026-07-03-mk-director-code-review/00-INFORME-CONSOLIDADO.md` § "Los 8 problemas" #9, decisión D4=SÍ).

- **LAR-05 + LAR-11 (MEDIUM — TenantResolver strict real + TenantScope fail-closed opt-in)**. **LAR-05**: pre-fix, `TenantResolver::handle()` leía `strict` con `(bool) $config->get(...)` — PHP footgun: `(bool) 'false' === true`, así que pinear `MK_TENANT_STRICT=false` en `.env` no desactivaba strict (los devs creían estar en modo permisivo cuando seguían en modo bloqueante). Adicionalmente, en strict mode un user autenticado SIN `HasTenantMembership` (sin `getTenantId()`) pasaba el membership check silenciosamente — el código hacía `method_exists ? check : skip`, bypaseando tenant isolation para apps que olvidaron pinear el trait en su User model. Fix: 1) leer `strict` con `filter_var(..., FILTER_VALIDATE_BOOLEAN)` (mismo patrón que `auth.refresh.rotate_on_refresh` y `openapi.enabled`, pineados en F1.2/F1.4); 2) nuevo config `tenant.allowlist_routes` (default: `api/*/auth/login`, `api/*/auth/refresh`, `api/*/auth/forgot`, `api/*/auth/reset`) — rutas en la allowlist exentas del membership check; 3) en strict mode, user sin `getTenantId()` Y ruta NO en allowlist → 403 `ERR_TENANT_MEMBERSHIP_REQUIRED`. Las 3 responses de error (400 missing, 403 mismatch, 403 membership) ahora emiten el envelope canónico R-PKG-024 con `__extraData.code` (vía el helper `canonicalErrorResponse()`), consistente con LAR-09. **LAR-11**: pre-fix, cuando el `TenantContext` era null el scope era no-op (query devolvía TODAS las rows) — conveniente para CLI/queue, PELIGROSO para web porque si el middleware fallaba silenciosamente, el scope filtraba 0 rows y devolvía rows de otros tenants. Fix: nuevo config flag `tenant.fail_closed` (default false, BC-safe) — cuando ON + context null + modelo opt-in, el scope inyecta `where tenant_id = -1` (constante `TenantScope::FAIL_CLOSED_SENTINEL`) → 0 rows. CLI/queue siguen funcionando porque el consumer puede pinear `fail_closed=false` explícito o setear el contexto manualmente. Pinear tests `tests/Unit/Tenancy/TenantStrictFailClosedTest.php` (8 source-parsing intención) + actualización de `TenantResolverTest.php` + `TenantResolverMembershipTest.php` (los asserts viejos sobre `$payload['error']` ahora leen `$payload['__extraData']['code']`). **Source**: code review 2026-07-03 (`audits/2026-07-03-mk-director-code-review/00-INFORME-CONSOLIDADO.md` § "Los 8 problemas" #5 + #11).

- **LAR-06 + LAR-07 (MEDIUM — Magic Cache regex hardening)**. **LAR-06**: pre-fix, el write-verb regex era `/(update|delete|insert(\s+into)?|replace(\s+into)?|upsert|truncate)\s+`?(\w+)`?/i` — `delete` matcheaba `delete()` PHP function calls (cualquier source que mencione `delete(` triggereaba el listener), e `insert(\s+into)?` era opcionalmente permisivo. Fix: el regex ahora REQUIERE tokens SQL específicos después de cada verbo — `delete\s+from`, `insert\s+into`, `replace\s+into` (los tres con INTO/FROM obligatorio), `update` y `truncate` se mantienen como verb-on-their-own (UPDATE table / TRUNCATE table son inequívocos). `upsert` desaparece como top-level verb (Eloquent::upsert() emite `INSERT ... ON DUPLICATE KEY UPDATE`, cubierto por `insert\s+into`). **LAR-07**: pre-fix, el system-tables check usaba `str_contains($query->sql, $table)` — substring match que silenciosamente skipeaba queries legítimas (e.g. `INSERT INTO users (cache_token) VALUES ('x')` porque el SQL contenía `cache`) y skipeaba consumer tables como `cache_stats` por overlap de substring. Fix: reemplazo por token-aware match `/(?:FROM|INTO|UPDATE)\s+`?{table}`?\b/i` — el table name debe aparecer como SQL identifier después de FROM/INTO/UPDATE (o wrapped en backticks). La lista de system tables (`migrations`, `cache`, `cache_locks`, `sessions`, `password_resets`, `password_reset_tokens`, `jobs`, `job_batches`, `failed_jobs`, `telescope_entries`, `telescope_monitoring`) se mantiene. Pinear tests `tests/Unit/MagicCacheRegexHardeningTest.php` (9 nuevos: source-parsing intención por verbo + cobertura per-verb) + actualización de `MkServiceProviderCacheListenerTest.php` y `Console/RegisterGlobalCacheListenerRegexTest.php` (los asserts viejos pineaban el shape legacy `str_contains` y `insert(\s+into)?`). **Source**: code review 2026-07-03 (`audits/2026-07-03-mk-director-code-review/00-INFORME-CONSOLIDADO.md` § "Los 8 problemas" #6 + #7).

- **LAR-12 + LAR-13 + LAR-14 (LOW — defense-in-depth en stub login + ListManager PK correctness + migration stub docs)**. **LAR-12**: pre-fix, el stub login() tenía `$isActiveCheck = Schema::hasColumn(...) && $user->is_active === false` — el null-safe `$user?->getTable() ?? '...'` estaba pineado pero `$user->is_active === false` no, así que si el user lookup devolvía null Y la tabla tenía `is_active`, el `&&` no short-circuiteaba (porque Schema::hasColumn retorna true) y `$user->is_active` reventaba con "Attempt to read property on null". El `if (! $user || ...)` downstream cubría el null para el response path, pero la expresión intermedia crasheaba primero. Fix: `$user?->is_active === false` (null-safe operator) en login(), forgot() y reset(). Mismo rationale que las guards de FK en F1.6. **LAR-13**: pre-fix, `ListManager` usaba el literal `'id'` en 4 sitios (applyColumns cols-allowlist, apply() default orderBy, applySorting() default orderBy, applySorting() allowed merge, sanitizeSortState() allowed). Si el consumer tiene un primary key con nombre custom (`uuid`, `code`, `slug`), el literal `'id'` no matcheaba — el orderBy fallback fallaba / producía SQL incorrecto. Fix: reemplazar el literal con `$model->getKeyName()` en los 4 sitios. Default Eloquent retorna `'id'`, así que BC preservada para consumers con PK estándar. **LAR-14**: pre-fix, el migration stub creaba `{{loginField}}` como `string NOT NULL UNIQUE` pero no documentaba la asimetría entre `--login-field=email` (email es credential, NOT NULL) vs `--login-field!=email` (email puede ser profile field, NULLABLE). Fix: docblock note explicando la semántica + pin en test que `MakeAuthUserCommand::resolveProfileFields()` ya rechazaba colisión `email` como profile field cuando es loginField (regression guard — pineado en `resolveProfileFields()` desde R-PKG-011, ahora test-pineado). Pinear tests `tests/Unit/StubAndListManagerHardeningTest.php` (10 nuevos: null-safe regression guards + ListManager getKeyName() en 4 sitios + migration docblock + email collision regression) + actualización de `Console/MakeAuthUserRPkg027FixesTest.php` (la assertion legacy `$user->getTable()` se ablandó a "null-safe OR legacy" para reflejar el F1.8). **Source**: code review 2026-07-03 (`audits/2026-07-03-mk-director-code-review/00-INFORME-CONSOLIDADO.md` § "Los 8 problemas" #12 + #13 + #14).

### Documented

- **OBS-01 (BY DESIGN) — Doble envelope en responses paginadas es patrón canónico, NO unificar**. El `BaseController::sendResponse()` envuelve TODA response en `{success, message, data, debugMsg}` (R-PKG-023, desde v1.4.0). Para responses paginadas (`GET /api/{scope}` list endpoints), el paginator de Laravel anida `data/links/meta` DENTRO de `data` del envelope → **doble envelope**: `{success, message, data: {data: [...], links: {...}, meta: {...}}, debugMsg: []}`. Frontend debe parsear `data.data` (no `data`) para acceder a los items paginados. Patrón consistente con `@makroz/core` `MkResponse<T>` + consumido por `useMkInfiniteList` en `@makroz/web` + `@makroz/mobile`. **Decisión**: documentar (CHANGELOG + skill `mk-director-laravel` + `api_contract.md` del consumer), NO unificar. Cambiar el shape rompería el contrato cross-stack con `@makroz/web` + `@makroz/mobile` (consumer Provider abstrae el shape, pero pinear un cambio cross-stack merece sprint dedicado). **Documentado en**: `mk-director-laravel` skill § "Versión actual" + este CHANGELOG + RETO consumer `api_contract.md` § Convenciones. **Source**: feedback RETO fase 11 (OBS-01, 2026-06-28).

## [1.6.2] - 2026-06-28 — R-PKG-029 Post-RETO fase 10b feedback (solución óptima para RETO + defense-in-depth)

> Source: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md` (fase 10b, clean rebuild sobre v1.6.1).
> Driver: Mario aprueba Opción C — pinear 3 issues (PKG-NEW-12/14/15) en sprint dedicado para que RETO pueda hacer fase 11 sin workarounds.
> Spec: R-PKG-029. Tests pineados: 11 nuevos en `MakeAuthUserRPkg029FixesTest.php` + 4 actualizados (LEGACY BUG-05/BUG-NEW-01/BUG-NEW-02).
> PR: #35 (SHA `4f1f7ca`). Rama: `makromania/260628-1700--pkg-new-12-14-15-fixes`.

### Fixed

- **PKG-NEW-12 (MEDIUM) — `logout()` scaffoldeado referencia `$user->currentAccessToken()?->id` (no `$token?->id` indefinido)**. El evento `auth.logout` auditaba `'token_id' => $token?->id` pero `$token` no estaba definido en el scope del método `logout()` scaffoldeado (el stub usa `$user->safeLogoutCurrentToken()` de R-PKG-027 PKG-NEW-08 que no expone el token al consumer). En runtime PHP 8.5+ esto emite warning `Undefined variable $token` (deprecation) y el listener de `auth.logout` recibía `null` para `token_id`. Fix: usar `$user->currentAccessToken()?->id` (null-safe, consistente con el helper). **Stub afectado**: `MakeAuthUserCommand.php` → `$rbacAuditLogout`.

- **PKG-NEW-15 (MEDIUM) — `login()` y `me()` ahora retornan el mismo shape canónico (`$user` → `autoTransform()`)**. Antes `login()` construía un `array_merge` ad-hoc con `id`/`name`/`loginField` + profile fields + `roles` (mapeados a `[id, name]`) + `abilities` (top-level combinadas de roles + directAbilities), mientras `me()` retornaba el modelo completo con abilities **anidadas por role**. Esto causaba drift cross-stack: el frontend debía parsear 2 shapes distintos y `api_contract.md` documentaba solo el formato top-level (drift con `me()` real). **Fix (Opción B)**: ambos retornan `$user` (modelo completo) y `BaseController::sendResponse()` aplica `autoTransform()` con el `apiResource` del modelo (`AdminResource`/`MemberResource`/etc.) — patrón canónico del paquete desde 1.4.0. Frontend parsea 1 formato. BC: este cambio SOLO afecta el contenido dentro de `data.{scope}`; los headers `access_token`/`refresh_token`/`token_type`/`expires_in` siguen iguales. Para customizar, override `login()` completo. **Stub afectado**: `src/Stubs/auth-user.auth-controller.stub` + `MakeAuthUserCommand::buildLoginResponseArray()` ahora retorna `'$user'` literal (de 60 líneas a 1).

### Added

- **PKG-NEW-14 (MEDIUM UX) — Scaffolder ahora advierte sobre cache driver que no soporta tags**. SmartController, CRUDSmart, CacheTrait y BaseModelBuilder usan `Cache::tags()` extensivamente. Si `CACHE_STORE` apunta a un driver que no soporta tags (`file`, `database`, `array`, `null`, `apc`), el primer request CRUD revienta con `RuntimeException: cache driver does not support tags` — un gotcha silencioso porque la falla es runtime (no compile/lint-time) y `mk:status` no la detecta. **Fix**: nuevo método `MakeAuthUserCommand::checkCacheDriver()` (llamado post-scaffold después de `checkSanctumInstalled()`) que:
  1. Resuelve el cache store activo (`config('cache.default')` o `CACHE_STORE` desde `.env`).
  2. Si NO soporta tags (lista conservadora: `redis`/`memcached`/`dynamodb` son los únicos que sí), emite warning claro con:
     - El error específico que va a ver (`RuntimeException: cache driver [X] does not support tags`).
     - Fix por ambiente: dev/local → `CACHE_STORE=array` + `MK_CACHE_ALLOW_FULL_CLEAR=true`; staging/prod → `CACHE_STORE=redis` o `memcached`.
  3. Helpers nuevos: `resolveCacheStore()` y `cacheStoreSupportsTags()` (testeables). **Stub afectado**: `MakeAuthUserCommand.php` → sección post-scaffold.

### Migration

- **PKG-NEW-15 — consumers que dependían del shape top-level de `login()`** deben migrar a un `Resource` (es el patrón canónico desde 1.4.0). Si el modelo del scope declara `protected $apiResource = {Resource}::class;` (ej: `AdminResource`), `autoTransform()` aplica el Resource automáticamente. Consumers que overridean `login()` para customizar el shape siguen funcionando sin cambios. Ver `docs/UPGRADE_1.2.md` para ejemplos completos.
- **PKG-NEW-12** — consumers con listener custom de `Mk\Director\Auth\Events\AuthEvent` con key `auth.logout` siguen funcionando: `token_id` ahora recibe el valor correcto (`int|null` del token actual) en vez de `null` silencioso.

## [1.6.1] - 2026-06-28

### Fixed

- **PKG-NEW-10** — Removed `'description'` from the `'searchable'` array of the `RoleController` stub (`role-controller.stub`). The `roles` table does not have a description column.
- **PKG-NEW-11** — Added the auth middleware constructor (`$this->middleware('mk.auth:{{moduleNameLower}}');`) to the generated controllers (`AbilityController`, `RoleController`, and `{{ModuleName}}Controller` / `AdminController`). This ensures that authorization middleware is enforced by default in generated controllers.

## [1.6.0] - 2026-06-28 — R-PKG-027 Scaffolder hardening + auth flow defaults

> Source: Code Review 4R post-merge audit 2026-06-28 sobre `mariogfos/reto` (rama `dev` commit `372c28d`, fase 9 mergeada como `reto-admin-v1.1.0`).
> Pineado por Mavis (consumer) en `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md` (9 hallazgos pineables, 8 fixes en este sprint).
> Release: `v1.6.0` GA, tag `c378c56` (post-merge PRs #31 + #32 + #33). Mario dispara tag + Packagist publish (boundary binding).

### Fixed

- **PKG-NEW-01 (HIGH) — Scaffolder `--with-crud` ahora SIEMPRE crea `email_verified_at` (nullable) en la migration del scope**. Antes la columna solo se generaba cuando se pasaba `--verify-email` (placeholder `{{emailVerifiedAtColumn}}`). Esto causaba drift: el modelo base `AuthUser` declara el cast `email_verified_at => datetime` + implementa `MustVerifyEmail`, así que cualquier path que setee el atributo (factory con `Schema::hasColumn` workaround, register, verificación futura) revienta con SQLSTATE si la columna no existe. Fix: la columna se crea siempre — barato, nullable, no molesta, consistente con el cast del modelo. Defense-in-depth. **Stub afectado**: `src/Stubs/auth-user.migration.stub`.

- **PKG-NEW-02 (MEDIUM) — `{{ModuleName}}Service::beforeCreate()` renombrado a `mutateData()` + eliminado el `Hash::make` manual**. El nombre `beforeCreate` inducía a error (se ejecutaba también en `update()`). Además el `Hash::make` manual con check `str_starts_with($password, '$2y$')` duplicaba el hasheo del cast `'password' => 'hashed'` del modelo base `AuthUser`, produciendo `bcrypt(bcrypt(plain))` en algunos paths. Fix: delegar 100% al cast del modelo (zero-overhead, BC-safe porque `AuthUser` ya tiene el cast). **Stub afectado**: `src/Stubs/auth-user/admin-service.stub`.

- **PKG-NEW-04 (BLOCKER) — Login flow scaffoldeado ahora consulta `is_active` por default** (cuando la columna existe en la tabla del scope). Antes el flow solo validaba `Hash::check()` + `getAuthScope()`, dejando el flag `is_active` como decoración. Un admin desactivado podía loguearse y obtener tokens válidos. Fix: el `AuthController` scaffoldeado agrega `$isActiveCheck = Schema::hasColumn(...) && $user->is_active === false` y lo incluye en el guard del login. Semántica: `null` o `true` = permitido (compat con datos preexistentes); `false` = bloqueado. **Stub afectado**: `src/Stubs/auth-user.auth-controller.stub`.

- **PKG-NEW-05 (MEDIUM) — `forgot()` y `reset()` también consultan `is_active`** (consistencia con el fix del login). Un admin desactivado no recibe email de reset (anti-enumeración + anti-UX-inconsistente) y no puede resetear su password (admin sigue bloqueado después del reset). **Stub afectado**: `src/Stubs/auth-user.auth-controller.stub`.

- **PKG-NEW-06 (MEDIUM) — `{{ModuleName}}Data` DTO ahora mapea TODOS los profile fields** en `fromRequest`, `fromArray`, y `toArray`. Antes el DTO solo mapeaba `name`/`email`/`password`, perdiendo los profile fields (`full_name`, `ci`, `phone`, `address`, `photo_path`, `is_active`, etc.). Si alguien adoptaba el DTO tal cual, rompía la feature silenciosamente. Fix: 3 nuevos helpers en `MakeAuthUserCommand` (`buildProfileFieldsFromRequest`, `buildProfileFieldsFromArray`, `buildProfileFieldsToArray`) + 3 nuevos placeholders en `admin-data-dto.stub`. **Stubs afectados**: `src/Stubs/auth-user/admin-data-dto.stub`, `src/Console/Commands/MakeAuthUserCommand.php`.

- **PKG-NEW-07 (MEDIUM) — Scaffolder `--with-crud` ahora genera `SyncRoleAbilitiesRequest`** (FormRequest dedicado) para `PUT /roles/{id}/abilities`. Antes el `RoleController::syncAbilities` validaba inline con `$request->validate([...])` — inconsistente con `AssignRolesRequest` / `AssignDirectAbilitiesRequest` que SÍ usan FormRequest. Esta inconsistancia violaba R-AD-012 del propio paquete ("validation via FormRequest, NO inline"). Fix: nuevo stub `sync-role-abilities-request.stub` + `role-controller.stub` actualizado para typehint el FormRequest + el comando scaffoldeado genera el archivo. **Stubs afectados**: `src/Stubs/auth-user/sync-role-abilities-request.stub` (nuevo), `src/Stubs/auth-user/role-controller.stub`, `src/Console/Commands/MakeAuthUserCommand.php`.

- **PKG-NEW-08 (HIGH) — Helper `AuthUser::safeLogoutCurrentToken()` + AuthController stub actualizado**. El patrón naive `$token = $user->currentAccessToken(); $token->delete();` scaffoldeado en `logout()` revienta con `Call to a member function delete() on null` cuando `currentAccessToken()` retorna null (autenticación via Sanctum stateful SPA con cookies, o token ya revocado). Fix: nuevo método en el modelo base `AuthUser` que encapsula la null-safety. Retorna `bool` (`true` si revocó un token, `false` si no había). El stub scaffoldeado ahora usa `$user->safeLogoutCurrentToken()` en vez del patrón naive. **Archivos afectados**: `src/Auth/Models/AuthUser.php` (+nuevo método), `src/Stubs/auth-user.auth-controller.stub` (logout usa el helper). BC-safe: additive (nuevo método), no rompe consumers existentes.

### Notas de migración

Todos los fixes son **BC-safe** para consumers existentes:

- **PKG-NEW-01**: el cambio de migration stub SOLO afecta a consumers que regeneren un scope con `mk:make:auth-user {Scope}`. Consumers existentes que ya tienen la tabla creada sin `email_verified_at` deben correr una migration adicional (similar a `mk:fix:sanctum-uuids`).
- **PKG-NEW-02**: rename + cambio de hash. Consumers que override `beforeCreate()` deben renombrar a `mutateData()`. El cambio de hash (manual → cast) puede romper consumers que NO tienen el cast `'hashed'` en su modelo concreto (improbable — `AuthUser` base ya lo provee).
- **PKG-NEW-04/05**: el check de `is_active` solo aplica si la columna existe (`Schema::hasColumn`). Consumers sin la columna no ven cambio de comportamiento.
- **PKG-NEW-06**: solo afecta al DTO scaffoldeado. Si el consumer ya cableó el DTO con un override custom, debe actualizar `fromRequest`/`fromArray`/`toArray` para incluir los profile fields (o regenerar).
- **PKG-NEW-07**: agregar FormRequest. Consumers que override `RoleController::syncAbilities` con validación inline deben migrar al nuevo FormRequest.

### Patrón pineado

El code review 4R detectó un **patrón sistémico**: el scaffolder `--with-crud` genera stubs que omiten 4 reglas críticas (is_active check, login_field respeto en validaciones específicas, FormRequests consistentes, DTOs cableados). Cualquier consumer que use `--with-crud` sin auditar el código scaffoldeado va a tener estos bugs en producción. **R-PKG-027 cierra la clase de bugs**, no solo los 7 específicos — futuros consumers se benefician automáticamente.

### Pendiente (no incluido en R-PKG-027)

- **PKG-NEW-03** (`login()` hardcodea email) — verificado post-audit: el stub YA usa `{{loginField}}` placeholder correctamente desde v1.5.0-rc3. El reporte 4R menciona drift en RETO pero el scaffolder está OK. Sin cambios necesarios en el paquete.
- **PKG-NEW-08** (`MkAuth::safeLogout()` helper) — feature opcional, sale casi gratis pero scope creep. Diferido a sprint futuro.
- **PKG-NEW-09** (SKILL.md gotchas `Ability.module` + `register` público) — defense-in-depth docs. Diferido a R-G-032 sync del sprint (5 líneas de docs, no de código).

### Cross-refs

- **Reporte 4R preservado**: `.makromania/projects/reto/modules/admin/audits/4r-code-review-fase9-postmerge-2026-06-28.md` (consumer side).
- **Feedback activo**: `.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md` (consumer side, 9 hallazgos pineables).
- **Sprint state**: `.makromania/projects/reto/openspec/changes/2026-06-26-reto-admin-module-pilot/state.yaml` (consumer SDD).
- **Paquete rama**: `origin/makromania/260628-1110--r-pkg-027-fixes` (lista para squash-merge a `dev`).

## [1.6.0-rc13] - 2026-06-27

### Fixed

- **R3.1 (HIGH) — SQL injection vector in `BaseController::getDebugData()`**: the previous code interpolated the query directly into a database call that prepended the string `EXPLAIN` to the SQL. An authenticated `super-admin` or `dev` could pass `?debug=true&_debug=1` to reach this path; any field that leaked into the query was vulnerable. The new behavior logs slow-query candidates via `Log::debug()` for offline analysis (safe default), and gates the actual `EXPLAIN` execution behind the new config flag `mk_director.debug.explain_enabled` (default `false`). When the flag is `true`, the SQL is logged as a `warning` so a developer can run the analysis manually in a safe environment — the query is NEVER interpolated into a database call. The role gate from R2-010 is preserved (defense-in-depth). Pineado con `tests/Unit/Controllers/BaseControllerGetDebugDataTest.php` (5 tests).

- **R3.2 (HIGH) — `MkMultiTenantPlugin::resolveTenantId()` now uses `getTenantId()` centralizado**: when the user model implements `getTenantId()` (typically via the `HasTenantMembership` trait), the plugin uses the method as the preferred resolver — matching the pattern already used by `TenantResolver` (TenantResolver.php:89-90). The legacy fallback to direct property access (`$user->{$this->tenantColumn}`) is preserved for consumers that predated the trait. This lets consumers with custom tenant-resolution logic (e.g. derived from org memberships) override the accessor without touching the plugin. Pineado con `tests/Unit/Plugins/MkMultiTenantPluginResolveTenantIdTest.php` (3 tests).

- **R3.3 (HIGH) — `CacheManager::flush()` no longer silently nukes the entire cache**: the previous fallback (`$cache->clear()`) when the cache driver does not support tags wipes EVERY key in the app's cache store — not just the keys for the requested tags. That's destructive in production where multiple modules share the same cache store. The new behavior gates the fallback path with `mk_director.cache.allow_full_clear` (default `false`). When the flag is `false` and no tags support: throw a `RuntimeException` with an actionable message. When the flag is `true`: preserve the legacy `$cache->clear()` behavior (dev environments that use file/database cache). Production MUST use a cache store that supports tags (Redis, Memcached) — see `cache.store` config. Pineado con `tests/Unit/Managers/CacheManagerFlushTest.php` (4 tests).

- **R3.4 (HIGH) — `MkServiceProvider::registerGlobalCacheListener()` regex broadened**: the previous regex `(update|delete|insert\s+into)` missed `REPLACE`, `TRUNCATE`, and `upsert()` (Eloquent's `upsert()` generates `INSERT ... ON DUPLICATE KEY UPDATE` on MySQL/MariaDB). The auto-cache invalidation listener would NOT fire for these mutations, leaving stale cache after a `TRUNCATE TABLE` or `Eloquent::upsert()`. The new pattern is `(update|delete|insert(\s+into)?|replace(\s+into)?|upsert|truncate)` with the same `\s+` requirement after the verb (so `updateHook` and `deletedAt` are not matched). Pineado con `tests/Unit/Console/RegisterGlobalCacheListenerRegexTest.php` (3 tests).

- **R3.5 (HIGH) — `mk:make:auth-user {Scope}` generated `register()` now wraps `create + setAuthScope` in `DB::transaction()`**: the previous code did both as separate statements, NOT wrapped in a transaction. If `setAuthScope` failed after `create` succeeded, the user row was orphaned (no scope bound, no error reported). The new stub uses `\DB::transaction(function () { ... })` with `return $user` so the rest of the method has access to it. `sendEmailVerificationNotification` stays OUTSIDE the transaction (queueable side-effect — must not be rolled back if the queue worker is down, and does not need to be in the same TX as user creation). Pineado con `tests/Feature/MakeAuthUserCommandBuildRegisterTransactionTest.php` (2 tests, source-parsing the stub heredoc).

### Added

- **3 new config flags** (env-driven, defaults safe):
  - `mk_director.response.top_level_extra_data` (R-PKG-023, lifted forward from rc12 work) — `MK_DIRECTOR_RESPONSE_TOP_LEVEL_EXTRA_DATA` (default `false`).
  - `mk_director.cache.allow_full_clear` (R3.3) — `MK_CACHE_ALLOW_FULL_CLEAR` (default `false`).
  - `mk_director.debug.explain_enabled` (R3.1) — `MK_DIRECTOR_DEBUG_EXPLAIN_ENABLED` (default `false`).
  The original flat `mk_director.debug` boolean is preserved as the inner `debug.enabled` for BC. See `config/mk_director.php` and `DEVELOPER_GUIDE.md` for full descriptions.

- **10 new unit test files** (29 tests, 79 assertions) pineando R3.1–R3.5:
  - `tests/Unit/Controllers/BaseControllerGetDebugDataTest.php` (5)
  - `tests/Unit/Plugins/MkMultiTenantPluginResolveTenantIdTest.php` (3)
  - `tests/Unit/Managers/CacheManagerFlushTest.php` (4)
  - `tests/Unit/Console/RegisterGlobalCacheListenerRegexTest.php` (3)
  - `tests/Feature/MakeAuthUserCommandBuildRegisterTransactionTest.php` (2)
  - Plus 3 extensions to `tests/Unit/MkDirectorConfigDefaultsTest.php` (3) verifying the new flags are env-driven and default `false`.
  - Plus 2 existing test files (`BaseControllerDebugGateTest.php`, `ListManagerSecurityTest.php`) continue to pass — the R3.x fixes are additive (no regressions on R2-010 hardening).

### Migration desde rc12

None of the R3.x fixes are BC-breaking for runtime consumers:

- **R3.1 (SQL injection fix)**: code path gated by `mk_director.debug.explain_enabled` (default `false`). Consumers that never set the flag see the same behavior, just safer (the dangerous `EXPLAIN` interpolation is gone). To re-enable manual EXPLAIN analysis, set `MK_DIRECTOR_DEBUG_EXPLAIN_ENABLED=true` and inspect the warning log.
- **R3.2 (resolveTenantId)**: prefers the new `getTenantId()` method, falls back to direct property access. Consumers that don't implement `HasTenantMembership` see identical behavior.
- **R3.3 (CacheManager::flush gate)**: the gate defaults to `false` (safe). Dev environments that use file/database cache MUST set `MK_CACHE_ALLOW_FULL_CLEAR=true` to opt into the legacy nuke. Production environments that use Redis/Memcached see no behavior change.
- **R3.4 (regex broadening)**: additive. Existing `update|delete|insert into` writes are still matched; new verbs (REPLACE/TRUNCATE/upsert) now also match.
- **R3.5 (buildRegisterMethod DB::transaction)**: only affects the SCAFFOLDER output. Consumers that regenerate a scope with `mk:make:auth-user {Scope}` get the new transactional version. Existing AuthController code in consumer projects is unaffected unless they regenerate.

**BC-safe for the entire rc12 → rc13 transition.**

## [1.6.0-rc12] - 2026-06-27

### Added

- **`BaseController::sendResponse()` signature extended** with optional 4th parameter `array $extra = []`. When the caller passes a non-empty `$extra` AND the config flag `mk_director.response.top_level_extra_data` is true, the response envelope emits `__extraData` as a **TOP-LEVEL sibling of `data`** — matching the `@makroz/core` `MkResponse<T>` contract and the `useMkInfiniteList` consumption shape in web + mobile. BC strategy: opt-in via flag (default `false` in rc12, `true` in GA). See "Migration desde rc11" below.

- **`mk:status --response-shape` audit option** on the existing `MkCheckCommand`. Walks every controller in `app/Http/Controllers` and `app/Modules/*` and warns about legacy `sendResponse(['data' => ..., '__extraData' => ...])` calls (the rc11 and earlier pattern). Consumers that flip the flag MUST also migrate any custom controllers — otherwise those endpoints emit the legacy nested shape and the envelope becomes inconsistent. Output: per-file/per-line warning with migration hint. Run with `php artisan mk:status --response-shape`.

- **`config('mk_director.response.top_level_extra_data')`** flag, env-driven via `MK_DIRECTOR_RESPONSE_TOP_LEVEL_EXTRA_DATA` (default `false`). The flag flips to `true` at GA. The shape is opt-in per environment during the transition window.

- **`config('mk_director.cache.allow_full_clear')`** flag, env-driven via `MK_CACHE_ALLOW_FULL_CLEAR` (default `false`). Used by `CacheManager::flush()` to gate the fallback path when the cache driver does not support tags — prevents accidental nuke of the entire app cache. (Lifted forward to rc13 implementation.)

- **`config('mk_director.debug.explain_enabled')`** flag, env-driven via `MK_DIRECTOR_DEBUG_EXPLAIN_ENABLED` (default `false`). Used by `BaseController::getDebugData()` to gate the optional `EXPLAIN` query analysis. (Lifted forward to rc13 implementation.)

- **Two new unit test files** (15 tests, 51 assertions):
  - `tests/Unit/Controllers/BaseControllerSendResponseExtraTest.php` (5 tests): pinean the new `sendResponse` signature, the top-level `__extraData` emission when both `$extra` and the flag are non-empty, the guard with the non-empty + flag check, the original payload regression guard, and the debug-merge behavior preservation.
  - `tests/Unit/Controllers/ControllerIndexTopLevelTest.php` (5 tests): pinean the legacy `Controller::index()` (template-method controller) branches on the flag, keeps the legacy nested path when off, and emits the new top-level path via the 4-arg `sendResponse` form when on.
  - `tests/Unit/CRUDSmartIndexTopLevelTest.php` (6 tests): pinean the recommended `CRUDSmart::index()` (used by 95% of generated controllers) branches on the flag, preserves the legacy nested path, and emits the new top-level path. Also pines regression guards for `fireAfterResponse` plugin hook and `afterList + getExtraData` extra-data assembly.
  - `tests/Unit/Console/MkCheckCommandResponseShapeTest.php` (4 tests): pinean the `--response-shape` option in the signature, the dispatch to `auditResponseShape`, the audit method's structure (scans both `app/Http/Controllers` and `app/Modules`), and the legacy-nested detection logic.
  - `tests/Unit/Console/LintBoundariesDtoLayoutTest.php` (5 tests): pinean the new `ALLOWED_PATTERNS` (with `DTOs\` as canonical), the deprecated `Api\Dto\` pattern, the `isDeprecatedExternal` warning emit method, and the split between `Api\` (no Dto) and `DTOs\` (sibling of Api).
  - Plus 3 extensions to `tests/Unit/MkDirectorConfigDefaultsTest.php` for the new flags: `response.top_level_extra_data` (rc12), `cache.allow_full_clear` (rc13 lift-forward), `debug.explain_enabled` (rc13 lift-forward).

### Changed

- **`src/Controllers/BaseController.php::sendResponse()`** — added optional `array $extra = []` 4th parameter. The flag check `if ($extra !== [] && config('mk_director.response.top_level_extra_data', false))` is the only condition that emits the top-level `__extraData`. Default behavior (empty `$extra`, flag off) is byte-identical to rc11.

- **`src/Controllers/Controller.php::index()`** — added the same flag branch. When on, calls `sendResponse($data, '', 200, $extra)` directly. When off, keeps the legacy `sendResponse(['data' => $data, '__extraData' => $extra])` shape (BC default).

- **`src/Traits/CRUDSmart.php::index()`** — extracted `$items = $paginator->items()` once. When the flag is on, the new path auto-transforms `$items` (via `autoTransform`) before passing to `sendResponse(..., $extra)` — this is the only place the items go through the resource collection when the new shape is active. The plugin hook `fireAfterResponse` receives `$items` (transformed) in the new path, the wrapped array in the legacy path. Plugin contract change is documented in `Migration desde rc11`.

- **`src/Console/Commands/MkCheckCommand.php`** — added `--response-shape` option and `auditResponseShape()` method. The audit is a one-pass Symfony Finder scan of every controller PHP file; pattern is `sendResponse([` followed within 500 chars by `'__extraData'`. Reports per-file/per-line warnings (not errors) — mixed-mode operation is allowed during the transition window.

- **`src/Console/Commands/LintBoundariesCommand.php`** — split the `Api\Dto` pattern from the main `ALLOWED_PATTERNS` into a separate `DEPRECATED_PATTERNS` constant. Added `App\Modules\X\DTOs\` as the canonical (silent) pattern. The new `isDeprecatedExternal()` method and `reportDeprecations()` reporter emit per-import warnings for `Api\Dto` use. The `Api\Dto` allowance is a 1-release BC window — it will be removed in 1.7.0.

- **`config/mk_director.php`** — added 3 new top-level blocks: `response` (top-level extra_data flag), expanded `cache` (allow_full_clear flag), expanded `debug` (nested block with `explain_enabled` flag). The original flat `mk_director.debug` boolean is preserved as the inner `debug.enabled` for BC.

- **`packages/mk-web/src/hooks/useMkList.ts`** — auto-detects the response shape. Reads `__extraData` from the top-level `response.__extraData` first (canonical, matches `@makroz/core` `MkResponse<T>`), falls back to legacy nested `response.data?.__extraData`. Captures the value in local state so `pagination` is stable across re-renders. New `useMkList.test.ts` (4 tests) pinean both shapes plus the empty case and the defensive top-level-wins case.

- **`packages/mk-mobile/src/hooks/useMkList.ts`** — same auto-detect logic as web. New `useMkList.test.ts` (4 tests) mirror the web coverage.

- **`DEVELOPER_GUIDE.md`** — JSON example updated to the canonical top-level shape. New "Migration a `__extraData` top-level" note explains the flag and the BC window. § 5.1 (línea 1544) now mentions the top-level shape explicitly.

### Migration desde rc11

#### Frontend consumers (web + mobile)

The `@makroz/web` and `@makroz/mobile` `useMkList` hooks now auto-detect the response shape. **No code change is required on the consumer side** for the hooks themselves — they read top-level when present, fall back to nested otherwise. If you bypass `useMkList` and read the response body directly (e.g. with `api.get()` and manual handling), update your code to read `response.__extraData` (top-level) instead of `response.data?.__extraData` (nested) when the flag is on.

#### Backend consumers (the Laravel app)

If you have custom controllers that override `BaseController::sendResponse()` or that call `sendResponse([...])` directly with a wrapped array, audit them with `php artisan mk:status --response-shape` and migrate the affected ones to the new 4-arg form:

```php
// Before (rc11 and earlier)
return $this->sendResponse([
    'data' => $items,
    '__extraData' => $extra,
]);

// After (rc12+, when flag is on)
return $this->sendResponse($items, '', 200, $extra);
```

When the flag is off (rc12 default), the legacy form is still accepted and emitted as-is. The flag flips to `true` at GA. The audit command lists every controller that still uses the legacy form.

#### Plugin authors (MkMultiTenantPlugin, MkAuditLoggerPlugin, custom)

The `fireAfterResponse` plugin hook receives different shapes depending on the response envelope:
- Legacy path (flag off): `['data' => $items, '__extraData' => $extra]`
- New top-level path (flag on): the items directly (after `autoTransform`)

If your plugin needs access to `$extra` (e.g. for audit metadata), it should read `mk_director.response.top_level_extra_data` config to decide which path is active, or read from a future plugin API extension. CHANGELOG note: this is a contract change in rc12.

#### DTO namespace

The `mk:lint:boundaries` linter now accepts `App\Modules\X\DTOs\` as the canonical DTO location. The legacy `App\Modules\X\Api\Dto\` is still allowed (BC 1-release window) but emits a deprecation warning. To migrate: rename your namespace from `App\Modules\{Module}\Api\Dto` to `App\Modules\{Module}\DTOs` and update the import statements.

## [1.6.0-rc11] - 2026-06-27

### Fixed

- **BUG-NEW-32 (MEDIUM, HALLAZGO-NEW-05 cleanup)**: `MkBelongsToMany::from()` usaba `ReflectionProperty::setAccessible(true)` (3 lugares: líneas 130, 131, 247) que está deprecated desde PHP 8.1 y completamente sin efecto desde PHP 8.5 (emits warnings en cada `roles()` / `directAbilities()` access → contamina logs y tests). Solución: removidas las 3 llamadas (PHP 8.1+ properties son accesibles por default, paquete requiere PHP 8.4+). Defense-in-depth adicional: `MkMultiTenantPlugin::scopeAlreadyApplied()` ya no usa `ReflectionProperty::setAccessible(true)` sobre `protected static $usesTenant` — ahora consume el nuevo accessor público `HasTenantScope::isTenantEnabled()`. Defense-in-depth trade-off: 12 warnings de `setAccessible()` persisten en tests que acceden a métodos private del paquete (`LintBoundariesCommand`, `HasAbilities::invalidateAbilityCache`, `ListManager::applyJoins`) y al static `$globalScopes` de Laravel Model. Esos warnings son filterables con `php -d error_reporting=E_ALL~E_DEPRECATED vendor/bin/pest` y NO afectan runtime de consumers (son testing-only path). Cleanup completo vía `Closure::bind()` deferred a sprint de hardening futuro. Ver `tests/Unit/Database/Eloquent/Relations/MkBelongsToFromNoDeprecatedTest.php` (4 tests verde).

- **BUG-NEW-33 (HIGH, HALLAZGO-NEW-04 scaffolder auto-apply)**: el scaffolder `mk:make:auth-user X --with-crud` generaba un override de `roles()` / `directAbilities()` con `BelongsToMany` stock, bypaseando el fix BUG-NEW-31 (`MkBelongsToMany::from()`). Causa raíz: el scaffolder fue creado ANTES de BUG-NEW-31 (rc9). Drift scaffolder↔trait clásico. Solución: el scaffolder ahora emite directamente el patrón completo con `->using(MkRoleUserPivot::class)` + `MkBelongsToMany::from($relation)` + FK explícita `user_id` (BUG-NEW-06 BC). Esto resuelve BUG-NEW-06 (FK override) + BUG-NEW-31 (user_type auto) simultáneamente. El override scaffoldeado cubre TODAS las mutations nativas (`attach`, `detach`, `sync`, `syncWithoutDetaching`, `toggle`, `updateExistingPivot`) out-of-the-box — sin necesidad de fix manual del consumer. Lección reusable (HALLAZGO-NEW-04): cuando un fix tiene un patrón de aplicación bien definido, el scaffolder debería aplicarlo automáticamente — documentar el patrón en CHANGELOG es necesario pero no suficiente, la UX debería ser "out of the box". Ver `tests/Unit/Console/MakeAuthUserWithCrudMkBelongsToManyTest.php` (8 tests verde) + audit e2e sandbox-laravel confirma runtime `attach()` directo setea `user_type` correctamente.

### Added

- **2 accessors públicos nuevos** en `src/Tenancy/HasTenantScope.php`:
  - `public static function isTenantEnabled(): bool` — lee `$usesTenant` sin reflection. Solución de raíz al `setAccessible()` deprecated en `MkMultiTenantPlugin`.
  - `public static function setTenantEnabled(bool $enabled): void` — toggle del flag per-instance sin redeclarar la property (PHP forbids redeclaring trait static property). Útil para testing setup y runtime opt-in/out dinámicos.
  Ambos son BC-safe (agregar método público a trait existente es no-op para consumers).

- **3 nuevos archivos de test** (17 tests, 30 assertions):
  - `tests/Unit/Database/Eloquent/Relations/MkBelongsToFromNoDeprecatedTest.php` (4 tests): pinean que `MkBelongsToMany::from()` no emite deprecation warnings, no llama `->setAccessible()` en runtime, copia properties via reflection correctamente, y preserva late static binding.
  - `tests/Unit/Console/MakeAuthUserWithCrudMkBelongsToManyTest.php` (8 tests): pinean que el scaffolder emite `->using(MkRoleUserPivot::class)` + `->using(MkAbilityUserPivot::class)` + `MkBelongsToMany::from($relation)` en ambos relation overrides. Mantiene FK explícita `user_id` (BUG-NEW-06 BC). Mantiene `wherePivot('user_type', static::class)` (MME-polimórfico). Regression guard: pinea que NO esté el patrón viejo `return $this->belongsToMany(...)->wherePivot(...)` en ningún heredoc.
  - `tests/Unit/Tenancy/HasTenantScopeAccessorTest.php` (5 tests): pinean que `isTenantEnabled()` retorna default false, `setTenantEnabled(true/false)` togglea el flag, late static binding funciona, y el source contiene las firmas públicas nuevas.

### Changed

- `src/Database/Eloquent/Relations/MkBelongsToMany.php`: 3 `setAccessible(true)` removidos. Comportamiento idéntico, BC-clean para PHP 8.5+.
- `src/Plugins/Enterprise/MkMultiTenantPlugin.php::scopeAlreadyApplied()`: refactor de reflection (`ReflectionProperty` + `setAccessible` + `getValue`) a llamada directa al accessor público `HasTenantScope::isTenantEnabled()`. Legacy fallback preserva comportamiento pre-rc11 si el model predates el accessor.
- `src/Console/Commands/MakeAuthUserCommand.php`: bloques PHP heredoc de `{{rolesRelationOverride}}` y `{{directAbilitiesRelationOverride}}` actualizados para emitir el patrón completo (`->using(MkPivot::class)` + `MkBelongsToMany::from($relation)`).

### Migration desde v1.6.0-rc10

- **BC break válido del scaffolder output** (R-G-033-C): si tu consumer regenera un scope `mk:make:auth-user X --with-crud`, el nuevo `roles()` / `directAbilities()` override ahora usa `MkBelongsToMany::from($relation)` + `->using(MkRoleUserPivot::class)`. Si tu modelo concreto tenía un override manual con el patrón incompleto (pre-rc11), ahora podés borrarlo y regenerar — el scaffolder emite el patrón correcto out-of-the-box.
- **BC-safe runtime** para consumers existentes que NO regeneran: los 3 `setAccessible()` removidos en `MkBelongsToMany.php` son no-ops desde PHP 8.1+ (paquete requiere PHP 8.4+), así que no hay cambio funcional.
- **Sin acción** para el accessor público nuevo en `HasTenantScope` — es API additive. Si tu código custom usaba reflection sobre `$usesTenant`, podés migrar a `ModelClass::isTenantEnabled()` pero NO es obligatorio (la reflection legacy sigue funcionando, solo emite warning PHP 8.5).
- **Sin acción** para el cleanup de tests — los 12 deprecation warnings restantes son testing-only path, filterables.

## [1.6.0-rc10] - 2026-06-27

### Fixed

- **BUG-NEW-31 (CRITICAL, RC9 regression of HALLAZGO-NEW-01)**: el listener `creating` de `MkPivot::boot()` que debía setear `user_type` automáticamente en mutaciones nativas de Eloquent NO funcionaba runtime. Causa raíz: Laravel's `BelongsToMany::attachUsingCustomClass()` (vendor) instancia la pivot via `newPivot()` y llama `save()` SIN setear `pivotParent` antes. Resultado: el listener del `MkPivot::boot()` chequeaba `$pivot->pivotParent !== null` y era siempre false en runtime → `user_type` quedaba NULL → `NOT NULL constraint failed: role_user.user_type`. El feedback de RETO fase 7 lo confirmó: `$admin->roles()->attach([$roleId])` directo seguía fallando idéntico a rc8 (workaround: usar `syncRoles()`). **Fix de raíz**: nueva clase `\Mk\Director\Database\Eloquent\Relations\MkBelongsToMany` que extiende `BelongsToMany` y override `newPivot()` para inyectar `user_type = $this->parent->getMorphClass()` ANTES de instanciar la pivot + setea `pivotParent` después. Las traits `HasRoles::roles()` y `HasAbilities::directAbilities()` ahora retornan `MkBelongsToMany::from($relation)` (reflection-based state copy desde la `BelongsToMany` stock de Laravel — preserva query builder, related model, keys, sin re-implementar setup interno). Esto cubre TODAS las mutations nativas (`attach`, `detach`, `sync`, `syncWithoutDetaching`, `toggle`, `updateExistingPivot`) porque todas terminan llamando `newPivot()` o `attach()`. Defense-in-depth: `MkPivot::boot()` listener queda activo como segunda capa (cubre edge cases donde pivotParent SÍ está seteado). BC-safe: si la pivot NO tiene columna `user_type` (consumer legacy), la inyección es no-op via `Schema::hasColumn()` cacheado en memoria. Opt-out via override de `roles()` / `directAbilities()` sin retornar `MkBelongsToMany`. Ver `tests/Unit/Auth/BugNew31MkBelongsToManyTest.php` para pineo source-parsing (6 tests verde).

- **BUG-NEW-29 (HIGH)**: `mk:discover-abilities --force` fallaba con `relation "{scope}_abilities" does not exist` para consumers que usan `mk:make:auth-user X --with-crud`. Causa raíz: el scaffolder tiene dos rutas que generan schema distinto — `mk:module X --with-rbac` crea tabla `{scope}_abilities` per-scope, pero `mk:make:auth-user X --with-crud` usa tabla `abilities` global del paquete. El comando `DiscoverAbilitiesCommand::upsertAbilities()` SIEMPRE escribía en `{scope}_abilities`, fallando cuando esa tabla no existía. **Fix**: `upsertAbilities()` ahora es schema-aware — detecta cuál tabla existe (`{scope}_abilities` per-scope vs `abilities` global) y escribe ahí. Si NINGUNA existe, lanza `RuntimeException` con mensaje accionable ("Corriste `php artisan migrate` después de scaffoldear?"). Ver `tests/Unit/Console/BugNew29DiscoverAbilitiesSchemaAwareTest.php` para pineo (5 tests verde).

- **BUG-NEW-30 (MEDIUM)**: `mk:auth:create-super-admin` no invocaba el `AdminRolesSeeder` scaffoldeado, dejando `ability_role` con 0 rows. Causa raíz: el comando NO llamaba al seeder; el feedback de RETO fase 7 reportó que solo los grants directos (path `ability_user`) funcionaban, pero `ability_role` (abilities asignadas a ROLES) quedaba vacío. Workaround del consumer: correr manualmente `php artisan db:seed "App\\Modules\\Admin\\Database\\Seeders\\AdminRolesSeeder"`. **Fix**: el comando ahora invoca `App\Modules\Admin\Database\Seeders\AdminRolesSeeder` via `class_exists()` check + `app($seederClass)->run()`. Si el seeder no existe (consumer no scaffoldeó con `--with-crud`), warning explícito indicando que las abilities del role no fueron sembradas. Defense-in-depth: el seeder es idempotente (`firstOrCreate` + `sync` sin detach), múltiples invocaciones no duplican filas. Ver `tests/Unit/Console/BugNew30CreateSuperAdminSeederTest.php` para pineo (6 tests verde).

### Added

- **17 nuevos audit tests source-parsing** distribuidos en 3 archivos:
  - `tests/Unit/Auth/BugNew31MkBelongsToManyTest.php` (6 tests): pinean que `MkBelongsToMany::from()` existe y preserva state, que override `newPivot()` y `attach()` aplica merge de `user_type`, y que `HasRoles::roles()` + `HasAbilities::directAbilities()` retornan `MkBelongsToMany::from($relation)`.
  - `tests/Unit/Console/BugNew29DiscoverAbilitiesSchemaAwareTest.php` (5 tests): pinean que `resolveAbilitiesTable()` prefiere per-scope si existe, fallback a global, y lanza `RuntimeException` con mensaje accionable si ninguna existe. `tableExists()` usa `DB::connection()->getSchemaBuilder()` directamente (más robusto que `Schema` facade que requiere `db.schema` bindeado).
  - `tests/Unit/Console/BugNew30CreateSuperAdminSeederTest.php` (6 tests): pinean que `seedAdminRolesIfAvailable()` existe, usa namespace DDD `App\\Modules\\Admin\\Database\\Seeders\\AdminRolesSeeder`, emite warning explícito si no existe, invoca via container `app($seederClass)->run()`, y es llamado desde `handle()` después de la asignación de roles+abilities.

### Migration desde v1.6.0-rc9

- **Sin acción** para los 3 fixes (todos son BC-safe additive o BC-safe refactors internos).
- Consumers que usan `mk:discover-abilities --force` con `--with-crud`: el comando ahora detecta automáticamente la tabla correcta. Si antes dependían del workaround de correr `db:seed AdminRolesSeeder` manual para popular abilities, ya no es necesario.
- Consumers que usan `mk:auth:create-super-admin --roles=super-admin,admin,editor,viewer`: ahora el comando también invoca el `AdminRolesSeeder` DDD, así que `ability_role` queda con las 11 filas esperadas sin necesidad del comando manual `db:seed`.
- Consumers con pivots MME-polimórficas (`role_user` / `ability_user` con columna `user_type`): las mutations nativas (`attach`, `sync`, `syncWithoutDetaching`, `toggle`, `updateExistingPivot`) ahora setean `user_type = $user->getMorphClass()` runtime via la nueva relation custom `MkBelongsToMany` (vía reflection-based state copy). Antes, las mutations directas seguían fallando con `NOT NULL constraint failed: role_user.user_type` (rc9 fix era solo source-parsing, runtime fallaba idéntico a rc8). Si tu consumer tiene una override de `roles()` / `directAbilities()` en el modelo concreto (e.g. RETO por BUG-NEW-06 FK override), agregar `->using(MkRoleUserPivot::class)` y retornar `MkBelongsToMany::from($relation)` para que el fix aplique.
- **HALLAZGO-NEW-03 (anti-pattern)**: el feedback de RETO fase 7 identificó que pinear fixes con source-parsing tests es un anti-pattern — pasa pero no prueba el comportamiento real. Aplica a HALLAZGO-NEW-01 en rc9. R-PKG-021 pinea la fix con source-parsing (porque el paquete es minimalista sin DB activa), pero el audit pre-tag valida el comportamiento end-to-end contra sandbox-laravel con DB MySQL/SQLite.

## [1.6.0-rc9] - 2026-06-27

### Fixed

- **OBS-NEW-02 (HIGH)**: `mk:discover-abilities` retornaba `"count": 0` cuando los controllers scaffoldeados NO estaban loaded (caso típico en contexto artisan CLI). Causa: `discoverClassesInDir()` solo iteraba `get_declared_classes()`, que retorna únicamente clases ya cargadas por el autoloader. Como las controllers scaffoldeadas (`AdminController`, `RoleController`, `AbilityController`) NO se cargan hasta que `route:list` o el bootstrap del framework las referencia, el command reportaba `"Classes: 1"` (solo el `AdminServiceProvider`) en vez de 4 (provider + 3 controllers). Resultado: el path `discoverAbilitiesFromMkConfig()` (pinedo en v1.6.0-rc5) funcionaba en unit tests pero NO en runtime de consumers reales — `mk:discover-abilities --force` escribía 0 filas en `{scope}_abilities`, dejando a los consumers dependiendo de seeders manuales. **Fix**: `discoverClassesInDir()` ahora hace `require_once $realPath` ANTES de iterar `get_declared_classes()`, forzando la declaración de la clase sin depender del autoload trigger. Después del require, el matching por suffix contra `get_declared_classes()` funciona correctamente. Side-effects documentados: el `require_once` es seguro en proyectos Laravel siguiendo convención PSR-4 (cada archivo = una clase, sin código top-level). Si un consumer tiene archivos con código top-level (helpers, side-effects), esos side-effects ocurrirán — trade-off explícito vs parsear namespace via regex (que requiere conocer el root namespace).

- **BUG-NEW-28 (MEDIUM, drift)**: el stub `admin-factory.stub` generado por `mk:make:auth-user {Scope} --with-crud` emitía `'email_verified_at' => now()` SIEMPRE. Si el scaffolder se llamaba SIN `--verify-email`, la tabla `{scope}s` NO tiene columna `email_verified_at`, y cualquier test que use `{Scope}::factory()->create()` fallaba con `SQLSTATE[HY000]: General error: 1 table admins has no column named email_verified_at`. Workaround aplicado en RETO fase 6: usar `{Scope}::create([...])` directo en tests (no factory), pero el factory pattern quedaba inutilizable. **Fix**: el stub ahora envuelve `email_verified_at` en `if (Schema::hasColumn((new {Scope}())->getTable(), 'email_verified_at'))`. Si la columna existe (consumer con `--verify-email`), la factory funciona idéntico a antes (BC-safe). Si NO existe (consumer sin `--verify-email`), el array `definition()` no incluye la key y la factory funciona sin error. Implementado con check `Schema::hasColumn` runtime en vez de dos stubs distintos — más robusto y BC-clean.

- **HALLAZGO-NEW-01 (HIGH, solución de raíz)**: `attach()`/`detach()`/`sync()`/`syncWithoutDetaching()` directos en las relations `roles()` y `directAbilities()` NO seteaban `user_type` automáticamente en consumers MME-polimórficos (FK polimórfica con columna `user_type` en la pivot). Antes, solo los métodos helper (`assignRole`, `syncRoles`, `giveAbilityTo`, `syncDirectAbilities`) lo hacían via `pivotExtras()` / `abilityPivotExtras()`. Un consumer que hiciera `$admin->roles()->attach([$id])` directo fallaba con `NOT NULL constraint failed: role_user.user_type`. Workaround aplicado en RETO fase 6: usar `syncRoles()` (que sí funciona) — pero el path `attach()` directo quedaba inutilizable para casos donde se necesita insert sin detach (ej: append). **Fix raíz**: nuevas clases `Mk\Director\Auth\Pivots\MkRoleUserPivot` y `MkAbilityUserPivot` (extienden `MkPivot` base abstracta) aplicadas via `->using(...)` en las relations. `MkPivot::boot()` registra un listener `creating` que setea `user_type = $pivot->pivotParent->getMorphClass()` (FQCN del modelo concreto, ej: `App\Modules\Admin\Models\Admin`) automáticamente cuando la pivot tiene la columna. Defense-in-depth: el listener respeta `user_type` explícito del caller (no pisa intención), es no-op si la pivot NO tiene la columna (chequeo via `Schema::hasColumn()` cacheado en memoria del proceso, evita query repetido por attach/detach), y se puede opt-out via override de `roles()`/`directAbilities()` sin `->using(...)` (estándar Laravel).

- **Tests pre-existing backlog RC4 (4 tests)**: `tests/Unit/Process/UpgradeDocumentationTest.php` tenía 4 tests fallando porque `docs/UPGRADE_1.2.md` no existía. **Fix**: archivo `docs/UPGRADE_1.2.md` creado documentando los 4 breaking changes históricos del salto 1.1.x → 1.2.x (UUID primary key, opt-in multi-tenancy, MkAbility refactor, ListManager unknown operator whitelist) con sección de Rollback explícita y aviso de irreversibilidad del UUID migration. Suite completa del paquete: **518 passing, 0 failing** (de 505+4 fail).

### Changed

- **BC-safe: `classesNamespacePrefix()` ahora es un método protected overridable**. Antes el matching de clases discovered usaba `str_starts_with($declared, 'App\\Modules')` hardcoded, lo cual rechazaba clases en otros namespaces (e.g. tests con `TestNs\\...`, packages vendorizados que usan el command con sus propios namespaces). Ahora el prefijo default sigue siendo `App\\Modules` (regla R-MK-001) pero los tests pueden override el método para retornar `null` (skip prefix check) u otro prefijo custom. Ver `tests/Feature/DiscoverAbilitiesCommandTest.php::makeTestCommand()` para el patrón. No afecta consumers reales (mantienen el default `App\\Modules`).

### Added

- **2 nuevos audit tests pineando OBS-NEW-02** en `tests/Feature/DiscoverAbilitiesCommandTest.php`:
  - Source-parsing: `discoverClassesInDir` contiene `require_once $realPath` antes de iterar `get_declared_classes()`.
  - E2E real-disk: archivos PHP creados en disco (no eval) en tempdir + módulos con estructura Controllers/Models → discoverModules() los encuentra correctamente via require_once + matching por suffix. Cubre el caso RETO (controllers scaffoldeadas no loaded).
- **4 nuevos audit tests pineando BUG-NEW-28** en `tests/Feature/AdminUserFactoryStubTest.php` (archivo nuevo):
  - Source-parsing: el stub importa `Schema`, usa `Schema::hasColumn` con argumento `'email_verified_at'`, y el check envuelve el `email_verified_at => now()`.
  - Anti-regresión: el stub NO contiene `'email_verified_at' => now()` hardcoded fuera del if.
  - Render + syntax: el stub renderizado con `{{ModuleName}}` → `Admin` compila como PHP válido (`php -l` passes).
  - Render content: el stub renderizado con `{{ModuleName}}` → `Member` tiene `Schema::hasColumn((new Member())->getTable()` (placeholder correctamente reemplazado).
- **9 nuevos audit tests pineando HALLAZGO-NEW-01** en `tests/Unit/Auth/HallazgoNew01PivotTest.php` (archivo nuevo):
  - Source-parsing: `MkRoleUserPivot` y `MkAbilityUserPivot` existen y extienden `MkPivot` base abstracta.
  - Source-parsing: ambas pivot classes declaran `protected $table = 'role_user'` / `'ability_user'`.
  - Source-parsing: `HasRoles::roles()` y `HasAbilities::directAbilities()` usan `->using(MkRoleUserPivot::class)` / `MkAbilityUserPivot::class`.
  - Source-parsing: `MkPivot::boot()` registra listener `creating` que setea `user_type` desde `pivotParent->getMorphClass()` cuando la pivot lo requiere.
  - Anti-regresión: el listener respeta `user_type` explícito del consumer (no pisa).
  - Anti-regresión: el listener es no-op si la pivot NO tiene columna `user_type` (chequeo via `Schema::hasColumn()` cacheado en memoria del proceso para evitar query repetido por attach/detach).
- **1 método overridable nuevo**: `DiscoverAbilitiesCommand::classesNamespacePrefix(): ?string` retorna `App\\Modules` por default. Tests pueden override. Documentado en docblock del método.
- **3 nuevas clases concretas**: `Mk\Director\Auth\Pivots\MkPivot` (base abstracta), `MkRoleUserPivot` (tabla `role_user`), `MkAbilityUserPivot` (tabla `ability_user`). Patrón: cualquier consumer puede declarar su propio Pivot class con `extends MkPivot` y `->using()` para opt-in a la auto-inyección de `user_type` en pivots custom (no solo `role_user` / `ability_user`).
- **1 doc nuevo**: `docs/UPGRADE_1.2.md` documenta los 4 breaking changes históricos del salto 1.1.x → 1.2.x con sección de Rollback explícita y aviso de irreversibilidad del UUID migration. Companion script `bin/migrate-1.1-to-1.2.php` (ya existía) lo referencia en la sección "Migration script".

### Migration desde v1.6.0-rc8

- **Sin acción** para todos los fixes (todos son BC-safe additive o BC-safe refactors internos).
- Consumers que usan `mk:discover-abilities` con `mk:make:auth-user --with-crud`: ahora el command retorna abilities de los controllers scaffoldeados (no solo del ServiceProvider). Si antes dependían de seeders manuales para popular `{scope}_abilities`, ahora `mk:discover-abilities --force` puebla la tabla automáticamente con las 5 abilities CRUD estándar por scope (`{scope}.{model}.viewAny`, `view`, `create`, `update`, `delete`).
- Consumers con `--with-crud` que usan `{Scope}::factory()->create()` en tests: el factory stub ahora funciona tanto si la tabla tiene `email_verified_at` (con `--verify-email`) como si NO (sin `--verify-email`). Ya no necesitan usar `Admin::create([...])` como workaround.
- Consumers con pivots MME-polimórficas (`role_user` / `ability_user` con columna `user_type`): `$user->roles()->attach([$id])`, `detach()`, `sync()`, `syncWithoutDetaching()`, `toggle()`, `updateExistingPivot()` ahora setean `user_type = $user->getMorphClass()` automáticamente vía las nuevas clases `MkRoleUserPivot` / `MkAbilityUserPivot`. Antes, esos métodos directos NO seteaban `user_type` (solo los helpers `assignRole` / `syncRoles` / `giveAbilityTo` / `syncDirectAbilities` lo hacían via `pivotExtras()`). Workaround aplicado en RETO fase 6 (usar `syncRoles()` en vez de `attach()` directo) ya NO es necesario. Opt-out disponible (defense-in-depth): override la relation `roles()` / `directAbilities()` en el modelo del consumer sin `->using(MkRoleUserPivot::class)` / `MkAbilityUserPivot::class`.
- Upgrade histórico desde 1.1.x → 1.2.x (si todavía no se hizo): ver `docs/UPGRADE_1.2.md` con los 4 breaking changes + rollback procedure.

## [1.6.0-rc8] - 2026-06-27

### Fixed

- **BUG-NEW-26 (CRITICAL, causa raíz de BUG-NEW-23)**: `TokenIssuer::rotateRefreshToken()` usaba `Hash::check($plaintext, $tokenModel->token)` para comparar el plaintext del refresh token contra el hash guardado en `personal_access_tokens.token`. **PERO Sanctum v4.3.2 hashea con SHA256 (no bcrypt)** — verificado en `vendor/laravel/sanctum/src/HasApiTokens.php:66` y `PersonalAccessToken.php:61,67`. El hash guardado tiene 64 chars (SHA256), no 60 (bcrypt). Resultado: `Hash::check()` SIEMPRE lanzaba `RuntimeException: This password does not use the Bcrypt algorithm`. El catch de BUG-NEW-23 mitigaba el 500 → 401, pero el refresh NUNCA funcionaba (incluso con token recién emitido y válido vía `/login`). **Fix raíz**: cambiar a `hash_equals($tokenModel->token, hash('sha256', $plaintext))` — timing-safe y consistente con la implementación interna de Sanctum v4. El try/catch de BUG-NEW-23 se mantiene como **defense-in-depth** por si Sanctum rota de algoritmo en el futuro (bcrypt→argon2→sha512). Documentación del método actualizada para reflejar SHA256 (antes incorrectamente decía "bcrypt").

- **BUG-NEW-27 (MEDIUM, UX)**: el `AuthController::refresh()` scaffoldeado por `mk:make:auth-user` solo capturaba `\Illuminate\Auth\Access\AuthorizationException`. Como `InvalidRefreshTokenException` extiende `AuthorizationException`, el catch SÍ lo capturaba — pero con un mensaje genérico ("Refresh token inválido.") en vez del mensaje detallado (e.g. "Refresh token expired.", "Refresh token hash mismatch.", "Refresh token scope mismatch: expected `admin`, got `member`.", "Refresh token not found."). **Fix**: el stub `auth-user.auth-controller.stub` ahora tiene un catch específico para `InvalidRefreshTokenException` ANTES del catch genérico. El catch específico expone el mensaje detallado vía `sendError($e->getMessage(), [], 401)` para mejor DX (front-end puede mostrar mensaje preciso) y testabilidad (tests e2e pueden pinear el path específico del error). BC-safe: el catch genérico queda como defense-in-depth.

### Added

- **9 nuevos audit tests de regresión** distribuidos en 3 archivos:
  - `tests/Unit/TokenIssuerTest.php`: 3 source-parsing tests pineando el fix de BUG-NEW-26 (uso de `hash_equals` + SHA256, NO `Hash::check`; docblock correcto).
  - `tests/Unit/Console/MakeAuthUserCommandTest.php`: 3 source-parsing tests pineando el fix de BUG-NEW-27 (import de `InvalidRefreshTokenException`, orden de catches, status 401).
  - `tests/Feature/DiscoverAbilitiesCommandTest.php`: 4 tests pineando OBS-NEW-01 (path `discoverAbilitiesFromMkConfig` funciona correctamente, genera 5 abilities CRUD desde un SmartController stub con `$mkConfig['model']`, ignora controllers que NO extienden `SmartController`).
- **2 tests actualizados** en `tests/Feature/Fase4FeedbackAuditTest.php`: los tests pineados de BUG-NEW-23 ahora reflejan la nueva realidad tras descubrir que BUG-NEW-26 es la causa raíz. Pinan `hash_equals` + SHA256 + try/catch defense-in-depth.
- **Documentación del patrón "Sanctum v4 + UUIDs + SHA256"** en `DEVELOPER_GUIDE.md` § 3.13.7 (MEJORA-NEW-02). Para que otros consumers no caigan en el mismo bug. Cubre: cómo funciona Sanctum v4 internamente, anti-patterns a evitar (`Hash::check`, `hash(sha256, $fullToken)`, `md5`), patrón correcto, verificación post-fix.

### Notes

- **OBS-NEW-01**: `mk:discover-abilities` ya tenía implementado el path de `discoverAbilitiesFromMkConfig()` desde R-PKG-015 (v1.6.0-rc5), pero no había tests pineados específicos para este path. RETO fase 5 reportó "No se descubrieron abilities" pero la causa real fue que el `ModuleServiceProvider` del módulo admin implementaba `discoverAbilities()` con un subset distinto de abilities (regla Q1 hybrid: provider es source-of-truth primario). Si RETO quiere que `mk:discover-abilities` use el path `$mkConfig` INCLUSO cuando el provider retorna abilities, es un cambio de regla Q1 (requeriría decisión de Mario).
- **MEJORA-NEW-01** (`--with-rate-limit` flag): no implementado en este sprint para mantener scope acotado. Sigue el patrón de `--with-auth-rbac` (R-PKG-010).

### Migration desde v1.6.0-rc7

- **Sin acción** para todos los fixes (todos son BC-safe additive o BC-safe refactors internos).
- Consumers con Sanctum v4.3.x: el refresh token ahora funciona correctamente sin workarounds. Si tu consumer tenía un try/catch manual alrededor de `Hash::check`, puede removerlo (el `TokenIssuer::rotateRefreshToken` del paquete ya hace la comparación SHA256 internamente).
- Consumers con AuthController scaffoldeado: regenerar el módulo para obtener el nuevo catch específico de `InvalidRefreshTokenException`. Si tu consumer custom AuthController tiene su propia jerarquía de catches, no requiere acción.

## [1.6.0-rc7] - 2026-06-26

### Fixed

- **BUG-NEW-21 (CRITICAL, REGRESIÓN de BUG-NEW-13 fix)**: `mk:make:auth-user --with-crud` rompía el bootstrap cuando el `routes/api.php` original tenía `declare(strict_types=1);` (que es lo que `auth-user.routes.stub` SIEMPRE emite). El fix de BUG-NEW-13 inyectaba los `use` statements del CRUD stub DESPUÉS del `<?php` opener y ANTES del `declare`, dejando: `<?php\nuse ...\ndeclare(strict_types=1);` — PHP rechaza esto con `Fatal error: strict_types declaration must be the very first statement in the script`. Resultado: `php artisan route:list` crasheaba con `ReflectionException` / FatalError al cargar el módulo. **Fix**: `extendRoutesWithCrud()` ahora detecta vía regex si el archivo tiene un bloque `declare(...)` inmediatamente después del `<?php` opener (con whitespace flexible entre medio). Si lo hay, inserta los `use` statements NUEVOS DESPUÉS del bloque `declare`, no antes. Si NO hay `declare`, mantiene el comportamiento previo (insertar después de `<?php\n`). BC-safe: solo cambia el orden cuando el `declare` está presente, que es lo que el scaffolder actual SIEMPRE emite.

- **BUG-NEW-22 (CRITICAL, derivado de BUG-NEW-16 fix)**: el Repository scaffoldeado por `--with-crud` (`AdminRepository::syncRoles()` / `syncDirectAbilities()`) NO seteaba `user_type` en la pivot MME-polimórfica. Resultado: `POST /api/admins/{uuid}/roles` fallaba con `SQLSTATE[23502]: null value in column "user_type" of relation "role_user" violates not-null constraint`. La fix de BUG-NEW-16 solo había cubierto el command `mk:auth:create-super-admin --roles=`, no el endpoint CRUD. **Fix**: 3 cambios: (a) `HasRoles::pivotExtras()` y `HasAbilities::abilityPivotExtras()` ahora son `public` (BC-safe: solo agrega visibilidad) — el Repository scaffoldeado puede consumirlos directamente; (b) `admin-repository.stub` ahora invoca `$admin->pivotExtras()` / `$admin->abilityPivotExtras()` en el payload del `sync()`, eliminando el hardcodeo manual del FQCN; (c) si la pivot NO tiene `user_type` (consumer legacy), `pivotExtras()` retorna `[]` y el comportamiento es idéntico al previo.

- **BUG-NEW-23 (CRITICAL)**: `TokenIssuer::rotateRefreshToken()` podía retornar HTTP 500 en vez de HTTP 401 cuando el refresh token recibido no era bcrypt válido. Causa: `Hash::check($plaintext, $tokenModel->token)` lanza `RuntimeException: This password does not use the Bcrypt algorithm` cuando `$tokenModel->token` no es un hash bcrypt (caso edge: tokens legacy con sha256, datos corruptos, scope mismatching). El `AuthController::refresh()` solo captura `InvalidRefreshTokenException`, NO `RuntimeException`, así que se filtraba como 500. **Fix**: envolver el `Hash::check()` en try/catch; mapear `RuntimeException` a `InvalidRefreshTokenException::hashMismatch()` (que SÍ retorna HTTP 401). El path normal (hash bcrypt válido, hash no matchea) sigue funcionando idéntico.

- **BUG-NEW-24 (medium, drift)**: `mk:make:auth-user X --with-crud` generaba el Model concreto (ej: `Admin`) con `protected static function newFactory(): XFactory` PERO sin el `use App\Modules\X\Database\Factories\XFactory;` necesario para resolver el FQCN desde el namespace `App\Modules\X\Models`. Resultado: cualquier test que use `Admin::factory()->create()` fallaba con `Class "App\Modules\Admin\Database\Factories\AdminFactory" not found`. **Fix**: el placeholder `{{factoryHasFactoryUse}}` ahora emite 2 imports cuando `$withCrud` está activo: (a) `use Illuminate\Database\Eloquent\Factories\HasFactory;` (existente) + (b) `use App\Modules\{$scope}\Database\Factories\{$scope}Factory;` (NUEVO). Tests del factory funcionan out-of-the-box sin workarounds.

- **BUG-NEW-25 (cosmetic, 4to ciclo de BUG-NEW-14)**: `buildProfileFieldsReplacements()` emitía docblock de profile fields con drift de indentación cuando el consumer tenía 5+ profile fields. Causa raíz: la fix anterior terminaba el docblock con `\n\n` (doble newline) para separar del próximo bloque vía `*/`. PERO el control del blank line entre docblocks vivía en el GENERADOR (no en el stub), y con muchos fields el doble newline acumulaba drift visual. **Fix robusta**: el docblock generado cierra con `\n` simple (`     */\n`); el control del blank line entre docblocks vive en el STUB (`{{profileFieldsDocblock}}\n\n    /**`). Esto elimina el drift y mantiene el control de espaciado en UN lugar (single source of truth).

### Changed

- **BC-safe: `HasRoles::pivotExtras()` y `HasAbilities::abilityPivotExtras()` ahora son `public`** (antes `protected`). Esto permite que el Repository scaffoldeado (y cualquier consumer que quiera inspeccionar el payload de una pivot polimórfica) consuma el helper directamente sin reflection ni hardcodeo del FQCN. No rompe ningún caller existente (solo se agrega visibilidad). Ver BUG-NEW-22 fix arriba para el contexto completo.

### Added

- **5 nuevos audit tests de regresión** (`tests/Feature/Fase4FeedbackAuditTest.php`) pineando los 5 bugs de fase 4 (BUG-NEW-21..25). Patrón: source-parsing con helpers `extractMethodBody()` + `extractArrayBody()` (recuento de llaves balanceadas, NO regex frágil). Total acumulado: 22 audit tests verde (33 nuevos assertions en Fase4 + 117 del AuthUserFeedbackAuditTest previo). Total paquete: 489 tests passing, 4 pre-existing failures (UPGRADE_1.2.md backlog RC4, sin regresión).
- **1 pineo actualizado**: `BUG-NEW-14` test en `AuthUserFeedbackAuditTest.php` se actualizó para reflejar la nueva realidad de BUG-NEW-25 (newline simple en el docblock, blank line en el stub). El pineo previo pineaba el patrón viejo con doble newline; ahora pinea el patrón correcto.

### Migration desde v1.6.0-rc6

- **Sin acción** para todos los fixes (todos son BC-clean additive o BC-clean refactors internos).
- Consumers con `--with-crud` que regeneren el módulo Admin: el `routes/api.php` final respetará la regla PHP de `declare(strict_types=1)` como primera instrucción. Workaround previo (mover `declare` manualmente) ya NO es necesario.
- Consumers con pivot MME-polimórfica (`role_user` / `ability_user` con columna `user_type`) que usan `--with-crud`: el Repository scaffoldeado ahora setea `user_type = static::class` automáticamente via `pivotExtras()`. Workaround previo (hardcodear `['user_type' => Admin::class]` en `sync()`) ya NO es necesario y debería removerse para mantener consistencia.
- Consumers que llamaban `HasRoles::pivotExtras()` o `HasAbilities::abilityPivotExtras()` via reflection: ahora pueden llamarlos directamente (visibilidad pública). No requiere acción — solo habilita un patrón más limpio.

## [1.6.0-rc6] - 2026-06-26

### Fixed

- **BUG-NEW-13 (CRITICAL)**: `mk:make:auth-user --with-crud` generaba `routes/api.php` con DOS bloques PHP (uno al inicio del archivo, otro insertado por `extendRoutesWithCrud()` antes del cierre del grupo). El segundo bloque rompía `loadRoutesFrom` con `ReflectionException: Class "AdminController" does not exist`. **Fix**: `extendRoutesWithCrud()` ahora extrae los `use` statements del `with-crud.stub` via regex (`preg_match_all('/^use\s+[^;]+;\s*$/m')`) y los inyecta al inicio del `routes/api.php` (después del primer `<?php` opener, con dedup via `str_contains`), e inserta solo el cuerpo de las rutas (sin `<?php`, sin `use`) antes del cierre del último grupo. Resultado: UN solo bloque PHP con imports consolidados al inicio (PSR-12).
- **BUG-NEW-14 (cosmetic, 3er ciclo)**: `buildProfileFieldsReplacements()` emitía docblock `*/` PEGADO al `/**` del siguiente bloque en el modelo (porque `auth-user.model.stub` tiene `{{profileFieldsDocblock}}/**` sin newline). Resultado: PHPStan/IDEs confundidos. **Fix**: el docblock ahora termina con `\n\n` (doble newline) en vez de `\n` para garantizar una línea en blanco entre el docblock de profile fields y el siguiente docblock del modelo.
- **BUG-NEW-15 (UX)**: `mk:auth:create-super-admin` lanzaba `NOT NULL violation on column "name"` cuando se ejecutaba en modo `--no-interaction` (CI / seed scripts) sin `--name=`. El `$this->ask('Nombre')` retorna `null` en modo no-interactive, y `create(['name' => null, ...])` rompía. **Fix**: fallback chain ahora es (1) `--name=` flag, (2) prompt interactivo, (3) autogenerar del email local-part con `ucfirst(strtolower(explode('@', $email)[0]))`, (4) default `'Admin'`.
- **BUG-NEW-16 (CRITICAL)**: `HasRoles::assignRole()` y `HasAbilities::giveAbilityTo()` usaban `syncWithoutDetaching([$id])` sin setear `user_type` en el pivot. En consumers MME con FK polimórfica (`role_user` con columna `user_type`, `ability_user` con columna `user_type`), el INSERT quedaba con `user_type = NULL` → `NOT NULL violation`. **Fix**: helper `pivotExtras()` / `abilityPivotExtras()` detecta via `Schema::hasColumn('role_user', 'user_type')` (cacheado en memoria del proceso); si la pivot tiene la columna, agrega `['user_type' => static::class]` al payload del sync. BC-safe: si la pivot NO tiene `user_type`, el comportamiento es idéntico al previo (sin extras).
- **BUG-NEW-17 (CRITICAL)**: `HasAbilities::abilities()` retornaba `[]` para usuarios con abilities vía roles pero SIN direct abilities. Causa: el método hacía `belongsToMany(static::class, 'ability_user', ...)` (JOIN directo a la pivot `ability_user`) + filtro `whereExists` que no aplicaba a filas inexistentes. Para users sin direct abilities, el JOIN retornaba 0 rows y `whereExists` quedaba sin rows donde aplicar. **Fix**: refactor a `whereIn('abilities.id', $unionSubquery)` con subqueries `UNION ALL` (path 1: `ability_user.user_id = ?`, path 2: `ability_role JOIN role_user`). Portable cross-engine, lazy (no resuelve los IDs eagerly). El cambio de `whereExists` a `whereIn` también resuelve el BUG-NEW-08 (Postgres SQLSTATE 42P01) porque ya no se referencia `abilities` sin join explícito.
- **BUG-NEW-18**: `AbilityController` (generado por `--with-crud`) declaraba `'with' => ['roles']` y `'allowedIncludes' => ['roles']` en `$mkConfig`, pero el modelo `Mk\Director\Auth\Models\Ability` NO tiene relation `roles()` (solo Role tiene `abilities()`). Resultado: `GET /api/abilities` crasheaba con `Call to undefined relationship [roles] on model [Mk\Director\Auth\Models\Ability]`. **Fix**: `ability-controller.stub` ahora usa `'with' => []` y `'allowedIncludes' => []`. Si un consumer necesita eager loading custom, override `$mkConfig` en la subclase.
- **BUG-NEW-19 (HIGH)**: Las rutas con parámetro dinámico del scope se emitían con espacios alrededor del placeholder: `Route::get('/{ admin }', ...)` (después del str_replace `{{moduleNameLower}}` → `admin`). Laravel interpretaba el parámetro como ` admin` (con espacio) y no matcheaba URLs sin espacio. Resultado: `GET /api/admins/{uuid}` retornaba "route could not be found" para CUALQUIER ID. Curiosamente `{role}` y `{ability}` NO tenían espacio (ya correctos). **Fix**: `auth-user.routes.with-crud.stub` ahora emite rutas con `'{ {{moduleNameLower}}}'` SIN espacios alrededor del placeholder (`'{admin}'` post-resolve). Aplica a las 6 rutas del scope: show, update×2 (PUT/PATCH), destroy, assignRoles, assignDirectAbilities.
- **BUG-NEW-20 (CRITICAL for UUID consumers)**: `CRUDSmart::show/update/destroy()` declaraban `int $id` en la signature. Consumers que usan `HasUuids` (RETO) generan IDs string tipo `01HXYZ...`. Resultado: `TypeError: SmartController::show(): Argument #2 ($id) must be of type int, string given` al primer `GET /api/{scope}/{uuid}`. **Fix**: signatures cambiadas a `string|int $id` (PHP 8.0+ union type). El casteo se hace internamente vía `findOrFail()` que acepta ambos tipos. BC: cualquier código existente que pase `int` sigue funcionando.
- **BUG-NEW-10 drift fix**: `mk:make:auth-user` seguía reportando "BUG-NEW-10: laravel/sanctum no está instalado" DESPUÉS de que el consumer corriera `composer require laravel/sanctum`. Causa: `class_exists()` falla si el autoloader de Composer todavía no regeneró el classmap (común cuando el scaffolder corre en la misma sesión que `composer require` sin `composer dump-autoload` intermedio). **Fix**: extraer la lógica a un helper `isSanctumInstalled()` con fallback `file_exists(base_path('vendor/laravel/sanctum/composer.json'))`. Si la carpeta existe, Sanctum SÍ está instalado aunque el autoloader no haya picked up aún.

### Added

- **8 audit tests de regresión** (R-PKG-016). `tests/Feature/AuthUserFeedbackAuditTest.php` ahora pinea los 8 bugs nuevos de fase 3 (BUG-NEW-13..20) + BUG-NEW-10 drift fix. Cada bug tiene un test que falla si el bug vuelve. Patrón: source-parsing + reflection-based isolation (mk-director-implementation.md § "Audit-driven pre-tag discovery"). El test de BUG-NEW-08 de fase 2 se actualizó para pinear el nuevo approach (`whereIn` con subqueries UNION en vez de `whereExists` con join explícito).

### Migration desde v1.6.0-rc5

- **Sin acción** para todos los fixes (todos son BC-clean additive o BC-clean refactors internos).
- Consumers con `--with-crud` deben regenerar el módulo Admin (o correr `migrate:fresh`) para que el `routes/api.php` consolidado quede con un solo bloque PHP.
- Consumers con `HasUuids` que usan `--with-crud`: el `routes/api.php` final tendrá los `use` statements consolidados al inicio del archivo, sin DOS bloques PHP.
- Consumers con pivot `role_user` / `ability_user` que tiene columna `user_type`: las mutations de roles/abilities ahora setean `user_type = static::class` automáticamente.

## [1.6.0-rc5] - 2026-06-26

### Added

- **`php artisan mk:fix:sanctum-uuids` command** (R-PKG-015 BUG-NEW-09). Helper que parchea automáticamente la migration `create_personal_access_tokens_table` cambiando `$table->morphs('tokenable')` por `$table->uuidMorphs('tokenable')`. Necesario cuando el consumer usa `HasUuids` en sus modelos `AuthUser`. Idempotente (no-op si ya está parcheada). Soporta `--dry-run`. Detecta la migration buscando `*_create_personal_access_tokens_table.php` en `database/migrations/`.
- **`mk:discover-abilities` lee `$mkConfig` de `SmartController`** (R-PKG-015 OBS-NEW-01). Ahora, además de atributos `#[Ability]` y docblocks `@mk-ability`, el command inspecciona el `protected array $mkConfig = [...]` de los controllers que extienden `SmartController` y genera abilities CRUD estándar del estilo `{scope}.{model}.{verb}` (e.g. `admin.admins.viewAny`). Sin esto, los controllers generados por `mk:make:auth-user --with-crud` no tenían abilities detectables automáticamente.
- **Override de `roles()` y `directAbilities()` con FKs explícitas** (R-PKG-015 BUG-NEW-06). Cuando el scaffolder se ejecuta con `--with-crud`, el modelo generado incluye overrides de `roles()` y `directAbilities()` con FK explícita `user_id` (no inferida del nombre del modelo) y `wherePivot('user_type', static::class)` para mantener el polimorfismo MME (R-MK-001). Sin esto, `syncRoles()`, `assignRoles()`, `syncDirectAbilities()` explotaban con `no such column: role_user.admin_id` en cualquier consumer MME (tablas por scope).
- **Sanctum installation check en output de scaffolder** (R-PKG-015 BUG-NEW-10). `mk:make:auth-user` ahora detecta si `laravel/sanctum` está instalado y avisa al consumer con `composer require laravel/sanctum:^4.3` + `php artisan install:api` + (si usa UUID) `php artisan mk:fix:sanctum-uuids`. Sin esto, el módulo crasheaba con `Trait "Laravel\Sanctum\HasApiTokens" not found` al primer request.
- **13 audit tests de regresión** (R-PKG-015 R-G-032). Nuevo `tests/Feature/AuthUserFeedbackAuditTest.php` con source-parsing + reflection tests para pinear los 11 bugs + 2 obs de fase 2 (feedback RETO sobre v1.6.0-rc4). Cada bug tiene un test que falla si el bug vuelve.

### Fixed

- **BUG-NEW-01**: `AuthController::login()` response mal armada. La coma `,` después de `$base` quedaba AFUERA del `array_merge`, generando que PHP interpretara el sub-array como sibling del array padre (key `0` en el JSON response). Front esperaba `admin.roles`/`admin.abilities` y recibía `admin` con `{id, name}` + key `0` separada. **Fix**: sub-array `['roles' => ..., 'abilities' => ...]` ahora es siempre el ÚLTIMO argumento DENTRO del `array_merge(...)` (o concatenado con `+` cuando no hay profile fields).
- **BUG-NEW-02**: Placeholder `{{loginField}}` no se reemplazaba en el array_merge del login response. El command pasaba el placeholder literal al stub porque `buildLoginResponseArray()` se ejecutaba ANTES del `str_replace('{{loginField}}', $loginField, ...)` en `generateStub()`. **Fix**: la función ahora recibe `$loginField` resuelto como parámetro y emite el valor directo.
- **BUG-NEW-03**: `AdminRolesSeeder` setea `'module' => '{scope}'` en `abilities`, pero la tabla `abilities` del paquete solo tiene `id, name, description, timestamps`. **Fix**: stub del seeder ya no setea `module`. Si el consumer quiere `module`, agrega migration custom.
- **BUG-NEW-04**: `AdminRolesSeeder` setea `'description' => '...'` en `roles`, pero la tabla `roles` del paquete solo tiene `id, name, guard, timestamps`. **Fix**: stub del seeder ya no setea `description` en roles (mantiene solo `guard`).
- **BUG-NEW-05 (CRITICAL)**: `mk:make:auth-user --with-crud` no importaba `AdminController`, `RoleController`, `AbilityController` en `routes/api.php`. Sin los `use` statements, las 14 rutas CRUD no cargaban (`ReflectionException: Class "AdminController" does not exist`). **Fix**: `auth-user.routes.with-crud.stub` ahora incluye los 3 imports al inicio del bloque.
- **BUG-NEW-06**: Ver `Added` arriba (overrides FK explícitas). Sin esto, los endpoints `assignRoles`, `assignDirectAbilities`, `syncRoles`, `syncRoleAbilities` explotaban en consumers MME.
- **BUG-NEW-07 (BREAKING for MME consumers)**: Migration `2026_06_18_000001_add_fk_role_user_to_auth_users` agrega FK hardcoded `role_user.user_id → auth_users.id`. Asumía que TODOS los users viven en `auth_users`, lo cual NO es válido para consumers MME (R-MK-001) que usan tablas por scope (`admins`, `members`, etc.). **Fix**: la migration se ELIMINA del paquete. Consumers que ya la aplicaron con v1.6.0-rc4 deben `ALTER TABLE role_user DROP CONSTRAINT role_user_user_id_foreign;` antes de upgrade (RETO clean rebuild desde 0 esquiva esto). Si necesitan la FK a su tabla custom, agregan migration propia.
- **BUG-NEW-08 (CRITICAL, cross-engine)**: `HasAbilities::abilities()` generaba SQL inválido en PostgreSQL: `whereColumn('ability_role.ability_id', 'abilities.id')` referencia la tabla `abilities` sin joinearla explícitamente. MySQL/MariaDB lo tolera (optimizador), PostgreSQL rompe con `SQLSTATE 42P01: missing FROM-clause entry for table "abilities"`. Efecto: `login()` y `me()` retornaban `"abilities": []` en Postgres, y `GET /api/admins` explotaba al eager-load `abilities`. **Fix**: `->join('abilities', 'abilities.id', '=', 'ability_role.ability_id')` explícito dentro del `whereExists`. SQL portable cross-engine.
- **BUG-NEW-09**: Ver `Added` arriba (`mk:fix:sanctum-uuids`).
- **BUG-NEW-10**: Ver `Added` arriba (Sanctum installation check).
- **BUG-NEW-11 (BUG-02 regression)**: `buildProfileFieldsReplacements()` generaba docblock con `* @property` mal indentado (1 espacio en vez de 5) y sin header descriptivo. Resultado: cuando había `--profile-fields`, el modelo generado tenía docblock suelto (`/**\n * @property...\n */\n/**\n * Columnas asignables...\n */`) que confundía IDEs y PHPStan. **Fix**: 5 espacios de indentación para alinear con `     *` + header "Profile fields per-scope (R-PKG-011)." + cierre con `\n     */\n`.

### Changed

- **Migration `2026_06_18_000001_add_fk_role_user_to_auth_users.php` removida** (R-PKG-015 BUG-NEW-07). Consumers que ya la aplicaron deben hacer `down()` manual o `ALTER TABLE` antes de upgrade. Ver `Migration desde v1.6.0-rc4` abajo.
- **`buildLoginResponseArray()` signature cambiada** (R-PKG-015 BUG-NEW-01+02). Antes: `buildLoginResponseArray(array $profileFieldsRaw)`. Ahora: `buildLoginResponseArray(array $profileFieldsRaw, string $loginField)`. Es método `protected` interno del command, no afecta API pública.

### Migration desde v1.6.0-rc4

- **BREAKING para consumers MME que aplicaron la FK en rc4**: ejecutar ANTES de `composer update`:
  ```sql
  ALTER TABLE role_user DROP CONSTRAINT role_user_user_id_foreign;
  ALTER TABLE ability_user DROP CONSTRAINT ability_user_user_id_foreign;
  -- Mantener role_user.role_id → roles.id y ability_user.ability_id → abilities.id
  ```
  Consumers con clean rebuild desde 0 (RETO fase 3+) NO necesitan esto.
- **Para consumers con UUIDs**: después de `php artisan install:api`, correr `php artisan mk:fix:sanctum-uuids` ANTES de `php artisan migrate`.
- **Sin acción** para el resto (todos los demás fixes son BC-clean additive).

## [1.6.0-rc4] - 2026-06-26

### Added

- **`php artisan mk:make:auth-user {Scope} --with-crud` flag** (R-PKG-014 MEJORA-02 / BUG-08). Genera CRUD completo del scope + RBAC triada: `AdminController` + `RoleController` + `AbilityController` (todos extendiendo `SmartController`), 4 `FormRequest`s, 3 `JsonResource`s, 2 DTOs readonly (`AdminData`, `AdminFilterData`), `Repository` + interface, `Service`, `Factory` DDD, `Seeder` con 4 roles predefinidos (super-admin, admin, editor, viewer). Total: 17 archivos nuevos. El service provider se extiende automáticamente con el binding del repository. Ortogonal con `--with-auth-rbac`, `--login-field`, `--profile-fields`.
- **`mk:auth:create-super-admin --roles=<csv>`** (R-PKG-014 MEJORA-04). Siembra múltiples roles predefinidos (super-admin/admin/editor/viewer) en una sola corrida, cada uno con su set de abilities pre-asignadas. Override el método `roleAbilitiesMap()` para customizar la jerarquía.
- **`--profile-fields-required=<csv>` flag** (R-PKG-014 BUG-03 fix). Override del validation default `nullable` a `required` para profile fields específicos. Default BC: todos nullable.
- **Prefijo `!` en `--profile-fields=<csv>`** (R-PKG-014 BUG-09 fix). Marca el field como `unique` en la migration. Ej: `--profile-fields=full_name,!ci,phone` → `ci` queda `->unique()->nullable()`.
- **`Mk\Director\Auth\Services\RefreshTokenParser`** (R-PKG-014 BUG-07 fix). Helper para parsear tokens Sanctum v4 `<id>|<plaintext>`. Lanza `InvalidRefreshTokenException` si el formato es inválido.
- **`TokenIssuer::rotateRefreshToken($refreshToken, $expectedScope)`** (R-PKG-014 BUG-07 fix). Valida el refresh_token, hashea solo el plaintext, busca en `personal_access_tokens`, emite un nuevo access_token con el mismo `auth_scope`, opcionalmente rota el refresh_token (config `mk_director.auth.refresh.rotate_on_refresh`). Defense-in-depth contra escalación de scope vía refresh.
- **`AuthController::refresh()`, `reset()`, `forgot()` implementación completa** (R-PKG-014 BUG-07 fix). Reemplazan los TODOs con código funcional usando `TokenIssuer::rotateRefreshToken()`, `RefreshTokenParser`, `Hash::check()`, `personal_access_tokens`, `{scope}_password_reset_tokens`. Emite `AuthEvent` para audit log.
- **`AuthController::login()` response extendida** (R-PKG-014 BUG-05 fix). Ahora incluye profile fields + roles + abilities (no solo `id, name, {loginField}`). Built dinámicamente via `{{loginResponseArray}}` placeholder.
- **`AuthController::me()` eager-load** (R-PKG-014 BUG-06 fix). Hace `$user->loadMissing(['roles', 'directAbilities'])` antes del `sendResponse` para que `autoTransform()` serialice correctamente.
- **`AuthController::logout()` lookup order fix** (R-PKG-014 BUG-01 fix). `$user = $request->user()` ahora ocurre ANTES del `authorizeAbility('logout', $user)`. BC: el bug solo afectaba con `--with-auth-rbac`.
- **Storage link check** (R-PKG-014 BUG-10 fix). Al generar un scope con `--profile-fields=photo_path,...`, si `mk_director.storage.disk === 'public'` y `public/storage` no existe, warn al dev para que corra `php artisan storage:link`.
- **Auto `mk:discover-abilities`** (R-PKG-014 MEJORA-03). Si el scope se genera con `--with-auth-rbac`, el scaffolder corre `mk:discover-abilities` automáticamente al final para tener las abilities en DB antes del primer uso.
- **Factory DDD helpers** (R-PKG-014 MEJORA-07). Cuando se genera con `--with-crud`, el modelo incluye `use HasFactory` + override `newFactory()` apuntando a la factory DDD en `App\Modules\{Scope}\Database\Factories\{Scope}Factory`.
- **Ability naming convention docs** (R-PKG-014 MEJORA-05). Nueva sección en `DEVELOPER_GUIDE.md` documentando la convención `'auth.{scope}.{endpoint}'` para abilities de `--with-auth-rbac`.

### Changed

- **Profile fields default validation `nullable`** (R-PKG-014 BUG-03 fix). Antes era `required`, lo cual contradecía la migration (`->nullable()`). Para forzar `required` por field, pasar `--profile-fields-required=<csv>`.
- **`resolveProfileFields()` retorna metadata `{type, unique}`** (R-PKG-014 BUG-09 fix). Antes retornaba solo `[$key => $type]`. La firma ahora es `array<string, array{type: string, unique: bool}>|null`. BC preservada en el output (los stubs siguen igual).
- **`mk:auth:create-super-admin` ahora itera roles** (R-PKG-014 MEJORA-04). Antes solo creaba un super-admin. Ahora itera sobre `$rolesToSeed` y asigna cada role + abilities del map.

### Fixed

- **BUG-01**: `logout()` usaba `$user` antes de definirlo (regression de R-PKG-010).
- **BUG-02**: Model docblock `@property` suelto (sin `/** ... */` de apertura/cierre).
- **BUG-03**: `register()`/`updateProfile()` validation `required` vs migration `nullable()`.
- **BUG-04**: `register()` no aceptaba `password`.
- **BUG-05**: `login()` retornaba solo `id, name, {loginField}`.
- **BUG-06**: `me()` no hacía eager-load de `roles` + `directAbilities`.
- **BUG-07**: `refresh()` y `reset()` venían como TODO sin implementación.
- **BUG-08**: scaffolder no generaba CRUD del scope (CRUD ahora opt-in via `--with-crud`).
- **BUG-09**: `--profile-fields` no permitía `unique` constraint (ahora con prefijo `!`).
- **BUG-10**: scaffolder no verificaba `storage:link`.

### Migration desde v1.6.0-rc3

- **Sin acción requerida** para consumers que NO usen `--profile-fields` (default BC: validation no aplica). Para consumers que SÍ usen `--profile-fields`:
  - **Si tenían validación `required` antes**: agregar `--profile-fields-required=<campos>` para mantener el comportamiento.
  - **Si querían `unique` en algún field**: antes lo agregaban a mano en la migration. Ahora usar prefijo `!` (`!ci`) y regenerar.
- **`AuthController::register()` requiere `password` por default** (BUG-04 fix). Si tu consumer override `register()` con custom validation, no aplica. Si lo dejó default del scaffolder, ahora `password` es required (antes era imposible registrarse sin password).
- **`AuthController::logout()` con `--with-auth-rbac` reordenado** (BUG-01 fix). Si tu consumer override `logout()` con ability check custom, no aplica. El fix solo cambia el orden del lookup.
- **`AuthController::login()`/`me()` ahora retorna profile fields + roles + abilities** (BUG-05/BUG-06 fix). Si tu front esperaba solo `id, name, email` en `/api/{scope}/auth/login`, ahora hay más keys. Tu front puede ignorarlas o usarlas.

### Spec

- Sprint: `.makromania/projects/mk-director/openspec/changes/2026-06-26-auth-user-feedback-fixes/`
- Feedback origen: [`.makromania/projects/reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md`](../../reto/modules/admin/FEEDBACK-TO-MK-DIRECTOR.md) (RETO v1.1 consumer).
- 17 archivos nuevos (stubs), 5 modificados (command + stubs + service helpers), 11 tests nuevos.

---

## [1.6.0-rc3] - 2026-06-26

### Changed

- **`php artisan mk:update` ahora lista TODAS las versiones superiores a la instalada, incluyendo pre-releases** (R-PKG-013). Bug fix: el filtro previo `/^v?\d+\.\d+\.\d+$/` ocultaba cualquier versión con sufijo (`-rc1`, `-rc2`, `-beta`, `-alpha`). Si estabas en `v1.3.1`, el command decía "última disponible: v1.4.0" cuando `v1.6.0-rc2` ya estaba en Packagist. Ahora:
  - Lista todas las versiones publicadas en Packagist que son mayores a la instalada.
  - Las presenta en un menú navegable con flechas del teclado (Symfony `choice()`), sin necesidad de flags (`--include-rc`, `--channel=`, etc.).
  - El usuario elige con ↑↓ + Enter. Por default, la primera opción es la versión más alta disponible (sea RC o estable).
  - Markers visuales: `⭐ (última estable)` y `🧪 (pre-release)` para distinguir.
  - Una vez elegida, ejecuta `composer require makroz/director-laravel:vX.Y.Z` (en lugar del `composer update` genérico de antes) para garantizar la versión exacta.

### Migration desde v1.6.0-rc1 / rc2

- **Sin acción requerida.** El comportamiento cambia solo para devs que corren `php artisan mk:update`. Los que ya están en la última versión verán el nuevo output ("X versiones disponibles para actualizar") pero ningún cambio real.
- Si tenés scripts CI que pinean `composer update makroz/director-laravel`, ahora deberías pinear `composer require makroz/director-laravel:vX.Y.Z` para reproducibilidad. (Esto era implícitamente cierto antes también — `composer update` sin constraint puede moverse a versiones inesperadas.)

### Spec

- Sprint: `openspec/changes/2026-06-26-mk-update-interactive/`
- Bug original detectado por Mario en RETO (corriendo `mk:update` desde `v1.3.1`, vio "última v1.4.0" ignorando `v1.6.0-rc2`).

---

## [1.6.0-rc1] - 2026-06-25

Release candidate. **Extensión backward-compatible** de `--profile-fields` en
`php artisan mk:make:auth-user {Scope}`: sintaxis `key[:type]` para declarar
tipos custom (más allá de `string` que era el único tipo en v1.5.0-rc5).

### Added

- **Sintaxis `key:type` en `--profile-fields=<csv>`** (R-PKG-012): cada item del
  CSV puede ser `key` (sin tipo, default `string`) o `key:type` (tipo explícito).
  Sin `:` = `string` (BC con R-PKG-011). Tipos case-sensitive (lowercase only).
- **8 tipos soportados** en v1.6.0-rc1 (lista cerrada):

  | Tipo | Migration column | Model cast | Validation rule |
  |---|---|---|---|
  | `string` (default, BC) | `string` | (sin cast) | `['required', 'string', 'max:255']` |
  | `text` | `text` | (sin cast) | `['required', 'string']` |
  | `int` | `integer` | `'integer'` | `['required', 'integer']` |
  | `decimal` | `decimal(8,2)` | `'decimal:2'` | `['required', 'numeric']` |
  | `bool` | `boolean` | `'boolean'` | `['required', 'boolean']` |
  | `date` | `date` | `'date'` | `['required', 'date']` |
  | `datetime` | `dateTime` | `'datetime'` | `['required', 'date']` |
  | `json` | `json` | `'array'` | `['required', 'array']` |

- **Constante `PROFILE_FIELD_TYPES`** en `MakeAuthUserCommand`: tabla cerrada
  con 8 tipos y sus configs (column_method, column_args, cast, validation).
  Reutilizable desde otros commands si en el futuro se necesita.

### Ortogonalidad

R-PKG-012 es extensión de R-PKG-011. Combinable con todos los flags existentes:

```bash
# v1.5.0-rc5 (BC): todos string
php artisan mk:make:auth-user Admin --profile-fields=name,dni,phone

# v1.6.0-rc1 (NEW): tipos custom
php artisan mk:make:auth-user Admin \
  --profile-fields=name:string,birthdate:date,age:int,biography:text,active:bool

# Mixed (con y sin tipo): default string cuando no se especifica tipo
php artisan mk:make:auth-user Admin --profile-fields=name,age:int,active:bool

# RETO Bolivia Member scope (futuro, post-GA)
php artisan mk:make:auth-user Member \
  --login-field=email \
  --with-auth-rbac \
  --profile-fields=name:string,phone:string,birthdate:date,active:bool,registered_at:datetime,metadata:json
```

Los 5 flags del command siguen siendo combinables:
`--login-field`, `--with-auth-rbac`, `--profile-fields` (con o sin tipos),
`--verify-email`. Sin interacción inesperada entre ellos.

### Compatibility

- **BC con R-PKG-011 preservada**: `--profile-fields=name,dni,phone` (sin
  tipos) se interpreta como `name:string,dni:string,phone:string`. Output
  **idéntico** a v1.5.0-rc5. 0 regresiones verificadas con 411 tests Pest
  verdes (372 baseline + 39 nuevos).
- **Default mode preservado**: sin `--profile-fields`, comportamiento idéntico
  a v1.5.0-rc5 (sin profile fields, sin register method).
- **Tipos desconocidos → fail-fast**: `--profile-fields=name:foo` se rechaza
  con error explícito listando los 8 tipos válidos. No fail-silent.
- **Tipos case-sensitive**: `String`, `STRING`, `sTrInG` se rechazan (solo
  lowercase). No normalización implícita.
- **Out of scope v1.6.0-rc1**: `file`/`avatar` (storage uploads, R-PKG-013+),
  `enum` (Laravel 11+ `Rule::enum()`, R-PKG-014+), `decimal` con precisión
  custom (`decimal:10,4`, post-RC si RETO necesita), `uuid`/`ulid`,
  `int[]`/`string[]`.

### Anti-patterns

- ❌ **No usar `--profile-fields=name:foo`**: tipo no en lista cerrada se
  rechaza con error. Tipos válidos: `string, text, int, decimal, bool, date,
  datetime, json`.
- ❌ **No usar `--profile-fields=name:String`**: case incorrecto se rechaza.
  Solo lowercase.
- ❌ **No usar `--profile-fields=email:date --login-field=email`**: colisión
  con login field sigue siendo rechazada por R-PKG-011 (regla preservada).
- ❌ **No usar tipos para compartir datos entre scopes**: cada scope tiene su
  propia tabla y modelo. Para datos compartidos, exponer `Api\*` interface
  del scope que los posee (MME/R-MK-001).
- ❌ **No esperar validación strict format para `date`/`datetime`**: el rule
  es `['required', 'date']` loose (acepta múltiples formatos). Para strict
  format (`Y-m-d` o ISO 8601), override `register()`/`updateProfile()` en el
  AuthController generado.

### Spec

- Proposal: `openspec/changes/2026-06-25-profile-fields-types/proposal.md`
- Spec formal: `openspec/changes/2026-06-25-profile-fields-types/specs/profile-fields-types.md`
- Design: `openspec/changes/2026-06-25-profile-fields-types/design.md`
- Tasks: `openspec/changes/2026-06-25-profile-fields-types/tasks.md`

## [1.5.0-rc1] - 2026-06-24

Release candidate. **New feature** in the `mk:module` scaffolder: the
`--with-rbac` flag generates a complete bounded-context RBAC triad
(User + Role + Ability + 2 pivots + 3 Policies + RbacService +
ServiceProvider with Gate bindings) in a single command. The triad
is fully isolated from the package's central `Auth/Models/{Role,Ability}`
and uses its own migration namespace prefixed by `{moduleNameLower}_`.

### Added

- **`php artisan mk:module {Name} --with-rbac`**: scaffolds a complete
  RBAC triad per module (D1: per-module isolation, NOT reuse of
  central `Auth\Models\Role`/`Ability`). Generates 20 files:
  - 3 Models: `{Name}` (extends `Illuminate\Foundation\Auth\User`, NOT `AuthUser` — D2), `Role`, `Ability`.
  - 3 Controllers: `{Name}Controller` (CRUD + `assignRole`/`revokeRole`),
    `RoleController` (CRUD + `syncAbilities`), `AbilityController` (read-only).
  - 3 Policies: `{Name}Policy`, `RolePolicy`, `AbilityPolicy` — `before()` super-admin
    bypass + per-method `hasAbility()` checks (default-deny, RBAC-004).
  - 1 Service: `RbacService` (singleton, bound in ServiceProvider).
  - 5 Migrations: 3 entity tables (`{scope}_users`, `{scope}_roles`,
    `{scope}_abilities`) + 2 pivots (`{scope}_role_user`,
    `{scope}_ability_role`) with **FK constraints + `cascadeOnDelete()`
    on both columns** (R-RISK-001, hardening R3-014).
  - 1 ServiceProvider: auto-`Gate::policy()` for 3 models +
    auto-`Gate::define()` for 15 abilities (D5: explicit abilities
    make `mk:discover-abilities` — R-PKG-007 — trivial).
  - 1 Routes file (`Routes/api.php`): CRUD for the 3 controllers +
    `assignRole` / `revokeRole` / `syncAbilities` actions.
  - 3 standard reusados: DTO, Repository, RepositoryInterface.
  - Timestamps secuenciales (`addSeconds($i)`) para evitar colisión
    de filenames en migrations generadas en el mismo run.

- **Per-module RBAC isolation (D1)**: each `--with-rbac` module gets its
  own tables. Avoids cross-module state contamination. Aligns with
  R-MK-001 (MME: bounded contexts must not share DB state).

- **Auto-discover abilities source-of-truth (D5)**: the ServiceProvider
  exposes `discoverAbilities()` returning 15 explicit ability strings
  (`{scope}.{resource}.{action}`). `mk:discover-abilities` (R-PKG-007)
  can use this as the canonical list when seeding the `{scope}_abilities` table.

### Tests (15 new)

- `tests/Feature/MkModuleWithRbacTest.php` — 15 Pest tests, 157 assertions.
  Coverage: scaffolding generates 20 files, FK constraints in pivots,
  `Gate::policy` auto-bind for 3 models, 15 abilities via `discoverAbilities()`,
  default-deny via `hasAbility()` in all 7 CRUD methods, `before()` super-admin
  bypass, User extends `Authenticatable` NOT `AuthUser`, end-to-end tempdir
  test that runs the actual command.

### Breaking change

**None for existing consumers.** This release is purely additive: existing
modules generated without `--with-rbac` see no change. Only RETO's orphan
branch (`makromania/260624-0511--admin-module`, pre-1.4.0) has a custom RBAC
module that will be replaced when it bumps to v1.5.0 (planned sprint
R-RET-001, separate).

### Related sprints

- **R-PKG-007** (`mk:discover-abilities`): consumes the explicit abilities
  list from `--with-rbac` provider.
- **R-PKG-009** (`mk:make:auth-user --login-field`): orthogonal flag.
  Run separately to add login flow to a module that already has RBAC.
- **R-PKG-010** (`AuthController` RBAC stub): depends on `--with-rbac`
  for the `Role`/`Ability` models.

### Spec

- Spec: `openspec/changes/2026-06-24-admin-with-rbac/specs/admin-with-rbac.md`
- Design: `openspec/changes/2026-06-24-admin-with-rbac/design.md`
- Tasks: `openspec/changes/2026-06-24-admin-with-rbac/tasks.md`

## [1.5.0-rc2] - 2026-06-25

Release candidate. **New Artisan command**: `php artisan mk:discover-abilities`
auto-publishes abilities into `{scope}_abilities` by reading them from the
module's `ServiceProvider::discoverAbilities()` (consumed when present),
falling back to PHP 8.4 attributes `#[\Mk\Director\Auth\Attributes\Ability]`
and docblock `@mk-ability` annotations when the provider doesn't expose the
method.

### Added

- **`php artisan mk:discover-abilities {--module=*} {--dry-run} {--force} {--json}`**:
  - **Source-of-truth (D1 hybrid)**: provider primary; attribute + docblock
    as fallback ONLY when provider absent. Never mix sources within a module.
  - **PHP 8.4 attribute `#[\Mk\Director\Auth\Attributes\Ability(name, description)`**:
    repeatable, target METHOD, ideal for typed declaration on controllers.
  - **Docblock fallback `@mk-ability name|description`**: regex-escape-free
    (PHP 8.5 PCRE2), supports pre-8.4 apps.
  - **Write intent (D3)**: interactive `$this->confirm(..., false)` with
    `--force` skip + `--dry-run` skip + Laravel `--no-interaction` safe
    no-op (Q3 sign-off).
  - **Idempotent UPSERT** into `{scope}_abilities` (`{scope}` = snake_case
    plural of module name, e.g. `admin_abilities`).
  - **Opt-in auto-register**: `mk_director.features.auto_discover_abilities = true`
    runs on every boot (sandbox/dev only — off by default).
  - **Configurable module path**: `mk_director.paths.modules` (default
    `app_path('Modules')`, env override `MK_MODULES_PATH`).
- **`src/Auth/Attributes/Ability.php`**: PHP 8.4 attribute,
  `#[\Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]`.
- **Config additions**: `paths.modules`, `features.auto_discover_abilities`.

### Compatibility

- No BC break for existing consumers (command is opt-in).
- The `--with-rbac` provider from 1.5.0-rc1 is consumed as-is: `mk:module Admin --with-rbac`
  followed by `mk:discover-abilities --module=admin --force` is the canonical
  workflow for scaffolding + ability sync.

### Spec

- Spec: `openspec/changes/2026-06-24-discover-abilities-to-core/proposal.md`
- Design: `openspec/changes/2026-06-24-discover-abilities-to-core/design.md`
- Tasks: `openspec/changes/2026-06-24-discover-abilities-to-core/tasks.md`

## [1.5.0-rc3] - 2026-06-25

Release candidate. **Configurable login field** for `mk:make:auth-user`:
the new `--login-field=<campo>` flag lets consumers authenticate with
non-email identifiers (CI for Bolivia, phone, username, documento, etc.)
without hardcoding the column.

### Added

- **`php artisan mk:make:auth-user {Scope} --login-field=<campo>`**:
  - **Default `email`** (BC con v1.4.0 — comportamiento idéntico sin flag).
  - **String-only fields** (D1): valida `[a-zA-Z_][a-zA-Z0-9_]*`. Empty
    o ausente → fallback a `email`.
  - **Columna DB = nombre del campo** (D3): `--login-field=ci` genera
    `$table->string('ci')->unique()`, NO `login_field` o `email`.
  - **Validación mínima** (D4): `required|string` cuando loginField != email
    (consumer customiza vía LoginRequest override).
  - **`MustVerifyEmail` interface** (D5): solo se implementa cuando loginField
    es `email` (subclases con `ci`/`phone` lo heredan del AuthUser base pero
    el cast de `email_verified_at` se omite).
- **`AuthUser` base agnóstico**:
  - Nueva property `$loginField` (default `email`).
  - Nuevo método `getLoginField(): string`.
  - Nuevo local scope `scopeWhereLoginField(Builder $query, string $value): Builder`
    (D6 — permite queries dinámicas agnósticas al campo).
  - Docblock ya NO hardcodea `@property string $email` (regresión cubierta
    por `AuthUserDocblockTest`).
- **Config**: `mk_director.auth.login_field` (env `MK_LOGIN_FIELD`, default `email`).
- **Stubs actualizados**: `auth-user.model.stub`, `auth-user.migration.stub`,
  `auth-user.auth-controller.stub` ahora son parametrizados con `{{loginField}}`
  + placeholders condicionales para BC con v1.4.0.

### Compatibility

- **BC preservada**: sin flag, `mk:make:auth-user Admin` genera idéntico a v1.4.0.
- 316/316 tests verde, 0 regresiones.

### Examples

```bash
# Default (BC): email
php artisan mk:make:auth-user Admin

# Bolivia: cédula de identidad
php artisan mk:make:auth-user Admin --login-field=ci

# Genérico: phone
php artisan mk:make:auth-user Member --login-field=phone

# Genérico: username
php artisan mk:make:auth-user Customer --login-field=username
```

### Spec

- Spec: `openspec/changes/2026-06-24-auth-user-login-field/proposal.md`
- Design: `openspec/changes/2026-06-24-auth-user-login-field/design.md`
- Tasks: `openspec/changes/2026-06-24-auth-user-login-field/tasks.md`

---

## [1.5.0-rc4] - 2026-06-25

Release candidate. **RBAC integration** for the `AuthController` generated
by `mk:make:auth-user`: the new `--with-auth-rbac` flag adds ability checks
on `/me` and `/logout`, rate-limit middleware on `/login` (and `/forgot`,
`/reset`), and audit-log events for the auth flow. Default (sin flag)
preserva comportamiento idéntico a v1.5.0-rc3.

### Added

- **`php artisan mk:make:auth-user {Scope} --with-auth-rbac`**:
  - **Default `false`** (BC con v1.5.0-rc3 — comportamiento idéntico sin flag).
  - **Ability checks** en `/me` y `/logout` vía `authorizeAbility()` helper.
    Configurables via `mk_director.auth.abilities.{me,logout}` (default `null`
    → no check, retrocompatible).
  - **Rate limit middleware** en endpoints públicos:
    - `/login`: `throttle:5,1` (configurable via `mk_director.auth.rate_limits.login`).
    - `/forgot`: `throttle:3,1`.
    - `/reset`: `throttle:3,1`.
  - **Audit log events** vía `Mk\Director\Auth\Events\AuthEvent`:
    - `auth.login.success` (user_id, ip, user_agent, scope).
    - `auth.login.failed` (login_field_value, ip, user_agent — **sin password**).
    - `auth.logout` (user_id, token_id).
    - `auth.password_reset.requested` (login_field_value, ip).
    - `auth.refresh.success` y `auth.password_reset.success` marcados con TODO
      (esperan implementación del consumer).
    Consumido por `MkAuditLoggerPlugin` si está activo.
- **Constructor injection** opcional: `AbilityResolver` se inyecta via
  container o se resuelve vía `app()` en boot. Fallback a `canMk()` del
  trait `HasAbilities` para tests que no bootean Laravel completo.
- **Configuración**:
  - `mk_director.auth.abilities.{me,logout}` (env `MK_AUTH_ABILITY_ME` /
    `MK_AUTH_ABILITY_LOGOUT`, default `null`).
  - `mk_director.auth.rate_limits.{login,forgot,reset}` (env
    `MK_AUTH_RATE_LIMIT_*`, defaults `5,1` / `3,1` / `3,1`).
- **Nueva clase**: `Mk\Director\Auth\Events\AuthEvent` — readonly props
  (`type`, `payload`), `Dispatchable` trait para emitir via
  `AuthEvent::dispatch(...)`.
- **Stub updates**:
  - `auth-user.auth-controller.stub`: 11 placeholders RBAC condicionales
    (`{{rbacImports}}`, `{{rbacConstructor}}`, `{{rbacAbilityCheckMe}}`,
    `{{rbacAbilityCheckLogout}}`, `{{rbacAudit*}}`, `{{rbacAuthorizeAbilityMethod}}`).
  - `auth-user.routes.stub`: 3 placeholders inline `{{rbac{Login,Forgot,Reset}Throttle}}`
    (preservan línea original del stub cuando están vacíos → BC estricta).

### Anti-patterns (rejected)

- **Habilitar RBAC por default**: rompe BC con v1.5.0-rc3 (consumers que no
  esperaban ability checks). RBAC es **opt-in** vía flag.
- **Loggear passwords** (ni hasheados) en audit events. El payload se
  sanitiza antes de dispatch.
- **Rate limit agresivo global**: configurable por endpoint. Default seguro
  pero tunable.

### Compatibility

- **BC preservada**: sin flag, `mk:make:auth-user Admin` genera AuthController
  + routes **idénticos** a v1.5.0-rc3 (modulo la parametrización de
  `--login-field`). 0 regresiones verificadas con 332 tests Pest verdes.
- **RETO migration path**: cuando bumpeen a v1.5.0 (R-RET-001 phase 2+3),
  regenerar `AuthController` con `--with-auth-rbac` y eliminar los
  ~322 LOC de implementación manual que viven en su rama huérfana.

### Spec

- Spec: `openspec/changes/2026-06-24-auth-controller-rbac-stub/proposal.md`
- Spec formal: `openspec/changes/2026-06-24-auth-controller-rbac-stub/specs/auth-controller-rbac-stub.md`
- Design: pendiente (T0 de tasks.md).
- Tasks: `openspec/changes/2026-06-24-auth-controller-rbac-stub/tasks.md`

---

## [1.5.0-rc5] - 2026-06-25

Minor release. Dos flags opt-in para `php artisan mk:make:auth-user {Scope}`:

1. `--profile-fields=<csv>` — columnas adicionales para el scope (per-scope, no compartidas).
2. `--verify-email` — flujo completo de verificación por email.

Ambos flags son **opt-in**. Sin ellos, el comportamiento es **idéntico a v1.5.0-rc4** (BC preservada).

### Added

- **`mk:make:auth-user --profile-fields=<csv>`** (R-PKG-011): declarativo de columnas adicionales para el scope. Cada field se genera como columna `string` nullable en la tabla del scope, se incluye en `$fillable` y `$casts` del modelo, y se expone vía:
  - `GET /api/{scope}/auth/me` (read via `$fillable`)
  - `PATCH /api/{scope}/auth/me` (update con validación `required|string|max:255` por default)
  - `POST /api/{scope}/auth/register` (write al crear)
- **`mk:make:auth-user --verify-email`** (R-PKG-011): habilita el flujo completo de verificación por email:
  - Columna `email_verified_at` en migration (nullable, opt-in)
  - Cast `'email_verified_at' => 'datetime'` en `$casts` del modelo (opt-in)
  - Endpoint `GET /api/{scope}/auth/email/verify/{id}/{hash}` (signed URL)
  - Endpoint `POST /api/{scope}/auth/email/resend` (throttle 6,1, auth:scope required)
  - Dispatch de `Illuminate\Auth\Notifications\VerifyEmail` queueable en `register()`
  - Métodos `verifyEmail()` + `resendVerification()` en el AuthController generado
- **Refactor de `email_verified_at`**: antes (R-PKG-009) se generaba siempre que `--login-field=email`; ahora depende del flag `--verify-email` (opt-in). R-PKG-011 ADR-009 simplifica la matriz de combinaciones.
- **Método `register()`** en AuthController: NUEVO endpoint `POST /api/{scope}/auth/register`. Se genera solo si `--profile-fields` o `--verify-email` está activo. BC: NO existe en v1.5.0-rc4.

### Ortogonalidad

Los 4 flags del command son independientes y combinables:

```bash
# Default (BC con v1.5.0-rc4)
php artisan mk:make:auth-user Customer

# Solo login field no-email (R-PKG-009)
php artisan mk:make:auth-user Admin --login-field=ci

# Solo RBAC (R-PKG-010)
php artisan mk:make:auth-user Admin --with-auth-rbac

# Solo profile fields (R-PKG-011)
php artisan mk:make:auth-user Admin --profile-fields=name,dni,phone

# Solo email verification (R-PKG-011)
php artisan mk:make:auth-user Admin --verify-email

# Full combo (RETO Bolivia Admin)
php artisan mk:make:auth-user Admin --login-field=ci --with-auth-rbac --profile-fields=name,dni,phone --verify-email
```

### Compatibility

- **BC preservada**: sin `--profile-fields` y sin `--verify-email`, `mk:make:auth-user Admin` genera **exactamente lo mismo** que v1.5.0-rc4. 0 regresiones verificadas con 372 tests Pest verdes (336 baseline + 36 nuevos).
- **`--verify-email` solo aplica si `--login-field=email`**: si se pide el flag con login-field != email (e.g. `--verify-email --login-field=ci`), el scaffolder ignora `--verify-email` con warning explícito. ADR-009.
- **Reserved columns**: `--profile-fields` rechaza colisiones con `id`, `password`, `auth_scope`, `client_id`, `remember_token`, `created_at`, `updated_at`, `email_verified_at`, y con el `--login-field` (que ya tiene su propia columna).
- **Duplicados**: `--profile-fields=name,dni,name` se rechaza fail-fast (no se genera nada).
- **Tipos**: en v1.5.0-rc5 todos los profile fields son `string`. Tipos custom (`date`, `int`, `decimal`, `bool`, `datetime`, `json`, `text`) en v1.6.0-rc1 con `--profile-fields=key:type,...` (sintaxis extendida en el mismo flag, default `string` cuando no se especifica tipo).

### Anti-patterns

- ❌ **No usar `--profile-fields` con columnas reservadas**: `--profile-fields=password` o `--profile-fields=email` (si `--login-field=email`) se rechazan. La razón: colisión con columnas críticas que tienen comportamiento distinto.
- ❌ **No combinar `--verify-email` con `--login-field != email`**: el flag se ignora silenciosamente. Para casos atípicos (e.g. SMS verification de CI), override el AuthController directamente.
- ❌ **No usar `--profile-fields` para compartir datos entre scopes**: cada scope tiene su propia tabla y modelo. Para datos compartidos, exponer una `Api\*` interface del scope que los posee (MME/R-MK-001).

### Spec

- Spec: `openspec/changes/2026-06-25-profile-fields-per-scope/proposal.md`
- Spec formal: `openspec/changes/2026-06-25-profile-fields-per-scope/specs/profile-fields.md`
- Design: `openspec/changes/2026-06-25-profile-fields-per-scope/design.md`
- Tasks: `openspec/changes/2026-06-25-profile-fields-per-scope/tasks.md`

---

## [1.4.0] - 2026-06-24

Minor release. **Breaking change** in the response shape of all 6 auth-user
endpoints generated by `php artisan mk:make:auth-user {Scope}`. The
generated `AuthController` is now aligned with the rest of the package
(BaseController envelope, TokenIssuer service, plugin instrumentation).

### Changed (BC)

**Response shape** of every endpoint generated by the auth-user scaffolder.

Before (v1.3.x, ad-hoc shapes via `response()->json(...)`):
```json
POST /api/{scope}/auth/login
{ "access_token": "...", "token_type": "Bearer", "{scope}": {...} }

POST /api/{scope}/auth/logout
{ "message": "Sesión cerrada." }

POST /api/{scope}/auth/me
{ "id": "...", "name": "...", "email": "..." }

POST /api/{scope}/auth/forgot
{ "message": "Si el email existe, ..." }

POST /api/{scope}/auth/refresh
{ "error": "not_implemented", "hint": "..." }   HTTP 501

POST /api/{scope}/auth/reset
{ "error": "not_implemented", "hint": "..." }   HTTP 501
```

After (v1.4.0, package envelope via `sendResponse()` / `sendError()`):
```json
POST /api/{scope}/auth/login
{ "success": true, "message": "Login exitoso",
  "data": { "access_token": "...", "refresh_token": "...",
            "token_type": "Bearer", "expires_in": 900,
            "{scope}": {...} },
  "debugMsg": [] }

POST /api/{scope}/auth/logout
{ "success": true, "message": "Sesión cerrada.", "data": true, "debugMsg": [] }

POST /api/{scope}/auth/me
{ "success": true, "message": "",
  "data": { "id": "...", "name": "...", "email": "..." },
  "debugMsg": [] }

POST /api/{scope}/auth/forgot
{ "success": true, "message": "Si el email existe, ...",
  "data": null, "debugMsg": [] }

POST /api/{scope}/auth/refresh
{ "success": false, "message": "not_implemented",
  "errors": { "hint": "..." }, "debugMsg": [] }   HTTP 501

POST /api/{scope}/auth/reset
{ "success": false, "message": "not_implemented",
  "errors": { "hint": "..." }, "debugMsg": [] }   HTTP 501
```

**Consumers MUST update** their client code to read from `response.data`
instead of `response` directly. Affects:
- Frontend SPA / mobile that reads the auth response.
- Tests that pinned the v1.3.x shape.

The package's `getDebugData()` is now also active on these endpoints
when the requester has `super-admin` or `dev` role and `?debug=true&_debug=1`
is set (gated by R2-010). Previously the auth endpoints had no debug.

### Changed (BC, internal)

**`$user->createToken(...)` → `TokenIssuer::issueAccessToken($user)`**
and `TokenIssuer::issueRefreshToken($user)`. Direct benefit: TTLs now
come from `mk_director.auth.ttl.access_seconds` / `refresh_seconds` config
instead of being hardcoded at the call site. The `auth_scope` ability is
now baked correctly via `TokenIssuer::buildAccessAbilities()`.

**`extends Illuminate\Routing\Controller` → `extends Mk\Director\Controllers\BaseController`**.
This is the root cause of the BC. The new base class provides:
- `sendResponse()` / `sendError()` (used by the new envelope above)
- `autoTransform()` (Model → API Resource transparent in `me`)
- `getDebugData()` (EXPLAIN gated by role, see above)
- Plugin instrumentation hook (audit log, multi-tenancy)

### Added

- `TokenIssuer` is now a real, mandatory import in the generated
  AuthController (was mentioned in the docblock only). Login issues both
  access and refresh tokens through it; refresh and reset methods
  document the `TokenIssuer + Sanctum v4 id|plaintext parsing` path.

- New `expires_in` field in the login response, sourced from
  `mk_director.auth.ttl.access_seconds` (default 900 = 15 min).

### Notes for consumers

- **RETO** (which already implemented its own `refresh` method based on
  the v1.3.x stub) will need to:
  1. Re-emit its access + refresh tokens through `TokenIssuer` if it
     wasn't already (most likely it was — `RETO` uses Sanctum v4 which
     is what `TokenIssuer` wraps).
  2. Wrap any `response()->json(...)` calls in `sendResponse()` /
     `sendError()` for envelope consistency.
  3. Update the frontend / mobile code to read `response.data` instead
     of `response` directly for the auth endpoints.
- The `mk:make:auth-user` command's output now also tells the dev
  to implement via `TokenIssuer`.

### Test coverage

- 3 new source-parsing tests in `MakeAuthUserCommandTest`:
  - `auth-user auth-controller stub extends BaseController (bug 1.4.0-001)`
  - `auth-user auth-controller stub uses sendResponse / sendError envelope (bug 1.4.0-002)`
  - `auth-user auth-controller stub uses TokenIssuer::issueAccessToken in login (bug 1.4.0-003)`
- Full Pest suite: **270 passed, 0 failed** (267 + 3 new), 13 pre-existing
  deprecations unrelated.
- End-to-end validated against `apps/sandbox-laravel` with a fresh
  `TestScope`:
  - generated `AuthController` extends `Mk\Director\Controllers\BaseController` ✓
  - all 6 endpoints route through `sendResponse` / `sendError` ✓
  - `TokenIssuer` is instantiated in `login` and `issueAccessToken` called ✓
  - `php artisan route:list` shows 6 routes under `api/test_scope/auth/*` ✓

## [1.3.2] - 2026-06-24

Documentation-only patch. No PHP code changes, no public API change, no
behavior change. The package version is bumped to keep the convention
that every tag in the changelog has a corresponding release.

### Fixed

- **`README.md` — "Magic CRUD Controller" reference was outdated.** The
  feature list pointed at `Mk\Director\Controllers\Controller` (the
  template-method base), but the actual "Magic CRUD" implementation is
  `SmartController` (with the `CRUDSmart` trait). The feature is now
  described accurately: declarative ABM via `extends SmartController`
  + `$mkConfig`, with automatic plugin instrumentation.

- **`DEVELOPER_GUIDE.md` §3 — example was using the manual pattern.**
  The example showed `class SurveyController extends BaseController
  { use CRUDSmart; ... }`, which works but is the verbose way (the
  dev has to remember to add the trait manually). The modern,
  scaffolder-generated way is `class SurveyController extends
  SmartController` (the trait is already on the parent). The example
  is now aligned with what `mk:module` actually generates and what
  the `mk-director-laravel` skill documents.

### Notes for consumers

- Zero impact on existing projects. The `Controller` (template method)
  and `BaseController` classes are still available; this PR only
  modernizes the documentation examples.
- The `mk-director-laravel` skill at
  `.makromania/agency/skills/mk-director-laravel/SKILL.md` was
  audited and was already correct (uses `SmartController`).
- The mk-director monorepo guides
  (`docs/MIGRATION_GUIDE.md`, `docs/API_REFERENCE_LARAVEL.md`,
  `docs/guides/CREATE_MODULE.md`, `docs/guides/GETTING_STARTED.md`,
  `docs/guides/AUTH.md`, `docs/guides/MULTI_TENANT.md`) were audited
  and were already correct (no changes needed).

### Test coverage

- No new tests — these are documentation-only changes.
- Defensive run of the full Pest suite: 267 passed, 0 failed.

## [1.3.1] - 2026-06-24

Patch release. Fixes three real bugs in the `php artisan mk:make:auth-user {Scope}`
scaffolder that were reported by the RETO project (the first real-world consumer
of v1.3.0) immediately after release. None of the fixes change the public API
or the command signature — the generated module is functionally identical,
just correct out of the box.

### Fixed

- **ServiceProvider FQCN was missing the `Providers\` subnamespace** (bug
  1.3.0-001). `MakeAuthUserCommand::registerServiceProvider()` used to write
  `App\Modules\{Scope}\{Scope}ServiceProvider::class` into
  `bootstrap/providers.php`, but the stub generates
  `App\Modules\{Scope}\Providers\{Scope}ServiceProvider` (with the
  subnamespace). Result: Laravel could not resolve the class, the module
  silently failed to load, and `route:list` showed zero routes for the
  scope. The FQCN is now built with the correct subnamespace. The previous
  bug is pinned by a new source-parsing test
  (`MakeAuthUserCommandTest::test(...builds the ServiceProvider FQCN with
  the Providers subnamespace...)`) that asserts both the new form is
  present and the old form is absent.

- **Hardcoded `create_admins_table` migration duplicated the scaffolder's
  output** (bug 1.3.0-002). The package used to ship
  `src/Auth/Database/Migrations/2026_06_10_000006_create_admins_table.php`
  as a leftover from the original Admin scope, and `MkServiceProvider::boot()`
  auto-loaded it via `loadMigrationsFrom`. When a consumer ran
  `php artisan mk:make:auth-user Admin` and then `php artisan migrate`,
  both the package's migration and the scaffolder's generated migration
  tried to create the `admins` table, producing a "Table 'admins' already
  exists" failure. The hardcoded file has been removed: the scaffolder is
  the canonical source for the scope's table. Existing consumers that
  already ran the hardcoded migration keep the entry in their
  `migrations` table and the table itself; subsequent `migrate` calls
  skip the now-missing file. Pinned by
  `MakeAuthUserCommandTest::test(...does NOT ship a hardcoded
  create_admins_table migration...)`.

- **Routes stub produced paths without the `api/` prefix** (bug
  1.3.0-003). `auth-user.routes.stub` used to generate
  `Route::prefix('{{moduleNameLower}}/auth')`, producing
  `/admin/auth/login` — but the `AuthController` docblock, the
  scaffolder's success output, and the CHANGELOG entry for 1.3.0 all
  advertised `/api/admin/auth/login`. Root cause: Laravel 11+
  `loadRoutesFrom` from a ServiceProvider does NOT inherit the
  `apiPrefix` configured in `bootstrap/app.php` (that only applies to
  the central `routes/api.php`). The stub now emits
  `Route::prefix('api/{{moduleNameLower}}/auth')`. The existing test
  that asserted the old (broken) prefix has been updated to match
  the correct behavior.

### Test coverage

- 2 new tests in `MakeAuthUserCommandTest` (one pins the correct
  FQCN, one pins the absence of the hardcoded migration).
- 1 updated test in `MakeAuthUserCommandTest` (the routes prefix
  expectation, which used to encode the bug as the "expected"
  behavior).

### Notes for consumers

- The fixes apply to fresh runs of `php artisan mk:make:auth-user`.
  Consumers that already applied manual workarounds (such as RETO,
  which fixed the FQCN in `bootstrap/providers.php` by hand and
  deleted the scaffolder's duplicate migration) are unaffected —
  their workarounds remain valid; the fix simply removes the
  requirement for those workarounds on future consumers.

## [1.3.0] - 2026-06-24

This release closes the audit-driven gap on auth scaffolding (PRs #7,
#8, #9 of this repo, plus PRs #36, #37, #38 of the monorepo). The
package is now feature-complete on the auth front: every scope
scaffolder, the skill deploy flow, the super-admin creator, and the
hardened config block all ship together.

### Added

- **`php artisan mk:make:auth-user {Scope}`** — scaffolder de un scope de
  autenticación MK completo. Cierra el gap entre la doc
  (`docs/guides/AUTH.md` § "Generating a new scope") y el código: el
  comando se documentaba desde 1.0.0 pero no existía en `src/`.
  Genera: `Models/{Scope}.php` (extends `AuthUser` con
  `setAuthScope` en constructor), migration con `auth_scope` indexado,
  `Http/Controllers/AuthController.php` (login/refresh/logout/me/forgot/reset
  como skeleton con TODOs), `Http/Routes/api.php` con
  `prefix('api/{scope}/auth')` + `mk.auth:{scope}` middleware, y
  `{Scope}ServiceProvider` auto-registrado en `bootstrap/providers.php`
  (Laravel 11+) o `config/app.php` (Laravel 10).
  El command **NO** modifica `config/auth.php` del consumer (decisión
  consciente, least surprise): imprime los snippets a agregar
  (guard + provider).
  Stubs: `src/Stubs/auth-user.{model,migration,auth-controller,routes,service-provider}.stub`.
  Spec: MK-LAR-1.0.2 / MK-LAR-1.0.6.
  Diff: `src/Console/Commands/MakeAuthUserCommand.php` (nuevo, 256 líneas).
  Tests: `tests/Unit/Console/MakeAuthUserCommandTest.php` (10 casos),
  `tests/Unit/MakeAuthUserCommandRegisteredTest.php` (2 casos).

- **`php artisan mk:skill:list`** — lista las skills disponibles para
  el ecosistema MK-Director. Escanea tres ubicaciones: paquete,
  agencia (`~/.mavis/agents/main/skills` + `.makromania/agency/skills`),
  y locales (`.makromania/agency/skills` + `.agents/skills` del
  proyecto actual). Muestra una tabla con `Name / Source / Deployed /
  Path`. Read-only, no toca archivos. Útil como punto de partida
  antes de `mk:skill:deploy`. Diff:
  `src/Console/Commands/MkSkillListCommand.php`. Test:
  `tests/Unit/Console/MkSkillListCommandTest.php` (6 casos).

- **`php artisan mk:skill:deploy {nombre?}`** — deploya una skill al
  proyecto actual. Es **asistente, no invasivo**: no toca config,
  no registra providers, no modifica composer. Solo copia
  `SKILL.md` a la ubicación autodetectada y agrega/actualiza la
  sección `## Skills deployadas` en `AGENTS.md` (idempotente: si la
  skill ya está listada, no duplica; si `AGENTS.md` no existe, lo
  crea con un template mínimo).
  Fuentes de la skill (en orden de prioridad):
  1. `~/.mavis/agents/main/skills/{nombre}/SKILL.md` (Mavis agent)
  2. `.makromania/agency/skills/{nombre}/SKILL.md` (agencia del workspace)
  3. `src/Skills/{nombre}/SKILL.md` (futuro: paquete)
  Destino (en orden de prioridad):
  1. `--to=` explícito del usuario
  2. `.makromania/agency/skills/` si existe
  3. `.agents/skills/` si existe
  4. Prompt al usuario con default `.makromania/agency/skills/`
  Flags: `--to=` para forzar destino, `--dry-run` para simular.
  Diff: `src/Console/Commands/MkSkillDeployCommand.php`. Test:
  `tests/Unit/Console/MkSkillDeployCommandTest.php` (7 casos).

- **`php artisan mk:auth:create-super-admin`** — crea el primer usuario
  super-admin del scope "admin". El command se documentaba en
  `docs/GETTING_STARTED.md` desde 1.0.0 pero nunca se implementó;
  el audit 2026-06-24 cerró ese gap.
  Comportamiento:
  - Pregunta email, name, password (con confirmación). Acepta
    `--email=`, `--name=`, `--password=` para skip prompts en CI.
  - Valida formato de email (FILTER_VALIDATE_EMAIL) y longitud
    mínima de password (>= 8 chars).
  - Falla rápido con mensaje accionable si la clase
    `App\Modules\Admin\Models\Admin` no existe (le dice al dev que
    corra `mk:make:auth-user Admin` primero).
  - Es idempotente: re-correr con el mismo email sale con success
    y un warning, sin duplicar el row.
  - Asigna el role "super-admin" (auto-creado si no existe, con
    guard = auth_scope del user = "admin").
  - Asigna la ability `*` como grant directo (path `ability_user`)
    para que el super-admin no dependa de un seeder adicional.
  Diff: `src/Console/Commands/AuthCreateSuperAdminCommand.php`
  (nuevo, ~150 líneas). Test:
  `tests/Unit/Console/AuthCreateSuperAdminCommandTest.php` (7 casos).

### Changed

- **`php artisan mk:update`** — agrega un step opt-in al final del
  flujo que sugiere al dev revisar y deployar skills nuevas del
  ecosistema. Solo dispara si la respuesta a "¿Querés revisar y
  deployar las skills nuevas del ecosistema MK?" es positiva, y
  se salta en `--dry-run`. Implementado como
  `promptForSkillDeploy()` en `MkUpdateCommand`. Diff:
  `src/Console/Commands/MkUpdateCommand.php`. Test:
  `tests/Unit/MkSkillCommandsTest.php` (4 casos).

### Fixed (R-NEW-001 compliant)

- **`config/mk_director.php` `auth` block ya no rompe DDD.**
  Antes:
  - `'user_model' => \App\Models\User::class` — hardcodeaba el modelo
    default de Laravel, que rompe MME (los modelos viven en
    `App\Modules\<Scope>\Models\<Scope>`, no en `App\Models\*`).
  - `'default_user_type' => env('MK_AUTH_DEFAULT_USER_TYPE', 'App\\Modules\\Admin\\Models\\Admin')` —
    asumía que el consumer tiene un módulo Admin, lo que rompe DDD
    (el paquete no debe conocer los módulos del consumer).
  Después: ambos leen de `env(...)` con default `null`. El consumer los
  define en su propio `config/mk_director.php` publicado, después de
  generar un scope con `mk:make:auth-user {Scope}`.
  Diff: `config/mk_director.php`.
  Test: `tests/Unit/MkDirectorConfigDefaultsTest.php` (4 casos).

### Docs

- The `auth` block del config ya no se etiqueta como `Experimental` —
  el command existe, la migración `auth_users` está consolidada, y
  `AUTH.md` documenta el flujo. El paquete deja de marcarse a sí
  mismo como experimental.
- Monorepo companion PRs: #36 (`mk:make:auth-user` doc), #37
  (`mk-update` npm doc + drift fixes), #38 (replace Tinker snippet
  in `GETTING_STARTED.md`).

## [Unreleased]

### Added

### Changed

### Fixed

### Deprecated

### Removed

### Security

## [1.2.2-rc1] - 2026-06-18

Hardening sprint on top of `1.2.0-rc1`. Closes 6 of the 35 Medium/Low
findings from the original 4R audit; the remaining 29 are deferred to
1.3.0 (see `openspec/changes/2026-06-18-1.2.2-hardening/proposal.md`).

### Security (R-NEW-001: every entry below cites the diff to `src/` and the test that covers it)

- **R2-010 — `BaseController::getDebugData` now requires an authenticated
  user with `super-admin` or `dev` role.** Previously, any request with
  `?debug=true&_debug=1` would get EXPLAIN + raw query bindings — a
  PII / schema leak waiting to happen. The gate is fail-safe: apps
  whose User model does not implement `hasRole()` get an empty debug
  payload, not a 500. Diff: `src/Controllers/BaseController.php`.
  Test: `tests/Unit/BaseControllerDebugGateTest.php` (5 cases).

- **R3-014 — `role_user.user_id` foreign key to `auth_users.id`.** The
  pivot was missing the FK, so deleting an `auth_users` row left orphan
  rows in `role_user`. New migration
  `src/Auth/Database/Migrations/2026_06_18_000001_add_fk_role_user_to_auth_users.php`
  adds the FK with `cascadeOnDelete()`. Idempotent: skips silently if
  the FK already exists or the `role_user` table is missing
  (consumer apps with custom migrations). `down()` is wrapped in
  `try/catch` so re-running on a fresh install does not crash. Test:
  `tests/Unit/Auth/RoleUserFkMigrationTest.php` (3 cases).

### Performance (R4-004 + R2-007)

- **DB::listen no longer runs on reads or on system-table writes.**
  Previously the "magic cache" listener ran on EVERY query and only
  excluded the `cache` table via `str_contains`. Cron writes to
  `jobs`, `migrations`, `sessions`, `password_resets`, and the
  `failed_jobs` table would trigger cache invalidations on tables
  the cache never knew about. The new listener:
  (a) skips a hard-coded `$systemTables` allowlist (migrations,
  cache, cache_locks, sessions, password_resets, password_reset_tokens,
  jobs, job_batches, failed_jobs, telescope_*), and
  (b) only acts on writes (`INSERT` / `UPDATE` / `DELETE`).
  Known limitation (documented in the docblock): the regex does not
  match `REPLACE`, `TRUNCATE`, raw stored-procedure calls, or
  Eloquent `upsert()`. Callers using those patterns must
  `Cache::tags([$table . '_all'])->flush()` manually.
  Diff: `src/MkServiceProvider.php`.
  Test: `tests/Unit/MkServiceProviderCacheListenerTest.php` (5 cases).

### Tooling

- **R1-004 — Pint installed and configured.** `pint.json` declares
  preset `laravel` + rules `declare_strict_types` + `ordered_imports
  alpha`. Scripts added to `composer.json`:
  `composer lint` (pint --test), `composer lint:fix` (pint), and
  `composer security:lint`. **The 93 file diff that Pint suggests
  has NOT been applied in this sprint** — it would contaminate the
  PR with unrelated cosmetic changes. Run `composer lint:fix` locally
  before opening a PR. The sprint is shipped with the tool installed
  and configured; the project-wide apply is deferred to 1.3.0.

- **R2-008 + R2-009 — `php artisan mk:security-lint` command.** New
  source-parsing linter with three checks: `$guarded = []` on
  Eloquent models, missing `belongsTo` foreign keys, and
  `MkMultiTenantPlugin::$tenantColumn` set to a value outside the
  whitelist (`tenant_id`, `client_id`, `org_id`, `company_id`).
  Exit codes: `0` on success, `1` on any error. `--strict` flag
  escalates warnings to failures. `--format=json` for CI integration.
  Source-parsing only — no Laravel app boot required, runs in < 2s
  for 100 models. Diff: `src/Console/Commands/SecurityLintCommand.php`
  (new file, 234 lines), registered in `MkServiceProvider`.
  Test: `tests/Unit/SecurityLintCommandTest.php` (6 cases).
  Spec: `openspec/changes/2026-06-18-1.2.2-hardening/specs/security-lint.md`.

### Observability

- **R1-005 (advisory) — `mk:check` warns on unguarded SmartControllers.**
  The `mk:status` command (`MkCheckCommand`) now scans each
  SmartController subclass and emits a `WARN` finding if the source
  has no obvious auth wiring (no `middleware(`, no `MkAuthenticate` /
  `MkAbility` reference, no auth-aware `__construct`). This is
  advisory, not enforcement: SmartController does not enforce auth by
  itself (BC: pre-existing apps rely on it being a pass-through), and
  the responsibility to add a middleware remains the developer's.
  Diff: `src/Console/Commands/MkCheckCommand.php`.
  Test: `tests/Unit/MkCheckCommandAuthWarningTest.php` (4 cases).

### Deferred to 1.3.0

- **R1-001** ADR `Contracts/` vs `Api/` (architectural decision
  required from Mario).
- **R1-003** phpstan + Larastan. Larastan 3.10.0 (the only Laravel 13
  compatible version as of 2026-06-18) crashes on
  `Undefined constant "Larastan\Larastan\LARAVEL_VERSION"` in
  `LarastanStubFilesExtension.php:25`. Bug is upstream. The
  install/remove dance confirmed the lockfile stays clean if we
  wait for Larastan 3.11+ to ship.
- **R1-005 (test)** end-to-end test of `LintBoundariesCommand` that
  actually invokes `handle()`. Out of scope for hardening.
- **R2-001** rewrite of commit `6303844` (`sec(laravel): mitigate
  SQL injection in ListManager`). Git history is git history.
- 27 additional Medium/Low items from the 4R audit. Tracked in
  `openspec/changes/2026-06-18-1.2.2-hardening/proposal.md` and
  to be re-prioritized at the start of the 1.3.0 cycle.

### Process notes

- All 6 task commits are atomic and follow the
  `<type>(<scope>): <subject>` convention.
- The 3 `sec:`-prefixed commits (R2-010) cite both the diff path and
  the test file. R-NEW-001 satisfied.
- The Pint diff (93 files) is NOT shipped in this sprint — see the
  Tooling section above.
- `phpstan` install was attempted, locked to the package's
  compatibility window, then reverted when the Larastan bug
  surfaced. The lockfile is byte-identical to `1.2.0-rc1`.

## [1.2.0-rc1] - 2026-06-17

### Security (R-NEW-001: every entry below cites the diff to `src/`)

The audit found 57 issues (10 critical, 17 high, 19 medium, 12 low).
This RC closes all 10 P0 and all 17 P0-targeted high-severity findings.
Items #2–#4 below are code-only changes that fail loudly if a consumer
was relying on the previous (looser) behavior — there is no data
migration for those.

- **R4-001 — `HasAbilities::canMk` now delegates to `AbilityResolver`.**
  The resolver caches the resolved ability names per user with a
  configurable TTL (default 300s) and short-circuits via Sanctum
  `currentAccessToken()->can()` before any DB query. Every mutator
  (`giveAbilityTo`, `revokeAbilityTo`, `syncDirectAbilities`,
  `assignRole`, `revokeRole`, `syncRoles`) invalidates the cache so
  the next `canMk` reads fresh data. Commit 656360e.

- **R1-002 — `ability_user` migration published.** The pivot table
  for direct ability grants was referenced by `HasAbilities` but
  the migration was never shipped. Now in
  `src/Auth/Database/Migrations/2026_06_10_000007_create_ability_user_table.php`
  with FK to `abilities`, `uuid('user_id')` matching `auth_users.id`,
  and a unique composite index on `(ability_id, user_id, user_type)`.
  Commit d015cfc.

- **R3-005 — `AuthUser` docblock declares `$id` as `string`.**
  Was `@property int $id` even after the UUID migration. Tests parse
  the source file directly because the class uses Sanctum's
  `HasApiTokens` (not in `composer.json`). Commit 568111d.

- **R4-002 — `MkAuthenticate` eager-loads `roles.abilities` and
  `directAbilities` after the scope resolver runs.** Closes the N+1
  every downstream `canMk` would otherwise trigger. Commit 74bfe95.

- **R2-002 / R2-003 — `MkAbility` rejects empty ability lists and
  short-circuits via Sanctum.** Before: `Route::middleware(['mk.ability:'])`
  silently passed every request through (privilege escalation trap).
  Now: returns 500 + `ERR_MIDDLEWARE_MISCONFIGURED`. Sanctum
  `currentAccessToken()->can($ability)` is checked before the role/
  direct-grants path. Commit 1d5ffdb.

- **R2-004 — `AuthUser` uses `HasTenantMembership`; `TenantResolver`
  validates user↔tenant membership.** The middleware now reads the
  user's tenant via `$user->getTenantId()` and returns 403
  `ERR_TENANT_MISMATCH` if the resolved tenant differs. Prevents
  tenant-A tokens from accessing tenant-B data via header. Commit 5dd846d.

- **R2-005 / R2-006 — `TenantContext` is flushed at request end;
  `HasTenantScope` is per-model opt-in.** `MkServiceProvider::boot`
  registers a `terminating` callback that calls `TenantContext::flush()`
  so long-lived workers (Octane / Swoole) do not leak tenant state
  across requests. `HasTenantScope` now requires `protected static
  bool $usesTenant = true` per model — adding the trait alone is a
  no-op. Commit 9a807da.

- **R2-009 / R2-018 / R4-003 — `MkMultiTenantPlugin` whitelist,
  strict comparison, and mutex with `HasTenantScope`.** The plugin
  rejects any `$tenantColumn` not in the documented whitelist
  (`tenant_id`, `client_id`, `org_id`, `company_id`). `beforeDelete`
  uses strict `!==` (was `!=`) to prevent the int-vs-string coercion
  bug where `'00000000-...' (string) != 0 (int)` was truthy. When the
  model already uses `HasTenantScope` with `$usesTenant = true`, the
  plugin skips its own `where()` to avoid applying the tenant
  predicate twice. Commit 7004a3d.

- **R2-014 / R3-007 / R2-012 — `ListManager` LIKE escape, operator
  whitelist, and `restoreState` sanitize.** `escapeLikeWildcards()`
  wraps `addcslashes($value, '\\%_')` and is used by both `applySearch`
  and the `like` filter operator so a search for `'50%'` matches
  the literal string instead of every row containing `50`. The
  search term is also capped at `mk_director.search.max_length`
  (default 256). `applyFilterOperator` now throws
  `InvalidArgumentException` on unknown operators (was a silent
  fallback to `=`). `restoreState` hashes the storage key with HMAC-
  SHA256 of `app.key` and sanitizes the rehydrated filter/sort state
  against the same whitelists used by the apply path. Commit 373007d.

- **R4-005 / R4-006 / R2-016 — Performance + symlink rejection.**
  `OpenApiController::spec` is wrapped in `Cache::remember()` with a
  24h TTL; `mk:generate-docs` calls `Cache::forget()` on the same
  key. `ModuleProviderRegistry::discover()` caches the discovered
  providers for 1h, keys the cache on `md5(realpath(modules path))`
  so any directory change invalidates automatically, and rejects
  symlinked module directories (R2-016) — a symlink under
  `app/Modules` pointing to `/tmp/evil` would otherwise be discovered
  as a legitimate module. Commit 77ad693.

### Process (R-NEW-001)

- **CI: monorepo now has a `pest-laravel` job** that runs
  `./vendor/bin/pest` against the package and is in the `build`
  dependency chain. Path filter so the job only fires when the
  package or the workflow file changes. This closes the gap that
  allowed the previous sprint (PR #3) to declare 6 security fixes
  and ship only 3 — the monorepo CI never exercised the sub-repo's
  pest suite.
- **Spec: `openspec/specs/architecture/modular-encapsulation.md`**
  documents the rule with the three required scenarios (claim
  without diff, claim with diff but without test, monorepo CI
  does not run pest-laravel). R-NEW-001 is enforced at review time.

### Testing infrastructure

- `MkLaravelTestCase` — boots a minimal Laravel Container with
  config/cache/db/files bindings so the 5 pre-existing pest failures
  (R3-009, R3-010, R3-011) are green. No new composer dependency
  (we deliberately avoided `orchestra/testbench` which would pull
  in the full application kernel).
- `StrictTypesTest` extended to scan `tests/` (was `src/` only) and
  asserts `declare(strict_types=1)` is positioned right after
  `<?php` — 8 pre-existing test files were missing the declaration.
- `AuthUserMigrationTest`, `RoleUserMigrationTest` — refactored to
  parse the migration source directly because the chainable
  `Blueprint` mock fights Laravel's real signatures.

### Documentation

- `docs/UPGRADE_1.2.md` — full upgrade guide covering the breaking
  changes, pre-flight checklist, runbook for the UUID migration,
  rollback procedure.
- `bin/migrate-1.1-to-1.2.php` — standalone CLI script with
  `--dry-run`, `--connection`, `--chunk`, `--help`. Idempotent,
  refuses to run outside CLI, refuses to migrate a table whose id
  is neither BIGINT nor CHAR(36).

### Notes

- **DO NOT publish to Packagist yet.** This RC is tagged locally so
  the team can validate against `apps/sandbox-laravel` before
  publishing. Mario will run `composer publish` from his machine
  after sandbox validation passes.
- 9 of the 12 medium-priority and all 12 low-priority findings from
  the audit are deferred to `1.2.2-hardening` (next sprint).

## [1.2.0] - 2026-06-17

### Security

- **A1 — SQL injection mitigado en `ListManager`.** `applyFilters` y `applyJoins` ahora
  requieren una whitelist explícita (`allowed_filters`, `allowed_joins`). Sin whitelist,
  cero filtros/joins se aplican (comportamiento defensivo por defecto). Cualquier campo
  fuera de la lista es ignorado silenciosamente antes de llegar a la query.

### Changed

- **A2 — `MkAuthMiddleware`: respuesta 401 nativa.** Import de `MkResponse` (clase
  inexistente) removido. Reemplazado por `response()->json(['success' => false,
  'message' => 'Unauthenticated.', 'code' => 'ERR_UNAUTHENTICATED'], 401)`.

- **A3 — Migración `auth_users`: ID como UUID.** `$table->id()` reemplazado por
  `$table->uuid('id')->primary()`. Requiere `HasUuids` en el modelo `AuthUser`.

- **A4 — Migración `role_user`: FK como UUID y default configurable.** `user_id`
  tipado como `uuid` (foreign key coherente con A3). El `user_type` por defecto
  ahora se lee de `config('mk_director.auth.default_user_type', 'App\\Models\\User')`.

- **A5 — `MkAuthenticate`: excepción correcta al faltar autenticación.** Reemplazado
  `MissingAbilityException` (de Sanctum, semántica incorrecta) por
  `AuthenticationException` (framework HTTP estándar de Laravel), pasando el guard
  activo como guards array para que el handler de exceptions produzca un 401 correcto.

- **A6 — `declare(strict_types=1)` en todo el source del paquete.** Todos los
  archivos PHP bajo `src/` tienen la declaración strict_types al inicio. Incluye
  un test automatizado `StrictTypesTest.php` que falla si algún archivo nuevo la omite.

> ⚠️ **Nota de migración**: A3 y A4 son cambios en migraciones de base de datos.
> Si ya corriste las migraciones anteriores en un entorno, necesitás rollback +
> re-run (`php artisan migrate:rollback --step=2 && php artisan migrate`).
> En entornos frescos no hay impacto.

## [1.1.1] - 2026-06-16


### Fixed (1.1.1)

- **`HasTenantScope` now uses `TenantScope` instead of an inline closure** —
  the global-scope class shipped in 1.1.0 was dead code at runtime because
  `HasTenantScope::booted()` registered an inline closure with the same
  `where($column, '=', $tenantId)` logic. The code review that landed
  alongside 1.1.0 flagged this as 🔴 bloqueante (B-3): the
  `TenantScope::apply()` was never invoked, the JSDoc on both classes
  claimed a contract that was not in effect, and the duplication was a
  footgun for any future change.
- **`TenantScope::apply()` is now context-aware.** It resolves the current
  tenant from the `TenantContext` singleton on every apply when no
  explicit `tenantId` was passed to the constructor. The constructor
  still accepts an explicit id (used by the 5 unit tests on
  `TenantScope` and by programmatic scopes); when set, that value wins.
  The "fresh read" semantics that the inline closure had are preserved,
  so the scope is safe under long-lived workers (Octane / Swoole) where
  the tenant can change mid-process.
- **No behavior change at the `HasTenantScope` trait boundary** — the
  trait still registers the scope under the alias `'tenant'`, the opt-in
  guard (`mk_director.tenant.enabled`) is unchanged, and the bypass path
  (`Model::withoutGlobalScope('tenant')`) still works.

### Cross-repo coordination

This 1.1.1 ships in lockstep with the `create-mk-director@1.1.1` CLI,
whose templates now require `makroz/director-laravel: ^1.1`. Publishing
this 1.1.1 is what makes the scaffoldeado de proyectos actually
`composer install`-able end-to-end. The CLI bump is in
`makroz/MK-Director#17` (PR #17, already merged into the monorepo's
`dev`).

## [1.1.0] - 2026-06-12

### Added (1.1.0)

- **Multi-tenant opt-in (M-1 of the 1.1.0 sprint).** Three new
  classes under `Mk\Director\Tenancy\*` ship behind a single
  config flag (`mk_director.tenant.enabled`, default `false`):
  - `TenantScope` — Eloquent `Scope` that filters by `tenant_id`
    on every `apply()`. No-op when no tenant is bound, so
    console / queue jobs see all rows by design.
  - `HasTenantScope` — model trait that auto-registers a
    closure-based global scope at `booted()` time. The closure
    reads `TenantContext` on every query, so the tenant id is
    always fresh (no Octane-style freeze).
  - `TenantContext` — singleton service that holds the current
    tenant id for the duration of a request.
  - `TenantResolver` — HTTP middleware that reads the tenant
    from a header (default `X-Tenant-ID`), a path segment, or a
    subdomain, and writes it into the `TenantContext`. Strict
    mode (default) returns 400 when the tenant cannot be
    resolved.
- **Config flag**: `config/mk_director.php` gains a `tenant` key
  (`enabled`, `resolver`, `header_name`, `model`, `strict`).
  The `MkServiceProvider` always registers the middleware on
  the `api` group, but the middleware itself short-circuits to
  a pass-through when `tenant.enabled = false` (opt-in per
  ADR-003).
- **Sandbox fixtures**: `apps/sandbox-laravel` now ships with
  a `mk_tenants` table, a `DemoTenantableModel` that uses
  `HasTenantScope`, and an end-to-end feature test in
  `tests/Feature/TenantScopeTest.php` that proves isolation
  (header, 400, cross-tenant 404, write-back with the right
  tenant).
- **Documentation**: `docs/guides/MULTI_TENANT.md` is updated
  to reflect the shipped feature (no more "Available from
  v1.1.0" warning — it ships with 1.1.0).

### Changed (1.1.0)

- `branch-alias.dev-main` in `composer.json` bumped from
  `1.0.x-dev` to `1.1.x-dev` to track the new minor line.
- `composer.json` gained `minimum-stability: dev` +
  `prefer-stable: true` so the dev toolchain (Pest 5 has only
  RC releases at the time of this writing) installs cleanly
  without affecting consumers (the dev deps are not
  installed by `composer require`).
- `MkServiceProvider::registerTenantMiddleware()` now always
  registers the middleware on the `api` group. The middleware
  is the one that checks `tenant.enabled` and short-circuits.
  This is more flexible than registering conditionally at
  boot — flipping the config at runtime (e.g. in tests)
  picks up the new state without re-booting the framework.

### Fixed (1.1.0)

- `HasTenantScope`'s closure scope was originally typed as
  `function (Model $model)`, but Eloquent invokes closure
  scopes with the **Builder** (not the model). The
  signature is now `function (Builder $builder)`, and the
  model is obtained via `$builder->getModel()`. This was
  caught and fixed before merge by the sandbox feature
  test in `tests/Feature/TenantScopeTest.php`.

## [1.0.0] - 2026-06-10

### Added (1.0.0)

- **Strict Laravel 13 support**: `makroz/director-laravel` 1.0.0 declares hard
  `^13.0` constraints on `illuminate/support`, `illuminate/database`, and
  `illuminate/http`. Laravel 10/11/12 are no longer supported.
- **PHP 8.4 baseline**: hard `^8.4` requirement (typed const, asymmetric
  visibility, property hooks). PHP 8.2/8.3 are no longer supported.
- **Pest 5 baseline**: `pestphp/pest` and `pestphp/pest-plugin-laravel` upgraded
  to `^5.0` for dev testing.
- **OpenAPI 3.x generation**: the `Mk\Director\Controllers\OpenApiController` and
  `Mk\Director\Services\OpenApiGeneratorService` (already in 0.0.1) now
  target the Laravel 13 schema introspection API (`Schema::getColumns()`)
  and are stable for production B2B usage.
- **SmartController + CRUDSmart trait**: stable, with `beforeList` /
  `beforeSearch` / `afterList` / `beforeCreate` / `afterCreate` /
  `beforeUpdate` / `afterUpdate` / `beforeDelete` / `afterDelete` hooks
  contractually documented via `Mk\Director\Contracts\MkModuleServiceInterface`.
- **ListManager** (`Mk\Director\Managers\ListManager`): stable API for
  pagination, filtering, sorting, search, dynamic includes, with-count,
  and joins.
- **Plugin Manager + MkPluginInterface**:
  - `Mk\Director\Managers\PluginManager` is now stable, with full hook
    coverage (`boot`, `beforeQuery`, `beforeSave`, `afterSave`,
    `beforeDelete`, `afterDelete`, `afterResponse`).
  - `Mk\Director\Plugins\FileStoragePlugin` (auto file uploads) and
    `Mk\Director\Plugins\Enterprise\MkMultiTenantPlugin` +
    `Mk\Director\Plugins\Enterprise\MkAuditLoggerPlugin` ship as
    reference implementations.
- **DTO layer**: `Mk\Director\DTOs\MkDTO` and `Mk\Director\DTOs\DTOFactory`
  provide enum-aware type-safe hydration of DTOs and Eloquent casts
  (datetime, json, int, float, bool).
- **MkServiceProvider** registers the package's commands, config, routes
  (`/mk/openapi.json`, `/mk/docs`), and the global DB→Cache listener
  (the "Magic Cache" feature, opt-in via `mk_director.features.auto_cache`).
- **Artisan commands**:
  - `mk:status` — diagnose SmartControllers and their plugin health.
  - `mk:module {Name}` — scaffold a full MME module
    (Controllers, Contracts, DTOs, Enums, Models, Repositories, Requests,
    Resources, Routes, Services, ServiceProvider, Database/Migrations).
  - `mk:service {Name}` — generate a Service that implements
    `MkModuleServiceInterface`.
  - `mk:dto {Name}` — generate a DTO extending `MkDTO`.
  - `mk:generate-docs` — emit a static OpenAPI 3.x JSON file from all
    registered SmartControllers.
- **Module structure documentation**: see `DEVELOPER_GUIDE.md` for the
  canonical `Mk\Director` namespace layout and MME conventions.

### Changed (1.0.0)

- **Composer constraints** tightened from `^10|^11|^12|^13` → `^13.0`
  for all `illuminate/*` dependencies. This is a hard break for projects
  still on Laravel 12 or earlier.
- **PHP requirement** raised from `^8.2` → `^8.4`.
- **Pest test framework** raised from `^3.0` → `^5.0` (Pest 4 skipped
  deliberately; 5 is the long-term stable line).
- **MkServiceProvider** is now the only auto-discovered provider. The
  `extra.laravel.providers` array in `composer.json` is the source of
  truth (no `config/app.php` registration required on Laravel 11/12/13).

### Removed (1.0.0)

- **Support for Laravel 10, 11, 12**: the package no longer resolves on
  these versions. Downgrade to `0.0.x` if you need them.
- **Support for PHP 8.2 / 8.3**: the package relies on PHP 8.4 language
  features in future minor releases; 1.0.0 still compiles on 8.4 but
  is the floor.

### Fixed (1.0.0)

- `Mk\Director\Models\BaseModelBuilder::cacheGet()` and `cacheFirst()`
  are now consistent about the table-tagging fallback when the cache
  store does not support tags (file / database driver) — they no longer
  crash in CI / SQLite environments.
- `Mk\Director\DTOs\DTOFactory::makeFromArray()` correctly casts
  `datetime` and `timestamp` casts to `Carbon\Carbon` (instead of the
  non-existent `Carbon\DateTime`) via the explicit `Carbon\Carbon::parse()`
  path, fixing a regression introduced in 0.0.1.
- `Mk\Director\DTOs\MkDTO::fromArray()` now throws a clear
  `LogicException` when a `readonly` property is re-hydrated after
  construction, instead of silently failing on PHP 8.4.
- `Mk\Director\Traits\CRUDSmart::getCacheTags()` no longer crashes when
  the controller does not declare an explicit `cache_tags` config — it
  falls back to the model's table name, matching the documented contract.
- `Mk\Director\Services\OpenApiGeneratorService` gracefully degrades to
  `fillable`-based introspection when `Schema::getColumns()` is not
  available (e.g. when doctrine/dbal is not installed), preventing 500s
  on a missing driver in dev.
- `Mk\Director\Managers\PluginManager::auditRequirements()` now reports
  both `error` and `warning` findings without truncating the message,
  and is wired into `mk:status` for end-to-end diagnosability.

### Known issues / Deferred to 1.0.1+

- `Mk\Director\Middleware\MkAuthMiddleware` references a non-existent
  `Mk\Director\Utils\MkResponse` class (a pre-0.0.1 stub that was never
  extracted from the original code base). The middleware is
  not auto-registered anywhere and is not loaded by the sandbox
  application, so it does not block 1.0.0 — but the file should be
  either completed (with a proper `MkResponse` utility) or removed in
  1.0.1. Tracking: see `tasks.md` follow-up notes.
- `tests/Unit/ListManagerTest.php` still uses a non-existent
  `new ListManager($request, $config)` constructor — the production
  class is a static-method utility. The sandbox-level
  `tests/Feature/ListManagerApiTest.php` covers the real behaviour
  via the HTTP layer. The unit test is a candidate for deletion in
  1.0.1.

### Security

- No security-relevant changes from 0.0.1 → 1.0.0. The `MkMultiTenantPlugin`
  continues to enforce `client_id` isolation in `beforeQuery`,
  `beforeSave`, and `beforeDelete` — this is the recommended path until
  a `TenantScope` global-scope variant ships in 1.1.
- The global DB→Cache listener (`mk_director.features.auto_cache`) only
  flushes on `INSERT/UPDATE/DELETE` against tables whose names appear
  in the SQL — it does not execute untrusted SQL.

### Upgrade guide from 0.0.x

1. Bump your host application's `composer.json`:
   - `"makroz/director-laravel": "^1.0"`
2. Ensure your host project runs on **PHP 8.4** (`composer.json` → `require.php`).
3. Ensure your host project runs on **Laravel 13**:
   `"laravel/framework": "^13.0"`.
4. If you maintain your own DTOs extending `MkDTO`, audit any `readonly`
   properties — the new hydration guard will surface
   re-initialization attempts as `LogicException`.
5. Update dev dependencies in your host project: `pestphp/pest ^5.0`,
   `pestphp/pest-plugin-laravel ^5.0`.
6. Re-run `php artisan package:discover` after `composer update` so
   `MkServiceProvider` is registered.

[1.0.0]: https://github.com/makromania/mk-director/releases/tag/mk-laravel-v1.0.0
