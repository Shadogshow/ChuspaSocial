# Auditoría de claves foráneas e índices XMLDB — ChuspaSocial

> Issue: #1387 · Fecha: 2026-12-10 · Base: `dev` @ `ab2b5eb` · Estado: borrador para revisión

## 1. Alcance y metodología

**Archivos auditados** (solo lectura, no se modificó ninguno):

- `src/db/install.xml` (7 tablas, `VERSION="20261020"`)
- `src/db/upgrade.php`
- `src/classes/local/*.php`: `comment_service`, `follow_service`, `listing_service`, `observer`, `post_service`, `reaction_service`, `report_service`, `tag_service` y las clases de `persistent/`. `hook_callbacks.php` no ejecuta consultas.

**Archivos complementarios** (no pedidos por la issue, pero consultan las mismas tablas): `src/moderation.php`, `src/marketplace.php`, `src/listing_edit.php`, `src/classes/external/*.php` y `src/classes/privacy/provider.php`.

**Método:**

1. Inventario de claves e índices declarados en `install.xml`.
2. Inventario de las consultas que tocan las tablas del plugin: predicados, `ORDER BY` y `LIMIT`.
3. Cruce consulta/índice con la regla del prefijo izquierdo: un índice `(a, b, c)` sirve a consultas que filtran por `a`, por `a, b` o por `a, b, c`, pero no por `b` solo.
4. Propuesta de cambios compatibles con XMLDB, con el bloque de `install.xml` y el paso de `upgrade.php`.

**Limitaciones:**

- Es una revisión estática. No se ejecutó `EXPLAIN`, ni se midieron tiempos o volúmenes de datos; por eso este documento no incluye cifras de mejora. La sección 7 explica cómo validar cada propuesta.
- Los índices de las tablas del núcleo de Moodle (`user`, `course`, `tag`, `tag_instance`, `context`) no se auditan.
- El optimizador se comporta distinto en MySQL/MariaDB y en PostgreSQL; las afirmaciones sobre ordenamiento deben confirmarse con `EXPLAIN` en el motor real de despliegue.

**Prioridad:** **Alta** = afecta el resultado o escala mal en una ruta crítica · **Media** = mejora clara en una consulta frecuente · **Baja** = mejora menor u opcional.

## 2. Cómo trata XMLDB las claves foráneas

La documentación de XMLDB indica que, al declarar una clave foránea, Moodle crea automáticamente el índice sobre sus campos, por lo que no hay que declarar un `INDEX` aparte para esos campos. Dos consecuencias para esta auditoría:

- Una clave foránea cuenta como índice. Una tabla sin `INDEX` propio, como `comment`, igual tiene índice sobre las columnas de sus claves.
- Si se declara una clave foránea sobre un campo que ya es prefijo de otro índice, el índice generado queda redundante. Es el caso de `reaction.postid` frente a `postid_userid`.

Moodle no usa estas claves como restricciones referenciales: la limpieza de filas huérfanas la hace el código (por ejemplo, `post_service::delete_post()` borra a mano los comentarios y las reacciones de la publicación).

## 3. Resumen

| Tabla | Claves foráneas declaradas | Índices declarados | Estado | Acción propuesta |
| --- | --- | --- | --- | --- |
| `local_chuspasocial_reaction` | `postid`, `userid` | UNIQUE `postid_userid` | Correcto | Ninguna |
| `local_chuspasocial_comment` | `postid`, `userid` | ninguno propio | Suficiente hoy | Ninguna por ahora (ver 4.2) |
| `local_chuspasocial_post` | `userid` | `courseid_timecreated` | Mejorable | P1 (Media) |
| `local_chuspasocial_lstcourse` | ninguna | UNIQUE `listingid_courseid`, `courseid` | Correcto | Ninguna |
| `local_chuspasocial_report` | ninguna | `status`, `itemtype_itemid` | Mejorable | P2 (Media), P3 y P4 (Baja) |
| `local_chuspasocial_listing` | ninguna | `status_timecreated`, `userid` | Correcto | Ninguna |
| `local_chuspasocial_follow` | ninguna | UNIQUE `userid_itemtype_itemid`, `itemtype_itemid` | Correcto | Ninguna |

**Índices que menciona la issue:**

| Índice pedido | Estado en el código actual |
| --- | --- |
| `(courseid, hidden, timecreated)` | No existe. `post` tiene `(courseid, timecreated)`. Propuesta **P1**. |
| `(postid, userid)` | Existe como UNIQUE en `reaction`. En `comment` no aplica: se consulta por `postid` y `hidden`. |
| `(status, timecreated)` | Existe en `listing`. En `report` solo hay `(status)`. Propuesta **P2**. |

