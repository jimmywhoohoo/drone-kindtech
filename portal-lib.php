<?php
declare(strict_types=1);

define('KT_DATA_DIR', __DIR__ . '/data');
define('KT_UPLOADS_DIR', __DIR__ . '/uploads');
define('KT_STORE_FILE', KT_DATA_DIR . '/store.json');
define('KT_QUOTES_FILE', KT_DATA_DIR . '/quotes.json');
define('KT_BLOG_FILE', __DIR__ . '/blog-posts.json');
define('KT_RESEND_KEY', trim((string)@file_get_contents(__DIR__ . '/data/resend_key.txt')));
define('KT_NOTIFY_EMAIL', 'drone@kindtech.nz');

function kt_start_session(): void {
    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_set_cookie_params([
            'lifetime' => 60 * 60 * 24 * 14,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function kt_json_response(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function kt_read_input(): array {
    $raw = file_get_contents('php://input');
    if ($raw !== false && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return $_POST;
}

function kt_ensure_dirs(): void {
    if (!is_dir(KT_DATA_DIR)) {
        @mkdir(KT_DATA_DIR, 0775, true);
    }
    if (!is_dir(KT_UPLOADS_DIR)) {
        @mkdir(KT_UPLOADS_DIR, 0775, true);
    }
}

function kt_default_store(): array {
    return [
        'admin' => [
            'email' => 'drone@kindtech.nz',
            'passwordHash' => password_hash('KindTechDrone2026!', PASSWORD_DEFAULT),
            'updatedAt' => date('c'),
        ],
        'customers' => [
            [
                'id' => 'cust_demo_01',
                'name' => 'Waikato Property Group (Demo)',
                'email' => 'demo@kindtech.nz',
                'phone' => '021 022 78755',
                'passwordHash' => password_hash('Waikato2026!', PASSWORD_DEFAULT),
                'property' => '60 Hare Puke Drive, Flagstaff, Hamilton',
                'plan' => '6-Monthly Hybrid Exterior + Wizard Window Clean',
                'loyaltyDiscount' => 15,
                'billingType' => 'Pay per Visit',
                'liveStreamUrl' => '',
                'nextVisit' => '2027-05-15 (09:00 AM)',
                'notes' => 'VIP regular client. Contact site manager 24h before arrival.',
                'schedule' => [
                    [
                        'id' => 'sch_1',
                        'date' => '2027-05-15',
                        'time' => '09:00 AM',
                        'service' => 'tethered cleaning drone Façade Wash + Wizard Window Clean',
                        'status' => 'Scheduled',
                    ],
                    [
                        'id' => 'sch_2',
                        'date' => '2026-12-08',
                        'time' => '10:00 AM',
                        'service' => 'Roof Moss Treatment + Driveway Rotary Clean',
                        'status' => 'Completed',
                    ],
                ],
                'reports' => [
                    [
                        'id' => 'rep_1',
                        'date' => '2026-12-08',
                        'title' => 'Roof Moss Treatment & Driveway Clean',
                        'notes' => 'Applied slow-release biocide via tethered cleaning drone. Zero roof foot traffic. Driveway restored with rotary surface cleaner.',
                        'beforeImage' => '',
                        'afterImage' => '',
                        'beforeCaption' => 'Before: Heavy moss buildup on north-facing roof',
                        'afterCaption' => 'After: Treated & clean; gutters cleared',
                        'videoUrl' => '',
                    ],
                ],
                'createdAt' => date('c'),
            ],
        ],
        'rescheduleRequests' => [],
    ];
}

function kt_load_store(): array {
    kt_ensure_dirs();
    if (!file_exists(KT_STORE_FILE)) {
        $store = kt_default_store();
        kt_save_store($store);
        return $store;
    }
    $fp = @fopen(KT_STORE_FILE, 'r');
    if (!$fp) {
        return kt_default_store();
    }
    flock($fp, LOCK_SH);
    $content = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    $decoded = json_decode((string)$content, true);
    if (!is_array($decoded) || !isset($decoded['admin'])) {
        $store = kt_default_store();
        kt_save_store($store);
        return $store;
    }
    if (!isset($decoded['customers'])) $decoded['customers'] = [];
    if (!isset($decoded['rescheduleRequests'])) $decoded['rescheduleRequests'] = [];
    return $decoded;
}

function kt_save_store(array $store): bool {
    kt_ensure_dirs();
    $json = json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $fp = @fopen(KT_STORE_FILE, 'c+');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string)$json);
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return true;
}

function kt_load_quotes(): array {
    kt_ensure_dirs();
    if (!file_exists(KT_QUOTES_FILE)) {
        return [];
    }
    $raw = @file_get_contents(KT_QUOTES_FILE);
    $arr = json_decode((string)$raw, true);
    return is_array($arr) ? $arr : [];
}

function kt_save_quotes(array $quotes): bool {
    kt_ensure_dirs();
    $json = json_encode($quotes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return @file_put_contents(KT_QUOTES_FILE, $json, LOCK_EX) !== false;
}

function kt_public_customer(array $c): array {
    unset($c['passwordHash']);
    return $c;
}

function kt_send_email(string $to, string $subject, string $text): bool {
    $safeSubject = htmlspecialchars($subject, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeBody = nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;max-width:640px;margin:0 auto;border:1px solid #d8e5f2;border-radius:12px;overflow:hidden;background:#ffffff;">'
        . '<div style="background:#072448;padding:18px 22px;display:flex;align-items:center;border-bottom:3px solid #0ea5e9;">'
        . '<img src="https://drone.kindtech.nz/images/logo-mark.png" alt="Waikato Drone Waterblasting" width="54" height="54" style="display:block;border-radius:50%;margin-right:14px;">'
        . '<div style="color:#ffffff;">'
        . '<div style="font-size:17px;font-weight:700;line-height:1.2;">Waikato Drone Waterblasting</div>'
        . '<div style="font-size:12px;color:#7dd3fc;margin-top:2px;">KindTech Exterior &amp; Drone Cleaning &bull; drone.kindtech.nz</div>'
        . '</div></div>'
        . '<div style="padding:22px;color:#072448;font-size:14px;line-height:1.6;">'
        . '<h2 style="margin:0 0 14px;font-size:17px;color:#072448;">' . $safeSubject . '</h2>'
        . '<div style="background:#f4f8fc;border:1px solid #d8e5f2;border-radius:8px;padding:16px;font-family:Consolas,Menlo,monospace;font-size:13px;line-height:1.55;color:#1e3a5f;">'
        . $safeBody
        . '</div></div>'
        . '<div style="background:#f8fafc;padding:12px 22px;font-size:12px;color:#5c738f;border-top:1px solid #e2e8f0;">'
        . 'KindTech Exterior &amp; Drone Cleaning &bull; 021 022 78755 &bull; https://drone.kindtech.nz'
        . '</div></div>';

    $payload = json_encode([
        'from' => 'KindTech Exterior & Drone <info@kindtech.nz>',
        'reply_to' => KT_NOTIFY_EMAIL,
        'to' => [$to],
        'subject' => $subject,
        'text' => $text,
        'html' => $html,
    ]);
    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . KT_RESEND_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 10,
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code >= 200 && $code < 300;
}

function kt_save_upload(string $fieldName): string {
    if (empty($_FILES[$fieldName]) || ($_FILES[$fieldName]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return '';
    }
    $tmp = $_FILES[$fieldName]['tmp_name'];
    $size = (int)($_FILES[$fieldName]['size'] ?? 0);
    if ($size <= 0 || $size > 12 * 1024 * 1024) {
        return '';
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $tmp) : '';
    if ($finfo) finfo_close($finfo);

    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
    if (!isset($allowed[$mime])) {
        return '';
    }
    kt_ensure_dirs();
    $ext = $allowed[$mime];
    $filename = 'report_' . date('Ymd_His') . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
    $dest = KT_UPLOADS_DIR . '/' . $filename;
    if (@move_uploaded_file($tmp, $dest)) {
        return 'uploads/' . $filename;
    }
    return '';
}
