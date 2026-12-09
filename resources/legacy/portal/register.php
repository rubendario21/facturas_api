<?php
use App\Domain\SubscriptionService;
use App\Legacy\Portal\View;

$val = fn(string $k) => $e($values[$k] ?? '');
?>
<main class="login">
  <aside class="login__cover">
    <img class="login__logo" src="<?= View::asset('brand/logo_on_dark.png') ?>" alt="Vendora">
    <p class="login__claim">Crea tu cuenta, activa tu suscripción y empieza a facturar con tu logo.</p>
  </aside>
  <div class="login__panel">
    <h1>Crea tu cuenta</h1>
    <p class="muted">La misma cuenta te sirve en la app y en la web.</p>

    <?php foreach ($offers as $o): ?>
      <section class="offer-card">
        <span class="offer-card__tag">Oferta</span>
        <h2><?= $e($o['name']) ?></h2>
        <?php if ($o['description'] !== ''): ?><p><?= nl2br($e($o['description'])) ?></p><?php endif; ?>
        <p class="offer-card__summary"><?= $e($o['summary']) ?></p>
        <ul>
          <?php foreach ($o['plans'] as $p): ?>
            <li><?= $e($p['plan_label']) ?>: <s><?= $e(SubscriptionService::fmt($p['base_amount'])) ?></s>
              <strong><?= $e(SubscriptionService::fmt($p['amount_due'])) ?></strong></li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endforeach; ?>

    <?php if ($error): ?>
      <?= View::alert($error) ?>
    <?php endif; ?>

    <form method="post" action="<?= View::url('/crear-cuenta') ?>" class="form">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <label class="field">
        <span>Nombre del negocio</span>
        <input name="business_name" value="<?= $val('business_name') ?>" maxlength="150" autocomplete="organization" required autofocus>
      </label>
      <label class="field">
        <span>Tu nombre</span>
        <input name="name" value="<?= $val('name') ?>" maxlength="120" autocomplete="name" required>
      </label>
      <label class="field">
        <span>Usuario (letras, números, punto o guion)</span>
        <input name="username" value="<?= $val('username') ?>" minlength="3" maxlength="60" autocomplete="username" autocapitalize="none" required>
      </label>
      <label class="field">
        <span>Contraseña (mínimo 6 caracteres)</span>
        <input name="password" type="password" minlength="6" autocomplete="new-password" required>
      </label>
      <label class="field">
        <span>Repite la contraseña</span>
        <input name="password2" type="password" minlength="6" autocomplete="new-password" required>
      </label>
      <button class="btn btn--primary btn--block" type="submit">Crear cuenta</button>
    </form>
    <p class="login__alt">¿Ya tienes cuenta? <a href="<?= View::url('/login') ?>">Iniciar sesión</a></p>
  </div>
</main>
