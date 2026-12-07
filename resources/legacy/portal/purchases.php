<?php use App\Legacy\Portal\View; ?>
<header class="page-head page-head--split">
  <div>
    <h1>Compras</h1>
    <p class="muted">Cada compra suma stock a sus artículos y fija su costo, que define el precio de venta.</p>
  </div>
  <?php if ($can('compras')): ?>
    <a class="btn btn--primary" href="<?= View::url('/compras/nueva') ?>"><?= View::icon('mas') ?>Nueva compra</a>
  <?php endif; ?>
</header>

<div class="toolbar">
  <form class="search" method="get" action="<?= View::url('/compras') ?>" role="search" data-live-search>
    <?= View::icon('buscar') ?>
    <input type="search" name="q" value="<?= $e($q) ?>" placeholder="Buscar por proveedor o número"
           aria-label="Buscar compras por proveedor o número" autocomplete="off">
  </form>
</div>

<div data-live="results">
<?php if (!$purchases): ?>
  <section class="empty">
    <h2><?= $q !== '' ? $e("Ninguna compra coincide con «{$q}»") : 'Todavía no hay compras' ?></h2>
    <p class="muted"><?= $q !== '' ? 'Busca por el proveedor, el número de compra (CP-0001) o el documento del proveedor.'
        : 'Registra la primera compra para tener stock y precios de venta.' ?></p>
  </section>
<?php else: ?>
  <section class="panel">
    <table class="table table--cards">
      <thead><tr><th>Número</th><th>Proveedor</th><th>Fecha</th><th class="right">Artículos</th><th class="right">Total</th></tr></thead>
      <tbody>
      <?php foreach ($purchases as $p): ?>
        <tr class="row-link<?= $p['voided'] ? ' is-muted' : '' ?>" data-href="<?= View::url('/compras/' . $p['id']) ?>">
          <td class="num"><a href="<?= View::url('/compras/' . $p['id']) ?>"><?= $e($p['number']) ?></a>
            <?php if ($p['voided']): ?><span class="badge badge--voided">Anulada</span><?php endif; ?></td>
          <td data-label="Proveedor"><?= $p['supplier'] !== '' ? $e($p['supplier']) : '<span class="muted">—</span>' ?>
            <?php if ($p['document'] !== ''): ?><span class="sub">Doc. <?= $e($p['document']) ?></span><?php endif; ?></td>
          <td class="num" data-label="Fecha"><?= $e(View::date($p['date'])) ?></td>
          <td class="right num" data-label="Artículos"><?= count($p['items']) ?></td>
          <td class="right num<?= $p['voided'] ? ' strike' : '' ?>" data-label="Total"><?= $e(View::money($p['total'], $currency)) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <footer class="pager"><span class="muted"><?= count($purchases) ?> compra<?= count($purchases) === 1 ? '' : 's' ?></span></footer>
<?php endif; ?>
</div>
