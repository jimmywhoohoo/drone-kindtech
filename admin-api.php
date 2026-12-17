<?php
declare(strict_types=1);
require_once __DIR__ . '/portal-lib.php';

kt_start_session();
$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function kt_require_admin(): void {
    if (empty($_SESSION['is_admin'])) {
        kt_json_response(['ok' => false, 'error' => 'Admin login required.'], 401);
    }
}

if ($action === 'session' && $method === 'GET') {
    $store = kt_load_store();
    kt_json_response([
        'ok' => true,
        'authenticated' => !empty($_SESSION['is_admin']),
        'email' => !empty($_SESSION['is_admin']) ? ($store['admin']['email'] ?? '') : '',
    ]);
}

if ($action === 'login' && $method === 'POST') {
    $data = kt_read_input();
    $email = strtolower(trim((string)($data['email'] ?? '')));
    $password = (string)($data['password'] ?? '');

    $store = kt_load_store();
    $adminEmail = strtolower((string)($store['admin']['email'] ?? 'drone@kindtech.nz'));
    $adminHash = (string)($store['admin']['passwordHash'] ?? '');

    if ($email === $adminEmail && password_verify($password, $adminHash)) {
        session_regenerate_id(true);
        $_SESSION['is_admin'] = true;
        kt_json_response(['ok' => true, 'email' => $store['admin']['email']]);
    }
    kt_json_response(['ok' => false, 'error' => 'Invalid admin email or password.'], 401);
}

if ($action === 'logout' && $method === 'POST') {
    unset($_SESSION['is_admin']);
    kt_json_response(['ok' => true]);
}

// All actions below require authenticated admin session
kt_require_admin();

if ($action === 'overview' && $method === 'GET') {
    $store = kt_load_store();
    $quotes = kt_load_quotes();
    $customers = array_map('kt_public_customer', $store['customers']);
    $blogPosts = [];
    if (file_exists(KT_BLOG_FILE)) {
        $bp = json_decode((string)@file_get_contents(KT_BLOG_FILE), true);
        if (is_array($bp)) $blogPosts = $bp;
    }
    kt_json_response([
        'ok' => true,
        'adminEmail' => $store['admin']['email'] ?? 'drone@kindtech.nz',
        'customers' => $customers,
        'quotes' => $quotes,
        'rescheduleRequests' => $store['rescheduleRequests'],
        'blogCount' => count($blogPosts),
    ]);
}

if ($action === 'save_customer' && $method === 'POST') {
    $data = kt_read_input();
    $id = trim((string)($data['id'] ?? ''));
    $name = trim((string)($data['name'] ?? ''));
    $email = strtolower(trim((string)($data['email'] ?? '')));
    $phone = trim((string)($data['phone'] ?? ''));
    $password = (string)($data['password'] ?? '');
    $property = trim((string)($data['property'] ?? ''));
    $plan = trim((string)($data['plan'] ?? 'Regular Hybrid Maintenance'));
    $loyalty = max(0, min(50, (int)($data['loyaltyDiscount'] ?? 15)));
    $billingType = trim((string)($data['billingType'] ?? 'Pay per Visit'));
    $liveStreamUrl = trim((string)($data['liveStreamUrl'] ?? ''));
    $nextVisit = trim((string)($data['nextVisit'] ?? 'TBC'));
    $notes = trim((string)($data['notes'] ?? ''));

    if ($name === '' || $email === '' || $property === '') {
        kt_json_response(['ok' => false, 'error' => 'Name, email, and property address are required.'], 422);
    }

    $store = kt_load_store();
    $updated = null;

    if ($id !== '') {
        foreach ($store['customers'] as &$c) {
            if ($c['id'] === $id) {
                $c['name'] = $name;
                $c['email'] = $email;
                $c['phone'] = $phone;
                $c['property'] = $property;
                $c['plan'] = $plan;
                $c['loyaltyDiscount'] = $loyalty;
                $c['billingType'] = $billingType;
                $c['liveStreamUrl'] = $liveStreamUrl;
                $c['nextVisit'] = $nextVisit;
                $c['notes'] = $notes;
                if ($password !== '') {
                    $c['passwordHash'] = password_hash($password, PASSWORD_DEFAULT);
                }
                $updated = $c;
                break;
            }
        }
        unset($c);
    }

    if ($updated === null) {
        if ($password === '') {
            kt_json_response(['ok' => false, 'error' => 'A password is required for a new customer account.'], 422);
        }
        foreach ($store['customers'] as $existing) {
            if (strtolower((string)$existing['email']) === $email) {
                kt_json_response(['ok' => false, 'error' => 'A customer with this email already exists.'], 409);
            }
        }
        $updated = [
            'id' => 'cust_' . bin2hex(random_bytes(5)),
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'passwordHash' => password_hash($password, PASSWORD_DEFAULT),
            'property' => $property,
            'plan' => $plan,
            'loyaltyDiscount' => $loyalty,
            'billingType' => $billingType,
            'liveStreamUrl' => $liveStreamUrl,
            'nextVisit' => $nextVisit,
            'notes' => $notes,
            'schedule' => [],
            'reports' => [],
            'createdAt' => date('c'),
        ];
        array_unshift($store['customers'], $updated);
    }

    if (!kt_save_store($store)) {
        kt_json_response(['ok' => false, 'error' => 'Could not write store file. Check server permissions.'], 500);
    }
    kt_json_response(['ok' => true, 'customer' => kt_public_customer($updated)]);
}

