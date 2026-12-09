<?php
// Reporte en PDF con las respuestas de un evaluado (para el psicólogo responsable).
require __DIR__ . '/../inc.php';
require_role('admin');
require __DIR__ . '/../lib/fpdf/fpdf.php';
$db = db();

function pdf_txt($s): string {
    $s = (string)$s;
    $s = strtr($s, ["\u{2192}" => '->', "\u{2013}" => '-', "\u{2026}" => '...', "\u{2264}" => '<=', "\u{2265}" => '>=']);
    if (function_exists('iconv')) { $r = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s); if ($r !== false) return $r; }
    return preg_replace('/[^\x20-\x7E\n]/', '?', $s);
}

class ReportePDF extends FPDF {
    function Header() {
        $this->SetFillColor(47, 120, 196); $this->Rect(0, 0, $this->w, 18, 'F');
        $this->SetTextColor(255, 255, 255); $this->SetFont('Helvetica', 'B', 15); $this->SetXY(15, 5); $this->Cell(24, 8, 'DPRH');
        $this->SetFont('Helvetica', '', 9); $this->SetXY(38, 6.4); $this->Cell(0, 6, pdf_txt('Dirección de Personal y Recursos Humanos, S.C.P.'));
        $this->SetTextColor(38, 48, 59); $this->SetY(24);
    }
    function Footer() {
        $this->SetY(-12); $this->SetFont('Helvetica', '', 8); $this->SetTextColor(110, 110, 110);
        $this->Cell(120, 6, pdf_txt('Documento confidencial · Uso exclusivo del psicólogo responsable'), 0, 0, 'L');
        $this->Cell(0, 6, pdf_txt('Página ') . $this->PageNo() . ' de {nb}', 0, 0, 'R');
    }
    // Número de líneas que ocupará $txt en una celda de ancho $w (tutorial oficial de FPDF)
    function NbLines($w, $txt) {
        $cw = $this->CurrentFont['cw'];
        if ($w == 0) $w = $this->w - $this->rMargin - $this->x;
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', (string)$txt); $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] == "\n") $nb--;
        $sep = -1; $i = 0; $j = 0; $l = 0; $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c == "\n") { $i++; $sep = -1; $j = $i; $l = 0; $nl++; continue; }
            if ($c == ' ') $sep = $i;
            $l += $cw[$c];
            if ($l > $wmax) {
                if ($sep == -1) { if ($i == $j) $i++; } else $i = $sep + 1;
                $sep = -1; $j = $i; $l = 0; $nl++;
            } else $i++;
        }
        return $nl;
    }
}

