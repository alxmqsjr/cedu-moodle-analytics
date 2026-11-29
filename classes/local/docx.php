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
 * Minimal Word (.docx) writer: headings, paragraphs, notes, tables, page breaks, an image on the cover, a header and a
 * footer with the page number. A4 portrait, Arial. Built with ZipArchive (no external library).
 *
 * Small tables are kept on one page: when one does not fit in the space left, Word moves it to the next page.
 *
 * @package    local_ceduanalytics
 * @copyright  2026 Alexandre Marques <https://github.com/alxmqsjr>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class docx {
    /** @var string Brand navy (no #). */
    const NAVY = '062E6B';
    /** @var string Table borders. */
    const BORDER = 'C9D3E2';
    /** @var string Light background of notes and alternate rows. */
    const LIGHT = 'EAF0F9';
    /** @var int Estimated height (twips) up to which a table is kept on one page (the page has about 14,000). */
    const KEEPHEIGHT = 12000;
    /** @var int Longest text of a table cell; longer texts are cut (the spreadsheet keeps them whole). */
    const MAXCELL = 160;
    /** @var int Usable width of an A4 page with 2 cm margins, in twentieths of a point. */
    const WIDTH = 9638;

    /** @var string Space after a table. */
    const SPACER = '<w:p><w:pPr><w:spacing w:after="120"/></w:pPr></w:p>';

    /** @var string[] Body XML parts. */
    protected $body = [];
    /** @var string|null PNG of the cover image. */
    protected $image = null;
    /** @var int[] Image size in pixels [w, h]. */
    protected $imagesize = [0, 0];
    /** @var string Text of the page header. */
    protected $header = '';
    /** @var string Document title (properties). */
    protected $title = '';

    /**
     * Constructor.
     *
     * @param string $title Document title (file properties)
     * @param string $header Text of the page header
     */
    public function __construct(string $title, string $header) {
        $this->title = $title;
        $this->header = $header;
    }

    /**
     * Escape text for XML.
     *
     * @param string $text
     * @return string
     */
    protected static function x(string $text): string {
        // Remove characters not allowed in XML 1.0.
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $text) ?? '';
        return htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * A run of text.
     *
     * @param string $text
     * @param array $opts bold, italic, size (half points), color
     * @return string
     */
    protected static function run(string $text, array $opts = []): string {
        $rpr = '';
        if (!empty($opts['bold'])) {
            $rpr .= '<w:b/>';
        }
        if (!empty($opts['italic'])) {
            $rpr .= '<w:i/>';
        }
        if (!empty($opts['color'])) {
            $rpr .= '<w:color w:val="' . $opts['color'] . '"/>';
        }
        if (!empty($opts['size'])) {
            $rpr .= '<w:sz w:val="' . (int)$opts['size'] . '"/><w:szCs w:val="' . (int)$opts['size'] . '"/>';
        }
        return '<w:r>' . ($rpr ? '<w:rPr>' . $rpr . '</w:rPr>' : '') . '<w:t xml:space="preserve">' . self::x($text)
            . '</w:t></w:r>';
    }

    /**
     * Set the cover image (PNG bytes).
     *
     * @param string $png
     */
    public function cover_image(string $png): void {
        $info = @getimagesizefromstring($png);
        if ($info && $info[2] === IMAGETYPE_PNG) {
            $this->image = $png;
            $this->imagesize = [$info[0], $info[1]];
        }
    }

    /**
     * The cover image as a paragraph (call once, where it should appear).
     *
     * @param float $widthcm
     * @param bool $center
     * @param int $before space above (twips)
     */
    public function image(float $widthcm = 6.5, bool $center = false, int $before = 0): void {
        if ($this->image === null) {
            return;
        }
        $cx = (int)round($widthcm * 360000);
        $cy = (int)round($cx * $this->imagesize[1] / max(1, $this->imagesize[0]));
        $this->body[] = '<w:p><w:pPr><w:spacing w:before="' . $before . '" w:after="240"/>'
            . ($center ? '<w:jc w:val="center"/>' : '') . '</w:pPr><w:r><w:drawing>'
            . '<wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
            . '<wp:docPr id="1" name="Logo"/><wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/>'
            . '</wp:cNvGraphicFramePr><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic><pic:nvPicPr><pic:cNvPr id="1" name="logo.png"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="rIdImage1"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic>'
            . '</wp:inline></w:drawing></w:r></w:p>';
    }

    /**
     * Heading (levels 1 to 3), or the document title (level 0).
     *
     * @param string $text
     * @param int $level
     * @param bool $center
     */
    public function heading(string $text, int $level = 1, bool $center = false): void {
        $style = $level === 0 ? 'Title' : 'Heading' . $level;
        $this->body[] = '<w:p><w:pPr><w:pStyle w:val="' . $style . '"/>' . ($center ? '<w:jc w:val="center"/>' : '')
            . '</w:pPr>' . self::run($text) . '</w:p>';
    }

    /**
     * Paragraph.
     *
     * @param string $text
     * @param array $opts bold, italic, size, color, align (left|center|right), after (spacing in twips), keepnext,
     *                    indent (left indent in twips)
     */
    public function paragraph(string $text, array $opts = []): void {
        $ppr = '';
        if (!empty($opts['keepnext'])) {
            $ppr .= '<w:keepNext/>';
        }
        if (isset($opts['after'])) {
            $ppr .= '<w:spacing w:after="' . (int)$opts['after'] . '"/>';
        }
        if (!empty($opts['indent'])) {
            $ppr .= '<w:ind w:left="' . (int)$opts['indent'] . '"/>';
        }
        if (!empty($opts['align'])) {
            $ppr .= '<w:jc w:val="' . ($opts['align'] === 'right' ? 'right' : ($opts['align'] === 'center' ? 'center' : 'left'))
                . '"/>';
        }
        $this->body[] = '<w:p>' . ($ppr ? '<w:pPr>' . $ppr . '</w:pPr>' : '') . self::run($text, $opts) . '</w:p>';
    }

    /**
     * Note: a paragraph with a light background and a navy left border.
     *
     * @param string $text
     */
    public function note(string $text): void {
        $this->body[] = '<w:p><w:pPr><w:pBdr><w:left w:val="single" w:sz="18" w:space="6" w:color="' . self::NAVY . '"/>'
            . '</w:pBdr><w:shd w:val="clear" w:color="auto" w:fill="' . self::LIGHT . '"/><w:spacing w:after="160"/>'
            . '<w:ind w:left="120"/></w:pPr>' . self::run($text, ['size' => 18]) . '</w:p>';
    }

    /**
     * Page break.
     */
    public function pagebreak(): void {
        $this->body[] = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
    }

    /**
     * Table with a header row (repeated on every page) and right-aligned numeric columns.
     *
     * @param string[] $headers
     * @param array[] $rows list of lists of values
     * @param bool[] $numeric per column
     * @param string $caption Title shown above the table (kept with it)
     */
    public function table(array $headers, array $rows, array $numeric = [], string $caption = ''): void {
        $ncols = max(1, count($headers));
        $size = $ncols > 7 ? 15 : ($ncols > 5 ? 16 : 18);
        if ($caption !== '') {
            $this->body[] = '<w:p><w:pPr><w:pStyle w:val="Caption"/><w:keepNext/></w:pPr>' . self::run($caption) . '</w:p>';
        }
        $border = '<w:top w:val="single" w:sz="4" w:color="' . self::BORDER . '"/>'
            . '<w:left w:val="single" w:sz="4" w:color="' . self::BORDER . '"/>'
            . '<w:bottom w:val="single" w:sz="4" w:color="' . self::BORDER . '"/>'
            . '<w:right w:val="single" w:sz="4" w:color="' . self::BORDER . '"/>'
            . '<w:insideH w:val="single" w:sz="4" w:color="' . self::BORDER . '"/>'
            . '<w:insideV w:val="single" w:sz="4" w:color="' . self::BORDER . '"/>';
        // Very long cells (a list of many courses) are cut, so one row does not take a page.
        $rows = array_map(fn($row) => array_map(fn($v) => \core_text::strlen((string)$v) > self::MAXCELL
            ? rtrim(\core_text::substr((string)$v, 0, self::MAXCELL)) . '…' : $v, array_values($row)), $rows);
        $widths = self::widths(array_values($headers), $rows, $size);
        $keep = self::height($widths, array_values($headers), $rows, $size) <= self::KEEPHEIGHT;
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="' . self::WIDTH . '" w:type="dxa"/><w:tblBorders>' . $border . '</w:tblBorders>'
            . '<w:tblLayout w:type="fixed"/><w:tblCellMar><w:top w:w="40" w:type="dxa"/><w:left w:w="70" w:type="dxa"/>'
            . '<w:bottom w:w="40" w:type="dxa"/><w:right w:w="70" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>';
        foreach ($widths as $w) {
            $xml .= '<w:gridCol w:w="' . $w . '"/>';
        }
        $xml .= '</w:tblGrid>';
        $cell = function (string $text, int $width, bool $right, bool $head, bool $shade, bool $keepnext) use ($size): string {
            $tcpr = $head ? '<w:shd w:val="clear" w:color="auto" w:fill="' . self::NAVY . '"/>'
                : ($shade ? '<w:shd w:val="clear" w:color="auto" w:fill="F6F8FB"/>' : '');
            $ppr = '<w:spacing w:before="0" w:after="0" w:line="240" w:lineRule="auto"/>' . ($keepnext ? '<w:keepNext/>' : '')
                . ($right ? '<w:jc w:val="right"/>' : '');
            return '<w:tc><w:tcPr><w:tcW w:w="' . $width . '" w:type="dxa"/>' . $tcpr . '</w:tcPr><w:p><w:pPr>' . $ppr
                . '</w:pPr>' . self::run($text, ['size' => $size, 'bold' => $head, 'color' => $head ? 'FFFFFF' : ''])
                . '</w:p></w:tc>';
        };
        $xml .= '<w:tr><w:trPr><w:tblHeader/><w:cantSplit/></w:trPr>';
        foreach (array_values($headers) as $i => $h) {
            $xml .= $cell((string)$h, $widths[$i], !empty($numeric[$i]), true, false, true);
        }
        $xml .= '</w:tr>';
        $last = count($rows) - 1;
        foreach (array_values($rows) as $r => $row) {
            $xml .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
            foreach (array_values($row) as $i => $value) {
                $xml .= $cell((string)$value, $widths[$i] ?? 0, !empty($numeric[$i]), false, $r % 2 === 1, $keep && $r < $last);
            }
            $xml .= '</w:tr>';
        }
        $xml .= '</w:tbl>';
        $this->body[] = $xml;
        $this->body[] = self::SPACER;
    }

    /**
     * Column widths (twips) proportional to the content: the longest word of the header (headers wrap by word) or the
     * typical length of the values, whichever is larger, within limits. Long texts (course names) get the most space.
     *
     * @param string[] $headers
     * @param array[] $rows
     * @param int $size font size in half points
     * @return int[]
     */
    protected static function widths(array $headers, array $rows, int $size = 16): array {
        // Short columns (numbers, codes, dates) get exactly the width they need, so neither the values nor the words of the
        // (bold) header break; long text columns share the rest in proportion to their typical length.
        $char = $size * 5.6;
        $fixed = [];
        $weights = [];
        foreach ($headers as $i => $h) {
            $words = preg_split('/\s+/u', trim($h)) ?: [''];
            $headw = max(array_map(fn($w) => \core_text::strlen($w), $words));
            $lengths = [];
            foreach ($rows as $row) {
                $lengths[] = \core_text::strlen((string)(array_values($row)[$i] ?? ''));
            }
            sort($lengths);
            // 90th percentile, so one very long value does not take the whole table.
            $typical = $lengths ? $lengths[(int)floor((count($lengths) - 1) * 0.9)] : 0;
            if ($typical <= 12) {
                $fixed[$i] = (int)ceil((max($headw * 1.1, $typical) + 1.5) * $char + 140);
            } else {
                $weights[$i] = min(40, max(14, $typical));
            }
        }
        $left = self::WIDTH - array_sum($fixed);
        $minimum = (int)(18 * $char);
        if ($weights && $left < $minimum * count($weights)) {
            // Too many short columns: shrink them all in proportion, keeping a minimum for the text columns.
            $scale = (self::WIDTH - $minimum * count($weights)) / max(1, array_sum($fixed));
            foreach ($fixed as $i => $w) {
                $fixed[$i] = (int)floor($w * $scale);
            }
            $left = self::WIDTH - array_sum($fixed);
        }
        $out = [];
        $total = max(1, array_sum($weights));
        foreach (array_keys($headers) as $i) {
            if (isset($fixed[$i])) {
                $out[$i] = $fixed[$i];
            } else {
                $out[$i] = (int)floor($left * $weights[$i] / $total);
            }
        }
        if (!$weights) {
            // Only short columns: stretch them to the page width.
            $scale = self::WIDTH / max(1, array_sum($out));
            $out = array_map(fn($w) => (int)floor($w * $scale), $out);
        }
        return array_values($out);
    }

    /**
     * Estimated height of a table (twips): lines of the tallest cell of each row, from the column width and the font size.
     *
     * @param int[] $widths
     * @param string[] $headers
     * @param array[] $rows
     * @param int $size font size in half points
     * @return int
     */
    protected static function height(array $widths, array $headers, array $rows, int $size): int {
        $lineh = (int)round($size * 12.5);
        $total = 0;
        foreach (array_merge([$headers], $rows) as $row) {
            $lines = 1;
            foreach (array_values($row) as $i => $value) {
                // An average character is about half the font size wide (5 twips per half point).
                $perline = max(1, (int)floor((($widths[$i] ?? 1000) - 140) / ($size * 5)));
                $lines = max($lines, (int)ceil(\core_text::strlen((string)$value) / $perline));
            }
            $total += $lines * $lineh + 80;
        }
        return $total;
    }

    /**
     * Write the .docx file.
     *
     * @param string $path
     */
    public function save(string $path): void {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \moodle_exception('cannotcreatetempdir');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/>'
            . '<Override PartName="/word/document.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/word/settings.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
            . '<Override PartName="/word/header1.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>'
            . '<Override PartName="/word/footer1.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"'
            . ' Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties"'
            . ' Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties"'
            . ' Target="docProps/app.xml"/></Relationships>');
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
            . 'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" '
            . 'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>' . self::x($this->title) . '</dc:title>'
            . '<dc:creator>CEdu Moodle Analytics</dc:creator>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified></cp:coreProperties>');
        $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>CEdu Moodle Analytics</Application></Properties>');
        $rels = '<Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles"'
            . ' Target="styles.xml"/>'
            . '<Relationship Id="rIdSettings" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings"'
            . ' Target="settings.xml"/>'
            . '<Relationship Id="rIdHeader1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header"'
            . ' Target="header1.xml"/>'
            . '<Relationship Id="rIdFooter1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer"'
            . ' Target="footer1.xml"/>';
        if ($this->image !== null) {
            $zip->addFromString('word/media/logo.png', $this->image);
            $rels .= '<Relationship Id="rIdImage1" '
                . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/logo.png"/>';
        }
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels
            . '</Relationships>');
        $zip->addFromString('word/settings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:defaultTabStop w:val="708"/><w:characterSpacingControl w:val="doNotCompress"/>'
            . '<w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word"'
            . ' w:val="15"/></w:compat></w:settings>');
        $zip->addFromString('word/styles.xml', $this->styles());
        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
        $zip->addFromString('word/header1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:hdr ' . $ns . '>'
            . '<w:p><w:pPr><w:jc w:val="right"/></w:pPr>' . self::run($this->header, ['size' => 16, 'color' => '6B7A90'])
            . '</w:p></w:hdr>');
        $zip->addFromString('word/footer1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr ' . $ns . '>'
            . '<w:p><w:pPr><w:jc w:val="right"/></w:pPr>'
            . self::run(get_string('rep_r_page', 'local_ceduanalytics') . ' ', ['size' => 16, 'color' => '6B7A90'])
            . '<w:r><w:rPr><w:color w:val="6B7A90"/><w:sz w:val="16"/></w:rPr><w:fldChar w:fldCharType="begin"/></w:r>'
            . '<w:r><w:rPr><w:color w:val="6B7A90"/><w:sz w:val="16"/></w:rPr>'
            . '<w:instrText xml:space="preserve"> PAGE </w:instrText></w:r>'
            . '<w:r><w:rPr><w:color w:val="6B7A90"/><w:sz w:val="16"/></w:rPr><w:fldChar w:fldCharType="separate"/></w:r>'
            . '<w:r><w:rPr><w:color w:val="6B7A90"/><w:sz w:val="16"/></w:rPr><w:t>1</w:t></w:r>'
            . '<w:r><w:rPr><w:color w:val="6B7A90"/><w:sz w:val="16"/></w:rPr><w:fldChar w:fldCharType="end"/></w:r>'
            . '</w:p></w:ftr>');
        // The body ends with a paragraph (Word requires it after a table); make it tiny so it never makes a blank page.
        if (end($this->body) === self::SPACER) {
            array_pop($this->body);
        }
        $this->body[] = '<w:p><w:pPr><w:spacing w:before="0" w:after="0" w:line="20" w:lineRule="exact"/></w:pPr></w:p>';
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document ' . $ns . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><w:body>'
            . implode('', $this->body)
            . '<w:sectPr><w:headerReference w:type="default" r:id="rIdHeader1"/>'
            . '<w:footerReference w:type="default" r:id="rIdFooter1"/>'
            . '<w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134"'
            . ' w:header="567" w:footer="567" w:gutter="0"/></w:sectPr></w:body></w:document>');
        $zip->close();
    }

    /**
     * Styles: Arial, navy headings that stay with the next paragraph.
     *
     * @return string
     */
    protected function styles(): string {
        $heading = function (string $id, string $name, int $size, int $before, int $after, int $outline): string {
            return '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $name . '"/>'
                . '<w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/><w:pPr><w:keepNext/><w:keepLines/>'
                . '<w:spacing w:before="' . $before . '" w:after="' . $after . '"/><w:outlineLvl w:val="' . $outline . '"/>'
                . '</w:pPr><w:rPr><w:b/><w:color w:val="' . self::NAVY . '"/><w:sz w:val="' . $size . '"/>'
                . '<w:szCs w:val="' . $size . '"/></w:rPr></w:style>';
        };
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:eastAsia="Arial" w:cs="Arial"/>'
            . '<w:sz w:val="20"/><w:szCs w:val="20"/><w:lang w:val="pt-BR"/></w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="264" w:lineRule="auto"/></w:pPr></w:pPrDefault>'
            . '</w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/>'
            . '<w:next w:val="Normal"/><w:qFormat/><w:pPr><w:spacing w:before="120" w:after="120"/></w:pPr>'
            . '<w:rPr><w:b/><w:color w:val="' . self::NAVY . '"/><w:sz w:val="44"/><w:szCs w:val="44"/></w:rPr></w:style>'
            . $heading('Heading1', 'heading 1', 30, 360, 120, 0)
            . $heading('Heading2', 'heading 2', 24, 240, 80, 1)
            . $heading('Heading3', 'heading 3', 21, 200, 60, 2)
            . '<w:style w:type="paragraph" w:styleId="Caption"><w:name w:val="caption"/><w:basedOn w:val="Normal"/>'
            . '<w:next w:val="Normal"/><w:qFormat/><w:pPr><w:keepNext/><w:spacing w:before="160" w:after="60"/></w:pPr>'
            . '<w:rPr><w:b/><w:color w:val="' . self::NAVY . '"/><w:sz w:val="20"/><w:szCs w:val="20"/></w:rPr></w:style>'
            . '</w:styles>';
    }
}
