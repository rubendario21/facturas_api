<?php
use App\Legacy\Portal\View;

$v = $values;
$plain = fn($n) => $n === '' || $n === null ? '' : rtrim(rtrim(number_format((float) str_replace(',', '.', (string) $n), 3, ',', ''), '0'), ',');
$byId = array_column($products, null, 'id');
?>
<a class="back" href="<?= View::url('/compras') ?>"><?= View::icon('volver') ?>Compras</a>
<header class="page-head">
  <h1>Nueva compra</h1>
  <p class="muted">Al guardar, el stock de cada artículo sube y su costo pasa a ser el de esta compra. El número (CP-0001) se asigna solo.</p>
</header>

<?php if ($error): ?><?= View::alert($error) ?><?php endif; ?>

<?php if (!$products): ?>
  <section class="empty">
    <h2>Primero crea los artículos</h2>
    <p class="muted">Una compra se hace sobre artículos del inventario.</p>
    <?php if ($can('articulos')): ?><a class="btn btn--primary" href="<?= View::url('/inventario/nuevo') ?>"><?= View::icon('mas') ?>Nuevo artículo</a><?php endif; ?>
  </section>
<?php else: ?>
<script type="application/json" id="product-data"><?= json_encode($products, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<form method="post" action="<?= View::url('/compras/nueva') ?>" class="form" data-lines-form="purchase" data-currency="<?= $e($currency) ?>">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <section class="panel panel--pad stack">
    <div class="grid-3">
      <label class="field"><span>Fecha</span><input type="date" name="date" value="<?= $e($v['date'] ?? '') ?>" required></label>
      <label class="field"><span>Proveedor</span><input name="supplier" value="<?= $e($v['supplier'] ?? '') ?>" maxlength="150"></label>
      <label class="field"><span>Factura o remisión del proveedor</span><input name="document" value="<?= $e($v['document'] ?? '') ?>" maxlength="60"></label>
    </div>
  </section>

  <section class="panel">
    <header class="panel__head"><h2>Artículos</h2></header>
    <table class="table items-table">
      <thead><tr><th>Artículo</th><th class="right">Cantidad</th><th class="right">Costo unitario</th><th class="right">Importe</th><th></th></tr></thead>
      <tbody data-items>
      <?php foreach ($v['items_list'] as $n => $it): $sel = $byId[$it['product_id'] ?? ''] ?? null; ?>
        <tr data-item>
          <td>
            <div class="combo" data-combo>
              <div class="combo__field">
              <input name="items[<?= $n ?>][description]" value="<?= $e($sel['name'] ?? ($it['description'] ?? '')) ?>" aria-label="Artículo"
                     placeholder="Busca por nombre o código" autocomplete="off" data-combo-input role="combobox" aria-expanded="false" aria-autocomplete="list">
              <input type="hidden" name="items[<?= $n ?>][product_id]" value="<?= $e($it['product_id'] ?? '') ?>" data-product-id>
              <ul class="combo__list" role="listbox" hidden data-combo-list></ul>
              </div>
              <small class="combo__info" data-combo-info></small>
            </div>
          </td>
          <td class="right"><input class="num right" name="items[<?= $n ?>][quantity]" value="<?= $e($plain($it['quantity'] ?? 1)) ?>" inputmode="decimal" aria-label="Cantidad" data-qty></td>
          <td class="right"><input class="num right" name="items[<?= $n ?>][unit_cost]" value="<?= $e($plain($it['unit_cost'] ?? '')) ?>" inputmode="decimal" aria-label="Costo unitario" data-price></td>
          <td class="right num" data-line>—</td>
          <td class="right"><button type="button" class="link-btn link-btn--danger" data-remove aria-label="Quitar artículo">Quitar</button></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div class="items-footer">
      <button type="button" class="btn" data-add><?= View::icon('mas') ?>Añadir artículo</button>
      <dl class="totals totals--inline">
        <div class="totals__grand"><dt>Total</dt><dd class="num" data-total>—</dd></div>
      </dl>
    </div>
  </section>

  <section class="panel panel--pad">
    <label class="field"><span>Observaciones</span><textarea name="notes" rows="2" maxlength="5000"><?= $e($v['notes'] ?? '') ?></textarea></label>
  </section>

  <div class="form__actions form__actions--sticky">
    <a class="btn" href="<?= View::url('/compras') ?>">Cancelar</a>
    <button class="btn btn--primary" type="submit">Registrar compra</button>
  </div>
</form>
<?php endif; ?>
