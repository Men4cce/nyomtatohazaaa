<?php
if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
if (empty($_SESSION['user']) || $_SESSION['user']['role'] !== 'admin') {
  $_SESSION['flash'] = ['msg'=>'Nincs jogosultságod ehhez az oldalhoz.', 'type'=>'danger'];
  header('Location: ../authenticator/index.php'); exit;
}
