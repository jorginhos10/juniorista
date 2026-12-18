<?php

require_once ROOT . '/app/helpers/PdfSimple.php';

/**
 * Epicrisis del paciente en PDF: resumen de su historia clínica (diagnósticos, procedimientos,
 * vacunas y desparasitaciones) y de sus hospitalizaciones, para entregar al propietario o remitir a otro médico.
 */
class EpicrisisPdf {

    private PdfSimple $pdf;
    private float $y = 0;
    private string $pie = '';

    private const IZQ = 40;
    private const DER = 555;     // PdfSimple::ANCHO - 40
    private const FIN = 796;     // límite inferior del contenido (el pie va debajo)

    /**
     * @param array $mascota    fila de HistorialModel::getMascotas()
     * @param array $registros  HistorialModel::getRegistros() (más reciente primero)
     * @param array $hospital   HospitalizacionModel::getPorMascota() con claves 'aplicaciones' y 'observaciones' añadidas
     * @param array $sucursal   FacturacionModel::getSucursal()
     */
    public function generar(array $mascota, array $registros, array $hospital, array $sucursal, string $usuario, array $tipos): PdfSimple {
        $this->pdf = new PdfSimple();
        $this->pie = $sucursal['nombre'] . '  ·  Epicrisis de ' . $mascota['nombre'] . '  ·  Generada el ' . date('d/m/Y H:i') . ' por ' . $usuario;
        $fecha = fn(?string $f) => $f ? date('d/m/Y', strtotime($f)) : '';
        $this->y = 40;

        // Cabecera
        $this->pdf->texto(self::IZQ, $this->y + 14, $sucursal['nombre'], 15, true);
        $detalle = trim(implode('  ·  ', array_filter([$sucursal['direccion'] ?? '', $sucursal['telefono'] ?? '', $sucursal['email'] ?? ''])));
        if ($detalle !== '') $this->pdf->texto(self::IZQ, $this->y + 27, $this->pdf->ajustar($detalle, 330, 8), 8, false, 'L', 0.4);
        $this->pdf->texto(self::DER, $this->y + 14, 'EPICRISIS', 18, true, 'R');
        $this->pdf->texto(self::DER, $this->y + 27, 'Resumen de la historia clínica', 8.5, false, 'R', 0.4);
        $this->y += 38;
        $this->pdf->linea(self::IZQ, $this->y, self::DER, $this->y, 0.2);
        $this->y += 12;

        // Paciente
        $edad = $this->edad($mascota['fecha_nacimiento'] ?? null);
        $ultimoPeso = null;
        foreach ($registros as $r) { if ($r['peso'] !== null) { $ultimoPeso = $r; break; } }
        $this->pdf->rectangulo(self::IZQ, $this->y, self::DER - self::IZQ, 62, 0.95);
        $celdas = [
            [self::IZQ + 8,   'PACIENTE',        $mascota['nombre']],
            [self::IZQ + 140, 'ESPECIE / RAZA',  $mascota['especie'] . ($mascota['raza'] ? ' · ' . $mascota['raza'] : '')],
            [self::IZQ + 310, 'SEXO / EDAD',     ($mascota['sexo'] ? ucfirst($mascota['sexo']) : '—') . ($edad ? ' · ' . $edad : '')],
            [self::IZQ + 8,   'PROPIETARIO',     ($mascota['cliente_nombre'] ?: 'Sin dueño') . (($mascota['cliente_dni'] ?? '') ? ' · Doc. ' . $mascota['cliente_dni'] : '')],
            [self::IZQ + 310, 'TELÉFONO',        $mascota['cliente_telefono'] ?: '—'],
        ];
        foreach ($celdas as $i => [$x, $t, $v]) {
            $fila = $i < 3 ? 0 : 1;
            $yy = $this->y + 12 + $fila * 26;
            $this->pdf->texto($x, $yy, $t, 6.5, true, 'L', 0.4);
            $ancho = ($i === 0 || $i === 3) ? 125 : (($i === 1) ? 160 : 200);
            if ($i === 3) $ancho = 290;
            $this->pdf->texto($x, $yy + 11, $this->pdf->ajustar((string)$v, $ancho, 9, true), 9, true);
        }
        $this->y += 62 + 14;

        // Resumen
        $primera = $registros ? end($registros) : null;
        $this->titulo('Resumen');
        $lineas = [
            'Registros clínicos: ' . count($registros)
                . ($registros ? '   ·   Primera atención: ' . $fecha($primera['fecha']) . '   ·   Última atención: ' . $fecha($registros[0]['fecha']) : ''),
        ];
        if ($ultimoPeso) $lineas[] = 'Último peso registrado: ' . rtrim(rtrim(number_format((float)$ultimoPeso['peso'], 2, '.', ''), '0'), '.') . ' kg (' . $fecha($ultimoPeso['fecha']) . ')';
        if ($hospital) $lineas[] = 'Hospitalizaciones: ' . count($hospital);
        if (!empty($mascota['notas'])) $lineas[] = 'Notas del paciente: ' . $mascota['notas'];
        foreach ($lineas as $l) $this->parrafo($l, 9);
        $proximo = null;
        foreach ($registros as $r) { if ($r['proximo_control'] && $r['proximo_control'] >= date('Y-m-d')) $proximo = $r['proximo_control']; }
        if ($proximo) $this->parrafo('Próximo control programado: ' . $fecha($proximo), 9);
        $this->y += 6;

        // Diagnósticos y atenciones
        $this->titulo('Atenciones y diagnósticos');
        if (!$registros) {
            $this->parrafo('Sin registros clínicos.', 9, false, 0.45);
        }
        foreach ($registros as $r) {
            $tipo = $tipos[$r['tipo']]['label'] ?? ucfirst($r['tipo']);
            $this->espacio(62);
            $this->pdf->texto(self::IZQ, $this->y + 9, $fecha($r['fecha']), 8.5, true);
            $this->pdf->texto(self::IZQ + 62, $this->y + 9, mb_strtoupper($tipo, 'UTF-8'), 7, true, 'L', 0.4);
            $this->pdf->texto(self::IZQ + 140, $this->y + 9, $this->pdf->ajustar((string)$r['motivo'], self::DER - self::IZQ - 140, 9, true), 9, true);
            $this->y += 13;
            $this->campo('Diagnóstico', $r['diagnostico']);
            $this->campo('Tratamiento / plan', $r['tratamiento']);
            if ($r['producto_aplicado']) $this->campo('Producto aplicado', $r['producto_aplicado'] . ($r['lote'] ? ' (lote ' . $r['lote'] . ')' : ''));
            $this->campo('Observaciones', $r['observaciones']);
            $this->y += 3;
            $this->pdf->linea(self::IZQ, $this->y, self::DER, $this->y, 0.88);
            $this->y += 5;
        }

        // Hospitalizaciones
        if ($hospital) {
            $this->y += 4;
            $this->titulo('Hospitalizaciones');
            foreach ($hospital as $h) {
                $this->espacio(54);
                $estado = $h['estado'] === 'internado' ? 'Internado' : ucfirst($h['estado']);
                $this->pdf->texto(self::IZQ, $this->y + 9, $fecha($h['fecha_ingreso']) . ($h['fecha_salida'] ? ' → ' . $fecha($h['fecha_salida']) : ' → en curso'), 8.5, true);
                $this->pdf->texto(self::DER, $this->y + 9, mb_strtoupper($estado, 'UTF-8'), 7, true, 'R', 0.4);
                $this->y += 13;
                $this->campo('Diagnóstico', $h['diagnostico']);
                if ($h['peso'] !== null) $this->campo('Peso al ingreso', rtrim(rtrim(number_format((float)$h['peso'], 2, '.', ''), '0'), '.') . ' kg');
                if ($h['veterinario_nombre']) $this->campo('Médico a cargo', $h['veterinario_nombre']);

                $meds = [];
                foreach ($h['aplicaciones'] as $a) {
                    $meds[trim($a['medicamento'])] = ($meds[trim($a['medicamento'])] ?? 0) + 1;
                }
                if ($meds) {
                    $txt = [];
                    foreach ($meds as $m => $n) $txt[] = $m . ' (' . $n . ($n === 1 ? ' aplicación)' : ' aplicaciones)');
                    $this->campo('Medicamentos aplicados', implode('; ', $txt));
                }
                $evol = array_values(array_filter($h['observaciones'], fn($o) => $o['categoria'] === 'evolucion'));
                if ($evol) {
                    $ult = end($evol);
                    $this->campo('Última evolución', $fecha($ult['fecha']) . ' · ' . $ult['texto']);
                }
                $this->campo('Notas', $h['notas']);
                $this->y += 3;
                $this->pdf->linea(self::IZQ, $this->y, self::DER, $this->y, 0.88);
                $this->y += 5;
            }
        }

        // Firma
        $this->espacio(48);
        $this->y += 30;
        $this->pdf->linea(self::DER - 200, $this->y, self::DER, $this->y, 0.3);
        $this->pdf->texto(self::DER - 100, $this->y + 11, 'Firma y sello del médico veterinario', 8, false, 'C', 0.35);

        $this->pieDePagina();
        return $this->pdf;
    }

