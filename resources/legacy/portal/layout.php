<?php
use App\Legacy\Portal\View;

// Menú con submenús. Cada entrada es un enlace [clave, texto, ruta] o un grupo
// ['group' => texto, 'icon' => icono, 'items' => [enlaces]]. Un grupo con un
// solo enlace se muestra como enlace suelto. Las rutas con '/app/' van al
// módulo en Vue (suscripciones y planes) y se usan tal cual.
$menu = [];
$group = function (string $label, string $icon, array $items) use (&$menu): void {
    $items = array_values(array_filter($items));
    if (count($items) === 1) {
        $menu[] = $items[0];
    } elseif ($items) {
        $menu[] = ['group' => $label, 'icon' => $icon, 'items' => $items];
    }
};
if ($user) {
    $menu[] = ['resumen', 'Resumen', '/resumen'];
    $group('Ventas', 'facturas', [
        ['facturas', 'Facturas', '/facturas'],
        ['clientes', 'Estados de cuenta', '/clientes'],
    ]);
    $group('Inventario', 'inventario', [
        $can('inventario') ? ['inventario', 'Artículos', '/inventario'] : null,
        $can('compras') || $can('anular_compras') ? ['compras', 'Compras', '/compras'] : null,
    ]);
    if (!empty($user['reports'])) {
        $menu[] = ['informes', 'Informes', '/informes'];
    }
}
$group('Administración', 'ajustes', [
    $can('equipo') ? ['equipo', 'Equipo', '/equipo'] : null,
    $can('roles') ? ['roles', 'Roles', '/roles'] : null,
    $can('emisor') ? ['emisor', 'Datos del emisor', '/emisor'] : null,
]);
if ($isSuper) {
    $group('Plataforma', 'negocios', [
        ['negocios', 'Negocios', '/negocios'],
        ['suscripciones', 'Suscripciones', View::$root . '/app/plataforma/suscripciones'],
        ['ingresos', 'Informe de ingresos', View::$root . '/app/plataforma/ingresos'],
        ['pagos', 'Historial de pagos', View::$root . '/app/plataforma/pagos'],
        ['planes', 'Planes y ofertas', View::$root . '/app/plataforma/planes'],
    ]);
}
// Cualquier usuario del negocio paga la suscripción (si no está exento). El
// superadministrador no paga: la gestiona en Plataforma.
if (!$isSuper && $subscription !== null && !$subscription['exempt']) {
    $menu[] = ['suscripcion', 'Mi suscripción', '/suscripcion'];
}
// Cuenta inactiva: los módulos se bloquean y solo queda la suscripción.
if (!empty($blocked)) {
    $menu = [['suscripcion', 'Mi suscripción', '/suscripcion']];
    if (!empty($subscription['can_configure']) && $can('emisor')) {
        $menu[] = ['emisor', 'Datos del negocio', '/emisor'];
    }
}
$href = fn(string $path) => str_contains($path, '/app/') ? $e($path) : View::url($path);
$initials = implode('', array_map(fn($p) => mb_strtoupper(mb_substr($p, 0, 1)),
    array_slice(array_values(array_filter(explode(' ', $account['name']))), 0, 2)));
$roleLabel = $user === null ? 'Plataforma' : (string) $user['role_name'];
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($title) ?> · <?= $e($business['name'] ?? 'Vendora') ?></title>
  <script>
    // Tema antes de pintar, para evitar el destello al cargar.
    try { const t = localStorage.getItem('theme'); if (t) document.documentElement.dataset.theme = t; } catch (e) {}
  </script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&display=swap">
  <link rel="stylesheet" href="<?= View::asset('vendor/bootstrap-portal.min.css') ?>">
  <link rel="icon" type="image/png" href="<?= View::asset('brand/favicon.png') ?>">
  <link rel="apple-touch-icon" href="<?= View::asset('brand/apple-touch-icon.png') ?>">
  <link rel="stylesheet" href="<?= View::asset('portal.css') ?>">
  <link rel="stylesheet" href="<?= View::asset('search-select.css') ?>">
