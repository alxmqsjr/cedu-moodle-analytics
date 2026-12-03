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

use local_ceduanalytics\local\fmt;
use local_ceduanalytics\local\navigation;
use local_ceduanalytics\local\scope;
use local_ceduanalytics\local\teaching;

/**
 * Teaching view, Communication: the teacher's own conversations (Message API) and the notes (core_notes) about
 * the students of their courses.
 *
 * Only what Moodle already shows to the teacher: their own conversations, and the notes their capabilities let them
 * see (their drafts, course notes and site notes). New notes are saved with note_save(), as notes/edit.php does.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class communication extends base {
    /** @var int Conversations listed. */
    const CONVERSATIONS = 50;

    /** @var int Last messages shown per conversation. */
    const RECENT = 3;

    /** @var int Notes listed. */
    const NOTES = 100;

    /** @var string Current tab: conversations or notes. */
    protected $tab;

    /**
     * Constructor.
     *
     * @param array $def
     * @param \local_ceduanalytics\local\filters $filters
     */
    public function __construct(array $def, \local_ceduanalytics\local\filters $filters) {
        parent::__construct($def, $filters);
        $this->tab = optional_param('tab', 'conversations', PARAM_ALPHA) === 'notes' ? 'notes' : 'conversations';
    }

    /**
     * Parameters that identify the page state.
     *
     * @return array
     */
    public function state_params(): array {
        $p = parent::state_params();
        if ($this->tab === 'notes') {
            $p['tab'] = 'notes';
            foreach (['noteuser' => PARAM_INT, 'notestate' => PARAM_ALPHA] as $k => $type) {
                $v = optional_param($k, $type === PARAM_INT ? 0 : '', $type);
                if ($v) {
                    $p[$k] = $v;
                }
            }
        }
        return $p;
    }

    /**
     * Whether notes are enabled on the site.
     *
     * @return bool
     */
    protected static function notes_enabled(): bool {
        global $CFG;
        require_once($CFG->dirroot . '/notes/lib.php');
        return !empty($CFG->enablenotes);
    }

    /**
     * Save a quick note (before any output; redirects).
     */
    public function process_actions(): void {
        if (optional_param('ceaconvaction', '', PARAM_ALPHA) === 'reply' && confirm_sesskey()) {
            $this->reply();
        }
        if (optional_param('ceanoteaction', '', PARAM_ALPHA) !== 'add' || !confirm_sesskey() || !self::notes_enabled()) {
            return;
        }
        $back = $this->url(['tab' => 'notes']);
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $courseid = required_param('notecourse', PARAM_INT);
        $userid = required_param('noteuser', PARAM_INT);
        $state = optional_param('notepublish', NOTES_STATE_PUBLIC, PARAM_ALPHA);
        $content = trim(optional_param('notecontent', '', PARAM_TEXT));
        $warn = \core\output\notification::NOTIFY_WARNING;
        if (!in_array($courseid, teaching::course_ids(), true) || !teaching::sees_student($userid)) {
            redirect($back, $s('cm_note_cannot'), null, $warn);
        }
        require_capability('moodle/notes:manage', \context_course::instance($courseid));
        if (!is_enrolled(\context_course::instance($courseid), $userid)) {
            redirect($back, $s('cm_note_notenrolled'), null, $warn);
        }
        if ($content === '') {
            redirect($back, $s('cm_note_empty'), null, $warn);
        }
        if (!in_array($state, [NOTES_STATE_DRAFT, NOTES_STATE_PUBLIC, NOTES_STATE_SITE], true)) {
            $state = NOTES_STATE_PUBLIC;
        }
        if ($state === NOTES_STATE_SITE && !has_capability('moodle/notes:manage', \context_system::instance())) {
            $state = NOTES_STATE_PUBLIC;
        }
        $note = (object)['courseid' => $courseid, 'userid' => $userid, 'content' => $content, 'format' => FORMAT_PLAIN,
            'publishstate' => $state];
        if (!note_save($note)) {
            redirect($back, $s('cm_note_failed'), null, \core\output\notification::NOTIFY_ERROR);
        }
        redirect(
            new \moodle_url($back, ['noteuser' => $userid]),
            $s('cm_note_saved', fullname(\core_user::get_user($userid))),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    /**
     * Reply to one of the teacher's conversations from the panel (Message API, as in the messenger). Redirects.
     */
    protected function reply(): void {
        global $USER;
        $convid = required_param('convid', PARAM_INT);
        $text = trim(optional_param('text', '', PARAM_TEXT));
        $back = new \moodle_url($this->url(), [], 'cea-conv-' . $convid);
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $warn = \core\output\notification::NOTIFY_WARNING;
        if (
            !\core_message\api::is_user_in_conversation($USER->id, $convid)
                || !\core_message\api::can_send_message_to_conversation($USER->id, $convid)
        ) {
            redirect($back, $s('cm_reply_cannot'), null, $warn);
        }
        if ($text === '') {
            redirect($back, $s('cm_reply_empty'), null, $warn);
        }
        try {
            \local_ceduanalytics\local\useractions::send_to_conversation($convid, $text);
        } catch (\Throwable $ex) {
            redirect($back, $s('cm_reply_failed'), null, \core\output\notification::NOTIFY_ERROR);
        }
        // Replying means the conversation was read, as in the messenger.
        \core_message\api::mark_all_messages_as_read($USER->id, $convid);
        redirect($back, $s('cm_reply_sent'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    /**
     * Whether a user belongs to the platform administration (site administrator or the whole-platform dashboard).
     *
     * @param int $userid
     * @return bool
     */
    public static function is_admin_user(int $userid): bool {
        return is_siteadmin($userid)
            || has_capability('local/ceduanalytics:view', \context_system::instance(), $userid);
    }

    /**
     * Unread individual conversations with someone from the administration.
     *
     * @return int
     */
    public static function admin_unread(): int {
        global $USER;
        $n = 0;
        $convs = \core_message\api::get_conversations(
            $USER->id,
            0,
            self::CONVERSATIONS,
            \core_message\api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL,
            null,
            false
        );
        foreach ($convs as $c) {
            $other = $c->members ? reset($c->members) : null;
            if ($other && $c->unreadcount && self::is_admin_user((int)$other->id)) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * The teacher's individual conversations, unread first, with the last messages and a reply form.
     *
     * @return array[]
     */
    protected function conversations(): array {
        global $USER;
        $convs = \core_message\api::get_conversations(
            $USER->id,
            0,
            self::CONVERSATIONS,
            \core_message\api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL
        );
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $out = [];
        foreach ($convs as $c) {
            $other = $c->members ? reset($c->members) : null;
            if (!$other) {
                continue;
            }
            $student = teaching::sees_student((int)$other->id);
            $admin = !$student && self::is_admin_user((int)$other->id);
            $recent = \core_message\api::get_conversation_messages($USER->id, $c->id, 0, self::RECENT, 'timecreated DESC');
            $messages = [];
            foreach (array_reverse($recent['messages'] ?? []) as $m) {
                $mine = (int)$m->useridfrom === (int)$USER->id;
                $messages[] = [
                    'author' => $mine ? $s('cm_you_name') : $other->fullname,
                    'mine' => $mine,
                    'text' => shorten_text(fmt::plain($m->text), 600),
                    'time' => fmt::datetime((int)$m->timecreated),
                ];
            }
            $last = $c->messages ? reset($c->messages) : null;
            $out[] = [
                'id' => (int)$c->id,
                'name' => $other->fullname,
                'picture' => $other->profileimageurlsmall ?? '',
                'student' => $student,
                'admin' => $admin,
                'other' => !$student && !$admin,
                'profileurl' => $student ? navigation::url('student', ['id' => $other->id])->out(false) : '',
                'messages' => $messages,
                'more' => !empty($recent['messages']) && count($recent['messages']) >= self::RECENT,
                'time' => $last ? fmt::ago((int)$last->timecreated) : '',
                'unread' => (int)$c->unreadcount,
                'hasunread' => !empty($c->unreadcount),
                'canreply' => \core_message\api::can_send_message_to_conversation($USER->id, $c->id),
                'url' => (new \moodle_url('/message/index.php', ['convid' => $c->id]))->out(false),
            ];
        }
        // Unread first; then the administration, then the rest (the API already sorts by the last message).
        usort($out, fn($a, $b) => [(int)$b['hasunread'], (int)$b['admin']] <=> [(int)$a['hasunread'], (int)$a['admin']]);
        return $out;
    }

    /**
     * Students the teacher sees, for the note filter and form.
     *
     * @return array userid => name
     */
    protected function students(): array {
        $out = [];
        $rows = (new scope($this->filters))->enrolments(
            'e.id, u.id AS userid, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename,
             u.alternatename',
            '',
            [],
            'u.firstname, u.lastname',
            false
        );
        foreach ($rows as $r) {
            $r->id = $r->userid;
            $out[$r->userid] = fullname($r);
        }
        return $out;
    }

    /**
     * Notes about the students of the teacher's courses that Moodle shows to the teacher.
     *
     * @param int $userid Student filter (0 = all)
     * @param string $state Publish state filter ('' = all)
     * @return array[]
     */
    protected function notes(int $userid, string $state): array {
        global $DB, $USER;
        $courseids = (new scope($this->filters))->course_ids() ?? [];
        $viewable = array_values(array_filter(
            $courseids,
            fn($cid) => has_capability('moodle/notes:view', \context_course::instance($cid))
        ));
        if (!$viewable) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($viewable, SQL_PARAMS_NAMED);
        [$tsql, $tparams] = teaching::restrict_sql('p.courseid', 'p.userid');
        $where = "p.module = 'notes' AND p.courseid $insql AND (p.publishstate IN ('public', 'site')
                  OR (p.publishstate = 'draft' AND p.usermodified = :me))" . ($tsql ? " AND $tsql" : '');
        $params += $tparams + ['me' => $USER->id];
        if ($userid) {
            $where .= ' AND p.userid = :uid';
            $params['uid'] = $userid;
        }
        if (in_array($state, [NOTES_STATE_DRAFT, NOTES_STATE_PUBLIC, NOTES_STATE_SITE], true)) {
            $where .= ' AND p.publishstate = :state';
            $params['state'] = $state;
        }
        $author = \core_user\fields::for_name()->get_sql('a', false, 'author_', '', false)->selects;
        $student = \core_user\fields::for_name()->get_sql('u', false, 'student_', '', false)->selects;
        $rows = $DB->get_records_sql("
            SELECT p.id, p.courseid, p.userid, p.usermodified, p.content, p.format, p.publishstate, p.lastmodified,
                   c.fullname AS coursename, $author, $student
              FROM {post} p
              JOIN {course} c ON c.id = p.courseid
              JOIN {user} u ON u.id = p.userid
              JOIN {user} a ON a.id = p.usermodified
             WHERE $where
          ORDER BY p.lastmodified DESC", $params, 0, self::NOTES);
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $out = [];
        foreach ($rows as $r) {
            $ctx = \context_course::instance($r->courseid);
            $out[] = [
                'student' => fullname(\user_picture::unalias($r, null, 'userid', 'student_')),
                'studenturl' => navigation::url('student', ['id' => $r->userid])->out(false),
                'author' => fullname(\user_picture::unalias($r, null, 'usermodified', 'author_')),
                'mine' => (int)$r->usermodified === (int)$USER->id,
                'course' => format_string($r->coursename, true, ['context' => $ctx]),
                'content' => format_text($r->content, $r->format, ['context' => $ctx]),
                'state' => $s('cm_state_' . $r->publishstate),
                'statekey' => $r->publishstate,
                'time' => fmt::datetime((int)$r->lastmodified),
                'editurl' => (int)$r->usermodified === (int)$USER->id
                    && has_capability('moodle/notes:manage', $ctx)
                    ? (new \moodle_url('/notes/edit.php', ['id' => $r->id]))->out(false) : '',
            ];
        }
        return $out;
    }

    /**
     * Page body.
     *
     * @return string
     */
    public function content(): string {
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $unread = \core_message\api::count_unread_conversations();
        $tabs = [
            ['label' => $s('cm_tab_conversations') . ($unread ? ' (' . fmt::int($unread) . ')' : ''),
                'url' => $this->url(['tab' => ''])->out(false), 'active' => $this->tab === 'conversations'],
        ];
        if (self::notes_enabled()) {
            $tabs[] = ['label' => $s('cm_tab_notes'), 'url' => $this->url(['tab' => 'notes'])->out(false),
                'active' => $this->tab === 'notes'];
        }
        $ctx = ['tabs' => $tabs, 'isconversations' => $this->tab === 'conversations', 'isnotes' => false,
            'messengerurl' => (new \moodle_url('/message/index.php'))->out(false)];

        if ($this->tab === 'conversations' || !self::notes_enabled()) {
            $convs = $this->conversations();
            $ctx['isconversations'] = true;
            $ctx['replyaction'] = $this->url()->out(false);
            $ctx['sesskey'] = sesskey();
            $ctx['conversations'] = $convs;
            $ctx['hasconversations'] = !empty($convs);
            $ctx['noconversations'] = $this->empty_state(
                'fa-comments',
                $s('cm_noconversations'),
                $s('cm_noconversations_text')
            );
            return $this->render('communication', $ctx);
        }

        $userid = optional_param('noteuser', 0, PARAM_INT);
        $state = optional_param('notestate', '', PARAM_ALPHA);
        $students = $this->students();
        if ($userid && !isset($students[$userid])) {
            $userid = 0;
        }
        $studentopts = [];
        foreach ($students as $id => $name) {
            $studentopts[] = ['value' => $id, 'label' => $name, 'selected' => $id === $userid];
        }
        $stateopts = [];
        foreach ([NOTES_STATE_DRAFT, NOTES_STATE_PUBLIC, NOTES_STATE_SITE] as $st) {
            $stateopts[] = ['value' => $st, 'label' => $s('cm_state_' . $st), 'selected' => $st === $state];
        }
        $courseopts = [];
        $scope = new scope($this->filters);
        foreach ($scope->course_ids() ?? [] as $cid) {
            if (has_capability('moodle/notes:manage', \context_course::instance($cid))) {
                $courseopts[] = ['value' => $cid, 'label' => format_string(get_course($cid)->fullname)];
            }
        }
        $notes = $this->notes($userid, $state);
        $ctx['isconversations'] = false;
        $ctx['isnotes'] = true;
        $ctx['notes'] = $notes;
        $ctx['hasnotes'] = !empty($notes);
        $ctx['nonotes'] = $this->empty_state('fa-note-sticky', $s('cm_nonotes'), $s('cm_nonotes_text'));
        $ctx['filter'] = ['action' => $this->url(['tab' => 'notes', 'noteuser' => '', 'notestate' => ''])->out_omit_querystring(),
            'hidden' => $this->hidden_params(), 'students' => $studentopts, 'states' => $stateopts];
        $ctx['form'] = $courseopts ? ['action' => $this->url(['tab' => 'notes'])->out(false), 'sesskey' => sesskey(),
            'courses' => $courseopts, 'students' => $studentopts,
            'sitestate' => has_capability('moodle/notes:manage', \context_system::instance())] : null;
        return $this->render('communication', $ctx);
    }

    /**
     * Hidden fields that keep the page and filters in the notes filter form.
     *
     * @return array[]
     */
    protected function hidden_params(): array {
        $out = [];
        foreach ($this->url(['tab' => 'notes'])->params() as $k => $v) {
            if (!in_array($k, ['noteuser', 'notestate'], true)) {
                $out[] = ['name' => $k, 'value' => $v];
            }
        }
        return $out;
    }
}
