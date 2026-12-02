<?php
/**
 * shield_guard.php — Server-Side Anti-Crack, Anti-Replay Nonce & Auto-Ban Engine (Chimera v16)
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

class ChimeraServerShield {
    public static function initTables(): void {
        try {
            $pdo = Database::getConnection();
            $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_used_nonces (
                nonce TEXT PRIMARY KEY,
                created_at INTEGER NOT NULL
            )");
            $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_crack_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ip TEXT NOT NULL,
                hwid TEXT DEFAULT '',
                key_val TEXT DEFAULT '',
                reason TEXT NOT NULL,
                created_at INTEGER NOT NULL
            )");
            $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_bans (
                target TEXT PRIMARY KEY,
                reason TEXT NOT NULL,
                expires_at INTEGER NOT NULL
            )");
            $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_delayed_bans (
                target TEXT PRIMARY KEY,
                reason TEXT NOT NULL,
                ban_at INTEGER NOT NULL
            )");
        } catch (Throwable $e) {
            // Fallback cho PostgreSQL SERIAL neu AUTOINCREMENT khong ho tro
            try {
                $pdo = Database::getConnection();
                $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_used_nonces (nonce VARCHAR(128) PRIMARY KEY, created_at BIGINT NOT NULL)");
                $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_crack_logs (id SERIAL PRIMARY KEY, ip VARCHAR(64) NOT NULL, hwid VARCHAR(128) DEFAULT '', key_val VARCHAR(128) DEFAULT '', reason VARCHAR(128) NOT NULL, created_at BIGINT NOT NULL)");
                $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_bans (target VARCHAR(128) PRIMARY KEY, reason VARCHAR(128) NOT NULL, expires_at BIGINT NOT NULL)");
                $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_delayed_bans (target VARCHAR(128) PRIMARY KEY, reason VARCHAR(128) NOT NULL, ban_at BIGINT NOT NULL)");
            } catch (Throwable $e2) {}
        }
    }

    public static function isBanned(string $ip, string $hwid = ''): bool {
        self::initTables();
        try {
            $pdo = Database::getConnection();
            $now = time();
            // Promote due delayed bans into active 24h bans
            $due = $pdo->prepare("SELECT target, reason FROM chimera_delayed_bans WHERE (target = ? OR target = ?) AND ban_at <= ?");
            $due->execute(['ip:' . $ip, $hwid !== '' ? 'hwid:' . $hwid : 'ip:' . $ip, $now]);
            $dueRows = $due->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($dueRows)) {
                $exp = $now + 86400;
                foreach ($dueRows as $dr) {
                    $pdo->prepare("DELETE FROM chimera_bans WHERE target = ?")->execute([$dr['target']]);
                    $pdo->prepare("INSERT INTO chimera_bans (target, reason, expires_at) VALUES (?, ?, ?)")->execute([$dr['target'], $dr['reason'], $exp]);
                    $pdo->prepare("DELETE FROM chimera_delayed_bans WHERE target = ?")->execute([$dr['target']]);
                }
                return true;
            }
            $stmt = $pdo->prepare("SELECT expires_at FROM chimera_bans WHERE target = ? AND expires_at > ?");
            $stmt->execute(['ip:' . $ip, $now]);
            if ($stmt->fetchColumn()) return true;
            if ($hwid !== '') {
                $stmt->execute(['hwid:' . $hwid, $now]);
                if ($stmt->fetchColumn()) return true;
            }
        } catch (Throwable $e) {}
        return false;
    }

    public static function verifyAndConsumeNonce(string $nonce, int $ts): bool {
        if ($nonce === '' || strlen($nonce) < 8 || abs(time() - $ts) > 120) {
            return false;
        }
        self::initTables();
        try {
            $pdo = Database::getConnection();
            $now = time();
            $pdo->prepare("DELETE FROM chimera_used_nonces WHERE created_at < ?")->execute([$now - 300]);
            $stmt = $pdo->prepare("SELECT 1 FROM chimera_used_nonces WHERE nonce = ?");
            $stmt->execute([$nonce]);
            if ($stmt->fetchColumn()) {
                return false; // Replay attack!
            }
            $pdo->prepare("INSERT INTO chimera_used_nonces (nonce, created_at) VALUES (?, ?)")->execute([$nonce, $now]);
            return true;
        } catch (Throwable $e) {
            return true;
        }
    }

    public static function rejectCracker(string $reason, string $ip, string $hwid = '', string $key = '', bool $banNow = false): void {
        self::initTables();
        $now = time();
        try {
            $pdo = Database::getConnection();
            $pdo->prepare("INSERT INTO chimera_crack_logs (ip, hwid, key_val, reason, created_at) VALUES (?, ?, ?, ?, ?)")
                ->execute([$ip, $hwid, $key, $reason, $now]);

            // Auto-ban 24h neu bi phat hien crack/tamper truc tiep hoac >= 3 lan sai chu ky trong 10 phut
            $shouldBan = $banNow;
            if (!$shouldBan) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM chimera_crack_logs WHERE ip = ? AND created_at > ?");
                $st->execute([$ip, $now - 600]);
                if ((int)$st->fetchColumn() >= 3) $shouldBan = true;
            }
            if ($shouldBan) {
                $exp = $now + 86400;
                $pdo->prepare("DELETE FROM chimera_bans WHERE target = ?")->execute(['ip:' . $ip]);
                $pdo->prepare("INSERT INTO chimera_bans (target, reason, expires_at) VALUES (?, ?, ?)")->execute(['ip:' . $ip, $reason, $exp]);
                if ($hwid !== '') {
                    $pdo->prepare("DELETE FROM chimera_bans WHERE target = ?")->execute(['hwid:' . $hwid]);
                    $pdo->prepare("INSERT INTO chimera_bans (target, reason, expires_at) VALUES (?, ?, ?)")->execute(['hwid:' . $hwid, $reason, $exp]);
                }
            }
        } catch (Throwable $e) {}

        http_response_code(403);
        echo json_encode([
            'status'  => 'blocked',
            'error'   => $reason,
            'notice'  => defined('CHIMERA_CRACK_NOTICE') ? CHIMERA_CRACK_NOTICE : 'Crack cái con cặc',
            'message' => defined('CHIMERA_CRACK_NOTICE') ? CHIMERA_CRACK_NOTICE : 'Crack cái con cặc',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function getFlag(string $name, bool $default): bool {
        self::initTables();
        try {
            $pdo = Database::getConnection();
            $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_shield_settings (k VARCHAR(64) PRIMARY KEY, v VARCHAR(16) NOT NULL)");
            $st = $pdo->prepare("SELECT v FROM chimera_shield_settings WHERE k = ?");
            $st->execute([$name]);
            $val = $st->fetchColumn();
            if ($val !== false) return $val === '1';
        } catch (Throwable $e) {}
        return $default;
    }

    public static function setFlag(string $name, bool $val): void {
        self::initTables();
        try {
            $pdo = Database::getConnection();
            $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_shield_settings (k VARCHAR(64) PRIMARY KEY, v VARCHAR(16) NOT NULL)");
            $pdo->prepare("DELETE FROM chimera_shield_settings WHERE k = ?")->execute([$name]);
            $pdo->prepare("INSERT INTO chimera_shield_settings (k, v) VALUES (?, ?)")->execute([$name, $val ? '1' : '0']);
        } catch (Throwable $e) {}
    }

    public static function clearAllBans(): void {
        self::initTables();
        try {
            $pdo = Database::getConnection();
            $pdo->exec("DELETE FROM chimera_bans");
        } catch (Throwable $e) {}
    }

    public static function getStats(): array {
        self::initTables();
        $out = ['bans' => 0, 'logs' => 0];
        try {
            $pdo = Database::getConnection();
            $out['bans'] = (int)$pdo->query("SELECT COUNT(*) FROM chimera_bans WHERE expires_at > " . time())->fetchColumn();
            $out['logs'] = (int)$pdo->query("SELECT COUNT(*) FROM chimera_crack_logs")->fetchColumn();
        } catch (Throwable $e) {}
        return $out;
    }

    public static function scheduleDelayedBan(string $ip, string $hwid = '', string $key = '', string $reason = 'frida_silent_trap', int $delaySeconds = 180): void {
        self::initTables();
        $now = time();
        $banAt = $now + max(30, $delaySeconds);
        try {
            $pdo = Database::getConnection();
            $pdo->prepare("INSERT INTO chimera_crack_logs (ip, hwid, key_val, reason, created_at) VALUES (?, ?, ?, ?, ?)")
                ->execute([$ip, $hwid, $key, $reason, $now]);
            $targets = ['ip:' . $ip];
            if ($hwid !== '') $targets[] = 'hwid:' . $hwid;
            foreach ($targets as $t) {
                $st = $pdo->prepare("SELECT ban_at FROM chimera_delayed_bans WHERE target = ?");
                $st->execute([$t]);
                if (!$st->fetchColumn()) {
                    $pdo->prepare("INSERT INTO chimera_delayed_bans (target, reason, ban_at) VALUES (?, ?, ?)")
                        ->execute([$t, $reason, $banAt]);
                }
            }
        } catch (Throwable $e) {}
    }


    public static function getActiveBans(int $limit = 100): array {
        $out = [];
        try {
            self::initTables();
            $pdo = Database::getConnection();
            $now = time();
            $st = $pdo->prepare("SELECT target, reason, expires_at FROM chimera_bans WHERE expires_at > ? ORDER BY expires_at DESC LIMIT " . (int)$limit);
            $st->execute([$now]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $r['status'] = 'active';
                $out[] = $r;
            }
            $st2 = $pdo->prepare("SELECT target, reason, ban_at AS expires_at FROM chimera_delayed_bans ORDER BY ban_at ASC LIMIT " . (int)$limit);
            $st2->execute();
            foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $r['status'] = 'pending';
                $out[] = $r;
            }
        } catch (Throwable $e) {}
        return $out;
    }

    public static function getRecentLogs(int $limit = 80): array {
        try {
            self::initTables();
            $pdo = Database::getConnection();
            $st = $pdo->query("SELECT id, ip, hwid, key_val, reason, created_at FROM chimera_crack_logs ORDER BY created_at DESC LIMIT " . (int)$limit);
            return $st ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function unbanTarget(string $target): void {
        if ($target === '') return;
        try {
            self::initTables();
            $pdo = Database::getConnection();
            $pdo->prepare("DELETE FROM chimera_bans WHERE target = ?")->execute([$target]);
            $pdo->prepare("DELETE FROM chimera_delayed_bans WHERE target = ?")->execute([$target]);
        } catch (Throwable $e) {}
    }

    public static function clearAllLogs(): void {
        try {
            self::initTables();
            $pdo = Database::getConnection();
            $pdo->exec("DELETE FROM chimera_crack_logs");
        } catch (Throwable $e) {}
    }

    public static function explainReason(string $reason): string {
        $map = [
            'frida_silent_trap'      => 'Phát hiện Frida / Hook hàm C++ (Silent Trap)',
            'invalid_apk_cert'       => 'Sai chữ ký APK (bản Debug chưa whitelist hoặc APK bị mod lại)',
            'raw_chmr_blocked'       => 'Gọi thẳng ?raw_chmr=1 khi bật Strict Shield (tự auto-ban IP)',
            'client_shield_tripped'  => 'Shield trong App báo bị patch / debugger / dump RAM',
            'invalid_hmac_signature' => 'Sai chữ ký HMAC-SHA256 (request giả mạo)',
            'replay_or_expired_nonce'=> 'Replay request hoặc đồng hồ máy lệch > 120 giây',
            'invalid_session_proof'  => 'Patch bỏ qua bước Check Key / sai Session Proof',
            'debug_bypass_rejected'  => 'Gửi key DEBUG_BYPASS khi Server không cho phép Debug',
            'missing_signature'      => 'Thiếu chữ ký bảo mật (gọi API thủ công bằng curl/trình duyệt)',
            'invalid_app'            => 'Sai tham số app',
            'banned_cracker'         => 'IP hoặc HWID đang nằm trong danh sách Ban',
        ];
        return $map[$reason] ?? $reason;
    }
}