</head>
<body>
<div class="shell">
  <header class="topbar">
    <button type="button" class="topbar__menu" data-bs-toggle="offcanvas" data-bs-target="#menu" aria-controls="menu" aria-label="Abrir menú">
      <?= View::icon('menu') ?>
    </button>
    <span class="topbar__title">
      <strong><?= $e($business['name'] ?? 'Vendora') ?></strong>
      <span class="by-vendora">by <b>Vendora</b></span>
    </span>
  </header>

  <aside class="sidebar offcanvas-start" id="menu" tabindex="-1" aria-label="Menú">
    <button type="button" class="btn-close sidebar__close" data-bs-dismiss="offcanvas" aria-label="Cerrar menú"></button>
    <img class="sidebar__logo" src="<?= View::asset('brand/logo_on_dark.png') ?>" alt="Vendora">
    <div class="brand">
      <?php if (count($businesses) > 1): ?>
        <div class="switcher">
          <details class="switcher__box" data-switcher>
            <summary class="switcher__current" aria-label="Cambiar de negocio">
              <span title="<?= $e($user ? $business['name'] : 'Elige un negocio') ?>"><?= $e($user ? $business['name'] : 'Elige un negocio') ?></span>
              <?= View::icon('abajo') ?>
            </summary>
            <form class="switcher__menu" method="post" action="<?= View::url('/negocio-actual') ?>">
              <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
              <?php foreach ($businesses as $b):
                  $isCurrent = $user && (int) $b['id'] === (int) $user['business_id']; ?>
                <button class="switcher__option<?= $isCurrent ? ' is-current' : '' ?>" type="submit" name="business_id" value="<?= (int) $b['id'] ?>"
                        <?= $isCurrent ? 'aria-current="true"' : '' ?>>
                  <span><?= $e($b['name']) ?><?= $b['active'] ? '' : ' (desactivado)' ?></span>
                  <?php if ($isCurrent): ?><?= View::icon('marca') ?><?php endif; ?>
                </button>
              <?php endforeach; ?>
            </form>
          </details>
          <span class="switcher__role"><?= $e($roleLabel) ?></span>
        </div>
      <?php else: ?>
        <span class="brand__text">
          <strong title="<?= $e($business['name'] ?? 'Vendora') ?>"><?= $e($business['name'] ?? 'Vendora') ?></strong>
          <span><?= $e($roleLabel) ?></span>
        </span>
      <?php endif; ?>
    </div>
    <nav class="nav" aria-label="Secciones">
      <?php foreach ($menu as $entry): ?>
        <?php if (isset($entry['group'])):
            $open = in_array($section, array_column($entry['items'], 0), true); ?>
          <details class="nav__group" <?= $open ? 'open' : '' ?>>
            <summary class="nav__link nav__summary<?= $open ? ' has-active' : '' ?>">
              <?= View::icon($entry['icon']) ?><span><?= $e($entry['group']) ?></span><?= View::icon('abajo') ?>
            </summary>
            <div class="nav__sub">
              <?php foreach ($entry['items'] as [$key, $label, $path]): ?>
                <a href="<?= $href($path) ?>" class="nav__link nav__link--sub<?= $section === $key ? ' is-active' : '' ?>"
                   <?= $section === $key ? 'aria-current="page"' : '' ?>><span><?= $e($label) ?></span></a>
              <?php endforeach; ?>
            </div>
          </details>
        <?php else: [$key, $label, $path] = $entry; ?>
          <a href="<?= $href($path) ?>" class="nav__link<?= $section === $key ? ' is-active' : '' ?>"
             <?= $section === $key ? 'aria-current="page"' : '' ?>>
            <?= View::icon($key) ?><span><?= $e($label) ?></span>
          </a>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
    <div class="me">
      <a class="me__card<?= $section === 'cuenta' ? ' is-active' : '' ?>" href="<?= View::url('/cuenta') ?>">
        <span class="avatar"><?= $e($initials) ?></span>
        <span class="me__text"><strong><?= $e($account['name']) ?></strong><span>Mi cuenta</span></span>
      </a>
      <div class="me__actions">
        <button type="button" class="ghost-btn" data-theme-toggle title="Cambiar tema">
          <?= View::icon('tema') ?><span data-theme-label>Tema</span>
        </button>
        <form method="post" action="<?= View::url('/salir') ?>" data-logout>
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <button class="ghost-btn" type="submit"><?= View::icon('salir') ?><span>Salir</span></button>
        </form>
      </div>
    </div>
  </aside>

  <main class="main" id="contenido">
    <?php if (!$isSuper && $subscription !== null && empty($blocked) && $section !== 'suscripcion' && in_array($subscription['status'], ['por_vencer', 'en_gracia'], true)):
        $days = (int) $subscription['days_left'];
        $grace = $subscription['status'] === 'en_gracia'; ?>
      <div class="notice" role="status" style="<?= $grace ? 'background:color-mix(in srgb,var(--overdue) 10%,transparent)' : '' ?>">
        <span>
          <strong><?= $grace ? 'Tu suscripción venció' : 'Tu suscripción está por vencer' ?>.</strong>
          <?= $grace
              ? 'Estás en los días de gracia; renueva para no perder el acceso a los módulos.'
              : ($days === 0 ? 'Vence hoy.' : 'Vence en ' . $days . ' día' . ($days === 1 ? '' : 's') . '.') ?>
        </span>
        <a class="btn btn--primary" href="<?= View::url('/suscripcion') ?>">Pagar suscripción</a>
      </div>
    <?php endif; ?>
    <?= $content ?>
  </main>
</div>

<?php if ($flash):
    $isError = $flash['type'] === 'error'; ?>
  <div class="toast-container portal-toasts">
    <div class="toast show toast--<?= $isError ? 'error' : 'ok' ?>" role="<?= $isError ? 'alert' : 'status' ?>" aria-atomic="true"
         data-bs-autohide="<?= $isError ? 'false' : 'true' ?>" data-bs-delay="6000">
      <div class="toast-body">
        <?= View::icon($isError ? 'aviso' : 'hecho') ?>
        <span><?= $e($flash['text']) ?></span>
        <button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Cerrar"></button>
      </div>
    </div>
  </div>
<?php endif; ?>

<div class="modal fade" id="confirmar" tabindex="-1" aria-labelledby="confirmar-titulo" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-body confirm">
        <span class="confirm__icon"><?= View::icon('aviso') ?></span>
        <div>
          <h2 class="modal-title" id="confirmar-titulo" data-confirm-title></h2>
          <p class="muted" data-confirm-text></p>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn" data-bs-dismiss="modal" data-confirm-cancel>Cancelar</button>
        <button type="button" class="btn btn--danger-solid" data-confirm-ok>Confirmar</button>
      </div>
    </div>
  </div>
</div>

<script src="<?= View::asset('vendor/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= View::asset('search-select.js') ?>"></script>
<script src="<?= View::asset('portal.js') ?>"></script>
</body>
</html>
