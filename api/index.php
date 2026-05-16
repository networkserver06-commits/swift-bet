<?php
// api/index.php

// TURN ON ERROR REPORTING FOR DEBUGGING IN PRODUCTION
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');

// Handle preflight CORS requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// --- CONFIGURATION ---
$config = [
    'env'               => 'sandbox',
    'consumer_key'      => '3B9D1A2eIK7drMZxOEJ0YqedISwVykJ1Q5Y34xj7xnF9AAAZ',
    'consumer_secret'   => '2aVql4VMeuzhPpKAmhRGiMLxkZ1Bjeul8kfS2JKihRKpaB40UHJhjW1r9GNST', 
    'shortcode'         => '174379', 
    'passkey'           => 'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919',
    'callback_url'      => 'https://ft-bet.vercel.app/api/callback.php' // Updated for production route
];

// --- VERCEL COMPATIBLE STORAGE PATH ---
// Vercel only allows writing to the /tmp directory during function execution
$dbFile = '/tmp/db.json';

function getDB() {
    global $dbFile;
    if (!file_exists($dbFile)) {
        // If /tmp/db.json doesn't exist, check if we have a default one in the root folder
        $rootDb = dirname(__DIR__) . '/db.json';
        if (file_exists($rootDb)) {
            copy($rootDb, $dbFile);
        } else {
            file_put_contents($dbFile, json_encode(['users' => []]));
        }
    }
    $content = file_get_contents($dbFile);
    $data = json_decode($content, true);
    if (!is_array($data)) {
        return ['users' => []];
    }
    return $data;
}

function saveDB($data) {
    global $dbFile;
    $jsonString = json_encode($data, JSON_PRETTY_PRINT);
    file_put_contents($dbFile, $jsonString, LOCK_EX);
}

// --- INPUT HANDLING ---
$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);

if (!$data) {
    echo json_encode(['status' => 'error', 'msg' => 'No data received.']);
    exit;
}

$action = $data['action'] ?? '';

// --- HELPERS ---
function mpesaToken($config) {
    $url = $config['env'] === 'live' 
        ? 'https://api.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials'
        : 'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials';
    
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $url);
    $creds = base64_encode($config['consumer_key'] . ':' . $config['consumer_secret']);
    curl_setopt($curl,改造HTTPHEADER, ['Authorization: Basic '.$creds]);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
    $response = curl_exec($curl);
    $result = json_decode($response);
    return $result->access_token ?? '';
}

function sendResponse($status, $msg, $extra = []) {
    echo json_encode(array_merge(['status' => $status, 'msg' => $msg], $extra));
    exit;
}

// --- API ACTIONS ---

// REGISTER
if ($action === 'register') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $pass = $data['pass'] ?? '';

    if (!$phone || !$pass) sendResponse('error', 'Phone and Password required');
    if (isset($db['users'][$phone])) sendResponse('error', 'User already exists');
    
    $db['users'][$phone] = ['password' => $pass, 'balance' => 0.0];
    saveDB($db);
    sendResponse('success', 'Registration successful');
}

// LOGIN
if ($action === 'login') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $pass = $data['pass'] ?? '';

    if (!isset($db['users'][$phone])) sendResponse('error', 'User not found');
    if ($db['users'][$phone]['password'] !== $pass) sendResponse('error', 'Incorrect password');
    
    sendResponse('success', 'Login successful');
}

// GET BALANCE
if ($action === 'get_balance') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    if (!isset($db['users'][$phone])) sendResponse('error', 'User missing');
    
    $balance = $db['users'][$phone]['balance'];
    sendResponse('success', 'Balance fetched', ['balance' => $balance]);
}

// DEPOSIT (M-PESA STK PUSH)
if ($action === 'deposit') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $amount = (int)($data['amount'] ?? 0);

    if (!isset($db['users'][$phone])) sendResponse('error', 'User not found');
    if ($amount <= 0) sendResponse('error', 'Invalid amount');

    $token = mpesaToken($config);
    if(!$token) sendResponse('error', 'M-Pesa Connection Failed');

    $url = $config['env'] === 'live' 
        ? 'https://api.safaricom.co.ke/mpesa/stkpush/v1/processrequest'
        : 'https://sandbox.safaricom.co.ke/mpesa/stkpush/v1/processrequest';

    $timestamp = date('YmdHis');
    $password = base64_encode($config['shortcode'] . $config['passkey'] . $timestamp);

    $curl_post_data = [
        'BusinessShortCode' => $config['shortcode'],
        'Password' => $password,
        'Timestamp' => $timestamp,
        'TransactionType' => 'CustomerPayBillOnline',
        'Amount' => $amount,
        'PartyA' => $phone,
        'PartyB' => $config['shortcode'],
        'PhoneNumber' => $phone,
        'CallBackURL' => $config['callback_url'],
        'AccountReference' => 'SwiftBet',
        'TransactionDesc' => 'Deposit'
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

    // SANDBOX INTERCEPT: Crediting account instantly for immediate feedback loop
    if(isset($res->ResponseCode) && $res->ResponseCode == '0'){
        $db['users'][$phone]['balance'] += $amount;
        saveDB($db);
        sendResponse('success', 'M-Pesa Prompt Sent. Check phone.');
    } else {
        $errorMsg = $res->errorMessage ?? 'Request Failed';
        sendResponse('error', $errorMsg);
    }
}

// WITHDRAW
if ($action === 'withdraw') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $amount = (int)($data['amount'] ?? 0);
    
    if (!isset($db['users'][$phone])) sendResponse('error', 'User not found');
    if ($db['users'][$phone]['balance'] < $amount) sendResponse('error', 'Insufficient balance');

    $db['users'][$phone]['balance'] -= $amount;
    saveDB($db);
    sendResponse('success', 'Withdrawal processed');
}

// PLAY GAME
if ($action === 'play_game') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone'] ?? '');
    $bet = 100;

    if (!isset($db['users'][$phone])) sendResponse('error', 'User not found');
    if ($db['users'][$phone]['balance'] < $bet) sendResponse('error', 'Not enough balance');

    $db['users'][$phone]['balance'] -= $bet;
    
    if (rand(0, 1)) {
        $db['users'][$phone]['balance'] += ($bet * 2);
        saveDB($db);
        sendResponse('success', 'You Won 200 Ksh!');
    } else {
        saveDB($db);
        sendResponse('error', 'You Lost!');
    }
}
?>

