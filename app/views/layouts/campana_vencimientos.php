<!-- Campana de vencimientos en el header: lotes vencidos o por vencer de la sucursal activa -->
<style>
.vc-wrap { position:relative; display:inline-block; }
.vc-btn { position:relative; display:inline-flex; align-items:center; justify-content:center; width:38px; height:38px;
          border:1px solid #e2e8f0; border-radius:10px; background:#fff; color:#475569; font-size:1.05rem; cursor:pointer; transition:background .15s; }
.vc-btn:hover { background:#f1f5f9; }
.vc-badge { position:absolute; top:-6px; right:-6px; min-width:19px; height:19px; padding:0 5px; border-radius:10px; background:#dc2626; color:#fff;
            font-size:.68rem; font-weight:700; line-height:19px; text-align:center; display:none; }
.vc-badge.aviso { background:#f59e0b; }
.vc-panel { position:absolute; right:0; top:46px; width:350px; max-width:92vw; background:#fff; border-radius:12px; z-index:1500;
            box-shadow:0 12px 40px rgba(15,23,42,.22); display:none; overflow:hidden; }
.vc-panel.abierto { display:block; }
.vc-head { padding:.7rem 1rem; font-weight:700; color:#1e293b; border-bottom:1px solid #e2e8f0; }
.vc-item { display:flex; justify-content:space-between; gap:.6rem; padding:.55rem 1rem; border-bottom:1px solid #f1f5f9; font-size:.84rem; }
.vc-item small { color:#94a3b8; display:block; }
.vc-nom { color:#1e293b; word-break:break-word; }
.vc-dias { flex-shrink:0; align-self:center; font-size:.72rem; font-weight:700; padding:.2rem .5rem; border-radius:20px; white-space:nowrap; }
.vc-dias.vencido { background:#fee2e2; color:#b91c1c; }
.vc-dias.critico { background:#fef3c7; color:#92400e; }
.vc-dias.proximo { background:#e0f2fe; color:#075985; }
.vc-vacio { padding:1.2rem 1rem; text-align:center; color:#64748b; font-size:.85rem; }
.vc-mas { display:block; padding:.65rem 1rem; text-align:center; font-weight:600; font-size:.85rem; color:#4f46e5; text-decoration:none; background:#f8fafc; }
.vc-mas:hover { background:#eef2ff; }
</style>
<script>
(function () {
    function esc(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) {
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
    function fecha(f) { var p = String(f).split('-'); return p[2] + '/' + p[1] + '/' + p[0]; }
    function textoDias(d) { return d < 0 ? 'Vencido hace ' + (-d) + ' d' : (d === 0 ? 'Vence hoy' : 'En ' + d + ' d'); }

    document.addEventListener('DOMContentLoaded', function () {
        var destino = document.querySelector('.topbar-right');
        if (!destino) return;
        var wrap = document.createElement('div');
        wrap.className = 'vc-wrap';
        wrap.innerHTML = '<button type="button" class="vc-btn" title="Vencimientos" aria-label="Vencimientos"><i class="bi bi-bell"></i><span class="vc-badge"></span></button>' +
            '<div class="vc-panel"><div class="vc-head"><i class="bi bi-calendar-x me-1"></i>Vencimientos</div>' +
            '<div class="vc-lista"><div class="vc-vacio">Cargando…</div></div>' +
            '<a class="vc-mas" href="<?= BASE_URL ?>/vencimientos">Ver más</a></div>';
        destino.insertBefore(wrap, destino.firstChild);

        var btn = wrap.querySelector('.vc-btn'), badge = wrap.querySelector('.vc-badge'),
            panel = wrap.querySelector('.vc-panel'), lista = wrap.querySelector('.vc-lista');
        btn.addEventListener('click', function (e) { e.stopPropagation(); panel.classList.toggle('abierto'); });
        document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) panel.classList.remove('abierto'); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') panel.classList.remove('abierto'); });

        fetch('<?= BASE_URL ?>/vencimientos/resumen', {headers: {'Accept': 'application/json'}, credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.error) throw new Error(d.error);
                if (d.total > 0) {
                    badge.textContent = d.total > 99 ? '99+' : d.total;
                    badge.style.display = 'block';
                    if (!d.conteos.vencido && !d.conteos.critico) badge.classList.add('aviso');
                }
                lista.innerHTML = d.lotes.length ? d.lotes.map(function (l) {
                    return '<div class="vc-item"><div class="vc-nom">' + esc(l.producto) +
                        '<small>' + (l.lote ? 'Lote ' + esc(l.lote) + ' · ' : '') + l.unidades + ' und · ' + fecha(l.fecha_vencimiento) + '</small></div>' +
                        '<span class="vc-dias ' + esc(l.estado) + '">' + textoDias(l.dias) + '</span></div>';
                }).join('') : '<div class="vc-vacio"><i class="bi bi-check-circle text-success me-1"></i>Nada vencido ni por vencer</div>';
            })
            .catch(function () { lista.innerHTML = '<div class="vc-vacio text-danger">No se pudieron cargar los vencimientos</div>'; });
    });
})();
</script>
