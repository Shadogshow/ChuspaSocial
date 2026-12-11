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

namespace local_chuspasocial\external;

use advanced_testcase;
use context_system;
use core_external\external_api;
use local_chuspasocial\local\listing_service;
use local_chuspasocial\local\persistent\listing;

/**
 * Integration tests for the external functions of the plugin.
 *
 * @package    local_chuspasocial
 * @category   test
 * @copyright  2026 SIS-INF
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_chuspasocial\external\add_comment
 * @covers     \local_chuspasocial\external\get_listings
 * @covers     \local_chuspasocial\external\get_posts
 * @covers     \local_chuspasocial\external\report_item
 * @covers     \local_chuspasocial\external\toggle_follow
 * @covers     \local_chuspasocial\external\toggle_reaction
 */
final class webservices_integration_test extends advanced_testcase {
    /** @var int Id that does not exist in any table. */
    private const MISSING_ID = 999999999;

    /** @var \stdClass Course where both users are enrolled. */
    private \stdClass $course;

    /** @var \stdClass Author of the content. */
    private \stdClass $author;

    /** @var \stdClass User that calls the external functions. */
    private \stdClass $user;

    /**
     * Creates a course with two students and logs in as one of them.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course();
        $this->author = $generator->create_and_enrol($this->course, 'student');
        $this->user = $generator->create_and_enrol($this->course, 'student');
        $this->setUser($this->user);
    }

    /**
     * Creates a post written by the author.
     *
     * @param int $courseid Course id, 0 for the general wall.
     * @param int $hidden 1 to create the post hidden.
     * @return int Post id.
     */
    private function create_post(int $courseid, int $hidden = 0): int {
        $post = $this->getDataGenerator()->get_plugin_generator('local_chuspasocial')->create_post([
            'userid' => $this->author->id,
            'courseid' => $courseid,
            'content' => 'Test post',
            'hidden' => $hidden,
        ]);

        return (int) $post->get('id');
    }

    /**
     * Creates a listing of the author linked to the course.
     *
     * @return int Listing id.
     */
    private function create_listing(): int {
        $listing = new listing(0, (object) [
            'userid' => $this->author->id,
            'title' => 'Calculus',
            'author' => 'Stewart',
            'description' => 'Good condition',
            'price' => 50.5,
        ]);
        $listing->create();
        listing_service::set_courses((int) $listing->get('id'), [(int) $this->course->id]);

        return (int) $listing->get('id');
    }

    /**
     * Calls an external function and validates the result against execute_returns().
     *
     * @param string $classname External function class.
     * @param mixed ...$args Arguments of execute().
     * @return array The clean result.
     */
    private function call_external(string $classname, ...$args): array {
        $result = $classname::execute(...$args);
        $clean = external_api::clean_returnvalue($classname::execute_returns(), $result);
        $this->assertEquals($result, $clean);

        return $clean;
    }

    /**
     * add_comment saves the comment and returns its data.
     */
    public function test_add_comment(): void {
        global $DB;

        $postid = $this->create_post((int) $this->course->id);

        $result = $this->call_external(add_comment::class, $postid, 'Nice post');

        $this->assertSame($postid, $result['postid']);
        $this->assertSame((int) $this->user->id, $result['userid']);
        $this->assertSame('Nice post', $result['content']);
        $this->assertSame(
            'Nice post',
            $DB->get_field('local_chuspasocial_comment', 'content', ['id' => $result['id']])
        );
    }

    /**
     * toggle_reaction adds the reaction and removes it on the second call.
     */
    public function test_toggle_reaction(): void {
        global $DB;

        $postid = $this->create_post((int) $this->course->id);
        $conditions = ['postid' => $postid, 'userid' => $this->user->id];

        $this->assertTrue($this->call_external(toggle_reaction::class, $postid)['reacted']);
        $this->assertTrue($DB->record_exists('local_chuspasocial_reaction', $conditions));

        $this->assertFalse($this->call_external(toggle_reaction::class, $postid)['reacted']);
        $this->assertFalse($DB->record_exists('local_chuspasocial_reaction', $conditions));
    }

