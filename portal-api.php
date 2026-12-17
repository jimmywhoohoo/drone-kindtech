<?php
declare(strict_types=1);
require_once __DIR__ . '/portal-lib.php';

kt_start_session();
$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($action === 'login' && $method === 'POST') {
    $data = kt_read_input();
    $email = strtolower(trim((string)($data['email'] ?? '')));
    $password = (string)($data['password'] ?? '');

    if ($email === '' || $password === '') {
        kt_json_response(['ok' => false, 'error' => 'Please enter both your email and password.'], 422);
    }

    $store = kt_load_store();
    foreach ($store['customers'] as $cust) {
        if (strtolower((string)$cust['email']) === $email && password_verify($password, (string)($cust['passwordHash'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['customer_id'] = $cust['id'];
            kt_json_response(['ok' => true, 'customer' => kt_public_customer($cust)]);
        }
    }

    kt_json_response(['ok' => false, 'error' => 'Invalid email or password. Contact 021 022 78755 if you need your login reset.'], 401);
}

if ($action === 'logout' && $method === 'POST') {
    unset($_SESSION['customer_id']);
    kt_json_response(['ok' => true]);
}

if ($action === 'me' && $method === 'GET') {
    $cid = $_SESSION['customer_id'] ?? '';
    if (!$cid) {
        kt_json_response(['ok' => false, 'authenticated' => false], 401);
    }
    $store = kt_load_store();
    foreach ($store['customers'] as $cust) {
        if ($cust['id'] === $cid) {
            $myReqs = array_values(array_filter(
                $store['rescheduleRequests'],
                fn($r) => ($r['customerId'] ?? '') === $cid
            ));
            kt_json_response([
                'ok' => true,
                'authenticated' => true,
                'customer' => kt_public_customer($cust),
                'requests' => $myReqs,
            ]);
        }
    }
    unset($_SESSION['customer_id']);
    kt_json_response(['ok' => false, 'authenticated' => false], 401);
}

if ($action === 'reschedule' && $method === 'POST') {
    $cid = $_SESSION['customer_id'] ?? '';
    if (!$cid) {
        kt_json_response(['ok' => false, 'error' => 'Please sign in first.'], 401);
    }
    $data = kt_read_input();
    $preferredDate = trim((string)($data['preferredDate'] ?? ''));
    $note = trim((string)($data['note'] ?? ''));

    if ($preferredDate === '' && $note === '') {
        kt_json_response(['ok' => false, 'error' => 'Please enter a preferred date or message.'], 422);
    }

    $store = kt_load_store();
    $cust = null;
    foreach ($store['customers'] as $c) {
        if ($c['id'] === $cid) {
            $cust = $c;
            break;
        }
    }
    if (!$cust) {
        kt_json_response(['ok' => false, 'error' => 'Account not found.'], 404);
    }

    $reqItem = [
        'id' => 'req_' . bin2hex(random_bytes(5)),
        'customerId' => $cust['id'],
        'customerName' => $cust['name'],
        'customerEmail' => $cust['email'],
        'property' => $cust['property'],
        'preferredDate' => $preferredDate,
        'note' => $note,
        'status' => 'Pending',
        'createdAt' => date('c'),
    ];
    array_unshift($store['rescheduleRequests'], $reqItem);
    kt_save_store($store);

    $body = "Client Portal Reschedule / Wash Plan Request\n"
        . "-----------------------------------------\n"
        . "Customer: {$cust['name']} ({$cust['email']})\n"
        . "Phone: " . ($cust['phone'] ?? 'N/A') . "\n"
        . "Property: {$cust['property']}\n"
        . "Preferred Date / Plan: {$preferredDate}\n"
        . "Message: {$note}\n";
    kt_send_email(KT_NOTIFY_EMAIL, "Portal Request: {$cust['name']}", $body);

    kt_json_response(['ok' => true, 'request' => $reqItem]);
}

kt_json_response(['ok' => false, 'error' => 'Unknown action'], 400);
