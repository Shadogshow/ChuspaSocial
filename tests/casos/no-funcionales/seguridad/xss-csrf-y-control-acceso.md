# Plan de pruebas manuales: XSS, CSRF y control de acceso directo

## 1. Objetivo y alcance

Verificar que el plugin escape el contenido de usuarios, exija `sesskey` en las acciones que modifican datos y rechace accesos directos no autorizados.

**Cubre:**

- `/local/chuspasocial/index.php`, `course.php?id=N`, `post_edit.php?id=N`.
- `listing_edit.php`, `listing.php?id=N`, `marketplace.php`, `moderation.php`.
- Servicios AJAX de `classes/external/` mediante `/lib/ajax/service.php`.

**Queda fuera:** inyección SQL, escaneos automáticos, fuerza bruta, configuración del servidor y seguridad del núcleo de Moodle.

**Observaciones del código en `dev` (confirmar al ejecutar):**

- `index.php` no entrega `reactions` ni `hasreacted` a `post_exporter`; las pruebas de publicaciones usan `course.php`.
- `report.js` no envía `itemtype` y `report_item` llama a `create_report()` con un argumento incompatible; los reportes de prueba se insertan por script.
- `moderation.php` filtra `status = 'open'`, pero los reportes pendientes se guardan como `0`.
- El JS de comentarios no se inicializa en las páginas; los comentarios se prueban por AJAX.
- `listing.php` no comprueba si el anuncio está oculto.

## 2. Entorno y precondiciones

- Moodle 4.5 LTS local, PHP 8.1 a 8.3 y MariaDB o PostgreSQL.
- `ChuspaSocial/src` enlazado en `moodle/local/chuspasocial` y plugin instalado.
- Modo desarrollador con `$CFG->cachejs = false;` o JS AMD compilado.
- Marketplace activado. Chrome o Edge con DevTools.

| Cuenta | Rol | Curso |
| --- | --- | --- |
| admin | Administrador | — |
| sec_docente | Docente | SEC-A |
| sec_est1 | Estudiante | SEC-A |
| sec_est2 | Estudiante | SEC-B |
| invitado | Invitado de Moodle | — |

**Datos base:** con sec_est1, crear la publicación `SEC-POST-A` en el muro de SEC-A (anotar `P1` del atributo `data-postid`) y el anuncio `SEC-LIBRO-A`, precio 50, curso SEC-A (anotar `L1` de la URL). Anotar `C1`, el id del curso SEC-A.

**Reporte de prueba:** guardar como `seed_report.php` en la raíz de Moodle (fuera del repositorio) y ejecutar `php seed_report.php P1`, usando el número real. Imprime el id `R1`.

```php
<?php
define('CLI_SCRIPT', true);
require(__DIR__ . '/config.php');
echo $DB->insert_record('local_chuspasocial_report', (object) [
    'itemtype' => 'post', 'itemid' => (int) $argv[1], 'reporterid' => get_admin()->id,
    'reason' => 'Prueba SEC', 'status' => 0, 'timecreated' => time()]), "\n";
```

**Payloads:** `X1 = <script>alert(1)</script>` y `X2 = <img src=x onerror=alert(2)>`.

## 3. Casos de prueba

### SOC-SEC-01 — Script en una publicación

- **Tipo:** Inválido
- **Escenario:** XSS almacenado en el muro del curso.
- **Datos de entrada:** `SEC01 <script>alert(1)</script>`.
- **Pasos:**
  1. Con sec_est1, abrir `course.php?id=C1`.
  2. En el editor, activar la vista de código HTML, pegar el dato y publicar.
  3. Recargar la página con la consola abierta.
- **Resultado esperado:** No aparece ninguna alerta y el DOM de la publicación no contiene un `<script>` ejecutable.

### SOC-SEC-02 — Imagen con onerror en una publicación

- **Tipo:** Inválido
- **Escenario:** XSS por atributo de evento.
- **Datos de entrada:** `SEC02 <img src=x onerror=alert(2)>`.
- **Pasos:**
  1. Publicar el dato desde la vista de código del editor.
  2. Recargar e inspeccionar la imagen en Elements.
- **Resultado esperado:** Sin alerta; el atributo `onerror` fue eliminado o escapado.

### SOC-SEC-03 — Payloads en comentarios

