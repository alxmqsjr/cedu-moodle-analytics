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

namespace local_ceduanalytics;

use local_ceduanalytics\local\filters;
use local_ceduanalytics\local\navigation;
use local_ceduanalytics\local\scope;
use local_ceduanalytics\local\snapshot;
use local_ceduanalytics\local\teaching;

/**
 * Tests of the teaching view: own courses, separate groups and the administrator switch.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques Almeida Junior
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_ceduanalytics\local\teaching
 */
final class teaching_test extends \advanced_testcase {
    /** @var \stdClass[] Courses: a (no groups), b (separate groups), c (not taught). */
    protected $courses = [];

    /** @var \stdClass[] Users by name. */
    protected $users = [];

    /**
     * Two courses taught by the teacher (one in separate groups, the teacher in group 1) and one course not taught.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->courses['a'] = $gen->create_course();
        $this->courses['b'] = $gen->create_course(['groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 1]);
        $this->courses['c'] = $gen->create_course();
        foreach (['teacher', 's1', 's2', 's3', 's4'] as $name) {
            $this->users[$name] = $gen->create_user(['username' => $name]);
        }
        $gen->enrol_user($this->users['teacher']->id, $this->courses['a']->id, 'teacher');
        $gen->enrol_user($this->users['teacher']->id, $this->courses['b']->id, 'teacher');
        $gen->enrol_user($this->users['s1']->id, $this->courses['a']->id, 'student');
        $gen->enrol_user($this->users['s2']->id, $this->courses['b']->id, 'student');
        $gen->enrol_user($this->users['s3']->id, $this->courses['b']->id, 'student');
        $gen->enrol_user($this->users['s4']->id, $this->courses['c']->id, 'student');
        $g1 = $gen->create_group(['courseid' => $this->courses['b']->id]);
        $g2 = $gen->create_group(['courseid' => $this->courses['b']->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $this->users['teacher']->id]);
        $gen->create_group_member(['groupid' => $g1->id, 'userid' => $this->users['s2']->id]);
        $gen->create_group_member(['groupid' => $g2->id, 'userid' => $this->users['s3']->id]);
        snapshot::build();
        teaching::reset();
    }

    /**
     * Students of the scope for the current user.
     *
     * @return int[]
     */
    protected function students(): array {
        $rows = (new scope(filters::from_request()))->enrolments('e.userid', '', [], '', false);
        $ids = array_map(fn($r) => (int)$r->userid, $rows);
        sort($ids);
        return $ids;
    }

    /**
     * A teacher sees only their courses and, in separate groups, only the students of their groups.
     */
    public function test_teacher_scope(): void {
        $this->setUser($this->users['teacher']);
        $this->assertTrue(teaching::available());
        $this->assertTrue(teaching::active());
        $ids = teaching::course_ids();
        sort($ids);
        $this->assertSame([(int)$this->courses['a']->id, (int)$this->courses['b']->id], $ids);

        $expected = [(int)$this->users['s1']->id, (int)$this->users['s2']->id];
        sort($expected);
        $this->assertSame($expected, $this->students());
        $this->assertTrue(teaching::sees_student((int)$this->users['s2']->id));
        $this->assertFalse(teaching::sees_student((int)$this->users['s3']->id));
        $this->assertFalse(teaching::sees_student((int)$this->users['s4']->id));

        // The menu is the teaching one and the whole-platform pages are not there.
        $this->assertArrayHasKey('my', navigation::pages());
        $this->assertArrayNotHasKey('team', navigation::pages());
        $this->assertSame('my', navigation::default_id());
    }

    /**
     * Accessing all groups lifts the group restriction.
     */
    public function test_accessallgroups(): void {
        $role = $this->getDataGenerator()->create_role();
        assign_capability('moodle/site:accessallgroups', CAP_ALLOW, $role, \context_system::instance()->id);
        role_assign($role, $this->users['teacher']->id, \context_course::instance($this->courses['b']->id)->id);
        $this->setUser($this->users['teacher']);
        $this->assertTrue(teaching::sees_student((int)$this->users['s3']->id));
        $this->assertCount(3, $this->students());
    }

    /**
     * Users without courses or capability have no teaching view; a student does not get it.
     */
    public function test_no_access(): void {
        $this->setUser($this->users['s1']);
        $this->assertFalse(teaching::available());
        $this->assertFalse(teaching::active());
        $this->expectException(\required_capability_exception::class);
        teaching::require_access();
    }

