# Plan de pruebas manuales: rendimiento en la paginación del muro y marketplace

## 1. Objetivo y alcance

Verificar que la paginación de 20 elementos del muro general y del marketplace sea correcta y mantenga tiempos aceptables con volumen realista.

**Cubre:**

- `/local/chuspasocial/index.php?page=N` (muro general).
- Servicio AJAX `local_chuspasocial_get_posts` (`classes/external/get_posts.php`).
- `/local/chuspasocial/marketplace.php`, pestañas `courses` y `search`, parámetro `page`.
- Imágenes en `post_edit.php?id=N` y `listing.php?id=N`.

**Queda fuera:** pruebas de carga con usuarios concurrentes, muro por materia (`course.php`), feed personalizado, comentarios, reacciones y moderación.

**Notas de la implementación en `dev` (según el código):**

- Posible defecto: `index.php` no entrega `reactions` ni `hasreacted` a `post_exporter`, que los exige. Si el muro falla al haber publicaciones, registrar los casos afectados como Falla y reportar el bug. Para SOC-PERF-12 abrir directamente `post_edit.php?id=N`.
- `index.php` acepta `page`, pero no muestra enlaces ni botón «Cargar más»: las páginas se recorren escribiendo la URL.
- `index.php` y `marketplace.php` usan `$perpage = 20`.
- La rejilla del marketplace no muestra fotos (`photourl` vacío); las fotos se ven en `listing.php`.
- El muro general quita las publicaciones ocultas después de paginar, por lo que una página podría tener menos de 20.

## 2. Entorno y precondiciones

- Moodle 4.5 LTS local, PHP 8.1 a 8.3 y MariaDB o PostgreSQL. Extensión GD activa.
- `ChuspaSocial/src` enlazado en `moodle/local/chuspasocial` y plugin instalado.
- Modo desarrollador con `$CFG->cachejs = false;` o JS AMD compilado.
- Marketplace activado y sin publicaciones ni anuncios previos del plugin.
- Chrome o Edge con DevTools.

**Cuentas** (contraseña de las cuentas creadas por el script: `Perf1234!`):

| Cuenta | Rol | Curso |
| --- | --- | --- |
| admin | Administrador, autor de los datos | — |
| perf_docente | Docente | PERF-A |
| perf_est1 | Estudiante | PERF-A |
| perf_est2 | Estudiante | PERF-B |
| invitado | Invitado de Moodle | — |

**Carga de datos.** Guardar como `seed_perf.php` en la raíz de Moodle (fuera del repositorio) y ejecutar **una sola vez** con `php seed_perf.php`:

```php
<?php
define('CLI_SCRIPT', true);
require(__DIR__ . '/config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->libdir . '/enrollib.php');

use local_chuspasocial\local\listing_service;
use local_chuspasocial\local\post_service;

\core\session\manager::set_user(get_admin());

$courses = [];
foreach (['PERF-A', 'PERF-B'] as $name) {
    $courses[$name] = create_course((object) ['fullname' => $name, 'shortname' => $name, 'category' => 1]);
}
$users = ['perf_docente' => ['PERF-A', 'editingteacher'],
    'perf_est1' => ['PERF-A', 'student'], 'perf_est2' => ['PERF-B', 'student']];
foreach ($users as $username => [$course, $role]) {
    $id = user_create_user((object) ['username' => $username, 'password' => 'Perf1234!',
        'firstname' => $username, 'lastname' => 'Prueba', 'email' => "$username@example.com",
        'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id]);
    $roleid = $DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST);
    enrol_try_internal_enrol($courses[$course]->id, $id, $roleid);
}
for ($i = 1; $i <= 46; $i++) {
    $n = sprintf('%02d', $i);
    post_service::create_post(0, "PERF-POST-$n", FORMAT_HTML);
    $listing = listing_service::create_listing((object) ['title' => "PERF-LIBRO-$n",
        'author' => 'Autor PERF', 'description' => 'Dato de prueba', 'descriptionformat' => FORMAT_HTML,
        'price' => 50, 'externalcontact' => 'perf@example.com']);
    listing_service::set_courses((int) $listing->get('id'), [$courses['PERF-A']->id]);
}
echo "46 publicaciones y 46 anuncios creados\n";
```

No usar `cli/generate_sample_data.php` para esta suite: llama a `create_post()` sin el argumento `courseid`.

**Imagen pesada** (aprox. 6 MB). Guardar como `imagen_perf.php` y ejecutar `php imagen_perf.php`:

```php
<?php
$img = imagecreatetruecolor(1500, 1500);
for ($x = 0; $x < 1500; $x++) {
    for ($y = 0; $y < 1500; $y++) {
        imagesetpixel($img, $x, $y, random_int(0, 16777215));
    }
}
imagepng($img, 'perf-pesada.png');
```

