<?php
use App\Domain\SubscriptionService;
use App\Legacy\Portal\View;

$sub = $subscription;
$money = fn($v) => SubscriptionService::fmt((float) $v);
$pending = null;
foreach ($payments as $p) {
    if ($p['status'] === 'pending') { $pending = $p; break; }
}
$last = $payments[0] ?? null;
$statusTitle = match ($sub['status']) {
    'nueva' => 'Activa tu cuenta',
    'vencida' => 'Tu suscripción venció',
    'en_gracia' => 'Tu suscripción venció: estás en días de gracia',
    'por_vencer' => 'Tu suscripción está por vencer',
    'exenta' => 'Negocio exento',
    default => 'Tu suscripción está activa',
};
$statusText = match ($sub['status']) {
    'nueva' => 'Paga la suscripción para empezar a usar Vendora. Al aprobarse el pago se activan todos los módulos.',
    'vencida' => 'Los módulos están bloqueados hasta que renueves. Tus datos están guardados.',
    'en_gracia' => 'Renueva ahora para no perder el acceso a los módulos.',
    'por_vencer' => 'Renueva a tiempo; los días se suman a tu vencimiento actual.',
    'exenta' => 'Este negocio no paga suscripción y nunca se bloquea.',
    default => 'Puedes renovar cuando quieras; los días se suman a tu vencimiento actual.',
};
if ($pending && !empty($blocked)) {
    $statusTitle = 'Estamos revisando tu pago';
    $statusText = 'En cuanto se apruebe se activan todos los módulos.';
}
$planLabel = ['monthly' => 'Mensual', 'annual' => 'Anual'];
?>
<?= app(\Illuminate\Foundation\Vite::class)('resources/js/portal/subscription.ts') ?>
<header class="page-head">
  <h1>Mi suscripción</h1>
  <p class="muted"><?= $e($business['name'] ?? '') ?></p>
</header>

<section class="sub-hero sub-hero--<?= $e($sub['status']) ?>">
  <div>
    <h2><?= $e($statusTitle) ?></h2>
    <p><?= $e($statusText) ?></p>
  </div>
  <dl class="sub-hero__facts">
    <div><dt>Estado</dt><dd><?= $e($sub['status_label']) ?></dd></div>
    <?php if ($sub['ends_on']): ?><div><dt>Vigente hasta</dt><dd><?= $e(View::date($sub['ends_on'])) ?></dd></div><?php endif; ?>
    <?php if ($sub['plan']): ?><div><dt>Plan</dt><dd><?= $e($planLabel[$sub['plan']] ?? $sub['plan']) ?></dd></div><?php endif; ?>
  </dl>
</section>

