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

/**
 * Generated files of the report centre, with the active filters: the executive summary (PDF), the period report (DOCX)
 * and the data spreadsheet (XLSX).
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_ceduanalytics\local\bulletinpdf;
use local_ceduanalytics\local\filters;
use local_ceduanalytics\local\navigation;
use local_ceduanalytics\local\page\base;
use local_ceduanalytics\local\periodreport;

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

require_login();
$context = context_system::instance();
require_capability('local/ceduanalytics:view', $context);
require_capability('local/ceduanalytics:export', $context);

// The function format_string() and friends need the page context; without it Moodle prints a debugging notice,
// which would break the download.
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/ceduanalytics/download.php'));

$type = required_param('type', PARAM_ALPHA);
if (!in_array($type, ['bulletin', 'report', 'data'])) {
    throw new moodle_exception('invalidparameter', 'debug');
}
\core_php_time_limit::raise(300);
raise_memory_limit(MEMORY_HUGE);

$filters = filters::from_request();
$stamp = date('Ymd-Hi');

if ($type === 'bulletin') {
    $page = base::create(navigation::page('reports'), $filters);
    $pdf = (new bulletinpdf($page->bulletin_data()))->output();
    send_file(
        $pdf,
        clean_filename('cedu-moodle-analytics_sumario-executivo_' . $stamp . '.pdf'),
        0,
        0,
        true,
        true,
        'application/pdf'
    );
    die();
}

$report = new periodreport($filters);
if ($type === 'report') {
    $dir = make_request_directory();
    $path = $dir . '/report.docx';
    $report->save_docx($path);
    send_file(
        $path,
        clean_filename('cedu-moodle-analytics_relatorio-do-periodo_' . $stamp . '.docx'),
        0,
        0,
        false,
        true,
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
    );
    die();
}

$report->send_xlsx(clean_filename('cedu-moodle-analytics_planilha-de-dados_' . $stamp));
die();
