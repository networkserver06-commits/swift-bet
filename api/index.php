<?php
// api/index.php

// TURN ON ERROR REPORTING FOR COMPLETE VISIBILITY
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// --- STRICT PRODUCTION CORS HEADERS ---
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');

// Catch preflight browser checks immediately 
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// --- CONFIGURATION MANAGEMENT ---
$config = [
    'env'               => 'sandbox',
    'consumer_key'      => '3B9D1A2eIK7drMZxOEJ0YqedISwVykJ1Q5Y34xj7xnF9AAAZ',
    'consumer_secret'   => '2aVql4VMeuzhPpKAmhRGiMLxkZ1Bjeul8kfS2JKihRKpaB40UHJhjW1r9GNST', 
    'shortcode'         => '174379', 
    'passkey'           => 'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919',
    'callback_url'      => 'https://ft-bet.vercel.app/api/callback.php'
];

// --- VERCEL MUTABLE RUNTIME STORAGE ---
$dbFile = '/tmp/db.json';

function getDB() {
    global $dbFile;
    
    // Validate physical runtime file survival
    if (!file_exists($dbFile)) {
        $rootDb = dirname(__DIR__) . '/db.json';
        if (file_exists($rootDb)) {
            @copy($rootDb, $dbFile);
        } else {
            @file_put_contents($dbFile, json_encode(['users' => []]));
        }
    }
    
    $content = @file_get_contents($dbFile);
    if (!$content) {
        return ['users' => []];
    }
    
    $data = json_decode($content, true);
    
    // Enforce definitive structure safety rules
    if (!is_array($data) || !isset($data['users']) || !is_array($data['users'])) {
        return ['users' => []];
    }
    
    return $data;
}

function saveDB($data) {
    global $dbFile;
    if (!is_array($data)) {
        $data = ['users' => []];
    }
    $jsonString = json_encode($data, JSON_PRETTY_PRINT);
    @file_put_contents($dbFile, $jsonString, LOCK_EX);
}

// --- SECURE INBOUND STREAM PARSING ---
$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);

if (!is_array($data)) {
    echo json_encode(['status' => 'error', 'msg' => 'Malformed or missing application JSON payload.']);
    exit;
}

$action = $data['action'] ?? '';

// --- INTEGRATION ROUTINES ---
function mpesaToken($config) {
    $url = $config['env'] === 'live' 
        ? 'https://api.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials'
        : 'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials';
    
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $url);
    $creds = base64_encode($config['consumer_key'] . ':' . $config['consumer_secret']);
    curl_setopt($curl, CURLOPT_HTTPHEADER, ['Authorization: Basic '.$creds]);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
    
    $response = curl_exec($curl);
    if (curl_errno($curl)) {
        return '';
    }
    
    $result = json_decode($response);
    curl_close($curl);
    
    return $result->access_token ?? '';
}

function sendResponse($status, $msg, $extra = []) {
    echo json_encode(array_merge(['status' => $status, 'msg' => $msg], $extra));
    exit;
}

// --- STATE EXECUTION MATRIX ---

// REGISTER ACCOUNT
if ($action === 'register') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $pass = $data['pass'] ?? '';

    if (empty($phone) || empty($pass)) {
        sendResponse('error', 'Phone and Password are explicitly required.');
    }
    
    if (isset($db['users'][$phone])) {
        sendResponse('error', 'This phone number is already registered.');
    }
    
    $db['users'][$phone] = [
        'password' => $pass, 
        'balance'  => 0.0
    ];
    
    saveDB($db);
    sendResponse('success', 'Registration successful!');
}

// AUTHENTICATE LOGIN
if ($action === 'login') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $pass = $data['pass'] ?? '';

    if (empty($phone) || empty($pass)) {
        sendResponse('error', 'Please fill in all identity credentials.');
    }

    if (!isset($db['users'][$phone])) {
        sendResponse('error', 'User account records not found.');
    }
    
    if ($db['users'][$phone]['password'] !== $pass) {
        sendResponse('error', 'Invalid access credentials verification failed.');
    }
    
    sendResponse('success', 'Login successful', ['phone' => $phone]);
}

