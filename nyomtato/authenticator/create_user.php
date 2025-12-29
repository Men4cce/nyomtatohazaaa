<?php

session_start();
require __DIR__ . '/db.php';
require __DIR__ . 'admin_only.php';

try {$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);} catch(Throwable $e){}

if ($_SERVER['REQUEST_METHOD']==='POST') {
  $u = trim($_POST['username'] ?? '');
  $p = (string)($_POST['password'] ?? '');
  $r = $_POST['role'] === 'admin' ? 'admin' : 'user';

  if ($u==='' || $p==='') {
    echo "Adj meg felhasználónevet és jelszót."; exit;
  }
  $hash = password_hash($p, PASSWORD_DEFAULT);
  $st = $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u,:h,:r)");
  $st->execute([':u'=>$u, ':h'=>$hash, ':r'=>$r]);
  echo "Felhasználó létrehozva: ".htmlspecialchars($u)." (".$r.")";
  exit;
}
?>
<!doctype html><meta charset="utf-8">
<form method="post">
  <label>Felhasználónév <input name="username"></label><br>
  <label>Jelszó <input type="password" name="password"></label><br>
  <label>Szerep 
    <select name="role">
      <option value="user">user</option>
      <option value="admin">admin</option>
    </select>
  </label><br>
  <button>Létrehoz</button>
</form>
