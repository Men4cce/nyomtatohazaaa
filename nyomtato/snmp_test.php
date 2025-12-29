
<?php


function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
$err = null; $data = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $ip = trim($_POST['ip'] ?? '');
  $community = trim($_POST['community'] ?? 'public');

  if ($ip === '') {
    $err = 'Add meg az IP címet.';
  } elseif (!function_exists('snmpget') || !function_exists('snmprealwalk')) {
    $err = 'A PHP SNMP kiterjesztés nincs engedélyezve. Engedélyezd a php.ini-ben: extension=snmp, majd indítsd újra az Apache-ot.';
  } else {
    $timeout = 2000000; // 2s
    $retries = 2;
    snmp_set_valueretrieval(SNMP_VALUE_PLAIN);

   
    $model = null;
    try {
      $model = @snmpget($ip, $community, '1.3.6.1.2.1.1.1.0', $timeout, $retries);
      if (is_string($model)) { $model = trim($model, '"'); } else { $model = null; }
    } catch (Throwable $e) {}

  
    $OID = [
      'MaxCapacity'   => '1.3.6.1.2.1.43.11.1.1.8.1',
      'Level'         => '1.3.6.1.2.1.43.11.1.1.9.1',
      'TypeOrDesc'    => '1.3.6.1.2.1.43.11.1.1.6.1', 
      'ColorantName'  => '1.3.6.1.2.1.43.12.1.1.4.1', 
    ];

    $walks = [];
    foreach ($OID as $k => $base) {
      $walks[$k] = @snmprealwalk($ip, $community, $base, $timeout, $retries) ?: [];
    }

   
    $parseIndex2 = function(string $oidBase, string $fullOid) : ?string {
     
      if (strpos($fullOid, $oidBase . '.') !== false) {
        $tail = substr($fullOid, strlen($oidBase) + 1); // +1 a pont miatt
      } else {
        // fallback: fogjuk az utolsó két számot
        if (preg_match('~(\d+)\.(\d+)$~', $fullOid, $m)) {
          return $m[1].'.'.$m[2];
        }
        return null;
      }
  
      if (preg_match('~(\d+)\.(\d+)$~', $tail, $m)) {
        return $m[1].'.'.$m[2];
      }
      return null;
    };

    // Értékek összegyűjtése kétindex szerint
    $rowsByIdx = [];

    // Max / Level (számok)
    foreach (['MaxCapacity','Level'] as $k) {
      foreach ($walks[$k] as $oid => $val) {
        $idx2 = $parseIndex2($OID[$k], $oid);
        if (!$idx2) continue;
        $rowsByIdx[$idx2] = $rowsByIdx[$idx2] ?? ['idx'=>$idx2];
        $rowsByIdx[$idx2][$k] = is_numeric($val) ? (int)$val : null;
      }
    }

    // TypeOrDesc (gyártófüggő: lehet int enum VAGY text "Canon C-EXV 53 Black")
    foreach ($walks['TypeOrDesc'] as $oid => $val) {
      $idx2 = $parseIndex2($OID['TypeOrDesc'], $oid);
      if (!$idx2) continue;
      $rowsByIdx[$idx2] = $rowsByIdx[$idx2] ?? ['idx'=>$idx2];
      // Ha numerikus, próbáljunk enumot; ha szöveg, tartsuk meg szövegként
      if (is_numeric($val)) {
        $enum = (int)$val;
        $map = [3=>'Toner',4=>'Ink',8=>'WasteToner',14=>'Fuser',16=>'OPC'];
        $rowsByIdx[$idx2]['Type'] = $map[$enum] ?? ('type:'.$enum);
      } else {
        $rowsByIdx[$idx2]['Desc'] = trim((string)$val, '"');
      }
    }

   
    $colorNames = [];
    foreach ($walks['ColorantName'] as $oid => $val) {
      // vegyük a "name" értékeket sorban
      $name = is_string($val) ? trim($val, '"') : (string)$val;
      $colorNames[] = $name;
    }

   
    $rows = [];
    foreach ($rowsByIdx as $idx2 => $info) {
      $max   = $info['MaxCapacity'] ?? null;
      $level = $info['Level'] ?? null;
      $type  = $info['Type'] ?? null;
      $desc  = $info['Desc'] ?? null;

      
      $percent = null;
      if ($level !== null) {
        if ($level >= 0 && $level <= 100 && (!isset($max) || $max <= 0)) {
          $percent = (float)$level;
        } elseif ($max !== null && $max > 0 && $level >= 0) {
          $percent = ($level / $max) * 100.0;
        } else {
          $percent = null; // -1/-2 → ismeretlen
        }
      }

      // Címke
      $label = $desc ?: $type ?: ('Kellék '.$idx2);

      $rows[] = [
        'idx'     => $idx2,
        'label'   => $label,
        'type'    => $type,
        'desc'    => $desc,
        'max'     => $max,
        'level'   => $level,
        'percent' => $percent,
      ];
    }

    
    usort($rows, function($a,$b){
      $sA = mb_strtolower(($a['label'] ?? ''), 'UTF-8');
      $sB = mb_strtolower(($b['label'] ?? ''), 'UTF-8');
      $p = function($s){
        if (strpos($s,'black')!==false && strpos($s,'toner')!==false) return 0;
        if (strpos($s,'toner')!==false) return 1;
        if (strpos($s,'waste')!==false) return 3;
        if (strpos($s,'drum')!==false)  return 4;
        return 9;
      };
      return $p($sA) <=> $p($sB);
    });

    $data = [
      'ip'        => $ip,
      'community' => $community ?: '(üres)',
      'model'     => $model,
      'rows'      => $rows,
      'raw'       => $walks,
      'colors'    => $colorNames,
    ];
  }
}
?>
<!doctype html>
<html lang="hu">
<head>
  <meta charset="utf-8">
  <title>SNMP toner teszt (kétindex javítva)</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    body { font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; margin: 2rem; }
    .card { border: 1px solid #ddd; border-radius: 8px; padding: 1rem; margin-bottom: 1rem; }
    label { display:block; margin-bottom:.25rem; }
    input { width:100%; padding:.5rem .6rem; border:1px solid #ccc; border-radius:6px; }
    button { padding:.5rem 1rem; border:0; border-radius:6px; background:#2563eb; color:#fff; cursor:pointer; }
    button:hover { background:#1e40af; }
    .muted { color:#6b7280; font-size:.9em; }
    .grid { display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1rem; }
    .progress { width: 100%; background: #eee; border-radius: 6px; overflow: hidden; height: 12px; margin-top: .25rem; }
    .bar { height: 100%; background: #22c55e; }
    .bar.mid { background: #f59e0b; }
    .bar.low { background: #ef4444; }
    pre { background:#f8fafc; padding:1rem; border-radius:6px; overflow:auto; max-height:280px; }
  </style>
</head>
<body>
  <h1>SNMP toner teszt (kétindex javítva)</h1>
  <p class="muted">A Printer‑MIB supplies sorok két indexet használnak (markerIndex.suplIndex). Ezzel pontosan párosítjuk Max/Level/Type/Desc értékeket.</p>

  <?php if ($err): ?>
    <div class="card" style="background:#fee2e2; border-color:#fecaca; color:#991b1b;"><?= e($err) ?></div>
  <?php endif; ?>

  <form method="post" class="card" autocomplete="off" novalidate>
    <label>Nyomtató IP *</label>
    <input name="ip" placeholder="pl. 10.2.5.99" value="<?= e($_POST['ip'] ?? '') ?>" required>
    <label style="margin-top:.5rem;">SNMP community</label>
    <input name="community" placeholder="public" value="<?= e($_POST['community'] ?? 'public') ?>">
    <div style="margin-top:.75rem;"><button type="submit">Lekérdezés</button></div>
  </form>

  <?php if ($data): ?>
    <div class="card">
      <h2>Eredmények</h2>
      <p><strong>IP:</strong> <?= e($data['ip']) ?> &nbsp; | &nbsp; <strong>Community:</strong> <?= e($data['community']) ?></p>
      <?php if ($data['model']): ?><p class="muted"><strong>sysDescr:</strong> <?= e($data['model']) ?></p><?php endif; ?>

      <h3>Felismert kellékek</h3>
      <div class="grid">
        <?php foreach ($data['rows'] as $r): 
          $pct = $r['percent'];
          $barPct = ($pct !== null && $pct >= 0) ? max(0, min(100, round($pct))) : 0;
          $barClass = $barPct >= 50 ? '' : ($barPct >= 20 ? 'mid' : 'low');
        ?>
          <div class="card">
            <div><strong><?= e($r['label']) ?></strong> <span class="muted"><?= $r['type'] ? ' ('.e($r['type']).')' : '' ?></span></div>
            <div class="muted">Index: <?= e($r['idx']) ?> &nbsp; | &nbsp; Max: <?= e($r['max'] ?? '—') ?> &nbsp; | &nbsp; Level: <?= e($r['level'] ?? '—') ?></div>
            <div><strong>Százalék:</strong> <?= ($pct !== null && $pct >= 0) ? ($barPct.'%') : 'ismeretlen' ?></div>
            <div class="progress"><div class="bar <?= $barClass ?>" style="width:<?= (int)$barPct ?>%"></div></div>
          </div>
        <?php endforeach; ?>
      </div>

      <h3>Nyers SNMP adatok (diagnózis)</h3>
      <div class="grid">
        <div><h4 class="muted">MaxCapacity (<?= e($OID['MaxCapacity']) ?>.*)</h4><pre><?php echo e(print_r($data['raw']['MaxCapacity'], true)); ?></pre></div>
        <div><h4 class="muted">Level (<?= e($OID['Level']) ?>.*)</h4><pre><?php echo e(print_r($data['raw']['Level'], true)); ?></pre></div>
        <div><h4 class="muted">Type/Desc (<?= e($OID['TypeOrDesc']) ?>.*)</h4><pre><?php echo e(print_r($data['raw']['TypeOrDesc'], true)); ?></pre></div>
        <div><h4 class="muted">ColorantName (<?= e($OID['ColorantName']) ?>.*)</h4><pre><?php echo e(print_r($data['colors'], true)); ?></pre></div>
      </div>
    </div>
  <?php endif; ?>
</body>
</html>
