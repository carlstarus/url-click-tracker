<?php
declare(strict_types=1);

final class Csrf
{
    public static function token(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        if (empty($_SESSION['ta_csrf_token']) || !is_string($_SESSION['ta_csrf_token'])) {
            $_SESSION['ta_csrf_token'] = bin2hex(random_bytes(32));
        }

        return (string)$_SESSION['ta_csrf_token'];
    }

    public static function field(): string
    {
        $t = self::token();
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
    }

    public static function verifyFromPost(): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $posted = (string)($_POST['csrf_token'] ?? '');
        $sessionToken = (string)($_SESSION['ta_csrf_token'] ?? '');

        if ($posted === '' || $sessionToken === '') {
            return false;
        }

        return hash_equals($sessionToken, $posted);
    }
}