    /**
     * An administrator who also teaches keeps the whole platform until switching, and can switch back.
     */
    public function test_admin_switch(): void {
        $this->setAdminUser();
        $this->getDataGenerator()->enrol_user(get_admin()->id, $this->courses['a']->id, 'editingteacher');
        teaching::reset();
        $this->assertTrue(teaching::available());
        $this->assertFalse(teaching::active());
        $this->assertCount(4, $this->students());
        $this->assertSame('', teaching::restrict_sql('e.courseid', 'e.userid')[0]);

        teaching::switch_to('teaching');
        $this->assertTrue(teaching::active());
        $this->assertSame([(int)$this->users['s1']->id], $this->students());
        $this->assertSame('teaching', get_user_preferences(teaching::PREF));

        teaching::switch_to('admin');
        $this->assertFalse(teaching::active());
        $this->assertCount(4, $this->students());
    }

    /**
     * Keys of the primary navigation for the current user.
     *
     * @return string[]
     */
    protected function primary_keys(): array {
        unset($GLOBALS['SESSION']->local_ceduanalytics_access);
        $page = new \moodle_page();
        $page->set_context(\context_system::instance());
        $page->set_url(new \moodle_url('/my/courses.php'));
        // A primary menu like Moodle's, then the plugin callback (the whole menu needs other plugins' callbacks).
        $primary = new \core\navigation\views\primary($page);
        foreach (['home', 'myhome', 'mycourses', 'siteadminnode'] as $key) {
            $primary->add($key, new \moodle_url('/'), \navigation_node::TYPE_ROOTNODE, null, $key);
        }
        \local_ceduanalytics\hook_callbacks::primary_extend(new \core\hook\navigation\primary_extend($primary));
        $keys = [];
        foreach ($primary->children as $node) {
            $keys[] = (string)$node->key;
        }
        return $keys;
    }

    /**
     * "CEdu Analytics" in the Moodle menu, after "Site administration", only for who opens the dashboard.
     */
    public function test_primary_menu(): void {
        $this->setUser($this->users['teacher']);
        $keys = array_values($this->primary_keys());
        $this->assertContains('local_ceduanalytics_primary', $keys);
        $this->assertSame('local_ceduanalytics_primary', $keys[array_search('siteadminnode', $keys, true) + 1]);
        $this->setUser($this->users['s1']);
        $this->assertNotContains('local_ceduanalytics_primary', $this->primary_keys());
        $this->setAdminUser();
        $this->assertContains('local_ceduanalytics_primary', $this->primary_keys());
    }

    /**
     * Bulk message or note in Students: only the enrolments listed for the teacher (own courses and groups).
     */
    public function test_bulk_selection(): void {
        $this->setUser($this->users['teacher']);
        $page = \local_ceduanalytics\local\page\base::create(navigation::pages()['students'], filters::from_request());
        $mine = $this->users['s1']->id . '_' . $this->courses['a']->id;
        $othergroup = $this->users['s3']->id . '_' . $this->courses['b']->id;
        $nottaught = $this->users['s4']->id . '_' . $this->courses['c']->id;
        $method = new \ReflectionMethod($page, 'bulk_request');
        foreach (['message', 'note'] as $act) {
            $_POST = ['sel' => [$mine, $othergroup, $nottaught], 'act' => $act, 'text' => 'Olá {firstname}'];
            [$selection, $keys, $gotact, $text, , $refused] = $method->invoke($page);
            $this->assertSame([$mine], $keys);
            $this->assertCount(1, $selection);
            $this->assertSame($act, $gotact);
            $this->assertSame('Olá {firstname}', $text);
            $this->assertSame([], $refused);
        }
        $_POST = [];

        // Who counts as administration in the teacher's conversations.
        $this->assertTrue(\local_ceduanalytics\local\page\communication::is_admin_user((int)get_admin()->id));
        $this->assertFalse(\local_ceduanalytics\local\page\communication::is_admin_user((int)$this->users['s1']->id));
    }

    /**
     * Roles appear with the names Moodle shows, never with their short names.
     */
    public function test_role_names(): void {
        global $DB;
        $editing = role_get_name($DB->get_record('role', ['shortname' => 'editingteacher']));
        $teacher = role_get_name($DB->get_record('role', ['shortname' => 'teacher']));
        $this->assertSame("$editing, $teacher", \local_ceduanalytics\local\names::roles('editingteacher,teacher'));
        $this->assertSame($teacher, \local_ceduanalytics\local\names::roles(['teacher']));
        $this->assertSame(get_string('role_siteadmin', 'local_ceduanalytics'), \local_ceduanalytics\local\names::role('siteadmin'));
        $this->assertStringNotContainsString('editingteacher', \local_ceduanalytics\local\names::roles('editingteacher'));
    }

    /**
     * A plain administrator without courses has no switch.
     */
    public function test_admin_without_courses(): void {
        $this->setAdminUser();
        $this->assertFalse(teaching::available());
        $this->assertNull(teaching::switcher(new \moodle_url('/local/ceduanalytics/index.php')));
        teaching::switch_to('teaching');
        $this->assertFalse(teaching::active());
    }
}