    private function titulo(string $t): void {
        $this->espacio(36);
        $this->pdf->rectangulo(self::IZQ, $this->y, self::DER - self::IZQ, 16, 0.90);
        $this->pdf->texto(self::IZQ + 6, $this->y + 11.5, mb_strtoupper($t, 'UTF-8'), 8.5, true);
        $this->y += 22;
    }

    /** «Etiqueta: texto» con ajuste de línea; no escribe nada si el texto está vacío */
    private function campo(string $etiqueta, ?string $texto): void {
        $texto = trim((string)$texto);
        if ($texto === '') return;
        $x = self::IZQ + 8;
        $ancho = self::DER - $x - 4;
        $primera = true;
        foreach ($this->partir($etiqueta . ': ' . preg_replace('/\s+/', ' ', $texto), $ancho, 8.5) as $linea) {
            $this->espacio(12);
            if ($primera) {
                $this->pdf->texto($x, $this->y + 9, $etiqueta . ':', 8.5, true);
                $resto = ltrim(substr($linea, strlen($etiqueta) + 1));
                $this->pdf->texto($x + $this->pdf->ancho($etiqueta . ':', 8.5, true) + 4, $this->y + 9, $resto, 8.5);
                $primera = false;
            } else {
                $this->pdf->texto($x, $this->y + 9, $linea, 8.5);
            }
            $this->y += 11;
        }
    }

