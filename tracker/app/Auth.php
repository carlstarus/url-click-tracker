<?php
declare(strict_types=1);

final class Auth
{
    public const SESSION_ADMIN_ID = 'ta_admin_id';
    public const SESSION_ADMIN_EMAIL = 'ta_admin_email';

    public static function isLoggedIn(): bool
    {
        return isset($_SESSION[self::SESSION_ADMIN_ID], $_SESSION['ta_install'])
            && (int)$_SESSION[self::SESSION_ADMIN_ID] > 0
            && hash_equals(ta_install_id(), (string)$_SESSION['ta_install']);
    }

    public static function requireLogin(): void
    {
        if (!self::isLoggedIn()) {
            $return = $_SERVER['REQUEST_URI'] ?? (ta_base_path() . '/admin/index.php');
            $loc = ta_base_url() . '/admin/login.php?return=' . urlencode($return);
            header('Location: ' . $loc);
            exit;
        }
    }

    public static function logout(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                (string)($params['path'] ?? '/'),
                (string)($params['domain'] ?? ''),
                (bool)($params['secure'] ?? false),
                (bool)($params['httponly'] ?? true)
            );
        }

        session_destroy();
    }

    public static function adminEmail(): string
    {
        return (string)($_SESSION[self::SESSION_ADMIN_EMAIL] ?? '');
    }

    public static function anyAdminExists(PDO $pdo): bool
    {
        if (!self::adminUsersTableReady($pdo)) {
            return false;
        }

        try {
            $stmt = $pdo->query('SELECT COUNT(*) AS c FROM admin_users');
            $row = $stmt->fetch();
            return isset($row['c']) && (int)$row['c'] > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function createAdmin(PDO $pdo, string $email, string $password): int
    {
        if (!self::adminUsersTableReady($pdo)) {
            throw new RuntimeException('Admin table is not installed yet. Run migrations first.');
        }

        $email = self::normalizeEmail($email);

        if ($email === '' || $password === '') {
            throw new RuntimeException('Email and password are required.');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Invalid email address.');
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);
        if ($hash === false) {
            throw new RuntimeException('Failed to hash password.');
        }

        $stmt = $pdo->prepare('INSERT INTO admin_users (email, password_hash) VALUES (:email, :hash)');
        $stmt->execute([
            ':email' => $email,
            ':hash' => $hash,
        ]);

        return (int)$pdo->lastInsertId();
    }

    public static function attemptLogin(PDO $pdo, string $email, string $password): array
    {
        if (!self::adminUsersTableReady($pdo)) {
            return [
                'ok' => false,
                'message' => 'Admin table is not installed yet. Run the database migrations, then create the first admin.',
            ];
        }

        $email = self::normalizeEmail($email);

        if ($email === '' || $password === '') {
            return ['ok' => false, 'message' => 'Email and password are required.'];
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'message' => 'Invalid email address.'];
        }

        try {
            $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE email = :email LIMIT 1');
            $stmt->execute([':email' => $email]);
            $user = $stmt->fetch();
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Login is not available yet. Admin table is not ready.'];
        }

        if (!$user) {
            return ['ok' => false, 'message' => 'Invalid login.'];
        }

        $lockedUntil = (string)($user['locked_until'] ?? '');
        if ($lockedUntil !== '') {
            $lu = strtotime($lockedUntil);
            if ($lu !== false && $lu > time()) {
                return ['ok' => false, 'message' => 'Login temporarily locked. Try again later.'];
            }
        }

        $hash = (string)($user['password_hash'] ?? '');
        if ($hash === '' || !password_verify($password, $hash)) {
            $uid = (int)($user['id'] ?? 0);
            $fc  = (int)($user['failed_login_count'] ?? 0);
            if ($uid > 0) {
                self::recordFailedLoginSafe($pdo, $uid, $fc);
            }
            return ['ok' => false, 'message' => 'Invalid login.'];
        }

        $uid = (int)($user['id'] ?? 0);
        if ($uid > 0) {
            self::recordSuccessfulLoginSafe($pdo, $uid);
        }

        session_regenerate_id(true);
        $_SESSION['ta_install'] = ta_install_id();
        $_SESSION[self::SESSION_ADMIN_ID] = (int)($user['id'] ?? 0);
        $_SESSION[self::SESSION_ADMIN_EMAIL] = (string)($user['email'] ?? '');

        return ['ok' => true, 'message' => 'Logged in.'];
    }

    private static function normalizeEmail(string $email): string
    {
        $email = trim($email);
        if ($email === '') return '';

        if (function_exists('mb_strtolower')) {
            return (string)mb_strtolower($email);
        }
        return strtolower($email);
    }

    private static function adminUsersTableReady(PDO $pdo): bool
    {
        // Minimal check: table exists. (Avoids fatal when installer has not run.)
        try {
            $st = $pdo->prepare("
                SELECT COUNT(*) AS c
                FROM INFORMATION_SCHEMA.TABLES
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'admin_users'
            ");
            $st->execute();
            $row = $st->fetch();
            return ((int)($row['c'] ?? 0)) > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function recordFailedLoginSafe(PDO $pdo, int $userId, int $currentCount): void
    {
        try {
            $newCount = $currentCount + 1;

            $lockMinutes = 0;
            if ($newCount >= 10) {
                $lockMinutes = 30;
            } elseif ($newCount >= 5) {
                $lockMinutes = 10;
            }

            if ($lockMinutes > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE admin_users
                     SET failed_login_count = 0,
                         locked_until = DATE_ADD(NOW(), INTERVAL :m MINUTE)
                     WHERE id = :id'
                );
                $stmt->execute([':m' => $lockMinutes, ':id' => $userId]);
                return;
            }

            $stmt = $pdo->prepare('UPDATE admin_users SET failed_login_count = :c WHERE id = :id');
            $stmt->execute([':c' => $newCount, ':id' => $userId]);
        } catch (Throwable $e) {
            // Never block auth flow due to logging failures
        }
    }

    private static function recordSuccessfulLoginSafe(PDO $pdo, int $userId): void
    {
        try {
            $stmt = $pdo->prepare(
                'UPDATE admin_users
                 SET failed_login_count = 0,
                     locked_until = NULL,
                     last_login_at = NOW()
                 WHERE id = :id'
            );
            $stmt->execute([':id' => $userId]);
        } catch (Throwable $e) {
            // Never block auth flow due to logging failures
        }
    }
}