// ACCOUNT BALANCES FETCH
if ($action === 'get_balance') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    
    if (!isset($db['users'][$phone])) {
        sendResponse('error', 'Active target profile session missing.');
    }
    
    $balance = $db['users'][$phone]['balance'] ?? 0.0;
    sendResponse('success', 'Balance synchronization completed.', ['balance' => (float)$balance]);
}

// DEPOSIT CHANNEL (STK PUSH SIMULATION / TRIGGER)
if ($action === 'deposit') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $amount = (int)($data['amount'] ?? 0);

    if (!isset($db['users'][$phone])) {
        sendResponse('error', 'User registration validation failed.');
    }
    if ($amount <= 0) {
        sendResponse('error', 'Please specify a positive funding numeric amount.');
    }

    $token = mpesaToken($config);
    if (!$token) {
        sendResponse('error', 'Upstream gateway negotiation timeout.');
    }

    $url = $config['env'] === 'live' 
        ? 'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest'
        : 'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest';

    $timestamp = date('YmdHis');
    $password = base64_encode($config['shortcode'] . $config['passkey'] . $timestamp);

    $curl_post_data = [
        'BusinessShortCode' => $config['shortcode'],
        'Password'          => $password,
        'Timestamp'         => $timestamp,
        'TransactionType'   => 'CustomerPayBillOnline',
        'Amount'            => $amount,
        'PartyA'            => $phone,
        'PartyB'            => $config['shortcode'],
        'PhoneNumber'       => $phone,
        'CallBackURL'       => $config['callback_url'],
        'AccountReference'  => 'SwiftBet',
        'TransactionDesc'   => 'Wallet TopUp'
    ];

    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $url);
    curl_setopt($curl, CURLOPT_HTTPHEADER, ['Content-Type:application/json', 'Authorization:Bearer ' . $token]);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_POST, true);
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($curl_post_data));
    curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
    
    $response = curl_exec($curl);
    $res = json_decode($response);
    curl_close($curl);

    if (isset($res->ResponseCode) && $res->ResponseCode == '0') {
        $db['users'][$phone]['balance'] += $amount;
        saveDB($db);
        sendResponse('success', 'M-Pesa validation sequence broadcasted.');
    } else {
        $errorMsg = $res->errorMessage ?? 'Payment initialization route rejected.';
        sendResponse('error', $errorMsg);
    }
}

// ACCOUNT WITHDRAWALS
if ($action === 'withdraw') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $amount = (int)($data['amount'] ?? 0);
    
    if (!isset($db['users'][$phone])) {
        sendResponse('error', 'Profile target validation error.');
    }
    
    $currentBalance = $db['users'][$phone]['balance'] ?? 0.0;
    if ($currentBalance < $amount) {
        sendResponse('error', 'Insufficient account ledger volume allocation.');
    }

    $db['users'][$phone]['balance'] -= $amount;
    saveDB($db);
    sendResponse('success', 'Settlement transfer batch dispatched execution.');
}

// ENGAGE ENGINE LOGIC
if ($action === 'play_game') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $bet = 100;

    if (!isset($db['users'][$phone])) {
        sendResponse('error', 'Session mapping authentication failure.');
    }
    
    $currentBalance = $db['users'][$phone]['balance'] ?? 0.0;
    if ($currentBalance < $bet) {
        sendResponse('error', 'Minimum risk balance credit required (100 Ksh).');
    }

    $db['users'][$phone]['balance'] -= $bet;
    
    if (rand(0, 1) === 1) {
        $db['users'][$phone]['balance'] += ($bet * 2);
        saveDB($db);
        sendResponse('success', 'Boom! You Won 200 Ksh!');
    } else {
        saveDB($db);
        sendResponse('error', 'House Wins! Try another spin.');
    }
}

// UNMAPPED EVENT HANDLER
sendResponse('error', 'Invalid endpoint event verb method sequence.');
?>

