<?php
// ===== Fejlesztés közben legyen látható a hiba (élesben kiveheted) =====
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// ===== csak bejelentkezve =====
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
require __DIR__ . '/auth.php';

// ===== DB =====
require dirname(__DIR__) . '/db.php';
try { $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) {}

function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

// ===== Flash helper (ugyanazt a mintát használja, mint a többi oldal) =====
function flash($msg, $type='success', $redirect=''){
  $_SESSION['flash'] = ['msg'=>$msg,'type'=>$type];
  header('Location: '.($redirect !== '' ? $redirect : 'change_password.php'));
  exit;
}

// ===== CSRF token =====
if (empty($_SESSION['csrf_pw'])) {
  $_SESSION['csrf_pw'] = bin2hex(random_bytes(16));
}

// ===== Bejelentkezett user kinyerése többféle session kulcsból =====
function getLoggedInUser(PDO $pdo): ?array {
  $candidates = [];
  if (!empty($_SESSION['user_id']))            $candidates[] = ['field'=>'id',       'value'=>(int)$_SESSION['user_id']];
  if (!empty($_SESSION['user']['id']))         $candidates[] = ['field'=>'id',       'value'=>(int)$_SESSION['user']['id']];
  if (!empty($_SESSION['username']))           $candidates[] = ['field'=>'username', 'value'=>(string)$_SESSION['username']];
  if (!empty($_SESSION['user']['username']))   $candidates[] = ['field'=>'username', 'value'=>(string)$_SESSION['user']['username']];

  foreach ($candidates as $c) {
    if ($c['field']==='id' && $c['value']>0) {
      $st = $pdo->prepare("SELECT id, username, password_hash FROM users WHERE id=:id LIMIT 1");
      $st->execute([':id'=>$c['value']]);
      if ($u = $st->fetch(PDO::FETCH_ASSOC)) return $u;
    }
    if ($c['field']==='username' && $c['value']!=='') {
      $st = $pdo->prepare("SELECT id, username, password_hash FROM users WHERE username=:u LIMIT 1");
      $st->execute([':u'=>$c['value']]);
      if ($u = $st->fetch(PDO::FETCH_ASSOC)) return $u;
    }
  }
  return null;
}

$user = getLoggedInUser($pdo);
if (!$user) {
  header('Location: /login.php?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? '/'));
  exit;
}

// ===== POST feldolgozás =====
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!hash_equals($_SESSION['csrf_pw'], (string)($_POST['csrf'] ?? ''))) {
    flash('Érvénytelen kérés (CSRF).','danger');
  }

  $current = (string)($_POST['current_password'] ?? '');
  $new1    = (string)($_POST['new_password'] ?? '');
  $new2    = (string)($_POST['new_password2'] ?? '');

  if ($current === '' || $new1 === '' || $new2 === '') {
    flash('Minden mező kötelező.','danger');
  }
  if ($new1 !== $new2) {
    flash('Az új jelszavak nem egyeznek.','danger');
  }
  if (strlen($new1) < 8) {
    flash('Az új jelszó legyen legalább 8 karakter.','danger');
  }
  if (!password_verify($current, (string)$user['password_hash'])) {
    flash('A jelenlegi jelszó hibás.','danger');
  }
  if (password_verify($new1, (string)$user['password_hash'])) {
    flash('Az új jelszó nem lehet azonos a jelenlegivel.','danger');
  }
  if (strcasecmp($new1, (string)$user['username']) === 0) {
    flash('A jelszó nem egyezhet a felhasználónévvel.','danger');
  }

  // Mentés
  $newHash = password_hash($new1, PASSWORD_DEFAULT);
  $up = $pdo->prepare("UPDATE users SET password_hash=:h WHERE id=:id");
  $up->execute([':h'=>$newHash, ':id'=>$user['id']]);

  session_regenerate_id(true);
  flash('A jelszó módosítva.','success','change_password.php?success=1');
}

// ===== HEADER =====
require dirname(__DIR__) . '/header.php';