Además, la auditoría encontró dos problemas que no son de índices pero condicionan las propuestas; están en la sección 6.

## 4. Auditoría por tabla

### 4.1 `local_chuspasocial_reaction`

**Claves:** `primary(id)`, foránea `postid` → `local_chuspasocial_post.id`, foránea `userid` → `user.id`.
**Índices:** UNIQUE `postid_userid` `(postid, userid)`.

| Consulta | Predicado / orden | Índice que la sirve | Veredicto |
| --- | --- | --- | --- |
| `reaction_service.php:78` (`toggle`) | `postid = ? AND userid = ?` | `postid_userid` completo | Óptimo |
| `reaction_service.php:80` | `id = ?` | PK | Óptimo |
| `reaction_service.php:122-126` (`count_for_posts`) | `postid IN (...) GROUP BY postid` | prefijo `postid` | Bien |
| `reaction_service.php:156-160` (`has_reacted_many`) | `postid IN (...) AND userid = ?` | `postid_userid` | Óptimo |
| `post_service.php:150` (`delete_post`) | `postid = ?` | prefijo `postid` | Bien |
| `classes/external/get_posts.php:99-106` | conteo y "yo reaccioné" por `postid IN (...)` | `postid_userid` | Bien |
| `classes/privacy/provider.php` (varias) | `userid = ?`; `postid` + `userid` | clave foránea `userid`; `postid_userid` | Bien |

**Hallazgos:** sin cambios. El índice que genera la clave foránea `postid` queda cubierto por el prefijo de `postid_userid`; es redundante pero inocuo, y se conserva porque documenta la relación. La unicidad `(postid, userid)` no incluye `type`, lo que coincide con `toggle()`: solo existe el tipo `like`, y una segunda pulsación quita la reacción.

### 4.2 `local_chuspasocial_comment`

**Claves:** `primary(id)`, foránea `postid` → `local_chuspasocial_post.id`, foránea `userid` → `user.id`.
**Índices:** ninguno propio (los de las claves foráneas los genera Moodle).

| Consulta | Predicado / orden | Índice que la sirve | Veredicto |
| --- | --- | --- | --- |
| `comment_service.php:58` (`get_comments`) | `postid = ? AND hidden = 0 ORDER BY timecreated ASC, id ASC`, sin `LIMIT` | índice de la clave `postid` | Suficiente: localiza los comentarios del post y ordena ese conjunto |
| `post_service.php:144` (`delete_post`) | `postid = ?` | índice de la clave `postid` | Óptimo |
| `moderation.php:101`, `classes/external/report_item.php:87` | `id = ?` | PK | Óptimo |
| `classes/privacy/provider.php` (varias) | `userid = ?`; `postid` | índices de las claves | Bien |

**Hallazgos:** sin cambios propuestos. Un índice `(postid, hidden, timecreated)` evitaría el paso de ordenamiento, pero `get_comments()` no pagina: devuelve todos los comentarios del post, así que el costo dominante es el tamaño del resultado y no el orden. Si se agrega paginación, conviene reevaluar este índice.
La issue pide revisar `(courseid, hidden, timecreated)`; `comment` no tiene `courseid`, y el equivalente es el filtro por `postid`, que ya está cubierto.

### 4.3 `local_chuspasocial_post`

**Claves:** `primary(id)`, foránea `userid` → `user.id`. `courseid` no tiene clave foránea: el valor `0` significa "muro general" y no existe en `course`.
**Índices:** `courseid_timecreated` `(courseid, timecreated)`.

