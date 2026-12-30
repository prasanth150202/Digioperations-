<?php
// Writes a real .xlsx (sheets, dropdowns, formulas, brand colour and logo) without the zip
// extension, which the server image does not have.

class PoaXlsx {
    private array $sheets = [];
    private array $lists = [];
    // name => [bold, size, font colour, fill, number format, wrap, border]
    private array $styles;

    public function __construct(string $colour, private ?string $logo = null) {
        $c = strtoupper(ltrim($colour, '#'));
        [$r, $g, $b] = sscanf($c, '%02x%02x%02x');
        $on = ($r * 299 + $g * 587 + $b * 114) / 1000 > 150 ? '1F1F1F' : 'FFFFFF';
        $this->styles = [
            'plain'  => [0, 10, '1F1F1F', '', 0, 0, 0],
            'title'  => [1, 16, '1F1F1F', '', 0, 0, 0],
            'note'   => [0, 9,  '5E6368', '', 0, 0, 0],
            'group'  => [1, 11, $on, $c, 0, 0, 1],
            'head'   => [1, 10, '1F1F1F', 'E8EAED', 0, 1, 1],
            'client' => [1, 10, '1F1F1F', 'FCE0B2', 0, 1, 1],
            'cgroup' => [1, 11, '1F1F1F', 'F9B94E', 0, 0, 1],
            'cell'   => [0, 10, '1F1F1F', '', 0, 1, 1],
            'fill'   => [0, 10, '1F1F1F', 'FFF8EC', 0, 1, 1],
            'money'  => [0, 10, '1F1F1F', '', 164, 0, 1],
            'date'   => [0, 10, '1F1F1F', '', 165, 0, 1],
            'fdate'  => [0, 10, '1F1F1F', 'FFF8EC', 165, 0, 1],
            'ratio'  => [0, 10, '1F1F1F', '', 166, 0, 1],
            'label'  => [1, 10, '1F1F1F', 'F8FAFD', 0, 1, 1],
            'total'  => [1, 10, '1F1F1F', 'E8EAED', 164, 0, 1],
        ];
    }

    /** A dropdown list, kept on the Lists sheet. Returns the range to use for validation. */
    public function addList(string $name, array $values): string {
        if (!isset($this->lists[$name])) $this->lists[$name] = array_values($values) ?: [''];
        $col = self::col(array_search($name, array_keys($this->lists), true));
        return "Lists!\${$col}\$2:\${$col}\$" . (count($this->lists[$name]) + 1);
    }

    /**
     * rows: row number => [column number => [value, style]]; a value ['f' => '...'] is a formula.
     * opts: widths, freeze ('C5'), merges, validations [[range, list range]], heights, logo (bool)
     */
    public function sheet(string $name, array $rows, array $opts = []): void {
        $this->sheets[$name] = [$rows, $opts];
    }

