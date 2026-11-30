<?php

require_once ROOT . '/app/models/Inventario.php';
require_once ROOT . '/app/models/ProductoModel.php';
require_once ROOT . '/app/models/VeterinariaModel.php';

/** Almacén → Auditoría de inventario (solo administrador): diferencias, historial por producto y ajuste por conteo físico */
class AuditoriaInventarioController {

    private Inventario $inv;

    public function __construct() {
        if (!isset($_SESSION['usuario_id'])) {
            header('Location: ' . BASE_URL . '/');
            exit;
        }
        if (($_SESSION['usuario_rol'] ?? '') !== 'admin') {
            $_SESSION['flash_error'] = 'La auditoría de inventario es solo para administradores.';
            $this->redirect('almacen');
        }
        $this->inv = new Inventario();
    }

    public function index(): void {
        $veterinarias   = (new VeterinariaModel())->getAll();
        $veterinaria_id = (int)($_SESSION['veterinaria_id'] ?? 0);
        if ($veterinaria_id === 0 && !empty($veterinarias)) {
            $veterinaria_id = (int)$veterinarias[0]['id'];
            $_SESSION['veterinaria_id'] = $veterinaria_id;
        }
        $sucursal = '';
        foreach ($veterinarias as $v) { if ((int)$v['id'] === $veterinaria_id) { $sucursal = $v['nombre']; break; } }

        $this->inv->activarControl();   // saldo inicial de los productos que aún no tengan historial
        $productos = (new ProductoModel())->getAll($veterinaria_id);

        $elegido = null;
        $pid = (int)($_GET['producto'] ?? 0);
        foreach ($productos as $p) { if ((int)$p['id'] === $pid) { $elegido = $p; break; } }

        $datos = [
            'activePage'     => 'almacen',
            'veterinarias'   => $veterinarias,
            'veterinaria_id' => $veterinaria_id,
            'sucursal'       => $sucursal,
            'resumen'        => $this->inv->resumen($veterinaria_id),
            'externos'       => $this->inv->cambiosSinRegistrar($veterinaria_id),
            'diferencias'    => $this->inv->conciliacionDocumentos($veterinaria_id),
            'productos'      => $productos,
            'elegido'        => $elegido,
            'historial'      => $elegido ? $this->inv->historial($veterinaria_id, $pid) : [],
            'documentos'     => $elegido ? $this->inv->documentos($veterinaria_id, $pid) : [],
            'tipos'          => Inventario::TIPOS,
            'usuario'        => [
                'nombre' => $_SESSION['usuario_nombre'],
                'email'  => $_SESSION['usuario_email'],
                'rol'    => $_SESSION['usuario_rol'],
            ],
            'success' => $_SESSION['flash_success'] ?? '',
            'error'   => $_SESSION['flash_error']   ?? '',
        ];
        unset($_SESSION['flash_success'], $_SESSION['flash_error']);
        extract($datos);
        require ROOT . '/app/views/almacen/auditoria.php';
    }

    /** POST: deja el stock de un producto en lo contado físicamente, con su motivo */
    public function ajuste(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('almacen/auditoria');
        }
        $pid     = (int)($_POST['producto_id'] ?? 0);
        $texto   = trim((string)($_POST['contado'] ?? ''));
        $error   = preg_match('/^\d{1,7}$/', $texto)
            ? $this->inv->ajustarPorConteo((int)($_SESSION['veterinaria_id'] ?? 0), $pid, (int)$texto,
                (string)($_POST['motivo'] ?? ''), Seguridad::claveOperacion('almacen/auditoria/ajuste'))
            : 'La cantidad contada debe ser un número entero (0 o más).';
        $_SESSION[$error === '' ? 'flash_success' : 'flash_error'] = $error === ''
            ? 'Ajuste registrado. El stock quedó en lo contado y el cambio está en el historial.'
            : $error;
        $this->redirect('almacen/auditoria' . ($pid > 0 ? '?producto=' . $pid : ''));
    }

    /** POST: anota en el historial los cambios hechos fuera del sistema (no modifica el stock) */
    public function reconocer(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('almacen/auditoria');
        }
        $n = $this->inv->registrarCambiosExternos((int)($_SESSION['veterinaria_id'] ?? 0));
        $_SESSION['flash_success'] = "$n cambio(s) externo(s) anotado(s) en el historial. El stock no se modificó.";
        $this->redirect('almacen/auditoria');
    }

    private function redirect(string $ruta): void {
        header('Location: ' . BASE_URL . '/' . $ruta);
        exit;
    }
}