    private function parrafo(string $texto, float $tam, bool $negrita = false, float $gris = 0): void {
        foreach ($this->partir($texto, self::DER - self::IZQ - 4, $tam) as $linea) {
            $this->espacio(14);
            $this->pdf->texto(self::IZQ + 2, $this->y + 9, $linea, $tam, $negrita, 'L', $gris);
            $this->y += $tam + 3;
        }
    }

    /** Parte el texto en líneas que quepan en el ancho */
    private function partir(string $texto, float $ancho, float $tam): array {
        $lineas = [];
        $actual = '';
        foreach (preg_split('/\s+/u', trim($texto)) as $palabra) {
            $prueba = $actual === '' ? $palabra : $actual . ' ' . $palabra;
            if ($this->pdf->ancho($prueba, $tam) <= $ancho) {
                $actual = $prueba;
                continue;
            }
            if ($actual !== '') $lineas[] = $actual;
            // palabra más larga que la línea: se corta
            while ($this->pdf->ancho($palabra, $tam) > $ancho) {
                $corte = $palabra;
                while (mb_strlen($corte) > 1 && $this->pdf->ancho($corte, $tam) > $ancho) $corte = mb_substr($corte, 0, -1);
                $lineas[] = $corte;
                $palabra = mb_substr($palabra, mb_strlen($corte));
            }
            $actual = $palabra;
        }
        if ($actual !== '') $lineas[] = $actual;
        return $lineas ?: [''];
    }

    /** Pasa a una página nueva si no caben $alto puntos más */
    private function espacio(float $alto): void {
        if ($this->y + $alto <= self::FIN) return;
        $this->pieDePagina();
        $this->pdf->nuevaPagina();
        $this->y = 40;
    }

    private function pieDePagina(): void {
        $this->pdf->linea(self::IZQ, PdfSimple::ALTO - 40, self::DER, PdfSimple::ALTO - 40);
        $this->pdf->texto(self::IZQ, PdfSimple::ALTO - 28, $this->pdf->ajustar($this->pie, 420, 7.5), 7.5, false, 'L', 0.45);
        $this->pdf->texto(self::DER, PdfSimple::ALTO - 28, 'Página ' . $this->pdf->numeroPagina(), 7.5, false, 'R', 0.45);
    }

    private function edad(?string $nac): string {
        if (!$nac) return '';
        $d = (new DateTime($nac))->diff(new DateTime('today'));
        if ($d->y > 0) return $d->y . ($d->y === 1 ? ' año' : ' años');
        if ($d->m > 0) return $d->m . ($d->m === 1 ? ' mes' : ' meses');
        return $d->d . ($d->d === 1 ? ' día' : ' días');
    }
}
