
<?php
// FUTTASD EGYSZER, UTÁNA TÖRÖLD VAGY TILTSD LE!
// Cél: tempadmin létrehozása hash-elt jelszóval.

require __DIR__ . '/db.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Teszt felhasználó adatai
$username = 'tempadmin';
$role     = 'admin';
$password_plain = 'TesztAdmin#2025'; // erős, de DEMO. Változtasd meg, majd töröld a fájlt.

try {
  // Ellenőrizd, létezik-e már
  $st = $pdo->prepare('SELECT id FROM users WHERE username = :u LIMIT 1');
  $st->execute([':u' => $username]);
  if ($st->fetch()) {
    echo "Már létezik a felhasználó: {$username}\n";
    exit;
  }

  // Hash készítése
  $hash = password_hash($password_plain, PASSWORD_DEFAULT);

  // Ha még nincs password oszlop, előbb add hozzá (egyszeri futás, kézzel SQL-ben):
  // ALTER TABLE users ADD COLUMN password VARCHAR(255) NOT NULL AFTER role;

  // Beszúrás
  $ins = $pdo->prepare('
    INSERT INTO users (username, role, password)
    VALUES (:u, :r, :h)
  ');
  $ins->execute([':u' => $username, ':r' => $role, ':h' => $hash]);

  echo "TEMP ADMIN létrehozva.\n";
  echo "Felhasználónév: {$username}\n";
  echo "Jelszó: {$password_plain}\n";
  echo "Belépés után AZONNAL módosítsd a jelszót és töröld ezt a fájlt.\n";
} catch (Throwable $e) {
  http_response_code(500);
  echo "Hiba: " . $e->getMessage();
}
