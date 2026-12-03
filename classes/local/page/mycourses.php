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

use local_ceduanalytics\local\contacts;
use local_ceduanalytics\local\coursestats;
use local_ceduanalytics\local\fmt;
use local_ceduanalytics\local\scope;
use local_ceduanalytics\local\teaching;

/**
 * Teaching view, Courses: one card per course of the teacher with students, pending work and the next deadline.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mycourses extends base {
    /**
     * Unanswered conversations per course (a student's conversation counts in each of their courses with the teacher).
     *
     * @param int[] $courseids
     * @return array courseid => count
     */
    protected function unanswered_by_course(array $courseids): array {
        global $DB, $USER;
        $students = [];
        foreach (contacts::conversations()['unanswered'] as $u) {
            if ($u['staffid'] === (int)$USER->id) {
                $students[$u['studentid']] = true;
            }
        }
        $out = [];
        if (!$students || !$courseids) {
            return $out;
        }
        [$csql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'c');
        [$usql, $uparams] = $DB->get_in_or_equal(array_keys($students), SQL_PARAMS_NAMED, 'u');
        [$tsql, $tparams] = teaching::restrict_sql('e.courseid', 'e.userid');
        $rs = $DB->get_recordset_sql(
            "SELECT e.id, e.courseid FROM {local_ceduanalytics_enrolstate} e
              WHERE e.courseid $csql AND e.userid $usql" . ($tsql ? " AND $tsql" : ''),
            $params + $uparams + $tparams
        );
        foreach ($rs as $r) {
            $out[$r->courseid] = ($out[$r->courseid] ?? 0) + 1;
        }
        $rs->close();
        return $out;
    }

    /**
     * Next calendar event of each course (visible groups only).
     *
     * @param int[] $courseids
     * @return array courseid => event record
     */
    protected function next_deadlines(array $courseids): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $params['now'] = time();
        $out = [];
        $rs = $DB->get_recordset_select(
            'event',
            "visible = 1 AND courseid $insql AND timestart >= :now",
            $params,
            'timestart',
            'id, courseid, groupid, name, timestart'
        );
        foreach ($rs as $e) {
            if (!isset($out[$e->courseid]) && teaching::group_visible((int)$e->courseid, (int)$e->groupid)) {
                $out[$e->courseid] = $e;
            }
        }
        $rs->close();
        return $out;
    }

    /**
     * Page body.
     *
     * @return string
     */
    public function content(): string {
        global $DB;
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $scope = new scope($this->filters);
        $courseids = $scope->course_ids() ?? [];
        $stats = coursestats::by_course($scope);
        $grading = [];
        foreach (contacts::pending_grading($courseids) as $g) {
            $grading[$g['courseid']] = ($grading[$g['courseid']] ?? 0) + $g['waiting'];
        }
        $unanswered = $this->unanswered_by_course($courseids);
        $deadlines = $this->next_deadlines($courseids);
        $courses = $courseids ? $DB->get_records_list('course', 'id', $courseids, 'fullname', 'id, fullname, visible') : [];

        $cards = [];
        foreach ($courses as $c) {
            $st = $stats[$c->id] ?? coursestats::empty_stats();
            $n = $st['enrolled'];
            $next = $deadlines[$c->id] ?? null;
            $cards[] = [
                'name' => fmt::text($c->fullname),
                'hidden' => empty($c->visible),
                'url' => $this->link('course', ['id' => $c->id])->out(false),
                'studentsurl' => $this->link('students', ['course' => $c->id])->out(false),
                'moodleurl' => (new \moodle_url('/course/view.php', ['id' => $c->id]))->out(false),
                'students' => fmt::int($n),
                'active' => fmt::int($st['activeperiod']),
                'inactive' => fmt::int($st['inactive']),
                'hasinactive' => $st['inactive'] > 0,
                'certified' => fmt::int($st['certified']),
                'progress' => $n ? fmt::percent($st['progresssum'] / $n) : '—',
                'grading' => fmt::int($grading[$c->id] ?? 0),
                'hasgrading' => !empty($grading[$c->id]),
                'unanswered' => fmt::int($unanswered[$c->id] ?? 0),
                'hasunanswered' => !empty($unanswered[$c->id]),
                'next' => $next ? $s('mc_next', ['name' => format_string(
                    $next->name,
                    true,
                    ['context' => \context_course::instance($c->id)]
                ), 'date' => fmt::datetime((int)$next->timestart)])
                    : $s('mc_nonext'),
            ];
        }
        return $this->render('mycourses', [
            'cards' => $cards,
            'hascards' => !empty($cards),
            'nocards' => $this->empty_state('fa-book-open', $s('mc_none'), $s('mc_none_text')),
        ]);
    }
}
