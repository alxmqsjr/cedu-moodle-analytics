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
 * Executive summary as a real PDF (A4), drawn with TCPDF, which ships with Moodle. Each block (numbers, chart, bars,
 * table) is moved to the next page when it does not fit in the space left; a table longer than one page is split, with
 * its header repeated.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class bulletinpdf {
    /** @var int[] Colours. */
    const NAVY = [6, 46, 107];
    /** @var int[] */
    const GREEN = [67, 176, 0];
    /** @var int[] */
    const ORANGE = [251, 154, 0];
    /** @var int[] */
    const BLUE = [0, 150, 255];
    /** @var int[] */
    const MUTED = [107, 122, 144];
    /** @var int[] */
    const BORDER = [201, 211, 226];
    /** @var int[] */
    const RED = [214, 40, 40];
    /** @var float Left margin (mm). */
    const LEFT = 15;
    /** @var float Content width (mm). */
    const WIDTH = 180;
    /** @var float Bottom margin (mm). */
    const BOTTOM = 18;

    /** @var pdfdoc */
    protected $pdf;

    /** @var array Data from reports::bulletin_data(). */
    protected $d;

    /**
     * Constructor.
     *
     * @param array $data
     */
    public function __construct(array $data) {
        $this->d = $data;
    }

    /**
     * Build the PDF and return its bytes.
     *
     * @return string
     */
    public function output(): string {
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $pdf = new pdfdoc('P', 'mm', 'A4', true, 'UTF-8');
        $this->pdf = $pdf;
        $pdf->footertext = $this->d['generated'];
        $pdf->SetCreator('CEdu Moodle Analytics');
        $pdf->SetTitle($str('rep_bulletin') . ' · ' . $this->d['period']);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(self::LEFT, 15, self::LEFT);
        $pdf->SetAutoPageBreak(true, self::BOTTOM);
        $pdf->AddPage();

        $this->head();
        $this->numbers();
        $this->timeline();
        $this->reach();
        $this->courses();
        // The table measurement (transaction) replaces the object: use the current one.
        return $this->pdf->Output('', 'S');
    }

    /**
     * Space left on the current page (mm).
     *
     * @return float
     */
    protected function room(): float {
        return $this->pdf->getPageHeight() - self::BOTTOM - $this->pdf->GetY();
    }

    /**
     * Start a new page when a block of the given height does not fit in the space left.
     *
     * @param float $height
     */
    protected function keep(float $height): void {
        $usable = $this->pdf->getPageHeight() - self::BOTTOM - 15;
        if ($height > $this->room() && $height <= $usable) {
            $this->pdf->AddPage();
        }
    }

    /**
     * Set text colour and font.
     *
     * @param int[] $rgb
     * @param float $size
     * @param string $style
     */
    protected function font(array $rgb, float $size, string $style = ''): void {
        $this->pdf->SetTextColor($rgb[0], $rgb[1], $rgb[2]);
        $this->pdf->SetFont('freesans', $style, $size);
    }

    /**
     * Section title, kept with the block below it.
     *
     * @param string $text
     * @param float $blockheight
     */
    protected function title(string $text, float $blockheight): void {
        $this->keep(9 + $blockheight);
        $this->pdf->Ln(3);
        $this->font(self::NAVY, 11.5, 'B');
        $this->pdf->Cell(self::WIDTH, 6, $text, 0, 1);
        $this->pdf->Ln(1);
    }

    /**
     * Logo, title, period, comparison and filters.
     */
    protected function head(): void {
        $pdf = $this->pdf;
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        global $CFG;
        require_once($CFG->dirroot . '/local/ceduanalytics/lib.php');
        $logo = \local_ceduanalytics_get_logo_png();
        $y = 15;
        if ($logo !== null) {
            $info = getimagesizefromstring($logo);
            $w = 52;
            $h = $info ? $w * $info[1] / $info[0] : 13;
            $pdf->Image('@' . $logo, self::LEFT, $y, $w, $h, 'PNG');
            $y += $h + 5;
        }
        $pdf->SetXY(self::LEFT, $y);
        $this->font(self::MUTED, 9);
        $pdf->Cell(self::WIDTH, 5, $this->d['sitename'], 0, 1);
        $this->font(self::NAVY, 17, 'B');
        $pdf->MultiCell(self::WIDTH, 8, $str('rep_bulletin') . ' · ' . $this->d['period'], 0, 'L', false, 1);
        $this->font([40, 50, 70], 9.5);
        $pdf->MultiCell(self::WIDTH, 5, ($this->d['range'] === $this->d['period'] ? '' : $this->d['range'] . ' · ')
            . $this->d['compare'], 0, 'L', false, 1);
        if ($this->d['filters']) {
            $parts = array_map(fn($f) => $f['label'] . ': ' . $f['value'], $this->d['filters']);
            $pdf->MultiCell(self::WIDTH, 5, $str('rep_b_filters') . ' ' . implode(' · ', $parts), 0, 'L', false, 1);
        }
        $pdf->Ln(2);
        $pdf->SetDrawColor(self::BORDER[0], self::BORDER[1], self::BORDER[2]);
        $pdf->Line(self::LEFT, $pdf->GetY(), self::LEFT + self::WIDTH, $pdf->GetY());
        $pdf->Ln(3);
    }

    /**
     * The main numbers, three per row, each with the variation and the previous value.
     */
    protected function numbers(): void {
        $pdf = $this->pdf;
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $numbers = $this->d['numbers'];
        $cols = 3;
        $gap = 4;
        $w = (self::WIDTH - ($cols - 1) * $gap) / $cols;
        $h = 25;
        $rows = (int)ceil(count($numbers) / $cols);
        $this->title($str('rep_b_numbers'), $rows * ($h + $gap));
        $top = $pdf->GetY();
        foreach (array_values($numbers) as $i => $n) {
            $x = self::LEFT + ($i % $cols) * ($w + $gap);
            $y = $top + intdiv($i, $cols) * ($h + $gap);
            $pdf->SetDrawColor(self::BORDER[0], self::BORDER[1], self::BORDER[2]);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->RoundedRect($x, $y, $w, $h, 2, '1111', 'DF');
            $pdf->SetXY($x + 4, $y + 3);
            $this->font(self::MUTED, 8.5, 'B');
            $pdf->Cell($w - 8, 4.5, $n['label'], 0, 2);
            $this->font(self::NAVY, 17, 'B');
            $pdf->Cell($w - 8, 8, $n['value'], 0, 2);
            $line = '';
            if (!empty($n['delta'])) {
                $good = !empty($n['delta']['good']);
                $color = $n['delta']['direction'] === 'flat' ? self::MUTED : ($good ? [47, 125, 0] : self::RED);
                $this->font($color, 8.5, 'B');
                $pdf->Cell(0, 4.5, $n['delta']['text'], 0, 0);
                $line = ' ';
            }
            if ($n['prev'] !== '') {
                $pdf->SetXY($x + 4 + (empty($n['delta']) ? 0 : 22), $y + 16.5);
                $this->font(self::MUTED, 7.5);
                $pdf->Cell($w - 30, 4.5, $line . $str('rep_b_prev', $n['prev']), 0, 0);
            }
        }
        $pdf->SetY($top + $rows * ($h + $gap));
    }

    /**
     * Line chart of active students and new enrolments.
     */
    protected function timeline(): void {
        $pdf = $this->pdf;
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $t = $this->d['timeline'];
        $series = [[$str('series_active'), $t['active'], self::GREEN], [$str('series_newenrol'), $t['enrolments'],
            self::ORANGE]];
        $height = 72;
        $this->title($str('rep_b_timeline'), $height);
        $top = $pdf->GetY();
        $n = count($t['labels']);
        $max = max(1, max(array_merge($t['active'] ?: [0], $t['enrolments'] ?: [0])));
        if ($n === 0 || array_sum($t['active']) + array_sum($t['enrolments']) === 0) {
            $this->font(self::MUTED, 9, 'I');
            $pdf->Cell(self::WIDTH, 6, $str('empty_activity_title'), 0, 1);
            return;
        }
        // A "nice" top of the scale.
        $magnitude = 10 ** floor(log10($max));
        $step = $max / $magnitude <= 2 ? $magnitude / 2 : ($max / $magnitude <= 5 ? $magnitude : $magnitude * 2);
        $ymax = ceil($max / $step) * $step;
        // Legend.
        $lx = self::LEFT;
        foreach ($series as [$label, , $rgb]) {
            $pdf->SetFillColor($rgb[0], $rgb[1], $rgb[2]);
            $pdf->Rect($lx, $top + 1.5, 6, 2.5, 'F');
            $this->font([40, 50, 70], 8);
            $pdf->SetXY($lx + 7.5, $top);
            $pdf->Cell(50, 5, $label, 0, 0);
            $lx += 9 + $pdf->GetStringWidth($label) + 6;
        }
        $px = self::LEFT + 12;
        $py = $top + 8;
        $pw = self::WIDTH - 14;
        $ph = $height - 22;
        // Grid and axis labels.
        $pdf->SetLineWidth(0.15);
        for ($v = 0; $v <= $ymax + 0.0001; $v += $step) {
            $y = $py + $ph - $ph * $v / $ymax;
            $pdf->SetDrawColor(225, 230, 238);
            $pdf->Line($px, $y, $px + $pw, $y);
            $this->font(self::MUTED, 7);
            $pdf->SetXY(self::LEFT, $y - 2);
            $pdf->Cell(10.5, 4, fmt::int((int)$v), 0, 0, 'R');
        }
        $xat = fn(int $i) => $px + ($n === 1 ? $pw / 2 : $pw * $i / ($n - 1));
        $every = max(1, (int)ceil($n / 12));
        for ($i = 0; $i < $n; $i += $every) {
            $this->font(self::MUTED, 6.8);
            $pdf->SetXY($xat($i) - 10, $py + $ph + 1.5);
            $pdf->Cell(20, 4, $t['labels'][$i], 0, 0, 'C');
        }
        // Lines and points.
        foreach ($series as [, $values, $rgb]) {
            $pdf->SetDrawColor($rgb[0], $rgb[1], $rgb[2]);
            $pdf->SetFillColor($rgb[0], $rgb[1], $rgb[2]);
            $pdf->SetLineWidth(0.55);
            $points = [];
            foreach (array_values($values) as $i => $v) {
                $points[] = [$xat($i), $py + $ph - $ph * $v / $ymax];
            }
            for ($i = 1; $i < count($points); $i++) {
                $pdf->Line($points[$i - 1][0], $points[$i - 1][1], $points[$i][0], $points[$i][1]);
            }
            foreach ($points as [$x, $y]) {
                $pdf->Circle($x, $y, 0.7, 0, 360, 'F');
            }
        }
        $pdf->SetLineWidth(0.2);
        $pdf->SetY($top + $height - 6);
    }

    /**
     * Students by state and by segment, side by side.
     */
    protected function reach(): void {
        $pdf = $this->pdf;
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $rowh = 6;
        $rows = max(count($this->d['ufitems']), count($this->d['segitems']), 1);
        $height = 8 + $rows * $rowh + 10;
        $this->keep(9 + $height);
        $pdf->Ln(3);
        $top = $pdf->GetY();
        $colw = (self::WIDTH - 8) / 2;
        $this->bars($str('rep_b_reach'), $this->d['ufitems'], self::BLUE, self::LEFT, $top, $colw, $rowh);
        $this->bars($str('rep_b_audience'), $this->d['segitems'], self::GREEN, self::LEFT + $colw + 8, $top, $colw, $rowh);
        $pdf->SetXY(self::LEFT, $top + 8 + $rows * $rowh + 1);
        $this->font(self::MUTED, 7.5);
        $pdf->MultiCell($colw, 4, $this->d['ufnote'], 0, 'L', false, 1);
        $pdf->SetY($top + $height);
    }

    /**
     * One list of horizontal bars (share of the students).
     *
     * @param string $title
     * @param array $items list of ['label', 'value', 'muted']
     * @param int[] $rgb
     * @param float $x
     * @param float $y
     * @param float $w
     * @param float $rowh
     */
    protected function bars(string $title, array $items, array $rgb, float $x, float $y, float $w, float $rowh): void {
        $pdf = $this->pdf;
        $pdf->SetXY($x, $y);
        $this->font(self::NAVY, 11.5, 'B');
        $pdf->Cell($w, 6, $title, 0, 1);
        $total = max(1, (int)$this->d['users']);
        $labelw = $w * 0.46;
        $valuew = 24;
        $barw = $w - $labelw - $valuew - 2;
        $max = max(1, max(array_merge([0], array_column($items, 'value'))));
        foreach (array_values($items) as $i => $item) {
            $ry = $y + 8 + $i * $rowh;
            $this->font([40, 50, 70], 8);
            $pdf->SetXY($x, $ry);
            $pdf->Cell($labelw, $rowh - 1, $item['label'], 0, 0, 'L', false, '', 1);
            $pdf->SetFillColor(238, 241, 245);
            $pdf->Rect($x + $labelw, $ry + 1, $barw, $rowh - 3, 'F');
            $color = !empty($item['muted']) ? [176, 186, 200] : $rgb;
            $pdf->SetFillColor($color[0], $color[1], $color[2]);
            $pdf->Rect($x + $labelw, $ry + 1, max(0.4, $barw * $item['value'] / $max), $rowh - 3, 'F');
            $pdf->SetXY($x + $labelw + $barw + 1, $ry);
            $this->font([40, 50, 70], 7.5, 'B');
            $pdf->Cell(
                $valuew,
                $rowh - 1,
                fmt::int((int)$item['value']) . ' (' . fmt::pct((int)$item['value'], $total) . ')',
                0,
                0,
                'R'
            );
        }
        if (!$items) {
            $this->font(self::MUTED, 8, 'I');
            $pdf->SetXY($x, $y + 8);
            $pdf->Cell($w, 5, get_string('empty_generic', 'local_ceduanalytics'), 0, 0);
        }
    }

    /**
     * Courses of the period: kept on one page when it fits; otherwise split with the header repeated.
     */
    protected function courses(): void {
        $pdf = $this->pdf;
        $str = fn($k, $a = null) => get_string($k, 'local_ceduanalytics', $a);
        $ds = $this->d['courses'];
        $columns = $ds->export_columns();
        $numeric = array_flip($ds->numeric);
        // Explicit widths (TCPDF does not shrink columns): the course name takes 34%, the rest share the remainder.
        $other = count($columns) > 1 ? round(66 / (count($columns) - 1), 2) : 66;
        $html = '<table cellpadding="3" border="0" style="font-size:8pt;">'
            . '<thead><tr style="background-color:#062e6b;color:#ffffff;font-weight:bold;">';
        $first = true;
        foreach ($columns as $key => $label) {
            $html .= '<th width="' . ($first ? '34' : $other) . '%"' . (isset($numeric[$key]) ? ' align="right"' : '') . '>'
                . s($label) . '</th>';
            $first = false;
        }
        $html .= '</tr></thead><tbody>';
        foreach ($ds->rows as $i => $row) {
            $html .= '<tr style="background-color:' . ($i % 2 ? '#f6f8fb' : '#ffffff') . ';" nobr="true">';
            $first = true;
            foreach (array_keys($columns) as $key) {
                $html .= '<td width="' . ($first ? '34' : $other) . '%"' . (isset($numeric[$key]) ? ' align="right"' : '')
                    . ' style="border-bottom:0.2mm solid #dfe5ee;">' . s((string)($row[$key] ?? '')) . '</td>';
                $first = false;
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table>';
        if (!$ds->rows) {
            $html = '<p style="font-size:9pt;color:#6b7a90;"><i>' . s($ds->emptytext) . '</i></p>';
        }
        // Measure the table in a scratch document with the same page set-up (TCPDF transactions cannot be used here:
        // writeHTML() opens its own for the table header and rows). When the table fits on a page but not in the space
        // left, it starts on the next page.
        $starty = $pdf->GetY();
        $scratch = new pdfdoc('P', 'mm', 'A4', true, 'UTF-8');
        $scratch->setPrintHeader(false);
        $scratch->setPrintFooter(false);
        $scratch->SetMargins(self::LEFT, 15, self::LEFT);
        $scratch->SetAutoPageBreak(true, self::BOTTOM);
        $scratch->AddPage();
        $scratch->SetY($starty);
        $scratch->SetFont('freesans', 'B', 11.5);
        $scratch->Ln(3);
        $scratch->Cell(self::WIDTH, 6, $str('rep_b_courses'), 0, 1);
        $scratch->Ln(1);
        $scratch->SetFont('freesans', '', 8);
        $scratch->writeHTML($html, true, false, true, false, '');
        $startpage = 1;
        $endpage = $scratch->getPage();
        $endy = $scratch->GetY();
        unset($scratch);
        $usable = $pdf->getPageHeight() - self::BOTTOM - 15;
        $height = $endpage === $startpage ? $endy - $starty : $usable + 1;
        $fitsonepage = $endpage === $startpage || ($endpage === $startpage + 1 && $endy - 15 + ($pdf->getPageHeight()
            - self::BOTTOM - $starty) <= $usable);
        if ($endpage > $startpage && $fitsonepage) {
            $pdf->AddPage();
        } else if ($endpage === $startpage) {
            $this->keep($height);
        }
        $pdf->Ln(3);
        $this->font(self::NAVY, 11.5, 'B');
        $pdf->Cell(self::WIDTH, 6, $str('rep_b_courses'), 0, 1);
        $pdf->Ln(1);
        $this->font([40, 50, 70], 8);
        $pdf->writeHTML($html, true, false, true, false, '');
    }
}
