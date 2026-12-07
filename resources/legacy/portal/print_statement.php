<?php
use App\Legacy\Portal\View;

$s = $statement;
$c = $s['client'];
$is = $issuerRow ?? [];
$money = fn(int $cents) => View::money($cents / 100, $currency);
$logoMime = !empty($is['logo']) && str_starts_with($is['logo'], "\xFF\xD8") ? 'image/jpeg' : 'image/png';
$count = count($s['invoices']);
?>
<article class="sheet">
  <header class="sheet__head">
    <div class="issuer">
      <?php if (!empty($is['logo'])): ?>
        <img class="issuer__logo" src="data:<?= $logoMime ?>;base64,<?= base64_encode($is['logo']) ?>" alt="">
      <?php endif; ?>
      <strong class="issuer__name"><?= $e($is['name'] ?? '') ?></strong>
      <?php foreach (['tax_id', 'address', 'city', 'phone', 'email'] as $f): if (!empty($is[$f])): ?>
        <span><?= $e($is[$f]) ?></span>
      <?php endif; endforeach; ?>
    </div>
    <div class="doc">
      <h1>ESTADO DE CUENTA</h1>
      <span class="num">Fecha de corte: <?= $e(View::date($s['date'])) ?></span>
    </div>
  </header>

  <section class="client">
    <span class="label">Cliente</span>
    <strong><?= $e($c['name']) ?></strong>
    <?php foreach (['tax_id', 'address', 'email'] as $f): if ($c[$f] !== ''): ?>
      <span><?= $e($c[$f]) ?></span>
    <?php endif; endforeach; ?>
  </section>

  <?php if ($count === 0): ?>
    <section class="received">
      <span>Sin saldo pendiente</span>
      <strong class="num"><?= $e($money(0)) ?></strong>
    </section>
    <p>A la fecha de corte no tiene facturas pendientes de pago. ¡Gracias!</p>
  <?php else: ?>
    <section class="received">
      <span>Total adeudado</span>
      <strong class="num"><?= $e($money($s['balance'])) ?></strong>
    </section>

    <table class="lines">
      <thead><tr>
        <th>Factura</th><th>Fecha</th><th>Vence</th><th class="r">Días de atraso</th>
        <th class="r">Total</th><th class="r">Abonado</th><th class="r">Saldo</th>
      </tr></thead>
      <tbody>
      <?php foreach ($s['invoices'] as $i): ?>
        <tr>
          <td class="num"><?= $e($i['number']) ?></td>
          <td class="num"><?= $e(View::date($i['issue_date'])) ?></td>
          <td class="num"><?= $i['due_date'] ? $e(View::date($i['due_date'])) : '—' ?></td>
          <td class="r num<?= $i['days_late'] > 0 ? ' late' : '' ?>"><?= $i['days_late'] > 0 ? $i['days_late'] : 'Al día' ?></td>
          <td class="r num"><?= $e($money($i['total'])) ?></td>
          <td class="r num"><?= $i['paid'] > 0 ? $e($money($i['paid'])) : '—' ?></td>
          <td class="r num"><strong><?= $e($money($i['balance'])) ?></strong></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <dl class="sum">
      <div><dt>Facturas pendientes</dt><dd class="num"><?= $count ?></dd></div>
      <div><dt>Vencido</dt><dd class="num<?= $s['overdue'] > 0 ? ' late' : '' ?>"><?= $e($money($s['overdue'])) ?></dd></div>
      <div><dt>Por vencer</dt><dd class="num"><?= $e($money($s['current'])) ?></dd></div>
      <div class="sum__total"><dt>TOTAL ADEUDADO</dt><dd class="num"><?= $e($money($s['balance'])) ?></dd></div>
    </dl>

    <?php if (!empty($is['bank_account'])): ?>
      <section class="note"><strong>Forma de pago</strong><span>Transferencia bancaria a: <?= $e($is['bank_account']) ?></span></section>
    <?php endif; ?>
    <section class="note"><span class="muted-print">Si ya realizó algún pago, por favor ignore el valor correspondiente y envíenos el soporte.</span></section>
  <?php endif; ?>

  <footer class="vendora-foot">
    <span>Documento generado con</span>
    <img src="<?= View::asset('brand/logo.png') ?>" alt="Vendora">
  </footer>
</article>
