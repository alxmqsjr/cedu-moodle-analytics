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

use local_ceduanalytics\local\page\base;

/**
 * Content of the period report (DOCX) and of the data spreadsheet (XLSX): students, reach, audience and courses of the
 * filtered period. Platform data (security, performance, settings, alerts) and lists of people are left out.
 *
 * Every table comes from the same dataset the dashboard page shows, so the numbers match the screen.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class periodreport {
    /**
     * Sections and their tables: [page, dataset, columns kept in the DOCX (null = all), rows in the DOCX (0 = all),
     * also in the DOCX]. The spreadsheet always has every column and row.
     */
    const SECTIONS = [
        'students' => [
            ['arrivals', 'courses', null, 0, true],
            ['arrivals', 'origin', null, 0, true],
            ['participation', 'courses', null, 0, true],
            ['completions', 'courses', ['course', 'enrolled', 'certperiod', 'certall', 'rate', 'nocert'], 0, true],
        ],
        'reach' => [
            ['map', 'regions', null, 0, true],
            ['map', 'states', ['uf', 'state', 'students', 'cities', 'enrolments', 'certified', 'rate'], 0, true],
            ['map', 'cities', null, 40, true],
            ['audience', 'segments', null, 0, true],
            ['audience', 'matrix', null, 0, true],
            ['audience', 'institutions', ['institution', 'uf', 'students', 'enrolments', 'certified', 'rate'], 40, true],
        ],
        'courses' => [
            ['courses', 'courses', ['course', 'type', 'status', 'students', 'active', 'never', 'progress', 'certified',
                'grade'], 0, true],
            ['editions', 'lines', null, 0, true],
            ['editions', 'tracks', null, 0, true],
            ['pathway', 'courses', null, 0, true],
            ['assessments', 'quizzes', null, 0, true],
            ['assessments', 'assigns', null, 0, true],
            ['assessments', 'questions', ['question', 'text', 'qtype', 'attempts', 'correct', 'score'], 20, true],
            ['materials', 'types', null, 0, true],
            ['materials', 'scorm', null, 0, true],
            ['materials', 'playback', ['course', 'activity', 'video', 'opened', 'played', 'avg', 'completed'], 30, true],
            ['feedback', 'instances', null, 0, true],
            ['feedback', 'answers', null, 0, true],
            ['feedback', 'bysplit', null, 0, false],
        ],
    ];

    /** @var filters */
    protected $filters;

    /** @var base[] Pages already built, by id */
    protected $pages = [];

    /**
     * Constructor.
     *
     * @param filters $filters
     */
    public function __construct(filters $filters) {
        $this->filters = $filters;
    }

    /**
     * Title page data: site, period, comparison, filters and who generated it.
     *
     * @return array
     */
    public function meta(): array {
        global $SITE, $USER;
        $scope = new scope($this->filters);
        $prev = $scope->previous();
        $active = $this->filters->export_for_template(navigation::page('home')['filters'], 'home');
        $filters = [];
        foreach ($active['active'] ?? [] as $f) {
            $filters[] = $f['label'] . ': ' . $f['value'];
        }
        $period = $this->filters->period_label();
        $range = get_string('rep_r_range', 'local_ceduanalytics', ['from' => fmt::date($scope->from),
            'to' => fmt::date($scope->to - 1)]);
        return [
            'sitename' => fmt::text($SITE->fullname),
            'period' => $period,
            'range' => $range,
            // A custom period is already shown as its dates.
            'periodfull' => $period === $range ? $period : $period . ' · ' . $range,
            'compare' => $prev ? get_string('home_compare', 'local_ceduanalytics', ['from' => fmt::date($prev->from),
                'to' => fmt::date($prev->to - 1)]) : get_string('home_nocompare', 'local_ceduanalytics'),
            'filters' => $filters,
            'generated' => get_string('rep_b_generated', 'local_ceduanalytics', ['date' => fmt::datetime(time()),
                'user' => fullname($USER)]),
        ];
    }

    /**
     * The sections with their tables.
     *
     * @return array[] list of ['id', 'title', 'intro', 'tables' => list of table arrays (see table())]
     */
    public function sections(): array {
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $sections = [[
            'id' => 'summary',
            'title' => $str('rep_r_summary'),
            'intro' => $str('rep_r_summary_intro'),
            'tables' => [$this->summary_table(), $this->situations_table()],
        ]];
        foreach (self::SECTIONS as $id => $tables) {
            $out = [];
            foreach ($tables as [$pageid, $dsid, $docxcols, $docxmax, $indocx]) {
                $table = $this->table($pageid, $dsid, $docxcols, $docxmax, $indocx);
                if ($table) {
                    $out[] = $table;
                }
            }
            $sections[] = ['id' => $id, 'title' => $str('rep_r_' . $id), 'intro' => $str('rep_r_' . $id . '_intro'),
                'tables' => $out];
        }
        return $sections;
    }

    /**
     * Sections numbered (1, 2...) with their tables numbered (1.1, 1.2...).
     *
     * @return array[]
     */
    protected function numbered(): array {
        $sections = $this->sections();
        foreach ($sections as $i => &$section) {
            $section['number'] = $i + 1;
            foreach ($section['tables'] as $j => &$table) {
                $table['number'] = ($i + 1) . '.' . ($j + 1);
            }
            unset($table);
        }
        unset($section);
        return $sections;
    }

    /**
     * Write the period report as a Word file.
     *
     * @param string $path
     */
    public function save_docx(string $path): void {
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $meta = $this->meta();
        $doc = new docx($str('rep_report') . ' · ' . $meta['period'], 'CEdu Moodle Analytics · ' . $str('rep_report') . ' · '
            . $meta['period']);
        global $CFG;
        require_once($CFG->dirroot . '/local/ceduanalytics/lib.php');
        $logo = \local_ceduanalytics_get_logo_png();
        // Cover: everything centred.
        if ($logo !== null) {
            $doc->cover_image($logo);
            $doc->image(8, true, 3600);
        }
        $doc->paragraph($meta['sitename'], ['color' => '6B7A90', 'after' => 0, 'align' => 'center']);
        $doc->heading($str('rep_report'), 0, true);
        $doc->paragraph($meta['periodfull'], ['bold' => true, 'size' => 26, 'align' => 'center']);
        if ($meta['filters']) {
            $doc->paragraph($str('rep_b_filters') . ' ' . implode(' · ', $meta['filters']), ['align' => 'center']);
        }
        $doc->paragraph($meta['generated'], ['color' => '6B7A90', 'size' => 18, 'align' => 'center']);
        // Contents (left aligned), with the tables of each section.
        $sections = $this->numbered();
        $doc->pagebreak();
        $doc->heading($str('rep_r_contents'), 1);
        foreach ($sections as $section) {
            $doc->paragraph($section['number'] . '. ' . $section['title'], ['bold' => true, 'after' => 40, 'keepnext' => true]);
            foreach ($section['tables'] as $table) {
                if ($table['docx']) {
                    $doc->paragraph($table['number'] . ' ' . $table['title'], ['after' => 20, 'indent' => 400, 'size' => 19]);
                }
            }
            $doc->paragraph('', ['after' => 60]);
        }
        foreach ($sections as $section) {
            $doc->pagebreak();
            $doc->heading($section['number'] . '. ' . $section['title'], 1);
            $doc->paragraph($section['intro']);
            foreach ($section['tables'] as $table) {
                if (!$table['docx']) {
                    continue;
                }
                $caption = $table['number'] . ' ' . $table['title'];
                if (!$table['rows']) {
                    $doc->paragraph($caption, ['bold' => true, 'color' => docx::NAVY, 'keepnext' => true, 'after' => 40]);
                    $doc->paragraph($table['empty'], ['italic' => true, 'color' => '6B7A90']);
                    continue;
                }
                $cols = $table['docxcols'];
                $rows = $table['rows'];
                $total = count($rows);
                if ($table['docxmax'] && $total > $table['docxmax']) {
                    $rows = array_slice($rows, 0, $table['docxmax']);
                }
                $headers = array_map(fn($c) => $table['columns'][$c], $cols);
                $numeric = array_map(fn($c) => in_array($c, $table['numeric']), $cols);
                $data = array_map(fn($r) => array_map(fn($c) => $r[$c] ?? '', $cols), $rows);
                $doc->table($headers, $data, $numeric, $caption);
            }
        }
        $doc->save($path);
    }

    /**
     * Send the data spreadsheet (XLSX): an "About" sheet and one sheet per table, with every row and column.
     *
     * @param string $filename without extension
     */
    public function send_xlsx(string $filename): void {
        global $CFG;
        require_once($CFG->libdir . '/excellib.class.php');
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $meta = $this->meta();
        $sections = $this->numbered();
        $workbook = new \MoodleExcelWorkbook($filename);
        $bold = $workbook->add_format(['bold' => 1]);
        $title = $workbook->add_format(['bold' => 1, 'size' => 14, 'color' => '#062e6b']);
        $head = $workbook->add_format(['bold' => 1, 'color' => 'white', 'bg_color' => '#062e6b']);
        $muted = $workbook->add_format(['italic' => 1, 'color' => 'grey']);

        $about = $workbook->add_worksheet($str('rep_d_about'));
        $about->set_column(0, 0, 28);
        $about->set_column(1, 1, 70);
        $about->write_string(0, 0, $str('rep_data') . ' · ' . $meta['period'], $title);
        $lines = [
            [$str('rep_d_site'), $meta['sitename']],
            [$str('rep_d_period'), $meta['periodfull']],
            [$str('rep_d_compare'), $meta['compare']],
            [$str('rep_d_filters'), $meta['filters'] ? implode(' · ', $meta['filters']) : $str('rep_r_nofilters')],
            [$str('rep_d_generated'), $meta['generated']],
        ];
        $row = 2;
        foreach ($lines as [$label, $value]) {
            $about->write_string($row, 0, $label, $bold);
            $about->write_string($row++, 1, $value);
        }
        $row++;
        $about->write_string($row, 0, $str('rep_d_sheet'), $head);
        $about->write_string($row++, 1, $str('rep_d_content'), $head);

        $sheets = $this->sheets($sections);
        foreach ($sheets as [$name, $section, $table]) {
            $about->write_string($row, 0, $name);
            $about->write_string($row++, 1, $section['title'] . ' › ' . $table['title'] . ' (' . $str(
                'rep_d_from',
                $table['page']
            ) . ')');
        }
        foreach ($sheets as [$name, $section, $table]) {
            $sheet = $workbook->add_worksheet($name);
            $sheet->write_string(0, 0, $table['number'] . ' ' . $table['title'], $title);
            $sheet->write_string(
                1,
                0,
                $section['title'] . ' · ' . $str('rep_d_from', $table['page']) . ' · ' . $meta['period'],
                $muted
            );
            $col = 0;
            foreach ($table['columns'] as $label) {
                $sheet->set_column($col, $col, $col === 0 ? 40 : 16);
                $sheet->write_string(3, $col++, (string)$label, $head);
            }
            $r = 4;
            foreach ($table['rows'] as $values) {
                foreach (array_values($values) as $c => $value) {
                    if (is_int($value) || is_float($value)) {
                        $sheet->write_number($r, $c, $value);
                    } else {
                        $sheet->write_string($r, $c, (string)$value);
                    }
                }
                $r++;
            }
            if (!$table['rows']) {
                $sheet->write_string(4, 0, $table['empty'], $muted);
            }
        }
        $workbook->close();
    }

    /**
     * One spreadsheet sheet per table, after the "About" sheet. Names: up to 31 characters, without : \ / ? * [ ],
     * and unique.
     *
     * @param array[]|null $sections numbered sections (computed when not given)
     * @return array[] list of [name, section, table]
     */
    public function sheets(?array $sections = null): array {
        $sections = $sections ?? $this->numbered();
        $used = [\core_text::strtolower(get_string('rep_d_about', 'local_ceduanalytics')) => true];
        $sheets = [];
        foreach ($sections as $section) {
            foreach ($section['tables'] as $table) {
                $name = \core_text::substr(trim(preg_replace('/[:\\\\\/?*\[\]]+/', ' ', $table['number'] . ' '
                    . $table['title'])), 0, 31);
                $base = \core_text::substr($name, 0, 28);
                for ($i = 2; isset($used[\core_text::strtolower($name)]); $i++) {
                    $name = $base . ' ' . $i;
                }
                $used[\core_text::strtolower($name)] = true;
                $sheets[] = [$name, $section, $table];
            }
        }
        return $sheets;
    }

    /**
     * A dataset of a dashboard page as a report table.
     *
     * @param string $pageid
     * @param string $dsid
     * @param array|null $docxcols
     * @param int $docxmax
     * @param bool $indocx
     * @return array|null ['title', 'page', 'columns' => key => label, 'rows' => list of key => value, 'numeric' => keys,
     *                    'docxcols' => keys, 'docxmax' => int, 'docx' => bool, 'empty' => string]
     */
    protected function table(string $pageid, string $dsid, ?array $docxcols, int $docxmax, bool $indocx): ?array {
        if (!isset($this->pages[$pageid])) {
            $this->pages[$pageid] = base::create(navigation::page($pageid), $this->filters);
        }
        $ds = $this->pages[$pageid]->find_dataset($dsid);
        if (!$ds) {
            return null;
        }
        $columns = $ds->export_columns();
        $rows = [];
        foreach ($ds->rows as $row) {
            $out = [];
            foreach (array_keys($columns) as $col) {
                $out[$col] = $row[$col] ?? '';
            }
            $rows[] = $out;
        }
        $keep = $docxcols === null ? array_keys($columns) : array_values(array_intersect($docxcols, array_keys($columns)));
        return [
            'title' => $ds->title,
            'page' => get_string('page_' . $pageid, 'local_ceduanalytics'),
            'columns' => $columns,
            'rows' => $rows,
            'numeric' => $ds->numeric,
            'docxcols' => $keep ?: array_keys($columns),
            'docxmax' => $docxmax,
            'docx' => $indocx,
            'empty' => $ds->emptytext,
        ];
    }

    /**
     * The Home indicators with the comparison period.
     *
     * @return array
     */
    protected function summary_table(): array {
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $home = base::create(navigation::page('home'), $this->filters);
        $rows = [];
        foreach ($home->tile_groups() as $i => $group) {
            foreach ($group['kpis'] as $k) {
                $prev = '';
                if (!empty($k['delta']['title']) && preg_match('/:\s*(.+)$/u', $k['delta']['title'], $m)) {
                    $prev = $m[1];
                } else if (($k['delta']['direction'] ?? '') === 'flat') {
                    // Same as the previous period.
                    $prev = $k['value'];
                }
                $rows[] = [
                    'block' => $str($i === 0 ? 'rep_r_block_students' : 'rep_r_block_courses'),
                    'indicator' => $k['label'],
                    'value' => $k['value'],
                    'previous' => $prev,
                    'variation' => $k['delta']['text'] ?? '',
                    'note' => trim($k['note'] . ($k['lowconf'] ? ' · ' . $str('lowconf') : ''), ' ·'),
                ];
            }
        }
        $columns = ['block' => $str('rep_r_col_block'), 'indicator' => $str('rep_r_col_indicator'),
            'value' => $str('rep_r_col_value'), 'previous' => $str('rep_r_col_previous'),
            'variation' => $str('rep_r_col_variation'), 'note' => $str('rep_r_col_note')];
        return ['title' => $str('rep_r_indicators'), 'page' => $str('page_home'), 'columns' => $columns, 'rows' => $rows,
            'numeric' => ['value', 'previous', 'variation'], 'docxcols' => array_keys($columns), 'docxmax' => 0,
            'docx' => true, 'empty' => ''];
    }

    /**
     * Enrolments of the period by situation.
     *
     * @return array
     */
    protected function situations_table(): array {
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $s = indicators::summary(new scope($this->filters));
        $rows = [];
        foreach (snapshot::SITUATIONS as $sit) {
            $n = (int)($s['situations'][$sit] ?? 0);
            $rows[] = ['situation' => $str('situation_' . $sit), 'enrolments' => $n,
                'share' => fmt::pct($n, $s['enrolments'])];
        }
        $rows[] = ['situation' => $str('rep_r_total'), 'enrolments' => (int)$s['enrolments'],
            'share' => $s['enrolments'] ? fmt::percent(100) : '—'];
        $columns = ['situation' => $str('col_situation'), 'enrolments' => $str('col_enrolments'),
            'share' => $str('rep_r_col_share')];
        return ['title' => $str('rep_r_situations'), 'page' => $str('page_students'), 'columns' => $columns, 'rows' => $rows,
            'numeric' => ['enrolments', 'share'], 'docxcols' => array_keys($columns), 'docxmax' => 0, 'docx' => true,
            'empty' => ''];
    }
}