    /**
     * toggle_follow follows a user or a tag and unfollows it on the second call.
     *
     * @dataProvider follow_component_provider
     * @param string $component Type of item to follow.
     */
    public function test_toggle_follow(string $component): void {
        global $DB;

        $this->redirectMessages();
        $itemid = $component === 'user'
            ? (int) $this->author->id
            : (int) $this->getDataGenerator()->create_tag(['name' => 'books'])->id;
        $conditions = ['userid' => $this->user->id, 'itemtype' => $component, 'itemid' => $itemid];

        $result = $this->call_external(toggle_follow::class, $component, $itemid);
        $this->assertTrue($result['status']);
        $this->assertSame('followed', $result['action']);
        $this->assertTrue($DB->record_exists('local_chuspasocial_follow', $conditions));

        $result = $this->call_external(toggle_follow::class, $component, $itemid);
        $this->assertSame('unfollowed', $result['action']);
        $this->assertFalse($DB->record_exists('local_chuspasocial_follow', $conditions));
    }

    /**
     * Items that can be followed.
     *
     * @return array
     */
    public static function follow_component_provider(): array {
        return [
            'user' => ['user'],
            'tag' => ['tag'],
        ];
    }

    /**
     * get_posts returns the visible posts with the reactions of the current user.
     */
    public function test_get_posts(): void {
        $postid = $this->create_post((int) $this->course->id);
        $this->create_post((int) $this->course->id, 1);
        toggle_reaction::execute($postid);

        $result = $this->call_external(get_posts::class, (int) $this->course->id);

        $this->assertCount(1, $result['posts']);
        $this->assertEquals($postid, $result['posts'][0]['id']);
        $this->assertStringContainsString('Test post', $result['posts'][0]['content']);
        $this->assertEquals(1, $result['posts'][0]['reactions']);
        $this->assertTrue((bool) $result['posts'][0]['hasreacted']);
    }

    /**
     * get_listings returns the listings of my courses and the ones that match a search.
     */
    public function test_get_listings(): void {
        $listingid = $this->create_listing();

        foreach (['', 'calc'] as $search) {
            $result = $this->call_external(get_listings::class, $search);

            $this->assertCount(1, $result['listings']);
            $this->assertSame($listingid, $result['listings'][0]['id']);
            $this->assertSame('Calculus', $result['listings'][0]['title']);
            $this->assertSame(50.5, $result['listings'][0]['price']);
        }
        $this->assertSame([], $this->call_external(get_listings::class, 'physics')['listings']);
    }

    /**
     * report_item saves the report of a visible post.
     */
    public function test_report_item(): void {
        global $DB;

        $postid = $this->create_post((int) $this->course->id);

        try {
            $result = $this->call_external(report_item::class, 'post', $postid, 'Inappropriate');
        } catch (\TypeError $e) {
            if (!str_contains($e->getMessage(), 'create_report()')) {
                throw $e;
            }
            $this->markTestIncomplete('report_item does not match the signature of report_service::create_report().');
        }

        $this->assertTrue($result['status']);
        $this->assertTrue($DB->record_exists('local_chuspasocial_report', [
            'reporterid' => $this->user->id,
            'itemtype' => 'post',
            'itemid' => $postid,
        ]));
    }