**Medición.** DevTools > Network, con «Disable cache» y sin limitación de red. Hacer una carga de calentamiento y luego 3 mediciones; registrar la mediana de `Time` del documento y de `Load`. Umbrales propuestos por este plan para entorno local: documento ≤ 2 s y `Load` ≤ 4 s.

**Llamada AJAX.** Con sesión de perf_est1, en la consola de cualquier página de Moodle (cambiar `page` y `perpage` según el caso):

```js
require(['core/ajax'], ajax => ajax.call([{
    methodname: 'local_chuspasocial_get_posts',
    args: {courseid: 0, page: 0, perpage: 20}
}])[0].then(r => console.log(r.posts.length, r.posts.map(p => p.content)))
    .catch(console.error));
```

## 3. Casos de prueba

### SOC-PERF-01 — Primera página del muro con 46 publicaciones

- **Tipo:** Válido
- **Escenario:** Carga inicial del muro.
- **Datos de entrada:** perf_est1, `/local/chuspasocial/index.php`.
- **Pasos:**
  1. Iniciar sesión.
  2. Abrir la URL.
  3. Contar las publicaciones y anotar la primera y la última.
- **Resultado esperado:** 20 publicaciones, de PERF-POST-46 a PERF-POST-27, sin errores.

### SOC-PERF-02 — Páginas 0, 1 y 2 del muro

- **Tipo:** Válido
- **Escenario:** Navegación sin duplicados ni saltos.
- **Datos de entrada:** `index.php?page=0`, `?page=1`, `?page=2`.
- **Pasos:**
  1. Abrir cada URL en orden.
  2. Copiar los identificadores PERF-POST de cada página.
  3. Compararlos.
- **Resultado esperado:** 20 (46–27), 20 (26–07) y 6 (06–01): 46 únicos, sin faltantes.

### SOC-PERF-03 — Páginas del servicio AJAX

- **Tipo:** Válido
- **Escenario:** `get_posts` respeta la paginación.
- **Datos de entrada:** `page` 0, 1 y 2; `perpage: 20`.
- **Pasos:**
  1. Ejecutar la llamada de la sección 2 con cada valor.
  2. Registrar cantidad, contenidos y tiempo en Network.
- **Resultado esperado:** 20, 20 y 6 elementos sin repetidos; cada petición ≤ 2 s.

### SOC-PERF-04 — Página fuera de rango

- **Tipo:** Borde
- **Escenario:** Solicitar una página sin datos.
- **Datos de entrada:** AJAX `page: 3` y `index.php?page=999`.
- **Pasos:**
  1. Ejecutar la llamada AJAX.
  2. Abrir la URL.
- **Resultado esperado:** AJAX devuelve `posts` vacío; la página muestra «Aún no hay publicaciones», sin errores.

### SOC-PERF-05 — Valores inválidos en AJAX

- **Tipo:** Inválido
- **Escenario:** Parámetros fuera de los límites.
- **Datos de entrada:** (`page: -1`, `perpage: 20`), (`page: 0`, `perpage: 0`) y (`page: 0`, `perpage: 51`).
- **Pasos:**
  1. Ejecutar la llamada con cada par.
  2. Copiar el error de la consola.
- **Resultado esperado:** Las tres se rechazan con `invalidparameter`, sin datos ni detalles SQL.

### SOC-PERF-06 — Marketplace, páginas 0, 1 y 2

- **Tipo:** Válido
- **Escenario:** Navegación en «Mis cursos» con 46 anuncios.
- **Datos de entrada:** perf_est1, `marketplace.php?tab=courses`.
- **Pasos:**
  1. Anotar los títulos de la primera página.
  2. Pulsar «Siguiente» dos veces, anotando los títulos.
  3. Pulsar «Anterior» una vez.
- **Resultado esperado:** 20 (46–27), 20 (26–07) y 6 (06–01) sin duplicados; en la última no hay «Siguiente»; «Anterior» vuelve a 26–07.

### SOC-PERF-07 — Estudiante de otro curso

- **Tipo:** Borde
- **Escenario:** Marketplace sin anuncios vinculados a sus cursos.
- **Datos de entrada:** perf_est2, `marketplace.php?tab=courses&page=0`.
- **Pasos:**
  1. Iniciar sesión.
  2. Abrir la URL.
- **Resultado esperado:** Mensaje de que no hay libros; sin anuncios de PERF-A ni botones de paginación.

### SOC-PERF-08 — Búsquedas repetidas y paginadas

