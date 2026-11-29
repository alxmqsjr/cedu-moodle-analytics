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
 * Figures of the period shown in the Home tiles and in the period report: reach of the students and the courses.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overview {
    /** @var string[] Module types counted as learning materials (content, not assessment or interaction). */
    const MATERIALS = ['resource', 'page', 'book', 'url', 'folder', 'scorm', 'h5pactivity', 'hvp', 'imscp', 'lesson'];

    /** @var string[] Module types counted as assessments. */
    const ASSESSMENTS = ['quiz', 'assign', 'workshop'];

    /**
     * Where the students of the period are and which segments they belong to.
     *
     * @param scope $scope
     * @return array ['states' => int, 'cities' => int, 'nouf' => int, 'segments' => int, 'nosegment' => int,
     *               'topsegment' => string, 'topsegmentcount' => int]
     */
    public static function students(scope $scope): array {
        return $scope->cached('overview_students', function () use ($scope) {
            $users = [];
            foreach ($scope->enrolments('e.id, e.userid, ua.uf, ua.city, ua.segment') as $r) {
                $users[$r->userid] = $r;
            }
            $states = [];
            $cities = [];
            $segments = [];
            $nouf = 0;
            $nosegment = 0;
            foreach ($users as $r) {
                if ($r->uf) {
                    $states[$r->uf] = true;
                    if (trim((string)$r->city) !== '') {
                        $cities[$r->uf . '|' . br::normalise($r->city)] = true;
                    }
                } else {
                    $nouf++;
                }
                $seg = $r->segment ?: 'notinformed';
                if ($seg === 'notinformed') {
                    $nosegment++;
                } else {
                    $segments[$seg] = ($segments[$seg] ?? 0) + 1;
                }
            }
            arsort($segments);
            $top = array_key_first($segments);
            return [
                'states' => count($states),
                'cities' => count($cities),
                'nouf' => $nouf,
                'segments' => count($segments),
                'nosegment' => $nosegment,
                'topsegment' => $top === null ? '' : get_string('segment_' . $top, 'local_ceduanalytics'),
                'topsegmentcount' => $top === null ? 0 : $segments[$top],
            ];
        });
    }

    /**
     * Courses of the period: how many, editions, materials, feedback responses and assessments.
     *
     * @param scope $scope
     * @return array ['courses' => int, 'active' => int, 'neveraccessed' => int, 'total' => int (courses in Moodle),
     *               'editions' => int, 'lines' => int, 'materials' => int, 'feedback' => int,
     *               'feedbackactivities' => int, 'assessments' => int, 'attempts' => int]
     */
    public static function courses(scope $scope): array {
        return $scope->cached('overview_courses', function () use ($scope) {
            global $DB;
            $ids = [];
            foreach ($scope->enrolments('e.id, e.courseid') as $r) {
                $ids[(int)$r->courseid] = true;
            }
            $out = ['courses' => count($ids), 'active' => 0, 'neveraccessed' => 0, 'total' => 0, 'editions' => 0, 'lines' => 0,
                'materials' => 0, 'feedback' => 0,
                'feedbackactivities' => 0, 'assessments' => 0, 'attempts' => 0];
            $out['total'] = $DB->count_records_select('course', 'id <> ?', [SITEID]);
            if (!$ids) {
                return $out;
            }
            [$in, $params] = $DB->get_in_or_equal(array_keys($ids), SQL_PARAMS_NAMED, 'oc');

            // Active now: visible, not a model, started and not ended (the end is the course end date).
            $modelcats = courses::model_categories();
            $rows = $DB->get_records_sql("
                SELECT c.id, c.category, c.startdate, c.enddate, c.visible, l.kind AS linekind
                  FROM {course} c
             LEFT JOIN {local_ceduanalytics_linecourse} lc ON lc.courseid = c.id
             LEFT JOIN {local_ceduanalytics_courseline} l ON l.id = lc.lineid
                 WHERE c.id $in", $params);
            foreach ($rows as $c) {
                $model = in_array((int)$c->category, $modelcats) || $c->linekind === 'model';
                if ($c->visible && !$model && in_array(coursestats::status($c, null), ['running', 'noend'])) {
                    $out['active']++;
                }
            }

            // Editions: courses of the period in a line of the kind "course with editions" (single courses and models
            // also have a line, but are not editions).
            $lines = $DB->get_records_sql("SELECT lc.courseid, lc.lineid
                  FROM {local_ceduanalytics_linecourse} lc
                  JOIN {local_ceduanalytics_courseline} l ON l.id = lc.lineid
                 WHERE lc.courseid $in AND l.kind = :trackkind", $params + ['trackkind' => 'track']);
            $out['editions'] = count($lines);
            $out['lines'] = count(array_unique(array_map(fn($l) => (int)$l->lineid, $lines)));

            // Never accessed: courses of the period that no student has ever opened (whole history of the course).
            $out['neveraccessed'] = (int)$DB->count_records_sql("
                SELECT COUNT(1)
                  FROM (SELECT e.courseid
                          FROM {local_ceduanalytics_enrolstate} e
                         WHERE e.isstudent = 1 AND e.courseid $in
                      GROUP BY e.courseid
                        HAVING MAX(e.firstaccess) = 0 AND MAX(e.lastaccess) = 0) x", $params);

            // Materials and assessments: visible modules of these courses, not being deleted.
            $types = array_merge(self::MATERIALS, self::ASSESSMENTS);
            [$tin, $tparams] = $DB->get_in_or_equal($types, SQL_PARAMS_NAMED, 'ot');
            $bytype = $DB->get_records_sql_menu("
                SELECT m.name, COUNT(1)
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                 WHERE cm.course $in AND cm.deletioninprogress = 0 AND m.name $tin
              GROUP BY m.name", $params + $tparams);
            foreach ($bytype as $type => $n) {
                if (in_array($type, self::MATERIALS)) {
                    $out['materials'] += (int)$n;
                } else {
                    $out['assessments'] += (int)$n;
                }
            }

            // Feedback: activities and responses in the period of the courses selected by the course filters only, like the
            // Feedback page. Responses are never crossed with the person (they can be anonymous), so the UF and segment
            // filters do not apply.
            $period = ['ofrom' => $scope->from, 'oto' => $scope->to];
            if ($DB->get_manager()->table_exists('feedback_completed')) {
                $fwhere = 'f.course <> :fsite';
                $fparams = ['fsite' => SITEID];
                $fcourses = $scope->course_ids();
                if ($fcourses !== null) {
                    [$fin, $fp] = $DB->get_in_or_equal($fcourses ?: [0], SQL_PARAMS_NAMED, 'of');
                    $fwhere .= " AND f.course $fin";
                    $fparams += $fp;
                }
                $out['feedbackactivities'] = (int)$DB->count_records_sql(
                    "SELECT COUNT(1) FROM {feedback} f WHERE $fwhere",
                    $fparams
                );
                $out['feedback'] = (int)$DB->count_records_sql("
                    SELECT COUNT(1)
                      FROM {feedback_completed} fc
                      JOIN {feedback} f ON f.id = fc.feedback
                     WHERE $fwhere AND fc.timemodified >= :ofrom AND fc.timemodified < :oto", $fparams + $period);
            }

            // Attempts and submissions of the students in scope in the period.
            [$uw, $up] = $scope->user_where();
            $userfilter = $uw ? " AND $uw" : '';
            $students = "JOIN {local_ceduanalytics_enrolstate} e ON e.userid = x.userid AND e.courseid = x.course
                          AND e.isstudent = 1
                     LEFT JOIN {local_ceduanalytics_userattr} ua ON ua.userid = x.userid";
            $out['attempts'] = (int)$DB->count_records_sql("
                SELECT COUNT(1)
                  FROM (SELECT qa.userid, q.course FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz
                         WHERE qa.preview = 0 AND qa.state = 'finished' AND qa.timefinish >= :ofrom AND qa.timefinish < :oto
                           AND q.course $in) x
                  $students
                 WHERE 1 = 1 $userfilter", $params + $period + $up);
            $out['attempts'] += (int)$DB->count_records_sql("
                SELECT COUNT(1)
                  FROM (SELECT s.userid, a.course FROM {assign_submission} s JOIN {assign} a ON a.id = s.assignment
                         WHERE s.status = 'submitted' AND s.latest = 1 AND s.timemodified >= :ofrom2 AND s.timemodified < :oto2
                           AND a.course $in) x
                  $students
                 WHERE 1 = 1 $userfilter", $params + ['ofrom2' => $scope->from, 'oto2' => $scope->to] + $up);
            return $out;
        });
    }
}
