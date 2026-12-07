<?php
use App\Legacy\Portal\View;

$p = $purchase;
?>
<a class="back" href="<?= View::url('/compras') ?>"><?= View::icon('volver') ?>Compras</a>
<header class="page-head page-head--split">
  <div>
    <h1>Compra <?= $e($p['number']) ?> <?php if ($p['voided']): ?><span class="badge badge--voided">Anulada</span><?php endif; ?></h1>
    <p class="muted"><?= $p['supplier'] !== '' ? $e($p['supplier']) . ' · ' : '' ?><?= $e(View::date($p['date'])) ?></p>
  </div>
</header>

<?php if ($p['voided']): ?>
  <div class="void-notice" role="note">
    <strong>Compra anulada</strong>
    <p><?= $e($p['void_reason']) ?><?= $voider ? ' · ' . $e($voider) : '' ?>. Su cantidad salió del stock.</p>
  </div>
<?php endif; ?>

<div class="columns columns--detail">
  <section class="panel">
    <header class="panel__head"><h2>Artículos</h2></header>
    <table class="table table--cards">
      <thead><tr><th>Artículo</th><th class="right">Cant.</th><th class="right">Costo unitario</th><th class="right">Importe</th></tr></thead>
      <tbody>
      <?php foreach ($p['items'] as $it): $info = $names[$it['product_id']] ?? null; ?>
        <tr>
          <td><?= $e($info['name'] ?? 'Artículo eliminado') ?><span class="sub num"><?= $e($info['code'] ?? '') ?></span></td>
          <td class="right num" data-label="Cantidad"><?= $e(View::qty($it['quantity'])) ?> <?= $e($info['unit'] ?? '') ?></td>
          <td class="right num" data-label="Costo"><?= $e(View::money($it['unit_cost'], $currency)) ?></td>
          <td class="right num" data-label="Importe"><?= $e(View::money($it['quantity'] * $it['unit_cost'], $currency)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <dl class="totals">
      <div class="totals__grand"><dt>Total</dt><dd class="num"><?= $e(View::money($p['total'], $currency)) ?></dd></div>
    </dl>
  </section>

  <aside class="stack">
    <section class="panel panel--pad">
      <h2>Datos</h2>
      <dl class="kv">
        <div><dt>Fecha</dt><dd class="num"><?= $e(View::date($p['date'])) ?></dd></div>
        <div><dt>Proveedor</dt><dd><?= $p['supplier'] !== '' ? $e($p['supplier']) : '—' ?></dd></div>
        <div><dt>Documento del proveedor</dt><dd class="num"><?= $p['document'] !== '' ? $e($p['document']) : '—' ?></dd></div>
        <?php if ($creator): ?><div><dt>Registrada por</dt><dd><?= $e($creator) ?></dd></div><?php endif; ?>
      </dl>
    </section>
    <?php if (trim($p['notes']) !== ''): ?>
      <section class="panel panel--pad"><h2>Observaciones</h2><p><?= nl2br($e($p['notes'])) ?></p></section>
    <?php endif; ?>
    <?php if ($canVoidPurchase && !$p['voided']): ?>
      <details class="panel panel--pad void-box void-box--panel">
        <summary class="btn btn--danger btn--block">Anular compra</summary>
        <form method="post" action="<?= View::url('/compras/' . $p['id'] . '/anular') ?>" class="void-form"
              data-confirm-title="¿Anular la compra <?= $e($p['number']) ?>?" data-confirm-ok="Sí, anular la compra"
              data-confirm="Su cantidad saldrá del stock (puede quedar en negativo si ya se vendió) y el costo volverá al de la compra anterior. No se puede deshacer.">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <p class="small muted">La compra queda en el historial con el motivo. Si hubo un error, anúlala y registra otra.</p>
          <label class="field"><span>Motivo de la anulación</span>
            <textarea name="reason" rows="3" required minlength="3" maxlength="255" placeholder="Ej.: mercancía devuelta al proveedor"></textarea></label>
          <button class="btn btn--danger btn--block" type="submit">Confirmar anulación</button>
        </form>
      </details>
    <?php endif; ?>
  </aside>
</div>
