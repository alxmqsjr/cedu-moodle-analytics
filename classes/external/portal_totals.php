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

namespace local_ceduanalytics\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_ceduanalytics\local\portal;

/**
 * Campaign totals and the registrations of the students, sent by the portal (WordPress) after its daily reading.
 *
 * Only the registrations of students of the platform are sent; the other participants stay in the portal.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://alxmqsjr.com.br>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class portal_totals extends external_api {
    /**
     * Parameters: one JSON text, so the size does not depend on max_input_vars.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'data' => new external_value(PARAM_RAW, 'JSON with the structure of data_structure()'),
        ]);
    }

    /**
     * Structure of the JSON, validated like any web service parameter.
     *
     * @return external_function_parameters
     */
    protected static function data_structure(): external_function_parameters {
        return new external_function_parameters([
            'format' => new external_value(PARAM_INT, 'Version of the data format'),
            'editions' => new external_multiple_structure(new external_single_structure([
                'edition' => new external_value(PARAM_TEXT, 'Campaign edition'),
                'registrations' => new external_value(PARAM_INT, 'Registrations of the edition'),
                'fromstudents' => new external_value(PARAM_INT, 'Registrations by students'),
                'certified' => new external_value(PARAM_INT, 'Registrations by students already certified'),
            ]), 'Latest edition first'),
            'courses' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Course id'),
                'students' => new external_value(PARAM_INT, 'Students'),
                'registered' => new external_value(PARAM_INT, 'Students registered in the latest edition'),
            ])),
            'registrations' => new external_multiple_structure(new external_single_structure([
                'userid' => new external_value(PARAM_INT, 'User id, as read by the portal'),
                'edition' => new external_value(PARAM_TEXT, 'Campaign edition'),
                'title' => new external_value(PARAM_TEXT, 'Title of the registration'),
                'time' => new external_value(PARAM_INT, 'When it was sent (0: unknown)'),
                'check' => new external_value(PARAM_BOOL, 'Whether e-mail and CPF do not point to the same person'),
            ])),
        ]);
    }

    /**
     * Store the totals and replace the registrations.
     *
     * @param string $data
     * @return bool
     */
    public static function execute(string $data): bool {
        global $DB;
        ['data' => $data] = self::validate_parameters(self::execute_parameters(), ['data' => $data]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/ceduanalytics:portalexport', $context);
        $data = json_decode($data, true);
        if (!is_array($data) || ($data['format'] ?? null) !== portal::FORMAT) {
            throw new \moodle_exception('portal_format', 'local_ceduanalytics');
        }
        $data = self::validate_parameters(self::data_structure(), $data);

        $ids = array_unique(array_column($data['registrations'], 'userid'));
        $users = $DB->get_records_list('user', 'id', $ids, '', 'id, deleted');
        $rows = [];
        foreach ($data['registrations'] as $r) {
            if (isset($users[$r['userid']]) && !$users[$r['userid']]->deleted) {
                $rows[] = ['userid' => $r['userid'], 'edition' => \core_text::substr($r['edition'], 0, 50),
                    'title' => \core_text::substr($r['title'], 0, 255), 'timesent' => $r['time'],
                    'tocheck' => (int)$r['check']];
            }
        }
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('local_ceduanalytics_campaign');
        $DB->insert_records('local_ceduanalytics_campaign', $rows);
        set_config('portaltotals', json_encode([
            'editions' => $data['editions'],
            // A course without students has no rate to show.
            'courses' => array_values(array_filter($data['courses'], fn($c) => $c['students'] > 0)),
            'time' => time(),
        ]), 'local_ceduanalytics');
        $transaction->allow_commit();
        return true;
    }

    /**
     * Return structure.
     *
     * @return external_value
     */
    public static function execute_returns(): external_value {
        return new external_value(PARAM_BOOL, 'Whether the totals were stored');
    }
}
