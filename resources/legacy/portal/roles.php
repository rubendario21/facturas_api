<?php use App\Legacy\Portal\View; ?>
<header class="page-head page-head--split">
  <div>
    <h1>Roles</h1>
    <p class="muted">Cada rol reúne los permisos de un puesto. Al crear o editar a alguien en Equipo, le asignas un rol y recibe sus permisos en <?= $e($business['name']) ?>.</p>
  </div>
  <a class="btn btn--primary" href="<?= View::url('/roles/nuevo') ?>"><?= View::icon('mas') ?>Nuevo rol</a>
</header>

<section class="panel">
  <table class="table table--cards">
    <thead><tr><th>Rol</th><th>Permisos</th><th class="right">Personas</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($roles as $r): ?>
      <tr class="row-link" data-href="<?= View::url('/roles/' . $r['id']) ?>">
        <td>
          <a href="<?= View::url('/roles/' . $r['id']) ?>"><?= $e($r['name']) ?></a>
          <?php if ($r['is_admin']): ?><span class="sub">Fijo: no se puede modificar</span><?php endif; ?>
        </td>
        <td data-label="Permisos" class="small"><?= $e(View::roleSummary($r)) ?></td>
        <td class="right num" data-label="Personas"><?= (int) $r['members'] ?></td>
        <td class="right"><a href="<?= View::url('/roles/' . $r['id']) ?>"><?= $r['is_admin'] ? 'Ver' : 'Editar' ?></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