- **Tipo:** Válido
- **Escenario:** Estabilidad al repetir una búsqueda.
- **Datos de entrada:** `marketplace.php?tab=search&search=PERF-LIBRO&page=0`, luego páginas 1 y 2.
- **Pasos:**
  1. Abrir la página 0 y recargarla 10 veces seguidas con F5.
  2. Registrar el tiempo de la primera y la décima carga.
  3. Recorrer las páginas con «Siguiente».
- **Resultado esperado:** Mismos resultados y orden en las 10 cargas; ninguna supera 2 s; el término se conserva al paginar; 20, 20 y 6 resultados.

### SOC-PERF-09 — Búsquedas especiales

- **Tipo:** Inválido
- **Escenario:** Entradas vacías o maliciosas.
- **Datos de entrada:** `search=` vacío, `%`, `_`, `' OR '1'='1` y `NOEXISTE-999`.
- **Pasos:**
  1. En la pestaña Buscar, enviar cada valor.
  2. Observar la respuesta y su tiempo.
- **Resultado esperado:** Vacío pide buscar libros; los demás no devuelven anuncios (los comodines se tratan como texto). Sin errores SQL y ≤ 2 s.

### SOC-PERF-10 — Parámetro `page` manipulado

- **Tipo:** Inválido
- **Escenario:** Valores no válidos en la URL.
- **Datos de entrada:** `page=-1` y `page=abc` en `index.php` y en `marketplace.php?tab=courses`.
- **Pasos:**
  1. Abrir las cuatro URL.
  2. Revisar contenido y mensajes.
- **Resultado esperado:** Se muestra la primera página, sin errores ni trazas.

### SOC-PERF-11 — Tiempos de carga en Network

- **Tipo:** Válido
- **Escenario:** Comparar primera y última página.
- **Datos de entrada:** `index.php?page=0`, `index.php?page=2`, `marketplace.php?tab=courses&page=0` y `&page=2`.
- **Pasos:**
  1. Aplicar el método de medición de la sección 2 a cada URL.
  2. Exportar un HAR o capturar la pestaña Network.
- **Resultado esperado:** Todas cumplen documento ≤ 2 s y `Load` ≤ 4 s.

### SOC-PERF-12 — Publicación con imágenes pesadas

- **Tipo:** Borde
- **Escenario:** Imágenes grandes en el muro.
- **Datos de entrada:** admin; 4 copias de `perf-pesada.png` con nombres `p1.png` a `p4.png` en PERF-POST-46.
- **Pasos:**
  1. En el muro, pulsar editar en PERF-POST-46.
  2. Adjuntar las 4 imágenes y guardar.
  3. Recargar el muro con Network abierto y filtro `Img`.
- **Resultado esperado:** Las 4 se ven sin desbordar la tarjeta, tienen `loading="lazy"`, responden HTTP 200 y el texto es utilizable antes de terminar su descarga.

### SOC-PERF-13 — Anuncio con fotos pesadas

- **Tipo:** Borde
- **Escenario:** Fotos grandes en el detalle de un anuncio.
- **Datos de entrada:** admin; 3 copias de la imagen en PERF-LIBRO-46.
- **Pasos:**
  1. Abrir el anuncio, editarlo, adjuntar las 3 fotos y guardar.
  2. Recargar `listing.php?id=N` con Network abierto.
  3. Volver al marketplace y repetir la medición.
- **Resultado esperado:** El detalle muestra las 3 fotos (HTTP 200); la rejilla no descarga las fotos y mantiene documento ≤ 2 s.

### SOC-PERF-14 — Acceso como invitado

- **Tipo:** Inválido
- **Escenario:** Invitado intenta paginar.
- **Datos de entrada:** `index.php?page=1` y `marketplace.php?page=1`.
- **Pasos:**
  1. Entrar como invitado.
  2. Abrir ambas URL.
- **Resultado esperado:** Se niega el acceso o se pide iniciar sesión; no se muestran datos.

## 4. Plantilla de registro de resultados

Datos de la ejecución: sistema operativo, versiones de PHP, Moodle, base de datos y navegador, y commit SHA probado.

| ID | Resultado real | Estado (Pasa/Falla/Bloqueado) | Evidencia | Bug (#) |
| --- | --- | --- | --- | --- |
| SOC-PERF-01 | | | | |
| SOC-PERF-02 | | | | |
| SOC-PERF-03 | | | | |
| SOC-PERF-04 | | | | |
| SOC-PERF-05 | | | | |
| SOC-PERF-06 | | | | |
| SOC-PERF-07 | | | | |
| SOC-PERF-08 | | | | |
| SOC-PERF-09 | | | | |
| SOC-PERF-10 | | | | |
| SOC-PERF-11 | | | | |
| SOC-PERF-12 | | | | |
| SOC-PERF-13 | | | | |
| SOC-PERF-14 | | | | |
