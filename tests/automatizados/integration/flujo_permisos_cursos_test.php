<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_chuspasocial;

use advanced_testcase;
use context_course;
use context_system;
use local_chuspasocial\local\listing_service;
use local_chuspasocial\local\persistent\listing;
use local_chuspasocial\local\persistent\post;
use local_chuspasocial\local\post_service;
use local_chuspasocial\local\report_service;

/**
 * Pruebas de integracion de permisos y aislamiento entre cursos.
 *
 * @package    local_chuspasocial
 * @category   test
 * @copyright  2026 SIS-INF
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_chuspasocial\local\post_service
 * @covers     \local_chuspasocial\local\listing_service
 * @covers     \local_chuspasocial\local\report_service::resolve_and_hide
 */
final class flujo_permisos_cursos_test extends advanced_testcase {
    /** @var \stdClass Curso A. */
    private \stdClass $cursoa;

    /** @var \stdClass Curso B. */
    private \stdClass $cursob;

    /** @var \stdClass Estudiante matriculado solo en el curso A. */
    private \stdClass $estudiantea;

    /** @var \stdClass Estudiante matriculado solo en el curso B. */
    private \stdClass $estudianteb;

    /**
     * Crea dos cursos con un estudiante distinto en cada uno.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->cursoa = $generator->create_course();
        $this->cursob = $generator->create_course();
        $this->estudiantea = $generator->create_and_enrol($this->cursoa, 'student');
        $this->estudianteb = $generator->create_and_enrol($this->cursob, 'student');
    }

    /**
     * Crea una publicacion directamente, sin pasar por los permisos del servicio.
     *
     * @param \stdClass $autor Autor de la publicacion.
     * @param int $courseid Id del curso, o 0 para el muro general.
     * @param int $hidden 1 para crearla oculta.
     * @return post
     */
    private function crear_publicacion(\stdClass $autor, int $courseid, int $hidden = 0): post {
        return $this->getDataGenerator()->get_plugin_generator('local_chuspasocial')->create_post([
            'userid' => $autor->id,
            'courseid' => $courseid,
            'hidden' => $hidden,
        ]);
    }

    /**
     * Crea un anuncio vinculado a un curso.
     *
     * @param \stdClass $vendedor Autor del anuncio.
     * @param \stdClass $curso Curso vinculado.
     * @return listing
     */
    private function crear_anuncio(\stdClass $vendedor, \stdClass $curso): listing {
        $listing = new listing(0, (object) [
            'userid' => $vendedor->id,
            'title' => 'Libro de prueba',
            'author' => 'Autor de prueba',
        ]);
        $listing->create();
        listing_service::set_courses((int) $listing->get('id'), [(int) $curso->id]);

        return $listing;
    }

    /**
     * Crea un reporte abierto sobre una publicacion.
     *
     * @param post $post Publicacion reportada.
     * @return int Id del reporte.
     */
    private function crear_reporte(post $post): int {
        global $DB;

        return $DB->insert_record('local_chuspasocial_report', (object) [
            'itemtype' => 'post',
            'itemid' => $post->get('id'),
            'reporterid' => $this->estudianteb->id,
            'reason' => 'Contenido inapropiado',
            'status' => 'open',
            'timecreated' => time(),
        ]);
    }

    /**
     * Asigna un rol con permiso de moderacion en el contexto indicado.
     *
     * @param \stdClass $usuario Usuario que recibe el rol.
     * @param \context $context Contexto de la asignacion.
     * @return int Id del rol creado.
     */
    private function asignar_moderacion(\stdClass $usuario, \context $context): int {
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('local/chuspasocial:moderate', CAP_ALLOW, $roleid, $context->id);
        role_assign($roleid, $usuario->id, $context->id);

        return $roleid;
    }

    /**
     * Comprueba que una accion se rechaza con el codigo de error esperado.
     *
     * @param string $errorcode Codigo de error esperado.
     * @param callable $accion Accion que debe fallar.
     */
    private function assert_rechazado(string $errorcode, callable $accion): void {
        try {
            $accion();
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
            return;
        }
        $this->fail('La accion debia rechazarse con el error ' . $errorcode);
    }

    /**
     * Cada estudiante ve las publicaciones de su curso y no las del otro.
     */
    public function test_estudiante_no_lee_el_muro_de_otro_curso(): void {
        $posta = $this->crear_publicacion($this->estudiantea, (int) $this->cursoa->id);
        $postb = $this->crear_publicacion($this->estudianteb, (int) $this->cursob->id);

        $this->assertTrue(post_service::can_view($posta, (int) $this->estudiantea->id));
        $this->assertFalse(post_service::can_view($postb, (int) $this->estudiantea->id));
        $this->assertTrue(post_service::can_view($postb, (int) $this->estudianteb->id));
        $this->assertFalse(post_service::can_view($posta, (int) $this->estudianteb->id));
    }