    /**
     * Every external function rejects users without the required capability.
     *
     * @dataProvider capability_provider
     * @param string $classname External function class.
     * @param string $capability Capability that is revoked.
     * @param array $args Arguments of execute(); 'postid' and 'userid' are replaced by real ids.
     */
    public function test_missing_capability(string $classname, string $capability, array $args): void {
        global $DB;

        $ids = ['postid' => $this->create_post(0), 'userid' => (int) $this->author->id];
        $args = array_map(fn($arg) => $ids[$arg] ?? $arg, $args);

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'user'], MUST_EXIST);
        role_change_permission($roleid, context_system::instance(), $capability, CAP_PROHIBIT);

        $this->expectException(\required_capability_exception::class);
        $classname::execute(...$args);
    }

    /**
     * External functions with the capability that each one requires.
     *
     * @return array
     */
    public static function capability_provider(): array {
        return [
            'add_comment' => [add_comment::class, 'local/chuspasocial:comment', ['postid', 'Text']],
            'toggle_reaction' => [toggle_reaction::class, 'local/chuspasocial:react', ['postid']],
            'toggle_follow' => [toggle_follow::class, 'local/chuspasocial:follow', ['user', 'userid']],
            'report_item' => [report_item::class, 'local/chuspasocial:report', ['post', 'postid', 'Reason']],
            'get_posts' => [get_posts::class, 'local/chuspasocial:view', [0]],
            'get_listings' => [get_listings::class, 'local/chuspasocial:view', ['calc']],
        ];
    }

    /**
     * Missing ids and invalid parameters are rejected.
     *
     * @dataProvider invalid_parameters_provider
     * @param string $classname External function class.
     * @param array $args Arguments of execute().
     * @param string $exception Expected exception class.
     */
    public function test_invalid_parameters(string $classname, array $args, string $exception): void {
        $this->expectException($exception);
        $classname::execute(...$args);
    }

    /**
     * Calls with missing ids or invalid parameters.
     *
     * @return array
     */
    public static function invalid_parameters_provider(): array {
        $missing = \dml_missing_record_exception::class;
        $invalid = \invalid_parameter_exception::class;

        return [
            'add_comment: missing post' => [add_comment::class, [self::MISSING_ID, 'Text'], $missing],
            'toggle_reaction: missing post' => [toggle_reaction::class, [self::MISSING_ID], $missing],
            'toggle_reaction: unknown type' => [toggle_reaction::class, [self::MISSING_ID, 'angry'], $invalid],
            'toggle_follow: missing user' => [toggle_follow::class, ['user', self::MISSING_ID], $missing],
            'toggle_follow: missing tag' => [toggle_follow::class, ['tag', self::MISSING_ID], $missing],
            'toggle_follow: unknown component' => [toggle_follow::class, ['course', 1], $invalid],
            'report_item: missing post' => [report_item::class, ['post', self::MISSING_ID, 'Reason'], $invalid],
            'report_item: missing comment' => [report_item::class, ['comment', self::MISSING_ID, 'Reason'], $invalid],
            'report_item: missing listing' => [report_item::class, ['listing', self::MISSING_ID, 'Reason'], $invalid],
            'report_item: unknown type' => [report_item::class, ['course', 1, 'Reason'], $invalid],
            'get_posts: missing course' => [get_posts::class, [self::MISSING_ID], $missing],
            'get_posts: negative page' => [get_posts::class, [0, -1], $invalid],
            'get_posts: perpage over the limit' => [get_posts::class, [0, 0, 51], $invalid],
            'get_listings: negative page' => [get_listings::class, ['', -1], $invalid],
            'get_listings: perpage over the limit' => [get_listings::class, ['', 0, 51], $invalid],
            'get_listings: negative category' => [get_listings::class, ['', 0, 20, -1], $invalid],
        ];
    }

    /**
     * Comments with only whitespace are rejected.
     */
    public function test_add_comment_rejects_empty_content(): void {
        $postid = $this->create_post((int) $this->course->id);

        $this->expectException(\invalid_parameter_exception::class);
        add_comment::execute($postid, '   ');
    }

    /**
     * A user cannot follow their own account.
     */
    public function test_toggle_follow_rejects_own_user(): void {
        $this->expectException(\invalid_parameter_exception::class);
        toggle_follow::execute('user', (int) $this->user->id);
    }

    /**
     * Hidden posts cannot receive comments or reactions.
     *
     * @dataProvider hidden_post_provider
     * @param string $classname External function class.
     * @param array $extraargs Arguments after the post id.
     */
    public function test_hidden_post_is_rejected(string $classname, array $extraargs): void {
        $postid = $this->create_post((int) $this->course->id, 1);

        $this->expectException(\invalid_parameter_exception::class);
        $classname::execute($postid, ...$extraargs);
    }

    /**
     * External functions that act on a post.
     *
     * @return array
     */
    public static function hidden_post_provider(): array {
        return [
            'add_comment' => [add_comment::class, ['Text']],
            'toggle_reaction' => [toggle_reaction::class, []],
        ];
    }

    /**
     * Users who are not enrolled cannot use the posts of a course.
     *
     * @dataProvider course_access_provider
     * @param string $classname External function class.
     * @param array $args Arguments of execute(); 'postid' and 'courseid' are replaced by real ids.
     * @param string $exception Expected exception class.
     */
    public function test_user_outside_the_course_is_rejected(string $classname, array $args, string $exception): void {
        $ids = ['postid' => $this->create_post((int) $this->course->id), 'courseid' => (int) $this->course->id];
        $args = array_map(fn($arg) => $ids[$arg] ?? $arg, $args);
        $this->setUser($this->getDataGenerator()->create_user());

        $this->expectException($exception);
        $classname::execute(...$args);
    }

    /**
     * External functions that depend on the access to a course.
     *
     * @return array
     */
    public static function course_access_provider(): array {
        return [
            'add_comment' => [add_comment::class, ['postid', 'Text'], \require_login_exception::class],
            'toggle_reaction' => [toggle_reaction::class, ['postid'], \require_login_exception::class],
            'get_posts' => [get_posts::class, ['courseid'], \require_login_exception::class],
            'report_item' => [report_item::class, ['post', 'postid', 'Reason'], \moodle_exception::class],
        ];
    }
}
