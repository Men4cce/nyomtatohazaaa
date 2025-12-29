<?php
// ===== csak bejelentkezve =====
require __DIR__ . '/authenticator/auth.php';

// ===== SESSION + DB =====
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
require __DIR__ . '/db.php';
try { $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); } catch(Throwable $e){}

// ===== Beállítások: export fájlok helye =====
$SOURCE_DIR = __DIR__ . '/printer_exports';
$ALLOW_EXTS = ['txt','csv'];

// ===== Helper-ek =====
function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function find_latest_file(string $dir, array $exts): ?string {
  if (!is_dir($dir)) return null;
  $files = [];
  foreach ($exts as $ext) {
    foreach (glob(rtrim($dir,'/\\') . '/*.' . $ext) as $p) {
      $files[] = ['p'=>$p, 't'=> @filemtime($p) ?: 0];
    }
  }
  if (!$files) return null;
  usort($files, fn($a,$b)=> $b['t'] <=> $a['t']);
  return $files[0]['p'];
}
function detect_delimiter(string $line): string {
  $c = substr_count($line, ',');
  $s = substr_count($line, ';');
  $t = substr_count($line, "\t");
  $max = max($c,$s,$t);
  return $max===$s ? ';' : ($max===$t ? "\t" : ',');
}
function parse_csv_with_header(string $file): array {
  $fh = @fopen($file,'r');
  if (!$fh) return [];
  $first = fgets($fh);
  if ($first===false){ fclose($fh); return []; }
  $delim = detect_delimiter($first);
  rewind($fh);
  $header = fgetcsv($fh, 0, $delim);
  if (!$header){ fclose($fh); return []; }
  $header = array_map(fn($h)=> preg_replace('/^"(.*)"$/','$1', trim((string)$h)), $header);

  $rows=[];
  while(($row=fgetcsv($fh,0,$delim))!==false){
    if (count($row) < count($header)) $row = array_pad($row, count($header), '');
    $assoc=[];
    foreach($header as $i=>$name){
      $v = $row[$i] ?? '';
      if (is_string($v)) $v = preg_replace('/^"(.*)"$/','$1',$v);
      $assoc[$name] = $v;
    }
    if (implode('', $assoc) === '') continue;
    $rows[] = $assoc;
  }
  fclose($fh);
  return $rows;
}
function parse_pct($v): ?int {
  if ($v === null || $v === '') return null;
  if (preg_match('/(\d+)/', (string)$v, $m)) return max(0, min(100, (int)$m[1]));
  return null;
}