    /**
     * El muro general y el personal no filtran publicaciones de cursos ajenos.
     */
    public function test_los_muros_no_mezclan_publicaciones_de_otro_curso(): void {
        $general = $this->crear_publicacion($this->estudianteb, 0);
        $posta = $this->crear_publicacion($this->estudianteb, (int) $this->cursoa->id);
        $this->crear_publicacion($this->estudianteb, (int) $this->cursob->id);

        // Seguir al autor no da acceso a lo que publica en otro curso.
        $this->getDataGenerator()->get_plugin_generator('local_chuspasocial')->create_follow([
            'userid' => $this->estudiantea->id,
            'itemtype' => 'user',
            'itemid' => $this->estudianteb->id,
        ]);
        $this->setUser($this->estudiantea);

        $esperados = [$general->get('id'), $posta->get('id')];
        $this->assertEqualsCanonicalizing(
            $esperados,
            array_column(post_service::get_general_feed(0, 20), 'id')
        );
        $this->assertEqualsCanonicalizing(
            $esperados,
            array_column(post_service::get_personal_feed(0, 20), 'id')
        );
    }

    /**
     * Un estudiante publica en su curso, pero no en el muro de otro.
     */
    public function test_estudiante_no_publica_en_otro_curso(): void {
        $this->setUser($this->estudiantea);

        $post = post_service::create_post((int) $this->cursoa->id, 'Hola curso A', FORMAT_PLAIN);
        $this->assertEquals($this->cursoa->id, $post->get('courseid'));

        $this->assert_rechazado('notenrolled', function (): void {
            post_service::create_post((int) $this->cursob->id, 'Hola curso B', FORMAT_PLAIN);
        });
        $this->assertSame(0, post::count_records(['courseid' => $this->cursob->id]));
    }

    /**
     * Revocar el permiso de publicar en un curso no afecta al otro curso.
     */
    public function test_revocar_post_en_un_curso_no_afecta_al_otro(): void {
        global $DB;

        $this->getDataGenerator()->enrol_user($this->estudiantea->id, $this->cursob->id, 'student');
        $this->setUser($this->estudiantea);
        post_service::create_post((int) $this->cursoa->id, 'Antes de revocar', FORMAT_PLAIN);

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        role_change_permission(
            $roleid,
            context_course::instance($this->cursoa->id),
            'local/chuspasocial:post',
            CAP_PROHIBIT
        );

        $this->assert_rechazado('nopermissions', function (): void {
            post_service::create_post((int) $this->cursoa->id, 'Despues de revocar', FORMAT_PLAIN);
        });
        post_service::create_post((int) $this->cursob->id, 'Curso B sigue activo', FORMAT_PLAIN);

        $this->assertSame(1, post::count_records(['courseid' => $this->cursoa->id]));
        $this->assertSame(1, post::count_records(['courseid' => $this->cursob->id]));
    }