| Consulta | Predicado / orden | Índice que la sirve | Veredicto |
| --- | --- | --- | --- |
| `post_service.php:345` (`get_course_feed`) | `courseid = ? AND hidden = 0 ORDER BY timecreated DESC, id DESC LIMIT` | `courseid_timecreated`: filtra y ordena; `hidden` se evalúa fila a fila | Bien, mejorable (**P1**) |
| `post_service.php:371` (`get_general_feed`) | `courseid IN (cursos del usuario + 0) ORDER BY timecreated DESC, id DESC LIMIT`, sin `hidden` | `courseid_timecreated` sirve el filtro; con varios valores de `courseid` el orden global requiere ordenar | Aceptable; ver hallazgo H-B |
| `post_service.php:429-451` (`get_personal_feed`) | `hidden = 0 AND (visibilidad por curso) AND EXISTS(follow...) ORDER BY ... LIMIT` | `EXISTS` sobre `follow` usa el UNIQUE `userid_itemtype_itemid`; `post` usa `courseid_timecreated` | Bien |
| `tag_service.php:77-87` (`get_feed_by_tag`) | `JOIN tag_instance, tag; hidden = 0 AND courseid ...` | acceso por tablas del núcleo y PK de `post` | Fuera de alcance (núcleo) |
| `observer.php:107` | `courseid = ? AND type = 'activity' AND content LIKE '%...%'` | `courseid_timecreated` para `courseid`; el `LIKE` con comodín inicial no se puede indexar | Aceptable: solo corre al crear tareas |
| `post_service.php:103`, `comment_service.php:47`, `moderation.php:93,104` | `id = ?` | PK | Óptimo |
| `classes/privacy/provider.php:260` | `userid = ? AND courseid = ?` | índice de la clave `userid` | Bien |

**Hallazgo P1 (Media): falta `hidden` en el índice del muro por curso.**
`get_course_feed()` es la consulta del muro de cada materia (la usan `course.php` y la API `get_posts`). Hoy el índice resuelve `courseid` y el orden, pero `hidden = 0` se comprueba fila por fila. Un índice `(courseid, hidden, timecreated)` deja los tres elementos en el índice. Nota sobre el `id DESC` del `ORDER BY`: en InnoDB (MySQL/MariaDB) la clave primaria forma parte implícita de todo índice secundario, así que el orden `(timecreated, id)` lo puede entregar el índice; en PostgreSQL hay que confirmar con `EXPLAIN` si queda un paso de ordenamiento.
**Se propone agregarlo y conservar `courseid_timecreated`**, porque `get_general_feed()` no filtra `hidden` (H-B) y se apoya en el índice actual. Cuando H-B se corrija, `courseid_timecreated` podría retirarse en un paso de upgrade posterior.

### 4.4 `local_chuspasocial_lstcourse`

**Claves:** `primary(id)`. No declara claves foráneas.
**Índices:** UNIQUE `listingid_courseid` `(listingid, courseid)` e índice `courseid`.

| Consulta | Predicado / orden | Índice que la sirve | Veredicto |
| --- | --- | --- | --- |
| `listing_service.php:113` (`get_for_my_courses`) | `EXISTS (lc.listingid = l.id AND lc.courseid IN (...))` | `listingid_courseid` completo | Óptimo |
| `classes/external/get_listings.php:214` | `EXISTS (lc.listingid = l.id AND lc.courseid IN (...))` | `listingid_courseid` | Óptimo |
| `listing_service.php:230,314`, `classes/privacy/provider.php:588,799` | `listingid = ?` / `listingid IN (...)` | prefijo `listingid` | Óptimo |
| `marketplace.php:84`, `listing_edit.php:117`, `classes/external/report_item.php:111` | `listingid IN (...)` / `listingid = ?` | prefijo `listingid` | Óptimo |
| `classes/privacy/provider.php:452` | `courseid = ?` (borrado al eliminar datos del contexto de curso) | índice `courseid` | Óptimo |

**Hallazgos:** sin cambios necesarios. El índice `courseid` sí tiene un consumidor: el borrado de datos de privacidad por curso.
Opcional (Baja): declarar `courseid` como clave foránea hacia `course.id` en lugar de índice simple; genera el mismo índice y documenta la relación. No conviene declarar clave foránea sobre `listingid`: su índice automático duplicaría el prefijo del UNIQUE.

### 4.5 `local_chuspasocial_report`

**Claves:** `primary(id)`. No declara claves foráneas; `reporterid` y `resolvedby` apuntan a `user.id` sin documentarlo.
**Índices:** `status` y `itemtype_itemid` `(itemtype, itemid)`.

| Consulta | Predicado / orden | Índice que la sirve | Veredicto |
| --- | --- | --- | --- |
| `moderation.php:60` (lista de reportes) | `status = 'open' ORDER BY timecreated ASC`, sin `LIMIT` | `status`; el orden por `timecreated` se hace aparte | Mejorable (**P2**) |
| `report_service.php:77` (`submit`, control de duplicados) | `reporterid = ? AND itemtype = ? AND itemid = ?` | `itemtype_itemid`; `reporterid` se filtra fila a fila | Aceptable: pocas filas por contenido |
| `report_service.php:150` (`resolve_and_hide`) | `id = ?` | PK | Óptimo |
| `classes/privacy/provider.php:128-144,172-207` | `itemtype = ? AND itemid = ? AND reporterid = ?`; `resolvedby = ?` | `itemtype_itemid` para los dos primeros; `reporterid` y `resolvedby` sin índice | Mejorable (**P3**, **P4**) |
| `classes/privacy/provider.php:322-342` | `reporterid = ? AND itemtype = ?` | ninguno útil | Mejorable (**P3**) |

