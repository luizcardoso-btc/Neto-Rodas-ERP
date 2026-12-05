<?php
use App\Database;

// Inventario: compara a contagem fisica (caderno) com o sistema, item por item, mostra o historico de cada
// diferenca e permite acertar o estoque de uma vez (fica registrado como "Inventario").
$cats = ['roda' => 'Rodas', 'pneu' => 'Pneus', 'parafuso' => 'Parafusos'];
$cat = array_key_exists($_GET['cat'] ?? '', $cats) ? $_GET['cat'] : 'roda';
$cond = in_array($_GET['cond'] ?? '', ['novo', 'usado', 'atacado'], true) ? $_GET['cond'] : '';
$dono = upper(trim((string) ($_GET['dono'] ?? '')));
$keep = fn (array $x = []) => url('inventario', array_merge(['cat' => $cat, 'cond' => $cond, 'dono' => $dono], $x));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apply') {
    $counted = (array) ($_POST['count'] ?? []);
    $n = 0;
    $pdo = Database::pdo();
    $pdo->beginTransaction();
    try {
        foreach ($counted as $pid => $v) {
            if (trim((string) $v) === '' || !preg_match('/^\d+$/', trim((string) $v))) {
                continue;
            }
            $p = Database::one('SELECT id, stock FROM products WHERE id = ? FOR UPDATE', [(int) $pid]);
            $new = (int) $v;
            if (!$p || (int) $p['stock'] === $new) {
                continue;
            }
            $delta = $new - (int) $p['stock'];
            Database::run('UPDATE products SET stock = ? WHERE id = ?', [$new, $p['id']]);
            Database::insert(
                "INSERT INTO stock_movements (product_id, type, quantity, reason) VALUES (?, 'adjust', ?, ?)",
                [$p['id'], $delta, sprintf('Inventario %s: contado %d, sistema tinha %d', date('d/m/Y'), $new, $p['stock'])]
            );
            $n++;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    flash('ok', $n ? "Estoque acertado em $n item(ns). Cada acerto ficou no historico como \"Inventario\"." : 'Nada para acertar: a contagem bate com o sistema.');
    redirect($keep());
}

$w = 'active = 1 AND category = ?';
$a = [$cat];
if ($cond !== '') { $w .= ' AND condition_type = ?'; $a[] = $cond; }
if ($dono !== '') { $w .= ' AND owner = ?'; $a[] = $dono; }
$items = Database::all(
    "SELECT id, name, brand, condition_type, owner, no_invoice, location, rim, stock FROM products
     WHERE $w ORDER BY owner = 'NETO' DESC, owner, FIELD(condition_type, 'novo', 'usado', 'atacado'), name, brand",
    $a
);
// grupos (dono + condicao) com total, para os botoes
$groups = Database::all(
    "SELECT owner, condition_type c, COUNT(*) n, COALESCE(SUM(stock),0) q FROM products WHERE active = 1 AND category = ?
     GROUP BY owner, condition_type ORDER BY owner = 'NETO' DESC, owner, FIELD(condition_type, 'novo', 'usado', 'atacado')",
    [$cat]
);
$inactive = (int) Database::value('SELECT COALESCE(SUM(stock),0) FROM products WHERE active = 0 AND category = ?', [$cat]);
$moves = [];
if ($items) {
    $ids = implode(',', array_map('intval', array_column($items, 'id')));
    foreach (Database::all(
        "SELECT m.product_id, m.type, m.quantity, m.reason, m.sale_id, m.created_at FROM stock_movements m
         WHERE m.product_id IN ($ids) AND m.created_at >= DATE_SUB(NOW(), INTERVAL 120 DAY) ORDER BY m.id DESC"
    ) as $m) {
        if (count($moves[$m['product_id']] ?? []) < 12) {
            $moves[$m['product_id']][] = $m;
        }
    }
}
// ---- pistas da diferenca ----
// 1) possiveis cadastros duplicados: mesma medida (ou mesmo nome sem "PNEU"/espacos), mesma condicao e mesmo dono
$norm = function (array $i): string {
    if ($i['width'] && $i['profile'] && $i['rim']) {
        $k = $i['width'] . '/' . $i['profile'] . 'R' . digits((string) $i['rim']);
    } else {
        $n = upper((string) $i['name']);
        $n = (string) preg_replace('/^(PNEUS?|JOGO DE RODAS?|RODAS?)\s+/', '', $n);
        if (preg_match('#(\d{3})\s*/\s*(\d{2})\s*R?\s*(\d{2})#', $n, $m)) {
            $k = "$m[1]/$m[2]R$m[3]";
        } else {
            $k = (string) preg_replace('/[^A-Z0-9]/', '', $n);
        }
    }
    return $k . '|' . $i['condition_type'] . '|' . $i['owner'];
};
$all = Database::all("SELECT id, name, brand, condition_type, owner, width, profile, rim, stock, created_at FROM products WHERE active = 1 AND category = ? ORDER BY id", [$cat]);
$bucket = [];
foreach ($all as $i) {
    $bucket[$norm($i)][] = $i;
}
$dups = array_values(array_filter($bucket, function ($g) {
    if (count($g) < 2) {
        return false;
    }
    $brands = array_map(fn ($i) => upper(trim((string) $i['brand'])), $g);
    // mesma marca repetida, ou algum sem marca (nao da para saber se e outro pneu)
    return count($brands) !== count(array_unique($brands)) || in_array('', $brands, true);
}));
// cadastros suspeitos (com estoque): teste, sem marca, sem preco/custo, nome fora do padrao, nunca movimentado
$sus = [];
$moved = [];
foreach (Database::all("SELECT m.product_id, COUNT(*) n, SUM(m.sale_id IS NOT NULL) vendas FROM stock_movements m JOIN products p ON p.id = m.product_id WHERE p.category = ? GROUP BY m.product_id", [$cat]) as $r) {
    $moved[(int) $r['product_id']] = $r;
}
foreach (Database::all("SELECT * FROM products WHERE active = 1 AND category = ? AND stock > 0" . ($cond !== '' ? ' AND condition_type = ' . Database::pdo()->quote($cond) : '') . ($dono !== '' ? ' AND owner = ' . Database::pdo()->quote($dono) : '') . ' ORDER BY id DESC', [$cat]) as $i) {
    $why = [];
    $nm = upper((string) $i['name'] . ' ' . $i['brand'] . ' ' . $i['description']);
    if (preg_match('/\b(TESTE?|TEST|EXEMPLO|ASDF|XXX)\b/', $nm)) { $why[] = 'parece cadastro de teste'; }
    if ($cat !== 'parafuso' && trim((string) $i['brand']) === '' && !preg_match('/JOGO DE RODA/', upper((string) $i['name']))) { $why[] = 'sem marca'; }
    if ($cat === 'pneu' && (!$i['width'] || !$i['profile'] || !$i['rim'])) { $why[] = 'sem medida (largura/perfil/aro)'; }
    if ((float) $i['price'] <= 0) { $why[] = 'sem preço de venda'; }
    if ((float) $i['cost_price'] <= 0) { $why[] = 'sem custo'; }
    $mv = $moved[(int) $i['id']] ?? null;
    if (!$mv || !(int) $mv['vendas']) { $why[] = 'nunca saiu numa venda'; }
    if ((int) $i['stock'] === 1) { $why[] = 'só 1 no sistema'; }
    if (count($why) >= 2 || in_array('parece cadastro de teste', $why, true)) {
        $i['why'] = $why;
        $sus[] = $i;
    }
}
usort($sus, fn ($a, $b) => count($b['why']) <=> count($a['why']));
$noMeasure = $cat === 'pneu' ? array_values(array_filter($all, fn ($i) => !$i['width'] || !$i['profile'] || !$i['rim'])) : [];
// 2) tudo o que fez o estoque subir nos ultimos 60 dias (entradas), por tipo
$ins = Database::all(
    "SELECT m.product_id, p.name, p.brand, p.condition_type, p.owner, m.type, m.quantity, m.reason, m.sale_id, m.created_at
     FROM stock_movements m JOIN products p ON p.id = m.product_id
     WHERE p.category = ? AND m.created_at >= DATE_SUB(NOW(), INTERVAL 60 DAY)
       AND ((m.type = 'in' AND m.quantity > 0) OR (m.type = 'adjust' AND m.quantity > 0))
     ORDER BY m.id DESC LIMIT 300",
    [$cat]
);
$kind = function (string $r): string {
    $r = mb_strtolower($r);
    return match (true) {
        str_contains($r, 'inicial') => 'Cadastro com estoque inicial',
        str_contains($r, 'apagada') => 'Venda apagada (voltou ao estoque)',
        str_contains($r, 'troca') => 'Troca (usado recebido)',
        str_contains($r, 'devolv') || str_contains($r, 'emprest') => 'Empréstimo / devolução',
        str_contains($r, 'invent') => 'Inventário',
        str_contains($r, 'editad') || str_contains($r, 'edicao') => 'Venda editada',
        default => 'Ajuste manual / entrada',
    };
};
$insBy = [];
foreach ($ins as $m) {
    $k = $kind((string) $m['reason']);
    $insBy[$k]['q'] = ($insBy[$k]['q'] ?? 0) + (int) $m['quantity'];
    $insBy[$k]['rows'][] = $m;
}
uasort($insBy, fn ($a, $b) => $b['q'] <=> $a['q']);

$total = array_sum(array_map(fn ($i) => (int) $i['stock'], $items));
$byCond = [];
foreach ($items as $i) {
    $byCond[$i['condition_type']] = ($byCond[$i['condition_type']] ?? 0) + (int) $i['stock'];
}
$unit = $cat === 'pneu' ? 'un.' : 'jogo(s)';
?>
<section class="hero slim"><div><h1>Inventário</h1><p>Digite o que vocês contaram (o caderno) ao lado de cada item. O sistema mostra a diferença na hora e o histórico de cada item que não bate.</p></div>
  <a class="btn ghost sm" href="<?= e(url('estoque')) ?>">Voltar ao estoque</a></section>

<div class="fin-tabs" style="margin:0 0 8px">
  <?php foreach ($cats as $k => $l): ?><a class="pill <?= $cat === $k ? 'on' : '' ?>" href="<?= e(url('inventario', ['cat' => $k])) ?>"><?= e($l) ?></a><?php endforeach; ?>
</div>
<div class="fin-tabs inv-grp" style="margin:0 0 12px">
  <a class="pill <?= $cond === '' && $dono === '' ? 'on' : '' ?>" href="<?= e(url('inventario', ['cat' => $cat])) ?>">Todos</a>
  <?php foreach ($groups as $g): $lbl = mb_strtolower($cats[$cat]) . ' ' . ($g['c'] === 'novo' ? ($cat === 'roda' ? 'novas' : 'novos') : ($g['c'] === 'usado' ? ($cat === 'roda' ? 'usadas' : 'usados') : 'atacado')); ?>
    <a class="pill <?= $cond === $g['c'] && $dono === $g['owner'] ? 'on' : '' ?>" href="<?= e(url('inventario', ['cat' => $cat, 'cond' => $g['c'], 'dono' => $g['owner']])) ?>"><span class="dot <?= $g['c'] === 'usado' ? 'redd' : ($g['c'] === 'atacado' ? 'orangd' : 'greend') ?>"></span><?= e(ucfirst($lbl)) ?> <b class="<?= $g['owner'] === 'NETO' ? 'o-neto' : 'o-other' ?>"><?= e($g['owner']) ?></b> <span class="small"><?= (int) $g['q'] ?></span></a>
  <?php endforeach; ?>
</div>

<div class="inv-sum card">
  <div><span>No sistema</span><b><?= $total ?></b><small><?= e($unit) ?> · <?= implode(' · ', array_map(fn ($k, $v) => "$k $v", array_keys($byCond), $byCond)) ?></small></div>
  <div><span>Contado</span><b id="inv-count">0</b><small id="inv-filled">0 de <?= count($items) ?> itens digitados</small></div>
  <div><span>Diferença</span><b id="inv-diff">—</b><small id="inv-diffn">itens que não batem: 0</small></div>
</div>
<?php if ($inactive > 0): ?><p class="small" style="margin:0 0 10px">⚠ Há <b><?= $inactive ?></b> <?= e($unit) ?> em produtos <b>desativados</b>, que não entram nesta lista nem no total do estoque.</p><?php endif; ?>

<div class="card inv-tips">
  <h2>Pistas da diferença</h2>
  <p class="sub">Onde normalmente aparece estoque a mais no sistema. Confira estes itens primeiro na hora de recontar.</p>

  <h3>0. Cadastros suspeitos <span class="tag <?= $sus ? 'warn' : 'green' ?>"><?= count($sus) ?></span> <span class="small muted">(no grupo escolhido acima, só os que têm estoque)</span></h3>
  <?php if (!$sus): ?><p class="small muted">Nenhum cadastro com sinais de erro.</p><?php endif; ?>
  <?php foreach (array_slice($sus, 0, 40) as $i): ?><div class="inv-sus"><a href="<?= e(url('estoque', ['edit' => $i['id']])) ?>#form"><b><?= e($i['name']) ?></b></a> <?= $i['brand'] ? '<span class="tag">' . e($i['brand']) . '</span>' : '' ?> <span class="small muted"><?= e($i['condition_type']) ?> · <?= e($i['owner']) ?> · cadastrado em <?= e(date('d/m/Y', strtotime($i['created_at']))) ?> · #<?= (int) $i['id'] ?></span> <b class="inv-q"><?= (int) $i['stock'] ?> no sistema</b><div class="small"><?php foreach ($i['why'] as $w): ?><span class="tag <?= $w === 'parece cadastro de teste' ? 'red' : 'warn' ?>"><?= e($w) ?></span> <?php endforeach; ?></div></div><?php endforeach; ?>

  <h3>1. Possíveis cadastros duplicados <span class="tag <?= $dups ? 'red' : 'green' ?>"><?= count($dups) ?></span></h3>
  <?php if (!$dups): ?><p class="small muted">Nenhum cadastro repetido encontrado (mesma medida, mesma marca, mesma condição e mesmo dono).</p><?php endif; ?>
  <?php foreach ($dups as $g): ?>
    <div class="inv-dup"><?php foreach ($g as $i): ?><div><a href="<?= e(url('estoque', ['edit' => $i['id']])) ?>#form"><b><?= e($i['name']) ?></b></a> <?= $i['brand'] ? '<span class="tag">' . e($i['brand']) . '</span>' : '<span class="tag warn">sem marca</span>' ?> <span class="small muted"><?= e($i['condition_type']) ?> · <?= e($i['owner']) ?> · cadastrado em <?= e(date('d/m/Y', strtotime($i['created_at']))) ?> · código #<?= (int) $i['id'] ?></span> <b class="inv-q"><?= (int) $i['stock'] ?> no sistema</b></div><?php endforeach; ?>
      <p class="small" style="margin:4px 0 0">Se for o mesmo pneu, some as quantidades em um só (ajuste) e desative o outro.</p></div>
  <?php endforeach; ?>

  <?php if ($cat === 'pneu'): ?>
  <h3>2. Pneus cadastrados sem medida <span class="tag <?= $noMeasure ? 'warn' : 'green' ?>"><?= count($noMeasure) ?></span></h3>
  <?php if (!$noMeasure): ?><p class="small muted">Todos os pneus têm largura, perfil e aro preenchidos.</p><?php else: ?><p class="small">Estes não aparecem na busca por medida do PDV, então podem ter sido vendidos usando outro cadastro, e o estoque deles nunca baixa:</p>
  <?php foreach ($noMeasure as $i): ?><div class="small"><a href="<?= e(url('estoque', ['edit' => $i['id']])) ?>#form"><b><?= e($i['name']) ?></b></a> <?= e($i['brand'] ?? '') ?> · <?= e($i['condition_type']) ?> · <?= e($i['owner']) ?> · <b><?= (int) $i['stock'] ?> no sistema</b></div><?php endforeach; endif; ?>
  <?php endif; ?>

  <h3><?= $cat === 'pneu' ? '3' : '2' ?>. O que fez o estoque subir nos últimos 60 dias</h3>
  <?php if (!$insBy): ?><p class="small muted">Nenhuma entrada no período.</p><?php endif; ?>
  <?php foreach ($insBy as $k => $g): ?>
    <details class="inv-in-g"><summary><b><?= e($k) ?></b> <span class="tag">+<?= (int) $g['q'] ?></span> <span class="small muted"><?= count($g['rows']) ?> lançamento(s)</span></summary>
      <?php foreach ($g['rows'] as $m): ?><div class="small"><span class="muted"><?= e(date('d/m H:i', strtotime($m['created_at']))) ?></span> <b class="up">+<?= (int) $m['quantity'] ?></b> <?= e($m['name']) ?> <?= e((string) $m['brand']) ?> (<?= e($m['condition_type']) ?>, <?= e($m['owner']) ?>) · <?= e((string) $m['reason']) ?><?php if ($m['sale_id']): ?> · <a href="<?= e(url('vendas', ['id' => $m['sale_id']])) ?>">venda #<?= (int) $m['sale_id'] ?></a><?php endif; ?></div><?php endforeach; ?>
    </details>
  <?php endforeach; ?>
  <p class="small muted" style="margin-top:10px">Cadastros com estoque inicial e ajustes manuais são onde mais acontece de entrar quantidade a mais. Trocas e vendas apagadas devolvem pneus ao sistema: confira se esses pneus realmente estão na loja.</p>
</div>

<form method="post" class="card" id="inv-form">
  <?= App\Csrf::field() ?><input type="hidden" name="action" value="apply">
  <div class="actions" style="justify-content:space-between;align-items:center;margin-bottom:8px">
    <input type="search" id="inv-q" placeholder="Filtrar: nome, aro, marca..." aria-label="Filtrar itens" style="max-width:320px">
    <label class="chk small"><input type="checkbox" id="inv-only"> Mostrar só os que não batem</label>
  </div>
  <div class="inv-wrap"><table class="inv">
    <thead><tr><th>Item</th><th class="num">Sistema</th><th class="num">Contado</th><th class="num">Diferença</th></tr></thead>
    <tbody>
    <?php $sec = null; foreach ($items as $i): $mv = $moves[$i['id']] ?? []; $k = $i['owner'] . '|' . $i['condition_type']; if ($k !== $sec): $sec = $k; $sq = 0; foreach ($items as $j) { if ($j['owner'] . '|' . $j['condition_type'] === $k) { $sq += (int) $j['stock']; } } ?>
      <tr class="inv-sec" data-sec="<?= e($k) ?>"><td colspan="4"><?= e(ucfirst(mb_strtolower($cats[$cat]))) ?> <?= e($i['condition_type'] === 'novo' ? ($cat === 'roda' ? 'novas' : 'novos') : ($i['condition_type'] === 'usado' ? ($cat === 'roda' ? 'usadas' : 'usados') : 'atacado')) ?> · <b><?= e($i['owner']) ?></b> <span class="muted">· <?= $sq ?> no sistema</span></td></tr>
    <?php endif; ?>
      <tr class="inv-row" data-sec="<?= e($k) ?>" data-sys="<?= (int) $i['stock'] ?>" data-t="<?= e(upper($i['name'] . ' ' . $i['brand'] . ' R' . $i['rim'] . ' ' . $i['owner'])) ?>">
        <td><b><?= e($i['name']) ?></b> <span class="tag <?= $i['condition_type'] === 'usado' ? 'warn' : ($i['condition_type'] === 'atacado' ? 'orange' : 'green') ?>"><?= e($i['condition_type']) ?></span><?= $i['owner'] !== 'NETO' ? ' <span class="tag own-other">' . e($i['owner']) . '</span>' : '' ?><?= $i['brand'] && !str_contains(upper($i['name']), upper((string) $i['brand'])) ? ' <span class="tag">' . e($i['brand']) . '</span>' : '' ?>
          <?php if ($mv): ?><details class="inv-h"><summary class="small">histórico (últimos 120 dias)</summary>
            <?php foreach ($mv as $m): ?><div class="small"><span class="muted"><?= e(date('d/m H:i', strtotime($m['created_at']))) ?></span> <b class="<?= $m['quantity'] > 0 && $m['type'] !== 'out' ? 'up' : 'down' ?>"><?= $m['type'] === 'out' ? '-' . abs((int) $m['quantity']) : ($m['quantity'] > 0 ? '+' : '') . (int) $m['quantity'] ?></b> <?= e((string) $m['reason']) ?><?php if ($m['sale_id']): ?> · <a href="<?= e(url('vendas', ['id' => $m['sale_id']])) ?>">venda #<?= (int) $m['sale_id'] ?></a><?php endif; ?></div><?php endforeach; ?>
          </details><?php else: ?><div class="small muted">sem movimentação nos últimos 120 dias</div><?php endif; ?></td>
        <td class="num"><?= (int) $i['stock'] ?></td>
        <td class="num"><input class="inv-in" name="count[<?= (int) $i['id'] ?>]" inputmode="numeric" pattern="\d*" aria-label="Contado de <?= e($i['name']) ?>"></td>
        <td class="num inv-d">—</td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$items): ?><tr><td colspan="4" class="muted">Nenhum item cadastrado.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <p class="small muted" style="margin:12px 0 6px">Só os itens digitados são acertados; os em branco ficam como estão. Cada acerto entra no histórico como “Inventário”, com o que foi contado e o que o sistema tinha.</p>
  <button class="btn block" type="submit" id="inv-apply" disabled>Acertar o estoque com a contagem</button>
