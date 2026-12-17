<?php
declare(strict_types=1);
require_once __DIR__ . '/portal-lib.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$data = !empty($_POST) ? $_POST : kt_read_input();
$name = trim((string)($data['name'] ?? ''));
$contact = trim((string)($data['contact'] ?? ''));
$suburb = trim((string)($data['suburb'] ?? ''));
$propertyType = trim((string)($data['propertyType'] ?? 'Residential'));
$details = trim((string)($data['details'] ?? ''));

// Optional numeric metadata for internal KindTech pricing (never shown publicly to clients)
$estHours = max(0.0, (float)($data['estHours'] ?? 0));
$hasWindows = !empty($data['hasWindows']);
$planVal = trim((string)($data['planVal'] ?? 'oneoff'));
$prepay = !empty($data['prepay']);
$urgentOrHoliday = !empty($data['urgentOrHoliday']);
$urgencyMult = $urgentOrHoliday ? 2 : 1;

$visitsPerYear = match ($planVal) {
    'monthly' => 12,
    'bimonthly' => 6,
    'seasonal', 'quarterly' => 4,
    'biannual' => 2,
    'annual' => 1,
    default => 1,
};
$planDiscPct = match ($planVal) {
    'monthly', 'quarterly' => 20,
    'bimonthly', 'biannual' => 15,
    'seasonal', 'annual' => 10,
    default => 0,
};
$prepayDiscPct = $prepay ? 10 : 0;
$totalDiscPct = $planDiscPct + $prepayDiscPct;

$internalSummary = '';
$internalPricing = null;
if ($estHours > 0) {
    $droneHoursTotal = $estHours * $visitsPerYear;
    $partnerHoursTotal = $hasWindows ? (max(1.0, round($estHours * 0.4, 1)) * $visitsPerYear) : 0.0;
    $standardDroneRate = 250 * $urgencyMult;
    $partnerRate = 150 * $urgencyMult;

    $rawStandardSubtotal = ($droneHoursTotal * $standardDroneRate) + ($partnerHoursTotal * $partnerRate);
    $discountedStandard = $rawStandardSubtotal * (1 - ($totalDiscPct / 100));

    // Enterprise Rule: if upfront quote > $55,000, drop base drone labour rate from $250/hr to $150/hr (2x still applies if urgent/holiday)
    $enterpriseTriggered = $prepay && ($discountedStandard > 55000 || $rawStandardSubtotal > 55000);
    $appliedDroneRate = ($enterpriseTriggered ? 150 : 250) * $urgencyMult;
    $finalRaw = ($droneHoursTotal * $appliedDroneRate) + ($partnerHoursTotal * $partnerRate);
    $finalTotalExGst = round($finalRaw * (1 - ($totalDiscPct / 100)), 2);

    $internalPricing = [
        'visitsPerYear' => $visitsPerYear,
        'droneHoursTotal' => $droneHoursTotal,
        'partnerHoursTotal' => $partnerHoursTotal,
        'appliedDroneRate' => $appliedDroneRate,
        'partnerRate' => $partnerRate,
        'discountPct' => $totalDiscPct,
        'prepay' => $prepay,
        'urgentOrHoliday' => $urgentOrHoliday,
        'urgencyMultiplier' => $urgencyMult,
        'enterprise55kTriggered' => $enterpriseTriggered,
        'estimatedTotalExGst' => $finalTotalExGst,
    ];

    $internalSummary = "\n--- INTERNAL KINDTECH PRICING (STAFF ONLY) ---\n"
        . ($urgentOrHoliday ? "⚡ URGENT / PUBLIC HOLIDAY: 2x RATE APPLIED\n" : "")
        . "Visits/Year: {$visitsPerYear} | Drone Hours: {$droneHoursTotal} hrs @ \${$appliedDroneRate}/hr"
        . ($enterpriseTriggered ? " (ENTERPRISE >\$55k UPFRONT RATE APPLIED!)" : ($urgentOrHoliday ? " (2x Urgent/Holiday Rate)" : " (Standard Rate)")) . "\n"
        . ($partnerHoursTotal > 0 ? "Partner (Wizard Windows) Hours: {$partnerHoursTotal} hrs @ \${$partnerRate}/hr\n" : "")
        . "Discount Tier: {$totalDiscPct}% off" . ($prepay ? " (Includes +10% Pay in Advance)" : "") . "\n"
        . "Internal Guide Total: $" . number_format($finalTotalExGst, 0) . " + GST\n";
}

if ($name === '' || $contact === '') {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Name and contact details are required.']);
    exit;
}

// Log quote in protected data/quotes.json for Admin Panel inbox
$quotes = kt_load_quotes();
array_unshift($quotes, [
    'id' => 'qt_' . bin2hex(random_bytes(5)),
    'name' => $name,
    'contact' => $contact,
    'suburb' => $suburb,
    'propertyType' => $propertyType,
    'details' => $details,
    'photos' => (function() {
        $saved = [];
        if (!empty($_FILES['photos']['name']) && is_array($_FILES['photos']['name'])) {
            $uploadDir = __DIR__ . '/uploads';
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0775, true);
            $allowed = ['jpg', 'jpeg', 'png', 'webp'];
            foreach ($_FILES['photos']['name'] as $i => $origName) {
                if (($_FILES['photos']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
                $ext = strtolower(pathinfo((string)$origName, PATHINFO_EXTENSION));
                if (!in_array($ext, $allowed, true)) continue;
                $fname = 'quote_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '_' . $i . '.' . $ext;
                if (@move_uploaded_file($_FILES['photos']['tmp_name'][$i], $uploadDir . '/' . $fname)) {
                    $saved[] = 'uploads/' . $fname;
                }
            }
        }
        return $saved;
    })(),
    'internalPricing' => $internalPricing,
    'status' => 'New',
    'createdAt' => date('c'),
]);
kt_save_quotes($quotes);

$bodyText = "New Quote Request from drone.kindtech.nz\n"
    . "----------------------------------------\n"
    . "Name: {$name}\n"
    . "Contact: {$contact}\n"
    . "Suburb / Town: {$suburb}\n"
    . "Property Type: {$propertyType}\n\n"
    . "Scope & Pin Details:\n{$details}\n"
    . $internalSummary;

$sent = kt_send_email(KT_NOTIFY_EMAIL, "New Drone/Exterior Quote: {$name} ({$suburb})", $bodyText);

if ($sent) {
    echo json_encode(['ok' => true]);
} else {
    // Still saved in admin panel, return ok=true with warning flag or 500? Let's return ok=true since saved, with emailSent flag.
    echo json_encode(['ok' => true, 'emailSent' => false]);
}
