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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/pdflib.php');

/**
 * Moodle's PDF class (TCPDF) with the footer of the dashboard files: who generated it and the page number.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pdfdoc extends \pdf {
    /** @var string Text on the left of the footer. */
    public $footertext = '';

    /**
     * Footer: generation note and "Page N of M".
     */
    public function Footer() { // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod
        $this->SetY(-12);
        $this->SetFont('freesans', '', 7.5);
        $this->SetTextColor(107, 122, 144);
        $this->SetDrawColor(201, 211, 226);
        $this->Line(15, $this->GetY() - 1, $this->getPageWidth() - 15, $this->GetY() - 1);
        $this->Cell(130, 5, $this->footertext, 0, 0, 'L');
        $this->Cell(0, 5, get_string('rep_pdf_page', 'local_ceduanalytics', ['page' => $this->getAliasNumPage(),
            'total' => $this->getAliasNbPages()]), 0, 0, 'R');
    }
}