if ($action === 'delete_customer' && $method === 'POST') {
    $data = kt_read_input();
    $id = trim((string)($data['id'] ?? ''));
    $store = kt_load_store();
    $store['customers'] = array_values(array_filter($store['customers'], fn($c) => $c['id'] !== $id));
    kt_save_store($store);
    kt_json_response(['ok' => true]);
}

if ($action === 'add_schedule' && $method === 'POST') {
    $data = kt_read_input();
    $cid = trim((string)($data['customerId'] ?? ''));
    $date = trim((string)($data['date'] ?? ''));
    $time = trim((string)($data['time'] ?? '09:00 AM'));
    $service = trim((string)($data['service'] ?? ''));
    $status = trim((string)($data['status'] ?? 'Scheduled'));

    if ($cid === '' || $date === '' || $service === '') {
        kt_json_response(['ok' => false, 'error' => 'Customer, date, and service are required.'], 422);
    }

    $store = kt_load_store();
    foreach ($store['customers'] as &$c) {
        if ($c['id'] === $cid) {
            $item = [
                'id' => 'sch_' . bin2hex(random_bytes(4)),
                'date' => $date,
                'time' => $time,
                'service' => $service,
                'status' => $status,
            ];
            array_unshift($c['schedule'], $item);
            if ($status === 'Scheduled') {
                $c['nextVisit'] = trim($date . ($time ? " ({$time})" : ''));
            }
            kt_save_store($store);
            kt_json_response(['ok' => true, 'schedule' => $item]);
        }
    }
    kt_json_response(['ok' => false, 'error' => 'Customer not found.'], 404);
}

if ($action === 'update_schedule_status' && $method === 'POST') {
    $data = kt_read_input();
    $cid = trim((string)($data['customerId'] ?? ''));
    $sid = trim((string)($data['scheduleId'] ?? ''));
    $status = trim((string)($data['status'] ?? 'Completed'));

    $store = kt_load_store();
    foreach ($store['customers'] as &$c) {
        if ($c['id'] === $cid) {
            foreach ($c['schedule'] as &$s) {
                if (($s['id'] ?? '') === $sid) {
                    $s['status'] = $status;
                    break;
                }
            }
            kt_save_store($store);
            kt_json_response(['ok' => true]);
        }
    }
    kt_json_response(['ok' => false, 'error' => 'Schedule not found.'], 404);
}

