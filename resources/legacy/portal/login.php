<?php use App\Legacy\Portal\View; ?>
<main class="login">
  <aside class="login__cover">
    <img class="login__logo" src="<?= View::asset('brand/logo_on_dark.png') ?>" alt="Vendora">
    <p class="login__claim">Factura, controla tu inventario y revisa lo que te deben desde el navegador.</p>
  </aside>
  <div class="login__panel">
    <h1>Inicia sesión</h1>
    <p class="muted">Usa el mismo usuario y contraseña de la app.</p>

    <?php if ($error): ?>
      <?= View::alert($error) ?>
    <?php endif; ?>

    <form method="post" action="<?= View::url('/login') ?>" class="form">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <label class="field">
        <span>Usuario</span>
        <input name="username" value="<?= $e($username) ?>" autocomplete="username" required autofocus>
      </label>
      <label class="field">
        <span>Contraseña</span>
        <input name="password" type="password" autocomplete="current-password" required>
      </label>
      <button class="btn btn--primary btn--block" type="submit">Entrar</button>
    </form>
    <p class="login__alt">¿No tienes cuenta? <a href="<?= View::url('/crear-cuenta') ?>">Crear cuenta</a></p>
  </div>
</main>
