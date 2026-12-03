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
 * Actions on one user from the profile pages: private message, suspend, reactivate and delete.
 *
 * Messages go through the Message API (private conversation), so they reach the Moodle inbox and the
 * usual notifications. Suspend and delete follow admin/user.php: the same capabilities and the same
 * protections (never yourself, a site administrator or the guest).
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class useractions {
    /** @var string Anchor of the message form. */
    const MESSAGE_ANCHOR = 'cea-message';

    /** @var string Anchor of the management bar. */
    const MANAGE_ANCHOR = 'cea-manage';

    /**
     * Send a private message from the current user (Message API, one-to-one conversation).
     *
     * @param int $touserid
     * @param string $text Plain text
     * @throws \moodle_exception
     */
    public static function send_message(int $touserid, string $text): void {
        global $USER;
        if ($touserid === (int)$USER->id) {
            throw new \moodle_exception('cannotmessageself', 'local_ceduanalytics');
        }
        $convid = \core_message\api::get_conversation_between_users([$USER->id, $touserid]);
        if (!$convid) {
            $convid = \core_message\api::create_conversation(
                \core_message\api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL,
                [$USER->id, $touserid]
            )->id;
        }
        self::send_to_conversation((int)$convid, $text);
    }

    /**
     * Send a message from the current user to a conversation they are in.
     *
     * A notice raised while the message is delivered (for example, e-mail disabled by $CFG->noemailever, turned into an
     * exception by the debugging handler) comes after the message is saved, so it only counts as a failure when nothing
     * was saved.
     *
     * @param int $convid
     * @param string $text Plain text
     * @throws \Throwable when the message was not saved
     */
    public static function send_to_conversation(int $convid, string $text): void {
        global $DB, $USER;
        $sql = 'SELECT MAX(id) FROM {messages} WHERE conversationid = :conv AND useridfrom = :me';
        $params = ['conv' => $convid, 'me' => $USER->id];
        $before = (int)$DB->get_field_sql($sql, $params);
        try {
            \core_message\api::send_message_to_conversation($USER->id, $convid, $text, FORMAT_MOODLE);
        } catch (\Throwable $ex) {
            if ((int)$DB->get_field_sql($sql, $params) <= $before) {
                throw $ex;
            }
        }
    }

    /**
     * Whether the current user may write to this user from the dashboard.
     *
     * @param \stdClass $user
     * @return bool
     */
    public static function can_message(\stdClass $user): bool {
        global $USER, $CFG;
        if (empty($CFG->messaging) || (int)$user->id === (int)$USER->id || isguestuser($user) || !empty($user->deleted)) {
            return false;
        }
        // Teaching view: a teacher writes to the students of their courses and groups. Elsewhere, the contact capability.
        $allowed = teaching::active()
            ? teaching::sees_student((int)$user->id)
            : has_capability('local/ceduanalytics:contactstudents', \context_system::instance());
        // The recipient's messaging privacy and blocks, as the Moodle messenger checks them.
        return $allowed && \core_message\api::can_send_message((int)$user->id, (int)$USER->id);
    }

    /**
     * Why the user is protected from suspension and deletion ('' when not protected).
     *
     * @param \stdClass $user
     * @return string String key
     */
    protected static function protection(\stdClass $user): string {
        global $USER;
        if ((int)$user->id === (int)$USER->id) {
            return 'mg_protected_self';
        }
        if (isguestuser($user)) {
            return 'mg_protected_guest';
        }
        if (is_siteadmin($user)) {
            return 'mg_protected_admin';
        }
        return '';
    }

    /**
     * What the current user may do with this user.
     *
     * @param \stdClass $user
     * @return array ['canedit', 'cansuspend', 'candelete', 'protected' => reason text or '']
     */
    public static function permissions(\stdClass $user): array {
        $context = \context_system::instance();
        $protected = self::protection($user);
        $canupdate = has_capability('moodle/user:update', $context);
        return [
            'canedit' => $canupdate && !isguestuser($user),
            'cansuspend' => $canupdate && $protected === '',
            'candelete' => has_capability('moodle/user:delete', $context) && $protected === '',
            'protected' => $protected === '' ? '' : get_string($protected, 'local_ceduanalytics'),
        ];
    }

    /**
     * Template context of the message form.
     *
     * @param \stdClass $user Recipient
     * @param \moodle_url $action Page URL
     * @return array
     */
    public static function message_form(\stdClass $user, \moodle_url $action): array {
        $status = optional_param('ceamsg', '', PARAM_ALPHA);
        $levels = ['sent' => 'success', 'failed' => 'danger', 'cannot' => 'warning', 'notext' => 'warning'];
        return [
            'hasstatus' => isset($levels[$status]),
            'statuslevel' => $levels[$status] ?? '',
            'statustext' => isset($levels[$status]) ? get_string('msg_' . $status, 'local_ceduanalytics', fullname($user)) : '',
            'anchor' => self::MESSAGE_ANCHOR,
            'action' => $action->out(false),
            'sesskey' => sesskey(),
            'recipient' => fullname($user),
            'canmessage' => self::can_message($user),
            'messengerurl' => (new \moodle_url('/message/index.php', ['id' => $user->id]))->out(false),
        ];
    }

    /**
     * Template context of the management bar of a team member.
     *
     * @param \stdClass $user
     * @param \moodle_url $action Page URL
     * @param string $teamurl
     * @return array
     */
    public static function manage_bar(\stdClass $user, \moodle_url $action, string $teamurl): array {
        $p = self::permissions($user);
        return $p + [
            'anchor' => self::MANAGE_ANCHOR,
            'action' => $action->out(false),
            'sesskey' => sesskey(),
            'teamurl' => $teamurl,
            'profileurl' => (new \moodle_url('/user/profile.php', ['id' => $user->id]))->out(false),
            'editurl' => (new \moodle_url('/user/editadvanced.php', ['id' => $user->id, 'course' => SITEID]))->out(false),
            'suspended' => !empty($user->suspended),
            'username' => $user->username,
            'fullname' => fullname($user),
            'hasprotected' => $p['protected'] !== '',
        ];
    }

    /**
     * Handle the POST actions of a profile page. Redirects when an action was sent.
     *
     * @param \stdClass $user The user of the profile
     * @param \moodle_url $back Page URL
     * @param \moodle_url $afterdelete Where to go after deleting
     * @param string[] $allowed Actions this page offers
     */
    public static function process(
        \stdClass $user,
        \moodle_url $back,
        \moodle_url $afterdelete,
        array $allowed = ['message', 'suspend', 'unsuspend', 'delete']
    ): void {
        global $CFG, $DB;
        $action = optional_param('ceauseraction', '', PARAM_ALPHA);
        if (!in_array($action, $allowed, true) || !confirm_sesskey()) {
            return;
        }
        $context = \context_system::instance();
        $ok = \core\output\notification::NOTIFY_SUCCESS;
        $warn = \core\output\notification::NOTIFY_WARNING;
        $s = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $name = fullname($user);

        if ($action === 'message') {
            // The result is shown inside the form (the page opens on it), not at the top of the page.
            $status = 'sent';
            $text = trim(optional_param('text', '', PARAM_TEXT));
            if (!self::can_message($user)) {
                $status = 'cannot';
            } else if ($text === '') {
                $status = 'notext';
            } else {
                try {
                    self::send_message((int)$user->id, $text);
                } catch (\Throwable $ex) {
                    $status = 'failed';
                }
            }
            redirect(new \moodle_url($back, ['ceamsg' => $status], self::MESSAGE_ANCHOR));
        }

        $p = self::permissions($user);
        $mgback = new \moodle_url($back, [], self::MANAGE_ANCHOR);
        if ($action === 'suspend' || $action === 'unsuspend') {
            require_capability('moodle/user:update', $context);
            if (!$p['cansuspend']) {
                redirect($mgback, $p['protected'], null, $warn);
            }
            require_once($CFG->dirroot . '/user/lib.php');
            $user->suspended = $action === 'suspend' ? 1 : 0;
            if ($user->suspended) {
                // Force logout, as admin/user.php does.
                \core\session\manager::destroy_user_sessions($user->id);
            }
            user_update_user($user, false);
            redirect($mgback, $s($action === 'suspend' ? 'mg_suspended' : 'mg_unsuspended', $name), null, $ok);
        }

        if ($action === 'delete') {
            require_capability('moodle/user:delete', $context);
            if (!$p['candelete']) {
                redirect($mgback, $p['protected'], null, $warn);
            }
            $typed = trim(optional_param('confirmusername', '', PARAM_RAW));
            if ($typed !== $user->username) {
                redirect($mgback, $s('mg_delete_mismatch'), null, $warn);
            }
            $fresh = $DB->get_record('user', ['id' => $user->id, 'deleted' => 0], '*', MUST_EXIST);
            if (!delete_user($fresh)) {
                redirect($mgback, $s('mg_delete_failed', $name), null, \core\output\notification::NOTIFY_ERROR);
            }
            redirect($afterdelete, $s('mg_deleted', $name), null, $ok);
        }
    }
}