if ($action === 'delete_schedule' && $method === 'POST') {
    $data = kt_read_input();
    $cid = trim((string)($data['customerId'] ?? ''));
    $sid = trim((string)($data['scheduleId'] ?? ''));
    $store = kt_load_store();
    foreach ($store['customers'] as &$c) {
        if ($c['id'] === $cid) {
            $c['schedule'] = array_values(array_filter($c['schedule'], fn($s) => ($s['id'] ?? '') !== $sid));
            kt_save_store($store);
            kt_json_response(['ok' => true]);
        }
    }
    kt_json_response(['ok' => false, 'error' => 'Not found.'], 404);
}

if ($action === 'add_report' && $method === 'POST') {
    $cid = trim((string)($_POST['customerId'] ?? ''));
    $date = trim((string)($_POST['date'] ?? date('Y-m-d')));
    $title = trim((string)($_POST['title'] ?? ''));
    $notes = trim((string)($_POST['notes'] ?? ''));
    $beforeCaption = trim((string)($_POST['beforeCaption'] ?? 'Before Clean'));
    $afterCaption = trim((string)($_POST['afterCaption'] ?? 'After Clean'));
    $videoUrl = trim((string)($_POST['videoUrl'] ?? ''));

    if ($cid === '' || $title === '') {
        kt_json_response(['ok' => false, 'error' => 'Customer and report title are required.'], 422);
    }

    $beforeImg = kt_save_upload('beforePhoto');
    $afterImg = kt_save_upload('afterPhoto');

    $store = kt_load_store();
    foreach ($store['customers'] as &$c) {
        if ($c['id'] === $cid) {
            $report = [
                'id' => 'rep_' . bin2hex(random_bytes(4)),
                'date' => $date,
                'title' => $title,
                'notes' => $notes,
                'beforeImage' => $beforeImg,
                'afterImage' => $afterImg,
                'beforeCaption' => $beforeCaption,
                'afterCaption' => $afterCaption,
                'videoUrl' => $videoUrl,
            ];
            array_unshift($c['reports'], $report);
            kt_save_store($store);
            kt_json_response(['ok' => true, 'report' => $report]);
        }
    }
    kt_json_response(['ok' => false, 'error' => 'Customer not found.'], 404);
}

if ($action === 'delete_report' && $method === 'POST') {
    $data = kt_read_input();
    $cid = trim((string)($data['customerId'] ?? ''));
    $rid = trim((string)($data['reportId'] ?? ''));
    $store = kt_load_store();
    foreach ($store['customers'] as &$c) {
        if ($c['id'] === $cid) {
            $c['reports'] = array_values(array_filter($c['reports'], fn($r) => ($r['id'] ?? '') !== $rid));
            kt_save_store($store);
            kt_json_response(['ok' => true]);
        }
    }
    kt_json_response(['ok' => false, 'error' => 'Not found.'], 404);
}

if ($action === 'update_quote_status' && $method === 'POST') {
    $data = kt_read_input();
    $id = trim((string)($data['id'] ?? ''));
    $status = trim((string)($data['status'] ?? 'Quoted'));
    $quotes = kt_load_quotes();
    foreach ($quotes as &$q) {
        if (($q['id'] ?? '') === $id) {
            $q['status'] = $status;
            break;
        }
    }
    kt_save_quotes($quotes);
    kt_json_response(['ok' => true]);
}

if ($action === 'update_request_status' && $method === 'POST') {
    $data = kt_read_input();
    $id = trim((string)($data['id'] ?? ''));
    $status = trim((string)($data['status'] ?? 'Confirmed'));
    $store = kt_load_store();
    foreach ($store['rescheduleRequests'] as &$r) {
        if (($r['id'] ?? '') === $id) {
            $r['status'] = $status;
            break;
        }
    }
    kt_save_store($store);
    kt_json_response(['ok' => true]);
}

