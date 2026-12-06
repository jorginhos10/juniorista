<?php

/**
 * Solo un administrador puede editar, anular o eliminar lo ya registrado. Los demás usuarios pueden consultar
 * y registrar cosas nuevas; lo único que pueden editar son los gastos.
 * Excepción: el veterinario también edita la parte clínica (historial médico, fórmulas, hospitalización y órdenes).
 * El router (index.php) bloquea la petición y las páginas ocultan los botones.
 */
class SoloAdmin {

    /** Rutas que siempre modifican o quitan algo ya registrado */
    private const RUTAS = [
        'facturacion/editar', 'facturacion/cancelar',
        'ventas/anular',
        'tratamiento/eliminar', 'tratamiento/cancelar', 'tratamiento/reactivar', 'tratamiento/abono/eliminar',
        'laboratorio/eliminar', 'laboratorio/cancelar', 'laboratorio/reactivar', 'laboratorio/abono/eliminar',
        'laboratorio/orden/descartar', 'ordenes-laboratorio/anular',
        'peluqueria/eliminar',
        'ingresos/editar', 'ingresos/eliminar',
        'perdidas/editar', 'perdidas/eliminar',
        'descargos/editar', 'descargos/eliminar',
        'almacen/toggle', 'almacen/categorias/eliminar',
        'proveedores/toggle',
        'clientes/eliminar', 'mascotas/eliminar', 'citas/eliminar',
        'historial/eliminar', 'historial/adjunto/eliminar',
        'formulas/anular',
    ];

    /** Rutas que sirven para crear y para editar: solo es edición si llega este dato (id del registro) */
    private const RUTAS_CON_ID = [
        'ventas'                      => ['GET',  'editar'],
        'ventas/registrar'            => ['POST', 'venta_id'],
        'tratamiento/guardar'         => ['POST', 'id'],
        'laboratorio/guardar'         => ['POST', 'id'],
        'peluqueria/guardar'          => ['POST', 'id'],
        'almacen/agregar'             => ['GET',  'id'],
        'almacen/categorias/guardar'  => ['POST', 'id'],
        'proveedores/guardar'         => ['POST', 'id'],
        'clientes/guardar'            => ['POST', 'id'],
        'mascotas/guardar'            => ['POST', 'id'],
        'citas/guardar'               => ['POST', 'id'],
        'historial/guardar'           => ['POST', 'id'],
        'formulas/nueva'              => ['GET',  'id'],
        'formulas/guardar'            => ['POST', 'id'],
        'hospitalizacion/guardar'     => ['POST', 'id'],
        'hospitalizacion/aplicacion'  => ['POST', 'id'],
        'hospitalizacion/constancia'  => ['POST', 'id'],
        'hospitalizacion/observacion' => ['POST', 'id'],
        'ordenes-cirugia/guardar'     => ['POST', 'id'],
    ];

    /** Funciones de los botones de editar, anular y eliminar (gastos usa otros nombres y no se oculta) */
    private const BOTONES = [
        'editar', 'eliminar', 'anular', 'cancelar', 'reactivar', 'anularAbono', 'eliminarLab', 'descartarOrden',
        'editarMov', 'cancelarMov', 'editarProducto', 'editarCita', 'eliminarCita', 'editarCliente',
        'editarMascota', 'eliminarMascota', 'editarProveedor', 'editarRegistro', 'eliminarRegistro', 'quitarAdjunto',
        'anularFormula', 'editarOrden', 'editarIngreso', 'editarPerdida', 'editarDescargo',
        'editarConst', 'eliminarConst', 'editarObs', 'eliminarObs',
    ];

    /** Enlaces que editan o quitan */
    private const ENLACES = [
        '/ventas/anular?', '/ingresos/eliminar?', '/perdidas/eliminar?', '/clientes/eliminar?',
        '/almacen/toggle?', '/proveedores/toggle?', '/formulas/nueva?id=',
    ];

    /** Módulos clínicos que el veterinario sí puede editar */
    private const CLINICOS = ['historial', 'formulas', 'hospitalizacion', 'ordenes-cirugia', 'ordenes-laboratorio'];

    private static string $rutaActual = '';

    private static function esAdmin(): bool {
        return ($_SESSION['usuario_rol'] ?? '') === 'admin';
    }

    /** ¿Esta ruta es de la parte clínica y el usuario es veterinario? */
    private static function esClinicoDelVeterinario(string $ruta): bool {
        return ($_SESSION['usuario_rol'] ?? '') === 'veterinario'
            && in_array(explode('/', $ruta)[0], self::CLINICOS, true);
    }

    /** ¿La petición edita o quita algo ya registrado? */
    public static function esEdicion(string $ruta, array $get, array $post): bool {
        if (in_array($ruta, self::RUTAS, true)) return true;
        if (!isset(self::RUTAS_CON_ID[$ruta])) return false;
        // En las hojas de hospitalización las filas también se borran con «accion = eliminar»
        if (($post['accion'] ?? '') === 'eliminar') return true;
        [$origen, $campo] = self::RUTAS_CON_ID[$ruta];
        return (int)(($origen === 'GET' ? $get : $post)[$campo] ?? 0) > 0;
    }

    /** Detiene la petición si un usuario que no es administrador intenta editar */
    public static function verificar(string $ruta): void {
        self::$rutaActual = $ruta;
        if (!isset($_SESSION['usuario_id']) || self::esAdmin() || self::esClinicoDelVeterinario($ruta)
            || !self::esEdicion($ruta, $_GET, $_POST)) return;

        $mensaje = 'Solo un administrador puede editar, anular o eliminar registros.';
        if (!empty($_SERVER['HTTP_X_CSRF_TOKEN']) || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => $mensaje]);
            exit;
        }
        $_SESSION['flash_error'] = $mensaje;
        header('Location: ' . Seguridad::volverSeguro());
        exit;
    }

    /** Oculta los botones de edición en las páginas de quien no es administrador */
    public static function ocultarBotones(string $html): string {
        if (!isset($_SESSION['usuario_id']) || self::esAdmin() || self::esClinicoDelVeterinario(self::$rutaActual)) return $html;
        $selectores = array_merge(
            array_map(fn($f) => '[onclick^="' . $f . '("]', self::BOTONES),
            array_map(fn($e) => 'a[href*="' . $e . '"]', self::ENLACES)
        );
        return preg_replace('/<\/head>/i', '<style>' . implode(',', $selectores) . '{display:none !important}</style></head>', $html, 1);
    }
}