<?php if (!$sub['exempt']): ?>
  <?php if ($pending): ?>
    <section class="panel panel--pad sub-pending">
      <h2>Pago en revisión</h2>
      <p>
        Enviado el <?= $e(View::date(substr((string) $pending['submitted_at'], 0, 10))) ?>
        <?= $pending['submitted_by'] ? 'por ' . $e($pending['submitted_by']) : '' ?>:
        <strong><?= $e($pending['plan_label']) ?> · <?= $e($money($pending['amount_due'])) ?></strong>
      </p>
      <?php if ($pending['read_status'] === 'match'): ?>
        <p class="sub-ok">✓ El valor del comprobante coincide con el valor a pagar. Se activará en cuanto el administrador del aplicativo lo apruebe.</p>
      <?php else: ?>
        <p class="sub-warn">No pudimos verificar automáticamente el valor del comprobante, pero quedó adjunto.
          <strong>Valida con el administrador del aplicativo</strong> para que apruebe el pago.</p>
      <?php endif; ?>
      <?php if (!empty($blocked) && $can('emisor')): ?>
        <p><a class="btn<?= $sub['onboarding_pending'] ? ' btn--primary' : '' ?>" href="<?= View::url('/emisor') ?>"><?=
          $sub['onboarding_pending'] ? 'Configurar mi negocio' : 'Editar datos del negocio' ?></a></p>
      <?php endif; ?>
    </section>
  <?php else: ?>
    <?php if ($last && $last['status'] === 'rejected'): ?>
      <?= View::alert('Tu último pago fue rechazado' . ($last['process_note'] ? ': ' . $last['process_note'] : '.') . ' Puedes enviarlo de nuevo.') ?>
    <?php endif; ?>

    <form method="post" action="<?= View::url('/suscripcion/pagar') ?>" enctype="multipart/form-data" class="sub-pay">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

      <section class="panel panel--pad stack">
        <h2><span class="sub-step">1</span> Elige tu plan</h2>
        <div class="sub-plans">
          <?php foreach (['monthly', 'annual'] as $p): $q = $quotes[$p]; ?>
            <label class="sub-plan">
              <input type="radio" name="plan" value="<?= $p ?>" <?= $plan === $p ? 'checked' : '' ?> required>
              <span class="sub-plan__name"><?= $e($q['plan_label']) ?></span>
              <span class="sub-plan__price"><?= $e($money($q['amount_due'])) ?></span>
              <?php if ($q['discount_amount'] > 0): ?>
                <span class="sub-plan__was"><?= $e($money($q['base_amount'])) ?></span>
              <?php endif; ?>
              <?php if ($q['offer']): ?>
                <span class="sub-plan__offer"><?= $e($q['offer']['name']) ?></span>
                <?php if ($q['offer']['description'] !== ''): ?><span class="sub-plan__about"><?= nl2br($e($q['offer']['description'])) ?></span><?php endif; ?>
                <span class="sub-plan__about"><?= $e($q['offer']['summary']) ?></span>
              <?php endif; ?>
              <?php if (!empty($q['special'])): ?>
                <span class="sub-plan__special">+ Descuento especial <?= $e($q['special']['label']) ?> (−<?= $e($money($q['special_amount'])) ?>)</span>
              <?php endif; ?>
            </label>
          <?php endforeach; ?>
        </div>
      </section>

      <section class="panel panel--pad stack">
        <h2><span class="sub-step">2</span> Escanea el QR y paga</h2>
        <p class="muted">Abre la app de tu banco, escanea el código y paga el valor del plan que elegiste.</p>
        <?php if ($payment['has_qr']): ?>
          <div class="qr-pay" data-qr-src="<?= View::url('/suscripcion/qr') ?>">
            <p class="muted" data-qr-status>Cargando el QR…</p>
            <div class="qr-pay__actions">
              <a class="btn" href="<?= View::url('/suscripcion/qr') ?>" download="qr-pago-vendora" data-qr-download hidden>Descargar QR</a>
              <a class="btn" href="<?= View::url('/suscripcion/qr') ?>" target="_blank" rel="noopener">Abrir aparte</a>
            </div>
            <small class="muted">¿Pagas desde este mismo celular? Descarga el QR y cárgalo desde la galería en la app de tu banco.</small>
          </div>
        <?php endif; ?>
        <?php if ($payment['key']): ?>
          <div class="sub-key">
            <span>
              <small class="muted">O paga por llave</small>
              <strong><?= $e($payment['key']) ?></strong>
              <?php if ($payment['holder']): ?><small class="muted">A nombre de <?= $e($payment['holder']) ?></small><?php endif; ?>
            </span>
            <button type="button" class="btn" data-copy="<?= $e($payment['key']) ?>">Copiar</button>
          </div>
        <?php endif; ?>
      </section>

      <section class="panel panel--pad stack">
        <h2><span class="sub-step">3</span> Adjunta el comprobante</h2>
        <p class="muted">Es obligatorio. Revisamos que el valor del comprobante coincida con el valor a pagar.</p>
        <label class="sub-drop">
          <input type="file" name="proof" accept="image/jpeg,image/png,image/webp,image/gif,application/pdf" required data-proof="#proof-preview">
          <span>Toca para elegir la captura o el PDF del pago</span>
          <small class="muted">JPG, PNG, WEBP o PDF · máximo 8 MB</small>
        </label>
        <div id="proof-preview" class="sub-preview"></div>
        <button class="btn btn--primary btn--block" type="submit">Enviar pago</button>
      </section>
    </form>
  <?php endif; ?>

  <?php if ($payments): ?>
    <section class="panel">
      <header class="panel__head"><h2>Pagos enviados</h2></header>
      <table class="table">
        <thead><tr><th>Fecha</th><th>Plan</th><th class="num">Valor</th><th>Estado</th></tr></thead>
        <tbody>
          <?php foreach (array_slice($payments, 0, 10) as $p): ?>
            <tr>
              <td><?= $e(View::date(substr((string) $p['submitted_at'], 0, 10))) ?></td>
              <td><?= $e($p['plan_label']) ?></td>
              <td class="num"><?= $e($money($p['amount_due'])) ?></td>
              <td><?= $e(['pending' => 'En revisión', 'approved' => 'Aprobado', 'rejected' => 'Rechazado'][$p['status']] ?? $p['status']) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </section>
  <?php endif; ?>
<?php endif; ?>
