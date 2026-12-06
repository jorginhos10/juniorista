<?php

require_once ROOT . '/config/Database.php';
require_once ROOT . '/app/helpers/NombreProducto.php';

/** No hay unidades suficientes para la salida pedida */
class StockInsuficiente extends RuntimeException {}

/** Una regla del inventario impide la operación (documento inexistente, traslado que no se edita…) */
class MovimientoInvalido extends RuntimeException {}

/** El mismo formulario llegó dos veces (doble clic, reintento, recarga): ya se había procesado */
class OperacionRepetida extends RuntimeException {
    public int $documentoId;

    public function __construct(int $documentoId = 0) {
        parent::__construct('Esta operación ya se había registrado.');
        $this->documentoId = $documentoId;
    }
}

/**
 * ÚNICA puerta de entrada para cambiar existencias.
 *
 * Reglas que cumple toda operación (ventas, ingresos, traslados, pérdidas, descargos y ajustes):
 *  1. Va en una transacción: documento e inventario se guardan juntos o no se guarda nada.
 *  2. La fila de inventario se bloquea antes de leerla, así dos usuarios no parten del mismo stock.
 *  3. Una salida nunca deja el stock en negativo.
 *  4. Cada cambio queda en `inventario_movimientos` (historial que solo crece: nunca se edita ni se borra),
 *     con el stock anterior y el posterior, el documento y el usuario.
 *  5. `inventario.kardex_stock` guarda el saldo según el historial: si alguien cambia el stock por fuera
 *     (SQL directo, un script), se detecta y se anota como «cambio externo».
 *  6. Un formulario enviado dos veces se aplica una sola vez (`operaciones_procesadas`).
 */
class Inventario {

    public const TIPOS = [
        'saldo_inicial'     => 'Saldo al activar el control',
        'venta'             => 'Venta',
        'venta_editada'     => 'Venta editada / devolución',
        'venta_anulada'     => 'Venta anulada',
        'ingreso'           => 'Ingreso',
        'ingreso_editado'   => 'Ingreso editado',
        'ingreso_eliminado' => 'Ingreso eliminado',
        'traslado_salida'   => 'Traslado enviado',
        'traslado_entrada'  => 'Traslado recibido',
        'perdida'           => 'Pérdida',
        'perdida_editada'   => 'Pérdida editada',
        'perdida_eliminada' => 'Pérdida eliminada',
        'descargo'          => 'Descargo',
        'descargo_editado'  => 'Descargo editado',
        'descargo_anulado'  => 'Descargo anulado',
        'ajuste_conteo'     => 'Ajuste por conteo físico',
        'cambio_externo'    => 'Cambio hecho fuera del sistema',
    ];

