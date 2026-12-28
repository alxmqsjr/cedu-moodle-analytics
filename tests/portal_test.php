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

use local_ceduanalytics\local\portal;
use local_ceduanalytics\local\portalconnection;

/**
 * Tests of the data sent to the portal: codes of e-mail and CPF, access and content.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques Almeida Junior
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_ceduanalytics\local\portal
 * @covers     \local_ceduanalytics\local\portalconnection
 * @covers     \local_ceduanalytics\external\portal_export
 * @covers     \local_ceduanalytics\external\portal_totals
 */
final class portal_test extends \advanced_testcase {
    /** @var string Key for the tests. */
    const KEY = 'chave-de-teste-com-mais-de-32-caracteres';

    /**
     * Send data as the portal does.
     *
     * @param array $editions
     * @param array $courses
     * @param array $registrations
     */
    protected static function send(array $editions, array $courses = [], array $registrations = []): void {
        external\portal_totals::execute(json_encode(['format' => portal::FORMAT, 'editions' => $editions,
            'courses' => $courses, 'registrations' => $registrations]));
    }

    /**
     * Codes ignore case, spaces and punctuation; invalid values give no code. The portal tests use the same values.
     */
    public function test_codes(): void {
        $expected = hash_hmac('sha256', 'email:ana@exemplo.br', self::KEY);
        $this->assertSame($expected, portal::email_code(' Ana@Exemplo.BR ', self::KEY));
        $this->assertSame('', portal::email_code('ana', self::KEY));
        $this->assertSame(hash_hmac('sha256', 'cpf:52998224725', self::KEY), portal::cpf_code('529.982.247-25', self::KEY));
        foreach (['', '52998224724', '11111111111', '5299822472'] as $invalid) {
            $this->assertSame('', portal::cpf_code($invalid, self::KEY));
        }
    }

