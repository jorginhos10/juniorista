<?php

require_once ROOT . '/config/Database.php';
require_once ROOT . '/app/helpers/NombreProducto.php';

/**
 * Vencimientos de la sucursal, tomados de los lotes de los ingresos (ingreso_detalles.fecha_vencimiento).
 * Un producto con stock se considera cubierto por sus ingresos más recientes: se recorren de nuevo a viejo
 * sumando cantidades hasta alcanzar el stock actual; esos son los lotes que aún están en el estante.
 */
class VencimientoModel {

    /** Días hasta el vencimiento para marcar «crítico» y para incluir en la campana */
    public const DIAS_CRITICO = 30;
    public const DIAS_AVISO   = 90;

    private mysqli $db;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
        if ($this->db->query("SHOW COLUMNS FROM ingreso_detalles LIKE 'fecha_vencimiento'")->num_rows === 0) {
            $this->db->query('ALTER TABLE ingreso_detalles ADD COLUMN fecha_vencimiento date DEFAULT NULL');
        }
    }

    /**
     * Lotes con vencimiento que siguen en existencia, ordenados por fecha.
     * Cada fila: producto_id, producto, codigo, lote, fecha_vencimiento, unidades, dias, estado (vencido|critico|proximo|vigente).
     */
    public function getLotes(int $veterinaria_id): array {
        if ($veterinaria_id <= 0) return [];
        $nombre = NombreProducto::sql($veterinaria_id, 'p');
        $stmt = $this->db->prepare(
            "SELECT d.producto_id, $nombre AS producto, p.codigo, d.lote, d.fecha_vencimiento, d.cantidad,
                    inv.stock, i.created_at
             FROM ingreso_detalles d
             JOIN ingresos i   ON i.id = d.ingreso_id AND i.veterinaria_id = ? AND COALESCE(i.tipo, '') <> 'transferencia_salida'
             JOIN productos p  ON p.id = d.producto_id
             JOIN inventario inv ON inv.producto_id = d.producto_id AND inv.veterinaria_id = i.veterinaria_id AND inv.stock > 0
             ORDER BY d.producto_id, i.created_at DESC, d.id DESC"
        );
        $stmt->bind_param('i', $veterinaria_id);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        // Por producto: del ingreso más nuevo al más viejo hasta cubrir el stock. Las líneas sin fecha también
        // cuentan para cubrir el stock (así no se le atribuyen existencias a un lote viejo), pero no se listan.
        $lotes = [];
        $restante = [];
        $hoy = new DateTimeImmutable('today');
        foreach ($filas as $f) {
            $pid = (int)$f['producto_id'];
            if (!isset($restante[$pid])) $restante[$pid] = (int)$f['stock'];
            if ($restante[$pid] <= 0) continue;
            $unidades = min((int)$f['cantidad'], $restante[$pid]);
            $restante[$pid] -= (int)$f['cantidad'];
            if ($unidades <= 0 || !$f['fecha_vencimiento']) continue;

            $dias = (int)$hoy->diff(new DateTimeImmutable($f['fecha_vencimiento']))->format('%r%a');
            $lotes[] = [
                'producto_id'       => $pid,
                'producto'          => $f['producto'],
                'codigo'            => $f['codigo'],
                'lote'              => $f['lote'],
                'fecha_vencimiento' => $f['fecha_vencimiento'],
                'unidades'          => $unidades,
                'dias'              => $dias,
                'estado'            => self::estado($dias),
            ];
        }
        usort($lotes, fn($a, $b) => [$a['fecha_vencimiento'], $a['producto']] <=> [$b['fecha_vencimiento'], $b['producto']]);
        return $lotes;
    }

    public static function estado(int $dias): string {
        if ($dias < 0) return 'vencido';
        if ($dias <= self::DIAS_CRITICO) return 'critico';
        if ($dias <= self::DIAS_AVISO) return 'proximo';
        return 'vigente';
    }

    /** Conteos por estado de una lista de lotes */
    public static function conteos(array $lotes): array {
        $c = ['vencido' => 0, 'critico' => 0, 'proximo' => 0, 'vigente' => 0];
        foreach ($lotes as $l) $c[$l['estado']]++;
        return $c;
    }
}
