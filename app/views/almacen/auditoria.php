<?php
$e = fn($t) => htmlspecialchars((string)($t ?? ''), ENT_QUOTES, 'UTF-8');
$signo = fn($n) => ((int)$n > 0 ? '+' : '') . number_format((int)$n);
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT;
$pendientes = array_values(array_filter($diferencias, fn($d) => !$d['conteo']));
$resueltas  = count($diferencias) - count($pendientes);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PetControl &mdash; Auditoría de inventario</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?= BASE_URL ?>/assets/css/style.css?v=<?= (int)@filemtime(ROOT . '/assets/css/style.css') ?>" rel="stylesheet">
    <style>
        .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
        .tabla-alta { max-height: 460px; overflow: auto; }
        .tabla-alta thead th { position: sticky; top: 0; z-index: 1; }
    </style>
</head>
<body class="dashboard-body">

<div class="app-layout">

    <?php require ROOT . '/app/views/layouts/sidebar.php'; ?>

    <div class="main-wrapper">

        <header class="topbar">
            <div class="topbar-left">
                <h5 class="topbar-title mb-0">Auditoría de inventario</h5>
                <p class="topbar-date mb-0">
                    <a href="<?= BASE_URL ?>/almacen" class="text-decoration-none text-muted">Almacén</a>
                    <i class="bi bi-chevron-right mx-1" style="font-size:.7rem"></i> <?= $e($sucursal) ?>
                </p>
            </div>
            <div class="topbar-right">
                <?php require ROOT . '/app/views/layouts/vet_selector.php'; ?>
                <div class="dropdown">
                    <button class="btn btn-link topbar-avatar-btn p-0" data-bs-toggle="dropdown">
                        <div class="avatar-md"><?= $e(mb_strtoupper(mb_substr($usuario['nombre'], 0, 1))) ?></div>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
                        <li><div class="dropdown-header"><div class="fw-semibold"><?= $e($usuario['nombre']) ?></div></div></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item text-danger" href="<?= BASE_URL ?>/logout" onclick="return confirm('¿Cerrar sesión?')"><i class="bi bi-box-arrow-right me-2"></i>Cerrar Sesión</a></li>
                    </ul>
                </div>
            </div>
        </header>

        <main class="main-content">

            <?php if (!empty($success)): ?>
            <div class="alert alert-success py-2"><i class="bi bi-check-circle-fill me-2"></i><?= $e($success) ?></div>
            <?php endif; ?>
            <?php if (!empty($error)): ?>
            <div class="alert alert-danger py-2"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= $e($error) ?></div>
            <?php endif; ?>

            <div class="row g-3 mb-3">
                <?php foreach ([
                    ['Productos en inventario', number_format((int)$resumen['productos']), 'boxes', 'primary', number_format((int)$resumen['controlados']) . ' con historial'],
                    ['Cambios por fuera del sistema', number_format(count($externos)), 'shield-exclamation', $externos ? 'danger' : 'success', 'sin anotar'],
                    ['No cuadran con los documentos', number_format(count($pendientes)), 'exclamation-diamond', $pendientes ? 'warning' : 'success', $resueltas ? ($resueltas === 1 ? '1 más resuelto por conteo' : $resueltas . ' más resueltos por conteo') : 'pendientes de conteo físico'],
                    ['Stock negativo', number_format((int)$resumen['negativos']), 'dash-circle', (int)$resumen['negativos'] ? 'danger' : 'success', 'no debería haber'],
                ] as [$titulo, $valor, $icono, $color, $nota]): ?>
                <div class="col-6 col-xl-3">
                    <div class="card border-0 shadow-sm h-100"><div class="card-body d-flex gap-3 align-items-center">
                        <i class="bi bi-<?= $icono ?> fs-2 text-<?= $color ?>"></i>
                        <div><div class="fs-4 fw-bold num"><?= $valor ?></div><div class="small fw-semibold"><?= $titulo ?></div><div class="small text-muted"><?= $nota ?></div></div>
                    </div></div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Historial de un producto -->
            <div class="card border-0 shadow-sm mb-3" id="historial">
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2">
                        <h6 class="fw-bold mb-0"><i class="bi bi-clock-history me-1"></i>Historial de un producto</h6>
                        <input type="text" class="form-control form-control-sm" style="max-width:420px" id="buscarProducto" list="listaProductos" placeholder="Escribe el nombre o código y elige…" autocomplete="off">
                        <datalist id="listaProductos">
                            <?php foreach ($productos as $p): ?>
                            <option value="<?= $e($p['nombre'] . ' · ' . ($p['codigo'] ?: 's/c') . ' · #' . $p['id']) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                    </div>

                    <?php if ($elegido): ?>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                        <div><strong><?= $e($elegido['nombre']) ?></strong> <span class="text-muted small"><?= $e($elegido['codigo']) ?></span></div>
                        <span class="badge text-bg-primary">Stock actual: <?= number_format((int)$elegido['stock']) ?></span>
                        <button type="button" class="btn btn-outline-primary btn-sm ms-auto"
                                onclick='contar(<?= (int)$elegido['id'] ?>, <?= json_encode($elegido['nombre'], $jsonFlags) ?>, <?= (int)$elegido['stock'] ?>)'>
                            <i class="bi bi-clipboard-check me-1"></i>Registrar conteo físico
                        </button>
                    </div>

                    <div class="small fw-semibold text-muted mb-1">Movimientos registrados desde que se activó el control (el más reciente arriba)</div>
                    <div class="table-responsive tabla-alta mb-3">
                        <table class="table table-sm table-hover align-middle mb-0 small">
                            <thead class="table-light"><tr><th>Fecha</th><th>Movimiento</th><th>Documento</th><th class="text-end">Cantidad</th><th class="text-end">Antes</th><th class="text-end">Después</th><th>Usuario</th><th>Nota</th></tr></thead>
                            <tbody>
                            <?php foreach ($historial as $m): ?>
                                <tr class="<?= $m['tipo'] === 'cambio_externo' ? 'table-danger' : ($m['tipo'] === 'ajuste_conteo' ? 'table-info' : '') ?>">
                                    <td class="text-nowrap"><?= $e(date('d/m/Y H:i', strtotime($m['created_at']))) ?></td>
                                    <td><?= $e($tipos[$m['tipo']] ?? $m['tipo']) ?></td>
                                    <td class="text-nowrap"><?= $m['documento'] ? $e(ucfirst($m['documento']) . ' #' . $m['documento_id']) : '—' ?></td>
                                    <td class="text-end num fw-semibold <?= (int)$m['cantidad'] < 0 ? 'text-danger' : 'text-success' ?>"><?= $signo($m['cantidad']) ?></td>
                                    <td class="text-end num"><?= number_format((int)$m['stock_antes']) ?></td>
                                    <td class="text-end num fw-semibold"><?= number_format((int)$m['stock_despues']) ?></td>
                                    <td><?= $e($m['usuario'] ?? '—') ?></td>
                                    <td class="text-muted"><?= $e($m['nota']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$historial): ?><tr><td colspan="8" class="text-center text-muted py-3">Sin movimientos registrados todavía.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="small fw-semibold text-muted mb-1">Documentos vigentes del producto (incluye lo anterior al historial)</div>
                    <div class="table-responsive tabla-alta">
                        <table class="table table-sm table-hover align-middle mb-0 small">
                            <thead class="table-light"><tr><th>Fecha</th><th>Documento</th><th class="text-end">Cantidad</th><th class="text-end">Acumulado</th><th>Usuario</th></tr></thead>
                            <tbody>
                            <?php $acum = 0; foreach ($documentos as $d): $acum += (int)$d['cantidad']; ?>
                                <tr>
                                    <td class="text-nowrap"><?= $e(date('d/m/Y H:i', strtotime($d['fecha']))) ?></td>
                                    <td><?= $e($d['tipo'] . ' #' . $d['id']) ?></td>
                                    <td class="text-end num <?= (int)$d['cantidad'] < 0 ? 'text-danger' : 'text-success' ?>"><?= $signo($d['cantidad']) ?></td>
                                    <td class="text-end num <?= $acum < 0 ? 'text-danger fw-bold' : '' ?>"><?= number_format($acum) ?></td>
                                    <td><?= $e($d['usuario'] ?? '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$documentos): ?><tr><td colspan="5" class="text-center text-muted py-3">Este producto no tiene documentos en esta sucursal.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else: ?>
                    <p class="text-muted small mb-0">Elige un producto para ver cada entrada y salida, quién la hizo y cómo quedó el stock.</p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($externos): ?>
            <div class="card border-0 shadow-sm mb-3 border-start border-danger border-4">
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2">
                        <h6 class="fw-bold mb-0 text-danger"><i class="bi bi-shield-exclamation me-1"></i>Stock cambiado por fuera del sistema</h6>
                        <form method="POST" action="<?= BASE_URL ?>/almacen/auditoria/reconocer" onsubmit="return confirm('¿Anotar estos cambios en el historial? El stock no se modifica.')">
                            <button class="btn btn-outline-danger btn-sm" type="submit">Anotar en el historial</button>
                        </form>
                    </div>
                    <p class="small text-muted">Alguien modificó estas existencias directamente en la base de datos (por ejemplo con un script). Revisa la causa antes de anotarlo.</p>
                    <div class="table-responsive tabla-alta">
                        <table class="table table-sm align-middle mb-0 small">
                            <thead class="table-light"><tr><th>Producto</th><th class="text-end">Según historial</th><th class="text-end">Stock actual</th><th class="text-end">Diferencia</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($externos as $x): ?>
                                <tr><td><?= $e($x['nombre']) ?> <span class="text-muted"><?= $e($x['codigo']) ?></span></td>
                                    <td class="text-end num"><?= number_format((int)$x['saldo']) ?></td><td class="text-end num"><?= number_format((int)$x['stock']) ?></td>
                                    <td class="text-end num fw-bold text-danger"><?= $signo($x['diferencia']) ?></td>
                                    <td class="text-end"><a class="btn btn-sm btn-light" href="<?= BASE_URL ?>/almacen/auditoria?producto=<?= (int)$x['id'] ?>#historial">Historial</a></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="card border-0 shadow-sm">
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-2">
                        <h6 class="fw-bold mb-0"><i class="bi bi-exclamation-diamond me-1"></i>Stock que no cuadra con los documentos</h6>
                        <input type="text" class="form-control form-control-sm" style="max-width:300px" id="filtroDif" placeholder="Filtrar…" autocomplete="off">
                    </div>
                    <p class="small text-muted">
                        Según los documentos: ingresos − traslados enviados − ventas no anuladas − pérdidas − descargos. Una diferencia no se corrige sola:
                        <strong>cuenta físicamente el producto</strong> y registra el conteo; queda anotado con su motivo y no se borra ningún documento.
                    </p>
                    <div class="table-responsive tabla-alta">
                        <table class="table table-sm table-hover align-middle mb-0 small" id="tablaDif">
                            <thead class="table-light"><tr><th>Producto</th><th class="text-end">Ingresos</th><th class="text-end">Ventas</th><th class="text-end">Otras salidas</th><th class="text-end">Según documentos</th><th class="text-end">Stock actual</th><th class="text-end">Diferencia</th><th>Observación</th><th></th></tr></thead>
                            <tbody>
                            <?php foreach ($diferencias as $d):
                                $obs = $d['conteo'] ? 'Resuelto: conteo físico del ' . date('d/m/Y', strtotime($d['conteo']))
                                    : ((int)$d['ingresos'] === 0 && (int)$d['stock'] > 0 ? 'Stock sin ningún ingreso (carga directa o migración)'
                                    : ((int)$d['diferencia'] > 0 ? 'Hay más unidades de las que explican los documentos' : 'Faltan unidades según los documentos'));
                            ?>
                                <tr class="<?= $d['conteo'] ? 'text-muted' : '' ?>" data-q="<?= $e(mb_strtolower($d['nombre'] . ' ' . $d['codigo'])) ?>">
                                    <td><?= $e($d['nombre']) ?><div class="text-muted"><?= $e($d['codigo']) ?></div></td>
                                    <td class="text-end num"><?= number_format((int)$d['ingresos']) ?></td>
                                    <td class="text-end num"><?= number_format((int)$d['ventas']) ?></td>
                                    <td class="text-end num"><?= number_format((int)$d['traslados_salida'] + (int)$d['perdidas'] + (int)$d['descargos']) ?></td>
                                    <td class="text-end num"><?= number_format((int)$d['esperado']) ?></td>
                                    <td class="text-end num fw-semibold"><?= number_format((int)$d['stock']) ?></td>
                                    <td class="text-end num fw-bold <?= $d['conteo'] ? '' : 'text-danger' ?>"><?= $signo($d['diferencia']) ?></td>
                                    <td><?= $e($obs) ?></td>
                                    <td class="text-end text-nowrap">
                                        <a class="btn btn-sm btn-light" title="Historial" href="<?= BASE_URL ?>/almacen/auditoria?producto=<?= (int)$d['id'] ?>#historial"><i class="bi bi-clock-history"></i></a>
                                        <button type="button" class="btn btn-sm btn-outline-primary" title="Registrar conteo físico"
                                                onclick='contar(<?= (int)$d['id'] ?>, <?= json_encode($d['nombre'], $jsonFlags) ?>, <?= (int)$d['stock'] ?>)'><i class="bi bi-clipboard-check"></i></button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$diferencias): ?><tr><td colspan="9" class="text-center text-success py-4"><i class="bi bi-check-circle me-1"></i>Todo el stock de la sucursal cuadra con sus documentos.</td></tr><?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </main>
    </div>