**P2 (Media): `status` con `timecreated`.** La lista de moderación filtra por estado y ordena por fecha de creación. Con `(status, timecreated)` el índice entrega las filas ya ordenadas. El índice `status` actual pasa a ser prefijo del nuevo y se retira. Depende del hallazgo H-A: antes de implementarlo hay que decidir cómo se representa `status`.
**P3 (Baja): índice con `reporterid` al frente.** Las exportaciones y borrados de privacidad buscan por `reporterid`, y `submit()` filtra por `reporterid, itemtype, itemid`. Un índice `(reporterid, itemtype, itemid)` cubre ambos usos. Se conserva `itemtype_itemid`, que usan los cruces de privacidad por `itemid`.
**P4 (Baja): índice sobre `resolvedby`.** Solo lo consulta el módulo de privacidad (columna anulable).
Los cuatro usos de P3 y P4 son poco frecuentes (control de duplicados al reportar y solicitudes de privacidad), por eso son prioridad Baja.

### 4.6 `local_chuspasocial_listing`

**Claves:** `primary(id)`. No declara claves foráneas; `userid` se resuelve con un índice simple.
**Índices:** `status_timecreated` `(status, timecreated)` e índice `userid`.

| Consulta | Predicado / orden | Índice que la sirve | Veredicto |
| --- | --- | --- | --- |
| `listing_service.php:53-56` (`search`) | `(title LIKE '%q%' OR author LIKE '%q%') AND hidden = 0 ORDER BY timecreated DESC, id DESC` | ninguno: `LIKE` con comodín inicial | Límite del diseño; ver nota |
| `listing_service.php:108-117` (`get_for_my_courses`) | `status = 'available' AND hidden = 0 AND EXISTS(...) ORDER BY timecreated DESC, id DESC` | `status_timecreated` | Bien |
| `classes/external/get_listings.php:213-218` | igual al anterior, o búsqueda por texto | `status_timecreated` / ninguno para el texto | Bien / límite del diseño |
| `classes/privacy/provider.php:370` | `userid = ?` | índice `userid` | Óptimo |
| `moderation.php:112`, `listing_edit.php:53`, `classes/external/report_item.php:107` | `id = ?` | PK | Óptimo |

**Hallazgos:** sin cambios en índices. Nota: la búsqueda por título o autor recorre los anuncios y los ordena; ningún índice B-tree lo resuelve con `LIKE '%texto%'`. Si el marketplace crece, las opciones están fuera de XMLDB (búsqueda de texto completo del motor o un índice externo) y merecen una issue propia.
Opcional (Baja): declarar `userid` como clave foránea hacia `user.id` en lugar de índice simple; mismo índice, relación documentada.

### 4.7 `local_chuspasocial_follow`

**Claves:** `primary(id)`. No declara claves foráneas; `itemid` es polimórfico (`user.id` o `tag.id` según `itemtype`) y no puede tener clave foránea.
**Índices:** UNIQUE `userid_itemtype_itemid` `(userid, itemtype, itemid)` e `itemtype_itemid` `(itemtype, itemid)`.

| Consulta | Predicado / orden | Índice que la sirve | Veredicto |
| --- | --- | --- | --- |
| `follow_service.php:34,84` y `classes/external/toggle_follow.php:93` | `userid, itemtype, itemid` | UNIQUE completo | Óptimo |
| `follow_service.php:63,99` | `userid, itemtype, itemid` (borrado) | UNIQUE completo | Óptimo |
| `follow_service.php:143-148` (`get_followers`) | `itemtype = 'user' AND itemid = ? ORDER BY f.id DESC` | `itemtype_itemid` | Óptimo |
| `follow_service.php:174-179` (`get_following`) | `userid = ? AND itemtype = 'user' ORDER BY f.id DESC` | prefijo `(userid, itemtype)` del UNIQUE | Óptimo |
| `post_service.php:435-447` (`get_personal_feed`) | `fu.userid, fu.itemtype, fu.itemid = p.userid`; `ft.userid, ft.itemtype` | UNIQUE (completo y prefijo) | Óptimo |
| `classes/privacy/provider.php:187-190` | `userid = ?`; `itemtype = 'user' AND itemid = ?` | UNIQUE; `itemtype_itemid` | Óptimo |