    /**
     * No key, no data; no capability, no data; and no e-mail or name in the result.
     */
    public function test_export(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'T1C1: Curso']);
        $student = $gen->create_user(['email' => 'ana@exemplo.br', 'firstname' => 'Anacleta']);
        $teacher = $gen->create_user();
        foreach ([[$student->id, 1], [$teacher->id, 0]] as [$userid, $isstudent]) {
            $DB->insert_record('local_ceduanalytics_enrolstate', (object)['userid' => $userid, 'courseid' => $course->id,
                'roles' => '', 'isstudent' => $isstudent, 'enrolmethods' => '', 'situation' => 'ontrack', 'reasons' => '',
                'timecertified' => 100, 'timeenrolled' => 50]);
        }

        $this->setAdminUser();
        try {
            portal::export();
            $this->fail('Exported without a key.');
        } catch (\moodle_exception $e) {
            $this->assertSame('portal_nokey', $e->errorcode);
        }

        set_config('portalkey', self::KEY, 'local_ceduanalytics');
        $data = \core_external\external_api::clean_returnvalue(
            external\portal_export::execute_returns(),
            external\portal_export::execute()
        );
        $this->assertCount(1, $data['courses']);
        $this->assertCount(1, $data['students']);
        $this->assertSame(portal::email_code('ana@exemplo.br', self::KEY), $data['students'][0]['email']);
        $this->assertSame('', $data['students'][0]['cpf']);
        $this->assertSame((int)$student->id, $data['students'][0]['id']);
        $this->assertSame(100, $data['students'][0]['enrolments'][0]['certified']);
        $json = json_encode($data);
        $this->assertStringNotContainsString('ana@exemplo.br', $json);
        $this->assertStringNotContainsString('Anacleta', $json);

        $this->setUser($teacher);
        $this->expectException(\required_capability_exception::class);
        external\portal_export::execute();
    }

    /**
     * The totals are stored as counts, courses without students are left out, and only the service account stores them.
     */
    public function test_totals(): void {
        $this->resetAfterTest();
        $this->assertNull(portal::totals());
        $this->setAdminUser();
        self::send([
            ['edition' => '2025/26', 'registrations' => 464, 'fromstudents' => 111, 'certified' => 104],
            ['edition' => '2024', 'registrations' => 101, 'fromstudents' => 4, 'certified' => 0],
        ], [
            ['id' => 7, 'students' => 50, 'registered' => 25],
            ['id' => 8, 'students' => 0, 'registered' => 0],
        ]);
        $totals = portal::totals();
        $this->assertSame(['2025/26', '2024'], array_column($totals['editions'], 'edition'));
        $this->assertSame([111, 4], array_column($totals['editions'], 'fromstudents'));
        $this->assertSame([['id' => 7, 'students' => 50, 'registered' => 25]], $totals['courses']);

        // Another format or an incomplete structure changes nothing.
        foreach (['', '{"format":99}', '{"format":1,"editions":[]}'] as $bad) {
            try {
                external\portal_totals::execute($bad);
                $this->fail('Accepted: ' . $bad);
            } catch (\moodle_exception $e) {
                $this->assertEquals($totals, portal::totals());
            }
        }

        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        self::send([]);
    }

    /**
     * The Campaigns page is in the menu only with the integration in use, and works before the first totals.
     */
    public function test_page(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->assertTrue(local\navigation::pages()['campaigns']['hidden']);
        set_config('portalkey', self::KEY, 'local_ceduanalytics');
        $def = local\navigation::page('campaigns');
        $this->assertFalse($def['hidden']);
        $page = local\page\base::create($def, local\filters::from_request());
        $this->assertStringContainsString(get_string('camp_empty_title', 'local_ceduanalytics'), $page->content());

        $course = $this->getDataGenerator()->create_course(['fullname' => 'T1C1: Curso']);
        self::send([
            ['edition' => '2025/26', 'registrations' => 464, 'fromstudents' => 111, 'certified' => 104],
            ['edition' => '2024', 'registrations' => 101, 'fromstudents' => 4, 'certified' => 0],
        ], [
            ['id' => $course->id, 'students' => 50, 'registered' => 25],
            ['id' => $course->id + 999, 'students' => 10, 'registered' => 1],
        ]);
        // The course that no longer exists is left out.
        $this->assertSame(['T1C1: Curso'], array_column($page->get_dataset('campcourses')->rows, 'course'));
        $this->assertSame(['2025/26', '2024'], array_column($page->get_dataset('campeditions')->rows, 'edition'));
        $this->assertStringContainsString('T1C1: Curso', $page->content());
        $this->assertStringNotContainsString('}}', $page->content());
    }

    /**
     * The registrations are listed by student and shown in the profile; each sending replaces them, and unknown or
     * deleted users are left out.
     */
    public function test_registrations(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('portalkey', self::KEY, 'local_ceduanalytics');
        $gen = $this->getDataGenerator();
        $ana = $gen->create_user(['firstname' => 'Ana']);
        $other = $gen->create_user();
        $gone = $gen->create_user();
        delete_user($gone);
        $send = fn(array $rows) => self::send(
            [['edition' => '2025/26', 'registrations' => 9, 'fromstudents' => 2, 'certified' => 0]],
            [],
            array_map(fn($r) => array_combine(['userid', 'edition', 'title', 'time', 'check'], $r), $rows)
        );
        $send([
            [$ana->id, '2024', 'Horta & chuva', 100, false],
            [$ana->id, '2025/26', 'Rio limpo', 200, true],
            [$gone->id, '2024', 'x', 1, false],
            [$other->id + 999, '2024', 'x', 1, false],
        ]);
        $this->assertSame(2, $DB->count_records('local_ceduanalytics_campaign'));

        $page = local\page\base::create(local\navigation::page('campaigns'), local\filters::from_request());
        $rows = $page->get_dataset('campstudents')->rows;
        $this->assertCount(1, $rows);
        $this->assertSame('2025/26, 2024', $rows[0]['campaigns']);
        $this->assertSame(2, $rows[0]['registrations']);

        $profile = function (int $id) {
            $_GET['id'] = $id;
            $page = local\page\base::create(local\navigation::page('student'), local\filters::from_request());
            unset($_GET['id']);
            return $page;
        };
        $page = $profile($ana->id);
        $this->assertArrayHasKey('registrations', $page->datasets());
        $this->assertSame(['Rio limpo', 'Horta & chuva'], array_column($page->get_dataset('registrations')->rows, 'title'));
        $this->assertSame(2, substr_count($page->content(), 'cea-badge-campaign'));
        $page = $profile($other->id);
        $this->assertArrayNotHasKey('registrations', $page->datasets());
        $this->assertStringNotContainsString('cea-badge-campaign', $page->content());

        // Without the key nothing is shown; a new sending replaces everything.
        set_config('portalkey', '', 'local_ceduanalytics');
        $this->assertSame([], portal::registrations());
        $send([]);
        $this->assertSame(0, $DB->count_records('local_ceduanalytics_campaign'));
    }

    /**
     * Connecting creates everything the web service needs, even with required profile fields; a new code replaces the
     * previous one; disconnecting leaves nothing behind.
     */
    public function test_connection(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        foreach (['text', 'checkbox', 'menu'] as $type) {
            $gen->create_custom_profile_field(['shortname' => 'req' . $type, 'name' => $type, 'datatype' => $type,
                'required' => 1, 'visible' => 2, 'param1' => $type === 'menu' ? "a\nb" : '30']);
        }
        $users = $DB->count_records('user', ['deleted' => 0]);
        $this->assertSame('', portalconnection::code());

        portalconnection::connect('10.0.0.1, 192.168.0.0/24');
        $checks = portalconnection::checks();
        unset($checks['https']);
        $this->assertSame(['webservices' => true, 'account' => true, 'token' => true], $checks);
        $code = json_decode(base64_decode(strtr(portalconnection::code(), '-_', '+/')), true);
        $this->assertSame([1, $CFG->wwwroot], [$code['v'], $code['url']]);
        $this->assertGreaterThanOrEqual(portal::MINKEY, strlen($code['key']));
        $token = portalconnection::token();
        $this->assertSame('10.0.0.1, 192.168.0.0/24', $token->iprestriction);

        // The account can make the exchange and nothing else.
        $this->setUser($token->userid);
        $this->assertSame([], external\portal_export::execute()['students']);
        $this->assertFalse(has_capability('moodle/user:viewalldetails', \context_system::instance()));
        $this->setAdminUser();

        portalconnection::connect();
        $this->assertNotSame($token->token, portalconnection::token()->token);
        $this->assertSame($token->userid, portalconnection::token()->userid);
        $this->assertFalse($DB->record_exists('external_tokens', ['token' => $token->token]));

        portalconnection::disconnect();
        $this->assertSame('', portalconnection::code());
        $this->assertFalse(portal::enabled());
        $this->assertSame($users, $DB->count_records('user', ['deleted' => 0]));
        $this->assertFalse($DB->record_exists('role', ['shortname' => portalconnection::ROLE]));

        $this->assertTrue(portalconnection::valid_ips(''));
        $this->assertFalse(portalconnection::valid_ips('portal.exemplo.br'));
    }

    /**
     * The code appears only after the button, and only to site administrators.
     */
    public function test_connection_page(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        portalconnection::connect();
        $html = function (string $action = ''): string {
            $_GET['tab'] = 'portal';
            $_POST = $action === '' ? [] : ['action' => $action, 'sesskey' => sesskey()];
            $page = local\page\base::create(local\navigation::page('config'), local\filters::from_request());
            $content = $page->content();
            unset($_GET['tab']);
            $_POST = [];
            return $content;
        };
        $this->assertStringNotContainsString(portalconnection::code(), $html());
        $this->assertStringContainsString(portalconnection::code(), $html('portalcode'));
        $user = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        assign_capability('local/ceduanalytics:configure', CAP_ALLOW, $role, \context_system::instance());
        role_assign($role, $user->id, \context_system::instance());
        $this->setUser($user);
        $this->assertStringNotContainsString(portalconnection::code(), $html('portalcode'));
    }

    /**
     * The menu item comes right after "Site administration", or after "My courses" for those who do not see it.
     */
    public function test_menu_position(): void {
        $this->resetAfterTest();
        $method = new \ReflectionMethod(hook_callbacks::class, 'add_primary_item');
        foreach (
            [
            [['mycourses', 'siteadminnode', 'manage'], 2],
            [['mycourses', 'siteadminnode'], 2],
            [['home', 'mycourses', 'other'], 2],
            [['home'], 1],
            ] as [$keys, $position]
        ) {
            $primary = new \core\navigation\views\primary(new \moodle_page());
            foreach ($keys as $key) {
                $primary->add($key, null, \navigation_node::TYPE_ROOTNODE, null, $key);
            }
            $method->invoke(null, $primary);
            $this->assertSame($position, array_search('local_ceduanalytics_primary', $primary->get_children_key_list()));
        }
    }
}
