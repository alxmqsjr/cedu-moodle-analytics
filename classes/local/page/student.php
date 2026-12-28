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

use local_ceduanalytics\local\charts;
use local_ceduanalytics\local\dataset;
use local_ceduanalytics\local\fmt;
use local_ceduanalytics\local\indicators;
use local_ceduanalytics\local\portal;
use local_ceduanalytics\local\teaching;
use local_ceduanalytics\local\useractions;

/**
 * Student profile (detail page): who the student is, every enrolment and the activity over time.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://alxmqsjr.com.br>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class student extends base {
    /** @var \stdClass */
    protected $user;

    /** @var \stdClass[]|null Campaign registrations, read once */
    protected ?array $registrations = null;

    /**
     * Constructor.
     *
     * @param array $def
     * @param \local_ceduanalytics\local\filters $filters
     */
    public function __construct(array $def, \local_ceduanalytics\local\filters $filters) {
        global $DB;
        parent::__construct($def, $filters);
        $this->user = $DB->get_record('user', ['id' => required_param('id', PARAM_INT), 'deleted' => 0], '*', MUST_EXIST);
        // Teaching view: only students of the teacher's courses and groups.
        if (teaching::active() && !teaching::sees_student((int)$this->user->id)) {
            throw new \moodle_exception('nopermissions', 'error', '', get_string('page_student', 'local_ceduanalytics'));
        }
    }

    /**
     * Teaching view: SQL that keeps the enrolments (alias e) of the teacher's courses and groups.
     *
     * @return array [' AND ...', params] or ['', []]
     */
    protected function enrol_restriction(): array {
        [$sql, $params] = teaching::restrict_sql('e.courseid', 'e.userid');
        return [$sql === '' ? '' : ' AND ' . $sql, $params];
    }

    /**
     * Teaching view: SQL that keeps the activity (table daily) of the teacher's courses.
     *
     * @return array [' AND courseid ...', params] or ['', []]
     */
    protected function daily_restriction(): array {
        global $DB;
        if (!teaching::active()) {
            return ['', []];
        }
        [$insql, $params] = $DB->get_in_or_equal(teaching::course_ids());
        return [" AND courseid $insql", $params];
    }

    /**
     * State.
     *
     * @return array
     */
    public function state_params(): array {
        return ['id' => $this->user->id];
    }

    /**
     * Title: the student name.
     *
     * @return string
     */
    public function title(): string {
        return fullname($this->user);
    }

    /**
     * Private message to the student (before any output; redirects).
     */
    public function process_actions(): void {
        useractions::process($this->user, $this->url(), $this->link('students'), ['message']);
    }

    /**
     * Datasets.
     *
     * @return array
     */
    public function datasets(): array {
        $datasets = ['enrolments' => get_string('student_enrolments', 'local_ceduanalytics')];
        if ($this->registrations()) {
            $datasets['registrations'] = get_string('st_registrations', 'local_ceduanalytics');
        }
        return $datasets;
    }

    /**
     * Campaign registrations of the student in the portal (whole-platform view only).
     *
     * @return \stdClass[] latest first
     */
    protected function registrations(): array {
        $id = (int)$this->user->id;
        $this->registrations ??= teaching::active() ? [] : (portal::registrations($id)[$id] ?? []);
        return $this->registrations;
    }

    /**
     * Page body.
     *
     * @return string
     */
    public function content(): string {
        global $DB, $OUTPUT, $CFG;
        require_once($CFG->dirroot . '/user/profile/lib.php');
        $u = $this->user;
        $attr = $DB->get_record('local_ceduanalytics_userattr', ['userid' => $u->id]);
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);

        // All custom profile fields (whole-platform view: show everything the profile has; not in the teaching view).
        $teaching = teaching::active();
        $profilefields = [];
        foreach ($teaching ? [] : profile_get_user_fields_with_data($u->id) as $field) {
            $value = $field->display_data();
            $profilefields[] = ['label' => fmt::text($field->field->name),
                'value' => trim(strip_tags((string)$value)) !== '' ? $value : '—'];
        }

        [$esql, $eparams] = $this->enrol_restriction();
        [$dsql, $dparams] = $this->daily_restriction();
        $enrolments = $DB->get_records_sql("SELECT e.*, c.fullname, l.name AS linename, lc.edition
                FROM {local_ceduanalytics_enrolstate} e
                JOIN {course} c ON c.id = e.courseid
           LEFT JOIN {local_ceduanalytics_linecourse} lc ON lc.courseid = c.id
           LEFT JOIN {local_ceduanalytics_courseline} l ON l.id = lc.lineid
               WHERE e.userid = :uid $esql ORDER BY e.timeenrolled DESC", ['uid' => $u->id] + $eparams);
        $totals = $DB->get_record_sql('SELECT SUM(activesecs) AS secs, COUNT(DISTINCT day) AS days, SUM(events) AS events,
                SUM(wsevents) AS ws, SUM(logins) AS logins
                FROM {local_ceduanalytics_daily} WHERE userid = ?' . $dsql, array_merge([$u->id], $dparams));
        $certs = count(array_filter($enrolments, fn($e) => $e->timecertified > 0));
        $studentenrol = count(array_filter($enrolments, fn($e) => $e->isstudent));

        // Monthly activity (whole history).
        $first = (int)$DB->get_field_sql(
            'SELECT MIN(day) FROM {local_ceduanalytics_daily} WHERE userid = ?' . $dsql,
            array_merge([$u->id], $dparams)
        );
        $chart = '';
        if ($first) {
            $buckets = charts::buckets($first, time(), 'month');
            $starts = array_keys($buckets);
            $hours = array_fill_keys($starts, 0);
            $days = array_fill_keys($starts, 0);
            foreach (
                $DB->get_records_sql('SELECT day, SUM(activesecs) AS secs FROM {local_ceduanalytics_daily}
                    WHERE userid = ?' . $dsql . ' GROUP BY day', array_merge([$u->id], $dparams)) as $r
            ) {
                $b = charts::bucket_of((int)$r->day, $starts);
                if ($b !== null) {
                    $hours[$b] += round($r->secs / 3600, 2);
                    $days[$b]++;
                }
            }
            $chart = charts::bar(array_values($buckets), [
                $s('series_activedays') => array_values($days),
                $s('series_hours') => array_values(array_map(fn($h) => round($h, 1), $hours)),
            ], false, false, [charts::GREEN, charts::ORANGE]);
        }

        // Contacts from the team (metadata only: counts and dates, never the content). The teaching view only shows the
        // contacts between the teacher and the student.
        if ($teaching) {
            [$notes, $messages, $sent] = $this->teaching_contacts();
        } else {
            $notes = $DB->get_record_sql("SELECT COUNT(1) AS n, MAX(created) AS last FROM {post}
                WHERE module = 'notes' AND userid = ?", [$u->id]);
            $messages = $DB->get_record_sql("SELECT COUNT(1) AS n, MAX(m.timecreated) AS last
                FROM {messages} m
                JOIN {message_conversation_members} mcm ON mcm.conversationid = m.conversationid AND mcm.userid = :uid
               WHERE m.useridfrom <> :uid2", ['uid' => $u->id, 'uid2' => $u->id]);
            $sent = $DB->get_record_sql(
                'SELECT COUNT(1) AS n, MAX(timecreated) AS last FROM {messages} WHERE useridfrom = ?',
                [$u->id]
            );
        }

        $ufsource = $attr && $attr->ufsource ? $s('ufsource_' . $attr->ufsource) : $s('ufsource_none');
        return $this->render('student', [
            'picture' => $OUTPUT->user_picture($u, ['size' => 96, 'link' => false]),
            'fullname' => fullname($u),
            'dualmark' => \local_ceduanalytics\local\people::dual_mark((int)$u->id),
            'campaigns' => portal::badges($this->registrations()),
            'registrations' => $this->registrations() ? $this->get_dataset('registrations')->export_for_template() : null,
            'email' => $u->email,
            // Self-registration uses the e-mail as the username: show it only when it is different.
            'username' => \core_text::strtolower(trim($u->username)) === \core_text::strtolower(trim($u->email))
                ? '' : $u->username,
            'auth' => $u->auth,
            'suspended' => (bool)$u->suspended,
            'uf' => $attr && $attr->uf ? $attr->uf . ' — ' . \local_ceduanalytics\local\br::state_name($attr->uf) : '—',
            'ufsource' => $ufsource,
            'city' => $attr->city ?? '',
            'institution' => $attr->institution ?? '',
            'jobtitle' => $attr->jobtitle ?? '',
            'segment' => $attr && $attr->segment ? $s('segment_' . $attr->segment) : '—',
            'created' => fmt::date((int)$u->timecreated),
            'firstaccess' => fmt::date((int)$u->firstaccess),
            'lastaccess' => fmt::datetime((int)$u->lastaccess) . ' (' . fmt::ago((int)$u->lastaccess) . ')',
            'profilefields' => $profilefields,
            'kpis' => [
                $this->kpi('st_courses', fmt::int($studentenrol)),
                $this->kpi('st_certs', fmt::int($certs)),
                $this->kpi('st_hours', fmt::hours((int)($totals->secs ?? 0))),
                $this->kpi('st_days', fmt::int((int)($totals->days ?? 0))),
                $this->kpi('st_app', fmt::pct((int)($totals->ws ?? 0), (int)($totals->events ?? 0))),
            ],
            'contacts' => [
                ['label' => $s('st_contacts_notes'), 'value' => fmt::int((int)$notes->n), 'last' => fmt::date((int)$notes->last)],
                ['label' => $s('st_contacts_received'), 'value' => fmt::int((int)$messages->n),
                    'last' => fmt::date((int)$messages->last)],
                ['label' => $s('st_contacts_sent'), 'value' => fmt::int((int)$sent->n), 'last' => fmt::date((int)$sent->last)],
            ],
            'chart' => $chart,
            'haschart' => $chart !== '',
            'chartempty' => $this->empty_state('fa-chart-column', $s('empty_activity_title'), $s('st_noactivity')),
            'table' => $this->get_dataset('enrolments')->export_for_template(),
            'message' => useractions::message_form($u, $this->url()),
            'showprofilefields' => !$teaching,
            'contactslabel' => $s($teaching ? 'st_contacts_mine' : 'st_contacts'),
            'contactshelp' => $s($teaching ? 'st_contacts_mine_help' : 'st_contacts_help'),
            'links' => $teaching ? $this->teaching_links($enrolments) : [
                ['label' => $s('st_link_profile'), 'icon' => 'fa-user',
                    'url' => (new \moodle_url('/user/profile.php', ['id' => $u->id]))->out(false)],
                ['label' => $s('st_link_notes'), 'icon' => 'fa-note-sticky',
                    'url' => (new \moodle_url('/notes/index.php', ['userid' => $u->id]))->out(false)],
                ['label' => $s('st_link_log'), 'icon' => 'fa-clock-rotate-left',
                    'url' => (new \moodle_url('/report/log/user.php', ['id' => $u->id, 'course' => SITEID,
                        'mode' => 'all']))->out(false)],
                ['label' => $s('st_link_edit'), 'icon' => 'fa-pen',
                    'url' => (new \moodle_url('/user/editadvanced.php', ['id' => $u->id]))->out(false)],
            ],
        ]);
    }

    /**
     * Teaching view: contacts between the teacher and the student (metadata only).
     *
     * @return \stdClass[] [notes written by the teacher, messages received from the student, messages sent to the student]
     */
    protected function teaching_contacts(): array {
        global $DB, $USER;
        $uid = (int)$this->user->id;
        $notes = $DB->get_record_sql("SELECT COUNT(1) AS n, MAX(created) AS last FROM {post}
                WHERE module = 'notes' AND userid = :uid AND usermodified = :me", ['uid' => $uid, 'me' => $USER->id]);
        $conv = (int)\core_message\api::get_conversation_between_users([$USER->id, $uid]);
        $count = fn(int $from) => $DB->get_record_sql('SELECT COUNT(1) AS n, MAX(timecreated) AS last FROM {messages}
                WHERE conversationid = :conv AND useridfrom = :from', ['conv' => $conv, 'from' => $from]);
        return [$notes, $count($uid), $count((int)$USER->id)];
    }

    /**
     * Teaching view: links to the Moodle pages the teacher uses for this student, in their first course.
     *
     * @param \stdClass[] $enrolments
     * @return array[]
     */
    protected function teaching_links(array $enrolments): array {
        $s = fn($k) => get_string($k, 'local_ceduanalytics');
        $first = reset($enrolments);
        if (!$first) {
            return [];
        }
        $cid = (int)$first->courseid;
        $context = \context_course::instance($cid);
        $links = [['label' => $s('st_link_profile'), 'icon' => 'fa-user',
            'url' => (new \moodle_url('/user/view.php', ['id' => $this->user->id, 'course' => $cid]))->out(false)]];
        if (has_capability('moodle/notes:view', $context)) {
            $links[] = ['label' => $s('st_link_notes'), 'icon' => 'fa-note-sticky',
                'url' => (new \moodle_url('/notes/index.php', ['userid' => $this->user->id, 'course' => $cid]))->out(false)];
        }
        if (has_capability('report/outline:view', $context)) {
            $links[] = ['label' => $s('st_link_outline'), 'icon' => 'fa-list-check',
                'url' => (new \moodle_url('/report/outline/user.php', ['id' => $this->user->id, 'course' => $cid,
                    'mode' => 'outline']))->out(false)];
        }
        return $links;
    }

    /**
     * Datasets.
     *
     * @param string $id
     * @return dataset|null
     */
    public function get_dataset(string $id): ?dataset {
        global $DB;
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        if ($id === 'registrations') {
            $ds = new dataset('registrations', $s('st_registrations'), [
                'campaign' => $s('col_campaign'), 'title' => $s('col_title'), 'sent' => $s('col_campsent'),
                'tocheck' => $s('col_camptocheck'),
            ]);
            foreach ($this->registrations() as $r) {
                $ds->add(['campaign' => $r->edition, 'title' => $r->title, 'sent' => fmt::date((int)$r->timesent),
                    'tocheck' => get_string($r->tocheck ? 'yes' : 'no')]);
            }
            return $ds;
        }
        if ($id !== 'enrolments') {
            return null;
        }
        $ds = new dataset('enrolments', $s('student_enrolments'), [
            'course' => $s('col_course'), 'line' => $s('col_line'), 'roles' => $s('col_roles'), 'situation' => $s('col_situation'),
            'progress' => $s('col_progress'), 'activities' => $s('col_activities'), 'grade' => $s('col_grade'),
            'enrolled' => $s('col_enrolled_on'), 'firstaccess' => $s('col_firstaccess'), 'lastaccess' => $s('col_lastaccess'),
            'certified' => $s('col_certified_on'), 'methods' => $s('col_methods'),
        ], ['progress', 'activities', 'grade']);
        [$esql, $eparams] = $this->enrol_restriction();
        $rows = $DB->get_records_sql("SELECT e.*, c.fullname, l.name AS linename, lc.edition
                FROM {local_ceduanalytics_enrolstate} e
                JOIN {course} c ON c.id = e.courseid
           LEFT JOIN {local_ceduanalytics_linecourse} lc ON lc.courseid = c.id
           LEFT JOIN {local_ceduanalytics_courseline} l ON l.id = lc.lineid
               WHERE e.userid = :uid $esql ORDER BY e.timeenrolled DESC", ['uid' => $this->user->id] + $eparams);
        foreach ($rows as $r) {
            $course = fmt::text($r->fullname);
            $line = $r->linename ? fmt::text($r->linename) . ($r->edition ? ' · ' . $r->edition : '') : '';
            $ds->add([
                'course' => $course, 'line' => $line, 'roles' => \local_ceduanalytics\local\names::roles($r->roles),
                'situation' => $r->isstudent ? $s('situation_' . $r->situation) : '',
                'progress' => fmt::percent($r->progress), 'activities' => $r->cmdone . '/' . $r->cmtotal,
                'grade' => $r->gradepct === null ? '—' : fmt::percent($r->gradepct),
                'enrolled' => fmt::date((int)$r->timeenrolled), 'firstaccess' => fmt::date((int)$r->firstaccess),
                'lastaccess' => fmt::date((int)$r->lastaccess), 'certified' => fmt::date((int)$r->timecertified),
                'methods' => $r->enrolmethods,
                '_html' => [
                    'course' => \local_ceduanalytics\local\coursestats::link((int)$r->courseid, $course),
                    'situation' => $r->isstudent ? indicators::situation_badge($r->situation) : '',
                ],
            ]);
        }
        $ds->emptytext = $s('st_noenrolments');
        return $ds;
    }
}