    public static function col(int $i): string {
        for ($s = ''; $i >= 0; $i = intdiv($i, 26) - 1) $s = chr(65 + $i % 26) . $s;
        return $s;
    }
    private static function x(string $s): string {
        return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s) ?? '', ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function sheetXml(array $rows, array $o, bool $logo): string {
        $keys = array_flip(array_keys($this->styles));
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $x .= '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView showGridLines="0" workbookViewId="0">';
        if (!empty($o['freeze'])) {
            preg_match('/^([A-Z]+)(\d+)$/', $o['freeze'], $m);
            $cx = 0; foreach (str_split($m[1]) as $ch) $cx = $cx * 26 + ord($ch) - 64;
            $cx--; $ry = $m[2] - 1;
            $pane = $cx && $ry ? 'bottomRight' : ($ry ? 'bottomLeft' : 'topRight');
            $x .= '<pane' . ($cx ? " xSplit=\"$cx\"" : '') . ($ry ? " ySplit=\"$ry\"" : '') . " topLeftCell=\"{$o['freeze']}\" activePane=\"$pane\" state=\"frozen\"/>";
        }
        $x .= '</sheetView></sheetViews><cols>';
        foreach ($o['widths'] ?? [12] as $i => $w) $x .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . "\" width=\"$w\" customWidth=\"1\"/>";
        $x .= '</cols><sheetData>';
        ksort($rows);
        foreach ($rows as $n => $cells) {
            $h = $o['heights'][$n] ?? null;
            $x .= "<row r=\"$n\"" . ($h ? " ht=\"$h\" customHeight=\"1\"" : '') . '>';
            ksort($cells);
            foreach ($cells as $c => [$v, $st]) {
                $at = 'r="' . self::col($c) . $n . '" s="' . $keys[$st] . '"';
                if (is_array($v)) $x .= "<c $at><f>" . self::x($v['f']) . '</f></c>';
                elseif ($v === '' || $v === null) $x .= "<c $at/>";
                elseif (is_int($v) || is_float($v)) $x .= "<c $at><v>$v</v></c>";
                else $x .= "<c $at t=\"inlineStr\"><is><t xml:space=\"preserve\">" . self::x($v) . '</t></is></c>';
            }
            $x .= '</row>';
        }
        $x .= '</sheetData>';
        if (!empty($o['merges'])) $x .= '<mergeCells count="' . count($o['merges']) . '">' . implode('', array_map(fn($m) => "<mergeCell ref=\"$m\"/>", $o['merges'])) . '</mergeCells>';
        if (!empty($o['validations'])) {
            $x .= '<dataValidations count="' . count($o['validations']) . '">';
            foreach ($o['validations'] as [$range, $list]) $x .= "<dataValidation type=\"list\" allowBlank=\"1\" showErrorMessage=\"0\" sqref=\"$range\"><formula1>" . self::x($list) . '</formula1></dataValidation>';
            $x .= '</dataValidations>';
        }
        $x .= '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.6" header="0.3" footer="0.3"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>';
        $x .= '<headerFooter><oddFooter>&amp;LConfidential @ Digifyce&amp;RPage &amp;P of &amp;N</oddFooter></headerFooter>';
        return $x . ($logo ? '<drawing r:id="rId1"/>' : '') . '</worksheet>';
    }

    private function stylesXml(): string {
        $fonts = $xfs = ''; $fills = '<fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'; $i = 0;
        foreach ($this->styles as [$bold, $size, $fc, $fill, $fmt, $wrap, $border]) {
            $fonts .= '<font>' . ($bold ? '<b/>' : '') . "<sz val=\"$size\"/><color rgb=\"FF$fc\"/><name val=\"Franklin Gothic Book\"/><family val=\"2\"/></font>";
            $fills .= $fill ? "<fill><patternFill patternType=\"solid\"><fgColor rgb=\"FF$fill\"/><bgColor indexed=\"64\"/></patternFill></fill>" : '<fill><patternFill patternType="none"/></fill>';
            $xfs .= "<xf numFmtId=\"$fmt\" fontId=\"$i\" fillId=\"" . ($i + 2) . "\" borderId=\"$border\" xfId=\"0\" applyNumberFormat=\"1\" applyFont=\"1\" applyFill=\"1\" applyBorder=\"1\" applyAlignment=\"1\"><alignment vertical=\"" . ($border ? 'top' : 'center') . '"' . ($wrap ? ' wrapText="1"' : '') . '/></xf>';
            $i++;
        }
        $side = fn($s) => "<$s style=\"thin\"><color rgb=\"FFDADCE0\"/></$s>";
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="3"><numFmt numFmtId="164" formatCode="[&gt;=10000000]&quot;₹&quot;##\,##\,##\,##0;[&gt;=100000]&quot;₹&quot;##\,##\,##0;&quot;₹&quot;#,##0"/><numFmt numFmtId="165" formatCode="dd\-mmm\-yyyy"/><numFmt numFmtId="166" formatCode="0.0&quot;x&quot;"/></numFmts>'
            . "<fonts count=\"$i\">$fonts</fonts><fills count=\"" . ($i + 2) . "\">$fills</fills>"
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border>' . $side('left') . $side('right') . $side('top') . $side('bottom') . '<diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . "<cellXfs count=\"$i\">$xfs</cellXfs><cellStyles count=\"1\"><cellStyle name=\"Normal\" xfId=\"0\" builtinId=\"0\"/></cellStyles></styleSheet>";
    }

