<?php
// ===== VÉDELEM: csak bejelentkezve + csak admin =====
require __DIR__ . '/authenticator/auth.php';
require __DIR__ . '/authenticator/admin_only.php';

// ===== DB + alap =====
require __DIR__ . '/db.php';
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
try { $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch (Throwable $e) {}

function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

// ===== egyediség: vonalkód egyedi az eszkozok-ban =====
try { $pdo->exec("ALTER TABLE eszkozok ADD UNIQUE KEY uniq_vonalkod (vonalkod)"); } catch (Throwable $e) {}

// ===== FLASH helper =====
function flash($msg, $type='success'){
  $_SESSION['flash'] = ['msg'=>$msg,'type'=>$type];
  header("Location: admin.php#import"); // import után vissza az import fülre
  exit;
}

// ===== CSV segédek =====
function strip_bom($s) { return (substr($s,0,3) === "\xEF\xBB\xBF") ? substr($s,3) : $s; }
function detect_delim_line($line){
  $line = strip_bom($line);
  $c = substr_count($line, ','); $s = substr_count($line, ';'); $t = substr_count($line, "\t");
  $max = max($c,$s,$t);
  return $max===$s?';':($max===$t?"\t":',');
}
function parse_csv_upload($tmpFile){
  $fh = @fopen($tmpFile,'r'); if(!$fh) return [[],[]];
  $first = fgets($fh); if($first===false){ fclose($fh); return [[],[]]; }
  $delim = detect_delim_line($first);
  rewind($fh);

  $header = fgetcsv($fh, 0, $delim);
  if(!$header){ fclose($fh); return [[],[]]; }
  if (!empty($header[0])) $header[0] = strip_bom($header[0]);
  $header = array_map(fn($h)=> preg_replace('/^"(.*)"$/','$1', trim((string)$h)), $header);

  $rows=[];
  while(($row=fgetcsv($fh,0,$delim))!==false){
    if(count($row)<count($header)) $row = array_pad($row,count($header),'');
    $assoc=[];
    foreach($header as $i=>$name){
      $v = $row[$i] ?? '';
      if(is_string($v)) $v = preg_replace('/^"(.*)"$/','$1',$v);
      $assoc[$name] = $v;
    }
    if (implode('', $assoc) === '') continue; // üres sor skip
    $rows[]=$assoc;
  }
  fclose($fh);
  return [$header,$rows];
}

// Magyar ékezet/whitespace normalizálás a fejléc-azonosításhoz
function hu_norm($s){
  $map = ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ö'=>'o','ő'=>'o','ú'=>'u','ü'=>'u','ű'=>'u',
          'Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ö'=>'o','Ő'=>'o','Ú'=>'u','Ü'=>'u','Ű'=>'u'];
  $s = strtr(trim((string)$s), $map);
  $s = mb_strtolower($s, 'UTF-8');
  $s = str_replace([' ','.','-','_'], '', $s);
  return $s;
}

/**
 * CSV fejléc -> DB kulcs (alap mezők + gépkód opcionális):
 * - "tipus" -> nyomtato_tipusa
 * - "leltáriszám/leltárkörzet" -> leltarkorzet
 * - "szoba" -> szobaszam
 * - "ip cim"/"ip cím" -> ip_cim
 * - "gépkód" variációk -> gep_kod
 */
function map_header_to_db_key_strict($raw){
  $k = hu_norm($raw);
  $map = [
    'vonalkod'     => 'vonalkod',
    'gyariszam'    => 'gyariszam',
    'tipus'        => 'nyomtato_tipusa',
    'toner'        => 'toner',
    'leltariszam'  => 'leltarkorzet',
    'leltarkorzet' => 'leltarkorzet',
    'epulet'       => 'epulet',
    'szoba'        => 'szobaszam',
    'ipcim'        => 'ip_cim',
    'gepkod'       => 'gep_kod',
  ];
  if ($k === 'ipcim' || $k === 'ip' || $k === 'ipcimcim' || $k === 'ipcm') { return 'ip_cim'; }
  return $map[$k] ?? null;
}