</form>

<style>
.inv-sum{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:12px}
.inv-sum div{display:grid;gap:2px}.inv-sum span{font-size:13px;color:var(--muted);font-weight:600}.inv-sum b{font-size:28px}.inv-sum small{color:var(--muted)}
.inv-wrap{overflow-x:auto}.inv{width:100%;border-collapse:collapse}.inv th,.inv td{padding:8px 6px;border-bottom:1px solid #eee;text-align:left;vertical-align:top}
.inv .num{text-align:right;white-space:nowrap}.inv-in{width:80px;text-align:right}
.inv-h summary{cursor:pointer;margin-top:4px}.inv-h div{margin:3px 0 0 10px}.inv .up{color:#15803d}.inv .down{color:#b91c1c}
.inv-sus{border-bottom:1px dashed #eee;padding:6px 0}.inv-sus .tag{font-size:11px}
.inv-tips h3{font-size:15px;margin:16px 0 6px}.inv-dup{border:1px solid #fde68a;background:#fffbeb;border-radius:10px;padding:8px 10px;margin:6px 0}.inv-dup>div{margin:2px 0}.inv-q{float:right}.inv-in-g{margin:6px 0}.inv-in-g summary{cursor:pointer}.inv-in-g div{margin:3px 0 0 12px}
.inv-sec td{background:#f4f4f2;font-weight:700;font-size:13px;padding:10px 6px}.inv-grp .small{opacity:.7;margin-left:4px}.o-neto{background:#ffd21a;color:#111;border-radius:5px;padding:0 5px;font-size:11px}.o-other{background:#1f4fa5;color:#fff;border-radius:5px;padding:0 5px;font-size:11px}
.inv-row.bad{background:#fff7ed}.inv-d.neg{color:#b91c1c;font-weight:800}.inv-d.pos{color:#1d4ed8;font-weight:800}.inv-d.ok{color:#15803d;font-weight:700}
@media(max-width:700px){.inv-sum{grid-template-columns:1fr}}
</style>
<script>
(function () {
  const rows = [...document.querySelectorAll('.inv-row')], only = document.getElementById('inv-only'), q = document.getElementById('inv-q');
  function calc() {
    let cnt = 0, filled = 0, bad = 0, sysF = 0;
    rows.forEach((r) => {
      const v = r.querySelector('.inv-in').value.trim(), d = r.querySelector('.inv-d'), sys = +r.dataset.sys;
      d.className = 'num inv-d'; r.classList.remove('bad');
      if (v === '' || !/^\d+$/.test(v)) { d.textContent = '—'; return; }
      const n = +v, diff = n - sys; filled++; cnt += n; sysF += sys;
      if (diff === 0) { d.textContent = 'ok'; d.classList.add('ok'); } else { bad++; r.classList.add('bad'); d.textContent = (diff > 0 ? '+' : '') + diff; d.classList.add(diff < 0 ? 'neg' : 'pos'); }
    });
    document.getElementById('inv-count').textContent = cnt;
    document.getElementById('inv-filled').textContent = filled + ' de ' + rows.length + ' itens digitados';
    const dd = cnt - sysF;
    document.getElementById('inv-diff').textContent = filled ? (dd > 0 ? '+' : '') + dd : '—';
    document.getElementById('inv-diffn').textContent = 'itens que não batem: ' + bad + (filled ? ' (comparando só os digitados)' : '');
    document.getElementById('inv-apply').disabled = !bad;
    filter();
  }
  function filter() {
    const t = q.value.toUpperCase().trim().split(/\s+/).filter(Boolean);
    rows.forEach((r) => { r.hidden = (only.checked && !r.classList.contains('bad')) || !t.every((w) => r.dataset.t.includes(w)); });
    document.querySelectorAll('.inv-sec').forEach((s) => { s.hidden = !rows.some((r) => r.dataset.sec === s.dataset.sec && !r.hidden); });
  }
  rows.forEach((r) => r.querySelector('.inv-in').addEventListener('input', calc));
  only.addEventListener('change', filter); q.addEventListener('input', filter);
  document.getElementById('inv-form').addEventListener('submit', (e) => { if (!confirm('Acertar o estoque dos itens que não batem com a contagem?')) e.preventDefault(); });
  calc();
})();
</script>
