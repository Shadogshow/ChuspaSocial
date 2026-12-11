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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../lib.php');

/**
 * Tests for local ChuspaSocial library callbacks.
 *
 * @package    local_chuspasocial
 * @category   test
 * @copyright  2026 SIS-INF
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_chuspasocial_lib_test extends \advanced_testcase {
    /**
     * Verifica que pluginfile rechace areas no permitidas.
     */
    public function test_pluginfile_rechaza_area_no_permitida() {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $context = \context_course::instance($course->id);

        $this->setUser($user);

        $resultado = local_chuspasocial_pluginfile(
            $course,
            null,
            $context,
            'post',
            ['1', 'imagen_privada.png'],
            false,
            []
        );

        $this->assertFalse(
            $resultado,
            'El plugin debe rechazar areas de archivos no permitidas.'
        );
    }

    /**
     * Verifica que el menu Wall aparezca con el permiso adecuado.
     */
    public function test_navigation_agrega_wall_con_permiso() {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $context = \context_course::instance($course->id);

        $roleid = $this->getDataGenerator()->create_role();
        role_assign($roleid, $user->id, $context->id);

        assign_capability(
            'local/chuspasocial:view',
            CAP_ALLOW,
            $roleid,
            $context->id
        );

        $this->setUser($user);

        $navigation = \navigation_node::create(
            'Curso',
            null,
            \navigation_node::TYPE_COURSE
        );

        local_chuspasocial_extend_navigation_course(
            $navigation,
            $course,
            $context
        );

        $node = $navigation->find(
            'local_chuspasocial_wall',
            \navigation_node::TYPE_SETTING
        );

        $this->assertInstanceOf(
            \navigation_node::class,
            $node,
            'El menu Wall debe aparecer si el usuario tiene permiso.'
        );

        $this->assertEquals(
            get_string('wall', 'local_chuspasocial'),
            $node->text
        );
    }

    /**
     * Verifica que el menu Wall no aparezca sin permiso.
     */
    public function test_navigation_no_agrega_wall_sin_permiso() {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $context = \context_course::instance($course->id);

        $roleid = $this->getDataGenerator()->create_role();
        role_assign($roleid, $user->id, $context->id);

        assign_capability(
            'local/chuspasocial:view',
            CAP_PROHIBIT,
            $roleid,
            $context->id
        );

        $this->setUser($user);

        $navigation = \navigation_node::create(
            'Curso',
            null,
            \navigation_node::TYPE_COURSE
        );

        local_chuspasocial_extend_navigation_course(
            $navigation,
            $course,
            $context
        );

        $node = $navigation->find(
            'local_chuspasocial_wall',
            \navigation_node::TYPE_SETTING
        );

        $this->assertFalse(
            $node,
            'El menu Wall no debe aparecer sin el permiso view.'
        );
    }

    /**
     * Verifica que Wall dirija al curso correspondiente.
     */
    public function test_navigation_wall_url_correcta() {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);

        $navigation = \navigation_node::create(
            'Curso',
            null,
            \navigation_node::TYPE_COURSE
        );

        local_chuspasocial_extend_navigation_course(
            $navigation,
            $course,
            $context
        );

        $node = $navigation->find(
            'local_chuspasocial_wall',
            \navigation_node::TYPE_SETTING
        );

        $this->assertInstanceOf(
            \navigation_node::class,
            $node
        );

        $expectedurl = new \moodle_url(
            '/local/chuspasocial/course.php',
            ['id' => $course->id]
        );

        $this->assertEquals(
            $expectedurl->out(false),
            $node->action->out(false),
            'El enlace Wall debe dirigir al curso correcto.'
        );
    }
}