if ($action === 'publish_blog' && $method === 'POST') {
    $data = kt_read_input();
    $title = trim((string)($data['title'] ?? ''));
    $summary = trim((string)($data['summary'] ?? ''));
    $content = trim((string)($data['content'] ?? ''));
    $category = trim((string)($data['category'] ?? 'Drone Guides'));
    $image = trim((string)($data['image'] ?? 'images/waikato-drone-banner-dark.jpg'));
    $link = trim((string)($data['link'] ?? ''));
    $linkLabel = trim((string)($data['linkLabel'] ?? 'Explore Service'));
    if ($title === '' || $content === '') {
        kt_json_response(['ok' => false, 'error' => 'Title and content are required.'], 422);
    }
    $posts = [];
    if (file_exists(KT_BLOG_FILE)) {
        $existing = json_decode((string)@file_get_contents(KT_BLOG_FILE), true);
        if (is_array($existing)) $posts = $existing;
    }
    $today = date('Y-m-d');
    $slug = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', $title), '-'));
    $slug = substr($slug !== '' ? $slug : 'waikato-guide', 0, 72);
    array_unshift($posts, [
        'id' => 'blog-' . $today . '-' . $slug,
        'slug' => $slug,
        'date' => $today,
        'category' => $category !== '' ? $category : 'Drone Guides',
        'locations' => ['Hamilton', 'Waikato'],
        'title' => $title,
        'summary' => $summary !== '' ? $summary : $title,
        'content' => $content,
        'image' => $image !== '' ? $image : 'images/waikato-drone-banner-dark.jpg',
        'link' => $link,
        'linkLabel' => $linkLabel,
    ]);
    @file_put_contents(KT_BLOG_FILE, json_encode($posts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    kt_json_response(['ok' => true, 'count' => count($posts), 'slug' => $slug]);
}


if ($action === 'fb_status' && $method === 'GET') {
    $jobDir = '/home/cws82us/kindtech-drone-jobs';
    $hasToken = file_exists($jobDir . '/fb_token.txt') && trim((string)file_get_contents($jobDir . '/fb_token.txt')) !== '';
    $hasCookies = file_exists($jobDir . '/fb_cookies.txt') && filesize($jobDir . '/fb_cookies.txt') > 50;
    $logTail = '';
    if (file_exists($jobDir . '/logs/daily.log')) {
        $lines = @file($jobDir . '/logs/daily.log');
        if ($lines) $logTail = implode('', array_slice($lines, -5));
    }
    kt_json_response([
        'ok' => true,
        'hasToken' => $hasToken,
        'hasCookies' => $hasCookies,
        'expired' => (stripos($logTail, 'cookies have expired') !== false && !$hasToken),
        'logTail' => trim($logTail)
    ]);
}

if ($action === 'save_fb_auth' && $method === 'POST') {
    $data = kt_read_input();
    $token = trim((string)($data['token'] ?? ''));
    $cookies = trim((string)($data['cookies'] ?? ''));
    $jobDir = '/home/cws82us/kindtech-drone-jobs';
    if ($token === '' && $cookies === '') {
        kt_json_response(['ok' => false, 'error' => 'Paste a Meta Page Access Token or Facebook cookies.'], 422);
    }
    if ($token !== '') {
        @file_put_contents($jobDir . '/fb_token.txt', $token . "
");
        @chmod($jobDir . '/fb_token.txt', 0600);
    }
    if ($cookies !== '') {
        @file_put_contents($jobDir . '/fb_cookies.txt', $cookies . "
");
        @chmod($jobDir . '/fb_cookies.txt', 0600);
    }
    kt_json_response(['ok' => true, 'message' => 'Facebook sync credentials saved.']);
}

if ($action === 'change_password' && $method === 'POST') {
    $data = kt_read_input();
    $current = (string)($data['currentPassword'] ?? '');
    $newPass = (string)($data['newPassword'] ?? '');
    if (strlen($newPass) < 8) {
        kt_json_response(['ok' => false, 'error' => 'New password must be at least 8 characters.'], 422);
    }
    $store = kt_load_store();
    if (!password_verify($current, (string)($store['admin']['passwordHash'] ?? ''))) {
        kt_json_response(['ok' => false, 'error' => 'Current password is incorrect.'], 401);
    }
    $store['admin']['passwordHash'] = password_hash($newPass, PASSWORD_DEFAULT);
    $store['admin']['updatedAt'] = date('c');
    kt_save_store($store);
    kt_json_response(['ok' => true]);
}

kt_json_response(['ok' => false, 'error' => 'Unknown action'], 400);