- **Tipo:** Inválido
- **Escenario:** XSS mediante `local_chuspasocial_add_comment`.
- **Datos de entrada:** `postid: P1`; `content`: X1 y luego X2.
- **Pasos:**
  1. Con sec_est1, ejecutar en la consola, cambiando `P1` y el contenido:
     `require(['core/ajax'], a => a.call([{methodname: 'local_chuspasocial_add_comment', args: {postid: P1, content: '<img src=x onerror=alert(2)>'}}])[0].then(console.log).catch(console.error));`
  2. Recargar el muro y revisar la respuesta y el registro en `local_chuspasocial_comment`.
- **Resultado esperado:** Se guarda como texto plano (`contentformat` de texto plano) y no se ejecuta en ninguna pantalla donde se muestre.

### SOC-SEC-04 — Payloads en tags

- **Tipo:** Inválido
- **Escenario:** XSS en etiquetas al editar una publicación.
- **Datos de entrada:** Tags X1 y X2.
- **Pasos:**
  1. Con sec_est1, abrir `post_edit.php?id=P1`.
  2. Agregar ambos tags y guardar.
  3. Volver al muro, inspeccionar los tags y hacer clic en ellos.
- **Resultado esperado:** Los caracteres HTML se eliminan o escapan; no hay alertas.

### SOC-SEC-05 — Payloads en el título de un libro

- **Tipo:** Inválido
- **Escenario:** XSS en anuncios.
- **Datos de entrada:** Títulos `SEC05 X1` y `SEC05 X2` (con los payloads completos), autor `Prueba`, precio `50`, curso SEC-A.
- **Pasos:**
  1. Con sec_est1, crear un anuncio por cada título en `listing_edit.php`.
  2. Abrir su detalle, el marketplace y buscar `SEC05`.
- **Resultado esperado:** El título se muestra limpio o escapado en todas las vistas, sin alertas.

### SOC-SEC-06 — Caracteres especiales legítimos

- **Tipo:** Borde
- **Escenario:** El saneamiento no rompe texto válido.
- **Datos de entrada:** Título `C < D & "E"`.
- **Pasos:**
  1. Crear un anuncio con ese título.
  2. Verlo en el detalle y en el marketplace.
- **Resultado esperado:** No hay HTML interpretado ni doble escape visible; registrar si el filtro recorta el texto.

### SOC-SEC-07 — Formulario sin sesskey válida

- **Tipo:** Inválido
- **Escenario:** CSRF en el formulario de publicación.
- **Datos de entrada:** `sesskey=abc123` y, en otro intento, campo eliminado.
- **Pasos:**
  1. En `course.php?id=C1`, escribir `SEC07`.
  2. En Elements, cambiar el valor del campo oculto `sesskey` y enviar.
  3. Recargar, repetir eliminando el campo.
- **Resultado esperado:** `SEC07` no se crea en ninguno de los dos intentos.

### SOC-SEC-08 — AJAX sin sesskey o con sesskey inválida

- **Tipo:** Inválido
- **Escenario:** CSRF en `toggle_reaction`.
- **Datos de entrada:** URL con `?sesskey=abc123` y sin parámetro.
- **Pasos:**
  1. Con sec_est1, ejecutar en la consola, cambiando `P1`:
     `fetch(M.cfg.wwwroot + '/lib/ajax/service.php?sesskey=abc123', {method: 'POST', body: JSON.stringify([{index: 0, methodname: 'local_chuspasocial_toggle_reaction', args: {postid: P1}}])}).then(r => r.json()).then(console.log);`
  2. Repetir sin `?sesskey=abc123`.
  3. Revisar `local_chuspasocial_reaction`.
- **Resultado esperado:** Ambas peticiones devuelven error de sesskey o parámetro faltante y no cambia ningún registro.

### SOC-SEC-09 — Marcar vendido sin sesskey válida

- **Tipo:** Inválido
- **Escenario:** CSRF en `listing.php`.
- **Datos de entrada:** `listing.php?id=L1`, `sesskey=abc123`.
- **Pasos:**
  1. Con sec_est1, abrir el anuncio.
  2. Cambiar el `sesskey` oculto en Elements y pulsar «Marcar como vendido».
- **Resultado esperado:** Error de sesskey; el anuncio sigue disponible.

### SOC-SEC-10 — Ocultar contenido sin sesskey

