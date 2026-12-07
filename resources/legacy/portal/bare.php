<?php use App\Legacy\Portal\View; ?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($title) ?> · Vendora</title>
  <script>
    try { const t = localStorage.getItem('theme'); if (t) document.documentElement.dataset.theme = t; } catch (e) {}
  </script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&display=swap">
  <link rel="stylesheet" href="<?= View::asset('vendor/bootstrap-portal.min.css') ?>">
  <link rel="icon" type="image/png" href="<?= View::asset('brand/favicon.png') ?>">
  <link rel="apple-touch-icon" href="<?= View::asset('brand/apple-touch-icon.png') ?>">
  <link rel="stylesheet" href="<?= View::asset('portal.css') ?>">
</head>
<body class="bare">
<?= $content ?>
</body>
</html>
