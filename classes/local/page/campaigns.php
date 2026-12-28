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

namespace local_ceduanalytics\local\page;

use local_ceduanalytics\local\coursestats;
use local_ceduanalytics\local\dataset;
use local_ceduanalytics\local\fmt;
use local_ceduanalytics\local\indicators;
use local_ceduanalytics\local\portal;

/**
 * Campaigns: how many registrations of the portal's campaigns are from students of the platform, and which students.
 *
 * The portal compares and sends the totals and the registrations of the students (see external\portal_totals).
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://alxmqsjr.com.br>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class campaigns extends base {
    /**
     * Datasets.
     *
     * @return array
     */
    public function datasets(): array {
        return [
            'campcourses' => get_string('camp_courses', 'local_ceduanalytics'),
            'campeditions' => get_string('camp_editions', 'local_ceduanalytics'),
            'campstudents' => get_string('camp_students', 'local_ceduanalytics'),
        ];
    }

    /**
     * Tiles of one edition. Also used by Home.
     *
     * @param array $e edition (see portal::totals())
     * @param \moodle_url|null $url
     * @return array
     */
    public function tiles(array $e, ?\moodle_url $url = null): array {
        return [
            $this->kpi('camp_registrations', fmt::int($e['fromstudents']), null, $url, '', false, get_string(
                'kpi_camp_registrations_note',
                'local_ceduanalytics',
                ['pct' => fmt::pct($e['fromstudents'], $e['registrations']), 'n' => fmt::int($e['registrations'])]
            ), 'fa-bullhorn'),
            $this->kpi('camp_certified', fmt::int($e['certified']), null, $url, '', false, get_string(
                'kpi_camp_certified_note',
                'local_ceduanalytics',
                fmt::pct($e['certified'], $e['fromstudents'])
            ), 'fa-award'),
        ];
    }

    /**
     * Page body.
     *
     * @return string
     */
    public function content(): string {
        $totals = portal::totals();
        if (!$totals) {
            return $this->empty_state(
                'fa-bullhorn',
                get_string('camp_empty_title', 'local_ceduanalytics'),
                get_string('camp_empty_text', 'local_ceduanalytics')
            );
        }
        $latest = $totals['editions'][0];
        return $this->render('campaigns', [
            'intro' => get_string('camp_intro', 'local_ceduanalytics', fmt::datetime($totals['time'])),
            'edition' => $latest['edition'],
            'kpis' => $this->tiles($latest),
            'courses' => $this->get_dataset('campcourses')->export_for_template(),
            'editions' => $this->get_dataset('campeditions')->export_for_template(),
            'students' => $this->get_dataset('campstudents')->export_for_template(),
        ]);
    }

    /**
     * Data of a dataset.
     *
     * @param string $id
     * @return dataset|null
     */
    public function get_dataset(string $id): ?dataset {
        global $DB;
        $s = fn($k) => get_string($k, 'local_ceduanalytics');
        $totals = portal::totals() ?? ['editions' => [], 'courses' => []];
        if ($id === 'campcourses') {
            $ds = new dataset('campcourses', $s('camp_courses'), [
                'course' => $s('col_course'), 'students' => $s('col_students'), 'registered' => $s('col_campregistered'),
                'rate' => $s('col_camprate'),
            ], ['students', 'registered', 'rate']);
            $rows = array_column($totals['courses'], null, 'id');
            uasort($rows, fn($a, $b) => $b['registered'] / $b['students'] <=> $a['registered'] / $a['students']);
            // The names come from here; a course deleted since the last reading is left out.
            $names = $DB->get_records_list('course', 'id', array_keys($rows), '', 'id, fullname');
            foreach (array_intersect_key($rows, $names) as $cid => $r) {
                $name = fmt::text($names[$cid]->fullname);
                $ds->add([
                    'course' => $name, 'students' => $r['students'], 'registered' => $r['registered'],
                    'rate' => fmt::pct($r['registered'], $r['students']),
                    '_html' => ['course' => coursestats::link($cid, $name, $this->filters->params())],
                ]);
            }
            return $ds;
        }
        if ($id === 'campeditions') {
            $ds = new dataset('campeditions', $s('camp_editions'), [
                'edition' => $s('col_campedition'), 'registrations' => $s('col_campregistrations'),
                'fromstudents' => $s('col_campfromstudents'), 'rate' => $s('col_campfromrate'),
                'certified' => $s('col_campcertified'),
            ], ['registrations', 'fromstudents', 'rate', 'certified']);
            foreach ($totals['editions'] as $e) {
                $ds->add($e + ['rate' => fmt::pct($e['fromstudents'], $e['registrations'])]);
            }
            return $ds;
        }
        if ($id === 'campstudents') {
            $ds = new dataset('campstudents', $s('camp_students'), [
                'student' => $s('col_student'), 'email' => $s('col_email'), 'campaigns' => $s('page_campaigns'),
                'registrations' => $s('col_campregistrations'), 'lastsent' => $s('col_camplastsent'),
                'courses' => $s('col_courses'), 'certificates' => $s('col_certified'),
            ], ['registrations', 'courses', 'certificates']);
            $registrations = portal::registrations();
            $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
            $users = $DB->get_records_sql("SELECT u.id, u.email, $names,
                    (SELECT COUNT(1) FROM {local_ceduanalytics_enrolstate} e
                      WHERE e.userid = u.id AND e.isstudent = 1) AS courses,
                    (SELECT COUNT(1) FROM {local_ceduanalytics_enrolstate} c
                      WHERE c.userid = u.id AND c.isstudent = 1 AND c.timecertified > 0) AS certificates
                  FROM {user} u
                 WHERE u.deleted = 0 AND u.id IN (SELECT userid FROM {local_ceduanalytics_campaign})");
            // Latest registration first, the order of registrations().
            foreach (array_intersect_key($registrations, $users) as $userid => $list) {
                $u = $users[$userid];
                $ds->add([
                    'student' => fullname($u), 'email' => $u->email,
                    'campaigns' => implode(', ', array_unique(array_column($list, 'edition'))),
                    'registrations' => count($list), 'lastsent' => fmt::date((int)$list[0]->timesent),
                    'courses' => (int)$u->courses, 'certificates' => (int)$u->certificates,
                    '_html' => [
                        'student' => indicators::student_link((int)$userid, fullname($u)),
                        'campaigns' => portal::badges($list),
                    ],
                ]);
            }
            return $ds;
        }
        return null;
    }
}