    public function build(): string {
        $files = [];
        $img = null;
        if ($this->logo && preg_match('#^data:image/(png|jpeg);base64,(.+)$#', $this->logo, $m)) {
            $bin = base64_decode($m[2], true);
            $size = $bin ? @getimagesizefromstring($bin) : false;
            if ($size) $img = [$m[1], $bin, $size[0] / max(1, $size[1])];
        }
        if ($this->lists) {
            $rows = []; $c = 0;
            foreach ($this->lists as $name => $vals) {
                $rows[1][$c] = [$name, 'head'];
                foreach ($vals as $i => $v) $rows[$i + 2][$c] = [(string)$v, 'plain'];
                $c++;
            }
            $this->sheet('Lists', $rows, ['widths' => array_fill(0, $c, 24)]);
        }
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkg = 'http://schemas.openxmlformats.org/package/2006';
        $hd = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $types = $wb = $rels = ''; $n = 0;
        foreach ($this->sheets as $name => [$rows, $o]) {
            $n++;
            $logo = $img && !empty($o['logo']);
            $files["xl/worksheets/sheet$n.xml"] = $this->sheetXml($rows, $o, $logo);
            if ($logo) $files["xl/worksheets/_rels/sheet$n.xml.rels"] = "$hd<Relationships xmlns=\"$pkg/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/drawing\" Target=\"../drawings/drawing1.xml\"/></Relationships>";
            $types .= "<Override PartName=\"/xl/worksheets/sheet$n.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $wb .= '<sheet name="' . self::x($name) . "\" sheetId=\"$n\" r:id=\"rId$n\"" . ($name === 'Lists' ? ' state="hidden"' : '') . '/>';
            $rels .= "<Relationship Id=\"rId$n\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
        }
        if ($img) {
            [$ext, $bin, $ratio] = $img;
            $h = 380000; $w = (int)min(1500000, $h * $ratio);
            $files["xl/media/image1.$ext"] = $bin;
            $types .= '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
            $files['xl/drawings/_rels/drawing1.xml.rels'] = "$hd<Relationships xmlns=\"$pkg/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/image\" Target=\"../media/image1.$ext\"/></Relationships>";
            $files['xl/drawings/drawing1.xml'] = "$hd<xdr:wsDr xmlns:xdr=\"http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing\" xmlns:a=\"http://schemas.openxmlformats.org/drawingml/2006/main\"><xdr:oneCellAnchor><xdr:from><xdr:col>0</xdr:col><xdr:colOff>40000</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>40000</xdr:rowOff></xdr:from><xdr:ext cx=\"$w\" cy=\"$h\"/><xdr:pic><xdr:nvPicPr><xdr:cNvPr id=\"2\" name=\"Logo\"/><xdr:cNvPicPr/></xdr:nvPicPr><xdr:blipFill><a:blip xmlns:r=\"$rel\" r:embed=\"rId1\"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill><xdr:spPr><a:xfrm><a:off x=\"0\" y=\"0\"/><a:ext cx=\"$w\" cy=\"$h\"/></a:xfrm><a:prstGeom prst=\"rect\"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor></xdr:wsDr>";
        }
        $files['xl/styles.xml'] = $this->stylesXml();
        $files['xl/workbook.xml'] = "$hd<workbook xmlns=\"http://schemas.openxmlformats.org/spreadsheetml/2006/main\" xmlns:r=\"$rel\"><sheets>$wb</sheets><calcPr calcId=\"191029\" fullCalcOnLoad=\"1\"/></workbook>";
        $files['xl/_rels/workbook.xml.rels'] = "$hd<Relationships xmlns=\"$pkg/relationships\">$rels<Relationship Id=\"rId" . ($n + 1) . "\" Type=\"$rel/styles\" Target=\"styles.xml\"/></Relationships>";
        $files['_rels/.rels'] = "$hd<Relationships xmlns=\"$pkg/relationships\"><Relationship Id=\"rId1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>";
        $files = ['[Content_Types].xml' => "$hd<Types xmlns=\"$pkg/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/><Default Extension=\"png\" ContentType=\"image/png\"/><Default Extension=\"jpeg\" ContentType=\"image/jpeg\"/><Override PartName=\"/xl/workbook.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml\"/><Override PartName=\"/xl/styles.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml\"/>$types</Types>"] + $files;
        return self::zip($files);
    }

