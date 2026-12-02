<?php
declare(strict_types=1);

use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;

function qr_data_uri(string $token): string
{
    $qr = QrCode::create(verify_url($token))->setSize(320)->setMargin(8);
    $result = (new PngWriter())->write($qr);
    return $result->getDataUri();
}

function render_pdf(string $kind, array $snapshot, ?string $token = null, bool $preview = false): string
{
    $html = $kind === 'diploma'
        ? render_diploma_html($snapshot, $token, $preview)
        : render_transcript_html($snapshot, $preview, $token);
    return pdf_from_html($kind, $html);
}

function pdf_from_html(string $kind, string $html): string
{
    $pdf = new Dompdf(dompdf_options());
    register_document_fonts($pdf->getFontMetrics());
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', $kind === 'diploma' ? 'landscape' : 'portrait');
    $pdf->render();
    return $pdf->output();
}

function dompdf_options(): Options
{
    $storage = (string) app_config()['storage_root'];
    $options = new Options();
    $options->set('isRemoteEnabled', false);
    $options->set('isPhpEnabled', false);
    $options->set('chroot', [APP_ROOT, $storage]);
    $options->set('tempDir', $storage);
    $options->set('fontCache', $storage);
    $options->set('fontDir', $storage);
    return $options;
}

// Cambria milik Microsoft dan tidak boleh disebarkan bersama kode: Admin menaruh berkasnya di storage/fonts.
// Tanpa berkas itu transkrip dicetak dengan Times.
function document_font_files(): array
{
    $dir = rtrim((string) app_config()['storage_root'], '/\\') . '/fonts';
    return [
        'normal' => [$dir . '/cambria.ttf', 'normal', 'normal'],
        'bold' => [$dir . '/cambriab.ttf', 'bold', 'normal'],
        'italic' => [$dir . '/cambriai.ttf', 'normal', 'italic'],
        'bold_italic' => [$dir . '/cambriaz.ttf', 'bold', 'italic'],
    ];
}

function cambria_installed(): bool
{
    return is_file(document_font_files()['normal'][0]);
}

function register_document_fonts(\Dompdf\FontMetrics $metrics): void
{
    if (!cambria_installed()) return;
    $families = $metrics->getFontFamilies();
    foreach (document_font_files() as $variant => [$path, $weight, $style]) {
        // registerFont memproses ulang font setiap kali dipanggil, jadi lewati varian yang sudah terdaftar.
        if (!is_file($path) || isset($families['cambria'][$variant])) continue;
        $metrics->registerFont(['family'=>'Cambria', 'weight'=>$weight, 'style'=>$style], (string) realpath($path));
    }
}

function transcript_font_family(): string
{
    return cambria_installed() ? '"Cambria","Times New Roman",serif' : '"Times New Roman",serif';
}