$st = $db->prepare('SELECT a.id, a.bateria_id, u.usuario, u.nombre, u.expira_en, b.nombre bateria
                    FROM asignaciones a JOIN usuarios u ON u.id = a.usuario_id JOIN baterias b ON b.id = a.bateria_id WHERE a.id = ?');
$st->execute([(int)($_GET['a'] ?? 0)]);
$a = $st->fetch();
if (!$a) { http_response_code(404); exit('Evaluado no encontrado.'); }

$pruebas = $db->prepare('SELECT p.*, (SELECT UNIX_TIMESTAMP(finalizada_en) FROM pruebas_terminadas t WHERE t.asignacion_id = ? AND t.prueba_id = p.id) fin_ts,
                           (SELECT finalizada_en FROM pruebas_terminadas t WHERE t.asignacion_id = ? AND t.prueba_id = p.id) fin,
                           (SELECT iniciada_ts FROM pruebas_iniciadas i WHERE i.asignacion_id = ? AND i.prueba_id = p.id) ini_ts
                         FROM bateria_pruebas bp JOIN pruebas p ON p.id = bp.prueba_id WHERE bp.bateria_id = ? ORDER BY bp.orden');
$pruebas->execute([$a['id'], $a['id'], $a['id'], $a['bateria_id']]);

$pdf = new ReportePDF('P', 'mm', 'Letter');
$pdf->SetMargins(15, 24, 15); $pdf->SetAutoPageBreak(true, 16); $pdf->AliasNbPages();
$pdf->SetTitle(pdf_txt('Reporte de respuestas - ' . $a['usuario']));
$pdf->AddPage();

$AZUL_PROF = [30, 79, 143]; $BEIGE = [233, 222, 194]; $BORDE = [205, 190, 152]; $TINTA = [38, 48, 59];
$W = $pdf->GetPageWidth() - 30;
$col = [12, 88, $W - 100];

$pdf->SetTextColor(...$AZUL_PROF); $pdf->SetFont('Helvetica', 'B', 17);
$pdf->Cell(0, 10, pdf_txt('Reporte de respuestas'), 0, 1);
$pdf->SetTextColor(...$TINTA);
$datos = ['Candidato' => $a['nombre'] ?: '(sin nombre)', 'Usuario' => $a['usuario'], 'Batería' => $a['bateria'],
          'Acceso vigente hasta' => date('d/m/Y H:i', strtotime($a['expira_en'])), 'Reporte generado' => date('d/m/Y H:i')];
foreach ($datos as $k => $v) {
    $pdf->SetFont('Helvetica', 'B', 10); $pdf->Cell(46, 6, pdf_txt($k . ':'));
    $pdf->SetFont('Helvetica', '', 10); $pdf->Cell(0, 6, pdf_txt($v), 0, 1);
}
$pdf->Ln(2); $pdf->SetFont('Helvetica', 'I', 9); $pdf->SetTextColor(90, 90, 90);
$pdf->MultiCell(0, 4.6, pdf_txt('Este reporte solo reúne las respuestas del evaluado. La calificación e interpretación corresponden al psicólogo responsable. Entre corchetes aparece el factor de la opción elegida, cuando la prueba lo define.'));
$pdf->SetTextColor(...$TINTA); $pdf->Ln(3);

$encabezado = function () use ($pdf, $col) {
    $pdf->SetFillColor(47, 120, 196); $pdf->SetTextColor(255, 255, 255); $pdf->SetFont('Helvetica', 'B', 9);
    foreach ([['No.', $col[0]], ['Reactivo', $col[1]], ['Respuesta', $col[2]]] as [$t, $w]) $pdf->Cell($w, 6.5, pdf_txt($t), 1, 0, 'L', true);
    $pdf->Ln(); $pdf->SetTextColor(38, 48, 59); $pdf->SetFont('Helvetica', '', 8.5);
};

foreach ($pruebas->fetchAll() as $p) {
    if ($pdf->GetY() > $pdf->GetPageHeight() - 55) $pdf->AddPage();
    $pdf->SetFillColor(...$BEIGE); $pdf->SetTextColor(...$AZUL_PROF); $pdf->SetFont('Helvetica', 'B', 11.5);
    $pdf->Cell(0, 8, pdf_txt(' ' . $p['nombre']), 0, 1, 'L', true);
    $pdf->SetTextColor(...$TINTA); $pdf->SetFont('Helvetica', '', 9);
    $estado = $p['fin'] ? 'Terminada el ' . date('d/m/Y H:i', strtotime($p['fin'])) : 'Sin terminar';
    if ($p['ini_ts'] && $p['fin_ts']) {
        $usado = max(0, min((int)$p['duracion_segundos'] ?: PHP_INT_MAX, $p['fin_ts'] - $p['ini_ts']));
        $estado .= sprintf(' · Tiempo usado: %d:%02d de %d min', intdiv($usado, 60), $usado % 60, intdiv((int)$p['duracion_segundos'], 60));
    }
    $pdf->Cell(0, 6, pdf_txt($estado), 0, 1); $pdf->Ln(1);

    $rs = $db->prepare('SELECT r.*, x.valor FROM reactivos r LEFT JOIN respuestas x ON x.reactivo_id = r.id AND x.asignacion_id = ? WHERE r.prueba_id = ? ORDER BY r.numero');
    $rs->execute([$a['id'], $p['id']]);
    $encabezado();
    foreach ($rs->fetchAll() as $r) {
        $o = $db->prepare('SELECT clave, texto, factor FROM opciones WHERE reactivo_id = ? ORDER BY orden'); $o->execute([$r['id']]);
        $resp = respuesta_texto($r, $r['valor'], $o->fetchAll());
        $t = [(string)$r['numero'], pdf_txt($r['enunciado']), pdf_txt($resp)];
        $h = max($pdf->NbLines($col[0], $t[0]), $pdf->NbLines($col[1], $t[1]), $pdf->NbLines($col[2], $t[2])) * 4.4 + 1.6;
        if ($h > 190) {   // respuesta muy larga: se imprime en bloque, sin cuadrícula
            $pdf->SetFont('Helvetica', 'B', 8.5); $pdf->MultiCell(0, 4.4, $t[0] . '. ' . $t[1]);
            $pdf->SetFont('Helvetica', '', 8.5); $pdf->MultiCell(0, 4.4, $t[2]); $pdf->Ln(1);
            continue;
        }
        if ($pdf->GetY() + $h > $pdf->GetPageHeight() - 16) { $pdf->AddPage(); $encabezado(); }
        $x = $pdf->GetX(); $y = $pdf->GetY();
        $pdf->SetDrawColor(...$BORDE);
        foreach ($t as $i => $txt) {
            $pdf->Rect($x, $y, $col[$i], $h);
            $pdf->SetXY($x, $y + 0.8);
            if ($i === 2 && $r['valor'] === null) $pdf->SetTextColor(150, 150, 150); else $pdf->SetTextColor(...$TINTA);
            $pdf->MultiCell($col[$i], 4.4, $txt);
            $x += $col[$i];
        }
        $pdf->SetXY(15, $y + $h);
    }
    $pdf->SetDrawColor(0, 0, 0); $pdf->Ln(6);
}

$archivo = 'reporte-' . preg_replace('/[^A-Za-z0-9_-]/', '', $a['usuario']) . '.pdf';
$pdf->Output('D', $archivo);
