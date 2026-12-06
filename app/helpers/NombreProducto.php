<?php

require_once ROOT . '/config/Database.php';

/**
 * Nombre propio de un producto en una sucursal (inventario.nombre_sucursal; NULL = usa el nombre general).
 * Toda consulta que muestre productos de una sucursal debe pedir el nombre con NombreProducto::sql().
 */
class NombreProducto {

    private static bool $listo = false;

    public static function asegurarColumna(): void {
        if (self::$listo) return;
        $db = Database::getInstance()->getConnection();
        if ($db->query("SHOW COLUMNS FROM inventario LIKE 'nombre_sucursal'")->num_rows === 0) {
            $db->query('ALTER TABLE inventario ADD COLUMN nombre_sucursal varchar(150) DEFAULT NULL');
        }
        self::$listo = true;
    }

    /**
     * Expresión SQL con el nombre que ve una sucursal.
     * $veterinaria: id (entero) o expresión SQL escrita en el código, nunca texto que venga del usuario.
     * $p: alias de la tabla productos en la consulta.
     */
    public static function sql(int|string $veterinaria, string $p = 'p'): string {
        self::asegurarColumna();
        return "COALESCE((SELECT nv.nombre_sucursal FROM inventario nv WHERE nv.producto_id = $p.id AND nv.veterinaria_id = $veterinaria LIMIT 1), $p.nombre)";
    }
}
