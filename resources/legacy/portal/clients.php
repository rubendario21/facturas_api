<?php use App\Legacy\Portal\View; ?>
<header class="page-head">
  <h1>Estados de cuenta</h1>
  <p class="muted">Busca al cliente por nombre o identificación y abre su estado de cuenta: las facturas que tiene
    pendientes, lo vencido y lo que debe en total, listo para imprimir o guardar como PDF y enviárselo.</p>
</header>

<div class="toolbar">
  <form class="search" method="get" action="<?= View::url('/clientes') ?>" role="search" data-live-search>
    <?= View::icon('buscar') ?>
    <input type="search" name="q" value="<?= $e($q) ?>" placeholder="Buscar por nombre o identificación"
           aria-label="Buscar clientes por nombre o identificación" autocomplete="off">
  </form>
</div>

<div data-live="results">
<?php if (!$clients): ?>
  <section class="empty">
    <h2><?= $q !== '' ? $e("Ningún cliente coincide con «{$q}»") : 'Todavía no hay clientes' ?></h2>
    <p class="muted"><?= $q !== '' ? 'Busca por una parte del nombre o por la identificación.'
        : 'Los clientes aparecen aquí con su primera factura.' ?></p>
  </section>
<?php else: ?>
  <section class="panel">
    <table class="table table--cards">
      <thead><tr><th>Cliente</th><th class="right">Facturas pendientes</th><th class="right">Vencido</th><th class="right">Debe</th></tr></thead>
      <tbody>
      <?php foreach ($clients as $c): $link = View::url('/clientes/estado?c=' . rawurlencode($c['key'])); ?>
        <tr class="row-link<?= $c['balance'] > 0 ? '' : ' is-muted' ?>" data-href="<?= $link ?>" data-target="_blank">
          <td>
            <a href="<?= $link ?>" target="_blank" rel="noopener"><?= $e($c['name']) ?></a>
            <?php if ($c['tax_id'] !== ''): ?><span class="sub num"><?= $e($c['tax_id']) ?></span><?php endif; ?>
          </td>
          <td class="right num" data-label="Facturas pendientes"><?= $c['open_count'] ?: '—' ?></td>
          <td class="right num" data-label="Vencido">
            <?php if ($c['overdue'] > 0): ?><span class="badge badge--overdue"><?= $e(View::money($c['overdue'] / 100, $currency)) ?></span>
            <?php else: ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td class="right num" data-label="Debe">
            <?php if ($c['balance'] > 0): ?><strong><?= $e(View::money($c['balance'] / 100, $currency)) ?></strong>
            <?php else: ?><span class="muted">Al día</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <footer class="pager"><span class="muted"><?= count($clients) ?> cliente<?= count($clients) === 1 ? '' : 's' ?></span></footer>
<?php endif; ?>
</div>
