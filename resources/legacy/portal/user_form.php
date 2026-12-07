<?php
use App\Legacy\Portal\View;

$isNew = $member === null;
$action = $isNew ? View::url('/equipo/nuevo') : View::url('/equipo/' . $member['id']);
?>
<a class="back" href="<?= View::url('/equipo') ?>"><?= View::icon('volver') ?>Equipo</a>
<header class="page-head">
  <h1><?= $isNew ? 'Nuevo usuario' : $e($member['name']) ?></h1>
  <p class="muted"><?= $isNew
      ? 'Comparte el usuario y la contraseña con la persona; podrá cambiar la contraseña después.'
      : 'Usuario ' . $e($member['username']) ?></p>
</header>

<?php if ($error): ?><?= View::alert($error) ?><?php endif; ?>

<form method="post" action="<?= $action ?>" class="panel panel--pad form form--narrow">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <?php if ($accountLocked): ?>
    <div class="notice notice--quiet">
      <p>Esta persona también trabaja en otros negocios. Aquí puedes cambiar su rol y su acceso en <?= $e($business['name']) ?>; su nombre y contraseña solo los cambia el superadministrador.</p>
    </div>
  <?php else: ?>
    <label class="field">
      <span>Nombre</span>
      <input name="name" value="<?= $e($values['name'] ?? '') ?>" required maxlength="120">
    </label>
  <?php endif; ?>
  <?php if ($isNew): ?>
    <label class="field">
      <span>Usuario para iniciar sesión</span>
      <input name="username" value="<?= $e($values['username'] ?? '') ?>" required pattern="[A-Za-z0-9._\-]{3,60}"
             autocomplete="off" autocapitalize="none">
      <small>Entre 3 y 60 caracteres: letras, números, punto o guion. Es único en toda la plataforma.</small>
    </label>
  <?php endif; ?>
  <label class="field">
    <span>Rol</span>
    <?php if ($roleLocked): ?>
      <input value="<?= $e($member['role_name']) ?>" disabled>
      <small><?= $isSelf ? 'No puedes cambiar tu propio rol: pídeselo a un administrador.' : 'Solo un administrador puede cambiar el rol de otro administrador.' ?></small>
    <?php else: ?>
      <select name="role_id" data-role-select required>
        <?php foreach ($roles as $r): ?>
          <?php if ($r['is_admin'] && !$manageAdmins) continue; ?>
          <option value="<?= (int) $r['id'] ?>" <?= (int) ($values['role_id'] ?? 0) === $r['id'] ? 'selected' : '' ?>
                  data-summary="<?= $e(View::roleSummary($r)) ?>"><?= $e($r['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <small data-role-summary></small>
      <?php if ($can('roles')): ?><small><a href="<?= View::url('/roles') ?>">Crear o editar roles</a></small><?php endif; ?>
    <?php endif; ?>
  </label>
  <?php if (!$accountLocked): ?>
    <label class="field">
      <span><?= $isNew ? 'Contraseña' : 'Restablecer contraseña' ?></span>
      <span class="input-row">
        <input name="password" type="text" minlength="6" <?= $isNew ? 'required' : '' ?> autocomplete="new-password"
               placeholder="<?= $isNew ? '' : 'Déjala vacía para no cambiarla' ?>" data-password>
        <button type="button" class="btn" data-generate>Generar</button>
      </span>
      <?php if (!$isNew): ?><small>Al cambiarla se cierran sus sesiones abiertas en la app y en la web.</small><?php endif; ?>
    </label>
  <?php endif; ?>
  <?php if (!$isNew): ?>
    <label class="check">
      <input type="checkbox" name="active" value="1" <?= !empty($values['active']) ? 'checked' : '' ?> <?= $isSelf ? 'disabled checked' : '' ?>>
      <span>
        <strong>Activo en este negocio</strong>
        <small><?= $isSelf ? 'No puedes desactivar tu propio usuario.' : 'Si lo desactivas, deja de poder entrar en este negocio y se cierra su sesión.' ?></small>
      </span>
    </label>
  <?php endif; ?>
  <div class="form__actions">
    <a class="btn" href="<?= View::url('/equipo') ?>">Cancelar</a>
    <button class="btn btn--primary" type="submit"><?= $isNew ? 'Crear usuario' : 'Guardar cambios' ?></button>
  </div>
</form>

<?php if (!$isNew && !$isSelf && (!$member['is_superadmin'] || $isSuper)): ?>
  <form method="post" action="<?= View::url('/equipo/' . $member['id'] . '/quitar') ?>" class="panel panel--pad form form--narrow mt"
        data-confirm-title="¿Quitar a <?= $e($member['name']) ?> de <?= $e($business['name']) ?>?" data-confirm-ok="Sí, quitar"
        data-confirm="Perderá el acceso y sus permisos en este negocio. Sus facturas y pagos se conservan.">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <div>
      <h2>Quitar del negocio</h2>
      <p class="muted small">Deja de pertenecer a <?= $e($business['name']) ?> y se cierra su sesión aquí. Las facturas y los pagos que registró se conservan.
        <?php if ((int) $member['business_count'] > 1): ?>Sigue trabajando en sus otros negocios.<?php else: ?>Su cuenta queda sin negocio hasta que el superadministrador la añada a uno.<?php endif; ?>
        Si solo es algo temporal, mejor desmarca «Activo en este negocio».</p>
    </div>
    <div class="form__actions"><button class="btn btn--danger" type="submit">Quitar del negocio</button></div>
  </form>
<?php endif; ?>
