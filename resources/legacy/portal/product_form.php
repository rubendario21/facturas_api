<?php
use App\Legacy\Portal\View;

$isNew = $product === null;
$v = $values;
$factorValue = ($v['factor'] ?? null) === null || $v['factor'] === '' ? '' : View::factor((float) str_replace(',', '.', (string) $v['factor']));
?>
<a class="back" href="<?= View::url('/inventario') ?>"><?= View::icon('volver') ?>Inventario</a>
<header class="page-head">
  <h1><?= $isNew ? 'Nuevo artículo' : $e($product['name']) ?></h1>
  <p class="muted"><?= $isNew
      ? 'El código se genera solo o lo escribes tú. El stock y el costo empiezan en cero y se actualizan con cada compra.'
      : 'Código ' . $e($product['code']) . '. El stock y el costo cambian solo con compras y ventas.' ?></p>
</header>

<?php if ($error): ?><?= View::alert($error) ?><?php endif; ?>

<div class="columns columns--form">
  <form method="post" action="<?= $isNew ? View::url('/inventario/nuevo') : View::url('/inventario/' . $product['id']) ?>" class="panel panel--pad form">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <?php if ($isNew): $auto = !empty($v['code_auto']); ?>
      <div class="field" data-code-field>
        <label for="code" class="field__label">Código</label>
        <input type="hidden" name="auto_code" value="<?= $e($v['auto_code'] ?? '') ?>" data-auto-code>
        <input id="code" name="code" value="<?= $e($auto ? ($v['auto_code'] ?? '') : ($v['code'] ?? '')) ?>" class="num input-code"
               maxlength="20" pattern="[A-Za-z0-9\-]{3,20}" autocomplete="off" spellcheck="false" <?= $auto ? 'readonly' : 'required' ?>
               title="De 3 a 20 letras sin tildes, cifras o guiones" data-code-input>
        <label class="check">
          <input type="checkbox" name="code_auto" value="1" <?= $auto ? 'checked' : '' ?> data-code-auto>
          <span><strong>Código automático</strong><small data-code-help><?= $auto
              ? 'Generado al azar. Si ya lo tuviera otro artículo, se asigna otro al guardar.'
              : 'De 3 a 20 letras sin tildes, cifras o guiones (por ejemplo TOR-14). No puede repetirse.' ?></small></span>
        </label>
      </div>
    <?php else: ?>
      <label class="field"><span>Código</span>
        <input name="code" value="<?= $e($v['code'] ?? '') ?>" class="num input-code" maxlength="20" required
               pattern="[A-Za-z0-9\-]{3,20}" autocomplete="off" spellcheck="false" title="De 3 a 20 letras sin tildes, cifras o guiones">
        <small>De 3 a 20 letras sin tildes, cifras o guiones. No puede repetirse; las facturas y compras anteriores siguen enlazadas al artículo.</small></label>
    <?php endif; ?>
    <label class="field"><span>Nombre del artículo</span>
      <input name="name" value="<?= $e($v['name'] ?? '') ?>" required maxlength="150" autofocus></label>
    <div class="grid-2">
      <label class="field"><span>Unidad de medida</span>
        <input name="unit" value="<?= $e($v['unit'] ?? 'UND') ?>" maxlength="20" placeholder="UND" list="units"></label>
      <label class="field"><span>Factor propio</span>
        <input name="factor" value="<?= $e($factorValue) ?>" inputmode="decimal" placeholder="<?= $e(View::factor($globalFactor)) ?> (global)"></label>
    </div>
    <datalist id="units"><option value="UND"><option value="KG"><option value="LB"><option value="M"><option value="L"><option value="CAJA"><option value="PAQ"></datalist>
    <small class="muted">Vacío usa el factor global (<?= $e(View::factor($globalFactor)) ?>), que se cambia en Datos del emisor.
      Ejemplo: con costo 1.000 y factor 1,30 el precio de venta es 1.300.</small>
    <?php if (!$isNew): ?>
      <label class="check">
        <input type="checkbox" name="active" value="1" <?= !empty($v['active']) ? 'checked' : '' ?>>
        <span><strong>Activo</strong><small>Un artículo inactivo no aparece al facturar ni al comprar. Su historial se conserva.</small></span>
      </label>
    <?php endif; ?>
    <div class="form__actions">
      <a class="btn" href="<?= View::url('/inventario') ?>">Cancelar</a>
      <button class="btn btn--primary" type="submit"><?= $isNew ? 'Crear artículo' : 'Guardar cambios' ?></button>
    </div>
  </form>

  <?php if (!$isNew): ?>
    <div class="stack">
      <section class="panel panel--pad">
        <h2>Situación actual</h2>
        <dl class="kv">
          <div><dt>Stock</dt><dd class="num"><?= $e(View::qty($product['stock'])) ?> <?= $e($product['unit']) ?></dd></div>
          <div><dt>Costo (última compra)</dt><dd class="num"><?= $e(View::money($product['last_cost'], $currency)) ?></dd></div>
          <div><dt>Factor</dt><dd class="num"><?= $e(View::factor($product['effective_factor'])) ?><?= $product['factor'] === null ? ' (global)' : '' ?></dd></div>
          <div><dt>Precio de venta</dt><dd class="num"><strong><?= $e(View::money($product['price'], $currency)) ?></strong></dd></div>
        </dl>
      </section>
      <section class="panel">
        <header class="panel__head"><h2>Últimas compras</h2></header>
        <?php if (!$history): ?>
          <p class="panel__empty muted">Todavía no tiene compras.</p>
        <?php else: ?>
          <table class="table table--cards">
            <thead><tr><th>Compra</th><th class="right">Cant.</th><th class="right">Costo</th></tr></thead>
            <tbody>
            <?php foreach ($history as $h): ?>
              <tr class="<?= $h['voided_at'] ? 'is-muted' : '' ?>">
                <td><?php if ($can('compras') || $can('anular_compras')): ?><a href="<?= View::url('/compras/' . $h['id']) ?>"><?= $e($h['number']) ?></a><?php else: ?><?= $e($h['number']) ?><?php endif; ?>
                  <span class="sub"><?= $e(View::date($h['date'])) ?><?= $h['supplier'] !== '' ? ' · ' . $e($h['supplier']) : '' ?><?= $h['voided_at'] ? ' · Anulada' : '' ?></span></td>
                <td class="right num" data-label="Cantidad"><?= $e(View::qty((float) $h['quantity'])) ?></td>
                <td class="right num" data-label="Costo"><?= $e(View::money((float) $h['unit_cost'], $currency)) ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </section>
    </div>
  <?php endif; ?>
</div>