function template_background_img_tag(string $kind): string
{
    static $cache = [];
    $background = template_background_path($kind);
    if ($background === null) return '';
    $cacheKey = $background . '|' . (int) @filemtime($background);
    if (!isset($cache[$cacheKey])) {
        $mime = (string) array_search(pathinfo($background, PATHINFO_EXTENSION), TEMPLATE_BACKGROUND_TYPES, true);
        $cache = [$cacheKey => '<img class="blanko-image" src="data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($background)) . '" alt="">'];
    }
    return $cache[$cacheKey];
}

// Dokumen terbit digambar ulang dari snapshot penerbitannya di atas pindaian blanko, hanya untuk dilihat di layar.
function document_blanko_html(array $document): string
{
    $background = template_background_path($document['kind']);
    if ($background === null) throw new DomainException('Latar blanko ' . ($document['kind'] === 'diploma' ? 'ijazah' : 'transkrip') . ' belum diunggah. Unggah di menu Template.');
    $snapshot = json_decode($document['snapshot_json'], true, 512, JSON_THROW_ON_ERROR);
    $html = $document['kind'] === 'diploma'
        ? render_diploma_html($snapshot, $document['qr_token'] ?: null, false)
        : render_transcript_html($snapshot, false, $document['qr_token'] ?: null);
    $hasBlanko = str_contains($html, 'class="blanko-image"');
    $image = $hasBlanko ? '' : template_background_img_tag($document['kind']);
    $label = '<div class="blanko-label">Simulasi di atas blanko &middot; jangan dicetak pada blanko asli</div>';
    $style = ($hasBlanko ? '' : '.blanko-image{position:absolute;left:0;top:0;width:100%;height:100%}') . '.blanko-label{position:absolute;right:3mm;bottom:2mm;z-index:3;font:6.5pt Arial,sans-serif;color:#b00020;background:#fff;padding:.6mm 1.5mm;border:.4pt solid #b00020}</style>';
    return str_replace(['</style>', '<div class="page">'], [$style, '<div class="page">' . $image], preg_replace('#</div></body></html>$#', $label . '</div></body></html>', $html));
}

function sample_template_snapshot(array $template): array
{
    $program = $template['program_code'];
    $sample = ['nim'=>'0012345678','name'=>'Contoh Lulusan','birth_place'=>'Makassar','birth_date'=>'2002-04-18','program_code'=>$program,'graduation_date'=>'2026-08-15','diploma_number'=>'CONTOH-NOMOR-001','issue_date'=>'2026-09-01','thesis_title'=>'Contoh judul skripsi','official_credits'=>'6','official_gpa'=>'3.50'];
    $grades = [
        ['course_code'=>'MK001','course_name'=>'Pengantar Akuntansi','credits'=>3,'grade_letter'=>'A','grade_weight'=>4],
        ['course_code'=>'MK002','course_name'=>'Mata Kuliah Kedua','credits'=>3,'grade_letter'=>'B','grade_weight'=>3],
    ];
    if ($template['kind'] === 'transcript') {
        // Transkrip dicontohkan dengan daftar penuh agar kepadatan tabel satu lembar terlihat.
        $grades = sample_transcript_grades($program);
        $summary = grade_summary($grades);
        $sample['official_credits'] = (string) $summary['credits'];
        $sample['official_gpa'] = number_format((float) $summary['gpa'], 2, '.', '');
        $sample['thesis_title'] = 'Contoh judul skripsi yang cukup panjang untuk melihat pemisahan baris pada transkrip';
    }
    return ['graduate'=>$sample,'grades'=>$grades,'template'=>$template,'summary'=>grade_summary($grades)];
}

function sample_transcript_grades(string $program): array
{
    $scale = grade_scale();
    $letters = array_slice(array_keys($scale), 0, 3) ?: ['A'];
    $courses = curriculum_for($program);
    if (!$courses) {
        $names = ['Pendidikan Agama','Pendidikan Pancasila','Bahasa Indonesia','Bahasa Inggris','Pengantar Akuntansi','Pengantar Ekonomi','Pengantar Bisnis','Pengantar Manajemen','Kewirausahaan','Statistik Bisnis','Manajemen Sumber Daya Manusia','Manajemen Keuangan','Manajemen Pemasaran','Sistem Informasi Manajemen','Metode Penelitian'];
        for ($i = 1; $i <= 50; $i++) $courses[] = ['course_code'=>sprintf('MK%03d', $i), 'course_name'=>$names[($i - 1) % count($names)] . ($i > count($names) ? ' ' . intdiv($i - 1, count($names)) + 1 : ''), 'credits'=>$i === 50 ? 6 : 3];
    }
    $grades = [];
    foreach (array_values($courses) as $index => $course) {
        $letter = (string) $letters[$index % count($letters)];
        $grades[] = ['course_code'=>$course['course_code'], 'course_name'=>$course['course_name'], 'credits'=>(float) $course['credits'], 'grade_letter'=>$letter, 'grade_weight'=>$scale[$letter] ?? 4];
    }
    return $grades;
}
// Gelar prodi ditambahkan ke nama, kecuali nama di data lulusan sudah diakhiri gelar itu (misalnya "..., S.M." atau "... SM").
function name_with_degree(string $name, string $suffix): string
{
    $name = trim($name);
    $parts = array_filter(preg_split('/[.\s]+/', $suffix) ?: [], 'strlen');
    if (!$parts) return $name;
    $pattern = '/(?:^|[,\s])' . implode('\.?\s*', array_map(static fn($part) => preg_quote($part, '/'), $parts)) . '\.?\s*$/iu';
    return preg_match($pattern, $name) ? $name : $name . ', ' . $suffix;
}

function diploma_field_values(array $snapshot): array
{
    $graduate = $snapshot['graduate'];
    $texts = $snapshot['template']['settings']['texts'];
    $program = programs()[$graduate['program_code']] ?? ['suffix'=>''];
    return [
        'number' => 'Nomor Ijazah Nasional : ' . $graduate['diploma_number'],
        'institution_accreditation' => $texts['institution_accreditation'],
        'opening' => $texts['opening'],
        'name' => name_with_degree((string) $graduate['name'], (string) $program['suffix']),
        'identity' => 'Lahir di ' . $graduate['birth_place'] . ', ' . format_date_id($graduate['birth_date']) . ' | NIM : ' . $graduate['nim'],
        'study' => $texts['study'],
        'program' => $texts['program'],
        'program_accreditation' => $texts['program_accreditation'],
        'confer' => $texts['confer'],
        'degree' => $texts['degree'],
        'rights' => $texts['rights'],
        'issue' => 'Diberikan di ' . (trim((string) ($texts['issue_place'] ?? '')) ?: 'Makassar') . ', ' . format_date_id($graduate['issue_date']),
        'left_role' => $texts['left_role'],
        'right_role' => $texts['right_role'],
        'left_name' => $texts['left_name'],
        'right_name' => $texts['right_name'],
        'left_nidn' => $texts['left_nidn'],
        'right_nidn' => $texts['right_nidn'],
    ];
}

function render_diploma_html(array $snapshot, ?string $token, bool $preview): string
{
    $template = $snapshot['template']['settings'];
    $values = diploma_field_values($snapshot);
    $fieldHtml = '';
    foreach ($template['fields'] as $key => $field) {
        $value = trim((string) ($values[$key] ?? ''));
        if ($value === '') continue;
        $style = sprintf('left:%smm;top:%smm;width:%smm;font-size:%spt;text-align:%s;', (float) $field['x'], (float) $field['y'], (float) $field['w'], (float) $field['pt'], $field['align']);
        $fieldHtml .= '<div class="field" style="' . h($style) . '">' . h($value) . '</div>';
    }
    $qrHtml = '';
    $qr = $template['qr'] ?? ['enabled'=>false];
    if (!$preview && $token && !empty($qr['enabled'])) {
        $style = sprintf('left:%smm;top:%smm;width:%smm;height:%smm;', (float) $qr['x'], (float) $qr['y'], (float) $qr['size'], (float) $qr['size']);
        $qrHtml = '<img alt="QR verifikasi" class="qr" style="' . h($style) . '" src="' . h(qr_data_uri($token)) . '">';
    } elseif ($preview) {
        $style = sprintf('left:%smm;top:%smm;width:%smm;height:%smm;', (float) $qr['x'], (float) $qr['y'], (float) $qr['size'], (float) $qr['size']);
        $qrHtml = '<div class="qr qr-preview" style="' . h($style) . '">PANDUAN QR</div>';
    }
    $draft = $preview ? '<div class="draft">PRATINJAU</div>' : '';
    return '<!doctype html><html><head><meta charset="utf-8"><style>
        @page{size:A4 landscape;margin:0}
        html,body{margin:0;padding:0;width:297mm;height:210mm;background:#fff;color:#080808}
        body{font-family:"Times New Roman",serif}
        .page{position:relative;width:297mm;height:210mm;overflow:hidden}
        .field{position:absolute;line-height:1.08;white-space:normal;overflow-wrap:break-word}
        .qr{position:absolute}
        .qr-preview{box-sizing:border-box;border:.5pt dashed #555;color:#555;font:8pt Arial;display:table;text-align:center;line-height:1}
        .draft{position:absolute;top:92mm;left:70mm;width:157mm;text-align:center;font:32pt Arial;color:#d9d9d9;z-index:-1}
        </style></head><body><div class="page">' . $draft . $fieldHtml . $qrHtml . '</div></body></html>';
}

function transcript_field_values(array $snapshot): array
{
    $graduate = $snapshot['graduate'];
    $texts = $snapshot['template']['settings']['texts'];
    return [
        'title' => $texts['title'],
        'number' => '',
        'program_accreditation' => $texts['program_accreditation'],
        'issue' => (trim((string) $texts['issue_place']) ?: 'Makassar') . ', ' . format_date_id((string) $graduate['issue_date']),
        'signer_role' => $texts['signer_role'],
        'signer_name' => $texts['signer_name'],
        'signer_nidn' => $texts['signer_nidn'],
    ];
}
function format_credits(float $credits): string
{
    return floor($credits) == $credits ? number_format($credits, 0, ',', '.') : rtrim(rtrim(number_format($credits, 2, ',', '.'), '0'), ',');
}

const IDENTITY_NAME_MIN_PT = 7.0;

// Nama dicetak satu baris: huruf nama diperkecil bila perlu agar blok identitas tidak memanjang dan menimpa bagian di bawahnya.
function transcript_name_style(string $name, array $field): string
{
    $pt = (float) $field['pt'];
    $width = (float) $field['w'] * 0.34 - 0.5;
    $fitted = $pt;
    while ($fitted > IDENTITY_NAME_MIN_PT && text_width_mm($name, $fitted, true) > $width) $fitted -= 0.25;
    if (text_width_mm($name, $fitted, true) > $width) return '';
    return ' style="white-space:nowrap' . ($fitted < $pt ? ';font-size:' . round($fitted / $pt, 3) . 'em' : '') . '"';
}

// Nama yang tetap tidak muat satu baris walau sudah 7 pt akan terbungkus dan dapat menimpa bagian di bawah blok identitas.
function transcript_name_fits(array $graduate): bool
{
    $template = active_template('transcript', (string) $graduate['program_code']);
    return $template === null || transcript_name_style((string) $graduate['name'], $template['settings']['fields']['identity']) !== '';
}

function transcript_identity_html(array $graduate, ?array $field = null): string
{
    $program = programs()[$graduate['program_code']]['label'] ?? $graduate['program_code'];
    $ttl = trim($graduate['birth_place'] . ', ' . format_date_id((string) $graduate['birth_date']), ', ');
    $nameStyle = $field !== null ? transcript_name_style((string) $graduate['name'], $field) : '';
    $row = static fn(string $l1, string $v1, string $l2, string $v2, bool $boldLeft = false) => '<tr>'
        . '<td class="id-lbl">' . h($l1) . '</td><td class="id-sep">:</td><td class="id-val id-wide' . ($boldLeft ? ' id-bold' : '') . '"' . ($boldLeft ? $nameStyle : '') . '>' . h($v1 !== '' ? $v1 : '-') . '</td>'
        . '<td class="id-gap"></td>'
        . '<td class="id-lbl">' . h($l2) . '</td><td class="id-sep">:</td><td class="id-val">' . h($v2 !== '' ? $v2 : '-') . '</td>'
        . '</tr>';
    return '<table class="tr-identity">'
        . $row('Nama Mahasiswa', (string) $graduate['name'], 'Program Studi', (string) $program, true)
        . $row('Tempat, Tgl. Lahir', $ttl, 'Tanggal Yudisium', format_date_id((string) $graduate['graduation_date']))
        . $row('NIM', (string) $graduate['nim'], 'Nomor Ijazah Nasional', (string) $graduate['diploma_number'])
        . '</table>';
}

function transcript_summary_html(array $snapshot, bool $hasThesis = false): string
{
    $graduate = $snapshot['graduate'];
    $official = has_official_totals($graduate);
    $credits = $official ? (float) $graduate['official_credits'] : (float) $snapshot['summary']['credits'];
    $gpa = $official ? (float) $graduate['official_gpa'] : $snapshot['summary']['gpa'];
    $cls = $hasThesis ? 'tr-summary has-thesis' : 'tr-summary';
    return '<table class="' . $cls . '"><tr><td class="s-half"><span class="s-label">Jumlah SKS :</span><span class="s-value">' . h(format_credits($credits)) . '</span></td><td class="s-gap"></td><td class="s-half"><span class="s-label">Indeks Prestasi Kumulatif (IPK) :</span><span class="s-value">' . h($gpa === null ? '-' : number_format((float) $gpa, 2, ',', '.')) . '</span></td></tr></table>';
}

function transcript_thesis_html(array $snapshot): string
{
    $title = trim((string) $snapshot['graduate']['thesis_title']);
    if (empty($snapshot['template']['settings']['show_thesis']) || $title === '') return '';
    return '<table class="tr-thesis"><tr><td class="t-label">Judul Skripsi</td><td class="t-sep">:</td><td class="t-text">' . h($title) . '</td></tr></table>';
}
function transcript_font_metrics(): array
{
    static $pair = null;
    if ($pair === null) {
        $metrics = (new Dompdf(dompdf_options()))->getFontMetrics();
        register_document_fonts($metrics);
        $pair = [$metrics, $metrics->getFont(cambria_installed() ? 'cambria' : 'serif')];
    }
    return $pair;
}

// Lebar dan tinggi baris teks (mm) menurut metrik font aktual yang dipakai Dompdf saat mencetak.
function text_width_mm(string $text, float $pt, bool $bold = false): float
{
    [$metrics, $font] = transcript_font_metrics();
    if ($bold) $font = $metrics->getFont(cambria_installed() ? 'cambria' : 'serif', 'bold') ?: $font;
    return $metrics->getTextWidth($text, $font, $pt) * 25.4 / 72;
}

function text_line_height_mm(float $pt): float
{
    [$metrics, $font] = transcript_font_metrics();
    return $metrics->getFontHeight($font, $pt) * 25.4 / 72 * 1.05;
}

function wrapped_line_count(string $text, float $widthMm, float $pt): int
{
    $lines = 1;
    $current = '';
    foreach (preg_split('/\s+/', trim($text)) ?: [] as $word) {
        $candidate = $current === '' ? $word : $current . ' ' . $word;
        if ($current !== '' && text_width_mm($candidate, $pt) > $widthMm) {
            $lines++;
            $current = $word;
        } else {
            $current = $candidate;
        }
    }
    return $lines;
}

// Tambahan tinggi vertikal per baris tabel di Dompdf (padding atas-bawah + ketebalan garis border).
const GRADE_ROW_PADDING_MM = 0.62;

// Tinggi tabel nilai (mm): diukur terpisah untuk kolom kiri dan kanan sesuai metrik font aktual Dompdf.
function grades_table_height(array $left, array $right, float $widthMm, float $pt, float $row): float
{
    $line = text_line_height_mm($pt);
    $nameWidth = $widthMm * 0.49 * 0.62 - 2.2;
    $cellMin = $row > 0 ? $row + GRADE_ROW_PADDING_MM : 0.0;
    $rows = max(1, count($left), count($right));
    $columnHeight = static function (array $items) use ($rows, $nameWidth, $pt, $line, $cellMin): float {
        $height = max($cellMin, $line + 0.85);
        for ($i = 0; $i < $rows; $i++) {
            $lines = isset($items[$i]) ? wrapped_line_count((string) $items[$i]['course_name'], $nameWidth, $pt) : 1;
            $height += max($cellMin, $lines * $line + GRADE_ROW_PADDING_MM);
        }
        return $height + 0.9;
    };
    return max($columnHeight($left), $right ? $columnHeight($right) : 0.0);
}

// Jika tabel tidak muat: tinggi baris diturunkan lebih dahulu, baru ukuran huruf. Mengembalikan [huruf pt, tinggi baris mm].
function fit_grades_table(array $left, array $right, array $field): array
{
    $limit = (float) $field['h'] * 0.97;
    $wantedRow = (float) ($field['row'] ?? 0);
    for ($pt = (float) $field['pt']; $pt >= 5; $pt -= 0.25) {
        if (grades_table_height($left, $right, (float) $field['w'], $pt, 0) > $limit) continue;
        if (grades_table_height($left, $right, (float) $field['w'], $pt, $wantedRow) <= $limit) return [$pt, $wantedRow];
        [$low, $high] = [0.0, $wantedRow];
        for ($i = 0; $i < 20; $i++) {
            $middle = ($low + $high) / 2;
            if (grades_table_height($left, $right, (float) $field['w'], $pt, $middle) <= $limit) $low = $middle;
            else $high = $middle;
        }
        return [$pt, floor($low * 10) / 10];
    }
    return [5.0, 0.0];
}
// Mengembalikan [HTML tabel dua kolom, ukuran huruf, tinggi baris] yang dipakai agar muat di area tabel.
function transcript_grades_html(array $grades, array $field): array
{
    $half = (int) ceil(count($grades) / 2);
    $left = array_slice($grades, 0, $half);
    $right = array_slice($grades, $half);
    [$pt, $row] = fit_grades_table($left, $right, $field);
    $count = max(1, $half);
    $nameWidth = (float) $field['w'] * 0.494 * 0.63 - 2.4;
    $lineMm = text_line_height_mm($pt);
    $headHeight = $row > 0 ? ' style="height:' . $row . 'mm"' : '';
    $rowStyles = [];
    for ($i = 0; $i < $count; $i++) {
        $lLines = isset($left[$i]) ? wrapped_line_count((string) $left[$i]['course_name'], $nameWidth, $pt) : 1;
        $rLines = isset($right[$i]) ? wrapped_line_count((string) $right[$i]['course_name'], $nameWidth, $pt) : 1;
        $pairLines = max($lLines, $rLines);
        if ($pairLines > 1) {
            $rowStyles[$i] = ' style="height:' . round(max($row, $pairLines * $lineMm), 1) . 'mm"';
        } else {
            $rowStyles[$i] = $headHeight;
        }
    }
    $table = static function (array $rows) use ($count, $headHeight, $rowStyles): string {
        $html = '<table class="tr-grades"><thead><tr><th class="g-code"' . $headHeight . '>Kode</th><th class="g-name"' . $headHeight . '>Mata Kuliah</th><th class="g-sks"' . $headHeight . '>SKS</th><th class="g-grade"' . $headHeight . '>Nilai</th></tr></thead><tbody>';
        for ($i = 0; $i < $count; $i++) {
            $grade = $rows[$i] ?? null;
            $height = $rowStyles[$i];
            $html .= $grade
                ? '<tr><td class="g-code"' . $height . '>' . h($grade['course_code']) . '</td><td class="g-name"' . $height . '>' . h($grade['course_name']) . '</td><td class="g-sks"' . $height . '>' . h(format_credits((float) $grade['credits'])) . '</td><td class="g-grade"' . $height . '>' . h($grade['grade_letter']) . '</td></tr>'
                : '<tr><td class="g-code"' . $height . '>&nbsp;</td><td class="g-name"' . $height . '></td><td class="g-sks"' . $height . '></td><td class="g-grade"' . $height . '></td></tr>';
        }
        return $html . '</tbody></table>';
    };
    $html = '<table class="tr-grades-wrap"><tr><td class="g-half">' . $table($left) . '</td><td class="g-gap"></td><td class="g-half">' . $table($right) . '</td></tr></table>';
    return [$html, $pt, $row];
}
function transcript_block_html(array $snapshot): array
{
    [$grades, $pt, $row] = transcript_grades_html($snapshot['grades'], $snapshot['template']['settings']['fields']['grades']);
    $thesis = transcript_thesis_html($snapshot);
    $summary = transcript_summary_html($snapshot, $thesis !== '');
    return [
        'identity' => transcript_identity_html($snapshot['graduate'], $snapshot['template']['settings']['fields']['identity']),
        'grades' => '<div class="tr-ledger">' . $grades . $summary . $thesis . '</div>',
        'summary' => '',
        'thesis' => '',
        'grades_pt' => $pt,
        'grades_row' => $row,
    ];
}
const TRANSCRIPT_BLOCK_CSS = '.tr-identity{width:100%;border-collapse:collapse;color:#000;margin-top:.8mm}.tr-identity td{padding:.55mm 0;vertical-align:top;color:#000;line-height:1.22}
.tr-identity td.id-lbl{width:16.5%;white-space:nowrap}.tr-identity td.id-sep{width:2%;text-align:center}.tr-identity td.id-val{width:26%}.tr-identity td.id-val.id-wide{width:34%}.tr-identity td.id-bold{font-weight:bold}.tr-identity td.id-gap{width:3%}
.tr-ledger{width:100%;color:#000}
.tr-grades-wrap{width:100%;border-collapse:collapse}.tr-grades-wrap td.g-half{width:49.4%;vertical-align:top;padding:0}.tr-grades-wrap td.g-gap{width:1.2%;padding:0;border-top:.85pt solid #000}
.tr-grades{width:100%;border-collapse:collapse;line-height:1.05;color:#000;border-top:.85pt solid #000}
.tr-grades-wrap td.g-half:first-child .tr-grades{border-left:.75pt solid #000;border-right:.5pt solid #000}
.tr-grades-wrap td.g-half:last-child .tr-grades{border-left:.5pt solid #000;border-right:.75pt solid #000}
.tr-grades th{color:#000;font-size:.82em;letter-spacing:.04em;text-transform:uppercase;font-weight:bold;padding:.45mm .9mm;text-align:center;vertical-align:middle;border:.35pt solid #000;border-top:.85pt solid #000;border-bottom:.7pt solid #000}
.tr-grades td{color:#000;padding:.2mm .9mm;border:.35pt solid #000;vertical-align:middle}
.tr-grades th:first-child,.tr-grades td:first-child{border-left:inherit}.tr-grades th:last-child,.tr-grades td:last-child{border-right:inherit}
.tr-grades .g-code{width:17%;white-space:nowrap;text-align:center}.tr-grades .g-name{width:63%}.tr-grades td.g-name{text-align:left;padding-left:1.3mm}.tr-grades .g-sks{width:9%;text-align:center}.tr-grades .g-grade{width:11%;text-align:center}
.tr-summary{width:100%;border-collapse:collapse;color:#000;border-top:.75pt solid #000;border-bottom:.85pt solid #000;border-left:.75pt solid #000;border-right:.75pt solid #000}.tr-summary.has-thesis{border-bottom:.5pt solid #000}
.tr-summary td.s-half{width:49.4%;padding:1.35mm 2.2mm;vertical-align:middle;text-align:center;border-top:.75pt solid #000}.tr-summary td.s-half:first-child{border-right:.5pt solid #000}.tr-summary td.s-half:last-child{border-left:.5pt solid #000}.tr-summary td.s-gap{width:1.2%;padding:0;border-top:.75pt solid #000}
.s-label{font-size:.92em;font-weight:bold;color:#000}.s-value{font-weight:bold;font-size:1.05em;padding-left:1.4mm;color:#000}
.tr-thesis{width:100%;border-collapse:collapse;color:#000;border-left:.75pt solid #000;border-right:.75pt solid #000;border-bottom:.85pt solid #000}.tr-thesis td{padding:1.6mm 0;vertical-align:top;color:#000;line-height:1.28}.tr-thesis td.t-label{width:20.5mm;padding-left:2.5mm;font-weight:bold;white-space:nowrap}.tr-thesis td.t-sep{width:3mm;text-align:center;font-weight:bold}.tr-thesis td.t-text{padding-right:3mm;font-style:italic}';

function render_transcript_html(array $snapshot, bool $preview, ?string $token = null): string
{
    $template = $snapshot['template']['settings'];
    $values = transcript_field_values($snapshot);
    $blocks = transcript_block_html($snapshot);
    $classes = ['title'=>'title', 'number'=>'muted', 'program_accreditation'=>'muted', 'signer_name'=>'signer'];
    $titleField = $template['fields']['title'] ?? null;
    $issueY = isset($template['fields']['issue']) ? (float) $template['fields']['issue']['y'] : 292.0;
    $fieldHtml = '';
    foreach ($template['fields'] as $key => $field) {
        $size = $key === 'grades' ? $blocks['grades_pt'] : (float) $field['pt'];
        $top = (float) $field['y'];
        if ($key === 'number' && $titleField !== null && abs((float) $field['x'] - (float) $titleField['x']) < 30) {
            $top = max($top, (float) $titleField['y'] + (float) $titleField['pt'] * 0.46);
        }
        $style = sprintf('left:%smm;top:%smm;width:%smm;font-size:%spt;text-align:%s;', (float) $field['x'], $top, (float) $field['w'], $size, $field['align']);
        if (isset($blocks[$key])) {
            if ($blocks[$key] === '') continue;
            $maxHeight = '';
            if (isset($field['h'])) {
                $limitH = $key === 'grades'
                    ? max((float) $field['h'], min((float) $field['h'] + 26.0, ($issueY > $top + 60 ? $issueY - $top - 2.0 : 292.0 - $top)))
                    : (float) $field['h'];
                $maxHeight = sprintf('max-height:%smm;', $limitH);
            }
            $fieldHtml .= '<div class="field block" style="' . h($style . $maxHeight) . '">' . $blocks[$key] . '</div>';
            continue;
        }
        $value = trim((string) ($values[$key] ?? ''));
        if ($value === '') continue;
        $fieldHtml .= '<div class="field ' . ($classes[$key] ?? '') . '" style="' . h($style) . '">' . h($value) . '</div>';
    }
    $qrHtml = '';
    $qr = $template['qr'] ?? ['enabled'=>false, 'x'=>14, 'y'=>258, 'size'=>22];
    $qrX = (float) $qr['x'];
    $qrY = (float) $qr['y'];
    $qrSize = (float) $qr['size'];
    $captionStyle = sprintf('left:%smm;top:%smm;width:%smm;', $qrX - 8.0, max(0.0, $qrY - 4.4), $qrSize + 16.0);
    $boxStyle = sprintf('left:%smm;top:%smm;width:%smm;height:%smm;', $qrX, $qrY, $qrSize, $qrSize);
    if (!$preview && $token && !empty($qr['enabled'])) {
        $qrHtml = '<div class="qr-caption" style="' . h($captionStyle) . '">QR Verifikasi</div><img alt="QR verifikasi" class="qr" style="' . h($boxStyle) . '" src="' . h(qr_data_uri($token)) . '">';
    } elseif ($preview) {
        $qrHtml = '<div class="qr-caption" style="' . h($captionStyle) . '">QR Verifikasi</div><div class="qr qr-preview" style="' . h($boxStyle) . '">PANDUAN QR</div>';
    }
    $blanko = !empty($template['print_background']) ? template_background_img_tag('transcript') : '';
    $draft = $preview ? '<div class="draft">PRATINJAU</div>' : '';
    return '<!doctype html><html><head><meta charset="utf-8"><style>
        @page{size:A4 portrait;margin:0}
        html,body{margin:0;padding:0;width:210mm;height:297mm;background:#fff;color:#000}
        body{font-family:' . transcript_font_family() . '}
        .page{position:relative;width:210mm;height:297mm;overflow:hidden}
        .blanko-image{position:absolute;left:0;top:0;width:210mm;height:297mm;z-index:0}
        .field{position:absolute;z-index:2;line-height:1.2;white-space:normal;overflow-wrap:break-word}
        .field.block{overflow:hidden}
        .qr{position:absolute;z-index:2}
        .qr-caption{position:absolute;z-index:2;font-size:8.5pt;line-height:1.1;text-align:center;white-space:nowrap;color:#000}
        .qr-preview{box-sizing:border-box;border:.5pt dashed #555;color:#555;font:8pt Arial;display:table;text-align:center;line-height:1}
        .title{font-weight:bold;letter-spacing:.12em;line-height:1}
        .muted{color:#000;letter-spacing:.01em}
        .signer{font-weight:bold;text-decoration:underline}
        .draft{position:absolute;z-index:1;top:140mm;left:30mm;width:150mm;text-align:center;font:32pt Arial;color:rgba(0,0,0,.08)}
        ' . TRANSCRIPT_BLOCK_CSS . '
        </style></head><body><div class="page">' . $blanko . $draft . $fieldHtml . $qrHtml . '</div></body></html>';
}