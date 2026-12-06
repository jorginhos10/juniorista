<?php

require_once ROOT . '/config/Database.php';
require_once ROOT . '/app/helpers/NombreProducto.php';
require_once ROOT . '/app/models/Inventario.php';

class PerdidaModel {

    private mysqli $db;

    public const MOTIVOS = [
        'perdida'     => ['label' => 'Pérdida',                'icon' => 'exclamation-triangle-fill', 'color' => 'danger'],
        'vencimiento' => ['label' => 'Vencimiento',            'icon' => 'calendar-x-fill',           'color' => 'warning'],
        'a_bodega'    => ['label' => 'A Bodega',               'icon' => 'box-arrow-in-down',          'color' => 'info'],
        'propietario' => ['label' => 'Tomado por propietario', 'icon' => 'person-fill-down',           'color' => 'secondary'],
    ];

    private Inventario $inv;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
        $this->inv = new Inventario();
    }

    // ── LISTADOS ──────────────────────────────────────────

    public function getAll(int $veterinaria_id = 0): array {
        if ($veterinaria_id <= 0) return [];   // sin sucursal no se lista nada (nunca todas las veterinarias)
        if ($veterinaria_id > 0) {
            $stmt = $this->db->prepare(
                'SELECT p.*, v.nombre AS veterinaria_nombre,
                        COUNT(d.id)     AS total_lineas,
                        SUM(d.cantidad) AS total_unidades
                 FROM perdidas p
                 JOIN veterinarias v ON v.id = p.veterinaria_id
                 LEFT JOIN perdida_detalles d ON d.perdida_id = p.id
                 WHERE p.veterinaria_id = ?
                 GROUP BY p.id ORDER BY p.created_at DESC'
            );
            $stmt->bind_param('i', $veterinaria_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $stmt->close();
        } else {
            $result = $this->db->query(
                'SELECT p.*, v.nombre AS veterinaria_nombre,
                        COUNT(d.id)     AS total_lineas,
                        SUM(d.cantidad) AS total_unidades
                 FROM perdidas p
                 JOIN veterinarias v ON v.id = p.veterinaria_id
                 LEFT JOIN perdida_detalles d ON d.perdida_id = p.id
                 GROUP BY p.id ORDER BY p.created_at DESC'
            );
        }
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    public function getDetalles(int $perdida_id): array {
        $stmt = $this->db->prepare(
            'SELECT d.*, ' . NombreProducto::sql('(SELECT veterinaria_id FROM perdidas WHERE id = d.perdida_id)', 'p') . ' AS producto_nombre, p.codigo, p.unidad
             FROM perdida_detalles d
             JOIN productos p ON p.id = d.producto_id
             WHERE d.perdida_id = ?'
        );
        $stmt->bind_param('i', $perdida_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $stmt->close();
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    public function getTotales(int $veterinaria_id = 0): array {
        $where  = "WHERE p.veterinaria_id = $veterinaria_id";
        $result = $this->db->query(
            "SELECT
                COUNT(p.id)                                                      AS total_perdidas,
                COALESCE(SUM(d.unidades), 0)                                     AS total_unidades,
                COALESCE(SUM(p.total), 0)                                        AS valor_total,
                COALESCE(SUM(CASE WHEN MONTH(p.created_at) = MONTH(NOW())
                                   AND YEAR(p.created_at)  = YEAR(NOW())
                              THEN p.total ELSE 0 END), 0)                       AS valor_mes
             FROM perdidas p
             LEFT JOIN (SELECT perdida_id, SUM(cantidad) AS unidades FROM perdida_detalles GROUP BY perdida_id) d ON d.perdida_id = p.id
             $where"
        );
        return $result ? ($result->fetch_assoc() ?? []) : [];
    }

    public function getReporte(int $veterinaria_id, string $desde, string $hasta): array {
        $stmt = $this->db->prepare(
            "SELECT p.*, v.nombre AS veterinaria_nombre,
                    COUNT(d.id)     AS total_lineas,
                    SUM(d.cantidad) AS total_unidades,
                    u.nombre        AS responsable_nombre
             FROM perdidas p
             JOIN veterinarias v ON v.id = p.veterinaria_id
             LEFT JOIN perdida_detalles d ON d.perdida_id = p.id
             LEFT JOIN usuarios u ON u.id = p.usuario_id
             WHERE p.veterinaria_id = ?
               AND DATE(p.created_at) BETWEEN ? AND ?
             GROUP BY p.id ORDER BY p.created_at DESC"
        );
        $stmt->bind_param('iss', $veterinaria_id, $desde, $hasta);
        $stmt->execute();
        $result = $stmt->get_result();
        $stmt->close();
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    public function getResumenReporte(int $veterinaria_id, string $desde, string $hasta): array {
        $stmt = $this->db->prepare(
            "SELECT
                COUNT(p.id)                                                                 AS total_perdidas,
                COALESCE(SUM(d.unidades), 0)                                                AS total_unidades,
                COALESCE(SUM(p.total), 0)                                                   AS valor_total,
                SUM(CASE WHEN p.motivo = 'perdida'     THEN 1 ELSE 0 END)                  AS por_perdida,
                SUM(CASE WHEN p.motivo = 'vencimiento' THEN 1 ELSE 0 END)                  AS por_vencimiento,
                SUM(CASE WHEN p.motivo = 'a_bodega'    THEN 1 ELSE 0 END)                  AS por_bodega,
                SUM(CASE WHEN p.motivo = 'propietario' THEN 1 ELSE 0 END)                  AS por_propietario
             FROM perdidas p
             LEFT JOIN (SELECT perdida_id, SUM(cantidad) AS unidades FROM perdida_detalles GROUP BY perdida_id) d ON d.perdida_id = p.id
             WHERE p.veterinaria_id = ?
               AND DATE(p.created_at) BETWEEN ? AND ?"
        );
        $stmt->bind_param('iss', $veterinaria_id, $desde, $hasta);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?? [];
    }

    public function getVeterinarias(): array {
        $result = $this->db->query('SELECT id, nombre, logo FROM veterinarias WHERE activo = 1 ORDER BY nombre ASC');
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    public function getProductos(int $veterinaria_id = 0): array {
        if ($veterinaria_id > 0) {
            $stmt = $this->db->prepare(
                'SELECT p.id, ' . NombreProducto::sql((int)$veterinaria_id, 'p') . ' AS nombre, p.codigo, p.unidad, p.precio_venta,
                        COALESCE(inv.stock, 0) AS stock
                 FROM productos p
                 LEFT JOIN inventario inv ON inv.producto_id = p.id
                     AND inv.veterinaria_id = ?
                 WHERE p.activo = 1
                 ORDER BY nombre ASC'
            );
            $stmt->bind_param('i', $veterinaria_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $stmt->close();
        } else {
            $result = $this->db->query(
                'SELECT id, nombre, codigo, unidad, precio_venta, stock FROM productos WHERE activo = 1 ORDER BY nombre ASC'
            );
        }
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    // ── VALIDACIÓN DE STOCK ───────────────────────────────

    public function validarStock(array $lineas, int $veterinaria_id, int $excluirPerdidaId = 0): array {
        $errores = [];
        // El mismo producto en varias líneas se valida por la suma
        $porProducto = [];
        foreach ($lineas as $l) {
            $pid = (int)$l['producto_id'];
            $porProducto[$pid] = ($porProducto[$pid] ?? 0) + (int)$l['cantidad'];
        }
        foreach ($porProducto as $pid => $cant) {
            // En edición: el stock de las líneas originales ya fue descontado, sumarlo al disponible
            $cantidadOriginal = 0;
            if ($excluirPerdidaId > 0) {
                $r = $this->db->query(
                    "SELECT COALESCE(SUM(cantidad), 0) AS c FROM perdida_detalles
                     WHERE perdida_id = $excluirPerdidaId AND producto_id = $pid"
                );
                $cantidadOriginal = (int)($r->fetch_assoc()['c'] ?? 0);
            }

            $r = $this->db->query(
                "SELECT " . NombreProducto::sql((int)$veterinaria_id, 'pr') . " AS nombre, COALESCE(inv.stock, 0) AS stock
                 FROM productos pr
                 LEFT JOIN inventario inv ON inv.producto_id = pr.id
                     AND inv.veterinaria_id = $veterinaria_id
                 WHERE pr.id = $pid"
            );
            $prod = $r->fetch_assoc();
            if (!$prod) {
                $errores[] = "Producto $pid no existe.";
                continue;
            }
            $disp = (int)$prod['stock'] + $cantidadOriginal;

            if ($cant <= 0) {
                $errores[] = "«{$prod['nombre']}»: la cantidad debe ser mayor a 0.";
            } elseif ($disp <= 0) {
                $errores[] = "«{$prod['nombre']}» no tiene stock en esta veterinaria.";
            } elseif ($cant > $disp) {
                $errores[] = "«{$prod['nombre']}»: solicitado $cant, disponible $disp.";
            }
        }
        return $errores;
    }

    // ── ESCRITURA ─────────────────────────────────────────
    // Todo cambio de existencias pasa por Inventario: transacción, bloqueo, sin negativos e historial.

    /** Motivo del último fallo cuando se puede explicar al usuario */
    public string $error = '';

    /** true si la última operación llegó repetida (doble clic o reintento) y no se volvió a aplicar */
    public bool $repetida = false;

    /** Pérdida ya creada con esta clave de operación, o null */
    public function yaRegistrada(string $clave): ?int {
        return $this->inv->documentoDe($clave);
    }

    private function insertarLineas(int $perdida_id, array $lineas): void {
        $ins = $this->db->prepare(
            'INSERT INTO perdida_detalles (perdida_id, producto_id, cantidad, precio_unitario) VALUES (?, ?, ?, ?)'
        );
        foreach ($lineas as $l) {
            $pid  = (int)$l['producto_id'];
            $cant = (int)$l['cantidad'];
            $prec = (float)$l['precio_unitario'];
            $ins->bind_param('iiid', $perdida_id, $pid, $cant, $prec);
            $ins->execute();
        }
        $ins->close();
    }

    /** Bloquea la pérdida: dos ediciones o eliminaciones a la vez no devuelven el stock dos veces */
    private function bloquearPerdida(int $id): ?array {
        $r = $this->db->query("SELECT veterinaria_id FROM perdidas WHERE id = $id FOR UPDATE");
        return $r->fetch_assoc() ?: null;
    }

    private function unidadesDePerdida(int $id): array {
        $res = [];
        $r = $this->db->query("SELECT producto_id, cantidad FROM perdida_detalles WHERE perdida_id = $id");
        foreach ($r->fetch_all(MYSQLI_ASSOC) as $d) {
            $res[(int)$d['producto_id']] = ($res[(int)$d['producto_id']] ?? 0) + (int)$d['cantidad'];
        }
        return $res;
    }

    public function crear(array $cabecera, array $lineas): bool {
        $this->error = '';
        $this->repetida = false;
        $clave = (string)($cabecera['clave_op'] ?? '');
        try {
            $this->inv->transaccion(function () use ($cabecera, $lineas, $clave) {
                $unidades = Inventario::unidades($lineas);
                $this->inv->bloquearProductos(array_keys($unidades));
                $stmt = $this->db->prepare(
                    'INSERT INTO perdidas (veterinaria_id, motivo, responsable, notas, total, usuario_id)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param('isssdi',
                    $cabecera['veterinaria_id'], $cabecera['motivo'],
                    $cabecera['responsable'],    $cabecera['notas'],
                    $cabecera['total'],          $cabecera['usuario_id']
                );
                $stmt->execute();
                $perdida_id = (int)$this->db->insert_id;
                $stmt->close();

                $this->insertarLineas($perdida_id, $lineas);
                $this->inv->mover((int)$cabecera['veterinaria_id'], Inventario::salidas($unidades), 'perdida', 'perdida', $perdida_id);
                $this->inv->anotarDocumento($clave, $perdida_id);
                return true;
            }, $clave);
            return true;
        } catch (OperacionRepetida $e) {
            $this->repetida = true;
            return true;
        } catch (Exception $e) {
            $this->error = Inventario::motivo($e);
            return false;
        }
    }

    public function actualizar(int $id, array $cabecera, array $lineas): bool {
        $this->error = '';
        try {
            return (bool)$this->inv->transaccion(function () use ($id, $cabecera, $lineas) {
                $perdida = $this->bloquearPerdida($id);
                if (!$perdida) throw new MovimientoInvalido('La pérdida ya no existe.');
                $nuevas = Inventario::unidades($lineas);
                $antes  = $this->unidadesDePerdida($id);
                $this->inv->bloquearProductos(array_keys($nuevas + $antes));

                $this->db->query("DELETE FROM perdida_detalles WHERE perdida_id = $id");
                $upd = $this->db->prepare('UPDATE perdidas SET motivo=?, responsable=?, notas=?, total=? WHERE id=?');
                $upd->bind_param('sssdi',
                    $cabecera['motivo'], $cabecera['responsable'],
                    $cabecera['notas'],  $cabecera['total'], $id
                );
                $upd->execute();
                $upd->close();
                $this->insertarLineas($id, $lineas);

                // Lo que se quita de la pérdida vuelve al stock; lo que se agrega sale
                $this->inv->mover((int)$perdida['veterinaria_id'], Inventario::diferencia($nuevas, $antes), 'perdida_editada', 'perdida', $id);
                return true;
            });
        } catch (Exception $e) {
            $this->error = Inventario::motivo($e);
            return false;
        }
    }

    public function eliminar(int $id): bool {
        $this->error = '';
        try {
            return (bool)$this->inv->transaccion(function () use ($id) {
                $perdida = $this->bloquearPerdida($id);
                if (!$perdida) return false;
                $unidades = $this->unidadesDePerdida($id);
                if ($unidades) $this->inv->mover((int)$perdida['veterinaria_id'], $unidades, 'perdida_eliminada', 'perdida', $id);
                $this->db->query("DELETE FROM perdidas WHERE id = $id");
                return true;
            });
        } catch (Exception $e) {
            $this->error = Inventario::motivo($e);
            return false;
        }
    }
}