    /** A plain zip archive; deflate comes from zlib, which PHP always has. */
    private static function zip(array $files): string {
        $out = $dir = '';
        foreach ($files as $name => $data) {
            $z = gzdeflate($data, 6);
            $meta = pack('vvvvvVVVvv', 20, 0, 8, 0, 0x5A21, crc32($data), strlen($z), strlen($data), strlen($name), 0);
            $dir .= "PK\x01\x02" . pack('v', 20) . $meta . pack('vvvVV', 0, 0, 0, 0, strlen($out)) . $name;
            $out .= "PK\x03\x04" . $meta . $name . $z;
        }
        return $out . $dir . "PK\x05\x06" . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($dir), strlen($out), 0);
    }
}

/** The brand's POA workbook. $tabs from poaTabs(), $rows: tab => rows, $extra: what the plan was built from. */
function poaWorkbook(array $brand, string $month, array $overview, array $tabs, array $rows, array $extra, array $dropdowns): string {
    $profile = $extra['profile'] ?? []; $in = $extra['inputs'] ?? null; $chosen = $extra['chosen'] ?? [];
    $x = new PoaXlsx($profile['colour'] ?? '#0B57D0', $brand['logo'] ?? null);
    $when = date('F Y', strtotime(substr($month, 0, 7) . '-01'));
    $col = fn(int $i) => PoaXlsx::col($i);
    $hasLogo = (bool)preg_match('#^data:image/(png|jpeg);#', (string)($brand['logo'] ?? ''));
    $listOf = function (string $type) use ($x, $dropdowns, $chosen): ?string {
        if ($type === 'product') return $chosen ? $x->addList('Products', array_column($chosen, 'name')) : null;
        $v = POA_SHEET_LISTS[$type] ?? $dropdowns[$type] ?? null;
        return $v ? $x->addList(ucfirst(str_replace('_', ' ', $type)), $v) : null;
    };

    $names = array_values(array_unique(array_filter(array_map(fn($r) => trim(preg_split('/[:(]/', (string)($r['angle'] ?? ''))[0], ' "“”'), $rows['creative'] ?? []))));
    $creator = []; $sum = [];
    foreach (['ugc' => 'UGC', 'influencer' => 'Influencer'] as $t => $name) {
        if (!$in || !($profile['tabs'][$t] ?? true)) continue;
        $first = 5; $last = 34; $r = []; $o = ['widths' => [], 'validations' => [], 'heights' => [1 => 34, 4 => 22], 'logo' => $hasLogo, 'freeze' => 'B5'];
        foreach (POA_CREATOR[$t] as $c => [$h, $type]) {
            $client = str_ends_with($h, '*'); $r[4][$c] = [$client ? rtrim($h, '*') . ' (client)' : $h, 'group'];
            $o['widths'][] = str_contains($h, 'link') ? 30 : ($type === 'text' || $type === 'product' || $type === 'angle' ? 24 : 16);
            if ($l = $type === 'angle' ? ($names ? $x->addList('Angles', $names) : null) : $listOf($type)) $o['validations'][] = [$col($c) . "$first:" . $col($c) . $last, $l];
            for ($i = $first; $i <= $last; $i++) $r[$i][$c] = ['', $type === 'money' ? 'money' : ($client ? 'fill' : 'cell')];
            if ($h === 'Fee') $sum[$t] = "$name!\$" . $col($c) . "\$$first:\$" . $col($c) . "\$$last";
        }
        $r[1][$hasLogo ? 1 : 0] = ["{$brand['name']}: $name tracker, $when", 'title'];
        $r[2] = [0 => ['Fee budget', 'label'], 1 => [$in['budgets'][$t], 'money'], 2 => ['Used', 'label'], 3 => [['f' => "SUM({$sum[$t]})"], 'money'], 4 => ['Left', 'label'], 5 => [['f' => 'B2-D2'], 'money']];
        $creator[$name] = [$r, $o];
    }

    // Overview
    $r = []; $n = 1; $m = []; $h = [1 => 34];
    $r[1][$hasLogo ? 1 : 0] = ["{$brand['name']}: monthly plan of action, $when", 'title'];
    $n = 3;
    $band = function (string $t) use (&$r, &$n) { for ($i = 0; $i < 5; $i++) $r[$n][$i] = [$i ? '' : $t, 'group']; $n++; };
    $wide = function (string $t) use (&$r, &$n, &$m, &$h) {
        for ($i = 0; $i < 5; $i++) $r[$n][$i] = [$i ? '' : $t, 'cell'];
        $m[] = "A$n:E$n"; $h[$n] = max(18, 15 * (int)ceil(mb_strlen($t) / 105) + 15 * substr_count($t, "\n") + 4); $n++;
    };
    if (isset($overview['sheet'])) {
        // One heading and one answer per row.
        $r = [1 => $r[1]]; $h = [1 => 34]; $n = 3;
        foreach ($overview['sheet'] as $row) {
            $r[$n] = [[$row['k'], 'head'], [$row['v'], 'cell']]; $lines = 0; foreach (explode("\n", $row['v']) as $l) $lines += max(1, (int)ceil(mb_strlen($l) / 82));
            $h[$n] = 16 * $lines + 6; $n++;
        }
        $x->sheet('Overview', $r, ['widths' => [30, 80], 'heights' => $h, 'logo' => $hasLogo]);
    } else {
    $band('This month'); $wide($overview['executive_summary'] ?? ''); $n++;
    if ($in) {
        $band('Targets');
        foreach (['Revenue' => ['revenue', 'money'], 'ROAS' => ['roas', 'ratio'], 'Cost per order' => ['cpa', 'money'], 'Average order value' => ['aov', 'money']] as $l => [$k, $st])
            if ($in['targets'][$k] > 0) { $r[$n] = [0 => [$l, 'label'], 1 => [$in['targets'][$k], $st]]; if ($k === 'revenue') $rev = $n; $n++; }
        if (!empty($profile['primary_kpi'])) { $r[$n] = [0 => ['Main KPI', 'label'], 1 => [$profile['primary_kpi'], 'cell']]; $n++; }
        $n++;
        $band('Budget'); foreach (['Budget', 'Planned', 'Used', 'Left', ''] as $i => $t) $r[$n][$i] = [$t, 'head']; $n++;
        $start = $n;
        $line = function (string $l, float $p, mixed $used) use (&$r, &$n) { $r[$n] = [0 => [$l, 'label'], 1 => [$p, 'money'], 2 => [$used, 'money'], 3 => [['f' => "B$n-C$n"], 'money']]; $n++; };
        foreach ($in['budgets']['ads'] as $ch => $v) if ($v > 0) $line("Ads: $ch", $v, '');
        $adEnd = $n - 1;
        foreach (['ugc' => 'UGC creator fees', 'influencer' => 'Influencer fees'] as $t => $l) if (isset($sum[$t])) $line($l, $in['budgets'][$t], ['f' => "SUM({$sum[$t]})"]);
        if ($sum) $line('Product and shipping', $in['budgets']['shipping'], '');
        $r[$n] = [0 => ['Total', 'label']]; foreach (['B', 'C', 'D'] as $i => $L) $r[$n][$i + 1] = [['f' => "SUM($L$start:$L" . ($n - 1) . ')'], 'total'];
        $tot = $n; $n++;
        $r[$n] = [0 => ['ROAS on ad spend', 'label'], 1 => [['f' => "B$rev/SUM(B$start:B$adEnd)"], 'ratio']]; $n++;
        $r[$n] = [0 => ['Return on total budget', 'label'], 1 => [['f' => "B$rev/B$tot"], 'ratio']]; $n++;
        $r[$n] = [0 => ['Type the ad spend used so far; creator costs add up from their sheets.', 'note']]; $n += 2;
        $band('Products this month'); foreach (['Product', 'Role', 'Ad budget', 'Personas', 'Note'] as $i => $t) $r[$n][$i] = [$t, 'head']; $n++;
        foreach ($chosen as $p) { $r[$n] = [[$p['name'], 'cell'], [$p['role'], 'cell'], [$p['budget'] ?: '', 'money'], [implode(', ', array_column($p['personas'], 'name')), 'cell'], [$p['note'], 'cell']]; $n++; }
        $n++;
    }
    if (!empty($overview['milestones'])) { $band('Milestones'); foreach ($overview['milestones'] as $t) $wide(poaStr($t)); $n++; }
    $team = array_filter((array)($overview['team'] ?? []), fn($v) => is_string($v) && $v !== '');
    if ($team) { $band('Team'); foreach ($team as $k => $v) { $r[$n] = [0 => [(string)$k, 'label'], 1 => [$v, 'cell']]; $n++; } }
    $x->sheet('Overview', $r, ['widths' => [28, 22, 18, 34, 34], 'merges' => $m, 'heights' => $h, 'logo' => $hasLogo]);
    }

    foreach ($tabs as $t => $def) {
        if (isset($def['cols']['item']) || isset($def['cols']['type'], $def['cols']['hook'])) { poaGrouped($x, $def, $rows[$t] ?? [], isset($def['cols']['item']), "{$brand['name']}: {$def['label']}, $when", $listOf, $hasLogo); continue; }
        $cols = $def['cols']; $r = []; $o = ['widths' => [], 'validations' => [], 'freeze' => 'B4', 'heights' => [1 => 34], 'logo' => $hasLogo]; $c = 0; $end = max(count($rows[$t] ?? []) + 3, 4) + (($extra['v'] ?? 1) > 1 ? 3 : 15);
        $r[1][$hasLogo ? 1 : 0] = ["{$brand['name']}: {$def['label']}, $when", 'title'];
        foreach ($cols as $k => [$head, $type]) {
            $r[3][$c] = [$head, 'group'];
            $o['widths'][] = $type === 'long' ? (isset($cols['page']) || isset($cols['competitor']) ? 38 : 34) : ($type === 'number' ? 10 : 20);
            if ($l = $listOf($type)) $o['validations'][] = [$col($c) . '4:' . $col($c) . $end, $l];
            for ($i = 4; $i <= $end; $i++) $r[$i][$c] = [$rows[$t][$i - 4][$k] ?? '', $type === 'date' ? 'date' : 'cell'];
            $c++;
        }
        $x->sheet($def['label'], $r, $o);
    }
    foreach ($creator as $name => [$r, $o]) $x->sheet($name, $r, $o);
    return $x->build();
}