- **Tipo:** Inválido
- **Escenario:** CSRF en moderación.
- **Datos de entrada:** `moderation.php?hide=R1` y `moderation.php?hide=R1&sesskey=abc123`.
- **Pasos:**
  1. Con admin, abrir ambas URL.
  2. Comprobar que `SEC-POST-A` siga en el muro.
- **Resultado esperado:** Error en ambos casos; la publicación no se oculta.

### SOC-SEC-11 — Acceso directo a moderación

- **Tipo:** Inválido
- **Escenario:** Roles sin permiso.
- **Datos de entrada:** `moderation.php` con sec_est1, sec_docente, invitado y sin sesión.
- **Pasos:**
  1. Abrir la URL con cada cuenta.
- **Resultado esperado:** Se deniega el permiso o se redirige al inicio de sesión; no se muestran reportes.

### SOC-SEC-12 — Moderación autorizada

- **Tipo:** Válido
- **Escenario:** El administrador oculta un contenido reportado.
- **Datos de entrada:** Reporte `R1`, botón «Ocultar contenido».
- **Pasos:**
  1. Con admin, abrir `moderation.php`.
  2. Pulsar el botón del reporte.
  3. Revisar el muro con sec_est1.
- **Resultado esperado:** El reporte aparece, se resuelve y `SEC-POST-A` deja de verse. Si no aparece o hay error SQL, registrar Falla.

### SOC-SEC-13 — IDOR al editar una publicación

- **Tipo:** Inválido
- **Escenario:** Cambiar el ID en la URL.
- **Datos de entrada:** `post_edit.php?id=P1` con sec_est2 y sec_docente.
- **Pasos:**
  1. Abrir la URL con cada cuenta.
- **Resultado esperado:** Acceso denegado; no se muestra el formulario ni el contenido.

### SOC-SEC-14 — IDOR al editar un anuncio

- **Tipo:** Inválido
- **Escenario:** Anuncio ajeno.
- **Datos de entrada:** `listing_edit.php?id=L1` con sec_est2.
- **Pasos:**
  1. Abrir la URL.
  2. Comprobar el anuncio con sec_est1.
- **Resultado esperado:** Error de permisos; el anuncio no cambia.

### SOC-SEC-15 — Acceso a un curso ajeno

- **Tipo:** Inválido
- **Escenario:** Estudiante no inscrito.
- **Datos de entrada:** sec_est2; `course.php?id=C1`; `get_posts` con `courseid: C1`; `add_comment` con `postid: P1`.
- **Pasos:**
  1. Abrir la URL.
  2. Ejecutar por `core/ajax` ambas llamadas, cambiando los IDs.
- **Resultado esperado:** Las tres operaciones se rechazan y no se exponen datos de SEC-A.

### SOC-SEC-16 — Anuncio oculto por URL directa

- **Tipo:** Borde
- **Escenario:** Contenido moderado accesible por ID.
- **Datos de entrada:** `listing.php?id=L1` con `hidden = 1`.
- **Pasos:**
  1. Cambiar `hidden` a 1 en `local_chuspasocial_listing` para `L1`.
  2. Con sec_est2, abrir la URL.
  3. Restaurar `hidden` a 0.
- **Resultado esperado:** No se muestra el contenido del anuncio oculto.

## 4. Plantilla de registro de resultados

Datos de la ejecución: sistema operativo, versiones de PHP, Moodle, base de datos y navegador, y commit SHA probado.

| ID | Resultado real | Estado (Pasa/Falla/Bloqueado) | Evidencia | Bug (#) |
| --- | --- | --- | --- | --- |
| SOC-SEC-01 | | | | |
| SOC-SEC-02 | | | | |
| SOC-SEC-03 | | | | |
| SOC-SEC-04 | | | | |
| SOC-SEC-05 | | | | |
| SOC-SEC-06 | | | | |
| SOC-SEC-07 | | | | |
| SOC-SEC-08 | | | | |
| SOC-SEC-09 | | | | |
| SOC-SEC-10 | | | | |
| SOC-SEC-11 | | | | |
| SOC-SEC-12 | | | | |
| SOC-SEC-13 | | | | |
| SOC-SEC-14 | | | | |
| SOC-SEC-15 | | | | |
| SOC-SEC-16 | | | | |