    /**
     * Revocar el permiso de publicar en el sistema bloquea el muro general y los cursos.
     */
    public function test_revocar_post_en_el_sistema_bloquea_todos_los_muros(): void {
        global $DB;

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'user'], MUST_EXIST);
        role_change_permission($roleid, context_system::instance(), 'local/chuspasocial:post', CAP_PROHIBIT);
        $this->setUser($this->estudiantea);

        foreach ([0, (int) $this->cursoa->id] as $courseid) {
            $this->assert_rechazado('nopermissions', function () use ($courseid): void {
                post_service::create_post($courseid, 'Sin permiso', FORMAT_PLAIN);
            });
        }
        $this->assertSame(0, post::count_records());
    }

    /**
     * Cada estudiante recibe solo los anuncios vinculados a sus cursos.
     */
    public function test_anuncios_de_mis_cursos_estan_aislados(): void {
        $anuncioa = $this->crear_anuncio($this->estudiantea, $this->cursoa);
        $anunciob = $this->crear_anuncio($this->estudianteb, $this->cursob);

        $this->setUser($this->estudiantea);
        $this->assertEquals(
            [$anuncioa->get('id')],
            array_column(listing_service::get_for_my_courses(0, 20), 'id')
        );

        $this->setUser($this->estudianteb);
        $this->assertEquals(
            [$anunciob->get('id')],
            array_column(listing_service::get_for_my_courses(0, 20), 'id')
        );
    }

    /**
     * Un estudiante no puede editar, vender ni borrar el anuncio de otro curso.
     */
    public function test_estudiante_no_gestiona_anuncios_de_otro_curso(): void {
        $anuncio = $this->crear_anuncio($this->estudianteb, $this->cursob);
        $id = (int) $anuncio->get('id');
        $this->setUser($this->estudiantea);

        $this->assertFalse(listing_service::can_manage($anuncio, (int) $this->estudiantea->id));
        $this->assert_rechazado('nopermissions', function () use ($id): void {
            listing_service::update_listing($id, (object) ['title' => 'Titulo ajeno']);
        });
        $this->assert_rechazado('nopermissions', function () use ($id): void {
            listing_service::mark_sold($id);
        });
        $this->assert_rechazado('nopermissions', function () use ($id): void {
            listing_service::delete_listing($id);
        });

        $actual = new listing($id);
        $this->assertSame('Libro de prueba', $actual->get('title'));
        $this->assertSame(listing::STATUS_AVAILABLE, $actual->get('status'));
    }

    /**
     * Moderar en el contexto de un curso no da permisos en otro curso ni en el sistema.
     */
    public function test_moderar_en_un_curso_no_alcanza_a_otros_contextos(): void {
        $moderador = $this->getDataGenerator()->create_and_enrol($this->cursoa, 'student');
        $this->getDataGenerator()->enrol_user($moderador->id, $this->cursob->id, 'student');
        $this->asignar_moderacion($moderador, context_course::instance($this->cursoa->id));

        $ocultoa = $this->crear_publicacion($this->estudiantea, (int) $this->cursoa->id, 1);
        $ocultob = $this->crear_publicacion($this->estudianteb, (int) $this->cursob->id, 1);
        $visibleb = $this->crear_publicacion($this->estudianteb, (int) $this->cursob->id);
        $anunciob = $this->crear_anuncio($this->estudianteb, $this->cursob);
        $reportid = $this->crear_reporte($visibleb);

        $this->assertTrue(post_service::can_view($ocultoa, (int) $moderador->id));
        $this->assertFalse(post_service::can_view($ocultob, (int) $moderador->id));
        $this->assertFalse(listing_service::can_manage($anunciob, (int) $moderador->id));

        $this->setUser($moderador);
        $this->assert_rechazado('nopermissions', function () use ($visibleb): void {
            post_service::delete_post((int) $visibleb->get('id'));
        });
        $this->assert_rechazado('nopermissions', function () use ($reportid): void {
            report_service::resolve_and_hide($reportid);
        });
        $this->assertEquals(0, (new post($visibleb->get('id')))->get('hidden'));
    }

    /**
     * Al revocar el permiso de moderacion se pierden todas las acciones de moderador.
     */
    public function test_revocar_moderate_retira_las_acciones_de_moderacion(): void {
        global $DB;

        $moderador = $this->getDataGenerator()->create_user();
        $system = context_system::instance();
        $roleid = $this->asignar_moderacion($moderador, $system);

        $primero = $this->crear_publicacion($this->estudiantea, (int) $this->cursoa->id);
        $segundo = $this->crear_publicacion($this->estudianteb, (int) $this->cursob->id);
        $anuncio = $this->crear_anuncio($this->estudianteb, $this->cursob);
        $reporteprimero = $this->crear_reporte($primero);
        $reportesegundo = $this->crear_reporte($segundo);
        $this->setUser($moderador);

        // Con el permiso en el sistema puede moderar contenido de cualquier curso.
        $this->assertTrue(listing_service::can_manage($anuncio, (int) $moderador->id));
        report_service::resolve_and_hide($reporteprimero);
        $this->assertEquals(1, (new post($primero->get('id')))->get('hidden'));

        role_change_permission($roleid, $system, 'local/chuspasocial:moderate', CAP_PROHIBIT);

        $this->assertFalse(listing_service::can_manage($anuncio, (int) $moderador->id));
        $this->assert_rechazado('nopermissions', function () use ($reportesegundo): void {
            report_service::resolve_and_hide($reportesegundo);
        });
        $this->assert_rechazado('nopermissions', function () use ($segundo): void {
            post_service::delete_post((int) $segundo->get('id'));
        });
        $this->assert_rechazado('nopermissions', function () use ($anuncio): void {
            listing_service::delete_listing((int) $anuncio->get('id'));
        });

        $this->assertEquals(0, (new post($segundo->get('id')))->get('hidden'));
        $this->assertSame(
            'open',
            $DB->get_field('local_chuspasocial_report', 'status', ['id' => $reportesegundo])
        );
        $this->assertTrue(listing::record_exists($anuncio->get('id')));
    }
}
