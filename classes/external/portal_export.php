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

/**
 * Courses and students for the portal (WordPress), read once a day by CEdu WP Analytics.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://alxmqsjr.com.br>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class portal_export extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    /**
     * Export.
     *
     * @return array
     */
    public static function execute(): array {
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/ceduanalytics:portalexport', $context);
        return \local_ceduanalytics\local\portal::export();
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'format' => new external_value(PARAM_INT, 'Version of the data format'),
            'generated' => new external_value(PARAM_INT, 'When the data was generated'),
            'courses' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Course id'),
                'name' => new external_value(PARAM_TEXT, 'Course name'),
                'line' => new external_value(PARAM_TEXT, 'Course line (editions of the same course)'),
                'edition' => new external_value(PARAM_TEXT, 'Edition'),
                'visible' => new external_value(PARAM_BOOL, 'Whether the course is visible'),
                'start' => new external_value(PARAM_INT, 'Start date'),
                'end' => new external_value(PARAM_INT, 'End date (0: none)'),
            ])),
            'students' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'User id, used by the portal to send the registrations back'),
                'email' => new external_value(PARAM_ALPHANUM, 'HMAC code of the e-mail'),
                'cpf' => new external_value(PARAM_ALPHANUM, 'HMAC code of the CPF'),
                'inep' => new external_value(PARAM_ALPHANUM, 'INEP code of the school'),
                'cnpj' => new external_value(PARAM_ALPHANUM, 'CNPJ of the institution'),
                'school' => new external_value(PARAM_TEXT, 'Institution name'),
                'city' => new external_value(PARAM_TEXT, 'City'),
                'uf' => new external_value(PARAM_ALPHA, 'State'),
                'enrolments' => new external_multiple_structure(new external_single_structure([
                    'course' => new external_value(PARAM_INT, 'Course id'),
                    'enrolled' => new external_value(PARAM_INT, 'Enrolment date'),
                    'certified' => new external_value(PARAM_INT, 'Certificate date (0: none)'),
                    'progress' => new external_value(PARAM_FLOAT, 'Progress (%)'),
                ])),
            ])),
        ]);
    }
}
