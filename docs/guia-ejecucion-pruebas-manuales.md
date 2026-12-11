# Guía de ejecución de pruebas manuales

Esta guía explica cómo ejecutar los planes de prueba manuales de ChuspaSocial,
registrar los resultados, guardar las evidencias y reportar los fallos.
Los planes dicen **qué** probar; esta guía explica **cómo** hacerlo.

Se aplica a los planes de estas carpetas:

| Carpeta | Plan |
| --- | --- |
| `tests/casos/regresion/` | [Suite de smoke test](../tests/casos/regresion/smoke-suite.md) |
| `tests/casos/no-funcionales/rendimiento/` | [Paginación del muro y del marketplace](../tests/casos/no-funcionales/rendimiento/paginacion-feed-y-marketplace.md) |
| `tests/casos/no-funcionales/seguridad/` | [XSS, CSRF y control de acceso](../tests/casos/no-funcionales/seguridad/xss-csrf-y-control-acceso.md) |

Si un plan da una instrucción distinta a esta guía, manda el plan.

## 1. Preparación del entorno

### Moodle y el plugin

1. Instala Moodle 4.5 LTS en local con PHP 8.1, 8.2 o 8.3 y MariaDB o PostgreSQL.
   Sigue una de las opciones de [Entorno de desarrollo](entorno-desarrollo.md):
   Laragon, XAMPP o moodle-docker.
2. Enlaza la carpeta `src/` del repositorio en `moodle/local/chuspasocial`.
   No copies los archivos: con el enlace, Moodle usa exactamente el código del commit que vas a probar.
3. Comprueba que existe `moodle/local/chuspasocial/version.php`.
4. Entra en `http://localhost/moodle/admin/index.php` con la cuenta de administrador
   y completa la instalación o actualización del plugin.
5. Activa la depuración en **Administración del sitio > Desarrollo > Depuración**
   con el nivel **DESARROLLADOR**, para que los errores de PHP aparezcan en pantalla.
6. Si el plan lo pide, agrega `$CFG->cachejs = false;` en `config.php`
   para que Moodle cargue los módulos JavaScript sin compilar.
7. Abre las herramientas de desarrollo del navegador (F12) con las pestañas **Consola** y **Red**.

Antes de empezar, cambia a la rama o commit que vas a probar y no la cambies durante la ejecución:

```bash
git fetch upstream
git checkout upstream/dev
git rev-parse HEAD
```

Anota el SHA que imprime el último comando: lo necesitarás en el informe (sección 5).

### Cuentas de prueba

Cada plan define sus propias cuentas y cursos, con un prefijo propio
(por ejemplo `smoke_`, `perf_` o `sec_`). En general se necesitan estas:

| Cuenta | Rol | Curso | Para qué sirve |
| --- | --- | --- | --- |
| `admin` | Administrador del sitio | — | Instalar el plugin, configurar y moderar |
| Docente | Profesor con permiso de edición | Curso A | Acciones del docente en su curso |
| Estudiante 1 | Estudiante | Curso A | Usuario principal de los casos |
| Estudiante 2 | Estudiante | Curso B | Comprobar que no ve el contenido del curso A |
| Invitado | Invitado de Moodle | Ninguno | Comprobar el acceso sin matrícula |

1. Crea los dos cursos en **Administración del sitio > Cursos > Gestionar cursos y categorías**.
2. Crea las cuentas en **Administración del sitio > Usuarios > Agregar usuario**,
   con los nombres que indique el plan.
3. Matricula a cada cuenta en su curso desde **Participantes > Matricular usuarios**.
4. Si el plan trae un script de carga de datos, guárdalo fuera del repositorio,
   en la raíz de Moodle, y ejecútalo **una sola vez**.

Usa siempre datos ficticios. No uses cuentas ni correos de personas reales.

## 2. Ejecutar un caso y registrar el resultado

### Ejecución

Para cada caso del plan:

1. Lee el caso completo: tipo, escenario, datos de entrada, pasos y resultado esperado.
2. Inicia sesión con la cuenta que indica el caso y limpia la consola del navegador.
3. Sigue los pasos en el orden indicado, con los datos exactos del plan.
4. Compara lo que ves con el **Resultado esperado**.
5. Guarda la evidencia en el momento (sección 3). No la generes después.
6. Anota el resultado en la tabla del informe antes de pasar al siguiente caso.

Si el resultado no coincide, repite el caso una vez más desde el principio
para descartar un error al ejecutarlo.

### Estados

| Estado | Cuándo usarlo |
| --- | --- |
| Pasa | El resultado real coincide con el resultado esperado. |
| Falla | El resultado real no coincide, y se repitió al ejecutar el caso otra vez. |
| Bloqueado | No se pudo ejecutar el caso: falta un dato previo, falló un caso del que depende o el entorno no lo permite. Explica la causa en **Resultado real**. |

### Plantilla de resultados

Cada plan trae al final su tabla de registro con esta forma:

```markdown
| ID | Resultado real | Estado (Pasa/Falla/Bloqueado) | Evidencia | Bug (#) |
| --- | --- | --- | --- | --- |
```

Copia la tabla del plan en un informe nuevo, en `tests/reportes/`,
con el nombre `ejecucion-<nombre-del-plan>.md`
(por ejemplo `ejecucion-smoke-suite.md`).
Para la cabecera del informe usa la [plantilla de informe](../tests/reportes/plantilla-reporte.md).
Completa una fila por cada ID del plan:

- **Resultado real:** lo que pasó, con los mensajes y valores exactos que aparecieron en pantalla.
  No escribas solo «funciona» o «igual al esperado».
