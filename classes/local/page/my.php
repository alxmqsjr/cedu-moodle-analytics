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
use local_ceduanalytics\local\fmt;
use local_ceduanalytics\local\indicators;
use local_ceduanalytics\local\scope;
use local_ceduanalytics\local\teaching;

/**
 * Teaching view, Home: the teacher's pending work first, then a summary of their courses and their own pace.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class my extends base {
    /** @var int Days ahead for the upcoming deadlines. */
    const DEADLINE_DAYS = 7;

    /** @var int Days back for the pace indicators. */
    const PACE_DAYS = 90;

    /**
     * Pending work of the teacher, each one with where to solve it.
     *
     * @return array[] list of ['icon', 'level', 'count', 'text', 'url', 'action']
     */
    public function pending(): array {
        global $USER;
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $out = [];

        // Submissions waiting for grading (courses and groups of the teacher).
        $grading = contacts::pending_grading(teaching::course_ids());
        $waiting = array_sum(array_column($grading, 'waiting'));
        if ($waiting) {
            $oldest = min(array_column($grading, 'oldest'));
            $url = count($grading) === 1
                ? new \moodle_url('/mod/assign/view.php', ['id' => $grading[0]['cmid'], 'action' => 'grading'])
                : $this->link('mycourses');
            $out[] = ['icon' => 'fa-pen-to-square', 'level' => $oldest < time() - 7 * DAYSECS ? 'danger' : 'warn',
                'count' => fmt::int($waiting), 'text' => $s('my_p_grading', ['n' => fmt::int(count($grading)),
                'ago' => fmt::ago($oldest)]), 'url' => $url->out(false), 'action' => $s('my_p_grading_do')];
        }

        // Student messages without a reply from the teacher.
        $unanswered = $this->unanswered();
        if ($unanswered) {
            $out[] = ['icon' => 'fa-circle-question', 'level' => 'danger', 'count' => fmt::int(count($unanswered)),
                'text' => $s('my_p_unanswered', fmt::ago(min(array_column($unanswered, 'since')))),
                'url' => $this->link('communication')->out(false), 'action' => $s('my_p_answer')];
        }

        // Unread messages from the administration first, then the other unread conversations.
        // The administration count reads the conversations, so only when there is something unread.
        $allunread = \core_message\api::count_unread_conversations($USER);
        $adminunread = $allunread > 0 ? communication::admin_unread() : 0;
        if ($adminunread) {
            $out[] = ['icon' => 'fa-user-shield', 'level' => 'danger', 'count' => fmt::int($adminunread),
                'text' => $s('my_p_admin'), 'url' => $this->link('communication')->out(false), 'action' => $s('my_p_read')];
        }
        $unread = $allunread - $adminunread;
        if ($unread > 0) {
            $out[] = ['icon' => 'fa-envelope', 'level' => 'warn', 'count' => fmt::int($unread), 'text' => $s('my_p_unread'),
                'url' => $this->link('communication')->out(false), 'action' => $s('my_p_read')];
        }

        // Students who need support now (active enrolments, inactive or below the expected pace).
        $support = $this->support_counts();
        if ($support['total']) {
            $out[] = ['icon' => 'fa-user-clock', 'level' => 'warn', 'count' => fmt::int($support['total']),
                'text' => $s('my_p_support', ['inactive' => fmt::int($support['inactive']),
                    'attention' => fmt::int($support['attention'])]),
                'url' => $this->link('students', ['situation' => $support['inactive'] ? 'inactive' : 'attention'])->out(false),
                'action' => $s('my_p_support_do')];
        }

        // Deadlines in the next days.
        $deadlines = $this->deadlines();
        if ($deadlines) {
            $out[] = ['icon' => 'fa-calendar-day', 'level' => 'info', 'count' => fmt::int($deadlines),
                'text' => $s('my_p_deadlines', self::DEADLINE_DAYS),
                'url' => $this->link('agenda', ['when' => 'upcoming'])->out(false), 'action' => $s('my_p_deadlines_do')];
        }
        return $out;
    }

    /**
     * Conversations of the teacher whose last messages are from a student of their courses.
     *
     * @return array[]
     */
    protected function unanswered(): array {
        global $USER;
        $out = [];
        foreach (contacts::conversations()['unanswered'] as $u) {
            if ($u['staffid'] === (int)$USER->id && teaching::sees_student($u['studentid'])) {
                $out[] = $u;
            }
        }
        return $out;
    }

    /**
     * Active enrolments that need support now (period filter not applied, like the support queue).
     *
     * @return array ['total', 'inactive', 'attention']
     */
    protected function support_counts(): array {
        $rows = (new scope($this->filters))->enrolments(
            'e.id, e.situation',
            "e.enrolactive = 1 AND e.situation IN ('inactive', 'attention')",
            [],
            '',
            false
        );
        $out = ['total' => count($rows), 'inactive' => 0, 'attention' => 0];
        foreach ($rows as $r) {
            $out[$r->situation]++;
        }
        return $out;
    }

    /**
     * Calendar events of the teacher's courses in the next days (visible groups only).
     *
     * @return int
     */
    protected function deadlines(): int {
        global $DB;
        $courseids = (new scope($this->filters))->course_ids() ?? [];
        if (!$courseids) {
            return 0;
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $params['now'] = time();
        $params['until'] = time() + self::DEADLINE_DAYS * DAYSECS;
        $n = 0;
        foreach (
            $DB->get_records_select(
                'event',
                "visible = 1 AND courseid $insql AND timestart >= :now AND timestart < :until",
                $params,
                '',
                'id, courseid, groupid'
            ) as $e
        ) {
            if (teaching::group_visible((int)$e->courseid, (int)$e->groupid)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Summary of the courses in scope.
     *
     * @return array
     */
    protected function summary(): array {
        return indicators::summary(new scope($this->filters));
    }

    /**
     * The teacher's own pace (neutral indicators: accesses, pending work, grading and reply times).
     *
     * @return array[] list of ['label', 'value', 'note']
     */
    public function pace(): array {
        global $DB, $USER;
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $since = time() - self::PACE_DAYS * DAYSECS;
        $courseids = teaching::course_ids();
        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);

        $days = (int)$DB->get_field_sql(
            "SELECT COUNT(DISTINCT day) FROM {local_ceduanalytics_daily} WHERE userid = :me AND day >= :since AND courseid $insql",
            ['me' => $USER->id, 'since' => time() - 30 * DAYSECS] + $params
        );

        $grading = [];
        if ($DB->get_manager()->table_exists('assign_grades')) {
            $rs = $DB->get_recordset_sql(
                "
                SELECT g.id, g.timemodified AS graded, s.timemodified AS submitted
                  FROM {assign_grades} g
                  JOIN {assign} a ON a.id = g.assignment
                  JOIN {assign_submission} s ON s.assignment = g.assignment AND s.userid = g.userid
                       AND s.attemptnumber = g.attemptnumber AND s.status = 'submitted'
                 WHERE g.grader = :me AND g.grade >= 0 AND g.timemodified >= :since AND a.course $insql",
                ['me' => $USER->id, 'since' => $since] + $params
            );
            foreach ($rs as $r) {
                if ($r->graded >= $r->submitted) {
                    $grading[] = (int)$r->graded - (int)$r->submitted;
                }
            }
            $rs->close();
        }

        $replies = [];
        foreach (contacts::conversations()['replies'] as $r) {
            if ($r['staffid'] === (int)$USER->id && $r['time'] >= $since) {
                $replies[] = $r['secs'];
            }
        }
        $pending = array_sum(array_column(contacts::pending_grading($courseids), 'waiting')) + count($this->unanswered());

        return [
            ['label' => $s('my_pace_days'), 'value' => fmt::int($days), 'note' => $s('my_pace_days_note')],
            ['label' => $s('my_pace_pending'), 'value' => fmt::int($pending), 'note' => $s('my_pace_pending_note')],
            ['label' => $s('my_pace_grading'), 'value' => contacts::duration(contacts::median($grading)),
                'note' => $s('my_pace_grading_note', ['n' => fmt::int(count($grading)), 'days' => self::PACE_DAYS])],
            ['label' => $s('my_pace_reply'), 'value' => contacts::duration(contacts::median($replies)),
                'note' => $s('my_pace_reply_note', ['n' => fmt::int(count($replies)), 'days' => self::PACE_DAYS])],
        ];
    }

    /**
     * Page body.
     *
     * @return string
     */
    public function content(): string {
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $sum = $this->summary();
        $scope = new scope($this->filters);
        $courses = $scope->course_ids() ?? [];
        $ufs = [];
        $nouf = [];
        foreach ($scope->enrolments('e.id, e.userid, ua.uf') as $r) {
            if ($r->uf) {
                $ufs[$r->uf] = true;
            } else {
                $nouf[$r->userid] = true;
            }
        }
        $kpis = [
            $this->kpi('t_courses', fmt::int(count($courses)), null, $this->link('mycourses'), '', false, '', 'fa-book-open'),
            $this->kpi(
                't_students',
                fmt::int($sum['students']),
                null,
                $this->link('students'),
                '',
                false,
                $s('t_enrolments_note', fmt::int($sum['enrolments'])),
                'fa-users'
            ),
            $this->kpi('t_active', fmt::int($sum['active']), null, null, '', false, '', 'fa-user-check'),
            $this->kpi(
                't_certified',
                fmt::int($sum['certifiedall']),
                null,
                $this->link('students', ['situation' => 'certified']),
                '',
                fmt::lowconf($sum['enrolments']),
                $sum['certrate'] === null ? '' : $s('t_certrate_note', fmt::percent($sum['certrate'])),
                'fa-award'
            ),
            $this->kpi(
                't_completed',
                fmt::int($sum['situations']['completed'] ?? 0),
                null,
                $this->link('students', ['situation' => 'completed']),
                '',
                false,
                '',
                'fa-flag-checkered'
            ),
            $this->kpi(
                't_grade',
                $sum['gradeavg'] === null ? '—' : fmt::percent($sum['gradeavg']),
                null,
                null,
                '',
                fmt::lowconf($sum['gradecount']),
                $s('t_grade_note', fmt::int($sum['gradecount'])),
                'fa-star-half-stroke'
            ),
            $this->kpi(
                't_uf',
                fmt::int(count($ufs)),
                null,
                null,
                '',
                false,
                $nouf ? $s('t_uf_note', fmt::int(count($nouf))) : '',
                'fa-map-location-dot'
            ),
        ];
        $pending = $this->pending();
        return $this->render('my', [
            'pending' => $pending,
            'haspending' => !empty($pending),
            'nopending' => $this->empty_state('fa-circle-check', $s('my_nopending'), $s('my_nopending_text')),
            'kpis' => $kpis,
            'kpisclass' => 'cea-kpis-my',
            'pace' => $this->pace(),
            'pacedays' => self::PACE_DAYS,
        ]);
    }
}