**Hallazgos:** sin cambios. Es la tabla mejor indexada del plugin: cada consulta encuentra un índice completo o un prefijo útil.

## 5. Propuestas: bloques XMLDB y pasos de `upgrade.php`

| Id | Tabla | Cambio | Prioridad |
| --- | --- | --- | --- |
| P1 | `post` | Agregar `courseid_hidden_timecreated` `(courseid, hidden, timecreated)` | Media |
| P2 | `report` | Reemplazar `status` por `status_timecreated` `(status, timecreated)` | Media (depende de H-A) |
| P3 | `report` | Agregar `reporterid_itemtype_itemid` `(reporterid, itemtype, itemid)` | Baja |
| P4 | `report` | Agregar `resolvedby` `(resolvedby)` | Baja |

Las propuestas usan `INDEX` y no claves foráneas para que los pasos de `upgrade.php` usen solo funciones del gestor DDL (`index_exists`, `add_index`, `drop_index`) y se puedan repetir sin error.

### 5.1 Estado final en `src/db/install.xml`

Tabla `local_chuspasocial_post`:

```xml
<INDEXES>
    <INDEX NAME="courseid_timecreated" UNIQUE="false" FIELDS="courseid, timecreated"/>
    <INDEX NAME="courseid_hidden_timecreated" UNIQUE="false" FIELDS="courseid, hidden, timecreated"/>
</INDEXES>
```

Tabla `local_chuspasocial_report`:

```xml
<INDEXES>
    <INDEX NAME="status_timecreated" UNIQUE="false" FIELDS="status, timecreated"/>
    <INDEX NAME="itemtype_itemid" UNIQUE="false" FIELDS="itemtype, itemid"/>
    <INDEX NAME="reporterid_itemtype_itemid" UNIQUE="false" FIELDS="reporterid, itemtype, itemid"/>
    <INDEX NAME="resolvedby" UNIQUE="false" FIELDS="resolvedby"/>
</INDEXES>
```

El atributo `VERSION` de `<XMLDB ...>` debe actualizarse a la fecha del cambio.

### 5.2 Paso en `src/db/upgrade.php`

El número de versión es un ejemplo: debe ser la versión vigente cuando se implemente (hoy `version.php` está en `2026111200`).

```php
if ($oldversion < 2026121000) {
    // P1: post.courseid_hidden_timecreated.
    $table = new xmldb_table('local_chuspasocial_post');
    $index = new xmldb_index('courseid_hidden_timecreated', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'hidden', 'timecreated']);
    if (!$dbman->index_exists($table, $index)) {
        $dbman->add_index($table, $index);
    }

    $table = new xmldb_table('local_chuspasocial_report');

    // P2: report.status pasa a status_timecreated.
    $newindex = new xmldb_index('status_timecreated', XMLDB_INDEX_NOTUNIQUE, ['status', 'timecreated']);
    if (!$dbman->index_exists($table, $newindex)) {
        $dbman->add_index($table, $newindex);
    }
    $oldindex = new xmldb_index('status', XMLDB_INDEX_NOTUNIQUE, ['status']);
    if ($dbman->index_exists($table, $oldindex)) {
        $dbman->drop_index($table, $oldindex);
    }

    // P3: report.reporterid_itemtype_itemid.
    $index = new xmldb_index('reporterid_itemtype_itemid', XMLDB_INDEX_NOTUNIQUE, ['reporterid', 'itemtype', 'itemid']);
    if (!$dbman->index_exists($table, $index)) {
        $dbman->add_index($table, $index);
    }

    // P4: report.resolvedby.
    $index = new xmldb_index('resolvedby', XMLDB_INDEX_NOTUNIQUE, ['resolvedby']);
    if (!$dbman->index_exists($table, $index)) {
        $dbman->add_index($table, $index);
    }

    upgrade_plugin_savepoint(true, 2026121000, 'local', 'chuspasocial');
}
```

El orden de P2 (primero crear el índice nuevo y después borrar el viejo) evita dejar la tabla sin índice de `status` si el paso se interrumpe.

### 5.3 Notas para quien implemente