// ====== ACTIONS ======
if ($_SERVER['REQUEST_METHOD']==='POST') {
  $action = $_POST['action'] ?? '';

  // 1) USER LÉTREHOZÁS
  if ($action === 'create_user') {
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $password2= (string)($_POST['password2'] ?? '');
    $role     = ($_POST['role'] ?? 'user') === 'admin' ? 'admin' : 'user';

    if ($username==='' || $password==='') {
      $_SESSION['flash'] = ['msg'=>'Felhasználónév és jelszó kötelező.','type'=>'danger'];
      header('Location: admin.php#users'); exit;
    }
    if ($password !== $password2) { $_SESSION['flash']=['msg'=>'A jelszavak nem egyeznek.','type'=>'danger']; header('Location: admin.php#users'); exit; }
    if (strlen($username) < 3)    { $_SESSION['flash']=['msg'=>'A felhasználónév legyen legalább 3 karakter.','type'=>'danger']; header('Location: admin.php#users'); exit; }
    if (strlen($password) < 6)    { $_SESSION['flash']=['msg'=>'A jelszó legyen legalább 6 karakter.','type'=>'danger']; header('Location: admin.php#users'); exit; }

    $st = $pdo->prepare("SELECT id FROM users WHERE username=:u LIMIT 1");
    $st->execute([':u'=>$username]);
    if ($st->fetch()) { $_SESSION['flash']=['msg'=>'Ez a felhasználónév már létezik.','type'=>'danger']; header('Location: admin.php#users'); exit; }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $ins = $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES (:u,:h,:r)");
    $ins->execute([':u'=>$username, ':h'=>$hash, ':r'=>$role]);

    $_SESSION['flash']=['msg'=>"Felhasználó létrehozva: {$username} ({$role})",'type'=>'success'];
    header('Location: admin.php#users'); exit;
  }

  // 2) CSV IMPORT – kiválasztható oszlopok + Szigorú mód
  if ($action === 'import_csv') {
    $updateExisting = isset($_POST['update_existing']);
    $strict         = isset($_POST['strict_headers']);

    if (empty($_FILES['csvfile']['tmp_name'])) {
      flash('Nem kaptam fájlt.','danger');
    }
    $tmp = $_FILES['csvfile']['tmp_name'];
    if (!is_uploaded_file($tmp)) {
      flash('A feltöltött fájl nem elérhető. Próbáld újra.','danger');
    }

    // Beolvasás
    [$header,$rows] = parse_csv_upload($tmp);
    if (!$rows) {
      flash('Üres vagy érvénytelen CSV/TXT. Ellenőrizd, hogy van-e fejléc és adat.','danger');
    }

    // A felhasználó által kipipált oszlopok (fallback a klasszikus 8-ra)
    $selected = isset($_POST['cols']) && is_array($_POST['cols'])
      ? array_values(array_unique($_POST['cols']))
      : ['vonalkod','gyariszam','nyomtato_tipusa','toner','leltarkorzet','epulet','szobaszam','ip_cim'];

    // Vonalkód mindig legyen kiválasztva
    if (!in_array('vonalkod', $selected, true)) $selected[] = 'vonalkod';

    // Fejléc → DB kulcs leképezés
    $map = [];
    foreach ($header as $h) {
      $dbk = map_header_to_db_key_strict($h);
      if ($dbk) $map[$h] = $dbk;
    }

    // Csak a kiválasztott oszlopokból dolgozunk
    $map = array_filter($map, fn($dbk) => in_array($dbk, $selected, true));

    // Követelmények ellenőrzése
    if ($strict) {
      $found   = array_values(array_unique(array_values($map)));
      $missing = array_diff($selected, $found);
      if ($missing) {
        $dbg = 'Fejléc: '.implode(' | ', array_map(fn($x)=>'"'.$x.'"',$header));
        flash('Hiányzó kötelező oszlop(ok): '.implode(', ', $missing).'. '.$dbg, 'danger');
      }
    } else {
      // laza mód: legalább Vonalkód legyen
      if (!in_array('vonalkod', array_values($map), true)) {
        $dbg = 'Fejléc: '.implode(' | ', array_map(fn($x)=>'"'.$x.'"',$header));
        flash('A CSV nem tartalmaz vonalkód oszlopot. '.$dbg, 'danger');
      }
    }

    // UPSERT és INSERT prepared
    $sqlUpsert = "INSERT INTO eszkozok
      (vonalkod,gyariszam,gep_kod,nyomtato_tipusa,toner,epulet,leltarkorzet,ip_cim,szobaszam,raktaron)
      VALUES (:vonalkod,:gyariszam,:gep_kod,:nyomtato_tipusa,:toner,:epulet,:leltarkorzet,:ip_cim,:szobaszam,:raktaron)
      ON DUPLICATE KEY UPDATE
        gyariszam=VALUES(gyariszam),
        gep_kod=VALUES(gep_kod),
        nyomtato_tipusa=VALUES(nyomtato_tipusa),
        toner=VALUES(toner),
        epulet=VALUES(epulet),
        leltarkorzet=VALUES(leltarkorzet),
        ip_cim=VALUES(ip_cim),
        szobaszam=VALUES(szobaszam),
        raktaron=VALUES(raktaron)";
    $stmtUpsert = $pdo->prepare($sqlUpsert);

    $sqlInsert = "INSERT INTO eszkozok
      (vonalkod,gyariszam,gep_kod,nyomtato_tipusa,toner,epulet,leltarkorzet,ip_cim,szobaszam,raktaron)
      VALUES (:vonalkod,:gyariszam,:gep_kod,:nyomtato_tipusa,:toner,:epulet,:leltarkorzet,:ip_cim,:szobaszam,:raktaron)";
    $stmtInsert = $pdo->prepare($sqlInsert);

    $insCount=0; $updCount=0; $unchanged=0; $skipCount=0; $errCount=0;

    foreach ($rows as $r) {
      // Alap defaultok (NOT NULL kompatibilis)
      $data = [
        'vonalkod'        => null,
        'gyariszam'       => '',
        'gep_kod'         => '',
        'nyomtato_tipusa' => '',
        'toner'           => '',
        'epulet'          => '',
        'leltarkorzet'    => '',
        'ip_cim'          => '',
        'szobaszam'       => '',
        'raktaron'        => 1
      ];

      // Csak a kiválasztott oszlopokat töltjük
      foreach ($map as $csvKey=>$dbKey) {
        $val = trim((string)($r[$csvKey] ?? ''));
        if ($dbKey === 'ip_cim')   { $val = str_replace(' ', '', $val); }
        if ($dbKey === 'szobaszam'){ $val = preg_replace('/\s+/', '', $val); }
        $data[$dbKey] = $val;
      }

      // Vonalkód kötelező
      if (empty($data['vonalkod'])) { $skipCount++; continue; }

      try {
        if ($updateExisting) {
          $stmtUpsert->execute($data);
          $affected = $stmtUpsert->rowCount(); // 1=insert, 2=update, 0=unchanged
          if ($affected === 1) $insCount++;
          elseif ($affected === 2) $updCount++;
          else $unchanged++;
        } else {
          $stmtInsert->execute($data);
          $insCount++;
        }
      } catch (Throwable $e) {
        $msg = $e->getMessage();
        if (!$updateExisting && stripos($msg,'duplicate') !== false) {
          $skipCount++;
        } else {
          $errCount++;
          error_log('CSV import hiba ('.$data['vonalkod'].'): '.$msg);
        }
      }
    }

    $msg = "Import kész. Sorok: ".count($rows)
         .", beszúrva: {$insCount}"
         .", frissítve: {$updCount}"
         .", változatlan: {$unchanged}"
         .", kihagyva: {$skipCount}"
         .($errCount>0 ? ", hibás: {$errCount}" : "")
         .". (Fejléc: ".implode(', ', $header).")";
    $_SESSION['flash'] = ['msg'=>$msg, 'type'=>$errCount?'warning':'success'];
    header('Location: admin.php#import'); exit;
  }

  // 3) KÉZI ESZKÖZ FELVÉTEL – minden mező kötelező
  if ($action === 'add_device') {
    $data = [
      'vonalkod' => trim($_POST['vonalkod'] ?? ''),
      'gyariszam'=> trim($_POST['gyariszam'] ?? ''),
      'gep_kod'  => trim($_POST['gep_kod'] ?? ''),
      'nyomtato_tipusa' => trim($_POST['nyomtato_tipusa'] ?? ''),
      'toner'    => trim($_POST['toner'] ?? ''),
      'epulet'   => trim($_POST['epulet'] ?? ''),
      'leltarkorzet' => trim($_POST['leltarkorzet'] ?? ''),
      'ip_cim'   => trim($_POST['ip_cim'] ?? ''),
      'szobaszam'=> trim($_POST['szobaszam'] ?? ''),
      'raktaron' => isset($_POST['raktaron']) ? 1 : 0
    ];
    foreach ($data as $k=>$v) {
      if ($k==='raktaron') continue;
      if ($v==='') { $_SESSION['flash']=['msg'=>'Minden mező kötelező a kézi felvételnél.','type'=>'danger']; header('Location: admin.php#manual'); exit; }
    }

    try {
      $st = $pdo->prepare("INSERT INTO eszkozok
        (vonalkod,gyariszam,gep_kod,nyomtato_tipusa,toner,epulet,leltarkorzet,ip_cim,szobaszam,raktaron)
        VALUES (:vonalkod,:gyariszam,:gep_kod,:nyomtato_tipusa,:toner,:epulet,:leltarkorzet,:ip_cim,:szobaszam,:raktaron)");
      $st->execute($data);
      $_SESSION['flash']=['msg'=>'Eszköz felvéve.','type'=>'success']; header('Location: admin.php#devices'); exit;
    } catch (Throwable $e) {
      if (stripos(strtolower($e->getMessage()), 'duplicate') !== false) {
        $_SESSION['flash']=['msg'=>'Már létezik ilyen vonalkód.','type'=>'warning']; header('Location: admin.php#manual'); exit;
      } else {
        error_log('Add device hiba: '.$e->getMessage());
        $_SESSION['flash']=['msg'=>'Váratlan hiba eszköz felvitelekor.','type'=>'danger']; header('Location: admin.php#manual'); exit;
      }
    }
  }

  // 4) ESZKÖZ FRISSÍTÉS (modalból)
  if ($action === 'update_device') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id<=0) { $_SESSION['flash']=['msg'=>'Ismeretlen eszköz.','type'=>'danger']; header('Location: admin.php#devices'); exit; }

    $data = [
      'vonalkod' => trim($_POST['vonalkod'] ?? ''),
      'gyariszam'=> trim($_POST['gyariszam'] ?? ''),
      'gep_kod'  => trim($_POST['gep_kod'] ?? ''),
      'nyomtato_tipusa' => trim($_POST['nyomtato_tipusa'] ?? ''),
      'toner'    => trim($_POST['toner'] ?? ''),
      'epulet'   => trim($_POST['epulet'] ?? ''),
      'leltarkorzet' => trim($_POST['leltarkorzet'] ?? ''),
      'ip_cim'   => trim($_POST['ip_cim'] ?? ''),
      'szobaszam'=> trim($_POST['szobaszam'] ?? ''),
      'raktaron' => isset($_POST['raktaron']) ? 1 : 0,
      'id'       => $id
    ];
    foreach (['vonalkod','gyariszam','gep_kod','nyomtato_tipusa','toner','epulet','leltarkorzet','ip_cim','szobaszam'] as $k){
      if ($data[$k]==='') { $_SESSION['flash']=['msg'=>'Minden mező kötelező szerkesztésnél is.','type'=>'danger']; header('Location: admin.php#devices'); exit; }
    }

    try {
      $sql = "UPDATE eszkozok SET
        vonalkod=:vonalkod, gyariszam=:gyariszam, gep_kod=:gep_kod,
        nyomtato_tipusa=:nyomtato_tipusa, toner=:toner,
        epulet=:epulet, leltarkorzet=:leltarkorzet, ip_cim=:ip_cim, szobaszam=:szobaszam,
        raktaron=:raktaron
        WHERE id=:id";
      $st = $pdo->prepare($sql);
      $st->execute($data);
      $_SESSION['flash']=['msg'=>'Eszköz frissítve.','type'=>'success']; header('Location: admin.php#devices'); exit;
    } catch (Throwable $e) {
      if (stripos(strtolower($e->getMessage()), 'duplicate') !== false) {
        $_SESSION['flash']=['msg'=>'Másik eszköz már használja ezt a vonalkódot.','type'=>'warning']; header('Location: admin.php#devices'); exit;
      } else {
        error_log('Update device hiba: '.$e->getMessage());
        $_SESSION['flash']=['msg'=>'Hiba frissítés közben.','type'=>'danger']; header('Location: admin.php#devices'); exit;
      }
    }
  }

  // 5) ESZKÖZ TÖRLÉS (opcionális)
  if ($action === 'delete_device') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id<=0) { $_SESSION['flash']=['msg'=>'Ismeretlen eszköz.','type'=>'danger']; header('Location: admin.php#devices'); exit; }
    try {
      $st = $pdo->prepare("DELETE FROM eszkozok WHERE id=:id");
      $st->execute([':id'=>$id]);
      $_SESSION['flash']=['msg'=>'Eszköz törölve.','type'=>'success']; header('Location: admin.php#devices'); exit;
    } catch (Throwable $e) {
      error_log('Delete device hiba: '.$e->getMessage());
      $_SESSION['flash']=['msg'=>'Hiba törlés közben.','type'=>'danger']; header('Location: admin.php#devices'); exit;
    }
  }
}

