<?php
use App\Legacy\Portal\View;
?>
<a class="back" href="<?= View::url('/inventario') ?>"><?= View::icon('volver') ?>Inventario</a>
<header class="page-head">
  <h1>Importar artículos</h1>
  <p class="muted">Crea muchos artículos a la vez desde la plantilla de Excel. Cada fila se valida como en el formulario;
    las que tengan algún error no se crean y se indican abajo.</p>
</header>

<?php if ($error): ?><?= View::alert($error) ?><?php endif; ?>

<?php if ($result): $nCreated = count($result['created']); $nFailed = count($result['failed']); ?>
  <section class="panel import-result">
    <header class="panel__head">
      <h2><?= $nCreated === 0 ? 'No se creó ningún artículo'
          : ($nCreated === 1 ? 'Se creó 1 artículo' : "Se crearon {$nCreated} artículos") ?></h2>
      <span class="muted"><?= $e($result['file']) ?></span>
    </header>
    <div class="panel--pad import-result__summary">
      <span class="badge badge--paid"><?= $nCreated ?> creado<?= $nCreated === 1 ? '' : 's' ?></span>
      <?php if ($nFailed): ?><span class="badge badge--overdue"><?= $nFailed ?> fila<?= $nFailed === 1 ? '' : 's' ?> con error</span><?php endif; ?>
      <?php if ($nCreated): ?>
        <span class="muted">La app los recibe al sincronizar. Su stock y su costo llegan con la primera compra.</span>
      <?php endif; ?>
    </div>
    <?php if ($nFailed): ?>
      <table class="table table--cards">
        <thead><tr><th>Fila</th><th>Artículo</th><th>Motivo</th></tr></thead>
        <tbody>
        <?php foreach ($result['failed'] as $f): ?>
          <tr>
            <td class="num">Fila <?= (int) $f['row'] ?></td>
            <td data-label="Artículo"><?= $f['name'] !== '' ? $e($f['name']) : '<span class="muted">Sin nombre</span>' ?>
              <?php if ($f['code'] !== ''): ?><span class="sub num"><?= $e(strtoupper($f['code'])) ?></span><?php endif; ?></td>
            <td data-label="Motivo"><?= $e($f['message']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="panel--pad muted import-result__hint">Corrige esas filas en tu archivo, borra las que ya se crearon y vuelve a subirlo.</p>
    <?php endif; ?>
  </section>
<?php endif; ?>

<div class="columns columns--form">
  <form method="post" action="<?= View::url('/inventario/importar') ?>" enctype="multipart/form-data" class="panel panel--pad form">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <h2>Subir la plantilla rellena</h2>
    <label class="field"><span>Archivo (Excel .xlsx o CSV, máximo 2 MB)</span>
      <input type="file" name="file" required
             accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"></label>
    <div class="form__actions">
      <a class="btn" href="<?= View::url('/inventario') ?>">Cancelar</a>
      <button class="btn btn--primary" type="submit"><?= View::icon('subir') ?>Importar artículos</button>
    </div>
  </form>

  <section class="panel panel--pad stack import-help">
    <div>
      <h2>1. Descarga la plantilla</h2>
      <p class="muted">Un Excel con las columnas y sus instrucciones.</p>
      <a class="btn" href="<?= View::url('/inventario/plantilla') ?>" download><?= View::icon('descargar') ?>Descargar plantilla</a>
    </div>
    <div>
      <h2>2. Rellena una fila por artículo</h2>
      <dl class="kv">
        <div><dt>Código</dt><dd>Opcional. Vacío: uno al azar. 3 a 20 letras, cifras o guiones, sin repetir.</dd></div>
        <div><dt>Nombre</dt><dd>Obligatorio. Si ya existe un artículo con ese nombre, la fila se salta.</dd></div>
        <div><dt>Unidad</dt><dd>Opcional. Vacía: UND.</dd></div>
        <div><dt>Factor propio</dt><dd>Opcional. Vacío: el global (<?= $e(View::factor($globalFactor)) ?>).</dd></div>
      </dl>
    </div>
    <div>
      <h2>3. Súbela aquí</h2>
      <p class="muted">Se crean las filas correctas y se listan las que fallaron, con el motivo.</p>
    </div>
  </section>
</div>
