<?php
use App\Legacy\Portal\View;

$isNew = $role === null;
$locked = !$isNew && $role['is_admin'];
$granted = is_array($values['permissions'] ?? null) ? $values['permissions'] : [];
$action = $isNew ? View::url('/roles/nuevo') : View::url('/roles/' . $role['id']);
?>
<a class="back" href="<?= View::url('/roles') ?>"><?= View::icon('volver') ?>Roles</a>
<header class="page-head">
  <h1><?= $isNew ? 'Nuevo rol' : $e($role['name']) ?></h1>
  <p class="muted"><?php if ($locked): ?>
    El rol Administrador tiene siempre todos los permisos, también los que se añadan en el futuro. No se puede modificar ni eliminar, para que el negocio nunca quede sin alguien que lo gestione.
  <?php elseif ($isNew): ?>
    Marca lo que puede hacer quien tenga este rol. Podrás cambiarlo después; los cambios se aplican a todas las personas con este rol.
  <?php else: ?>
    <?= $role['members'] === 1 ? '1 persona tiene' : (int) $role['members'] . ' personas tienen' ?> este rol. Los cambios se les aplican al sincronizar la app o recargar la web.
  <?php endif; ?></p>
</header>

<?php if ($error): ?><?= View::alert($error) ?><?php endif; ?>

<form method="post" action="<?= $action ?>" class="panel panel--pad form form--narrow">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <label class="field">
    <span>Nombre del rol</span>
    <input name="name" value="<?= $e($values['name'] ?? '') ?>" required maxlength="60" <?= $locked ? 'disabled' : '' ?>
           placeholder="Por ejemplo: Cajero, Bodeguero, Contador">
  </label>
  <?php foreach ($catalog as $group => $items): ?>
    <fieldset class="check-group">
      <legend><?= $e($group) ?></legend>
      <?php if ($group === 'Informes'): ?><small>Sin ninguno marcado, no verá la sección Informes.</small><?php endif; ?>
      <?php if ($group === 'Acceso'): ?><small>Sin este permiso solo podrá usar la app.</small><?php endif; ?>
      <?php foreach ($items as $key => $label): ?>
        <label class="check">
          <input type="checkbox" name="permissions[]" value="<?= $e($key) ?>"
                 <?= $locked || in_array($key, $granted, true) ? 'checked' : '' ?> <?= $locked ? 'disabled' : '' ?>>
          <span><?= $e($label) ?></span>
        </label>
      <?php endforeach; ?>
    </fieldset>
  <?php endforeach; ?>
  <?php if (!$locked): ?>
    <div class="form__actions">
      <a class="btn" href="<?= View::url('/roles') ?>">Cancelar</a>
      <button class="btn btn--primary" type="submit"><?= $isNew ? 'Crear rol' : 'Guardar cambios' ?></button>
    </div>
  <?php endif; ?>
</form>

<?php if (!$isNew && !$locked): ?>
  <form method="post" action="<?= View::url('/roles/' . $role['id'] . '/eliminar') ?>" class="panel panel--pad form form--narrow mt"
        data-confirm-title="¿Eliminar el rol <?= $e($role['name']) ?>?" data-confirm-ok="Sí, eliminar"
        data-confirm="El rol desaparece de este negocio. Solo se puede eliminar si nadie lo tiene asignado.">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <div>
      <h2>Eliminar rol</h2>
      <p class="muted small"><?= $role['members'] > 0
          ? 'Antes de eliminarlo, asigna otro rol en Equipo a las personas que lo tienen.'
          : 'Nadie tiene este rol asignado, así que se puede eliminar.' ?></p>
    </div>
    <div class="form__actions"><button class="btn btn--danger" type="submit" <?= $role['members'] > 0 ? 'disabled' : '' ?>>Eliminar rol</button></div>
  </form>
<?php endif; ?>