</div>

<div class="modal fade" id="modalConteo" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" action="<?= BASE_URL ?>/almacen/auditoria/ajuste" class="modal-content border-0 shadow" autocomplete="off">
            <input type="hidden" name="producto_id" id="c-pid">
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold"><i class="bi bi-clipboard-check text-primary me-2"></i>Conteo físico</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2"><strong id="c-nombre"></strong><br><span class="text-muted small">Sucursal <?= $e($sucursal) ?> · el sistema tiene <strong id="c-stock"></strong></span></p>
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="c-contado">Unidades que contaste <span class="text-danger">*</span></label>
                    <input type="number" class="form-control" name="contado" id="c-contado" min="0" step="1" required>
                    <div class="form-text" id="c-dif"></div>
                </div>
                <div>
                    <label class="form-label fw-semibold" for="c-motivo">Motivo <span class="text-danger">*</span></label>
                    <textarea class="form-control" name="motivo" id="c-motivo" rows="2" minlength="5" maxlength="255" required placeholder="Ej: conteo del 30/11 por Rosita; sobraban unidades por una edición antigua"></textarea>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button>
                <button type="submit" class="btn btn-primary-custom">Guardar ajuste</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
const $id = id => document.getElementById(id);
let stockSistema = 0;
function contar(pid, nombre, stock) {
    stockSistema = stock;
    $id('c-pid').value = pid;
    $id('c-nombre').textContent = nombre;
    $id('c-stock').textContent = stock + ' unidad(es)';
    $id('c-contado').value = ''; $id('c-motivo').value = ''; $id('c-dif').textContent = '';
    bootstrap.Modal.getOrCreateInstance($id('modalConteo')).show();
}
$id('c-contado').addEventListener('input', e => {
    const n = parseInt(e.target.value, 10);
    $id('c-dif').textContent = Number.isNaN(n) ? '' : (n === stockSistema ? 'Coincide con el sistema.' : 'El stock cambiará en ' + (n > stockSistema ? '+' : '') + (n - stockSistema) + '.');
});
$id('buscarProducto').addEventListener('change', e => {
    const m = e.target.value.match(/#(\d+)$/);
    if (m) location.href = '<?= BASE_URL ?>/almacen/auditoria?producto=' + m[1] + '#historial';
});
$id('filtroDif').addEventListener('input', e => {
    const q = e.target.value.trim().toLowerCase();
    document.querySelectorAll('#tablaDif tbody tr[data-q]').forEach(tr => tr.classList.toggle('d-none', q !== '' && !tr.dataset.q.includes(q)));
});
</script>
</body>
</html>