    private static bool $preparado = false;
    private mysqli $db;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
        $this->preparar();
    }

    /** Crea las tablas del control la primera vez (se hace al construir: nunca en medio de una transacción) */
    private function preparar(): void {
        if (self::$preparado) return;

        $nuevo = !$this->db->query("SHOW TABLES LIKE 'inventario_movimientos'")->num_rows;
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS inventario_movimientos (
                id             BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                veterinaria_id INT NOT NULL,
                producto_id    INT NOT NULL,
                tipo           VARCHAR(30) NOT NULL,
                cantidad       INT NOT NULL,
                stock_antes    INT NOT NULL,
                stock_despues  INT NOT NULL,
                documento      VARCHAR(20) DEFAULT NULL,
                documento_id   INT DEFAULT NULL,
                usuario_id     INT DEFAULT NULL,
                nota           VARCHAR(255) DEFAULT NULL,
                created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_mov_producto (veterinaria_id, producto_id, id),
                KEY idx_mov_documento (documento, documento_id),
                KEY idx_mov_tipo (veterinaria_id, tipo)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci"
        );
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS operaciones_procesadas (
                clave        CHAR(64) NOT NULL PRIMARY KEY,
                documento_id INT DEFAULT NULL,
                created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci"
        );
        if (!$this->db->query("SHOW COLUMNS FROM inventario LIKE 'kardex_stock'")->num_rows) {
            try {
                $this->db->query('ALTER TABLE inventario ADD COLUMN kardex_stock INT DEFAULT NULL');
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() !== 1060) throw $e;   // 1060: otra petición la creó al mismo tiempo
            }
        }
        self::$preparado = true;
        if ($nuevo) $this->activarControl();
    }

    // ── TRANSACCIONES ─────────────────────────────────────

    /**
     * Ejecuta $fn dentro de una transacción. Si devuelve false o lanza una excepción, no se guarda nada.
     * Con $clave, la misma operación solo se ejecuta una vez (lanza OperacionRepetida la segunda).
     * Si la base cancela la transacción por un cruce de bloqueos entre usuarios, se reintenta completa.
     */
    public function transaccion(callable $fn, string $clave = '') {
        for ($intento = 1; ; $intento++) {
            $this->db->begin_transaction();
            try {
                if ($clave !== '') $this->reclamar($clave);
                $resultado = $fn();
                $resultado === false ? $this->db->rollback() : $this->db->commit();
                return $resultado;
            } catch (Throwable $e) {
                $this->db->rollback();
                $cruce = $e instanceof mysqli_sql_exception && in_array($e->getCode(), [1213, 1205], true);
                if (!$cruce || $intento >= 8) throw $e;
                usleep(random_int(20, 90) * 1000 * $intento);
            }
        }
    }

    /** Aparta la clave de la operación: la clave primaria impide que dos peticiones iguales entren las dos */
    private function reclamar(string $clave): void {
        try {
            $stmt = $this->db->prepare('INSERT INTO operaciones_procesadas (clave) VALUES (?)');
            $stmt->bind_param('s', $clave);
            $stmt->execute();
            $stmt->close();
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1062) throw $e;   // 1062: clave repetida
            throw new OperacionRepetida((int)$this->documentoDe($clave));
        }
    }

    /** Documento que creó una operación ya procesada; null si la clave no se ha usado */
    public function documentoDe(string $clave): ?int {
        if ($clave === '') return null;
        $stmt = $this->db->prepare('SELECT documento_id FROM operaciones_procesadas WHERE clave = ?');
        $stmt->bind_param('s', $clave);
        $stmt->execute();
        $fila = $stmt->get_result()->fetch_row();
        $stmt->close();
        return $fila ? (int)$fila[0] : null;
    }

    /** Anota qué documento creó la operación (dentro de la misma transacción) */
    public function anotarDocumento(string $clave, int $documentoId): void {
        if ($clave === '') return;
        $stmt = $this->db->prepare('UPDATE operaciones_procesadas SET documento_id = ? WHERE clave = ?');
        $stmt->bind_param('is', $documentoId, $clave);
        $stmt->execute();
        $stmt->close();
    }

    /** Texto que se puede mostrar al usuario sobre un fallo ('' si fue un error técnico, que queda en el log) */
    public static function motivo(Throwable $e): string {
        if ($e instanceof StockInsuficiente || $e instanceof MovimientoInvalido) return $e->getMessage();
        error_log('[PetControl] inventario: ' . get_class($e) . ' ' . $e->getCode() . ': ' . $e->getMessage() . ' en ' . basename($e->getFile()) . ':' . $e->getLine());
        return '';
    }

    /** Líneas de un documento → [producto_id => unidades], sumando las repetidas. Cantidades siempre positivas. */
    public static function unidades(array $lineas): array {
        $res = [];
        foreach ($lineas as $l) {
            $pid  = (int)($l['producto_id'] ?? 0);
            $cant = (int)($l['cantidad'] ?? 0);
            if ($pid <= 0 || $cant <= 0) throw new MovimientoInvalido('Hay un producto o una cantidad no válida (debe ser mayor a cero).');
            $res[$pid] = ($res[$pid] ?? 0) + $cant;
        }
        if (!$res) throw new MovimientoInvalido('La operación no tiene productos.');
        return $res;
    }

    /** Cambios de signo contrario (las salidas son negativas) */
    public static function salidas(array $unidades): array {
        return array_map(fn($u) => -$u, $unidades);
    }

    /** Cambio de stock necesario para pasar de unas unidades a otras: [producto => $despues - $antes] */
    public static function diferencia(array $antes, array $despues): array {
        $res = [];
        foreach (array_keys($antes + $despues) as $pid) {
            $d = ($despues[$pid] ?? 0) - ($antes[$pid] ?? 0);
            if ($d !== 0) $res[$pid] = $d;
        }
        return $res;
    }

    // ── BLOQUEOS ──────────────────────────────────────────
    // Orden común para todas las operaciones: primero los productos (por id) y después el inventario (por
    // sucursal y producto). Así dos usuarios no se quedan esperándose mutuamente.

    /** $exclusivo: la operación además cambia el producto (los ingresos actualizan sus precios) */
    public function bloquearProductos(array $ids, bool $exclusivo = false): void {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
        if (!$ids) return;
        sort($ids);
        $this->db->query('SELECT id FROM productos WHERE id IN (' . implode(',', $ids) . ') ORDER BY id '
            . ($exclusivo ? 'FOR UPDATE' : 'LOCK IN SHARE MODE'))->free();
    }

    /** Aparta de una vez las filas de inventario de una operación que las usa en otro orden (descargos múltiples) */
    public function bloquearInventario(int $veterinaria_id, array $ids): void {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        $this->bloquearProductos($ids);
        foreach ($ids as $pid) $this->bloquear($veterinaria_id, $pid);
    }

    // ── MOVIMIENTOS ───────────────────────────────────────

    /**
     * Aplica los cambios de stock de un documento. Debe llamarse DENTRO de transaccion().
     * $cambios: [producto_id => unidades] (positivo entra, negativo sale).
     */
    public function mover(int $veterinaria_id, array $cambios, string $tipo, string $documento = '', int $documentoId = 0, string $nota = ''): void {
        if (!isset(self::TIPOS[$tipo])) throw new LogicException("Tipo de movimiento desconocido: $tipo");
        ksort($cambios);   // todos bloquean en el mismo orden: evita bloqueos cruzados
        $this->bloquearProductos(array_keys(array_filter($cambios)));
        foreach ($cambios as $pid => $cambio) {
            $pid    = (int)$pid;
            $cambio = (int)$cambio;
            if ($cambio === 0) continue;

            $fila  = $this->bloquear($veterinaria_id, $pid);
            $stock = (int)$fila['stock'];
            $nuevo = $stock + $cambio;
            if ($cambio < 0 && $nuevo < 0) {
                $nombre = $this->nombreProducto($pid, $veterinaria_id);
                throw new StockInsuficiente("«{$nombre}»: stock insuficiente (se necesitan " . (-$cambio) . ", hay {$stock}).");
            }
            $this->ponerAlDia($veterinaria_id, $pid, $stock, $fila['kardex_stock']);

            $stmt = $this->db->prepare('UPDATE inventario SET stock = ?, kardex_stock = ? WHERE id = ?');
            $id = (int)$fila['id'];
            $stmt->bind_param('iii', $nuevo, $nuevo, $id);
            $stmt->execute();
            $stmt->close();
            $this->anotar($veterinaria_id, $pid, $tipo, $cambio, $stock, $nuevo, $documento, $documentoId, $nota);
        }
    }

    /** Crea la fila si no existe y la bloquea hasta el fin de la transacción */
    private function bloquear(int $veterinaria_id, int $producto_id): array {
        $stmt = $this->db->prepare(
            'INSERT INTO inventario (veterinaria_id, producto_id, stock) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE stock = stock'
        );
        $stmt->bind_param('ii', $veterinaria_id, $producto_id);
        $stmt->execute();
        $stmt->close();

        $stmt = $this->db->prepare('SELECT id, stock, kardex_stock FROM inventario WHERE veterinaria_id = ? AND producto_id = ? FOR UPDATE');
        $stmt->bind_param('ii', $veterinaria_id, $producto_id);
        $stmt->execute();
        $fila = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $fila;
    }

    /** Antes de un movimiento: registra el saldo inicial o lo que haya cambiado por fuera del sistema */
    private function ponerAlDia(int $veterinaria_id, int $producto_id, int $stock, $saldo): void {
        if ($saldo === null) {
            $this->anotar($veterinaria_id, $producto_id, 'saldo_inicial', $stock, 0, $stock, '', 0, 'Existencias al activar el historial');
        } elseif ((int)$saldo !== $stock) {
            $this->anotar($veterinaria_id, $producto_id, 'cambio_externo', $stock - (int)$saldo, (int)$saldo, $stock, '', 0,
                'El stock cambió sin pasar por el sistema');
        }
    }

    private function anotar(int $vet, int $pid, string $tipo, int $cantidad, int $antes, int $despues, string $documento, int $documentoId, string $nota): void {
        $usuario = (int)($_SESSION['usuario_id'] ?? 0);
        $stmt = $this->db->prepare(
            "INSERT INTO inventario_movimientos (veterinaria_id, producto_id, tipo, cantidad, stock_antes, stock_despues, documento, documento_id, usuario_id, nota)
             VALUES (?, ?, ?, ?, ?, ?, NULLIF(?, ''), NULLIF(?, 0), NULLIF(?, 0), NULLIF(?, ''))"
        );
        $nota = mb_substr($nota, 0, 255);
        $stmt->bind_param('iisiiisiis', $vet, $pid, $tipo, $cantidad, $antes, $despues, $documento, $documentoId, $usuario, $nota);
        $stmt->execute();
        $stmt->close();
    }

    private function nombreProducto(int $pid, int $veterinaria_id): string {
        $r = $this->db->query('SELECT ' . NombreProducto::sql($veterinaria_id, 'p') . ' FROM productos p WHERE p.id = ' . $pid);
        return (string)($r->fetch_row()[0] ?? "producto $pid");
    }

    /** Registra el saldo inicial de las filas de inventario que aún no tienen historial. Devuelve cuántas. */
    public function activarControl(): int {
        if (!$this->db->query('SELECT 1 FROM inventario WHERE kardex_stock IS NULL LIMIT 1')->num_rows) return 0;
        return (int)$this->transaccion(function () {
            $filas = $this->db->query(
                'SELECT id, veterinaria_id, producto_id, stock FROM inventario WHERE kardex_stock IS NULL ORDER BY veterinaria_id, producto_id FOR UPDATE'
            )->fetch_all(MYSQLI_ASSOC);
            foreach ($filas as $f) {
                $this->ponerAlDia((int)$f['veterinaria_id'], (int)$f['producto_id'], (int)$f['stock'], null);
                $this->db->query('UPDATE inventario SET kardex_stock = stock WHERE id = ' . (int)$f['id']);
            }
            return count($filas);
        });
    }

    /**
     * Ajuste manual: deja el stock en lo contado físicamente, con un motivo. Es la forma de corregir diferencias
     * sin borrar ni editar documentos. Devuelve '' o el mensaje de error.
     */
    public function ajustarPorConteo(int $veterinaria_id, int $producto_id, int $contado, string $motivo, string $clave = ''): string {
        $motivo = trim($motivo);
        if ($contado < 0 || $contado > 1000000) return 'La cantidad contada no es válida.';
        if (mb_strlen($motivo) < 5) return 'Escribe el motivo del ajuste (quién contó y por qué).';
        $r = $this->db->query('SELECT 1 FROM productos WHERE id = ' . $producto_id);
        if (!$r->num_rows) return 'El producto no existe.';
        try {
            $this->transaccion(function () use ($veterinaria_id, $producto_id, $contado, $motivo) {
                $stock = (int)$this->bloquear($veterinaria_id, $producto_id)['stock'];
                if ($contado === $stock) throw new MovimientoInvalido('El conteo coincide con el stock del sistema: no hay nada que ajustar.');
                $this->mover($veterinaria_id, [$producto_id => $contado - $stock], 'ajuste_conteo', '', 0, $motivo);
                return true;
            }, $clave);
            return '';
        } catch (OperacionRepetida $e) {
            return '';
        } catch (Exception $e) {
            return self::motivo($e) ?: 'No se pudo registrar el ajuste.';
        }
    }

    // ── CONSULTAS DE AUDITORÍA ────────────────────────────

    /** Productos cuyo stock cambió sin pasar por el sistema (aún sin anotar en el historial) */
    public function cambiosSinRegistrar(int $veterinaria_id): array {
        $stmt = $this->db->prepare(
            'SELECT p.id, p.codigo, ' . NombreProducto::sql((int)$veterinaria_id, 'p') . ' AS nombre, i.stock, i.kardex_stock AS saldo, i.stock - i.kardex_stock AS diferencia, i.updated_at
               FROM inventario i JOIN productos p ON p.id = i.producto_id
              WHERE i.veterinaria_id = ? AND i.kardex_stock IS NOT NULL AND i.stock <> i.kardex_stock
           ORDER BY nombre'
        );
        $stmt->bind_param('i', $veterinaria_id);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $filas;
    }

    /** Anota en el historial los cambios externos detectados (no modifica el stock) */
    public function registrarCambiosExternos(int $veterinaria_id): int {
        return (int)$this->transaccion(function () use ($veterinaria_id) {
            $filas = $this->db->query(
                "SELECT id, producto_id, stock, kardex_stock FROM inventario
                  WHERE veterinaria_id = $veterinaria_id AND kardex_stock IS NOT NULL AND stock <> kardex_stock ORDER BY producto_id FOR UPDATE"
            )->fetch_all(MYSQLI_ASSOC);
            foreach ($filas as $f) {
                $this->ponerAlDia($veterinaria_id, (int)$f['producto_id'], (int)$f['stock'], $f['kardex_stock']);
                $this->db->query('UPDATE inventario SET kardex_stock = stock WHERE id = ' . (int)$f['id']);
            }
            return count($filas);
        });
    }

    /**
     * Compara el stock de cada producto con lo que explican sus documentos
     * (ingresos − traslados enviados − ventas no anuladas − pérdidas − descargos).
     * Devuelve solo los que no cuadran; «conteo» trae la fecha del último ajuste físico, si lo hubo.
     */
    public function conciliacionDocumentos(int $veterinaria_id): array {
        $v = (int)$veterinaria_id;
        $sql = "SELECT p.id, p.codigo, " . NombreProducto::sql($v, 'p') . " AS nombre, COALESCE(i.stock, 0) AS stock,
                       m.ingresos, m.traslados_salida, m.ventas, m.perdidas, m.descargos,
                       m.ingresos - m.traslados_salida - m.ventas - m.perdidas - m.descargos AS esperado,
                       COALESCE(i.stock, 0) - (m.ingresos - m.traslados_salida - m.ventas - m.perdidas - m.descargos) AS diferencia,
                       k.conteo
                  FROM (
                        SELECT producto_id, SUM(ingresos) AS ingresos, SUM(traslados_salida) AS traslados_salida,
                               SUM(ventas) AS ventas, SUM(perdidas) AS perdidas, SUM(descargos) AS descargos
                          FROM (
                                SELECT producto_id, 0 AS ingresos, 0 AS traslados_salida, 0 AS ventas, 0 AS perdidas, 0 AS descargos
                                  FROM inventario WHERE veterinaria_id = $v
                                UNION ALL
                                SELECT d.producto_id,
                                       SUM(IF(g.tipo = 'transferencia_salida', 0, d.cantidad)),
                                       SUM(IF(g.tipo = 'transferencia_salida', d.cantidad, 0)), 0, 0, 0
                                  FROM ingreso_detalles d JOIN ingresos g ON g.id = d.ingreso_id
                                 WHERE g.veterinaria_id = $v GROUP BY d.producto_id
                                UNION ALL
                                SELECT d.producto_id, 0, 0, SUM(d.cantidad), 0, 0
                                  FROM venta_detalles d JOIN ventas x ON x.id = d.venta_id AND x.estado <> 'anulada'
                                 WHERE x.veterinaria_id = $v GROUP BY d.producto_id
                                UNION ALL
                                SELECT d.producto_id, 0, 0, 0, SUM(d.cantidad), 0
                                  FROM perdida_detalles d JOIN perdidas x ON x.id = d.perdida_id
                                 WHERE x.veterinaria_id = $v GROUP BY d.producto_id
                                UNION ALL
                                SELECT producto_id, 0, 0, 0, 0, SUM(cantidad)
                                  FROM descargos WHERE veterinaria_id = $v GROUP BY producto_id
                               ) todo
                      GROUP BY producto_id
                       ) m
                  JOIN productos p ON p.id = m.producto_id
             LEFT JOIN inventario i ON i.veterinaria_id = $v AND i.producto_id = m.producto_id
             LEFT JOIN (SELECT producto_id, MAX(created_at) AS conteo FROM inventario_movimientos
                         WHERE veterinaria_id = $v AND tipo = 'ajuste_conteo' GROUP BY producto_id) k ON k.producto_id = m.producto_id
                 WHERE COALESCE(i.stock, 0) <> m.ingresos - m.traslados_salida - m.ventas - m.perdidas - m.descargos
              ORDER BY ABS(COALESCE(i.stock, 0) - (m.ingresos - m.traslados_salida - m.ventas - m.perdidas - m.descargos)) DESC, nombre";
        return $this->db->query($sql)->fetch_all(MYSQLI_ASSOC);
    }

    /** Cifras generales de la sucursal para la pantalla de auditoría */
    public function resumen(int $veterinaria_id): array {
        $v = (int)$veterinaria_id;
        return $this->db->query(
            "SELECT COUNT(*) AS productos, COALESCE(SUM(stock), 0) AS unidades, COALESCE(SUM(stock < 0), 0) AS negativos,
                    COALESCE(SUM(kardex_stock IS NOT NULL), 0) AS controlados
               FROM inventario WHERE veterinaria_id = $v"
        )->fetch_assoc();
    }

    /** Historial de movimientos de un producto (los más recientes primero) */
    public function historial(int $veterinaria_id, int $producto_id, int $limite = 300): array {
        $stmt = $this->db->prepare(
            'SELECT m.*, u.nombre AS usuario FROM inventario_movimientos m LEFT JOIN usuarios u ON u.id = m.usuario_id
              WHERE m.veterinaria_id = ? AND m.producto_id = ? ORDER BY m.id DESC LIMIT ?'
        );
        $stmt->bind_param('iii', $veterinaria_id, $producto_id, $limite);
        $stmt->execute();
        $filas = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $filas;
    }

    /** Documentos vigentes que explican el stock de un producto, en orden de fecha (incluye lo anterior al historial) */
    public function documentos(int $veterinaria_id, int $producto_id): array {
        $v = (int)$veterinaria_id;
        $p = (int)$producto_id;
        $sql = "SELECT t.*, u.nombre AS usuario FROM (
                    SELECT g.created_at AS fecha, IF(g.tipo = 'compra', 'Ingreso', IF(g.tipo = 'transferencia_salida', 'Traslado enviado', 'Traslado recibido')) AS tipo,
                           g.id, IF(g.tipo = 'transferencia_salida', -d.cantidad, d.cantidad) AS cantidad, g.usuario_id
                      FROM ingreso_detalles d JOIN ingresos g ON g.id = d.ingreso_id WHERE g.veterinaria_id = $v AND d.producto_id = $p
                    UNION ALL
                    SELECT x.created_at, IF(x.estado = 'anulada', 'Venta anulada', 'Venta'), x.id, IF(x.estado = 'anulada', 0, -d.cantidad), x.usuario_id
                      FROM venta_detalles d JOIN ventas x ON x.id = d.venta_id WHERE x.veterinaria_id = $v AND d.producto_id = $p
                    UNION ALL
                    SELECT x.created_at, 'Pérdida', x.id, -d.cantidad, x.usuario_id
                      FROM perdida_detalles d JOIN perdidas x ON x.id = d.perdida_id WHERE x.veterinaria_id = $v AND d.producto_id = $p
                    UNION ALL
                    SELECT created_at, 'Descargo', id, -cantidad, usuario_id FROM descargos WHERE veterinaria_id = $v AND producto_id = $p
                ) t LEFT JOIN usuarios u ON u.id = t.usuario_id ORDER BY t.fecha, t.id";
        return $this->db->query($sql)->fetch_all(MYSQLI_ASSOC);
    }
}