// ===== Táblák biztosítása =====
try {
  $pdo->exec("
    CREATE TABLE IF NOT EXISTS rendelesek (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      eszkoz_id INT UNSIGNED NOT NULL,
      vonalkod VARCHAR(64) NOT NULL,
      nyomtato_tipusa VARCHAR(128) NOT NULL,
      toner VARCHAR(128) NOT NULL,
      statusz ENUM('Rendelve','Megjött') NOT NULL DEFAULT 'Rendelve',
      rendeles_dt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      megerkezes_dt DATETIME NULL,
      INDEX (eszkoz_id), INDEX (statusz), INDEX (rendeles_dt)
    ) ENGINE=InnoDB
  ");
} catch (Throwable $e) {
  error_log('rendelesek tabla letrehozas hiba: '.$e->getMessage());
}

// ====== SZŰRŐ PARAMÉTEREK (GET) ======
$min = isset($_GET['min']) ? max(0, min(100, (int)$_GET['min'])) : 20; // „low” küszöb
$rawExcludeTypes = trim($_GET['exclude_types'] ?? '');
$excludeTypes = array_values(array_filter(array_map('trim', explode(',', $rawExcludeTypes))));
$excludeTypesLower = array_map(fn($s)=> mb_strtolower($s, 'UTF-8'), $excludeTypes);

$hideBelow = isset($_GET['hide_below']) ? (int)!!$_GET['hide_below'] : 0; // táblában rejtse a low-kat
$emailExcludeBelow = isset($_GET['email_exclude_below']) && $_GET['email_exclude_below'] !== ''
  ? max(0, min(100, (int)$_GET['email_exclude_below'])) : 0; // e-mailből dobja ki a túl alacsonyakat

// ===== Beolvasás az exportból =====
$latest = find_latest_file($SOURCE_DIR, $ALLOW_EXTS);
$data = $latest ? parse_csv_with_header($latest) : [];

// Új oszlopnevek + visszafelé kompatibilitás → normalizált $items
$items = [];
foreach ($data as $r) {
  $mac  = $r['MacAddress']   ?? $r['MacAddres']   ?? '';
  $ip   = $r['IPv4Address']  ?? $r['IPv4Addres']  ?? '';
  $sn   = $r['SerialNumber'] ?? $r['Serial']      ?? '';
  $name = $r['DisplayName']  ?? $r['Name']        ?? '';
  $pc   = $r['PageCount']    ?? '';
  $host = $r['SystemName']   ?? $r['Host']        ?? '';
  $scan = $r['ScanUsage']    ?? '';

  $black   = $r['Supplies.All.Black']   ?? null;
  $cyan    = $r['Supplies.All.Cyan']    ?? null;
  $magenta = $r['Supplies.All.Magenta'] ?? null;
  $yellow  = $r['Supplies.All.Yellow']  ?? null;

  $items[] = [
    'Mac'        => $mac,
    'Serial'     => $sn,
    'Name'       => $name,
    'IP'         => $ip,
    'Host'       => $host,
    'ScanUsage'  => $scan,
    'PageCount'  => $pc,
    'BlackPct'   => parse_pct($black),
    'CyanPct'    => parse_pct($cyan),
    'MagentaPct' => parse_pct($magenta),
    'YellowPct'  => parse_pct($yellow),
  ];
}

// ====== KÖZÖS SZŰRÉS: kizárt típusok ======
$items = array_values(array_filter($items, function($it) use ($excludeTypesLower){
  if (!$excludeTypesLower) return true;
  $t = mb_strtolower((string)($it['Name'] ?? ''), 'UTF-8');
  foreach ($excludeTypesLower as $needle) {
    if ($needle !== '' && mb_strpos($t, $needle) !== false) {
      return false; // kizárjuk
    }
  }
  return true;
}));

// ===== Segéd: bármelyik szín low-e egy küszöb alatt =====
$anyBelow = function(array $it, int $threshold): bool {
  foreach (['BlackPct','CyanPct','MagentaPct','YellowPct'] as $k) {
    if ($it[$k] !== null && $it[$k] < $threshold) return true;
  }
  return false;
};

// ===== Alacsony szintűek listája (bármelyik szín < min) – rendeléshez és jelöléshez =====
$low = array_values(array_filter($items, fn($it) => $anyBelow($it, $min)));

// ===== Táblához: ha kérted, rejtsük el a low sorokat =====
$itemsForTable = $items;
if ($hideBelow) {
  $itemsForTable = array_values(array_filter($itemsForTable, fn($it) => !$anyBelow($it, $min)));
}

// ===== Segédfüggvény: eszköz keresése a DB-ben IP/SN alapján =====
function find_eszkoz_by_ip_or_sn(PDO $pdo, string $ip, string $sn): ?array {
  $ip = trim($ip); $sn = trim($sn);

  if ($ip !== '') {
    $st = $pdo->prepare("SELECT * FROM eszkozok WHERE ip_cim = :ip LIMIT 1");
    $st->execute([':ip' => $ip]);
    $e = $st->fetch(PDO::FETCH_ASSOC);
    if ($e) return $e;
  }
  if ($sn !== '') {
    $st = $pdo->prepare("SELECT * FROM eszkozok WHERE gyariszam = :sn LIMIT 1");
    $st->execute([':sn' => $sn]);
    $e = $st->fetch(PDO::FETCH_ASSOC);
    if ($e) return $e;
  }
  return null;
}

// ====== BULK RENDELÉS a küszöb alattiakra ======
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action'] ?? '') === 'bulk_order_low') {
  $ordered = 0; $skipped_exists = 0; $skipped_notfound = 0;

  // e-mail sorokhoz gyűjtő (már a típus-kizárást tartalmazó $low-ból dolgozunk)
  $lines = [];

  // E-mailbe is alkalmazzuk az "e-mail alsó kizáró küszöböt"
  $lowForEmail = array_values(array_filter($low, function($it) use ($emailExcludeBelow){
    if ($emailExcludeBelow <= 0) return true;
    // Ha bármelyik szín a megadott alsó küszöb ALATT van, E-MAILBŐL kihagyjuk
    foreach (['BlackPct','CyanPct','MagentaPct','YellowPct'] as $k) {
      if ($it[$k] !== null && $it[$k] < $emailExcludeBelow) return false;
    }
    return true;
  }));

  foreach ($lowForEmail as $it) {
    $eszkoz = find_eszkoz_by_ip_or_sn($pdo, $it['IP'], $it['Serial']);

    if ($eszkoz) {
      // Van már nyitott (Rendelve) rendelés?
      $chk = $pdo->prepare("SELECT id FROM rendelesek WHERE eszkoz_id = :id AND statusz = 'Rendelve' LIMIT 1");
      $chk->execute([':id' => $eszkoz['id']]);

      if ($chk->fetch()) {
        $skipped_exists++;
      } else {
        // Új rendelés
        $ins = $pdo->prepare("
          INSERT INTO rendelesek (eszkoz_id, vonalkod, nyomtato_tipusa, toner, statusz)
          VALUES (:id, :vonalkod, :tipus, :toner, 'Rendelve')
        ");
        $ins->execute([
          ':id'       => $eszkoz['id'],
          ':vonalkod' => $eszkoz['vonalkod'] ?? '',
          ':tipus'    => $eszkoz['nyomtato_tipusa'] ?? ($it['Name'] ?: ''),
          ':toner'    => $eszkoz['toner'] ?? '-'
        ]);
        $ordered++;
      }

      // Email blokk – DB adatok + export PageCount
      $lines[] =
        "Szoba: "      . ($eszkoz['szobaszam'] ?? '-') . "\r\n" .
        "Megnevezés: " . (($eszkoz['nyomtato_tipusa'] ?? '') ?: ($it['Name'] ?: '-')) . "\r\n" .
        "Vonalkód: "   . ($eszkoz['vonalkod'] ?? '-') . "\r\n" .
        "Gyáriszám: "  . (($eszkoz['gyariszam'] ?? '') ?: ($it['Serial'] ?: '-')) . "\r\n" .
        "Gépkód: "     . ($eszkoz['gep_kod'] ?? '-') . "\r\n" .
        "Igényelt toner típusa: " . ($eszkoz['toner'] ?? '-') . "\r\n" .
        "Oldalszámláló (PageCount): " . (($it['PageCount'] ?? '') === '' ? 'n/a' : $it['PageCount']) . "\r\n" .
        "IP: " . (($eszkoz['ip_cim'] ?? '') ?: ($it['IP'] ?: '-')) . "\r\n" .
        "----------------------------------------\r\n";

    } else {
      // Nincs DB-match – nem szúrunk, de e-mail blokk megy
      $skipped_notfound++;
      $lines[] =
        "Szoba: -\r\n" .
        "Megnevezés: " . ($it['Name'] ?: '-') . "\r\n" .
        "Vonalkód: -\r\n" .
        "Gyáriszám: " . ($it['Serial'] ?: '-') . "\r\n" .
        "Gépkód: -\r\n" .
        "Igényelt toner típusa: -\r\n" .
        "Oldalszámláló (PageCount): " . (($it['PageCount'] ?? '') === '' ? 'n/a' : $it['PageCount']) . "\r\n" .
        "IP: " . ($it['IP'] ?: '-') . "\r\n" .
        "MEGJEGYZÉS: Nem találtam egyező eszközt az adatbázisban.\r\n" .
        "----------------------------------------\r\n";
    }
  }

  // --- mailto draft, ha van mit küldeni ---
  if (!empty($lowForEmail)) {
    $orderMsg =
      "Helyszín: Fővárosi Törvényszék\r\n" .
      "Cím: Fővárosi Törvényszék, Markó utca 27.\r\n\r\n" .
      implode("", $lines) .
      "\r\nKapcsolattartó neve: Németh István\r\n" .
      "Kapcsolattartó telefonszáma: +36 30 397 4511\r\n";

    $mailtoTo      = "beszerzes@ceg.hu";
    $mailtoSubject = "Fővárosi Törvényszék Toner igénylés";

    // Címzett NEM kódolva, paraméterek IGEN, CRLF biztosítva
    $mailtoUrl = "mailto:" . $mailtoTo
              . "?subject=" . rawurlencode($mailtoSubject)
              . "&body="    . rawurlencode($orderMsg);

    // biztonsági hosszlimit (opcionális)
    if (strlen($mailtoUrl) > 1800) $mailtoUrl = substr($mailtoUrl, 0, 1800);

    $_SESSION['mailto_url'] = $mailtoUrl;
  }

  // Flash összegzés
  $msg = "Rendelés kész: új rendelések: {$ordered}, már létezett: {$skipped_exists}, nem talált eszköz: {$skipped_notfound}.";
  $_SESSION['flash'] = ['msg'=>$msg,'type'=> $ordered>0 ? 'success' : 'warning'];
  // vissza a szűrőkkel
  $qs = http_build_query([
    'min'=>$min,
    'exclude_types'=>$rawExcludeTypes,
    'hide_below'=>$hideBelow,
    'email_exclude_below'=>$emailExcludeBelow
  ]);
  header("Location: status.php?".$qs);
  exit;
}

// ===== Mail draft a lista megtekintéséhez (nem a rendeléshez, csak preview) =====
$mailLines = [];
$mailLines[] = "Alacsony toner szintű nyomtatók (küszöb: {$min}%)";
$mailLines[] = "Export fájl: " . ($latest ? basename($latest) : 'nincs');
$mailLines[] = "";
foreach ($low as $it) {
  $fmt = fn($v) => ($v === null ? 'n/a' : $v.'%');
  $mailLines[] = sprintf(
    "- %s | IP: %s | SN: %s | Black: %s | Cyan: %s | Magenta: %s | Yellow: %s | PageCount: %s",
    $it['Name'] ?: 'névtelen',
    $it['IP']   ?: '-',
    $it['Serial'] ?: '-',
    $fmt($it['BlackPct']), $fmt($it['CyanPct']), $fmt($it['MagentaPct']), $fmt($it['YellowPct']),
    $it['PageCount'] ?: 'n/a'
  );
}
$previewBody = implode("\r\n", $mailLines);
$mailtoPreview = "mailto:beszerzes@ceg.hu"
               . "?subject=" . rawurlencode("Fővárosi Törvényszék Toner igénylés - előnézet")
               . "&body="    . rawurlencode($previewBody);

// ===== Header =====
require __DIR__ . '/header.php';


// ===== Flash (Toast) =====
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
if ($flash): ?>
  <div id="flash-data" data-message="<?= e($flash['msg']) ?>" data-type="<?= e($flash['type']) ?>"></div>
<?php endif; ?>

<div class="container page-container my-4">
  <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <h1 class="h3 mb-2"><i class="bi bi-activity me-2"></i>Státusz</h1>

    <form class="row gy-2 gx-3 align-items-end filter-bar" method="get" action="status.php">
  <div class="col-auto">
    <label class="form-label mb-0">Százalék (%):</label>
    <input type="number" min="0" max="100" name="min"
           value="<?= e($min) ?>" class="form-control" style="width:110px">
  </div>

  <div class="col-md-5 col-lg-6">
    <label class="form-label mb-0">Kizárt típusok (vesszővel):</label>
    <input type="text" name="exclude_types" value="<?= e($rawExcludeTypes) ?>"
           class="form-control" placeholder="pl. HP LaserJet, Canon IR 2520">
    <div class="form-text">Részszavas egyezés is működik (kis/nagybetű mindegy).</div>
  </div>

  <div class="col-auto align-self-end">
    <div class="form-check mb-1">
      <input class="form-check-input" type="checkbox" id="hide_below"
             name="hide_below" value="1" <?= $hideBelow ? 'checked' : '' ?>>
      <label class="form-check-label" for="hide_below">Rejtsd el a táblában a küszöb alattiakat</label>
    </div>
  </div>

  <div class="col-auto">
    <button class="btn btn-outline-secondary">
      <i class="bi bi-filter me-1"></i> Szűrés
    </button>
  </div>
</form>

  <div class="card card-modern mb-3">
    <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
      <div class="text-muted small">
        Fájl: <strong><?= e($latest ? basename($latest) : 'nincs') ?></strong>
      </div>
      <div class="d-flex align-items-center gap-2">
        <?php if ($low): ?>
          <span class="badge bg-danger rounded-pill px-3 py-2">Alacsony: <?= count($low) ?></span>
          <form method="post" class="d-inline">
            <input type="hidden" name="action" value="bulk_order_low">
            <input type="hidden" name="min" value="<?= (int)$min ?>">
            <input type="hidden" name="exclude_types" value="<?= e($rawExcludeTypes) ?>">
            <input type="hidden" name="hide_below" value="<?= (int)$hideBelow ?>">
            <input type="hidden" name="email_exclude_below" value="<?= (int)$emailExcludeBelow ?>">
            <button class="btn btn-primary">
              <i class="bi bi-cart-check me-1"></i> Rendelés a &lt; <?= e($min) ?>%-osokra
            </button>
          </form>
          
        <?php else: ?>
          <span class="badge bg-success rounded-pill px-3 py-2">Minden oké</span>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="card card-modern">
    <div class="card-body">
      <div class="table-responsive">
        <table class="table table-hover align-middle table-modern">
          <thead class="text-nowrap">
            <tr>
              <th>Név</th>
              <th>IP</th>
              <th>SN</th>
              <th>PageCount</th>
              <th>Black %</th>
              <th>Cyan %</th>
              <th>Magenta %</th>
              <th>Yellow %</th>
            </tr>
          </thead>
          <tbody>
            <?php if ($itemsForTable): foreach ($itemsForTable as $it):
              $isLowB = ($it['BlackPct']   !== null && $it['BlackPct']   < $min);
              $isLowC = ($it['CyanPct']    !== null && $it['CyanPct']    < $min);
              $isLowM = ($it['MagentaPct'] !== null && $it['MagentaPct'] < $min);
              $isLowY = ($it['YellowPct']  !== null && $it['YellowPct']  < $min);
              $rowLow = ($isLowB || $isLowC || $isLowM || $isLowY);
            ?>
              <tr class="<?= $rowLow ? 'tr-low' : '' ?>">
                <td><strong><?= e($it['Name'] ?: '-') ?></strong></td>
                <td><?= e($it['IP'] ?: '-') ?></td>
                <td><?= e($it['Serial'] ?: '-') ?></td>
                <td><?= e($it['PageCount'] ?: '-') ?></td>

                <td>
                  <?php if ($it['BlackPct'] === null): ?>
                  <span class="pill pill-na">n/a</span>
                  <?php else: ?>
                    <span class="pill <?= $isLowB ? 'pill-low' : 'pill-ok' ?>"><?= (int)$it['BlackPct'] ?>%</span>
                  <?php endif; ?>
                </td>

                <td>
                  <?php if ($it['CyanPct'] === null): ?>
                   <span class="pill pill-na">n/a</span>
                  <?php else: ?>
                    <span class="pill <?= $isLowC ? 'pill-low' : 'pill-ok' ?>"><?= (int)$it['CyanPct'] ?>%</span>
                  <?php endif; ?>
                </td>

                <td>
                  <?php if ($it['MagentaPct'] === null): ?>
                    <span class="pill pill-na">n/a</span>
                  <?php else: ?>
                    <span class="pill <?= $isLowM ? 'pill-low' : 'pill-ok' ?>"><?= (int)$it['MagentaPct'] ?>%</span>
                  <?php endif; ?>
                </td>

                <td>
                  <?php if ($it['YellowPct'] === null): ?>
                    <span class="pill pill-na">n/a</span>
                  <?php else: ?>
                    <span class="pill <?= $isLowY ? 'pill-low' : 'pill-ok' ?>"><?= (int)$it['YellowPct'] ?>%</span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; else: ?>
              <tr><td colspan="8" class="text-center text-muted py-4">Nincs megjeleníthető adat.</td></tr>
            <?php endif; ?>
          </tbody>
        </table>
      </div>

    </div>
  </div>
</div>

<?php if (!empty($_SESSION['mailto_url'])):
  $mailto = $_SESSION['mailto_url']; unset($_SESSION['mailto_url']); ?>
  <script>
    window.addEventListener('load', function(){
      // Automatikus megnyitás
      const a = document.createElement('a');
      a.href = <?= json_encode($mailto, JSON_UNESCAPED_SLASHES) ?>;
      a.style.display = 'none';
      document.body.appendChild(a);
      a.click();
      setTimeout(()=>a.remove(), 1000);
    });
    // Fallback gomb
    document.addEventListener('DOMContentLoaded', function(){
      const wrap = document.createElement('div');
      wrap.className = 'position-fixed bottom-0 end-0 p-3';
      wrap.innerHTML = `<a class="btn btn-sm btn-outline-primary" href="<?= e($mailto) ?>">
        ✉️ Levél megnyitása
      </a>`;
      document.body.appendChild(wrap);
    });
  </script>
<?php endif; ?>

<?php require __DIR__ . '/footer.php'; ?>
