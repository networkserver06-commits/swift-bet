
 <?php
// api.php
header('Content-Type: application/json');

// --- YOUR CONFIGURATION ---
 $config = [
    'env'               => 'sandbox', // 'sandbox' or 'live'
    'consumer_key'      => '3B9D1A2eIK7drMZxOEJ0YqedISwVykJ1Q5Y34xj7xnF9AAAZ',
    'consumer_secret'   => '2aVql4VMeuzhPpKAmhRGiMLxkZ1Bjeul8kfS2JKihRKpaB40UHJhjW1r9GNST', // Ensure this is the full key
    'shortcode'         => '174379', 
    // This is the standard Sandbox Passkey for 174379. 
    // If you have your own from the portal, replace this.
    'passkey'           => 'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919', 
    'callback_url'      => 'https://yourdomain.com/callback.php' // Safaricom will call this URL
];

// --- SIMPLE JSON DATABASE ---
// This creates a "db.json" file in your folder to store users.
 $dbFile = 'db.json';
if (!file_exists($dbFile)) {
    file_put_contents($dbFile, json_encode(['users' => []]));
}
function getDB() { global $dbFile; return json_decode(file_get_contents($dbFile), true); }
function saveDB($data) { global $dbFile; file_put_contents($dbFile, json_encode($data)); }

// --- INPUT HANDLING ---
 $data = json_decode(file_get_contents('php://input'), true);
 $action = $data['action'] ?? '';

// --- HELPERS ---
function mpesaToken($config) {
    $url = $config['env'] === 'live' 
        ? 'https://api.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials'
        : 'https://sandbox.safaricom.co.ke/oauth/v1/generate?grant_type=client_credentials';
    
    $curl = curl_init();
    curl_setopt($curl, CURLOPT_URL, $url);
    $creds = base64_encode($config['consumer_key'] . ':' . $config['consumer_secret']);
    curl_setopt($curl, CURLOPT_HTTPHEADER, ['Authorization: Basic '.$creds]);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false); // Sandbox sometimes needs this
    $response = json_decode(curl_exec($curl));
    return $response->access_token ?? '';
}

function sendResponse($status, $msg, $extra = []) {
    echo json_encode(array_merge(['status' => $status, 'msg' => $msg], $extra));
    exit;
}

// --- LOGIC ---

// 1. REGISTER
if ($action === 'register') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone']); // Clean phone number
    $pass = $data['pass'];

    if (isset($db['users'][$phone])) {
        sendResponse('error', 'User already exists');
    }
    
    $db['users'][$phone] = ['password' => $pass, 'balance' => 0.0];
    saveDB($db);
    sendResponse('success', 'Registration successful');
}

// 2. LOGIN
if ($action === 'login') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone']);
    $pass = $data['pass'];

    if (!isset($db['users'][$phone])) {
        sendResponse('error', 'User not found');
    }
    if ($db['users'][$phone]['password'] !== $pass) {
        sendResponse('error', 'Incorrect password');
    }
    sendResponse('success', 'Login successful');
}

// 3. GET BALANCE
if ($action === 'get_balance') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone']);
    $balance = isset($db['users'][$phone]) ? $db['users'][$phone]['balance'] : 0;
    sendResponse('success', 'Balance fetched', ['balance' => $balance]);
}

// 4. DEPOSIT (M-Pesa STK Push)
if ($action === 'deposit') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone']);
    $amount = $data['amount'];

    if (!isset($db['users'][$phone])) sendResponse('error', 'User not found');

    $token = mpesaToken($config);
    if(!$token) sendResponse('error', 'Failed to connect to M-Pesa');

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

    // For Testing in Sandbox: We manually add the balance so you can test immediately.
    // In Live production, you would wait for the Callback URL to update the balance.
    if(isset($res->ResponseCode) && $res->ResponseCode == '0'){
        // Simulate success for demo
        $db['users'][$phone]['balance'] += $amount;
        saveDB($db);
        sendResponse('success', 'M-Pesa Prompt Sent. Enter PIN on phone.');
    } else {
        sendResponse('error', $res->errorMessage ?? 'Request Failed');
    }
}

// 5. WITHDRAW
if ($action === 'withdraw') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone']);
    $amount = $data['amount'];
    
    if ($db['users'][$phone]['balance'] < $amount) {
        sendResponse('error', 'Insufficient balance');
    }

    // Deduct immediately
    $db['users'][$phone]['balance'] -= $amount;
    saveDB($db);
    sendResponse('success', 'Withdrawal processed (Simulated)');
}

// 6. PLAY GAME
if ($action === 'play_game') {
    $db = getDB();
    $phone = preg_replace('/[^0-9]/', '', $data['phone']);
    $bet = 100;

    if ($db['users'][$phone]['balance'] < $bet) {
        sendResponse('error', 'Not enough balance to play');
    }

    $db['users'][$phone]['balance'] -= $bet;
    
    if (rand(0, 1)) {
        $db['users'][$phone]['balance'] += ($bet * 2);
        saveDB($db);
        sendResponse('success', 'You Won 200 Ksh!');
    } else {
        saveDB($db);
        sendResponse('error', 'You Lost! Try again.');
    }
}
?>
