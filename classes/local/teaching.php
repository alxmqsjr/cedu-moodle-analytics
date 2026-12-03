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
 * Teaching view: what a teacher sees of the dashboard.
 *
 * The courses come from the capability local/ceduanalytics:viewteaching held through a role in the course
 * (by default the teacher roles), never from the administrator bypass. In courses with separate groups, a
 * teacher without moodle/site:accessallgroups only sees the students of their own groups.
 *
 * The view is active for anyone without the whole-platform capability (view) who has teaching courses, and
 * for administrators who also teach and switched to it (user preference).
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class teaching {
    /** @var string User preference with the view chosen by administrators who also teach. */
    const PREF = 'local_ceduanalytics_mode';

    /** @var string URL parameter that switches the view. */
    const PARAM = 'ceamode';

    /** @var array Per-user cache: userid => ['courses' => int[], 'groups' => [courseid => int[]], 'active' => bool]. */
    protected static $cache = [];

    /**
     * Clear the per-request cache (tests, after a switch).
     */
    public static function reset(): void {
        self::$cache = [];
    }

    /**
     * Current user id.
     *
     * @return int
     */
    protected static function uid(): int {
        global $USER;
        return (int)($USER->id ?? 0);
    }

    /**
     * Whether the current user has the whole-platform dashboard.
     *
     * @return bool
     */
    public static function is_admin(): bool {
        return has_capability('local/ceduanalytics:view', \context_system::instance());
    }

    /**
     * Courses where the current user has the teaching view (through a course role).
     *
     * @return int[]
     */
    public static function course_ids(): array {
        $uid = self::uid();
        if (!isset(self::$cache[$uid]['courses'])) {
            $ids = [];
            if ($uid && !isguestuser()) {
                $courses = get_user_capability_course('local/ceduanalytics:viewteaching', $uid, false, '', 'id') ?: [];
                foreach ($courses as $c) {
                    if ((int)$c->id !== SITEID) {
                        $ids[] = (int)$c->id;
                    }
                }
            }
            self::$cache[$uid]['courses'] = $ids;
        }
        return self::$cache[$uid]['courses'];
    }

    /**
     * Whether the current user teaches at least one course with the teaching view.
     *
     * @return bool
     */
    public static function available(): bool {
        return (bool)self::course_ids();
    }

    /**
     * Whether the teaching view is active for the current user.
     *
     * @return bool
     */
    public static function active(): bool {
        $uid = self::uid();
        if (!isset(self::$cache[$uid]['active'])) {
            if (!self::available()) {
                $active = false;
            } else if (!self::is_admin()) {
                $active = true;
            } else {
                $active = get_user_preferences(self::PREF, 'admin') === 'teaching';
            }
            self::$cache[$uid]['active'] = $active;
        }
        return self::$cache[$uid]['active'];
    }

    /**
     * Switch between the whole-platform and the teaching view (only for administrators who also teach).
     *
     * @param string $mode admin|teaching
     */
    public static function switch_to(string $mode): void {
        if (!self::is_admin() || !self::available() || !in_array($mode, ['admin', 'teaching'], true)) {
            return;
        }
        set_user_preference(self::PREF, $mode);
        self::reset();
    }

    /**
     * Stop unless the user may open the dashboard (whole platform or teaching view).
     */
    public static function require_access(): void {
        if (!self::is_admin() && !self::available()) {
            require_capability('local/ceduanalytics:view', \context_system::instance());
        }
    }

    /**
     * Whether the current user may export lists of the current view.
     *
     * @return bool
     */
    public static function can_export(): bool {
        return self::active() || has_capability('local/ceduanalytics:export', \context_system::instance());
    }

    /**
     * Groups that limit what the current user sees: courses in separate groups mode where the user cannot
     * access all groups, with the ids of the user's own groups there (an empty list means no student).
     *
     * @return array courseid => int[] group ids
     */
    public static function groups(): array {
        global $DB;
        $uid = self::uid();
        if (!isset(self::$cache[$uid]['groups'])) {
            $out = [];
            $courseids = self::course_ids();
            if ($courseids) {
                [$insql, $params] = $DB->get_in_or_equal($courseids);
                $separate = $DB->get_fieldset_select(
                    'course',
                    'id',
                    "id $insql AND groupmode = ?",
                    array_merge($params, [SEPARATEGROUPS])
                );
                foreach ($separate as $cid) {
                    $context = \context_course::instance((int)$cid);
                    if (has_capability('moodle/site:accessallgroups', $context)) {
                        continue;
                    }
                    $out[(int)$cid] = array_map('intval', array_keys(groups_get_all_groups((int)$cid, $uid, 0, 'g.id')));
                }
            }
            self::$cache[$uid]['groups'] = $out;
        }
        return self::$cache[$uid]['groups'];
    }

    /**
     * Whether a group event or member is visible to the current user in a course.
     *
     * @param int $courseid
     * @param int $groupid
     * @return bool
     */
    public static function group_visible(int $courseid, int $groupid): bool {
        if (!self::active() || !$groupid) {
            return true;
        }
        $groups = self::groups();
        return !isset($groups[$courseid]) || in_array($groupid, $groups[$courseid], true);
    }

    /**
     * SQL that keeps only the courses and students the current user sees in the teaching view.
     *
     * @param string $coursefield Column with the course id
     * @param string $userfield Column with the student id
     * @return array [sql, params]; ['', []] when the teaching view is not active
     */
    public static function restrict_sql(string $coursefield, string $userfield): array {
        global $DB;
        if (!self::active()) {
            return ['', []];
        }
        static $n = 0;
        $n++;
        $courseids = self::course_ids();
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'tc' . $n . '_');
        $where = ["$coursefield $insql"];
        $groups = self::groups();
        if ($groups) {
            // Courses outside separate groups mode are not limited by group.
            [$sepsql, $sepparams] = $DB->get_in_or_equal(array_keys($groups), SQL_PARAMS_NAMED, 'ts' . $n . '_', false);
            $params += $sepparams;
            $mygroups = array_merge([], ...array_values($groups));
            if ($mygroups) {
                [$gsql, $gparams] = $DB->get_in_or_equal($mygroups, SQL_PARAMS_NAMED, 'tg' . $n . '_');
                $params += $gparams;
                $where[] = "($coursefield $sepsql OR EXISTS (SELECT 1 FROM {groups_members} tgm
                    JOIN {groups} tgr ON tgr.id = tgm.groupid
                    WHERE tgm.userid = $userfield AND tgr.courseid = $coursefield AND tgm.groupid $gsql))";
            } else {
                $where[] = "$coursefield $sepsql";
            }
        }
        return [implode(' AND ', $where), $params];
    }

    /**
     * Whether the current user sees this student in the teaching view (any of their courses and groups).
     *
     * @param int $userid
     * @return bool
     */
    public static function sees_student(int $userid): bool {
        global $DB;
        if (!self::active()) {
            return true;
        }
        [$sql, $params] = self::restrict_sql('e.courseid', 'e.userid');
        $params['tsuid'] = $userid;
        return $DB->record_exists_sql("SELECT 1 FROM {local_ceduanalytics_enrolstate} e
            WHERE e.userid = :tsuid AND e.isstudent = 1 AND $sql", $params);
    }

    /**
     * Part of the cache keys that separates what each teacher sees.
     *
     * @return string
     */
    public static function cache_suffix(): string {
        global $DB;
        if (!self::active()) {
            return '';
        }
        // Membership of the teacher's groups (count and last id), so a group change shows at once.
        $members = '';
        $mygroups = array_merge([], ...array_values(self::groups()));
        if ($mygroups) {
            [$gsql, $gparams] = $DB->get_in_or_equal($mygroups);
            $r = $DB->get_record_sql("SELECT COUNT(1) AS n, MAX(id) AS last FROM {groups_members} WHERE groupid $gsql", $gparams);
            $members = $r->n . '-' . $r->last;
        }
        return 't' . self::uid() . '_' . md5(json_encode([self::course_ids(), self::groups(), $members]));
    }

    /**
     * Context of the view switch in the shell (administrators who also teach).
     *
     * @param \moodle_url $current
     * @return array|null
     */
    public static function switcher(\moodle_url $current): ?array {
        if (!self::is_admin() || !self::available()) {
            return null;
        }
        $active = self::active();
        return [
            'adminurl' => (new \moodle_url('/local/ceduanalytics/index.php', [self::PARAM => 'admin']))->out(false),
            'teachingurl' => (new \moodle_url('/local/ceduanalytics/index.php', [self::PARAM => 'teaching']))->out(false),
            'isadmin' => !$active,
            'isteaching' => $active,
        ];
    }
}