- `CONTRIBUTING.md` indica que los PR no modifican `version.php`: la versión del plugin se sube en una issue aparte. La implementación de estas propuestas necesita esa coordinación.
- `install.xml` y `upgrade.php` deben quedar equivalentes: una instalación nueva y una actualización tienen que terminar con los mismos índices.
- Crear o borrar índices en tablas grandes puede bloquear escrituras según el motor y la versión; conviene ejecutar la actualización en una ventana de bajo tráfico.
- **Opcional, no recomendado todavía:** convertir `(reporterid, itemtype, itemid)` en UNIQUE para que la base impida reportes duplicados. Hoy el control está en el código (`record_exists` y luego `insert_record`), con una ventana de carrera entre ambas operaciones. Antes habría que detectar duplicados existentes:

```sql
SELECT reporterid, itemtype, itemid, COUNT(*) AS total
  FROM mdl_local_chuspasocial_report
 GROUP BY reporterid, itemtype, itemid
HAVING COUNT(*) > 1;
```

## 6. Hallazgos fuera del alcance de esta issue

No se corrigieron aquí (la issue solo permite crear este documento). Se recomienda abrir issues aparte.

**H-A (Alta, funcional): `report.status` tiene dos representaciones incompatibles.**

- `install.xml`: `status` es `CHAR(20)` con valor por defecto `'open'`; `docs/modelo-datos.md:117` documenta `open`, `resolved` y `dismissed`.
- `persistent/report.php:36-39` define `status` como entero (`PARAM_INT`) con las constantes `STATUS_PENDING = 0` a `STATUS_ACTIONED = 3`. `report_service.php:86` inserta `STATUS_PENDING` y `report_service.php:154` asigna `STATUS_ACTIONED`.
- `moderation.php:62` lista los reportes con `status = 'open'`, y varios tests (`report_test.php:84`, `report_service_test.php:85`) también usan `'open'`.

Por lectura del código, un reporte creado con `submit()` se guardaría con `status` igual a `'0'` y la lista de `moderation.php`, que busca `'open'`, no lo mostraría. No se ejecutó en una instancia: conviene confirmarlo. Mientras no se decida la representación, P2 no puede implementarse con certeza, porque el índice depende de los valores que se almacenan.

**H-B (Media, funcional): consultas de listados que no filtran `hidden`.**

- `post_service.php:371-378` (`get_general_feed`) no filtra `hidden = 0`, a diferencia de `get_course_feed` (`:347`), `get_personal_feed` (`:430`) y `tag_service.php:84`.
- `classes/external/get_listings.php:186-218` arma sus condiciones sin `l.hidden = 0`, a diferencia de `listing_service.php:53-56` y `:108-117`.

Si se corrigen, hay que revisar de nuevo P1 (el muro general pasaría a filtrar `hidden` y `courseid_timecreated` podría retirarse).

## 7. Cómo validar cada propuesta

1. Cargar datos de prueba con un volumen representativo del uso esperado (por ejemplo con los generadores de PHPUnit de Moodle o un script de carga).
2. Ejecutar `EXPLAIN` (MySQL/MariaDB) o `EXPLAIN ANALYZE` (PostgreSQL) **antes y después** del cambio. Con el prefijo por defecto `mdl_`:

    ```sql
    -- P1: muro de un curso.
    EXPLAIN SELECT * FROM mdl_local_chuspasocial_post
             WHERE courseid = 2 AND hidden = 0
             ORDER BY timecreated DESC, id DESC
             LIMIT 10;

    -- P2: lista de moderación.
    EXPLAIN SELECT * FROM mdl_local_chuspasocial_report
             WHERE status = 'open'
             ORDER BY timecreated ASC;

    -- P3: control de duplicados de reportes.
    EXPLAIN SELECT id FROM mdl_local_chuspasocial_report
             WHERE reporterid = 2 AND itemtype = 'post' AND itemid = 10;
    ```

3. Comprobar que el plan usa el índice nuevo (`key` en MySQL, `Index Scan` en PostgreSQL) y que desaparece el paso de ordenamiento (`Using filesort` en MySQL, `Sort` en PostgreSQL).
4. Registrar los resultados medidos en la descripción del PR que implemente el cambio.

## 8. Verificación de los criterios de la issue

- [x] Se analiza cada tabla de `src/db/install.xml` (las 7, en la sección 4).
- [x] Se cruzan las consultas reales de `src/classes/local/` con los índices existentes (tablas de la sección 4, con archivo y línea).
- [x] Se proponen bloques XMLDB y pasos de `upgrade.php` para los índices faltantes (sección 5).
- [x] No se modifica ningún archivo fuera del listado: solo se agrega `docs/auditoria-indices-xmldb.md`.
