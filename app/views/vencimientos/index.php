<?php
$etiquetas = [
    'vencido' => ['Vencido',  'danger'],
    'critico' => ['Vence en ' . VencimientoModel::DIAS_CRITICO . ' días o menos', 'warning'],
    'proximo' => ['Próximo (hasta ' . VencimientoModel::DIAS_AVISO . ' días)', 'info'],
    'vigente' => ['Vigente', 'success'],
];
$nombreVet = '';
foreach ($veterinarias as $v) if ((int)$v['id'] === (int)$veterinaria_id) $nombreVet = $v['nombre'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PetControl &mdash; Vencimientos</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?= BASE_URL ?>/assets/css/style.css?v=<?= (int)@filemtime(ROOT . '/assets/css/style.css') ?>" rel="stylesheet">
</head>
<body class="dashboard-body">

<div class="app-layout">

    <?php require ROOT . '/app/views/layouts/sidebar.php'; ?>

    <div class="main-wrapper">

        <header class="topbar">
            <div class="topbar-left">
                <h5 class="topbar-title mb-0">Vencimientos</h5>
                <p class="topbar-date mb-0">Productos en existencia según la fecha de vencimiento de sus ingresos</p>
            </div>
            <div class="topbar-right">
                <?php require ROOT . '/app/views/layouts/vet_selector.php'; ?>
                <div class="dropdown">
                    <button class="btn btn-link topbar-avatar-btn p-0" data-bs-toggle="dropdown">
                        <div class="avatar-md"><?= strtoupper(substr($usuario['nombre'], 0, 1)) ?></div>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
                        <li>
                            <div class="dropdown-header">
                                <div class="fw-semibold"><?= htmlspecialchars($usuario['nombre']) ?></div>
                                <div class="text-muted small"><?= htmlspecialchars($usuario['email']) ?></div>
                                <span class="badge badge-rol mt-1"><?= htmlspecialchars(ucfirst($usuario['rol'])) ?></span>
                            </div>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <a class="dropdown-item text-danger" href="<?= BASE_URL ?>/logout" onclick="return confirm('¿Cerrar sesión?')">
                                <i class="bi bi-box-arrow-right me-2"></i>Cerrar Sesión
                            </a>
                        </li>
                    </ul>
                </div>
            </div>
        </header>

        <main class="main-content">

            <div class="row g-3 mb-4">
                <?php foreach (['vencido' => 'x-octagon', 'critico' => 'exclamation-triangle', 'proximo' => 'hourglass-split', 'vigente' => 'check-circle'] as $k => $ico): ?>
                <div class="col-6 col-xl-3">
                    <div class="stat-card">
                        <div class="stat-icon bg-<?= $etiquetas[$k][1] ?>-soft"><i class="bi bi-<?= $ico ?> text-<?= $etiquetas[$k][1] ?>"></i></div>
                        <div>
                            <div class="stat-value"><?= (int)$conteos[$k] ?></div>
                            <div class="stat-label"><?= htmlspecialchars($etiquetas[$k][0]) ?></div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white border-0 d-flex align-items-center justify-content-between pt-3 pb-2 gap-2 flex-wrap">
                    <h6 class="card-title mb-0 fw-semibold">
                        Lotes con vencimiento
                        <span class="badge categoria-badge ms-1"><?= htmlspecialchars($nombreVet) ?></span>
                    </h6>
                    <div class="d-flex gap-2 flex-wrap">
                        <select class="form-select form-select-sm" id="filtroEstado" style="width:auto;">
                            <option value="">Todos</option>
                            <option value="alerta" selected>Vencidos y por vencer</option>
                            <?php foreach ($etiquetas as $k => $e): ?><option value="<?= $k ?>"><?= htmlspecialchars($e[0]) ?></option><?php endforeach; ?>
                        </select>
                        <input type="text" class="form-control form-control-sm" id="buscador" placeholder="Buscar producto o lote…" style="width:210px;">
                    </div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Producto</th><th>Lote</th><th class="text-center">Unidades</th>
                                    <th>Vence</th><th>Estado</th>
                                </tr>
                            </thead>
                            <tbody id="cuerpo">
                            <?php foreach ($lotes as $l): $e = $etiquetas[$l['estado']]; ?>
                                <tr data-estado="<?= $l['estado'] ?>"
                                    data-texto="<?= htmlspecialchars(mb_strtolower($l['producto'] . ' ' . $l['codigo'] . ' ' . $l['lote'])) ?>">
                                    <td>
                                        <div class="fw-semibold"><?= htmlspecialchars($l['producto']) ?></div>
                                        <?php if ($l['codigo']): ?><small class="text-muted"><?= htmlspecialchars($l['codigo']) ?></small><?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($l['lote'] ?: '—') ?></td>
                                    <td class="text-center"><?= (int)$l['unidades'] ?></td>
                                    <td><?= date('d/m/Y', strtotime($l['fecha_vencimiento'])) ?></td>
                                    <td>
                                        <span class="badge bg-<?= $e[1] ?><?= $e[1] === 'warning' || $e[1] === 'info' ? ' text-dark' : '' ?>">
                                            <?php if ($l['dias'] < 0): ?>Vencido hace <?= -$l['dias'] ?> d
                                            <?php elseif ($l['dias'] === 0): ?>Vence hoy
                                            <?php else: ?>En <?= $l['dias'] ?> d<?php endif; ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$lotes): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No hay lotes con fecha de vencimiento en esta veterinaria.</td></tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="text-center text-muted py-4 d-none" id="sinResultados">Sin resultados.</div>
                </div>
            </div>

        </main>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
(function () {
    var filtro = document.getElementById('filtroEstado'), q = document.getElementById('buscador'),
        filas = document.querySelectorAll('#cuerpo tr[data-estado]'), vacio = document.getElementById('sinResultados');
    function norm(t) { return String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }
    function aplicar() {
        var partes = norm(q.value).trim().split(/\s+/).filter(Boolean), n = 0;
        filas.forEach(function (tr) {
            var e = tr.dataset.estado, ok = !filtro.value || filtro.value === e ||
                (filtro.value === 'alerta' && e !== 'vigente');
            var t = norm(tr.dataset.texto);
            ok = ok && partes.every(function (x) { return t.indexOf(x) !== -1; });
            tr.style.display = ok ? '' : 'none';
            if (ok) n++;
        });
        vacio.classList.toggle('d-none', n > 0 || !filas.length);
    }
    filtro.addEventListener('change', aplicar);
    q.addEventListener('input', aplicar);
    aplicar();
})();
</script>
</body>
</html>