/**
 * Communication: a heading for the brand and for each product, with its messages under it.
 * Creative: product and angle once at the left, with the six pieces as rows beside them.
 */
function poaGrouped(PoaXlsx $x, array $def, array $rows, bool $bands, string $title, callable $listOf, bool $logo): void {
    $cols = $def['cols']; if ($bands) unset($cols['item']); $keys = array_keys($cols); $end = count($keys) - 1; $L = fn(int $i) => PoaXlsx::col($i);
    $wide = ['language' => 11, 'type' => 13, 'framework' => 18, 'status' => 11, 'result' => 16, 'product' => 17, 'angle' => 20, 'hook' => 30, 'script' => 62, 'idea' => 62, 'donts' => 40];
    $r = [1 => [$logo ? 1 : 0 => [$title, 'title']]]; $o = ['widths' => array_map(fn($k) => $wide[$k] ?? 34, $keys), 'merges' => [], 'validations' => [], 'heights' => [1 => 34], 'freeze' => $bands ? 'A4' : 'C4', 'logo' => $logo];
    foreach ($keys as $c => $k) $r[3][$c] = [$cols[$k][0], $bands ? 'head' : 'group'];
    $n = 4; $was = null; $from = 4; $pair = $bands ? [] : [0, 1];
    $close = function () use (&$o, &$from, &$n, $pair, $L) { if ($n - $from > 1) foreach ($pair as $c) $o['merges'][] = $L($c) . "$from:" . $L($c) . ($n - 1); };
    foreach ($rows as $row) {
        $g = $bands ? (string)$row['item'] : $row['product'] . '|' . $row['angle'];
        if ($g !== $was) {
            if ($was !== null) $close();
            if ($bands) { for ($c = 0; $c <= $end; $c++) $r[$n][$c] = [$c ? '' : (mb_strtolower($g) === 'brand' ? 'Overall brand' : $g), 'group']; $o['merges'][] = "A$n:" . $L($end) . $n; $n++; }
            $was = $g; $from = $n;
        }
        $lines = 1;
        foreach ($keys as $c => $k) {
            $v = !$bands && $c < 2 && $n > $from ? '' : ($row[$k] ?? ''); $r[$n][$c] = [$v, 'cell'];
            $need = 0; foreach (explode("\n", (string)$v) as $l) $need += max(1, (int)ceil(mb_strlen($l) / ($o['widths'][$c] * 1.02))); if ($bands || $c > 1) $lines = max($lines, $need);
        }
        $o['heights'][$n] = 14.5 * $lines + 5; $n++;
    }
    if ($was !== null) $close();
    if ($n > 4) foreach ($keys as $c => $k) if ($l = $listOf($cols[$k][1])) $o['validations'][] = [$L($c) . '4:' . $L($c) . ($n - 1), $l];
    $x->sheet($def['label'], $r, $o);
}