- **Estado:** `Pasa`, `Falla` o `Bloqueado`.
- **Evidencia:** nombre del archivo guardado en la carpeta de evidencias.
- **Bug (#):** número del issue de bug si el caso falló; vacío en los demás casos.

Ejemplo completo de una fila:

```markdown
| ID | Resultado real | Estado (Pasa/Falla/Bloqueado) | Evidencia | Bug (#) |
| --- | --- | --- | --- | --- |
| SOC-SEC-01 | La publicación `SEC01 <script>alert(1)</script>` muestra el texto sin ejecutar el script; no aparece ninguna alerta y la consola no muestra errores | Pasa | `SOC-SEC-01.png` | |
```

Y una fila de un caso fallido, con su bug enlazado (`#1234` es un número de ejemplo):

```markdown
| SOC-PERF-01 | `index.php` muestra una excepción de PHP en lugar de las publicaciones: `<mensaje exacto de la excepción>` | Falla | `SOC-PERF-01.png`, `SOC-PERF-01.txt` | #1234 |
```

## 3. Evidencias

### Qué evidencia es válida

| Tipo | Cuándo usarla | Formato |
| --- | --- | --- |
| Captura de pantalla | Resultado visible en el navegador: mensajes, listas, formularios | `.png` |
| Salida de consola | Comandos de terminal y scripts de PHP | `.txt` con el comando y su salida completa |
| Respuesta HTTP | Peticiones a servicios AJAX o accesos directos por URL | `.txt` con método, URL, código de estado y cuerpo de la respuesta, copiados de la pestaña **Red** |

Una evidencia es válida si:

- Corresponde al caso y al commit que se están probando.
- Se generó durante la ejecución, sin editar el resultado.
- Muestra lo necesario para comprobar el resultado: la URL, el usuario con sesión iniciada y el mensaje o valor obtenido.

No son válidas las imágenes recortadas hasta perder el contexto, las capturas de otra versión
ni los diagramas o textos redactados a mano en lugar de la salida real.

Antes de guardar una evidencia, oculta o borra los datos sensibles:
contraseñas, la cookie `MoodleSession`, el valor de `sesskey` y los tokens de servicios web.

### Nombres y ubicación

Guarda las evidencias en `tests/manuales/evidencias/`, en una carpeta con el nombre del plan:

```text
tests/manuales/evidencias/
└── smoke-suite/
    ├── 00-entorno.txt
    ├── SOC-SMK-01.png
    ├── SOC-SMK-02.png
    ├── SOC-SMK-05-a.png
    └── SOC-SMK-05-b.png
```

- Nombra cada archivo con el ID del caso: `SOC-SMK-01.png`.
- Si un caso necesita varias evidencias, agrega una letra: `SOC-SMK-05-a.png`, `SOC-SMK-05-b.png`.
- Usa el mismo nombre en la columna **Evidencia** del informe.
- Guarda los datos del entorno en `00-entorno.txt` (sección 5).

## 4. Reportar un fallo

Cuando un caso queda en **Falla**:

1. Busca en los issues abiertos si el fallo ya está reportado.
   Si existe, anota ese número en la columna **Bug (#)** y no abras otro.
2. Si no existe, abre un issue nuevo con la plantilla **Reporte de error**.
   Abre un issue por cada fallo distinto, aunque aparezca en varios casos.
3. Anota el número del issue en la columna **Bug (#)** del informe, con el formato `#1234`.
4. Al mencionar el bug en el informe o en el Pull Request, no uses palabras de cierre
   como `Closes` o `Fixes`: el informe no corrige el fallo.

El issue de bug debe llevar:

- El ID del caso y el plan donde falló.
- Los pasos exactos para reproducirlo, con los datos de entrada.
- El resultado esperado según el plan y el resultado real obtenido.
- El entorno y el commit SHA probado.
- La evidencia: la captura o la salida guardada.

Plantilla lista para copiar. Reemplaza el ejemplo y los textos entre `< >` por los datos reales:

```markdown
## Descripción del error
En el caso SOC-PERF-01 del plan `tests/casos/no-funcionales/rendimiento/paginacion-feed-y-marketplace.md`, el muro general muestra una excepción de PHP en lugar de las publicaciones.

## Pasos para reproducirlo
1. Cargar los datos con el script `seed_perf.php` del plan.
2. Iniciar sesión como `perf_est1`.
3. Abrir `http://localhost/moodle/local/chuspasocial/index.php`.

## Comportamiento esperado
La página muestra 20 publicaciones, de PERF-POST-46 a PERF-POST-27, sin errores.

## Comportamiento actual
La página muestra la excepción `<mensaje exacto de la excepción>` y ninguna publicación.

## Entorno
- OS: <sistema operativo y versión>
- Versión del proyecto: `dev`, commit `<SHA probado>`
- Moodle <versión>, PHP <versión>, <base de datos y versión>, <navegador y versión>

## Módulo
Muro general

## Archivo a modificar
`src/index.php`

## Evidencia
`tests/manuales/evidencias/paginacion-feed-y-marketplace/SOC-PERF-01.png` y `SOC-PERF-01.txt`
```

Completa **Archivo a modificar** solo si sabes qué archivo provoca el fallo.
Si no lo sabes, deja la sección vacía.

## 5. Registrar el entorno y el commit probado

Registra el entorno al empezar la ejecución, en el informe y en `00-entorno.txt`.

| Dato | Cómo obtenerlo |
| --- | --- |
| Sistema operativo | Windows: `winver` o `systeminfo`. Linux: `cat /etc/os-release`. macOS: `sw_vers` |
| Commit SHA probado | `git rev-parse HEAD` en la carpeta del repositorio |
| Versión de PHP | `php -v` |
| Versión de Moodle | **Administración del sitio > Notificaciones**, al pie de la página |
| Versión del plugin | `$plugin->version` y `$plugin->release` en `src/version.php` |
| Base de datos | MariaDB: `mariadb --version`. PostgreSQL: `psql --version` |
| Navegador | Menú **Ayuda > Información** del navegador |

Estructura de `00-entorno.txt`: pega la salida completa de cada comando debajo de él
y completa a mano los datos que se leen en pantalla.

```text
$ git rev-parse HEAD
<salida del comando>
$ php -v
<salida del comando>
$ mariadb --version
<salida del comando>
Sistema operativo: <nombre y versión>
Moodle: <versión y build>
Plugin: local_chuspasocial <version> (<release>)
Navegador: <nombre y versión>
```

Si actualizas el repositorio o cambias de commit durante la ejecución,
vuelve a ejecutar los casos afectados y registra el nuevo SHA.
