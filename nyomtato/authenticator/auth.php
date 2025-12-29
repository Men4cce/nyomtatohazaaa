<?php

if (session_status() !== PHP_SESSION_ACTIVE) { session_start(); }
if (empty($_SESSION['user'])) {
  $_SESSION['flash'] = ['msg'=>'Kérlek jelentkezz be.', 'type'=>'warning'];
  header('Location: authenticator/login.php'); exit;
}