// ===== ADATOK A LISTÁKHOZ =====
$users = $pdo->query("SELECT id, username, role, created_at FROM users ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

// Nyomtatók listája (egyszerű)
$filter = trim($_GET['q'] ?? '');
if ($filter !== '') {
  $st = $pdo->prepare("SELECT * FROM eszkozok
    WHERE vonalkod LIKE :q OR nyomtato_tipusa LIKE :q OR ip_cim LIKE :q OR szobaszam LIKE :q
    ORDER BY id DESC");
  $st->execute([':q'=>'%'.$filter.'%']);
  $devices = $st->fetchAll(PDO::FETCH_ASSOC);
} else {
  $devices = $pdo->query("SELECT * FROM eszkozok ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
}

// ===== HEADER =====
require __DIR__ . '/header.php';

// flash kiírás
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
if ($flash): ?>
  <div id="flash-data" data-message="<?= e($flash['msg']) ?>" data-type="<?= e($flash['type']) ?>"></div>
<?php endif; ?>

<div class="container page-container my-4">
  <h1 class="h3 mb-3">Admin</h1>

  <ul class="nav nav-tabs" id="admintabs" role="tablist">
    <li class="nav-item" role="presentation">
      <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#users" type="button" role="tab">
        <i class="bi bi-people me-1"></i> Felhasználók
      </button>
    </li>
    <li class="nav-item" role="presentation">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#devices" type="button" role="tab">
        <i class="bi bi-printer me-1"></i> Nyomtatók
      </button>
    </li>
    <li class="nav-item" role="presentation">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#import" type="button" role="tab">
        <i class="bi bi-filetype-csv me-1"></i> CSV import
      </button>
    </li>
    <li class="nav-item" role="presentation">
      <button class="nav-link" data-bs-toggle="tab" data-bs-target="#manual" type="button" role="tab">
        <i class="bi bi-plus-square me-1"></i> Kézi felvétel
      </button>
    </li>
  </ul>

  <div class="tab-content border-start border-end border-bottom p-3 rounded-bottom">
    <!-- USERS -->
    <div class="tab-pane fade show active" id="users" role="tabpanel">
      <div class="row g-4">
        <div class="col-12 col-lg-6">
          <h2 class="h5">Új felhasználó</h2>
          <form method="post" class="card card-modern">
            <div class="card-body">
              <input type="hidden" name="action" value="create_user">
              <div class="mb-3">
                <label class="form-label">Felhasználónév</label>
                <input name="username" class="form-control" required>
              </div>
              <div class="mb-3">
                <label class="form-label">Jelszó</label>
                <input type="password" name="password" class="form-control" required>
              </div>
              <div class="mb-3">
                <label class="form-label">Jelszó újra</label>
                <input type="password" name="password2" class="form-control" required>
              </div>
              <div class="mb-3">
                <label class="form-label">Szerep</label>
                <select name="role" class="form-select">
                  <option value="user">user</option>
                  <option value="admin">admin</option>
                </select>
              </div>
              <button class="btn btn-primary w-100"><i class="bi bi-person-plus me-1"></i> Létrehozás</button>
            </div>
          </form>
        </div>

        <div class="col-12 col-lg-6">
          <h2 class="h5">Felhasználók</h2>
          <div class="table-responsive">
            <table class="table table-sm align-middle">
              <thead>
                <tr><th>#</th><th>Felhasználó</th><th>Szerep</th><th>Létrehozva</th></tr>
              </thead>
              <tbody>
                <?php foreach($users as $u): ?>
                  <tr>
                    <td><?= (int)$u['id'] ?></td>
                    <td><?= e($u['username']) ?></td>
                    <td><span class="badge <?= $u['role']==='admin'?'bg-danger':'bg-secondary' ?>"><?= e($u['role']) ?></span></td>
                    <td class="text-muted small"><?= e($u['created_at']) ?></td>
                  </tr>
                <?php endforeach; if(!$users): ?>
                  <tr><td colspan="4" class="text-center text-muted">Nincs felhasználó.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>

    <!-- DEVICES -->
    <div class="tab-pane fade" id="devices" role="tabpanel">
      <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
        <h2 class="h5 mb-0">Nyomtatók</h2>
        <form class="d-flex gap-2" method="get" action="admin.php#devices">
          <input type="text" name="q" value="<?= e($filter) ?>" placeholder="Keresés: vonalkód, típus, IP, szoba…" class="form-control">
          <button class="btn btn-outline-secondary">Keresés</button>
        </form>
      </div>

      <div class="table-responsive">
        <table class="table table-hover align-middle">
          <thead class="text-nowrap">
            <tr>
              <th>#</th><th>Vonalkód</th><th>Típus</th><th>Toner</th><th>IP</th><th>Szoba</th><th>Raktáron</th><th class="text-end">Művelet</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($devices): foreach ($devices as $d): ?>
              <tr>
                <td><?= (int)$d['id'] ?></td>
                <td><strong><?= e($d['vonalkod']) ?></strong></td>
                <td><?= e($d['nyomtato_tipusa']) ?></td>
                <td><span class="badge-soft"><?= e($d['toner']) ?></span></td>
                <td><?= e($d['ip_cim']) ?></td>
                <td><?= e($d['szobaszam']) ?></td>
                <td><?= (int)$d['raktaron'] ? '<span class="badge bg-success">igen</span>' : '<span class="badge bg-secondary">nem</span>' ?></td>
                <td class="text-end">
                  <button
                    class="btn btn-sm btn-primary"
                    data-bs-toggle="modal"
                    data-bs-target="#editModal"
                    data-id="<?= (int)$d['id'] ?>"
                    data-vonalkod="<?= e($d['vonalkod']) ?>"
                    data-gyariszam="<?= e($d['gyariszam']) ?>"
                    data-gep_kod="<?= e($d['gep_kod']) ?>"
                    data-tipus="<?= e($d['nyomtato_tipusa']) ?>"
                    data-toner="<?= e($d['toner']) ?>"
                    data-epulet="<?= e($d['epulet']) ?>"
                    data-leltarkorzet="<?= e($d['leltarkorzet']) ?>"
                    data-ip="<?= e($d['ip_cim']) ?>"
                    data-szoba="<?= e($d['szobaszam']) ?>"
                    data-raktaron="<?= (int)$d['raktaron'] ?>"
                  ><i class="bi bi-pencil-square me-1"></i> Szerkesztés</button>

                  <form method="post" class="d-inline" onsubmit="return confirm('Biztosan törlöd?');">
                    <input type="hidden" name="action" value="delete_device">
                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                    <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                  </form>
                </td>
              </tr>
            <?php endforeach; else: ?>
              <tr><td colspan="8" class="text-center text-muted py-4">Nincs nyomtató.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- CSV IMPORT -->
    <div class="tab-pane fade" id="import" role="tabpanel">
      <h2 class="h5">Nyomtatók importálása CSV/TXT fájlból</h2>
      <form method="post" enctype="multipart/form-data" class="card card-modern">
        <div class="card-body">
          <input type="hidden" name="action" value="import_csv">
          <div class="mb-3">
            <label class="form-label">Fájl</label>
            <input type="file" name="csvfile" class="form-control" accept=".csv,.txt" required>
            <div class="form-text">
              A fejléc neveit rugalmasan felismerjük (pl. „Gépkód”, „gepkod”, „Gép kód” ⇒ <code>gep_kod</code>).
              Elválasztó lehet vessző / pontosvessző / tab.
            </div>
          </div>

          <!-- Választható oszlopok -->
          <div class="mb-3">
            <label class="form-label">Mely oszlopokat várod a CSV-ben?</label>
            <div class="row row-cols-2 row-cols-md-3 g-2">
              <div class="col"><div class="form-check">
                <input class="form-check-input" type="checkbox" name="cols[]" value="vonalkod" id="col_vonalkod" checked>
                <label class="form-check-label" for="col_vonalkod">Vonalkód</label>
              </div></div>
              <div class="col"><div class="form-check">
                <input class="form-check-input" type="checkbox" name="cols[]" value="gyariszam" id="col_gyariszam" checked>
                <label class="form-check-label" for="col_gyariszam">Gyáriszám</label>
              </div></div>
              <div class="col"><div class="form-check">
                <input class="form-check-input" type="checkbox" name="cols[]" value="nyomtato_tipusa" id="col_tipus" checked>
                <label class="form-check-label" for="col_tipus">Típus</label>
              </div></div>
              <div class="col"><div class="form-check">
                <input class="form-check-input" type="checkbox" name="cols[]" value="toner" id="col_toner" checked>
                <label class="form-check-label" for="col_toner">Toner</label>
              </div></div>
              <div class="col"><div class="form-check">
                <input class="form-check-input" type="checkbox" name="cols[]" value="leltarkorzet" id="col_leltar" checked>
                <label class="form-check-label" for="col_leltar">Leltárkörzet</label>
              </div></div>
              <div class="col"><div class="form-check">
                <input class="form-check-input" type="checkbox" name="cols[]" value="epulet" id="col_epulet" checked>
                <label class="form-check-label" for="col_epulet">Épület</label>
              </div></div>
              <div class="col"><div class="form-check">
                <input class="form-check-input" type="checkbox" name="cols[]" value="szobaszam" id="col_szoba" checked>
                <label class="form-check-label" for="col_szoba">Szobaszám</label>
              </div></div>
              <div class="col"><div class="form-check">
                <input class="form-check-input" type="checkbox" name="cols[]" value="ip_cim" id="col_ip" checked>
                <label class="form-check-label" for="col_ip">IP cím</label>
              </div></div>
              <div class="col"><div class="form-check">
                <input class="form-check-input" type="checkbox" name="cols[]" value="gep_kod" id="col_gepkod">
                <label class="form-check-label" for="col_gepkod">Gépkód</label>
              </div></div>
            </div>
          </div>

          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="strict" name="strict_headers">
            <label class="form-check-label" for="strict">
              Szigorú mód: a kipipált oszlopoknak kötelezően szerepelniük kell a CSV fejlécben
            </label>
          </div>

          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" id="upd" name="update_existing" checked>
            <label class="form-check-label" for="upd">Meglévők frissítése (UPSERT)</label>
          </div>

          <button class="btn btn-primary"><i class="bi bi-upload me-1"></i> Importálás</button>
        </div>
      </form>
    </div>

    <!-- KÉZI FELVÉTEL (minden kötelező) -->
    <div class="tab-pane fade" id="manual" role="tabpanel">
      <h2 class="h5">Nyomtató kézi felvétele</h2>
      <form method="post" class="card card-modern">
        <div class="card-body">
          <input type="hidden" name="action" value="add_device">
          <div class="row g-3">
            <div class="col-md-4">
              <label class="form-label">Vonalkód *</label>
              <input name="vonalkod" class="form-control" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Gyáriszám *</label>
              <input name="gyariszam" class="form-control" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Gépkód *</label>
              <input name="gep_kod" class="form-control" required>
            </div>

            <div class="col-md-6">
              <label class="form-label">Nyomtató típusa *</label>
              <input name="nyomtato_tipusa" class="form-control" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Toner *</label>
              <input name="toner" class="form-control" required>
            </div>

            <div class="col-md-4">
              <label class="form-label">Épület *</label>
              <input name="epulet" class="form-control" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">Leltárkörzet *</label>
              <input name="leltarkorzet" class="form-control" required>
            </div>
            <div class="col-md-4">
              <label class="form-label">IP cím *</label>
              <input name="ip_cim" class="form-control" required>
            </div>

            <div class="col-md-6">
              <label class="form-label">Szobaszám *</label>
              <input name="szobaszam" class="form-control" required>
            </div>
            <div class="col-md-6 d-flex align-items-center">
              <div class="form-check mt-4">
                <input class="form-check-input" type="checkbox" id="rkt" name="raktaron" checked>
                <label class="form-check-label" for="rkt">Raktáron</label>
              </div>
            </div>
          </div>

          <div class="mt-3">
            <button class="btn btn-success"><i class="bi bi-plus-circle me-1"></i> Hozzáadás</button>
          </div>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ===== Szerkesztő modal ===== -->
<div class="modal fade" id="editModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <form method="post" class="modal-content">
      <input type="hidden" name="action" value="update_device">
      <input type="hidden" name="id" id="edit-id">
      <div class="modal-header">
        <h5 class="modal-title"><i class="bi bi-pencil-square me-2"></i>Nyomtató szerkesztése</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Bezárás"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label">Vonalkód *</label>
            <input id="edit-vonalkod" name="vonalkod" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Gyáriszám *</label>
            <input id="edit-gyariszam" name="gyariszam" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Gépkód *</label>
            <input id="edit-gep_kod" name="gep_kod" class="form-control" required>
          </div>

          <div class="col-md-6">
            <label class="form-label">Nyomtató típusa *</label>
            <input id="edit-tipus" name="nyomtato_tipusa" class="form-control" required>
          </div>
          <div class="col-md-6">
            <label class="form-label">Toner *</label>
            <input id="edit-toner" name="toner" class="form-control" required>
          </div>

          <div class="col-md-4">
            <label class="form-label">Épület *</label>
            <input id="edit-epulet" name="epulet" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">Leltárkörzet *</label>
            <input id="edit-leltarkorzet" name="leltarkorzet" class="form-control" required>
          </div>
          <div class="col-md-4">
            <label class="form-label">IP cím *</label>
            <input id="edit-ip" name="ip_cim" class="form-control" required>
          </div>

          <div class="col-md-6">
            <label class="form-label">Szobaszám *</label>
            <input id="edit-szoba" name="szobaszam" class="form-control" required>
          </div>
          <div class="col-md-6 d-flex align-items-center">
            <div class="form-check mt-4">
              <input class="form-check-input" type="checkbox" id="edit-raktaron" name="raktaron">
              <label class="form-check-label" for="edit-raktaron">Raktáron</label>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button class="btn btn-primary"><i class="bi bi-save me-1"></i> Mentés</button>
      </div>
    </form>
  </div>
</div>

<script>
// Modal feltöltése a sorból
document.addEventListener('shown.bs.modal', function(e){
  const m = e.target;
  if (m.id !== 'editModal') return;
  const btn = e.relatedTarget;
  if (!btn) return;
  const d = btn.dataset;
  m.querySelector('#edit-id').value           = d.id || '';
  m.querySelector('#edit-vonalkod').value     = d.vonalkod || '';
  m.querySelector('#edit-gyariszam').value    = d.gyariszam || '';
  m.querySelector('#edit-gep_kod').value      = d.gep_kod || '';
  m.querySelector('#edit-tipus').value        = d.tipus || '';
  m.querySelector('#edit-toner').value        = d.toner || '';
  m.querySelector('#edit-epulet').value       = d.epulet || '';
  m.querySelector('#edit-leltarkorzet').value = d.leltarkorzet || '';
  m.querySelector('#edit-ip').value           = d.ip || '';
  m.querySelector('#edit-szoba').value        = d.szoba || '';
  m.querySelector('#edit-raktaron').checked   = (d.raktaron === '1');
});
</script>

<?php require __DIR__ . '/footer.php'; ?>
