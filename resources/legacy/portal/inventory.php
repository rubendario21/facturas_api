<?php use App\Legacy\Portal\View; ?>
<header class="page-head page-head--split">
  <div>
    <h1>Inventario</h1>
    <p class="muted">El stock sube con cada compra y baja con cada venta. Precio de venta = costo de la última compra × factor
      (el del artículo o el global: <?= $e(View::factor($globalFactor)) ?>).</p>
  </div>
  <?php if ($can('articulos')): ?>
    <div class="page-head__side page-head__side--wrap">
      <a class="btn" href="<?= View::url('/inventario/plantilla') ?>" download><?= View::icon('descargar') ?>Descargar plantilla</a>
      <a class="btn" href="<?= View::url('/inventario/importar') ?>"><?= View::icon('subir') ?>Importar artículos</a>
      <a class="btn btn--primary" href="<?= View::url('/inventario/nuevo') ?>"><?= View::icon('mas') ?>Nuevo artículo</a>
    </div>
  <?php endif; ?>
</header>

<div class="toolbar">
  <form class="search" method="get" action="<?= View::url('/inventario') ?>" role="search" data-live-search>
    <?= View::icon('buscar') ?>
    <input type="search" name="q" value="<?= $e($q) ?>" placeholder="Buscar por nombre o código"
           aria-label="Buscar artículos por nombre o código" autocomplete="off">
  </form>
</div>

<div data-live="results">
<?php if (!$products): ?>
  <section class="empty">
    <h2><?= $q !== '' ? $e("Ningún artículo coincide con «{$q}»") : 'Todavía no hay artículos' ?></h2>
    <p class="muted"><?= $q !== '' ? 'Busca por una parte del nombre o del código.'
        : 'Crea los artículos que vendes; su stock y su costo llegan con la primera compra.' ?></p>
  </section>
<?php else: ?>
  <section class="panel">
    <table class="table table--cards">
      <thead><tr><th>Artículo</th><th class="right">Stock</th><th class="right">Costo</th><th class="right">Factor</th><th class="right">Precio de venta</th></tr></thead>
      <tbody>
      <?php foreach ($products as $p): $link = $can('articulos') ? View::url('/inventario/' . $p['id']) : null; ?>
        <tr class="<?= $link ? 'row-link' : '' ?><?= $p['active'] ? '' : ' is-muted' ?>" <?= $link ? 'data-href="' . $link . '"' : '' ?>>
          <td>
            <?php if ($link): ?><a href="<?= $link ?>"><?= $e($p['name']) ?></a><?php else: ?><?= $e($p['name']) ?><?php endif; ?>
            <span class="sub num"><?= $e($p['code']) ?> · <?= $e($p['unit']) ?><?= $p['active'] ? '' : ' · Inactivo' ?></span>
          </td>
          <td class="right num" data-label="Stock">
            <?php if ($p['stock'] <= 0): ?><span class="badge badge--overdue"><?= $p['stock'] < 0 ? $e(View::qty($p['stock'])) : 'Sin stock' ?></span>
            <?php else: ?><?= $e(View::qty($p['stock'])) ?><?php endif; ?>
          </td>
          <td class="right num" data-label="Costo"><?= $p['last_cost'] > 0 ? $e(View::money($p['last_cost'], $currency)) : '<span class="muted">—</span>' ?></td>
          <td class="right num" data-label="Factor"><?= $e(View::factor($p['effective_factor'])) ?><?php if ($p['factor'] === null): ?><span class="sub">Global</span><?php endif; ?></td>
          <td class="right num" data-label="Precio de venta"><strong><?= $p['last_cost'] > 0 ? $e(View::money($p['price'], $currency)) : '—' ?></strong></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <footer class="pager"><span class="muted"><?= count($products) ?> artículo<?= count($products) === 1 ? '' : 's' ?></span></footer>
<?php endif; ?>
</div>
