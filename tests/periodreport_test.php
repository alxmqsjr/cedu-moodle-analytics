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

namespace local_ceduanalytics;

use local_ceduanalytics\local\bulletinpdf;
use local_ceduanalytics\local\docx;
use local_ceduanalytics\local\filters;
use local_ceduanalytics\local\navigation;
use local_ceduanalytics\local\overview;
use local_ceduanalytics\local\page\base;
use local_ceduanalytics\local\periodreport;
use local_ceduanalytics\local\scope;

/**
 * Tests of the Home figures (overview), the period report (DOCX), the data spreadsheet and the executive summary PDF.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques Almeida Junior
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_ceduanalytics\local\overview
 * @covers     \local_ceduanalytics\local\periodreport
 * @covers     \local_ceduanalytics\local\docx
 * @covers     \local_ceduanalytics\local\bulletinpdf
 */
final class periodreport_test extends \advanced_testcase {
    /**
     * One course with two students (one in SP with a city, one without UF), a page, a quiz and a feedback activity.
     *
     * @return \stdClass the course
     */
    protected function setup_site(): \stdClass {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['fullname' => 'Curso A & <b>B</b>', 'startdate' => time() - 30 * DAYSECS]);
        $gen->create_module('page', ['course' => $course->id]);
        $gen->create_module('quiz', ['course' => $course->id]);
        $gen->create_module('feedback', ['course' => $course->id]);
        $one = $gen->create_user();
        $two = $gen->create_user();
        $gen->enrol_user($one->id, $course->id, 'student');
        $gen->enrol_user($two->id, $course->id, 'student');
        $DB->insert_record('local_ceduanalytics_userattr', (object)['userid' => $one->id, 'uf' => 'SP', 'ufsource' => 'declared',
            'city' => 'Campinas', 'institution' => '', 'jobtitle' => 'Professora', 'segment' => 'teacher', 'segmentruleid' => 0,
            'timemodified' => time()]);
        \local_ceduanalytics\local\snapshot::build();
        return $course;
    }

    /**
     * Filters for the whole history.
     *
     * @return filters
     */
    protected function filters(): filters {
        $_GET = ['period' => 'all'];
        $f = filters::from_request();
        $_GET = [];
        return $f;
    }

    /**
     * States, municipalities and segments of the students; courses, materials and assessments of the period.
     */
    public function test_overview(): void {
        $this->setup_site();
        $scope = new scope($this->filters());
        $s = overview::students($scope);
        $this->assertSame(1, $s['states']);
        $this->assertSame(1, $s['cities']);
        $this->assertSame(1, $s['nouf']);
        $this->assertSame(1, $s['segments']);
        $this->assertSame(1, $s['nosegment']);
        $c = overview::courses($scope);
        $this->assertSame(1, $c['courses']);
        // Started, without an end date and visible: active now.
        $this->assertSame(1, $c['active']);
        // Nobody opened the course yet; it is not an edition (no course line of the kind "track").
        $this->assertSame(1, $c['neveraccessed']);
        $this->assertSame(0, $c['editions']);
        $this->assertSame(1, $c['materials']);
        $this->assertSame(1, $c['assessments']);
        $this->assertSame(1, $c['feedbackactivities']);
        $this->assertSame(0, $c['feedback']);
    }

    /**
     * The Home page shows the two blocks of tiles, each tile with an icon.
     */
    public function test_home_tiles(): void {
        $this->setup_site();
        $home = base::create(navigation::page('home'), $this->filters());
        $groups = $home->tile_groups();
        $this->assertCount(2, $groups);
        $this->assertCount(9, $groups[0]['kpis']);
        $this->assertCount(9, $groups[1]['kpis']);
        $this->assertStringContainsString('(', $groups[0]['title']);
        foreach (array_merge($groups[0]['kpis'], $groups[1]['kpis']) as $k) {
            $this->assertStringStartsWith('fa-', $k['icon']);
        }
    }

    /**
     * The DOCX is a valid package: every XML part parses, the names are escaped, the logo and footer are there.
     */
    public function test_docx(): void {
        $this->setup_site();
        $path = make_request_directory() . '/r.docx';
        (new periodreport($this->filters()))->save_docx($path);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path));
        foreach (
            ['[Content_Types].xml', '_rels/.rels', 'word/document.xml', 'word/styles.xml', 'word/footer1.xml',
                'word/header1.xml', 'word/_rels/document.xml.rels', 'docProps/core.xml'] as $part
        ) {
            $xml = $zip->getFromName($part);
            $this->assertNotFalse($xml, $part);
            $doc = new \DOMDocument();
            $this->assertTrue(@$doc->loadXML($xml), $part);
        }
        $this->assertNotFalse($zip->getFromName('word/media/logo.png'));
        $body = $zip->getFromName('word/document.xml');
        // Moodle removes the tags of the course name; the ampersand is escaped once.
        $this->assertStringContainsString('Curso A &amp; B', $body);
        $this->assertStringNotContainsString('<b>', $body);
        $this->assertStringNotContainsString('&amp;amp;', $body);
        $zip->close();
    }

    /**
     * The writer keeps tables whole: header repeated on each page and rows that do not split.
     */
    public function test_docx_table(): void {
        $this->resetAfterTest();
        $doc = new docx('T', 'H');
        $doc->table(['Curso', 'N'], [['A', 1], ['B', 2]], [false, true], 'Tabela');
        $path = make_request_directory() . '/t.docx';
        $doc->save($path);
        $zip = new \ZipArchive();
        $zip->open($path);
        $body = $zip->getFromName('word/document.xml');
        $this->assertStringContainsString('<w:tblHeader/>', $body);
        $this->assertStringContainsString('<w:cantSplit/>', $body);
        $this->assertStringContainsString('<w:keepNext/>', $body);
        $zip->close();
    }

    /**
     * The spreadsheet has one sheet per table, with valid and unique names; the PDF is a PDF.
     */
    public function test_sheets_and_pdf(): void {
        $this->setup_site();
        $filters = $this->filters();
        $report = new periodreport($filters);
        $tables = 0;
        foreach ($report->sections() as $section) {
            $tables += count($section['tables']);
        }
        $sheets = $report->sheets();
        $this->assertCount($tables, $sheets);
        $names = array_map(fn($s) => \core_text::strtolower($s[0]), $sheets);
        $this->assertSame($names, array_unique($names));
        foreach ($sheets as [$name]) {
            $this->assertLessThanOrEqual(31, \core_text::strlen($name));
            $this->assertDoesNotMatchRegularExpression('/[:\\\\\/?*\[\]]/', $name);
        }

        $page = base::create(navigation::page('reports'), $filters);
        $pdf = (new bulletinpdf($page->bulletin_data()))->output();
        $this->assertStringStartsWith('%PDF-', $pdf);
    }
}
