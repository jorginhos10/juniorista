<?php

require_once ROOT . '/app/models/VencimientoModel.php';

class VencimientoController {

    private VencimientoModel $model;

    public function __construct() {
        if (!isset($_SESSION['usuario_id'])) {
            if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error' => 'Sesión expirada.']);
                exit;
            }
            header('Location: ' . BASE_URL . '/'); exit;
        }
        $this->model = new VencimientoModel();
    }

    /** Landing con todos los vencimientos de la sucursal activa */
    public function index(): void {
        require_once ROOT . '/app/models/IngresoModel.php';
        $veterinarias   = (new IngresoModel())->getVeterinarias();
        $veterinaria_id = (int)($_SESSION['veterinaria_id'] ?? 0);
        if ($veterinaria_id === 0 && !empty($veterinarias)) {
            $veterinaria_id = (int)$veterinarias[0]['id'];
            $_SESSION['veterinaria_id'] = $veterinaria_id;
        }
        $lotes = $this->model->getLotes($veterinaria_id);
        $datos = [
            'activePage'     => 'vencimientos',
            'lotes'          => $lotes,
            'conteos'        => VencimientoModel::conteos($lotes),
            'veterinarias'   => $veterinarias,
            'veterinaria_id' => $veterinaria_id,
            'usuario'        => [
                'nombre' => $_SESSION['usuario_nombre'],
                'email'  => $_SESSION['usuario_email'],
                'rol'    => $_SESSION['usuario_rol'],
            ],
        ];
        extract($datos);
        require ROOT . '/app/views/vencimientos/index.php';
    }

    /** JSON para la campana del header: lotes vencidos o por vencer (hasta DIAS_AVISO días) */
    public function resumen(): void {
        header('Content-Type: application/json; charset=utf-8');
        $lotes = $this->model->getLotes((int)($_SESSION['veterinaria_id'] ?? 0));
        $alertas = array_values(array_filter($lotes, fn($l) => $l['estado'] !== 'vigente'));
        echo json_encode([
            'total'   => count($alertas),
            'conteos' => VencimientoModel::conteos($lotes),
            'lotes'   => array_slice($alertas, 0, 8),
        ], JSON_UNESCAPED_UNICODE);
    }
}
