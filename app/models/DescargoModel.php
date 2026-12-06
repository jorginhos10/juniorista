<?php

require_once ROOT . '/config/Database.php';
require_once ROOT . '/app/helpers/NombreProducto.php';
require_once ROOT . '/app/models/Inventario.php';

class DescargoModel {

    public const MOTIVOS = [
        'vencido' => ['label' => 'Vencido', 'icon' => 'calendar-x-fill',           'color' => 'warning'],
        'perdido' => ['label' => 'Perdido', 'icon' => 'exclamation-triangle-fill', 'color' => 'danger'],
        'otros'   => ['label' => 'Otros',   'icon' => 'three-dots',                'color' => 'secondary'],
    ];

    private mysqli $db;
    private Inventario $inv;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
        $this->inv = new Inventario();
        $this->asegurarFecha();
        $this->asegurarGrupo();
    }

    /** El descargo lleva su propia fecha; en una base sin la columna se crea y se llena con el día de registro */
    /** Los productos descargados juntos comparten «grupo» (el acta de descargo); sin grupo, el acta es el propio descargo */
    private function asegurarGrupo(): void {
        if ($this->db->query("SHOW COLUMNS FROM descargos LIKE 'grupo'")->num_rows) return;
        $this->db->query('ALTER TABLE descargos ADD COLUMN grupo INT DEFAULT NULL AFTER id, ADD KEY idx_descargos_grupo (grupo)');
    }

    /**
     * Descarga varios productos con la misma fecha y motivo, en una sola transacción (todo o nada).
     * $items: [[producto_id, cantidad], …]. Devuelve ['error' => '', 'grupo' => id, 'repetida' => bool] o ['error' => mensaje].
     */
    public function crearVarios(array $comun, array $items): array {
        $clave = (string)($comun['clave_op'] ?? '');
        try {
            $grupo = (int)$this->inv->transaccion(function () use ($comun, $items, $clave) {
                if (!$items) throw new MovimientoInvalido('Agrega al menos un producto.');
                $this->inv->bloquearInventario((int)$comun['veterinaria_id'], array_column($items, 0));
                $grupo = 0;
                foreach ($items as [$pid, $cant]) {
                    $id = $this->insertar($comun, (int)$pid, (int)$cant, $grupo);
                    if ($grupo === 0) {
                        $grupo = $id;   // el primer descargo da el número del acta
                        $this->db->query("UPDATE descargos SET grupo = $grupo WHERE id = $id");
                    }
                }
                $this->inv->anotarDocumento($clave, $grupo);
                return $grupo;
            }, $clave);
            return ['error' => '', 'grupo' => $grupo, 'repetida' => false];
        } catch (OperacionRepetida $e) {
            return ['error' => '', 'grupo' => $e->documentoId, 'repetida' => true];
        } catch (Exception $e) {
            $motivo = Inventario::motivo($e);
            return ['error' => $motivo !== '' ? $motivo . ' No se descargó nada.' : 'Error al registrar el descargo.'];
        }
    }

    /** Inserta un descargo y saca sus unidades del inventario (dentro de una transacción). Devuelve el id. */
    private function insertar(array $d, int $pid, int $cantidad, int $grupo): int {
        Inventario::unidades([['producto_id' => $pid, 'cantidad' => $cantidad]]);   // producto y cantidad válidos
        $ins = $this->db->prepare(
            'INSERT INTO descargos (grupo, veterinaria_id, producto_id, fecha, cantidad, precio_unitario, motivo, motivo_detalle, usuario_id)
             SELECT NULLIF(?, 0), ?, id, ?, ?, IF(precio_venta > 0, precio_venta, precio_compra), ?, NULLIF(?, \'\'), ? FROM productos WHERE id = ?'
        );
        $ins->bind_param('iisissii', $grupo, $d['veterinaria_id'], $d['fecha'], $cantidad, $d['motivo'],
            $d['motivo_detalle'], $d['usuario_id'], $pid);
        $ins->execute();
        $insertado = $ins->affected_rows === 1;
        $id = (int)$this->db->insert_id;
        $ins->close();
        if (!$insertado) throw new MovimientoInvalido('El producto no existe.');
        $this->inv->mover((int)$d['veterinaria_id'], [$pid => -$cantidad], 'descargo', 'descargo', $id);
        return $id;
    }

    /** Descargos elegidos (por id) de la sucursal, para un acta con todos ellos */
    public function getPorIds(array $ids, int $veterinaria_id): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $ids = array_slice($ids, 0, 300);
        $marcas = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT d.*, (d.cantidad * IF(d.precio_unitario <= 1 AND p.precio_venta > 1, p.precio_venta, d.precio_unitario)) AS subtotal, IF(d.precio_unitario <= 1 AND p.precio_venta > 1, p.precio_venta, d.precio_unitario) AS precio_unitario, " . NombreProducto::sql((int)$veterinaria_id, 'p') . " AS producto_nombre, p.codigo, p.unidad,
                    u.nombre AS usuario_nombre
               FROM descargos d
               JOIN productos p ON p.id = d.producto_id
          LEFT JOIN usuarios u  ON u.id = d.usuario_id
              WHERE d.veterinaria_id = ? AND d.id IN ($marcas)
           ORDER BY d.fecha, d.id"
        );
        $stmt->bind_param('i' . str_repeat('i', count($ids)), $veterinaria_id, ...$ids);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /** Productos de un acta de descargo (de la sucursal en sesión) con su producto y quien la registró */
    public function getActa(int $grupo, int $veterinaria_id): array {
        $stmt = $this->db->prepare(
            'SELECT d.*, (d.cantidad * IF(d.precio_unitario <= 1 AND p.precio_venta > 1, p.precio_venta, d.precio_unitario)) AS subtotal, IF(d.precio_unitario <= 1 AND p.precio_venta > 1, p.precio_venta, d.precio_unitario) AS precio_unitario, ' . NombreProducto::sql((int)$veterinaria_id, 'p') . ' AS producto_nombre, p.codigo, p.unidad,
                    u.nombre AS usuario_nombre
               FROM descargos d
               JOIN productos p ON p.id = d.producto_id
          LEFT JOIN usuarios u  ON u.id = d.usuario_id
              WHERE d.veterinaria_id = ? AND (d.grupo = ? OR (d.grupo IS NULL AND d.id = ?))
           ORDER BY d.id'
        );
        $stmt->bind_param('iii', $veterinaria_id, $grupo, $grupo);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    private function asegurarFecha(): void {
        if ($this->db->query("SHOW COLUMNS FROM descargos LIKE 'fecha'")->num_rows) return;
        $this->db->query('ALTER TABLE descargos ADD COLUMN fecha DATE NULL AFTER producto_id');
        $this->db->query('UPDATE descargos SET fecha = DATE(created_at) WHERE fecha IS NULL');
        $this->db->query('ALTER TABLE descargos MODIFY fecha DATE NOT NULL, ADD KEY idx_descargos_vet_fecha_d (veterinaria_id, fecha)');
    }

    /** Productos con stock disponible en la sucursal */
    public function getProductosConStock(int $veterinaria_id): array {
        $stmt = $this->db->prepare(
            'SELECT p.id, ' . NombreProducto::sql((int)$veterinaria_id, 'p') . ' AS nombre, p.codigo, p.unidad, p.precio_compra, inv.stock
               FROM inventario inv
               JOIN productos p ON p.id = inv.producto_id
              WHERE inv.veterinaria_id = ? AND inv.stock > 0 AND p.activo = 1
           ORDER BY nombre ASC'
        );
        $stmt->bind_param('i', $veterinaria_id);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    public function getRango(int $veterinaria_id, string $desde, string $hasta, string $motivo = ''): array {
        $sql = 'SELECT d.*, (d.cantidad * IF(d.precio_unitario <= 1 AND p.precio_venta > 1, p.precio_venta, d.precio_unitario)) AS subtotal, IF(d.precio_unitario <= 1 AND p.precio_venta > 1, p.precio_venta, d.precio_unitario) AS precio_unitario,
                       ' . NombreProducto::sql((int)$veterinaria_id, 'p') . ' AS producto_nombre, p.codigo, p.unidad, u.nombre AS usuario_nombre
                  FROM descargos d
                  JOIN productos p ON p.id = d.producto_id
             LEFT JOIN usuarios u ON u.id = d.usuario_id
                 WHERE d.veterinaria_id = ? AND d.fecha BETWEEN ? AND ?';
        if ($motivo !== '') {
            $sql .= ' AND d.motivo = ?';
        }
        $sql .= ' ORDER BY d.fecha DESC, d.created_at DESC, d.id DESC';

        $stmt = $this->db->prepare($sql);
        if ($motivo !== '') {
            $stmt->bind_param('isss', $veterinaria_id, $desde, $hasta, $motivo);
        } else {
            $stmt->bind_param('iss', $veterinaria_id, $desde, $hasta);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    /**
     * Registra el descargo y descuenta el stock en una transacción.
     * Devuelve '' si todo salió bien o el mensaje de error.
     */
    public function crear(array $d): string {
        $r = $this->crearVarios($d, [[(int)$d['producto_id'], (int)$d['cantidad']]]);
        return $r['error'];
    }

    /** El descargo bloqueado hasta el fin de la transacción */
    private function bloquear(int $id, int $veterinaria_id): ?array {
        $sel = $this->db->prepare('SELECT producto_id, cantidad FROM descargos WHERE id = ? AND veterinaria_id = ? FOR UPDATE');
        $sel->bind_param('ii', $id, $veterinaria_id);
        $sel->execute();
        $row = $sel->get_result()->fetch_assoc();
        $sel->close();
        return $row ?: null;
    }

    /**
     * Edita cantidad y motivo de un descargo (el producto no cambia). Si cambia la cantidad, ajusta el stock
     * por la diferencia: más unidades se descuentan (si alcanza el stock), menos vuelven al inventario.
     * Devuelve '' si todo salió bien o el mensaje de error.
     */
    public function actualizar(int $id, int $veterinaria_id, string $fecha, int $cantidad, string $motivo, string $detalle): string {
        try {
            $this->inv->transaccion(function () use ($id, $veterinaria_id, $fecha, $cantidad, $motivo, $detalle) {
                $row = $this->bloquear($id, $veterinaria_id);
                if (!$row) throw new MovimientoInvalido('El descargo no existe.');
                if ($cantidad <= 0) throw new MovimientoInvalido('La cantidad debe ser mayor a cero.');

                $up = $this->db->prepare("UPDATE descargos SET fecha = ?, cantidad = ?, motivo = ?, motivo_detalle = NULLIF(?, '') WHERE id = ?");
                $up->bind_param('sissi', $fecha, $cantidad, $motivo, $detalle, $id);
                $up->execute();
                $up->close();
                $this->inv->mover($veterinaria_id, [(int)$row['producto_id'] => (int)$row['cantidad'] - $cantidad], 'descargo_editado', 'descargo', $id);
                return true;
            });
            return '';
        } catch (Exception $e) {
            return Inventario::motivo($e) ?: 'Error al editar el descargo.';
        }
    }

    /** Anula el descargo y devuelve las unidades al inventario */
    public function eliminar(int $id, int $veterinaria_id): bool {
        try {
            return (bool)$this->inv->transaccion(function () use ($id, $veterinaria_id) {
                $row = $this->bloquear($id, $veterinaria_id);
                if (!$row) return false;
                $this->inv->mover($veterinaria_id, [(int)$row['producto_id'] => (int)$row['cantidad']], 'descargo_anulado', 'descargo', $id);
                $this->db->query("DELETE FROM descargos WHERE id = $id");
                return true;
            });
        } catch (Exception $e) {
            return false;
        }
    }
}
