<?php
// Helper filter & query Data Transaksi untuk export.
// Dipakai bersama oleh print/export_transaksi.php (Excel) dan print/cetak_transaksi.php (PDF)
// agar hasil export = hasil di layar.
//
// Filter di halaman transaksi.php bersifat per kolom (f0..f6) dan bekerja
// di sisi browser terhadap teks tampilan (tanggal dd/mm/yyyy, "Blok ...",
// dropdown exact-match). Helper ini mereplikasi perilaku yang sama persis
// di PHP terhadap baris tampilan, sehingga hasil export selalu sama dengan
// baris yang sedang terlihat di layar.

if (!function_exists('transaksi_get_filters')) {

    // Ambil & bersihkan parameter filter kolom dari $_GET (f0..f6)
    function transaksi_get_filters()
    {
        $filters = [];
        for ($i = 0; $i <= 6; $i++) {
            $key = 'f' . $i;
            $val = $_GET[$key] ?? '';
            $filters[$key] = is_scalar($val) ? trim((string) $val) : '';
        }
        return $filters;
    }

    function transaksi_filter_active($f)
    {
        foreach ($f as $v) {
            if ($v !== '') {
                return true;
            }
        }
        return false;
    }

    function transaksi_format_tanggal($value)
    {
        if ($value === null || $value === '' || $value === '0000-00-00') {
            return '-';
        }
        $ts = strtotime((string) $value);
        return $ts !== false ? date('d/m/Y', $ts) : '-';
    }

    // Bentuk satu baris persis seperti yang ditampilkan di tabel transaksi.php
    function transaksi_display_row($t)
    {
        $nama = $t['konsumen_nama'] ?? '';
        if ($nama === null || $nama === '') {
            $nama = 'Tanpa Nama';
        }

        $cluster = $t['cluster_name'] ?? '';
        if ($cluster === null || $cluster === '') {
            $cluster = 'Shankara Residence';
        }

        return [
            'tgl_booking'     => transaksi_format_tanggal($t['tgl_booking'] ?? ''),
            'nama_konsumen'   => (string) $nama,
            'cluster'         => (string) $cluster,
            'unit'            => 'Blok ' . ($t['no_blok'] ?? ''),
            'skema_bayar'     => (string) ($t['skema_bayar'] ?? ''),
            'status_konsumen' => (string) ($t['status_konsumen'] ?? ''),
            'tgl_akad'        => transaksi_format_tanggal($t['tanggal_akad'] ?? ''),
        ];
    }

    // Query sama dengan transaksi.php, lalu saring di PHP mengikuti filter browser
    function transaksi_list($koneksi, $f)
    {
        $q = "SELECT t.*,
                     COALESCE(k.name_lengkap) AS konsumen_nama,
                     r.no_blok,
                     c.cluster_name
              FROM data_transaksi t
              LEFT JOIN data_konsumen k ON t.id_konsumen = k.id_konsumen
              LEFT JOIN data_rumah r ON t.id_rumah = r.id_rumah
              LEFT JOIN data_cluster c ON r.id_cluster = c.id_cluster
              ORDER BY t.tgl_booking DESC";

        $res = sdb_query($koneksi, $q);
        if (!$res) {
            return [];
        }

        // Kolom 0,1,3,6 = input teks (substring); kolom 2,4,5 = dropdown (exact)
        $colMap = [
            0 => ['key' => 'tgl_booking', 'type' => 'text'],
            1 => ['key' => 'nama_konsumen', 'type' => 'text'],
            2 => ['key' => 'cluster', 'type' => 'select'],
            3 => ['key' => 'unit', 'type' => 'text'],
            4 => ['key' => 'skema_bayar', 'type' => 'select'],
            5 => ['key' => 'status_konsumen', 'type' => 'select'],
            6 => ['key' => 'tgl_akad', 'type' => 'text'],
        ];

        $rows = [];
        while ($t = sdb_fetch_assoc($res)) {
            $d = transaksi_display_row($t);
            $show = true;
            foreach ($colMap as $col => $meta) {
                $needle = $f['f' . $col] ?? '';
                if ($needle === '') {
                    continue;
                }
                $val = $d[$meta['key']];
                if ($meta['type'] === 'select') {
                    if (mb_strtolower($val) !== mb_strtolower($needle)) {
                        $show = false;
                        break;
                    }
                } elseif (mb_stripos($val, $needle) === false) {
                    $show = false;
                    break;
                }
            }
            if ($show) {
                $rows[] = $d;
            }
        }
        return $rows;
    }

    // Label filter aktif untuk judul/chip dokumen hasil export
    function transaksi_filter_labels($f)
    {
        $names = [
            0 => 'Tgl Booking',
            1 => 'Nama Konsumen',
            2 => 'Cluster',
            3 => 'Unit Rumah',
            4 => 'Skema Bayar',
            5 => 'Status Konsumen',
            6 => 'Tgl Akad',
        ];
        $labels = [];
        foreach ($names as $col => $name) {
            $val = $f['f' . $col] ?? '';
            if ($val !== '') {
                $labels[] = $name . ': ' . $val;
            }
        }
        return $labels;
    }

    /* ------------------------------------------------------------------ */
    /*  Pembangun berkas Excel (.xlsx) asli, murni PHP tanpa library      */
    /*  dan tanpa extension ZipArchive (zip "stored" ditulis manual).     */
    /* ------------------------------------------------------------------ */

    function transaksi_xlsx_escape($value)
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', (string) $value) ?? (string) $value;
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Tulis ZIP format "stored" (tanpa kompresi) murni PHP.
     * @param array<string,string> $files nama file => isi file
     */
    function transaksi_xlsx_zip_store(array $files)
    {
        $out = '';
        $central = '';
        $offset = 0;

        $ts = time();
        $dosTime = ((int) date('H', $ts) << 11) | ((int) date('i', $ts) << 5) | ((int) (date('s', $ts) / 2));
        $year = max(1980, min(2107, (int) date('Y', $ts)));
        $dosDate = (($year - 1980) << 9) | ((int) date('n', $ts) << 5) | (int) date('j', $ts);

        foreach ($files as $name => $content) {
            $crc = (int) unpack('N', hex2bin(hash('crc32b', $content)))[1];
            $size = strlen($content);
            $nameLen = strlen($name);

            $local = pack(
                'VvvvvvVVVvv',
                0x04034b50, // signature PK\003\004
                20,         // version needed
                0x0800,     // flag: UTF-8
                0,          // method: stored
                $dosTime,
                $dosDate,
                $crc,
                $size,
                $size,
                $nameLen,
                0
            ) . $name . $content;

            $central .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50, // signature PK\001\002
                20,
                20,
                0x0800,
                0,
                $dosTime,
                $dosDate,
                $crc,
                $size,
                $size,
                $nameLen,
                0,
                0,
                0,
                0,
                0,
                $offset
            ) . $name;

            $out .= $local;
            $offset += strlen($local);
        }

        $out .= $central;

        $count = count($files);
        $out .= pack(
            'VvvvvVVv',
            0x06054b50, // signature PK\005\006
            0,
            0,
            $count,
            $count,
            strlen($central),
            $offset,
            0
        );

        return $out;
    }

    /**
     * Isi berkas .xlsx untuk baris tampilan transaksi (hasil transaksi_list),
     * sebagai string biner. Kolom: No + 7 kolom sama dengan tabel di layar.
     */
    function transaksi_xlsx_content(array $rows)
    {
        $headers = ['No', 'Tgl Booking', 'Nama Konsumen', 'Cluster', 'Unit Rumah', 'Skema Bayar', 'Status Konsumen', 'Tgl Akad'];
        $keys = ['tgl_booking', 'nama_konsumen', 'cluster', 'unit', 'skema_bayar', 'status_konsumen', 'tgl_akad'];
        $letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
        $widths = [6, 13, 30, 26, 14, 18, 18, 13];

        $sheetData = '<row r="1" ht="30" customHeight="1">';
        foreach ($headers as $i => $header) {
            $sheetData .= '<c r="' . $letters[$i] . '1" s="1" t="inlineStr"><is><t>'
                . transaksi_xlsx_escape($header) . '</t></is></c>';
        }
        $sheetData .= '</row>';

        $no = 1;
        foreach ($rows as $row) {
            $r = $no + 1;
            $sheetData .= '<row r="' . $r . '">';
            $sheetData .= '<c r="A' . $r . '"><v>' . $no . '</v></c>';
            foreach ($keys as $i => $key) {
                $ref = $letters[$i + 1] . $r;
                $value = (string) ($row[$key] ?? '');
                if ($value === '') {
                    $value = '-';
                }
                // Tanggal (B, H) rata biasa; kolom teks panjang dibungkus (style 2)
                $style = ($i === 0 || $i === 6) ? '' : ' s="2"';
                $sheetData .= '<c r="' . $ref . '"' . $style . ' t="inlineStr"><is><t>'
                    . transaksi_xlsx_escape($value) . '</t></is></c>';
            }
            $sheetData .= '</row>';
            $no++;
        }

        $lastRow = count($rows) + 1;
        $colsXml = '';
        foreach ($widths as $i => $w) {
            $col = $i + 1;
            $colsXml .= '<col min="' . $col . '" max="' . $col . '" width="' . $w . '" customWidth="1"/>';
        }

        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1:H' . $lastRow . '"/>'
            . '<sheetViews><sheetView workbookViewId="0">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/>'
            . '</sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . '<cols>' . $colsXml . '</cols>'
            . '<sheetData>' . $sheetData . '</sheetData>'
            . '<autoFilter ref="A1:H' . $lastRow . '"/>'
            . '</worksheet>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2">'
            . '<font><name val="Calibri"/><family val="2"/><sz val="11"/></font>'
            . '<font><name val="Calibri"/><family val="2"/><b/><color rgb="FFFFFFFF"/><sz val="11"/></font>'
            . '</fonts>'
            . '<fills count="3">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF305496"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1">'
            . '<alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0">'
            . '<alignment vertical="center" wrapText="1"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';

        $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Transaksi" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';

        $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';

        $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';

        $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';

        return transaksi_xlsx_zip_store([
            '[Content_Types].xml' => $contentTypes,
            '_rels/.rels' => $rootRels,
            'xl/workbook.xml' => $workbook,
            'xl/_rels/workbook.xml.rels' => $workbookRels,
            'xl/styles.xml' => $styles,
            'xl/worksheets/sheet1.xml' => $sheet,
        ]);
    }
}
