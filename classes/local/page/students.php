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

use local_ceduanalytics\local\dataset;
use local_ceduanalytics\local\fmt;
use local_ceduanalytics\local\indicators;
use local_ceduanalytics\local\scope;
use local_ceduanalytics\local\snapshot;
use local_ceduanalytics\local\support as queue;
use local_ceduanalytics\local\teaching;

/**
 * Students overview: who they are, how many, and how they are doing.
 *
 * Two views: one row per student, or one row per enrolment. Situation chips filter the list.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class students extends base {
    /** @var string */
    protected $situation;
    /** @var string students|enrolments */
    protected $view;
    /** @var \stdClass[]|null Enrolment rows in scope, read once per request. */
    protected $rows = null;

    /**
     * Constructor.
     *
     * @param array $def
     * @param \local_ceduanalytics\local\filters $filters
     */
    public function __construct(array $def, \local_ceduanalytics\local\filters $filters) {
        parent::__construct($def, $filters);
        $situation = optional_param('situation', '', PARAM_ALPHA);
        $this->situation = in_array($situation, snapshot::SITUATIONS) ? $situation : '';
        // The teaching view opens on the enrolments (one row per student and course).
        $default = teaching::active() ? 'enrolments' : 'students';
        $this->view = optional_param('view', $default, PARAM_ALPHA) === 'enrolments' ? 'enrolments' : 'students';
    }

    /**
     * Page state kept in links.
     *
     * @return array
     */
    public function state_params(): array {
        $p = ['view' => $this->view];
        if ($this->situation !== '') {
            $p['situation'] = $this->situation;
        }
        return $p;
    }

    /**
     * Whether the page offers the bulk message or note (teaching view, one row per enrolment).
     *
     * @return bool
     */
    protected function canbulk(): bool {
        return teaching::active() && $this->view === 'enrolments';
    }

    /**
     * Bulk request from the form: only enrolments listed for the teacher; each one checked as Moodle checks it
     * (messaging privacy for messages, moodle/notes:manage in the course for notes).
     *
     * @return array [selection, keys, act, text, notestate, refused names]
     */
    protected function bulk_request(): array {
        global $CFG, $USER;
        $act = optional_param('act', 'message', PARAM_ALPHA) === 'note' ? 'note' : 'message';
        $text = trim(optional_param('text', '', PARAM_TEXT));
        $state = optional_param('notestate', 'public', PARAM_ALPHA) === 'draft' ? 'draft' : 'public';
        $listed = [];
        foreach ($this->rows() as $r) {
            $listed[$r->userid . '_' . $r->courseid] = true;
        }
        $keys = array_values(array_filter(
            array_unique(optional_param_array('sel', [], PARAM_ALPHANUMEXT)),
            fn($k) => isset($listed[$k])
        ));
        $selection = [];
        $okkeys = [];
        $refused = [];
        foreach (queue::parse_selection($keys) as $item) {
            $allowed = $act === 'note'
                ? !empty($CFG->enablenotes) && has_capability('moodle/notes:manage', \context_course::instance($item['courseid']))
                : \core_message\api::can_send_message($item['userid'], (int)$USER->id);
            if ($allowed) {
                $selection[] = $item;
                $okkeys[] = $item['userid'] . '_' . $item['courseid'];
            } else {
                $user = \core_user::get_user($item['userid']);
                $refused[$item['userid']] = $user ? fullname($user) : (string)$item['userid'];
            }
        }
        return [$selection, $okkeys, $act, $text, $state, array_values($refused)];
    }

    /**
     * Send the confirmed bulk message or note (mode=confirm).
     */
    public function process_actions(): void {
        if (!$this->canbulk() || optional_param('mode', '', PARAM_ALPHA) !== 'confirm' || !confirm_sesskey()) {
            return;
        }
        [$selection, , $act, $text, $state, $refused] = $this->bulk_request();
        $back = $this->url();
        $warn = \core\output\notification::NOTIFY_WARNING;
        if ($text === '') {
            redirect($back, get_string('sup_notext', 'local_ceduanalytics'), null, $warn);
        }
        if (!$selection && !$refused) {
            redirect($back, get_string('st_bulk_noselection', 'local_ceduanalytics'), null, $warn);
        }
        $r = ['sent' => 0, 'failed' => []];
        if ($selection) {
            $r = $act === 'note' ? queue::add_notes($selection, $text, $state) : queue::send_messages($selection, $text);
            snapshot::update_counters();
        }
        $msg = get_string($act === 'note' ? 'sup_notes_done' : 'sup_messages_done', 'local_ceduanalytics', $r['sent']);
        $failed = array_unique(array_merge($refused, $r['failed']));
        if ($failed) {
            $msg .= ' ' . get_string('st_bulk_refused', 'local_ceduanalytics', implode(', ', $failed));
        }
        redirect($back, $msg, null, $failed ? $warn : \core\output\notification::NOTIFY_SUCCESS);
    }

    /**
     * Preview of the bulk message or note (POST mode=preview).
     *
     * @return string HTML ('' when not previewing)
     */
    protected function preview(): string {
        if (!$this->canbulk() || optional_param('mode', '', PARAM_ALPHA) !== 'preview' || !confirm_sesskey()) {
            return '';
        }
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        [$selection, $keys, $act, $text, $notestate, $refused] = $this->bulk_request();
        $refusedtext = $refused ? $s('st_bulk_refused', implode(', ', $refused)) : '';
        if (!$selection || $text === '') {
            $why = $text === '' ? $s('sup_notext') : ($refused ? $refusedtext : $s('st_bulk_noselection'));
            return $this->empty_state('fa-circle-exclamation', $s('sup_preview'), $why);
        }
        $groups = queue::by_student($selection);
        $samples = [];
        foreach (array_slice($groups, 0, 3, true) as $g) {
            $samples[] = ['name' => fullname($g['user']),
                'text' => queue::fill($text, $g['user'], $act === 'note' ? [reset($g['courses'])] : $g['courses'], $g['end'])];
        }
        $recipients = [];
        foreach ($groups as $g) {
            $recipients[] = fullname($g['user']) . ' (' . implode(', ', array_map(
                fn($c) => fmt::text($c->fullname),
                $g['courses']
            )) . ')';
        }
        $hidden = [];
        foreach ($keys as $k) {
            $hidden[] = ['name' => 'sel[]', 'value' => $k];
        }
        $fields = ['act' => $act, 'text' => $text, 'notestate' => $notestate, 'mode' => 'confirm', 'sesskey' => sesskey()];
        foreach ($fields as $n => $v) {
            $hidden[] = ['name' => $n, 'value' => $v];
        }
        $count = $act === 'note' ? count($selection) : count($groups);
        return $this->render('support_preview', [
            'title' => $s(
                $act === 'note' ? 'sup_preview_note' : 'sup_preview_message',
                ['n' => fmt::int($count), 'students' => fmt::int(count($groups))]
            ),
            'isnote' => $act === 'note',
            'notestate' => $s('sup_notestate_' . $notestate),
            'samples' => $samples,
            'recipients' => implode('; ', $recipients),
            'refused' => $refusedtext,
            'hidden' => $hidden,
            'formaction' => $this->url()->out(false),
            'cancelurl' => $this->url()->out(false),
        ]);
    }

    /**
     * Template context of the bulk form.
     *
     * @return array
     */
    protected function bulk_context(): array {
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $default = ['inactive' => 'inactive', 'attention' => 'belowpace', 'notstarted' => 'neveraccessed'][$this->situation]
            ?? 'free';
        $templates = [];
        foreach (queue::TEMPLATES as $t) {
            $templates[] = ['id' => $t, 'label' => $s('tpl_' . $t), 'text' => $s('tpl_' . $t . '_text'),
                'selected' => $t === $default];
        }
        return [
            'preview' => $this->preview(),
            'formaction' => $this->url()->out(false),
            'sesskey' => sesskey(),
            'templates' => $templates,
            'placeholders' => array_map(
                fn($p) => ['code' => '{' . $p . '}', 'text' => $s('sup_ph_' . $p)],
                ['firstname', 'fullname', 'course', 'courseurl', 'enddate', 'sender']
            ),
        ];
    }

    /**
     * Datasets.
     *
     * @return array
     */
    public function datasets(): array {
        return [
            'students' => get_string('students_view_students', 'local_ceduanalytics'),
            'enrolments' => get_string('students_view_enrolments', 'local_ceduanalytics'),
        ];
    }

    /**
     * Enrolment rows in scope (all situations), with user and course data.
     *
     * @return \stdClass[]
     */
    protected function rows(): array {
        if ($this->rows !== null) {
            return $this->rows;
        }
        $scope = new scope($this->filters);
        return $this->rows = $scope->enrolments('e.*, c.fullname AS coursename, c.enddate AS courseend, u.firstname, u.lastname,
            u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename, u.email, u.lastaccess AS sitelastaccess,
            u.picture, u.imagealt,
            ua.uf, ua.ufsource, ua.segment, ua.institution, ua.city', '', [], 'u.firstname, u.lastname, c.fullname');
    }

    /**
     * Page body.
     *
     * @return string
     */
    public function content(): string {
        $rows = $this->rows();
        $counts = array_fill_keys(snapshot::SITUATIONS, 0);
        $users = [];
        foreach ($rows as $r) {
            $counts[$r->situation]++;
            $users[$r->userid] = true;
        }
        $chips = [['label' => get_string('all_female', 'local_ceduanalytics'), 'count' => fmt::int(count($rows)),
            'url' => $this->url(['situation' => ''])->out(false), 'active' => $this->situation === '', 'key' => 'all']];
        foreach (snapshot::SITUATIONS as $sit) {
            $chips[] = ['label' => get_string('situation_' . $sit, 'local_ceduanalytics'), 'count' => fmt::int($counts[$sit]),
                'url' => $this->url(['situation' => $sit])->out(false), 'active' => $this->situation === $sit, 'key' => $sit,
                'help' => get_string('situation_' . $sit . '_help', 'local_ceduanalytics')];
        }
        $ds = $this->get_dataset($this->view);
        return $this->render('students', [
            'chips' => $chips,
            'summary' => get_string('students_summary', 'local_ceduanalytics', ['students' => fmt::int(count($users)),
                'enrolments' => fmt::int(count($rows))]),
            'viewstudents' => $this->view === 'students',
            'urlstudents' => $this->url(['view' => 'students'])->out(false),
            'urlenrolments' => $this->url(['view' => 'enrolments'])->out(false),
            'table' => $ds->export_for_template(),
            'situationhelp' => $this->situation ? get_string('situation_' . $this->situation . '_help', 'local_ceduanalytics') : '',
            'canbulk' => $this->canbulk(),
            'bulk' => $this->canbulk() ? $this->bulk_context() : null,
        ]);
    }

    /**
     * Datasets.
     *
     * @param string $id
     * @return dataset|null
     */
    public function get_dataset(string $id): ?dataset {
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $rows = $this->rows();
        if ($this->situation !== '') {
            if ($id === 'students') {
                $keep = [];
                foreach ($rows as $r) {
                    if ($r->situation === $this->situation) {
                        $keep[$r->userid] = true;
                    }
                }
                $rows = array_filter($rows, fn($r) => isset($keep[$r->userid]));
            } else {
                $rows = array_filter($rows, fn($r) => $r->situation === $this->situation);
            }
        }

        if ($id === 'enrolments') {
            global $OUTPUT;
            $teaching = teaching::active();
            $bulk = $this->canbulk();
            $ds = new dataset('enrolments', $s('students_view_enrolments'), ($bulk ? ['select' => $s('select')] : []) + [
                'student' => $s('col_student'), 'email' => $s('col_email'), 'course' => $s('col_course'),
                'uf' => $s('col_uf'), 'segment' => $s('col_segment'), 'institution' => $s('col_institution'),
                'situation' => $s('col_situation'), 'progress' => $s('col_progress'), 'activities' => $s('col_activities'),
                'grade' => $s('col_grade'), 'enrolled' => $s('col_enrolled_on'), 'firstaccess' => $s('col_firstaccess'),
                'lastaccess' => $s('col_lastaccess'), 'certified' => $s('col_certified_on'), 'end' => $s('col_enrolend'),
            ], ['progress', 'activities', 'grade']);
            if ($bulk) {
                $ds->screenonly = ['select'];
            }
            if ($teaching) {
                $ds->exportonly = ['segment', 'institution'];
            } else {
                unset($ds->columns['uf'], $ds->columns['segment'], $ds->columns['institution']);
            }
            foreach ($rows as $r) {
                $name = fullname($r);
                $course = fmt::text($r->coursename);
                $r->id = $r->userid;
                $row = [
                    'student' => $name, 'email' => $r->email, 'course' => $course,
                    'uf' => (string)$r->uf, 'segment' => $r->segment ? $s('segment_' . $r->segment) : '',
                    'institution' => (string)$r->institution,
                    'situation' => $s('situation_' . $r->situation),
                    'progress' => fmt::percent($r->progress),
                    'activities' => $r->cmdone . '/' . $r->cmtotal,
                    'grade' => $r->gradepct === null ? '—' : fmt::percent($r->gradepct),
                    'enrolled' => fmt::date((int)$r->timeenrolled),
                    'firstaccess' => fmt::date((int)$r->firstaccess),
                    'lastaccess' => fmt::date((int)$r->lastaccess),
                    'certified' => fmt::date((int)$r->timecertified),
                    'end' => $r->timeend ? fmt::date((int)$r->timeend) : $s('noenddate'),
                    '_html' => [
                        'student' => ($teaching ? $OUTPUT->user_picture($r, ['size' => 30, 'link' => false,
                            'class' => 'cea-avatar-sm']) . ' ' : '') . indicators::student_link($r->userid, $name),
                        'uf' => indicators::uf_html($r->uf, $r->ufsource),
                        'course' => \local_ceduanalytics\local\coursestats::link(
                            (int)$r->courseid,
                            $course,
                            $this->filters->params()
                        ),
                        'situation' => indicators::situation_badge($r->situation),
                        'progress' => $this->progress_html((float)$r->progress),
                        'lastaccess' => \html_writer::span(
                            fmt::date((int)$r->lastaccess),
                            '',
                            ['title' => fmt::ago((int)$r->lastaccess)]
                        ),
                    ],
                ];
                if ($bulk) {
                    $row['select'] = '';
                    $row['_html']['select'] = \html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'sel[]',
                        'value' => $r->userid . '_' . $r->courseid, 'form' => 'cea-bulk-form', 'class' => 'cea-sel',
                        'data-region' => 'cea-sel', 'aria-label' => $s('select_student', $name . ' — ' . $course)]);
                }
                $ds->add($row);
            }
            $ds->emptytext = $s('empty_students');
            return $ds;
        }

        if ($id === 'students') {
            $byuser = [];
            foreach ($rows as $r) {
                if (!isset($byuser[$r->userid])) {
                    $byuser[$r->userid] = ['r' => $r, 'courses' => 0, 'progress' => 0.0, 'certs' => 0, 'last' => 0,
                        'situations' => []];
                }
                $u = &$byuser[$r->userid];
                $u['courses']++;
                $u['progress'] += (float)$r->progress;
                $u['certs'] += $r->timecertified ? 1 : 0;
                $u['last'] = max($u['last'], (int)$r->lastaccess);
                $u['situations'][$r->situation] = ($u['situations'][$r->situation] ?? 0) + 1;
                unset($u);
            }
            $ds = new dataset('students', $s('students_view_students'), [
                'student' => $s('col_student'), 'email' => $s('col_email'), 'uf' => $s('col_uf'), 'city' => $s('col_city'),
                'segment' => $s('col_segment'), 'institution' => $s('col_institution'), 'courses' => $s('col_courses'),
                'situations' => $s('col_situations'), 'progress' => $s('col_avgprogress'), 'certs' => $s('col_certified'),
                'lastaccess' => $s('col_lastaccess'),
            ], ['courses', 'progress', 'certs']);
            foreach ($byuser as $uid => $u) {
                $r = $u['r'];
                $name = fullname($r);
                $sits = [];
                $sitshtml = [];
                foreach (snapshot::SITUATIONS as $sit) {
                    if (!empty($u['situations'][$sit])) {
                        $label = $s('situation_' . $sit) . ($u['situations'][$sit] > 1 ? ' ×' . $u['situations'][$sit] : '');
                        $sits[] = $label;
                        $sitshtml[] = \html_writer::span(s($label), 'cea-badge cea-sit cea-sit-' . $sit);
                    }
                }
                $avg = $u['progress'] / $u['courses'];
                $ds->add([
                    'student' => $name, 'email' => $r->email,
                    'uf' => $r->uf ? $r->uf . ($r->ufsource !== 'declared' ? ' (' . $s('ufsource_' . $r->ufsource) . ')' : '') : '',
                    'city' => (string)$r->city,
                    'segment' => $r->segment ? $s('segment_' . $r->segment) : '',
                    'institution' => (string)$r->institution, 'courses' => $u['courses'], 'situations' => implode(', ', $sits),
                    'progress' => fmt::percent($avg), 'certs' => $u['certs'], 'lastaccess' => fmt::date($u['last']),
                    '_html' => [
                        'student' => indicators::student_link($uid, $name),
                        'uf' => indicators::uf_html($r->uf, $r->ufsource),
                        'situations' => implode(' ', $sitshtml),
                        'progress' => $this->progress_html($avg),
                        'lastaccess' => \html_writer::span(fmt::date($u['last']), '', ['title' => fmt::ago($u['last'])]),
                    ],
                ]);
            }
            $ds->emptytext = $s('empty_students');
            return $ds;
        }
        return null;
    }

    /**
     * Progress bar HTML.
     *
     * @param float $pct
     * @return string
     */
    protected function progress_html(float $pct): string {
        return \html_writer::span(
            \html_writer::span('', 'cea-progress-fill', ['style' => 'width: ' . min(100, max(0, $pct)) . '%']),
            'cea-progress',
            ['aria-hidden' => 'true']
        ) . ' ' . fmt::percent($pct);
    }
}