// ===== Flash kiírás (pont úgy, mint az admin.php/status.php oldalakon) =====
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
if ($flash): ?>
  <div id="flash-data" data-message="<?= e($flash['msg']) ?>" data-type="<?= e($flash['type']) ?>"></div>
<?php endif; ?>

<div class="container my-5">
  <div class="row justify-content-center">
    <div class="col-12 col-md-8 col-lg-6">
      <div class="card shadow-lg border-0 rounded-4">
        <div class="card-header border-0 rounded-top-4" style="background: linear-gradient(135deg, #0d6efd, #6610f2); color: #fff;">
          <div class="d-flex align-items-center">
            <i class="bi bi-shield-lock fs-4 me-2"></i>
            <h5 class="mb-0">Jelszó módosítása</h5>
          </div>
        </div>
        <form method="post" autocomplete="off">
          <div class="card-body p-4">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf_pw']) ?>">

            <div class="mb-3">
              <label class="form-label">Jelenlegi jelszó</label>
              <div class="input-group">
                <input type="password" name="current_password" id="pw-current" class="form-control" required>
                <button class="btn btn-outline-secondary" type="button" data-toggle-password="#pw-current" title="Mutat/elrejt">
                  <i class="bi bi-eye"></i>
                </button>
              </div>
            </div>

            <div class="mb-3">
              <label class="form-label">Új jelszó</label>
              <div class="input-group">
                <input type="password" name="new_password" id="pw-new" class="form-control" required>
                <button class="btn btn-outline-secondary" type="button" data-toggle-password="#pw-new" title="Mutat/elrejt">
                  <i class="bi bi-eye"></i>
                </button>
              </div>
              <div class="form-text">Legalább 8 karakter, érdemes számot és speciális jelet is tartalmaznia.</div>
              <div class="progress mt-2" style="height: 6px;">
                <div id="pw-meter" class="progress-bar" role="progressbar" style="width: 0%;"></div>
              </div>
            </div>

            <div class="mb-3">
              <label class="form-label">Új jelszó újra</label>
              <div class="input-group">
                <input type="password" name="new_password2" id="pw-new2" class="form-control" required>
                <button class="btn btn-outline-secondary" type="button" data-toggle-password="#pw-new2" title="Mutat/elrejt">
                  <i class="bi bi-eye"></i>
                </button>
              </div>
            </div>

            <button class="btn btn-primary w-100">
              <i class="bi bi-save me-1"></i> Mentés
            </button>
          </div>
        </form>
        <div class="card-footer text-muted small text-center">
          Bejelentkezve: <strong><?= e($user['username']) ?></strong>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
// Jelszó mutat/elrejt
document.querySelectorAll('[data-toggle-password]').forEach(btn => {
  btn.addEventListener('click', () => {
    const sel = btn.getAttribute('data-toggle-password');
    const input = document.querySelector(sel);
    if (!input) return;
    input.type = (input.type === 'password') ? 'text' : 'password';
    const icon = btn.querySelector('i');
    if (icon) icon.className = (input.type === 'password') ? 'bi bi-eye' : 'bi bi-eye-slash';
  });
});

// Egyszerű jelszó-erősség jelző
const meter = document.getElementById('pw-meter');
const pwNew = document.getElementById('pw-new');
if (pwNew && meter) {
  pwNew.addEventListener('input', () => {
    const v = pwNew.value || '';
    let score = 0;
    if (v.length >= 8) score += 25;
    if (/[A-Z]/.test(v)) score += 20;
    if (/[a-z]/.test(v)) score += 20;
    if (/\d/.test(v)) score += 20;
    if (/[\W_]/.test(v)) score += 15;

    score = Math.min(100, score);
    meter.style.width = score + '%';
    meter.classList.remove('bg-danger','bg-warning','bg-success');
    if (score < 40) meter.classList.add('bg-danger');
    else if (score < 70) meter.classList.add('bg-warning');
    else meter.classList.add('bg-success');
  });
}
</script>

<?php require dirname(__DIR__) . '/footer.php'; ?>
