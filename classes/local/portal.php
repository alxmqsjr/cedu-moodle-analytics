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

namespace local_ceduanalytics\local;

/**
 * Data for the portal (WordPress): courses and students, without names, e-mails or CPFs; and what the portal sends back.
 *
 * E-mail and CPF leave only as HMAC codes made with a key shared by the two systems, enough to recognise a person the
 * portal already knows. Everything comes from the hourly snapshot and the derived attributes, never from the log.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://alxmqsjr.com.br>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class portal {
    /** @var int Minimum length of the shared key. */
    const MINKEY = 32;

    /** @var int Version of the data format, checked by the portal. */
    const FORMAT = 1;

    /**
     * Code of an e-mail: lower case, without spaces around. The portal must do exactly the same.
     *
     * @param string $email
     * @param string $key
     * @return string '' when there is no valid e-mail
     */
    public static function email_code(string $email, string $key): string {
        $email = \core_text::strtolower(trim($email));
        return strpos($email, '@') ? hash_hmac('sha256', 'email:' . $email, $key) : '';
    }

    /**
     * Code of a CPF: digits only, with valid check digits. The portal must do exactly the same.
     *
     * @param string $cpf
     * @param string $key
     * @return string '' when the CPF is not valid
     */
    public static function cpf_code(string $cpf, string $key): string {
        $cpf = preg_replace('/\D/', '', $cpf);
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1+$/', $cpf)) {
            return '';
        }
        foreach ([9, 10] as $n) {
            $sum = 0;
            for ($i = 0; $i < $n; $i++) {
                $sum += (int)$cpf[$i] * ($n + 1 - $i);
            }
            if ((int)$cpf[$n] !== $sum * 10 % 11 % 10) {
                return '';
            }
        }
        return hash_hmac('sha256', 'cpf:' . $cpf, $key);
    }

    /**
     * Values of a profile field, by user.
     *
     * @param string $setting
     * @param string $default Short name used while the setting was never saved
     * @return string[]
     */
    protected static function profile_values(string $setting, string $default): array {
        global $DB;
        $shortname = get_config('local_ceduanalytics', $setting);
        return $DB->get_records_sql_menu(
            'SELECT d.userid, d.data
               FROM {user_info_data} d
               JOIN {user_info_field} f ON f.id = d.fieldid
              WHERE f.shortname = :shortname',
            ['shortname' => $shortname === false ? $default : $shortname]
        );
    }

    /**
     * Whether the integration is in use: without the shared key the dashboard does not mention the campaigns.
     *
     * @return bool
     */
    public static function enabled(): bool {
        return trim((string)get_config('local_ceduanalytics', 'portalkey')) !== '';
    }

    /**
     * Campaign totals sent by the portal: only counts, never who.
     *
     * @return array|null [editions (latest first), courses (latest edition), time], or null before the first time
     */
    public static function totals(): ?array {
        $totals = json_decode((string)get_config('local_ceduanalytics', 'portaltotals'), true);
        return empty($totals['editions']) ? null : $totals;
    }

    /**
     * Campaign registrations of the students, as sent by the portal, latest first.
     *
     * @param int $userid one student only (0: all)
     * @return array[] userid => registrations (edition, title, timesent, tocheck)
     */
    public static function registrations(int $userid = 0): array {
        global $DB;
        $byuser = [];
        if (self::enabled()) {
            $rows = $DB->get_records(
                'local_ceduanalytics_campaign',
                $userid ? ['userid' => $userid] : null,
                'timesent DESC, id DESC'
            );
            foreach ($rows as $r) {
                $byuser[$r->userid][] = $r;
            }
        }
        return $byuser;
    }

    /**
     * One badge for each campaign edition of the registrations.
     *
     * @param \stdClass[] $registrations of one student (see registrations())
     * @return string HTML
     */
    public static function badges(array $registrations): string {
        $icon = \html_writer::tag('i', '', ['class' => 'fa-solid fa-bullhorn', 'aria-hidden' => 'true']);
        $html = [];
        foreach (array_unique(array_column($registrations, 'edition')) as $edition) {
            $html[] = \html_writer::span(
                $icon . ' ' . s(get_string('camp_latest', 'local_ceduanalytics', $edition)),
                'cea-badge cea-badge-campaign'
            );
        }
        return implode(' ', $html);
    }

    /**
     * Everything the portal reads.
     *
     * @return array
     */
    public static function export(): array {
        global $DB;
        $key = trim((string)get_config('local_ceduanalytics', 'portalkey'));
        if (strlen($key) < self::MINKEY) {
            throw new \moodle_exception('portal_nokey', 'local_ceduanalytics', '', self::MINKEY);
        }

        $courses = [];
        foreach (courses::get_all() as $c) {
            if ($c->type !== 'track' && $c->type !== 'standalone') {
                continue;
            }
            $courses[$c->id] = [
                'id' => (int)$c->id,
                'name' => fmt::text($c->fullname),
                'line' => fmt::text((string)$c->linename),
                'edition' => (string)$c->edition,
                'visible' => (bool)$c->visible,
                'start' => (int)$c->startdate,
                'end' => (int)$c->enddate,
            ];
        }

        $cpfs = self::profile_values('field_cpf', 'cpf');
        $schools = self::profile_values('field_inep', attributes::FIELDS['field_inep']);
        $students = [];
        $rs = $DB->get_recordset_sql('
            SELECT e.id, e.userid, e.courseid, e.timeenrolled, e.timecertified, e.progress,
                   u.email, a.uf, a.city, a.institution
              FROM {local_ceduanalytics_enrolstate} e
              JOIN {user} u ON u.id = e.userid AND u.deleted = 0
         LEFT JOIN {local_ceduanalytics_userattr} a ON a.userid = e.userid
             WHERE e.isstudent = 1
          ORDER BY e.userid, e.courseid');
        foreach ($rs as $r) {
            if (!isset($courses[$r->courseid])) {
                continue;
            }
            if (!isset($students[$r->userid])) {
                $code = preg_replace('/\D/', '', $schools[$r->userid] ?? '');
                $students[$r->userid] = [
                    'id' => (int)$r->userid,
                    'email' => self::email_code($r->email, $key),
                    'cpf' => self::cpf_code($cpfs[$r->userid] ?? '', $key),
                    'inep' => strlen($code) === 8 ? $code : '',
                    'cnpj' => strlen($code) === 14 ? $code : '',
                    'school' => clean_param((string)$r->institution, PARAM_TEXT),
                    'city' => clean_param((string)$r->city, PARAM_TEXT),
                    'uf' => (string)$r->uf,
                    'enrolments' => [],
                ];
            }
            $students[$r->userid]['enrolments'][] = [
                'course' => (int)$r->courseid,
                'enrolled' => (int)$r->timeenrolled,
                'certified' => (int)$r->timecertified,
                'progress' => (float)$r->progress,
            ];
        }
        $rs->close();

        return [
            'format' => self::FORMAT,
            'generated' => time(),
            'courses' => array_values($courses),
            'students' => array_values($students),
        ];
    }
}
