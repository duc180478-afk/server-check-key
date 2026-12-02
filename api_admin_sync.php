<?php
/**
 * api_admin_sync.php — Dedicated Admin Sync API for ChimeraUploader Android App
 * - Protected by X-Chimera-Admin-Secret (CHIMERA_SYNC_SECRET)
 * - Actions:
 *     - ping          : Verify secret & return total mod count
 *     - list          : Return all current mods decoded from chimera_mod_vault / data.chmr
 *     - upsert_batch  : Add or update mods by ID, recompile data.chmr, save to DB & disk
 *     - delete        : Delete mod(s) by ID, recompile data.chmr, save to DB & disk
 *     - download_chmr : Stream the latest binary data.chmr (application/octet-stream)
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/chimera_compiler.php';

@date_default_timezone_set('Asia/Ho_Chi_Minh');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Chimera-Admin-Secret');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

$rawBody = file_get_contents('php://input');
$jsonIn = json_decode($rawBody, true);
if (!is_array($jsonIn)) {
    $jsonIn = [];
}
$input = array_merge($_GET, $_POST, $jsonIn);

$expectedSecret = defined('CHIMERA_SYNC_SECRET')
    ? (string)CHIMERA_SYNC_SECRET
    : (string)(getenv('CHIMERA_SYNC_SECRET') ?: 'CHIMERA_SYNC_MDUCDZ_2026');

$providedSecret = trim((string)(
    $_SERVER['HTTP_X_CHIMERA_ADMIN_SECRET']
    ?? ($input['secret'] ?? '')
));

if ($providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'error', 'error' => 'unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}

$writableChmrPath = __DIR__ . '/data/data.chmr';
$seedChmrPath     = __DIR__ . '/data.chmr';

function syncEnsureModVaultTable(): ?PDO {
    try {
        $pdo = Database::getConnection();
        $pdo->exec("CREATE TABLE IF NOT EXISTS chimera_mod_vault (id INTEGER PRIMARY KEY CHECK (id = 1), chmr_b64 TEXT NOT NULL, updated_at INTEGER NOT NULL)");
        return $pdo;
    } catch (Throwable $e) {
        return null;
    }
}

function syncLoadLatestBin(string $writableChmrPath, string $seedChmrPath): string {
    $pdo = syncEnsureModVaultTable();
    if ($pdo !== null) {
        try {
            $rowB64 = $pdo->query("SELECT chmr_b64 FROM chimera_mod_vault WHERE id = 1")->fetchColumn();
            if (is_string($rowB64) && strlen($rowB64) > 32) {
                $envBin = base64_decode($rowB64, true);
                if ($envBin !== false && strlen($envBin) > 24) {
                    return $envBin;
                }
            }
        } catch (Throwable $e) {}
    }

    if (file_exists($writableChmrPath)) {
        $bin = @file_get_contents($writableChmrPath);
        if (is_string($bin) && strlen($bin) > 24) {
            return $bin;
        }
    }

    if (file_exists($seedChmrPath)) {
        $bin = @file_get_contents($seedChmrPath);
        if (is_string($bin) && strlen($bin) > 24) {
            return $bin;
        }
    }

    return ChimeraServerCompiler::compileStringToEnvelope('[]');
}

function syncLoadItems(string $writableChmrPath, string $seedChmrPath): array {
    $bin = syncLoadLatestBin($writableChmrPath, $seedChmrPath);
    if (strlen($bin) <= 24) {
        return [];
    }
    $plain = ChimeraServerCompiler::decryptEnvelopeToString($bin);
    $arr = json_decode($plain, true);
    if (!is_array($arr)) {
        return [];
    }
    if (isset($arr['items']) && is_array($arr['items'])) {
        return array_values($arr['items']);
    }
    return array_values($arr);
}

function syncSaveItems(string $writableChmrPath, string $seedChmrPath, array $items): array {
    $clean = array_values($items);
    $compactJson = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($compactJson === false) {
        return ['ok' => false, 'bin' => '', 'error' => 'json_encode_failed'];
    }
    $envelopeBin = ChimeraServerCompiler::compileStringToEnvelope($compactJson);

    if (!is_dir(dirname($writableChmrPath))) {
        @mkdir(dirname($writableChmrPath), 0755, true);
    }
    $fileOk = @file_put_contents($writableChmrPath, $envelopeBin, LOCK_EX) !== false;
    if (is_writable($seedChmrPath) || is_writable(dirname($seedChmrPath))) {
        @file_put_contents($seedChmrPath, $envelopeBin, LOCK_EX);
    }

    $dbOk = false;
    $pdo = syncEnsureModVaultTable();
    if ($pdo !== null) {
        try {
            $pdo->exec("DELETE FROM chimera_mod_vault WHERE id = 1");
            $stmt = $pdo->prepare("INSERT INTO chimera_mod_vault (id, chmr_b64, updated_at) VALUES (1, ?, ?)");
            $dbOk = $stmt->execute([base64_encode($envelopeBin), time()]);
        } catch (Throwable $e) {}
    }

    return [
        'ok'     => ($fileOk || $dbOk),
        'fileOk' => $fileOk,
        'dbOk'   => $dbOk,
        'bin'    => $envelopeBin,
        'size'   => strlen($envelopeBin),
        'sha256' => hash('sha256', $envelopeBin),
    ];
}

function syncNormalizeItem(array $raw, ?array $existing = null): ?array {
    $id = trim((string)($raw['id'] ?? ''));
    if ($id === '') {
        return null;
    }
    $title = trim((string)($raw['title'] ?? ($existing['title'] ?? ('Mod ' . $id))));
    $desc  = (string)($raw['description'] ?? ($existing['description'] ?? ''));
    $gtype = trim((string)($raw['game_type'] ?? ($existing['game_type'] ?? 'com.dts.freefireth')));
    $stype = strtolower(trim((string)($raw['skin_type'] ?? ($existing['skin_type'] ?? 'character'))));
    if ($stype === 'hanhdong' || $stype === 'emotes') $stype = 'emote';

    $fileUrl = trim((string)($raw['file_url'] ?? ($raw['file_mf'] ?? '')));
    if ($fileUrl === '' && $existing !== null) {
        $fileUrl = trim((string)($existing['file_url'] ?? ''));
    }

    $imgUrl = trim((string)($raw['image_url'] ?? ($raw['image_mf'] ?? '')));
    if ($imgUrl === '' && $existing !== null) {
        $imgUrl = trim((string)($existing['image_url'] ?? ''));
    }

    $createdAt = trim((string)($raw['created_at'] ?? ($existing['created_at'] ?? '')));
    if ($createdAt === '' && $existing === null) {
        $createdAt = (string)time();
    }

    $out = [
        'id'          => $id,
        'title'       => $title,
        'description' => $desc,
        'game_type'   => $gtype,
        'skin_type'   => $stype,
        'file_url'    => $fileUrl,
        'image_url'   => $imgUrl,
    ];
    if ($createdAt !== '') {
        $out['created_at'] = $createdAt;
    }
    return $out;
}

$action = strtolower(trim((string)($input['action'] ?? 'list')));

if ($action === 'download_chmr') {
    $bin = syncLoadLatestBin($writableChmrPath, $seedChmrPath);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="data.chmr"');
    header('Content-Length: ' . strlen($bin));
    header('X-Chmr-Sha256: ' . hash('sha256', $bin));
    echo $bin;
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if ($action === 'ping') {
    $items = syncLoadItems($writableChmrPath, $seedChmrPath);
    echo json_encode([
        'status' => 'ok',
        'count'  => count($items),
        'time'   => time(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'list') {
    $items = syncLoadItems($writableChmrPath, $seedChmrPath);
    echo json_encode([
        'status' => 'ok',
        'count'  => count($items),
        'items'  => $items,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'upsert_batch') {
    $incoming = $input['items'] ?? null;
    if (!is_array($incoming)) {
        if (isset($input['item']) && is_array($input['item'])) {
            $incoming = [$input['item']];
        } else {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'error' => 'missing_items_array'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $current = syncLoadItems($writableChmrPath, $seedChmrPath);
    $indexById = [];
    foreach ($current as $idx => $it) {
        $cid = trim((string)($it['id'] ?? ''));
        if ($cid !== '') {
            $indexById[$cid] = $idx;
        }
    }

    $added = 0;
    $updated = 0;
    foreach ($incoming as $rawItem) {
        if (!is_array($rawItem)) continue;
        $cid = trim((string)($rawItem['id'] ?? ''));
        if ($cid === '') continue;

        if (isset($indexById[$cid])) {
            $idx = $indexById[$cid];
            $norm = syncNormalizeItem($rawItem, $current[$idx]);
            if ($norm !== null) {
                $current[$idx] = $norm;
                $updated++;
            }
        } else {
            $norm = syncNormalizeItem($rawItem, null);
            if ($norm !== null) {
                $indexById[$cid] = count($current);
                $current[] = $norm;
                $added++;
            }
        }
    }

    $res = syncSaveItems($writableChmrPath, $seedChmrPath, $current);
    if (!$res['ok']) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'error' => 'save_failed'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'status'      => 'ok',
        'added'       => $added,
        'updated'     => $updated,
        'total'       => count($current),
        'chmr_size'   => $res['size'],
        'chmr_sha256' => $res['sha256'],
        'db_ok'       => $res['dbOk'],
        'file_ok'     => $res['fileOk'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($action === 'delete') {
    $idsToDelete = [];
    if (isset($input['ids']) && is_array($input['ids'])) {
        foreach ($input['ids'] as $idVal) {
            $s = trim((string)$idVal);
            if ($s !== '') $idsToDelete[$s] = true;
        }
    }
    if (isset($input['id'])) {
        $s = trim((string)$input['id']);
        if ($s !== '') $idsToDelete[$s] = true;
    }

    if (empty($idsToDelete)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'error' => 'missing_id'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $current = syncLoadItems($writableChmrPath, $seedChmrPath);
    $filtered = [];
    $deleted = 0;
    foreach ($current as $it) {
        $cid = trim((string)($it['id'] ?? ''));
        if ($cid !== '' && isset($idsToDelete[$cid])) {
            $deleted++;
            continue;
        }
        $filtered[] = $it;
    }

    $res = syncSaveItems($writableChmrPath, $seedChmrPath, $filtered);
    if (!$res['ok']) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'error' => 'save_failed'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'status'      => 'ok',
        'deleted'     => $deleted,
        'total'       => count($filtered),
        'chmr_size'   => $res['size'],
        'chmr_sha256' => $res['sha256'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}


if ($action === 'clear_all') {
    $current = syncLoadItems($writableChmrPath, $seedChmrPath);
    $prevCount = count($current);
    $res = syncSaveItems($writableChmrPath, $seedChmrPath, []);
    if (!$res['ok']) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'error' => 'clear_failed'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode([
        'status'      => 'ok',
        'cleared'     => $prevCount,
        'total'       => 0,
        'chmr_size'   => $res['size'],
        'chmr_sha256' => $res['sha256'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(400);
echo json_encode(['status' => 'error', 'error' => 'unknown_action'], JSON_UNESCAPED_UNICODE);