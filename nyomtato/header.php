<?php 
// ===== NAVBAR ACTIVE =====
$current = basename($_SERVER['PHP_SELF']);
function navActive($file) {
  global $current;
  return $current === $file ? 'active' : '';
}
?>

<!doctype html>
<html lang="hu">
<head>
  <base href="/nyomtato/">
  <script>
  // Téma 
  (function () {
    try {
      var saved = localStorage.getItem('theme');
      var prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
      var theme = saved || (prefersDark ? 'dark' : 'light');
      document.documentElement.setAttribute('data-bs-theme', theme);
    } catch (e) {
      document.documentElement.setAttribute('data-bs-theme', 'light');
    }
  })();
</script>

  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Nyomtató kezelő</title>

  <!-- Bootstrap -->
  <link
    href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css"
    rel="stylesheet">

  <!-- Bootstrap Icons -->
  <link
    href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css"
    rel="stylesheet">


  <link rel="stylesheet" href="style.css">
  
</head>
<body>

  <!-- NAVBAR -->
  <nav class="navbar navbar-expand-lg navbar-modern sticky-top">
    <div class="container">
      <a class="navbar-brand fw-semibold d-flex align-items-center gap-2" href="index.php">
        <i class="bi bi-printer"></i> Nyomtatókezelő
      </a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="mainNav">
        <ul class="navbar-nav me-auto gap-lg-1">
          <li class="nav-item"><a class="nav-link <?= navActive('index.php') ?>" href="index.php"><i class="bi bi-table"></i> Lista</a></li>
          <li class="nav-item"><a class="nav-link <?= navActive('raktaron.php') ?>" href="raktaron.php"><i class="bi bi-box-seam"></i> Raktáron</a></li>
          <li class="nav-item"><a class="nav-link <?= navActive('kiadas.php') ?>" href="kiadas.php"><i class="bi bi-arrow-left-right"></i> Kiadás</a></li>
          <li class="nav-item"><a class="nav-link <?= navActive('rendeles.php') ?>" href="rendeles.php"><i class="bi bi-cart me-1"></i> Rendelés</a></li>
          <li class="nav-item"><a class="nav-link <?= navActive('status.php') ?>" href="status.php"><i class="bi bi-activity"></i> Státusz</a></li>
          <?php if (isset($_SESSION['user']) && ($_SESSION['user']['role'] ?? '') === 'admin'): ?>
            <li class="nav-item">
              <a class="nav-link <?= navActive('admin.php') ?>" href="admin.php">
                <i class="bi bi-shield-lock"></i> Admin
              </a>
            </li>
          <?php endif; ?> 
          
          
          

        </ul>

        <div class="ms-auto d-flex align-items-center gap-2 mt-2 mt-lg-0">
  
  
            <?php if (!empty($_SESSION['user'])): ?>
              <div class="dropdown">
                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                  <i class="bi bi-person-circle me-1"></i><?= e($_SESSION['user']['username']) ?>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                  <li class="dropdown-item-text text-muted small">Szerep: <strong><?= e($_SESSION['user']['role']) ?></strong></li>
                  <li><hr class="dropdown-divider"></li>
                  <li><a class="dropdown-item" href="authenticator/change_password.php"><i class="bi bi-shield-lock me-2"></i>Jelszó változtatás</a></li>
                <li><hr class="dropdown-divider"></li>
                  <li><a class="dropdown-item" href="authenticator/logout.php"><i class="bi bi-box-arrow-right me-1"></i> Kijelentkezés</a></li>
                </ul>
              </div>
            <?php else: ?>
              <a class="btn btn-sm btn-outline-primary" href="authenticator/login.php"><i class="bi bi-box-arrow-in-right me-1"></i> Bejelentkezés</a>
            <?php endif; ?>
          </div>

        <div class="ms-auto d-flex align-items-center gap-2 mt-2 mt-lg-0">
          <button id="themeToggle" class="btn btn-sm btn-outline-secondary d-flex align-items-center gap-2" type="button" aria-label="Téma váltása">
          <i id="themeIcon" class="bi"></i>
          <span class="d-none d-md-inline">Téma</span>
          </button>
        </div>
      </div>
    </div>
  </nav>

  <script>
  (function () {
    function setTheme(t) {
      document.documentElement.setAttribute('data-bs-theme', t);
      try { localStorage.setItem('theme', t); } catch (e) {}
      var ic = document.getElementById('themeIcon');
      if (ic) ic.className = 'bi ' + (t === 'dark' ? 'bi-moon-stars' : 'bi-sun');
    }

    // inicializálás (ikon frissítése az aktuális témához)
    document.addEventListener('DOMContentLoaded', function () {
      var current = document.documentElement.getAttribute('data-bs-theme') || 'light';
      setTheme(current);

      var btn = document.getElementById('themeToggle');
      if (!btn) return;
      btn.addEventListener('click', function () {
        var cur = document.documentElement.getAttribute('data-bs-theme') || 'light';
        setTheme(cur === 'light' ? 'dark' : 'light');
      });
    });
  })();
</script>
